<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Jobs;

use KramKit\PdfStudio\Model\Queue\Access;
use KramKit\PdfStudio\Model\Queue\Repository;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;

class Download extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::jobs';

    public function __construct(Action\Context $context, private Access $access, private Repository $jobs)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $id = (int)$this->getRequest()->getParam('job_id');
            $owner = $this->access->owner();
            $job = $this->jobs->owned($owner, $id);
            if (!$this->access->permits($job['kind'], $job['format'])) {
                throw new LocalizedException(__('You cannot download this archive.'));
            }
            $bytes = $this->jobs->download($owner, $id);
            return $this->resultFactory->create(ResultFactory::TYPE_RAW)
                ->setHeader('Cache-Control', 'private, no-store', true)
                ->setHeader('Content-Type', 'application/zip', true)
                ->setHeader('Content-Disposition', 'attachment; filename="print-job-' . $id . '.zip"', true)
                ->setContents($bytes);
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('Unable to retrieve the archive. Queue the documents again.'));
        }
        return $this->resultRedirectFactory->create()->setPath('kkpdf/jobs/index');
    }
}
