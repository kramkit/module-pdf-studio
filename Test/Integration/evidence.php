<?php
declare(strict_types=1);

use KramKit\PdfStudio\Model\Invoice\Cii;
use KramKit\PdfStudio\Model\Invoice\Evidence;
use KramKit\PdfStudio\Model\Invoice\Example;
use KramKit\PdfStudio\Model\Invoice\Presentation;
use KramKit\PdfStudio\Model\Layout\Markup;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/vendor/autoload.php')) {
    exit(1);
}
require getcwd() . '/vendor/autoload.php';
$target = $argv[1] ?? null;
if ($target && (!is_dir($target) || count(scandir($target)) !== 2)) {
    throw new RuntimeException('Choose an empty private folder for the generated fixtures.');
}
$period = ['kkpdf_buyer_gln' => '1234567890128', 'kkpdf_period_start' => '2026-05-01', 'kkpdf_period_end' => '2026-05-11'];
$fixture = Example::data();
$fixture['lines'][1] = array_replace($fixture['lines'][1], ['rate' => '10', 'tax' => '1.60']);
$fixture['lines'][2] = array_replace($fixture['lines'][2], ['rate' => '0', 'category' => 'Z', 'tax' => '0.00']);
$fixture['taxes'] = array_map(static fn($line) => array_intersect_key($line, $fixture['taxes'][0]), $fixture['lines']);
$fixture['tax'] = '11.20';
$fixture['gross'] = $fixture['due'] = '87.20';
$data = Evidence::apply($fixture, new DataObject($period + ['kkpdf_prepaid' => '12.45']), false);
$line = Evidence::item(new DataObject(['kkpdf_unit' => 'HUR']), 200000, ['evidence' => '1']);
$data['lines'][0]['unit'] = $line['unit'];
$schema = new Schema();
$tokens = new Tokens();
$renderer = new Renderer($schema, new Markup($tokens), $tokens);
$writer = new Cii();
$xml = $writer->write($data, true);
$embedded = $writer->write($data, false);
[$profile, $view] = Presentation::sheet($schema->defaults('invoice'), $data, '');
$pdf = $renderer->render([[$profile, $view]], $embedded);
if (!str_contains($xml, 'schemeID="0088">1234567890128<') || !str_contains($xml, 'unitCode="HUR"') || !str_contains($xml, '20260501')
    || !str_contains($xml, 'DuePayableAmount>74.75<') || !str_contains($xml, 'TotalPrepaidAmount>12.45<')
    || $view['items'][0]['qty'] !== '2 HUR' || !str_contains($pdf, gzcompress($embedded))) {
    throw new RuntimeException('The visible invoice, XML and payment allocation disagree.');
}
echo "PASS allocated payment, unit, service period and embedded invoice\n";
foreach ([['kkpdf_buyer_gln' => '1234567890129'], ['kkpdf_prepaid' => '1.005'], ['kkpdf_prepaid' => '-1'], ['kkpdf_prepaid' => '93.20'],
    ['kkpdf_period_start' => '2026-02-31'], ['kkpdf_period_end' => '2025-05-01']] as $invalid) {
    try {
        Evidence::apply(Example::data(), new DataObject($invalid + $period), false);
        throw new RuntimeException('Unexpected acceptance of invalid evidence.');
    } catch (LocalizedException) {
        // Invalid or incomplete evidence must stop the export.
    }
}
echo "PASS invalid allocations and billing periods rejected\n";
if ($target) {
    file_put_contents($target . '/invoice.xml', $xml);
    file_put_contents($target . '/facturx.xml', $embedded);
    file_put_contents($target . '/invoice.pdf', $pdf);
}
