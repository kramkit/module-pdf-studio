<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Printing;

use KramKit\PdfStudio\Model\Settings;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

class Rules
{
    private const PREFIX = 'kramkit_pdf/printing/';
    public const EVENTS = [
        'order_created' => ['order', 'order', 'proforma', 'packing', 'pick', 'gift'],
        'invoice_created' => ['invoice', 'invoice'],
        'shipment_created' => ['shipment', 'shipment'],
        'creditmemo_created' => ['creditmemo', 'creditmemo']
    ];

    public function __construct(private ScopeConfigInterface $config, private Settings $settings)
    {
    }

    public function matching(int $store, string $event, int $group): array
    {
        if ($store < 1 || !$this->settings->enabled($store)
            || !$this->config->isSetFlag(self::PREFIX . 'enabled', ScopeInterface::SCOPE_STORE, $store)) {
            return [];
        }
        $rules = self::parse((string)$this->config->getValue(self::PREFIX . 'rules', ScopeInterface::SCOPE_STORE, $store));
        return array_values(array_filter($rules, static fn(array $rule): bool =>
            $rule['event'] === $event && ($rule['group'] === '*' || $rule['group'] === $group)
        ));
    }

    public function permits(array $job, int $group): bool
    {
        foreach ($this->matching((int)$job['store_id'], $job['event'], $group) as $rule) {
            if ($rule['document'] === $job['document'] && $rule['transport'] === $job['transport']
                && $rule['printer'] === $job['printer']) {
                return true;
            }
        }
        return false;
    }

    public static function parse(string $input): array
    {
        if (trim($input) === '') {
            return [];
        }
        try {
            $rules = strlen($input) <= 8192 ? json_decode($input, false, 8, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $rules = null;
        }
        if (!is_array($rules) || count($rules) > 12) {
            throw new LocalizedException(__('Enter a JSON array of up to 12 automatic print rules.'));
        }
        foreach ($rules as $index => $rule) {
            $rule = $rule instanceof \stdClass ? get_object_vars($rule) : [];
            if (count($rule) !== 5 || !is_string($rule['event'] ?? null)
                || !is_string($rule['document'] ?? null) || !is_string($rule['transport'] ?? null)
                || !is_string($rule['printer'] ?? null)
                || !isset(self::EVENTS[$rule['event']])
                || !in_array($rule['document'], array_slice(self::EVENTS[$rule['event']], 1), true)
                || (($rule['group'] ?? null) !== '*' && (!is_int($rule['group'] ?? null) || $rule['group'] < 0))
                || !self::validPrinter($rule['transport'], $rule['printer'])) {
                throw new LocalizedException(__('Check the event, group, document, transport and printer for print rule %1.', $index + 1));
            }
            $rules[$index] = $rule;
        }
        return $rules;
    }

    public static function validPrinter(string $transport, string $printer): bool
    {
        return match ($transport) {
            'cups', 'agent' => preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,62}\z/', $printer) === 1,
            'printnode' => preg_match('/\A[1-9][0-9]{0,9}\z/', $printer) === 1 && (int)$printer <= 2147483647,
            default => false
        };
    }
}
