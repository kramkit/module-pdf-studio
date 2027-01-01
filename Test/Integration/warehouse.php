<?php
declare(strict_types=1);

use KramKit\PdfStudio\Controller\Adminhtml\Warehouse\Work;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Response\HttpFactory;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    throw new RuntimeException('Run the warehouse fixture on a disposable developer installation.');
}
$state->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));
$check = static function (bool $valid, string $name): void {
    if (!$valid) {
        throw new RuntimeException('Failed ' . $name);
    }
    echo 'PASS ' . $name . PHP_EOL;
};
$authorization = new class implements AuthorizationInterface {
    public array $grants = ['KramKit_PdfStudio::warehouse', 'Magento_Sales::actions_view'];

    public function isAllowed($resource, $privilege = null)
    {
        return in_array($resource, $this->grants, true);
    }
};
$context = $om->create(Context::class, ['authorization' => $authorization]);
$action = $om->create(Work::class, ['context' => $context]);
$allowed = new ReflectionMethod(Work::class, '_isAllowed');
$check(!$allowed->invoke($action), 'warehouse requires native sales view and document print permissions');
$authorization->grants[] = 'KramKit_PdfStudio::print';
$check($allowed->invoke($action), 'warehouse operator can access the permitted workflow');

$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$post = static function (array $form, int $status = 200) use ($om, $store, $action): string {
    $om->get(RequestInterface::class)->setPostValue($form + ['store_id' => (int)$store->getId()]);
    $response = $om->get(HttpFactory::class)->create();
    $action->execute()->renderResult($response);
    if ($response->getHttpResponseCode() !== $status) {
        throw new RuntimeException('Unexpected warehouse status ' . $response->getHttpResponseCode() . ' ' . $response->getBody());
    }
    return $response->getBody();
};
$json = static fn(array $form, int $status = 200): array => json_decode($post($form, $status), true, 16, JSON_THROW_ON_ERROR);
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($db !== $resource->getConnection('sales')) {
    throw new RuntimeException('Run the warehouse fixture with sales and inventory in the same transaction.');
}
$table = static fn(string $name) => $resource->getTableName($name);
$insert = static function (string $name, array $fields) use ($db, $table): int {
    $db->insert($table($name), $fields);
    return (int)$db->lastInsertId($table($name));
};

$db->beginTransaction();
try {
    $source = $json(['mode' => 'options'])['sources'][0] ?? null;
    $check($source !== null, 'website stock resolves an enabled source through Magento MSI');
    $sku = 'PICK-' . bin2hex(random_bytes(6));
    $first = $sku . '-A';
    $second = $sku . '-B';
    $product = $insert('catalog_product_entity', ['sku' => $sku, 'type_id' => 'simple']);
    $db->insert($table('catalog_product_website'), ['product_id' => $product, 'website_id' => $store->getWebsiteId()]);
    $db->insert($table('inventory_source_item'), ['source_code' => $source['code'], 'sku' => $sku, 'quantity' => '3.5', 'status' => 1]);
    $unassigned = strtolower($sku);
    $db->insert($table('inventory_source'), [
        'source_code' => $unassigned, 'name' => 'Unassigned warehouse', 'country_id' => 'DE', 'postcode' => '10115'
    ]);
    $order = ['store_id' => $store->getId(), 'state' => 'processing', 'status' => 'processing', 'customer_email' => 'buyer@example.net'];
    $line = ['product_id' => $product, 'sku' => $sku, 'product_type' => 'simple', 'qty_ordered' => 3, 'name' => 'Test item'];
    $older = $insert('sales_order', $order + ['increment_id' => $first, 'created_at' => '2026-08-01 12:00:00']);
    $newer = $insert('sales_order', $order + ['increment_id' => $second, 'created_at' => '2026-08-01 12:01:00']);
    $item = $insert('sales_order_item', $line + ['order_id' => $older, 'qty_shipped' => 1]);
    $insert('sales_order_item', $line + ['order_id' => $newer, 'qty_canceled' => 1]);
    $params = ['mode' => 'plan', 'numbers' => "$second\n$first"];
    $check(isset($json($params + ['source' => $unassigned], 422)['error']), 'unassigned sources are rejected');
    $check(isset($json($params + ['source' => $source['code'], 'zone' => 'customer_email'], 422)['error']),
        'unapproved catalog fields cannot be used as warehouse locations');
    $result = $json($params + ['source' => $source['code']]);
    $rows = $result['plan']['rows'];
    $check(count($rows) === 1 && $rows[0]['sku'] === $sku && $rows[0]['required'] === 40000
        && $rows[0]['available'] === 35000 && $rows[0]['shortage'] === 5000
        && array_column($rows[0]['orders'], 'number') === [$first, $second]
        && array_column($rows[0]['orders'], 'allocated') === [20000, 15000],
        'remaining items combine by stock SKU, with oldest orders allocated first and shortages visible');
    $token = $result['token'];
    $scan = ['mode' => 'scan', 'token' => $token, 'order' => $second, 'code' => $sku];
    $check($json($scan + ['quantity' => '1'])['packed'] === 10000
        && $json($scan + ['quantity' => '0.5'])['packed'] === 15000
        && isset($json($scan + ['quantity' => '0.0001'], 422)['error']), 'packing verifies repeated scans up to the order allocation');
    $pdf = $post(['mode' => 'print', 'token' => $token]);
    $check(count(Zend_Pdf::parse($pdf)->pages) >= 1, 'the combined warehouse printout is a valid PDF');
    $check((float)$db->fetchOne($db->select()->from($table('inventory_source_item'), 'quantity')
        ->where('sku = ?', $sku)->where('source_code = ?', $source['code'])) === 3.5
        && (float)$db->fetchOne($db->select()->from($table('sales_order_item'), 'qty_shipped')->where('item_id = ?', $item)) === 1.0,
        'planning, scanning and printing leave Magento stock and orders unchanged');
} finally {
    $db->rollBack();
}
