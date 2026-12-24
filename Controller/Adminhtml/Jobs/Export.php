<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Jobs;

use KramKit\PdfStudio\Model\Queue\History;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;

class Export extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::jobs';

    public function __construct(Action\Context $context, private History $history)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $csv = History::csv($this->history->rows(1, 5001));
            return $this->resultFactory->create(ResultFactory::TYPE_RAW)
                ->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
                ->setHeader('Content-Disposition', 'attachment; filename="export-history-' . gmdate('Y-m-d') . '.csv"', true)
                ->setHeader('Cache-Control', 'private, no-store', true)->setContents($csv);
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->resultRedirectFactory->create()->setPath('kkpdf/jobs/index', ['_query' => $this->history->filters()]);
        }
    }
}
