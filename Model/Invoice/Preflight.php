<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Invoice;

use Magento\Framework\Exception\LocalizedException;

final class Preflight
{
    public static function report(array $data, array $enabled): array
    {
        $checks = [];
        foreach (Service::FORMATS as $format => $name) {
            $status = 'off';
            $message = (string)__('Disabled for this store view.');
            if (in_array($format, $enabled, true)) {
                try {
                    Rules::check($data, $format === 'xrechnung');
                    $status = 'ready';
                    $message = (string)__('Required fields present.');
                } catch (LocalizedException $error) {
                    $status = 'review';
                    $message = $error->getMessage();
                }
            }
            $checks[] = ['format' => (string)__($name), 'status' => $status, 'message' => $message];
        }
        $taxes = [];
        foreach ($data['taxes'] as $tax) {
            $taxes[] = (string)__('VAT %1 %2% on %3, tax %4', $tax['category'], $tax['rate'], $tax['net'], $tax['tax']);
        }
        $amounts = [];
        $credit = ($data['type'] ?? 'invoice') === 'creditmemo';
        $labels = $credit ? ['net' => 'Net credit', 'tax' => 'VAT', 'gross' => 'Refunded', 'due' => 'Due']
            : ['net' => 'Net', 'tax' => 'VAT', 'gross' => 'Total', 'paid' => 'Paid', 'due' => 'Due'];
        foreach ($labels as $field => $label) {
            $amounts[] = ['label' => (string)__($label), 'value' => $data[$field]];
        }
        return [
            'currency' => $data['currency'], 'amounts' => $amounts, 'taxes' => $taxes, 'checks' => $checks,
            'warning' => $data['service_date'] !== '' ? ''
                : (string)__('No supply date was recorded. Confirm the recipient accepts this omission.')
        ];
    }
}
