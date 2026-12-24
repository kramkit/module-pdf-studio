<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Mpdf\Mpdf;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PageBoundaries;
use setasign\Fpdi\PdfReader\PdfReader;

/** Background bytes travel with the revision. No server path or network lookup is accepted. */
final class Background
{
    public const DEFAULTS = [
        'background_pdf' => '', 'background_name' => '', 'background_mode' => 'all', 'background_scale' => 'fit'
    ];
    private const LIMIT = 524288;

    public static function review(array $profile): array
    {
        $p = $profile + self::DEFAULTS;
        if (!is_string($p['background_name']) || mb_strlen($p['background_name']) > 120
            || preg_match('~[\x00-\x1f/\\\\<>]~', $p['background_name'])
            || !in_array($p['background_mode'], ['off', 'first', 'all', 'continuation', 'pair'], true)
            || !in_array($p['background_scale'], ['fit', 'stretch'], true)) {
            throw new LocalizedException(__('Check the PDF background settings.'));
        }
        if ($p['background_pdf'] === '') {
            return [];
        }
        $bytes = self::bytes($p['background_pdf']);
        try {
            $reader = new PdfReader(new PdfParser(StreamReader::createByString($bytes)));
            $count = $reader->getPageCount();
            if ($count < 1 || $count > 2 || ($p['background_mode'] === 'pair' && $count !== 2)) {
                throw new LocalizedException(__('Use a one- or two-page PDF. Separate first and continuation designs need two pages.'));
            }
            $pages = [];
            for ($n = 1; $n <= $count; $n++) {
                [$w, $h] = $reader->getPage($n)->getWidthAndHeight();
                if (min($w, $h) < 10 || max($w, $h) > 4000) {
                    throw new LocalizedException(__('Check the paper size of the PDF background.'));
                }
                $pages[] = [round($w * 25.4 / 72, 1), round($h * 25.4 / 72, 1)];
            }
            return $pages;
        } catch (LocalizedException $error) {
            throw $error;
        } catch (\Throwable) {
            throw new LocalizedException(__('Use a flat, unencrypted PDF with a standard cross-reference table. Try exporting as PDF 1.4.'));
        }
    }

    private static function bytes(mixed $value): string
    {
        return self::staticPdf(
            $value,
            __('Select an intact PDF 1.x background up to 512 KiB.'),
            __('Use a flattened background without links, forms, attachments or interactive actions.')
        );
    }

    public static function staticPdf(mixed $value, Phrase $invalidFile, Phrase $interactiveFile): string
    {
        $bytes = is_string($value) && strlen($value) <= 699052 ? base64_decode($value, true) : false;
        if (!$bytes || strlen($bytes) > self::LIMIT || base64_encode($bytes) !== $value
            || !preg_match('/\A%PDF-1\.[0-7]\b/', $bytes) || !str_ends_with(rtrim($bytes), '%%EOF')) {
            throw new LocalizedException($invalidFile);
        }
        // Import only static page artwork. Do not copy document actions, forms, links or attachments.
        $names = preg_replace_callback('/#([0-9a-f]{2})/i', static fn($match) => chr(hexdec($match[1])), $bytes);
        if (preg_match('~/(?:JavaScript|JS|OpenAction|AA|Launch|EmbeddedFiles?|Filespec|AcroForm|RichMedia|'
            . 'Annots|URI|SubmitForm|GoToR|Sound|Movie|XFA|Encrypt|ObjStm|XRef|JBIG2Decode)\b~i', $names)) {
            throw new LocalizedException($interactiveFile);
        }
        return $bytes;
    }

    public static function templates(Mpdf $pdf, array $profile): array
    {
        $count = $pdf->setSourceFile(StreamReader::createByString(self::bytes($profile['background_pdf'])));
        $templates = [];
        for ($n = 1; $n <= $count; $n++) {
            $templates[$n] = $pdf->importPage($n, PageBoundaries::CROP_BOX, true, false);
        }
        return $templates;
    }

    public static function place(Mpdf $pdf, array $templates, array $p, int $page, float $w, float $h): void
    {
        $index = match ($p['background_mode']) {
            'first' => $page === 1 ? 1 : 0,
            'continuation' => $page > 1 ? 1 : 0,
            'pair' => min(2, $page),
            'all' => 1,
            default => 0
        };
        if (!$index) {
            return;
        }
        $id = $templates[$index];
        $width = $w;
        $height = $h;
        if ($p['background_scale'] === 'fit') {
            $size = $pdf->getTemplateSize($id);
            $scale = min($w / $size['width'], $h / $size['height']);
            $width = $size['width'] * $scale;
            $height = $size['height'] * $scale;
        }
        $pdf->useTemplate($id, ($w - $width) / 2, ($h - $height) / 2, $width, $height);
    }
}
