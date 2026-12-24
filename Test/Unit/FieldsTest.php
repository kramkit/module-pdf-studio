<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Data\Fields;
use KramKit\PdfStudio\Model\Data\Totals;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order\Pdf\Config;
use Magento\Sales\Model\Order\Pdf\Total\Factory;
use Magento\Tax\Api\Data\OrderTaxDetailsInterface;
use Magento\Tax\Api\OrderTaxManagementInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FieldsTest extends TestCase
{
    public static function deniedFields(): array
    {
        return [
            'customer email' => ['invoice', 'customer', 'email', 'details'],
            'billing details on gift' => ['gift', 'customer', 'company', 'details'],
            'sales lookup on catalog' => ['catalog', 'order', 'status', 'details'],
            'financial product field' => ['product', 'product', 'supplier_cost', 'item'],
            'unsafe method path' => ['invoice', 'order', 'getPayment', 'details'],
            'ineligible placement' => ['invoice', 'product', 'manufacturer', 'totals'],
            'shipping VAT on packing slip' => ['packing', 'shipping', 'vat_id', 'details']
        ];
    }

    #[DataProvider('deniedFields')]
    public function testProfileRejectsUnavailableFields(string $type, string $source, string $code, string $slot): void
    {
        $this->expectException(LocalizedException::class);
        Fields::validate(['type' => $type, 'data_fields' => [compact('source', 'code', 'slot')]]);
    }

    public function testAdditionalFieldsUseProfileOrderAndEscapeLabelsAndValues(): void
    {
        $profile = [
            'type' => 'invoice',
            'data_fields' => [
                ['source' => 'product', 'code' => 'colour', 'label' => '<Finish>', 'slot' => 'item'],
                ['source' => 'item', 'code' => 'weight', 'slot' => 'item'],
                ['source' => 'document', 'code' => 'number', 'slot' => 'details']
            ],
            'tax_note' => "Tax detail\n<review>", 'tax_note_when' => 'untaxed', 'tax_customer_vat' => true
        ];
        $profile = array_replace($profile, Fields::validate($profile));
        $item = Fields::item($profile, ['field_values' => [
            'item.weight' => ['label' => 'Item weight', 'value' => '0.5'],
            'product.colour' => ['label' => 'Colour', 'value' => 'Green & <copper>']
        ]]);
        self::assertStringContainsString('&lt;Finish&gt;</strong>: Green &amp; &lt;copper&gt;', $item);
        self::assertLessThan(strpos($item, 'Item weight'), strpos($item, 'Finish'));
        $data = ['customer_vat' => 'DE1234', 'has_tax' => false, 'tax_recorded' => true, 'field_values' => [
            'document.number' => ['label' => 'Document number', 'value' => '102']
        ]];
        self::assertStringContainsString('DE1234', Fields::markup($profile, $data, 'details'));
        self::assertStringContainsString('&lt;review&gt;', Fields::markup($profile, $data, 'totals'));
        self::assertSame('', Fields::markup($profile, array_replace($data, ['has_tax' => true]), 'totals'));
        self::assertSame('', Fields::markup($profile, array_replace($data, ['tax_recorded' => false]), 'totals'));
        self::assertSame('', Fields::markup($profile, $data + ['issuer' => 'Electronic seller'], 'details'));
    }

    public function testProductOptionsUseStoreLabelsAndHideNonPublicAttributes(): void
    {
        $attribute = new class extends DataObject {
            public function usesSource(): bool
            {
                return true;
            }

            public function getSource(): object
            {
                return $this;
            }

            public function getOptionText(mixed $raw): array
            {
                return $raw === '3,8' && $this->getStoreId() === 4 ? ['Grün', 'Öl & Wachs'] : [];
            }

            public function getStoreLabel(int $store): string
            {
                return $store === 4 ? 'Oberfläche' : 'Finish';
            }
        };
        $attribute->setData(['frontend_input' => 'multiselect', 'is_visible_on_front' => 1, 'store_id' => 2]);
        $product = new class($attribute) extends DataObject {
            public function __construct(private DataObject $attribute)
            {
                parent::__construct(['store_id' => 4, 'finish' => '3,8']);
            }

            public function getResource(): object
            {
                return $this;
            }

            public function getAttribute(string $code): ?object
            {
                return $code === 'finish' ? $this->attribute : null;
            }
        };
        self::assertSame(['label' => 'Oberfläche', 'value' => 'Grün, Öl & Wachs'], Fields::productValue($product, 'finish'));
        self::assertSame(2, $attribute->getStoreId());
        $attribute->setIsVisibleOnFront(0);
        self::assertSame([], Fields::productValue($product, 'finish'));
    }

    public function testTaxShowsRecordedInclusiveAmountsAndOnlyAReconciledBreakdown(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getTotals')->willReturn([
            ['source_field' => 'subtotal', 'title' => 'Subtotal', 'sort_order' => 100],
            ['source_field' => 'tax_amount', 'title' => 'Tax', 'sort_order' => 300],
            ['source_field' => 'shipping_amount', 'title' => 'Shipping', 'sort_order' => 400],
            ['source_field' => 'grand_total', 'title' => 'Grand total', 'sort_order' => 700]
        ]);
        $taxes = $this->createStub(OrderTaxManagementInterface::class);
        $record = $this->createStub(OrderTaxDetailsInterface::class);
        $record->method('getItems')->willReturn([]);
        $taxes->method('getOrderTaxDetails')->willReturn($record);
        $order = new class extends DataObject {
            public function getAllItems(): array
            {
                return $this->getData('items');
            }
        };
        $makeItem = static fn(array $data) => new class($data) extends DataObject {
            public function isDummy(): bool
            {
                return false;
            }
        };
        $order->setData([
            'id' => 1, 'subtotal' => '30.00', 'subtotal_incl_tax' => '35.40',
            'tax_amount' => '5.40', 'grand_total' => '35.40', 'items' => [
                $makeItem(['id' => 1, 'tax_percent' => '20.00', 'tax_amount' => '4.00']),
                $makeItem(['id' => 2, 'tax_percent' => '7.00', 'tax_amount' => '1.40'])
            ]
        ]);
        $profile = ['type' => 'invoice', 'tax_display' => 'both', 'tax_breakdown' => true,
            'columns' => ['name', 'total_incl', 'price']];
        $format = static fn($value) => number_format((float)$value, 2);
        $builder = new Totals($config, $this->createStub(Factory::class), $taxes);
        $rows = $builder->build($order, $order, $format, $profile);
        self::assertSame(['name', 'total', 'total_incl', 'price', 'price_incl'], Fields::columns($profile));
        self::assertSame(['Subtotal excl. tax', 'Subtotal incl. tax', 'Tax (7%)', 'Tax (20%)', 'Grand total'], array_column($rows, 'label'));
        self::assertSame(['30.00', '35.40', '1.40', '4.00', '35.40'], array_column($rows, 'value'));
        $order->setTaxAmount('5.41');
        $rows = $builder->build($order, $order, $format, $profile);
        self::assertSame(['Subtotal excl. tax', 'Subtotal incl. tax', 'Tax', 'Grand total'], array_column($rows, 'label'));
        self::assertSame('5.41', $rows[2]['value']);
    }
}
