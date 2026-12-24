<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;

/** Builds an internal worksheet for a single authorized product selection and website. */
class StockSheet
{
    public const LIMIT = 50;

    public function __construct(
        private StockResolverInterface $stocks,
        private GetProductSalableQtyInterface $quantities,
        private StoreManagerInterface $stores,
        private Schema $schema
    ) {
    }

    /** @param ProductInterface[] $products Products scoped to the store's website by the admin action. */
    public function sheet(StoreInterface $store, array $products): array
    {
        if (!$products || count($products) > self::LIMIT) {
            throw new LocalizedException(__('Select between 1 and %1 products.', self::LIMIT));
        }
        $website = $this->stores->getWebsite((int)$store->getWebsiteId());
        $stock = $this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, (string)$website->getCode());
        $stockId = $stock->getStockId();
        if (!$stockId) {
            throw new LocalizedException(__('The store website has no salable stock assigned.'));
        }
        $title = (string)__('Warehouse stock worksheet');
        $intro = (string)__('Salable quantity accounts for reservations and the out-of-stock threshold.');
        $items = [];
        $hasUnavailable = false;
        foreach ($products as $product) {
            $sku = (string)$product->getSku();
            try {
                $qty = $this->quantities->execute($sku, $stockId);
                $quantity = rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
            } catch (InputException) {
                // MSI rejects product types that do not directly manage source items.
                $quantity = (string)__('N/A');
                $hasUnavailable = true;
            }
            $items[] = ['name' => (string)$product->getName(), 'sku' => $sku, 'attribute' => $quantity];
        }
        if ($hasUnavailable) {
            $intro .= "\n" . (string)__('N/A means the product type does not have a directly managed salable quantity.');
        }
        usort($items, static fn(array $a, array $b): int => strnatcasecmp($a['sku'], $b['sku']));
        $profile = [
            'name' => $title, 'title' => $title, 'theme' => 'ledger', 'intro' => $intro,
            'store_id' => (int)$store->getId(), 'show_logo' => false, 'show_options' => false,
            'columns' => ['sku', 'barcode', 'name', 'attribute'], 'attribute' => 'salable_quantity',
            'sku_barcode' => 'C128B', 'source_enabled' => true, 'source_html' => $this->table(),
            'running_header' => 'reference',
        ] + $this->schema->defaults('catalog');
        return [$profile, [
            'type' => 'catalog', 'store' => $website->getName() . ' · ' . $store->getName(),
            'number' => (string)$stockId, 'date' => gmdate('Y-m-d H:i') . ' UTC',
            'order_number' => '', 'customer_name' => '', 'currency' => '',
            'items' => $items, 'totals' => [], 'notes' => '',
        ]];
    }

    private function table(): string
    {
        $heading = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '{{letterhead}}{{intro}}<table class="lines" width="100%"><thead><tr>'
            . '<th width="20%">' . $heading((string)__('SKU')) . '</th>'
            . '<th width="27%">' . $heading((string)__('SKU code')) . '</th>'
            . '<th width="36%">' . $heading((string)__('Product')) . '</th>'
            . '<th width="17%" align="right">' . $heading((string)__('Salable quantity')) . '</th>'
            . '</tr></thead><tbody><tr repeat="items">'
            . '<td>{{item.sku}}</td><td>{{item.barcode}}</td><td>{{item.name}}</td>'
            . '<td align="right">{{item.attribute}}</td></tr></tbody></table>';
    }
}
