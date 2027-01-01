<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Invoice;

use KramKit\PdfStudio\Model\Layout\Paper;

/** The visible invoice and the XML share the same reconciled values. */
final class Presentation
{
    public static function sheet(array $profile, array $data, string $logo): array
    {
        // The visible totals and identity must remain consistent with the CII attachment.
        $profile['source_enabled'] = false;
        $profile['layers'] = $profile['data_fields'] = $profile['column_style'] = [];
        $profile['background_pdf'] = $profile['insert_pdf'] = '';
        $profile['dispatch_preset'] = 'off';
        $profile['hide_same_delivery'] = false;
        $profile['tax_display'] = 'profile';
        if (Paper::receipt($profile)) {
            $profile['paper'] = 'A4';
        }
        $seller = $data['seller'];
        $buyer = $data['buyer'];
        $credit = ($data['type'] ?? 'invoice') === 'creditmemo';
        if ($credit) {
            $profile['title'] = (string)(!empty($data['sample']) ? __('Sample credit note') : __('Credit note'));
        }
        $profile['show_billing'] = $profile['show_payment'] = $profile['show_totals'] = true;
        $profile['columns'] = ['name', 'sku', 'qty', 'price', 'tax_rate', 'total'];
        foreach ($profile['sections'] as &$section) {
            if ($section['kind'] === 'details') {
                $section['condition'] = 'always';
            }
        }
        unset($section);
        $profile['brand'] = $profile['address'] = '';
        $billing = self::address($buyer);
        if ($data['buyer_reference'] !== '') {
            $billing .= "\n" . __('Buyer reference %1', $data['buyer_reference']);
        }
        if ($credit) {
            $payment = (string)__('Refund recorded');
            $payment .= "\n" . __('Original invoice %1 issued on %2', $data['original_number'], $data['original_date']);
        } else {
            $payment = (string)__(Rules::METHODS[$data['payment_code']]);
            if ($data['payment_code'] === '48') {
                $payment .= ' · ' . __('ending in %1', $data['card_last4']);
            }
            if (in_array($data['payment_code'], ['30', '58'], true)) {
                $payment .= "\n" . __('IBAN %1', $data['iban']);
            }
            $payment .= "\n" . __('Reference %1', $data['number']);
            $payment .= "\n" . ($data['due'] === '0.00'
                ? ($data['paid'] === '0.00' ? __('No payment due') : __('Paid in full'))
                : __('Due on %1', $data['due_date']));
        }
        if ($data['service_date'] !== '') {
            $payment .= "\n" . __('Supply date %1', $data['service_date']);
        }
        if (isset($data['period_start'], $data['period_end'])) {
            $payment .= "\n" . __('Billing period %1 – %2', $data['period_start'], $data['period_end']);
        }
        $items = [];
        foreach ($data['lines'] as $line) {
            $price = explode('.', $line['price']);
            $items[] = [
                'name' => $line['name'], 'qty' => $line['qty'] . ($line['unit'] === 'C62' ? '' : ' ' . $line['unit']), 'sku' => $line['sku'],
                'price' => $price[0] . '.' . str_pad($price[1] ?? '', 2, '0'),
                'tax_rate' => $line['category'] . ' ' . $line['rate'] . '%', 'total' => $line['net']
            ];
        }
        $row = static fn($label, $amount, $strong = false) => [
            'label' => (string)$label, 'value' => $data['currency'] . ' ' . $amount, 'strong' => $strong
        ];
        $totals = [$row(__('Net total'), $data['net'])];
        foreach ($data['taxes'] as $tax) {
            $label = __('VAT %1 %2% on %3', $tax['category'], $tax['rate'], $tax['net']);
            $totals[] = $row($label . ($tax['reason'] !== '' ? ' · ' . $tax['reason'] : ''), $tax['tax']);
        }
        if (count($data['taxes']) > 1) {
            $totals[] = $row(__('Total VAT'), $data['tax']);
        }
        if ($credit) {
            $totals[] = $row(__('Amount refunded'), $data['gross'], true);
        } else {
            $totals[] = $row(__('Grand total'), $data['gross']);
            if ($data['paid'] !== '0.00') {
                $totals[] = $row(__('Amount paid'), $data['paid']);
            }
        }
        $totals[] = $row(__('Amount due'), $data['due'], !$credit);
        return [$profile, [
            'type' => $data['type'] ?? 'invoice', 'number' => $data['number'], 'date' => $data['date'],
            'order_number' => $data['order_number'], 'customer_name' => $buyer['name'],
            'currency' => $data['currency'], 'logo' => $logo, 'store' => $seller['name'],
            'issuer' => self::address($seller, false) . "\n" . $seller['contact'] . ' · ' . $seller['phone'],
            'billing' => $billing, 'payment' => $payment, 'items' => $items, 'totals' => $totals,
            'has_tax' => $data['tax'] !== '0.00', 'has_discount' => $data['has_discount'],
            'shipping' => '', 'tracking' => '', 'delivery' => '', 'notes' => ''
        ]];
    }

    private static function address(array $party, bool $name = true): string
    {
        return implode("\n", array_filter([
            $name ? $party['name'] : '', $party['street'],
            $party['postcode'] . ' ' . $party['city'] . ' · ' . $party['country'],
            $party['vat_id'] !== '' ? (string)__('VAT ID %1', $party['vat_id']) : '', $party['email']
        ], static fn($value) => $value !== ''));
    }
}
