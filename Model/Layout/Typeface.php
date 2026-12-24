<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use Magento\Framework\Exception\LocalizedException;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;

final class Typeface
{
    private const STANDARD = [
        'dejavusans' => 'DejaVu Sans', 'dejavuserif' => 'DejaVu Serif', 'dejavusansmono' => 'DejaVu Sans Mono',
        'dejavusanscondensed' => 'DejaVu Sans Condensed', 'dejavuserifcondensed' => 'DejaVu Serif Condensed',
        'freesans' => 'FreeSans', 'freeserif' => 'FreeSerif', 'freemono' => 'FreeMono',
        'garuda' => 'Garuda', 'khmeros' => 'Khmer OS', 'padaukbook' => 'Padauk Book',
        'taameydavidclm' => 'Taamey David CLM', 'abyssinicasil' => 'Abyssinica SIL'
    ];

    /** Only deployment-managed fonts can enter the engine. Profiles contain a family key. */
    public static function choices(): array
    {
        $choices = self::STANDARD;
        foreach (self::custom() as $key => $family) {
            $choices[$key] = (string)__('Brand · %1', ucfirst(substr($key, 5)));
        }
        return $choices;
    }

    private static function custom(): array
    {
        $families = [];
        if (!defined('BP') || !is_dir($base = BP . '/app/etc/kramkit_pdf/fonts')) {
            return [];
        }
        foreach (glob($base . '/brand*.ttf') ?: [] as $file) {
            if (is_link($file) || !is_file($file) || !is_readable($file) || filesize($file) > 8388608
                || !preg_match('/\A(brand[a-z][a-z0-9]{0,30})(?:-(B|I|BI))?\.ttf\z/', basename($file), $matches)
                || file_get_contents($file, false, null, 0, 4) !== "\x00\x01\x00\x00") {
                continue;
            }
            $families[$matches[1]][$matches[2] ?? 'R'] = basename($file);
        }
        return array_filter($families, static fn($styles) => isset($styles['R']));
    }

    public static function settings(string $family): array
    {
        if (isset(self::STANDARD[$family])) {
            return [];
        }
        $fonts = self::custom();
        if (!isset($fonts[$family])) {
            throw new LocalizedException(__('Install the selected brand font on this environment or choose a built-in font.'));
        }
        return [
            'fontDir' => [...(new ConfigVariables())->getDefaults()['fontDir'], BP . '/app/etc/kramkit_pdf/fonts'],
            'fontdata' => [$family => $fonts[$family]] + (new FontVariables())->getDefaults()['fontdata']
        ];
    }
}
