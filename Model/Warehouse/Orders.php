<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Warehouse;

use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\InventorySalesApi\Model\GetSkuFromOrderItemInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

class Orders
{
    private const MAX_ORDERS = 25;
    private const MAX_LINES = 500;

    public function __construct(
        private OrderRepositoryInterface $orders,
        private SearchCriteriaBuilderFactory $criteria,
        private SortOrderBuilder $sort,
        private GetSkuFromOrderItemInterface $stockSku
    ) {
    }

    public function remaining(int $storeId, string $input): array
    {
        $numbers = strlen($input) < 8192 && mb_check_encoding($input, 'UTF-8')
            ? preg_split('/\R/u', trim($input), -1, PREG_SPLIT_NO_EMPTY) : [];
        $numbers = array_values(array_unique(array_filter(array_map('trim', $numbers ?: []),
            static fn(string $number): bool => $number !== '')));
        if (!$numbers || count($numbers) > self::MAX_ORDERS
            || array_filter($numbers, static fn($number) => mb_strlen($number, 'UTF-8') > 50
                || preg_match('/[\x00-\x1F\x7F]/', $number))) {
            throw new LocalizedException(__('Enter up to %1 exact order numbers, one per line.', self::MAX_ORDERS));
        }
        $criteria = $this->criteria->create()->addFilter('store_id', $storeId)
            ->addFilter('increment_id', $numbers, 'in')->setPageSize(count($numbers))
            ->setSortOrders([
                $this->sort->setField('created_at')->setAscendingDirection()->create(),
                $this->sort->setField('entity_id')->setAscendingDirection()->create()
            ])->create();
        $orders = $this->orders->getList($criteria)->getItems();
        $found = array_map(static fn($order) => (string)$order->getIncrementId(), $orders);
        if (array_diff($numbers, $found)) {
            throw new LocalizedException(__('Review the order numbers. At least one is unavailable in this store view.'));
        }

        $demands = $skipped = [];
        $count = 0;
        foreach ($orders as $order) {
            $number = (string)$order->getIncrementId();
            $items = $order->getAllItems();
            $count += count($items);
            if ($count > self::MAX_LINES) {
                throw new LocalizedException(__('Select fewer orders. Each warehouse run supports up to %1 lines.', self::MAX_LINES));
            }
            $quantities = [];
            if ($order->canShip()) {
                foreach ($items as $item) {
                    if ($item->getIsVirtual() || $item->getLockedDoShip() || (float)$item->getQtyToShip() <= 0) {
                        continue;
                    }
                    $children = $item->getChildrenItems();
                    if (!$children) {
                        $this->add($quantities, $item, (float)$item->getQtyToShip());
                        continue;
                    }
                    // For products shipped together, pick the actual inventory components.
                    $ordered = (float)$item->getQtyOrdered();
                    foreach ($children as $child) {
                        if ($ordered > 0 && !$child->getIsVirtual() && !$child->getLockedDoShip() && !$child->isDeleted()) {
                            $this->add($quantities, $child, (float)$child->getQtyOrdered() * $item->getQtyToShip() / $ordered);
                        }
                    }
                }
            }
            if (!$quantities) {
                $skipped[] = $number;
            }
            foreach ($quantities as $sku => $quantity) {
                $demands[(string)$sku][] = ['number' => $number, 'required' => $quantity];
            }
        }
        if (!$demands) {
            throw new LocalizedException(__('The selected orders have no items available for shipping.'));
        }
        return ['demands' => $demands, 'skipped' => $skipped];
    }

    private function add(array &$quantities, object $item, float $qty): void
    {
        $sku = $this->stockSku->execute($item);
        $units = Run::units($qty);
        if ($sku !== '' && $units > 0) {
            $quantities[$sku] = ($quantities[$sku] ?? 0) + $units;
        }
    }
}
