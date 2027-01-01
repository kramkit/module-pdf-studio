<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;

/** An explicit Magento price-index and tier-price context for operator-only exports. */
final class CatalogPricing
{
    public function __construct(private int $group, private int $quantity)
    {
        if ($group < 0 || $quantity < 1) {
            throw new \InvalidArgumentException('Enter a valid customer group and quantity.');
        }
    }

    public function group(): int
    {
        return $this->group;
    }

    public function quantity(): int
    {
        return $this->quantity;
    }

    public function unitPrice(Product $product): ?float
    {
        if ($product->getTypeId() !== 'simple') {
            return null;
        }
        $indexed = $product->getData('final_price');
        if (!is_numeric($indexed) || !is_finite((float)$indexed) || $indexed < 0) {
            throw new LocalizedException(__('An indexed price is unavailable for the selected customer group and store.'));
        }

        $previous = $product->getData('customer_group_id');
        try {
            $product->setData('customer_group_id', $this->group);
            $tier = $product->getTierPrice($this->quantity);
        } finally {
            $product->setData('customer_group_id', $previous);
        }
        return is_numeric($tier) && is_finite((float)$tier) && $tier >= 0
            ? min((float)$indexed, (float)$tier) : (float)$indexed;
    }
}
