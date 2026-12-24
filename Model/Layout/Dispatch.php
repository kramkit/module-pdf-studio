<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use Magento\Framework\Exception\LocalizedException;
use Mpdf\Mpdf;
use Mpdf\PageFormat;

/** Detachable labels attached to the original document pages. */
final class Dispatch
{
    public const TYPES = ['order', 'invoice', 'shipment', 'creditmemo', 'proforma', 'packing', 'pick', 'gift', 'return'];
    public const DEFAULTS = [
        'dispatch_preset' => 'off',
        'dispatch_pages' => 'first',
        'dispatch_return_address' => '',
        'hide_same_delivery' => false,
    ];

    private const PRESETS = ['off', 'shipping', 'billing', 'addresses', 'shipping_gift', 'returns', 'packing', 'reference'];
    private const PAGES = ['first', 'last', 'all'];
    private const GAP = 4;
    private const BOX_PADDING = 4;
    private const ADDRESS_BAND = 44;
    private const REFERENCE_BAND = 24;

    public static function validate(array $profile): array
    {
        $settings = array_intersect_key($profile, self::DEFAULTS) + self::DEFAULTS;
        if (!in_array($settings['dispatch_preset'], self::PRESETS, true)
            || !in_array($settings['dispatch_pages'], self::PAGES, true)) {
            throw new LocalizedException(__('Choose a supported detachable label layout and page selection.'));
        }
        if (!in_array($settings['hide_same_delivery'], [true, false, 1, 0, '1', '0'], true)) {
            throw new LocalizedException(__('Check the duplicate delivery address setting.'));
        }
        $settings['hide_same_delivery'] = (bool)$settings['hide_same_delivery'];
        $address = $settings['dispatch_return_address'];
        if (!is_string($address) || !mb_check_encoding($address, 'UTF-8') || mb_strlen($address) > 400
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\{\{|\}\}/', $address)) {
            throw new LocalizedException(__('Enter a return address of up to 400 characters without placeholders.'));
        }
        $address = self::cleanAddress($address);
        if (substr_count($address, "\n") >= 7) {
            throw new LocalizedException(__('Use up to seven lines for the return address.'));
        }
        $settings['dispatch_return_address'] = $address;
        if ($settings['dispatch_preset'] === 'off') {
            return $settings;
        }
        if (!in_array($profile['type'] ?? '', self::TYPES, true)) {
            throw new LocalizedException(__('Detachable labels are unavailable for this document type.'));
        }
        if ($settings['dispatch_preset'] === 'returns' && $address === '') {
            throw new LocalizedException(__('Enter the postal address that should appear on the return label.'));
        }
        if (in_array($settings['dispatch_preset'], ['billing', 'addresses'], true) && empty($profile['show_billing'])) {
            throw new LocalizedException(__('Enable the billing address before printing a billing label.'));
        }
        if (in_array($settings['dispatch_preset'], ['addresses', 'shipping_gift'], true) && empty($profile['show_delivery'])) {
            throw new LocalizedException(__('Enable the delivery address before printing paired shipping labels.'));
        }
        if ($settings['dispatch_preset'] === 'shipping_gift' && empty($profile['show_gift_message'])) {
            throw new LocalizedException(__('Enable order and item gift messages before printing a gift label.'));
        }
        if (Labels::active($profile)) {
            return $settings;
        }

        [$width, $height] = self::paper($profile);
        $margin = $profile['margin'];
        $band = self::reserve($settings, [true]);
        $pair = in_array($settings['dispatch_preset'], ['returns', 'addresses', 'shipping_gift'], true)
            || ($settings['dispatch_preset'] === 'shipping' && $address !== '');
        if ($width - 2 * $margin < ($pair ? 100 : 60) || $height - 2 * $margin - 6 - $band < 60) {
            throw new LocalizedException(__('Choose paper and margins with room for both the document and its detachable labels.'));
        }
        self::checkLayers($settings, $profile['layers'] ?? [], $width, $height, $margin, $band);
        return $settings;
    }

