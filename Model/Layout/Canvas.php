<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use Magento\Framework\Exception\LocalizedException;
use Mpdf\Barcode;
use Mpdf\Mpdf;
use Mpdf\QrCode\QrCode;

/** Free-position elements use millimetres measured from the top left of each physical page. */
final class Canvas
{
    public const LIMIT = 24;
    private const TOKENS = '/\{\{(?:number|order_number|date|store|currency|type|page|pages)\}\}/';
    private const TYPES = ['text', 'line', 'box', 'fill', 'barcode', 'qr'];
    private const PAGES = ['all', 'first', 'continuation', 'last'];
    private const DEFAULTS = [
        'name' => '', 'kind' => 'text', 'x' => 15, 'y' => 15, 'width' => 50, 'height' => 14,
        'pages' => 'all', 'visible' => true, 'color' => '#24343D', 'stroke' => 0.4,
        'text' => '', 'font_size' => 11, 'bold' => false, 'align' => 'left', 'line_direction' => 'horizontal'
    ];

    public static function validate(array $profile): array
    {
        $layers = array_key_exists('layers', $profile) ? $profile['layers'] : [];
        if (!is_array($layers) || !array_is_list($layers) || count($layers) > self::LIMIT) {
            throw new LocalizedException(__('Use up to %1 canvas layers.', self::LIMIT));
        }
        $paper = self::paper($profile);
        foreach ($layers as $index => $candidate) {
            if (!is_array($candidate) || array_diff_key($candidate, self::DEFAULTS)) {
                throw new LocalizedException(__('Canvas layer %1 has unsupported settings.', $index + 1));
            }
            $layer = $candidate + self::DEFAULTS;
            if (!in_array($layer['kind'], self::TYPES, true)
                || !in_array($layer['pages'], self::PAGES, true)
                || !in_array($layer['align'], ['left', 'center', 'right'], true)
                || !in_array($layer['line_direction'], ['horizontal', 'vertical', 'down', 'up'], true)
                || !is_bool($layer['visible']) || !is_bool($layer['bold'])
                || !is_string($layer['color']) || !preg_match('/^#[a-f0-9]{6}$/iD', $layer['color'])
                || !self::validText($layer['name'], 60) || !self::validText($layer['text'], 400)) {
                throw new LocalizedException(__('Check the type, color and text of canvas layer %1.', $index + 1));
            }
            $staticText = preg_replace(self::TOKENS, '', $layer['text']);
            if ($staticText === null || str_contains($staticText, '{{') || str_contains($staticText, '}}')) {
                throw new LocalizedException(__('Check the placeholders in canvas layer %1.', $index + 1));
            }
            if ($layer['kind'] === 'barcode' && !preg_match('/^[\x20-\x7E]{0,64}$/D', $staticText)) {
                throw new LocalizedException(__('Use up to 64 standard ASCII characters in Code 128 layer %1.', $index + 1));
            }
            if ($layer['kind'] === 'qr' && strlen($staticText) > 160) {
                throw new LocalizedException(__('Shorten the text in QR code layer %1.', $index + 1));
            }
            foreach ([
                'x' => [0, 500], 'y' => [0, 500], 'width' => [1, 500], 'height' => [1, 500],
                'stroke' => [0.1, 4], 'font_size' => [6, 48]
            ] as $field => [$min, $max]) {
                $value = $layer[$field];
                if ((!is_int($value) && !is_float($value) && !is_string($value))
                    || !is_numeric($value) || !is_finite((float)$value) || $value < $min || $value > $max) {
                    throw new LocalizedException(__('Check the dimensions of canvas layer %1.', $index + 1));
                }
                $layer[$field] = round((float)$value, 1);
            }
            [$minWidth, $minHeight] = match ($layer['kind']) {
                'text' => [6, 4], 'line' => [2, 1], 'barcode' => [25, 8], 'qr' => [14, 14], default => [2, 2]
            };
            $layer['width'] = min($paper[0], max($minWidth, $layer['width']));
            $layer['height'] = min($paper[1], max($minHeight, $layer['height']));
            $layer['x'] = min($layer['x'], round($paper[0] - $layer['width'], 1));
            $layer['y'] = min($layer['y'], round($paper[1] - $layer['height'], 1));
            $layers[$index] = $layer;
        }
        return $layers;
    }

