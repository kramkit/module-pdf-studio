<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Data\CatalogData;
use KramKit\PdfStudio\Model\Data\CatalogPricing;
use KramKit\PdfStudio\Model\Data\Media;
use KramKit\PdfStudio\Model\Data\ProductDetails;
use KramKit\PdfStudio\Model\Layout\Brochure;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Mpdf\Mpdf;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\PdfParser\StreamReader;

final class BrochureTest extends TestCase
{
    private function profile(string $type = 'catalog', array $overrides = []): array
    {
        return $overrides + ['brochure_mode' => true] + Brochure::DEFAULTS + (new Schema())->defaults($type);
    }

    public function testValidationNormalizesSwitchesAndRejectsIncompatibleLayouts(): void
    {
        $profile = $this->profile('product', ['brochure_mode' => '1', 'brochure_cover' => '0']);
        $settings = Brochure::validate($profile);
        self::assertTrue(Brochure::active($settings + $profile));
        self::assertFalse($settings['brochure_cover']);
        self::assertSame(array_keys(Brochure::DEFAULTS), array_keys($settings));
        foreach ([
            ['type' => 'invoice'],
            ['label_mode' => true],
            ['source_enabled' => true],
            ['brochure_description' => 'html'],
            ['brochure_image' => 'yes']
        ] as $invalid) {
            try {
                Brochure::validate($invalid + $profile);
                self::fail('An invalid brochure profile was accepted.');
            } catch (LocalizedException) {
                self::assertTrue(true);
            }
        }
    }

    public function testPublicBrochureUsesScopedStoreDataAndTheProductImage(): void
    {
        $product = new DataObject([
            'name' => 'Étagère en chêne',
            'sku' => 'OAK-17',
            'description' => '<p>Chêne &amp; laiton</p><p>{{widget type="test"}}Profondeur&nbsp;: 20 cm</p>'
                . '&lt;script&gt;HIDDEN_SCRIPT&lt;/script&gt;<!-- HIDDEN_COMMENT -->',
            'short_description' => 'SHORT_DESCRIPTION',
            'image' => '/scoped-main.png',
            'thumbnail' => '/scoped-thumbnail.png',
            'price' => '900.00'
        ]);
        $currency = $this->createMock(PriceCurrencyInterface::class);
        $currency->expects(self::never())->method('format');
        $media = $this->createMock(Media::class);
        $media->expects(self::once())->method('load')->with('/scoped-main.png')
            ->willReturn('RESAMPLED_IMAGE');
        $store = $this->createStub(Store::class);
        $store->method('getBaseCurrencyCode')->willReturn('EUR');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with(6)->willReturn($store);
        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('formatDate')->willReturn('12 May 2026');

        $builder = new CatalogData($currency, new ProductDetails($media), $stores, $timezone);
        $public = Schema::publicProduct($this->profile('product', ['brochure_description' => 'full']));
        [$item] = $builder->build('product', [$product], $public, 6)['items'];
        self::assertSame('Étagère en chêne', $item['name']);
        self::assertSame('RESAMPLED_IMAGE', $item['image']);
        self::assertSame("Chêne & laiton\nProfondeur : 20 cm", $item['brochure_text']);
        self::assertSame('', $item['price']);
    }

    public function testEscapingAndColumnVisibilityInBrochureHtml(): void
    {
        $pdf = $this->getMockBuilder(Mpdf::class)->disableOriginalConstructor()
            ->onlyMethods(['AddPage', 'WriteHTML'])->getMock();
        $pdf->pgwidth = 180;
        $pdf->PageBreakTrigger = 276;
        $pdf->tMargin = 15;
        $pdf->expects(self::exactly(2))->method('AddPage');
        $pages = [];
        $pdf->expects(self::exactly(2))->method('WriteHTML')->willReturnCallback(
            static function (string $html) use (&$pages): void {
                $pages[] = $html;
            }
        );
        $public = Schema::publicProduct($this->profile('product', [
            'title' => 'Handbook for {{store}}',
            'brand' => 'Oak & Pine',
            'address' => "8 Main Street\nSuite A",
            'columns' => ['sku', 'price', 'barcode'],
            'column_style' => ['sku' => ['label' => 'Product <code>']],
            'data_fields' => [['source' => 'product', 'code' => 'material', 'label' => '', 'slot' => 'column']]
        ]));
        Brochure::paint($pdf, $public, ['store' => 'Main <Store>', 'items' => [[
            'name' => '<script>Oak</script>',
            'sku' => 'OAK-1',
            'price' => 'HIDDEN_PRICE',
            'brochure_text' => 'Size & fit <large>',
            'image' => 'https://example.invalid/image.png',
            'field_values' => ['product.material' => ['label' => 'Material', 'value' => 'Wood & brass']]
        ]]]);
        self::assertStringContainsString('Handbook for Main &lt;Store&gt;', $pages[0]);
        self::assertStringContainsString('Oak &amp; Pine', $pages[0]);
        self::assertStringContainsString('8 Main Street<br>', $pages[0]);
        self::assertStringNotContainsString('1 product', $pages[0]);
        self::assertStringContainsString('&lt;script&gt;Oak&lt;/script&gt;', $pages[1]);
        self::assertStringContainsString('Product &lt;code&gt;', $pages[1]);
        self::assertStringContainsString('Size &amp; fit &lt;large&gt;', $pages[1]);
        self::assertStringContainsString('Wood &amp; brass', $pages[1]);
        self::assertStringContainsString('<barcode code="OAK-1"', $pages[1]);
        self::assertStringNotContainsString('HIDDEN_PRICE', $pages[1]);
        self::assertStringNotContainsString('<img', $pages[1]);
    }

