<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use KramKit\CheckoutFields\Model\Records;
use KramKit\PdfStudio\Model\Settings;
use KramKit\ShipmentTracking\Model\Status;
use KramKit\ShipmentTracking\Model\TrackingReader;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;

class EcosystemServices
{
    public function __construct(
        private ObjectManagerInterface $objects,
        private State $state,
        private AuthorizationInterface $authorization,
        private UserContextInterface $user,
        private Settings $settings,
        private ResourceConnection $resource,
        private TimezoneInterface $timezone
    ) {
    }

    public function checkoutValues(object $order, string $type): array
    {
        if (!$order instanceof Order || !class_exists(Records::class) || !$this->checkoutAllowed($order)
            || ($type === 'invoice' && $this->settings->preserveInvoicePdf((int)$order->getStoreId()))) {
            return [];
        }
        $records = $this->objects->get(Records::class);
        $values = [];
        foreach ($records->rows($order, 'documents') as $row) {
            if (empty($row['customer']) || !in_array($row['type'] ?? '', ['select', 'radio', 'multiselect', 'checkbox', 'date'], true)
                || !is_string($row['code'] ?? null) || !Connections::valid($row['code'])) {
                continue;
            }
            $display = array_filter((array)($row['display'] ?? []), 'is_string');
            $values[$row['code']] = Fields::plain(implode(', ', $display));
        }
        return $values;
    }

    private function checkoutAllowed(Order $order): bool
    {
        try {
            $area = $this->state->getAreaCode();
        } catch (LocalizedException) {
            return false;
        }
        if ($area === Area::AREA_ADMINHTML) {
            return $this->authorization->isAllowed('KramKit_CheckoutFields::answers');
        }
        $customer = (int)$order->getCustomerId();
        return $customer > 0 && !$order->getCustomerIsGuest()
            && $this->user->getUserType() === UserContextInterface::USER_TYPE_CUSTOMER
            && (int)$this->user->getUserId() === $customer;
    }

    public function deliveryStatus(object $order, int $store): string
    {
        if (!class_exists(TrackingReader::class) || !class_exists(Status::class)) {
            return '';
        }
        $customer = (int)$order->getData('customer_id');
        $packages = $this->objects->get(TrackingReader::class)->forOrder(
            (int)$order->getData('entity_id'), $store, $customer > 0 && !$order->getData('customer_is_guest') ? $customer : null
        );
        $status = $this->objects->get(Status::class);
        $counts = [];
        foreach ($packages as $package) {
            $code = (string)($package['status'] ?? '');
            if ($code === '' || in_array($code, Status::CODES, true)) {
                $counts[$code] = ($counts[$code] ?? 0) + 1;
            }
        }
        $parts = [];
        foreach ($counts as $code => $count) {
            $parts[] = (string)__('%1 × %2', $count, $status->label($code));
        }
        return implode(', ', $parts);
    }

    public function lastOrderRevision(int $id, int $store): string
    {
        $db = $this->resource->getConnection('sales');
        $revisions = $this->resource->getTableName('kramkit_item_edit');
        if (!$db->isTableExists($revisions)) {
            return '';
        }
        $orders = $this->resource->getTableName('sales_order');
        $query = $db->select()->from(['r' => $revisions], ['decided_at'])
            ->joinInner(['o' => $orders], 'o.entity_id = r.order_id', [])
            ->where('r.order_id = ?', $id)->where('o.store_id = ?', $store)->where('r.status = ?', 'applied')
            ->where('r.decided_at IS NOT NULL')->order(['r.decided_at DESC', 'r.edit_id DESC'])->limit(1);
        $recorded = $db->fetchOne($query);
        if (!is_string($recorded) || $recorded === '') {
            return '';
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $recorded, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d H:i:s') !== $recorded) {
            return '';
        }
        return $this->timezone->formatDateTime($date, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, null,
            $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, $store));
    }
}
