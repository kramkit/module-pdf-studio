<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Invoice;

use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Currencies;

final class Rules
{
    public const METHODS = [
        '10' => 'Cash', '20' => 'Cheque', '30' => 'Credit transfer',
        '48' => 'Payment card', '58' => 'SEPA credit transfer', '97' => 'Clearing between partners'
    ];

    public static function check(array $data, bool $xrechnung): void
    {
        array_walk_recursive($data, static function ($value) {
            if (is_string($value) && (strlen($value) > 4000
                || !preg_match('/\A[^\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]*\z/u', $value))) {
                throw new LocalizedException(__('Check the invoice fields for invalid XML characters or excessive length.'));
            }
        });
        if (!$data['lines'] || count($data['lines']) > 500 || !$data['taxes']) {
            throw new LocalizedException(__('Use 1 to 500 invoice lines with a VAT breakdown.'));
        }
        $credit = ($data['type'] ?? 'invoice') === 'creditmemo';
        if ($credit) {
            $originalDate = $data['original_date'] ?? '';
            [$year, $month, $day] = array_map('intval', explode('-', $originalDate) + [0, 0, 0]);
            if (trim($data['original_number'] ?? '') === '' || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $originalDate)
                || !checkdate($month, $day, $year) || $originalDate > $data['date']) {
                throw new LocalizedException(__('Credit notes require a verified original invoice number and issue date.'));
            }
            if ($data['due'] !== '0.00' || $data['paid'] !== $data['gross']
                || !preg_match('/\A\d+\.\d{2}\z/', $data['gross']) || $data['gross'] === '0.00') {
                throw new LocalizedException(__('A credit note must show a positive refunded amount and zero payable.'));
            }
        }
        if (!Currencies::exists($data['currency']) || Currencies::getFractionDigits($data['currency']) !== 2) {
            throw new LocalizedException(__('Choose an invoice with a supported two-decimal currency.'));
        }
        if ($xrechnung && trim($data['buyer_reference']) === '') {
            throw new LocalizedException(__('XRechnung needs a buyer reference (BT-10). Check the order reference field or purchase order number.'));
        }
        foreach (['seller', 'buyer'] as $role) {
            $party = $data[$role];
            foreach (['name', 'street', 'city', 'postcode', 'country'] as $field) {
                if (trim($party[$field] ?? '') === '') {
                    throw new LocalizedException(__('Enter the missing %1 field for the %2.', $field, $role));
                }
            }
            if (!Countries::exists($party['country'])) {
                throw new LocalizedException(__('Check the two-letter country code for the %1.', $role));
            }
            if (($role === 'seller' || ($xrechnung && !isset($party['gln'])) || $party['email'] !== '')
                && !filter_var($party['email'], FILTER_VALIDATE_EMAIL)) {
                throw new LocalizedException(__('Enter a valid electronic address (email) for the %1.', $role));
            }
            if (($role === 'seller' || $party['vat_id'] !== '' || in_array('AE', array_column($data['taxes'], 'category'), true))
                && !preg_match('/\A[A-Z]{2}[A-Z0-9]{2,18}\z/', $party['vat_id'])) {
                throw new LocalizedException(__('Check the %1 VAT ID, including its country prefix.', $role));
            }
        }
        if (trim($data['seller']['contact']) === '' || strlen(preg_replace('/\D/', '', $data['seller']['phone'])) < 3) {
            throw new LocalizedException(__('Enter a seller contact and telephone number.'));
        }
        if ($credit) {
            return;
        }
        if ($data['payment_code'] === '48' && !preg_match('/\A[0-9]{4}\z/', $data['card_last4'] ?? '')) {
            throw new LocalizedException(__('Card payments require the last four digits from the order payment.'));
        }
        if (!isset(self::METHODS[$data['payment_code']])) {
            throw new LocalizedException(__('Map the Magento payment method to a supported electronic invoice payment code.'));
        }
        if (in_array($data['payment_code'], ['30', '58'], true) && !self::validIban($data['iban'])) {
            throw new LocalizedException(__('Check the seller IBAN and its check digits for bank transfers.'));
        }
        if ($data['payment_code'] === '58' && $data['currency'] !== 'EUR') {
            throw new LocalizedException(__('SEPA credit transfers require EUR.'));
        }
    }

    private static function validIban(string $iban): bool
    {
        if (!preg_match('/\A[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}\z/', $iban)) {
            return false;
        }
        $digits = preg_replace_callback('/[A-Z]/', static fn($match) => (string)(ord($match[0]) - 55),
            substr($iban, 4) . substr($iban, 0, 4));
        return bcmod($digits, '97', 0) === '1';
    }
}
