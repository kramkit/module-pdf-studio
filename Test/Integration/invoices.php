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
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Model\Order\Invoice;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    throw new RuntimeException('Run the invoice fixture on a disposable developer installation.');
}
$state->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));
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
    'email_address' => $demo['seller']['email'], 'iban' => $demo['iban'], 'methods' => 'banktransfer=30',
    'due_days' => '30', 'date_field' => 'service_date', 'reference_field' => '', 'zero_category' => 'Z'
] + $demo['seller'];
foreach ($options as $key => $value) {
    $config->setValue('kramkit_pdf/invoice/' . $key, $value, 'store', $storeId);
}
$settings = new Settings($config);
$service = $om->create(Service::class, ['settings' => $settings]);
$profile = $om->get(Schema::class)->defaults('invoice');
$profile['watermark'] = 'SAMPLE';
$profile['show_logo'] = false;
$profile['show_totals'] = $profile['show_billing'] = false;
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection('sales');
$table = static fn(string $name) => $resource->getTableName('sales_' . $name);
$insert = static function (string $name, array $fields) use ($db, $table): int {
    $db->insert($table($name), $fields);
    return (int)$db->lastInsertId($table($name));
};
$number = 'TEST-' . bin2hex(random_bytes(6));
$db->beginTransaction();
try {
    $common = [
        'increment_id' => $number, 'store_id' => $storeId, 'order_currency_code' => 'EUR',
        'base_currency_code' => 'EUR', 'subtotal' => '20.00', 'discount_amount' => '-2.00',
        'tax_amount' => '4.60', 'grand_total' => '27.60', 'shipping_amount' => '5.00',
        'shipping_tax_amount' => '1.00', 'created_at' => '2026-03-20 12:00:00'
    ];
    $orderId = $insert('order', $common + [
        'customer_email' => 'buyer@example.net', 'shipping_description' => 'Express', 'status' => 'processing'
    ]);
    $address = $insert('order_address', [
        'parent_id' => $orderId, 'firstname' => 'Zoë', 'lastname' => 'Müller', 'address_type' => 'billing',
        'street' => 'Am Markt 1', 'city' => 'Berlin', 'postcode' => '10115', 'country_id' => 'DE'
    ]);
    $db->update($table('order'), ['billing_address_id' => $address], ['entity_id = ?' => $orderId]);
    $insert('order_payment', ['parent_id' => $orderId, 'method' => 'banktransfer', 'po_number' => 'TEST-PO']);
    $line = [
        'name' => 'Tea & Café', 'sku' => 'AB-12', 'row_total' => '20.00',
        'discount_amount' => '2.00', 'tax_amount' => '3.60', 'price' => '10.00'
    ];
    $itemId = $insert('order_item', $line + [
        'order_id' => $orderId, 'product_type' => 'simple', 'qty_ordered' => 3, 'tax_percent' => 20
    ]);
    $taxId = $insert('order_tax', [
        'order_id' => $orderId, 'code' => 'VAT20', 'title' => 'VAT', 'percent' => 20,
        'priority' => 1, 'position' => 1, 'process' => 1, 'amount' => '4.60', 'base_amount' => '4.60'
    ]);
    foreach (['product' => '3.60', 'shipping' => '1.00'] as $type => $amount) {
        $insert('order_tax_item', [
            'tax_id' => $taxId, 'tax_percent' => 20, 'taxable_item_type' => $type,
            'item_id' => $type === 'product' ? $itemId : null,
            'amount' => $amount, 'base_amount' => $amount, 'real_amount' => $amount, 'real_base_amount' => $amount
        ]);
    }
    $id = $insert('invoice', $common + [
        'order_id' => $orderId, 'billing_address_id' => $address, 'state' => Invoice::STATE_OPEN
    ]);
    $insert('invoice_item', $line + ['parent_id' => $id, 'order_item_id' => $itemId, 'qty' => 2]);
    $invoice = $om->get(InvoiceRepositoryInterface::class)->get($id);
    $invoice->setData('service_date', '2026-03-19');
    $check($settings->invoice('account', 'facturx', $storeId) && !$settings->invoice('email', 'facturx', $storeId)
        && !$settings->invoice('account', 'xrechnung', $storeId), 'independent electronic delivery');
    $summary = $service->inspect($invoice);
    $check(array_column($summary['checks'], 'status') === ['ready', 'ready', 'ready']
        && $summary['amounts'][4]['value'] === '27.60', 'invoice preflight agrees with the persisted balance');
    $xml = $service->export('xrechnung', $invoice, $profile);
    $check($service->checkSize('xrechnung', $invoice) === strlen($xml),
        'a check without output validates the full document without invoking issuance');
    $check(str_contains($xml, 'xrechnung_3.0') && str_contains($xml, 'TEST-PO')
        && str_contains($xml, '20260319') && str_contains($xml, 'Tea &amp; Café'), 'persisted buyer, lines and references');
    $check(str_contains($xml, 'DuePayableAmount>27.60<') && str_contains($xml, 'LineTotalAmount>18.00<')
        && str_contains($xml, 'LineTotalAmount>5.00<') && str_contains($xml, 'CalculatedAmount>4.60<'),
        'partial quantity, discount, shipping and recorded VAT');
    $hybrid = $service->export('facturx', $invoice, $profile);
    $check(str_contains($hybrid, 'factur-x.xml') && str_contains($hybrid, '<pdfaid:part>3</pdfaid:part>'),
        'hybrid invoice with merchant profile');
    $invoice->setState(Invoice::STATE_PAID);
    $paid = $service->export('facturx_xml', $invoice);
    $check(str_contains($paid, 'DuePayableAmount>0.00<') && str_contains($paid, 'TotalPrepaidAmount>27.60<'),
        'paid invoice has no outstanding balance');
    $invoice->setGrandTotal('28.00');
    try {
        $service->export('xrechnung', $invoice);
        throw new RuntimeException('Unreconciled invoice was accepted.');
    } catch (LocalizedException $error) {
        $check(str_contains($error->getMessage(), 'grand total'), 'unmapped adjustment blocks delivery');
    }
    $check($initial === $stores->getStore()->getId(), 'store restored on success and failure');
} finally {
    $db->rollBack();
}
foreach (['invoice', 'order'] as $entity) {
    $check(!$db->fetchOne($db->select()->from($table($entity), 'entity_id')->where('increment_id = ?', $number)),
        $entity . ' fixture rolled back');
}
