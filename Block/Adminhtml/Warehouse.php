<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Block\Adminhtml;

use KramKit\PdfStudio\Model\Warehouse\Run;
use Magento\Backend\Block\Template;

class Warehouse extends Template
{
    public function stores(): array
    {
        $stores = [];
        foreach ($this->_storeManager->getStores() as $id => $store) {
            if ($store->isActive()) {
                $stores[$id] = $store->getName() . ' (' . $store->getCode() . ')';
            }
        }
        return $stores;
    }

    public function initializer(): string
    {
        return json_encode(['KramKit_PdfStudio/js/warehouse' => [
            'url' => $this->getUrl('kkpdf/warehouse/work'), 'formKey' => $this->formKey->getFormKey(), 'scale' => Run::SCALE
        ]], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    }
}
