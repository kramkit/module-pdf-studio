<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Invoice\Example;
use KramKit\PdfStudio\Model\Invoice\Presentation;
use KramKit\PdfStudio\Model\Layout\Background;
use KramKit\PdfStudio\Model\Layout\Markup;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class SourceLayoutTest extends TestCase
{
    private function profile(array $input = []): array
    {
        return (new Schema())->validate($input + ['type' => 'invoice', 'source_enabled' => true]);
    }

    private function rejected(array $input): void
    {
        try {
            $this->profile($input);
            self::fail('Unexpectedly accepted a malformed layout.');
        } catch (LocalizedException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }

    public function testItemValuesStayTextAndEachLinePrintsOnce(): void
    {
        $profile = $this->profile([
            'source_html' => '<h2>A &amp; B · {{customer_name}}</h2><table class="goods">'
                . '<tr repeat="items"><td>{{item.position}}</td><td>{{item.name}}<br/>{{item.options}}</td>'
                . '<td>{{item.sku}}</td><td>{{item.price_incl}}</td></tr></table>{{totals}}',
            'source_css' => 'h2, .goods td { color: #233344; padding: 2mm; }',
            'tax_display' => 'both'
        ]);
        $sample = (new Sample())->data('invoice');
        $sample['customer_name'] = '<script>Example</script>';
        $sample['items'][0]['name'] = 'Tea & Café <img src="local"/>';
        $sample['items'][0]['options'] = 'A > B';
        $markup = (new Markup(new Tokens()))->body($profile, $sample);
        foreach (['A &amp; B', '&lt;script&gt;', 'Tea &amp; Café &lt;img', 'A &gt; B', '€28.80', '€91.20',
            'h2,.goods td{color:#233344;padding:2mm;}'] as $literal) {
            self::assertStringContainsString($literal, $markup);
        }
        foreach ($sample['items'] as $item) {
            self::assertSame(1, substr_count($markup, $item['sku']));
        }
        self::assertStringNotContainsString('<img', $markup);
        self::assertStringNotContainsString('<script', $markup);
        self::assertStringNotContainsString('repeat=', $markup);
    }

    public function testInvalidMarkupAndUnavailableSlotsAreBlocked(): void
    {
        foreach ([
            '<script>run()</script>{{content}}', '<img src="x"/>{{content}}', '<b onclick="run()">A</b>{{content}}',
            '<div style="background:url(x)">A</div>{{content}}', '<?php echo 1;?>{{content}}', '<!DOCTYPE h>{{content}}',
            '{{content}}{{content}}', '{{content}}{{items}}', '{{items}}', '{{totals}}', '{{content}}{{item.sku}}',
            '<table><td>{{items}}</td></table>{{totals}}', '<div>{{content}}', '{{unknown}}{{content}}',
            '<table><tr repeat="items"><td>{{item.qty}}</td></tr></table>{{totals}}',
            '<table><tr repeat="items"><td>{{item.sku}}{{item.attribute}}</td></tr></table>{{totals}}',
            str_repeat('a', 24001)
        ] as $html) {
            $this->rejected(['source_html' => $html]);
        }
        foreach (['@import "x";', '.a { background: url(x); }', 'h2{display:none;}', 'a:hover{color:red;}',
            '.a{font-family: myfont;}', '.a {color: #000;} bad', str_repeat('h3{color:navy;}', 61)] as $css) {
            $this->rejected(['source_css' => $css]);
        }
        $this->rejected(['type' => 'terms', 'source_html' => '{{items}}']);
        $this->rejected(['type' => 'gift', 'source_html' => '<table><tr repeat="items"><td>'
            . '{{item.name}}{{item.price}}</td></tr></table>', 'columns' => ['name', 'price']]);
        $gift = $this->profile(['type' => 'gift', 'source_html' => '{{customer_name}}{{content}}']);
        $sample = (new Sample())->data('gift');
        $html = (new Markup(new Tokens()))->body($gift, $sample);
        foreach (['€', $sample['customer_name'], $sample['items'][0]['options']] as $hidden) {
            self::assertStringNotContainsString($hidden, $html);
        }
    }

    public function testPublicProductLinksKeepPricesOutOfCustomTables(): void
    {
        $custom = '<table><tr repeat="items"><td>{{item.name}}</td><td>{{item.price}}</td></tr></table>';
        $p = $this->profile(['type' => 'product', 'source_html' => $custom]);
        $public = Schema::publicProduct($p);
        self::assertFalse($public['source_enabled']);
        self::assertTrue(Schema::publicProduct($this->profile(['type' => 'product']))['source_enabled']);
        $data = (new Sample())->data('product');
        $markup = new Markup(new Tokens());
        self::assertStringContainsString('€24.00', $markup->body($p, $data));
        self::assertStringNotContainsString('€24.00', $markup->body($public, $data));
    }

    public function testFlatArtworkAndPagination(): void
    {
        $p = (new Schema())->decode(file_get_contents(dirname(__DIR__, 2) . '/examples/branded-dispatch.json'));
        $pages = Background::review($p);
        self::assertCount(2, $pages);
        self::assertEqualsWithDelta(210, $pages[0][0], 0.3);
        self::assertEqualsWithDelta(297, $pages[1][1], 0.3);
        $data = (new Sample())->data('shipment');
        $data['items'] = array_merge(...array_fill(0, 8, $data['items']));
        $tokens = new Tokens();
        $renderer = new Renderer(new Schema(), new Markup($tokens), $tokens);
        $pdf = $renderer->render([[$p, $data]]);
        self::assertCount(2, \Zend_Pdf::parse($pdf)->pages);
        $labels = (new Schema())->decode(file_get_contents(dirname(__DIR__, 2) . '/examples/stock-labels.json'));
        $labels['label_start'] = 24;
        $pdf = $renderer->render([[$labels, (new Sample())->data('catalog')]]);
        self::assertCount(2, \Zend_Pdf::parse($pdf)->pages);
        $this->rejected(['type' => 'catalog', 'label_margin_top' => 10, 'label_margin_bottom' => 10] + $labels);
    }

    public function testBackgroundRestrictionsAndHybridIsolation(): void
    {
        $doc = new \Zend_Pdf();
        $doc->pages[] = new \Zend_Pdf_Page(\Zend_Pdf_Page::SIZE_A4);
        $bytes = $doc->render();
        $flat = base64_encode($bytes);
        self::assertCount(1, Background::review(['background_pdf' => $flat]));
        $this->rejected(['background_pdf' => $flat, 'background_mode' => 'pair']);
        $this->rejected(['background_name' => '../layout.pdf']);
        $this->rejected(['background_pdf' => base64_encode('%PDF-1.4 missing trailer')]);
        $this->rejected(['background_pdf' => base64_encode(str_repeat('a', 524289))]);
        foreach (['/OpenAction', '/Java#53cript', '/Encrypt', '/Annots', '/EmbeddedFiles'] as $name) {
            $this->rejected(['background_pdf' => base64_encode(str_replace('%%EOF', $name . "\n%%EOF", $bytes))]);
        }
        for ($i = 0; $i < 2; ++$i) {
            $doc->pages[] = new \Zend_Pdf_Page(\Zend_Pdf_Page::SIZE_A4);
        }
        $this->rejected(['background_pdf' => base64_encode($doc->render())]);
        $p = $this->profile(['background_pdf' => $flat, 'source_html' => 'Design only {{content}}',
            'tax_display' => 'both', 'layers' => [['text' => 'Example']]]);
        [$visible, $data] = Presentation::sheet($p, Example::data(), '');
        self::assertSame('', $visible['background_pdf']);
        self::assertSame([], $visible['layers']);
        self::assertFalse($visible['source_enabled']);
        self::assertStringNotContainsString('Design only', (new Markup(new Tokens()))->body($visible, $data));
    }
}
