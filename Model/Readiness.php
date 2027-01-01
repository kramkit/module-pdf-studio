<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;

/** Read-only deployment checks. Keep sales data, encryption material and record IDs out of CLI output. */
class Readiness
{
    private const TABLES = [
        'profile' => ['profile_id', 'revision', 'published', 'live_type'],
        'revision' => ['profile_id', 'revision', 'payload', 'operation', 'author', 'created_at'],
        'job' => ['job_id', 'owner_id', 'lease', 'status', 'selection', 'expires_at', 'updated_at', 'progress', 'attempt'],
        'chunk' => ['job_id', 'piece', 'content'],
        'original' => ['invoice_id', 'order_id', 'store_id', 'issued_at', 'purged_at', 'bytes', 'content'],
        'brand_link' => ['source_profile_id', 'source_revision', 'recipient_profile_id', 'recipient_revision', 'store_id'],
        'electronic_original' => ['store_id', 'document_type', 'entity_id', 'format', 'order_id', 'bytes', 'content', 'issued_at', 'purged_at'],
        'print_destination_job' => ['job_id', 'store_id', 'record_id', 'dedupe_key', 'printer', 'status', 'lease', 'available_at'],
        'event' => ['record_id', 'store_id', 'profile_id', 'profile_revision', 'event_id', 'job_id', 'kind', 'format', 'status', 'owner_id', 'created_at', 'channel']
    ];

    public function __construct(private ResourceConnection $resource, private EncryptorInterface $encryptor)
    {
    }

    /** Return a severity and an actionable message for each check. */
    public function inspect(bool $requireCron): array
    {
        $messages = [];
        foreach (self::TABLES as $short => $required) {
            $name = 'kramkit_pdf_' . $short;
            try {
                $db = $this->resource->getConnection(in_array($short, ['original', 'electronic_original'], true) ? 'sales' : 'default');
                $table = $this->resource->getTableName($name);
                if ($db->isTableExists($table) && !array_diff($required, array_keys($db->describeTable($table)))) {
                    continue;
                }
            } catch (\Throwable) {
                // A failed inspection must not reveal server configuration.
            }
            $messages[] = ['FAIL', 'Check ' . $name . ' and apply the module schema upgrade.'];
        }
        if (!$messages) {
            $messages[] = ['PASS', 'Nine PDF Studio tables and required columns are accessible.'];
            try {
                $db = $this->resource->getConnection();
                $now = time();
                $stalled = $db->fetchOne($db->select()->from($this->resource->getTableName('kramkit_pdf_job'), 'job_id')
                    ->where('status IN (?)', ['running', 'queued'])
                    ->where('updated_at < ?', gmdate('Y-m-d H:i:s', $now - 1800))->limit(1));
                $messages[] = $stalled
                    ? ['WARN', 'A print job has waited over 30 minutes. Check the worker and queue.']
                    : ['PASS', 'No active print jobs idle for more than 30 minutes.'];
                foreach ([
                    'kramkit_pdf_studio_process' => 'batch print',
                    'kramkit_pdf_studio_print_destinations' => 'automatic printing'
                ] as $code => $worker) {
                    $recent = $db->fetchOne($db->select()->from($this->resource->getTableName('cron_schedule'), 'schedule_id')
                        ->where('job_code = ?', $code)->where('status = ?', 'success')
                        ->where('finished_at >= ?', gmdate('Y-m-d H:i:s', $now - 900))
                        ->where('finished_at <= ?', gmdate('Y-m-d H:i:s', $now))->limit(1));
                    $messages[] = $recent
                        ? ['PASS', 'Magento cron completed the ' . $worker . ' worker in the last 15 minutes.']
                        : [$requireCron ? 'FAIL' : 'WARN', 'No recent ' . $worker . ' success. Check cron job ' . $code . '.'];
                }
            } catch (\Throwable) {
                $messages[] = ['FAIL', 'Unable to inspect the print queue or cron schedule.'];
            }
        }
        try {
            $sample = bin2hex(random_bytes(24));
            $cipher = $this->encryptor->encrypt($sample);
            $verified = $cipher && $cipher !== $sample && $this->encryptor->decrypt($cipher) === $sample;
        } catch (\Throwable) {
            $verified = false;
        }
        $messages[] = $verified
            ? ['PASS', 'Magento encryption round trip succeeded.']
            : ['FAIL', 'Check Magento encryption before enabling the queue or invoice archive.'];
        return $messages;
    }
}
