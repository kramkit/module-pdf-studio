<?php
declare(strict_types=1);

use KramKit\CheckoutFields\Model\Answers;
use KramKit\CheckoutFields\Model\Records;
use KramKit\PdfStudio\Model\Data\Connections;
use KramKit\PdfStudio\Model\Data\Ecosystem;
use KramKit\PdfStudio\Model\Data\EcosystemServices;
use KramKit\PdfStudio\Model\Data\Fields;
use KramKit\PdfStudio\Model\Data\SalesData;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\ShipmentTracking\Model\EventRecorder;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo as CreditmemoResource;
use Magento\Sales\Model\ResourceModel\Order\Invoice as InvoiceResource;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    throw new RuntimeException('Run the ecosystem fixture on a disposable developer installation.');
}
$state->setAreaCode(Area::AREA_ADMINHTML);
$moduleManager = $om->get(Manager::class);
$connections = [
    'checkout_fields' => 'KramKit_CheckoutFields', 'shipment_tracking' => 'KramKit_ShipmentTracking',
    'order_editor' => 'KramKit_OrderEditor', 'request_quote' => 'KramKit_RequestQuote',
    'gift_tender' => 'KramKit_GiftCards', 'eu_vat' => 'KramKit_EuVat'
];
foreach ($connections as $module) {
    if (!$moduleManager->isEnabled($module)) {
        throw new RuntimeException('Enable ' . $module . ' and apply its schema before running this fixture.');
    }
}

// All services read the same in-process overrides, including the companion's tracking services.
// Override only explicit fixture stores. Magento still resolves implicit and default scopes.
final class FixtureStoreConfig extends Config
{
    public array $stores = [];

    public function getValue($path = null, $scope = ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        if ($scope === ScopeInterface::SCOPE_STORE && is_numeric($scopeCode) && is_string($path)
            && isset($this->stores[$scopeCode][$path])) {
            return $this->stores[$scopeCode][$path];
        }
        return parent::getValue($path, $scope, $scopeCode);
    }
}
$om->configure(['preferences' => [ScopeConfigInterface::class => FixtureStoreConfig::class]]);
$config = $om->get(FixtureStoreConfig::class);
$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$storeId = (int)$store?->getId();
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection('sales');
if (!$storeId || $db !== $resource->getConnection()) {
    throw new RuntimeException('The ecosystem fixture requires a storefront and a shared sales database connection.');
}
$table = static fn(string $name): string => $resource->getTableName($name);
$insert = static function (string $name, array $values) use ($db, $table): int {
    $db->insert($table($name), $values);
    return (int)$db->lastInsertId($table($name));
};
$set = static function (string $path, string $value, int $scopeId) use ($config): void {
    $config->stores[$scopeId][$path] = $value;
};
$passed = [];
$check = static function (bool $valid, string $name) use (&$passed): void {
    if (!$valid) {
        throw new RuntimeException('Failed ' . $name);
    }
    $passed[] = $name;
};
$authorization = new class implements AuthorizationInterface {
    public bool $answers = false;

    public function isAllowed($resource, $privilege = null): bool
    {
        return $this->answers && $resource === 'KramKit_CheckoutFields::answers';
    }
};
$identity = new class implements UserContextInterface {
    public int $id = 0;
    public int $type = self::USER_TYPE_GUEST;

    public function getUserId(): int
    {
        return $this->id;
    }

    public function getUserType(): int
    {
        return $this->type;
    }
};

