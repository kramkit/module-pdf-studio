<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface;

/** Deployment-defined aliases are the only extension fields exposed to a profile. */
class Connections
{
    public function __construct(
        private ManagerInterface $events,
        private array $orderFields = [],
        private array $itemFields = [],
        private ?Ecosystem $ecosystem = null
    ) {
    }

    public function options(string $source): array
    {
        $map = match ($source) {
            'custom_order' => $this->ecosystemOptions() + $this->orderFields,
            'custom_item' => $this->itemFields,
            default => []
        };
        return array_filter($map, static fn($label, $key) => is_string($key) && self::valid($key)
            && is_string($label) && trim($label) !== '' && mb_strlen($label) <= 100, ARRAY_FILTER_USE_BOTH);
    }

    public static function valid(string $code): bool
    {
        return preg_match('/\A[a-z][a-z0-9_]{0,59}\z/', $code)
            && !preg_match('/password|payment|secret|token|cc_|card|iban|bank|email|telephone|phone|api_?key|session|remote_ip|private|access_key|cvv/', $code);
    }

    public function values(array $profile, object $record, object $document, string $source): array
    {
        if (!Fields::accounting($profile['type'])) {
            return [];
        }
        $map = $this->options($source);
        $ecosystem = $source === 'custom_order' ? $this->ecosystemOptions() : [];
        $selected = [];
        $connected = [];
        foreach ($profile['data_fields'] ?? [] as $field) {
            if ($field['source'] === $source && isset($map[$field['code']])) {
                $code = $field['code'];
                if (isset($ecosystem[$code])) {
                    $connected[] = $code;
                } else {
                    $selected[$code] = $record->getData($code);
                }
            }
        }
        if ($selected) {
            $transport = new DataObject($selected);
            $this->events->dispatch('kramkit_pdf_sales_fields', [
                'source' => $source, 'record' => $record, 'document' => $document, 'values' => $transport
            ]);
            $selected = array_intersect_key($transport->getData(), $selected) + array_fill_keys(array_keys($selected), null);
        }
        if ($connected) {
            $selected += $this->ecosystem->values($profile, $record, $document, $connected);
        }
        $values = [];
        foreach ($selected as $code => $value) {
            $values[$source . '.' . $code] = [
                'label' => (string)__($map[$code]), 'value' => Fields::plain($value)
            ];
        }
        return $values;
    }

    private function ecosystemOptions(): array
    {
        return $this->ecosystem?->options() ?? [];
    }
}
