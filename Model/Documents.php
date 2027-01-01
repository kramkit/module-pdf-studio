<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model;

use KramKit\PdfStudio\Model\Archive\Originals;
use KramKit\PdfStudio\Model\Data\CatalogData;
use KramKit\PdfStudio\Model\Data\CatalogPricing;
use KramKit\PdfStudio\Model\Data\ItemSort;
use KramKit\PdfStudio\Model\Data\Media;
use KramKit\PdfStudio\Model\Data\SalesData;
use KramKit\PdfStudio\Model\Data\PickRun;
use KramKit\PdfStudio\Model\Layout\ColumnStyle;
use KramKit\PdfStudio\Model\Layout\HealthCheck;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Scenarios;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\App\EmulationFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Documents
{
    public function __construct(
        private Settings $settings,
        private Repository $profiles,
        private SalesData $sales,
        private PickRun $pickRun,
        private CatalogData $catalog,
        private Renderer $renderer,
        private Scenarios $scenarios,
        private Tokens $tokens,
        private Media $media,
        private StoreManagerInterface $stores,
        private ScopeConfigInterface $config,
        private EmulationFactory $emulation,
        private Originals $archive,
        private HealthCheck $health
    ) {
    }

    public function render(string $type, array $entities): string
    {
        if (!$entities || count($entities) > 50 || !isset((Schema::TYPES + OrderSet::NAMES)[$type])) {
            throw new LocalizedException(__('Select between 1 and 50 documents.'));
        }
        if (isset(OrderSet::NAMES[$type])) {
            $records = OrderSet::collect($type, $entities);
            return $this->renderer->render($this->issued($records));
        }
        if ($type === 'invoice') {
            return $this->renderer->render($this->issued(array_map(static fn($record) => ['invoice', $record], $entities)));
        }
        return $this->renderer->render($this->sheets($type, array_values($entities)));
    }

    private function issued(array $records): \Generator
    {
        foreach ($records as [$kind, $record]) {
            $store = (int)$record->getStoreId();
            if ($store < 1 || !$this->settings->enabled($store)) {
                throw new LocalizedException(__('Enable PDF Studio for this store view first.'));
            }
            if ($kind === 'invoice' && $this->settings->preserveInvoicePdf($store)) {
                yield $this->archive->issue($record, fn() => $this->renderer->render($this->sheets($kind, [$record])));
            } else {
                yield from $this->sheets($kind, [$record]);
            }
        }
    }

    public function consolidatedPick(array $orders): string
    {
        if (!$orders || count($orders) > 50) {
            throw new LocalizedException(__('Select between 1 and 50 orders.'));
        }
        $groups = [];
        foreach ($orders as $order) {
            $context = $this->context('pick', $order);
            $profile = $this->profiles->resolve($context);
            $key = json_encode([$context['store_id'], $profile], JSON_THROW_ON_ERROR);
            $groups[$key][] = $order;
        }
        return $this->renderer->render($this->pickSheets($groups));
    }

    private function pickSheets(array $groups): \Generator
    {
        foreach ($groups as $group) {
            $rows = [];
            foreach ($this->sheets('pick', $group, null, true) as [$profile, $data]) {
                $rows[] = $data;
                if (count($rows) !== count($group)) {
                    continue;
                }
                $profile['title'] = (string)__('Consolidated picking list');
                $profile['barcode'] = 'none';
                $profile['intro'] = $profile['body'] = $profile['footer'] = '';
                $profile['footer_2'] = $profile['footer_3'] = $profile['footer_4'] = '';
                $profile['show_options'] = true;
                $previousColumnCount = count($profile['columns']);
                $profile['columns'] = array_values(array_unique(['check', 'sku', 'name', 'qty', ...$profile['columns']]));
                if (count($profile['columns']) > $previousColumnCount && !empty($profile['column_style'])) {
                    try {
                        ColumnStyle::validate($profile);
                    } catch (LocalizedException) {
                        ColumnStyle::automatic($profile);
                    }
                }
                $combined = $this->pickRun->combine($rows);
                $quantities = ($profile['sort'] ?? 'original') === 'qty' ? array_column($combined['items'], 'qty') : [];
                $combined['items'] = ItemSort::rows($combined['items'], $profile, $quantities);
                $combined['store'] = $data['store'];
                $combined['logo'] = $data['logo'] ?? '';
                yield [$profile, $combined];
            }
        }
    }

    public function publicSheet(object $product): string
    {
        $profile = $this->profiles->resolve($this->context('product', $product));
        return $this->preview(Schema::publicProduct($profile), $product);
    }

    /** Render one private operator export volume against a fixed catalog profile. */
    public function catalogVolume(array $products, array $profile, ?CatalogPricing $pricing): string
    {
        if (!$products || count($products) > 50 || ($profile['type'] ?? '') !== 'catalog') {
            throw new LocalizedException(__('Select between 1 and 50 products for the catalog volume.'));
        }
        $products = array_values($products);
        if (!$this->settings->enabled((int)$products[0]->getStoreId())) {
            throw new LocalizedException(__('Enable PDF Studio for this store view first.'));
        }
        $profile = $pricing === null ? Schema::publicProduct($profile) : $profile;
        return $this->renderer->render($this->sheets('catalog', $products, $profile, pricing: $pricing));
    }

    public function preview(array $profile, ?object $entity): string
    {
        return $this->renderer->render($this->sheets($profile['type'], [$entity], $profile));
    }

    public function previewScenario(array $profile, string $scenario): string
    {
        return $this->renderer->render($this->sheets($profile['type'], [null], $profile, scenario: $scenario));
    }

    public function health(array $profile, string $scenario): array
    {
        $sheets = $this->sheets($profile['type'], [null], $profile, scenario: $scenario);
        [$profile, $data] = $sheets->current();
        return $this->health->inspect($profile, $data);
    }

    public function filename(string $type, object $entity): string
    {
        if (isset(OrderSet::NAMES[$type])) {
            return $this->tokens->filename($type . '-{{number}}', ['number' => $entity->getIncrementId()]);
        }
        $ctx = $this->context($type, $entity);
        $profile = $this->profiles->resolve($ctx);
        $product = in_array($type, Schema::CATALOG, true);
        $store = $this->stores->getStore($ctx['store_id']);
        return $this->tokens->filename($profile['filename'], [
            'number' => $product ? ($type === 'product' ? $entity->getSku() : $store->getCode()) : $entity->getIncrementId(),
            'order_number' => $product ? '' : $this->order($type, $entity)->getIncrementId(),
            'store' => $store->getCode(), 'date' => $product ? gmdate('Y-m-d') : substr((string)$entity->getCreatedAt(), 0, 10),
            'type' => $type
        ]);
    }

    private function order(string $type, object $entity): object
    {
        return in_array($type, Schema::CHILD, true) ? $entity->getOrder() : $entity;
    }

    public function context(string $type, object $entity): array
    {
        if (in_array($type, Schema::CATALOG, true)) {
            return ['type' => $type, 'store_id' => (int)$entity->getStoreId()];
        }
        $order = $this->order($type, $entity);
        $address = $order->getShippingAddress() ?: $order->getBillingAddress();
        return [
            'type' => $type, 'store_id' => (int)$order->getStoreId(), 'group_id' => (int)$order->getCustomerGroupId(),
            'country' => (string)$address?->getCountryId(), 'payment_method' => (string)$order->getPayment()?->getMethod()
        ];
    }

    private function sheets(
        string $type,
        array $entities,
        ?array $preview = null,
        bool $aggregate = false,
        string $scenario = 'standard',
        ?CatalogPricing $pricing = null
    ): \Generator {
        $isCatalog = in_array($type, Schema::CATALOG, true);
        $pages = $type === 'catalog' ? [$entities] : array_chunk($entities, 1);
        foreach ($pages as $set) {
            $entity = $set[0];
            $ctx = $entity ? $this->context($type, $entity) : [
                'store_id' => $preview['store_id'] ?: (int)$this->stores->getDefaultStoreView()->getId()
            ];
            $storeId = $ctx['store_id'];
            if (!$storeId || (!$preview && !$this->settings->enabled($storeId))) {
                throw new LocalizedException(__('Enable PDF Studio for this store view first.'));
            }
            if ($isCatalog && $entity) {
                foreach ($set as $product) {
                    if ((int)$product->getStoreId() !== $storeId) {
                        throw new LocalizedException(__('Select products from a single store view.'));
                    }
                }
            }
            // Own this emulation so a nested email preview cannot end its caller's emulation.
            $scope = $this->emulation->create();
            try {
                $scope->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
                $profile = $preview ?? $this->profiles->resolve($ctx);
                if ($aggregate) {
                    $profile['show_options'] = true;
                }
                $data = match (true) {
                    !$entity => $this->scenarios->data($profile, $scenario),
                    $isCatalog => $this->catalog->build($type, $set, $profile, $storeId, $pricing),
                    default => $this->sales->build($type, $entity, $profile)
                };
                $data['store'] = $this->stores->getStore($storeId)->getName();
                if ($profile['address'] === '') {
                    $profile['address'] = mb_substr($this->identity('address', $storeId), 0, 500);
                }
                if ($profile['show_logo']) {
                    $data['logo'] = $this->media->load($this->identity('logo', $storeId), true);
                }
                yield [$profile, $data];
            } finally {
                $scope->stopEnvironmentEmulation();
            }
        }
    }

    private function identity(string $field, int $storeId): string
    {
        return (string)$this->config->getValue('sales/identity/' . $field, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
