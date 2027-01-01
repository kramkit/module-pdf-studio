<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Printing;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\Backend\Database;

class Repository
{
    private const TABLE = 'kramkit_pdf_print_destination_job';
    private const MAX_ATTEMPTS = 3;
    private array $held = [];

    public function __construct(private ResourceConnection $resources, private Database $locks)
    {
    }

    public function enqueue(int $store, int $record, array $rule): void
    {
        $fields = ['store_id' => $store, 'record_id' => $record] + array_intersect_key($rule, [
            'event' => true, 'document' => true, 'transport' => true, 'printer' => true
        ]);
        ksort($fields);
        $key = hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
        $this->resources->getConnection()->insertOnDuplicate($this->table(), $fields + [
            'dedupe_key' => $key, 'status' => 'queued', 'available_at' => self::time()
        ], ['dedupe_key']);
    }

    public function process(callable $work): string
    {
        $this->recover();
        $db = $this->resources->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->table())->where('status = ?', 'queued')
            ->where('available_at <= ?', self::time())->order('job_id ASC')->limit(5));
        foreach ($rows as $row) {
            $outcome = $this->locked((int)$row['job_id'], function () use ($db, $row, $work): ?string {
                $change = ['status' => 'rendering', 'lease' => bin2hex(random_bytes(16)),
                    'attempt' => (int)$row['attempt'] + 1, 'updated_at' => self::time()];
                if (!$db->update($this->table(), $change, [
                    'job_id = ?' => $row['job_id'], 'status = ?' => 'queued', 'attempt = ?' => $row['attempt'],
                    'available_at <= ?' => self::time()
                ])) {
                    return null;
                }
                return $work(array_replace($row, $change));
            });
            if ($outcome !== null) {
                return $outcome;
            }
        }
        return 'idle';
    }

    public function sending(array $job): bool
    {
        // The handoff marker must survive any crash after the destination receives the request.
        if ($this->resources->getConnection()->getTransactionLevel() !== 0) {
            throw new \RuntimeException('Automatic print delivery requires an autocommitted handoff marker.');
        }
        return $this->update($job, 'rendering', ['status' => 'sending']);
    }

    public function complete(array $job, string $from, string $status, string $reason, string $reference = ''): string
    {
        if ($status === 'retry') {
            $status = (int)$job['attempt'] < self::MAX_ATTEMPTS ? 'queued' : 'failed';
        }
        $delays = [1 => 60, 2 => 300];
        return $this->update($job, $from, [
            'status' => $status, 'lease' => '', 'reason' => $reason, 'reference' => $reference,
            'available_at' => self::time($status === 'queued' ? ($delays[(int)$job['attempt']] ?? 60) : 0)
        ]) ? $status : 'changed';
    }

    public function listing(?int $id = null): array
    {
        $db = $this->resources->getConnection();
        $select = $db->select()->from($this->table(), ['job_id', 'store_id', 'record_id', 'event', 'document',
            'transport', 'printer', 'status', 'attempt', 'reason', 'reference', 'updated_at']);
        if ($id !== null) {
            $select->where('job_id = ?', $id);
        }
        return $db->fetchAll($select->order('job_id DESC')->limit(50));
    }

    public function retry(int $id): bool
    {
        return (bool)$this->resources->getConnection()->update($this->table(), [
            'status' => 'queued', 'attempt' => 0, 'reason' => '', 'available_at' => self::time(), 'updated_at' => self::time()
        ], ['job_id = ?' => $id, 'status = ?' => 'failed']);
    }

    private function recover(): void
    {
        $db = $this->resources->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->table())
            ->where('status IN (?)', ['rendering', 'sending'])->where('updated_at < ?', self::time(-1800))->limit(100));
        foreach ($rows as $row) {
            $this->locked((int)$row['job_id'], fn() => $row['status'] === 'sending'
                ? $this->complete($row, 'sending', 'uncertain', 'handoff_interrupted')
                : $this->complete($row, 'rendering', 'retry', 'render_interrupted'));
        }
    }

    private function update(array $job, string $from, array $changes): bool
    {
        return (bool)$this->resources->getConnection()->update($this->table(), $changes + ['updated_at' => self::time()], [
            'job_id = ?' => $job['job_id'], 'lease = ?' => $job['lease'], 'status = ?' => $from
        ]);
    }

    private function locked(int $id, callable $work): mixed
    {
        $name = 'kkpdf-print-' . $this->resources->getTablePrefix() . '/' . $id;
        if (isset($this->held[$name]) || !$this->locks->lock($name, 0)) {
            return null;
        }
        $this->held[$name] = true;
        try {
            return $work();
        } finally {
            unset($this->held[$name]);
            $this->locks->unlock($name);
        }
    }

    private function table(): string
    {
        return $this->resources->getTableName(self::TABLE);
    }

    private static function time(int $offset = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offset);
    }
}
