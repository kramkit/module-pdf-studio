<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Printout;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Ui\Component\MassAction\Filter;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as Orders;
use Magento\Sales\Model\ResourceModel\Order\Invoice\CollectionFactory as Invoices;
use Magento\Sales\Model\ResourceModel\Order\Shipment\CollectionFactory as Shipments;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo\CollectionFactory as Creditmemos;
use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\OrderSet;

class Mass extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::print';

    public function __construct(
        Action\Context $context,
        private Filter $filter,
        private Orders $orders,
        private Invoices $invoices,
        private Shipments $shipments,
        private Creditmemos $creditmemos,
        private Documents $documents,
        private \KramKit\PdfStudio\Model\Settings $settings,
        private \KramKit\PdfStudio\Model\Invoice\Service $invoiceExport
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $type = (string) $this->getRequest()->getParam('type');
        $format = (string) $this->getRequest()->getParam('format', '');
        $orderTypes = [...array_keys(OrderSet::NAMES), 'order', 'proforma', 'gift', 'packing', 'pick', 'return', 'pickrun'];
        $resource = match ($type) {
            'invoice' => 'Magento_Sales::sales_invoice',
            'shipment' => 'Magento_Sales::shipment',
            'creditmemo' => 'Magento_Sales::sales_creditmemo',
            default => 'Magento_Sales::actions_view',
        };
        if (
            (!in_array($type, $orderTypes, true) && !in_array($type, ['invoice', 'shipment', 'creditmemo'], true))
            || (isset(OrderSet::NAMES[$type]) && !OrderSet::allowed($type, $this->_authorization))
            || !$this->_authorization->isAllowed($resource)
            || ($format !== '' && (!in_array($type, ['invoice', 'creditmemo'], true) || !in_array($format, ['facturx', 'xrechnung', 'facturx_xml'], true)
                || !$this->_authorization->isAllowed('KramKit_PdfStudio::invoice')))
        ) {
            return $this->resultFactory->create(\Magento\Framework\Controller\ResultFactory::TYPE_FORWARD)->forward('denied');
        }
        try {
            $factory = match ($type) {
                'invoice' => $this->invoices,
                'shipment' => $this->shipments,
                'creditmemo' => $this->creditmemos,
                default => $this->orders,
            };
            $collection = $this->filter->getCollection($factory->create());
            if (!$collection->getSize() || $collection->getSize() > ($format === '' ? 50 : 20)) {
                throw new \Magento\Framework\Exception\LocalizedException(__('Select between 1 and %1 documents.', $format === '' ? 50 : 20));
            }
            $entities = array_values($collection->getItems());
            if ($format !== '') {
                return $this->invoiceZip($format, $entities, $type);
            }
            $filename = $type === 'pickrun' ? 'picking-list.pdf' : $this->documents->filename($type, $entities[0]);
            $result = $this->resultFactory->create(\Magento\Framework\Controller\ResultFactory::TYPE_RAW);
            $result->setHeader('Content-Type', 'application/pdf', true);
            $result->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"', true);
            $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
            return $result->setContents($type === 'pickrun'
                ? $this->documents->consolidatedPick($entities)
                : $this->documents->render($type, $entities));
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->resultRedirectFactory->create()->setRefererUrl();
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(__('Unable to generate the selected documents.'));
            return $this->resultRedirectFactory->create()->setRefererUrl();
        }
    }
    private function invoiceZip(string $format, array $entities, string $type)
    {
        foreach ($entities as $entity) {
            if (!$this->settings->invoice('admin', $format, (int)$entity->getStoreId(), $type)) {
                throw new \Magento\Framework\Exception\LocalizedException(__('This electronic format is not enabled for every selected store.'));
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        if ($path === false) {
            throw new \RuntimeException('Unable to create archive.');
        }
        $zip = new \ZipArchive();
        $opened = false;
        try {
            if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Unable to open archive.');
            }
            $opened = true;
            foreach ($entities as $index => $entity) {
                $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $this->invoiceExport->filename($format, $entity));
                if (!$zip->addFromString(($index + 1) . '-' . $name, $this->invoiceExport->export($format, $entity))) {
                    throw new \RuntimeException('Unable to add invoice to archive.');
                }
            }
            if (!$zip->close()) {
                $opened = false;
                throw new \RuntimeException('Unable to finish archive.');
            }
            $opened = false;
            $bytes = file_get_contents($path);
            if ($bytes === false) {
                throw new \RuntimeException('Unable to read archive.');
            }
            $result = $this->resultFactory->create(\Magento\Framework\Controller\ResultFactory::TYPE_RAW);
            $result->setHeader('Content-Type', 'application/zip', true);
            $result->setHeader('Content-Disposition', 'attachment; filename="' . ($type === 'creditmemo' ? 'creditmemos.zip' : 'invoices.zip') . '"', true);
            $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
            return $result->setContents($bytes);
        } finally {
            if ($opened) {
                $zip->close();
            }
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

}
