<?php
declare(strict_types=1);

use KramKit\PdfStudio\Model\Data\CatalogData;
use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Settings;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    throw new RuntimeException('Run this fixture on a disposable developer installation.');
}
$state->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));
$check = static function (bool $valid, string $test): void {
    if (!$valid) {
        throw new RuntimeException('Failed ' . $test);
    }
    echo 'PASS ' . $test . PHP_EOL;
};
$parse = static fn(string $bytes): Zend_Pdf => Zend_Pdf::parse($bytes);
$store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
$id = (int)$store->getId();
$config = $om->create(MutableScopeConfigInterface::class);
$config->setValue('kramkit_pdf/delivery/enabled', '1', 'store', $id);
$documents = $om->create(Documents::class, ['settings' => new Settings($config)]);
$profiles = $om->get(Repository::class);
$schema = $om->get(Schema::class);
$builder = $om->get(CatalogData::class);
$products = [];
foreach ([20, 3, 125, 3, 11] as $i => $price) {
    $products[] = $om->create(Product::class)->setStoreId($id)->setTypeId('simple')
        ->setName('Sample ' . ($i + 1))->setSku('DEMO-' . $i)->setPrice($price)
        ->setDescription('<p>Full details</p>')->setShortDescription('<p>Café &amp; paper</p>{{widget type="test"}}');
}
$profile = $schema->decode(file_get_contents(dirname(__DIR__, 2) . '/examples/catalog-brochure.json'));
$profile = $schema->validate([
    'priority' => 999, 'store_id' => $id, 'sort' => 'price', 'sort_direction' => 'desc',
    'running_header' => 'brand', 'footer_2' => 'Service', 'footer_3' => 'Studio', 'footer_4' => 'Reference {{number}}'
] + $profile);
$items = $builder->build('catalog', $products, $profile, $id)['items'];
$check(array_column($items, 'sku') === ['DEMO-2', 'DEMO-0', 'DEMO-4', 'DEMO-1', 'DEMO-3'],
    'raw price sorting and stable equal values');
$check($items[0]['brochure_text'] === 'Café & paper', 'store text is decoded without product directives');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$db->beginTransaction();
try {
    $record = $profiles->save(0, 0, $profile, 'publish', 'Catalog test');
    $pdf = $documents->render('catalog', $products);
    $check(count($parse($pdf)->pages) === 6, 'published cover and five separate product pages');
    $compact = $schema->validate([
        'brochure_contents' => true, 'brochure_products_per_page' => 3, 'brochure_image' => false
    ] + $profile);
    $volume = $documents->catalogVolume($products, $compact, null);
    $check(count($parse($volume)->pages) === 4, 'private price-free volume contains a cover, contents and two product pages');
    $product = $schema->validate([
        'type' => 'product', 'columns' => ['name', 'price'], 'brochure_cover' => false,
        'column_style' => ['name' => ['width' => 60], 'price' => ['width' => 40]]
    ] + $profile);
    $public = $schema->validate(Schema::publicProduct($product));
    $check($public['sort'] === 'original' && $public['columns'] === ['name'] && !$public['column_style']
        && $builder->build('product', [$products[0]], $public, $id)['items'][0]['price'] === '',
        'public profile removes the price and recalculates table settings');
    $profiles->save(0, 0, $product, 'publish', 'Catalog test');
    $check(count($parse($documents->publicSheet($products[0]))->pages) === 1,
        'published cover-free public product sheet');
    $products[1]->setStoreId($id + 1);
    try {
        $documents->render('catalog', $products);
        throw new RuntimeException('Mixed stores were accepted.');
    } catch (LocalizedException $error) {
        $check($error->getMessage() === (string)__('Select products from a single store view.'), 'mixed stores rejected');
    }
} finally {
    $db->rollBack();
}
$check(!$profiles->all((int)$record['id']), 'test catalog profile rolled back');

$sample = $om->get(Sample::class)->data('invoice');
$renderer = $om->get(Renderer::class);
$first = [['type' => 'invoice', 'orientation' => 'L', 'duplex' => true], $sample];
$second = [['type' => 'invoice', 'paper' => 'A5'], $sample];
$pages = $parse($renderer->render([$first, $second]))->pages;
$check(count($pages) === 3 && $pages[0]->getWidth() === $pages[1]->getWidth()
    && $pages[0]->getHeight() === $pages[1]->getHeight() && $pages[1]->getWidth() > $pages[2]->getWidth(),
    'two-sided bundles preserve the previous sheet size on the blank reverse');
$check(count($parse($renderer->render([$first]))->pages) === 1
    && count($parse($renderer->render([$second, $second]))->pages) === 2,
    'no padding after the last page or in ordinary bundles');
$first[0]['insert_pdf'] = json_decode(file_get_contents(dirname(__DIR__, 2) . '/examples/dispatch-pack.json'), true)['insert_pdf'];
$check(count($parse($renderer->render([$first, $second]))->pages) === 3, 'even page counts need no separator');
