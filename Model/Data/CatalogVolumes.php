<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Eav\Model\Config;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\Store;

class CatalogVolumes
{
    public function __construct(
        private CollectionFactory $products,
        private CategoryRepositoryInterface $categories,
        private Fields $fields,
        private Config $eav
    ) {
    }

    public function select(
        Store $store,
        array $profile,
        int $size,
        ?int $categoryId,
        ?string $attribute,
        ?string $value,
        ?CatalogPricing $pricing
    ): \Generator {
        $storeId = (int)$store->getId();
        if ($categoryId !== null) {
            $category = $this->categories->get($categoryId, $storeId);
            $path = array_map('intval', explode('/', (string)$category->getPath()));
            if (!$category->getIsActive() || !in_array((int)$store->getRootCategoryId(), $path, true)) {
                throw new LocalizedException(__('Choose an active category in the selected store catalog.'));
            }
        }
        $condition = $attribute === null ? [] : $this->condition($storeId, $attribute, $value);
        $attributes = ['name', 'sku', 'image', 'thumbnail', 'status', 'visibility', 'url_key', 'short_description', 'description'];
        if ($pricing !== null) {
            $attributes[] = 'price';
        }
        $attributes = array_filter(array_unique(array_merge($attributes, [$profile['attribute']],
            array_column($profile['data_fields'], 'code'))));

        $last = 0;
        do {
            $collection = $this->products->create()->setStoreId($storeId)->addStoreFilter($store)
                ->addAttributeToSelect($attributes)
                ->addAttributeToFilter('status', Status::STATUS_ENABLED)
                ->addAttributeToFilter('visibility', ['in' => [Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_BOTH]])
                ->addAttributeToFilter('entity_id', ['gt' => $last])
                ->addAttributeToSort('entity_id', 'ASC')
                ->setPageSize($size);
            if ($categoryId !== null) {
                $collection->addCategoriesFilter(['in' => [$categoryId]]);
            }
            if ($condition) {
                $collection->addAttributeToFilter($attribute, $condition);
            }
            if ($pricing !== null) {
                $collection->addPriceData($pricing->group(), (int)$store->getWebsiteId());
            }
            $products = array_values($collection->getItems());
            if (!$products) {
                break;
            }
            if ($profile['brochure_image'] && $profile['brochure_gallery']) {
                $collection->addMediaGalleryData();
            }
            $last = (int)$products[array_key_last($products)]->getId();
            yield $products;
        } while (count($products) === $size);
    }

    private function condition(int $storeId, string $code, ?string $value): array
    {
        $attributes = [];
        foreach ($this->fields->catalog($storeId) as $source) {
            if ($source['source'] === 'product') {
                $attributes = array_column($source['options'], 'code');
                break;
            }
        }
        if (!in_array($code, $attributes, true) || $value === null || $value === '' || strlen($value) > 1000
            || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new LocalizedException(__('Choose a storefront-approved product attribute and enter its filter value.'));
        }
        $type = $this->eav->getAttribute(Product::ENTITY, $code)->getFrontendInput();
        if (in_array($type, ['select', 'multiselect', 'boolean'], true) && !preg_match('/\A[0-9]{1,10}\z/', $value)) {
            throw new LocalizedException(__('Use a numeric option ID for this attribute filter.'));
        }
        return [$type === 'multiselect' ? 'finset' : 'eq' => $value];
    }
}
