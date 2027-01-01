<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use Magento\Framework\Exception\LocalizedException;
use Mpdf\Mpdf;

final class Brochure
{
    public const DEFAULTS = [
        'brochure_mode' => false,
        'brochure_cover' => true,
        'brochure_description' => 'short',
        'brochure_image' => true,
        'brochure_products_per_page' => 1,
        'brochure_contents' => false,
        'brochure_product_qr' => false,
        'brochure_gallery' => false,
        'brochure_comparison' => false
    ];

    public static function active(array $profile): bool
    {
        return ($profile['brochure_mode'] ?? false) === true
            && in_array($profile['type'] ?? '', ['product', 'catalog'], true);
    }

    public static function validate(array $profile): array
    {
        $settings = array_intersect_key($profile, self::DEFAULTS) + self::DEFAULTS;
        foreach (['brochure_mode', 'brochure_cover', 'brochure_image', 'brochure_contents', 'brochure_product_qr',
            'brochure_gallery', 'brochure_comparison'] as $key) {
            if (!in_array($settings[$key], [true, false, 1, 0, '1', '0'], true)) {
                throw new LocalizedException(__('Check the brochure switch for %1.', $key));
            }
            $settings[$key] = (bool)$settings[$key];
        }
        if (!in_array($settings['brochure_description'], ['short', 'full', 'none'], true)) {
            throw new LocalizedException(__('Choose a supported brochure description.'));
        }
        if (!in_array($settings['brochure_products_per_page'], [1, 2, 3, 4, '1', '2', '3', '4'], true)) {
            throw new LocalizedException(__('Choose between one and four products per brochure page.'));
        }
        $settings['brochure_products_per_page'] = (int)$settings['brochure_products_per_page'];
        if ($settings['brochure_mode']) {
            if (!self::active($settings + $profile)) {
                throw new LocalizedException(__('Brochures are available for product sheets and catalogs.'));
            }
            if (!empty($profile['label_mode']) || !empty($profile['source_enabled'])) {
                throw new LocalizedException(__('Turn off label mode and custom HTML before enabling brochure layout.'));
            }
        }
        return $settings;
    }

    public static function paint(Mpdf $pdf, array $profile, array $data, string $running = ''): void
    {
        $profile = self::validate($profile) + $profile;
        if (!self::active($profile)) {
            throw new LocalizedException(__('Choose a brochure profile.'));
        }
        $items = $data['items'] ?? [];
        if (!$items || count($items) > 50) {
            throw new LocalizedException(__('Select between 1 and 50 products.'));
        }
        $pdf->AddPage();
        if ($running !== '') {
            $pdf->SetHTMLHeader($running);
        }
        if ($profile['brochure_cover']) {
            $pdf->WriteHTML(self::cover($pdf, $profile, $data));
            $pdf->AddPage();
        }
        $catalog = $profile['type'] === 'catalog';
        $contents = $catalog && $profile['brochure_contents'];
        if ($contents) {
            $pdf->WriteHTML('.mpdf_toc { font-size: 10pt; line-height: 1.3 }', \Mpdf\HTMLParserMode::HEADER_CSS);
            $pdf->TOCpagebreakByArray([
                'toc-preHTML' => '<h1 style="margin:0 0 6mm;color:' . self::accent($profile) . '">'
                    . self::text((string)__('Contents')) . '</h1>',
                'links' => true
            ]);
        }
        $perPage = $catalog ? $profile['brochure_products_per_page'] : 1;
        $onPage = 0;
        $items = array_values($items);
        foreach ($items as $index => &$item) {
            if ($onPage >= $perPage || ($onPage > 0 && $pdf->PageBreakTrigger - $pdf->y < 30)) {
                $pdf->AddPage();
                $onPage = 0;
            }
            $item['position'] = (string)($index + 1);
            $page = $pdf->page;
            $pdf->WriteHTML(self::product($pdf, $profile, $item, $perPage, $contents));
            $onPage = $page === $pdf->page ? $onPage + 1 : 1;
        }
        unset($item);
        if ($catalog && $profile['brochure_comparison']) {
            self::comparison($pdf, $profile, $items, $contents);
        }
    }

