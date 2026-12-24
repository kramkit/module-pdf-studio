<?php
declare(strict_types=1);

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Queue\Access;
use KramKit\PdfStudio\Model\Queue\History;
use KramKit\PdfStudio\Model\Queue\Journal;
use KramKit\PdfStudio\Model\Queue\Policy;
use KramKit\PdfStudio\Model\Queue\Repository;
use KramKit\PdfStudio\Model\Queue\Selection;
use KramKit\PdfStudio\Model\Queue\Worker;
use Magento\Framework\Exception\LocalizedException;

// Run from credits.php --jobs so every operation shares the refund fixture and transaction.
if (PHP_SAPI !== 'cli' || !isset($om, $db, $service, $memo, $settings) || !$db->getTransactionLevel()
    || $resource->getConnection() !== $db) {
    throw new RuntimeException('Run credits.php --jobs on a disposable, single-database installation.');
}
$jobTable = $resource->getTableName('kramkit_pdf_job');
$chunks = $resource->getTableName('kramkit_pdf_chunk');
$events = $resource->getTableName('kramkit_pdf_event');
if ($db->fetchOne($db->select()->from($jobTable, 'job_id')->limit(1))) {
    throw new RuntimeException('Use an empty print queue for this test.');
}
$access = $om->get(Access::class);
$owner = 0;
foreach ($db->fetchCol($db->select()->from($resource->getTableName('admin_user'), 'user_id')->where('is_active = 1')) as $candidate) {
    if ($access->worker((int)$candidate, 'creditmemo', 'xrechnung') && $access->worker((int)$candidate, 'order', 'pdf')) {
        $owner = (int)$candidate;
        break;
    }
}
$check($owner > 0 && !$access->worker(0, 'order', 'pdf'), 'active operator role and absent user');
$policy = new Policy($settings);
$jobs = $om->create(Repository::class, ['policy' => $policy]);
$documents = $om->create(Documents::class, ['settings' => $settings]);
$worker = $om->create(Worker::class, compact('jobs', 'policy', 'documents') + ['electronic' => $service]);
$journal = $om->get(Journal::class);
$selection = $om->get(Selection::class);
$records = $selection->records('creditmemo', [$credit, (int)$shipping->getId()], 0);
$orders = $selection->records('order', [$orderId], 0);
$check(count($records) === 2 && $records[0] === ['id' => $credit, 'store' => $storeId], 'store-aware record selection');
$denied = static function (callable $call) {
    try {
        $call();
    } catch (LocalizedException) {
        return true;
    }
    return false;
};
$content = static function (string $zip, int $count): array {
    $path = tempnam(sys_get_temp_dir(), 'archive');
    try {
        file_put_contents($path, $zip);
        $reader = new ZipArchive();
        if ($reader->open($path) !== true || $reader->numFiles !== $count) {
            throw new RuntimeException('Unexpected ZIP structure.');
        }
        try {
            return array_map(static fn($i) => $reader->getFromIndex($i), range(0, $count - 1));
        } finally {
            $reader->close();
        }
    } finally {
        unlink($path);
    }
};
$before = (int)$db->fetchOne($db->select()->from($events, ['MAX(event_id)']));
$id = $jobs->submit($owner, 'creditmemo', 'xrechnung', $records);
$check($denied(fn() => $jobs->download($owner, $id)) && $denied(fn() => $jobs->operate($owner + 1, $id, 'cancel')),
    'unfinished and foreign job access denied');
