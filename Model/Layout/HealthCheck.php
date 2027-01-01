<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use KramKit\PdfStudio\Model\Data\Connections;
use KramKit\PdfStudio\Model\Data\Fields;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;

final class HealthCheck
{
    private const MM_PER_POINT = 25.4 / 72;
    private const PAGE_LIMIT = 200;
    private const BYTE_LIMIT = 16777216;

    public function __construct(
        private Renderer $renderer,
        private Tokens $tokens,
        private Connections $connections
    ) {
    }

    /** Assess the rendered sample and report risk estimates for the selected profile. */
    public function inspect(array $profile, array $data): array
    {
        $checks = [];
        $pages = 0;
        $insertPages = 0;
        $size = null;
        $labels = Labels::active($profile);
        $brochure = Brochure::active($profile);
        try {
            $bytes = $this->renderer->render([[$profile, $data]]);
            if (strlen($bytes) > self::BYTE_LIMIT) {
                throw new LocalizedException(__('The sample exceeds the PDF size limit for this check. Simplify the profile.'));
            }
            $reader = new PdfReader(new PdfParser(StreamReader::createByString($bytes)));
            $pages = $reader->getPageCount();
            if ($pages < 1 || $pages > self::PAGE_LIMIT) {
                throw new LocalizedException(__('The sample exceeds the page limit for this check. Use fewer inserts or reduce forced page breaks.'));
            }
            $insertPages = $labels ? 0 : count(Inserts::review($profile));
            $first = $profile['insert_position'] === 'prepend' ? 1 + $insertPages : 1;
            $size = $reader->getPage($first)->getWidthAndHeight();
            if (!$size) {
                throw new LocalizedException(__('The sample PDF has no readable page dimensions.'));
            }
            $size = array_map(static fn(float $value): float => round($value * self::MM_PER_POINT, 1), $size);
            $checks[] = self::check('pass', __('Rendered %1 PDF page(s) from %2 sample item line(s), including %3 inserted page(s). Document paper measures %4 × %5 mm.',
                $pages, count($data['items']), $insertPages, $size[0], $size[1]));
        } catch (LocalizedException $error) {
            $checks[] = self::check('fail', $error->getMessage());
        }

        if ($size) {
            if ($labels) {
                array_push($checks, ...$this->labels($profile, $data));
            } else {
                array_push($checks, ...$this->layers($profile, $data, $size, $pages - $insertPages));
                if (!$brochure) {
                    array_push($checks, ...$this->flow($profile, $data, $size));
                }
            }
        }
        if (!$labels && Fields::accounting($profile['type'])) {
            array_push($checks, ...$this->finance($profile, $data));
        }
        array_push($checks, ...$this->fields($profile, $labels));
        $checks[] = self::check('warn', __('Review the sample PDF at print size before use. This check estimates fit and cannot verify live record values, fonts, or compliance.'));
        return ['checks' => $checks, 'pages' => $pages];
    }

    private function flow(array $p, array $data, array $size): array
    {
        $checks = [];
        $width = $size[0] - 2 * $p['margin'];
        if ($data['items']) {
            $columns = Fields::columns($p);
            $custom = array_filter($p['data_fields'], static fn(array $field): bool => $field['slot'] === 'column');
            if (count($columns) + count($custom) > floor($width / 17)) {
                $checks[] = self::check('warn', __('The item table has %1 columns across %2 mm. Use fewer columns or a wider sheet if the text wraps or shrinks.',
                    count($columns) + count($custom), round($width, 1)));
            }
            $narrow = [];
            foreach ($p['column_style'] as $key => $style) {
                $percent = ColumnStyle::width($style['width'] ?? null);
                if ($percent === null) {
                    continue;
                }
                $label = $style['label'] ?: (isset(Schema::COLUMNS[$key]) ? (string)__(Schema::COLUMNS[$key]) : $key);
                $space = $width * $percent / 100 - 3.6;
                foreach ($data['items'] as $item) {
                    $value = $item[$key] ?? $item['field_values'][substr($key, 6)]['value'] ?? '';
                    if (max(self::wordWidth($label, $p['size'] * 0.88), self::wordWidth($value, $p['size'])) > $space) {
                        $narrow[] = $label;
                        break;
                    }
                }
            }
            if ($narrow) {
                $checks[] = self::check('warn', __('Sample text may wrap, shrink or clip in these fixed-width columns: %1. Increase the width or use automatic sizing.', implode(', ', $narrow)));
            }
            if (!$narrow && count($columns) + count($custom) >= 4 && in_array('sku', $columns, true)) {
                foreach ($data['items'] as $item) {
                    if (self::wordWidth($item['sku'], $p['size']) > $width * 0.35) {
                        $checks[] = self::check('warn', __('A sample SKU takes up a large share of the item table width. Review how it wraps and whether other columns remain readable.'));
                        break;
                    }
                }
            }
        }
        if (!Footer::multiple($p)) {
            $footer = $this->tokens->expand($p['footer'], $data);
            if (mb_strwidth($footer) > max(120, $width * 2.5)) {
                $checks[] = self::check('warn', __('The expanded footer exceeds the sample footer text limit. Shorten the footer or use separate footer columns.'));
            }
        }
        if ($p['source_enabled']) {
            $checks[] = self::check('warn', __('Review page breaks and content spacing created by custom HTML and CSS in the sample PDF.'));
        }
        return $checks;
    }

