<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use KramKit\PdfStudio\Model\Data\StockSheet;
use Magento\Framework\Exception\LocalizedException;

/** Offline stock labels. All inventory text enters ZPL as hexadecimal field data. */
final class Zpl
{
    public function render(array $items, array $options = []): string
    {
        $dpi = self::integer($options['dpi'] ?? 203, 203, 300);
        if (!in_array($dpi, [203, 300], true)) {
            throw new LocalizedException(__('Choose 203 or 300 dpi for the Zebra stock labels.'));
        }
        $width = self::integer($options['width_mm'] ?? 50, 50, 100);
        $height = self::integer($options['height_mm'] ?? 30, 30, 100);
        $copies = self::integer($options['copies'] ?? 1, 1, 10);
        if (!$items || count($items) > StockSheet::LIMIT || count($items) * $copies > 250) {
            throw new LocalizedException(__('Select up to %1 products and 250 printed labels.', StockSheet::LIMIT));
        }
        $dots = $dpi === 203 ? 8 : 12;
        $left = 2 * $dots;
        $textWidth = ($width - 23) * $dots;
        $qr = ($width - 19) * $dots;
        $out = '';
        foreach ($items as $item) {
            $sku = (string)($item['sku'] ?? '');
            if ($sku === '' || strlen($sku) > 160 || !mb_check_encoding($sku, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $sku)) {
                throw new LocalizedException(__('Use a valid product SKU of up to 160 UTF-8 bytes on Zebra labels.'));
            }
            $name = mb_strimwidth(trim((string)($item['name'] ?? '')), 0, 48, '…', 'UTF-8');
            $quantity = (string)__('Salable: %1', $item['attribute'] ?? '');
            $out .= "^XA\n^CI28\n^PW" . ($width * $dots) . "\n^LL" . ($height * $dots) . "\n^LH0,0\n"
                . self::text($left, 2 * $dots, $textWidth, 3 * $dots, $name, 2)
                . self::text($left, 10 * $dots, $textWidth, (int)(2.5 * $dots), $sku, 2)
                . self::text($left, 18 * $dots, $textWidth, (int)(2.5 * $dots), $quantity, 2)
                . '^FO' . $qr . ',' . (6 * $dots) . '^BQN,2,' . ($dpi === 203 ? 2 : 3)
                . '^FH_^FDLA,' . self::hex($sku) . "^FS\n^PQ" . $copies . "\n^XZ\n";
        }
        return $out;
    }

    private static function text(int $x, int $y, int $width, int $size, string $value, int $lines): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';
        return '^FO' . $x . ',' . $y . '^A0N,' . $size . ',' . (int)round($size * 0.75)
            . '^FB' . $width . ',' . $lines . ',0,L,0^FH_^FD' . self::hex($value) . "^FS\n";
    }

    private static function hex(string $value): string
    {
        return preg_replace('/../', '_$0', strtoupper(bin2hex($value))) ?? '';
    }

    private static function integer(mixed $input, int $min, int $max): int
    {
        $value = is_bool($input) ? false : filter_var($input, FILTER_VALIDATE_INT);
        if ($value === false || $value < $min || $value > $max) {
            throw new LocalizedException(__('Enter a whole Zebra label setting from %1 to %2.', $min, $max));
        }
        return $value;
    }
}
