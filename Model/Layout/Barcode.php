<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

/** Constrain inputs before passing them to mPDF's barcode encoders. */
class Barcode
{
    public const TYPES = [
        'none' => 'None', 'C128B' => 'Code 128', 'QR' => 'QR code', 'C39' => 'Code 39',
        'C93' => 'Code 93', 'I25' => 'Interleaved 2 of 5', 'EAN13' => 'EAN-13',
        'EAN8' => 'EAN-8', 'UPCA' => 'UPC-A',
        'C128A' => 'Code 128 Set A', 'C128C' => 'Code 128 Set C',
        'C39+' => 'Code 39 with checksum', 'C39E' => 'Code 39 Full ASCII',
        'C39E+' => 'Code 39 Full ASCII with checksum',
        'I25+' => 'Interleaved 2 of 5 with checksum', 'I25B' => 'Interleaved 2 of 5 with bearer bars',
        'I25B+' => 'Interleaved 2 of 5 with bearer bars and checksum',
        'CODABAR' => 'Codabar', 'CODE11' => 'Code 11', 'MSI' => 'MSI', 'MSI+' => 'MSI with Mod 11 checksum',
        'EAN128C' => 'GS1-128 (GTIN or SSCC)',
        'UPCE' => 'UPC-E', 'ISBN' => 'ISBN', 'ISSN' => 'ISSN (EAN-13)',
        'EAN13P2' => 'EAN-13 with 2-digit add-on', 'EAN13P5' => 'EAN-13 with 5-digit add-on',
        'UPCAP2' => 'UPC-A with 2-digit add-on', 'UPCAP5' => 'UPC-A with 5-digit add-on',
        'UPCEP2' => 'UPC-E with 2-digit add-on', 'UPCEP5' => 'UPC-E with 5-digit add-on',
        'ISBNP5' => 'ISBN with 5-digit add-on', 'ISSNP2' => 'ISSN with 2-digit add-on',
        'ISSNP5' => 'ISSN with 5-digit add-on',
        'KIX' => 'PostNL KIX', 'RM4SCC' => 'Royal Mail 4-state', 'IMB' => 'USPS Intelligent Mail',
        'POSTNET' => 'USPS POSTNET (legacy)', 'PLANET' => 'USPS PLANET (legacy)'
    ];

    public static function markup(string $code, string $kind): string
    {
        $escape = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // mPDF treats a literal zero as an empty barcode in both layout and painting.
        if ($kind === 'none' || $code === '' || $code === '0' || strlen($code) > 160 || preg_match('/[\x00-\x1f\x7f]/', $code)) {
            return $escape($code);
        }
        if (!isset(self::TYPES[$kind])) {
            $kind = 'QR';
        }
        [$type, $value] = self::encoded($code, $kind);
        $nominal = in_array($kind, ['UPCE', 'ISBN', 'ISSN', 'KIX', 'RM4SCC', 'IMB', 'POSTNET', 'PLANET'], true)
            || preg_match('/P[25]\z/', $kind);
        $size = $type === 'QR' ? '0.65' : ($nominal ? '1' : '0.75');
        return '<barcode code="' . $escape($value) . '" type="' . $type . '" size="' . $size
            . '" height="' . ($nominal && $type !== 'QR' ? '1' : '0.6') . '" />';
    }

    private static function encoded(string $code, string $kind): array
    {
        if (preg_match('/\A(EAN13|UPCA|UPCE|ISBN|ISSN)P([25])\z/', $kind, $format)) {
            if (preg_match('/\A(\S+) +([0-9]{' . $format[2] . '})\z/', $code, $parts)) {
                [$type, $value] = self::encoded($parts[1], $format[1]);
                if ($type !== 'QR') {
                    return [$type . 'P' . $format[2], $value . ' ' . $parts[2]];
                }
            }
            return ['QR', $code];
        }
        $value = match ($kind) {
            'UPCE' => self::upce($code),
            'ISBN' => self::isbn($code),
            'ISSN' => self::issn($code),
            'EAN128C' => self::gs1($code),
            default => self::valid($code, $kind) ? $code : null,
        };
        if ($value !== null && in_array($kind, ['C39E', 'C39E+'], true)) {
            return [$kind === 'C39E+' ? 'C39+' : 'C39', self::code39Ascii($value)];
        }
        // The ISSN form encodes a GTIN-13. Show the retail digits without an incorrect ISSN caption.
        return $value === null ? ['QR', $code] : [$kind === 'ISSN' ? 'EAN13' : $kind, $value];
    }

