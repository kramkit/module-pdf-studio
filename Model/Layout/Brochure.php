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
        'brochure_image' => true
    ];

    public static function active(array $profile): bool
    {
        return ($profile['brochure_mode'] ?? false) === true
            && in_array($profile['type'] ?? '', ['product', 'catalog'], true);
    }

    public static function validate(array $profile): array
    {
        $settings = array_intersect_key($profile, self::DEFAULTS) + self::DEFAULTS;
        foreach (['brochure_mode', 'brochure_cover', 'brochure_image'] as $key) {
            if (!in_array($settings[$key], [true, false, 1, 0, '1', '0'], true)) {
                throw new LocalizedException(__('Check the brochure switch for %1.', $key));
            }
            $settings[$key] = (bool)$settings[$key];
        }
        if (!in_array($settings['brochure_description'], ['short', 'full', 'none'], true)) {
            throw new LocalizedException(__('Choose a supported brochure description.'));
        }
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
        }
        $nextPage = $profile['brochure_cover'];
        foreach (array_values($items) as $index => $item) {
            if ($nextPage) {
                $pdf->AddPage();
            }
            $item['position'] = (string)($index + 1);
            $pdf->WriteHTML(self::product($pdf, $profile, $item));
            $nextPage = true;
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
        $intro = $tokens->expand($profile['intro'] ?? '', $data);
        if ($intro !== '') {
            $html .= '<p style="line-height:1.45;margin:6mm 0 0">' . self::text($intro) . '</p>';
        }
        $html .= '</div>';
        // A short collection can double as an index without crowding small or landscape covers.
        if ($profile['type'] === 'catalog' && $pdf->pgwidth >= 100 && $pdf->PageBreakTrigger - $pdf->tMargin >= 155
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

    private static function product(Mpdf $pdf, array $profile, array $item): string
    {
        $accent = self::accent($profile);
        $titleSize = $pdf->pgwidth < 95 ? 17 : 26;
        $html = $profile['type'] === 'catalog' ? '<p style="font-size:10pt;color:' . $accent
            . ';margin:0 0 2mm">' . sprintf('%02d', (int)$item['position']) . '</p>' : '';
        $html .= '<h1 style="border-top:0.8mm solid ' . $accent . ';padding-top:3mm;font-size:'
            . $titleSize . 'pt;line-height:1.1;margin:0 0 3mm">' . self::text($item['name'] ?? '') . '</h1>';
        $columns = $profile['columns'];
        $details = [];
        foreach ($columns as $column) {
            $label = match ($column) {
                'position' => (string)__('No.'),
                'sku' => (string)__('SKU'),
                'price' => (string)__('Price'),
                'attribute' => ucfirst(str_replace('_', ' ', $profile['attribute'])),
                default => ''
            };
            if ($label !== '' && ($item[$column] ?? '') !== '') {
                $label = ($profile['column_style'][$column]['label'] ?? '') ?: $label;
                $details[] = self::detail($label, $item[$column]);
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
        if ($details) {
            $html .= '<p style="color:#334155;margin:0 0 3mm">' . implode('<br>', $details) . '</p>';
        }
        if ($profile['brochure_image']) {
            $html .= self::image(
                $pdf,
                $item['image'] ?? '',
                min(145, $pdf->pgwidth),
                min(92, max(10, ($pdf->PageBreakTrigger - $pdf->tMargin) * 0.42))
            );
        }
        if ($profile['brochure_description'] !== 'none' && ($item['brochure_text'] ?? '') !== '') {
            $html .= '<p style="line-height:1.45;margin:2mm 0 5mm">' . self::text($item['brochure_text']) . '</p>';
        }
        if (in_array('barcode', $columns, true) && $profile['sku_barcode'] !== 'none') {
            $code = Barcode::itemCode($profile, $item);
            if ($code !== '') {
                $html .= '<p style="margin:0 0 4mm">' . Barcode::markup($code, $profile['sku_barcode']) . '</p>';
            }
        }
        return $html;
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

    private static function image(Mpdf $pdf, string $source, float $maxWidth, float $maxHeight): string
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
        return '<p style="margin:0 0 4mm"><img style="width:' . max(0.1, floor($width * 10) / 10)
            . 'mm" src="var:' . $key . '" /></p>';
    }
}
