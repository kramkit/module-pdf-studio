<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Layout\Barcode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;

final class BarcodeTest extends TestCase
{
    public function testNativeMarksRenderForAllExposedSymbologies(): void
    {
        $samples = [
            'C128B' => 'Order-42', 'QR' => 'Café · Łódź', 'C39' => 'ORDER-42', 'C93' => 'ORDER-42',
            'I25' => '0123456789', 'EAN13' => '4006381333931', 'EAN8' => '96385074', 'UPCA' => '036000291452',
            'C128A' => 'ORDER-42', 'C128C' => '001234567890', 'C39+' => 'ORDER-42', 'C39E' => 'Ab+12',
            'C39E+' => 'Ab+12', 'I25+' => '123456789', 'I25B' => '1234567890', 'I25B+' => '123456789',
            'CODABAR' => 'A12-34B', 'CODE11' => '12-345', 'MSI' => '001234',
            'MSI+' => '1234567', 'EAN128C' => '(01)01234567890128',
            'UPCE' => '01234558', 'ISBN' => '0-306-40615-2', 'ISSN' => '0317-8471',
            'EAN13P2' => '4006381333931 05', 'EAN13P5' => '4006381333931 51995',
            'UPCAP2' => '036000291452 05', 'UPCAP5' => '036000291452 51995',
            'UPCEP2' => '01234558 05', 'UPCEP5' => '01234558 51995',
            'ISBNP5' => '978-0-306-40615-7 51995', 'ISSNP2' => '0317-8471 05',
            'ISSNP5' => '0317-8471 51995',
            'KIX' => '1234AB56XC', 'RM4SCC' => 'SN34RD1A', 'IMB' => '01234567094987654321-01234567891',
            'POSTNET' => '12345678901', 'PLANET' => '40123456789',
        ];
        self::assertSame(array_values(array_diff(array_keys(Barcode::TYPES), ['none'])), array_keys($samples));
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
        self::assertTrue(mkdir($tmp, 0700));
        try {
            $pdf = new Mpdf(['tempDir' => $tmp]);
            foreach ($samples as $type => $code) {
                $markup = Barcode::markup($code, $type);
                $native = match ($type) {
                    'C39E' => 'C39',
                    'C39E+' => 'C39+',
                    'ISSN', 'ISSNP2', 'ISSNP5' => 'EAN13' . substr($type, 4),
                    default => $type,
                };
                self::assertStringContainsString('type="' . $native . '"', $markup, $type);
                $pdf->AddPage();
                $pdf->WriteHTML($markup);
            }
            $reader = new PdfReader(new PdfParser(StreamReader::createByString($pdf->Output('', Destination::STRING_RETURN))));
            self::assertSame(count($samples), $reader->getPageCount());
            $marks = [];
            foreach (array_keys($samples) as $index => $type) {
                $marks[$type] = substr_count($reader->getPage($index + 1)->getContentStream(), ' re');
                self::assertGreaterThan(10, $marks[$type], $type);
            }
            foreach (['EAN13', 'UPCA', 'UPCE', 'ISSN'] as $type) {
                self::assertGreaterThanOrEqual(7, $marks[$type . 'P2'] - $marks[$type], $type . 'P2');
                self::assertGreaterThanOrEqual(16, $marks[$type . 'P5'] - $marks[$type], $type . 'P5');
            }
            self::assertGreaterThanOrEqual(16, $marks['ISBNP5'] - $marks['ISBN']);
            self::assertGreaterThanOrEqual(65, $marks['IMB']);
        } finally {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($tmp);
        }
    }

    public function testIncompatibleValuesUseExistingQrOrTextFallback(): void
    {
        foreach ([
            ['C128A', 'lowercase'], ['C128B', '&#12345;'], ['C128C', '123'], ['C39+', 'lowercase'],
            ['C39E', 'Café'], ['C39E+', str_repeat('a', 13)], ['I25+', '1234'], ['I25B', '123'],
            ['I25B+', '1234'], ['CODABAR', '1234'], ['CODE11', 'x-123'], ['MSI', '12A'], ['EAN13', '4006381333932'],
            ['MSI+', '6'], ['EAN128C', '(10)LOT1234'], ['EAN128C', '0101234567890129'],
            ['UPCE', '01234559'], ['UPCE', '11234558'], ['UPCE', '01224533'],
            ['ISBN', '9790333000006'], ['ISBN', '0-306-40615-3'], ['ISBN', '4006381333931'],
            ['ISSN', '0317-8472'], ['ISSN', '9770317847002'], ['ISSN', '4006381333931'],
            ['EAN13P2', '4006381333931'], ['EAN13P2', '4006381333931 5'], ['EAN13P5', '4006381333931 1234'],
            ['UPCAP2', '036000291453 05'], ['UPCEP2', '01234558 XX'], ['ISBNP5', '9790333000006 12345'],
            ['ISSNP2', '0317-8471 005'], ['KIX', '1234A56XC'], ['RM4SCC', 'SN34RD'],
            ['IMB', '05234567094987654321-01234567891'], ['IMB', '01234567094987654321-012345'],
            ['POSTNET', '123456'], ['PLANET', '401234567890'],
            ['S25', '1234'], ['C128RAW', '105 12 34'],
        ] as [$type, $code]) {
            self::assertStringContainsString('type="QR"', Barcode::markup($code, $type), $type);
        }
        self::assertSame('&lt;plain&gt;', Barcode::markup('<plain>', 'none'));
        self::assertSame(str_repeat('a', 161), Barcode::markup(str_repeat('a', 161), 'C128B'));
        self::assertSame('0', Barcode::markup('0', 'MSI'));
    }

    public function testRetailAndLogisticsInputsNormalizeBeforeEncoding(): void
    {
        $native = new \Mpdf\Barcode();
        foreach ([
            '01234505' => '012000003455', '01234531' => '012300000451',
            '01234543' => '012340000053', '01234558' => '012345000058',
        ] as $short => $expanded) {
            self::assertStringContainsString('code="' . $expanded . '" type="UPCE"', Barcode::markup($short, 'UPCE'));
            $mark = $native->getBarcodeArray($expanded, 'UPCE');
            self::assertSame(substr($short, 1, 6), $mark['code']);
            self::assertSame(51, $mark['maxw']);
        }
        self::assertStringContainsString('code="9780306406157" type="ISBN"', Barcode::markup('0-306-40615-2', 'ISBN'));
        self::assertStringContainsString('code="9791090636071" type="ISBN"', Barcode::markup('9791090636071', 'ISBN'));
        self::assertStringContainsString('code="9770317847001 05" type="EAN13P2"', Barcode::markup('0317-8471 05', 'ISSNP2'));
        self::assertStringContainsString('code="9770317847018" type="EAN13"', Barcode::markup('9770317847018', 'ISSN'));
        $sscc = '00123456789012345675';
        self::assertStringContainsString('code="' . $sscc . '" type="EAN128C"', Barcode::markup('(00)123456789012345675', 'EAN128C'));
        self::assertSame(chr(102), $native->getBarcodeArray($sscc, 'EAN128C')['code'][1]);
    }

    public function testFullAsciiCode39PreservesCaseAndPunctuation(): void
    {
        $code = 'Ab+!/@`~[]:_';
        $expected = 'A+B/K/A/O%V%W%S%K%M/Z%O';
        self::assertStringContainsString('code="' . $expected . '" type="C39"', Barcode::markup($code, 'C39E'));
        self::assertStringContainsString('code="' . $expected . '" type="C39+"', Barcode::markup($code, 'C39E+'));
    }
}