$suffix = bin2hex(random_bytes(5));
$orderNumber = 'PDF-' . $suffix;
$quoteId = random_int(1000000000, 2000000000);
$db->beginTransaction();
try {
    $otherStore = $insert('store', [
        'code' => 'pdf_' . $suffix, 'name' => 'PDF fixture store', 'website_id' => $store->getWebsiteId(),
        'group_id' => $store->getStoreGroupId(), 'is_active' => 1
    ]);
    foreach (array_keys($connections) as $connection) {
        $path = 'kramkit_pdf/connections/' . $connection;
        $set($path, '1', $storeId);
        $set($path, '0', $otherStore);
    }
    $set('kramkit_tracking/general/enabled', '1', $storeId);
    $set('kramkit_tracking/general/enabled', '1', $otherStore);
    $set('kramkit_tracking/general/email', '0', $storeId);
    $set('kramkit_pdf/delivery/enabled', '1', $storeId);
    $set('kramkit_pdf/archive/enabled', '0', $storeId);
    $set('general/locale/timezone', 'Pacific/Auckland', $storeId);
    $set('general/locale/timezone', 'UTC', $otherStore);

    $customerId = $insert('customer_entity', [
        'website_id' => $store->getWebsiteId(), 'store_id' => $storeId,
        'email' => $suffix . '@example.invalid', 'firstname' => 'Zoë', 'lastname' => 'Müller'
    ]);
    $orderData = [
        'state' => 'processing', 'status' => 'processing', 'order_currency_code' => 'EUR', 'base_currency_code' => 'EUR',
        'customer_id' => $customerId, 'customer_is_guest' => 0, 'created_at' => '2026-01-04 12:00:00',
        'kramkit_rfq_version' => 3, 'kramkit_gift_amount' => '99.00',
        'kramkit_vat_decision' => json_encode([
            'applied' => true, 'route' => 'union', 'note' => 'Café &amp; VAT', 'class_name' => 'Internal tax class'
        ], JSON_THROW_ON_ERROR)
    ];
    $orderId = $insert('sales_order', [
        'store_id' => $storeId, 'increment_id' => $orderNumber, 'kramkit_rfq_id' => $quoteId
    ] + $orderData);
    $otherOrderId = $insert('sales_order', [
        'store_id' => $otherStore, 'increment_id' => $orderNumber, 'kramkit_rfq_id' => $quoteId + 1
    ] + $orderData);
    $child = ['store_id' => $storeId, 'order_id' => $orderId];
    $invoiceId = $insert('sales_invoice', $child + ['increment_id' => $orderNumber, 'kramkit_gift_amount' => '12.50']);
    $creditId = $insert('sales_creditmemo', $child + [
        'invoice_id' => $invoiceId, 'increment_id' => $orderNumber, 'kramkit_gift_amount' => '4.25'
    ]);
    $shipmentId = $insert('sales_shipment', $child + ['increment_id' => $orderNumber]);

    $recorder = $om->get(EventRecorder::class);
    foreach (['delivered', 'delivered', 'in_transit', ''] as $index => $status) {
        $number = $orderNumber . '-' . $index;
        $trackId = $insert('sales_shipment_track', [
            'order_id' => $orderId, 'parent_id' => $shipmentId,
            'carrier_code' => 'custom', 'title' => 'Private carrier', 'track_number' => $number
        ]);
        if ($status !== '') {
            $check($recorder->external($trackId, 'custom', $number, $status, '2026-01-05 08:00:00',
                'api', $number, true, $storeId) === 'applied', 'Shipment Tracking records synthetic package ' . ($index + 1));
        }
    }

    $edit = [
        'order_id' => $orderId, 'author_id' => 1, 'reviewer_id' => 2, 'reason' => 'correction',
        'currency' => 'EUR', 'previous_total' => '100.00', 'proposed_total' => '120.00',
        'summary' => '{"internal":"Review details"}', 'expires_at' => '2026-02-01 08:00:00'
    ];
    foreach ([['applied', '2026-01-07 15:30:00'], ['applied', '2026-01-06 08:00:00'], ['rejected', '2026-01-09 08:00:00']] as $decision) {
        $insert('kramkit_item_edit', [
            'operation_id' => bin2hex(random_bytes(16)), 'status' => $decision[0], 'decided_at' => $decision[1]
        ] + $edit);
    }

    $field = ['enabled' => true, 'conditions' => [], 'required' => false, 'customer' => true, 'documents' => true,
        'email' => false, 'grid' => false, 'label' => 'Fixture field', 'maxLength' => 60];
    $option = ['type' => 'select', 'options' => [['value' => 'morning', 'label' => 'Mañana']]];
    $rows = $om->get(Answers::class)->snapshot([
        ['code' => 'arrival_window'] + $option + $field,
        ['code' => 'arrival_date', 'type' => 'date'] + $field,
        ['code' => 'staff_window', 'customer' => false] + $option + $field,
        ['code' => 'web_window', 'documents' => false] + $option + $field,
        ['code' => 'remarks', 'type' => 'text'] + $field,
        ['code' => 'unapproved'] + $option + $field,
    ], [], [
        'arrival_window' => 'morning', 'arrival_date' => '2026-01-10', 'staff_window' => 'morning',
        'web_window' => 'morning', 'remarks' => 'Free text answer', 'unapproved' => 'morning'
    ]);
    $answerOrder = $om->create(Order::class);
    $om->get(Records::class)->attach($answerOrder, $rows);
    $sealed = $answerOrder->getData(Records::ANSWERS);
    $check(is_string($sealed) && !str_contains($sealed, 'Mañana'), 'Checkout Fields supplies an encrypted snapshot');
    $db->update($table('sales_order'), [Records::ANSWERS => $sealed], ['entity_id IN (?)' => [$orderId, $otherOrderId]]);

    $order = $om->create(Order::class);
    $otherOrder = $om->create(Order::class);
    $om->get(OrderResource::class)->load($order, $orderId);
    $om->get(OrderResource::class)->load($otherOrder, $otherOrderId);
    $invoice = $om->create(Invoice::class);
    $credit = $om->create(Creditmemo::class);
    $om->get(InvoiceResource::class)->load($invoice, $invoiceId);
    $om->get(CreditmemoResource::class)->load($credit, $creditId);
    $invoice->setOrder($order);
    $credit->setOrder($order);

    $services = $om->create(EcosystemServices::class, ['authorization' => $authorization, 'user' => $identity]);
    $ecosystem = $om->create(Ecosystem::class, ['services' => $services, 'checkoutFields' => [
        'checkout_arrival_window' => 'Arrival window', 'checkout_arrival_date' => 'Arrival date',
        'checkout_staff_window' => 'Staff window', 'checkout_web_window' => 'Web window', 'checkout_remarks' => 'Remarks',
        'checkout_email' => 'Email'
    ]]);
    $connected = $om->create(Connections::class, ['ecosystem' => $ecosystem]);
    $sales = $om->create(SalesData::class, ['connections' => $connected]);
    $schema = $om->get(Schema::class);
    $codes = array_merge(array_keys($ecosystem->options()), ['checkout_email', 'checkout_unapproved', 'kramkit_vat_decision']);
    $fields = static function (string $type, object $document) use ($schema, $codes, $sales): array {
        $profile = $schema->defaults($type);
        $profile['show_totals'] = false;
        $profile['data_fields'] = array_map(static fn(string $code): array => [
            'source' => 'custom_order', 'slot' => 'details', 'code' => $code
        ], $codes);
        $values = $sales->build($type, $document, $profile)['field_values'] ?? [];
        $result = [];
        foreach ($values as $key => $value) {
            $result[substr($key, strlen('custom_order.'))] = $value['value'];
        }
        ksort($result);
        return $result;
    };
    $matches = static function (array $actual, array $expected, string $name) use ($check): void {
        ksort($expected);
        $check($actual === $expected, $name . ($actual === $expected ? '' : ' with values ' . json_encode($actual)));
    };

    $prices = $om->get(PriceCurrencyInterface::class);
    $money = static fn(float $amount): string => Fields::plain($prices->format($amount, false, 2, $storeId, 'EUR'));
    $locale = $om->get(\Magento\Framework\Locale\ResolverInterface::class)->getLocale();
    $date = new IntlDateFormatter($locale, IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE, 'Pacific/Auckland');
    $localDate = $date->format(new DateTimeImmutable('2026-01-08 04:30:00', new DateTimeZone('Pacific/Auckland')));
    $quote = ['quote_request_number' => (string)$quoteId, 'quote_accepted_revision' => '3'];
    $matches($fields('order', $order), $quote + [
        'gift_tender_amount' => $money(99),
        'vat_treatment_note' => 'Café & VAT', 'latest_order_revision_date' => $localDate,
        'delivery_status_summary' => sprintf('2 × %s, 1 × %s, 1 × %s', __('Delivered'), __('In transit'), __('Awaiting first scan'))
    ], 'order uses scoped stored data, decision time and live package counts without answer permission');

    $authorization->answers = true;
    $checkout = ['checkout_arrival_window' => 'Mañana', 'checkout_arrival_date' => '2026-01-10'];
    $matches($fields('proforma', $order), $quote + $checkout + [
        'vat_treatment_note' => 'Café & VAT', 'latest_order_revision_date' => $localDate
    ], 'authorized admin proforma shows allowlisted checkout values and omits tender and tracking');
    $matches($fields('invoice', $invoice), $quote + $checkout + ['gift_tender_amount' => $money(12.50)],
        'live invoice uses its own Gift Cards amount and the accepted quote revision');
    $matches($fields('creditmemo', $credit), $quote + $checkout + ['gift_tender_amount' => $money(4.25)],
        'credit memo uses its own refunded Gift Cards amount');
    $set('kramkit_pdf/archive/enabled', '1', $storeId);
    $matches($fields('invoice', $invoice), $quote + ['gift_tender_amount' => $money(12.50)],
        'invoice preservation omits Checkout Fields values');
    $matches($fields('order', $otherOrder), [], 'another store with connections disabled exposes no companion fields');
    $check($services->lastOrderRevision($orderId, $otherStore) === '' && $services->deliveryStatus($order, $otherStore) === '',
        'order edit and package queries reject the wrong order store even when the companion is enabled there');
    $set('kramkit_tracking/general/enabled', '0', $storeId);
    $check(!isset($fields('order', $order)['delivery_status_summary']), 'package summary respects the companion store switch');

    $state->emulateAreaCode(Area::AREA_FRONTEND, static function () use ($order, $identity, $customerId, $fields, $check): void {
        $identity->type = UserContextInterface::USER_TYPE_CUSTOMER;
        $identity->id = $customerId;
        $check(($fields('order', $order)['checkout_arrival_window'] ?? '') === 'Mañana', 'storefront order owner sees their checkout selection');
        $identity->id++;
        $check(!isset($fields('order', $order)['checkout_arrival_window']), 'another customer cannot read checkout selections');
        $identity->id = $customerId;
        $identity->type = UserContextInterface::USER_TYPE_GUEST;
        $check(!isset($fields('order', $order)['checkout_arrival_window']), 'guest context cannot read checkout selections');
        $identity->type = UserContextInterface::USER_TYPE_CUSTOMER;
        $order->setCustomerIsGuest(true);
        try {
            $check(!isset($fields('order', $order)['checkout_arrival_window']), 'guest orders omit checkout selections');
        } finally {
            $order->setCustomerIsGuest(false);
        }
    });
    $state->emulateAreaCode(Area::AREA_CRONTAB, static function () use ($order, $identity, $fields, $check): void {
        $identity->type = UserContextInterface::USER_TYPE_GUEST;
        $check(!isset($fields('order', $order)['checkout_arrival_window']), 'background jobs omit unverified checkout selections');
    });
} finally {
    $db->rollBack();
}

$check(!$db->fetchOne($db->select()->from($table('sales_order'), 'entity_id')->where('increment_id = ?', $orderNumber))
    && !$db->fetchOne($db->select()->from($table('store'), 'store_id')->where('code = ?', 'pdf_' . $suffix))
    && !$db->fetchOne($db->select()->from($table('customer_entity'), 'entity_id')->where('email = ?', $suffix . '@example.invalid')),
    'fixture order, storefront and customer records roll back');
foreach ($passed as $name) {
    echo 'PASS ' . $name . PHP_EOL;
}
