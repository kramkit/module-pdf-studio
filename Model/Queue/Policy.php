<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Queue;

use KramKit\PdfStudio\Model\Invoice\Service;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Settings;
use Magento\Framework\Exception\LocalizedException;

class Policy
{
    public const MAX_RECORDS = 250;
    public const MAX_BYTES = 67108864;
    public const GROUPS = [
        'order' => ['order', 'proforma', 'packing', 'pick', 'pickrun', 'gift', 'return', 'packet'],
        'invoice' => ['invoice'],
        'creditmemo' => ['creditmemo'],
        'shipment' => ['shipment'],
        'product' => ['product', 'catalog']
    ];

    public function __construct(private Settings $settings)
    {
    }

    public static function types(): array
    {
        return Schema::TYPES + \KramKit\PdfStudio\Model\OrderSet::NAMES + ['pickrun' => 'Consolidated picking list'];
    }

    public static function formats(string $type): array
    {
        $base = ['pdf' => 'Separate PDF files', 'bundle' => 'Combined PDF files'];
        return match ($type) {
            'invoice', 'creditmemo' => $base + Service::FORMATS,
            'packet' => ['bundle' => 'One complete PDF per order'],
            'catalog', 'pickrun' => ['bundle' => 'Combined PDF files'],
            default => $base
        };
    }

    public static function origin(string $type): string
    {
        foreach (self::GROUPS as $origin => $types) {
            if (in_array($type, $types, true)) {
                return $origin;
            }
        }
        throw new LocalizedException(__('Choose a supported print job type.'));
    }

    public static function layoutTypes(string $type): array
    {
        return match ($type) {
            'packet' => ['order', ...Schema::CHILD],
            'pickrun' => ['pick'],
            default => [$type]
        };
    }

    public static function ids(array $input): array
    {
        if (!$input || count($input) > self::MAX_RECORDS) {
            throw new LocalizedException(__('Choose 1 to %1 records for a print job.', self::MAX_RECORDS));
        }
        $ids = [];
        foreach ($input as $id) {
            if ((!is_string($id) && !is_int($id)) || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$id)
                || (int)$id > 4294967295 || isset($ids[(int)$id])) {
                throw new LocalizedException(__('Choose distinct, positive record IDs.'));
            }
            $ids[(int)$id] = (int)$id;
        }
        return array_values($ids);
    }

    public function validate(string $type, string $format, array $records): void
    {
        self::origin($type);
        if (!isset(self::formats($type)[$format])) {
            throw new LocalizedException(__('This file format is unavailable for the selected document type.'));
        }
        self::ids(array_column($records, 'id'));
        if (count($records) !== count(array_column($records, 'id'))) {
            throw new LocalizedException(__('The selection has changed. Select the records again.'));
        }
        if (self::origin($type) === 'product' && count(array_unique(array_column($records, 'store'))) !== 1) {
            throw new LocalizedException(__('Select one store view for the entire product run.'));
        }
        $seen = [];
        foreach ($records as $record) {
            $storeId = (int)($record['store'] ?? 0);
            if ($storeId < 1 || (!isset($seen[$storeId]) && (!$this->settings->enabled($storeId)
                || (isset(Service::FORMATS[$format]) && !$this->settings->invoice('admin', $format, $storeId, $type))))) {
                throw new LocalizedException(__('Enable the requested document and format for every selected store view.'));
            }
            $seen[$storeId] = true;
        }
    }

    public static function reason(string $code): string
    {
        return (string)match ($code) {
            'access' => __('Check the operator permissions and enabled store formats.'),
            'changed' => __('A record is missing or has moved to another store. Make a new selection.'),
            'size' => __('This run exceeds 64 MiB. Split it into smaller selections.'),
            'stale' => __('The worker stopped reporting progress. Check cron and retry.'),
            'render' => __('Preview the next record individually. Check its data, profile and electronic invoice fields.'),
            'file' => __('The archive could not be stored. Check free space and storage configuration.'),
            default => ''
        };
    }
}