    private function layers(array $p, array $data, array $size, int $pageCount): array
    {
        $layers = array_filter($p['layers'], static fn(array $layer): bool => $layer['visible'] && (
            $layer['pages'] !== 'continuation' || $pageCount > 1
        ));
        $checks = [];
        $flow = [$p['margin'], $p['margin'], $size[0] - 2 * $p['margin'], $size[1] - 2 * $p['margin'] - 6];
        $content = ['text', 'barcode', 'qr'];
        $drawn = [];
        foreach ($layers as $index => $layer) {
            $rect = self::rect($layer);
            $name = $layer['name'] ?: (string)__('Layer %1', $index + 1);
            if (in_array($layer['kind'], $content, true)) {
                $largePage = (string)$pageCount;
                $value = $this->tokens->expand(strtr($layer['text'], ['{{page}}' => $largePage, '{{pages}}' => $largePage]), $data);
                if ($layer['kind'] === 'text' && $value !== '' && self::textMayClip($layer, $value)) {
                    $checks[] = self::check('warn', __('Canvas element “%1” may clip the sample text. Enlarge its box or reduce the font size.', $name));
                }
                if (($layer['kind'] === 'barcode' && !preg_match('/\A[\x20-\x7E]{1,64}\z/', $value))
                    || ($layer['kind'] === 'qr' && ($value === '' || strlen($value) > 160))) {
                    $checks[] = self::check('warn', __('Canvas element “%1” cannot encode its sample value. Check the placeholder, length and barcode type.', $name));
                    continue;
                }
                if ($value === '') {
                    continue;
                }
            }
            if (!in_array($layer['kind'], [...$content, 'fill'], true)) {
                continue;
            }
            if (self::intersects($rect, $flow)) {
                $checks[] = self::check('warn', __('Canvas element “%1” crosses the document flow area. Review its position against the content on the affected sample pages.', $name));
            }
            if (in_array($layer['kind'], $content, true) && (min($rect[0], $rect[1]) < 3
                || $rect[0] + $rect[2] > $size[0] - 3 || $rect[1] + $rect[3] > $size[1] - 3)) {
                $checks[] = self::check('warn', __('Canvas element “%1” is within 3 mm of the paper edge. Check the printer margins.', $name));
            }
            $drawn[$index] = ['name' => $name, 'rect' => $rect, 'pages' => self::samplePages($layer['pages'], $pageCount)];
        }
        $overlaps = [];
        foreach ($drawn as $index => $a) {
            foreach ($drawn as $other => $b) {
                if ($other <= $index || ($layers[$index]['kind'] === 'fill' && $layers[$other]['kind'] === 'fill')
                    || !array_intersect($a['pages'], $b['pages']) || !self::intersects($a['rect'], $b['rect'])) {
                    continue;
                }
                $overlaps[] = $a['name'] . ' / ' . $b['name'];
            }
        }
        if ($overlaps) {
            $checks[] = self::check('warn', __('%1 pair(s) of canvas elements overlap on the same sample page, including %2. Review the layer order or move the elements.',
                count($overlaps), implode(', ', array_slice($overlaps, 0, 4))));
        }
        return $checks;
    }

