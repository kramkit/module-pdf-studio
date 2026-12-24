<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use KramKit\PdfStudio\Model\Invoice\FacturX;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\Exception\LocalizedException;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use setasign\Fpdi\PdfParser\StreamReader;

class Renderer
{
    public function __construct(private Schema $schema, private Markup $markup, private Tokens $tokens)
    {
    }

    /** Each source keeps its own language, page numbers, geometry and watermark. */
    public function render(iterable $sheets, ?string $invoiceXml = null): string
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
        if (!mkdir($tmp, 0700)) {
            throw new LocalizedException(__('A private rendering directory could not be created.'));
        }
        try {
            $first = null;
            $bundle = null;
            $count = 0;
            $lastDuplex = false;
            foreach ($sheets as $sheet) {
                $duplex = false;
                if (++$count > 50) {
                    throw new LocalizedException(__('Select up to 50 documents.'));
                }
                if ($invoiceXml !== null && ($count !== 1 || !is_array($sheet)
                    || !in_array($sheet[0]['type'], ['invoice', 'creditmemo'], true))) {
                    throw new LocalizedException(__('Each Factur-X file must contain exactly one invoice or credit memo.'));
                }
                // A stored invoice is returned unchanged for a single reprint.
                if (is_string($sheet) && str_starts_with($sheet, '%PDF-')) {
                    $pdf = $sheet;
                } elseif (is_array($sheet)) {
                    $profile = $this->schema->validate($sheet[0]);
                    $duplex = $profile['duplex'];
                    $pdf = $this->single($profile, $sheet[1], $tmp, $invoiceXml);
                } else {
                    throw new LocalizedException(__('Invalid print document.'));
                }
                if ($count === 1) {
                    $first = $pdf;
                    $lastDuplex = $duplex;
                    continue;
                }
                if (!$bundle) {
                    $bundle = $this->engine($tmp);
                    $this->append($bundle, $first);
                    $first = null;
                }
                if (($lastDuplex || $duplex) && $bundle->page % 2 === 1) {
                    // Fill the reverse of the previous sheet with a blank of the same size.
                    $bundle->AddPageByArray([
                        'orientation' => $bundle->w > $bundle->h ? 'L' : 'P',
                        'sheet-size' => [min($bundle->w, $bundle->h), max($bundle->w, $bundle->h)]
                    ]);
                }
                $this->append($bundle, $pdf);
                $lastDuplex = $duplex;
            }
            if (!$count) {
                throw new LocalizedException(__('Select at least one document.'));
            }
            return $bundle ? $bundle->Output('', Destination::STRING_RETURN) : $first;
        } finally {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($tmp);
        }
    }

    private function engine(string $tmp, array $settings = []): Mpdf
    {
        return new Mpdf($settings + [
            'tempDir' => $tmp, 'whitelistStreamWrappers' => [], 'allowAnnotationFiles' => false,
            'autoScriptToLang' => true, 'autoLangToFont' => true, 'useSubstitutions' => true,
            'simpleTables' => false, 'packTableData' => true
        ]);
    }

    private function single(array $p, array $data, string $tmp, ?string $invoiceXml): string
    {
        $format = $p['paper'] === 'custom'
            ? [min($p['width'], $p['height']), max($p['width'], $p['height'])] : $p['paper'];
        $archive = $invoiceXml === null ? [] : ['PDFA' => true, 'PDFAauto' => true, 'PDFAversion' => '3-B'];
        $labels = $invoiceXml === null ? Dispatch::labels($p, $data) : [];
        $reserve = Dispatch::reserve($p, $labels);
        $pdf = $this->engine($tmp, $archive + Typeface::settings($p['font']) + [
            // Packed mPDF borders cannot resolve spanning page-number cells below multiple footer columns.
            'packTableData' => !Footer::multiple($p),
            'format' => $format, 'orientation' => $p['orientation'], 'default_font' => $p['font'],
            'default_font_size' => $p['size'], 'margin_left' => $p['margin'], 'margin_right' => $p['margin'],
            'margin_top' => $p['margin'], 'margin_bottom' => $p['margin'] + 6 + $reserve,
            'margin_header' => max(3, $p['margin'] - 5), 'margin_footer' => max(4, $p['margin'] - 5) + $reserve,
            'setAutoTopMargin' => 'stretch', 'setAutoBottomMargin' => 'stretch'
        ]);
        if ($invoiceXml === null && Labels::active($p)) {
            Labels::paint($pdf, $p, $data);
            return $pdf->Output('', Destination::STRING_RETURN);
        }
        if ($invoiceXml !== null) {
            FacturX::attach($pdf, $invoiceXml);
        }
        $pdf->SetDirectionality($p['direction']);
        $pdf->SetTitle($this->tokens->expand($p['title'], $data) . ' ' . $data['number']);
        if ($p['watermark'] !== '' && $invoiceXml === null) {
            $pdf->SetWatermarkText($this->tokens->expand($p['watermark'], $data), 0.1);
            $pdf->showWatermarkText = true;
        }
        $footer = $this->markup->footer($p, $data);
        if ($invoiceXml === null && Brochure::active($p)) {
            if ($footer !== '') {
                $pdf->SetHTMLFooter($footer);
            }
            Brochure::paint($pdf, $p, $data, $this->markup->runningHeader($p, $data));
        } else {
            $this->flow($pdf, $p, $data, $footer);
        }
        if ($invoiceXml === null) {
            Canvas::paint($pdf, $p, $data, $this->tokens);
            Dispatch::paint($pdf, $p, $labels);
            $artwork = $p['background_pdf'] !== '' && $p['background_mode'] !== 'off';
            if ($artwork || $p['insert_pdf'] !== '') {
                $layered = $this->engine($tmp);
                try {
                    if ($p['insert_position'] === 'prepend') {
                        Inserts::append($layered, $p);
                    }
                    $this->append($layered, $pdf->Output('', Destination::STRING_RETURN), $artwork ? $p : null);
                    if ($p['insert_position'] === 'append') {
                        Inserts::append($layered, $p);
                    }
                    return $layered->Output('', Destination::STRING_RETURN);
                } catch (\Throwable $error) {
                    throw new LocalizedException(__('Unable to apply the PDF artwork or insert. Export a flat PDF 1.4 and try again.'));
                }
            }
        }
        return $pdf->Output('', Destination::STRING_RETURN);
    }

    private function flow(Mpdf $pdf, array $p, array $data, string $footer): void
    {
        $html = $this->markup->body($p, $data);
        $running = $this->markup->runningHeader($p, $data);
        if ($running !== '') {
            $pdf->DefHTMLHeaderByName('kkpdfcontinuation', $running);
            $footerRule = '';
            if ($footer !== '') {
                $pdf->DefHTMLFooterByName('kkpdfpages', $footer);
                $footerRule = 'footer: html_kkpdfpages;';
            }
            $html = '<style>@page { header: html_kkpdfcontinuation; ' . $footerRule . ' }'
                . '@page :first { header: off; ' . $footerRule . ' }</style>' . $html;
        } elseif ($footer !== '') {
            $pdf->SetHTMLFooter($footer);
        }
        // Keep image bytes outside the HTML parser and never interpret external image paths.
        $html = preg_replace_callback('~src="data:image/(?:png|jpeg);base64,([A-Za-z0-9+/=]+)"~', static function ($m) use ($pdf) {
            $key = 'img' . count($pdf->imageVars);
            $pdf->imageVars[$key] = base64_decode($m[1], true);
            return 'src="var:' . $key . '"';
        }, $html);
        if (!$html || strlen($html) > 800000 || count($data['items']) > 500) {
            throw new LocalizedException(__('This document exceeds the synchronous print limit.'));
        }
        $pdf->WriteHTML($html);
    }

    private function append(Mpdf $pdf, string $bytes, ?array $background = null): void
    {
        $templates = $background ? Background::templates($pdf, $background) : [];
        $count = $pdf->setSourceFile(StreamReader::createByString($bytes));
        for ($i = 1; $i <= $count; $i++) {
            $page = $pdf->importPage($i);
            $size = $pdf->getTemplateSize($page);
            $w = $size['width'];
            $h = $size['height'];
            $pdf->AddPageByArray([
                'orientation' => $w > $h ? 'L' : 'P',
                'sheet-size' => [min($w, $h), max($w, $h)]
            ]);
            if ($background) {
                Background::place($pdf, $templates, $background, $i, $w, $h);
            }
            $pdf->useTemplate($page, 0, 0, $w, $h);
        }
    }
}
