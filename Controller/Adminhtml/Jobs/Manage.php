<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Jobs;

use KramKit\PdfStudio\Model\Queue\Access;
use KramKit\PdfStudio\Model\Queue\Repository;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Manage extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::jobs';

    public function __construct(Action\Context $context, private Access $access, private Repository $jobs)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $id = (int)$this->getRequest()->getPostValue('job_id');
            $action = $this->getRequest()->getPostValue('operation');
            $owner = $this->access->owner();
            $job = $this->jobs->owned($owner, $id);
            if ($action === 'retry' && !$this->access->permits($job['kind'], $job['format'])) {
                throw new LocalizedException(__('You cannot reprint these documents.'));
            }
            $this->jobs->operate($owner, $id, is_string($action) ? $action : '');
            $this->messageManager->addSuccessMessage(__('Job #%1 updated.', $id));
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }
        return $this->resultRedirectFactory->create()->setPath('kkpdf/jobs/index');
    }
}
