<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use KramKit\PdfStudio\Model\Layout\Brochure;

class ProductDetails
{
    public function __construct(private Media $media)
    {
    }

    public function get(object $product, array $profile): array
    {
        $code = (string)($profile['attribute'] ?? '');
        $attribute = $code !== '' ? Fields::productValue($product, $code) : [];
        $image = '';
        if (Brochure::active($profile)) {
            if ($profile['brochure_image'] ?? Brochure::DEFAULTS['brochure_image']) {
                $image = $this->media->load((string)$product->getData('image'), false, true)
                    ?: $this->media->load((string)$product->getData('thumbnail'), false, true);
            }
        } elseif (!empty($profile['show_images']) || in_array('image', $profile['columns'] ?? [], true)) {
            $image = $this->media->load((string)$product->getData('thumbnail'));
        }
        $data = ['attribute' => $attribute['value'] ?? '', 'image' => $image];
        if (Fields::needsProduct($profile)) {
            $data['field_values'] = Fields::productValues($product, $profile);
        }
        return $data;
    }
}
