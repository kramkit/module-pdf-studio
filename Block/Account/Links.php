<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Block\Account;

use Magento\Framework\View\Element\Template;
use Magento\Framework\Registry;
use Magento\Customer\Model\Session;
use KramKit\PdfStudio\Model\Invoice\CreditEligibility;
use KramKit\PdfStudio\Model\Settings;

class Links extends Template
{
    public function __construct(
        Template\Context $context,
        private Registry $registry,
        private Session $session,
        private Settings $settings,
        private \Magento\Sales\Model\Order\Config $orderConfig,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function links(): array
    {
        $order = $this->registry->registry('current_order');
        if (
            !$order || !$this->session->isLoggedIn() || !(int) $order->getCustomerId()
            || (int) $order->getCustomerId() !== (int) $this->session->getCustomerId()
            || !in_array($order->getStatus(), $this->orderConfig->getVisibleOnFrontStatuses(), true)
        ) {
            return [];
        }
        if ((int) $order->getStoreId() <= 0) {
            return [];
        }
        $groups = [
            'order' => [$order],
            'invoice' => $order->getInvoiceCollection(),
            'shipment' => $order->getShipmentsCollection(),
            'creditmemo' => $order->getCreditmemosCollection(),
        ];
        $links = [];
        foreach ($groups as $type => $entities) {
            foreach ($entities as $entity) {
                if ($this->settings->channel('account', $type, (int) $order->getStoreId())) {
                    $links[] = [
                        'type' => $type,
                        'number' => $entity->getIncrementId(),
                        'url' => $this->getUrl('kkpdf/account/download', ['type' => $type, 'id' => $entity->getId()]),
                    ];
                }
                if ($type === 'creditmemo' && CreditEligibility::issue($entity) !== null) {
                    continue;
                }
                if (in_array($type, ['invoice', 'creditmemo'], true)) {
                    foreach (['facturx', 'xrechnung', 'facturx_xml'] as $format) {
                        if ($this->settings->invoice('account', $format, (int)$order->getStoreId(), $type)) {
                            $links[] = ['type' => $type, 'format' => $format, 'number' => $entity->getIncrementId(),
                                'url' => $this->getUrl('kkpdf/account/download', ['type' => $type, 'id' => $entity->getId(), 'format' => $format])];
                        }
                    }
                }
            }
        }
        return $links;
    }
}
