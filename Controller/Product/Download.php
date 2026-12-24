<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Product;

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\ProductAccess;
use KramKit\PdfStudio\Model\Settings;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Download implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private ResultFactory $results,
        private StoreManagerInterface $stores,
        private ProductRepositoryInterface $products,
        private Settings $settings,
        private ProductAccess $access,
        private Documents $documents,
        private LoggerInterface $logger
    ) {
    }

    public function execute()
    {
        $id = filter_var($this->request->getParam('id'), FILTER_VALIDATE_INT);
        $storeId = (int)$this->stores->getStore()->getId();
        if ($id > 0 && $this->settings->productSheets($storeId)) {
            try {
                $product = $this->products->getById($id, false, $storeId);
                if ($this->access->allows($product)) {
                    $bytes = $this->documents->publicSheet($product);
                    $name = $this->documents->filename('product', $product);
                    return $this->results->create(ResultFactory::TYPE_RAW)
                        ->setHeader('Content-Type', 'application/pdf', true)
                        ->setHeader('Content-Disposition', 'attachment; filename="' . $name . '"', true)
                        ->setHeader('Cache-Control', 'private, no-store', true)
                        ->setContents($bytes);
                }
            } catch (NoSuchEntityException) {
                // Missing and unavailable products use the same response.
            } catch (\Throwable $e) {
                $this->logger->warning('PDF Studio product sheet failed.', ['exception' => $e]);
            }
        }
        return $this->results->create(ResultFactory::TYPE_FORWARD)->forward('noroute');
    }
}