    private static function cover(Mpdf $pdf, array $profile, array $data): string
    {
        $tokens = new Tokens();
        $brand = $tokens->expand($profile['brand'], $data);
        $title = $tokens->expand($profile['title'], $data);
        $address = $tokens->expand($profile['address'], $data);
        $store = (string)($data['store'] ?? '');
        $accent = self::accent($profile);
        $spacing = min(24, max(2, ($pdf->PageBreakTrigger - $pdf->tMargin) * 0.1));
        $titleSize = $pdf->pgwidth < 95 ? 21 : 34;
        $html = '<div style="border-top:1.6mm solid ' . $accent . ';padding-top:' . $spacing . 'mm">';
        if ($profile['show_logo']) {
            $html .= self::image($pdf, $data['logo'] ?? '', min(42, $pdf->pgwidth * 0.5), 14);
        }
        if ($brand !== '') {
            $html .= '<p style="font-size:11pt;color:' . $accent . ';margin:0 0 3mm">' . self::text($brand) . '</p>';
        }
        $html .= '<h1 style="font-size:' . $titleSize . 'pt;line-height:1.1;margin:0 0 4mm">' . self::text($title) . '</h1>';
        if (($store !== '' && $store !== $brand) || $address !== '') {
            $identity = implode("\n", array_filter([$store === $brand ? '' : $store, $address], static fn ($value) => $value !== ''));
            $html .= '<p style="margin:0 0 4mm">' . self::text($identity) . '</p>';
        }
        if ($profile['type'] === 'catalog') {
            $count = count($data['items']);
            $html .= '<p style="color:' . $accent . ';margin:0">'
                . self::text((string)($count === 1 ? __('1 product') : __('%1 products', $count))) . '</p>';
        }
        if (!empty($data['price_context'])) {
            $html .= '<p style="margin:2mm 0 0">' . self::text($data['price_context']) . '</p>';
        }
        $intro = $tokens->expand($profile['intro'] ?? '', $data);
        if ($intro !== '') {
            $html .= '<p style="line-height:1.45;margin:6mm 0 0">' . self::text($intro) . '</p>';
        }
        $html .= '</div>';
        // A short collection can double as an index without crowding small or landscape covers.
        if ($profile['type'] === 'catalog' && !$profile['brochure_contents'] && $profile['brochure_products_per_page'] === 1
            && $pdf->pgwidth >= 100 && $pdf->PageBreakTrigger - $pdf->tMargin >= 155
            && count($data['items']) <= 8 && mb_strlen($intro . $address . $title) <= 200) {
            $html .= '<table width="100%" style="margin-top:12mm;border-collapse:collapse">';
            foreach (array_values($data['items']) as $index => $item) {
                $name = mb_strimwidth((string)$item['name'], 0, 48, '…', 'UTF-8');
                $rule = 'border-bottom:0.23mm solid #CCDAD7;padding:2.5mm 1mm';
                $html .= '<tr><td width="14%" style="color:' . $accent . ';' . $rule . '">'
                    . sprintf('%02d', $index + 1) . '</td><td style="' . $rule . '">' . self::text($name) . '</td></tr>';
            }
            $html .= '</table>';
        }
        return $html;
    }

