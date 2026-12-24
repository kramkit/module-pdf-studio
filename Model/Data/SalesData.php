<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Information;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

class SalesData
{
    public function __construct(
        private ProductRepositoryInterface $products,
        private ProductDetails $details,
        private PriceCurrencyInterface $prices,
        private TimezoneInterface $timezone,
        private Totals $totals,
        private GiftNotes $messages,
        private Connections $connections
    ) {
    }

    public function build(string $type, object $entity, array $profile): array
    {
        $profile['type'] = $type;
        $child = in_array($type, Schema::CHILD, true);
        $order = $child ? $entity->getOrder() : $entity;
        $store = (int)$order->getData('store_id');
        $currency = (string)$order->getData('order_currency_code');
        $money = !in_array($type, Schema::NO_PRICE, true);
        $format = fn ($v) => $v === null || $v === '' ? '' : $this->prices->format((float)$v, false, 2, $store, $currency);
        $billing = $order->getBillingAddress();
        $delivery = $order->getShippingAddress();
        $date = (string)$entity->getData('created_at');
        if ($date !== '') {
            $date = $this->timezone->formatDateTime(
                new \DateTime($date, new \DateTimeZone('UTC')),
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::SHORT,
                null,
                $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, $store)
            );
        }
        $result = [
            'type' => $type,
            'number' => (string)$entity->getData('increment_id'),
            'order_number' => (string)$order->getData('increment_id'),
            'date' => $date,
            'store_id' => $store,
            'customer_group_id' => (int)$order->getData('customer_group_id'),
            'country' => (string)($delivery ?: $billing)?->getCountryId(),
            'currency' => $currency,
            'status' => (string)$order->getData('status'),
            'payment' => '',
            'shipping' => (string)$order->getData('shipping_description'),
            'tracking' => '',
            'billing' => $this->address($billing),
            'is_virtual' => (bool)$order->getData('is_virtual'),
            'billing_postal' => $this->address($billing, false),
            'delivery_postal' => $this->address($delivery, false),
            'delivery' => $this->address($delivery),
            'customer_name' => trim($order->getData('customer_firstname') . ' ' . $order->getData('customer_lastname')),
            'has_discount' => $money && (float)$entity->getData('discount_amount') != 0,
            'has_tax' => $money && (float)$entity->getData('tax_amount') != 0,
            'tax_recorded' => $money && is_numeric($entity->getData('tax_amount')),
            'items' => [],
            'totals' => [],
            'notes' => ''
        ];
        $payment = $order->getPayment();
        if ($payment) {
            $result['payment'] = (string)($payment->getAdditionalInformation('method_title') ?: $payment->getMethod());
        }
        $tracks = $type === 'shipment' ? $entity->getTracks() : [];
        foreach ($tracks ?: [] as $track) {
            if (trim((string)$track->getTrackNumber()) !== '') {
                $result['tracking_number'] ??= trim((string)$track->getTrackNumber());
            }
            $result['tracking'] .= ($result['tracking'] === '' ? '' : "\n") . trim((string)$track->getTitle() . ' ' . (string)$track->getTrackNumber());
        }
        if (!empty($profile['data_fields'])) {
            $result['field_values'] = Fields::documentValues($profile, $result, $order, $billing, $delivery)
                + $this->connections->values($profile, $order, $entity, 'custom_order');
        }
        if (Fields::accounting($type)) {
            if (!empty($profile['tax_seller_vat'])) {
                $result['seller_vat'] = Fields::plain($order->getStore()->getConfig(Information::XML_PATH_STORE_INFO_VAT_NUMBER), 100);
            }
            if (!empty($profile['tax_customer_vat'])) {
                $result['customer_vat'] = Fields::plain($billing?->getVatId() ?: $order->getData('customer_taxvat'), 100);
            }
        }
        $needsProduct = !empty($profile['attribute']) || Fields::needsProduct($profile)
            || in_array('image', $profile['columns'] ?? [], true);
        $items = $type === 'terms' ? [] : $entity->getAllItems();
        if (count($items) > 500) {
            throw new \Magento\Framework\Exception\LocalizedException(__('Select an order with at most 500 lines.'));
        }
        $notes = [];
        if (!empty($profile['show_gift_message']) && in_array($type, GiftNotes::TYPES, true)) {
            $notes = $this->messages->load($order, $items, $child);
            $result['gift_message'] = $notes[(int)$order->getData('gift_message_id')] ?? '';
        }
        $sortKey = ItemSort::numericKey($profile);
        $sortValues = [];
        foreach ($items as $item) {
            $original = $child ? $item->getOrderItem() : $item;
            if (!$original) {
                continue;
            }
            $parentId = $original->getData('parent_item_id');
            if (in_array($type, ['pick', 'shipment', 'packing'], true) && $original->isDummy(true)) {
                continue;
            }
            if (!in_array($type, ['pick', 'shipment', 'packing'], true) && $parentId) {
                $parent = $original->getParentItem();
                if (!$parent || !$parent->isChildrenCalculated()) {
                    continue;
                }
            }
            if ($type === 'packing' && $original->getData('is_virtual')) {
                continue;
            }
            if ($type === 'pick') {
                if ($original->getData('is_virtual')) {
                    continue;
                }
                $qty = (float)$original->getQtyToShip();
                if ($qty <= 0) {
                    continue;
                }
            } else {
                $qty = (float)$item->getData($child ? 'qty' : 'qty_ordered');
                if ($type === 'packing') {
                    $qty -= (float)$item->getData('qty_canceled');
                }
            }
            if ($qty <= 0) {
                continue;
            }
            $row = [
                'name' => (string)$original->getData('name'),
                'sku' => (string)$original->getData('sku'),
                'options' => '',
                'qty' => (string)$qty,
                'image' => '',
                'attribute' => ''
            ] + array_fill_keys(Schema::MONEY, '');
            if ($notes) {
                $row['gift_message'] = $notes[(int)$original->getData('gift_message_id')] ?? '';
            }
            if (!empty($profile['show_options']) && $type !== 'gift') {
                $options = $original->getProductOptions() ?: [];
                if (!$money && $parentId && empty($options['attributes_info'])) {
                    $parent = $original->getParentItem();
                    $options = $parent ? ($parent->getProductOptions() ?: []) : [];
                }
                foreach (($options['bundle_options'] ?? []) as $bundleOption) {
                    $names = [];
                    foreach (($bundleOption['value'] ?? []) as $selection) {
                        if (is_array($selection) && isset($selection['title'])) {
                            $names[] = strip_tags((string)$selection['title']);
                        }
                    }
                    if ($names) {
                        $row['options'] .= ($row['options'] === '' ? '' : "\n")
                            . strip_tags((string)($bundleOption['label'] ?? '')) . ': ' . implode(', ', $names);
                    }
                }
                $groups = $money ? ['attributes_info', 'options', 'additional_options'] : ['attributes_info'];
                foreach ($groups as $group) {
                    foreach (($options[$group] ?? []) as $option) {
                        $value = $option['print_value'] ?? $option['value'] ?? '';
                        if (is_scalar($value)) {
                            $row['options'] .= ($row['options'] === '' ? '' : "\n") . trim((string)($option['label'] ?? '') . ': ' . strip_tags((string)$value));
                        }
                    }
                }
            }
            $sortValue = $sortKey === 'qty' ? $qty : null;
            if ($money) {
                foreach ([
                    'price' => 'price', 'price_incl' => 'price_incl_tax', 'discount' => 'discount_amount',
                    'tax' => 'tax_amount', 'total' => 'row_total', 'total_incl' => 'row_total_incl_tax'
                ] as $key => $field) {
                    $value = $item->getData($field);
                    $row[$key] = $format($value);
                    if ($sortKey === $key) {
                        $sortValue = $value;
                    }
                }
                $rate = $original->getData('tax_percent');
                if ($sortKey === 'tax_rate') {
                    $sortValue = $rate;
                }
                $row['tax_rate'] = $rate === null || $rate === '' ? '' : rtrim(rtrim(sprintf('%.4F', (float)$rate), '0'), '.') . '%';
            }
            if ($needsProduct) {
                try {
                    $product = $this->products->getById((int)$original->getData('product_id'), false, $store);
                    $row = array_replace($row, $this->details->get($product, $profile));
                } catch (\Magento\Framework\Exception\NoSuchEntityException) {
                    // The ordered line is still printable after product deletion.
                }
            }
            if (!empty($profile['data_fields'])) {
                $row['field_values'] = ($row['field_values'] ?? []) + Fields::itemValues($original, $profile)
                    + $this->connections->values($profile, $original, $entity, 'custom_item');
            }
            $result['items'][] = $row;
            if ($sortKey !== null) {
                $sortValues[] = $sortValue;
            }
        }
        $result['items'] = ItemSort::rows($result['items'], $profile, $sortValues);
        if ($money && ($profile['show_totals'] ?? true)) {
            $result['totals'] = $this->totals->build($entity, $order, $format, $profile);
        }
        if ($money && !empty($profile['show_notes'])) {
            foreach ($order->getStatusHistories() ?: [] as $history) {
                if ($history->getIsVisibleOnFront() && $history->getComment()) {
                    $result['notes'] .= ($result['notes'] === '' ? '' : "\n") . strip_tags((string)$history->getComment());
                }
            }
        }
        return $result;
    }

    private function address(?object $address, bool $includeTelephone = true): string
    {
        if (!$address) {
            return '';
        }
        return implode("\n", array_filter([
            $address->getName(),
            $address->getCompany(),
            implode(' ', (array)$address->getStreet()),
            trim($address->getCity() . ' ' . $address->getRegion() . ' ' . $address->getPostcode()),
            $address->getCountryId(),
            $includeTelephone ? $address->getTelephone() : null
        ], static fn($value) => $value !== null && $value !== ''));
    }
}
