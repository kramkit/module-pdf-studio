<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\ProductAccess;
use KramKit\PdfStudio\Model\Settings;
use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Framework\DataObject;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Model/ProductAccess.php';

class ProductAccessTest extends TestCase
{
    public function testStoreWebsiteStatusAndVisibilityAreAllRequired(): void
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('productSheets')->willReturn(true);
        $helper = $this->createStub(ProductHelper::class);
        $helper->method('canShow')->willReturn(true);
        $stores = $this->createStub(StoreManagerInterface::class);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $store->method('getWebsiteId')->willReturn(1);
        $stores->method('getStore')->willReturn($store);
        $access = new ProductAccess($settings, $helper, $stores);
        $data = ['store_id' => 3, 'website_ids' => ['1'], 'visibility' => 4, 'status' => 1];
        self::assertTrue($access->allows(new DataObject($data)));
        foreach (['store_id' => 4, 'status' => 2, 'visibility' => 1, 'website_ids' => [9]] as $field => $value) {
            self::assertFalse($access->allows(new DataObject([$field => $value] + $data)));
        }
    }
}
