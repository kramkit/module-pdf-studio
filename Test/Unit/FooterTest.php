<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Layout\Footer;
use KramKit\PdfStudio\Model\Layout\Tokens;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;

require_once __DIR__ . '/../../Model/Layout/Footer.php';
require_once __DIR__ . '/../../Model/Layout/Tokens.php';

final class FooterTest extends TestCase
{
    public function testWideFooterPlacesFourBlocksInOneRowWithEqualWidths(): void
    {
        $html = $this->cells([
            'footer' => "Contact {{store}}\n\nSecond line",
            'footer_2' => 'Payment reference {{number}}',
            'footer_3' => '<Tax>',
            'footer_4' => 'Returns',
        ], ['store' => 'Café & Co.', 'number' => '10042']);

        self::assertSame(1, substr_count($html, '<tr>'));
        self::assertSame(4, substr_count($html, 'align="left" valign="top" width="25%"'));
        self::assertStringContainsString("Contact Café &amp; Co.<br>\nSecond line", $html);
        self::assertMatchesRegularExpression('/Payment reference 10042.*&lt;Tax&gt;.*Returns/s', $html);
    }

    public function testBlocksWithEmptyTokenValuesDoNotOccupyColumns(): void
    {
        $html = $this->cells([
            'footer' => '{{customer_name}}',
            'footer_2' => 'Returns',
            'footer_3' => '',
            'footer_4' => 'Contact',
        ], ['type' => 'gift', 'customer_name' => 'Hidden Name']);

        self::assertSame(1, substr_count($html, '<tr>'));
        self::assertSame(2, substr_count($html, 'width="50%"'));
        self::assertMatchesRegularExpression('/Returns.*Contact/s', $html);
        self::assertStringNotContainsString('Hidden Name', $html);
    }

    public function testNarrowFooterStacksAllFourBlocksAboveFacturXMarkAndPageNumbers(): void
    {
        $html = $this->cells([
            'footer' => 'Contact',
            'footer_2' => 'Payment',
            'footer_3' => 'Tax',
            'footer_4' => 'Returns',
            'watermark' => 'Sample <{{number}}>',
            'show_pages' => true,
        ], ['issuer' => 'Merchant', 'number' => '10042'], 60);

        self::assertSame(6, substr_count($html, '<tr>'));
        self::assertSame(4, substr_count($html, 'width="100%"'));
        self::assertSame(2, substr_count($html, 'colspan="1"'));
        self::assertMatchesRegularExpression('/Contact.*Payment.*Tax.*Returns.*<b>Sample &lt;10042&gt;<\/b>.*\{PAGENO\} \/ \{nbpg\}/s', $html);
        self::assertStringContainsString('align="right" valign="top" colspan="1"', $html);
        self::assertStringContainsString('white-space:nowrap', $html);
    }

    public function testExpansionAndLongUnbrokenTextFitTheFooter(): void
    {
        $word = str_repeat("e\u{0301}", 30);
        $html = $this->cells([
            'footer' => "One\nTwo\nThree\nFour\nFive",
            'footer_2' => '{{number}}',
        ], ['number' => $word . str_repeat('W', 220)]);

        self::assertSame(3, substr_count($html, '<br>'));
        self::assertStringContainsString('Four Five', $html);
        self::assertStringContainsString("\u{200B}", $html);
        self::assertStringNotContainsString("\u{200B}\u{0301}", $html);
        self::assertStringContainsString('…', $html);
        self::assertStringNotContainsString(str_repeat('W', 220), $html);
    }

    public function testWideFooterKeepsMarkAndPageRowsFullWidthInRightToLeftLayouts(): void
    {
        $html = $this->cells([
            'footer' => 'Contact',
            'footer_3' => 'Tax',
            'watermark' => 'Sample',
            'show_pages' => true,
        ], ['issuer' => 'Merchant'], 180, ['start' => 'right', 'end' => 'left']);

        self::assertSame(2, substr_count($html, 'align="right" valign="top" width="50%"'));
        self::assertStringContainsString('align="right" valign="top" colspan="2"', $html);
        self::assertStringContainsString('align="left" valign="top" colspan="2"', $html);
        self::assertStringNotContainsString('Sample', $this->cells(['footer_2' => 'Tax', 'watermark' => 'Sample']));
    }

    public function testMpdfKeepsFooterTypeSizeWithLongReferencesOnWideAndNarrowSheets(): void
    {
        $directory = sys_get_temp_dir() . '/footer-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        try {
            foreach ([[210, 297], [80, 110]] as [$width, $height]) {
                $rows = $this->cells([
                    'footer' => 'Reference {{number}}',
                    'footer_2' => 'Confirmation {{number}}',
                    'footer_3' => 'Contact store',
                    'footer_4' => 'Returns desk',
                    'watermark' => 'Sample invoice',
                    'show_pages' => true,
                ], ['issuer' => 'Merchant', 'number' => str_repeat('W', 94)], $width - 20);
                $pdf = new Mpdf([
                    'tempDir' => $directory, 'format' => [$width, $height], 'margin_left' => 10,
                    'margin_right' => 10, 'margin_footer' => 4, 'setAutoBottomMargin' => 'stretch',
                ]);
                $pdf->SetHTMLFooter('<table width="100%" style="font-size:8pt">' . $rows . '</table>');
                $pdf->WriteHTML('<p>Invoice detail</p>');
                $reader = new PdfReader(new PdfParser(StreamReader::createByString(
                    $pdf->Output('', Destination::STRING_RETURN)
                )));
                self::assertSame(1, $reader->getPageCount());
                preg_match_all('~/F\d+ ([\d.]+) Tf~', $reader->getPage(1)->getContentStream(), $matches);
                $fontSizes = array_map('floatval', $matches[1]);
                self::assertContains(8.0, $fontSizes);
                self::assertGreaterThanOrEqual(8.0, min($fontSizes));
            }
        } finally {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($directory);
        }
    }

    private function cells(array $profile, array $data = [], int $width = 180, array $style = []): string
    {
        $profile += ['footer_alignment' => 'start', 'footer_style' => 'rule'];
        $style += ['available' => $width, 'start' => 'left', 'end' => 'right'];
        return Footer::cells($profile, $data, $style, new Tokens());
    }
}
