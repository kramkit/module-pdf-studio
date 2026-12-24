<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

/** Preserve an issued file for a single native download. Magento may still combine its pages. */
final class OriginalPdf extends \Zend_Pdf
{
    private array $initialPages;

    public function __construct(private string $original)
    {
        parent::__construct($original);
        $this->initialPages = $this->pages;
    }

    public function render($newSegmentOnly = false, $outputStream = null)
    {
        if ($this->pages !== $this->initialPages) {
            return parent::render($newSegmentOnly, $outputStream);
        }
        $bytes = $newSegmentOnly ? '' : $this->original;
        if ($outputStream === null) {
            return $bytes;
        }
        if (fwrite($outputStream, $bytes) !== strlen($bytes)) {
            throw new \Zend_Pdf_Exception('Could not write the complete invoice original.');
        }
    }
}
