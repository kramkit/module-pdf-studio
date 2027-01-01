<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Invoice\Example;
use KramKit\PdfStudio\Model\Invoice\Presentation;
use KramKit\PdfStudio\Model\Layout\Markup;
use KramKit\PdfStudio\Model\Layout\Paper;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Layout\Scenarios;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Layout\Zpl;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;

final class ThermalTest extends TestCase
{
    public function testReceiptPresetsRenderActualPaperSizesWithStackedDetails(): void
    {
        $schema = new Schema();
        $tokens = new Tokens();
        $markup = new Markup($tokens);
        $renderer = new Renderer($schema, $markup, $tokens);
        $scenarios = new Scenarios(new Sample());
        foreach (['receipt58' => 58, 'receipt80' => 80] as $key => $width) {
            $profile = $schema->validate(['type' => 'order', 'paper' => $key, 'margin' => 7,
                'columns' => ['name', 'sku', 'total_incl']]);
            self::assertSame([$width, 200], Paper::size($profile));
            $data = $scenarios->data($profile, 'long');
            $html = $markup->body($profile, $data);
            self::assertStringContainsString('class="summary" width="100%"', $html);
            self::assertStringContainsString('class="box" width="100%"', $html);
            $pdf = $renderer->render([[$profile, $data]]);
            $pages = new PdfReader(new PdfParser(StreamReader::createByString($pdf)));
            self::assertGreaterThan(0, $pages->getPageCount());
            foreach (range(1, $pages->getPageCount()) as $number) {
                [$pointsWide, $pointsHigh] = $pages->getPage($number)->getWidthAndHeight();
                self::assertEqualsWithDelta($width, $pointsWide * 25.4 / 72, 0.1);
                self::assertEqualsWithDelta(200, $pointsHigh * 25.4 / 72, 0.1);
            }
        }
    }

    public function testReceiptChecksExpandedColumnsPaperOrientationAndMargins(): void
    {
        $schema = new Schema();
        $profile = ['type' => 'invoice', 'paper' => 'receipt58', 'margin' => 7, 'columns' => ['name', 'qty', 'total_incl']];
        foreach ([['tax_display' => 'both'], ['orientation' => 'L'], ['margin' => 9], ['duplex' => true],
            ['columns' => ['name', 'qty', 'barcode']]] as $override) {
            try {
                $schema->validate(array_replace($profile, $override));
                self::fail('Invalid receipt profile passed');
            } catch (LocalizedException) {
                $this->addToAssertionCount(1);
            }
        }
        [$visual] = Presentation::sheet($schema->validate($profile), Example::data('invoice'), '');
        self::assertSame('A4', $visual['paper']);
        self::assertCount(6, $schema->validate($visual)['columns']);
    }

    public function testZplEncodesValuesAndUsesOnlyBoundedSettings(): void
    {
        $items = [['name' => 'Łódź ^XZ ~JA', 'sku' => 'A^FS~JP', 'attribute' => '2.5']];
        $zpl = (new Zpl())->render($items, ['dpi' => 300, 'width_mm' => 60, 'height_mm' => 40, 'copies' => 2]);

        self::assertStringContainsString("^PW720\n^LL480\n", $zpl);
        self::assertStringContainsString('^FH_^FDLA,_41_5E_46_53_7E_4A_50^FS', $zpl);
        self::assertStringContainsString("^PQ2\n^XZ\n", $zpl);
        self::assertSame(1, substr_count($zpl, '^XZ'));
        self::assertStringNotContainsString('~JA', $zpl);
        self::assertStringNotContainsString('A^FS~JP', $zpl);
        $this->expectException(LocalizedException::class);
        (new Zpl())->render($items, ['copies' => '1^XZ']);
    }
}
