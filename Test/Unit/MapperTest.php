<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Invoice\Mapper;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Tax\Api\Data\OrderTaxDetailsAppliedTaxInterface;
use Magento\Tax\Api\Data\OrderTaxDetailsInterface;
use Magento\Tax\Api\Data\OrderTaxDetailsItemInterface;
use Magento\Tax\Api\OrderTaxManagementInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once __DIR__ . '/../../Model/Invoice/Amounts.php';
require_once __DIR__ . '/../../Model/Invoice/Mapper.php';

#[AllowMockObjectsWithoutExpectations]
final class MapperTest extends TestCase
{
    public function testPaidPartialInvoiceWithGrossDiscountAndTwoRatesUsesRecordedCurrency(): void
    {
        $first = $this->item(1, '19.0000', [
            'qty' => '1.2500',
            'row_total' => '100.0000',
            'discount_amount' => '12.0000',
            'discount_tax_compensation_amount' => '2.0000',
            'tax_amount' => '17.1000'
        ]);
        $second = $this->item(2, '7.0000', ['row_total' => '25.0000', 'tax_amount' => '1.7500']);
        $invoice = $this->invoice([$first, $second], [
            'state' => Invoice::STATE_PAID,
            'subtotal' => '125.0000',
            'discount_amount' => '-14.0000',
            'discount_tax_compensation_amount' => '2.0000',
            'shipping_amount' => '10.0000',
            'shipping_tax_amount' => '1.5800',
            'shipping_discount_tax_compensation_amount' => '0.3200',
            'tax_amount' => '20.4300',
            'grand_total' => '143.7500'
        ]);
        $invoice->getOrder()->setShippingDiscountAmount('2.0000');
        $data = $this->mapper([1 => ['19.0000'], 2 => ['7.0000'], 'shipping' => ['19.0000']])
            ->map($invoice, ['due_days' => 14, 'reference_field' => 'external_buyer_reference']);

        self::assertSame('I-409', $data['number']);
        self::assertSame('2026-03-21', $data['date']);
        self::assertSame('2026-04-04', $data['due_date']);
        self::assertSame('CHF', $data['currency']);
        self::assertSame('O-209', $data['order_number']);
        self::assertSame('BUY-47', $data['buyer_reference']);
        self::assertSame('Éditions Müller', $data['buyer']['name']);
        self::assertSame("Rosenweg 5\nGebäude B", $data['buyer']['street']);
        self::assertSame('buyer@example.org', $data['buyer']['email']);
        self::assertSame(['1.25', '1', '1'], array_column($data['lines'], 'qty'));
        self::assertSame(['72', '25', '8.32'], array_column($data['lines'], 'price'));
        self::assertSame(['90.00', '25.00', '8.32'], array_column($data['lines'], 'net'));
        self::assertSame(['17.10', '1.75', '1.58'], array_column($data['lines'], 'tax'));
        self::assertSame(['98.32', '25.00'], array_column($data['taxes'], 'net'));
        self::assertSame(['18.68', '1.75'], array_column($data['taxes'], 'tax'));
        self::assertSame(['123.32', '20.43', '143.75', '143.75', '0.00'], [
            $data['net'], $data['tax'], $data['gross'], $data['paid'], $data['due']
        ]);
    }

    public function testZeroRatedFractionalCentsAreAllocatedWithoutChangingRecordedGross(): void
    {
        $first = $this->item(1, '0', ['row_total' => '6.0050', 'qty' => '0.7500']);
        $second = $this->item(2, '0', ['row_total' => '6.0050']);
        $invoice = $this->invoice([$first, $second], [
            'subtotal' => '12.0100', 'tax_amount' => null, 'grand_total' => '12.0100'
        ]);
        $data = $this->mapper()->map($invoice, ['zero_category' => 'Z', 'buyer_reference' => 'OVERRIDE-11']);

        self::assertSame('OVERRIDE-11', $data['buyer_reference']);
        self::assertSame(['6.01', '6.00'], array_column($data['lines'], 'net'));
        self::assertSame('8.01333333', $data['lines'][0]['price']);
        self::assertSame(['category' => 'Z', 'rate' => '0', 'net' => '12.01', 'tax' => '0.00', 'reason' => ''], $data['taxes'][0]);
        self::assertSame('0.00', $data['paid']);
        self::assertSame('12.01', $data['due']);
    }

    public function testStoredUnitsAndZeroRateTreatmentApplyPerOrderItem(): void
    {
        $a = $this->item(1, '0', ['row_total' => '4.0000']);
        $b = $this->item(2, '0', ['row_total' => '6.0000']);
        $a->getOrderItem()->addData(['kkpdf_unit' => 'KGM', 'kkpdf_vat_category' => 'Z']);
        $b->getOrderItem()->addData([
            'kkpdf_unit' => 'HUR', 'kkpdf_vat_category' => 'E', 'kkpdf_vat_reason' => 'Exempt supply'
        ]);
        $invoice = $this->invoice([$a, $b], ['tax_amount' => null, 'grand_total' => '10.0000']);
        $data = $this->mapper()->map($invoice, ['evidence' => '1']);
        self::assertSame(['KGM', 'HUR'], array_column($data['lines'], 'unit'));
        self::assertSame(['Z', 'E'], array_column($data['taxes'], 'category'));
        $a->getOrderItem()->unsetData('kkpdf_unit');
        $this->expectException(LocalizedException::class);
        $this->mapper()->map($invoice, ['evidence' => '1']);
    }