    private static function valid(string $code, string $kind): bool
    {
        // mPDF's Code 128 encoder interprets numeric HTML entities as code points.
        if (in_array($kind, ['C128A', 'C128B'], true) && preg_match('/&#(?:[0-9]+|x[0-9a-f]+);/i', $code)) {
            return false;
        }
        return match ($kind) {
            'C128A' => (bool)preg_match('/\A[\x20-\x5f]{1,32}\z/', $code),
            'C128B' => (bool)preg_match('/\A[\x20-\x7e]{1,32}\z/', $code),
            'C128C' => (bool)preg_match('/\A(?:[0-9]{2}){1,16}\z/', $code),
            'C39', 'C39+', 'C93' => (bool)preg_match('~\A[A-Z0-9 .$/+%\-]{1,20}\z~', $code),
            'C39E', 'C39E+' => (bool)preg_match('/\A[\x20-\x7e]{1,12}\z/', $code),
            'I25', 'I25B' => (bool)preg_match('/\A(?:[0-9]{2}){1,12}\z/', $code),
            // Odd input length keeps the encoded digit count even after mPDF adds the check digit.
            'I25+', 'I25B+' => (bool)preg_match('/\A[0-9](?:[0-9]{2}){0,11}\z/', $code),
            'CODABAR' => (bool)preg_match('~\A[A-D][0-9$:/.+\-]{1,18}[A-D]\z~', $code),
            'CODE11' => (bool)preg_match('/\A[0-9-]{1,20}\z/', $code),
            'MSI' => (bool)preg_match('/\A[0-9]{1,20}\z/', $code),
            'MSI+' => self::msiChecksum($code),
            'EAN13' => self::ean($code, 13),
            'EAN8' => self::ean($code, 8),
            'UPCA' => self::ean($code, 12),
            'KIX' => (bool)preg_match('/\A[1-9][0-9]{3}[A-Z]{2}[0-9]{1,5}(?:X[A-Z0-9]{1,6})?\z/', $code),
            'RM4SCC' => (bool)preg_match('/\A[A-Z]{1,2}[0-9][A-Z0-9]?[0-9][A-Z]{2}[1-9][A-Z]\z/', $code),
            'IMB' => (bool)preg_match('/\A[0-9][0-4][0-9]{18}(?:-(?:[0-9]{5}|[0-9]{9}|[0-9]{11}))?\z/', $code),
            'POSTNET' => (bool)preg_match('/\A(?:[0-9]{5}|[0-9]{9}|[0-9]{11})\z/', $code),
            'PLANET' => (bool)preg_match('/\A(?:[0-9]{11}|[0-9]{13})\z/', $code),
            default => true,
        };
    }

    public static function itemCode(array $profile, array $item): string
    {
        return (string)($item[($profile['item_code_source'] ?? '') === 'attribute' ? 'attribute' : 'sku'] ?? '');
    }

    /** Convert the printable Full ASCII range before mPDF uppercases the input to its Code 39 renderer. */
    private static function code39Ascii(string $code): string
    {
        $shifted = '';
        foreach (str_split($code) as $char) {
            $byte = ord($char);
            $shifted .= match (true) {
                $byte >= 33 && $byte <= 44 => '/' . chr($byte + 32),
                $char === '/' => '/O',
                $char === ':' => '/Z',
                $byte >= 59 && $byte <= 63 => '%' . chr($byte + 11),
                $char === '@' => '%V',
                $byte >= 91 && $byte <= 95 => '%' . chr($byte - 16),
                $byte === 96 => '%W',
                $byte >= 97 && $byte <= 122 => '+' . strtoupper($char),
                $byte >= 123 && $byte <= 126 => '%' . chr($byte - 43),
                default => $char,
            };
        }
        return $shifted;
    }

