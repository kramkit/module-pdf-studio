<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Profile;

use KramKit\PdfStudio\Model\Layout\Stationery;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class BrandKits
{
    public const LIMIT = 20;
    private const LINKS = 'kramkit_pdf_brand_link';
    private const BRAND_FIELDS = [
        'accent', 'font', 'show_logo', 'brand', 'address', 'footer', 'footer_2', 'footer_3', 'footer_4', 'show_pages'
    ];
    private const BACKGROUND_FIELDS = ['background_pdf', 'background_name', 'background_scale', 'background_mode'];

    public function __construct(
        private ResourceConnection $resource,
        private Repository $profiles,
        private Schema $schema
    ) {
    }

    public function links(int $sourceId): array
    {
        $source = $this->heads([$sourceId])[$sourceId];
        $profile = $this->profiles->revision($sourceId, $source['revision']);
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->resource->getTableName(self::LINKS))
            ->where('source_profile_id = ?', $sourceId)->where('store_id = ?', $profile['store_id']);
        return array_map($this->integers(...), $connection->fetchAll($select));
    }

    public function review(
        int $sourceId,
        int $sourceRevision,
        array $recipientIds,
        bool $background,
        bool $layers
    ): array {
        if (!$recipientIds || !array_is_list($recipientIds) || count($recipientIds) > self::LIMIT
            || in_array($sourceId, $recipientIds, true)
            || array_filter($recipientIds, static fn($id) => !is_int($id) || $id < 1 || $id > 4294967295)
            || count(array_unique($recipientIds)) !== count($recipientIds)) {
            throw new LocalizedException(__('Select up to %1 different recipient profiles.', self::LIMIT));
        }
        sort($recipientIds, SORT_NUMERIC);
        return $this->plan($sourceId, $sourceRevision, $recipientIds, $background, $layers);
    }

    public function proof(array $plan, int $recipientId): array
    {
        foreach ($plan['recipients'] as $recipient) {
            if ($recipient['id'] === $recipientId && $recipient['status'] === 'publish') {
                $source = $this->profiles->revision($plan['source_id'], $plan['source_revision']);
                $before = $this->profiles->revision($recipientId, $recipient['revision']);
                return ['before' => $before, 'after' => $this->apply($before, $source, $plan['background'], $plan['layers'])];
            }
        }
        throw new LocalizedException(__('Choose a recipient with a brand change to preview.'));
    }

    public function publish(array $review, string $author): array
    {
        $connection = $this->resource->getConnection();
        $connection->beginTransaction();
        try {
            $plan = $this->plan($review['source_id'], $review['source_revision'], array_column($review['recipients'], 'id'),
                $review['background'], $review['layers'], true);
            if ($plan !== $review) {
                throw new LocalizedException(__('A profile or brand link changed. Review the updates again.'));
            }
            $source = $this->profiles->revision($plan['source_id'], $plan['source_revision']);
            $published = $linked = 0;
            foreach ($plan['recipients'] as $recipient) {
                if ($recipient['status'] === 'unchanged') {
                    continue;
                }
                if ($recipient['status'] === 'publish') {
                    $before = $this->profiles->revision($recipient['id'], $recipient['revision']);
                    $this->profiles->save($recipient['id'], $recipient['revision'],
                        $this->apply($before, $source, $plan['background'], $plan['layers']), 'publish', $author);
                    $published++;
                }
                $link = $this->link($plan, $recipient);
                $connection->insertOnDuplicate($this->resource->getTableName(self::LINKS), $link, array_keys($link));
                $linked++;
            }
            $connection->commit();
            return ['published' => $published, 'linked' => $linked];
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    private function plan(
        int $sourceId,
        int $sourceRevision,
        array $recipientIds,
        bool $background,
        bool $layers,
        bool $lock = false
    ): array {
        $heads = $this->heads([$sourceId, ...$recipientIds], $lock);
        if ($heads[$sourceId]['revision'] !== $sourceRevision) {
            throw new LocalizedException(__('The brand source has a new revision. Reload and review it again.'));
        }
        $source = $this->profiles->revision($sourceId, $sourceRevision);
        $plan = [
            'source_id' => $sourceId, 'source_name' => $source['name'], 'source_revision' => $sourceRevision,
            'store_id' => $source['store_id'], 'background' => $background, 'layers' => $layers, 'recipients' => []
        ];
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->resource->getTableName(self::LINKS))
            ->where('recipient_profile_id IN (?)', $recipientIds)->order('recipient_profile_id');
        if ($lock) {
            $select->forUpdate(true);
        }
        $links = array_column(array_map($this->integers(...), $connection->fetchAll($select)), null, 'recipient_profile_id');
        foreach ($recipientIds as $id) {
            $head = $heads[$id];
            $before = $this->profiles->revision($id, $head['revision']);
            if ($head['revision'] !== $head['published']) {
                throw new LocalizedException(__('Publish or resolve the draft for %1 in its own editor before reviewing this kit.', $before['name']));
            }
            if ($before['store_id'] !== $source['store_id']) {
                throw new LocalizedException(__('Choose brand recipients with the same store scope as the source.'));
            }
            $after = $this->apply($before, $source, $background, $layers);
            $changed = $before !== $after;
            $recipient = [
                'id' => $id, 'name' => $before['name'], 'revision' => $head['revision'],
                'next_revision' => $head['revision'] + (int)$changed, 'previous_link' => $links[$id] ?? null
            ];
            $recipient['status'] = $changed ? 'publish'
                : ((isset($links[$id]) && $links[$id] == $this->link($plan, $recipient)) ? 'unchanged' : 'link');
            $plan['recipients'][] = $recipient;
        }
        return $plan;
    }

    private function apply(array $target, array $source, bool $background, bool $layers): array
    {
        $fields = array_merge(array_keys(Stationery::DEFAULTS), self::BRAND_FIELDS,
            $background ? self::BACKGROUND_FIELDS : [], $layers ? ['layers'] : []);
        $result = array_replace($target, array_intersect_key($source, array_flip($fields)));
        return $this->schema->validate($result);
    }

    private function link(array $plan, array $recipient): array
    {
        return [
            'recipient_profile_id' => $recipient['id'], 'recipient_revision' => $recipient['next_revision'],
            'source_profile_id' => $plan['source_id'], 'source_revision' => $plan['source_revision'],
            'store_id' => $plan['store_id'], 'include_background' => (int)$plan['background'],
            'include_layers' => (int)$plan['layers']
        ];
    }

    private function heads(array $ids, bool $lock = false): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->resource->getTableName('kramkit_pdf_profile'),
            ['profile_id', 'revision', 'published'])->where('profile_id IN (?)', $ids)->order('profile_id');
        if ($lock) {
            $select->forUpdate(true);
        }
        $rows = $connection->fetchAll($select);
        if (count($rows) !== count($ids)) {
            throw new LocalizedException(__('A selected brand profile is unavailable. Reload the profile list.'));
        }
        return array_column(array_map($this->integers(...), $rows), null, 'profile_id');
    }

    private function integers(array $row): array
    {
        return array_map(static fn($value) => (int)$value, $row);
    }
}