    /** Billing visibility and delivery deduplication apply to the flowing address blocks. */
    public static function address(array $profile, array $data, string $kind): string
    {
        if (!in_array($kind, ['billing', 'delivery'], true) || empty($profile['show_' . $kind])
            || ($kind === 'delivery' && !empty($data['is_virtual']))) {
            return '';
        }
        $billingText = (string)($data['billing'] ?? '');
        if ($kind === 'delivery' && !empty($profile['hide_same_delivery']) && !empty($profile['show_billing'])
            && trim($billingText) !== '') {
            $billing = self::addressKey((string)($data['billing_postal'] ?? $billingText));
            $delivery = self::addressKey((string)($data['delivery_postal'] ?? $data['delivery'] ?? ''));
            if ($billing !== '' && $billing === $delivery) {
                return '';
            }
        }
        return (string)($data[$kind] ?? '');
    }

    /** Postal fields and order gift notes each require the matching visibility setting. */
    public static function labels(array $profile, array $data): array
    {
        if (!in_array($profile['type'] ?? '', self::TYPES, true) || Labels::active($profile)) {
            return [];
        }
        $profile += self::DEFAULTS;
        $preset = $profile['dispatch_preset'];
        $order = trim((string)($data['order_number'] ?? ''));
        if ($preset === 'off' || $order === '' || (!in_array($preset, ['reference', 'billing'], true) && !empty($data['is_virtual']))) {
            return [];
        }
        $recipient = !empty($profile['show_delivery']) ? self::cleanAddress((string)($data['delivery_postal'] ?? '')) : '';
        $billing = !empty($profile['show_billing']) ? self::cleanAddress((string)($data['billing_postal'] ?? '')) : '';
        $gift = !empty($profile['show_gift_message']) ? trim((string)($data['gift_message'] ?? '')) : '';
        $returnAddress = $profile['dispatch_return_address'];
        $number = trim((string)($data['number'] ?? ''));
        $reference = (string)__('Order #%1', $order);
        if ($number !== '' && $number !== $order) {
            $reference .= "\n" . (string)__('Document #%1', $number);
        }
        return match ($preset) {
            'shipping' => $recipient === '' ? [] : array_filter([
                ['title' => (string)__('Ship to'), 'text' => $recipient],
                $returnAddress === '' ? null : ['title' => (string)__('Return address'), 'text' => $returnAddress],
            ]),
            'billing' => $billing === '' ? [] : [['title' => (string)__('Bill to'), 'text' => $billing]],
            'addresses' => $recipient === '' ? [] : array_filter([
                ['title' => (string)__('Ship to'), 'text' => $recipient],
                $billing === '' ? null : ['title' => (string)__('Bill to'), 'text' => $billing],
            ]),
            'shipping_gift' => $recipient === '' ? [] : array_filter([
                ['title' => (string)__('Ship to'), 'text' => $recipient],
                $gift === '' ? null : ['title' => (string)__('Gift message'), 'text' => $gift],
            ]),
            'returns' => $returnAddress === '' ? [] : [
                ['title' => (string)__('Return to'), 'text' => $returnAddress],
                ['title' => (string)__('Return reference'), 'text' => $reference],
            ],
            'packing' => [[
                'title' => (string)__('Packing reference'),
                'text' => $reference . ($recipient === '' ? '' : "\n" . $recipient),
            ]],
            'reference' => [['title' => (string)__('Document reference'), 'text' => $reference]],
            default => [],
        };
    }

    public static function reserve(array $profile, array $labels): int
    {
        if ($labels === []) {
            return 0;
        }
        return $profile['dispatch_preset'] === 'reference' ? self::REFERENCE_BAND : self::ADDRESS_BAND;
    }

