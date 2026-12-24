<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Archive;

use KramKit\PdfStudio\Model\Settings;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Sales\Api\Data\InvoiceInterface;

class Originals
{
    public const MAX_BYTES = 8 * 1024 * 1024;
    private const MAX_ENCRYPTED_BYTES = 12 * 1024 * 1024;

    public function __construct(
        private Settings $settings,
        private Repository $repository,
        private EncryptorInterface $encryptor
    ) {
    }

    public function issue(InvoiceInterface $invoice, callable $render): string
    {
        $storeId = (int)$invoice->getStoreId();
        if (!$this->settings->preserveInvoicePdf($storeId)) {
            return $render();
        }
        try {
            $invoiceId = (int)$invoice->getEntityId();
            $orderId = (int)$invoice->getOrderId();
            if ($invoiceId < 1 || $orderId < 1 || (string)$invoice->getIncrementId() === ''
                || !$this->repository->persisted($invoice)) {
                throw new Unavailable(__('Save the invoice in this store before issuing an original PDF.'));
            }
            $record = $this->repository->find($storeId, $invoiceId);
            if ($record === null) {
                $pdf = $render();
                if (!str_starts_with($pdf, '%PDF-') || strlen($pdf) > self::MAX_BYTES) {
                    throw new Unavailable(__('The invoice original must be a PDF of up to 8 MiB.'));
                }
                $record = [
                    'invoice_id' => $invoiceId, 'store_id' => $storeId, 'order_id' => $orderId,
                    'bytes' => strlen($pdf), 'issued_at' => gmdate('Y-m-d H:i:s')
                ];
                // Magento trims decrypted plaintext. Frame the binary PDF to retain its exact bytes.
                $plain = $this->prefix($record) . $pdf . '!';
                $encrypted = $this->encryptor->encrypt($plain);
                if (!$encrypted || $plain === $encrypted || strlen($encrypted) > self::MAX_ENCRYPTED_BYTES) {
                    throw new Unavailable(__('The invoice original could not be encrypted.'));
                }
                $record = $this->repository->insertOrRead($record + ['content' => $encrypted]);
            }
            if ($record === null || (int)$record['order_id'] !== $orderId) {
                throw new Unavailable(__('The invoice original could not be verified.'));
            }
            return $this->decode($record);
        } catch (Unavailable $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new Unavailable(__('The invoice original could not be issued. Check PDF generation and archive storage.'));
        }
    }

    public function export(int $storeId, int $invoiceId): string
    {
        try {
            $record = $this->repository->find($storeId, $invoiceId);
            if ($record === null) {
                throw new Unavailable(__('No invoice original exists for this invoice and store.'));
            }
            return $this->decode($record);
        } catch (Unavailable $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new Unavailable(__('The invoice original could not be read.'));
        }
    }

    public function purge(int $storeId, int $invoiceId): bool
    {
        try {
            return $this->repository->purge($storeId, $invoiceId);
        } catch (\Throwable) {
            throw new Unavailable(__('The invoice original could not be purged.'));
        }
    }

    private function decode(array $record): string
    {
        if ($record['purged_at'] !== null) {
            throw new Unavailable(__('The original invoice PDF was purged.'));
        }
        $bytes = (int)$record['bytes'];
        $content = $record['content'];
        if ($bytes < 5 || $bytes > self::MAX_BYTES || !$content || strlen($content) > self::MAX_ENCRYPTED_BYTES) {
            throw new Unavailable(__('The invoice original could not be verified.'));
        }
        $prefix = $this->prefix($record);
        try {
            $plain = $this->encryptor->decrypt($content);
        } catch (\Throwable) {
            throw new Unavailable(__('The invoice original could not be verified.'));
        }
        if (strlen($plain) !== strlen($prefix) + $bytes + 1
            || !str_starts_with($plain, $prefix . '%PDF-') || !str_ends_with($plain, '!')) {
            throw new Unavailable(__('The invoice original could not be verified.'));
        }
        return substr($plain, strlen($prefix), $bytes);
    }

    private function prefix(array $record): string
    {
        return 'original-invoice-v1:' . $record['store_id'] . ':' . $record['invoice_id'] . ':' . $record['order_id'] . ':';
    }
}