    private static function ean(string $code, int $length): bool
    {
        if (!preg_match('/\A[0-9]+\z/', $code) || strlen($code) !== $length) {
            return false;
        }
        return self::eanDigit(substr($code, 0, -1)) === $code[$length - 1];
    }

    private static function eanDigit(string $body): string
    {
        $sum = 0;
        for ($i = strlen($body) - 1, $weight = 3; $i >= 0; --$i, $weight = 4 - $weight) {
            $sum += (int)$body[$i] * $weight;
        }
        return (string)((10 - $sum % 10) % 10);
    }

    /** mPDF needs the expanded UPC-A value to produce the compact UPC-E mark. */
    private static function upce(string $code): ?string
    {
        if (!preg_match('/\A0[0-9]{7}\z/', $code)) {
            return null;
        }
        $digits = substr($code, 1, 6);
        $last = $digits[5];
        // Each shorter compression pattern takes priority over the next one.
        $body = match ($last) {
            '0', '1', '2' => substr($digits, 0, 2) . $last . '0000' . substr($digits, 2, 3),
            '3' => $digits[2] >= '3' ? substr($digits, 0, 3) . '00000' . substr($digits, 3, 2) : null,
            '4' => $digits[3] !== '0' ? substr($digits, 0, 4) . '00000' . $digits[4] : null,
            default => $digits[4] !== '0' ? substr($digits, 0, 5) . '0000' . $last : null,
        };
        if ($body === null) {
            return null;
        }
        $expanded = '0' . $body . $code[7];
        return self::ean($expanded, 12) ? $expanded : null;
    }

    private static function isbn(string $code): ?string
    {
        if (!preg_match('/\A[0-9]+(?:-[0-9]+)*(?:-?X)?\z/i', $code)) {
            return null;
        }
        $digits = strtoupper(str_replace('-', '', $code));
        if (preg_match('/\A(?:978|979[1-9])/', $digits) && self::ean($digits, 13)) {
            return $code;
        }
        if (preg_match('/\A[0-9]{9}[0-9X]\z/', $digits) && self::mod11($digits)) {
            $body = '978' . substr($digits, 0, 9);
            return $body . self::eanDigit($body);
        }
        return null;
    }

    private static function issn(string $code): ?string
    {
        if (str_starts_with($code, '977') && self::ean($code, 13)) {
            return $code;
        }
        if (!preg_match('/\A[0-9]{4}-?[0-9]{3}[0-9X]\z/i', $code)) {
            return null;
        }
        $digits = strtoupper(str_replace('-', '', $code));
        if (!self::mod11($digits)) {
            return null;
        }
        $body = '977' . substr($digits, 0, 7) . '00';
        return $body . self::eanDigit($body);
    }

    private static function mod11(string $code): bool
    {
        $weight = strlen($code);
        $sum = 0;
        for ($i = 0; $weight > 1; ++$i, --$weight) {
            $sum += (int)$code[$i] * $weight;
        }
        $digit = $code[$i] === 'X' ? 10 : (int)$code[$i];
        return ($sum + $digit) % 11 === 0;
    }

    private static function msiChecksum(string $code): bool
    {
        if (!preg_match('/\A[0-9]{1,20}\z/', $code)) {
            return false;
        }
        $sum = 0;
        for ($i = strlen($code) - 1, $weight = 2; $i >= 0; --$i, $weight = $weight === 7 ? 2 : $weight + 1) {
            $sum += (int)$code[$i] * $weight;
        }
        // Some readers handle the exceptional checksum of 10 differently.
        return $sum % 11 !== 1;
    }

    private static function gs1(string $code): ?string
    {
        if (!preg_match('/\A(?:\((0[01])\)|(0[01]))([0-9]+)\z/', $code, $parts)) {
            return null;
        }
        $ai = $parts[1] !== '' ? $parts[1] : $parts[2];
        return self::ean($parts[3], $ai === '00' ? 18 : 14) ? $ai . $parts[3] : null;
    }
}
