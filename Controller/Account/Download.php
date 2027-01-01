<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Account;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Customer\Model\Session;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Settings;
use Psr\Log\LoggerInterface;

// The account-page interceptor can return void for guests. This download must always return a result.
class Download implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private ResultFactory $results,
        private Session $session,
        private OrderRepositoryInterface $orders,
        private InvoiceRepositoryInterface $invoices,
        private ShipmentRepositoryInterface $shipments,
        private CreditmemoRepositoryInterface $creditmemos,
        private Documents $documents,
        private Settings $settings,
        private LoggerInterface $logger,
        private \Magento\Sales\Model\Order\Config $orderConfig,
        private \KramKit\PdfStudio\Model\Invoice\Service $invoiceExport
    ) {
    }

    public function execute()
    {
        if (!$this->session->isLoggedIn() || (int)$this->session->getCustomerId() < 1) {
            return $this->results->create(ResultFactory::TYPE_FORWARD)->forward('noroute');
        }
        $type = $this->request->getParam('type');
        $rawId = $this->request->getParam('id');
        $format = $this->request->getParam('format', '') ?? '';
        if ((!is_string($rawId) && !is_int($rawId))
            || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$rawId)
            || !in_array($type, ['order', 'invoice', 'shipment', 'creditmemo'], true)) {
            return $this->results->create(ResultFactory::TYPE_FORWARD)->forward('noroute');
        }
        $id = (int)$rawId;
        if ($format !== '' && (!in_array($type, ['invoice', 'creditmemo'], true) || !in_array($format, ['facturx', 'xrechnung', 'facturx_xml'], true))) {
            return $this->results->create(ResultFactory::TYPE_FORWARD)->forward('noroute');
        }
        try {
            $repository = match ($type) {
                'order' => $this->orders,
                'invoice' => $this->invoices,
                'shipment' => $this->shipments,
                'creditmemo' => $this->creditmemos,
            };
            $entity = $repository->get($id);
            $order = $type === 'order' ? $entity : $this->orders->get($entity->getOrderId());
            if (
                !(int) $order->getCustomerId() || (int) $order->getCustomerId() !== (int) $this->session->getCustomerId()
                || !in_array($order->getStatus(), $this->orderConfig->getVisibleOnFrontStatuses(), true)
                || (int) $order->getStoreId() <= 0
                || !($format === '' ? $this->settings->channel('account', $type, (int) $order->getStoreId())
                    : $this->settings->invoice('account', $format, (int) $order->getStoreId(), $type))
            ) {
                return $this->results->create(ResultFactory::TYPE_FORWARD)->forward('noroute');
            }
            $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $format === ''
                ? $this->documents->filename($type, $entity) : $this->invoiceExport->filename($format, $entity));
            $result = $this->results->create(ResultFactory::TYPE_RAW);
            $result->setHeader('Content-Type', $format === '' ? 'application/pdf' : $this->invoiceExport->mime($format), true);
            $result->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"', true);
            $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
            return $result->setContents($format === '' ? $this->documents->render($type, [$entity])
                : $this->invoiceExport->export($format, $entity));
        } catch (\Throwable $e) {
            $this->logger->warning('PDF Studio account download failed.');
            return $this->results->create(ResultFactory::TYPE_FORWARD)->forward('noroute');
        }
    }
}
