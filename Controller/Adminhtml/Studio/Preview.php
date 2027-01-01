<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Studio;

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Layout\Background;
use KramKit\PdfStudio\Model\Invoice\Service;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Source;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Preview extends Action
{
    public function __construct(
        Context $context,
        Repository $profiles,
        Schema $schema,
        LoggerInterface $logger,
        private Source $source,
        private Documents $documents,
        private Service $invoices
    ) {
        parent::__construct($context, $profiles, $schema, $logger);
    }

    protected function process()
    {
        $profile = $this->schema->decode($this->field('config'));
        $format = $this->field('format') ?: 'pdf';
        if ($format === 'layout_check') {
            return ['pages' => Background::review($profile),
                'insertPages' => \KramKit\PdfStudio\Model\Layout\Inserts::review($profile), 'config' => $profile];
        }
        if ($format === 'health') {
            if ($this->field('entity_id') !== '') {
                throw new LocalizedException(__('Choose sample data to run the document health check.'));
            }
            return $this->documents->health($profile, $this->scenario());
        }
        $preflight = $format === 'preflight';
        if ($format !== 'pdf' && (!in_array($profile['type'], ['invoice', 'creditmemo'], true) || (!$preflight && !isset(Service::FORMATS[$format])))) {
            throw new LocalizedException(__('Choose an invoice or credit memo profile and a supported export format.'));
        }
        $entity = null;
        if ($this->field('entity_id') !== '') {
            if (!$this->_authorization->isAllowed('KramKit_PdfStudio::print')
                || ($format !== 'pdf' && !$this->_authorization->isAllowed('KramKit_PdfStudio::invoice'))
                || !$this->_authorization->isAllowed($this->source->acl($profile['type']))) {
                throw new LocalizedException(__('You cannot preview this record. Choose sample data.'));
            }
            $entity = $this->source->load($profile['type'], $this->number('entity_id'), $profile['store_id']);
        }
        if ($preflight) {
            return $this->invoices->inspect($entity, $profile['type']);
        }
        if ($entity && $this->field('inspect') === '1') {
            return ['message' => $this->profiles->inspect(
                $this->documents->context($profile['type'], $entity),
                $this->number('id'),
                $profile
            )];
        }
        $mime = 'application/pdf';
        if ($format === 'pdf') {
            $scenario = $entity ? 'standard' : $this->scenario();
            $bytes = $scenario === 'standard' ? $this->documents->preview($profile, $entity)
                : $this->documents->previewScenario($profile, $scenario);
        } else {
            $mime = $this->invoices->mime($format);
            $bytes = $entity ? $this->invoices->export($format, $entity, $profile)
                : $this->invoices->example($format, $profile);
        }
        $disposition = $mime === 'application/pdf'
            ? 'inline; filename="preview.pdf"' : 'attachment; filename="' . $format . '.xml"';
        return $this->resultFactory->create(ResultFactory::TYPE_RAW)
            ->setHeader('Content-Type', $mime, true)
            ->setHeader('Content-Disposition', $disposition, true)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setContents($bytes);
    }

    private function scenario(): string
    {
        $value = $this->field('scenario');
        return $value === '' ? 'standard' : $value;
    }
}
