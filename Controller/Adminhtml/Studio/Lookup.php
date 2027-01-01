<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Studio;

use KramKit\PdfStudio\Model\Data\RecordLookup;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Source;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Lookup extends Action
{
    public function __construct(
        Context $context,
        Repository $profiles,
        Schema $schema,
        LoggerInterface $logger,
        private Source $source,
        private RecordLookup $lookup
    ) {
        parent::__construct($context, $profiles, $schema, $logger);
    }

    protected function process(): array
    {
        $type = $this->field('type');
        if (!isset(Schema::TYPES[$type])) {
            throw new LocalizedException(__('Select an available document type.'));
        }
        if (!$this->_authorization->isAllowed('KramKit_PdfStudio::print')
            || !$this->_authorization->isAllowed($this->source->acl($type))) {
            throw new LocalizedException(__('You cannot look up these records. Choose sample data.'));
        }
        $storeId = filter_var($this->field('store_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 65535]
        ]);
        if ($storeId === false) {
            throw new LocalizedException(__('Choose an available store view.'));
        }
        $scenario = $this->field('scenario');
        return ['records' => $this->lookup->find(
            $type,
            $storeId,
            $this->field('query'),
            $scenario === '' ? 'recent' : $scenario
        )];
    }
}
