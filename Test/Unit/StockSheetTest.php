<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Controller\Adminhtml\Catalog\Stock;
use KramKit\PdfStudio\Model\Data\StockSheet;
use KramKit\PdfStudio\Model\Layout\{Markup, Renderer, Tokens};
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Forward;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\{InputException, LocalizedException};
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventorySalesApi\Api\{GetProductSalableQtyInterface, StockResolverInterface};
use Magento\Store\Api\Data\{StoreInterface, WebsiteInterface};
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class StockSheetTest extends TestCase
{
    public function testQuantityAndBarcodesUseOnlyAuthorizedWebsiteInventory(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(4);
        $store->method('getWebsiteId')->willReturn(8);
        $store->method('getName')->willReturn('Retail DE');
        $website = $this->createStub(WebsiteInterface::class);
        $website->method('getCode')->willReturn('retail_eu');
        $website->method('getName')->willReturn('Retail EU');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getWebsite')->with(8)->willReturn($website);
        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn(27);
        $resolver = $this->createMock(StockResolverInterface::class);
        $resolver->expects(self::once())->method('execute')->with('website', 'retail_eu')->willReturn($stock);
        $quantity = $this->createMock(GetProductSalableQtyInterface::class);
        $quantity->expects(self::exactly(4))->method('execute')->willReturnCallback(static function (string $sku, int $id): float {
            self::assertSame(27, $id);
            return match ($sku) {
                'S-1' => 12.125, 'S-2' => -0.5, 'S-3' => 0.0,
                default => throw new InputException(__('Product type does not manage source items.')),
            };
        });
        $schema = new Schema();
        $service = new StockSheet($resolver, $quantity, $stores, $schema);
        [$profile, $data] = $service->sheet($store, [
            $this->product('S-20', 'Composite set'), $this->product('S-2', 'Zürich <edition>'),
            $this->product('S-1', 'Notebook'), $this->product('S-3', 'Marker'),
        ]);
        self::assertSame('Retail EU · Retail DE', $data['store']);
        self::assertSame(['S-1', 'S-2', 'S-3', 'S-20'], array_column($data['items'], 'sku'));
        self::assertSame(['12.125', '-0.5', '0', 'N/A'], array_column($data['items'], 'attribute'));
        self::assertSame(['sku', 'barcode', 'name', 'attribute'], $profile['columns']);
        self::assertSame(['name', 'sku', 'attribute'], array_keys($data['items'][0]));
        $tokens = new Tokens();
        $markup = new Markup($tokens);
        $html = $markup->body($schema->validate($profile), $data);
        self::assertStringContainsString('Salable quantity', $html);
        self::assertStringContainsString('Zürich &lt;edition&gt;', $html);
        self::assertStringContainsString('type="C128B"', $html);
        self::assertStringNotContainsString('<img', $html);
        $pdf = (new Renderer($schema, $markup, $tokens))->render([[$profile, $data]]);
        self::assertCount(1, \Zend_Pdf::parse($pdf)->pages);
    }

    public function testInvalidSelectionIsRejectedBeforeStockReads(): void
    {
        $resolver = $this->createMock(StockResolverInterface::class);
        $resolver->expects(self::never())->method('execute');
        $quantity = $this->createMock(GetProductSalableQtyInterface::class);
        $quantity->expects(self::never())->method('execute');
        $service = new StockSheet($resolver, $quantity, $this->createStub(StoreManagerInterface::class), new Schema());
        $this->expectException(LocalizedException::class);
        $service->sheet($this->createStub(StoreInterface::class), []);
    }

    public function testAdminActionRequiresPrintCatalogAndSalesStockPermissions(): void
    {
        foreach ([Stock::ADMIN_RESOURCE, 'Magento_Catalog::products', Stock::STOCK_RESOURCE, null] as $denied) {
            $controller = (new ReflectionClass(Stock::class))->newInstanceWithoutConstructor();
            $request = $this->createMock(RequestInterface::class);
            $request->expects(self::exactly($denied === null ? 1 : 0))->method('getParam')->with('namespace')->willReturn($denied === null ? 'unrelated_grid' : 'product_listing');
            $authorization = $this->createMock(AuthorizationInterface::class);
            $authorization->expects(self::atLeastOnce())->method('isAllowed')->willReturnCallback(static fn(string $resource): bool => $resource !== $denied);
            $forward = $this->createMock(Forward::class);
            $forward->expects(self::once())->method('forward')->with('denied')->willReturnSelf();
            $results = $this->createMock(ResultFactory::class);
            $results->expects(self::once())->method('create')->with(ResultFactory::TYPE_FORWARD)->willReturn($forward);
            foreach (['_request' => $request, '_authorization' => $authorization, 'resultFactory' => $results] as $key => $value) {
                (new ReflectionProperty(Stock::class, $key))->setValue($controller, $value);
            }
            self::assertSame($forward, $controller->execute());
        }
    }

    private function product(string $sku, string $name): ProductInterface
    {
        $product = $this->createMock(ProductInterface::class);
        $product->method('getSku')->willReturn($sku);
        $product->method('getName')->willReturn($name);
        $product->expects(self::never())->method('getPrice');
        return $product;
    }
}
