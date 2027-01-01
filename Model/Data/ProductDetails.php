<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use KramKit\PdfStudio\Model\Layout\Brochure;
use Magento\Catalog\Model\Product;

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
        $gallery = [];
        if (Brochure::active($profile)) {
            if ($profile['brochure_image'] ?? Brochure::DEFAULTS['brochure_image']) {
                $main = (string)$product->getData('image');
                $thumbnail = (string)$product->getData('thumbnail');
                if ($profile['type'] === 'catalog' && ($profile['brochure_products_per_page'] ?? 1) > 1) {
                    [$main, $thumbnail] = [$thumbnail, $main];
                }
                $image = $this->media->load($main, false, true);
                if ($image === '') {
                    $image = $this->media->load($thumbnail, false, true);
                    $main = $thumbnail;
                }
                if (!empty($profile['brochure_gallery']) && $product instanceof Product) {
                    $gallery = $this->gallery($product, $main);
                }
            }
        } elseif (!empty($profile['show_images']) || in_array('image', $profile['columns'] ?? [], true)) {
            $image = $this->media->load((string)$product->getData('thumbnail'));
        }
        $data = ['attribute' => $attribute['value'] ?? '', 'image' => $image];
        if ($attribute) {
            $data['attribute_label'] = $attribute['label'];
        }
        if ($gallery) {
            $data['gallery'] = $gallery;
        }
        if (Fields::needsProduct($profile)) {
            $data['field_values'] = Fields::productValues($product, $profile);
        }
        return $data;
    }

    private function gallery(Product $product, string $main): array
    {
        $files = [ltrim($main, '/') => true];
        $result = [];
        foreach ($product->getMediaGalleryImages() as $entry) {
            $file = (string)$entry->getFile();
            $key = ltrim($file, '/');
            if (isset($files[$key]) || $entry->getData('media_type') !== 'image') {
                continue;
            }
            $files[$key] = true;
            $image = $this->media->load($file);
            if ($image !== '') {
                $result[] = $image;
                if (count($result) === 3) {
                    break;
                }
            }
        }
        return $result;
    }
}
