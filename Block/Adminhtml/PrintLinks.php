<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Framework\Registry;
use KramKit\PdfStudio\Model\Settings;

class PrintLinks extends Template
{
    public function __construct(Template\Context $context, private Registry $registry, private Settings $settings, array $data = [])
    {
        parent::__construct($context, $data);
    }

    public function links(): array
    {
        if (!$this->_authorization->isAllowed('KramKit_PdfStudio::print')) {
            return [];
        }
        $links = [];
        $registries = [
            'invoice' => 'current_invoice',
            'shipment' => 'current_shipment',
            'creditmemo' => 'current_creditmemo',
            'order' => 'current_order',
        ];
        foreach ($registries as $type => $key) {
            $entity = $this->registry->registry($key);
            $acl = match ($type) {
                'invoice' => 'Magento_Sales::sales_invoice',
                'shipment' => 'Magento_Sales::shipment',
                'creditmemo' => 'Magento_Sales::sales_creditmemo',
                default => 'Magento_Sales::actions_view',
            };
            if (!$entity || !$entity->getId() || !$this->_authorization->isAllowed($acl)) {
                continue;
            }
            $storeId = (int) $entity->getStoreId();
            if ($storeId <= 0 || !$this->settings->enabled($storeId)) {
                return [];
            }
            $types = $type === 'order' ? ['order', 'proforma', 'gift', 'packing', 'pick', 'return'] : [$type];
            if ($type === 'order') {
                foreach (array_keys(\KramKit\PdfStudio\Model\OrderSet::NAMES) as $kind) {
                    if (\KramKit\PdfStudio\Model\OrderSet::allowed($kind, $this->_authorization)) {
                        $types[] = $kind;
                    }
                }
            }
            foreach ($types as $documentType) {
                $links[$documentType] = $this->getUrl(
                    'kkpdf/printout/view',
                    ['type' => $documentType, 'id' => $entity->getId()]
                );
            }
            if (in_array($type, ['invoice', 'creditmemo'], true) && $this->_authorization->isAllowed('KramKit_PdfStudio::invoice')) {
                foreach (['facturx', 'xrechnung', 'facturx_xml'] as $format) {
                    if ($this->settings->invoice('admin', $format, $storeId, $type)) {
                        $links[$format] = $this->getUrl('kkpdf/printout/view',
                            ['type' => $type, 'id' => $entity->getId(), 'format' => $format]);
                    }
                }
            }
            break;
        }
        return $links;
    }
}
