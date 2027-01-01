<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use KramKit\PdfStudio\Model\Data\Fields;
use KramKit\PdfStudio\Model\Profile\Schema;

/** Only the renderer produces markup. Merchant and order strings enter as escaped text. */
class Markup
{
    public function __construct(private Tokens $tokens)
    {
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function lines(string $text): string
    {
        return nl2br($this->escape($text), false);
    }

    private function receiptWrap(string $text, array $profile, int $width): string
    {
        if (!Paper::receipt($profile)) {
            return $text;
        }
        $glyph = '(?![\s\x{200B}])\X';
        return preg_replace('/((?:' . $glyph . '){' . $width . '})(?=' . $glyph . ')/u', '${1}' . "\u{200B}", $text) ?? $text;
    }

    public function footer(array $p, array $d): string
    {
        $p += Stationery::DEFAULTS;
        $style = Stationery::layout($p);
        if (Footer::multiple($p)) {
            return '<table width="100%" style="font-size:8pt;' . $this->furniture($p['footer_style'], $style, 'top')
                . '">' . Footer::cells($p, $d, $style, $this->tokens) . '</table>';
        }
        $plain = $this->tokens->expand($p['footer'], $d);
        $lines = preg_split('/\R/u', $plain) ?: [];
        $lines = array_values(array_filter(array_map('trim', $lines), static fn($line) => $line !== ''));
        if (count($lines) > 4) {
            $lines[3] = implode(' ', array_slice($lines, 3));
            $lines = array_slice($lines, 0, 4);
        }
        // Avoid unbounded token expansion in a footer on compact custom sheets.
        $text = $this->lines(mb_strimwidth(implode("\n", $lines), 0, (int)max(120, $style['available'] * 2.5), '…'));
        if (isset($d['issuer']) && $p['watermark'] !== '') {
            $mark = $this->escape($this->shortText($this->tokens->expand($p['watermark'], $d), 80));
            $text = '<b>' . $mark . '</b>' . ($text !== '' ? ' · ' . $text : '');
        }
        $page = $p['show_pages'] ? '{PAGENO} / {nbpg}' : '';
        if ($page === '' && $text === '') {
            return '';
        }
        $align = $style[$p['footer_alignment']] ?? 'center';
        $cell = $p['footer_style'] === 'rule' ? 'padding-top:2mm' : 'padding:1.6mm';
        $values = '<td align="' . ($text === '' ? $style['end'] : $align) . '" style="' . $cell . '">'
            . ($text === '' ? $page : $text) . '</td>';
        if ($text !== '' && $page !== '') {
            $values .= '<td align="' . $style['end'] . '" width="21%" style="' . $cell . ';white-space:nowrap">'
                . $page . '</td>';
        }
        return '<table width="100%" style="font-size:8pt;' . $this->furniture($p['footer_style'], $style, 'top')
            . '"><tr>' . $values . '</tr></table>';
    }

    public function runningHeader(array $p, array $d): string
    {
        $p += Stationery::DEFAULTS;
        if ($p['running_header'] === 'none') {
            return '';
        }
        $style = Stationery::layout($p);
        $title = $p['running_header'] === 'brand'
            ? $this->tokens->expand($p['brand'], $d) ?: $d['store']
            : $this->tokens->expand($p['title'], $d);
        $limit = (int)max(14, $style['available'] * 0.62);
        return '<table width="100%" style="font-size:8pt;' . $this->furniture($p['running_style'], $style, 'bottom')
            . '"><tr><td style="padding:1.6mm"><b>' . $this->escape($this->shortText($title, $limit))
            . '</b></td><td align="' . $style['end'] . '" style="padding:1.6mm">'
            . $this->escape($this->shortText('#' . $d['number'], 34)) . '</td></tr></table>';
    }

    private function shortText(string $text, int $limit): string
    {
        return mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), 0, $limit, '…');
    }

    private function furniture(string $mode, array $style, string $edge): string
    {
        return match ($mode) {
            'band' => 'background-color:' . $style['ink'] . ';color:' . $style['contrast'],
            'tint' => 'background-color:' . $style['tint'] . ';color:#24343D',
            'accent' => 'border-' . $edge . ':0.5mm solid ' . $style['ink'] . ';color:#485963',
            'rule' => 'border-' . $edge . ':0.25mm solid #CBD4D6;color:#485963',
            default => 'color:#485963'
        };
    }

    public function body(array $p, array $d): string
    {
        $p += Stationery::DEFAULTS;
        $receipt = Paper::receipt($p);
        $text = fn(string $key) => $this->lines($this->tokens->expand($p[$key], $d));
        $theme = $p['theme'];
        $ink = $theme === 'mono' ? '#171717' : $p['accent'];
        $font = $p['font'] !== 'dejavusans' ? $p['font'] : match ($theme) {
            'atelier' => 'dejavuserif', 'mono' => 'dejavusansmono', default => $p['font']
        };
        $size = $p['size'];
        $compact = in_array($theme, ['ledger', 'parcel', 'mono'], true)
            || ($theme === 'atelier' && $p['orientation'] === 'L');
        $border = in_array($theme, ['grid', 'ledger'], true)
            ? 'border:0.2mm solid #CDD6DB;' : 'border-bottom:0.2mm solid #DDE4E7;';
        $padded = match ($p['density'] ?? 'regular') { 'compact' => '1.4mm', 'airy' => '4mm', default => $compact ? '2mm' : '3mm' };
        $header = Stationery::contrast($ink);
        $css = '<style>body{color:#24343D;font-family:' . $font . ';font-size:' . $size . 'pt;line-height:1.42}'
            . 'table{border-collapse:collapse;font-family:' . $font . ';font-size:' . $size . 'pt}'
            . 'td,th{vertical-align:top} .muted{color:#51616A;font-size:85%}'
            . '.section{margin-top:5mm;margin-bottom:4mm}.tag{color:' . $ink . ';font-size:82%;font-weight:bold}'
            . '.lines td,.lines th{padding:' . $padded . ($receipt ? ' 0.9mm;' : ' 1.8mm;') . $border . '}'
            . '.lines th{background-color:' . $ink . ';color:' . $header . ';font-size:88%}'
            . '.summary td{padding:1.4mm 1.8mm}.box{padding:3mm;background-color:#F3F6F7}'
            . '.prose{margin-top:6mm;line-height:1.55}.amount{font-weight:bold;font-size:112%;border-top:0.35mm solid '
            . $ink . '}</style>';
        $hybrid = isset($d['issuer']);
        if (!$hybrid) {
            $p['columns'] = Fields::columns($p);
        }
        $letterhead = $this->letterhead($p, $d, $text);
        $barcode = '';
        if ($p['barcode'] !== 'none') {
            $code = $hybrid ? $d['number'] : match ($p['document_code_source'] ?? 'number') {
                'tracking' => $d['tracking_number'] ?? '',
                'order_number' => $d['order_number'] ?? '',
                default => $d['number']
            };
            $barcode = '<div style="text-align:right;margin-top:3mm">' . Barcode::markup($code, $p['barcode']) . '</div>';
        }
        $parts = array_fill_keys(['intro', 'details', 'items', 'totals', 'notes', 'body'], '');
        if ($p['intro'] !== '') {
            $parts['intro'] .= '<div class="section">' . $text('intro') . '</div>';
        }
        if (!$hybrid && !empty($p['show_gift_message']) && !empty($d['gift_message'])) {
            $parts['intro'] .= '<div class="section box">' . $this->lines($d['gift_message']) . '</div>';
        }
        if (!in_array($p['type'], Schema::CATALOG, true)) {
            $parts['details'] .= $this->details($p, $d);
        }
        $parts['details'] .= Fields::markup($p, $d, 'details');
        $rows = [];
        if ($p['type'] !== 'terms') {
            $parts['items'] .= '<div style="height:5mm"></div>' . $this->items($p, $d, $theme, $rows);
        }
        if ($p['show_totals'] && $d['totals'] && !in_array($p['type'], Schema::CATALOG, true)) {
            $parts['totals'] .= '<div style="height:3mm"></div><table class="summary" width="' . ($receipt ? '100%' : '57%')
                . '" align="right" style="page-break-inside:avoid">';
            foreach ($d['totals'] as $sum) {
                $class = !empty($sum['strong']) ? ' class="amount"' : '';
                $parts['totals'] .= '<tr><td' . $class . '>' . $this->escape($sum['label']) . '</td><td align="right"'
                    . $class . '>' . $this->escape($sum['value']) . '</td></tr>';
            }
            $parts['totals'] .= '</table>';
        }
        if ($p['show_notes'] && $d['notes'] !== '' && !in_array($p['type'], Schema::NO_PRICE, true)) {
            $parts['notes'] .= '<div class="section"><b>' . $this->escape((string)__('Notes')) . '</b><br>'
                . $this->lines($d['notes']) . '</div>';
        }
        if ($p['body'] !== '') {
            $parts['body'] .= '<div class="prose">' . $text('body') . '</div>';
        }
        $parts['totals'] .= Fields::markup($p, $d, 'totals');
        $html = $blocks = '';
        $slots = array_fill_keys(array_keys($parts), '');
        $sections = $p['sections'] ?? array_map(static fn($kind) => ['kind' => $kind, 'condition' => 'always'],
            ['intro', 'details', 'items', 'totals', 'notes', 'body']);
        foreach ($sections as $section) {
            if (!Sections::visible($section['condition'], $p, $d)) {
                continue;
            }
            $kind = $section['kind'];
            if (isset($parts[$kind])) {
                $slots[$kind] = $parts[$kind];
                $html .= $parts[$kind];
                continue;
            }
            $heading = $this->lines($this->tokens->expand($section['heading'] ?? '', $d));
            $content = $this->lines($this->tokens->expand($section['text'] ?? '', $d));
            $label = $heading !== '' ? '<b>' . $heading . '</b><br>' : '';
            $block = match ($kind) {
                'text' => '<div class="section">' . $label . $content . '</div>',
                'callout' => '<div class="section box" style="border-left:1mm solid ' . $ink . '">' . $label . $content . '</div>',
                'divider' => '<div class="section" style="border-top:0.3mm solid ' . $ink . '"></div>',
                'signature' => '<div class="section" style="page-break-inside:avoid">' . $label . $content
                    . '<div style="margin-top:12mm;border-top:0.25mm solid #51616A;width:55%"></div></div>',
                default => ''
            };
            $html .= $block;
            $blocks .= $block;
        }
        if (!$hybrid && !empty($p['source_enabled'])) {
            $slots += ['letterhead' => $letterhead, 'barcode' => $barcode, 'content' => $html, 'blocks' => $blocks];
            return $css . SourceLayout::render($p, $d, $slots, $rows, $this->tokens);
        }
        return $css . $letterhead . $barcode . $html;
    }

    private function letterhead(array $p, array $d, callable $text): string
    {
        $style = Stationery::layout($p);
        $ink = $style['ink'];
        $solid = $p['header_background'] === 'solid';
        $headingColor = $solid ? $style['contrast'] : '#24343D';
        $muted = '<span style="font-size:85%;color:' . ($solid ? $headingColor : '#51616A') . '">';
        $edgeInk = $solid ? $headingColor : $ink;
        $layout = Paper::receipt($p) ? 'stacked' : ($p['header_layout'] === 'theme' ? $p['theme'] : $p['header_layout']);
        $reverse = in_array($layout, ['parcel', 'reverse'], true);
        $stacked = in_array($layout, ['atelier', 'stacked'], true);
        $logoAlign = $style[$p['logo_alignment']] ?? 'center';
        if ($p['logo_alignment'] === 'auto' && $p['logo_placement'] !== 'separate' && !$stacked) {
            $logoAlign = $reverse ? $style['end'] : $style['start'];
        }
        $logo = $p['show_logo'] ? $this->logo($d['logo'] ?? '', $style['logo_width']) : '';
        if ($logo !== '') {
            $logo = '<div align="' . $logoAlign . '">' . $logo . '</div>';
        }
        $brand = $text('brand') ?: $this->escape($d['store']);
        $identity = '<b style="font-size:135%">' . $brand . '</b>';
        if (isset($d['issuer'])) {
            $identity .= '<br>' . $muted . $this->lines($d['issuer']) . '</span>';
        } elseif ($p['address'] !== '') {
            $identity .= '<br>' . $muted . $text('address') . '</span>';
        }
        $identity = match ($p['logo_placement']) {
            'above' => $logo . $identity, 'below' => $identity . $logo, default => $identity
        };
        $title = $text('title');
        $reference = '<b>#' . $this->escape((string)$d['number']) . '</b><br>'
            . $muted . $this->escape($d['date']) . '</span>';
        if ($d['order_number'] !== '' && in_array($p['type'], Schema::CHILD, true)) {
            $reference .= '<br>' . $this->escape((string)__('Order #%1', $d['order_number']));
        }
        $document = '<b style="font-size:175%">' . $title . '</b><br>' . $reference;
        $line = $p['header_rule'] === 'theme' ? match ($layout) {
            'atelier', 'stacked' => 'border-top:0.3mm solid ' . $edgeInk . ';',
            'parcel' => 'border-top:2mm solid ' . $edgeInk . ';border-bottom:0.6mm solid ' . $edgeInk . ';',
            'horizon' => 'border-bottom:0.25mm solid #CDD6DB;',
            'mono' => 'border-bottom:0.3mm dashed ' . $edgeInk . ';',
            'grid' => 'border:0.45mm solid ' . $edgeInk . ';',
            'stripe' => 'border-top:4mm solid ' . $edgeInk . ';',
            'ledger' => 'border-top:0.5mm solid ' . $edgeInk . ';border-bottom:0.5mm solid ' . $edgeInk . ';',
            default => 'border-bottom:1mm solid ' . $edgeInk . ';'
        } : '';
        $pad = $layout === 'grid' ? '3mm' : '3mm 0';
        $pair = static fn($first, $second) => '<table width="100%" style="color:' . $headingColor . ';' . $line
            . '"><tr><td align="' . $style['start'] . '" width="48%" style="padding:' . $pad . '">' . $first
            . '</td><td align="' . $style['end'] . '" style="padding:' . $pad . '">' . $second . '</td></tr></table>';
        $headingGap = $layout === 'atelier' && $p['orientation'] === 'L' ? '1.5mm' : '5mm';
        $headingInset = $layout === 'atelier' && $p['orientation'] === 'L' ? '1.5mm' : '4mm';
        $body = match (true) {
            $stacked => '<div align="center">' . $identity . '</div><div align="center" style="margin-top:' . $headingGap . ';'
                . $line . 'padding-top:' . $headingInset . '">' . $document . '</div>',
            $reverse => $pair($document, $identity),
            $layout === 'horizon' => '<div style="background-color:' . $ink . ';color:' . $style['contrast']
                . ';padding:5mm;font-size:180%"><b>' . $title . '</b></div>' . $pair($identity, $reference),
            default => $pair($identity, $document)
        };
        if ($p['logo_placement'] === 'separate') {
            $body = $logo . $body;
        }
        $rule = match ($p['header_rule']) {
            'solid' => '0.5mm solid', 'dashed' => '0.35mm dashed', 'double' => '1.1mm double', default => ''
        };
        if ($rule !== '') {
            $body .= '<div style="border-top:' . $rule . ' ' . $edgeInk . '"></div>';
        }
        $weight = $style['weight'] . 'mm solid ' . $ink;
        $border = match ($p['stationery']) {
            'frame' => 'border:' . $weight . ';',
            'rail' => 'border-left:' . $weight . ';',
            'band' => 'border-bottom:' . $weight . ';',
            'top' => 'border-top:' . $weight . ';',
            default => ''
        };
        $background = match ($p['header_background']) {
            'solid' => 'background-color:' . $ink . ';',
            'tint' => 'background-color:' . $style['tint'] . ';',
            default => ''
        };
        return '<div style="' . $border . $background . 'color:' . $headingColor . ';padding:'
            . implode('mm ', $style['padding']) . 'mm">' . $body . '</div>';
    }

    private function logo(string $value, float $width): string
    {
        if (!preg_match('~^data:image/(?:png|jpeg);base64,([A-Za-z0-9+/=]+)$~D', $value, $match)) {
            return '';
        }
        $dimensions = @getimagesizefromstring((string)base64_decode($match[1], true));
        if (!$dimensions || !$dimensions[1] || !in_array($dimensions[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            return '';
        }
        $width = min($width, 18 * $dimensions[0] / $dimensions[1]);
        return '<img style="width:' . max(0.1, floor(10 * $width) / 10) . 'mm" src="' . $value . '" />';
    }

    private function details(array $p, array $d): string
    {
        $fields = [];
        $receipt = Paper::receipt($p);
        foreach (['billing' => __('Bill to'), 'delivery' => __('Deliver to'), 'payment' => __('Payment'), 'shipping' => __('Shipping')] as $key => $label) {
            $value = in_array($key, ['billing', 'delivery'], true) && !isset($d['issuer'])
                ? Dispatch::address($p, $d, $key) : ($d[$key] ?? '');
            if ($key === 'shipping' && $d['tracking'] !== '') {
                $value .= "\n" . $d['tracking'];
            }
            if ($value !== '' && $p['show_' . $key]) {
                $fields[] = '<td class="box" width="' . ($receipt ? '100%' : '49%') . '"><span class="tag">' . $this->escape((string)$label)
                    . '</span><br>' . $this->lines($this->receiptWrap($value, $p, 25)) . '</td>';
            }
        }
        if (!$fields) {
            return '';
        }
        if ($receipt) {
            return '<div style="height:5mm"></div><table width="100%"><tr>' . implode('</tr><tr>', $fields) . '</tr></table>';
        }
        $rows = '';
        foreach (array_chunk($fields, 2) as $row) {
            $rows .= '<tr>' . $row[0] . '<td width="2%"></td>' . ($row[1] ?? '<td></td>') . '</tr>';
        }
        return '<div style="height:5mm"></div><table width="100%">' . $rows . '</table>';
    }

    private function items(array $p, array $d, string $theme, array &$rows): string
    {
        if (!$d['items']) {
            return '<div class="box">' . $this->escape((string)__('No eligible items.')) . '</div>';
        }
        $columns = $p['columns'];
        $styles = isset($d['issuer']) ? [] : ($p['column_style'] ?? []);
        $align = static fn(string $key) => in_array($styles[$key]['align'] ?? null, ['left', 'right', 'center'], true)
            ? $styles[$key]['align'] : (in_array($key, [...Schema::MONEY, 'qty'], true) ? 'right' : 'left');
        $html = '<table width="100%" class="lines"><thead><tr>';
        $before = $custom = [];
        foreach ($p['data_fields'] ?? [] as $field) {
            if ($field['slot'] !== 'column' || isset($d['issuer'])) {
                continue;
            }
            $id = $field['source'] . '.' . $field['code'];
            $key = 'field.' . $id;
            $custom[$key] = $field['label'] ?: ($d['items'][0]['field_values'][$id]['label'] ?? $field['code']);
            $anchor = $field['before'] ?? '';
            $before[in_array($anchor, $columns, true) ? $anchor : ''][] = $key;
        }
        $ordered = [];
        foreach ($columns as $key) {
            array_push($ordered, ...($before[$key] ?? []));
            $ordered[] = $key;
        }
        array_push($ordered, ...($before[''] ?? []));
        foreach ($ordered as $key) {
            $label = $custom[$key] ?? ($key === 'attribute'
                ? ucfirst(str_replace('_', ' ', $p['attribute'])) : (string)__(Schema::COLUMNS[$key]));
            if (!isset($d['issuer']) && in_array($p['tax_display'] ?? 'profile', ['exclusive', 'both'], true)) {
                $label = match ($key) {
                    'price' => (string)__('Unit price excl. tax'),
                    'total' => (string)__('Subtotal excl. tax'),
                    default => $label
                };
            }
            $override = $styles[$key]['label'] ?? '';
            $width = ColumnStyle::width($styles[$key]['width'] ?? null);
            $html .= '<th align="' . $align($key) . '"' . ($width === null ? '' : ' width="' . $width . '%"')
                . '>' . $this->escape(is_string($override) && $override !== '' ? $override : $label) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($d['items'] as $i => $item) {
            $options = $p['show_options'] && !empty($item['options']) && $p['type'] !== 'gift'
                ? $this->lines($item['options']) : '';
            $extra = isset($d['issuer']) ? '' : Fields::item($p, $item);
            if (!isset($d['issuer']) && !empty($p['show_gift_message']) && !empty($item['gift_message'])) {
                $extra .= '<br><i>' . $this->lines($item['gift_message']) . '</i>';
            }
            $row = ['position' => (string)($i + 1), 'options' => $options];
            $stripe = $i % 2 && in_array($theme, ['ledger', 'stripe', 'horizon'], true);
            $html .= $stripe ? '<tr style="background-color:#F3F6F7">' : '<tr>';
            foreach ($ordered as $key) {
                if (isset($custom[$key])) {
                    $html .= '<td align="' . $align($key) . '">' . $this->escape((string)($item['field_values'][substr($key, 6)]['value'] ?? '')) . '</td>';
                    continue;
                }
                $value = match ($key) {
                    'check' => '[&nbsp;&nbsp;]', 'position' => (string)($i + 1),
                    'image' => $this->image($item['image'] ?? '', $p['type'] === 'product' ? 42 : 15),
                    'barcode' => Barcode::markup(Barcode::itemCode($p, $item), $p['sku_barcode'] ?? 'QR'),
                    'name' => '<b>' . $this->escape($this->receiptWrap($item['name'], $p, 12)) . '</b>'
                        . ($options !== '' ? '<br><span class="muted">' . $options . '</span>' : '') . $extra,
                    'sku' => $this->escape($this->receiptWrap($item['sku'], $p, 12)) . (in_array('name', $columns, true) ? '' : $extra),
                    default => $this->escape((string)($item[$key] ?? ''))
                };
                $row[$key] = $key === 'name' ? $this->escape($this->receiptWrap($item['name'], $p, 12)) . $extra : $value;
                $html .= '<td align="' . $align($key) . '">' . $value . '</td>';
            }
            $html .= '</tr>';
            if (!empty($p['source_enabled'])) {
                foreach ($p['data_fields'] as $field) {
                    $id = $field['source'] . '.' . $field['code'];
                    if (in_array($field['slot'], ['item', 'column'], true)) {
                        $row['field.' . $id] = $this->escape((string)($item['field_values'][$id]['value'] ?? ''));
                    }
                }
                $rows[] = $row;
            }
        }
        return $html . '</tbody></table>';
    }

    private function image(string $value, int $width): string
    {
        if (!preg_match('~^data:image/(?:png|jpeg);base64,[A-Za-z0-9+/=]+$~D', $value)) {
            return '';
        }
        return '<img style="width:' . $width . 'mm" src="' . $value . '" />';
    }

}
