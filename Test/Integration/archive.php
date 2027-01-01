<?php
declare(strict_types=1);

use KramKit\PdfStudio\Console\Command\ArchiveExport;
use KramKit\PdfStudio\Console\Command\ArchivePurge;
use KramKit\PdfStudio\Model\Archive\Originals;
use KramKit\PdfStudio\Model\Archive\Unavailable;
use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Queue\Access;
use KramKit\PdfStudio\Model\Queue\DocumentCenter;
use KramKit\PdfStudio\Model\Queue\Journal;
use KramKit\PdfStudio\Model\Settings;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use KramKit\PdfStudio\Plugin\NativePdf;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Model\Order\Invoice;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Tester\CommandTester;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    throw new RuntimeException('Run the archive fixture on a disposable developer installation.');
}
$state->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));
$check = static function (bool $valid, string $test): void {
    if (!$valid) {
        throw new RuntimeException('Failed ' . $test);
    }
    echo 'PASS ' . $test . PHP_EOL;
};
$unavailable = static function (callable $call): bool {
    try {
        $call();
    } catch (Unavailable) {
        return true;
    }
    return false;
};
$storeId = (int)$om->get(StoreManagerInterface::class)->getDefaultStoreView()?->getId();
$config = $om->create(MutableScopeConfigInterface::class);
$config->setValue('kramkit_pdf/delivery/enabled', '1', 'store', $storeId);
$config->setValue('kramkit_pdf/delivery/native', 'invoice', 'store', $storeId);
$config->setValue('kramkit_pdf/archive/enabled', '0', 'store', $storeId);
$settings = new Settings($config);
$archive = $om->create(Originals::class, ['settings' => $settings]);
$documents = $om->create(Documents::class, compact('settings', 'archive'));
$native = $om->create(NativePdf::class, compact('settings', 'documents'));
$nativeInvoice = $om->get(\Magento\Sales\Model\Order\Pdf\Invoice::class);
$dispatchNative = static fn(array $invoices) => $native->aroundGetPdf(
    $nativeInvoice,
    static fn() => throw new RuntimeException('Unexpected native fallback.'),
    $invoices
)->render();

