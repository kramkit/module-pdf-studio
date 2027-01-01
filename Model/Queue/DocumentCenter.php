<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Queue;

use KramKit\PdfStudio\Model\Settings;
use Magento\Framework\App\ResourceConnection;

/** Resolve numbers at read time, after checking current document and source permissions. */
class DocumentCenter
{
    private const TABLES = [
        'order' => 'sales_order', 'invoice' => 'sales_invoice',
        'creditmemo' => 'sales_creditmemo', 'shipment' => 'sales_shipment'
    ];

    public function __construct(
        private ResourceConnection $resource,
        private Access $access,
        private Settings $settings
    ) {
    }

    public function decorate(array $events): array
    {
        $groups = [];
        foreach ($events as $i => $event) {
            $type = $event['kind'];
            if (empty($event['record_id']) || empty($event['store_id'])
                || !in_array($type, ['invoice', 'creditmemo', 'shipment', 'order', 'gift', 'pick', 'return', 'packing', 'proforma'], true)
                || !$this->access->permits($type, $event['format'])) {
                continue;
            }
            $groups[Policy::origin($type)][$i] = (int)$event['record_id'];
        }
        foreach ($groups as $origin => $ids) {
            $db = $this->resource->getConnection('sales');
            $query = $db->select()->from(['d' => $this->resource->getTableName(self::TABLES[$origin], 'sales')],
                ['entity_id', 'increment_id', 'store_id'])->where('d.entity_id IN (?)', array_unique($ids));
            if (in_array($origin, ['invoice', 'creditmemo'], true)) {
                $query->columns(['order_id' => 'd.order_id']);
            }
            if ($origin === 'invoice') {
                $query->joinLeft(['o' => $this->resource->getTableName('kramkit_pdf_original', 'sales')],
                    'o.invoice_id = d.entity_id AND o.store_id = d.store_id AND o.order_id = d.order_id AND o.purged_at IS NULL',
                    ['original' => 'o.invoice_id']);
            }
            $rows = $db->fetchAssoc($query);
            $issued = [];
            if (in_array($origin, ['invoice', 'creditmemo'], true) && $this->access->audit()) {
                $files = $db->select()->from($this->resource->getTableName('kramkit_pdf_electronic_original', 'sales'),
                    ['entity_id', 'order_id', 'store_id', 'format'])->where('document_type = ?', $origin)
                    ->where('store_id IN (?)', array_unique(array_column($events, 'store_id')))
                    ->where('entity_id IN (?)', array_unique($ids))->where('purged_at IS NULL');
                foreach ($db->fetchAll($files) as $file) {
                    $issued[$file['entity_id']][$file['store_id']][$file['format']] = (int)$file['order_id'];
                }
            }
            foreach ($ids as $i => $id) {
                $row = $rows[$id] ?? null;
                $store = (int)$events[$i]['store_id'];
                if (!$row || (int)$row['store_id'] !== $store) {
                    continue;
                }
                $format = $events[$i]['format'];
                $events[$i]['reference'] = (string)$row['increment_id'];
                $events[$i]['original'] = $format === 'pdf'
                    ? !empty($row['original']) && $this->access->audit()
                    : isset($issued[$id][$store][$format]) && $issued[$id][$store][$format] === (int)$row['order_id'];
                $events[$i]['printable'] = $events[$i]['channel'] !== 'preview'
                    && ($format === 'pdf' ? $this->settings->enabled($store)
                        : $this->settings->invoice('admin', $format, $store, $events[$i]['kind']));
            }
        }
        return $events;
    }
}