    public function testLandscapeCatalogStartsEachProductOnItsOwnPage(): void
    {
        $options = [
            'tempDir' => sys_get_temp_dir(), 'format' => [140, 180], 'orientation' => 'L',
            'margin_left' => 12, 'margin_right' => 12, 'margin_top' => 12, 'margin_bottom' => 18
        ];
        $pdf = new Mpdf($options);
        Brochure::paint($pdf, $this->profile('catalog', [
            'title' => 'Product catalog', 'columns' => ['name', 'sku', 'barcode']
        ]), [
            'items' => [
                ['name' => 'Oak shelf', 'sku' => 'OAK-1', 'brochure_text' => "Oak and brass\nTwo shelves"],
                ['name' => 'Beech stool', 'sku' => 'BEECH-1', 'brochure_text' => 'Three legs']
            ]
        ]);
        $reader = new Mpdf($options);
        $bytes = $pdf->Output('', 'S');
        self::assertSame(3, $reader->setSourceFile(StreamReader::createByString($bytes)));
        for ($number = 1; $number <= 3; ++$number) {
            $size = $reader->getTemplateSize($reader->importPage($number));
            self::assertEqualsWithDelta(180, $size['width'], 0.02);
            self::assertEqualsWithDelta(140, $size['height'], 0.02);
        }
    }

    public function testPortraitProductEmbedsItsImageWhenCoverIsDisabled(): void
    {
        $image = imagecreatetruecolor(40, 20);
        ob_start();
        try {
            imagepng($image);
            $source = 'data:image/png;base64,' . base64_encode((string)ob_get_contents());
        } finally {
            ob_end_clean();
        }
        $pdf = new Mpdf(['tempDir' => sys_get_temp_dir(), 'format' => 'A5']);
        Brochure::paint($pdf, $this->profile('product', ['brochure_cover' => false]), ['items' => [[
            'name' => 'Beech stool',
            'sku' => 'BEECH-1',
            'image' => $source,
            'brochure_text' => 'Solid beech'
        ]]]);
        self::assertSame(1, $pdf->page);
        self::assertCount(1, $pdf->images);
        self::assertStringStartsWith('%PDF-', $pdf->Output('', 'S'));
    }

    public function testLinkedContentsAndCompactProductsUseTheFinalPages(): void
    {
        $pdf = new Mpdf(['tempDir' => sys_get_temp_dir(), 'format' => 'A4']);
        $profile = $this->profile('catalog', [
            'brochure_contents' => true, 'brochure_products_per_page' => 2, 'brochure_product_qr' => true,
            'brochure_comparison' => true, 'columns' => ['name', 'sku'],
            'data_fields' => [['source' => 'product', 'code' => 'finish', 'slot' => 'column']]
        ]);
        $items = [];
        foreach (['Évarin & <img src="file:///unavailable">', 'Rimér', 'Zařena'] as $index => $name) {
            $items[] = ['name' => $name, 'sku' => 'TEST-' . $index, 'product_url' => 'https://example.test/' . $index,
                'brochure_text' => 'Synthetic product details', 'field_values' => [
                    'product.finish' => ['label' => 'Finish', 'value' => (string)$index]
                ]];
        }
        Brochure::paint($pdf, $profile, ['items' => $items]);
        $reader = new Mpdf(['tempDir' => sys_get_temp_dir()]);
        $bytes = $pdf->Output('', 'S');
        self::assertSame(5, $reader->setSourceFile(StreamReader::createByString($bytes)));
        self::assertCount(5, \Zend_Pdf::parse($bytes)->pages);
        self::assertSame([3, 3, 4, 5], array_column(array_slice($pdf->links, 0, 4), 0));
        self::assertStringContainsString('https://example.test/0', $bytes);
        self::assertStringContainsString('https://example.test/2', $bytes);
        self::assertCount(0, $pdf->images);
    }

    public function testPrivatePricingUsesExplicitCustomerGroupAndRestoresTheProduct(): void
    {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()
            ->onlyMethods(['getTierPrice', 'getTypeId'])->getMock();
        $product->method('getTypeId')->willReturn('simple');
        $product->setData('final_price', '40.55');
        $product->setData('customer_group_id', 1);
        $product->expects(self::once())->method('getTierPrice')->with(20)->willReturnCallback(function () use ($product) {
            self::assertSame(5, $product->getData('customer_group_id'));
            return '32.99';
        });
        self::assertSame(32.99, (new CatalogPricing(5, 20))->unitPrice($product));
        self::assertSame(1, $product->getData('customer_group_id'));
    }

    public function testGalleryEmbedsAtMostThreeSupplementalLocalImages(): void
    {
        $photos = [];
        foreach ([26, 55, 87, 105, 129] as $red) {
            $image = imagecreatetruecolor(24, 20);
            imagefill($image, 0, 0, imagecolorallocate($image, $red, 100, 50));
            ob_start();
            try {
                imagepng($image);
                $photos[] = 'data:image/png;base64,' . base64_encode((string)ob_get_contents());
            } finally {
                ob_end_clean();
            }
        }
        $profile = $this->profile('product', ['brochure_cover' => false, 'brochure_gallery' => true]);
        $pdf = new Mpdf(['tempDir' => sys_get_temp_dir(), 'format' => 'A5']);
        Brochure::paint($pdf, $profile, ['items' => [[
            'name' => 'Rövenik', 'sku' => 'G-100', 'image' => array_shift($photos), 'gallery' => $photos
        ]]]);
        self::assertSame(1, $pdf->page);
        self::assertCount(4, $pdf->images);
    }
}
