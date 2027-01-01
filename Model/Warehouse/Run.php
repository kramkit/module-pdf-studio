<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Warehouse;

use Magento\Framework\Exception\LocalizedException;

class Run
{
    public const SCALE = 10000;

    public function __construct(private Orders $orders, private Inventory $inventory)
    {
    }

    public function plan(int $storeId, string $code, string $numbers, array $attributes): array
    {
        $options = $this->inventory->options($storeId);
        $source = array_column($options['sources'], null, 'code')[$code] ?? null;
        if (!$source) {
            throw new LocalizedException(__('Choose a warehouse assigned to this store’s website stock.'));
        }
        $approved = array_column($options['attributes'], 'label', 'code');
        foreach ($attributes as $attribute) {
            if ($attribute !== '' && !isset($approved[$attribute])) {
                throw new LocalizedException(__('Choose only approved product attributes for locations and scanning.'));
            }
        }
        $orders = $this->orders->remaining($storeId, $numbers);
        $skus = array_map('strval', array_keys($orders['demands']));
        $quantities = $this->inventory->quantities($code, $skus);
        $details = $this->inventory->details($storeId, $skus, $attributes);
        return [
            'store_id' => $storeId, 'store' => $options['store'], 'source' => $source,
            'created' => gmdate('Y-m-d H:i:s'), 'skipped' => $orders['skipped'],
            'rows' => self::allocate($orders['demands'], $quantities, $details)
        ];
    }

    public static function allocate(array $demands, array $stock, array $details): array
    {
        $rows = [];
        foreach ($demands as $sku => $orders) {
            $available = $left = max(0, $stock[$sku] ?? 0);
            $required = 0;
            foreach ($orders as &$order) {
                $required += $order['required'];
                $order['allocated'] = min($order['required'], $left);
                $order['packed'] = 0;
                $left -= $order['allocated'];
            }
            unset($order);
            $data = $details[$sku] ?? [];
            $rows[] = [
                'sku' => (string)$sku, 'barcode' => $data['barcode'] ?? '',
                'zone' => $data['zone'] ?? '', 'aisle' => $data['aisle'] ?? '', 'bin' => $data['bin'] ?? '',
                'required' => $required, 'available' => $available, 'allocated' => $available - $left,
                'shortage' => $required - ($available - $left), 'orders' => $orders
            ];
        }
        usort($rows, static function (array $a, array $b): int {
            foreach (['zone', 'aisle', 'bin', 'sku'] as $key) {
                if ($a[$key] !== $b[$key]) {
                    $order = ($a[$key] === '') <=> ($b[$key] === '') ?: strnatcasecmp($a[$key], $b[$key]);
                    if ($order) {
                        return $order;
                    }
                }
            }
            return 0;
        });
        return $rows;
    }

    public static function scan(array &$plan, string $number, string $code, string $quantity): array
    {
        $code = trim($code);
        if ($code === '' || strlen($code) > 1024 || !preg_match('/\A\d{1,10}(?:\.\d{1,4})?\z/', $quantity)) {
            throw new LocalizedException(__('Scan a SKU or barcode and enter a positive quantity with up to four decimal places.'));
        }
        $units = self::units((float)$quantity);
        $matches = [];
        foreach ($plan['rows'] as $rowId => $row) {
            if ($row['sku'] !== $code && $row['barcode'] !== $code) {
                continue;
            }
            foreach ($row['orders'] as $orderId => $order) {
                if ($order['number'] === $number && $order['allocated'] > 0) {
                    $matches[] = [$rowId, $orderId];
                }
            }
        }
        if (count($matches) !== 1) {
            throw new LocalizedException($matches ? __('This barcode matches several items for this order. Check the SKU and barcode settings.')
                : __('This scan does not match an item allocated to the selected order.'));
        }
        [$rowId, $orderId] = $matches[0];
        $order = &$plan['rows'][$rowId]['orders'][$orderId];
        if (!$units || $units > $order['allocated'] - $order['packed']) {
            throw new LocalizedException(__('The scan exceeds the quantity left for this item and order.'));
        }
        $order['packed'] += $units;
        return ['row' => $rowId, 'order' => $orderId, 'packed' => $order['packed']];
    }

    public static function units(float $quantity): int
    {
        return (int)round($quantity * self::SCALE);
    }

    public static function display(int $units): string
    {
        return rtrim(rtrim(number_format($units / self::SCALE, 4, '.', ''), '0'), '.');
    }
}
