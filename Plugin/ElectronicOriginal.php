<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Plugin;

use KramKit\PdfStudio\Model\Archive\ElectronicOriginals;
use KramKit\PdfStudio\Model\Invoice\Service;
use KramKit\PdfStudio\Model\Settings;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Store\Model\ScopeInterface;

class ElectronicOriginal
{
    public function __construct(
        private ElectronicOriginals $archive,
        private Settings $settings,
        private ScopeConfigInterface $config
    ) {
    }

    public function aroundExport(Service $subject, callable $proceed, string $format, object $invoice, ?array $profile = null): string
    {
        // The Studio passes its review profile explicitly. All issuance channels use the published profile.
        if ($profile !== null) {
            return $proceed($format, $invoice, $profile);
        }
        $storeId = (int)$invoice->getStoreId();
        $type = $invoice instanceof Creditmemo ? 'creditmemo' : 'invoice';
        if (!$this->settings->invoice('admin', $format, $storeId, $type)
            || !$this->config->isSetFlag('kramkit_pdf/archive/electronic', ScopeInterface::SCOPE_STORE, $storeId)) {
            return $proceed($format, $invoice, $profile);
        }
        return $this->archive->issue($format, $invoice, static fn(): string => $proceed($format, $invoice, $profile));
    }
}
