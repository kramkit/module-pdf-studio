<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Data;

use KramKit\PdfStudio\Model\Data\ProductDetails;
use KramKit\PdfStudio\Model\Data\SalesData;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Model/Data/Totals.php';
require_once __DIR__ . '/../../Model/Profile/Schema.php';
require_once __DIR__ . '/../../Model/Data/ProductDetails.php';
require_once __DIR__ . '/../../Model/Data/SalesData.php';

final class SalesDataTest extends TestCase
{
    public function testPickFiltersDummyAndShowsVariationWithoutPrices(): void
    {
        $parent = $this->createMock(Item::class);
        $parent->method('getData')->willReturnCallback(static fn ($key) => [
            'name' => 'Shirt', 'sku' => 'SHIRT', 'qty_ordered' => 3,
        ][$key] ?? null);
        $parent->method('isDummy')->with(true)->willReturn(false);
        $parent->method('getQtyToShip')->willReturn(2);
        $parent->method('getProductOptions')->willReturn([
            'attributes_info' => [['label' => 'Size', 'value' => 'Large']],
            'options' => [['label' => 'Price', 'value' => '$20']],
        ]);
        $child = $this->createMock(Item::class);
        $child->method('isDummy')->with(true)->willReturn(true);
        $order = $this->createStub(Order::class);
        $order->method('getAllItems')->willReturn([$parent, $child]);
        $order->method('getBillingAddress')->willReturn(null);
        $order->method('getShippingAddress')->willReturn(null);
        $order->method('getPayment')->willReturn(null);
        $builder = new SalesData(
            $this->createStub(ProductRepositoryInterface::class),
            $this->createStub(ProductDetails::class),
            $this->createStub(PriceCurrencyInterface::class),
            $this->createStub(TimezoneInterface::class),
            $this->createStub(\KramKit\PdfStudio\Model\Data\Totals::class),
            $this->createStub(\KramKit\PdfStudio\Model\Data\GiftNotes::class),
            $this->createStub(\KramKit\PdfStudio\Model\Data\Connections::class)
        );
        $data = $builder->build('pick', $order, ['show_options' => true]);
        self::assertCount(1, $data['items']);
        self::assertSame('2', $data['items'][0]['qty']);
        self::assertSame('Size: Large', $data['items'][0]['options']);
        self::assertSame('', $data['items'][0]['price']);
        self::assertSame([], $data['totals']);
    }
}
