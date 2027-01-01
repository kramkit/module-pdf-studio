<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Studio;

use Magento\Backend\App\Action;
use Magento\Csp\Api\CspAwareActionInterface;
use Magento\Csp\Model\Policy\FetchPolicy;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;

class Index extends Action implements HttpGetActionInterface, CspAwareActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::edit';

    /** Restrict local PDF frames to the Studio page. Preserve the other policies and source lists. */
    public function modifyCsp(array $appliedPolicies): array
    {
        $appliedPolicies[] = new FetchPolicy('frame-src', false, [], ['blob']);
        return $appliedPolicies;
    }

    public function execute()
    {
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu('KramKit_PdfStudio::studio');
        $page->getConfig()->getTitle()->prepend(__('KramKit PDF Studio'));
        return $page;
    }
}
