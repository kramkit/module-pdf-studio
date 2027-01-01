<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Api;

use KramKit\PdfStudio\Api\CustomerDocumentInterface;
use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Invoice\Service;
use KramKit\PdfStudio\Model\Settings;
use KramKit\PdfStudio\Model\Source;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order\Config;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class CustomerDocument implements CustomerDocumentInterface
{
    public function __construct(
        private UserContextInterface $user,
        private StoreManagerInterface $stores,
        private Source $source,
        private Config $orderConfig,
        private Settings $settings,
        private Documents $documents,
        private Service $electronic,
        private LoggerInterface $logger
    ) {
    }

    public function download(string $type, int $entityId, string $format = 'pdf'): string
    {
        $customerId = (int)$this->user->getUserId();
        $store = $this->stores->getStore();
        $storeId = (int)$store->getId();
        $unavailable = new NoSuchEntityException(__('The requested document is unavailable.'));
        if ($this->user->getUserType() !== UserContextInterface::USER_TYPE_CUSTOMER || $customerId < 1
            || $entityId < 1 || $storeId < 1 || !$store->getIsActive()
            || !in_array($type, ['order', 'invoice', 'shipment', 'creditmemo'], true)
            || !($format === 'pdf' ? $this->settings->channel('account', $type, $storeId)
                : $this->settings->invoice('account', $format, $storeId, $type))) {
            throw $unavailable;
        }
        try {
            $entity = $this->source->load($type, $entityId, $storeId);
            $order = $type === 'order' ? $entity : $this->source->load('order', (int)$entity->getOrderId(), $storeId);
            if ((int)$entity->getId() !== $entityId || (int)$entity->getStoreId() !== $storeId
                || (int)$order->getStoreId() !== $storeId || (int)$order->getCustomerId() !== $customerId
                || !in_array($order->getStatus(), $this->orderConfig->getVisibleOnFrontStatuses(), true)) {
                throw $unavailable;
            }
            $bytes = $format === 'pdf' ? $this->documents->render($type, [$entity])
                : $this->electronic->export($format, $entity);
            if ($bytes === '' || strlen($bytes) > 8388608) {
                throw $unavailable;
            }
            return base64_encode($bytes);
        } catch (NoSuchEntityException) {
            throw $unavailable;
        } catch (\Throwable $error) {
            $this->logger->warning('PDF Studio could not prepare an account document.', ['error_type' => $error::class]);
            throw $unavailable;
        }
    }
}
