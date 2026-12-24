<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Layout\Markup;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

foreach (['Profile/Schema', 'Layout/Tokens', 'Layout/Markup', 'Layout/Sample', 'Layout/Renderer'] as $model) {
    require_once __DIR__ . '/../../Model/' . $model . '.php';
}
require_once dirname((new \ReflectionClass(\Magento\Framework\Phrase::class))->getFileName()) . '/Phrase/__.php';

class RendererTest extends TestCase
{
    public function testMixedBatchPreservesPaperAndOrientation(): void
    {
        $tokens = new Tokens();
        $schema = new Schema();
        $renderer = new Renderer($schema, new Markup($tokens), $tokens);
        $sample = new Sample();
        $first = $schema->defaults('gift');
        $first['paper'] = 'A5';
        $first['body'] = 'Café · Zürich · Łódź';
        $second = $schema->defaults('pick');
        $second['orientation'] = 'L';
        $pdf = $renderer->render([[$first, $sample->data('gift')], [$second, $sample->data('pick')]]);
        $pages = \Zend_Pdf::parse($pdf)->pages;
        self::assertCount(2, $pages);
        self::assertEqualsWithDelta(420, $pages[0]->getWidth(), 2);
        self::assertEqualsWithDelta(842, $pages[1]->getWidth(), 2);
        self::assertEqualsWithDelta(595, $pages[1]->getHeight(), 2);
    }

    public function testRejectsUnprintableGeometry(): void
    {
        $this->expectException(LocalizedException::class);
        (new Schema())->validate(['type' => 'order', 'paper' => 'custom', 'width' => 80, 'margin' => 25]);
    }
}
