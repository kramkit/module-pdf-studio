<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Invoice;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\DataObject;

class Options extends DataObject implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        $items = match (basename((string)$this->getData('path'))) {
            'email' => ['' => 'Disabled', 'facturx' => 'Factur-X PDF', 'xrechnung' => 'XRechnung XML'],
            'reference_field' => [
                '' => 'Purchase order number from the payment',
                'buyer_reference' => 'Order field buyer_reference', 'leitweg_id' => 'Order field leitweg_id',
                'customer_reference' => 'Order field customer_reference', 'po_number' => 'Order field po_number'
            ],
            'zero_category' => [
                '' => 'Stop and review', 'Z' => 'Z · Zero rated',
                'E' => 'E · Exempt', 'AE' => 'AE · Reverse charge'
            ],
            default => Service::FORMATS
        };
        $options = [];
        foreach ($items as $key => $label) {
            $options[] = ['value' => $key, 'label' => __($label)];
        }
        return $options;
    }
}
