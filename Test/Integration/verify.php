<?php
declare(strict_types=1);

use KramKit\PdfStudio\Model\Data\SalesData;
use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Settings;
use KramKit\PdfStudio\Plugin\NativePdf;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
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
$storeManager = $om->get(StoreManagerInterface::class);
$initialStoreId = $storeManager->getStore()->getId();
$store = $storeManager->getDefaultStoreView();
$storeId = (int)$store->getId();
$config = $om->create(MutableScopeConfigInterface::class);
$config->setValue('kramkit_pdf/delivery/enabled', '1', 'store', $storeId);
$config->setValue('kramkit_pdf/delivery/native', 'invoice,shipment,creditmemo', 'store', $storeId);
$settings = new Settings($config);
$documents = $om->create(Documents::class, ['settings' => $settings]);
$schema = $om->get(Schema::class);
$repository = $om->get(Repository::class);
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$fixture = static function (string $number) use ($om, $storeId, $store): Order {
    $order = $om->create(Order::class);
    $order->addData([
        'increment_id' => $number, 'store_id' => $storeId, 'order_currency_code' => $store->getBaseCurrencyCode(),
        'created_at' => '2026-03-13 12:00:00', 'subtotal' => 80, 'tax_amount' => 16, 'grand_total' => 96
    ]);
    $item = $om->create(Order\Item::class);
    $item->addData([
        'product_type' => 'simple', 'name' => 'Café notebook', 'sku' => 'LN-207',
        'qty_ordered' => 4, 'qty_shipped' => 1.5, 'qty_canceled' => 0.5,
        'price' => 20, 'tax_amount' => 16, 'row_total' => 80, 'row_total_incl_tax' => 96
    ]);
    $order->addItem($item);
    return $order;
};
$db->beginTransaction();
try {
    $order = $fixture('T-2001');
    $second = $fixture('T-2002');
    $sales = $om->get(SalesData::class);
    $check($sales->build('pick', $order, $schema->defaults('pick'))['items'][0]['qty'] === '2', 'remaining quantity');
    $check($sales->build('packing', $order, $schema->defaults('packing'))['items'][0]['qty'] === '3.5', 'uncanceled quantity');
    $run = $documents->consolidatedPick([$order, $second]);
    $check(count(Zend_Pdf::parse($run)->pages) > 0, 'combined picking list');
    foreach (['invoice' => Order\Invoice::class, 'shipment' => Order\Shipment::class, 'creditmemo' => Order\Creditmemo::class] as $type => $class) {
        $entity = $om->create($class);
        $entity->setOrder($order);
        $entity->addData([
            'increment_id' => 'T-1005', 'store_id' => $storeId, 'created_at' => '2026-03-13 12:00:00',
            'subtotal' => 10, 'tax_amount' => 2, 'grand_total' => 12
        ]);
        $item = $om->create($class . '\\Item');
        $item->setOrderItem($order->getAllItems()[0]);
        $item->addData([
            'qty' => 0.5, 'tax_amount' => 2, 'price' => 20, 'price_incl_tax' => 24,
            'row_total' => 10, 'row_total_incl_tax' => 12
        ]);
        $entity->addItem($item);
        $data = $sales->build($type, $entity, $schema->defaults($type));
        $check(count($data['items']) === 1 && $data['items'][0]['qty'] === '0.5', $type . ' partial line');
        $check($type === 'shipment' ? !$data['totals'] : (bool)array_filter(array_column($data['totals'], 'strong')), $type . ' totals');
        $adapter = $om->create(NativePdf::class, ['settings' => $settings, 'documents' => $documents]);
        $subject = $om->get('Magento\\Sales\\Model\\Order\\Pdf\\' . ucfirst($type));
        $native = $adapter->aroundGetPdf($subject, static fn() => null, [$entity]);
        $check($native instanceof Zend_Pdf && str_starts_with($native->render(), '%PDF-'), $type . ' native PDF');
    }
    $check($storeManager->getStore()->getId() === $initialStoreId, 'store restoration');
    $table = $resource->getTableName('kramkit_pdf_profile');
    $profile = $schema->defaults('invoice');
    $profile['store_id'] = $storeId;
    $profile['priority'] = 999;
    $profile['payment_method'] = 'test_' . bin2hex(random_bytes(6));
    $context = array_intersect_key($profile, array_flip(['type', 'store_id', 'payment_method']));
    $profile['title'] = 'Edition one';
    $id = $repository->save(0, 0, $profile, 'publish', 'Test')['id'];
    $check($repository->resolve($context)['title'] === 'Edition one', 'published rule');
    $profile['title'] = 'Edition two';
    $repository->save($id, 1, $profile, 'draft', 'Test');
    $check($repository->resolve($context)['title'] === 'Edition one', 'draft isolation');
    $check(str_contains($repository->inspect($context, $id, $profile), 'would be selected'), 'routing simulation');
    $repository->save($id, 2, $repository->revision($id, 2), 'publish', 'Test');
    $check($repository->resolve($context)['title'] === 'Edition two', 'restore');
    $record = $repository->save($id, 3, $profile, 'disable', 'Test');
    $check($record['published'] === 0 && count($record['history']) === 4, 'withdrawal and revision history');
    $stale = false;
    try {
        $repository->save($id, 2, $profile, 'draft', 'Test');
    } catch (LocalizedException) {
        $stale = true;
    }
    $check($stale, 'stale editor conflict');
} finally {
    $db->rollBack();
}
$check(!$db->fetchOne($db->select()->from($table, 'profile_id')->where('profile_id = ?', $id)), 'test data cleanup');
