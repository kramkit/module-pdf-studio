<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use KramKit\PdfStudio\Model\Data\Fields;
use Magento\Framework\Exception\LocalizedException;

final class ColumnStyle
{
    public const DEFAULTS = ['column_style' => []];

    /** Validate against the effective table after document fields and tax settings have been validated. */
    public static function validate(array $profile): array
    {
        $raw = array_key_exists('column_style', $profile) ? $profile['column_style'] : [];
        if (!is_array($raw)) {
            throw new LocalizedException(__('Check the item column headings and widths.'));
        }
        if ($raw === []) {
            return [];
        }
        $columns = $profile['type'] === 'terms' ? [] : Fields::columns($profile);
        if ($profile['type'] !== 'terms') {
            foreach ($profile['data_fields'] ?? [] as $field) {
                if ($field['slot'] === 'column') {
                    $columns[] = 'field.' . $field['source'] . '.' . $field['code'];
                }
            }
        }
        $result = [];
        $widths = [];
        foreach ($raw as $key => $style) {
            if (!in_array($key, $columns, true) || !is_array($style)
                || array_diff_key($style, ['label' => true, 'width' => true, 'align' => true])) {
                throw new LocalizedException(__('Choose an available item column for each heading and width.'));
            }
            $label = array_key_exists('label', $style) ? $style['label'] : '';
            if (!is_string($label) || !mb_check_encoding($label, 'UTF-8') || mb_strlen($label, 'UTF-8') > 100
                || preg_match('/[\x00-\x1F\x7F-\x9F\x{2028}\x{2029}]/u', $label)) {
                throw new LocalizedException(__('Use a single line of up to 100 characters for an item column heading.'));
            }
            $label = trim($label, ' ');
            if (array_key_exists('width', $style)) {
                $width = self::width($style['width']);
                if ($width === null) {
                    throw new LocalizedException(__('Enter a whole column width from 1 to 100 percent or leave it blank.'));
                }
                $widths[$key] = $width;
            }
            if (array_key_exists('align', $style) && !in_array($style['align'], ['left', 'center', 'right'], true)) {
                throw new LocalizedException(__('Choose left, center or right alignment for this column.'));
            }
            if ($label !== '' || isset($widths[$key]) || isset($style['align'])) {
                $result[$key] = ['label' => $label] + (isset($widths[$key]) ? ['width' => $widths[$key]] : []);
                if (isset($style['align'])) {
                    $result[$key]['align'] = $style['align'];
                }
            }
        }
        $automatic = count($columns) - count($widths);
        $total = array_sum($widths);
        if ($total + $automatic > 100 || ($automatic === 0 && $total !== 100)) {
            throw new LocalizedException(__('Column widths must total 100 percent or leave at least 1 percent for each automatic column.'));
        }
        return $result;
    }

    /** A derived table can lose or gain columns after the merchant's width budget was validated. */
    public static function automatic(array &$profile): void
    {
        foreach ($profile['column_style'] ?? [] as $key => $style) {
            if (($style['label'] ?? '') === '' && !isset($style['align'])) {
                unset($profile['column_style'][$key]);
            } else {
                unset($profile['column_style'][$key]['width']);
            }
        }
    }

    /** Return a number safe to use as an HTML percentage width. */
    public static function width(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,2}\z/', $value)) {
            $value = (int)$value;
        }
        if ((!is_int($value) && !is_float($value)) || !is_finite($value)
            || $value < 1 || $value > 100 || floor($value) !== (float)$value) {
            return null;
        }
        return (int)$value;
    }
}
