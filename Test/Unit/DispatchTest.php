<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Layout\{Dispatch, Markup, Renderer, Sample, Tokens};
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\PdfParser\{PdfParser, StreamReader};
use setasign\Fpdi\PdfReader\PdfReader;

final class DispatchTest extends TestCase
{
    public function testDuplicateDeliveryOnlyDisappearsWhenBillingCanReplaceIt(): void
    {
        $profile = ['show_billing' => true, 'show_delivery' => true, 'hide_same_delivery' => true];
        $billing = "Zoë Müller\n27 Rosenstraße";
        $delivery = "ZOË MÜLLER\r\n27   Rosenstraße";
        $data = ['billing_postal' => $billing, 'delivery_postal' => $delivery, 'billing' => $billing, 'delivery' => $delivery];
        self::assertSame($billing, Dispatch::address($profile, $data, 'billing'));
        self::assertSame('', Dispatch::address($profile, $data, 'delivery'));
        self::assertSame($delivery, Dispatch::address(['show_billing' => false] + $profile, $data, 'delivery'));
        self::assertSame('', Dispatch::address($profile, ['is_virtual' => true] + $data, 'delivery'));
        self::assertSame($delivery, Dispatch::address(['hide_same_delivery' => false] + $profile, $data, 'delivery'));
    }

    public function testLabelsUseSelectedPostalDataAndStableReferences(): void
    {
        $profile = ['type' => 'shipment', 'show_delivery' => true, 'hide_same_delivery' => true,
            'dispatch_preset' => 'shipping', 'dispatch_return_address' => "Studio Nord\n2 Market St"];
        $data = ['number' => 'S-100', 'order_number' => 'O-200', 'delivery_postal' => "Zoë Müller\nZürich",
            'delivery' => "Zoë Müller\nZürich\n555-0101", 'tracking' => 'PRIVATE_TRACKING', 'totals' => ['PRIVATE_TOTAL']];
        self::assertSame([
            ['title' => 'Ship to', 'text' => "Zoë Müller\nZürich"],
            ['title' => 'Return address', 'text' => "Studio Nord\n2 Market St"],
        ], Dispatch::labels($profile, $data));
        self::assertSame([], Dispatch::labels(['show_delivery' => false] + $profile, $data));
        self::assertSame([], Dispatch::labels($profile, ['is_virtual' => true] + $data));
        self::assertSame([], Dispatch::labels($profile, ['delivery_postal' => ''] + $data));
        self::assertSame([], Dispatch::labels(['label_mode' => true] + $profile, $data));
        self::assertSame([
            ['title' => 'Document reference', 'text' => "Order #O-200\nDocument #S-100"],
        ], Dispatch::labels(['dispatch_preset' => 'reference'] + $profile, ['is_virtual' => true] + $data));
        self::assertSame([
            ['title' => 'Packing reference', 'text' => "Order #O-200\nDocument #S-100\nZoë Müller\nZürich"],
        ], Dispatch::labels(['dispatch_preset' => 'packing'] + $profile, $data));
    }

    public function testPairedLabelsUseOnlyEnabledFieldsAndOmitMissingNotes(): void
    {
        $schema = new Schema();
        $order = $schema->defaults('order');
        $data = ['order_number' => 'A', 'billing_postal' => 'Main St', 'delivery_postal' => 'Market St',
            'billing' => 'Private phone', 'gift_message' => 'Enjoy your day', 'items' => [['gift_message' => 'Item note']]];
        $pair = $schema->validate(['dispatch_preset' => 'addresses'] + $order);
        self::assertSame(['Market St', 'Main St'], array_column(Dispatch::labels($pair, $data), 'text'));
        self::assertSame([], Dispatch::labels($pair, ['is_virtual' => true] + $data));
        $billing = $schema->validate(['dispatch_preset' => 'billing'] + $order);
        self::assertSame(['Main St'], array_column(Dispatch::labels($billing, ['is_virtual' => true] + $data), 'text'));
        $gift = $schema->validate(['dispatch_preset' => 'shipping_gift', 'show_gift_message' => true] + $order);
        self::assertSame(['Market St', 'Enjoy your day'], array_column(Dispatch::labels($gift, $data), 'text'));
        unset($data['gift_message']);
        self::assertCount(1, Dispatch::labels($gift, $data));
        $this->expectException(LocalizedException::class);
        $schema->validate(['dispatch_preset' => 'shipping_gift'] + $order);
    }

    public function testLayoutValidationUsesActualPaperAndProtectedCanvasArea(): void
    {
        $schema = new Schema();
        $profile = ['dispatch_preset' => 'returns', 'dispatch_return_address' => "Warehouse\r\n\r\n14 Example Road"]
            + $schema->defaults('order');
        self::assertSame("Warehouse\n14 Example Road", Dispatch::validate($profile)['dispatch_return_address']);

        $layer = ['visible' => true, 'pages' => 'all', 'x' => 40, 'y' => 250, 'width' => 50, 'height' => 12];
        $invalid = [
            ['dispatch_preset' => ['shipping']], ['dispatch_pages' => 'continuation'], ['dispatch_return_address' => ''],
            ['dispatch_return_address' => '{{customer_name}}'], ['type' => 'product'],
            ['paper' => 'custom', 'width' => 110, 'height' => 135], ['layers' => [$layer]],
        ];
        foreach ($invalid as $changes) {
            try {
                Dispatch::validate($changes + $profile);
                self::fail('An invalid detachable label setting was accepted.');
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        self::assertSame('returns', Dispatch::validate([
            'layers' => [['pages' => 'continuation'] + $layer],
        ] + $profile)['dispatch_preset']);
    }

    public function testRenderedLongDocumentsPutCutLinesOnRequestedPages(): void
    {
        $schema = new Schema();
        $tokens = new Tokens();
        $renderer = new Renderer($schema, new Markup($tokens), $tokens);
        $data = (new Sample())->data('order');
        $data['items'] = array_fill(0, 85, $data['items'][0]);
        $profile = [
            'dispatch_preset' => 'returns',
            'dispatch_return_address' => "Warehouse\n14 Example Road",
            'footer' => "Footer row one\nFooter row two\nFooter row three\nFooter row four",
            'running_header' => 'reference',
        ] + $schema->defaults('order');
        foreach (['first', 'last', 'all'] as $placement) {
            $pdf = $renderer->render([[['dispatch_pages' => $placement] + $profile, $data]]);
            $reader = new PdfReader(new PdfParser(StreamReader::createByString($pdf)));
            $pages = $reader->getPageCount();
            self::assertGreaterThan(2, $pages);
            for ($page = 1; $page <= $pages; ++$page) {
                $expected = $placement === 'all' || $page === ($placement === 'first' ? 1 : $pages);
                $stream = $reader->getPage($page)->getContentStream();
                self::assertSame($expected, str_contains($stream, '[4.535 3.402] 0 d'), "Page {$page} of {$placement}");
            }
        }
    }
}
