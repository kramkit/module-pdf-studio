<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use KramKit\PdfStudio\Model\Invoice\Amounts;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order\Pdf\Config;
use Magento\Sales\Model\Order\Pdf\Total\Factory;
use Magento\Tax\Api\OrderTaxManagementInterface;

class Totals
{
    /** Order-level deductions are persisted as positive amounts by these modules. */
    private const DEDUCTIONS = [
        'gift_cards_amount' => 'Gift cards',
        'customer_balance_amount' => 'Store credit',
        'reward_currency_amount' => 'Reward points'
    ];

    public function __construct(
        private Config $config,
        private Factory $factory,
        private ?OrderTaxManagementInterface $taxManagement = null
    ) {
    }

    public function build(object $entity, object $order, callable $format, array $profile = []): array
    {
        $totals = [];
        $mode = $profile['tax_display'] ?? 'profile';
        $showBreakdown = !empty($profile['tax_breakdown']);
        $breakdown = $showBreakdown ? $this->breakdown($entity, $order, $format) : [];
        $definitions = $this->config->getTotals();
        uasort($definitions, static fn($a, $b) => (int)$a['sort_order'] <=> (int)$b['sort_order']);
        $fields = [];
        foreach ($definitions as $definition) {
            $field = (string)($definition['source_field'] ?? '');
            $fields[$field] = true;
            if ($field === 'tax_amount' && $showBreakdown) {
                if ($breakdown) {
                    array_push($totals, ...$breakdown);
                } elseif ((float)$entity->getData($field) != 0.0) {
                    $totals[] = $this->row((string)__('Tax'), $format($entity->getData($field)));
                }
                continue;
            }
            if ($mode !== 'profile' && in_array($field, ['subtotal', 'shipping_amount'], true)) {
                array_push($totals, ...$this->pairedAmounts($entity, $format, $field, $mode));
                continue;
            }
            if ($mode !== 'profile' && $field === 'grand_total' && $entity !== $order) {
                $totals[] = $this->row((string)__('Grand total'), $format($entity->getData($field)), true);
                continue;
            }
            if ($entity === $order) {
                // A sales order is not an invoice. PDF models can require a child document's getOrder().
                if (!$field || !array_key_exists($field, $order->getData()) || $field === 'grand_total') {
                    continue;
                }
                $value = $order->getData($field);
                if (!is_numeric($value) || ((float)$value == 0.0 && $field !== 'subtotal')) {
                    continue;
                }
                $amount = isset(self::DEDUCTIONS[$field]) ? -abs((float)$value) : (float)$value;
                $totals[] = $this->row((string)__($definition['title'] ?? $field), $format($amount));
                continue;
            }
            $model = $this->factory->create($definition['model'] ?? null);
            $model->setData($definition)->setSource($entity)->setOrder($order);
            if (!$model->canDisplay()) {
                continue;
            }
            foreach ($model->getTotalsForDisplay() as $line) {
                $value = (string)$line['amount'];
                if ($field === 'adjustment_negative' && (float)$entity->getData($field) > 0) {
                    $value = $format(-(float)$entity->getData($field));
                }
                $totals[] = $this->row(rtrim((string)$line['label'], ': '), $value, $field === 'grand_total');
            }
        }
        if ($entity === $order) {
            foreach (self::DEDUCTIONS as $field => $label) {
                $amount = (float)$order->getData($field);
                if (!isset($fields[$field]) && $amount != 0.0) {
                    $totals[] = $this->row((string)__($label), $format(-abs($amount)));
                }
            }
            foreach (['discount_tax_compensation_amount', 'shipping_discount_tax_compensation_amount'] as $field) {
                $amount = (float)$order->getData($field);
                if (!isset($fields[$field]) && $amount != 0.0) {
                    $label = $field === 'discount_tax_compensation_amount' ? __('Tax compensation') : __('Shipping tax compensation');
                    $totals[] = $this->row((string)$label, $format($amount));
                }
            }
            $totals[] = $this->row((string)__('Grand total'), $format((float)$order->getData('grand_total')), true);
        }
        return $totals;
    }

