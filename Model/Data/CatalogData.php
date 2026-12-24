<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use KramKit\PdfStudio\Model\Layout\Brochure;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;

class CatalogData
{
    public function __construct(
        private PriceCurrencyInterface $currency,
        private ProductDetails $details,
        private StoreManagerInterface $stores,
        private TimezoneInterface $timezone
    ) {
    }

    public function build(string $type, array $products, array $profile, int $storeId): array
    {
        $profile['type'] = $type;
        $store = $this->stores->getStore($storeId);
        $brochure = Brochure::active($profile);
        $items = [];
        $sortValues = [];
        $sortByPrice = ItemSort::numericKey($profile) === 'price';
        $showPrice = !$brochure || in_array('price', $profile['columns'], true);
        foreach ($products as $product) {
            $price = ($showPrice || $sortByPrice) && !$product->isComposite() ? $product->getPrice() : null;
            if ($sortByPrice) {
                $sortValues[] = $price;
            }
            $item = [
                'name' => (string)$product->getName(),
                'sku' => (string)$product->getSku(),
                'price' => !$showPrice || $price === null || $price === '' ? ''
                    : $this->currency->format((float)$price, false, 2, $store, $store->getBaseCurrencyCode())
            ] + $this->details->get($product, $profile);
            if ($brochure) {
                $description = $profile['brochure_description'] ?? Brochure::DEFAULTS['brochure_description'];
                $item['brochure_text'] = match ($description) {
                    'short' => self::plainDescription((string)$product->getShortDescription(), 1200),
                    'full' => self::plainDescription((string)$product->getDescription(), 4000),
                    default => ''
                };
                $item['options'] = '';
            } else {
                $text = trim(strip_tags((string)$product->getShortDescription()));
                $text = preg_replace('/\{\{.*?\}\}/s', '', $text);
                $item['options'] = mb_substr(html_entity_decode($text, ENT_QUOTES, 'UTF-8'), 0, $type === 'catalog' ? 200 : 1200);
            }
            $items[] = $item;
        }
        $items = ItemSort::rows($items, $profile, $sortValues);
        return [
            'type' => $type, 'number' => $type === 'product' ? $items[0]['sku'] : $store->getCode(),
            'date' => $this->timezone->formatDate(null, \IntlDateFormatter::MEDIUM),
            'order_number' => '', 'customer_name' => '', 'currency' => $store->getBaseCurrencyCode(),
            'items' => $items, 'totals' => [], 'notes' => ''
        ];
    }

    private static function plainDescription(string $source, int $limit): string
    {
        $text = html_entity_decode(mb_strcut($source, 0, 262144, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('~<!--.*?(?:-->|\z)~s', '', $text);
        $text = preg_replace('~<(script|style|template|iframe)\b[^>]*>.*?(?:</\1\s*>|\z)~is', '', $text);
        $text = preg_replace('~</?(?:address|article|blockquote|br|div|h[1-6]|hr|li|p|section|tr)\b[^>]*>~i', "\n", $text);
        $text = strip_tags($text);
        $text = preg_replace('~\{\{.*?(?:\}\}|\z)~s', '', $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        $text = preg_replace('/[^\S\r\n]+/u', ' ', $text);
        $text = preg_replace('/ *(?:\r\n|\r|\n)(?: *(?:\r\n|\r|\n))* */', "\n", $text ?? '');
        $text = trim($text);
        return mb_strlen($text, 'UTF-8') > $limit
            ? rtrim(mb_substr($text, 0, $limit - 1, 'UTF-8')) . '…' : $text;
    }
}
