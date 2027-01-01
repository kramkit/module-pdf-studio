<?php
declare(strict_types=1);

use KramKit\PdfStudio\Block\Adminhtml\Studio;
use KramKit\PdfStudio\Controller\Adminhtml\Studio\Preview;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Response\HttpFactory;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    throw new RuntimeException('Run the designer fixture on a disposable developer installation.');
}
$state->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));
$check = static function (bool $valid, string $test): void {
    if (!$valid) {
        throw new RuntimeException('Failed ' . $test);
    }
    echo 'PASS ' . $test . PHP_EOL;
};
$page = $om->create(\KramKit\PdfStudio\Controller\Adminhtml\Studio\Index::class);
$om->get(\Magento\Csp\Model\Collector\ControllerCollector::class)->setCurrentActionInstance($page);
$policies = $om->get(\Magento\Csp\Api\PolicyCollectorInterface::class)->collect();
$frame = array_values(array_filter($policies, static fn($policy) => $policy->getId() === 'frame-src'));
$check(count($frame) === 1 && str_contains($frame[0]->getValue(), 'blob:') && str_contains($frame[0]->getValue(), "'self'"),
    'Studio permits local PDF frames while preserving existing frame sources');
$schema = $om->get(Schema::class);
$profiles = $om->get(Repository::class);
$preview = static function (array $profile, string $format, int $status = 200) use ($om): string {
    $request = $om->get(RequestInterface::class);
    $request->setPostValue(['format' => $format, 'config' => json_encode($profile, JSON_THROW_ON_ERROR)]);
    $result = $om->create(Preview::class)->execute();
    $response = $om->get(HttpFactory::class)->create();
    $result->renderResult($response);
    if ($response->getHttpResponseCode() !== $status) {
        throw new RuntimeException('Unexpected preview response for ' . $format . ' (' . $response->getHttpResponseCode() . ')');
    }
    return $response->getBody();
};
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$table = $resource->getTableName('kramkit_pdf_profile');
$db->beginTransaction();
try {
    $examples = [];
    foreach (glob(dirname(__DIR__, 2) . '/examples/*.json') as $path) {
        $key = basename($path, '.json');
        $profile = $schema->decode(file_get_contents($path));
        $examples[$key] = $profile;
        $result = json_decode($preview($profile, 'layout_check'), true, 16, JSON_THROW_ON_ERROR);
        $check($result['config'] == $profile && count($result['pages']) === ($key === 'branded-dispatch' ? 2 : 0)
            && count($result['insertPages']) === ($key === 'dispatch-pack' ? 1 : 0),
            $key . ' editor validation and geometry');
        $pdf = $preview($profile, 'pdf');
        $pageCount = count(Zend_Pdf::parse($pdf)->pages);
        $check(match ($key) {
            'dispatch-pack' => $pageCount === 2,
            'catalog-brochure' => $pageCount === 1 + count($om->get(\KramKit\PdfStudio\Model\Layout\Sample::class)->data('catalog')['items']),
            default => $pageCount >= 1
        }, $key . ' Magento PDF preview');
    }
    // Exercise the admin action boundaries without a web session or a persisted test administrator.
    $auth = new class extends \Magento\Backend\Model\Auth {
        public function __construct()
        {
        }

        public function getUser()
        {
            return new \Magento\Framework\DataObject(['user_name' => 'Studio editor']);
        }
    };
    $authorization = new class implements \Magento\Framework\AuthorizationInterface {
        public bool $publish = false;

        public function isAllowed($resource, $privilege = null)
        {
            return $resource === 'KramKit_PdfStudio::edit'
                || ($this->publish && $resource === 'KramKit_PdfStudio::publish');
        }
    };
    $context = $om->create(\Magento\Backend\App\Action\Context::class, [
        'authorization' => $authorization, 'auth' => $auth
    ]);
    $post = static function (string $controller, array $post, int $status = 200) use ($om, $context): array {
        $om->get(RequestInterface::class)->setPostValue($post);
        $result = $om->create($controller, ['context' => $context])->execute();
        $response = $om->get(HttpFactory::class)->create();
        $result->renderResult($response);
        if ($response->getHttpResponseCode() !== $status) {
            throw new RuntimeException('Unexpected editor response for ' . $controller);
        }
        return json_decode($response->getBody(), true, 24, JSON_THROW_ON_ERROR);
    };
    $sheet = $examples['catalog-brochure'];
    $sheet['footer_2'] = 'Studio reference {{number}}';
    $sheet['column_style']['sku'] += ['width' => 28, 'align' => 'center'];
    $postData = ['id' => 0, 'revision' => 0, 'config' => json_encode($sheet, JSON_THROW_ON_ERROR)];
    $save = \KramKit\PdfStudio\Controller\Adminhtml\Studio\Save::class;
    $draft = $post($save, ['mode' => 'draft'] + $postData)['profile'];
    $check($draft['revision'] === 1 && !$draft['published'] && $draft['config'] == $sheet,
        'editor action saves a draft with headings, alignment and multiple footer blocks');
    $postData['id'] = $draft['id'];
    $postData['revision'] = 1;
    $check(isset($post($save, ['mode' => 'publish'] + $postData, 422)['error'])
        && isset($post($save, ['mode' => 'disable'] + $postData, 422)['error'])
        && $profiles->all($draft['id'])[0]['revision'] === 1, 'draft role cannot publish or withdraw a layout');
    $check(isset($post(Preview::class, ['entity_id' => 1, 'format' => 'pdf'] + $postData, 422)['error']),
        'editor-only role cannot preview a specific product');
    $authorization->publish = true;
    $live = $post($save, ['mode' => 'publish'] + $postData)['profile'];
    $check($live['published'] === 2 && $live['history'][0]['author'] === 'Studio editor',
        'publish action attributes the revision to its editor');
    $history = $post(\KramKit\PdfStudio\Controller\Adminhtml\Studio\History::class, $postData);
    $check($history['config'] == $sheet, 'history action returns the original draft');
    $postData['revision'] = 2;
    $check(!$post($save, ['mode' => 'disable'] + $postData)['profile']['published'],
        'publisher can withdraw the published edition');
    $pack = $profiles->save(0, 0, $examples['dispatch-pack'], 'draft', 'Studio test');
    $dispatch = $examples['branded-dispatch'];
    $record = $profiles->save(0, 0, $dispatch, 'draft', 'Studio test');
    $id = $record['id'];
    $studio = json_decode($om->create(Studio::class)->getStudioJson(), true, 24, JSON_THROW_ON_ERROR);
    $rows = array_column($studio['profiles'], null, 'id');
    $row = $rows[$id];
    $check($rows[$pack['id']]['loadRevision'] && $rows[$pack['id']]['config']['insert_pdf'] === ''
        && $profiles->revision($pack['id'], 1) == $examples['dispatch-pack'], 'insert loads only on revision request');
    $groups = array_column($studio['catalog'], 'source');
    $builtIn = ['product', 'item', 'document', 'order', 'shipping', 'customer'];
    $check(array_slice($groups, 0, 6) === $builtIn && count($groups) === count(array_unique($groups))
        && !array_diff($groups, [...$builtIn, 'custom_order', 'custom_item']) && count($studio['collections']) === 25
        && count($studio['barcodes']) === count(\KramKit\PdfStudio\Model\Layout\Barcode::TYPES) && count($studio['labelTypes']) === 6,
        'Magento attribute collection and editor choices');
    $check($row['loadRevision'] && $row['config']['background_pdf'] === '', 'initial editor data omits background bytes');
    $profiles->save($id, 1, ['background_pdf' => '', 'background_name' => ''] + $dispatch, 'draft', 'Studio test');
    $check($profiles->revision($id, 1) == $dispatch && $profiles->revision($id, 2)['background_pdf'] === '',
        'immutable artwork and source across draft revisions');
    $check(isset(json_decode($preview(['source_html' => '<img src="file"/>'] + $dispatch, 'layout_check', 422), true)['error']),
        'unsupported HTML returns a validation error');
    $hybrid = ['insert_pdf' => $examples['dispatch-pack']['insert_pdf'], 'dispatch_preset' => 'reference',
        'source_enabled' => true, 'source_html' => 'Custom {{content}}', 'background_pdf' => $dispatch['background_pdf']]
        + $examples['tax-invoice'];
    $check(isset(json_decode($preview($hybrid, 'layout_check', 422), true)['error']),
        'the designer rejects overlapping QR and detachable label areas');
    $hybrid['layers'][0]['y'] = 204;
    $pdf = $preview($hybrid, 'facturx');
    $check(count(Zend_Pdf::parse($pdf)->pages) === 1 && str_contains($pdf, gzcompress($preview($hybrid, 'facturx_xml')))
        && substr_count($pdf, '/Type /EmbeddedFile') === 1 && str_contains($pdf, '<pdfaid:part>3</pdfaid:part>'),
        'designer settings preserve the hybrid attachment');
} finally {
    $db->rollBack();
}
$check(!$db->fetchOne($db->select()->from($table, 'profile_id')->where('profile_id IN (?)', [$id, $pack['id'], $draft['id']])), 'designer drafts rolled back');
