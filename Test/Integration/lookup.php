<?php
declare(strict_types=1);

use KramKit\PdfStudio\Controller\Adminhtml\Studio\Lookup;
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
    throw new RuntimeException('Run the lookup fixture on a disposable developer installation.');
}
$state->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));

$check = static function (bool $valid, string $test): void {
    if (!$valid) {
        throw new RuntimeException('Failed ' . $test);
    }
    echo 'PASS ' . $test . PHP_EOL;
};
$authorization = new class implements AuthorizationInterface {
    public array $resources = ['KramKit_PdfStudio::edit', 'Magento_Sales::actions_view'];

    public function isAllowed($resource, $privilege = null)
    {
        return in_array($resource, $this->resources, true);
    }
};
$context = $om->create(Context::class, ['authorization' => $authorization]);
$stores = $om->get(StoreManagerInterface::class);
$store = $stores->getDefaultStoreView();
$storeId = (int)$store->getId();
$request = static function (array $post, int $status = 200) use ($om, $context, $storeId): array {
    $om->get(RequestInterface::class)->setPostValue($post + ['type' => 'order', 'store_id' => $storeId]);
    $result = $om->create(Lookup::class, ['context' => $context])->execute();
    $response = $om->get(HttpFactory::class)->create();
    $result->renderResult($response);
    if ($response->getHttpResponseCode() !== $status) {
        throw new RuntimeException('Unexpected lookup status ' . $response->getHttpResponseCode() . ' ' . $response->getBody());
    }
    return json_decode($response->getBody(), true, 8, JSON_THROW_ON_ERROR);
};

