<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Jobs;

use KramKit\PdfStudio\Model\Queue\Access;
use KramKit\PdfStudio\Model\Queue\Policy;
use KramKit\PdfStudio\Model\Queue\Repository;
use KramKit\PdfStudio\Model\Queue\Selection;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;

class Submit extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::jobs';

    public function __construct(
        Action\Context $context,
        private Access $access,
        private Repository $jobs,
        private Selection $selection
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $request = $this->getRequest();
        try {
            $owner = $this->access->owner();
            $origin = $request->getParam('origin');
            if (is_string($origin) && isset(Policy::GROUPS[$origin])) {
                if (!$this->access->permits($origin, 'pdf')) {
                    throw new LocalizedException(__('You cannot print from this grid.'));
                }
                $filters = (array)$request->getParam('filters', []);
                $store = (int)($filters['store_id'] ?? $request->getParam('store'));
                $this->selection->fromGrid($origin, $store);
                $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
                $page->addHandle('kkpdf_jobs_index');
                $page->setActiveMenu(self::ADMIN_RESOURCE);
                $page->getConfig()->getTitle()->prepend(__('Prepare print job'));
                return $page->setHeader('Cache-Control', 'private, no-store', true);
            }
            $output = $request->getPostValue('output');
            $ids = $request->getPostValue('ids');
            if (!is_string($output) || !is_string($ids) || strlen($ids) > 4000) {
                throw new LocalizedException(__('Check the document type and record selection.'));
            }
            [$type, $format] = array_pad(explode('/', $output, 2), 2, '');
            $origin = Policy::origin($type);
            if (!isset(Policy::formats($type)[$format]) || !$this->access->permits($type, $format)) {
                throw new LocalizedException(__('You cannot queue this format.'));
            }
            $records = $this->selection->records($origin, preg_split('/[,\s]+/', trim($ids)), (int)$request->getPostValue('store'));
            $id = $this->jobs->submit($owner, $type, $format, $records);
            $this->messageManager->addSuccessMessage(__('Job #%1 queued for %2 records.', $id, count($records)));
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('Unable to queue the selection. Check the source grid and try again.'));
        }
        return $this->resultRedirectFactory->create()->setPath('kkpdf/jobs/index');
    }
}
