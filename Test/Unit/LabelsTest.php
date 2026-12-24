<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Layout\{Barcode, Labels};
use Magento\Framework\Exception\LocalizedException;
use Mpdf\Mpdf;
use PHPUnit\Framework\TestCase;

final class LabelsTest extends TestCase
{
    private function profile(array $overrides = []): array
    {
        return $overrides + ['type' => 'catalog', 'paper' => 'A4', 'orientation' => 'P', 'label_mode' => true] + Labels::DEFAULTS;
    }

    public function testGeometryAndSupportedTypesAreValidated(): void
    {
        $valid = Labels::validate($this->profile());
        self::assertTrue(Labels::active($valid + $this->profile()));
        self::assertSame(2, $valid['label_columns']);
        foreach ([['label_width' => 100], ['label_start' => 15], ['label_copies' => 51],
            ['label_rows' => '2e3'], ['label_margin_top' => -1], ['label_barcode' => 'evil'],
            ['type' => 'invoice'], ['paper' => 'A5']] as $invalid) {
            try {
                Labels::validate($this->profile($invalid));
                self::fail('Invalid profile was accepted.');
            } catch (LocalizedException) {
                self::assertTrue(true);
            }
        }
        self::assertFalse(Labels::active($this->profile(['label_mode' => false])));
        self::assertFalse(Labels::validate($this->profile(['label_mode' => false, 'paper' => 'A5']))['label_mode']);
    }

    public function testBarcodeEscapesAndFallsBackForInvalidFormats(): void
    {
        self::assertStringContainsString('type="C128B"', Barcode::markup('ABC-123', 'C128B'));
        self::assertStringContainsString('type="QR"', Barcode::markup('lowercase', 'C39'));
        self::assertStringContainsString('type="QR"', Barcode::markup('123', 'I25'));
        self::assertStringContainsString('type="EAN13"', Barcode::markup('4006381333931', 'EAN13'));
        self::assertStringContainsString('type="QR"', Barcode::markup('4006381333932', 'EAN13'));
        self::assertStringContainsString('&quot;&lt;', Barcode::markup('"<', 'C128B'));
        self::assertStringNotContainsString('<barcode', Barcode::markup('ABC', 'none'));
    }

    public function testPaintPaginatesAndOmitsPricesAndPrivateData(): void
    {
        $pdf = new Mpdf(['tempDir' => sys_get_temp_dir(), 'format' => 'A4']);
        $pdf->compress = false;
        $p = $this->profile(['label_start' => 14, 'label_copies' => 2]);
        Labels::paint($pdf, $p, ['items' => [[
            'sku' => 'SKU1', 'name' => 'Sample item', 'qty' => '2', 'price' => 'SECRET_PRICE', 'customer' => 'SECRET_CUSTOMER'
        ]]]);
        self::assertSame(2, $pdf->page);
        $bytes = $pdf->Output('', 'S');
        self::assertStringStartsWith('%PDF-', $bytes);
        self::assertStringNotContainsString('SECRET_PRICE', $bytes);
        self::assertStringNotContainsString('SECRET_CUSTOMER', $bytes);
    }

    public function testSupportedCodesRenderInMpdf(): void
    {
        $examples = ['C128B' => 'ABC-123', 'C39' => 'ABC-123', 'C93' => 'ABC-123', 'I25' => '123456',
            'EAN13' => '4006381333931', 'EAN8' => '96385074', 'UPCA' => '036000291452', 'QR' => '商品-123'];
        $pdf = new Mpdf(['tempDir' => sys_get_temp_dir()]);
        foreach ($examples as $type => $code) {
            $markup = Barcode::markup($code, $type);
            self::assertStringContainsString('type="' . $type . '"', $markup);
            $pdf->WriteHTML($markup . '<br />');
        }
        self::assertStringStartsWith('%PDF-', $pdf->Output('', 'S'));
    }

    public function testCoordinatesAndEscapingUseOnlyAllowedFields(): void
    {
        $pdf = $this->getMockBuilder(Mpdf::class)->disableOriginalConstructor()
            ->onlyMethods(['AddPageByArray', 'WriteFixedPosHTML'])->getMock();
        $pdf->expects(self::exactly(2))->method('AddPageByArray');
        $calls = [];
        $pdf->expects(self::exactly(2))->method('WriteFixedPosHTML')->willReturnCallback(
            function ($html, $x, $y, $width, $height, $overflow) use (&$calls) {
                $calls[] = [$html, $x, $y, $width, $height, $overflow];
            }
        );
        Labels::paint($pdf, $this->profile(['label_start' => 14, 'label_copies' => 2]), ['items' => [[
            'sku' => 'A"<', 'name' => '<script>', 'qty' => '2', 'price' => 'PRIVATE_PRICE', 'customer' => 'PRIVATE_CUSTOMER'
        ]]]);
        self::assertSame([106, 245, 93, 35, 'auto'], array_slice($calls[0], 1));
        self::assertSame([9, 11, 93, 35, 'auto'], array_slice($calls[1], 1));
        self::assertStringContainsString('&lt;script&gt;', $calls[0][0]);
        self::assertStringContainsString('A&quot;&lt;', $calls[0][0]);
        self::assertStringNotContainsString('PRIVATE_', $calls[0][0]);
    }

    public function testPaintRejectsExcessiveCopies(): void
    {
        $pdf = new Mpdf(['tempDir' => sys_get_temp_dir()]);
        $this->expectException(LocalizedException::class);
        Labels::paint($pdf, $this->profile(['label_copies' => 50]), ['items' => array_fill(0, 11, ['sku' => 'x'])]);
    }
}