(new \KramKit\PdfStudio\Cron\Process($worker))->execute();
$check($jobs->owned($owner, $id)['status'] === 'ready', 'background electronic credit note worker');
$archive = $jobs->download($owner, $id);
$items = $content($archive, 2);
$check($items === [$xml, $shippingXml], 'both credit notes match direct exports byte for byte');
$check($denied(fn() => $jobs->download($owner + 1, $id)), 'ready archive limited to its owner');
$stored = $db->fetchOne($db->select()->from($chunks, 'content')->where('job_id = ?', $id));
$check($stored && !str_contains($stored, $archive) && !str_contains($stored, $number), 'encrypted archive storage');
$config->setValue('kramkit_pdf/invoice/credits', '0', 'store', $storeId);
$check($denied(fn() => $jobs->download($owner, $id)), 'format rechecked at download');
$config->setValue('kramkit_pdf/invoice/credits', '1', 'store', $storeId);
$filter = ['job_id' => (string)$id, 'kind' => 'creditmemo', 'channel' => 'queue', 'format' => 'xrechnung'];
$rows = $journal->events($owner, $filter);
$check(array_column($rows, 'status') === ['downloaded', 'ready', 'started', 'queued']
    && !$journal->events($owner + 1, $filter) && !$journal->events(null, $filter + ['status' => 'failed'])
    && !$journal->events($owner, $filter + ['to' => '2000-01-01'])
    && (int)$db->fetchOne($db->select()->from($events, ['COUNT(*)'])->where('event_id > ?', $before)) === 4,
    'filtered event chain without duplicate per-document entries');
$check(!str_contains(History::csv($rows), $number) && substr_count(History::csv($rows), "\n") === 5, 'CSV header and four metadata-only rows');
if ($area === \Magento\Framework\App\Area::AREA_ADMINHTML) {
    $request = $om->get(\Magento\Framework\App\RequestInterface::class);
    $request->setParam('namespace', 'sales_order_creditmemo_grid');
    $request->setParam('selected', [$credit]);
    $grid = $om->create(Selection::class, ['settings' => $settings]);
    $grid->fromGrid('creditmemo', 0);
    $check($grid->plan()['ids'] === [$credit], 'Magento credit memo grid resolves the selected ID');
    // Isolate template presentation from the CLI process, which has no admin login.
    $viewer = new class($owner) extends Access {
        public function __construct(private int $id) {}
        public function owner(): int { return $this->id; }
        public function audit(): bool { return false; }
        public function permits(string $type, string $format): bool { return true; }
    };
    $history = $om->create(History::class, ['access' => $viewer]);
    $block = $om->get(\Magento\Framework\View\LayoutInterface::class)->createBlock(
        \KramKit\PdfStudio\Block\Adminhtml\Jobs::class,
        'print.jobs.test',
        ['selection' => $grid, 'settings' => $settings, 'access' => $viewer, 'jobs' => $jobs, 'history' => $history]
    );
    $html = html_entity_decode($block->setTemplate('KramKit_PdfStudio::jobs.phtml')->toHtml(), ENT_QUOTES);
    $check(str_contains($html, 'value="creditmemo/xrechnung"') && str_contains($html, 'data-print-events')
        && str_contains($html, 'name="form_key"') && str_contains($html, 'name="ids" value="' . $credit . '"')
        && !str_contains($html, $number), 'Magento renders eligible print options, job actions and metadata-only history');
    $config->setValue('kramkit_pdf/invoice/credits', '0', 'store', $storeId);
    $check(array_keys($block->viewData()['choices']['creditmemo']) === ['pdf', 'bundle'], 'disabled credit exports disappear from the selection');
    $config->setValue('kramkit_pdf/invoice/credits', '1', 'store', $storeId);
    $db->update($table('creditmemo'), ['invoice_id' => null], ['entity_id = ?' => $credit]);
    $grid->fromGrid('creditmemo', 0);
    $check($grid->plan()['creditIssue'] !== null && array_keys($block->viewData()['choices']['creditmemo']) === ['pdf', 'bundle'],
        'unlinked credit memo keeps ordinary PDFs and explains the missing electronic options');
    $db->update($table('creditmemo'), ['invoice_id' => $invoice], ['entity_id = ?' => $credit]);
}
$jobs->operate($owner, $id, 'remove');
$check(!$db->fetchOne($db->select()->from($chunks, 'job_id')->where('job_id = ?', $id))
    && count($journal->events($owner, $filter)) === 5, 'remove deletes contents and retains the audit trail');

