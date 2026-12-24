<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory;
use Magento\Framework\Exception\LocalizedException;

final class Fields
{
    public const DEFAULTS = [
        'data_fields' => [],
        'tax_display' => 'profile',
        'tax_breakdown' => false,
        'tax_seller_vat' => false,
        'tax_customer_vat' => false,
        'tax_note' => '',
        'tax_note_when' => 'always'
    ];

    private const SOURCES = [
        'product' => ['Product attributes', ['item', 'column'], []],
        'item' => ['Order items', ['item', 'column'], [
            'product_type' => 'Product type', 'weight' => 'Item weight', 'qty_ordered' => 'Quantity ordered',
            'qty_shipped' => 'Quantity shipped', 'qty_refunded' => 'Quantity refunded', 'qty_canceled' => 'Quantity canceled'
        ]],
        'document' => ['Document', ['details', 'totals'], [
            'number' => 'Document number', 'date' => 'Document date', 'currency' => 'Currency code'
        ]],
        'order' => ['Order', ['details', 'totals'], [
            'number' => 'Order number', 'status' => 'Order status', 'coupon' => 'Coupon code', 'purchase_order' => 'Purchase order number'
        ]],
        'shipping' => ['Shipping', ['details', 'totals'], [
            'description' => 'Shipping method', 'country' => 'Shipping country', 'region' => 'Shipping region', 'tracking' => 'Tracking references', 'method' => 'Shipping method code'
        ]],
        'customer' => ['Customer', ['details', 'totals'], [
            'company' => 'Billing company', 'country' => 'Billing country', 'number' => 'Customer number'
        ]],
        'custom_order' => ['Connected order fields', ['details', 'totals'], []],
        'custom_item' => ['Connected item fields', ['item', 'column'], []]
    ];

    public function __construct(private CollectionFactory $attributes, private Connections $connections)
    {
    }

    /** Return approved options and their store-scoped labels for the profile editor. */
    public function catalog(?int $storeId = null): array
    {
        $product = [];
        $collection = $this->attributes->create()
            ->addFieldToFilter('additional_table.is_visible_on_front', 1)
            ->addStoreLabel($storeId ?? 0);
        foreach ($collection as $attribute) {
            $code = (string)$attribute->getAttributeCode();
            if (self::productAllowed($code, $attribute)) {
                $product[$code] = self::plain($attribute->getStoreLabel($storeId ?? 0), 120) ?: $code;
            }
        }
        asort($product, SORT_NATURAL | SORT_FLAG_CASE);
        $groups = [];
        foreach (self::SOURCES as $source => [$label, $slots, $columns]) {
            if (str_starts_with($source, 'custom_')) {
                $columns = $this->connections->options($source);
                if (!$columns) {
                    continue;
                }
            }
            $options = [];
            foreach ($source === 'product' ? $product : $columns as $code => $name) {
                $options[] = ['code' => $code, 'label' => $source === 'product' ? $name : (string)__($name)];
            }
            $groups[] = ['source' => $source, 'label' => (string)__($label), 'options' => $options, 'slots' => $slots];
        }
        return $groups;
    }

    public static function validate(array $profile): array
    {
        $result = array_intersect_key($profile, self::DEFAULTS) + self::DEFAULTS;
        $type = $profile['type'] ?? '';
        if (!is_array($result['data_fields']) || !array_is_list($result['data_fields'])
            || count($result['data_fields']) > 20) {
            throw new LocalizedException(__('Choose up to 20 document attributes.'));
        }
        $used = [];
        foreach ($result['data_fields'] as &$field) {
            if (!is_array($field) || array_diff(array_keys($field), ['source', 'code', 'label', 'slot', 'before'])
                || !is_string($field['source'] ?? null) || !is_string($field['code'] ?? null)
                || !is_string($field['slot'] ?? null)
                || !self::allowed($type, $field['source'], $field['code'], $field['slot'])) {
                throw new LocalizedException(__('Choose an available attribute and placement for this document type.'));
            }
            $id = $field['source'] . '.' . $field['code'];
            if (isset($used[$id])) {
                throw new LocalizedException(__('Choose each document attribute once.'));
            }
            $used[$id] = true;
            if (array_key_exists('before', $field)) {
                if ($field['slot'] !== 'column' || !is_string($field['before']) || !isset(Schema::COLUMNS[$field['before']])) {
                    throw new LocalizedException(__('Choose a valid item column position.'));
                }
                if (!in_array($field['before'], self::columns($profile), true)) {
                    unset($field['before']);
                }
            }
            $field['label'] = self::checkedText($field['label'] ?? '', 100);
        }
        unset($field);
        if (!in_array($result['tax_display'], ['profile', 'exclusive', 'inclusive', 'both'], true)
            || !in_array($result['tax_note_when'], ['always', 'taxable', 'untaxed'], true)) {
            throw new LocalizedException(__('Choose an available tax display and note condition.'));
        }
        foreach (['tax_breakdown', 'tax_seller_vat', 'tax_customer_vat'] as $key) {
            if (!in_array($result[$key], [true, false, 1, 0, '1', '0'], true)) {
                throw new LocalizedException(__('Check the tax display switches.'));
            }
            $result[$key] = (bool)$result[$key];
        }
        $result['tax_note'] = self::checkedText($result['tax_note'], 500);
        return self::accounting($type) ? $result : ['data_fields' => $result['data_fields']] + self::DEFAULTS;
    }

