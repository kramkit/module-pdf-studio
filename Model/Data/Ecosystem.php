<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Store\Model\ScopeInterface;

/** Named storefront-safe values from optional KramKit modules. */
class Ecosystem
{
    private const FIELDS = [
        'quote_request_number' => ['KramKit_RequestQuote', 'request_quote', 'Quote request number'],
        'quote_accepted_revision' => ['KramKit_RequestQuote', 'request_quote', 'Accepted quote revision'],
        'gift_tender_amount' => ['KramKit_GiftCards', 'gift_tender', 'Amount paid with gift cards'],
        'vat_treatment_note' => ['KramKit_EuVat', 'eu_vat', 'VAT treatment'],
        'latest_order_revision_date' => ['KramKit_OrderEditor', 'order_editor', 'Order items last revised'],
        'delivery_status_summary' => ['KramKit_ShipmentTracking', 'shipment_tracking', 'Package status']
    ];

    public function __construct(
        private Manager $modules,
        private ScopeConfigInterface $config,
        private PriceCurrencyInterface $currency,
        private EcosystemServices $services,
        private array $checkoutFields = []
    ) {
    }

    public function options(): array
    {
        $options = [];
        foreach (self::FIELDS as $code => [$module, , $label]) {
            if ($this->modules->isEnabled($module)) {
                $options[$code] = $label;
            }
        }
        if ($this->modules->isEnabled('KramKit_CheckoutFields')) {
            foreach ($this->checkoutFields as $alias => $label) {
                if (is_string($alias) && $this->checkoutCode($alias) !== '' && is_string($label) && $label !== '') {
                    $options[$alias] = $label;
                }
            }
        }
        return $options;
    }

    public function values(array $profile, object $order, object $document, array $codes): array
    {
        $store = (int)$order->getData('store_id');
        if ($store < 1 || (int)$order->getData('entity_id') < 1 || !$codes) {
            return [];
        }
        $type = $profile['type'];
        $approved = $this->options();
        $values = [];
        $checkout = null;
        foreach ($codes as $code) {
            if (!isset($approved[$code])) {
                continue;
            }
            $definition = self::FIELDS[$code] ?? null;
            $connection = $definition[1] ?? 'checkout_fields';
            if (!$this->config->isSetFlag('kramkit_pdf/connections/' . $connection, ScopeInterface::SCOPE_STORE, $store)) {
                continue;
            }
            $value = match ($code) {
                'quote_request_number' => self::positive($order->getData('kramkit_rfq_id')),
                'quote_accepted_revision' => self::positive($order->getData('kramkit_rfq_id')) !== ''
                    ? self::positive($order->getData('kramkit_rfq_version')) : '',
                'gift_tender_amount' => $type === 'proforma' ? '' : $this->giftTender($order, $document, $store),
                'vat_treatment_note' => in_array($type, ['order', 'proforma'], true) ? self::vatNote($order) : '',
                'latest_order_revision_date' => in_array($type, ['order', 'proforma'], true)
                    ? $this->services->lastOrderRevision((int)$order->getData('entity_id'), $store) : '',
                'delivery_status_summary' => $type === 'order' ? $this->services->deliveryStatus($order, $store) : '',
                default => ($checkout ??= $this->services->checkoutValues($order, $type))[$this->checkoutCode($code)] ?? ''
            };
            if ($value !== '') {
                $values[$code] = $value;
            }
        }
        return $values;
    }

    private function checkoutCode(string $alias): string
    {
        if (!str_starts_with($alias, 'checkout_') || !Connections::valid($alias)) {
            return '';
        }
        $code = substr($alias, strlen('checkout_'));
        return preg_match('/\A[a-z][a-z0-9_]{0,47}\z/', $code) ? $code : '';
    }

    private static function positive(mixed $value): string
    {
        return (string)filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    }

    private function giftTender(object $order, object $document, int $store): string
    {
        $currency = (string)$order->getData('order_currency_code');
        $amount = $document->getData('kramkit_gift_amount');
        return preg_match('/\A[A-Z]{3}\z/', $currency) && is_numeric($amount) && is_finite((float)$amount) && $amount > 0
            ? $this->currency->format((float)$amount, false, 2, $store, $currency) : '';
    }

    private static function vatNote(object $order): string
    {
        $raw = $order->getData('kramkit_vat_decision');
        if (!is_string($raw) || strlen($raw) > 32768) {
            return '';
        }
        $decision = json_decode($raw, true, 12);
        if (!is_array($decision) || ($decision['applied'] ?? false) !== true
            || !in_array($decision['route'] ?? '', ['union', 'digital'], true)) {
            return '';
        }
        return Fields::plain($decision['note'] ?? '', 240);
    }
}
