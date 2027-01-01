<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Invoice;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

final class Amounts
{
    /**
     * Read persisted Magento decimals in ten-thousandths.
     */
    public static function read(mixed $value, Phrase $field, bool $optional = false): int
    {
        if ($value === null && $optional) {
            return 0;
        }
        if (is_float($value) && is_finite($value)) {
            $value = sprintf('%.4F', $value);
        }
        if (
            (!is_string($value) && !is_int($value))
            || !preg_match('/\A(-?)([0-9]{1,10})(?:\.([0-9]{1,4}))?\z/', (string)$value, $parts)
        ) {
            throw new LocalizedException(__('The invoice field "%1" has a missing or invalid decimal value.', $field));
        }
        $number = (int)$parts[2] * 10000 + (int)str_pad($parts[3] ?? '', 4, '0');
        return $parts[1] === '-' ? -$number : $number;
    }

    /**
     * Select only adjacent cents and give any remaining cents to the largest discarded fractions.
     */
    private static function allocate(array $values, int $total): array
    {
        $cents = [];
        $fractions = [];
        foreach ($values as $index => $value) {
            $cents[$index] = intdiv($value, 100);
            if ($value % 100 !== 0) {
                $fractions[$index] = $value % 100;
            }
        }
        $remaining = $total - array_sum($cents);
        if ($remaining < 0 || $remaining > count($fractions)) {
            throw new LocalizedException(__('The invoice line amounts cannot be reconciled to cents.'));
        }
        arsort($fractions, SORT_NUMERIC);
        foreach (array_slice(array_keys($fractions), 0, $remaining) as $index) {
            ++$cents[$index];
        }
        return $cents;
    }

    public static function summarize(
        array $lines,
        int $storedTax,
        int $storedGross,
        bool $paid,
        string $type = 'invoice'
    ): array
    {
        $netValues = array_column($lines, 'net');
        if (
            array_sum(array_column($lines, 'tax')) !== $storedTax
            || array_sum($netValues) + $storedTax !== $storedGross
        ) {
            if ($type === 'creditmemo') {
                throw new LocalizedException(__(
                    'The credit memo VAT or grand total does not match the recorded lines, shipping and discounts.'
                ));
            }
            throw new LocalizedException(__(
                'The invoice VAT or grand total does not match the recorded lines, shipping and discounts. '
                . 'Review custom adjustments and tax rounding on this invoice.'
            ));
        }

        $gross = self::cents($storedGross);
        $tax = self::cents($storedTax);
        $net = $gross - $tax;
        $lineNet = self::allocate($netValues, $net);

        $groups = [];
        foreach ($lines as $index => $line) {
            $groups[$line['category'] . ':' . $line['rate']][] = $index;
        }
        $taxes = [];
        $lineTax = [];
        $groupTaxTotal = 0;
        foreach ($groups as $indices) {
            $group = $lines[$indices[0]];
            $groupNet = 0;
            $rawTaxes = [];
            foreach ($indices as $index) {
                if ($lines[$index]['reason'] !== $group['reason']) {
                    throw new LocalizedException(__('Use one consistent VAT reason for lines in the same tax category and rate.'));
                }
                $groupNet += $lineNet[$index];
                $rawTaxes[$index] = $lines[$index]['tax'];
            }
            $groupTax = self::cents(array_sum($rawTaxes));
            $expectedTax = intdiv($groupNet * $group['rate'] + 500000, 1000000);
            if ($groupTax !== $expectedTax) {
                throw new LocalizedException(__(
                    'VAT at %1% does not reconcile with the recorded taxable amount. Review the invoice tax '
                    . 'calculation and any rounding on this document.',
                    self::decimal($group['rate'])
                ));
            }
            $groupTaxTotal += $groupTax;
            $lineTax += self::allocate($rawTaxes, $groupTax);
            $taxes[] = [
                'category' => $group['category'],
                'rate' => self::decimal($group['rate']),
                'net' => self::money($groupNet),
                'tax' => self::money($groupTax),
                'reason' => $group['reason']
            ];
        }
        if ($groupTaxTotal !== $tax) {
            throw new LocalizedException(__('The rounded VAT breakdown does not add up to the recorded invoice VAT.'));
        }

        foreach ($lines as $index => &$line) {
            $line['price'] = self::unitPrice($lineNet[$index], $line['qty']);
            $line['qty'] = self::decimal($line['qty']);
            $line['net'] = self::money($lineNet[$index]);
            $line['rate'] = self::decimal($line['rate']);
            $line['tax'] = self::money($lineTax[$index]);
        }
        unset($line);

        return [
            'lines' => $lines,
            'taxes' => $taxes,
            'net' => self::money($net),
            'tax' => self::money($tax),
            'gross' => self::money($gross),
            'paid' => self::money($paid ? $gross : 0),
            'due' => self::money($paid ? 0 : $gross)
        ];
    }

    private static function unitPrice(int $cents, int $quantity): string
    {
        $precision = 100000000;
        $numerator = $cents * 100;
        $whole = intdiv($numerator, $quantity);
        $remainder = $numerator % $quantity;
        $fraction = 0;
        for ($place = 1; $place < $precision; $place *= 10) {
            $remainder *= 10;
            $fraction = ($fraction * 10) + intdiv($remainder, $quantity);
            $remainder %= $quantity;
        }
        $roundUp = $remainder * 2 >= $quantity;
        // Verify that the rounded unit price still extends to the original net cents.
        // A half-cent above the original rounds to the next cent.
        $halfCent = $precision * 50;
        if ($roundUp ? $quantity - $remainder >= $halfCent : $remainder > $halfCent) {
            throw new LocalizedException(__('The recorded quantity cannot be represented at the invoice net unit price.'));
        }
        $fraction += (int)$roundUp;
        $whole += intdiv($fraction, $precision);
        $decimal = rtrim(str_pad((string)($fraction % $precision), 8, '0', STR_PAD_LEFT), '0');
        return $whole . ($decimal === '' ? '' : '.' . $decimal);
    }

    private static function cents(int $value): int
    {
        return intdiv($value + 50, 100);
    }

    private static function money(int $value): string
    {
        return intdiv($value, 100) . '.' . str_pad((string)($value % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function decimal(int $value): string
    {
        $fraction = rtrim(str_pad((string)($value % 10000), 4, '0', STR_PAD_LEFT), '0');
        return intdiv($value, 10000) . ($fraction === '' ? '' : '.' . $fraction);
    }
}