    private static function product(Mpdf $pdf, array $profile, array $item, int $perPage, bool $contents): string
    {
        $accent = self::accent($profile);
        $compact = $perPage > 1;
        $titleSize = $compact ? ($pdf->pgwidth < 95 ? 12 : 16) : ($pdf->pgwidth < 95 ? 17 : 26);
        $name = (string)($item['name'] ?? '');
        $html = $profile['type'] === 'catalog' ? '<p style="font-size:10pt;color:' . $accent
            . ';margin:0 0 2mm">' . sprintf('%02d', (int)$item['position']) . '</p>' : '';
        $html .= '<h1 style="border-top:0.8mm solid ' . $accent . ';padding-top:3mm;font-size:'
            . $titleSize . 'pt;line-height:1.1;margin:0 0 3mm">'
            . ($contents ? self::contentsEntry($name) : '') . self::text($name) . '</h1>';
        $columns = $profile['columns'];
        $details = [];
        foreach ($columns as $column) {
            $label = match ($column) {
                'position' => (string)__('No.'),
                'sku' => (string)__('SKU'),
                'price' => (string)__('Price'),
                'attribute' => $item['attribute_label'] ?? ucfirst(str_replace('_', ' ', $profile['attribute'])),
                default => ''
            };
            if ($label !== '' && ($item[$column] ?? '') !== '') {
                $label = ($profile['column_style'][$column]['label'] ?? '') ?: $label;
                $value = $item[$column];
                if ($column === 'price' && isset($item['price_context'])) {
                    $value .= ' (' . $item['price_context'] . ')';
                }
                $details[] = self::detail($label, $value);
            }
        }
        foreach ($profile['data_fields'] ?? [] as $field) {
            if ($field['source'] !== 'product' || !in_array($field['slot'], ['item', 'column'], true)) {
                continue;
            }
            $value = $item['field_values']['product.' . $field['code']] ?? [];
            if (($value['value'] ?? '') !== '') {
                $details[] = self::detail(($field['label'] ?? '') ?: $value['label'], $value['value']);
            }
        }
        $body = $details ? '<p style="color:#334155;margin:0 0 3mm">' . implode('<br>', $details) . '</p>' : '';
        $photos = '';
        if ($profile['brochure_image']) {
            $photos = self::image(
                $pdf,
                $item['image'] ?? '',
                min($compact ? 45 : 145, $pdf->pgwidth * ($compact ? 0.32 : 1)),
                min($compact ? 30 : 92, max(10, ($pdf->PageBreakTrigger - $pdf->tMargin) * ($compact ? 0.6 / $perPage : 0.42)))
            );
            if ($profile['brochure_gallery']) {
                $photos .= self::gallery($pdf, $item['gallery'] ?? [], $compact ? 11 : 24, $compact ? 10 : 18);
            }
        }
        $html .= $compact && $photos !== ''
            ? '<table width="100%" style="border-collapse:collapse"><tr><td width="36%" valign="top">' . $photos
                . '</td><td valign="top">' . $body . '</td></tr></table>'
            : $body . $photos;
        $html .= self::description($profile, $item);
        if ($profile['brochure_product_qr']) {
            $html .= self::productLink($item['product_url'] ?? '');
        }
        if (in_array('barcode', $columns, true) && $profile['sku_barcode'] !== 'none') {
            $code = Barcode::itemCode($profile, $item);
            if ($code !== '') {
                $html .= '<p style="margin:0 0 4mm">' . Barcode::markup($code, $profile['sku_barcode']) . '</p>';
            }
        }
        return $html;
    }

    private static function description(array $profile, array $item): string
    {
        return $profile['brochure_description'] !== 'none' && ($item['brochure_text'] ?? '') !== ''
            ? '<p style="line-height:1.35;margin:2mm 0 3mm">' . self::text($item['brochure_text']) . '</p>' : '';
    }

    private static function gallery(Mpdf $pdf, array $sources, float $width, float $height): string
    {
        $images = '';
        foreach (array_slice($sources, 0, 3) as $source) {
            $image = self::image($pdf, $source, $width, $height, false);
            if ($image !== '') {
                $images .= $image . ' ';
            }
        }
        return $images !== '' ? '<p style="margin:0 0 2mm">' . $images . '</p>' : '';
    }

