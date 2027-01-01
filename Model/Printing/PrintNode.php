<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Printing;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;

class PrintNode
{
    private const ENDPOINT = 'https://api.printnode.com/printjobs';

    public function __construct(private ScopeConfigInterface $config, private EncryptorInterface $encryption)
    {
    }

    public function send(string $printer, string $pdf, int $id, int $store): array
    {
        try {
            $key = $this->encryption->decrypt((string)$this->config->getValue(
                'kramkit_pdf/printing/printnode_key', ScopeInterface::SCOPE_STORE, $store
            ));
        } catch (\Throwable) {
            return ['failed', 'printnode_key', ''];
        }
        if (!preg_match('/\A[\x21-\x39\x3B-\x7E]{1,256}\z/', $key)) {
            return ['failed', 'printnode_key', ''];
        }
        $request = curl_init(self::ENDPOINT);
        if (!$request) {
            return ['retry', 'printnode_unavailable', ''];
        }
        $body = '';
        try {
            $configured = curl_setopt_array($request, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'printerId' => (int)$printer, 'title' => 'PDF Studio job ' . $id,
                    'contentType' => 'pdf_base64', 'content' => base64_encode($pdf), 'source' => 'KramKit PDF Studio'
                ], JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                CURLOPT_USERPWD => $key . ':',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use (&$body): int {
                    if (strlen($body) + strlen($bytes) > 8192) {
                        return 0;
                    }
                    $body .= $bytes;
                    return strlen($bytes);
                }
            ]);
            if (!$configured) {
                return ['failed', 'printnode_configuration', ''];
            }
            $success = curl_exec($request) === true;
            $status = (int)curl_getinfo($request, CURLINFO_RESPONSE_CODE);
            $error = curl_errno($request);
        } finally {
            unset($request);
        }
        if (!$success && $status === 0 && in_array($error, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true)) {
            return ['retry', 'printnode_unreachable', ''];
        }
        if (in_array($status, [400, 401, 403, 404, 413, 415, 422], true)) {
            return ['failed', 'printnode_rejected', ''];
        }
        if ($success && $status >= 200 && $status < 300) {
            $reference = json_decode($body, false, 2, JSON_BIGINT_AS_STRING);
            if ((is_int($reference) || is_string($reference)) && preg_match('/\A[1-9][0-9]{0,19}\z/', (string)$reference)) {
                return ['submitted', '', (string)$reference];
            }
        }
        return ['uncertain', 'printnode_handoff_unverified', ''];
    }
}
