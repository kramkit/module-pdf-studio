<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model;

use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Store\Model\StoreManagerInterface;

class ProductAccess
{
    public function __construct(
        private Settings $settings,
        private ProductHelper $helper,
        private StoreManagerInterface $stores
    ) {
    }

    public function allows(object $product): bool
    {
        $store = $this->stores->getStore();
        $id = (int)$store->getId();
        return $id > 0 && $this->settings->productSheets($id)
            && (int)$product->getStoreId() === $id
            && (int)$product->getStatus() === Status::STATUS_ENABLED
            && in_array((int)$product->getVisibility(), [Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_BOTH], true)
            && in_array((int)$store->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true)
            && $this->helper->canShow($product);
    }
}
