<?php
declare(strict_types=1);

use KramKit\PdfStudio\Model\Invoice\Example;
use KramKit\PdfStudio\Model\Invoice\Service;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Settings;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    throw new RuntimeException('Run the credit memo fixture on a disposable developer installation.');
}
$area = in_array('--cron', $argv, true) ? Area::AREA_CRONTAB : Area::AREA_ADMINHTML;
$state->setAreaCode($area);
$om->configure($om->get(ConfigLoaderInterface::class)->load($area));
$check = static function (bool $valid, string $test): void {
    if (!$valid) {
        throw new RuntimeException('Failed ' . $test);
    }
    echo 'PASS ' . $test . PHP_EOL;
};
$stores = $om->get(StoreManagerInterface::class);
$storeId = (int)$stores->getDefaultStoreView()->getId();
$initial = $stores->getStore()->getId();
$config = $om->create(MutableScopeConfigInterface::class);
$config->setValue('kramkit_pdf/delivery/enabled', '1', 'store', $storeId);
$demo = Example::data();
$options = [
    'admin' => 'facturx,facturx_xml,xrechnung', 'account' => 'facturx', 'email' => 'xrechnung',
    'credits' => '1', 'credits_account' => '1', 'credits_email' => '0',
    'email_address' => $demo['seller']['email'], 'reference_field' => '', 'zero_category' => 'Z'
] + $demo['seller'];
foreach ($options as $key => $value) {
    $config->setValue('kramkit_pdf/invoice/' . $key, $value, 'store', $storeId);
}
$settings = new Settings($config);
$service = $om->create(Service::class, ['settings' => $settings]);
$profile = $om->get(Schema::class)->defaults('creditmemo');
$profile['show_logo'] = $profile['show_totals'] = $profile['show_billing'] = false;
$profile['title'] = 'Merchant refund';
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection('sales');
if ($db !== $resource->getConnection()) {
    throw new RuntimeException('Run the fixture with sales and export history in the same transaction.');
}
$table = static fn(string $name) => $resource->getTableName('sales_' . $name);
$insert = static function (string $name, array $fields) use ($db, $table): int {
    $db->insert($table($name), $fields);
    return (int)$db->lastInsertId($table($name));
};
$number = 'TEST-' . bin2hex(random_bytes(6));
$db->beginTransaction();
try {
    $identity = ['store_id' => $storeId, 'order_currency_code' => 'EUR', 'base_currency_code' => 'EUR'];
    $original = [
        'subtotal' => '40.00', 'discount_amount' => '-4.00', 'tax_amount' => '6.60',
        'grand_total' => '52.60', 'shipping_amount' => '10.00', 'shipping_tax_amount' => '1.60',
        'created_at' => '2026-03-20 12:00:00'
    ] + $identity;
    $orderId = $insert('order', $original + [
        'increment_id' => $number, 'customer_email' => 'buyer@example.net', 'shipping_description' => 'Express',
        'shipping_discount_amount' => '2.00', 'status' => 'closed'
    ]);
    $address = $insert('order_address', [
        'parent_id' => $orderId, 'firstname' => 'Zoë', 'lastname' => 'Müller', 'address_type' => 'billing',
        'street' => 'Am Markt 1', 'city' => 'Berlin', 'postcode' => '10115', 'country_id' => 'DE'
    ]);
    $db->update($table('order'), ['billing_address_id' => $address], ['entity_id = ?' => $orderId]);
    $insert('order_payment', ['parent_id' => $orderId, 'method' => 'banktransfer', 'po_number' => 'TEST-PO']);
    $invoice = $insert('invoice', $original + [
        'increment_id' => $number . '-INV', 'order_id' => $orderId, 'billing_address_id' => $address,
        'state' => Invoice::STATE_PAID
    ]);
    $credit = $insert('creditmemo', [
        'increment_id' => $number . '-CM', 'order_id' => $orderId, 'invoice_id' => $invoice,
        'billing_address_id' => $address, 'state' => Creditmemo::STATE_REFUNDED, 'created_at' => '2026-03-22 12:00:00',
        'subtotal' => '20.00', 'discount_amount' => '-2.00', 'tax_amount' => '3.30',
        'grand_total' => '26.30', 'shipping_amount' => '5.00', 'shipping_tax_amount' => '0.80'
    ] + $identity);
    $lines = [
        [20, 'Tea & Café', 'AB-12', '2.00', '3.60', '1.00', '1.80'],
        [7, 'Grüne Karte', 'CD-34', '0.00', '1.40', '0.00', '0.70']
    ];
    foreach ($lines as [$rate, $name, $sku, $discount, $tax, $refundedDiscount, $refundedTax]) {
        $product = ['name' => $name, 'sku' => $sku, 'price' => '10.00'];
        $invoiced = ['row_total' => '20.00', 'discount_amount' => $discount, 'tax_amount' => $tax] + $product;
        $item = $insert('order_item', $invoiced + [
            'order_id' => $orderId, 'product_type' => 'simple', 'qty_ordered' => 3, 'tax_percent' => $rate
        ]);
        $insert('invoice_item', $invoiced + ['parent_id' => $invoice, 'order_item_id' => $item, 'qty' => 2]);
        $insert('creditmemo_item', [
            'parent_id' => $credit, 'order_item_id' => $item, 'qty' => 1,
            'row_total' => '10.00', 'discount_amount' => $refundedDiscount, 'tax_amount' => $refundedTax
        ] + $product);
    }
    $taxId = $insert('order_tax', [
        'order_id' => $orderId, 'code' => 'VAT20', 'title' => 'VAT', 'percent' => 20,
        'priority' => 1, 'position' => 1, 'process' => 1, 'amount' => '5.20', 'base_amount' => '5.20'
    ]);
    $insert('order_tax_item', [
        'tax_id' => $taxId, 'tax_percent' => 20, 'taxable_item_type' => 'shipping',
        'amount' => '1.60', 'base_amount' => '1.60', 'real_amount' => '1.60', 'real_base_amount' => '1.60'
    ]);
    $giftTable = $resource->getTableName('gift_message');
    $giftIds = [];
    foreach (['Congratulations, Zoë!', 'Notebook for André.'] as $body) {
        $db->insert($giftTable, ['sender' => 'Lou', 'recipient' => 'Alex', 'message' => $body]);
        $giftIds[] = (int)$db->lastInsertId($giftTable);
    }
    $db->update($table('order'), ['gift_message_id' => $giftIds[0]], ['entity_id = ?' => $orderId]);
    $db->update($table('order_item'), ['gift_message_id' => $giftIds[1]], ['item_id = ?' => $item]);
    $repo = $om->get(CreditmemoRepositoryInterface::class);
    $memo = $repo->get($credit);
    $salesData = $om->get(\KramKit\PdfStudio\Model\Data\SalesData::class);
    $giftProfile = $om->get(Schema::class)->validate(['type' => 'gift', 'show_gift_message' => true]);
    $gift = $salesData->build('gift', $memo->getOrder(), $giftProfile);
    $check(str_contains($gift['gift_message'], 'Congratulations, Zoë!')
        && count(array_filter(array_column($gift['items'], 'gift_message'))) === 1
        && str_contains(implode('', array_column($gift['items'], 'gift_message')), 'Notebook for André.')
        && !array_filter(array_column($gift['items'], 'price')), 'linked gift messages without item prices');
    $giftProfile['show_gift_message'] = false;
    $private = $salesData->build('gift', $memo->getOrder(), $giftProfile);
    $check(!isset($private['gift_message']) && !array_column($private['items'], 'gift_message'), 'gift messages opt in per profile');
    $design = $om->get(Schema::class)->validate([
        'type' => 'creditmemo', 'tax_display' => 'both', 'tax_breakdown' => true,
        'tax_customer_vat' => true, 'tax_seller_vat' => true,
        'data_fields' => [
            ['source' => 'document', 'code' => 'number', 'slot' => 'details'],
            ['source' => 'item', 'code' => 'product_type', 'slot' => 'column'],
            ['source' => 'order', 'code' => 'purchase_order', 'slot' => 'details']
        ]
    ]);
    $refund = $om->get(\KramKit\PdfStudio\Model\Data\SalesData::class)->build('creditmemo', $memo, $design);
    $sums = array_column($refund['totals'], 'value', 'label');
    $check(isset($sums['Tax (7%)'], $sums['Tax (20%)'])
        && preg_replace('/\D/', '', $sums['Tax (7%)']) === '070'
        && preg_replace('/\D/', '', $sums['Tax (20%)']) === '260', 'tax groups include the refunded shipping tax');
    $check($refund['field_values']['document.number']['value'] === $number . '-CM'
        && $refund['field_values']['order.purchase_order']['value'] === 'TEST-PO'
        && $refund['items'][0]['field_values']['item.product_type']['value'] === 'simple',
        'selected fields use the credit memo and its original order items');
    $check($settings->invoice('account', 'facturx', $storeId, 'creditmemo')
        && !$settings->invoice('email', 'xrechnung', $storeId, 'creditmemo')
        && $settings->invoice('email', 'xrechnung', $storeId), 'separate credit note delivery switches');

    $xml = $service->export('xrechnung', $memo, $profile);
    $dom = new DOMDocument();
    $check($dom->loadXML($xml, LIBXML_NONET), 'persisted credit note is well-formed XML');
    $path = new DOMXPath($dom);
    foreach (['rsm', 'ram', 'qdt'] as $prefix) {
        $path->registerNamespace($prefix, $dom->documentElement->lookupNamespaceURI($prefix));
    }
    $value = static fn(string $query): string => $path->evaluate('string(' . $query . ')');
    $check($value('//rsm:ExchangedDocument/ram:TypeCode') === '381'
        && $value('//ram:InvoiceReferencedDocument/ram:IssuerAssignedID') === $number . '-INV'
        && $value('//ram:InvoiceReferencedDocument//qdt:DateTimeString[@format="102"]') === '20260320',
        'credit note references the saved original invoice and its issue date');
    $check($path->query('//ram:BilledQuantity[text()="1"]')->length === 3
        && $value('//ram:SpecifiedTradeProduct[ram:SellerAssignedID="AB-12"]/ram:Name') === 'Tea & Café'
        && $value('//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax[ram:RateApplicablePercent="7"]/ram:CalculatedAmount') === '0.70'
        && $value('//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax[ram:RateApplicablePercent="20"]/ram:CalculatedAmount') === '2.60',
        'partial quantity, mixed VAT, credited discount and pro rata shipping use recorded amounts');
    $check($value('//ram:GrandTotalAmount') === '26.30' && $value('//ram:TotalPrepaidAmount') === '26.30'
        && $value('//ram:DuePayableAmount') === '0.00' && $path->query('//ram:IBANID')->length === 0,
        'credit note reports refund without billing the customer');
    $summary = $service->inspect($memo);
    $check(array_column($summary['checks'], 'status') === ['ready', 'ready', 'ready']
        && $summary['amounts'][2]['value'] === '26.30', 'credit note preflight agrees with the recorded refund');
    $hybrid = $service->export('facturx', $memo, $profile);
    $check(str_contains($hybrid, '<pdfaid:part>3</pdfaid:part>')
        && str_contains($hybrid, gzcompress($service->export('facturx_xml', $memo, $profile)))
        && $service->filename('facturx', $memo) === 'facturx-credit-note-' . $number . '-CM.pdf',
        'credit note PDF embeds the same Factur-X XML and uses a distinct filename');

    $config->setValue('kramkit_pdf/invoice/date_field', 'actual_supply_date', 'store', $storeId);
    $memo->getInvoice()->setData('actual_supply_date', '2026-03-19');
    $check(str_contains($service->export('xrechnung', $memo, $profile), '>20260319<'),
        'credit note uses the configured supply date from its original invoice');
    $config->setValue('kramkit_pdf/invoice/date_field', '', 'store', $storeId);

    $shipping = $repo->get($insert('creditmemo', [
        'increment_id' => $number . '-SHIP', 'order_id' => $orderId, 'invoice_id' => $invoice,
        'billing_address_id' => $address, 'state' => Creditmemo::STATE_REFUNDED, 'created_at' => '2026-03-22 12:00:00',
        'subtotal' => '0.00', 'discount_amount' => '-1.00', 'tax_amount' => '0.80',
        'grand_total' => '4.80', 'shipping_amount' => '5.00', 'shipping_tax_amount' => '0.80'
    ] + $identity));
    $shippingXml = $service->export('xrechnung', $shipping, $profile);
    $check(str_contains($shippingXml, 'Refunded shipping') && str_contains($shippingXml, 'GrandTotalAmount>4.80<'),
        'shipping-only refund can be exported');

    if (in_array('--jobs', $argv, true)) {
        require __DIR__ . '/jobs.php';
    }

    foreach ([
        'state' => [Creditmemo::STATE_CANCELED, 'Only saved, refunded'],
        'invoice_id' => [null, 'valid original invoice'],
        'adjustment_positive' => ['1.00', 'manual refund adjustments'],
        'grand_total' => ['26.32', 'grand total']
    ] as $field => [$invalid, $message]) {
        $originalValue = $memo->getData($field);
        $memo->setData($field, $invalid);
        try {
            $service->export('xrechnung', $memo, $profile);
            throw new RuntimeException('Invalid credit memo was accepted.');
        } catch (LocalizedException $error) {
            $check(str_contains($error->getMessage(), $message), 'credit note rejects invalid ' . $field);
        } finally {
            $memo->setData($field, $originalValue);
        }
    }
    $check($initial === $stores->getStore()->getId(), 'store restored on success and failure');
} finally {
    $db->rollBack();
}
$check(!$db->fetchOne($db->select()->from($giftTable, 'gift_message_id')->where('gift_message_id IN (?)', $giftIds)),
    'gift message fixtures rolled back');
foreach (['creditmemo', 'invoice', 'order'] as $entity) {
    $check(!$db->fetchOne($db->select()->from($table($entity), 'entity_id')->where('increment_id LIKE ?', $number . '%')),
        $entity . ' fixture rolled back');
}
