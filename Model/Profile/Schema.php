<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Profile;

use Magento\Framework\Exception\LocalizedException;
use KramKit\PdfStudio\Model\Data\Fields;
use KramKit\PdfStudio\Model\Data\ItemSort;
use KramKit\PdfStudio\Model\Layout\Background;
use KramKit\PdfStudio\Model\Layout\Dispatch;
use KramKit\PdfStudio\Model\Layout\Inserts;
use KramKit\PdfStudio\Model\Layout\Typeface;
use KramKit\PdfStudio\Model\Layout\Barcode;
use KramKit\PdfStudio\Model\Layout\Canvas;
use KramKit\PdfStudio\Model\Layout\Brochure;
use KramKit\PdfStudio\Model\Layout\ColumnStyle;
use KramKit\PdfStudio\Model\Layout\Labels;
use KramKit\PdfStudio\Model\Layout\Paper;
use KramKit\PdfStudio\Model\Layout\SourceLayout;
use KramKit\PdfStudio\Model\Layout\Stationery;

class Schema
{
    public const TYPES = [
        'order' => 'Order confirmation', 'invoice' => 'Invoice', 'shipment' => 'Packing slip',
        'creditmemo' => 'Credit memo', 'proforma' => 'Pro forma invoice', 'packing' => 'Pre-shipment slip',
        'pick' => 'Picking list', 'gift' => 'Gift receipt', 'return' => 'Return form',
        'terms' => 'Terms and conditions', 'product' => 'Product sheet', 'catalog' => 'Product catalog'
    ];
    public const THEMES = [
        'folio' => 'Folio', 'ledger' => 'Ledger', 'atelier' => 'Atelier', 'grid' => 'Grid',
        'stripe' => 'Stripe', 'mono' => 'Mono', 'parcel' => 'Parcel', 'horizon' => 'Horizon'
    ];
    public const COLUMNS = [
        'position' => 'No.', 'check' => 'Check', 'image' => 'Image', 'name' => 'Product', 'sku' => 'SKU',
        'qty' => 'Qty', 'price' => 'Unit price', 'price_incl' => 'Unit incl. tax', 'discount' => 'Discount',
        'tax' => 'Tax', 'tax_rate' => 'Tax rate', 'total' => 'Subtotal', 'total_incl' => 'Total incl. tax',
        'attribute' => 'Attribute', 'barcode' => 'SKU code'
    ];
    public const NO_PRICE = ['packing', 'pick', 'shipment', 'return', 'gift', 'terms'];
    public const CATALOG = ['catalog', 'product'];
    public const CHILD = ['invoice', 'creditmemo', 'shipment'];
    public const MONEY = ['price', 'price_incl', 'discount', 'tax', 'tax_rate', 'total', 'total_incl'];
    private const LENGTHS = [
        'name' => 100, 'title' => 100, 'brand' => 120, 'address' => 500, 'intro' => 1000, 'body' => 20000,
        'watermark' => 40, 'footer' => 180, 'footer_2' => 180, 'footer_3' => 180, 'footer_4' => 180,
        'filename' => 110, 'country' => 2, 'payment_method' => 80,
        'attribute' => 60, 'accent' => 7
    ];

    public function defaults(string $type): array
    {
        if (!isset(self::TYPES[$type])) {
            throw new LocalizedException(__('Select an available document type.'));
        }
        $priced = !in_array($type, self::NO_PRICE, true);
        $catalog = in_array($type, self::CATALOG, true);
        $accounting = $priced && !$catalog;
        $warehouse = in_array($type, ['shipment', 'pick', 'packing'], true);
        $label = (string)__(self::TYPES[$type]);
        return [
            'name' => $label, 'type' => $type, 'title' => $label,
            'theme' => match ($type) {
                'invoice', 'creditmemo' => 'ledger', 'gift' => 'atelier', 'pick' => 'parcel',
                'shipment', 'packing' => 'stripe', 'product', 'catalog' => 'horizon', 'return' => 'grid',
                default => 'folio'
            },
            'store_id' => 0, 'group_id' => -1, 'country' => '', 'payment_method' => '', 'priority' => 10,
            'brand' => '', 'address' => '', 'accent' => '#15675B', 'paper' => 'A4', 'orientation' => 'P',
            'width' => 210, 'height' => 297, 'margin' => 15, 'font' => 'dejavusans', 'size' => 10,
            'direction' => 'ltr', 'duplex' => false, 'columns' => match (true) {
                $catalog => ['image', 'name', 'sku', 'price'],
                $accounting => ['name', 'sku', 'qty', 'price', 'tax', 'total_incl'],
                $type === 'pick' => ['check', 'sku', 'name', 'qty', 'barcode'],
                $type === 'return' => ['check', 'name', 'sku', 'qty'],
                $type === 'terms' => [],
                default => ['name', 'sku', 'qty']
            },
            'attribute' => '', 'sort_direction' => 'asc', 'sort' => $type === 'pick' ? 'sku' : 'original',
            'layers' => [], 'sku_barcode' => 'QR', 'item_code_source' => 'sku',
            'document_code_source' => 'number', 'show_gift_message' => false,
            'barcode' => $warehouse ? 'C128B' : 'none', 'watermark' => '', 'intro' => '', 'footer' => '',
            'footer_2' => '', 'footer_3' => '', 'footer_4' => '',
            'filename' => '{{type}}-{{number}}', 'body' => match ($type) {
                'return' => (string)__("Reason for return __________________________________\n\nRequested resolution ______________________________\n\nSignature ____________________   Date ______________"),
                'proforma' => (string)__('For reference only. This document does not confirm payment.'),
                default => ''
            },
            'sections' => array_map(static fn($kind) => ['kind' => $kind, 'condition' => 'always', 'heading' => '', 'text' => ''],
                ['intro', 'details', 'items', 'totals', 'notes', 'body']),
            'density' => 'regular',
            'show_logo' => true, 'show_billing' => $accounting, 'show_delivery' => $accounting || $warehouse,
            'show_payment' => $accounting, 'show_shipping' => $accounting || $warehouse,
            'show_options' => true, 'show_notes' => false, 'show_totals' => $accounting, 'show_pages' => true
        ] + Stationery::DEFAULTS + Dispatch::DEFAULTS + Inserts::DEFAULTS + Background::DEFAULTS + SourceLayout::DEFAULTS + Fields::DEFAULTS + Labels::DEFAULTS + Brochure::DEFAULTS + ColumnStyle::DEFAULTS;
    }

