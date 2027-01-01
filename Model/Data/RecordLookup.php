<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as Products;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class RecordLookup
{
    private const LIMIT = 10;
    private const SALES_WINDOW = 250;
    private const SALES_TABLES = [
        'invoice' => 'sales_invoice',
        'shipment' => 'sales_shipment',
        'creditmemo' => 'sales_creditmemo'
    ];

    public function __construct(
        private ResourceConnection $resource,
        private StoreManagerInterface $stores,
        private Products $products
    ) {
    }

    /** @return list<array{id: int, label: string}> */
    public function find(string $type, int $storeId, string $query = '', string $scenario = 'recent'): array
    {
        if (!isset(Schema::TYPES[$type])) {
            throw new LocalizedException(__('Select an available document type.'));
        }
        $catalog = in_array($type, Schema::CATALOG, true);
        $supported = match ($scenario) {
            'recent' => true,
            'discount' => !$catalog && !in_array($type, ['terms', 'shipment'], true),
            'large' => !$catalog && $type !== 'terms',
            'business' => !$catalog,
            'partial' => $type === 'creditmemo',
            default => false
        };
        if (!$supported) {
            throw new LocalizedException(__('Choose a lookup scenario available for this document type.'));
        }
        $length = $catalog ? 64 : 50;
        if (!mb_check_encoding($query, 'UTF-8') || mb_strlen($query, 'UTF-8') > $length
            || preg_match('/[\x00-\x1F\x7F]/', $query)) {
            throw new LocalizedException($catalog
                ? __('Enter an exact SKU of up to %1 characters.', $length)
                : __('Enter an exact document number of up to %1 characters.', $length));
        }
        $query = trim($query);
        $stores = $this->stores->getStores();
        if ($storeId !== 0 && !isset($stores[$storeId])) {
            throw new LocalizedException(__('Choose an available store view.'));
        }
        if ($catalog) {
            $view = $storeId ? $stores[$storeId] : $this->stores->getDefaultStoreView();
            if (!$view || !(int)$view->getId()) {
                throw new LocalizedException(__('Choose an available store view.'));
            }
            return $this->catalog((int)$view->getId(), $query);
        }
        return $this->sales($type, $storeId, $query, $scenario);
    }

    private function catalog(int $storeId, string $query): array
    {
        $products = $this->products->create()->addStoreFilter($storeId);
        if ($query !== '') {
            $products->addAttributeToFilter('sku', ['eq' => $query]);
        }
        $products->addAttributeToSort('entity_id', 'DESC')->setPageSize(self::LIMIT);
        $records = [];
        foreach ($products as $product) {
            $records[] = ['id' => (int)$product->getId(), 'label' => (string)$product->getSku()];
        }
        return $records;
    }

    private function sales(string $type, int $storeId, string $query, string $scenario): array
    {
        $connection = $this->resource->getConnection('sales');
        $child = isset(self::SALES_TABLES[$type]);
        $table = self::SALES_TABLES[$type] ?? 'sales_order';
        $columns = ['entity_id', 'increment_id', 'store_id', 'created_at'];
        if ($child) {
            $columns[] = 'order_id';
        }
        if ($scenario === 'discount') {
            $columns[] = 'discount_amount';
        }
        if ($scenario === 'business' && !$child) {
            $columns[] = 'billing_address_id';
        }
        if ($scenario === 'partial') {
            array_push($columns, 'invoice_id', 'base_grand_total');
        }

        // Limit candidate documents before inspecting billing addresses, refunds or line items.
        $candidates = $connection->select()->from(['doc' => $this->table($table)], $columns)
            ->where($storeId ? 'doc.store_id = ?' : 'doc.store_id > ?', $storeId)
            ->where("doc.increment_id <> ''")
            ->order(['doc.created_at DESC', 'doc.entity_id DESC'])->limit(self::SALES_WINDOW);
        if ($query !== '') {
            $candidates->where('doc.increment_id = ?', $query);
        }
        $select = $connection->select()->from(['record' => $candidates], [
            'id' => 'entity_id', 'label' => 'increment_id', 'store_id'
        ]);
        if ($child) {
            $select->joinInner(['sale_order' => $this->table('sales_order')],
                'sale_order.entity_id = record.order_id AND sale_order.store_id = record.store_id', []);
        }
        $this->applyScenario($select, $table, $child, $scenario);
        $select->order(['record.created_at DESC', 'record.entity_id DESC'])->limit(self::LIMIT);

        $records = [];
        foreach ($connection->fetchAll($select) as $row) {
            $records[] = [
                'id' => (int)$row['id'],
                'label' => $storeId ? (string)$row['label']
                    : (string)__('%1 (store %2)', $row['label'], $row['store_id'])
            ];
        }
        return $records;
    }

    private function applyScenario(Select $select, string $table, bool $child, string $scenario): void
    {
        if ($scenario === 'discount') {
            $select->where('record.discount_amount <> 0');
        }
        if ($scenario === 'business') {
            $order = $child ? 'sale_order' : 'record';
            $select->joinInner(['billing' => $this->table('sales_order_address')],
                "billing.entity_id = $order.billing_address_id AND billing.parent_id = $order.entity_id", [])
                ->where('billing.address_type = ?', 'billing')->where("TRIM(billing.company) <> ''");
        }
        if ($scenario === 'large') {
            $parent = $child ? 'parent_id' : 'order_id';
            $quantity = $child ? 'qty' : 'qty_ordered';
            $lines = $select->getAdapter()->select()
                ->from(['item' => $this->table($table . '_item')], $child ? 'entity_id' : 'item_id')
                ->where("item.$parent = record.entity_id")->where("item.$quantity > 0")->limit(1, 99);
            $select->where('EXISTS (' . $lines . ')');
        }
        if ($scenario === 'partial') {
            $select->joinLeft(['invoice' => $this->table('sales_invoice')],
                'invoice.entity_id = record.invoice_id AND invoice.order_id = record.order_id'
                    . ' AND invoice.store_id = record.store_id', [])
                ->where('record.base_grand_total > 0')
                ->where('record.base_grand_total < COALESCE(invoice.base_grand_total, sale_order.base_grand_total)');
        }
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name, 'sales');
    }
}
