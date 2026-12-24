<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

/** Printable geometry and the bounded design choices shared by document types. */
final class Stationery
{
    public const DEFAULTS = [
        'stationery' => 'none',
        'stationery_accent' => '',
        'stationery_weight' => 0,
        'header_layout' => 'theme',
        'header_background' => 'none',
        'header_inset' => 0,
        'header_rule' => 'theme',
        'logo_width' => 32,
        'logo_placement' => 'above',
        'logo_alignment' => 'auto',
        'running_header' => 'none',
        'running_style' => 'rule',
        'footer_style' => 'rule',
        'footer_alignment' => 'start'
    ];

    public const CHOICES = [
        'stationery' => ['none', 'frame', 'rail', 'band', 'top'],
        'header_layout' => ['theme', 'split', 'reverse', 'stacked'],
        'header_background' => ['none', 'tint', 'solid'],
        'header_rule' => ['theme', 'none', 'solid', 'dashed', 'double'],
        'logo_placement' => ['above', 'below', 'separate'],
        'logo_alignment' => ['auto', 'start', 'center', 'end'],
        'running_header' => ['none', 'reference', 'brand'],
        'running_style' => ['rule', 'tint', 'band'],
        'footer_style' => ['plain', 'rule', 'accent', 'tint', 'band'],
        'footer_alignment' => ['start', 'center', 'end']
    ];

    public const RANGES = [
        'stationery_weight' => [0, 6],
        'header_inset' => [0, 8],
        'logo_width' => [12, 52]
    ];

    public static function layout(array $profile): array
    {
        $p = $profile + self::DEFAULTS;
        $ink = $p['stationery_accent'] ?: ($p['theme'] === 'mono' ? '#171717' : $p['accent']);
        $rgb = sscanf($ink, '#%02x%02x%02x');
        $tint = sprintf('#%02X%02X%02X', ...array_map(static fn($v) => (int)round($v * 0.12 + 224.4), $rgb));
        $weight = $p['stationery_weight'] ?: match ($p['stationery']) {
            'frame' => 0.35, 'rail' => 1.5, 'band', 'top' => 2, default => 0
        };
        $inset = $p['header_inset'];
        $padding = match ($p['stationery']) {
            'frame' => [$inset + 3, $inset + 3, $inset + 3, $inset + 3],
            'rail' => [$inset, $inset, $inset, $inset + 4],
            'band' => [$inset, $inset, $inset + 2, $inset],
            'top' => [$inset + 2, $inset, $inset, $inset],
            default => [$inset, $inset, $inset, $inset]
        };
        if ($p['header_background'] !== 'none') {
            $padding = array_map(static fn($v) => max(3, $v), $padding);
        }
        $sizes = ['A4' => [210, 297], 'A5' => [148, 210], 'Letter' => [215.9, 279.4], 'Legal' => [215.9, 355.6]];
        $size = $sizes[$p['paper']] ?? [$p['width'], $p['height']];
        $width = $p['orientation'] === 'L' ? max($size) : min($size);
        $available = $width - 2 * $p['margin'];
        $inner = $available - $padding[1] - $padding[3] - match ($p['stationery']) {
            'frame' => 2 * $weight, 'rail' => $weight, default => 0
        };
        $stacked = $p['header_layout'] === 'stacked' || ($p['header_layout'] === 'theme' && $p['theme'] === 'atelier');
        $logoSpace = $p['logo_placement'] === 'separate' || $stacked ? $inner : $inner * 0.46;
        if ($p['header_layout'] === 'theme' && $p['theme'] === 'grid' && $p['logo_placement'] !== 'separate') {
            $logoSpace -= 6;
        }
        return [
            'ink' => $ink, 'contrast' => self::contrast($ink), 'tint' => $tint,
            'weight' => $weight, 'padding' => $padding, 'available' => $available,
            'logo_width' => max(8, min($p['logo_width'], floor($logoSpace * 10) / 10)),
            'start' => $p['direction'] === 'rtl' ? 'right' : 'left',
            'end' => $p['direction'] === 'rtl' ? 'left' : 'right'
        ];
    }

    public static function contrast(string $hex): string
    {
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
        $light = static function (int $value): float {
            $channel = $value / 255;
            return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        };
        $luminance = $light($r) * 0.2126 + $light($g) * 0.7152 + $light($b) * 0.0722;
        return $luminance >= 0.179 ? '#000000' : '#FFFFFF';
    }
}