    /** Keep public product links functional when the sales layout contains a price column. */
    public static function publicProduct(array $profile): array
    {
        $profile['columns'] = array_values(array_diff($profile['columns'], self::MONEY));
        if (in_array($profile['sort'] ?? '', self::MONEY, true)) {
            $profile['sort'] = 'original';
        }
        $profile['column_style'] = array_diff_key($profile['column_style'] ?? [], array_flip(self::MONEY));
        try {
            ColumnStyle::validate($profile);
        } catch (LocalizedException) {
            ColumnStyle::automatic($profile);
        }
        try {
            SourceLayout::validate($profile);
        } catch (LocalizedException) {
            // A custom row that requires a hidden price falls back to the standard price-free table.
            $profile['source_enabled'] = false;
        }
        return $profile;
    }

    public function decode(string $json, bool $stored = false): array
    {
        if (strlen($json) > 2000000) {
            throw new LocalizedException(__('This profile is too large.'));
        }
        try {
            $input = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $input = null;
        }
        if (!is_array($input) || !is_string($input['type'] ?? null)) {
            throw new LocalizedException(__('Choose a valid PDF Studio profile.'));
        }
        // A removed brand font must not prevent administrators from opening unrelated profiles.
        $font = $input['font'] ?? '';
        if ($stored && is_string($font) && preg_match('/\Abrand[a-z][a-z0-9]{0,30}\z/', $font)) {
            $input['font'] = 'dejavusans';
            return ['font' => $font] + $this->validate($input);
        }
        return $this->validate($input);
    }

