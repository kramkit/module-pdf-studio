<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use Magento\Framework\Exception\LocalizedException;
use KramKit\PdfStudio\Model\Profile\Schema;

class Sections
{
    public static function validate(mixed $sections, string $type): array
    {
        $builtins = ['intro', 'details', 'items', 'totals', 'notes', 'body'];
        $kinds = [...$builtins, 'text', 'callout', 'divider', 'signature'];
        $conditions = ['always', 'has_delivery', 'no_delivery', 'has_tracking', 'has_notes',
            'has_discount', 'has_tax', 'multi_item', 'single_item'];
        if (!is_array($sections) || !array_is_list($sections) || count($sections) > 24) {
            throw new LocalizedException(__('Check the document sections.'));
        }
        $seen = [];
        foreach ($sections as &$section) {
            if (!is_array($section) || array_diff(array_keys($section), ['kind', 'condition', 'heading', 'text'])
                || !in_array($section['kind'] ?? null, $kinds, true)
                || !in_array($section['condition'] ?? null, $conditions, true)) {
                throw new LocalizedException(__('Check the document section settings.'));
            }
            $kind = $section['kind'];
            if (in_array($kind, $builtins, true)) {
                if (isset($seen[$kind]) || (in_array($kind, ['items', 'totals'], true) && $section['condition'] !== 'always')) {
                    throw new LocalizedException(__('Check the required document sections.'));
                }
                $seen[$kind] = true;
            }
            foreach (['heading' => 120, 'text' => 2000] as $key => $limit) {
                $value = $section[$key] ?? '';
                if (!is_string($value) || mb_strlen($value) > $limit || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
                    throw new LocalizedException(__('Check the text in the document sections.'));
                }
                $plain = preg_replace('/\{\{(?:number|order_number|date|store|type|currency|customer_name)\}\}/', '', $value);
                if (str_contains($plain, '{{') || str_contains($plain, '}}')) {
                    throw new LocalizedException(__('Check the placeholders in the document sections.'));
                }
                $section[$key] = trim($value);
            }
        }
        unset($section);
        $required = $type === 'terms' ? ['intro', 'details', 'notes', 'body'] : $builtins;
        if (array_diff($required, array_keys($seen))) {
            throw new LocalizedException(__('Include every required document section.'));
        }
        return $sections;
    }

    public static function visible(string $condition, array $p, array $d): bool
    {
        $delivery = !empty($p['show_delivery']) && !empty($d['delivery']);
        $priced = !in_array($p['type'], Schema::NO_PRICE, true) && !in_array($p['type'], Schema::CATALOG, true);
        return match ($condition) {
            'always' => true,
            'has_delivery' => $delivery,
            'no_delivery' => !$delivery,
            'has_tracking' => !empty($p['show_shipping']) && !empty($d['tracking']),
            'has_notes' => !empty($p['show_notes']) && $priced && !empty($d['notes']),
            'has_discount' => $priced && !empty($d['has_discount']),
            'has_tax' => $priced && !empty($d['has_tax']),
            'multi_item' => count($d['items'] ?? []) > 1,
            'single_item' => count($d['items'] ?? []) === 1,
            default => false
        };
    }
}
