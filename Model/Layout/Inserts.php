<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use Magento\Framework\Exception\LocalizedException;
use Mpdf\Mpdf;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNull;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfType;
use setasign\Fpdi\PdfReader\PageBoundaries;
use setasign\Fpdi\PdfReader\PdfReader;

final class Inserts
{
    public const DEFAULTS = ['insert_pdf' => '', 'insert_name' => '', 'insert_position' => 'append'];
    private const MAX_PAGES = 10;
    private const MAX_CONTENT_BYTES = 8388608;
    private const MAX_PAGE_STREAMS = 64;
    private const MAX_RESOURCE_OBJECTS = 2048;
    private const MAX_RESOURCE_DEPTH = 32;

    public static function validate(array $profile): array
    {
        $insert = array_intersect_key($profile, self::DEFAULTS) + self::DEFAULTS;
        if (!is_string($insert['insert_pdf']) || !is_string($insert['insert_name']) || mb_strlen($insert['insert_name']) > 120
            || preg_match('~[\p{Cc}/\\\\<>]~u', $insert['insert_name']) !== 0
            || !in_array($insert['insert_position'], ['prepend', 'append'], true)) {
            throw new LocalizedException(__('Check the PDF insert settings.'));
        }
        if ($insert['insert_pdf'] === '') {
            return self::DEFAULTS;
        }
        self::review($insert);
        return $insert;
    }

    private static function bytes(mixed $value): string
    {
        $bytes = Background::staticPdf(
            $value,
            __('Select an intact PDF 1.x insert up to 512 KiB.'),
            __('Use a flattened PDF insert without links, forms, attachments or interactive actions.')
        );
        $names = preg_replace_callback('/#([0-9a-f]{2})/i', static fn($match) => chr(hexdec($match[1])), $bytes);
        if (preg_match('~/(?:FFilter|FDecodeParms|Ref|OPI|PS|UserUnit)\b~i', $names)) {
            throw new LocalizedException(__('Use a self-contained PDF insert with standard page units.'));
        }
        return $bytes;
    }

    public static function review(array $profile): array
    {
        $value = $profile['insert_pdf'] ?? '';
        if ($value === '') {
            return [];
        }
        $bytes = self::bytes($value);
        try {
            $parser = new PdfParser(StreamReader::createByString($bytes));
            $reader = new PdfReader($parser);
            $count = $reader->getPageCount();
            if ($count < 1 || $count > self::MAX_PAGES) {
                throw new LocalizedException(__('Use a PDF insert with one to ten pages.'));
            }
            $pages = [];
            $remaining = self::MAX_CONTENT_BYTES;
            $resources = [];
            for ($n = 1; $n <= $count; $n++) {
                $page = $reader->getPage($n);
                $size = $page->getWidthAndHeight();
                if (!$size || !is_finite($size[0]) || !is_finite($size[1]) || min($size) < 10 || max($size) > 4000
                    || $page->getRotation() % 90 !== 0) {
                    throw new LocalizedException(__('Check the paper size and rotation of the PDF insert.'));
                }
                $contents = PdfDictionary::get($page->getPageDictionary(), 'Contents');
                $remaining -= self::contentSize($parser, $contents, $remaining, strlen($bytes));
                self::checkResources($parser, $page->getAttribute('Resources'), $resources, strlen($bytes), 0);
                $pages[] = [round($size[0] * 25.4 / 72, 1), round($size[1] * 25.4 / 72, 1)];
            }
            return $pages;
        } catch (LocalizedException $error) {
            throw $error;
        } catch (\Throwable) {
            throw new LocalizedException(__('Use a flat, unencrypted PDF with a standard cross-reference table. Try exporting as PDF 1.4.'));
        }
    }

    private static function contentSize(PdfParser $parser, PdfType $contents, int $remaining, int $fileSize): int
    {
        $contents = PdfType::resolve($contents, $parser);
        if ($contents instanceof PdfNull) {
            return 0;
        }
        $streams = $contents instanceof PdfArray ? $contents->value : [$contents];
        if (count($streams) > self::MAX_PAGE_STREAMS) {
            throw new LocalizedException(__('The PDF insert is too complex. Flatten or simplify the PDF.'));
        }
        $size = 0;
        // FPDI expands multiple page streams when combining them. Bound expansion before handing it the file.
        foreach ($streams as $stream) {
            $stream = PdfType::resolve($stream, $parser);
            if (!$stream instanceof PdfStream) {
                throw new LocalizedException(__('Check the page contents of the PDF insert.'));
            }
            self::checkStream($parser, $stream, $fileSize);
            $filters = $stream->getFilters();
            $raw = $stream->getStream();
            if (count($filters) === 1 && $filters[0] instanceof PdfName
                && in_array($filters[0]->value, ['FlateDecode', 'Fl'], true)
                && PdfDictionary::get($stream->value, 'DecodeParms') instanceof PdfNull) {
                $raw = @gzuncompress($raw, max(1, $remaining - $size));
            } elseif ($filters !== []) {
                throw new LocalizedException(__('Use uncompressed or Flate-compressed page contents in the PDF insert.'));
            }
            if ($raw === false || ($size += strlen($raw)) > $remaining) {
                throw new LocalizedException(__('The PDF insert is too complex. Flatten or simplify the PDF.'));
            }
        }
        return $size;
    }

    private static function checkStream(PdfParser $parser, PdfStream $stream, int $fileSize): void
    {
        $length = PdfType::resolve(PdfDictionary::get($stream->value, 'Length'), $parser);
        if (!$length instanceof PdfNumeric || !is_int($length->value) || $length->value < 0
            || $length->value > $fileSize || !(PdfDictionary::get($stream->value, 'F') instanceof PdfNull)) {
            throw new LocalizedException(__('Check that all PDF insert artwork is stored inside the file.'));
        }
    }

    private static function checkResources(
        PdfParser $parser,
        ?PdfType $value,
        array &$seen,
        int $fileSize,
        int $depth
    ): void {
        if ($depth > self::MAX_RESOURCE_DEPTH || count($seen) > self::MAX_RESOURCE_OBJECTS) {
            throw new LocalizedException(__('The PDF insert is too complex. Flatten or simplify the PDF.'));
        }
        if ($value instanceof PdfIndirectObjectReference) {
            if (isset($seen[$value->value])) {
                return;
            }
            $seen[$value->value] = true;
            $value = PdfType::resolve($value, $parser);
        }
        if ($value instanceof PdfStream) {
            self::checkStream($parser, $value, $fileSize);
            $value = $value->value;
        }
        if ($value instanceof PdfDictionary || $value instanceof PdfArray) {
            foreach ($value->value as $item) {
                self::checkResources($parser, $item, $seen, $fileSize, $depth + 1);
            }
        }
    }

    /** Add only page artwork to the composition, using each original visible page size. */
    public static function append(Mpdf $pdf, array $profile): void
    {
        if (($profile['insert_pdf'] ?? '') === '') {
            return;
        }
        $count = $pdf->setSourceFile(StreamReader::createByString(self::bytes($profile['insert_pdf'])));
        for ($n = 1; $n <= $count; $n++) {
            $template = $pdf->importPage($n, PageBoundaries::CROP_BOX, true, false);
            $size = $pdf->getTemplateSize($template);
            $width = $size['width'];
            $height = $size['height'];
            $pdf->AddPageByArray([
                'orientation' => $size['orientation'],
                'sheet-size' => [min($width, $height), max($width, $height)]
            ]);
            $pdf->useTemplate($template, 0, 0, $width, $height);
        }
    }
}
