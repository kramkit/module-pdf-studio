<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use Magento\Framework\Exception\LocalizedException;

/** Convert the supported print CSS subset into canonical declarations. */
final class StyleRules
{
    private const LENGTH = '(?:0|(?:[0-9]{1,2}|100)(?:\.[0-9]{1,2})?(?:px|pt|mm|em|%))';
    private const COLOR = '(?:#[a-f0-9]{3}(?:[a-f0-9]{3})?|white|black|gray|navy|teal|transparent)';

    public static function sheet(string $input): string
    {
        $sheet = '';
        $offset = $rules = 0;
        $input = trim($input);
        $atom = '(?:[a-z][a-z0-9]{0,15}(?:\.[a-z][a-z0-9_-]{0,49})?|\.[a-z][a-z0-9_-]{0,49})';
        while ($offset < strlen($input)) {
            if (++$rules > 60 || !preg_match('/\G\s*([^{}]+)\{([^{}]*)\}\s*/', $input, $match, 0, $offset)) {
                throw new LocalizedException(__('Check CSS braces and use up to 60 rules.'));
            }
            $offset += strlen($match[0]);
            $selectors = array_map('trim', explode(',', $match[1]));
            foreach ($selectors as $selector) {
                if (!preg_match('/\A' . $atom . '(?: +' . $atom . '){0,3}\z/i', $selector)) {
                    throw new LocalizedException(__('Use element, class and descendant selectors in print CSS.'));
                }
            }
            $sheet .= implode(',', $selectors) . '{' . self::declarations($match[2]) . '}';
        }
        return $sheet;
    }

    public static function declarations(string $input): string
    {
        $output = '';
        foreach (explode(';', $input) as $entry) {
            if (trim($entry) === '') {
                continue;
            }
            [$name, $value] = array_pad(array_map('trim', explode(':', strtolower($entry), 2)), 2, '');
            $pattern = match (true) {
                in_array($name, ['color', 'background', 'background-color', 'border-color'], true) => self::COLOR,
                preg_match('/\A(?:margin|padding)(?:-(?:top|right|bottom|left))?\z/', $name) === 1 =>
                    self::LENGTH . '(?: +' . self::LENGTH . '){0,3}',
                preg_match('/\Aborder(?:-(?:top|right|bottom|left))?\z/', $name) === 1 =>
                    '(?:none|0|' . self::LENGTH . ' +(?:solid|dashed|dotted|double) +' . self::COLOR . ')',
                $name === 'width' => '(?:auto|' . self::LENGTH . ')',
                $name === 'font-size' => '(?:(?:[6-9]|[1-5][0-9]|60)(?:pt|px)|(?:[5-9][0-9]|1[0-9]{2}|200)%)',
                $name === 'font-family' => '(?:dejavusans|dejavuserif|dejavusansmono|serif|sans-serif|monospace)',
                $name === 'font-weight' => '(?:normal|bold|400|700)',
                $name === 'font-style' => '(?:normal|italic)',
                $name === 'line-height' => '(?:1|[12]\.[0-9]{1,2}|2)',
                $name === 'text-align' => '(?:left|right|center|justify)',
                $name === 'text-transform' => '(?:none|uppercase|lowercase|capitalize)',
                $name === 'text-decoration' => '(?:none|underline|line-through)',
                $name === 'vertical-align' => '(?:top|middle|bottom|baseline)',
                $name === 'border-collapse' => '(?:collapse|separate)',
                $name === 'page-break-inside' => '(?:auto|avoid)',
                in_array($name, ['page-break-before', 'page-break-after'], true) => '(?:auto|always)',
                default => null
            };
            if (!$pattern || !preg_match('~\A' . $pattern . '\z~', $value)) {
                $label = preg_match('/\A[a-z-]{1,40}\z/', $name) ? $name : (string)__('property');
                throw new LocalizedException(__('Check the supported print CSS name and value for %1.', $label));
            }
            $output .= $name . ':' . $value . ';';
        }
        return $output;
    }
}
