<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Queue;

use Magento\Framework\Exception\LocalizedException;

/** Preserve job input in the existing selection column without copying profile assets. */
final class Payload
{
    public const MAX_REVISIONS = 1000;
    private const MAX_BYTES = 60000;

    public static function encode(array $records, array $profiles): string
    {
        $records = array_map(static fn(array $record): array => [
            'id' => (int)$record['id'], 'store' => (int)$record['store']
        ], array_values($records));
        $payload = json_encode(['version' => 1, 'records' => $records, 'profiles' => $profiles], JSON_THROW_ON_ERROR);
        if (strlen($payload) > self::MAX_BYTES) {
            throw new LocalizedException(__('The job has too many layout rules. Review the published profiles before retrying.'));
        }
        return $payload;
    }

    public static function decode(string $selection, string $type): array
    {
        try {
            $payload = strlen($selection) <= self::MAX_BYTES ? json_decode($selection, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $payload = null;
        }
        if (is_array($payload) && !array_filter(array_keys($payload), static fn($key): bool => !is_int($key))) {
            return ['records' => array_values($payload), 'profiles' => null];
        }
        if (!is_array($payload) || ($payload['version'] ?? null) !== 1 || !is_array($payload['records'] ?? null)
            || !array_is_list($payload['records']) || !is_array($payload['profiles'] ?? null)) {
            throw new LocalizedException(__('The saved print selection is invalid. Queue the documents again.'));
        }
        $profiles = $payload['profiles'];
        if (array_diff(array_keys($profiles), Policy::layoutTypes($type))) {
            throw new LocalizedException(__('The saved layout references are invalid. Queue the documents again.'));
        }
        $seen = [];
        foreach ($profiles as $references) {
            if (!is_array($references)) {
                throw new LocalizedException(__('The saved layout references are invalid. Queue the documents again.'));
            }
            foreach ($references as $id => $revision) {
                if (!is_int($id) || $id < 1 || $id > 4294967295 || !is_int($revision) || $revision < 1
                    || $revision > 4294967295 || isset($seen[$id]) || count($seen) >= self::MAX_REVISIONS) {
                    throw new LocalizedException(__('The saved layout references are invalid. Queue the documents again.'));
                }
                $seen[$id] = true;
            }
        }
        return ['records' => $payload['records'], 'profiles' => $profiles];
    }
}
