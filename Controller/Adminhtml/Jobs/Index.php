<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Jobs;

use KramKit\PdfStudio\Block\Adminhtml\Jobs;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::jobs';

    public function execute()
    {
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        if ($this->getRequest()->isXmlHttpRequest()) {
            $block = $page->getLayout()->createBlock(Jobs::class);
            return $this->resultFactory->create(ResultFactory::TYPE_RAW)
                ->setHeader('Cache-Control', 'private, no-store', true)
                ->setHeader('Content-Type', 'text/html; charset=UTF-8', true)
                ->setContents($block->setTemplate('KramKit_PdfStudio::jobs.phtml')->toHtml());
        }
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Print Jobs and History'));
        return $page->setHeader('Cache-Control', 'private, no-store', true);
    }
}
