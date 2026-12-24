<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;

class Source
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private InvoiceRepositoryInterface $invoices,
        private ShipmentRepositoryInterface $shipments,
        private CreditmemoRepositoryInterface $refunds,
        private ProductRepositoryInterface $products,
        private StoreManagerInterface $stores
    ) {
    }

    public function acl(string $type): string
    {
        return match ($type) {
            'invoice' => 'Magento_Sales::sales_invoice',
            'shipment' => 'Magento_Sales::shipment',
            'creditmemo' => 'Magento_Sales::sales_creditmemo',
            'product', 'catalog' => 'Magento_Catalog::products',
            default => 'Magento_Sales::actions_view'
        };
    }

    public function load(string $type, int $id, int $storeId = 0): object
    {
        return match ($type) {
            'invoice' => $this->invoices->get($id),
            'shipment' => $this->shipments->get($id),
            'creditmemo' => $this->refunds->get($id),
            'product', 'catalog' => $this->products->getById(
                $id, false, $storeId ?: (int)$this->stores->getDefaultStoreView()->getId()
            ),
            default => $this->orders->get($id)
        };
    }
}
