<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Archive;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Api\Data\InvoiceInterface;

class Repository
{
    private const TABLE = 'kramkit_pdf_original';

    public function __construct(private ResourceConnection $resource)
    {
    }

    public function persisted(InvoiceInterface $invoice): bool
    {
        $db = $this->resource->getConnection('sales');
        return (bool)$db->fetchOne($db->select()->from($this->resource->getTableName('sales_invoice'), 'entity_id')
            ->where('entity_id = ?', (int)$invoice->getEntityId())
            ->where('store_id = ?', (int)$invoice->getStoreId())
            ->where('order_id = ?', (int)$invoice->getOrderId())
            ->where('increment_id = ?', (string)$invoice->getIncrementId()));
    }

    public function find(int $storeId, int $invoiceId): ?array
    {
        return $this->read($storeId, $invoiceId, false);
    }

    public function insertOrRead(array $record): ?array
    {
        $db = $this->resource->getConnection('sales');
        // A competing issuance can only touch the primary key with its existing value.
        $db->insertOnDuplicate($this->resource->getTableName(self::TABLE), $record, ['invoice_id']);
        // A locking read sees the winning row even inside a transaction with an older snapshot.
        return $this->read($record['store_id'], $record['invoice_id'], true);
    }

    private function read(int $storeId, int $invoiceId, bool $current): ?array
    {
        $db = $this->resource->getConnection('sales');
        return $db->fetchRow($db->select()->from($this->resource->getTableName(self::TABLE))
            ->where('invoice_id = ?', $invoiceId)->where('store_id = ?', $storeId)->forUpdate($current)) ?: null;
    }

    public function purge(int $storeId, int $invoiceId): bool
    {
        $db = $this->resource->getConnection('sales');
        return (bool)$db->update($this->resource->getTableName(self::TABLE), [
            'bytes' => 0,
            'content' => null,
            'purged_at' => gmdate('Y-m-d H:i:s')
        ], ['invoice_id = ?' => $invoiceId, 'store_id = ?' => $storeId, 'purged_at IS NULL']);
    }
}
