<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Layout\Markup;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Layout\Sections;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\PdfStudio\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__, 2) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) { require_once $file; }
    }
}, true, true);
require_once dirname((new \ReflectionClass(\Magento\Framework\Phrase::class))->getFileName()) . '/Phrase/__.php';

final class SectionsTest extends TestCase
{
    public function testComponentsAreOrderedAndEscaped(): void
    {
        $schema = new Schema();
        $profile = $schema->defaults('invoice');
        array_unshift($profile['sections'], ['kind' => 'callout', 'condition' => 'always', 'heading' => '<tag>', 'text' => 'Marker {{number}}']);
        $profile = $schema->validate($profile);
        $data = (new Sample())->data('invoice');
        $html = (new Markup(new Tokens()))->body($profile, $data);
        self::assertStringContainsString('&lt;tag&gt;', $html);
        self::assertStringNotContainsString('<tag>', $html);
        self::assertLessThan(strpos($html, 'class="lines"'), strpos($html, 'Marker'));
    }

    public function testConditionsRespectPrivacy(): void
    {
        $profile = (new Schema())->defaults('gift');
        $data = ['delivery' => 'private', 'tracking' => 'private', 'notes' => 'private', 'has_tax' => true, 'has_discount' => true, 'items' => [1]];
        foreach (['has_delivery', 'has_tracking', 'has_notes', 'has_tax', 'has_discount'] as $condition) {
            self::assertFalse(Sections::visible($condition, $profile, $data));
        }
        self::assertTrue(Sections::visible('single_item', $profile, $data));
    }

    public function testLegacyInvoiceAndRestrictedPlaceholders(): void
    {
        $schema = new Schema();
        $old = $schema->defaults('invoice');
        unset($old['sections'], $old['stationery'], $old['density']);
        self::assertSame($schema->defaults('invoice'), $schema->validate($old));
        $tokens = new Tokens();
        foreach (['gift', 'terms'] as $type) {
            $data = (new Sample())->data($type);
            self::assertSame('For ', $tokens->expand('For {{customer_name}}', $data));
        }
    }

    public function testRejectsExcessiveOrUnsafeCustomBlocks(): void
    {
        $schema = new Schema();
        $block = ['kind' => 'text', 'condition' => 'always', 'text' => 'Example'];
        foreach ([
            array_fill(0, 19, $block),
            [['kind' => 'html'] + $block],
            [['text' => '{{unknown}}'] + $block],
            [['condition' => 'unknown'] + $block],
            [['text' => str_repeat('a', 2001)] + $block],
            [['remote' => 'unknown'] + $block]
        ] as $extra) {
            $profile = $schema->defaults('invoice');
            array_push($profile['sections'], ...$extra);
            try {
                $schema->validate($profile);
                self::fail('Unsafe section accepted.');
            } catch (LocalizedException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function testDuplicateRequiredSectionIsRejected(): void
    {
        $schema = new Schema();
        $profile = $schema->defaults('invoice');
        $profile['sections'][] = $profile['sections'][0];
        $this->expectException(LocalizedException::class);
        $schema->validate($profile);
    }
}
