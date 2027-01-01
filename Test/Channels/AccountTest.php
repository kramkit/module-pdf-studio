<?php
declare(strict_types=1);

use KramKit\PdfStudio\Controller\Account\Download;
use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Settings;
use Magento\Customer\Model\Session;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Forward;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

if (!class_exists(Documents::class)) {
    require_once __DIR__ . '/../../Model/Documents.php';
}
require_once __DIR__ . '/../../Model/Settings.php';
require_once __DIR__ . '/../../Controller/Account/Download.php';

final class AccountTest extends TestCase
{
    public function testGuestsAndMalformedIdsAreDeniedBeforeLookingUpAnOrder(): void
    {
        // A page-only account plugin can return void before a GET controller even executes.
        self::assertFalse(is_a(Download::class, \Magento\Customer\Controller\AccountInterface::class, true));
        foreach ([[false, '42'], [true, ['42']], [true, '42invalid'], [true, '0']] as [$signedIn, $id]) {
            $request = $this->createStub(RequestInterface::class);
            $request->method('getParam')->willReturnMap([['type', null, 'order'], ['id', null, $id]]);
            $session = $this->createStub(Session::class);
            $session->method('isLoggedIn')->willReturn($signedIn);
            $session->method('getCustomerId')->willReturn($signedIn ? 10 : 0);
            [$results, $forward] = $this->forwardResult();
            $orders = $this->createMock(OrderRepositoryInterface::class);
            $orders->expects(self::never())->method('get');
            $controller = new Download($request, $results, $session, $orders,
                $this->createStub(InvoiceRepositoryInterface::class), $this->createStub(ShipmentRepositoryInterface::class),
                $this->createStub(CreditmemoRepositoryInterface::class), $this->createStub(Documents::class),
                $this->createStub(Settings::class), new NullLogger(), $this->createStub(OrderConfig::class),
                $this->createStub(\KramKit\PdfStudio\Model\Invoice\Service::class));
            self::assertSame($forward, $controller->execute());
        }
    }

