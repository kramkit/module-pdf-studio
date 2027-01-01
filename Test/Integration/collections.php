<?php
declare(strict_types=1);

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Layout\Collections;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$documents = $om->get(Documents::class);
$schema = $om->get(Schema::class);
$count = 0;
$target = ($argv[1] ?? null) === '--all' ? null : ($argv[1] ?? null);
if ($target && (!is_dir($target) || count(scandir($target)) !== 2)) {
    throw new InvalidArgumentException('Use an empty private directory for proof files.');
}
foreach (Collections::all() as $slug => $entry) {
    foreach (array_keys(Schema::TYPES) as $type) {
        $profile = $schema->validate($entry['settings'] + $schema->defaults($type));
        if ($type !== 'invoice' && !in_array('--all', $argv, true)) {
            continue;
        }
        $profile['brand'] = 'Studio North';
        $profile['address'] = "18 West Street\nBerlin, DE";
        $profile['show_logo'] = false;
        $pdf = $documents->preview($profile, null);
        if (!str_starts_with($pdf, '%PDF-') || !count(Zend_Pdf::parse($pdf)->pages)) {
            throw new RuntimeException('Invalid ' . $slug . ' ' . $type . ' proof.');
        }
        if ($target && $type === 'invoice') {
            file_put_contents($target . '/' . $slug . '.pdf', $pdf);
        }
        ++$count;
    }
}
echo 'PASS ' . $count . ' rendered documents across ' . count(Collections::all()) . ' collections.' . PHP_EOL;
