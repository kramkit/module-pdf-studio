<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Queue;

use KramKit\PdfStudio\Model\Profile\Repository as Profiles;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\Backend\Database;

class Repository
{
    private const TABLE = 'kramkit_pdf_job';
    private const CHUNKS = 'kramkit_pdf_chunk';
    private const PIECE = 524288;
    private array $activeLocks = [];

    public function __construct(
        private ResourceConnection $db,
        private ScopeConfigInterface $config,
        private EncryptorInterface $encryptor,
        private Policy $policy,
        private Journal $journal,
        private Profiles $profiles,
        private Database $locks
    ) {
    }

    public function submit(int $owner, string $type, string $format, array $records): int
    {
        $this->policy->validate($type, $format, $records);
        if ($owner < 1) {
            throw new LocalizedException(__('Sign in before queuing a print job.'));
        }
        $profiles = $this->profiles->publishedSnapshot(Policy::layoutTypes($type), Payload::MAX_REVISIONS);
        $hours = max(1, min(168, (int)($this->config->getValue('kramkit_pdf/history/hours') ?: 24)));
        $data = [
            'owner_id' => $owner, 'kind' => $type, 'format' => $format, 'status' => 'queued',
            'total' => count($records), 'selection' => Payload::encode($records, $profiles),
            'attempt' => 0, 'progress' => 0, 'lease' => '', 'reason' => '', 'bytes' => 0,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + $hours * 3600)
        ];
        $db = $this->db->getConnection();
        $table = $this->db->getTableName(self::TABLE);
        $db->insert($table, $data);
        $data['job_id'] = (int)$db->lastInsertId($table);
        $this->journal->record($data, 'queued');
        return $data['job_id'];
    }

    public function listing(int $owner, int $offset = 0): array
    {
        $db = $this->db->getConnection();
        return $db->fetchAll($db->select()->from($this->db->getTableName(self::TABLE), [
            'job_id', 'kind', 'format', 'total', 'bytes', 'progress', 'status', 'attempt', 'reason',
            'created_at', 'updated_at', 'expires_at'
        ])->where('owner_id = ?', $owner)->where('expires_at > ?', gmdate('Y-m-d H:i:s'))
            ->order('job_id DESC')->limit(26, max(0, $offset)));
    }

    public function owned(int $owner, int $id): array
    {
        $db = $this->db->getConnection();
        $job = $db->fetchRow($db->select()->from($this->db->getTableName(self::TABLE))
            ->where('owner_id = ?', $owner)->where('job_id = ?', $id)->where('expires_at > ?', gmdate('Y-m-d H:i:s')));
        if (!$job || $owner < 1) {
            throw new LocalizedException(__('The job is unavailable or has expired.'));
        }
        return $job;
    }

    /** Compare and swap prevents simultaneous cron and CLI claims from sharing an output. */
    public function claim(): ?array
    {
        foreach ($this->queued() as $job) {
            if ($claimed = $this->claimRow($job)) {
                return $claimed;
            }
        }
        return null;
    }

    /** Hold the same lock used by maintenance from before claiming through completion. */
    public function process(callable $build): string
    {
        foreach ($this->queued() as $job) {
            $outcome = $this->withLock($job, function () use ($job, $build): ?string {
                $claimed = $this->claimRow($job);
                return $claimed ? $build($claimed) : null;
            });
            if ($outcome !== null) {
                return $outcome;
            }
        }
        return 'idle';
    }

    private function queued(): array
    {
        $db = $this->db->getConnection();
        return $db->fetchAll($db->select()->from($this->db->getTableName(self::TABLE))->where('status = ?', 'queued')
            ->where('expires_at > ?', gmdate('Y-m-d H:i:s'))->order('job_id ASC')->limit(5));
    }

    private function claimRow(array $job): ?array
    {
        $db = $this->db->getConnection();
        $now = gmdate('Y-m-d H:i:s');
        $change = [
            'status' => 'running', 'lease' => bin2hex(random_bytes(16)), 'attempt' => (int)$job['attempt'] + 1,
            'updated_at' => $now
        ];
        if ($db->update($this->db->getTableName(self::TABLE), $change, [
            'job_id = ?' => $job['job_id'], 'status = ?' => 'queued', 'attempt = ?' => $job['attempt'], 'expires_at > ?' => $now
        ])) {
            $this->journal->record($job, 'started');
            return array_replace($job, $change);
        }
        return null;
    }

    private function withLock(array $job, callable $work): mixed
    {
        // Database locks are shared across workers and last for the lifetime of the connection.
        $name = 'kkpdf-job-' . $this->db->getTablePrefix() . '/' . (int)$job['job_id'];
        if (isset($this->activeLocks[$name]) || !$this->locks->lock($name, 0)) {
            return null;
        }
        $this->activeLocks[$name] = true;
        try {
            return $work();
        } finally {
            unset($this->activeLocks[$name]);
            $this->locks->unlock($name);
        }
    }

    public function progress(array $job, int $count): bool
    {
        return $this->changeClaim($job, ['progress' => $count]);
    }

    public function fail(array $job, string $code): void
    {
        if ($this->changeClaim($job, ['status' => 'failed', 'lease' => '', 'reason' => $code])) {
            $this->journal->record($job, 'failed');
        }
    }

    private function changeClaim(array $job, array $change): bool
    {
        return (bool)$this->db->getConnection()->update($this->db->getTableName(self::TABLE),
            $change + ['updated_at' => gmdate('Y-m-d H:i:s')], [
                'job_id = ?' => $job['job_id'], 'lease = ?' => $job['lease'], 'status = ?' => 'running',
                'expires_at > ?' => gmdate('Y-m-d H:i:s')
            ]);
    }

    public function finish(array $job, string $path): bool
    {
        $size = filesize($path);
        if (!$size || $size > Policy::MAX_BYTES) {
            throw new \LengthException('Invalid print archive size.');
        }
        $input = fopen($path, 'rb');
        if (!$input) {
            throw new \RuntimeException('Could not read the print archive.');
        }
        $db = $this->db->getConnection();
        $db->beginTransaction();
        try {
            if (!$this->changeClaim($job, [
                'bytes' => $size, 'status' => 'ready', 'lease' => '', 'progress' => $job['total']
            ])) {
                $db->rollBack();
                return false;
            }
            $piece = $copied = 0;
            while ($copied < $size) {
                $part = fread($input, self::PIECE);
                if ($part === false || $part === '') {
                    throw new \RuntimeException('Incomplete print archive.');
                }
                // Encode before encryption because the Magento decryptor trims whitespace.
                $plain = $job['job_id'] . ':' . $piece . ':' . base64_encode($part);
                $encrypted = $this->encryptor->encrypt($plain);
                if (!$encrypted || $plain === $encrypted) {
                    throw new \RuntimeException('Print archive encryption unavailable.');
                }
                $db->insert($this->db->getTableName(self::CHUNKS), [
                    'job_id' => $job['job_id'], 'piece' => $piece++, 'content' => $encrypted
                ]);
                $copied += strlen($part);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        } finally {
            fclose($input);
        }
        $this->journal->record(array_replace($job, ['bytes' => $size]), 'ready');
        return true;
    }

    public function download(int $owner, int $id): string
    {
        $job = $this->owned($owner, $id);
        if ($job['status'] !== 'ready') {
            throw new LocalizedException(__('This archive is not ready.'));
        }
        $this->policy->validate($job['kind'], $job['format'], Payload::decode($job['selection'], $job['kind'])['records']);
        $db = $this->db->getConnection();
        $out = '';
        for ($i = 0; $i < ceil((int)$job['bytes'] / self::PIECE); $i++) {
            $cipher = $db->fetchOne($db->select()->from($this->db->getTableName(self::CHUNKS), 'content')
                ->where('job_id = ?', $id)->where('piece = ?', $i));
            $data = $this->encryptor->decrypt((string)$cipher);
            $prefix = $id . ':' . $i . ':';
            $part = str_starts_with($data, $prefix) ? base64_decode(substr($data, strlen($prefix)), true) : false;
            if ($part === false) {
                throw new LocalizedException(__('The archive could not be verified. Queue a new job.'));
            }
            $out .= $part;
        }
        if (strlen($out) !== (int)$job['bytes'] || !str_starts_with($out, "PK\x03\x04")) {
            throw new LocalizedException(__('The stored archive is incomplete.'));
        }
        $this->owned($owner, $id);
        $this->journal->record($job, 'downloaded');
        return $out;
    }

    public function operate(int $owner, int $id, string $action): void
    {
        $job = $this->owned($owner, $id);
        $db = $this->db->getConnection();
        $table = $this->db->getTableName(self::TABLE);
        $where = ['job_id = ?' => $id, 'owner_id = ?' => $owner, 'status = ?' => $job['status'],
            'lease = ?' => $job['lease'], 'expires_at > ?' => gmdate('Y-m-d H:i:s')];
        $done = false;
        if ($action === 'cancel' && in_array($job['status'], ['queued', 'running'], true)) {
            $done = $db->update($table, [
                'status' => 'cancelled', 'selection' => '[]', 'lease' => '', 'updated_at' => gmdate('Y-m-d H:i:s')
            ], $where);
            $status = 'cancelled';
        } elseif ($action === 'retry' && $job['status'] === 'failed' && (int)$job['attempt'] < 3) {
            $this->policy->validate($job['kind'], $job['format'], Payload::decode($job['selection'], $job['kind'])['records']);
            $done = $db->update($table, [
                'status' => 'queued', 'reason' => '', 'progress' => 0, 'updated_at' => gmdate('Y-m-d H:i:s')
            ], $where);
            $status = 'retried';
        } elseif ($action === 'remove' && in_array($job['status'], ['cancelled', 'failed', 'ready'], true)) {
            $done = $db->delete($table, $where);
            $status = 'removed';
        }
        if (!$done) {
            throw new LocalizedException(__('This job has changed. Refresh the list and check the available actions.'));
        }
        $this->journal->record($job, $status);
    }

    public function maintain(): void
    {
        $db = $this->db->getConnection();
        $table = $this->db->getTableName(self::TABLE);
        $now = gmdate('Y-m-d H:i:s');
        foreach ($db->fetchAll($db->select()->from($table)->where('expires_at <= ?', $now)->limit(100)) as $job) {
            $this->withLock($job, function () use ($job, $db, $table, $now): void {
                if ($db->delete($table, ['job_id = ?' => $job['job_id'], 'expires_at <= ?' => $now])) {
                    $this->journal->record($job, 'expired');
                }
            });
        }
        $stale = gmdate('Y-m-d H:i:s', time() - 1800);
        foreach ($db->fetchAll($db->select()->from($table)->where('status = ?', 'running')
            ->where('updated_at < ?', $stale)->limit(100)) as $job) {
            $this->withLock($job, function () use ($job, $db, $table, $now, $stale): void {
                if ($db->update($table, ['status' => 'failed', 'reason' => 'stale', 'lease' => '', 'updated_at' => $now], [
                    'job_id = ?' => $job['job_id'], 'lease = ?' => $job['lease'], 'status = ?' => 'running',
                    'updated_at < ?' => $stale
                ])) {
                    $this->journal->record($job, 'failed');
                }
            });
        }
        $this->journal->purge();
    }
}
