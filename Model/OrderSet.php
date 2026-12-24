<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;

/** Order selections always start from the parent, including permission checks. */
final class OrderSet
{
    public const NAMES = [
        'packet' => 'Order and related documents',
        'order_invoices' => 'Invoices for orders',
        'order_shipments' => 'Packing slips for orders',
        'order_refunds' => 'Credit memos for orders'
    ];
    private const CHILDREN = [
        'order_invoices' => ['invoice', 'getInvoiceCollection', 'Magento_Sales::sales_invoice'],
        'order_shipments' => ['shipment', 'getShipmentsCollection', 'Magento_Sales::shipment'],
        'order_refunds' => ['creditmemo', 'getCreditmemosCollection', 'Magento_Sales::sales_creditmemo']
    ];

    public static function resources(string $kind): array
    {
        $children = $kind === 'packet' ? self::CHILDREN : [self::CHILDREN[$kind]];
        return ['Magento_Sales::actions_view', ...array_column($children, 2)];
    }

    public static function allowed(string $kind, AuthorizationInterface $access): bool
    {
        foreach (self::resources($kind) as $resource) {
            if (!$access->isAllowed($resource)) {
                return false;
            }
        }
        return true;
    }

    public static function collect(string $kind, array $orders): array
    {
        $records = [];
        foreach ($orders as $order) {
            if ((int)$order->getId() < 1 || (int)$order->getStoreId() < 1) {
                throw new LocalizedException(__('Select saved orders with a valid store view.'));
            }
            if ($kind === 'packet') {
                $records[] = ['order', $order];
            }
            foreach (self::CHILDREN as $key => [$type, $method]) {
                if ($kind !== 'packet' && $key !== $kind) {
                    continue;
                }
                $related = $order->$method();
                if (!$related) {
                    continue;
                }
                if (count($records) + $related->getSize() > 50) {
                    throw new LocalizedException(__('Select fewer orders. Each PDF can contain up to 50 sales documents.'));
                }
                $children = [];
                foreach ($related as $record) {
                    if ((int)$record->getOrderId() !== (int)$order->getId()
                        || (int)$record->getStoreId() !== (int)$order->getStoreId() || (int)$record->getId() < 1) {
                        throw new LocalizedException(__('A related document has an inconsistent order or store. Review the selection.'));
                    }
                    $children[(int)$record->getId()] = [$type, $record];
                }
                ksort($children, SORT_NUMERIC);
                array_push($records, ...array_values($children));
            }
        }
        if (!$records || count($records) > 50) {
            throw new LocalizedException(__('Choose orders with between 1 and 50 matching documents in total.'));
        }
        return $records;
    }
}
