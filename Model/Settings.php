<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Settings
{
    private const PREFIX = 'kramkit_pdf/delivery/';

    public function __construct(private ScopeConfigInterface $config)
    {
    }

    public function startsWithProfiles(): bool
    {
        return $this->config->isSetFlag('kramkit_pdf/studio/profiles_first');
    }

    public function enabled(int $storeId): bool
    {
        return $this->config->isSetFlag(self::PREFIX . 'enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function productSheets(int $storeId): bool
    {
        return $storeId > 0 && $this->enabled($storeId)
            && $this->config->isSetFlag(self::PREFIX . 'product', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function channel(string $channel, string $type, int $storeId): bool
    {
        if (!$this->enabled($storeId) || !in_array($channel, ['native', 'account', 'email', 'terms'], true)) {
            return false;
        }
        $list = $this->config->getValue(self::PREFIX . $channel, ScopeInterface::SCOPE_STORE, $storeId);
        return in_array($type, explode(',', (string)$list), true);
    }

    public function invoice(string $channel, string $format, int $storeId, string $type = 'invoice'): bool
    {
        if ($storeId < 1 || !$this->enabled($storeId) || !in_array($channel, ['admin', 'account', 'email'], true)
            || !in_array($format, ['facturx', 'facturx_xml', 'xrechnung'], true)) {
            return false;
        }
        $get = fn($key) => (string)$this->config->getValue('kramkit_pdf/invoice/' . $key, ScopeInterface::SCOPE_STORE, $storeId);
        if ($type === 'creditmemo') {
            if ($get('credits') !== '1' || ($channel !== 'admin' && $get('credits_' . $channel) !== '1')) {
                return false;
            }
        } elseif ($type !== 'invoice') {
            return false;
        }
        return in_array($format, explode(',', $get('admin')), true)
            && ($channel === 'admin' || in_array($format, explode(',', $get($channel)), true));
    }

    public function invoiceOptions(int $storeId): array
    {
        $options = [];
        foreach (['name', 'street', 'city', 'postcode', 'country', 'vat_id', 'contact', 'phone', 'email_address',
            'iban', 'methods', 'due_days', 'reference_field', 'date_field', 'evidence', 'zero_category', 'exemption_reason'] as $key) {
            $options[$key] = trim((string)$this->config->getValue(
                'kramkit_pdf/invoice/' . $key, ScopeInterface::SCOPE_STORE, $storeId
            ));
        }
        return $options;
    }

    public function preserveInvoicePdf(int $storeId): bool
    {
        return $storeId > 0 && $this->enabled($storeId)
            && $this->config->isSetFlag('kramkit_pdf/archive/enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }
}
