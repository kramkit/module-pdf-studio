<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Plugin;

/** Keeps the sales entity scoped to a single sender invocation, including cron sends. */
class EmailContext
{
    private array $stack = [];

    public function aroundSend($subject, callable $proceed, $entity, $forceSyncMode = false)
    {
        $type = match (true) {
            $subject instanceof \Magento\Sales\Model\Order\Email\Sender\InvoiceSender => 'invoice',
            $subject instanceof \Magento\Sales\Model\Order\Email\Sender\ShipmentSender => 'shipment',
            $subject instanceof \Magento\Sales\Model\Order\Email\Sender\CreditmemoSender => 'creditmemo',
            $subject instanceof \Magento\Sales\Model\Order\Email\Sender\OrderSender => 'order',
            default => null,
        };
        $this->stack[] = [$type, $entity];
        try {
            return $proceed($entity, $forceSyncMode);
        } finally {
            array_pop($this->stack);
        }
    }

    public function current(): ?array
    {
        return $this->stack ? $this->stack[array_key_last($this->stack)] : null;
    }
}
