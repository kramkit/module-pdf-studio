<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Layout\Canvas;
use KramKit\PdfStudio\Model\Layout\Markup;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;

class CanvasTest extends TestCase
{
    public function testFitsIntoTheNewPaperWithoutChangingLayerOrder(): void
    {
        self::assertSame([], Canvas::validate(['paper' => 'A4']));
        $result = Canvas::validate([
            'paper' => 'custom', 'width' => 80, 'height' => 125, 'orientation' => 'L',
            'layers' => [
                ['kind' => 'qr', 'name' => 'Page code', 'x' => 115, 'y' => 76, 'width' => 33, 'height' => 11],
                ['kind' => 'line', 'width' => '12.25', 'pages' => 'last']
            ]
        ]);
        self::assertSame('Page code', $result[0]['name']);
        self::assertEquals(92, $result[0]['x']);
        self::assertEquals(66, $result[0]['y']);
        self::assertEquals(14, $result[0]['height']);
        self::assertSame('last', $result[1]['pages']);
        self::assertSame(12.3, $result[1]['width']);
    }

    public function testRejectsUnsupportedFieldsAndPrivatePlaceholders(): void
    {
        foreach ([
            [['kind' => 'script']], [['color' => 'url(https://example.test/)']], [['visible' => 'False']],
            [['unsafe' => '<object>']], [['text' => '{{customer_name}}']], [['width' => INF]],
            [['x' => -10]], [['pages' => 'middle']], [['kind' => 'barcode', 'text' => 'Café']],
            array_fill(0, Canvas::LIMIT + 1, [])
        ] as $invalid) {
            try {
                Canvas::validate(['layers' => $invalid]);
                self::fail('An unsupported canvas layer was accepted.');
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testPrintsOnlyEligibleLayersOnEachPageAndPreservesBody(): void
    {
        $schema = new Schema();
        $tokens = new Tokens();
        $base = [
            'type' => 'terms', 'body' => str_repeat("Read the test terms.\n\n", 42),
            'paper' => 'custom', 'width' => 120, 'height' => 120, 'margin' => 8,
            'running_header' => 'brand', 'footer' => 'Keep these terms'
        ];
        $layers = [
            ['kind' => 'fill', 'pages' => 'first', 'color' => '#7D1BA0', 'x' => 80, 'y' => 32, 'width' => 18, 'height' => 8],
            ['kind' => 'text', 'pages' => 'all', 'text' => 'Printed {{page}} / {{pages}}', 'x' => 30, 'y' => 3],
            ['kind' => 'text', 'pages' => 'continuation', 'text' => 'Continued', 'x' => 80, 'y' => 10],
            ['kind' => 'text', 'pages' => 'last', 'text' => '<Review>', 'x' => 8, 'y' => 108, 'color' => '#1A476E'],
            ['kind' => 'text', 'visible' => false, 'text' => 'Never print', 'x' => 8, 'y' => 10]
        ];
        $renderer = new Renderer($schema, new Markup($tokens), $tokens);
        $sample = (new Sample())->data('terms');
        $original = $this->reader($renderer->render([[$base, $sample]]));
        $printed = $this->reader($renderer->render([[$base + ['layers' => $layers], $sample]]));
        $count = $printed->getPageCount();
        self::assertGreaterThan(2, $count);
        self::assertSame($original->getPageCount(), $count);
        for ($page = 1; $page <= $count; $page++) {
            $content = str_replace("\0", '', $printed->getPage($page)->getContentStream());
            self::assertStringContainsString('Printed ' . $page . ' / ' . $count, $content);
            self::assertStringContainsString('Keep these terms', $content);
            self::assertStringContainsString('Read the test terms.', $content);
            self::assertStringNotContainsString('Never print', $content);
            self::assertSame($page === 1, str_contains($content, '0.490 0.106 0.627 rg'));
            self::assertSame($page > 1, str_contains($content, 'Continued'));
            self::assertSame($page === $count, str_contains($content, '<Review>'));
        }
    }

    public function testDrawsMachineReadableMarksUsingVectorGeometry(): void
    {
        $schema = new Schema();
        $tokens = new Tokens();
        $profile = [
            'type' => 'order',
            'layers' => [
                ['kind' => 'barcode', 'text' => '{{number}}', 'width' => 45, 'height' => 13, 'x' => 15, 'y' => 264],
                ['kind' => 'qr', 'text' => 'Order {{number}}', 'width' => 24, 'height' => 24, 'x' => 160, 'y' => 256]
            ]
        ];
        $bytes = (new Renderer($schema, new Markup($tokens), $tokens))->render([[$profile, (new Sample())->data('order')]]);
        $content = $this->reader($bytes)->getPage(1)->getContentStream();
        self::assertGreaterThan(100, preg_match_all('/[\d.]+ [\d.]+ [\d.]+ -[\d.]+ re f/', $content));
    }

    private function reader(string $pdf): PdfReader
    {
        return new PdfReader(new PdfParser(StreamReader::createByString($pdf)));
    }
}