    public function validate(array $input): array
    {
        $base = $this->defaults($input['type'] ?? '');
        if (array_diff_key($input, $base)) {
            throw new LocalizedException(__('This profile contains unsupported settings.'));
        }
        $data = array_replace($base, $input);
        foreach (self::LENGTHS as $field => $limit) {
            $text = $data[$field];
            if (!is_string($text) || mb_strlen($text) > $limit || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text)) {
                throw new LocalizedException(__('Check %1. Use up to %2 characters.', $field, $limit));
            }
            $data[$field] = trim($text);
        }
        $data['country'] = strtoupper($data['country']);
        if ($data['name'] === '' || $data['title'] === '' || $data['filename'] === '') {
            throw new LocalizedException(__('Enter a profile name, a title and a filename.'));
        }
        if (!preg_match('/^#[a-f0-9]{6}$/iD', $data['accent'])
            || !preg_match('/^(?:[A-Z]{2})?$/D', $data['country'])
            || !preg_match('/^[a-zA-Z0-9_-]*$/D', $data['payment_method'])
            || !preg_match('/^(?:[a-z][a-z0-9_]*)?$/D', $data['attribute'])) {
            throw new LocalizedException(__('Check the color, two-letter country, payment code and attribute code.'));
        }
        foreach ([
            'theme' => array_keys(self::THEMES), 'paper' => [...array_keys(Paper::FORMATS), 'custom'],
            'orientation' => ['P', 'L'], 'font' => array_keys(Typeface::choices()),
            'document_code_source' => ['number', 'order_number', 'tracking'],
            'item_code_source' => ['sku', 'attribute'],
            'direction' => ['ltr', 'rtl'], 'sort_direction' => ['asc', 'desc'],
            'sort' => ['original', 'sku', 'name', 'attribute', ...ItemSort::numericFields($data['type'])],
            'barcode' => array_keys(Barcode::TYPES), 'sku_barcode' => array_keys(Barcode::TYPES), 'density' => ['compact', 'regular', 'airy']
        ] + Stationery::CHOICES as $field => $allowed) {
            if (!in_array($data[$field], $allowed, true)) {
                throw new LocalizedException(__('Choose a supported value for %1.', $field));
            }
        }
        foreach ([
            'store_id' => [0, 65535], 'group_id' => [-1, 2147483647], 'priority' => [0, 999],
            'width' => [80, 500], 'height' => [80, 500], 'margin' => [6, 30], 'size' => [8, 13]
        ] + Stationery::RANGES as $key => [$min, $max]) {
            $value = is_bool($data[$key]) ? false : filter_var($data[$key], FILTER_VALIDATE_INT);
            if ($value === false || $value < $min || $value > $max) {
                throw new LocalizedException(__('Enter a whole number from %1 to %2 for %3.', $min, $max, $key));
            }
            $data[$key] = $value;
        }
        if (!is_string($data['stationery_accent']) || ($data['stationery_accent'] !== ''
            && !preg_match('/^#[a-f0-9]{6}$/iD', $data['stationery_accent']))) {
            throw new LocalizedException(__('Choose a six-digit stationery color or inherit the document accent.'));
        }
        if ($data['paper'] === 'custom' && min($data['width'], $data['height']) - 2 * $data['margin'] < 60) {
            throw new LocalizedException(__('Leave at least 60 mm of printable space in both directions.'));
        }
        foreach ($base as $key => $default) {
            if (is_bool($default)) {
                if (!in_array($data[$key], [true, false, 1, 0, '1', '0'], true)) {
                    throw new LocalizedException(__('Check the switch for %1.', $key));
                }
                $data[$key] = (bool)$data[$key];
            }
        }
        $columns = $data['columns'];
        if (!is_array($columns) || !array_is_list($columns) || count($columns) > count(self::COLUMNS)
            || array_filter($columns, static fn($c) => !is_string($c) || !isset(self::COLUMNS[$c]))
            || count(array_unique($columns)) !== count($columns)
            || ($data['type'] !== 'terms' && !array_intersect(['sku', 'name'], $columns))) {
            throw new LocalizedException(__('Choose distinct columns and include Product or SKU.'));
        }
        if ((in_array('attribute', $columns, true) || $data['sort'] === 'attribute') && !$data['attribute']) {
            throw new LocalizedException(__('Enter the product attribute code.'));
        }
        if (in_array($data['type'], self::CATALOG, true)) {
            $data['columns'] = array_values(array_intersect($columns, [
                'position', 'name', 'sku', 'price', 'image', 'barcode', 'attribute'
            ]));
            $data['group_id'] = -1;
            $data['country'] = $data['payment_method'] = '';
            $data['show_billing'] = $data['show_delivery'] = $data['show_totals'] = false;
            $data['show_payment'] = $data['show_shipping'] = $data['show_notes'] = false;
        }
        if (in_array($data['type'], self::NO_PRICE, true)) {
            $data['columns'] = array_values(array_diff($columns, self::MONEY));
            $data['show_totals'] = $data['show_payment'] = $data['show_notes'] = false;
        }
        if (in_array($data['type'], ['gift', 'terms'], true)) {
            $data['show_notes'] = $data['show_billing'] = $data['show_delivery'] = $data['show_shipping'] = false;
        }
        foreach (['title', 'intro', 'body', 'watermark', 'footer', 'footer_2', 'footer_3', 'footer_4', 'filename', 'brand', 'address'] as $field) {
            $tokens = ['number', 'order_number', 'date', 'store', 'type'];
            if ($field !== 'filename') {
                array_push($tokens, 'currency', 'customer_name');
            }
            $plain = preg_replace('/\{\{(?:' . implode('|', $tokens) . ')\}\}/', '', $data[$field]);
            if (str_contains($plain, '{{') || str_contains($plain, '}}')) {
                throw new LocalizedException(__('Check the placeholders in %1.', $field));
            }
        }
        if ($data['item_code_source'] === 'attribute' && !$data['attribute']) {
            throw new LocalizedException(__('Set the product attribute code before using it as a barcode source.'));
        }
        if (!in_array($data['type'], \KramKit\PdfStudio\Model\Data\GiftNotes::TYPES, true)) {
            $data['show_gift_message'] = false;
        }
        if ($data['document_code_source'] === 'tracking' && $data['type'] !== 'shipment') {
            throw new LocalizedException(__('Tracking barcodes are only available on packing slips from a shipment.'));
        }
        $data['sections'] = \KramKit\PdfStudio\Model\Layout\Sections::validate($data['sections'], $data['type']);
        $data = array_replace($data, Fields::validate($data), Labels::validate($data));
        $data = array_replace($data, Brochure::validate($data));
        $data['column_style'] = ColumnStyle::validate($data);
        $data['layers'] = Canvas::validate($data);
        $data = array_replace($data, Dispatch::validate($data), Inserts::validate($data));
        Paper::validateReceipt($data);
        Background::review($data);
        SourceLayout::validate($data);
        return $data;
    }
}
