<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Archive;

use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfString;
use setasign\Fpdi\PdfParser\Type\PdfType;

final class ElectronicAttachment
{
    public static function xml(string $pdf): string
    {
        try {
            $parser = new PdfParser(StreamReader::createByString($pdf));
            $files = PdfArray::ensure(PdfType::resolve(PdfDictionary::get($parser->getCatalog(), 'AF'), $parser), 1);
            $spec = PdfDictionary::ensure(PdfType::resolve($files->value[0], $parser));
            $name = PdfString::ensure(PdfDictionary::get($spec, 'F'));
            $relation = PdfName::ensure(PdfDictionary::get($spec, 'AFRelationship'));
            if (PdfString::unescape($name->value) !== 'factur-x.xml' || $relation->value !== 'Alternative') {
                throw new \UnexpectedValueException('Unexpected Factur-X attachment.');
            }
            $embedded = PdfDictionary::ensure(PdfType::resolve(PdfDictionary::get($spec, 'EF'), $parser));
            $stream = PdfStream::ensure(PdfType::resolve(PdfDictionary::get($embedded, 'F'), $parser));
            return $stream->getUnfilteredStream();
        } catch (\Throwable) {
            throw new Unavailable(__('The embedded Factur-X XML could not be verified.'));
        }
    }
}
