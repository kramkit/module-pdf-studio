<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use ArrayIterator;
use KramKit\PdfStudio\Model\Data\Connections;
use KramKit\PdfStudio\Model\OrderSet;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkflowTest extends TestCase
{
    public static function permissions(): array
    {
        $parent = 'Magento_Sales::actions_view';
        $invoice = 'Magento_Sales::sales_invoice';
        $shipment = 'Magento_Sales::shipment';
        $refund = 'Magento_Sales::sales_creditmemo';
        return [
            'packet with all permissions' => ['packet', [$parent, $invoice, $shipment, $refund], true],
            'packet without parent' => ['packet', [$invoice, $shipment, $refund], false],
            'packet without invoices' => ['packet', [$parent, $shipment, $refund], false],
            'packet without shipments' => ['packet', [$parent, $invoice, $refund], false],
            'packet without refunds' => ['packet', [$parent, $invoice, $shipment], false],
            'invoices with parent and invoices' => ['order_invoices', [$parent, $invoice], true],
            'invoices with parent only' => ['order_invoices', [$parent], false],
            'shipments with parent and shipments' => ['order_shipments', [$parent, $shipment], true],
            'shipments with a different child permission' => ['order_shipments', [$parent, $invoice], false],
            'refunds with parent and refunds' => ['order_refunds', [$parent, $refund], true],
            'refunds without parent' => ['order_refunds', [$refund], false]
        ];
    }

    #[DataProvider('permissions')]
    public function testOrderSetRequiresTheParentAndEveryRequestedChildPermission(
        string $kind,
        array $permissions,
        bool $expected
    ): void {
        $access = $this->createStub(AuthorizationInterface::class);
        $access->method('isAllowed')->willReturnCallback(static fn(string $resource) => in_array($resource, $permissions, true));
        self::assertSame($expected, OrderSet::allowed($kind, $access));
    }

    public function testPacketKeepsParentOrderAndSortsEachChildCollectionByEntityId(): void
    {
        $firstInvoice = $this->child(2);
        $lastInvoice = $this->child(12);
        $shipment = $this->child(4);
        $refund = $this->child(5);
        $firstOrder = $this->order([$lastInvoice, $firstInvoice], [$shipment], [$refund]);
        $secondOrder = new DataObject(['id' => 28, 'store_id' => 4]);
        self::assertSame([
            ['order', $firstOrder], ['invoice', $firstInvoice], ['invoice', $lastInvoice],
            ['shipment', $shipment], ['creditmemo', $refund], ['order', $secondOrder]
        ], OrderSet::collect('packet', [$firstOrder, $secondOrder]));
        self::assertSame([['shipment', $shipment]], OrderSet::collect('order_shipments', [$firstOrder]));
        self::assertSame([['creditmemo', $refund]], OrderSet::collect('order_refunds', [$firstOrder]));
    }

    public function testExactlyFiftyRequestedDocumentsAreAllowedAndPacketIncludesTheParentInItsLimit(): void
    {
        $children = array_map(fn(int $id) => $this->child($id), range(1, 50));
        $order = $this->order(array_reverse($children));
        $records = OrderSet::collect('order_invoices', [$order]);
        self::assertSame($children, array_column($records, 1));
        self::assertSame(['invoice'], array_values(array_unique(array_column($records, 0))));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('up to 50 sales documents');
        OrderSet::collect('packet', [$order]);
    }

    public function testAnEmptySelectionOfMatchingChildrenIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('between 1 and 50 matching documents');
        OrderSet::collect('order_invoices', [$this->order([], [$this->child(4)])]);
    }

    public static function invalidChildren(): array
    {
        return [
            'unsaved invoice' => [0, 27, 3],
            'invoice from a different order' => [18, 28, 3],
            'invoice from a different store' => [18, 27, 4]
        ];
    }

    #[DataProvider('invalidChildren')]
    public function testOrderSetRejectsInconsistentRelatedDocuments(int $id, int $orderId, int $storeId): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('inconsistent order or store');
        OrderSet::collect('order_invoices', [$this->order([$this->child($id, $orderId, $storeId)])]);
    }

    public static function invalidParents(): array
    {
        return ['unsaved order' => [0, 3], 'invalid store' => [27, 0]];
    }

    #[DataProvider('invalidParents')]
    public function testPacketRejectsInvalidParentOrders(int $id, int $storeId): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('saved orders with a valid store view');
        OrderSet::collect('packet', [new DataObject(['id' => $id, 'store_id' => $storeId])]);
    }

    public function testSensitiveAndMalformedAliasesAreExcludedEvenWhenConfigured(): void
    {
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::never())->method('dispatch');
        $sensitive = [
            'email', 'api_key', 'telephone', 'customer_email', 'billing_payment', 'account_password', 'api_secret', 'access_token',
            'cc_number', 'card_owner', 'account_iban', 'bank_reference', 'session_id', 'remote_ip', 'private_note'
        ];
        $orderFields = array_fill_keys([...$sensitive, 'data/path', 'Uppercase'], 'Restricted') + [
            'blank_label' => ' ', 'array_label' => ['Wrong type'], 'long_label' => str_repeat('é', 101),
            'dispatch_reference' => 'Dispatch reference'
        ];
        $connections = new Connections($events, $orderFields, ['finish_grade' => 'Finish grade']);
        self::assertSame(['dispatch_reference' => 'Dispatch reference'], $connections->options('custom_order'));
        self::assertSame(['finish_grade' => 'Finish grade'], $connections->options('custom_item'));
        self::assertSame([], $connections->options('order'));
        $fields = array_map(static fn(string $code) => ['source' => 'custom_order', 'code' => $code], $sensitive);
        $order = new DataObject(array_fill_keys($sensitive, 'Restricted data'));
        self::assertSame([], $connections->values(['type' => 'invoice', 'data_fields' => $fields], $order, $order, 'custom_order'));
    }

    public function testObserversCanPopulateOnlyApprovedSelectedScalarFields(): void
    {
        $item = new DataObject(['finish_grade' => 'Raw', 'box_count' => 0, 'unapproved' => 'Excluded']);
        $document = new DataObject(['number' => 'INV-42']);
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::once())->method('dispatch')->willReturnCallback(
            static function (string $name, array $data) use ($item, $document): void {
                self::assertSame('kramkit_pdf_sales_fields', $name);
                self::assertSame('custom_item', $data['source']);
                self::assertSame($item, $data['record']);
                self::assertSame($document, $data['document']);
                self::assertSame([
                    'finish_grade' => 'Raw', 'box_count' => 0, 'shelf_code' => null, 'inspection' => null
                ], $data['values']->getData());
                $data['values']->addData([
                    'finish_grade' => " <b>Café</b>\n &amp; Wachs ", 'shelf_code' => ['A', 'B'],
                    'inspection' => new DataObject(['status' => 'Private']),
                    'unapproved' => 'Injected', 'unselected' => 'Injected'
                ]);
            }
        );
        $connections = new Connections($events, [], [
            'finish_grade' => 'Finish grade', 'box_count' => 'Box count', 'shelf_code' => 'Shelf code',
            'inspection' => 'Inspection', 'unselected' => 'Unselected'
        ]);
        $fields = array_map(static fn(string $code) => ['source' => 'custom_item', 'code' => $code], [
            'finish_grade', 'box_count', 'shelf_code', 'inspection', 'unapproved'
        ]);
        self::assertSame([
            'custom_item.finish_grade' => ['label' => 'Finish grade', 'value' => 'Café  & Wachs'],
            'custom_item.box_count' => ['label' => 'Box count', 'value' => '0'],
            'custom_item.shelf_code' => ['label' => 'Shelf code', 'value' => ''],
            'custom_item.inspection' => ['label' => 'Inspection', 'value' => '']
        ], $connections->values(['type' => 'invoice', 'data_fields' => $fields], $item, $document, 'custom_item'));
        self::assertSame([], $connections->values(['type' => 'gift', 'data_fields' => $fields], $item, $document, 'custom_item'));
    }

    private function order(array $invoices = [], array $shipments = [], array $refunds = []): DataObject
    {
        $collections = array_map(static fn(array $records) => new class($records) extends ArrayIterator {
            public function getSize(): int
            {
                return $this->count();
            }
        }, ['invoice_collection' => $invoices, 'shipments_collection' => $shipments, 'creditmemos_collection' => $refunds]);
        return new DataObject(['id' => 27, 'store_id' => 3] + $collections);
    }

    private function child(int $id, int $orderId = 27, int $storeId = 3): DataObject
    {
        return new DataObject(['id' => $id, 'order_id' => $orderId, 'store_id' => $storeId]);
    }
}