    public function testAnotherCustomersOrderCannotBeDownloaded(): void
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['type', null, 'order'], ['id', null, 42]]);
        $session = $this->createStub(Session::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getCustomerId')->willReturn(10);
        $order = $this->createStub(OrderInterface::class);
        $order->method('getCustomerId')->willReturn(20);
        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('get')->willReturn($order);
        $forward = $this->createMock(Forward::class);
        $forward->expects(self::once())->method('forward')->with('noroute')->willReturnSelf();
        $results = $this->createStub(ResultFactory::class);
        $results->method('create')->willReturn($forward);
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::never())->method('render');
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::never())->method('channel');
        $controller = new Download(
            $request,
            $results,
            $session,
            $orders,
            $this->createStub(InvoiceRepositoryInterface::class),
            $this->createStub(ShipmentRepositoryInterface::class),
            $this->createStub(CreditmemoRepositoryInterface::class),
            $documents,
            $settings,
            new NullLogger(),
            $this->createStub(OrderConfig::class),
            $this->createStub(\KramKit\PdfStudio\Model\Invoice\Service::class)
        );
        self::assertSame($forward, $controller->execute());
    }
    public function testElectronicFormatCannotBeRequestedForAnOrder(): void
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([
            ['type', null, 'order'], ['id', null, 42], ['format', '', 'facturx']
        ]);
        [$results, $forward] = $this->forwardResult();
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->expects(self::never())->method('get');
        $session = $this->createStub(Session::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getCustomerId')->willReturn(10);
        $controller = new Download($request, $results, $session, $orders,
            $this->createStub(InvoiceRepositoryInterface::class), $this->createStub(ShipmentRepositoryInterface::class),
            $this->createStub(CreditmemoRepositoryInterface::class), $this->createStub(Documents::class),
            $this->createStub(Settings::class), new NullLogger(), $this->createStub(OrderConfig::class),
            $this->createStub(\KramKit\PdfStudio\Model\Invoice\Service::class));
        self::assertSame($forward, $controller->execute());
    }

    public function testOwnerReceivesPrivatePdfWithSafeFilename(): void
    {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getCustomerId')->willReturn(10);
        $order->method('getStatus')->willReturn('processing');
        $order->method('getStoreId')->willReturn(3);
        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('get')->willReturn($order);
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::once())->method('filename')->with('order', $order)->willReturn('order"42.pdf');
        $documents->expects(self::once())->method('render')->with('order', [$order])->willReturn('%PDF-data');
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::once())->method('channel')->with('account', 'order', 3)->willReturn(true);
        $raw = new Raw();
        $results = $this->createMock(ResultFactory::class);
        $results->expects(self::once())->method('create')->with(ResultFactory::TYPE_RAW)->willReturn($raw);
        $controller = $this->controller('order', 42, $orders, $this->createStub(InvoiceRepositoryInterface::class), $documents, $settings, $results);
        self::assertSame($raw, $controller->execute());
        $headers = [];
        $response = $this->createMock(HttpInterface::class);
        $response->expects(self::exactly(3))->method('setHeader')->willReturnCallback(
            function ($name, $value, $replace) use (&$headers, &$response) {
                $headers[$name] = [$value, $replace];
                return $response;
            }
        );
        $response->expects(self::once())->method('setBody')->with('%PDF-data')->willReturnSelf();
        $raw->renderResult($response);
        self::assertSame(['application/pdf', true], $headers['Content-Type']);
        self::assertSame(['attachment; filename="order_42.pdf"', true], $headers['Content-Disposition']);
        self::assertSame(['private, no-store, max-age=0', true], $headers['Cache-Control']);
    }

    public function testChildInvoiceBelongingToAnotherCustomerIsDenied(): void
    {
        $invoice = $this->createStub(InvoiceInterface::class);
        $invoice->method('getOrderId')->willReturn(99);
        $invoices = $this->createMock(InvoiceRepositoryInterface::class);
        $invoices->expects(self::once())->method('get')->with(7)->willReturn($invoice);
        $order = $this->createStub(OrderInterface::class);
        $order->method('getCustomerId')->willReturn(20);
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->expects(self::once())->method('get')->with(99)->willReturn($order);
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::never())->method('render');
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::never())->method('channel');
        [$results, $forward] = $this->forwardResult();
        $controller = $this->controller('invoice', 7, $orders, $invoices, $documents, $settings, $results);
        self::assertSame($forward, $controller->execute());
    }

    public function testOwnerCanDownloadAnInvoiceForTheirOrder(): void
    {
        $invoice = $this->createStub(InvoiceInterface::class);
        $invoice->method('getOrderId')->willReturn(99);
        $invoices = $this->createMock(InvoiceRepositoryInterface::class);
        $invoices->expects(self::once())->method('get')->with(7)->willReturn($invoice);
        $order = $this->createStub(OrderInterface::class);
        $order->method('getCustomerId')->willReturn(10);
        $order->method('getStatus')->willReturn('processing');
        $order->method('getStoreId')->willReturn(3);
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->expects(self::once())->method('get')->with(99)->willReturn($order);
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::once())->method('filename')->with('invoice', $invoice)->willReturn('invoice.pdf');
        $documents->expects(self::once())->method('render')->with('invoice', [$invoice])->willReturn('%PDF-data');
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::once())->method('channel')->with('account', 'invoice', 3)->willReturn(true);
        $raw = new Raw();
        $results = $this->createMock(ResultFactory::class);
        $results->expects(self::once())->method('create')->with(ResultFactory::TYPE_RAW)->willReturn($raw);
        $controller = $this->controller('invoice', 7, $orders, $invoices, $documents, $settings, $results);
        self::assertSame($raw, $controller->execute());
    }

    public function testDisabledAccountChannelIsDeniedForOwner(): void
    {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getCustomerId')->willReturn(10);
        $order->method('getStatus')->willReturn('processing');
        $order->method('getStoreId')->willReturn(3);
        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('get')->willReturn($order);
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::never())->method('render');
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::once())->method('channel')->with('account', 'order', 3)->willReturn(false);
        [$results, $forward] = $this->forwardResult();
        $controller = $this->controller('order', 42, $orders, $this->createStub(InvoiceRepositoryInterface::class), $documents, $settings, $results);
        self::assertSame($forward, $controller->execute());
    }

    public function testOwnerCannotDownloadAnOrderHiddenFromTheAccount(): void
    {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getCustomerId')->willReturn(10);
        $order->method('getStatus')->willReturn('hidden');
        $order->method('getStoreId')->willReturn(3);
        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('get')->willReturn($order);
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::never())->method('render');
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::never())->method('channel');
        [$results, $forward] = $this->forwardResult();
        $controller = $this->controller(
            'order', 42, $orders, $this->createStub(InvoiceRepositoryInterface::class),
            $documents, $settings, $results, false
        );
        self::assertSame($forward, $controller->execute());
    }

    public function testOwnerCanDownloadCreditMemoXml(): void
    {
        [$controller, $memo, $settings, $export, $raw] = $this->creditMemoController(10, true);
        $settings->expects(self::once())->method('invoice')->with('account', 'xrechnung', 3, 'creditmemo')->willReturn(true);
        $export->expects(self::once())->method('filename')->with('xrechnung', $memo)->willReturn('credit"memo.xml');
        $export->expects(self::once())->method('mime')->with('xrechnung')->willReturn('application/xml');
        $export->expects(self::once())->method('export')->with('xrechnung', $memo)->willReturn('<credit/>');
        self::assertSame($raw, $controller->execute());
        $headers = [];
        $response = $this->createMock(HttpInterface::class);
        $response->expects(self::exactly(3))->method('setHeader')->willReturnCallback(
            function ($name, $value, $replace) use (&$headers, &$response) {
                $headers[$name] = [$value, $replace];
                return $response;
            }
        );
        $response->expects(self::once())->method('setBody')->with('<credit/>')->willReturnSelf();
        $raw->renderResult($response);
        self::assertSame(['application/xml', true], $headers['Content-Type']);
        self::assertSame(['attachment; filename="credit_memo.xml"', true], $headers['Content-Disposition']);
        self::assertSame(['private, no-store, max-age=0', true], $headers['Cache-Control']);
    }

    public function testCreditMemoXmlRejectsAnotherCustomer(): void
    {
        [$controller, , $settings, $export, $forward] = $this->creditMemoController(20, false);
        $settings->expects(self::never())->method('invoice');
        $export->expects(self::never())->method('export');
        self::assertSame($forward, $controller->execute());
    }

    public function testCreditMemoXmlRejectsDisabledDelivery(): void
    {
        [$controller, , $settings, $export, $forward] = $this->creditMemoController(10, false);
        $settings->expects(self::once())->method('invoice')->with('account', 'xrechnung', 3, 'creditmemo')->willReturn(false);
        $export->expects(self::never())->method('export');
        self::assertSame($forward, $controller->execute());
    }

    private function creditMemoController(int $customerId, bool $success): array
    {
        $memo = $this->createStub(\Magento\Sales\Api\Data\CreditmemoInterface::class);
        $memo->method('getOrderId')->willReturn(99);
        $memos = $this->createMock(CreditmemoRepositoryInterface::class);
        $memos->expects(self::once())->method('get')->with(7)->willReturn($memo);
        $order = $this->createStub(OrderInterface::class);
        $order->method('getCustomerId')->willReturn($customerId);
        $order->method('getStatus')->willReturn('processing');
        $order->method('getStoreId')->willReturn(3);
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->expects(self::once())->method('get')->with(99)->willReturn($order);
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([
            ['type', null, 'creditmemo'], ['id', null, 7], ['format', '', 'xrechnung']
        ]);
        $session = $this->createStub(Session::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getCustomerId')->willReturn(10);
        $config = $this->createStub(OrderConfig::class);
        $config->method('getVisibleOnFrontStatuses')->willReturn(['processing']);
        $settings = $this->createMock(Settings::class);
        $export = $this->createMock(\KramKit\PdfStudio\Model\Invoice\Service::class);
        if ($success) {
            $result = new Raw();
            $results = $this->createStub(ResultFactory::class);
            $results->method('create')->willReturn($result);
        } else {
            [$results, $result] = $this->forwardResult();
        }
        $controller = new Download($request, $results, $session, $orders,
            $this->createStub(InvoiceRepositoryInterface::class), $this->createStub(ShipmentRepositoryInterface::class),
            $memos, $this->createStub(Documents::class), $settings, new NullLogger(), $config, $export);
        return [$controller, $memo, $settings, $export, $result];
    }

    private function controller(
        string $type,
        int $id,
        OrderRepositoryInterface $orders,
        InvoiceRepositoryInterface $invoices,
        Documents $documents,
        Settings $settings,
        ResultFactory $results,
        bool $visible = true
    ): Download {
        $config = $this->createStub(OrderConfig::class);
        $config->method('getVisibleOnFrontStatuses')->willReturn($visible ? ['processing'] : []);
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['type', null, $type], ['id', null, $id]]);
        $session = $this->createStub(Session::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getCustomerId')->willReturn(10);
        return new Download(
            $request,
            $results,
            $session,
            $orders,
            $invoices,
            $this->createStub(ShipmentRepositoryInterface::class),
            $this->createStub(CreditmemoRepositoryInterface::class),
            $documents,
            $settings,
            new NullLogger(),
            $config,
            $this->createStub(\KramKit\PdfStudio\Model\Invoice\Service::class)
        );
    }

    private function forwardResult(): array
    {
        $forward = $this->createMock(Forward::class);
        $forward->expects(self::once())->method('forward')->with('noroute')->willReturnSelf();
        $results = $this->createMock(ResultFactory::class);
        $results->expects(self::once())->method('create')->with(ResultFactory::TYPE_FORWARD)->willReturn($forward);
        return [$results, $forward];
    }

}
