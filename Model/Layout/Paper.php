<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use KramKit\PdfStudio\Model\Data\Fields;
use Magento\Framework\Exception\LocalizedException;

final class Paper
{
    public const FORMATS = [
        'A4' => [210, 297], 'A5' => [148, 210], 'Letter' => [215.9, 279.4], 'Legal' => [215.9, 355.6],
        'receipt58' => [58, 200], 'receipt80' => [80, 200]
    ];
    private const RECEIPTS = ['receipt58' => [8, 10, 3], 'receipt80' => [10, 12, 4]];

    public static function receipt(array $p): bool
    {
        return isset(self::RECEIPTS[$p['paper'] ?? '']);
    }

    public static function size(array $p): array
    {
        $key = $p['paper'] ?? 'A4';
        $size = $key === 'custom' ? [$p['width'], $p['height']] : (self::FORMATS[$key] ?? self::FORMATS['A4']);
        return ($p['orientation'] ?? 'P') === 'L' ? [max($size), min($size)] : [min($size), max($size)];
    }

    public static function engineFormat(array $p): array|string
    {
        $size = self::size($p);
        return $p['paper'] === 'custom' || self::receipt($p) ? [min($size), max($size)] : $p['paper'];
    }

    public static function validateReceipt(array $p): void
    {
        if (!self::receipt($p)) {
            return;
        }
        [$margin, $font, $columns] = self::RECEIPTS[$p['paper']];
        if ($p['orientation'] !== 'P' || $p['duplex']) {
            throw new LocalizedException(__('Use portrait orientation and turn off duplex for receipt paper.'));
        }
        if ($p['margin'] > $margin || $p['size'] > $font) {
            throw new LocalizedException(__('For this receipt width, use margins up to %1 mm and font size up to %2 pt.', $margin, $font));
        }
        if (Brochure::active($p) || $p['insert_pdf'] !== '') {
            throw new LocalizedException(__('Choose standard paper for product brochures or PDF insert pages.'));
        }
        if (!Labels::active($p)) {
            $visible = Fields::columns($p);
            $custom = array_filter($p['data_fields'], static fn(array $field): bool => $field['slot'] === 'column');
            if (count($visible) + count($custom) > $columns || array_intersect(['image', 'barcode'], $visible)) {
                throw new LocalizedException(__('Choose up to %1 receipt columns without item images or barcodes.', $columns));
            }
        }
    }
}
