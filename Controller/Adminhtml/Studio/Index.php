<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Studio;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::edit';

    public function execute()
    {
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu('KramKit_PdfStudio::studio');
        $page->getConfig()->getTitle()->prepend(__('KramKit PDF Studio'));
        return $page;
    }
}
