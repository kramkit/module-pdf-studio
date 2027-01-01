<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Invoice;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Store\Model\ScopeInterface;
use Magento\Tax\Api\OrderTaxManagementInterface;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Currencies;

final class Mapper
{
    public function __construct(
        private readonly OrderTaxManagementInterface $taxManagement,
        private readonly TimezoneInterface $timezone
    ) {
    }

    public function map(object $invoice, array $settings): array
    {
        if ($invoice instanceof Creditmemo) {
            return $this->credit($invoice, $settings);
        }
        if (!$invoice instanceof Invoice || !(int)$invoice->getId()) {
            throw new LocalizedException(__('Save the Magento invoice before creating an electronic invoice.'));
        }
        $state = (int)$invoice->getState();
        if (!in_array($state, [Invoice::STATE_OPEN, Invoice::STATE_PAID], true)) {
            throw new LocalizedException(__('Only open or paid Magento invoices can be exported as electronic invoices.'));
        }

        $order = $invoice->getOrder();
        if (!(int)$order->getId() || (int)$order->getId() !== (int)$invoice->getOrderId()) {
            throw new LocalizedException(__('The order for this invoice could not be verified.'));
        }
        $currency = $this->currency($invoice, $order);
        $this->rejectDeductions($invoice);

        $buyer = $this->buyer($invoice, $order);
        $date = $this->issueDate($invoice);
        $dueDays = $settings['due_days'] ?? 0;
        if (!is_int($dueDays) || $dueDays < 0 || $dueDays > 3650) {
            throw new LocalizedException(__('Set valid payment terms in the electronic invoice configuration.'));
        }

        $data = [
            'number' => $this->required($invoice->getIncrementId(), __('invoice number')),
            'date' => $date->format('Y-m-d'),
            'due_date' => $date->add(new DateInterval('P' . $dueDays . 'D'))->format('Y-m-d'),
            'currency' => $currency,
            'order_number' => $this->required($order->getIncrementId(), __('order number')),
            'buyer_reference' => $this->reference($order, $settings),
            'buyer' => $buyer
        ];
        $taxDetails = $this->appliedTaxRates((int)$order->getId());
        $lines = $this->lines($invoice, $order, $taxDetails, $settings, $buyer['vat_id']);

        return $data + Amounts::summarize(
            $lines,
            $this->amount($invoice, 'tax_amount', __('invoice VAT'), true),
            $this->amount($invoice, 'grand_total', __('invoice grand total')),
            $state === Invoice::STATE_PAID
        );
    }

    private function credit(Creditmemo $credit, array $settings): array
    {
        $issue = CreditEligibility::issue($credit);
        if ($issue !== null) {
            throw new LocalizedException($issue);
        }
        $order = $credit->getOrder();
        $invoiceId = (int)$credit->getInvoiceId();
        $invoice = $credit->getInvoice();
        if (!$invoice instanceof Invoice || (int)$invoice->getId() !== $invoiceId
            || !(int)$credit->getStoreId() || (int)$credit->getStoreId() !== (int)$invoice->getStoreId()
            || (int)$credit->getStoreId() !== (int)$order->getStoreId()
            || !(int)$order->getId() || (int)$order->getId() !== (int)$credit->getOrderId()
            || (int)$order->getId() !== (int)$invoice->getOrderId()
            || !in_array((int)$invoice->getState(), [Invoice::STATE_OPEN, Invoice::STATE_PAID], true)) {
            throw new LocalizedException(__('The credit memo needs a valid original invoice recorded for the same order and store.'));
        }
        $currency = $this->currency($credit, $order);
        if ($currency !== $invoice->getOrderCurrencyCode()) {
            throw new LocalizedException(__('The credit memo currency differs from the original invoice currency.'));
        }
        $this->rejectDeductions($credit);
        $date = $this->issueDate($credit);
        $originalDate = $this->issueDate($invoice);
        if ($date < $originalDate) {
            throw new LocalizedException(__('The credit memo date precedes the original invoice date.'));
        }
        $buyer = $this->buyer($credit, $order);
        $this->checkBillingAddress($invoice, $order->getBillingAddress());
        $gross = $this->amount($credit, 'grand_total', __('credit memo grand total'));
        if (!$gross || $gross > $this->amount($invoice, 'grand_total', __('original invoice grand total'))) {
            throw new LocalizedException(__('The refunded grand total must be positive and within the original invoice amount.'));
        }
        return [
            'type' => 'creditmemo',
            'number' => $this->required($credit->getIncrementId(), __('credit memo number')),
            'date' => $date->format('Y-m-d'),
            'due_date' => '',
            'currency' => $currency,
            'order_number' => $this->required($order->getIncrementId(), __('order number')),
            'original_number' => $this->required($invoice->getIncrementId(), __('original invoice number')),
            'original_date' => $originalDate->format('Y-m-d'),
            'buyer_reference' => $this->reference($order, $settings),
            'buyer' => $buyer
        ] + Amounts::summarize(
            $this->lines($credit, $order, $this->appliedTaxRates((int)$order->getId()), $settings, $buyer['vat_id'], $invoice),
            $this->amount($credit, 'tax_amount', __('credit memo VAT'), true),
            $gross,
            true,
            'creditmemo'
        );
    }