foreach ([['order', 'pdf', $orders], ['creditmemo', 'bundle', $records], ['creditmemo', 'facturx', [$records[0]]]] as [$kind, $format, $input]) {
    $id = $jobs->submit($owner, $kind, $format, $input);
    $check($worker->run() === 'ready' && (int)$jobs->owned($owner, $id)['progress'] === count($input), $kind . ' ' . $format . ' progress');
    [$bytes] = $content($jobs->download($owner, $id), 1);
    $check(str_starts_with($bytes, '%PDF-') && match ($format) {
        'bundle' => count(Zend_Pdf::parse($bytes)->pages) >= 2,
        'facturx' => str_contains($bytes, '/Type /EmbeddedFile'),
        default => true
    }, $kind . ' ' . $format . ' archive content');
}
$db->update($jobTable, ['expires_at' => '2001-01-01 00:00:00'], ['job_id = ?' => $id]);
$jobs->maintain();
$check($denied(fn() => $jobs->owned($owner, $id)) && !$db->fetchOne($db->select()->from($chunks, 'job_id')->where('job_id = ?', $id))
    && $journal->events($owner, ['job_id' => (string)$id])[0]['status'] === 'expired', 'expiry purges encrypted chunks');

$id = $jobs->submit($owner, 'order', 'pdf', $orders);
$claimed = $jobs->claim();
$check((int)$claimed['job_id'] === $id && !$jobs->claim(), 'only one worker can claim a job');
$jobs->operate($owner, $id, 'cancel');
$check(!$jobs->progress($claimed, 1) && $jobs->owned($owner, $id)['selection'] === '[]', 'cancel invalidates running lease and releases IDs');
$id = $jobs->submit($owner, 'order', 'pdf', $orders);
$claimed = $jobs->claim();
$db->update($jobTable, ['updated_at' => '2001-01-01 00:00:00'], ['job_id = ?' => $id]);
$jobs->maintain();
$check($jobs->owned($owner, $id)['reason'] === 'stale', 'abandoned jobs can be retried');
$jobs->operate($owner, $id, 'retry');
$second = $jobs->claim();
$check(!$jobs->progress($claimed, 1) && $claimed['lease'] !== $second['lease'], 'late workers cannot overwrite a retry');
$jobs->fail($second, 'file');
$jobs->operate($owner, $id, 'retry');
$config->setValue('kramkit_pdf/delivery/enabled', '0', 'store', $storeId);
$check($worker->run() === 'failed' && $jobs->owned($owner, $id)['reason'] === 'access', 'worker rechecks revoked store access');
$config->setValue('kramkit_pdf/delivery/enabled', '1', 'store', $storeId);
$check($denied(fn() => $jobs->operate($owner, $id, 'retry')) && $worker->run() === 'idle', 'three-attempt limit and idle sweep');

$id = $jobs->submit($owner, 'order', 'pdf', [['id' => 4294967295, 'store' => $storeId]]);
$check($worker->run() === 'failed' && $jobs->owned($owner, $id)['reason'] === 'changed'
    && $denied(fn() => $jobs->download($owner, $id)), 'missing sales record discards the incomplete archive');

// Exercise a multi-chunk round trip including binary whitespace at the very end.
$id = $jobs->submit($owner, 'order', 'pdf', $orders);
$claimed = $jobs->claim();
$path = tempnam(sys_get_temp_dir(), 'archive');
try {
    $payload = "PK\x03\x04" . random_bytes(1100000) . "\r\n\0 ";
    file_put_contents($path, $payload);
    $check($jobs->finish($claimed, $path) && $jobs->download($owner, $id) === $payload, 'binary archive across three storage chunks');
    $db->delete($chunks, ['job_id = ?' => $id, 'piece = ?' => 1]);
    $check($denied(fn() => $jobs->download($owner, $id)), 'missing chunk blocks incomplete downloads');
} finally {
    unlink($path);
}

