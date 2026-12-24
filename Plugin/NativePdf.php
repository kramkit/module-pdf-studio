<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Plugin;

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Settings;
use Psr\Log\LoggerInterface;

/** Replaces native PDFs only when every selected document can be rendered together. */
class NativePdf
{
    public function __construct(
        private Documents $documents,
        private Settings $settings,
        private LoggerInterface $logger
    ) {
    }

    public function aroundGetPdf($subject, callable $proceed, $entities = [])
    {
        $entities = is_array($entities) ? $entities : iterator_to_array($entities);
        if (!$entities) {
            return $proceed($entities);
        }
        if ($subject instanceof \Magento\Sales\Model\Order\Pdf\Invoice) {
            $type = 'invoice';
        } elseif ($subject instanceof \Magento\Sales\Model\Order\Pdf\Shipment) {
            $type = 'shipment';
        } elseif ($subject instanceof \Magento\Sales\Model\Order\Pdf\Creditmemo) {
            $type = 'creditmemo';
        } else {
            return $proceed($entities);
        }
        try {
            $replace = count($entities) <= 50;
            $protected = $type === 'invoice' && array_filter($entities, fn($entity) =>
                $this->settings->channel('native', $type, (int)$entity->getStoreId())
                && $this->settings->preserveInvoicePdf((int)$entity->getStoreId()));
            foreach ($entities as $entity) {
                if (
                    (int) $entity->getStoreId() <= 0
                    || !$this->settings->channel('native', $type, (int) $entity->getStoreId())
                ) {
                    $replace = false;
                    break;
                }
            }
            if (!$replace && $protected) {
                throw new \KramKit\PdfStudio\Model\Archive\Unavailable(__('Print preserved invoices separately from other store views in groups of 50 or fewer.'));
            }
            if ($replace) {
                $bytes = $this->documents->render($type, $entities);
                return $protected && count($entities) === 1
                    ? new \KramKit\PdfStudio\Model\Layout\OriginalPdf($bytes)
                    : \Zend_Pdf::parse($bytes);
            }
        } catch (\KramKit\PdfStudio\Model\Archive\Unavailable $error) {
            throw $error;
        } catch (\Throwable $e) {
            if ($type === 'invoice' && array_filter($entities, fn($entity) =>
                $this->settings->preserveInvoicePdf((int)$entity->getStoreId()))) {
                throw new \Magento\Framework\Exception\LocalizedException(__('Unable to load the preserved invoice.'));
            }
            $this->logger->warning('PDF Studio native rendering failed; using the standard PDF.', ['exception' => $e]);
        }
        return $proceed($entities);
    }
}
