<?php
declare(strict_types=1);

use KramKit\PdfStudio\Controller\Adminhtml\Studio\Brands;
use KramKit\PdfStudio\Controller\Adminhtml\Studio\Preview;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Response\HttpFactory;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    throw new RuntimeException('Run the Brand Kit fixture on a disposable developer installation.');
}
$state->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));

$check = static function (bool $valid, string $test): void {
    if (!$valid) {
        throw new RuntimeException('Failed ' . $test);
    }
    echo 'PASS ' . $test . PHP_EOL;
};
$authorization = new class implements AuthorizationInterface {
    public bool $publish = false;

    public function isAllowed($resource, $privilege = null)
    {
        return $resource === 'KramKit_PdfStudio::edit'
            || ($this->publish && $resource === 'KramKit_PdfStudio::publish');
    }
};
$auth = new class extends Auth {
    public function __construct()
    {
    }

    public function getUser()
    {
        return new DataObject(['user_name' => 'Brand reviewer']);
    }
};
$context = $om->create(Context::class, ['authorization' => $authorization, 'auth' => $auth]);
$post = static function (string $controller, array $fields, int $status) use ($om, $context): string {
    $om->get(RequestInterface::class)->setPostValue($fields);
    $response = $om->get(HttpFactory::class)->create();
    $om->create($controller, ['context' => $context])->execute()->renderResult($response);
    if ($response->getHttpResponseCode() !== $status) {
        throw new RuntimeException('Unexpected Brand Kit status ' . $response->getHttpResponseCode() . ' ' . $response->getBody());
    }
    return $response->getBody();
};
$request = static fn(array $fields, int $status = 200): array =>
    json_decode($post(Brands::class, $fields, $status), true, 16, JSON_THROW_ON_ERROR);
$preview = static fn(array $profile): string => $post(Preview::class, [
    'format' => 'pdf', 'config' => json_encode($profile, JSON_THROW_ON_ERROR)
], 200);

