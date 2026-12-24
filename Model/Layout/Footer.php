<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

/** Rows for the multi-block footer. The enclosing table supplies the type size and decoration. */
final class Footer
{
    private const MIN_COLUMN_MM = 36;

    public static function multiple(array $profile): bool
    {
        return ($profile['footer_2'] ?? '') !== '' || ($profile['footer_3'] ?? '') !== ''
            || ($profile['footer_4'] ?? '') !== '';
    }

    public static function cells(array $p, array $d, array $style, Tokens $tokens): string
    {
        $blocks = [];
        foreach (['footer', 'footer_2', 'footer_3', 'footer_4'] as $key) {
            $expanded = $tokens->expand($p[$key] ?? '', $d);
            $lines = preg_split('/\R/u', $expanded) ?: [];
            $lines = array_values(array_filter(array_map('trim', $lines), static fn(string $line) => $line !== ''));
            if ($lines) {
                $blocks[] = implode("\n", count($lines) <= 4
                    ? $lines
                    : [...array_slice($lines, 0, 3), implode(' ', array_slice($lines, 3))]);
            }
        }

        $count = count($blocks);
        $available = $style['available'];
        $columns = $available >= $count * self::MIN_COLUMN_MM ? max(1, $count) : 1;
        $width = $available / $columns;
        // Stacking also consumes vertical space, so share a smaller text budget on compact sheets.
        $limit = $columns === 1 && $count > 1 ? min(180, max(64, (int)($available * 4 / $count))) : 180;
        $align = $style[$p['footer_alignment']] ?? 'center';
        $padding = $p['footer_style'] === 'rule' ? 'padding:2mm 1.6mm 0' : 'padding:1.6mm';
        $cell = static fn(string $text, string $alignment, string $attributes, string $extra = ''): string =>
            '<td align="' . $alignment . '" valign="top" ' . $attributes . ' style="' . $padding . $extra . '">'
            . $text . '</td>';

        $html = '';
        $percentage = round(100 / $columns, 3);
        foreach (array_chunk($blocks, $columns) as $row) {
            $html .= '<tr>';
            foreach ($row as $text) {
                $html .= $cell(self::text($text, $width, $limit), $align, 'width="' . $percentage . '%"');
            }
            $html .= '</tr>';
        }

        // A full row keeps the Factur-X mark and page numbers clear of the text columns.
        $span = 'colspan="' . $columns . '"';
        if (isset($d['issuer']) && ($p['watermark'] ?? '') !== '') {
            $mark = trim(preg_replace('/\s+/u', ' ', $tokens->expand($p['watermark'], $d)) ?? '');
            if ($mark !== '') {
                $html .= '<tr>' . $cell('<b>' . self::text($mark, $available, 80) . '</b>', $align, $span) . '</tr>';
            }
        }
        if ($p['show_pages'] ?? false) {
            $html .= '<tr>' . $cell('{PAGENO} / {nbpg}', $style['end'], $span, ';white-space:nowrap') . '</tr>';
        }
        return $html;
    }

    private static function text(string $text, float $width, int $limit): string
    {
        $text = mb_strimwidth($text, 0, $limit, '…', 'UTF-8');
        // At 8pt, allow a break within long references without splitting a Unicode grapheme.
        $maxRun = max(1, (int)(($width - 3.2) / 2.85));
        $glyph = '(?![\s\x{200B}])\X';
        $pattern = '/((?:' . $glyph . '){' . $maxRun . '})(?=' . $glyph . ')/u';
        $text = preg_replace($pattern, '${1}' . "\u{200B}", $text) ?? $text;
        return nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
    }
}
