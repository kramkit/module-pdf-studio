<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Plugin;

use KramKit\PdfStudio\Model\Settings;
use Magento\Framework\AuthorizationInterface;
use Magento\Store\Model\StoreManagerInterface;

class GridActions
{
    public function __construct(
        private Settings $settings,
        private AuthorizationInterface $authorization,
        private StoreManagerInterface $stores
    ) {
    }

    public function afterGetChildComponents(object $subject, array $children): array
    {
        $actions = preg_grep('/^kkpdf_/', array_keys($children));
        if (!$actions) {
            return $children;
        }
        foreach ($actions as $action) {
            $credit = str_starts_with($action, 'kkpdf_credit_');
            $queue = str_starts_with($action, 'kkpdf_queue_');
            $suffix = substr($action, strlen($credit ? 'kkpdf_credit_' : 'kkpdf_'));
            $format = isset(\KramKit\PdfStudio\Model\Invoice\Service::FORMATS[$suffix]) ? $suffix : null;
            $kind = $credit ? 'creditmemo' : 'invoice';
            $resource = match ($queue ? substr($action, strlen('kkpdf_queue_')) : $kind) {
                'invoice' => 'Magento_Sales::sales_invoice',
                'creditmemo' => 'Magento_Sales::sales_creditmemo',
                'shipment' => 'Magento_Sales::shipment',
                'product' => 'Magento_Catalog::products',
                default => 'Magento_Sales::actions_view'
            };
            $allowed = $this->authorization->isAllowed('KramKit_PdfStudio::print')
                && (!isset(\KramKit\PdfStudio\Model\OrderSet::NAMES[$suffix])
                    || \KramKit\PdfStudio\Model\OrderSet::allowed($suffix, $this->authorization))
                && ($action !== 'kkpdf_stock' || ($this->authorization->isAllowed('Magento_Catalog::products')
                    && $this->authorization->isAllowed(\KramKit\PdfStudio\Controller\Adminhtml\Catalog\Stock::STOCK_RESOURCE)))
                && (!$queue || $this->authorization->isAllowed('KramKit_PdfStudio::jobs'))
                && (!$format || $this->authorization->isAllowed('KramKit_PdfStudio::invoice'))
                && ((!$queue && !$format) || $this->authorization->isAllowed($resource));
            $enabled = false;
            if ($allowed) {
                foreach ($this->stores->getStores() as $store) {
                    $id = (int)$store->getId();
                    if ($format === null ? $this->settings->enabled($id) : $this->settings->invoice('admin', $format, $id, $kind)) {
                        $enabled = true;
                        break;
                    }
                }
            }
            if (!$enabled) {
                unset($children[$action]);
            }
        }
        return $children;
    }
}
