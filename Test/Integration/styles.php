<?php
declare(strict_types=1);

use KramKit\PdfStudio\Model\Data\Fields;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\App\Bootstrap;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$schema = $om->get(Schema::class);
$sample = $om->get(Sample::class);
$renderer = $om->get(Renderer::class);
foreach (Schema::THEMES as $theme => $name) {
    foreach (['P', 'L'] as $orientation) {
        $sheets = [];
        foreach (['order', 'invoice', 'shipment', 'creditmemo'] as $type) {
            $profile = $schema->validate([
                'type' => $type, 'theme' => $theme, 'orientation' => $orientation,
                'brand' => 'Studio North', 'footer' => 'Studio North', 'footer_2' => 'Service desk',
                'footer_3' => 'Reference {{number}}', 'footer_4' => '{{date}}',
                'column_style' => [
                    'name' => ['label' => 'Item details', 'width' => 25],
                    'qty' => ['label' => 'Units', 'align' => 'center']
                ],
                'sort' => 'qty', 'sort_direction' => 'desc'
            ]);
            $sheets[] = [$profile, $sample->data($type, $profile)];
        }
        $bytes = $renderer->render($sheets);
        $pages = Zend_Pdf::parse($bytes)->pages;
        if (count($pages) !== count($sheets)) {
            throw new RuntimeException('Unexpected sales document pagination for ' . $name . ' ' . $orientation);
        }
        foreach ($pages as $page) {
            $dimensions = [$page->getWidth(), $page->getHeight()];
            if ($orientation === 'L') {
                $dimensions = array_reverse($dimensions);
            }
            if (abs($dimensions[0] - 595.28) > 1 || abs($dimensions[1] - 841.89) > 1) {
                throw new RuntimeException('Unexpected A4 geometry for ' . $name . ' ' . $orientation);
            }
        }
        echo 'PASS ' . $name . ' ' . $orientation . ' sales packet' . PHP_EOL;
    }
}
foreach (['billing' => 1, 'addresses' => 2, 'shipping_gift' => 2] as $preset => $expected) {
    $profile = $schema->validate(['type' => 'order', 'dispatch_preset' => $preset, 'show_gift_message' => true]);
    $data = Fields::sample($sample->data('order'), $profile);
    $bytes = $renderer->render([[$profile, $data]]);
    $reader = new PdfReader(new PdfParser(StreamReader::createByString($bytes)));
    $content = $reader->getPage(1)->getContentStream();
    if (substr_count($content, '[4.535 3.402] 0 d') !== $expected) {
        throw new RuntimeException('Missing cut lines for ' . $preset);
    }
    echo 'PASS ' . $preset . ' detachable labels' . PHP_EOL;
}
