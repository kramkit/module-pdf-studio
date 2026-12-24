<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Catalog;

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Source;
use Magento\Backend\App\Action;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Ui\Component\MassAction\Filter;
use Psr\Log\LoggerInterface;

class Mass extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::print';

    public function __construct(
        Action\Context $context,
        private Filter $filter,
        private CollectionFactory $collections,
        private Source $source,
        private Documents $documents,
        private LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $type = $this->getRequest()->getParam('type');
        if (!$this->_authorization->isAllowed('Magento_Catalog::products')
            || !in_array($type, Schema::CATALOG, true)) {
            return $this->resultFactory->create(ResultFactory::TYPE_FORWARD)->forward('denied');
        }
        try {
            $selection = $this->filter->getCollection($this->collections->create());
            if (!$selection->getSize() || $selection->getSize() > 50) {
                throw new LocalizedException(__('Select between 1 and 50 products.'));
            }
            $filters = (array)$this->getRequest()->getParam('filters', []);
            $storeId = (int)($filters['store_id'] ?? $this->getRequest()->getParam('store'));
            $products = [];
            foreach ($selection->getAllIds() as $id) {
                $products[] = $this->source->load($type, (int)$id, $storeId);
            }
            $bytes = $this->documents->render($type, $products);
            $name = $this->documents->filename($type, $products[0]);
            return $this->resultFactory->create(ResultFactory::TYPE_RAW)
                ->setHeader('Content-Type', 'application/pdf', true)
                ->setHeader('Content-Disposition', 'attachment; filename="' . $name . '"', true)
                ->setHeader('Cache-Control', 'private, no-store', true)
                ->setContents($bytes);
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('PDF Studio catalog export failed.', ['exception' => $e]);
            $this->messageManager->addErrorMessage(__('Unable to generate the catalog.'));
        }
        return $this->resultRedirectFactory->create()->setRefererUrl();
    }
}
