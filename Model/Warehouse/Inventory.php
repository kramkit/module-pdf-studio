<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Warehouse;

use KramKit\PdfStudio\Model\Data\Fields;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as Products;
use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\GetSourcesAssignedToStockOrderedByPriorityInterface;
use Magento\InventoryApi\Api\SourceItemRepositoryInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;

class Inventory
{
    public function __construct(
        private StoreManagerInterface $stores,
        private StockResolverInterface $stocks,
        private GetSourcesAssignedToStockOrderedByPriorityInterface $sources,
        private SourceItemRepositoryInterface $sourceItems,
        private SearchCriteriaBuilderFactory $criteria,
        private Products $products,
        private Fields $fields
    ) {
    }

    public function options(int $storeId): array
    {
        $store = $this->stores->getStores()[$storeId] ?? null;
        if (!$store || !$store->isActive()) {
            throw new LocalizedException(__('Choose an active store view.'));
        }
        $site = $this->stores->getWebsite($store->getWebsiteId());
        $stock = $this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, $site->getCode());
        $sources = [];
        foreach ($this->sources->execute((int)$stock->getStockId()) as $source) {
            if ($source->isEnabled()) {
                $sources[] = ['code' => $source->getSourceCode(), 'name' => $source->getName()];
            }
        }
        $attributes = array_column($this->fields->catalog($storeId), 'options', 'source')['product'] ?? [];
        return ['store' => $store->getName(), 'sources' => $sources, 'attributes' => $attributes];
    }

    public function quantities(string $source, array $skus): array
    {
        $results = $this->sourceItems->getList($this->criteria->create()->addFilter('source_code', $source)
            ->addFilter('sku', $skus, 'in')->setPageSize(count($skus))->create());
        $quantities = [];
        foreach ($results->getItems() as $item) {
            if ((int)$item->getStatus() === SourceItemInterface::STATUS_IN_STOCK) {
                $quantities[$item->getSku()] = Run::units((float)$item->getQuantity());
            }
        }
        return $quantities;
    }

    public function details(int $storeId, array $skus, array $codes): array
    {
        $selected = array_values(array_unique(array_filter($codes)));
        if (!$selected) {
            return [];
        }
        $products = $this->products->create()->addStoreFilter($storeId)->addAttributeToFilter('sku', ['in' => $skus])
            ->addAttributeToSelect($selected);
        $details = [];
        foreach ($products as $product) {
            foreach ($codes as $role => $attribute) {
                $details[$product->getSku()][$role] = $attribute ? (Fields::productValue($product, $attribute)['value'] ?? '') : '';
            }
        }
        return $details;
    }
}
