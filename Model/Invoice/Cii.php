<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Invoice;

use Magento\Framework\Exception\LocalizedException;
use XMLWriter;

/** UN/CEFACT Cross Industry Invoice, EN 16931 and XRechnung 3.0. */
final class Cii
{
    private const BASE = 'urn:un:unece:uncefact:data:standard:';
    private const EN = 'urn:cen.eu:en16931:2017';
    private const XR = '#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0';

    public function write(array $data, bool $xrechnung): string
    {
        Rules::check($data, $xrechnung);
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('rsm:CrossIndustryInvoice');
        $xml->writeAttribute('xmlns:rsm', self::BASE . 'CrossIndustryInvoice:100');
        $xml->writeAttribute('xmlns:ram', self::BASE . 'ReusableAggregateBusinessInformationEntity:100');
        $xml->writeAttribute('xmlns:udt', self::BASE . 'UnqualifiedDataType:100');
        $credit = ($data['type'] ?? 'invoice') === 'creditmemo';
        if ($credit) {
            $xml->writeAttribute('xmlns:qdt', self::BASE . 'QualifiedDataType:100');
        }
        $xml->startElement('rsm:ExchangedDocumentContext');
        $this->nested($xml, 'BusinessProcessSpecifiedDocumentContextParameter', 'ID',
            'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0');
        $this->nested($xml, 'GuidelineSpecifiedDocumentContextParameter', 'ID', self::EN . ($xrechnung ? self::XR : ''));
        $xml->endElement();
        $xml->startElement('rsm:ExchangedDocument');
        $xml->writeElement('ram:ID', $data['number']);
        $xml->writeElement('ram:TypeCode', $credit ? '381' : '380');
        $this->date($xml, 'IssueDateTime', $data['date']);
        $xml->endElement();

        $xml->startElement('rsm:SupplyChainTradeTransaction');
        foreach ($data['lines'] as $line) {
            $this->line($xml, $line);
        }
        $xml->startElement('ram:ApplicableHeaderTradeAgreement');
        if ($data['buyer_reference'] !== '') {
            $xml->writeElement('ram:BuyerReference', $data['buyer_reference']);
        }
        $this->party($xml, $data['seller'], true);
        $this->party($xml, $data['buyer'], false);
        if ($data['order_number'] !== '') {
            $this->nested($xml, 'SellerOrderReferencedDocument', 'IssuerAssignedID', $data['order_number']);
        }
        $xml->endElement();
        $xml->startElement('ram:ApplicableHeaderTradeDelivery');
        if ($data['service_date'] !== '') {
            $xml->startElement('ram:ActualDeliverySupplyChainEvent');
            $this->date($xml, 'OccurrenceDateTime', $data['service_date']);
            $xml->endElement();
        }
        $xml->endElement();
        $this->settlement($xml, $data, $credit);
        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();
        $bytes = $xml->outputMemory();
        if (strlen($bytes) > 4000000) {
            throw new LocalizedException(__('The invoice XML exceeds the export size limit.'));
        }
        return $bytes;
    }

    private function nested(XMLWriter $xml, string $parent, string $field, string $value, array $attributes = []): void
    {
        $xml->startElement('ram:' . $parent);
        $xml->startElement('ram:' . $field);
        foreach ($attributes as $key => $attribute) {
            $xml->writeAttribute($key, $attribute);
        }
        $xml->text($value);
        $xml->endElement();
        $xml->endElement();
    }

    private function date(XMLWriter $xml, string $name, string $date, string $namespace = 'udt'): void
    {
        $xml->startElement('ram:' . $name);
        $xml->startElement($namespace . ':DateTimeString');
        $xml->writeAttribute('format', '102');
        $xml->text(str_replace('-', '', $date));
        $xml->endElement();
        $xml->endElement();
    }

    private function line(XMLWriter $xml, array $line): void
    {
        $xml->startElement('ram:IncludedSupplyChainTradeLineItem');
        $this->nested($xml, 'AssociatedDocumentLineDocument', 'LineID', (string)$line['id']);
        $xml->startElement('ram:SpecifiedTradeProduct');
        if ($line['sku'] !== '') {
            $xml->writeElement('ram:SellerAssignedID', $line['sku']);
        }
        $xml->writeElement('ram:Name', $line['name']);
        $xml->endElement();
        $xml->startElement('ram:SpecifiedLineTradeAgreement');
        $this->nested($xml, 'NetPriceProductTradePrice', 'ChargeAmount', $line['price']);
        $xml->endElement();
        $this->nested($xml, 'SpecifiedLineTradeDelivery', 'BilledQuantity', $line['qty'], ['unitCode' => $line['unit']]);
        $xml->startElement('ram:SpecifiedLineTradeSettlement');
        $this->tax($xml, $line, false);
        $this->nested($xml, 'SpecifiedTradeSettlementLineMonetarySummation', 'LineTotalAmount', $line['net']);
        $xml->endElement();
        $xml->endElement();
    }