    private static function checkedText(mixed $value, int $length): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $length
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
            throw new LocalizedException(__('Enter plain document text of up to %1 characters.', $length));
        }
        return trim($value);
    }

    public static function accounting(string $type): bool
    {
        return in_array($type, ['order', 'invoice', 'creditmemo', 'proforma'], true);
    }

    private static function allowed(string $type, string $source, string $code, string $slot): bool
    {
        if ($type === 'terms' || !isset(self::SOURCES[$source]) || !in_array($slot, self::SOURCES[$source][1], true)
            || ($slot === 'totals' && !self::accounting($type))) {
            return false;
        }
        if (str_starts_with($source, 'custom_')) {
            return self::accounting($type) && Connections::valid($code);
        }
        if ($source === 'order' && in_array($code, ['coupon', 'purchase_order'], true) && !self::accounting($type)) {
            return false;
        }
        if ($source === 'product') {
            return self::productAllowed($code);
        }
        if (in_array($type, [...Schema::CATALOG, 'gift'], true)
            || ($source === 'customer' && !self::accounting($type))) {
            return false;
        }
        return isset(self::SOURCES[$source][2][$code]);
    }

    private static function productAllowed(string $code, ?object $attribute = null): bool
    {
        return preg_match('/\A[a-z][a-z0-9_]{0,59}\z/', $code)
            && !preg_match('/(?:^|_)(?:price|pricing|cost|tax|discount|margin|msrp|amount|profit|wholesale|payment|credit|debit|bank|iban|email|telephone|phone|customer|password|secret|token|key|internal|private|supplier|vendor|api)(?:_|$)/', $code)
            && (!$attribute || ($attribute->getIsVisibleOnFront()
                && in_array($attribute->getFrontendInput(), ['text', 'textarea', 'select', 'multiselect', 'boolean', 'date'], true)));
    }

    private static function selections(array $profile, ?string $source = null): array
    {
        $type = $profile['type'] ?? '';
        return array_filter($profile['data_fields'] ?? [], static fn(array $field) =>
            ($source === null || $field['source'] === $source)
            && self::allowed($type, $field['source'], $field['code'], $field['slot']));
    }

    public static function needsProduct(array $profile): bool
    {
        return (bool)self::selections($profile, 'product');
    }

    public static function productValue(object $product, string $code): array
    {
        if (!self::productAllowed($code)) {
            return [];
        }
        $attribute = $product->getResource()->getAttribute($code);
        if (!$attribute || !self::productAllowed($code, $attribute)) {
            return [];
        }
        $raw = $product->getData($code);
        if ($raw === null || $raw === '') {
            return [];
        }
        $storeId = (int)$product->getStoreId();
        $value = $raw;
        if ($attribute->usesSource()) {
            $originalStore = $attribute->getStoreId();
            try {
                $attribute->setStoreId($storeId);
                $value = $attribute->getSource()->getOptionText($raw);
            } finally {
                $attribute->setStoreId($originalStore);
            }
        }
        $value = is_array($value)
            ? implode(', ', array_filter(array_map(self::plain(...), $value), static fn(string $part) => $part !== ''))
            : self::plain($value);
        return [
            'label' => self::plain($attribute->getStoreLabel($storeId), 120) ?: $code,
            'value' => self::plain($value)
        ];
    }

    public static function productValues(object $product, array $profile): array
    {
        $values = [];
        foreach (self::selections($profile, 'product') as $field) {
            $code = $field['code'];
            $value = self::productValue($product, $code);
            if ($value) {
                $values['product.' . $code] = $value;
            }
        }
        return $values;
    }

    public static function itemValues(object $item, array $profile): array
    {
        return self::recordValues($profile, 'item', static fn(string $code) => $item->getData($code));
    }

    public static function documentValues(
        array $profile,
        array $document,
        object $order,
        ?object $billing,
        ?object $delivery
    ): array {
        return self::recordValues($profile, 'document', static fn(string $code) => $document[$code] ?? '')
            + self::recordValues($profile, 'order', static fn(string $code) => match ($code) {
                'number' => $document['order_number'],
                'status' => $order->getStatusLabel(),
                'coupon' => $order->getCouponCode(),
                'purchase_order' => $order->getPayment()?->getPoNumber()
            })
            + self::recordValues($profile, 'shipping', static fn(string $code) => match ($code) {
                'description' => $document['shipping'],
                'country' => $delivery?->getCountryId(),
                'region' => $delivery?->getRegion(),
                'tracking' => $document['tracking'] ?? '',
                'method' => $order->getShippingMethod()
            })
            + self::recordValues($profile, 'customer', static fn(string $code) => match ($code) {
                'company' => $billing?->getCompany(),
                'country' => $billing?->getCountryId(),
                'number' => $order->getCustomerId()
            });
    }

    private static function recordValues(array $profile, string $source, callable $lookup): array
    {
        $values = [];
        foreach (self::selections($profile, $source) as $field) {
            $code = $field['code'];
            $values[$source . '.' . $code] = [
                'label' => (string)__(self::SOURCES[$source][2][$code]),
                'value' => self::plain($lookup($code))
            ];
        }
        return $values;
    }

    public static function plain(mixed $value, int $limit = 500): string
    {
        if (!is_scalar($value) || is_bool($value)) {
            return '';
        }
        $text = strip_tags(html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);
        return mb_substr(trim($text ?? ''), 0, $limit);
    }

    public static function columns(array $profile): array
    {
        $columns = $profile['columns'];
        $display = $profile['tax_display'] ?? 'profile';
        if (!self::accounting($profile['type']) || $display === 'profile') {
            return $columns;
        }
        $pairs = ['price' => 'price_incl', 'total' => 'total_incl'];
        $result = [];
        foreach ($columns as $column) {
            $exclusive = isset($pairs[$column]) ? $column : array_search($column, $pairs, true);
            if ($exclusive === false) {
                $result[] = $column;
                continue;
            }
            if ($display !== 'inclusive') {
                $result[] = $exclusive;
            }
            if ($display !== 'exclusive') {
                $result[] = $pairs[$exclusive];
            }
        }
        return array_values(array_unique($result));
    }

    public static function markup(array $profile, array $data, string $slot): string
    {
        if (isset($data['issuer'])) {
            return '';
        }
        $lines = self::fieldLines($profile, $data['field_values'] ?? [], $slot);
        if (self::accounting($profile['type'])) {
            if ($slot === 'details') {
                foreach (['seller' => __('Seller VAT ID'), 'customer' => __('Customer VAT ID')] as $party => $label) {
                    if (!empty($profile['tax_' . $party . '_vat']) && !empty($data[$party . '_vat'])) {
                        $lines[] = self::line((string)$label, $data[$party . '_vat']);
                    }
                }
            } elseif ($slot === 'totals' && !empty($profile['tax_note'])) {
                $condition = $profile['tax_note_when'] ?? 'always';
                if ($condition === 'always' || (!empty($data['tax_recorded'])
                    && ($condition === 'taxable') === !empty($data['has_tax']))) {
                    $lines[] = nl2br(self::escape($profile['tax_note']), false);
                }
            }
        }
        return $lines
            ? '<div class="section muted" style="clear:both">' . implode('<br>', $lines) . '</div>' : '';
    }

    public static function item(array $profile, array $row): string
    {
        $lines = self::fieldLines($profile, $row['field_values'] ?? [], 'item');
        return $lines ? '<br><span class="muted">' . implode('<br>', $lines) . '</span>' : '';
    }

    private static function fieldLines(array $profile, array $values, string $slot): array
    {
        $lines = [];
        foreach (self::selections($profile) as $field) {
            $data = $values[$field['source'] . '.' . $field['code']] ?? [];
            if ($field['slot'] === $slot && ($data['value'] ?? '') !== '') {
                $label = $field['label'] ?? '';
                $label = $label !== '' ? $label : $data['label'];
                $lines[] = self::line($label, $data['value']);
            }
        }
        return $lines;
    }

    private static function line(string $label, string $value): string
    {
        return '<strong>' . self::escape($label) . '</strong>: ' . nl2br(self::escape($value), false);
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Populate framework-independent preview values without reading merchant records. */
    private static function examples(array $data): array
    {
        return [
            'order.coupon' => 'WELCOME', 'order.purchase_order' => 'PO-842', 'customer.number' => '1482',
            'shipping.tracking' => $data['tracking'] ?: 'ST 9327914', 'shipping.method' => 'standard',
            'document.currency' => $data['currency'], 'item.qty_shipped' => '1', 'item.qty_refunded' => '0',
            'item.qty_canceled' => '0', 'item.product_type' => 'simple', 'item.weight' => '0.25', 'item.qty_ordered' => '2',
            'document.number' => $data['number'], 'document.date' => $data['date'],
            'order.number' => $data['order_number'], 'order.status' => (string)__('Processing'),
            'shipping.description' => $data['shipping'], 'shipping.country' => 'DE', 'shipping.region' => 'Berlin',
            'customer.company' => 'Atelier Nord', 'customer.country' => 'DE'
        ];
    }

    /** Keep the editor illustration in sync with the sample PDF without sending sales records. */
    public static function illustration(array $data): array
    {
        $data['examples'] = self::examples($data);
        if (self::accounting($data['type'])) {
            foreach (['profile', 'exclusive', 'inclusive', 'both'] as $mode) {
                foreach ([0, 1] as $breakdown) {
                    $sample = self::sample($data, ['type' => $data['type'], 'tax_display' => $mode, 'tax_breakdown' => $breakdown]);
                    $data['tax_examples'][$mode][$breakdown] = $sample['totals'];
                }
            }
            $data['seller_vat'] = $sample['seller_vat'];
            $data['customer_vat'] = $sample['customer_vat'];
        }
        return $data;
    }

    public static function sample(array $data, array $profile): array
    {
        $examples = self::examples($data);
        foreach (self::selections($profile) as $field) {
            $key = $field['source'] . '.' . $field['code'];
            $label = self::SOURCES[$field['source']][2][$field['code']] ?? $field['code'];
            $value = ['label' => (string)__($label), 'value' => $examples[$key] ?? (string)__('Sample value')];
            if (in_array($field['slot'], ['item', 'column'], true)) {
                foreach ($data['items'] as &$item) {
                    $item['field_values'][$key] = $value;
                }
                unset($item);
            } else {
                $data['field_values'][$key] = $value;
            }
        }
        if (!empty($profile['show_gift_message']) && in_array($profile['type'], GiftNotes::TYPES, true)) {
            $data['gift_message'] = (string)__('To Alex') . "\n" . __('Enjoy your new studio.') . "\n" . __('From Sam');
        }
        if (self::accounting($profile['type'])) {
            $data['seller_vat'] = 'FR12345678901';
            $data['customer_vat'] = 'DE123456789';
            $data['tax_recorded'] = true;
            $mode = $profile['tax_display'] ?? 'profile';
            if ($mode !== 'profile') {
                $rows = [];
                if ($mode !== 'inclusive') {
                    $rows[] = ['label' => (string)__('Subtotal excl. tax'), 'value' => '€76.00', 'strong' => false];
                }
                if ($mode !== 'exclusive') {
                    $rows[] = ['label' => (string)__('Subtotal incl. tax'), 'value' => '€91.20', 'strong' => false];
                }
                array_splice($data['totals'], 0, 1, $rows);
            }
            if (!empty($profile['tax_breakdown'])) {
                $data['totals'][count($data['totals']) - 2]['label'] = (string)__('Tax (20%)');
            }
        }
        return $data;
    }
}