    private function currency(Invoice|Creditmemo $invoice, Order $order): string
    {
        $currency = $this->required($invoice->getOrderCurrencyCode(), __('document currency'));
        if (
            !Currencies::exists($currency)
            || in_array($currency, ['XXX', 'XTS'], true)
            || Currencies::getFractionDigits($currency) !== 2
        ) {
            throw new LocalizedException(__('Choose a sales document with a supported two-decimal currency.'));
        }
        $orderCurrency = $this->required($order->getOrderCurrencyCode(), __('order currency'));
        if ($currency !== $orderCurrency) {
            throw new LocalizedException(__('The document currency differs from the original order currency.'));
        }
        return $currency;
    }

    private function rejectDeductions(Invoice|Creditmemo $invoice): void
    {
        foreach (['gift_cards_amount', 'customer_balance_amount', 'reward_currency_amount',
            'gift_cards_amount_refunded', 'customer_balance_refund', 'reward_points_balance_refund'] as $deduction) {
            if (Amounts::read($invoice->getData($deduction), __('payment deduction or credit'), true)) {
                throw new LocalizedException(__('Documents with gift card, store credit or reward amounts require separate handling.'));
            }
        }
    }

    private function lines(
        Invoice|Creditmemo $invoice,
        Order $order,
        array $rates,
        array $settings,
        string $buyerVat,
        ?Invoice $original = null
    ): array {
        $originalItems = [];
        if ($original) {
            foreach ($original->getAllItems() as $item) {
                $id = (int)$item->getOrderItemId();
                if (!$id || isset($originalItems[$id]) || (int)$item->getParentId() !== (int)$original->getId()) {
                    throw new LocalizedException(__('The original invoice has an invalid or duplicate order item.'));
                }
                $originalItems[$id] = $item;
            }
        }
        $subtotal = $this->amount($invoice, 'subtotal', __('invoice subtotal'));
        $discount = -Amounts::read($invoice->getDiscountAmount(), __('invoice discount'), true);
        $compensation = $this->amount($invoice, 'discount_tax_compensation_amount', __('invoice VAT compensation'), true);
        $rows = $discounts = $compensations = 0;
        $lines = [];
        $orderItemIds = [];
        foreach ($invoice->getAllItems() as $item) {
            $orderItemId = (int)$item->getOrderItemId();
            $orderItem = $item->getOrderItem();
            if (
                !$orderItemId || !$orderItem instanceof Order\Item || (int)$orderItem->getId() !== $orderItemId
                || (int)$orderItem->getOrderId() !== (int)$order->getId() || isset($orderItemIds[$orderItemId])
                || ($original && ((int)$item->getParentId() !== (int)$invoice->getId() || !isset($originalItems[$orderItemId])))
            ) {
                throw new LocalizedException(__('A document line has a missing or duplicate original order or invoice item.'));
            }
            $orderItemIds[$orderItemId] = true;
            $isDummy = $orderItem->isDummy();
            $row = $this->amount($item, 'row_total', __('line subtotal'), $isDummy);
            $lineDiscount = $this->amount($item, 'discount_amount', __('line discount'), true);
            $lineCompensation = $this->amount($item, 'discount_tax_compensation_amount', __('line VAT compensation'), true);
            $tax = $this->amount($item, 'tax_amount', __('line VAT'), true);
            $this->rejectFixedProductTaxes($item);
            if ($isDummy) {
                if ($row || $lineDiscount || $lineCompensation || $tax) {
                    throw new LocalizedException(__('A non-priced component in a composite product carries invoice amounts.'));
                }
                continue;
            }

            $qty = $this->amount($item, 'qty', __('document quantity'));
            if ($original && !$qty && !$row && !$lineDiscount && !$lineCompensation && !$tax) {
                continue;
            }
            if (!$qty || $qty > $this->amount($orderItem, 'qty_ordered', __('original ordered quantity'))) {
                throw new LocalizedException(__('A document quantity falls outside the original ordered quantity.'));
            }
            $net = $this->net($row, $lineDiscount, $lineCompensation);
            if ($original) {
                $originalItem = $originalItems[$orderItemId];
                $originalNet = $this->net(
                    $this->amount($originalItem, 'row_total', __('original line subtotal')),
                    $this->amount($originalItem, 'discount_amount', __('original line discount'), true),
                    $this->amount($originalItem, 'discount_tax_compensation_amount', __('original line VAT compensation'), true)
                );
                if ($qty > $this->amount($originalItem, 'qty', __('original invoiced quantity'))
                    || $net > $originalNet || $tax > $this->amount($originalItem, 'tax_amount', __('original line VAT'), true)) {
                    throw new LocalizedException(__('A credited line exceeds the original invoiced quantity or amount.'));
                }
            }
            $rate = $this->productRate($orderItem, $rates[$orderItemId] ?? []);
            $lines[] = $this->line(
                count($lines) + 1,
                $this->text($item->getSku(), __('line SKU')),
                $this->required($item->getName(), __('line item name')),
                $qty,
                $net,
                $tax,
                $rate,
                Evidence::item($orderItem, $rate, $settings),
                $buyerVat
            );
            $rows += $row;
            $discounts += $lineDiscount;
            $compensations += $lineCompensation;
        }
        if (!$lines && !$original) {
            throw new LocalizedException(__('The invoice has no priced product or service lines.'));
        }
        $shippingAmount = $this->amount($invoice, 'shipping_amount', __('shipping amount'), true);
        $shippingTax = $this->amount($invoice, 'shipping_tax_amount', __('shipping VAT'), true);
        $shippingCompensation = $this->amount(
            $invoice,
            'shipping_discount_tax_compensation_amount',
            __('shipping VAT compensation'),
            true
        );
        if ($original) {
            // Magento can roll shipping VAT compensation into the credit memo's header compensation.
            if ($compensation !== $compensations + $shippingCompensation) {
                if ($shippingCompensation || $compensation < $compensations) {
                    throw new LocalizedException(__('The credit memo VAT compensation does not match the credited line amounts.'));
                }
                $shippingCompensation = $compensation - $compensations;
            }
            if ($shippingAmount > $this->amount($original, 'shipping_amount', __('original invoiced shipping'), true)
                || $shippingTax > $this->amount($original, 'shipping_tax_amount', __('original invoiced shipping VAT'), true)
                || $shippingCompensation > $this->amount(
                    $original, 'shipping_discount_tax_compensation_amount', __('original invoiced shipping VAT compensation'), true
                )) {
                throw new LocalizedException(__('The credited shipping or shipping VAT exceeds the original invoiced amount.'));
            }
        }
        if ($rows !== $subtotal || (!$original && $compensations !== $compensation)) {
            throw new LocalizedException(__('The document subtotal or VAT compensation does not match the recorded line amounts.'));
        }
        $shippingDiscount = $discount - $discounts;
        $orderShippingDiscount = $shippingDiscount
            ? $this->amount($order, 'shipping_discount_amount', __('original shipping discount'), true) : 0;
        if ($shippingDiscount < 0 || ($shippingDiscount && (!$shippingAmount || ($original
            ? $shippingDiscount > $orderShippingDiscount : $shippingDiscount !== $orderShippingDiscount)))) {
            throw new LocalizedException(__(
                'The document discount is not allocated to the document lines or recorded shipping. Review custom discounts.'
            ));
        }
        $shippingNet = $this->net($shippingAmount, $shippingDiscount, $shippingCompensation);
        if ($original && $shippingAmount) {
            $originalDiscount = -Amounts::read($original->getDiscountAmount(), __('original invoice discount'), true);
            foreach ($originalItems as $item) {
                $originalDiscount -= $this->amount($item, 'discount_amount', __('original line discount'), true);
            }
            $originalShippingNet = $this->net(
                $this->amount($original, 'shipping_amount', __('original invoiced shipping')),
                $originalDiscount,
                $this->amount($original, 'shipping_discount_tax_compensation_amount', __('original invoiced shipping VAT compensation'), true)
            );
            if ($shippingDiscount > $originalDiscount || $shippingNet > $originalShippingNet) {
                throw new LocalizedException(__('The credited net shipping or shipping discount exceeds the original invoice.'));
            }
        }
        if ($shippingAmount || $shippingTax) {
            $shippingRates = $rates['shipping'] ?? [];
            if (count($shippingRates) > 1 || (!$shippingRates && $shippingTax) || (!$shippingAmount && $shippingTax)) {
                throw new LocalizedException(__('The shipping VAT could not be matched to a single recorded shipping rate.'));
            }
            if ($shippingNet || $shippingTax) {
                $lines[] = $this->line(
                    count($lines) + 1,
                    '',
                    $original ? (string)__('Refunded shipping')
                        : ($this->text($order->getShippingDescription(), __('shipping description')) ?: (string)__('Shipping')),
                    10000,
                    $shippingNet,
                    $shippingTax,
                    $shippingRates ? $this->rate($shippingRates[0]) : 0,
                    $settings,
                    $buyerVat
                );
            }
        }
        if (!$lines) {
            throw new LocalizedException(__('The credit memo has no credited product, service or shipping lines.'));
        }
        return $lines;
    }

