<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Catalog;

use KramKit\PdfStudio\Model\Data\StockSheet;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Zpl;
use KramKit\PdfStudio\Model\Settings;
use Magento\Backend\App\Action;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Ui\Component\MassAction\Filter;
use Psr\Log\LoggerInterface;

class Stock extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::print';
    public const STOCK_RESOURCE = 'Magento_InventorySalesApi::stock';

    public function __construct(
        Action\Context $context,
        private Filter $filter,
        private CollectionFactory $collections,
        private StoreManagerInterface $stores,
        private Settings $settings,
        private StockSheet $stockSheet,
        private Renderer $renderer,
        private LoggerInterface $logger,
        private Zpl $zpl
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('Magento_Catalog::products')
            && $this->_authorization->isAllowed(self::STOCK_RESOURCE);
    }

    public function execute()
    {
        $request = $this->getRequest();
        if (!$this->_isAllowed() || $request->getParam('namespace') !== 'product_listing') {
            return $this->resultFactory->create(ResultFactory::TYPE_FORWARD)->forward('denied');
        }
        try {
            $filters = $request->getParam('filters', []);
            $requested = is_array($filters) ? ($filters['store_id'] ?? '') : null;
            if ($requested === '') {
                $requested = 0;
            }
            $storeId = (is_string($requested) || is_int($requested))
                ? filter_var($requested, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
            if ($storeId === false) {
                throw new LocalizedException(__('Select an available store view.'));
            }
            $store = $storeId === 0 ? $this->stores->getDefaultStoreView() : $this->stores->getStore($storeId);
            if (!$store || !(int)$store->getId() || !(int)$store->getWebsiteId()) {
                throw new LocalizedException(__('Select a store view assigned to a website.'));
            }
            if (!$this->settings->enabled((int)$store->getId())) {
                throw new LocalizedException(__('Enable PDF Studio for this store view first.'));
            }
            $selection = $this->filter->getCollection($this->collections->create());
            $count = $selection->getSize();
            if ($count < 1 || $count > StockSheet::LIMIT) {
                throw new LocalizedException(__('Select between 1 and %1 products.', StockSheet::LIMIT));
            }
            // Apply the website scope before reading product attributes or resolving quantity.
            $products = $selection->addStoreFilter((int)$store->getId())->addAttributeToSelect('name')->getItems();
            if (count($products) !== $count) {
                throw new LocalizedException(__('Choose a store view on the website that carries all selected products.'));
            }
            $format = $request->getParam('format', 'pdf');
            if (!in_array($format, ['pdf', 'zpl'], true)) {
                throw new LocalizedException(__('Choose PDF or Zebra ZPL for this stock export.'));
            }
            $sheet = $this->stockSheet->sheet($store, $products);
            $zebra = $format === 'zpl';
            $bytes = $zebra ? $this->zpl->render($sheet[1]['items'], array_filter([
                'dpi' => $request->getParam('dpi'), 'width_mm' => $request->getParam('width_mm'),
                'height_mm' => $request->getParam('height_mm'), 'copies' => $request->getParam('copies')
            ], static fn($value): bool => $value !== null)) : $this->renderer->render([$sheet]);
            return $this->resultFactory->create(ResultFactory::TYPE_RAW)
                ->setHeader('Content-Type', $zebra ? 'application/octet-stream' : 'application/pdf', true)
                ->setHeader('Content-Disposition', $zebra ? 'attachment; filename="warehouse-stock-labels.zpl"'
                    : 'attachment; filename="warehouse-stock-worksheet.pdf"', true)
                ->setHeader('Cache-Control', 'private, no-store', true)
                ->setContents($bytes);
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('PDF Studio warehouse stock worksheet failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Unable to generate the warehouse stock worksheet.'));
        }
        return $this->resultRedirectFactory->create()->setRefererUrl();
    }
}