    public static function safeProductUrl(string $url): bool
    {
        if (strlen($url) > 600 || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        return !empty($parts['host']) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment']);
    }

    private static function productLink(string $url): string
    {
        if (!self::safeProductUrl($url)) {
            return '';
        }
        $escaped = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // Keep the web address clickable even on screens where scanning a printed code is impractical.
        return '<p style="margin:0 0 3mm;font-size:9pt"><barcode code="' . $escaped
            . '" type="QR" size="0.85" /> &nbsp; <a href="' . $escaped . '">'
            . self::text((string)__('View product')) . '</a></p>';
    }

    private static function contentsEntry(string $title): string
    {
        // mPDF decodes the attribute before reinserting its value into HTML at output time.
        $encoded = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<tocentry content="' . htmlspecialchars($encoded, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" />';
    }

    private static function comparison(Mpdf $pdf, array $profile, array $items, bool $contents): void
    {
        $fields = [];
        if (in_array('attribute', $profile['columns'], true)) {
            $fields['attribute'] = (string)($profile['column_style']['attribute']['label'] ?? '');
        }
        foreach ($profile['data_fields'] ?? [] as $field) {
            if ($field['source'] === 'product' && in_array($field['slot'], ['item', 'column'], true)) {
                $fields['product.' . $field['code']] = $field['label'] ?? '';
            }
        }
        if (count($items) < 2 || !$fields) {
            return;
        }

        $groups = array_chunk($items, $pdf->pgwidth >= 135 ? 3 : 2);
        $last = count($groups) - 1;
        if (count($groups[$last]) === 1) {
            // Pair the last product with its neighbor when the final group would contain only one.
            $previous = $groups[$last - 1];
            array_unshift($groups[$last], end($previous));
        }
        $title = (string)__('Specification comparison');
        $started = false;
        foreach ($groups as $group) {
            $rows = '';
            foreach ($fields as $key => $label) {
                $values = [];
                foreach ($group as $item) {
                    $field = $key === 'attribute'
                        ? ['label' => $item['attribute_label'] ?? '', 'value' => $item['attribute'] ?? '']
                        : ($item['field_values'][$key] ?? []);
                    $label = $label ?: ($field['label'] ?? '');
                    $values[] = (string)($field['value'] ?? '');
                }
                if (array_filter($values, static fn (string $value): bool => $value !== '')) {
                    $rows .= '<tr><th scope="row">' . self::text($label) . '</th><td>'
                        . implode('</td><td>', array_map(static fn (string $value): string => self::text($value === '' ? '—' : $value), $values))
                        . '</td></tr>';
                }
            }
            if ($rows === '') {
                continue;
            }
            $pdf->AddPage();
            $head = '<h1 style="font-size:18pt;color:' . self::accent($profile) . ';margin:0 0 5mm">'
                . ($contents && !$started ? self::contentsEntry($title) : '') . self::text($title) . '</h1>';
            $names = array_map(static fn (array $item): string => self::text($item['name'] ?? ''), $group);
            $pdf->WriteHTML($head . '<table width="100%" cellpadding="5" style="border-collapse:collapse;font-size:9pt">'
                . '<thead style="background:#e7f0ee"><tr><th scope="col">' . self::text((string)__('Specification'))
                . '</th><th scope="col">' . implode('</th><th scope="col">', $names)
                . '</th></tr></thead><tbody>' . $rows . '</tbody></table>');
            $started = true;
        }
    }

    private static function accent(array $profile): string
    {
        return $profile['theme'] === 'mono' ? '#171717' : $profile['accent'];
    }

    private static function detail(string $label, string $value): string
    {
        return '<strong>' . self::text($label) . '</strong> ' . self::text($value);
    }

    private static function text(string $value): string
    {
        return nl2br(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
    }

    private static function image(Mpdf $pdf, string $source, float $maxWidth, float $maxHeight, bool $block = true): string
    {
        if (strlen($source) > 1600000 || !preg_match('~\Adata:image/(?:png|jpeg);base64,([A-Za-z0-9+/=]+)\z~', $source, $matches)) {
            return '';
        }
        $bytes = base64_decode($matches[1], true);
        $size = $bytes === false ? false : @getimagesizefromstring($bytes);
        if (!$size || min($size[0], $size[1]) < 1 || !in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            return '';
        }
        $width = min($maxWidth, $maxHeight * $size[0] / $size[1]);
        $key = 'brochure' . count($pdf->imageVars);
        $pdf->imageVars[$key] = $bytes;
        $image = '<img style="width:' . max(0.1, floor($width * 10) / 10) . 'mm" src="var:' . $key . '" />';
        return $block ? '<p style="margin:0 0 3mm">' . $image . '</p>' : $image;
    }
}
