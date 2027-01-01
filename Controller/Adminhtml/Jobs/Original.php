<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Jobs;

use KramKit\PdfStudio\Model\Archive\Originals;
use KramKit\PdfStudio\Model\Queue\Access;
use KramKit\PdfStudio\Model\Queue\DocumentCenter;
use KramKit\PdfStudio\Model\Queue\Journal;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;

class Original extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::history';

    public function __construct(
        Action\Context $context,
        private Access $access,
        private Journal $journal,
        private DocumentCenter $center,
        private Originals $originals,
        private \KramKit\PdfStudio\Model\Archive\ElectronicOriginals $electronic
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $owner = $this->access->owner();
            $id = $this->getRequest()->getPostValue('event_id');
            if (!is_string($id) || !ctype_digit($id) || !$this->access->audit()) {
                throw new LocalizedException(__('You cannot download this original.'));
            }
            $events = $this->journal->events(null, ['event_id' => $id], 0, 1);
            $event = $this->center->decorate($events)[0] ?? null;
            if (empty($event['original'])) {
                throw new LocalizedException(__('No preserved document is available for this event.'));
            }
            $kind = $event['kind'];
            $format = $event['format'];
            $record = (int)$event['record_id'];
            $store = (int)$event['store_id'];
            $bytes = $format === 'pdf' ? $this->originals->export($store, $record)
                : $this->electronic->export($kind, $record, $store, $format);
            $pdf = in_array($format, ['pdf', 'facturx'], true);
            $filename = 'original-' . $kind . '-' . $record . '-' . $format . ($pdf ? '.pdf' : '.xml');
            $this->journal->record([
                'owner_id' => $owner, 'kind' => $kind, 'format' => $format, 'total' => 1, 'bytes' => strlen($bytes),
                'store_id' => $event['store_id'], 'record_id' => $event['record_id']
            ], 'downloaded', 'admin');
            return $this->resultFactory->create(ResultFactory::TYPE_RAW)
                ->setHeader('Cache-Control', 'private, no-store', true)
                ->setHeader('Content-Type', $pdf ? 'application/pdf' : 'application/xml', true)
                ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"', true)
                ->setContents($bytes);
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('Unable to retrieve the original document.'));
        }
        return $this->resultRedirectFactory->create()->setPath('kkpdf/jobs/index');
    }
}
