<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use KramKit\PdfStudio\Model\Data\Fields;
use KramKit\PdfStudio\Model\Data\ItemSort;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;

/** Synthetic sample data for previews. No sales records or catalog lookups are used. */
final class Scenarios
{
    private const TAX_RATE = 20;

    public function __construct(private Sample $sample)
    {
    }

    public static function supports(string $type, string $scenario): bool
    {
        return match ($scenario) {
            'standard' => true,
            'long', 'international' => $type !== 'terms',
            'large' => !in_array($type, [...Schema::CATALOG, 'terms'], true),
            'business' => !in_array($type, [...Schema::CATALOG, 'gift', 'terms'], true),
            'discount' => Fields::accounting($type),
            'partial' => in_array($type, Schema::CHILD, true),
            default => false
        };
    }

    public function data(array $profile, string $scenario): array
    {
        $type = $profile['type'];
        if (!self::supports($type, $scenario)) {
            throw new LocalizedException(__('Choose a sample scenario available for this document type.'));
        }

        $data = $this->sample->data($type);
        $address = ['company' => 'Atelier Nord', 'country' => 'DE', 'region' => 'Berlin'];
        $coupon = $scenario === 'discount' ? 'STUDIO-12' : '';
        $purchaseOrder = '';
        if ($scenario === 'business') {
            $address['company'] = 'North Quay Design Cooperative';
            $purchaseOrder = 'PO-2026-0842';
            $data['billing'] = $data['billing_postal'] = "North Quay Design Cooperative\nAccounts Payable · Zoë Müller\nLindenweg 21\n10115 Berlin\nDE";
            $data['delivery'] = $data['delivery_postal'] = "North Quay Design Cooperative\nMaterials Intake\nRosenstraße 6\n10178 Berlin\nDE";
        } elseif ($scenario === 'international') {
            $address = ['company' => 'Atelier Églantine', 'country' => 'CH', 'region' => 'Genève'];
            $data['currency'] = 'CHF';
            $data['customer_name'] = 'Łucja Nowak';
            $data['billing'] = $data['billing_postal'] = "Łucja Nowak\nAtelier Églantine\nRue de la Pépinière 18\n1201 Genève\nCH";
            $data['delivery'] = $data['delivery_postal'] = "Łucja Nowak\nJardin d’essai\nChemin des Érables 42\n1227 Carouge\nCH";
            $data['shipping'] = (string)__('International delivery');
        } elseif ($scenario === 'long') {
            $address['company'] = 'North Quay Design Cooperative';
            $data['billing'] = $data['billing_postal'] = "Zoë Müller\nNorth Quay Design Cooperative\nDesign Materials and Correspondence Office\nBuilding 14, East Wing, Second Floor\nLindenweg 21\n10115 Berlin\nDE";
            $data['delivery'] = $data['delivery_postal'] = "Zoë Müller\nNorth Quay Design Cooperative\nMaterials Intake and Receiving Department\nIndustrial Courtyard, Loading Entrance 12\nRosenstraße 6\n10178 Berlin\nDE";
            $data['notes'] = (string)__('Deliver to the receiving department on the second floor. Use the courtyard entrance and leave the parcel with the stockroom team during opening hours.');
        }

        $base = $data['items'];
        $count = match ($scenario) {
            'large' => 100,
            'partial' => 2,
            default => count($base)
        };
        $money = static fn(int $cents): string => ($cents < 0 ? '−' : '')
            . ($data['currency'] === 'EUR' ? '€' : $data['currency'] . ' ')
            . number_format(abs($cents) / 100, 2, '.', ',');
        $items = $sortValues = [];
        $sortKey = ItemSort::numericKey($profile);
        $amounts = array_fill_keys(['total', 'discount', 'tax', 'total_incl'], 0);
        for ($i = 0; $i < $count; $i++) {
            $index = $i % count($base);
            $item = $base[$index];
            $ordered = (int)$item['qty'];
            $qty = $scenario === 'partial' ? 1 : $ordered;
            if ($scenario === 'long' && $i === 0) {
                $item['name'] = (string)__('Archival notebook with a removable index, reinforced linen binding and numbered sheets for cross-referencing large collections');
                $item['sku'] .= '-ARCHIVAL-REFERENCE-EXTRA-LONG-2026';
                $item['options'] .= "\n" . __('Personalization · Departmental reference and collection identifier');
                $item['brochure_text'] .= "\n" . $item['options'];
            } elseif ($scenario === 'large') {
                $item['sku'] .= '-' . sprintf('%03d', $i + 1);
            }
            $unit = (int)str_replace('.', '', Sample::ROWS[$index][4]);
            $discount = $scenario === 'discount' ? [800, 400, 0][$index] : 0;
            $total = $unit * $qty;
            $tax = intdiv(($total - $discount) * self::TAX_RATE + 50, 100);
            $values = [
                'qty' => $qty, 'price' => $unit, 'price_incl' => $unit + intdiv($unit * self::TAX_RATE + 50, 100),
                'total' => $total, 'discount' => $discount, 'tax' => $tax, 'tax_rate' => self::TAX_RATE,
                'total_incl' => $total + $tax
            ];
            foreach (Schema::MONEY as $column) {
                $item[$column] = $column === 'tax_rate' ? self::TAX_RATE . '%' : $money($values[$column]);
            }
            foreach (array_keys($amounts) as $key) {
                $amounts[$key] += $values[$key];
            }
            if ($sortKey !== null) {
                $sortValues[] = $values[$sortKey];
            }
            $item['qty'] = (string)$qty;
            $item['sample_ordered_qty'] = $ordered;
            $items[] = $item;
        }

        $data['items'] = ItemSort::rows($items, $profile, $sortValues);
        $data['has_discount'] = $amounts['discount'] > 0;
        $data = Fields::sample($data, $profile);
        if (Fields::accounting($type)) {
            $data['sample_amounts'] = $amounts + ['grand' => $amounts['total_incl'] - $amounts['discount']];
            $data['totals'] = $this->totals($profile, $data['sample_amounts'], $money);
        } else {
            $data['totals'] = [];
        }
        foreach ([
            'shipping.country' => $address['country'], 'shipping.region' => $address['region'],
            'customer.country' => $address['country'], 'customer.company' => $address['company'],
            'order.coupon' => $coupon, 'order.purchase_order' => $purchaseOrder
        ] as $key => $value) {
            if (isset($data['field_values'][$key])) {
                $data['field_values'][$key]['value'] = $value;
            }
        }
        if ($scenario === 'international' && isset($data['customer_vat'])) {
            $data['customer_vat'] = 'CHE-123.456.789 MWST';
        }
        foreach ($data['items'] as &$item) {
            foreach ([
                'item.qty_ordered' => $item['sample_ordered_qty'],
                'item.qty_shipped' => $type === 'shipment' ? $item['qty'] : 0,
                'item.qty_refunded' => $type === 'creditmemo' ? $item['qty'] : 0
            ] as $key => $value) {
                if (isset($item['field_values'][$key])) {
                    $item['field_values'][$key]['value'] = (string)$value;
                }
            }
            unset($item['sample_ordered_qty']);
        }
        unset($item);
        return $data;
    }

    private function totals(array $profile, array $amounts, callable $money): array
    {
        $row = static fn($label, int $value, bool $strong = false): array => [
            'label' => (string)$label, 'value' => $money($value), 'strong' => $strong
        ];
        $mode = $profile['tax_display'];
        $rows = match ($mode) {
            'both' => [$row(__('Subtotal excl. tax'), $amounts['total']), $row(__('Subtotal incl. tax'), $amounts['total_incl'])],
            'inclusive' => [$row(__('Subtotal incl. tax'), $amounts['total_incl'])],
            'exclusive' => [$row(__('Subtotal excl. tax'), $amounts['total'])],
            default => [$row(__('Subtotal'), $amounts['total'])]
        };
        if ($amounts['discount']) {
            $rows[] = $row(__('Discount'), -$amounts['discount']);
        }
        $rows[] = $row($profile['tax_breakdown'] ? __('Tax (%1%)', self::TAX_RATE) : __('Tax'), $amounts['tax']);
        $rows[] = $row(__('Grand total'), $amounts['grand'], true);
        return $rows;
    }
}
