<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Block\Adminhtml;

use KramKit\PdfStudio\Model\Data\Fields;
use KramKit\PdfStudio\Model\Layout\Barcode;
use KramKit\PdfStudio\Model\Layout\Collections;
use KramKit\PdfStudio\Model\Layout\Labels;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Settings;
use Magento\Backend\Block\Template;
use Magento\Customer\Model\ResourceModel\Group\CollectionFactory;

class Studio extends Template
{
    public function __construct(
        Template\Context $context,
        private Repository $repository,
        private Schema $schema,
        private Settings $settings,
        private CollectionFactory $groups,
        private Fields $fields,
        private \Magento\Framework\Module\Manager $modules,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getStudioJson(): string
    {
        $stores = [0 => (string)__('All store views')];
        $enabled = false;
        foreach ($this->_storeManager->getStores() as $id => $store) {
            $stores[$id] = $store->getName() . ' (' . $store->getCode() . ')';
            $enabled = $enabled || $this->settings->enabled((int)$id);
        }
        $defaults = $samples = [];
        $sample = new Sample();
        foreach (array_keys(Schema::TYPES) as $type) {
            $samples[$type] = Fields::illustration($sample->data($type));
            $defaults[$type] = $this->schema->defaults($type);
        }
        $translate = static fn(string $text) => (string)__($text);
        $collections = Collections::all();
        foreach (array_keys($collections) as $slug) {
            $collections[$slug]['image'] = $this->getViewFileUrl('KramKit_PdfStudio::images/collections/' . $slug . '.webp');
        }
        $profiles = $this->repository->all();
        foreach ($profiles as &$profile) {
            if ($profile['config']['background_pdf'] !== '' || $profile['config']['insert_pdf'] !== '') {
                $profile['config']['insert_pdf'] = '';
                $profile['config']['background_pdf'] = '';
                $profile['loadRevision'] = true;
            }
        }
        unset($profile);
        return json_encode([
            'profiles' => $profiles,
            'collections' => $collections,
            'profilesFirst' => $this->settings->startsWithProfiles(),
            'samples' => $samples,
            'catalog' => $this->fields->catalog(),
            'barcodes' => array_map($translate, Barcode::TYPES),
            'labelTypes' => Labels::TYPES,
            'fonts' => \KramKit\PdfStudio\Model\Layout\Typeface::choices(),
            'peppol' => $this->modules->isEnabled('KramKit_Peppol') ? [
                'preview' => $this->_authorization->isAllowed('KramKit_Peppol::preview')
                    ? $this->getUrl('kramkit_peppol/document/download') : '',
                'queue' => $this->_authorization->isAllowed('KramKit_Peppol::queue')
                    ? $this->getUrl('kramkit_peppol/queue/index') : ''
            ] : null,
            'canInvoice' => $this->_authorization->isAllowed('KramKit_PdfStudio::invoice'),
            'defaults' => $defaults,
            'types' => array_map($translate, Schema::TYPES),
            'themes' => array_map($translate, Schema::THEMES),
            'columns' => array_map($translate, Schema::COLUMNS),
            'stores' => $stores,
            'groups' => [-1 => (string)__('Any customer group')] + $this->groups->create()->toOptionHash(),
            'urls' => [
                'jobs' => $this->_authorization->isAllowed('KramKit_PdfStudio::jobs')
                    ? $this->getUrl('kkpdf/jobs/index') : '',
                'brands' => $this->getUrl('kkpdf/studio/brands'),
                'save' => $this->getUrl('kkpdf/studio/save'),
                'preview' => $this->getUrl('kkpdf/studio/preview'),
                'lookup' => $this->_authorization->isAllowed('KramKit_PdfStudio::print')
                    ? $this->getUrl('kkpdf/studio/lookup') : '',
                'history' => $this->getUrl('kkpdf/studio/history'),
                'settings' => $this->getUrl('adminhtml/system_config/edit', ['section' => 'kramkit_pdf'])
            ],
            'enabled' => $enabled,
            'formKey' => $this->formKey->getFormKey(),
            'canPublish' => $this->_authorization->isAllowed('KramKit_PdfStudio::publish')
        ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
}