    private static function validText(mixed $value, int $limit): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= $limit
            && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value);
    }

    private static function paper(array $p): array
    {
        $formats = ['A4' => [210, 297], 'A5' => [148, 210], 'Letter' => [215.9, 279.4], 'Legal' => [215.9, 355.6]];
        $key = $p['paper'] ?? 'A4';
        $size = $key === 'custom' ? [$p['width'], $p['height']] : ($formats[$key] ?? $formats['A4']);
        return ($p['orientation'] ?? 'P') === 'L' ? [max($size), min($size)] : [min($size), max($size)];
    }

    public static function paint(Mpdf $pdf, array $p, array $data, Tokens $tokens): void
    {
        if (empty($p['layers'])) {
            return;
        }
        $last = $pdf->page;
        $pageOutput = $pdf->pageoutput;
        $font = [$pdf->FontFamily, $pdf->FontStyle, $pdf->FontSizePt];
        // Cache recurring machine-readable marks during this render.
        $marks = [];
        try {
            for ($page = 1; $page <= $last; $page++) {
                $pdf->page = $page;
                foreach ($p['layers'] as $layer) {
                    if (!self::onPage($layer, $page, $last)) {
                        continue;
                    }
                    $value = $tokens->expand(
                        strtr($layer['text'], ['{{page}}' => (string)$page, '{{pages}}' => (string)$last]),
                        $data
                    );
                    $pdf->pageoutput[$page] = [];
                    $pdf->StartTransform();
                    try {
                        self::draw($pdf, $layer, $value, $p['font'], $p['direction'], $marks);
                    } finally {
                        $pdf->StopTransform();
                    }
                }
            }
        } finally {
            $pdf->page = $last;
            $pdf->pageoutput = $pageOutput;
            if ($font[0] !== '') {
                $pdf->SetFont($font[0], $font[1], $font[2], false);
            }
        }
    }

    private static function onPage(array $layer, int $page, int $last): bool
    {
        return $layer['visible'] && match ($layer['pages']) {
            'first' => $page === 1,
            'continuation' => $page > 1,
            'last' => $page === $last,
            default => true
        };
    }

    private static function draw(Mpdf $pdf, array $layer, string $value, string $font, string $direction, array &$marks): void
    {
        $x = min($layer['x'], max(0, $pdf->w - $layer['width']));
        $y = min($layer['y'], max(0, $pdf->h - $layer['height']));
        $w = min($layer['width'], $pdf->w);
        $h = min($layer['height'], $pdf->h);
        $color = sscanf($layer['color'], '#%02x%02x%02x');
        switch ($layer['kind']) {
            case 'text':
                $text = htmlspecialchars(mb_substr($value, 0, 640), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                if ($text === '') {
                    break;
                }
                $style = 'font-family:' . $font . ';font-size:' . $layer['font_size'] . 'pt;line-height:1.22;color:'
                    . $layer['color'] . ';font-weight:' . ($layer['bold'] ? 'bold' : 'normal') . ';text-align:' . $layer['align'];
                $pdf->_out($pdf->_setClippingPath($x, $y, $w, $h));
                $pdf->WriteFixedPosHTML('<div dir="' . $direction . '" style="' . $style . '">' . nl2br($text, false)
                    . '</div>', $x, $y, $w, $h, 'hidden');
                $pdf->StopTransform();
                break;
            case 'fill':
                $pdf->SetFillColor(...$color);
                $pdf->Rect($x, $y, $w, $h, 'F');
                break;
            case 'line':
            case 'box':
                $stroke = min($layer['stroke'], $w, $h);
                $pdf->SetLineWidth($stroke);
                $pdf->SetDrawColor(...$color);
                if ($layer['kind'] === 'line') {
                    [$x1, $y1, $x2, $y2] = match ($layer['line_direction']) {
                        'vertical' => [$x + $w / 2, $y, $x + $w / 2, $y + $h],
                        'down' => [$x, $y, $x + $w, $y + $h],
                        'up' => [$x, $y + $h, $x + $w, $y],
                        default => [$x, $y + $h / 2, $x + $w, $y + $h / 2]
                    };
                    $pdf->Line($x1, $y1, $x2, $y2);
                } else {
                    $pdf->Rect($x + $stroke / 2, $y + $stroke / 2, $w - $stroke, $h - $stroke);
                }
                break;
            case 'barcode':
            case 'qr':
                self::drawCode($pdf, $layer['kind'], $value, $x, $y, $w, $h, $marks);
                break;
        }
    }

    private static function drawCode(Mpdf $pdf, string $kind, string $value, float $x, float $y, float $w, float $h, array &$marks): void
    {
        if ($value === '' || ($kind === 'barcode' && !preg_match('/^[\x20-\x7E]{1,64}$/D', $value))
            || ($kind === 'qr' && strlen($value) > 160)) {
            return;
        }
        $key = $kind . ':' . $value;
        if (count($marks) >= 64 && !isset($marks[$key])) {
            $marks = [];
        }
        if ($kind === 'barcode') {
            $barcode = $marks[$key] ??= (new Barcode())->getBarcodeArray($value, 'C128B');
            $module = $w / ($barcode['maxw'] + $barcode['lightmL'] + $barcode['lightmR']);
            $left = $x + $barcode['lightmL'] * $module;
            $pdf->SetFillColor(255, 255, 255);
            $pdf->Rect($x, $y, $w, $h, 'F');
            $pdf->SetFillColor(0, 0, 0);
            foreach ($barcode['bcode'] as $bar) {
                $width = $bar['w'] * $module;
                if ($bar['t']) {
                    $pdf->Rect($left, $y + 0.6, $width, $h - 1.2, 'F');
                }
                $left += $width;
            }
            return;
        }
        $code = $marks[$key] ??= new QrCode($value, 'M');
        $length = min($h, $w);
        $size = $code->getQrSize();
        $module = $length / $size;
        $left = $x + ($w - $length) / 2;
        $top = $y + ($h - $length) / 2;
        $pdf->SetFillColor(255, 255, 255);
        $pdf->Rect($left, $top, $length, $length, 'F');
        $pdf->SetFillColor(0, 0, 0);
        $matrix = $code->getFinal();
        for ($row = 0; $row < $size; $row++) {
            $start = null;
            for ($column = 0; $column <= $size; $column++) {
                if ($column < $size && $matrix[$row * $size + $column + 1]) {
                    $start ??= $column;
                } elseif ($start !== null) {
                    $pdf->Rect($left + $start * $module, $top + $row * $module, ($column - $start) * $module, $module, 'F');
                    $start = null;
                }
            }
        }
    }
}
