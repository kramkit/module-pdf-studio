<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Profile;

use KramKit\PdfStudio\Model\Queue\RenderContext;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class Repository
{
    private const PROFILES = 'kramkit_pdf_profile';
    private const REVISIONS = 'kramkit_pdf_revision';
    private const MATCH_FIELDS = [
        'type' => true, 'store_id' => true, 'group_id' => true, 'country' => true,
        'payment_method' => true, 'priority' => true
    ];
    private ?array $snapshot = null;
    private array $snapshotRules = [];

    public function __construct(
        private ResourceConnection $db,
        private Schema $schema,
        private Matcher $matcher,
        private RenderContext $renderContext
    ) {
    }

    private function query(string $column)
    {
        $conn = $this->db->getConnection();
        return $conn->select()->from(['p' => $this->db->getTableName(self::PROFILES)])
            ->join(
                ['r' => $this->db->getTableName(self::REVISIONS)],
                'p.profile_id = r.profile_id AND r.revision = p.' . $column,
                ['payload']
            );
    }

    private function candidates(array $context): array
    {
        $query = $this->query('published')->where('p.live_type = ?', $context['type']);
        $candidates = [];
        foreach ($this->db->getConnection()->fetchAll($query) as $row) {
            $id = (int)$row['profile_id'];
            $candidates[$id] = $this->schema->decode($row['payload'], true) + [
                '_profile_id' => $id, '_profile_revision' => (int)$row['published']
            ];
        }
        return $candidates;
    }

    /** Capture the current edition references for each applicable type in a single query. */
    public function publishedSnapshot(array $types, int $limit): array
    {
        $db = $this->db->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->db->getTableName(self::PROFILES), ['profile_id', 'published', 'live_type'])
            ->where('live_type IN (?)', $types)->where('published > ?', 0)->order('profile_id ASC')->limit($limit + 1));
        if (count($rows) > $limit) {
            throw new LocalizedException(__('The job has too many layout rules. Review the published profiles before retrying.'));
        }
        $snapshot = [];
        foreach ($rows as $row) {
            $snapshot[$row['live_type']][(int)$row['profile_id']] = (int)$row['published'];
        }
        return $snapshot;
    }

    public function withSnapshot(?array $references, callable $render): mixed
    {
        $previous = $this->snapshot;
        $previousRules = $this->snapshotRules;
        $this->snapshot = $references;
        $this->snapshotRules = [];
        try {
            return $render();
        } finally {
            $this->snapshot = $previous;
            $this->snapshotRules = $previousRules;
        }
    }

    private function snapshotCandidates(string $type): array
    {
        if (isset($this->snapshotRules[$type])) {
            return $this->snapshotRules[$type];
        }
        $candidates = [];
        foreach ($this->snapshot[$type] ?? [] as $id => $revision) {
            $config = $this->revision($id, $revision);
            if ($config['type'] !== $type) {
                throw new LocalizedException(__('The saved layout revision has a different document type. Queue the documents again.'));
            }
            $candidates[$id] = array_intersect_key($config, self::MATCH_FIELDS) + [
                '_profile_id' => $id, '_profile_revision' => $revision
            ];
        }
        return $this->snapshotRules[$type] = $candidates;
    }

    /** Explain a hypothetical publication without writing a revision or returning order data. */
    public function inspect(array $context, int $id, array $draft): string
    {
        $candidates = $this->candidates($context);
        $current = $this->matcher->select($candidates, $context);
        $fallback = $context['type'] === 'terms' ? __('No attachment') : __('Built-in layout');
        $name = $current['name'] ?? (string)$fallback;
        $matches = $this->matcher->select([1 => $draft], $context) !== null;
        $draft['candidate'] = true;
        $candidates[$id ?: PHP_INT_MAX] = $draft;
        $winner = $this->matcher->select($candidates, $context);
        $state = match (true) {
            !$matches => __('This draft does not match the record.'),
            isset($winner['candidate']) => __('This draft would be selected.'),
            default => __('Another rule would take priority.')
        };
        return (string)__('Current layout is %1. %2 After publication the layout would be %3.', $name, $state, $winner['name'] ?? $fallback);
    }

    public function resolve(array $context): array
    {
        $type = $context['type'];
        $pinned = $this->snapshot !== null;
        $candidates = $pinned ? $this->snapshotCandidates($type) : $this->candidates($context);
        $profile = $this->matcher->select($candidates, $context);
        if ($profile) {
            $id = $profile['_profile_id'];
            $revision = $profile['_profile_revision'];
            unset($profile['_profile_id'], $profile['_profile_revision']);
            if ($pinned) {
                $profile = $this->revision($id, $revision);
            }
            $this->renderContext->profile($id, $revision);
            return $profile;
        }
        if ($type === 'terms') {
            throw new LocalizedException(__('Publish terms for this store and audience first.'));
        }
        return $this->schema->defaults($type);
    }

    public function all(?int $id = null): array
    {
        $conn = $this->db->getConnection();
        $query = $this->query('revision')->order('p.profile_id DESC');
        $history = $conn->select()->from(
            $this->db->getTableName(self::REVISIONS),
            ['profile_id', 'revision', 'author', 'operation', 'created_at']
        )->order('revision DESC');
        if ($id !== null) {
            $query->where('p.profile_id = ?', $id);
            $history->where('profile_id = ?', $id);
        }
        $records = [];
        foreach ($conn->fetchAll($history) as $h) {
            $h['revision'] = (int)$h['revision'];
            $records[$h['profile_id']][] = $h;
        }
        $profiles = [];
        foreach ($conn->fetchAll($query) as $row) {
            $profiles[] = [
                'id' => (int)$row['profile_id'],
                'revision' => (int)$row['revision'],
                'published' => (int)$row['published'],
                'config' => $this->schema->decode($row['payload'], true),
                'history' => $records[$row['profile_id']] ?? []
            ];
        }
        return $profiles;
    }

    public function revision(int $id, int $revision): array
    {
        $conn = $this->db->getConnection();
        $payload = $conn->fetchOne($conn->select()->from($this->db->getTableName(self::REVISIONS), 'payload')
            ->where('profile_id = ?', $id)->where('revision = ?', $revision));
        if (!$payload) {
            throw new NoSuchEntityException(__('This profile revision does not exist.'));
        }
        return $this->schema->decode($payload, true);
    }

    public function save(int $id, int $expected, array $profile, string $mode, string $author): array
    {
        if (!in_array($mode, ['draft', 'publish', 'disable'], true)
            || $id < 0 || $expected < 0 || (!$id && ($expected || $mode === 'disable'))) {
            throw new LocalizedException(__('Select an existing profile or save a new one.'));
        }
        $profile = $this->schema->validate($profile);
        if ($mode === 'publish' && $profile['type'] === 'terms' && !$profile['body']) {
            throw new LocalizedException(__('Enter your terms before publishing.'));
        }
        $conn = $this->db->getConnection();
        $profiles = $this->db->getTableName(self::PROFILES);
        $revisions = $this->db->getTableName(self::REVISIONS);
        $conn->beginTransaction();
        try {
            if (!$id) {
                $conn->insert($profiles, ['revision' => 0]);
                $id = (int)$conn->lastInsertId($profiles);
            }
            $changes = ['revision' => $expected + 1];
            if ($mode !== 'draft') {
                $changes['published'] = $mode === 'publish' ? $expected + 1 : 0;
                $changes['live_type'] = $mode === 'publish' ? $profile['type'] : null;
            }
            $updated = $conn->update($profiles, $changes, ['profile_id = ?' => $id, 'revision = ?' => $expected]);
            if ($updated !== 1) {
                throw new LocalizedException(__('Another editor saved a new revision. Reload before saving again.'));
            }
            $conn->insert($revisions, [
                'profile_id' => $id, 'revision' => $expected + 1,
                'payload' => json_encode($profile, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'author' => mb_substr($author, 0, 128), 'operation' => $mode
            ]);
            $result = $this->all($id)[0];
            $conn->commit();
            return $result;
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    }
}
