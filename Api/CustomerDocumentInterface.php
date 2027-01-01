<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Api;

/** @api */
interface CustomerDocumentInterface
{
    /**
     * Get one private document as base64 using the authenticated customer's store view.
     *
     * @param string $type
     * @param int $entityId
     * @param string $format
     * @return string
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function download(string $type, int $entityId, string $format = 'pdf'): string;
}