    private function pairedAmounts(object $entity, callable $format, string $field, string $mode): array
    {
        $isShipping = $field === 'shipping_amount';
        $exclusive = $entity->getData($field);
        $inclusive = $entity->getData($isShipping ? 'shipping_incl_tax' : 'subtotal_incl_tax');
        if ($isShipping && !(float)$exclusive && !(float)$inclusive) {
            return [];
        }
        $result = [];
        if (is_numeric($exclusive) && ($mode !== 'inclusive' || !is_numeric($inclusive))) {
            $label = $isShipping ? __('Shipping excl. tax') : __('Subtotal excl. tax');
            $result[] = $this->row((string)$label, $format($exclusive));
        }
        if (is_numeric($inclusive) && $mode !== 'exclusive') {
            $label = $isShipping ? __('Shipping incl. tax') : __('Subtotal incl. tax');
            $result[] = $this->row((string)$label, $format($inclusive));
        }
        return $result;
    }

    /**
     * Group recorded document tax, using the original order only for rate attribution.
     * Preserve the stored aggregate whenever the records cannot support a breakdown.
     */
    private function breakdown(object $entity, object $order, callable $format): array
    {
        if (!$this->taxManagement) {
            return [];
        }
        try {
            $sourceRates = [];
            $details = $this->taxManagement->getOrderTaxDetails((int)$order->getId());
            foreach ($details->getItems() ?? [] as $entry) {
                $key = match ($entry->getType()) {
                    'shipping' => 'shipping',
                    'product' => (int)$entry->getItemId(),
                    default => null
                };
                if ($key) {
                    foreach ($entry->getAppliedTaxes() ?? [] as $tax) {
                        $sourceRates[$key][] = $this->decimal($tax->getPercent());
                    }
                }
            }
            $grouped = [];
            foreach ($entity->getAllItems() as $item) {
                $original = $entity === $order ? $item : $item->getOrderItem();
                $itemTax = $this->decimal($item->getData('tax_amount'), true);
                if (!$original || $original->isDummy()) {
                    if ($itemTax) {
                        return [];
                    }
                    continue;
                }
                $recordedRate = $original->getData('tax_percent');
                $recordedRate = $recordedRate === null ? null : $this->decimal($recordedRate);
                $source = $sourceRates[(int)$original->getId()] ?? [];
                if (count($source) > 1 || ($recordedRate === null && !$source)
                    || ($recordedRate !== null && $source && $source[0] !== $recordedRate)) {
                    if ($itemTax) {
                        return [];
                    }
                    continue;
                }
                $rate = $recordedRate ?? $source[0];
                $grouped[$rate] = ($grouped[$rate] ?? 0) + $itemTax;
            }
            $shippingTax = $this->decimal($entity->getData('shipping_tax_amount'), true);
            if ($shippingTax) {
                $source = $sourceRates['shipping'] ?? [];
                if (count($source) !== 1) {
                    return [];
                }
                $grouped[$source[0]] = ($grouped[$source[0]] ?? 0) + $shippingTax;
            }
            if (array_sum($grouped) !== $this->decimal($entity->getData('tax_amount'))) {
                return [];
            }
        } catch (LocalizedException) {
            return [];
        }
        ksort($grouped, SORT_NUMERIC);
        $rows = [];
        foreach ($grouped as $rate => $amount) {
            if ($amount % 100 !== 0 || (!$rate && $amount)) {
                return [];
            }
            $percent = rtrim(rtrim(sprintf('%.4F', $rate / 10000), '0'), '.');
            $rows[] = $this->row((string)__('Tax (%1%)', $percent), $format($amount / 10000));
        }
        return $rows;
    }

    private function decimal(mixed $value, bool $optional = false): int
    {
        return Amounts::read($value, __('recorded tax or rate'), $optional);
    }

    private function row(string $label, string $value, bool $strong = false): array
    {
        return ['label' => $label, 'value' => $value, 'strong' => $strong];
    }
}