    private function net(int $row, int $discount, int $compensation): int
    {
        $net = $row - $discount + $compensation;
        if ($compensation > $discount || $net < 0) {
            throw new LocalizedException(__('A discount or VAT compensation exceeds the amount it applies to.'));
        }
        return $net;
    }

    private function line(
        int $id,
        string $sku,
        string $name,
        int $qty,
        int $net,
        int $tax,
        int $rate,
        array $settings,
        string $buyerVat
    ): array {
        $category = 'S';
        $reason = '';
        if (!$rate) {
            $category = $settings['zero_category'] ?? '';
            if ($tax || !in_array($category, ['Z', 'E', 'AE'], true)) {
                throw new LocalizedException(__(
                    'Verify the recorded VAT and configure a zero-rate VAT category before exporting untaxed lines.'
                ));
            }
            if ($category !== 'Z') {
                $reason = $this->required($settings['exemption_reason'] ?? '', __('VAT exemption or reverse-charge reason'));
            }
            if ($category === 'AE' && $buyerVat === '') {
                throw new LocalizedException(__('Reverse charge requires a VAT identifier on the order billing address.'));
            }
        }
        return [
            'id' => $id,
            'sku' => $sku,
            'name' => $name,
            'qty' => $qty,
            'unit' => $settings['unit'] ?? 'C62',
            'net' => $net,
            'category' => $category,
            'rate' => $rate,
            'tax' => $tax,
            'reason' => $reason
        ];
    }

