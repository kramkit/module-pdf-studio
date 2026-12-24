<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Layout\Inserts;
use Magento\Framework\Exception\LocalizedException;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;

final class InsertsTest extends TestCase
{
    public function testValidatesRevisionFieldsAndVisiblePageSizes(): void
    {
        self::assertSame(Inserts::DEFAULTS, Inserts::validate(['type' => 'order']));
        $profile = [
            'insert_pdf' => base64_encode($this->sample()), 'insert_name' => 'Café · Zürich.pdf',
            'insert_position' => 'prepend',
        ];
        self::assertSame($profile, Inserts::validate($profile + ['type' => 'order']));
        self::assertSame([[70.6, 105.8], [98.8, 63.5]], Inserts::review($profile));
    }

    public function testAppendsFlattenedPagesWithoutChangingNeighboringGeometry(): void
    {
        $profile = ['insert_pdf' => base64_encode($this->sample())] + Inserts::DEFAULTS;
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
        self::assertTrue(mkdir($tmp, 0700));
        try {
            $pdf = new Mpdf(['tempDir' => $tmp, 'format' => 'A4']);
            Inserts::append($pdf, Inserts::DEFAULTS);
            self::assertSame(0, $pdf->page);
            Inserts::append($pdf, $profile);
            $pdf->AddPageByArray(['sheet-size' => 'A4', 'orientation' => 'P']);
            $pdf->Rect(10, 10, 20, 20, 'F');
            Inserts::append($pdf, $profile);
            $bytes = $pdf->Output('', Destination::STRING_RETURN);
            $reader = new PdfReader(new PdfParser(StreamReader::createByString($bytes)));
            self::assertSame(5, $reader->getPageCount());
            foreach ([[200, 300], [280, 180], [595.28, 841.89], [200, 300], [280, 180]] as $i => $expected) {
                $page = $reader->getPage($i + 1);
                [$width, $height] = $page->getWidthAndHeight();
                self::assertEqualsWithDelta($expected[0], $width, 0.02);
                self::assertEqualsWithDelta($expected[1], $height, 0.02);
                self::assertSame(0, $page->getRotation());
                if ($i !== 2) {
                    self::assertStringContainsString(' Do', $page->getContentStream());
                }
            }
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

    public function testRejectsUnsupportedFilesAndSettings(): void
    {
        foreach ([
            ['insert_pdf' => null],
            ['insert_pdf' => 'https://example.test/insert.pdf'],
            ['insert_pdf' => base64_encode(str_repeat('A', 524289))],
            ['insert_name' => '../insert.pdf'],
            ['insert_position' => 'inside'],
            ['insert_pdf' => base64_encode($this->sample(11))],
            ['insert_pdf' => base64_encode($this->sample(2, '/Open#41ction null'))],
            ['insert_pdf' => base64_encode($this->sample(2, '', str_repeat(' ', 8388609)))],
        ] as $invalid) {
            try {
                Inserts::validate($invalid);
                self::fail('An unsupported PDF insert was accepted.');
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    /** Build a classic cross-reference fixture with a cropped and rotated page. */
    private function sample(int $pages = 2, string $catalog = '', string $art = '10 10 60 40 re f'): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R ' . $catalog . ' >>',
            '',
        ];
        $kids = [];
        for ($i = 0; $i < $pages; $i++) {
            $object = count($objects) + 1;
            $kids[] = $object . ' 0 R';
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 300]'
                . ($i === 0 ? '' : ' /CropBox [10 10 190 290] /Rotate 90')
                . ' /Contents ' . ($object + 1) . ' 0 R >>';
            $stream = gzcompress($art);
            $objects[] = '<< /Filter /FlateDecode /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        }
        $objects[1] = '<< /Type /Pages /Count ' . $pages . ' /Kids [' . implode(' ', $kids) . '] >>';
        $pdf = "%PDF-1.4\n";
        $entries = "0000000000 65535 f \n";
        foreach ($objects as $i => $object) {
            $entries .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($i + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $offset = strlen($pdf);
        $size = count($objects) + 1;
        return $pdf . "xref\n0 $size\n" . $entries . "trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n$offset\n%%EOF\n";
    }
}
