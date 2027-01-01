<?php
declare(strict_types=1);

use KramKit\PdfStudio\Model\Data\Fields;
use KramKit\PdfStudio\Model\Layout\Barcode;
use KramKit\PdfStudio\Model\Layout\Labels;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Profile\Schema;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/vendor/autoload.php')) {
    exit(1);
}
require getcwd() . '/vendor/autoload.php';
$schema = new Schema();
$sample = new Sample();
foreach (array_keys(Schema::TYPES) as $type) {
    $defaults[$type] = $schema->defaults($type);
    $samples[$type] = Fields::illustration($sample->data($type));
}
echo json_encode([
    'collections' => \KramKit\PdfStudio\Model\Layout\Collections::all(),
    'defaults' => $defaults, 'samples' => $samples, 'types' => Schema::TYPES, 'columns' => Schema::COLUMNS,
    'themes' => Schema::THEMES, 'labelTypes' => Labels::TYPES, 'barcodes' => Barcode::TYPES,
    'profiles' => [], 'catalog' => [], 'fonts' => ['dejavusans' => 'DejaVu Sans'],
    'stores' => ['All stores'], 'groups' => ['Any group'], 'canPublish' => true, 'canInvoice' => true,
    'urls' => ['preview' => '/preview', 'lookup' => '/lookup', 'save' => '/save', 'settings' => '/settings']
], JSON_THROW_ON_ERROR);
