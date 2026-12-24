<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Layout\Markup;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ColumnStyleTest extends TestCase
{
    private function profile(): array
    {
        return [
            'type' => 'invoice',
            'columns' => ['name', 'price'],
            'tax_display' => 'both',
            'data_fields' => [
                ['source' => 'item', 'code' => 'weight', 'slot' => 'column', 'before' => 'price', 'label' => 'Weight'],
                ['source' => 'order', 'code' => 'status', 'slot' => 'details']
            ],
            'column_style' => [
                'name' => ['label' => '  Pièce 千  ', 'width' => '30'],
                'field.item.weight' => ['label' => 'Mass & <size>', 'width' => 20, 'align' => 'center'],
                'price' => ['width' => 25],
                'price_incl' => ['label' => '0']
            ]
        ];
    }

    public function testProfileRoundTripsEffectiveStylesAndEmptyMaps(): void
    {
        $schema = new Schema();
        $profile = $schema->validate($this->profile());
        self::assertSame([
            'name' => ['label' => 'Pièce 千', 'width' => 30],
            'field.item.weight' => ['label' => 'Mass & <size>', 'width' => 20, 'align' => 'center'],
            'price' => ['label' => '', 'width' => 25],
            'price_incl' => ['label' => '0']
        ], $profile['column_style']);
        self::assertSame($profile, $schema->decode(json_encode($profile, JSON_THROW_ON_ERROR)));
        self::assertSame([], $schema->decode('{"type":"invoice","column_style":{}}')['column_style']);
        self::assertSame([], $schema->decode('{"type":"invoice"}')['column_style']);
    }

    public function testMarkupRendersEscapedHeadingsNumericalWidthsAndFallbacks(): void
    {
        $profile = (new Schema())->validate($this->profile());
        $sample = (new Sample())->data('invoice');
        $sample['items'][0]['field_values']['item.weight'] = ['label' => 'Weight', 'value' => '2 kg'];
        $markup = new Markup(new Tokens());
        $html = $markup->body($profile, $sample);
        self::assertStringContainsString(
            '<th align="left" width="30%">Pièce 千</th><th align="center" width="20%">Mass &amp; &lt;size&gt;</th>'
            . '<th align="right" width="25%">Unit price excl. tax</th><th align="right">0</th>',
            $html
        );
        self::assertStringContainsString('<td align="center">2 kg</td>', $html);
        $hybrid = $markup->body($profile, $sample + ['issuer' => 'Issuer']);
        self::assertStringContainsString('<th align="left">Product</th><th align="right">Unit price</th>', $hybrid);
        self::assertStringNotContainsString('Mass &amp; &lt;size&gt;', $hybrid);
    }

    public static function invalidStyles(): array
    {
        return [
            'array list' => [[['width' => 20]]],
            'null map' => [null],
            'unknown column' => [['unknown' => ['label' => 'Other']]],
            'unselected column' => [['sku' => ['label' => 'SKU']]],
            'non-column field' => [['field.order.status' => ['width' => 10]]],
            'unselected field' => [['field.item.qty_ordered' => ['width' => 10]]],
            'extra property' => [['name' => ['style' => 'width:20%']]],
            'non-string heading' => [['name' => ['label' => 3]]],
            'multiline heading' => [['name' => ['label' => "Item\nname"]]],
            'overlong heading' => [['name' => ['label' => str_repeat('ñ', 101)]]],
            'invalid alignment' => [['name' => ['align' => 'justify']]],
            'null width' => [['name' => ['width' => null]]],
            'zero width' => [['name' => ['width' => 0]]],
            'boolean width' => [['name' => ['width' => true]]],
            'fractional width' => [['name' => ['width' => 33.3]]],
            'overlarge width' => [['name' => ['width' => 101]]],
            'CSS width' => [['name' => ['width' => '50%; color:red']]],
            'no room for automatic columns' => [['name' => ['width' => 98]]],
            'underspecified total' => [[
                'name' => ['width' => 30], 'price' => ['width' => 20], 'price_incl' => ['width' => 30],
                'field.item.weight' => ['width' => 19]
            ]]
        ];
    }

    #[DataProvider('invalidStyles')]
    public function testInvalidColumnStyleIsRejected(mixed $style): void
    {
        $this->expectException(LocalizedException::class);
        (new Schema())->validate(array_replace($this->profile(), ['column_style' => $style]));
    }
}