$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection('sales');
if ($db !== $resource->getConnection() || !$storeId) {
    throw new RuntimeException('The archive fixture requires a store view and a single database transaction.');
}
$table = static fn(string $name) => $resource->getTableName('sales_' . $name);
$insert = static function (string $name, array $fields) use ($db, $table): int {
    $db->insert($table($name), $fields);
    return (int)$db->lastInsertId($table($name));
};
$archiveTable = $resource->getTableName('kramkit_pdf_original');
$archiveRow = static fn(int $id) => $db->fetchRow($db->select()->from($archiveTable)->where('invoice_id = ?', $id));
$number = 'ARC-' . bin2hex(random_bytes(5));
$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Could not create the private test output directory.');
}
$file = $directory . DIRECTORY_SEPARATOR . 'invoice.pdf';
$db->beginTransaction();
try {
    $totals = ['store_id' => $storeId, 'subtotal' => '20.00', 'tax_amount' => '4.00', 'grand_total' => '24.00'];
    $orderId = $insert('order', $totals + [
        'increment_id' => $number, 'status' => 'processing', 'order_currency_code' => 'EUR', 'base_currency_code' => 'EUR'
    ]);
    $address = $insert('order_address', [
        'parent_id' => $orderId, 'firstname' => 'Zoë', 'lastname' => 'Müller', 'address_type' => 'billing',
        'street' => 'Am Markt 1', 'city' => 'Berlin', 'postcode' => '10115', 'country_id' => 'DE'
    ]);
    $db->update($table('order'), ['billing_address_id' => $address], ['entity_id = ?' => $orderId]);
    $payment = 'test_' . bin2hex(random_bytes(5));
    $insert('order_payment', ['parent_id' => $orderId, 'method' => $payment]);
    $item = $insert('order_item', [
        'order_id' => $orderId, 'product_type' => 'simple', 'name' => 'Notebook', 'sku' => 'NB-01',
        'qty_ordered' => 2, 'price' => '10.00', 'row_total' => '20.00'
    ]);
    $invoices = $om->get(InvoiceRepositoryInterface::class);
    $makeInvoice = static function (string $suffix) use (
        $invoices, $insert, $totals, $address, $orderId, $item, $number
    ): Invoice {
        $id = $insert('invoice', $totals + [
            'increment_id' => $number . $suffix, 'order_id' => $orderId, 'state' => Invoice::STATE_PAID,
            'billing_address_id' => $address
        ]);
        $insert('invoice_item', [
            'parent_id' => $id, 'order_item_id' => $item, 'name' => 'Notebook', 'sku' => 'NB-01',
            'qty' => 1, 'price' => '10.00', 'row_total' => '10.00'
        ]);
        return $invoices->get($id);
    };
    $first = $makeInvoice('-1');
    $firstId = (int)$first->getEntityId();
    $second = $makeInvoice('-2');
    $secondId = (int)$second->getEntityId();
    $profiles = $om->get(Repository::class);
    $profile = $om->get(Schema::class)->defaults('invoice');
    $profile['store_id'] = $storeId;
    $profile['payment_method'] = $payment;
    $profile['priority'] = 999;
    $profile['show_logo'] = false;
    $profile['title'] = 'First edition';
    $profileId = (int)$profiles->save(0, 0, $profile, 'publish', 'Fixture')['id'];
    $check(str_starts_with($documents->render('invoice', [$first]), '%PDF-') && !$archiveRow($firstId),
        'ordinary rendering with archive disabled leaves no archive row');
    $config->setValue('kramkit_pdf/archive/enabled', '1', 'store', $storeId);
    $check(str_starts_with($documents->preview($profile, $first), '%PDF-') && !$archiveRow($firstId),
        'profile previews do not issue originals');
    $draft = $om->create(Invoice::class);
    $draft->setStoreId($storeId);
    $check($unavailable(fn() => $archive->issue($draft, static fn() => '%PDF-draft')), 'drafts cannot issue originals');
    $check($unavailable(fn() => $archive->issue($first, static fn() => throw new RuntimeException('fixture')))
        && !$archiveRow($firstId), 'failed rendering leaves the first issuance available for retry');
    $original = $documents->render('invoice', [$first]);
    $event = $om->get(Journal::class)->events(null, ['kind' => 'invoice'], 0, 1)[0];
    $check((int)$event['record_id'] === $firstId && (int)$event['store_id'] === $storeId
        && (int)$event['profile_id'] === $profileId && (int)$event['profile_revision'] === 1,
        'document history records the resolved edition and exact source record');
    $access = new class extends Access {
        public bool $allow = false;
        public bool $audit = false;
        public function __construct()
        {
        }
        public function permits(string $type, string $format): bool
        {
            return $this->allow;
        }
        public function audit(): bool
        {
            return $this->audit;
        }
    };
    $center = new DocumentCenter($resource, $access, $settings);
    $check($center->decorate([$event]) === [$event], 'document references require current source permission');
    $access->allow = true;
    $row = $center->decorate([$event])[0];
    $check($row['reference'] === $first->getIncrementId() && $row['printable'] && !$row['original'],
        'operator can reprint while original access still requires audit');
    $access->audit = true;
    $check($center->decorate([$event])[0]['original']
        && !isset($center->decorate([array_replace($event, ['store_id' => $storeId + 1])])[0]['reference']),
        'auditor sees the preserved invoice in its own store only');
    $identity = new class implements UserContextInterface {
        public int $id = 41;
        public int $kind = self::USER_TYPE_CUSTOMER;
        public function getUserId(): int
        {
            return $this->id;
        }
        public function getUserType(): int
        {
            return $this->kind;
        }
    };
    $stores = $om->get(StoreManagerInterface::class);
    $before = $stores->getStore();
    $stores->setCurrentStore($storeId);
    $account = $om->create(\KramKit\PdfStudio\Api\CustomerDocumentInterface::class,
        ['user' => $identity, 'settings' => $settings, 'documents' => $documents]);
    $denied = static function (string $type = 'invoice', string $format = 'pdf') use ($account, $firstId): bool {
        try {
            $account->download($type, $firstId, $format);
            return false;
        } catch (NoSuchEntityException) {
            return true;
        }
    };
    $order = $om->get(\Magento\Sales\Api\OrderRepositoryInterface::class)->get($orderId);
    $order->setCustomerId($identity->id);
    try {
        $check($denied(), 'disabled account channel denies API downloads');
        $config->setValue('kramkit_pdf/delivery/account', 'invoice', 'store', $storeId);
        $check(base64_decode($account->download('invoice', $firstId), true) === $original,
            'authenticated account service returns exact issued bytes');
        $identity->kind = UserContextInterface::USER_TYPE_GUEST;
        $check($denied(), 'guest account service access denied');
        $identity->kind = UserContextInterface::USER_TYPE_CUSTOMER;
        $identity->id++;
        $check($denied(), 'another account cannot request a document by ID');
        $identity->id--;
        $check($denied('packing') && $denied('invoice', 'unknown') && $denied('invoice', 'facturx'),
            'internal documents, unknown formats and disabled electronic formats are unavailable');
        $order->setStoreId($storeId + 1);
        $check($denied(), 'different order store denied');
        $order->setStoreId($storeId)->setStatus('internal_only');
        $check($denied(), 'hidden order status denied');
    } finally {
        $order->setStoreId($storeId)->setStatus('processing')->setCustomerId(null);
        $stores->setCurrentStore($before);
    }
    $record = $archiveRow($firstId);
    $check($record && (int)$record['bytes'] === strlen($original) && (int)$record['store_id'] === $storeId
        && !str_contains($record['content'], '%PDF-') && !str_contains($record['content'], $number),
        'issued PDF is bound to the invoice and stored encrypted');
    $profile['title'] = 'Second edition';
    $profiles->save($profileId, 1, $profile, 'publish', 'Fixture');
    $check($documents->preview($profile, $first) !== $original && $documents->render('invoice', [$first]) === $original
        && $archive->export($storeId, $firstId) === $original, 'design changes preserve every original byte');
    $check($dispatchNative([$first]) === $original, 'native printing returns the preserved bytes');
    $bundle = $documents->render('invoice', [$first, $second]);
    $check(count(Zend_Pdf::parse($bundle)->pages) === 2 && $archive->export($storeId, $firstId) === $original
        && $archive->export($storeId, $secondId) !== $original, 'batch uses independently preserved invoice originals');
    $check($unavailable(fn() => $archive->export($storeId + 1, $firstId))
        && !$archive->purge($storeId + 1, $firstId), 'a different store cannot read or purge the original');

    $export = new CommandTester(new ArchiveExport($archive));
    $purge = new CommandTester(new ArchivePurge($archive));
    $selection = ['invoice-id' => (string)$firstId, 'store-id' => (string)$storeId];
    $config->setValue('kramkit_pdf/archive/enabled', '0', 'store', $storeId);
    $check($export->execute($selection + ['file' => $file]) === 0 && file_get_contents($file) === $original
        && (fileperms($file) & 0777) === 0600, 'operator export is private and exact even with issuance disabled');
    $check($export->execute($selection + ['file' => $file]) !== 0 && file_get_contents($file) === $original,
        'operator export cannot overwrite an existing file');
    $check($purge->execute($selection) !== 0 && $archiveRow($firstId)['purged_at'] === null,
        'purge requires explicit confirmation');
    $check($purge->execute($selection + ['--confirm' => true]) === 0 && $archiveRow($firstId)['content'] === null
        && $archiveRow($firstId)['purged_at'] !== null && $unavailable(fn() => $archive->export($storeId, $firstId)),
        'purge removes the encrypted bytes and preserves the issuance marker');
    $config->setValue('kramkit_pdf/archive/enabled', '1', 'store', $storeId);
    $check($unavailable(fn() => $documents->render('invoice', [$first])), 'a purged original is not recreated');
    $db->delete($table('invoice'), ['entity_id = ?' => $secondId]);
    $check(!$archiveRow($secondId), 'deleting an invoice removes its archived data');
} finally {
    try {
        $db->rollBack();
    } finally {
        if (is_file($file)) {
            unlink($file);
        }
        rmdir($directory);
    }
}
$check(!$archiveRow($firstId) && !$archiveRow($secondId), 'archive fixture rollback removed all test records');
