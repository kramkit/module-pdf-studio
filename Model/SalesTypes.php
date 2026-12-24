<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model;

class SalesTypes extends NativeTypes
{
    public function toOptionArray(): array
    {
        return array_merge([['value' => 'order', 'label' => __('Order')]], parent::toOptionArray());
    }
}
