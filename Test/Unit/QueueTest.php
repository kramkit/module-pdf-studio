<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Queue\{Access, History, Journal, Policy};
use KramKit\PdfStudio\Model\Settings;
use KramKit\PdfStudio\Model\Source;
use KramKit\PdfStudio\Plugin\{EmailContext, ExportLog};
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\Acl\Builder;
use Magento\Framework\App\{Area, RequestInterface, State};
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\User\Model\UserFactory;
use PHPUnit\Framework\TestCase;

require_once dirname((new \ReflectionClass(\Magento\Framework\Phrase::class))->getFileName()) . '/Phrase/__.php';

final class QueueTest extends TestCase
{
    public function testIdsNormalizeValidValuesAndRejectInvalidSelections(): void
    {
        self::assertSame([1, 4294967295], Policy::ids(['1', 4294967295]));
        foreach ([[], [0], ['01'], ['-1'], ['4294967296'], [1, '1'], [1.0], array_fill(0, 251, 1)] as $ids) {
            try {
                Policy::ids($ids);
                self::fail('Invalid selection was accepted.');
            } catch (LocalizedException) {
                self::assertTrue(true);
            }
        }
    }

    public function testCreditMemoValidationChecksEveryDistinctStoreAndFormat(): void
    {
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::exactly(2))->method('enabled')->willReturn(true);
        $settings->expects(self::exactly(2))->method('invoice')->willReturnCallback(
            function ($channel, $format, $store, $type) {
                self::assertSame('admin', $channel);
                self::assertSame('xrechnung', $format);
                self::assertSame('creditmemo', $type);
                return in_array($store, [2, 3], true);
            }
        );
        (new Policy($settings))->validate('creditmemo', 'xrechnung', [
            ['id' => 1, 'store' => 2], ['id' => 2, 'store' => 2], ['id' => 3, 'store' => 3]
        ]);
    }

    public function testInvalidRecordsFormatsAndDisabledStoresAreRejected(): void
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('enabled')->willReturnCallback(fn($store) => $store === 1);
        $settings->method('invoice')->willReturn(false);
        $policy = new Policy($settings);
        foreach ([
            ['creditmemo', 'xrechnung', [['id' => 1, 'store' => 1]]],
            ['creditmemo', 'pdf', [['id' => 1, 'store' => 2]]],
            ['creditmemo', 'pdf', [['id' => 1, 'store' => 0]]],
            ['creditmemo', 'pdf', [['id' => 1, 'store' => 1], ['id' => '1', 'store' => 1]]],
            ['creditmemo', 'pdf', [['store' => 1]]],
            ['shipment', 'xrechnung', [['id' => 1, 'store' => 1]]],
            ['bogus', 'pdf', [['id' => 1, 'store' => 1]]],
        ] as [$type, $format, $records]) {
            try {
                $policy->validate($type, $format, $records);
                self::fail('Invalid job was accepted.');
            } catch (LocalizedException) {
                self::assertTrue(true);
            }
        }
    }

    public function testMixedProductStoreSelectionCannotBeQueued(): void
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('enabled')->willReturn(true);
        $this->expectException(LocalizedException::class);
        (new Policy($settings))->validate('catalog', 'bundle', [['id' => 1, 'store' => 1], ['id' => 2, 'store' => 2]]);
    }

    public function testLargeHistoryRequiresAFilter(): void
    {
        $this->expectException(LocalizedException::class);
        History::csv(array_fill(0, 5001, []));
    }

    public function testCsvNeutralizesFormulasAndQuotesFields(): void
    {
        $row = array_fill_keys(['event_id', 'created_at', 'channel', 'status', 'kind', 'format', 'total', 'bytes', 'owner_id', 'job_id'], 'safe');
        $row['kind'] = '=1+1';
        $row['format'] = "\t@cmd";
        $row['channel'] = 'a,"b"';
        $csv = History::csv([$row]);
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, $csv);
        rewind($stream);
        fgetcsv($stream, 0, ',', '"', '');
        $values = fgetcsv($stream, 0, ',', '"', '');
        fclose($stream);
        self::assertSame('a,"b"', $values[2]);
        self::assertSame("'=1+1", $values[4]);
        self::assertSame("'\t@cmd", $values[5]);
    }

    public function testCreditMemoElectronicAccessRequiresEveryResource(): void
    {
        $source = $this->createStub(Source::class);
        $source->method('acl')->willReturnMap([['creditmemo', 'Magento_Sales::sales_creditmemo']]);
        $required = ['KramKit_PdfStudio::jobs', 'KramKit_PdfStudio::print', 'Magento_Sales::sales_creditmemo', 'KramKit_PdfStudio::invoice'];
        foreach ($required as $denied) {
            $auth = $this->createStub(AuthorizationInterface::class);
            $auth->method('isAllowed')->willReturnCallback(fn($resource) => $resource !== $denied);
            $access = new Access($this->createStub(Session::class), $auth, $source,
                $this->createStub(UserFactory::class), $this->createStub(Builder::class));
            self::assertFalse($access->permits('creditmemo', 'xrechnung'));
        }
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturn(true);
        $access = new Access($this->createStub(Session::class), $auth, $source,
            $this->createStub(UserFactory::class), $this->createStub(Builder::class));
        self::assertTrue($access->permits('creditmemo', 'xrechnung'));
    }

    public function testHistoryScopesRowsToOwnerUnlessAuditIsGranted(): void
    {
        $access = $this->createStub(Access::class);
        $access->method('owner')->willReturn(42);
        $access->method('audit')->willReturnOnConsecutiveCalls(false, true);
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(fn($key) => $key === 'kind' ? 'creditmemo' : '../invalid');
        $journal = $this->createMock(Journal::class);
        $owners = [42, null];
        $journal->expects(self::exactly(2))->method('events')->willReturnCallback(
            function ($owner, $filters, $offset, $limit) use (&$owners) {
                self::assertSame(array_shift($owners), $owner);
                self::assertSame(['kind' => 'creditmemo'], $filters);
                self::assertSame(25, $offset);
                self::assertSame(26, $limit);
                return [];
            }
        );
        $history = new History($access, $journal, $request);
        self::assertSame([], $history->rows(2));
        self::assertSame([], $history->rows(2));
    }

    public function testCreditMemoExportLogsOnlyMetadata(): void
    {
        $journal = $this->createMock(Journal::class);
        $journal->method('nested')->willReturn(false);
        $journal->method('scoped')->willReturnCallback(fn($action) => $action());
        $journal->expects(self::once())->method('record')->with(
            ['kind' => 'creditmemo', 'format' => 'xrechnung', 'total' => 1, 'owner_id' => 0, 'bytes' => 6],
            'generated', 'admin'
        );
        $state = $this->createStub(State::class);
        $state->method('getAreaCode')->willReturn(Area::AREA_ADMINHTML);
        $plugin = new ExportLog($journal, $state, $this->createStub(RequestInterface::class),
            $this->createStub(Session::class), new EmailContext());
        $entity = $this->createStub(Creditmemo::class);
        self::assertSame('secret', $plugin->aroundExport(null, fn() => 'secret', 'xrechnung', $entity));
    }
}
