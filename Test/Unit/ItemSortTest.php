<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Data\CatalogData;
use KramKit\PdfStudio\Model\Data\Connections;
use KramKit\PdfStudio\Model\Data\GiftNotes;
use KramKit\PdfStudio\Model\Data\ItemSort;
use KramKit\PdfStudio\Model\Data\ProductDetails;
use KramKit\PdfStudio\Model\Data\SalesData;
use KramKit\PdfStudio\Model\Data\Totals;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class ItemSortTest extends TestCase
{
    public function testNaturalSortIsStableAndKeepsEmptyValuesLast(): void
    {
        $rows = [
            ['id' => 1, 'sku' => 'Part10'], ['id' => 2, 'sku' => ''], ['id' => 3, 'sku' => 'Part2'],
            ['id' => 4, 'sku' => 'part2'], ['id' => 5, 'sku' => '  ']
        ];
        $profile = ['type' => 'invoice', 'sort' => 'sku'];
        self::assertSame([3, 4, 1, 2, 5], array_column(ItemSort::rows($rows, $profile), 'id'));
        self::assertSame([1, 3, 4, 2, 5], array_column(ItemSort::rows($rows, $profile + ['sort_direction' => 'desc']), 'id'));
        self::assertSame($rows, ItemSort::rows($rows, ['type' => 'invoice', 'sort' => 'original', 'sort_direction' => 'desc']));
    }

    public function testNumericSortUsesRawValuesForEveryEligibleSalesField(): void
    {
        $rows = [['id' => 'large'], ['id' => 'empty'], ['id' => 'negative'], ['id' => 'zero'], ['id' => 'large again']];
        $values = ['100.50', null, '-2.3', '0', 100.5];
        foreach (['qty', ...Schema::MONEY] as $sort) {
            $profile = ['type' => 'invoice', 'sort' => $sort];
            self::assertSame(
                ['negative', 'zero', 'large', 'large again', 'empty'],
                array_column(ItemSort::rows($rows, $profile, $values), 'id')
            );
            self::assertSame(
                ['large', 'large again', 'zero', 'negative', 'empty'],
                array_column(ItemSort::rows($rows, $profile + ['sort_direction' => 'desc'], $values), 'id')
            );
        }
        self::assertSame(['qty'], ItemSort::numericFields('gift'));
        self::assertSame(['price'], ItemSort::numericFields('catalog'));
        self::assertSame([], ItemSort::numericFields('terms'));
        self::assertSame($rows, ItemSort::rows($rows, ['type' => 'gift', 'sort' => 'price'], $values));
    }

    public function testSalesBuilderSortsRawChildAmountsAndOriginalTaxRate(): void
    {
        $prices = $this->createStub(PriceCurrencyInterface::class);
        $prices->method('format')->willReturn('€Localized');
        $builder = new SalesData(
            $this->createStub(ProductRepositoryInterface::class),
            $this->createStub(ProductDetails::class),
            $prices,
            $this->createStub(TimezoneInterface::class),
            $this->createStub(Totals::class),
            $this->createStub(GiftNotes::class),
            $this->createStub(Connections::class)
        );
        $items = [];
        foreach ([['A', '1', '100', 5], ['B', '9', null, null], ['C', '8', '20', 20]] as [$sku, $qty, $total, $rate]) {
            $original = new DataObject(['sku' => $sku, 'tax_percent' => $rate, 'row_total' => '50']);
            $items[] = new DataObject(['order_item' => $original, 'qty' => $qty, 'row_total' => $total]);
        }
        $invoice = new DataObject(['order' => new DataObject(), 'all_items' => $items]);
        $profile = ['show_totals' => false];
        $totals = $builder->build('invoice', $invoice, $profile + ['sort' => 'total'])['items'];
        self::assertSame(['C', 'A', 'B'], array_column($totals, 'sku'));
        self::assertSame(['€Localized', '€Localized', ''], array_column($totals, 'total'));
        self::assertEqualsCanonicalizing(
            ['name', 'sku', 'options', 'qty', 'image', 'attribute', ...Schema::MONEY],
            array_keys($totals[0])
        );
        $rates = $builder->build('invoice', $invoice, $profile + ['sort' => 'tax_rate', 'sort_direction' => 'desc'])['items'];
        self::assertSame(['C', 'A', 'B'], array_column($rates, 'sku'));
        $quantities = $builder->build('invoice', $invoice, $profile + ['sort' => 'qty', 'sort_direction' => 'desc'])['items'];
        self::assertSame(['B', 'C', 'A'], array_column($quantities, 'sku'));
    }

    public function testCatalogSortsSimpleProductPricesWithCompositePricesLast(): void
    {
        $currency = $this->createStub(PriceCurrencyInterface::class);
        $currency->method('format')->willReturn('€Localized');
        $details = $this->createStub(ProductDetails::class);
        $details->method('get')->willReturn([]);
        $store = $this->createStub(Store::class);
        $store->method('getBaseCurrencyCode')->willReturn('EUR');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $timezone = $this->createStub(TimezoneInterface::class);
        $builder = new CatalogData($currency, $details, $stores, $timezone);
        $products = [];
        foreach ([['kit', '0', true], ['large', '100', false], ['small', '9', false]] as [$sku, $price, $composite]) {
            $products[] = new class (['sku' => $sku, 'price' => $price, 'composite' => $composite]) extends DataObject {
                public function isComposite(): bool
                {
                    return (bool)$this->getData('composite');
                }
            };
        }
        $items = $builder->build('catalog', $products, ['sort' => 'price'], 1)['items'];
        self::assertSame(['small', 'large', 'kit'], array_column($items, 'sku'));
        self::assertSame(['€Localized', '€Localized', ''], array_column($items, 'price'));
        self::assertSame(['name', 'sku', 'price', 'options'], array_keys($items[0]));
    }

    public function testSampleKeepsDefaultOrderAndSupportsSortDirection(): void
    {
        $sample = new Sample();
        self::assertSame(['LN-207', 'BR-045', 'MP-103'], array_column($sample->data('invoice')['items'], 'sku'));
        self::assertSame(
            ['MP-103', 'BR-045', 'LN-207'],
            array_column($sample->data('invoice', ['sort' => 'price_incl'])['items'], 'sku')
        );
        self::assertSame(
            ['LN-207', 'BR-045', 'MP-103'],
            array_column($sample->data('invoice', ['sort' => 'price_incl', 'sort_direction' => 'desc'])['items'], 'sku')
        );
    }
}