    private function party(XMLWriter $xml, array $party, bool $seller): void
    {
        $xml->startElement($seller ? 'ram:SellerTradeParty' : 'ram:BuyerTradeParty');
        $xml->writeElement('ram:Name', $party['name']);
        if ($seller) {
            $xml->startElement('ram:DefinedTradeContact');
            $xml->writeElement('ram:PersonName', $party['contact']);
            $this->nested($xml, 'TelephoneUniversalCommunication', 'CompleteNumber', $party['phone']);
            $this->nested($xml, 'EmailURIUniversalCommunication', 'URIID', $party['email']);
            $xml->endElement();
        }
        $xml->startElement('ram:PostalTradeAddress');
        $xml->writeElement('ram:PostcodeCode', $party['postcode']);
        $xml->writeElement('ram:LineOne', $party['street']);
        $xml->writeElement('ram:CityName', $party['city']);
        $xml->writeElement('ram:CountryID', $party['country']);
        $xml->endElement();
        if (!$seller && isset($party['gln'])) {
            $this->nested($xml, 'URIUniversalCommunication', 'URIID', $party['gln'], ['schemeID' => '0088']);
        } elseif ($party['email'] !== '') {
            $this->nested($xml, 'URIUniversalCommunication', 'URIID', $party['email'], ['schemeID' => 'EM']);
        }
        if ($party['vat_id'] !== '') {
            $this->nested($xml, 'SpecifiedTaxRegistration', 'ID', $party['vat_id'], ['schemeID' => 'VA']);
        }
        $xml->endElement();
    }

    private function tax(XMLWriter $xml, array $tax, bool $summary): void
    {
        $xml->startElement('ram:ApplicableTradeTax');
        if ($summary) {
            $xml->writeElement('ram:CalculatedAmount', $tax['tax']);
        }
        $xml->writeElement('ram:TypeCode', 'VAT');
        if ($summary) {
            if ($tax['reason'] !== '') {
                $xml->writeElement('ram:ExemptionReason', $tax['reason']);
            }
            $xml->writeElement('ram:BasisAmount', $tax['net']);
        }
        $xml->writeElement('ram:CategoryCode', $tax['category']);
        $xml->writeElement('ram:RateApplicablePercent', $tax['rate']);
        $xml->endElement();
    }

    private function settlement(XMLWriter $xml, array $data, bool $credit): void
    {
        $xml->startElement('ram:ApplicableHeaderTradeSettlement');
        if (!$credit) {
            $xml->writeElement('ram:PaymentReference', $data['number']);
        }
        $xml->writeElement('ram:InvoiceCurrencyCode', $data['currency']);
        $xml->startElement('ram:SpecifiedTradeSettlementPaymentMeans');
        // The saved credit memo records settlement, which can include a manual refund without a known instrument.
        $xml->writeElement('ram:TypeCode', $credit ? '1' : $data['payment_code']);
        if (!$credit && $data['payment_code'] === '48') {
            $this->nested($xml, 'ApplicableTradeSettlementFinancialCard', 'ID', $data['card_last4']);
        }
        if (!$credit && in_array($data['payment_code'], ['30', '58'], true)) {
            $this->nested($xml, 'PayeePartyCreditorFinancialAccount', 'IBANID', $data['iban']);
        }
        $xml->endElement();
        foreach ($data['taxes'] as $tax) {
            $this->tax($xml, $tax, true);
        }
        if (isset($data['period_start'], $data['period_end'])) {
            $xml->startElement('ram:BillingSpecifiedPeriod');
            $this->date($xml, 'StartDateTime', $data['period_start']);
            $this->date($xml, 'EndDateTime', $data['period_end']);
            $xml->endElement();
        }
        if ($data['due'] !== '0.00') {
            $xml->startElement('ram:SpecifiedTradePaymentTerms');
            $this->date($xml, 'DueDateDateTime', $data['due_date']);
            $xml->endElement();
        }
        $xml->startElement('ram:SpecifiedTradeSettlementHeaderMonetarySummation');
        $xml->writeElement('ram:LineTotalAmount', $data['net']);
        $xml->writeElement('ram:TaxBasisTotalAmount', $data['net']);
        $xml->startElement('ram:TaxTotalAmount');
        $xml->writeAttribute('currencyID', $data['currency']);
        $xml->text($data['tax']);
        $xml->endElement();
        $xml->writeElement('ram:GrandTotalAmount', $data['gross']);
        if ($data['paid'] !== '0.00') {
            $xml->writeElement('ram:TotalPrepaidAmount', $data['paid']);
        }
        $xml->writeElement('ram:DuePayableAmount', $data['due']);
        $xml->endElement();
        if ($credit) {
            $xml->startElement('ram:InvoiceReferencedDocument');
            $xml->writeElement('ram:IssuerAssignedID', $data['original_number']);
            $this->date($xml, 'FormattedIssueDateTime', $data['original_date'], 'qdt');
            $xml->endElement();
        }
        $xml->endElement();
    }
}
