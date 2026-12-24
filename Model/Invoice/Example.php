<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Invoice;

use KramKit\PdfStudio\Model\Layout\Sample;

/** Synthetic details deliberately independent of the merchant's configuration. */
final class Example
{
    public static function data(string $type = 'invoice'): array
    {
        $sample = (new Sample())->data('invoice');
        $lines = [];
        foreach (Sample::ROWS as $index => [$name, $sku, , $qty, $price, $net, $tax]) {
            $lines[] = [
                'id' => (string)($index + 1), 'sku' => $sku, 'name' => (string)__($name),
                'qty' => $qty, 'unit' => 'C62', 'price' => $price,
                'net' => $net, 'category' => 'S', 'rate' => '20',
                'tax' => $tax, 'reason' => ''
            ];
        }
        $data = [
            'number' => 'DEMO-' . $sample['number'], 'date' => '2026-05-12', 'service_date' => '2026-05-11', 'due_date' => '2026-06-11',
            'currency' => 'EUR', 'order_number' => $sample['order_number'], 'buyer_reference' => 'DEMO-PROCUREMENT-01',
            'seller' => [
                'name' => 'Studio North SAS', 'street' => '24 rue des Ateliers', 'city' => 'Paris',
                'postcode' => '75011', 'country' => 'FR', 'email' => 'billing@example.org', 'vat_id' => 'FR12345678901',
                'contact' => 'Alex Martin', 'phone' => '+33 1 99 00 00 00'
            ],
            'payment_code' => '30', 'iban' => 'FR1420041010050500013M02606',
            'buyer' => [
                'name' => $sample['customer_name'], 'street' => 'Lindenweg 21', 'city' => 'Berlin',
                'postcode' => '10115', 'country' => 'DE', 'email' => 'buyer@example.net', 'vat_id' => ''
            ],
            'lines' => $lines, 'taxes' => [
                ['category' => 'S', 'rate' => '20', 'net' => '76.00', 'tax' => '15.20', 'reason' => '']
            ],
            'net' => '76.00', 'tax' => '15.20', 'gross' => '91.20', 'paid' => '0.00', 'due' => '91.20',
            'has_discount' => false
        ];
        if ($type !== 'creditmemo') {
            return $data;
        }
        $data['type'] = 'creditmemo';
        $data['sample'] = true;
        $data['original_number'] = $data['number'];
        $data['original_date'] = $data['date'];
        $data['number'] = 'DEMO-CM-1000148';
        $data['date'] = '2026-05-19';
        $data['due_date'] = $data['iban'] = '';
        $data['payment_code'] = '1';
        $data['lines'] = [array_replace($lines[0], ['qty' => '1', 'net' => '24.00', 'tax' => '4.80'])];
        $data['taxes'][0]['net'] = $data['net'] = '24.00';
        $data['taxes'][0]['tax'] = $data['tax'] = '4.80';
        $data['gross'] = $data['paid'] = '28.80';
        $data['due'] = '0.00';
        return $data;
    }
}
