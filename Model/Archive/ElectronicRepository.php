<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Archive;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;

class ElectronicRepository
{
    private const TABLE = 'kramkit_pdf_electronic_original';

    public function __construct(private ResourceConnection $resource)
    {
    }

    public function transaction(callable $work): mixed
    {
        $db = $this->resource->getConnection('sales');
        $db->beginTransaction();
        try {
            $result = $work();
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function verified(array $key, bool $lock = false): bool
    {
        $db = $this->resource->getConnection('sales');
        $credit = $key['document_type'] === 'creditmemo';
        $order = $db->select()->from($this->resource->getTableName('sales_order', 'sales'), 'entity_id')
            ->where('entity_id = ?', $key['order_id'])->where('store_id = ?', $key['store_id']);
        $select = $this->document($key)->where('order_id = ?', $key['order_id'])
            ->where('increment_id = ?', $key['increment_id'])->where('EXISTS (' . $order . ')');
        if ($credit) {
            $invoice = $db->select()->from($this->resource->getTableName('sales_invoice', 'sales'), 'entity_id')
                ->where('entity_id = ?', $key['invoice_id'])->where('store_id = ?', $key['store_id'])
                ->where('order_id = ?', $key['order_id']);
            $select->where('state = ?', Creditmemo::STATE_REFUNDED)->where('invoice_id = ?', $key['invoice_id'])
                ->where('EXISTS (' . $invoice . ')');
        } else {
            $select->where('state IN (?)', [Invoice::STATE_OPEN, Invoice::STATE_PAID]);
        }
        return (bool)$db->fetchOne($select->forUpdate($lock));
    }

    public function lockDocument(array $key): void
    {
        // Purges can also remove an original after its source document has been deleted.
        $this->resource->getConnection('sales')->fetchOne($this->document($key)->forUpdate(true));
    }

    public function records(array $key, array $formats, bool $lock = false): array
    {
        $db = $this->resource->getConnection('sales');
        $select = $db->select()->from($this->resource->getTableName(self::TABLE, 'sales'))
            ->where('store_id = ?', $key['store_id'])->where('document_type = ?', $key['document_type'])
            ->where('entity_id = ?', $key['entity_id'])->where('format IN (?)', $formats)->order('format');
        return array_column($db->fetchAll($select->forUpdate($lock)), null, 'format');
    }

    public function insert(array $record): void
    {
        $this->resource->getConnection('sales')->insert($this->resource->getTableName(self::TABLE, 'sales'), $record);
    }

    public function tombstone(array $record): void
    {
        $this->resource->getConnection('sales')->insertOnDuplicate($this->resource->getTableName(self::TABLE, 'sales'),
            $record, ['bytes', 'content', 'purged_at']);
    }

    private function document(array $key): Select
    {
        $table = $key['document_type'] === 'creditmemo' ? 'sales_creditmemo' : 'sales_invoice';
        return $this->resource->getConnection('sales')->select()->from($this->resource->getTableName($table, 'sales'), 'entity_id')
            ->where('entity_id = ?', $key['entity_id'])->where('store_id = ?', $key['store_id']);
    }
}
