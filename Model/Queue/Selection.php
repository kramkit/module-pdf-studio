<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Queue;

use KramKit\PdfStudio\Model\Invoice\CreditEligibility;
use KramKit\PdfStudio\Model\Settings;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as Products;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as Orders;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo\CollectionFactory as Credits;
use Magento\Sales\Model\ResourceModel\Order\Invoice\CollectionFactory as Invoices;
use Magento\Sales\Model\ResourceModel\Order\Shipment\CollectionFactory as Shipments;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Ui\Component\MassAction\Filter;

class Selection
{
    private array $plan = [];

    public function __construct(
        private Orders $orders,
        private Credits $credits,
        private Invoices $invoices,
        private Shipments $shipments,
        private Products $products,
        private Filter $filter,
        private StoreManagerInterface $stores,
        private Settings $settings
    ) {
    }

    public function fromGrid(string $origin, int $store): void
    {
        $selection = $this->filter->getCollection($this->collection($origin));
        if ($selection->getSize() > Policy::MAX_RECORDS) {
            throw new LocalizedException(__('Narrow the selection to at most %1 records.', Policy::MAX_RECORDS));
        }
        $ids = Policy::ids($selection->getAllIds());
        $scopes = [];
        $creditIssue = null;
        if ($origin !== 'product') {
            foreach ($selection as $item) {
                $storeId = (int)$item->getStoreId();
                if ($storeId < 1 || !$this->settings->enabled($storeId)) {
                    throw new LocalizedException(__('Select records in store views where document generation is enabled.'));
                }
                $scopes[$storeId] = $storeId;
                if ($origin === 'creditmemo') {
                    $creditIssue ??= CreditEligibility::issue($item);
                }
            }
        }
        $this->plan = compact('origin', 'ids', 'store', 'scopes', 'creditIssue');
    }

    public function plan(): array
    {
        return $this->plan;
    }

    /** Re-resolve the complete selection after the operator chooses a format. */
    public function records(string $origin, array $input, int $store): array
    {
        $ids = Policy::ids($input);
        $collection = $this->collection($origin);
        if ($origin === 'product') {
            $store = $store ?: (int)$this->stores->getDefaultStoreView()->getId();
            $view = $this->stores->getStore($store);
            if (!$view->isActive() || (int)$view->getId() !== $store) {
                throw new LocalizedException(__('Choose an active store view.'));
            }
            $collection->addStoreFilter($view);
        }
        $collection->addFieldToFilter('entity_id', ['in' => $ids]);
        $found = [];
        foreach ($collection as $item) {
            $found[(int)$item->getId()] = $origin === 'product' ? $store : (int)$item->getStoreId();
        }
        if (array_diff($ids, array_keys($found))) {
            throw new LocalizedException(__('One or more records are unavailable. Review the store and selection.'));
        }
        return array_map(static fn($id) => ['id' => $id, 'store' => $found[$id]], $ids);
    }

    private function collection(string $origin)
    {
        return match ($origin) {
            'order' => $this->orders->create(),
            'invoice' => $this->invoices->create(),
            'creditmemo' => $this->credits->create(),
            'shipment' => $this->shipments->create(),
            'product' => $this->products->create(),
            default => throw new LocalizedException(__('Choose a supported source grid.'))
        };
    }
}
