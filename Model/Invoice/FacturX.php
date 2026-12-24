<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Invoice;

use Mpdf\Mpdf;

final class FacturX
{
    private const NS = 'urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#';
    private const PROPERTIES = [
        'DocumentType' => ['INVOICE', 'Type of the hybrid document'],
        'DocumentFileName' => ['factur-x.xml', 'Name of the embedded XML document'],
        'Version' => ['1.0', 'Factur-X schema version'],
        'ConformanceLevel' => ['EN 16931', 'Invoice conformance level']
    ];

    public static function attach(Mpdf $pdf, string $xml): void
    {
        $pdf->SetAssociatedFiles([[
            'name' => self::PROPERTIES['DocumentFileName'][0], 'mime' => 'text/xml',
            'description' => 'Factur-X EN 16931 XML', 'AFRelationship' => 'Alternative', 'content' => $xml
        ]]);
        $properties = $values = '';
        foreach (self::PROPERTIES as $key => [$value, $description]) {
            $values .= '<fx:' . $key . '>' . $value . '</fx:' . $key . '>';
            $properties .= '<rdf:li rdf:parseType="Resource"><pdfaProperty:name>' . $key . '</pdfaProperty:name>'
                . '<pdfaProperty:valueType>Text</pdfaProperty:valueType><pdfaProperty:category>external</pdfaProperty:category>'
                . '<pdfaProperty:description>' . $description . '</pdfaProperty:description></rdf:li>';
        }
        $pdf->SetAdditionalXmpRdf(
            '<rdf:Description rdf:about="" xmlns:fx="' . self::NS . '">' . $values . '</rdf:Description>'
            . '<rdf:Description rdf:about="" xmlns:pdfaExtension="http://www.aiim.org/pdfa/ns/extension/" '
            . 'xmlns:pdfaSchema="http://www.aiim.org/pdfa/ns/schema#" xmlns:pdfaProperty="http://www.aiim.org/pdfa/ns/property#">'
            . '<pdfaExtension:schemas><rdf:Bag><rdf:li rdf:parseType="Resource">'
            . '<pdfaSchema:schema>Factur-X PDF/A Extension Schema</pdfaSchema:schema>'
            . '<pdfaSchema:namespaceURI>' . self::NS . '</pdfaSchema:namespaceURI><pdfaSchema:prefix>fx</pdfaSchema:prefix>'
            . '<pdfaSchema:property><rdf:Seq>' . $properties . '</rdf:Seq></pdfaSchema:property>'
            . '</rdf:li></rdf:Bag></pdfaExtension:schemas></rdf:Description>'
        );
    }
}