$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($db !== $resource->getConnection('sales')) {
    throw new RuntimeException('Run the lookup fixture with sales and catalog in the same transaction.');
}
$insert = static function (string $name, array $fields) use ($db, $resource): int {
    $table = $resource->getTableName($name);
    $db->insert($table, $fields);
    return (int)$db->lastInsertId($table);
};
$number = 'LOOKUP-' . bin2hex(random_bytes(6));
$now = gmdate('Y-m-d H:i:s');
$db->beginTransaction();
try {
    $order = ['store_id' => $storeId, 'created_at' => $now, 'base_grand_total' => '100.00'];
    $business = $insert('sales_order', $order + [
        'increment_id' => $number, 'discount_amount' => '-5.00', 'customer_email' => 'buyer@example.net'
    ]);
    $address = $insert('sales_order_address', [
        'parent_id' => $business, 'address_type' => 'billing', 'company' => 'Example Works',
        'firstname' => 'Zoë', 'lastname' => 'Chen', 'telephone' => '0123456789'
    ]);
    $db->update($resource->getTableName('sales_order'), ['billing_address_id' => $address],
        ['entity_id = ?' => $business]);
    $smallNumber = $number . '-SMALL';
    $small = $insert('sales_order', $order + ['increment_id' => $smallNumber]);
    $db->insertMultiple($resource->getTableName('sales_order_item'), array_merge(
        array_fill(0, 100, ['order_id' => $business, 'qty_ordered' => 1]),
        array_fill(0, 99, ['order_id' => $small, 'qty_ordered' => 1])
    ));
    $child = ['store_id' => $storeId, 'created_at' => $now, 'order_id' => $business];
    $invoice = $insert('sales_invoice', $child + [
        'increment_id' => $number . '-INV', 'base_grand_total' => '80.00', 'discount_amount' => '-4.00'
    ]);
    $itemId = (int)$db->fetchOne($db->select()->from($resource->getTableName('sales_order_item'), 'item_id')
        ->where('order_id = ?', $business)->limit(1));
    $shipment = $insert('sales_shipment', $child + ['increment_id' => $number . '-SHIP']);
    $db->insertMultiple($resource->getTableName('sales_shipment_item'),
        array_fill(0, 100, ['parent_id' => $shipment, 'order_item_id' => $itemId, 'qty' => 1]));
    $credit = ['invoice_id' => $invoice] + $child;
    $partial = $insert('sales_creditmemo', $credit + ['increment_id' => $number . '-CM', 'base_grand_total' => '20.00']);
    $insert('sales_creditmemo', $credit + ['increment_id' => $number . '-FULL', 'base_grand_total' => '80.00']);

    $check(isset($request(['query' => $number], 422)['error']), 'source permission alone cannot look up orders');
    $authorization->resources[] = 'KramKit_PdfStudio::print';
    $check(isset($request(['type' => 'invoice', 'query' => $number . '-INV'], 422)['error']),
        'print and order permissions do not grant invoice lookup');
    array_push($authorization->resources,
        'Magento_Sales::sales_invoice', 'Magento_Sales::shipment', 'Magento_Sales::sales_creditmemo',
        'Magento_Catalog::products');

    $result = ['records' => [['id' => $business, 'label' => $number]]];
    $check($request(['query' => $number]) === $result && $request(['query' => $number . '%']) === ['records' => []],
        'exact document number returns only the record ID and label');
    $check($request(['type' => 'proforma', 'query' => $number, 'scenario' => 'discount']) === $result,
        'pro forma profiles find a discounted order');
    $check($request(['type' => 'pick', 'query' => $number, 'scenario' => 'business']) === $result
        && $request(['query' => $smallNumber, 'scenario' => 'business']) === ['records' => []],
        'business lookup uses the populated billing company without returning it');
    $check($request(['query' => $number, 'scenario' => 'large']) === $result
        && $request(['query' => $smallNumber, 'scenario' => 'large']) === ['records' => []],
        'large orders contain at least 100 positive item lines');
    $check($request(['type' => 'shipment', 'query' => $number . '-SHIP', 'scenario' => 'large']) === [
        'records' => [['id' => $shipment, 'label' => $number . '-SHIP']]
    ], 'large packing slips use shipment item lines');
    $check($request(['type' => 'invoice', 'query' => $number . '-INV', 'scenario' => 'business']) === [
        'records' => [['id' => $invoice, 'label' => $number . '-INV']]
    ], 'invoice lookup applies the parent billing company while returning the invoice ID');
    $check($request(['type' => 'creditmemo', 'query' => $number . '-CM', 'scenario' => 'partial']) === [
        'records' => [['id' => $partial, 'label' => $number . '-CM']]
    ] && $request(['type' => 'creditmemo', 'query' => $number . '-FULL', 'scenario' => 'partial']) === ['records' => []],
        'a partial refund is measured against its linked invoice when present');

    $orders = [];
    for ($index = 1; $index <= 11; $index++) {
        $orders[] = $insert('sales_order', $order + ['increment_id' => $number . '-LATEST-' . $index]);
    }
    $check(array_column($request([])['records'], 'id') === array_slice(array_reverse($orders), 0, 10),
        'recent results return at most ten newest records');
    $all = $request(['store_id' => 0, 'query' => $number])['records'];
    $check($all === [['id' => $business, 'label' => $number . ' (store ' . $storeId . ')']],
        'all-store results identify the store when sales numbers can repeat');
    foreach (array_diff_key($stores->getStores(), [$storeId => true]) as $otherStore) {
        $check($request(['store_id' => $otherStore->getId(), 'query' => $number]) === ['records' => []],
            'an exact number in a different store view does not match');
        break;
    }

    $sku = $number . '-Å光';
    $catalogTable = $resource->getTableName('catalog_product_entity');
    $attributeSet = (int)$db->fetchOne($db->select()->from($catalogTable, 'attribute_set_id')->limit(1));
    $product = $insert('catalog_product_entity', ['sku' => $sku, 'attribute_set_id' => $attributeSet]);
    $insert('catalog_product_website', ['product_id' => $product, 'website_id' => $store->getWebsiteId()]);
    $insert('catalog_product_entity', ['sku' => $sku . '-UNASSIGNED', 'attribute_set_id' => $attributeSet]);
    $check($request(['type' => 'catalog', 'store_id' => 0, 'query' => $sku]) === [
        'records' => [['id' => $product, 'label' => $sku]]
    ] && $request(['type' => 'product', 'query' => $sku . '-UNASSIGNED']) === ['records' => []],
        'catalog lookup uses the default website assignment and preserves the SKU');
    $check(isset($request(['type' => 'unsupported'], 422)['error'])
        && isset($request(['scenario' => 'partial'], 422)['error'])
        && isset($request(['store_id' => '65536'], 422)['error'])
        && isset($request(['query' => ['malformed']], 422)['error']), 'malformed lookups return actionable errors');
} finally {
    $db->rollBack();
}
