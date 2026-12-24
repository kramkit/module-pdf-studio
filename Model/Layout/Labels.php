<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use Magento\Framework\Exception\LocalizedException;
use Mpdf\Mpdf;

class Labels
{
    public const DEFAULTS = [
        'label_mode' => false, 'label_width' => 95, 'label_height' => 37,
        'label_margin_top' => 10, 'label_margin_right' => 8, 'label_margin_bottom' => 10, 'label_margin_left' => 8,
        'label_gap_x' => 2, 'label_gap_y' => 2, 'label_rows' => 7, 'label_columns' => 2,
        'label_start' => 1, 'label_copies' => 1, 'label_barcode' => 'C128B'
    ];
    public const TYPES = ['product', 'catalog', 'order', 'pick', 'packing', 'shipment'];
    private const RANGES = [
        'label_width' => [35, 250], 'label_height' => [20, 200],
        'label_margin_top' => [0, 100], 'label_margin_right' => [0, 100],
        'label_margin_bottom' => [0, 100], 'label_margin_left' => [0, 100],
        'label_gap_x' => [0, 50], 'label_gap_y' => [0, 50], 'label_rows' => [1, 20],
        'label_columns' => [1, 10], 'label_start' => [1, 200], 'label_copies' => [1, 50]
    ];

    public static function active(array $profile): bool
    {
        return ($profile['label_mode'] ?? false) === true && in_array($profile['type'] ?? '', self::TYPES, true);
    }

    public static function validate(array $profile): array
    {
        $data = array_intersect_key($profile, self::DEFAULTS) + self::DEFAULTS;
        if (!in_array($data['label_mode'], [true, false, 1, 0, '1', '0'], true)) {
            throw new LocalizedException(__('Check the label sheet switch.'));
        }
        $data['label_mode'] = (bool)$data['label_mode'];
        foreach (self::RANGES as $key => [$min, $max]) {
            $value = is_bool($data[$key]) ? false : filter_var($data[$key], FILTER_VALIDATE_INT);
            if ($value === false || $value < $min || $value > $max) {
                throw new LocalizedException(__('Enter a whole number from %1 to %2 for %3.', $min, $max, $key));
            }
            $data[$key] = $value;
        }
        if (!is_string($data['label_barcode']) || !isset(Barcode::TYPES[$data['label_barcode']])) {
            throw new LocalizedException(__('Choose a supported label barcode.'));
        }
        if ($data['label_mode']) {
            if (!in_array($profile['type'] ?? '', self::TYPES, true)) {
                throw new LocalizedException(__('Labels are unavailable for this document type.'));
            }
            [$width, $height] = self::paper($profile);
            if ($data['label_start'] > $data['label_rows'] * $data['label_columns']
                || $data['label_margin_left'] + $data['label_margin_right'] + $data['label_columns'] * $data['label_width'] + ($data['label_columns'] - 1) * $data['label_gap_x'] > $width + 0.001
                || $data['label_margin_top'] + $data['label_margin_bottom'] + $data['label_rows'] * $data['label_height'] + ($data['label_rows'] - 1) * $data['label_gap_y'] > $height + 0.001) {
                throw new LocalizedException(__('The label grid and margins must fit on the selected paper, and the start slot must exist.'));
            }
        }
        return $data;
    }

    private static function paper(array $p): array
    {
        $sizes = ['A4' => [210, 297], 'A5' => [148, 210], 'Letter' => [215.9, 279.4], 'Legal' => [215.9, 355.6]];
        if (($p['paper'] ?? '') === 'custom') {
            $w = $p['width'] ?? null;
            $h = $p['height'] ?? null;
            if (!is_numeric($w) || !is_numeric($h) || $w < 80 || $h < 80 || $w > 500 || $h > 500) {
                throw new LocalizedException(__('Choose a valid paper size.'));
            }
            $size = [min((float)$w, (float)$h), max((float)$w, (float)$h)];
        } else {
            $size = $sizes[$p['paper'] ?? ''] ?? null;
            if (!$size) {
                throw new LocalizedException(__('Choose a valid paper size.'));
            }
        }
        if (!in_array($p['orientation'] ?? null, ['P', 'L'], true)) {
            throw new LocalizedException(__('Choose a valid paper orientation.'));
        }
        return $p['orientation'] === 'L' ? array_reverse($size) : $size;
    }

    public static function paint(Mpdf $pdf, array $profile, array $data): void
    {
        $p = self::validate($profile);
        if (!self::active($p + $profile)) {
            throw new LocalizedException(__('Choose a label sheet profile.'));
        }
        $items = $data['items'] ?? [];
        if (!is_array($items) || !$items || count($items) > 500 || count($items) * $p['label_copies'] > 500) {
            throw new LocalizedException(__('Select 1 to 500 labels.'));
        }
        $capacity = $p['label_rows'] * $p['label_columns'];
        $slot = $p['label_start'] - 1;
        if ((int)ceil(($slot + count($items) * $p['label_copies']) / $capacity) > 100) {
            throw new LocalizedException(__('A label run may contain at most 100 sheets.'));
        }
        [$width, $height] = self::paper($profile);
        $options = ['orientation' => $width > $height ? 'L' : 'P', 'sheet-size' => [min($width, $height), max($width, $height)],
            'margin-left' => 0, 'margin-right' => 0, 'margin-top' => 0, 'margin-bottom' => 0];
        $pdf->AddPageByArray($options);
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new LocalizedException(__('A label item is invalid.'));
            }
            foreach (['sku', 'name', 'qty'] as $key) {
                if (isset($item[$key]) && !is_string($item[$key]) && !is_numeric($item[$key])) {
                    throw new LocalizedException(__('A label item is invalid.'));
                }
            }
            $sku = mb_substr((string)($item['sku'] ?? ''), 0, 160, 'UTF-8');
            $name = mb_substr((string)($item['name'] ?? ''), 0, 100, 'UTF-8');
            $qty = mb_substr((string)($item['qty'] ?? ''), 0, 24, 'UTF-8');
            $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html = '<div style="font-family:dejavusans;font-size:8pt;line-height:1.15;text-align:center">'
                . '<strong>' . $esc($name) . '</strong><br />' . $esc($sku)
                . ($qty !== '' ? ' &nbsp; ' . $esc((string)__('Qty')) . ': ' . $esc($qty) : '') . '<br />'
                . ($p['label_barcode'] === 'none' ? '' : Barcode::markup(Barcode::itemCode($profile, $item), $p['label_barcode'])) . '</div>';
            for ($copy = 0; $copy < $p['label_copies']; ++$copy) {
                if ($slot >= $capacity) {
                    $pdf->AddPageByArray($options);
                    $slot = 0;
                }
                $x = $p['label_margin_left'] + ($slot % $p['label_columns']) * ($p['label_width'] + $p['label_gap_x']);
                $y = $p['label_margin_top'] + intdiv($slot, $p['label_columns']) * ($p['label_height'] + $p['label_gap_y']);
                $pdf->WriteFixedPosHTML($html, $x + 1, $y + 1, $p['label_width'] - 2, $p['label_height'] - 2, 'auto');
                ++$slot;
            }
        }
    }
}
