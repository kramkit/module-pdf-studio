<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use KramKit\PdfStudio\Model\Profile\Schema;

final class ItemSort
{
    private const TEXT_FIELDS = ['sku', 'name', 'attribute'];

    public static function numericFields(string $type): array
    {
        if (in_array($type, Schema::CATALOG, true)) {
            return ['price'];
        }
        if ($type === 'terms' || !isset(Schema::TYPES[$type])) {
            return [];
        }
        return in_array($type, Schema::NO_PRICE, true) ? ['qty'] : ['qty', ...Schema::MONEY];
    }

    public static function numericKey(array $profile): ?string
    {
        $key = $profile['sort'] ?? 'original';
        return in_array($key, self::numericFields($profile['type'] ?? ''), true) ? $key : null;
    }

    /** Sort display rows with separate raw values for the active numeric key. */
    public static function rows(array $rows, array $profile, array $numericValues = []): array
    {
        $key = $profile['sort'] ?? 'original';
        $numeric = self::numericKey($profile) !== null;
        if (!$numeric && !in_array($key, self::TEXT_FIELDS, true)) {
            return $rows;
        }
        $values = [];
        foreach ($rows as $index => $row) {
            if ($numeric) {
                $value = $numericValues[$index] ?? null;
                $values[$index] = is_numeric($value) && is_finite((float)$value) ? $value : null;
            } else {
                $value = trim((string)($row[$key] ?? ''));
                $values[$index] = $value === '' ? null : $value;
            }
        }
        $direction = ($profile['sort_direction'] ?? 'asc') === 'desc' ? -1 : 1;
        uksort($rows, static function ($a, $b) use ($values, $numeric, $direction): int {
            $left = $values[$a];
            $right = $values[$b];
            if ($left === null || $right === null) {
                return ($left === null) <=> ($right === null);
            }
            return $direction * ($numeric ? $left <=> $right : strnatcasecmp($left, $right));
        });
        return array_values($rows);
    }
}
