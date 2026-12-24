<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use Magento\Framework\Exception\LocalizedException;

/** Consolidate identical stock lines and retain the quantity to put in each order. */
class PickRun
{
    public function combine(array $documents): array
    {
        $items = [];
        $numbers = [];
        foreach ($documents as $doc) {
            $number = (string)$doc['number'];
            if (isset($numbers[$number])) {
                throw new LocalizedException(__('Select each order only once.'));
            }
            $numbers[$number] = true;
            foreach ($doc['items'] as $row) {
                $key = json_encode([$row['sku'], $row['name'], $row['options'], $row['attribute'],
                    $row['field_values'] ?? []], JSON_THROW_ON_ERROR);
                if (!isset($items[$key])) {
                    $items[$key] = ['item' => $row, 'allocations' => []];
                }
                // Magento quantity fields have four decimal places. Sum them as scaled integers.
                $scaled = (int)round((float)$row['qty'] * 10000);
                $allocation = &$items[$key]['allocations'];
                $allocation[$number] = ($allocation[$number] ?? 0) + $scaled;
                unset($allocation);
            }
        }
        if (!$items) {
            throw new LocalizedException(__('The selected orders have no remaining items to ship.'));
        }
        $rows = [];
        foreach ($items as $line) {
            $row = $line['item'];
            $row['qty'] = (string)(array_sum($line['allocations']) / 10000);
            $byOrder = [];
            foreach ($line['allocations'] as $number => $qty) {
                $byOrder[] = '#' . $number . ' × ' . ($qty / 10000);
            }
            $row['options'] = trim($row['options'] . "\n" . implode('  ·  ', $byOrder));
            $rows[] = $row;
        }
        usort($rows, static fn(array $a, array $b) => strnatcasecmp($a['sku'], $b['sku']));
        return [
            'type' => 'pick', 'items' => $rows, 'totals' => [], 'notes' => '',
            'number' => (string)__('%1 orders', count($numbers)), 'order_number' => '', 'customer_name' => '',
            'date' => '', 'currency' => '', 'shipping' => '', 'tracking' => '', 'billing' => '', 'delivery' => '',
            'payment' => ''
        ];
    }
}
