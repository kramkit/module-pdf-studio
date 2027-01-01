<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Archive\ElectronicAttachment;
use KramKit\PdfStudio\Model\Archive\Unavailable;
use KramKit\PdfStudio\Model\Layout\Markup;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Phrase;
use PHPUnit\Framework\TestCase;

spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\PdfStudio\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__, 2) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
require_once dirname((new \ReflectionClass(Phrase::class))->getFileName()) . '/Phrase/__.php';

final class ElectronicAttachmentTest extends TestCase
{
    public function testFacturXPdfReturnsByteExactEmbeddedXml(): void
    {
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\r\n<test>Élan 工房</test>\r\n  \n";
        $schema = new Schema();
        $tokens = new Tokens();
        $renderer = new Renderer($schema, new Markup($tokens), $tokens);
        $pdf = $renderer->render([[$schema->defaults('invoice'), (new Sample())->data('invoice')]], $xml);
        self::assertSame($xml, ElectronicAttachment::xml($pdf));
    }

    public function testPlainPdfIsRejected(): void
    {
        $schema = new Schema();
        $tokens = new Tokens();
        $renderer = new Renderer($schema, new Markup($tokens), $tokens);
        $pdf = $renderer->render([[$schema->defaults('invoice'), (new Sample())->data('invoice')]]);
        $this->expectException(Unavailable::class);
        ElectronicAttachment::xml($pdf);
    }
}
