<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Data\Fields;
use KramKit\PdfStudio\Model\Layout\{Markup, Renderer, Sample, Tokens, Typeface};
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class StudioOutputTest extends TestCase
{
    private function invoice(): array
    {
        return [
            'type' => 'invoice', 'columns' => ['name', 'qty', 'total'],
            'data_fields' => [
                ['source' => 'item', 'code' => 'weight', 'label' => 'Weight & unit', 'slot' => 'column', 'before' => 'qty'],
                ['source' => 'order', 'code' => 'status', 'slot' => 'details']
            ]
        ];
    }

    public function testFieldPositionsAndEscapedValuesStayConsistentWithSourceLayout(): void
    {
        $schema = new Schema();
        $p = $schema->validate($this->invoice());
        $sample = Fields::sample((new Sample())->data('invoice'), $p);
        $sample['items'][0]['field_values']['item.weight']['value'] = '<b>0.1</b>';
        $sample['field_values']['order.status']['value'] = 'Sorted <now>';
        $markup = new Markup(new Tokens());
        $html = $markup->body($p, $sample);
        self::assertMatchesRegularExpression('~Product</th>.*?Weight &amp; unit</th>.*?Qty</th>~s', $html);
        self::assertStringContainsString('&lt;b&gt;0.1&lt;/b&gt;', $html);
        $p['source_enabled'] = true;
        $p['source_html'] = '<p>{{field.order.status}}</p><table><tr repeat="items">'
            . '<td>{{item.name}}</td><td>{{item.field.item.weight}}</td></tr></table>{{totals}}';
        $custom = $markup->body($schema->validate($p), $sample);
        self::assertSame(1, substr_count($custom, 'Sorted &lt;now&gt;'));
        self::assertSame(1, substr_count($custom, '&lt;b&gt;0.1&lt;/b&gt;'));
        self::assertStringNotContainsString('<b>0.1</b>', $custom);
        $p['data_fields'] = [$p['data_fields'][1]];
        $this->expectException(LocalizedException::class);
        $schema->validate($p);
    }

    public function testUnselectedDetailsCannotBeReadThroughCustomHtml(): void
    {
        $this->expectException(LocalizedException::class);
        (new Schema())->validate($this->invoice() + [
            'source_enabled' => true, 'source_html' => '<p>{{field.order.coupon}}</p>{{content}}'
        ]);
    }

    public function testRemovingOrChangingAnAnchorNeverDropsAField(): void
    {
        $input = $this->invoice();
        $input['columns'] = ['name', 'total'];
        $profile = (new Schema())->validate($input);
        self::assertArrayNotHasKey('before', $profile['data_fields'][0]);
        $html = (new Markup(new Tokens()))->body($profile, Fields::sample((new Sample())->data('invoice'), $profile));
        self::assertStringContainsString('Weight &amp; unit</th></tr>', $html);
        $input['data_fields'][0]['before'] = 'password';
        $this->expectException(LocalizedException::class);
        (new Schema())->validate($input);
    }

    public function testTrackingUsesTheIdentifierAloneAndOmitsMissingCodes(): void
    {
        $p = (new Schema())->validate(['type' => 'shipment', 'document_code_source' => 'tracking']);
        $data = (new Sample())->data('shipment');
        $markup = new Markup(new Tokens());
        self::assertStringContainsString('<barcode code="9327914" type="C128B"', $markup->body($p, $data));
        unset($data['tracking_number']);
        self::assertStringNotContainsString('<barcode', $markup->body($p, $data));
        $this->expectException(LocalizedException::class);
        (new Schema())->validate(['type' => 'invoice', 'document_code_source' => 'tracking']);
    }

    public function testMissingFontLeavesSavedRevisionEditableButCannotBePrintedOrSaved(): void
    {
        $schema = new Schema();
        $font = 'brandmissingtestface';
        $stored = json_encode(['type' => 'order', 'font' => $font], JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey($font, Typeface::choices());
        self::assertSame($font, $schema->decode($stored, true)['font']);
        $this->expectException(LocalizedException::class);
        $schema->decode($stored);
    }

    public function testCustomHeightAndWidthRespectTheSelectedOrientation(): void
    {
        $schema = new Schema();
        $tokens = new Tokens();
        $renderer = new Renderer($schema, new Markup($tokens), $tokens);
        foreach (['P', 'L'] as $orientation) {
            $p = $schema->validate([
                'type' => 'shipment', 'paper' => 'custom', 'width' => 210, 'height' => 148,
                'orientation' => $orientation, 'dispatch_preset' => 'reference'
            ]);
            $bytes = $renderer->render([[$p, (new Sample())->data('shipment')]]);
            $page = \Zend_Pdf::parse($bytes)->pages[0];
            self::assertEqualsWithDelta($orientation === 'P' ? 148 : 210, $page->getWidth() * 25.4 / 72, 0.3);
            self::assertEqualsWithDelta($orientation === 'P' ? 210 : 148, $page->getHeight() * 25.4 / 72, 0.3);
        }
    }
}
