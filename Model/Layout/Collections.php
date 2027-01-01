<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

/** Coordinated stationery settings shared by every document in a collection. */
final class Collections
{
    public static function all(): array
    {
        $collections = [];
        foreach ([
            // Name, family, base table, ink, edge, heading, fill, divider, footer, spacing, typeface.
            ['Quiet', 'Minimal', 'folio', '#303A40', 'none', 'split', 'none', 'none', 'plain', 'airy', 'sans'],
            ['Fine line', 'Minimal', 'ledger', '#425559', 'rail', 'reverse', 'none', 'solid', 'rule', 'compact', 'sans'],
            ['Open space', 'Minimal', 'atelier', '#343434', 'none', 'stacked', 'none', 'solid', 'plain', 'airy', 'serif'],
            ['Champagne', 'Luxury', 'atelier', '#76582F', 'frame', 'stacked', 'none', 'double', 'accent', 'airy', 'serif'],
            ['Velvet', 'Luxury', 'folio', '#582639', 'band', 'reverse', 'solid', 'none', 'band', 'regular', 'serif'],
            ['Executive', 'Corporate', 'grid', '#193D55', 'top', 'split', 'tint', 'solid', 'band', 'regular', 'sans'],
            ['Charter', 'Corporate', 'ledger', '#244E50', 'none', 'reverse', 'none', 'double', 'tint', 'regular', 'serif'],
            ['Runway', 'Fashion', 'stripe', '#242122', 'none', 'stacked', 'solid', 'none', 'rule', 'airy', 'sans'],
            ['Blush', 'Fashion', 'atelier', '#914658', 'top', 'split', 'none', 'none', 'tint', 'airy', 'serif'],
            ['Signal', 'Modern', 'horizon', '#204A8A', 'none', 'theme', 'none', 'none', 'band', 'regular', 'sans'],
            ['Citrus', 'Modern', 'stripe', '#A54315', 'rail', 'split', 'solid', 'none', 'accent', 'airy', 'sans'],
            ['Journal', 'Editorial', 'folio', '#26312E', 'band', 'stacked', 'none', 'double', 'rule', 'regular', 'serif'],
            ['Imprint', 'Editorial', 'grid', '#52433D', 'none', 'theme', 'none', 'solid', 'plain', 'airy', 'serif'],
            ['Canopy', 'Eco', 'stripe', '#285C43', 'top', 'reverse', 'tint', 'none', 'accent', 'regular', 'serif'],
            ['Meadow', 'Eco', 'atelier', '#51602F', 'rail', 'stacked', 'tint', 'none', 'plain', 'regular', 'sans'],
            ['Blueprint', 'Industrial', 'grid', '#244961', 'frame', 'split', 'none', 'dashed', 'rule', 'compact', 'mono'],
            ['Foundry', 'Industrial', 'parcel', '#8B391F', 'band', 'theme', 'none', 'solid', 'band', 'compact', 'sans'],
            ['Bin card', 'Warehouse', 'mono', '#171717', 'top', 'reverse', 'none', 'dashed', 'plain', 'compact', 'mono'],
            ['Dispatch', 'Warehouse', 'parcel', '#254246', 'rail', 'theme', 'tint', 'none', 'tint', 'regular', 'sans'],
            ['Receipt', 'Thermal', 'mono', '#171717', 'none', 'stacked', 'none', 'dashed', 'plain', 'compact', 'mono'],
            ['Counter', 'Thermal', 'ledger', '#171717', 'none', 'reverse', 'none', 'solid', 'rule', 'compact', 'sans'],
            ['Statement', 'Accounting', 'ledger', '#354255', 'frame', 'reverse', 'tint', 'double', 'rule', 'compact', 'sans'],
            ['Audit', 'Accounting', 'grid', '#283F3B', 'none', 'split', 'solid', 'none', 'tint', 'compact', 'mono'],
            ['Atlas', 'International', 'horizon', '#31517B', 'rail', 'theme', 'none', 'solid', 'accent', 'regular', 'sans'],
            ['Transit', 'International', 'parcel', '#14645E', 'none', 'split', 'tint', 'double', 'band', 'regular', 'sans']
        ] as [$name, $family, $theme, $accent, $edge, $heading, $fill, $rule, $footer, $density, $face]) {
            $slug = strtolower(str_replace(' ', '-', $name));
            $thermal = $family === 'Thermal';
            $settings = [
                'theme' => $theme, 'accent' => $accent, 'density' => $density,
                'stationery' => $edge, 'header_layout' => $heading, 'header_background' => $fill,
                'header_rule' => $rule, 'header_inset' => $fill === 'none' ? 0 : 4,
                'footer_style' => $footer, 'footer_alignment' => $heading === 'stacked' ? 'center' : 'start',
                'running_header' => $heading === 'reverse' ? 'reference' : 'brand',
                'running_style' => $footer === 'band' ? 'band' : 'rule',
                'font' => ['sans' => 'dejavusans', 'mono' => 'dejavusansmono', 'serif' => 'dejavuserif'][$face],
                'logo_alignment' => $heading === 'stacked' ? 'center' : 'auto',
                'paper' => $thermal ? 'custom' : 'A4', 'width' => $thermal ? 80 : 210,
                'height' => $thermal ? 220 : 297, 'orientation' => 'P',
                'margin' => $thermal ? 6 : ($density === 'airy' ? 19 : ($density === 'compact' ? 11 : 15)),
                'size' => $thermal ? 8 : ($density === 'compact' ? 9 : 10),
            ] + Stationery::DEFAULTS;
            $collections[$slug] = ['name' => (string)__($name), 'family' => (string)__($family), 'settings' => $settings];
        }
        return $collections;
    }
}
