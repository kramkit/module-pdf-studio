<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use DOMDocument;
use DOMXPath;
use KramKit\PdfStudio\Model\Invoice\Cii;
use KramKit\PdfStudio\Model\Invoice\Example;
use KramKit\PdfStudio\Model\Invoice\Presentation;
use KramKit\PdfStudio\Model\Layout\Markup;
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

final class CreditNoteTest extends TestCase
{
    public function testCreditTypeAndReferenceInBothCiiProfiles(): void
    {
        $data = Example::data('creditmemo');
        $data['number'] = 'CM <123>';
        $data['original_number'] = 'INV & 783';
        $data['payment_code'] = '30';
        $data['iban'] = 'FR1420041010050500013M02606';

        foreach ([false, true] as $xrechnung) {
            $xml = (new Cii())->write($data, $xrechnung);
            $dom = new DOMDocument();
            self::assertTrue($dom->loadXML($xml, LIBXML_NONET));
            $path = new DOMXPath($dom);
            foreach (['rsm', 'ram', 'qdt'] as $prefix) {
                $path->registerNamespace($prefix, $dom->documentElement->lookupNamespaceURI($prefix));
            }
            $value = static fn(string $query): string => $path->evaluate('string(' . $query . ')');
            self::assertSame('381', $value('//rsm:ExchangedDocument/ram:TypeCode'));
            self::assertSame($data['number'], $value('//rsm:ExchangedDocument/ram:ID'));
            self::assertSame($data['original_number'], $value('//ram:InvoiceReferencedDocument/ram:IssuerAssignedID'));
            self::assertSame('20260512', $value('//ram:InvoiceReferencedDocument//qdt:DateTimeString[@format="102"]'));
            self::assertSame('28.80', $value('//ram:GrandTotalAmount'));
            self::assertSame('28.80', $value('//ram:TotalPrepaidAmount'));
            self::assertSame('0.00', $value('//ram:DuePayableAmount'));
            self::assertSame('1', $value('//ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode'));
            self::assertStringNotContainsString('PayeePartyCreditorFinancialAccount', $xml);
            self::assertStringNotContainsString('DueDateDateTime', $xml);
        }
    }

    public function testVisibleCreditNotePreservesTheOriginalInvoiceReferenceAndRefundTotals(): void
    {
        $profile = (new Schema())->defaults('creditmemo');
        $profile['show_billing'] = $profile['show_payment'] = $profile['show_totals'] = false;
        $profile['sections'][1]['condition'] = 'has_tracking';
        $profile['title'] = 'Invoice';
        $data = Example::data('creditmemo');
        unset($data['sample']);
        $html = (new Markup(new Tokens()))->body(...Presentation::sheet($profile, $data, ''));
        foreach (['Credit note', 'DEMO-1000482', '2026-05-12', 'Amount refunded', 'EUR 28.80', 'EUR 0.00'] as $value) {
            self::assertStringContainsString($value, $html);
        }
        self::assertStringNotContainsString('IBAN', $html);
    }

    public static function invalidCredit(): array
    {
        return [
            'missing original reference' => [['original_number' => ''], 'original invoice'],
            'invalid original invoice date' => [['original_date' => '2026-02-31'], 'original invoice'],
            'credit predates invoice' => [['original_date' => '2026-05-20'], 'original invoice'],
            'outstanding balance' => [['due' => '28.80'], 'zero payable'],
            'negative total' => [['gross' => '-28.80', 'paid' => '-28.80'], 'positive refunded amount']
        ];
    }

    #[DataProvider('invalidCredit')]
    public function testCreditValidationRejectsInvalidRefunds(array $changes, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        (new Cii())->write(array_replace(Example::data('creditmemo'), $changes), true);
    }
}