    private function appliedTaxRates(int $orderId): array
    {
        $rates = [];
        foreach ($this->taxManagement->getOrderTaxDetails($orderId)->getItems() ?? [] as $details) {
            $key = match ($details->getType()) {
                'product' => (int)$details->getItemId(),
                'shipping' => 'shipping',
                default => null
            };
            if (!$key) {
                continue;
            }
            foreach ($details->getAppliedTaxes() ?? [] as $tax) {
                $rates[$key][] = $tax->getPercent();
            }
        }
        return $rates;
    }

    private function productRate(Order\Item $item, array $applied): int
    {
        $rate = $item->getTaxPercent();
        if (count($applied) > 1 || ($rate === null && !$applied)) {
            throw new LocalizedException(__('An invoice line must have a single verifiable VAT rate on the original order.'));
        }
        $rate = $this->rate($rate ?? $applied[0]);
        if ($applied && $rate !== $this->rate($applied[0])) {
            throw new LocalizedException(__('An invoice line VAT rate differs from the tax recorded on the original order.'));
        }
        return $rate;
    }

    private function rate(mixed $value): int
    {
        $rate = Amounts::read($value, __('original VAT rate'));
        if ($rate < 0 || $rate > 1000000) {
            throw new LocalizedException(__('The original VAT rate is outside the supported range.'));
        }
        return $rate;
    }

