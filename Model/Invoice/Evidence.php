<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Invoice;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;

/** Values supplied by a trusted sales integration, never inferred from a catalog label or an order balance. */
final class Evidence
{
    private const UNITS = ['C62', 'H87', 'KGM', 'GRM', 'LTR', 'MLT', 'MTR', 'MTK', 'MTQ', 'HUR', 'DAY', 'MON', 'ANN'];

    public static function item(DataObject $orderItem, int $rate, array $options): array
    {
        if (($options['evidence'] ?? '') !== '1') {
            return $options;
        }
        $unit = $orderItem->getData('kkpdf_unit');
        if (!in_array($unit, self::UNITS, true)) {
            throw new LocalizedException(__('Set a supported UN/ECE unit code on every priced order item.'));
        }
        $options['unit'] = $unit;
        if (!$rate) {
            $options['zero_category'] = $orderItem->getData('kkpdf_vat_category');
            $options['exemption_reason'] = $orderItem->getData('kkpdf_vat_reason');
        }
        return $options;
    }

    public static function apply(array $data, DataObject $invoice, bool $credit): array
    {
        $endpoint = $invoice->getData('kkpdf_buyer_gln');
        if ($endpoint !== null) {
            if (!is_string($endpoint) || !preg_match('/\A[0-9]{13}\z/', $endpoint)) {
                throw new LocalizedException(__('Enter a 13-digit buyer Global Location Number.'));
            }
            $sum = 0;
            foreach (str_split($endpoint) as $index => $digit) {
                $sum += (int)$digit * ($index % 2 ? 3 : 1);
            }
            if ($sum % 10 || trim($endpoint, '0') === '') {
                throw new LocalizedException(__('Check the buyer Global Location Number and its check digit.'));
            }
            $data['buyer']['gln'] = $endpoint;
        }
        $start = $invoice->getData('kkpdf_period_start');
        $end = $invoice->getData('kkpdf_period_end');
        if ($start !== null || $end !== null) {
            foreach ([$start, $end] as $date) {
                if (!is_string($date) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts)
                    || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
                    throw new LocalizedException(__('Provide the start and end of the billing period as valid YYYY-MM-DD dates.'));
                }
            }
            if ($start > $end) {
                throw new LocalizedException(__('The billing period must end on or after its start date.'));
            }
            $data['period_start'] = $start;
            $data['period_end'] = $end;
        }
        if ($credit || $invoice->getData('kkpdf_prepaid') === null) {
            return $data;
        }
        $amount = Amounts::read($invoice->getData('kkpdf_prepaid'), __('invoice payment allocation'));
        $gross = Amounts::read($data['gross'], __('invoice total'));
        if ($amount < 0 || $amount > $gross || $amount % 100 !== 0
            || ($data['due'] === '0.00' && $amount !== $gross)
            || ($data['due'] !== '0.00' && $amount === $gross)) {
            throw new LocalizedException(__('Check the allocated payment against this invoice’s total, currency precision and paid state.'));
        }
        $data['paid'] = bcdiv((string)$amount, '10000', 2);
        $data['due'] = bcsub($data['gross'], $data['paid'], 2);
        return $data;
    }
}
