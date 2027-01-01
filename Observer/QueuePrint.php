<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Observer;

use KramKit\PdfStudio\Model\Printing\Repository;
use KramKit\PdfStudio\Model\Printing\Rules;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

class QueuePrint implements ObserverInterface
{
    private const TYPES = ['sales_order' => 'order', 'sales_order_invoice' => 'invoice',
        'sales_order_shipment' => 'shipment', 'sales_order_creditmemo' => 'creditmemo'];
    private \WeakMap $created;

    public function __construct(private Rules $rules, private Repository $jobs, private LoggerInterface $logger)
    {
        $this->created = new \WeakMap();
    }

    public function execute(Observer $observer): void
    {
        $name = (string)$observer->getEvent()->getName();
        $before = str_ends_with($name, '_save_before');
        $prefix = substr($name, 0, -strlen($before ? '_save_before' : '_save_commit_after'));
        $type = self::TYPES[$prefix] ?? '';
        $record = $observer->getEvent()->getData($type);
        if (!$type || !is_object($record)) {
            return;
        }
        if ($before) {
            if (!$record->getId()) {
                $this->created[$record] = true;
            }
            return;
        }
        if (!isset($this->created[$record])) {
            return;
        }
        unset($this->created[$record]);
        $id = (int)$record->getId();
        $store = (int)$record->getStoreId();
        if ($id < 1 || $store < 1) {
            return;
        }
        try {
            $order = $type === 'order' ? $record : $record->getOrder();
            if (!$order || (int)$order->getStoreId() !== $store) {
                return;
            }
            $event = $type . '_created';
            foreach ($this->rules->matching($store, $event, (int)$order->getCustomerGroupId()) as $rule) {
                $this->jobs->enqueue($store, $id, $rule);
            }
        } catch (\Throwable $error) {
            $this->logger->warning('PDF Studio could not queue automatic printing.', [
                'type' => $type, 'store' => $store, 'error_type' => $error::class
            ]);
        }
    }
}