$bulk = [];
$load = in_array('--stress', $argv, true) ? Policy::MAX_RECORDS : 26;
foreach (range(1, $load) as $index) {
    $record = $insert('order', $identity + [
        'increment_id' => $number . '-B' . $index, 'status' => 'processing',
        'created_at' => '2026-03-20 12:00:00', 'subtotal' => '10.00', 'grand_total' => '10.00'
    ]);
    $insert('order_item', [
        'order_id' => $record, 'product_type' => 'simple', 'name' => 'Notebook',
        'sku' => 'NB-01', 'qty_ordered' => 1, 'price' => '10.00', 'row_total' => '10.00'
    ]);
    $bulk[] = ['id' => $record, 'store' => $storeId];
}
$started = hrtime(true);
$id = $jobs->submit($owner, 'gift', 'bundle', $bulk);
$check($worker->run() === 'ready' && (int)$jobs->owned($owner, $id)['progress'] === $load, 'background group crosses the 25-record boundary');
$parts = $content($jobs->download($owner, $id), (int)ceil($load / 25));
$elapsed = (hrtime(true) - $started) / 1e9;
foreach ($parts as $index => $part) {
    $expected = min(25, $load - 25 * $index);
    $check(count(Zend_Pdf::parse($part)->pages) === $expected, 'gift receipt count in group ' . ($index + 1));
}
printf("Processed %d receipts in %.2f seconds. Test process peak %.1f MiB.\n", $load, $elapsed, memory_get_peak_usage(true) / 1048576);
unset($parts, $part);
$db->update($events, ['created_at' => '2001-01-01 00:00:00'], ['job_id = ?' => $id, 'status = ?' => 'queued']);
$jobs->maintain();
$check((int)$db->fetchOne($db->select()->from($events, ['COUNT(*)'])->where('job_id = ?', $id)) === 3
    && $jobs->owned($owner, $id)['status'] === 'ready', 'expired history is purged independently of active print files');

if (in_array('--all-types', $argv, true)) {
    $shipment = $insert('shipment', [
        'increment_id' => $number . '-SHIPMENT', 'order_id' => $orderId, 'store_id' => $storeId,
        'total_qty' => 1, 'created_at' => '2026-03-20 14:00:00'
    ]);
    $line = $db->fetchRow($db->select()->from($table('order_item'), ['item_id', 'sku', 'name'])
        ->where('order_id = ?', $orderId)->limit(1));
    $insert('shipment_item', [
        'parent_id' => $shipment, 'order_item_id' => $line['item_id'], 'sku' => $line['sku'],
        'name' => $line['name'], 'qty' => 1
    ]);
    $savedOrder = $om->get(\Magento\Sales\Api\OrderRepositoryInterface::class)->get($orderId);
    $packet = \KramKit\PdfStudio\Model\OrderSet::collect('packet', [$savedOrder]);
    $check(array_column($packet, 0) === ['order', 'invoice', 'shipment', 'creditmemo', 'creditmemo'],
        'packet collects both refunds and each related record in sequence');
    foreach (['order_invoices' => 1, 'order_shipments' => 1, 'order_refunds' => 2] as $set => $pages) {
        $setPdf = $documents->render($set, [$savedOrder]);
        $check(count(Zend_Pdf::parse($setPdf)->pages) === $pages,
            $set . ' separate printing from order selection');
    }
    $products = $om->get(\Magento\Catalog\Model\ResourceModel\Product\CollectionFactory::class)->create();
    $products->addStoreFilter($storeId)->setPageSize(1);
    $productId = (int)$products->getFirstItem()->getId();
    if (!$productId) {
        throw new RuntimeException('An existing test product in the default store is required for --all-types.');
    }
    $sources = [
        'order' => $orders, 'creditmemo' => [$records[0]],
        'invoice' => $selection->records('invoice', [$invoice], 0),
        'shipment' => $selection->records('shipment', [$shipment], 0),
        'product' => $selection->records('product', [$productId], $storeId)
    ];
    foreach (Policy::GROUPS as $origin => $types) {
        foreach ($types as $kind) {
            $id = $jobs->submit($owner, $kind, 'bundle', $sources[$origin]);
            $ready = $worker->run() === 'ready';
            $pdf = $ready ? $content($jobs->download($owner, $id), 1)[0] : '';
            $check(str_starts_with($pdf, '%PDF-') && ($kind !== 'packet' || count(Zend_Pdf::parse($pdf)->pages) === 5),
                $kind . ' background PDF');
        }
    }
}
