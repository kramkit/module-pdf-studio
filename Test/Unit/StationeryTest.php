<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Invoice\Cii;
use KramKit\PdfStudio\Model\Invoice\Example;
use KramKit\PdfStudio\Model\Invoice\Presentation;
use KramKit\PdfStudio\Model\Layout\Markup;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Layout\Stationery;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;

class StationeryTest extends TestCase
{
    public function testOlderProfileGetsOriginalTreatment(): void
    {
        $profile = (new Schema())->decode('{"type":"invoice","stationery":"frame"}');
        self::assertSame('theme', $profile['header_layout']);
        self::assertSame('above', $profile['logo_placement']);
        self::assertSame(32, $profile['logo_width']);
        self::assertSame('rule', $profile['footer_style']);
        self::assertSame(0.35, Stationery::layout($profile)['weight']);
    }

    public function testRejectsUnsafeStyleAndGeometry(): void
    {
        foreach ([
            ['stationery_accent' => 'url(https://example.org/bg.png)'],
            ['logo_placement' => 'external'],
            ['logo_width' => 999],
            ['header_inset' => -2],
            ['stationery_weight' => true],
            ['footer_style' => ['band']],
            ['running_style' => 'custom_html']
        ] as $invalid) {
            try {
                (new Schema())->validate($invalid + ['type' => 'invoice']);
                self::fail('Unsupported stationery value was accepted.');
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testStationeryContainsDocumentDetailsAndEscapesMerchantText(): void
    {
        $schema = new Schema();
        $profile = $schema->validate([
            'type' => 'invoice', 'brand' => '<Brand>', 'footer' => '<Footer>',
            'stationery' => 'top', 'stationery_weight' => 4, 'stationery_accent' => '#28486C',
            'header_background' => 'solid', 'header_inset' => 6, 'header_layout' => 'reverse',
            'header_rule' => 'double', 'logo_placement' => 'separate', 'logo_alignment' => 'end',
            'running_header' => 'brand', 'running_style' => 'tint', 'footer_style' => 'band'
        ]);
        $data = (new Sample())->data('invoice');
        $markup = new Markup(new Tokens());
        $html = $markup->body($profile, $data);
        self::assertStringContainsString('border-top:4mm solid #28486C', $html);
        self::assertStringContainsString('border-top:1.1mm double #FFFFFF', $html);
        self::assertStringContainsString('align="right"><img', $html);
        self::assertStringContainsString('&lt;Brand&gt;', $html);
        self::assertStringContainsString('Order #1000461', $html);
        self::assertStringContainsString('€91.20', $html);
        self::assertStringContainsString('&lt;Brand&gt;', $markup->runningHeader($profile, $data));
        self::assertStringContainsString('&lt;Footer&gt;', $markup->footer($profile, $data));
        self::assertStringContainsString('{PAGENO} / {nbpg}', $markup->footer($profile, $data));
    }

    public function testCompactMultipageDocumentPrintsContinuationAndFooterBands(): void
    {
        $schema = new Schema();
        $tokens = new Tokens();
        $profile = $schema->validate([
            'type' => 'terms', 'body' => str_repeat("Example terms and conditions.\n\n", 35),
            'paper' => 'custom', 'width' => 87, 'height' => 110, 'margin' => 8, 'theme' => 'grid',
            'stationery' => 'frame', 'stationery_weight' => 6, 'header_inset' => 8, 'logo_width' => 52,
            'stationery_accent' => '#28486C', 'running_header' => 'brand', 'running_style' => 'band',
            'footer' => "Delivery information\nKeep this document", 'footer_style' => 'band'
        ]);
        $data = (new Sample())->data('terms');
        self::assertLessThan(12, Stationery::layout($profile)['logo_width']);
        $pdf = (new Renderer($schema, new Markup($tokens), $tokens))->render([[$profile, $data]]);
        $reader = new PdfReader(new PdfParser(StreamReader::createByString($pdf)));
        self::assertGreaterThan(1, $reader->getPageCount());
        // The continuation and footer share a color. Its extra fill appears only after page one.
        $countFills = fn(int $page) => preg_match_all('/0\.157\d* 0\.282\d* 0\.424\d* rg/', $reader->getPage($page)->getContentStream());
        self::assertGreaterThan(0, $countFills(1));
        self::assertGreaterThan($countFills(1), $countFills(2));
    }

    public function testCreditMemoFacturXKeepsItsAssociatedFileWhenDecorated(): void
    {
        $schema = new Schema();
        $tokens = new Tokens();
        $profile = $schema->validate([
            'type' => 'creditmemo', 'watermark' => 'COPY', 'header_background' => 'solid',
            'logo_placement' => 'separate', 'footer_style' => 'tint',
            'running_header' => 'reference', 'running_style' => 'band'
        ]);
        $data = Example::data('creditmemo');
        $logo = (new Sample())->data('creditmemo')['logo'];
        $sheet = Presentation::sheet($profile, $data, $logo);
        $xml = (new Cii())->write($data, false);
        $pdf = (new Renderer($schema, new Markup($tokens), $tokens))->render([$sheet], $xml);
        self::assertStringContainsString('<pdfaid:part>3</pdfaid:part>', $pdf);
        self::assertStringContainsString('/AFRelationship /Alternative', $pdf);
        self::assertSame(1, substr_count($pdf, '/Type /EmbeddedFile'));
        self::assertStringContainsString(gzcompress($xml), $pdf);
    }
}
