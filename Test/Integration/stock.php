<?php
declare(strict_types=1);

use KramKit\PdfStudio\Controller\Adminhtml\Catalog\Stock;
use KramKit\PdfStudio\Model\Data\StockSheet;
use KramKit\PdfStudio\Model\Settings;
use Magento\Backend\App\Action\Context;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php') || empty($argv[1])) {
    fwrite(STDERR, "Run from the test Magento root with an existing simple product SKU and optional store ID.\n");
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));
$check = static function (bool $valid, string $test): void {
    if (!$valid) {
        throw new RuntimeException('Failed ' . $test);
    }
    echo 'PASS ' . $test . PHP_EOL;
};
$stores = $om->get(StoreManagerInterface::class);
$store = isset($argv[2]) ? $stores->getStore((int)$argv[2]) : $stores->getDefaultStoreView();
$storeId = (int)$store->getId();
$website = $stores->getWebsite((int)$store->getWebsiteId());
$product = $om->get(ProductRepositoryInterface::class)->get($argv[1], false, $storeId);
$stock = $om->get(StockResolverInterface::class)->execute(SalesChannelInterface::TYPE_WEBSITE, (string)$website->getCode());
$quantity = $om->get(GetProductSalableQtyInterface::class)->execute((string)$product->getSku(), (int)$stock->getStockId());
[$profile, $data] = $om->get(StockSheet::class)->sheet($store, [$product]);
$check($data['number'] === (string)$stock->getStockId() && $data['items'][0]['sku'] === $product->getSku()
    && abs((float)$data['items'][0]['attribute'] - $quantity) <= 0.00005, 'website stock resolver and live salable quantity');
$check($profile['columns'] === ['sku', 'barcode', 'name', 'attribute'], 'only the warehouse columns are enabled');

$request = $om->get(RequestInterface::class);
$request->setParam('namespace', 'product_listing');
$request->setParam('selected', [$product->getId()]);
$request->setParam('filters', ['store_id' => (string)$storeId]);
$config = $om->create(MutableScopeConfigInterface::class);
$config->setValue('kramkit_pdf/delivery/enabled', '1', 'store', $storeId);
// A CLI fixture has no authenticated admin session. Grant only the action's required permissions.
$authorization = new class implements AuthorizationInterface {
    public function isAllowed($resource, $privilege = null)
    {
        return in_array($resource, [Stock::ADMIN_RESOURCE, Stock::STOCK_RESOURCE, 'Magento_Catalog::products'], true);
    }
};
$context = $om->create(Context::class, ['authorization' => $authorization]);
$result = $om->create(Stock::class, ['context' => $context, 'settings' => new Settings($config)])->execute();
$check($result instanceof Raw, 'catalog product grid selects the website product and returns a PDF');
$bytes = (new ReflectionProperty(Raw::class, 'contents'))->getValue($result);
$check(str_starts_with($bytes, '%PDF-') && count(Zend_Pdf::parse($bytes)->pages) === 1, 'download opens as a single PDF page');

$request->setParam('format', 'zpl');
$result = $om->create(Stock::class, ['context' => $context, 'settings' => new Settings($config)])->execute();
$check($result instanceof Raw, 'catalog product grid returns an offline Zebra label');
$label = (new ReflectionProperty(Raw::class, 'contents'))->getValue($result);
$check(str_starts_with($label, "^XA\n^CI28\n^PW400\n^LL240\n") && str_ends_with($label, "^XZ\n")
    && substr_count($label, '^BQN') === 1, '203 dpi stock label has the expected dimensions and one QR field');
