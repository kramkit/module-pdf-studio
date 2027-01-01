<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Jobs;

use KramKit\PdfStudio\Model\Printing\Repository;
use KramKit\PdfStudio\Model\Queue\Access;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class RetryPrint extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::destinations';

    public function __construct(Action\Context $context, private Access $access, private Repository $jobs)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $this->access->owner();
            $value = $this->getRequest()->getPostValue('job_id');
            $id = is_string($value) && ctype_digit($value) ? (int)$value : 0;
            $job = $id > 0 ? ($this->jobs->listing($id)[0] ?? null) : null;
            if (!$job || !$this->access->permits($job['document'], 'pdf') || !$this->jobs->retry($id)) {
                throw new LocalizedException(__('Select a failed print job you have permission to retry.'));
            }
            $this->messageManager->addSuccessMessage(__('Automatic print job #%1 queued again.', $id));
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        }
        return $this->resultRedirectFactory->create()->setPath('kkpdf/jobs/index');
    }
}
