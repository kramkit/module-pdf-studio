<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model;

use Magento\Framework\Data\OptionSourceInterface;

class NativeTypes implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'invoice', 'label' => __('Invoice')],
            ['value' => 'shipment', 'label' => __('Shipment')],
            ['value' => 'creditmemo', 'label' => __('Credit memo')]
        ];
    }
}
