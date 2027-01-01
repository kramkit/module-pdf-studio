<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Warehouse;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;

class Index extends Action implements HttpGetActionInterface
{
    public function execute()
    {
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Warehouse Picking and Packing'));
        return $page->setHeader('Cache-Control', 'private, no-store', true);
    }
}
