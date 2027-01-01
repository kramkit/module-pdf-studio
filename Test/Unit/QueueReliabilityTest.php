<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Profile\Matcher;
use KramKit\PdfStudio\Model\Profile\Repository as Profiles;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Queue\Journal;
use KramKit\PdfStudio\Model\Queue\Payload;
use KramKit\PdfStudio\Model\Queue\Policy;
use KramKit\PdfStudio\Model\Queue\RenderContext;
use KramKit\PdfStudio\Model\Queue\Repository;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\Backend\Database;
use PHPUnit\Framework\TestCase;

final class QueueReliabilityTest extends TestCase
{
    public function testSelectionPreservesLegacyJobsAndPinsAnEmptyProfileSet(): void
    {
        $records = [['id' => 10, 'store' => 2]];
        self::assertSame(['records' => $records, 'profiles' => null], Payload::decode(json_encode($records), 'invoice'));
        self::assertSame(['records' => $records, 'profiles' => []], Payload::decode(Payload::encode($records, []), 'invoice'));
        $snapshots = ['order' => [1 => 2], 'shipment' => [4 => 5], 'creditmemo' => [3 => 9]];
        self::assertSame(['records' => $records, 'profiles' => $snapshots],
            Payload::decode(Payload::encode($records, $snapshots), 'packet'));

        $this->expectException(LocalizedException::class);
        Payload::decode(Payload::encode($records, $snapshots), 'invoice');
    }

    public function testPinnedEditionSurvivesPublicationAndScopeRestoresAfterFailure(): void
    {
        $schema = new Schema();
        $initial = ['title' => 'Prior published invoice'] + $schema->defaults('invoice');
        $current = ['title' => 'Current published invoice'] + $schema->defaults('invoice');
        $db = $this->createStub(AdapterInterface::class);
        $db->method('fetchAll')->willReturnOnConsecutiveCalls(
            [['profile_id' => '7', 'published' => '3', 'live_type' => 'invoice']],
            [['profile_id' => '7', 'published' => '4', 'payload' => json_encode($current)]]
        );
        $db->method('fetchOne')->willReturn(json_encode($initial));
        $render = new RenderContext();
        $profiles = new Profiles($this->resource($db), $schema, new Matcher(), $render);
        $snapshot = $profiles->publishedSnapshot(['invoice'], Payload::MAX_REVISIONS);
        self::assertSame(['invoice' => [7 => 3]], $snapshot);
        $context = ['type' => 'invoice', 'store_id' => 1];

        $render->begin();
        try {
            $profiles->withSnapshot($snapshot, static function () use ($profiles, $context): void {
                self::assertSame('Prior published invoice', $profiles->resolve($context)['title']);
                throw new \RuntimeException('Stop render');
            });
            self::fail('The test render must throw.');
        } catch (\RuntimeException $error) {
            self::assertSame('Stop render', $error->getMessage());
        }
        self::assertSame(['profile_id' => 7, 'profile_revision' => 3], $render->finish());
        $render->begin();
        self::assertSame('Current published invoice', $profiles->resolve($context)['title']);
        self::assertSame(['profile_id' => 7, 'profile_revision' => 4], $render->finish());
        self::assertSame('Invoice', $profiles->withSnapshot([], static fn() => $profiles->resolve($context))['title']);
    }

    public function testMaintenanceLeavesOldActiveClaimAndRecoversAbandonedClaimAfterUnlock(): void
    {
        $row = ['job_id' => 18, 'attempt' => 0, 'status' => 'queued'];
        $expired = ['job_id' => 18, 'attempt' => 1, 'status' => 'running', 'lease' => 'expired-test-lease'];
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchAll')->willReturnOnConsecutiveCalls([$row], [], [$expired], [], [$expired]);
        $updates = [];
        $db->expects(self::exactly(2))->method('update')->willReturnCallback(
            static function (string $table, array $delta) use (&$updates): int {
                $updates[] = $delta;
                return 1;
            }
        );
        $locks = $this->createMock(Database::class);
        $locks->expects(self::exactly(2))->method('lock')->with('kkpdf-job-test_/18', 0)->willReturn(true);
        $locks->expects(self::exactly(2))->method('unlock')->with('kkpdf-job-test_/18')->willReturn(true);
        $jobs = $this->jobs($db, $locks);

        try {
            $jobs->process(static function (array $claim) use ($jobs, &$updates): string {
                self::assertSame(1, $claim['attempt']);
                $jobs->maintain();
                self::assertCount(1, $updates);
                throw new \RuntimeException('Worker ended');
            });
            self::fail('The test worker must throw.');
        } catch (\RuntimeException $error) {
            self::assertSame('Worker ended', $error->getMessage());
        }
        $jobs->maintain();
        self::assertSame('running', $updates[0]['status']);
        self::assertSame('failed', $updates[1]['status']);
        self::assertSame('stale', $updates[1]['reason']);
    }

    public function testUnavailableLockLeavesJobQueued(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchAll')->willReturn([['job_id' => 22]]);
        $db->expects(self::never())->method('update');
        $locks = $this->createMock(Database::class);
        $locks->expects(self::once())->method('lock')->with('kkpdf-job-test_/22', 0)->willReturn(false);
        $locks->expects(self::never())->method('unlock');
        $jobs = $this->jobs($db, $locks);

        self::assertSame('idle', $jobs->process(static fn() => self::fail('No lock was acquired.')));
    }

    private function jobs(AdapterInterface $db, Database $locks): Repository
    {
        $resource = $this->resource($db);
        return new Repository($resource, $this->createStub(ScopeConfigInterface::class), $this->createStub(EncryptorInterface::class),
            $this->createStub(Policy::class), $this->createStub(Journal::class), $this->createStub(Profiles::class), $locks);
    }

    private function resource(AdapterInterface $db): ResourceConnection
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'limit', 'order', 'join'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db->method('select')->willReturn($select);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $resource->method('getTablePrefix')->willReturn('test_');
        return $resource;
    }
}