    public static function paint(Mpdf $pdf, array $profile, array $labels): void
    {
        if ($labels === []) {
            return;
        }
        $band = self::reserve($profile, $labels);
        $margin = $profile['margin'];
        $availableWidth = $pdf->w - 2 * $margin;
        $width = ($availableWidth - (count($labels) - 1) * self::GAP) / count($labels);
        $top = self::bandTop($pdf->h, $margin, $band) + 2;
        $height = $band - 4;
        $last = $pdf->page;
        $pages = match ($profile['dispatch_pages']) {
            'first' => [1],
            'last' => [$last],
            default => range(1, $last),
        };
        $pageOutput = $pdf->pageoutput;
        $font = [$pdf->FontFamily, $pdf->FontStyle, $pdf->FontSizePt];
        try {
            foreach ($pages as $page) {
                $pdf->page = $page;
                $pdf->pageoutput[$page] = [];
                foreach ($labels as $index => $label) {
                    $column = $profile['direction'] === 'rtl' ? count($labels) - $index - 1 : $index;
                    $left = $margin + $column * ($width + self::GAP);
                    self::draw($pdf, $profile, $label, $left, $top, $width, $height);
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

    private static function draw(
        Mpdf $pdf,
        array $profile,
        array $label,
        float $left,
        float $top,
        float $width,
        int $height
    ): void {
        $escaped = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $align = $profile['direction'] === 'rtl' ? 'right' : 'left';
        $markup = '<div dir="' . $profile['direction'] . '" style="font-family:' . $profile['font']
            . ';font-size:9pt;line-height:1.2;color:#182027;text-align:' . $align . '">'
            . '<b>' . $escaped($label['title']) . '</b><br />'
            . nl2br($escaped($label['text']), false) . '</div>';
        $pdf->StartTransform();
        try {
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetDrawColor(79, 91, 98);
            $pdf->SetLineWidth(0.25);
            $pdf->SetDash(1.6, 1.2);
            $pdf->Rect($left, $top, $width, $height, 'DF');
            $pdf->SetDash();
            $pdf->_out($pdf->_setClippingPath($left, $top, $width, $height));
            try {
                $pad = self::BOX_PADDING;
                $pdf->WriteFixedPosHTML($markup, $left + $pad, $top + $pad, $width - 2 * $pad, $height - 2 * $pad, 'auto');
            } finally {
                $pdf->StopTransform();
            }
        } finally {
            $pdf->StopTransform();
        }
    }

    private static function cleanAddress(string $address): string
    {
        $lines = preg_split('/\R/u', $address) ?: [];
        return implode("\n", array_filter(array_map('trim', $lines), static fn(string $line): bool => $line !== ''));
    }

    private static function addressKey(string $address): string
    {
        return mb_convert_case(trim(preg_replace('/\s+/u', ' ', $address) ?? ''), MB_CASE_FOLD, 'UTF-8');
    }

    private static function paper(array $profile): array
    {
        $size = $profile['paper'] === 'custom'
            ? [min($profile['width'], $profile['height']), max($profile['width'], $profile['height'])]
            : array_map(static fn(float $points): float => $points / Mpdf::SCALE, PageFormat::getSizeFromName($profile['paper']));
        return $profile['orientation'] === 'L' ? array_reverse($size) : $size;
    }

    private static function bandTop(float $height, int $margin, int $band): float
    {
        return $height - max(4, $margin - 5) - $band;
    }

    private static function checkLayers(array $settings, array $layers, float $width, float $height, int $margin, int $band): void
    {
        $top = self::bandTop($height, $margin, $band);
        foreach ($layers as $index => $layer) {
            $x = min($layer['x'], max(0, $width - $layer['width']));
            $y = min($layer['y'], max(0, $height - $layer['height']));
            if ($layer['visible'] && !($settings['dispatch_pages'] === 'first' && $layer['pages'] === 'continuation')
                && $x < $width - $margin && $x + $layer['width'] > $margin
                && $y < $top + $band && $y + $layer['height'] > $top) {
                throw new LocalizedException(__('Move canvas layer %1 away from the detachable label area.', $index + 1));
            }
        }
    }
}