    private function buyer(Invoice|Creditmemo $invoice, Order $order): array
    {
        $address = $order->getBillingAddress();
        if (!$address instanceof Order\Address) {
            throw new LocalizedException(__('The original order must have a billing address.'));
        }
        $this->checkBillingAddress($invoice, $address);
        $name = $this->text($address->getCompany(), __('buyer company'));
        $country = $this->required($address->getCountryId(), __('buyer country'));
        if (!Countries::exists($country)) {
            throw new LocalizedException(__('The order billing address must contain a valid two-letter country code.'));
        }
        $email = $this->text($address->getEmail(), __('buyer billing email'));
        if ($email === '') {
            $email = $this->text($order->getCustomerEmail(), __('buyer order email'));
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new LocalizedException(__('Review the buyer email recorded on the order billing address.'));
        }
        $vatId = strtoupper(str_replace([' ', '.', '-'], '', $this->text($address->getVatId(), __('buyer VAT identifier'))));
        if ($vatId !== '' && !preg_match('/\A[A-Z]{2}[A-Z0-9]{2,18}\z/', $vatId)) {
            throw new LocalizedException(__(
                'The buyer VAT identifier must include the country prefix on the order billing address.'
            ));
        }
        return [
            'name' => $name !== '' ? $name : $this->required($address->getName(), __('buyer name')),
            'street' => $this->required(implode("\n", $address->getStreet()), __('buyer street')),
            'city' => $this->required($address->getCity(), __('buyer city')),
            'postcode' => $this->required($address->getPostcode(), __('buyer postal code')),
            'country' => $country,
            'email' => $email,
            'vat_id' => $vatId
        ];
    }

    private function checkBillingAddress(Invoice|Creditmemo $document, Order\Address $address): void
    {
        if ($document->getBillingAddressId() && (int)$document->getBillingAddressId() !== (int)$address->getId()) {
            throw new LocalizedException(__('The document billing address differs from the available order billing address.'));
        }
    }

    private function reference(Order $order, array $settings): string
    {
        $reference = $this->text($settings['buyer_reference'] ?? '', __('buyer reference'));
        if ($reference !== '') {
            return $reference;
        }
        $field = $settings['reference_field'] ?? '';
        if ($field === '') {
            return $this->text($order->getPayment()?->getPoNumber(), __('order purchase order number'));
        }
        if (!is_string($field) || !preg_match('/\A[a-z][a-z0-9_]*\z/', $field)) {
            throw new LocalizedException(__('Set a valid order data field for the buyer reference.'));
        }
        return $this->text($order->getData($field), __('order buyer reference'));
    }

    private function issueDate(Invoice|Creditmemo $invoice): DateTimeImmutable
    {
        $value = $this->required($invoice->getCreatedAt(), __('document issue date'));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d H:i:s') !== $value || (int)$date->format('Y') < 1) {
            throw new LocalizedException(__('The Magento sales document has an invalid issue date.'));
        }
        $timezone = $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, (string)$invoice->getStoreId());
        if (!is_string($timezone) || $timezone === '') {
            throw new LocalizedException(__('Configure a valid timezone for the invoice store.'));
        }
        try {
            $timezone = new DateTimeZone($timezone);
        } catch (\Exception $exception) {
            throw new LocalizedException(__('Configure a valid timezone for the invoice store.'), $exception);
        }
        return $date->setTimezone($timezone);
    }

    private function rejectFixedProductTaxes(Invoice\Item|Creditmemo\Item $item): void
    {
        foreach (['weee_tax_applied_amount', 'weee_tax_applied_row_amount', 'weee_tax_disposition', 'weee_tax_row_disposition'] as $field) {
            if (Amounts::read($item->getData($field), __('fixed product tax'), true)) {
                throw new LocalizedException(__('Documents with fixed product taxes require separate handling.'));
            }
        }
    }

    private function amount(DataObject $source, string $key, Phrase $field, bool $optional = false): int
    {
        $amount = Amounts::read($source->getData($key), $field, $optional);
        if ($amount < 0) {
            throw new LocalizedException(__('The invoice field "%1" has an unexpected negative value.', $field));
        }
        return $amount;
    }

    private function required(mixed $value, Phrase $field): string
    {
        $value = $this->text($value, $field);
        if ($value === '') {
            throw new LocalizedException(__('Complete the "%1" field before exporting this invoice.', $field));
        }
        return $value;
    }

    private function text(mixed $value, Phrase $field): string
    {
        if ($value === null) {
            return '';
        }
        if (
            (!is_string($value) && !is_int($value))
            || preg_match('/[^\x{0009}\x{000A}\x{000D}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', (string)$value) !== 0
        ) {
            throw new LocalizedException(__('Review the "%1" field. It contains invalid text for an electronic invoice.', $field));
        }
        return trim((string)$value);
    }
}