    public function testDynamicBundleUsesOnlyPricedChildAndExemptVatReason(): void
    {
        $parent = $this->item(1, null, ['name' => 'Bundle', 'row_total' => null]);
        $parent->getOrderItem()->setProductOptions(['product_calculations' => AbstractType::CALCULATE_CHILD]);
        $child = $this->item(2, '0', ['row_total' => '10.0000', 'qty' => '2.0000', 'name' => 'Service']);
        $child->getOrderItem()->setParentItem($parent->getOrderItem());
        $invoice = $this->invoice([$parent, $child], ['tax_amount' => null, 'grand_total' => '10.0000']);
        $data = $this->mapper()->map($invoice, ['zero_category' => 'E', 'exemption_reason' => 'Exempt supply']);

        self::assertSame('PO-82', $data['buyer_reference']);
        self::assertCount(1, $data['lines']);
        self::assertSame('Service', $data['lines'][0]['name']);
        self::assertSame('5', $data['lines'][0]['price']);
        self::assertSame('E', $data['taxes'][0]['category']);
        self::assertSame('Exempt supply', $data['taxes'][0]['reason']);
    }

    public function testReverseChargeUsesRecordedBuyerVatIdentifier(): void
    {
        $item = $this->item(1, '0', ['row_total' => '10.0000']);
        $invoice = $this->invoice([$item], ['tax_amount' => null, 'grand_total' => '10.0000']);
        $invoice->getOrder()->getBillingAddress()->setVatId('DE123456789');
        $data = $this->mapper()->map($invoice, [
            'zero_category' => 'AE',
            'exemption_reason' => 'Reverse charge',
            'reference_field' => 'absent_order_field'
        ]);

        self::assertSame('', $data['buyer_reference']);
        self::assertSame('DE123456789', $data['buyer']['vat_id']);
        self::assertSame('AE', $data['taxes'][0]['category']);
        self::assertSame('Reverse charge', $data['taxes'][0]['reason']);
    }

    public function testZeroShippingUsesTheConfiguredCategoryAlongsideTaxedGoods(): void
    {
        $invoice = $this->invoice([$this->item(1, '20')], [
            'shipping_amount' => '5.0000',
            'grand_total' => '17.0000'
        ]);
        $data = $this->mapper()->map($invoice, ['zero_category' => 'Z']);

        self::assertSame(['S', 'Z'], array_column($data['taxes'], 'category'));
        self::assertSame('5.00', $data['lines'][1]['net']);
        self::assertSame('0.00', $data['lines'][1]['tax']);
    }

    public function testRefusesQuantityWhenEightDecimalPlacesCannotPreserveLineCents(): void
    {
        $item = $this->item(1, '0', ['row_total' => '0.0100', 'qty' => '99999999.9999']);
        $item->getOrderItem()->setQtyOrdered('99999999.9999');
        $invoice = $this->invoice([$item], [
            'subtotal' => '0.0100', 'tax_amount' => null, 'grand_total' => '0.0100'
        ]);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('cannot be represented at the invoice net unit price');
        $this->mapper()->map($invoice, ['zero_category' => 'Z']);
    }

    #[DataProvider('invalidInvoices')]
    public function testRefusesUnsupportedInvoiceData(
        array $item,
        array $invoice,
        array $settings,
        array $rates,
        string $message
    ): void {
        $rate = array_key_exists('rate', $item) ? $item['rate'] : '20';
        $record = $this->invoice([$this->item(1, $rate, $item)], $invoice);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        $this->mapper($rates)->map($record, $settings);
    }

