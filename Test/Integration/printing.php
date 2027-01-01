<?php
declare(strict_types=1);

use KramKit\PdfStudio\Model\Printing\Repository;
use KramKit\PdfStudio\Model\Readiness;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$table = $resource->getTableName('kramkit_pdf_print_destination_job');
if ($om->get(State::class)->getMode() !== State::MODE_DEVELOPER
    || $db->fetchOne($db->select()->from($table, 'job_id')->limit(1))) {
    throw new RuntimeException('Use a disposable developer fixture with an empty automatic print queue.');
}
$jobs = $om->get(Repository::class);
$check = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('Failed ' . $label);
    }
    echo 'PASS ' . $label . PHP_EOL;
};
$rule = ['event' => 'order_created', 'document' => 'packing', 'transport' => 'agent', 'printer' => 'fixture'];
$db->beginTransaction();
try {
    $jobs->enqueue(1, 123, $rule);
    $jobs->enqueue(1, 123, $rule);
    $check(count($jobs->listing()) === 1, 'automatic print queue deduplicates record and destination');
    $id = (int)$jobs->listing()[0]['job_id'];
    $outcome = $jobs->process(static function (array $job) use ($jobs, $check): string {
        $check($job['status'] === 'rendering' && $job['attempt'] === 1 && $job['lease'] !== '', 'job claimed once');
        $check($jobs->process(static fn() => 'unexpected') === 'idle', 'no nested claim');
        try {
            $jobs->sending($job);
            throw new RuntimeException('No uncommitted handoffs are allowed.');
        } catch (RuntimeException $error) {
            $check(str_contains($error->getMessage(), 'autocommitted'), 'handoff requires a committed queue marker');
        }
        return $jobs->complete($job, 'rendering', 'failed', 'fixture');
    });
    $check($outcome === 'failed' && $jobs->retry($id) && !$jobs->retry($id), 'retry changes only a failed job');
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $outcome = $jobs->process(static function (array $job) use ($jobs, $check, $attempt): string {
            $check($job['attempt'] === $attempt, 'retry attempt ' . $attempt . ' claimed once');
            return $jobs->complete($job, 'rendering', 'retry', 'fixture');
        });
        if ($attempt < 3) {
            $check($outcome === 'queued' && $jobs->process(static fn() => 'unexpected') === 'idle', 'retry waits for backoff');
            $db->update($table, ['available_at' => '2020-01-01 00:00:00'], ['job_id = ?' => $id]);
        } else {
            $check($outcome === 'failed' && $jobs->retry($id), 'exhausted retries require manual requeue');
        }
    }
    $db->update($table, ['status' => 'sending', 'updated_at' => '2020-01-01 00:00:00'], ['job_id = ?' => $id]);
    $check($jobs->process(static fn() => 'unexpected') === 'idle' && $jobs->listing($id)[0]['status'] === 'uncertain'
        && !$jobs->retry($id), 'unverified handoffs cannot be retried');
    $probe = $om->get(Readiness::class);
    $cron = $resource->getTableName('cron_schedule');
    $batch = 'kramkit_pdf_studio_process';
    $destinations = 'kramkit_pdf_studio_print_destinations';
    $db->update($cron, ['status' => 'missed'], ['job_code IN (?)' => [$batch, $destinations], 'status = ?' => 'success']);
    $success = ['status' => 'success', 'finished_at' => gmdate('Y-m-d H:i:s')];
    $db->insert($cron, ['job_code' => $batch] + $success);
    foreach ([false, true] as $strict) {
        $issues = array_values(array_filter($probe->inspect($strict), static fn($m) => $m[0] !== 'PASS'));
        $check(count($issues) === 1 && $issues[0][0] === ($strict ? 'FAIL' : 'WARN')
            && str_contains($issues[0][1], $destinations), 'missing destination cron ' . ($strict ? 'fails' : 'warns'));
    }
    $db->insert($cron, ['job_code' => $destinations] + $success);
    $check(!array_diff(array_column($probe->inspect(true), 0), ['PASS']), 'both print workers ready');
} finally {
    $db->rollBack();
}
$check(!$jobs->listing(), 'automatic print fixture rolled back without sending a document');
