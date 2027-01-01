<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Queue;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

class Journal
{
    private bool $inside = false;

    public function __construct(
        private ResourceConnection $db,
        private ScopeConfigInterface $config,
        private LoggerInterface $logger
    ) {
    }

    /** Only the outer export produces a journal event. A queued batch has its own lifecycle. */
    public function scoped(callable $action): mixed
    {
        $prior = $this->inside;
        $this->inside = true;
        try {
            return $action();
        } finally {
            $this->inside = $prior;
        }
    }

    public function nested(): bool
    {
        return $this->inside;
    }

    public function record(array $job, string $status, string $channel = 'queue'): void
    {
        try {
            $this->db->getConnection()->insert($this->db->getTableName('kramkit_pdf_event'), [
                'owner_id' => (int)$job['owner_id'], 'job_id' => (int)($job['job_id'] ?? 0),
                'kind' => $job['kind'], 'format' => $job['format'], 'total' => (int)$job['total'],
                'channel' => $channel, 'status' => $status, 'bytes' => (int)($job['bytes'] ?? 0),
                'record_id' => $job['record_id'] ?? null, 'store_id' => $job['store_id'] ?? null,
                'profile_id' => $job['profile_id'] ?? null, 'profile_revision' => $job['profile_revision'] ?? null
            ]);
        } catch (\Throwable $e) {
            // A logging failure must never break the original sales notification.
            $this->logger->warning('PDF Studio could not write an export event.', ['error_type' => $e::class]);
        }
    }

    public function events(?int $owner, array $filters, int $offset = 0, int $limit = 26): array
    {
        $db = $this->db->getConnection();
        $query = $db->select()->from($this->db->getTableName('kramkit_pdf_event'))
            ->where('created_at >= ?', $this->cutoff())->order('event_id DESC');
        if ($owner !== null) {
            $query->where('owner_id = ?', $owner);
        }
        foreach (['kind', 'format', 'channel', 'status', 'job_id', 'event_id'] as $name) {
            if (isset($filters[$name]) && is_string($filters[$name]) && $filters[$name] !== '') {
                $query->where($name . ' = ?', $filters[$name]);
            }
        }
        foreach (['from' => '>=', 'to' => '<='] as $field => $operator) {
            $day = $filters[$field] ?? '';
            if (is_string($day) && preg_match('/^\d{4}-\d\d-\d\d$/D', $day)) {
                $query->where('created_at ' . $operator . ' ?', $day . ($field === 'to' ? ' 23:59:59' : ' 00:00:00'));
            }
        }
        return $db->fetchAll($query->limit(min(5001, max(1, $limit)), max(0, $offset)));
    }

    public function purge(): void
    {
        $this->db->getConnection()->delete($this->db->getTableName('kramkit_pdf_print_destination_job'), [
            'status IN (?)' => ['submitted', 'failed', 'cancelled', 'uncertain'], 'updated_at < ?' => $this->cutoff()
        ]);
        $this->db->getConnection()->delete($this->db->getTableName('kramkit_pdf_event'), ['created_at < ?' => $this->cutoff()]);
    }

    private function cutoff(): string
    {
        $days = max(1, min(365, (int)($this->config->getValue('kramkit_pdf/history/days') ?: 30)));
        return gmdate('Y-m-d H:i:s', time() - $days * 86400);
    }
}
