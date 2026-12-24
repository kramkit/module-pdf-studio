<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use DOMDocument;
use DOMXPath;
use KramKit\PdfStudio\Model\Invoice\Cii;
use KramKit\PdfStudio\Model\Invoice\Example;
use KramKit\PdfStudio\Model\Invoice\Preflight;
use KramKit\PdfStudio\Model\Invoice\Presentation;
use KramKit\PdfStudio\Model\Layout\Markup;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\PdfStudio\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__, 2) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
}, true, true);
require_once dirname((new \ReflectionClass(\Magento\Framework\Phrase::class))->getFileName()) . '/Phrase/__.php';

final class ElectronicInvoiceTest extends TestCase
{
    public function testCiiContainsOneReferenceAndEscapedTradeData(): void
    {
        $data = Example::data();
        $data['lines'][0]['name'] = 'Cotton & <linen> · São Paulo';
        $data['buyer_reference'] = 'PO & DE <12>';
        $xml = (new Cii())->write($data, true);
        $dom = new DOMDocument();
        self::assertTrue($dom->loadXML($xml, LIBXML_NONET));
        $path = new DOMXPath($dom);
        $path->registerNamespace('ram', $dom->documentElement->lookupNamespaceURI('ram'));
        self::assertSame($data['buyer_reference'], $path->evaluate('string(//ram:BuyerReference)'));
        self::assertSame($data['lines'][0]['name'], $path->evaluate('string(//ram:SpecifiedTradeProduct/ram:Name)'));
        self::assertSame(3, $path->query('//ram:IncludedSupplyChainTradeLineItem')->length);
        self::assertSame(2, $path->query('//ram:URIUniversalCommunication/ram:URIID[@schemeID="EM"]')->length);
        self::assertSame('91.20', $path->evaluate('string(//ram:DuePayableAmount)'));
        self::assertSame('EUR', $path->evaluate('string(//ram:TaxTotalAmount/@currencyID)'));
        self::assertSame('20260511', $path->evaluate('normalize-space(//ram:OccurrenceDateTime)'));
        self::assertStringContainsString('xrechnung_3.0', $xml);
        self::assertStringNotContainsString('xrechnung_3.0', (new Cii())->write($data, false));
    }

    public function testPaidCardIncludesOnlyLastFourAndOmitsBankAndDueDate(): void
    {
        $data = Example::data();
        $data['paid'] = $data['gross'];
        $data['due'] = '0.00';
        $data['payment_code'] = '48';
        $data['card_last4'] = '0024';
        $xml = (new Cii())->write($data, true);
        self::assertStringContainsString('ApplicableTradeSettlementFinancialCard', $xml);
        self::assertStringContainsString('<ram:ID>0024</ram:ID>', $xml);
        self::assertStringContainsString('TotalPrepaidAmount>91.20<', $xml);
        self::assertStringContainsString('DuePayableAmount>0.00<', $xml);
        self::assertStringNotContainsString('DueDateDateTime', $xml);
        self::assertStringNotContainsString($data['iban'], $xml);
    }

    public function testPreflightDoesNotExposePartyOrAccountDetails(): void
    {
        $data = Example::data();
        $data['service_date'] = $data['buyer_reference'] = '';
        $check = Preflight::report($data, ['facturx', 'xrechnung']);
        self::assertSame(['ready', 'off', 'review'], array_column($check['checks'], 'status'));
        self::assertSame('91.20', $check['amounts'][4]['value']);
        self::assertNotEmpty($check['warning']);
        self::assertStringContainsString('BT-10', $check['checks'][2]['message']);
        $encoded = json_encode($check, JSON_THROW_ON_ERROR);
        foreach ([$data['seller']['email'], $data['iban'], $data['buyer']['email']] as $value) {
            self::assertStringNotContainsString($value, $encoded);
        }
        self::assertStringNotContainsString('BuyerReference', (new Cii())->write($data, false));
    }

    public function testFacturXMatchesTheXmlAndProtectsRequiredFields(): void
    {
        $schema = new Schema();
        $profile = $schema->defaults('invoice');
        $profile['show_billing'] = $profile['show_payment'] = $profile['show_totals'] = false;
        $profile['sections'][1]['condition'] = 'has_tracking';
        $profile['watermark'] = 'COPY';
        $profile['columns'] = ['sku'];
        $data = Example::data();
        $sheet = Presentation::sheet($profile, $data, '');
        $tokens = new Tokens();
        $markup = new Markup($tokens);
        $html = $markup->body(...$sheet);
        foreach (['Zoë Müller', $data['seller']['vat_id'], $data['iban'], 'S 20%', 'EUR 91.20'] as $value) {
            self::assertStringContainsString($value, $html);
        }
        self::assertStringContainsString('COPY', $markup->footer(...$sheet));
        $xml = (new Cii())->write($data, false);
        $pdf = (new Renderer($schema, $markup, $tokens))->render([$sheet], $xml);
        self::assertStringContainsString('/AFRelationship /Alternative', $pdf);
        self::assertStringContainsString('<pdfaid:part>3</pdfaid:part>', $pdf);
        self::assertStringContainsString('<fx:DocumentFileName>factur-x.xml</fx:DocumentFileName>', $pdf);
        self::assertStringContainsString('<fx:ConformanceLevel>EN 16931</fx:ConformanceLevel>', $pdf);
        self::assertSame(1, substr_count($pdf, '/Type /EmbeddedFile'));
        self::assertStringContainsString(gzcompress($xml), $pdf);
        $this->expectException(LocalizedException::class);
        (new Renderer($schema, $markup, $tokens))->render([$sheet, $sheet], $xml);
    }

    public static function invalidData(): array
    {
        return [
            'missing buyer reference' => [['buyer_reference' => ''], 'BT-10'],
            'missing contact' => [['seller' => ['phone' => '']], 'telephone'],
            'invalid VAT identifier' => [['seller' => ['vat_id' => '123']], 'VAT ID'],
            'invalid buyer country' => [['buyer' => ['country' => 'ZZ']], 'country'],
            'invalid endpoint' => [['buyer' => ['email' => '']], 'electronic address'],
            'unknown method' => [['payment_code' => '00'], 'payment method'],
            'wrong check digits' => [['iban' => 'FR0020041010050500013M02606'], 'IBAN'],
            'invalid XML text' => [['number' => "a\x00b"], 'XML characters'],
            'invalid card data' => [['payment_code' => '48', 'card_last4' => '12345'], 'last four'],
            'unsupported SEPA currency' => [['payment_code' => '58', 'currency' => 'USD'], 'EUR'],
            'no lines' => [['lines' => false], 'invoice lines']
        ];
    }

    #[DataProvider('invalidData')]
    public function testInvalidFieldsBlockExport(array $changes, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        (new Cii())->write(array_replace_recursive(Example::data(), $changes), true);
    }
}
