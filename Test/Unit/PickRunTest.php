<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Data\PickRun;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Model/Data/PickRun.php';

class PickRunTest extends TestCase
{
    public function testQuantitiesAreAllocatedAndOptionsAreKeptSeparate(): void
    {
        $line = ['sku' => 'R12', 'name' => 'Ribbon', 'qty' => '0.1', 'options' => 'Blue', 'attribute' => 'A'];
        $data = (new PickRun())->combine([
            ['number' => '0005', 'items' => [$line, array_replace($line, ['options' => 'Green'])]],
            ['number' => '0007', 'items' => [array_replace($line, ['qty' => '0.2'])]]
        ]);
        self::assertCount(2, $data['items']);
        self::assertSame('0.3', $data['items'][0]['qty']);
        self::assertStringContainsString('#0005 × 0.1', $data['items'][0]['options']);
        self::assertStringContainsString('#0007 × 0.2', $data['items'][0]['options']);
        self::assertSame('', $data['delivery']);
        self::assertSame([], $data['totals']);
    }

    public function testNewAttributeValuesKeepOtherwiseIdenticalLinesSeparate(): void
    {
        $base = ['sku' => 'T-42', 'name' => 'Tape', 'options' => '', 'attribute' => '', 'qty' => '1'];
        $data = (new PickRun())->combine([
            ['number' => '100', 'items' => [$base + ['field_values' => ['product.material' => ['value' => 'Paper']]]]],
            ['number' => '101', 'items' => [$base + ['field_values' => ['product.material' => ['value' => 'Vinyl']]]]]
        ]);
        self::assertCount(2, $data['items']);
    }

    public function testRejectsEmptyRun(): void
    {
        $this->expectException(LocalizedException::class);
        (new PickRun())->combine([['number' => '01', 'items' => []]]);
    }
}
