<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Data\Connections;
use KramKit\PdfStudio\Model\Data\Ecosystem;
use KramKit\PdfStudio\Model\Data\EcosystemServices;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use PHPUnit\Framework\TestCase;

final class EcosystemTest extends TestCase
{
    public function testSelectedAccountingFieldsReadOnlyTheirScopedApprovedValues(): void
    {
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn(true);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(static fn ($path, $scope, $id) => $scope === 'store' && $id === 17);
        $services = $this->createMock(EcosystemServices::class);
        $services->expects(self::never())->method('lastOrderRevision');
        $services->expects(self::never())->method('deliveryStatus');
        $services->expects(self::once())->method('checkoutValues')->willReturn([
            'delivery_window' => 'Mañana', 'pickup_day' => 'Jeudi', 'unapproved' => 'PRIVATE'
        ]);
        $currency = $this->createMock(PriceCurrencyInterface::class);
        $currency->expects(self::once())->method('format')->with(12.50, false, 2, 17, 'EUR')->willReturn('€12.50');
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::never())->method('dispatch');
        $ecosystem = new Ecosystem($modules, $config, $currency, $services, [
            'checkout_delivery_window' => 'Delivery window', 'checkout_pickup_day' => 'Pickup day', 'checkout_email' => 'Private email'
        ]);
        $connection = new Connections($events, ecosystem: $ecosystem);
        $order = new DataObject([
            'entity_id' => 42, 'store_id' => 17, 'kramkit_rfq_id' => '154', 'kramkit_rfq_version' => '3',
            'kramkit_gift_amount' => '99', 'order_currency_code' => 'EUR', 'kramkit_gift_attempt' => 'PRIVATE',
            'kramkit_vat_decision' => '{"applied":true,"route":"union","note":"Recorded VAT wording","number":"PRIVATE"}'
        ]);
        $invoice = new DataObject(['kramkit_gift_amount' => '12.50']);
        $codes = ['quote_request_number', 'quote_accepted_revision', 'gift_tender_amount', 'vat_treatment_note',
            'checkout_delivery_window', 'checkout_pickup_day', 'checkout_email', 'checkout_unapproved', 'kramkit_gift_attempt',
            'latest_order_revision_date', 'delivery_status_summary'];
        $profile = ['type' => 'invoice', 'data_fields' => array_map(static fn (string $code): array => [
            'source' => 'custom_order', 'code' => $code, 'slot' => 'details'
        ], $codes)];
        $values = $connection->values($profile, $order, $invoice, 'custom_order');
        self::assertSame([
            'custom_order.quote_request_number' => '154',
            'custom_order.quote_accepted_revision' => '3',
            'custom_order.gift_tender_amount' => '€12.50',
            'custom_order.checkout_delivery_window' => 'Mañana',
            'custom_order.checkout_pickup_day' => 'Jeudi'
        ], array_map(static fn (array $field): string => $field['value'], $values));
        $order->setData('store_id', 18);
        self::assertSame([], $connection->values($profile, $order, $invoice, 'custom_order'));
        $profile['type'] = 'product';
        $order->setData('store_id', 17);
        self::assertSame([], $connection->values($profile, $order, $invoice, 'custom_order'));
    }

    public function testUninstalledModulesAndUnappliedVatDecisionsEmitNothing(): void
    {
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturnCallback(static fn ($module) => $module === 'KramKit_EuVat');
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(true);
        $currency = $this->createStub(PriceCurrencyInterface::class);
        $services = $this->createStub(EcosystemServices::class);
        $ecosystem = new Ecosystem($modules, $config, $currency, $services, ['checkout_day' => 'Day']);
        self::assertSame(['vat_treatment_note' => 'VAT treatment'], $ecosystem->options());
        $order = new DataObject(['entity_id' => 1, 'store_id' => 2, 'kramkit_rfq_id' => '7']);
        $order->setData('kramkit_vat_decision', '{"applied":false,"route":"review","note":"PRIVATE"}');
        self::assertSame([], $ecosystem->values(['type' => 'order'], $order, $order, ['quote_request_number', 'vat_treatment_note']));
        $order->setData('kramkit_vat_decision', '{"applied":true,"route":"digital","note":"Café &amp; <strong>VAT</strong>"}');
        self::assertSame(['vat_treatment_note' => 'Café & VAT'],
            $ecosystem->values(['type' => 'order'], $order, $order, ['vat_treatment_note']));
    }
}
