<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Printout;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\OrderSet;

class View extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::print';
    public function __construct(
        Action\Context $context,
        private OrderRepositoryInterface $orders,
        private InvoiceRepositoryInterface $invoices,
        private ShipmentRepositoryInterface $shipments,
        private CreditmemoRepositoryInterface $creditmemos,
        private Documents $documents,
        private \KramKit\PdfStudio\Model\Settings $settings,
        private \KramKit\PdfStudio\Model\Invoice\Service $invoiceExport
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $type = (string) $this->getRequest()->getParam('type');
        $id = (int) $this->getRequest()->getParam('id');
        $format = (string) $this->getRequest()->getParam('format', '');
        $orderTypes = [...array_keys(OrderSet::NAMES), 'order', 'proforma', 'gift', 'packing', 'pick', 'return'];
        $acl = match ($type) {
            'invoice' => 'Magento_Sales::sales_invoice', 'shipment' => 'Magento_Sales::shipment',
            'creditmemo' => 'Magento_Sales::sales_creditmemo', default => 'Magento_Sales::actions_view',
        };
        if (
            $id < 1 || (!in_array($type, $orderTypes, true) && !in_array($type, ['invoice', 'shipment', 'creditmemo'], true))
            || (isset(OrderSet::NAMES[$type]) && !OrderSet::allowed($type, $this->_authorization))
            || !$this->_authorization->isAllowed($acl)
            || ($format !== '' && (!in_array($type, ['invoice', 'creditmemo'], true) || !in_array($format, ['facturx', 'xrechnung', 'facturx_xml'], true)
                || !$this->_authorization->isAllowed('KramKit_PdfStudio::invoice')))
        ) {
            return $this->resultFactory->create(\Magento\Framework\Controller\ResultFactory::TYPE_FORWARD)->forward('denied');
        }
        try {
            $repository = match ($type) {
                'invoice' => $this->invoices, 'shipment' => $this->shipments,
                'creditmemo' => $this->creditmemos, default => $this->orders
            };
            $entity = $repository->get($id);
            if ($format !== '' && !$this->settings->invoice('admin', $format, (int)$entity->getStoreId(), $type)) {
                return $this->resultFactory->create(\Magento\Framework\Controller\ResultFactory::TYPE_FORWARD)->forward('denied');
            }
            $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $format === ''
                ? $this->documents->filename($type, $entity) : $this->invoiceExport->filename($format, $entity));
            $result = $this->resultFactory->create(\Magento\Framework\Controller\ResultFactory::TYPE_RAW);
            $result->setHeader('Content-Type', $format === '' ? 'application/pdf' : $this->invoiceExport->mime($format), true);
            $result->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"', true);
            $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
            return $result->setContents($format === '' ? $this->documents->render($type, [$entity])
                : $this->invoiceExport->export($format, $entity));
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->resultRedirectFactory->create()->setRefererUrl();
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(__('Unable to generate the document.'));
            return $this->resultRedirectFactory->create()->setRefererUrl();
        }
    }
}