$profiles = $om->get(Repository::class);
$schema = $om->get(Schema::class);
$db = $om->get(ResourceConnection::class)->getConnection();
$db->beginTransaction();
try {
    $source = $profiles->save(0, 0, [
        'name' => 'Regional brand', 'brand' => 'Élan 工房', 'footer' => 'Sample identity', 'show_logo' => false,
        'accent' => '#A44929', 'font' => 'dejavuserif', 'header_rule' => 'double', 'stationery' => 'rail'
    ] + $schema->defaults('order'), 'draft', 'Brand owner');
    $invoice = $profiles->save(0, 0, [
        'name' => 'Invoice brand recipient', 'title' => 'Dispatch invoice', 'group_id' => 3,
        'columns' => ['sku', 'name', 'qty', 'total_incl'], 'show_logo' => false
    ] + $schema->defaults('invoice'), 'publish', 'Profile editor');
    $shipment = $profiles->save(0, 0, ['name' => 'Packing brand recipient', 'show_logo' => false]
        + $schema->defaults('shipment'), 'publish', 'Profile editor');
    $other = $profiles->save(0, 0, ['name' => 'Different store', 'store_id' => 2]
        + $schema->defaults('shipment'), 'publish', 'Profile editor');
    $reviewFields = ['mode' => 'review', 'source_id' => $source['id'], 'source_revision' => $source['revision']];
    $recipients = static fn(array $profiles): array => ['recipients' => json_encode(array_column($profiles, 'id'))];

    $check(isset($request($reviewFields + $recipients([$invoice, $shipment]), 422)['error']),
        'editor role cannot access Brand Kit publication');
    $authorization->publish = true;
    $check(isset($request($reviewFields + $recipients([$invoice, $other]), 422)['error']),
        'recipients must share the brand source store scope');
    $check(isset($request($reviewFields + $recipients([$source]), 422)['error']), 'source cannot target itself');
    $review = $request($reviewFields + $recipients([$invoice, $shipment]));
    $token = $review['token'];
    $check(array_column($review['plan']['recipients'], 'name') === [$invoice['config']['name'], $shipment['config']['name']]
        && array_column($review['plan']['recipients'], 'revision') === [1, 1]
        && array_column($review['plan']['recipients'], 'next_revision') === [2, 2]
        && $profiles->all($invoice['id'])[0]['revision'] === 1, 'review lists the affected names and revisions without writes');
    $proof = $request(['mode' => 'proof', 'token' => $token, 'recipient_id' => $invoice['id']]);
    $beforePdf = $preview($proof['before']);
    $afterPdf = $preview($proof['after']);
    $check($proof['before'] == $invoice['config'] && $proof['after']['brand'] === 'Élan 工房'
        && $proof['after']['title'] === $invoice['config']['title'] && $proof['after']['columns'] === $invoice['config']['columns']
        && $proof['after']['group_id'] === 3 && $proof['after']['header_rule'] === 'double'
        && count(Zend_Pdf::parse($beforePdf)->pages) > 0
        && count(Zend_Pdf::parse($afterPdf)->pages) > 0,
        'normal PDF previews render the original and proposed brand while preserving layout and audience');
    $check(isset($request(['mode' => 'publish', 'token' => $token], 422)['error'])
        && isset($request(['mode' => 'publish', 'token' => str_repeat('0', 48), 'confirmed' => '1'], 422)['error']),
        'publishing requires confirmation and the current review token');
    $check($request(['mode' => 'publish', 'token' => $token, 'confirmed' => '1']) === ['published' => 2, 'linked' => 2],
        'explicit confirmation publishes both recipients and creates links');
    $after = $profiles->all($invoice['id'])[0];
    $check($after['published'] === 2 && $after['history'][0]['author'] === 'Brand reviewer'
        && $after['config'] == $proof['after'] && !$profiles->all($source['id'])[0]['published'],
        'published revision matches the reviewed proof while the source’s draft remains private');
    $links = $request(['mode' => 'links', 'source_id' => $source['id']])['links'];
    $check(count($links) === 2 && array_column($links, 'source_revision') === [1, 1]
        && array_column($links, 'recipient_revision') === [2, 2], 'persisted links identify the applied source and recipient revisions');
    $repeat = $request($reviewFields + $recipients([$invoice, $shipment]));
    $check(array_column($repeat['plan']['recipients'], 'status') === ['unchanged', 'unchanged']
        && $request(['mode' => 'publish', 'token' => $repeat['token'], 'confirmed' => '1']) === ['published' => 0, 'linked' => 0]
        && $profiles->all($invoice['id'])[0]['revision'] === 2, 'an identical application creates no extra revisions');

    $source = $profiles->save($source['id'], 1, ['brand' => 'Second edition'] + $source['config'], 'draft', 'Brand owner');
    $check(isset($request($reviewFields + $recipients([$invoice, $shipment]), 422)['error']),
        'review rejects a stale source revision');
    $reviewFields['source_revision'] = $source['revision'];
    $shipmentLive = $profiles->revision($shipment['id'], 2);
    $profiles->save($shipment['id'], 2, ['title' => 'Unrelated dispatch draft'] + $shipmentLive,
        'draft', 'Profile editor');
    $check(isset($request($reviewFields + $recipients([$invoice, $shipment]), 422)['error']),
        'review rejects a recipient with a pending unrelated draft');
    $profiles->save($shipment['id'], 3, $shipmentLive, 'publish', 'Profile editor');
    $stale = $request($reviewFields + $recipients([$invoice, $shipment]));
    $profiles->save($shipment['id'], 4, ['title' => 'New dispatch draft'] + $shipmentLive, 'draft', 'Profile editor');
    $check(isset($request(['mode' => 'publish', 'token' => $stale['token'], 'confirmed' => '1'], 422)['error'])
        && $profiles->all($invoice['id'])[0] === $after
        && $profiles->all($shipment['id'])[0]['published'] === 4
        && $profiles->all($shipment['id'])[0]['config']['title'] === 'New dispatch draft',
        'a stale recipient prevents the entire batch from publishing and preserves its pending draft');
} finally {
    $db->rollBack();
}