    public static function invalidInvoices(): array
    {
        return [
            'unknown order discount' => [
                [], ['discount_amount' => '-1.0000', 'grand_total' => '11.0000'], [], [], 'document discount'
            ],
            'unknown adjustment' => [[], ['grand_total' => '11.9900'], [], [], 'does not match the recorded lines'],
            'recorded VAT contradicts rate' => [
                ['tax_amount' => '1.9900'],
                ['tax_amount' => '1.9900', 'grand_total' => '11.9900'],
                [],
                [],
                'VAT at 20% does not reconcile'
            ],
            'two shipping rates' => [
                [],
                ['shipping_amount' => '5.0000', 'shipping_tax_amount' => '1.0000'],
                [],
                ['shipping' => ['5', '20']],
                'single recorded shipping rate'
            ],
            'missing shipping rate' => [
                [], ['shipping_amount' => '5.0000', 'shipping_tax_amount' => '1.0000'], [], [], 'single recorded shipping rate'
            ],
            'two product tax rates' => [
                [], [], [], [1 => ['10', '20']], 'single verifiable VAT rate'
            ],
            'missing product tax rate' => [['rate' => null], [], [], [], 'single verifiable VAT rate'],
            'unexpected applied product tax rate' => [
                [], [], [], [1 => ['19']], 'differs from the tax recorded'
            ],
            'undeclared zero rate' => [['rate' => '0', 'tax_amount' => null], [], [], [], 'configure a zero-rate VAT category'],
            'missing exemption reason' => [
                ['rate' => '0', 'tax_amount' => null], [], ['zero_category' => 'E'], [], 'VAT exemption or reverse-charge reason'
            ],
            'missing reverse-charge VAT identity' => [
                ['rate' => '0', 'tax_amount' => null],
                [],
                ['zero_category' => 'AE', 'exemption_reason' => 'Reverse charge'],
                [],
                'requires a VAT identifier'
            ],
            'canceled invoice' => [
                [], ['state' => Invoice::STATE_CANCELED], [], [], 'Only open or paid'
            ],
            'excessive quantity' => [
                ['qty' => '8.0000'], [], [], [], 'outside the original ordered quantity'
            ],
            'unreconciled subtotal' => [[], ['subtotal' => '10.01'], [], [], 'does not match the recorded line amounts'],
            'fixed product tax' => [
                ['weee_tax_applied_row_amount' => '1.0000'], [], [], [], 'fixed product taxes'
            ],
            'unmapped gift card tender' => [
                [], ['gift_cards_amount' => '1.0000'], [], [], 'gift card, store credit or reward amounts'
            ]
        ];
    }

    private function mapper(array $rates = []): Mapper
    {
        $items = [];
        foreach ($rates as $key => $percentages) {
            $applied = [];
            foreach ($percentages as $percentage) {
                $tax = $this->createStub(OrderTaxDetailsAppliedTaxInterface::class);
                $tax->method('getPercent')->willReturn($percentage);
                $applied[] = $tax;
            }
            $item = $this->createStub(OrderTaxDetailsItemInterface::class);
            $item->method('getType')->willReturn($key === 'shipping' ? 'shipping' : 'product');
            $item->method('getItemId')->willReturn($key === 'shipping' ? null : $key);
            $item->method('getAppliedTaxes')->willReturn($applied);
            $items[] = $item;
        }
        $details = $this->createStub(OrderTaxDetailsInterface::class);
        $details->method('getItems')->willReturn($items);
        $taxManagement = $this->createStub(OrderTaxManagementInterface::class);
        $taxManagement->method('getOrderTaxDetails')->willReturn($details);
        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('getConfigTimezone')->willReturn('Europe/Berlin');
        return new Mapper($taxManagement, $timezone);
    }

    private function invoice(array $items, array $data = []): Invoice
    {
        $address = (new ReflectionClass(Order\Address::class))->newInstanceWithoutConstructor();
        $address->setData([
            'company' => 'Éditions Müller',
            'street' => "Rosenweg 5\nGebäude B",
            'city' => 'Köln',
            'postcode' => '50667',
            'country_id' => 'DE'
        ]);
        $payment = (new ReflectionClass(Order\Payment::class))->newInstanceWithoutConstructor();
        $payment->setPoNumber('PO-82');
        $order = $this->createPartialMock(Order::class, ['getBillingAddress', 'getPayment']);
        $order->method('getBillingAddress')->willReturn($address);
        $order->method('getPayment')->willReturn($payment);
        $order->setId(209)->addData([
            'increment_id' => 'O-209',
            'store_id' => 1,
            'base_currency_code' => 'USD',
            'order_currency_code' => 'CHF',
            'customer_email' => 'buyer@example.org',
            'external_buyer_reference' => 'BUY-47',
            'shipping_description' => 'Postal delivery'
        ]);

        $invoice = $this->createPartialMock(Invoice::class, ['getAllItems']);
        $invoice->method('getAllItems')->willReturn($items);
        $invoice->setId(409)->setOrder($order)->addData($data + [
            'state' => Invoice::STATE_OPEN,
            'increment_id' => 'I-409',
            'order_currency_code' => 'CHF',
            'created_at' => '2026-03-20 23:40:00',
            'subtotal' => '10.0000',
            'tax_amount' => '2.0000',
            'grand_total' => '12.0000'
        ]);
        return $invoice;
    }

    private function item(int $id, ?string $rate, array $data = []): Invoice\Item
    {
        $orderItem = (new ReflectionClass(Order\Item::class))->newInstanceWithoutConstructor();
        $orderItem->setId($id)->addData(['order_id' => 209, 'qty_ordered' => '4.0000', 'tax_percent' => $rate]);
        $item = (new ReflectionClass(Invoice\Item::class))->newInstanceWithoutConstructor();
        $item->setOrderItem($orderItem)->addData($data + [
            'sku' => 'SR-' . $id,
            'name' => 'Equipment rental',
            'qty' => '1.0000',
            'row_total' => '10.0000',
            'tax_amount' => $rate === '0' || $rate === null ? null : '2.0000'
        ]);
        return $item;
    }
}
