<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Data\Connections;
use KramKit\PdfStudio\Model\Layout\HealthCheck;
use KramKit\PdfStudio\Model\Layout\Markup;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Layout\Scenarios;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class HealthCheckTest extends TestCase
{
    public function testDiscountIncludesCurrentAmountsInBothTaxModes(): void
    {
        $profile = (new Schema())->validate(['type' => 'invoice', 'tax_display' => 'both', 'tax_breakdown' => true]);
        $sample = $this->sample($profile, 'discount');

        self::assertTrue($sample['has_discount']);
        self::assertSame(['total' => 7600, 'discount' => 1200, 'tax' => 1280, 'total_incl' => 8880, 'grand' => 7680],
            $sample['sample_amounts']);
        self::assertSame(['€76.00', '€88.80', '−€12.00', '€12.80', '€76.80'], array_column($sample['totals'], 'value'));
        self::assertSame('Tax (20%)', $sample['totals'][3]['label']);
    }

    public function testPartialDocumentUsesReducedLinesAndPreservesOrderedQuantity(): void
    {
        $profile = (new Schema())->validate(['type' => 'creditmemo', 'data_fields' => [
            ['source' => 'item', 'code' => 'qty_ordered', 'slot' => 'item'],
            ['source' => 'item', 'code' => 'qty_refunded', 'slot' => 'column']
        ]]);
        $sample = $this->sample($profile, 'partial');

        self::assertCount(2, $sample['items']);
        self::assertSame('1', $sample['items'][0]['qty']);
        self::assertSame('2', $sample['items'][0]['field_values']['item.qty_ordered']['value']);
        self::assertSame('1', $sample['items'][0]['field_values']['item.qty_refunded']['value']);
        self::assertSame('€48.00', $sample['totals'][2]['value']);
        $this->expectException(LocalizedException::class);
        $this->sample((new Schema())->validate(['type' => 'shipment']), 'discount');
    }

    public function testInternationalScenarioUsesCoherentAddressesAndCurrency(): void
    {
        $profile = (new Schema())->validate(['type' => 'invoice', 'tax_display' => 'inclusive', 'data_fields' => [
            ['source' => 'shipping', 'code' => 'country', 'slot' => 'details'],
            ['source' => 'customer', 'code' => 'company', 'slot' => 'details']
        ]]);
        $sample = $this->sample($profile, 'international');

        self::assertStringContainsString('Łucja Nowak', $sample['billing']);
        self::assertStringContainsString('Chemin des Érables', $sample['delivery']);
        self::assertSame('CH', $sample['field_values']['shipping.country']['value']);
        self::assertSame('Atelier Églantine', $sample['field_values']['customer.company']['value']);
        self::assertSame('CHF 91.20', $sample['totals'][0]['value']);
    }

    public function testLargeScenarioRendersAndReportsActualPageCount(): void
    {
        $schema = new Schema();
        $profile = $schema->validate(['type' => 'invoice']);
        $sample = $this->sample($profile, 'large');

        self::assertCount(100, $sample['items']);
        self::assertCount(100, array_unique(array_column($sample['items'], 'sku')));
        self::assertSame(306720, $sample['sample_amounts']['grand']);
        $result = $this->health($schema)->inspect($profile, $sample);
        self::assertGreaterThan(1, $result['pages']);
        self::assertSame('pass', $result['checks'][0]['level']);
        self::assertStringContainsString('100 sample item line(s)', $result['checks'][0]['message']);
        self::assertStringContainsString('210 × 297 mm', $result['checks'][0]['message']);
        self::assertNotContains('fail', array_column($result['checks'], 'level'));
    }

    public function testHealthWarnsOnNarrowColumnsPageSpecificOverlapAndUnavailableFields(): void
    {
        $schema = new Schema();
        $layer = ['x' => 8, 'y' => 20, 'width' => 12, 'height' => 6];
        $profile = $schema->validate([
            'type' => 'invoice', 'show_totals' => false, 'column_style' => ['sku' => ['width' => 4]],
            'columns' => ['name', 'sku', 'attribute', 'price', 'tax'], 'attribute' => 'supplier_cost',
            'layers' => [
                ['name' => 'Dense stamp', 'pages' => 'first', 'text' => "Long explanation\nSecond row"] + $layer,
                ['name' => 'Reference', 'pages' => 'last', 'text' => '{{number}}'] + $layer,
                ['name' => 'Continuation only', 'pages' => 'continuation', 'text' => 'Additional text'] + $layer
            ],
            'data_fields' => [['source' => 'custom_order', 'code' => 'reference_code', 'slot' => 'details']]
        ]);
        $data = $this->sample($profile, 'standard');
        $result = $this->health($schema)->inspect($profile, $data);
        $warnings = implode("\n", array_column(array_filter($result['checks'], static fn(array $check): bool => $check['level'] === 'warn'), 'message'));

        self::assertSame(1, $result['pages']);
        self::assertStringContainsString('fixed-width columns: SKU', $warnings);
        self::assertStringContainsString('“Dense stamp” may clip', $warnings);
        self::assertStringContainsString('Dense stamp / Reference', $warnings);
        self::assertStringNotContainsString('Continuation only', $warnings);
        self::assertStringContainsString('totals block is hidden', $warnings);
        self::assertStringContainsString('outside the allowed document fields', $warnings);
        self::assertStringContainsString('reference_code', $warnings);
    }

    public function testHealthReturnsActionableRenderFailureForTooManyLabels(): void
    {
        $schema = new Schema();
        $profile = $schema->validate(['type' => 'order', 'label_mode' => true, 'label_copies' => 6]);
        $result = $this->health($schema)->inspect($profile, $this->sample($profile, 'large'));

        self::assertSame(0, $result['pages']);
        self::assertSame(['level' => 'fail', 'message' => 'Select 1 to 500 labels.'], $result['checks'][0]);
    }

    private function sample(array $profile, string $scenario): array
    {
        return (new Scenarios(new Sample()))->data($profile, $scenario);
    }

    private function health(Schema $schema): HealthCheck
    {
        $tokens = new Tokens();
        return new HealthCheck(new Renderer($schema, new Markup($tokens), $tokens), $tokens,
            new Connections($this->createStub(ManagerInterface::class)));
    }
}