    private function labels(array $p, array $data): array
    {
        foreach ($data['items'] as $item) {
            if (mb_strlen($item['name']) > 100 || mb_strlen($item['sku']) > 160
                || max(self::wordWidth($item['name'], 8), self::wordWidth($item['sku'], 8)) > $p['label_width'] - 2) {
                return [self::check('warn', __('A sample name or SKU may shrink or be shortened on the label. Check the printed text and barcode.'))];
            }
        }
        return [];
    }

    private function finance(array $p, array $data): array
    {
        $checks = [];
        $amounts = $data['sample_amounts'];
        if ($amounts['total'] + $amounts['tax'] !== $amounts['total_incl']
            || $amounts['total_incl'] - $amounts['discount'] !== $amounts['grand']) {
            $checks[] = self::check('fail', __('The sample subtotal, discount and tax do not reconcile with its grand total.'));
        } else {
            $checks[] = self::check('pass', __('The sample subtotal, discount and tax reconcile with its grand total.'));
        }
        if (!$p['show_totals']) {
            $checks[] = self::check('warn', __('The totals block is hidden on this sales document. Enable it if the recipient needs the document amount.'));
        }
        $columns = Fields::columns($p);
        if (array_intersect($columns, Schema::MONEY) && !in_array('qty', $columns, true)) {
            $checks[] = self::check('warn', __('The table displays financial columns without item quantities. Add Quantity to help recipients verify line amounts.'));
        }
        if ($data['has_discount'] && !in_array('discount', $columns, true)) {
            $checks[] = self::check('warn', __('The sample contains a discount without a per-item discount column. Add Discount to explain differences between line amounts and the final amount.'));
        }
        return $checks;
    }

    private function fields(array $p, bool $labels): array
    {
        $checks = [];
        $usesAttribute = in_array('attribute', $p['columns'], true)
            || ($p['item_code_source'] === 'attribute' && (in_array('barcode', $p['columns'], true) || $labels));
        if ($usesAttribute) {
            try {
                Fields::validate(['type' => $p['type'], 'data_fields' => [
                    ['source' => 'product', 'code' => $p['attribute'], 'slot' => 'column']
                ]]);
            } catch (LocalizedException) {
                $checks[] = self::check('warn', __('The selected product attribute is outside the allowed document fields. Choose an approved storefront attribute.'));
            }
        }
        $unknown = [];
        foreach (['custom_order', 'custom_item'] as $source) {
            $approved = $this->connections->options($source);
            foreach ($p['data_fields'] as $field) {
                if ($field['source'] === $source && !isset($approved[$field['code']])) {
                    $unknown[] = $field['code'];
                }
            }
        }
        if ($unknown) {
            $checks[] = self::check('warn', __('These connected fields are unavailable in this installation: %1. Remove the fields or check the approved connections.', implode(', ', $unknown)));
        }
        return $checks;
    }

    private static function rect(array $layer): array
    {
        return [$layer['x'], $layer['y'], $layer['width'], $layer['height']];
    }

    private static function intersects(array $a, array $b): bool
    {
        return min($a[0] + $a[2], $b[0] + $b[2]) - max($a[0], $b[0]) > 0.5
            && min($a[1] + $a[3], $b[1] + $b[3]) - max($a[1], $b[1]) > 0.5;
    }

    private static function samplePages(string $scope, int $last): array
    {
        return match ($scope) {
            'first' => [1],
            'last' => [$last],
            'continuation' => [2, $last],
            default => $last > 1 ? [1, 2, $last] : [1]
        };
    }

    private static function wordWidth(string $value, float $fontSize): float
    {
        $words = preg_split('/\s+/u', $value) ?: [''];
        return max(array_map('mb_strwidth', $words)) * $fontSize * 0.55 * self::MM_PER_POINT;
    }

    private static function textMayClip(array $layer, string $value): bool
    {
        $unit = $layer['font_size'] * self::MM_PER_POINT;
        $linewidth = max(1, (int)floor($layer['width'] / ($unit * 0.55)));
        $lines = 0;
        foreach (preg_split('/\R/u', $value) ?: [''] as $line) {
            $lines += max(1, (int)ceil(mb_strwidth($line) / $linewidth));
        }
        return $lines * $unit * 1.22 > $layer['height'];
    }

    private static function check(string $level, \Stringable|string $message): array
    {
        return ['level' => $level, 'message' => (string)$message];
    }
}
