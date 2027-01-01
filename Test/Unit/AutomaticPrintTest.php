<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Printing\Dispatcher;
use KramKit\PdfStudio\Model\Printing\Repository;
use KramKit\PdfStudio\Model\Printing\Rules;
use KramKit\PdfStudio\Model\Printing\Worker;
use KramKit\PdfStudio\Model\Settings;
use KramKit\PdfStudio\Model\Source;
use KramKit\PdfStudio\Observer\QueuePrint;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\State;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AutomaticPrintTest extends TestCase
{
    private const RULE = ['event' => 'order_created', 'group' => 4, 'document' => 'packing',
        'transport' => 'cups', 'printer' => 'warehouse'];
    private const JOB = ['job_id' => 10, 'store_id' => 2, 'record_id' => 77, 'event' => 'order_created',
        'document' => 'packing', 'transport' => 'cups', 'printer' => 'warehouse'];

    public function testRulesValidateTransportAndEventDocumentPair(): void
    {
        self::assertSame([self::RULE], Rules::parse(json_encode([self::RULE], JSON_THROW_ON_ERROR)));
        self::assertTrue(Rules::validPrinter('printnode', '59824'));
        self::assertFalse(Rules::validPrinter('printnode', 'https://example.test/printing'));
        self::assertFalse(Rules::validPrinter('cups', '-h anotherhost'));
        $this->expectException(LocalizedException::class);
        Rules::parse(json_encode([array_replace(self::RULE, ['document' => 'invoice'])], JSON_THROW_ON_ERROR));
    }

    public function testRulesRejectAnEmptyJsonObject(): void
    {
        self::assertSame([], Rules::parse('[]'));
        $this->expectException(LocalizedException::class);
        Rules::parse('{}');
    }

    public function testRulesRejectAnObjectWithNumericKeys(): void
    {
        $this->expectException(LocalizedException::class);
        Rules::parse(json_encode([self::RULE], JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR));
    }

    public function testRulesRespectStoreSwitchesEventAndCustomerGroup(): void
    {
        $wildcard = array_replace(self::RULE, ['group' => '*', 'printer' => 'fallback']);
        $invoice = array_replace(self::RULE, ['event' => 'invoice_created', 'document' => 'invoice']);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnMap([
            ['kramkit_pdf/printing/enabled', 'store', 2, true],
            ['kramkit_pdf/printing/enabled', 'store', 3, false],
            ['kramkit_pdf/printing/enabled', 'store', 4, true]
        ]);
        $config->method('getValue')->willReturnMap([
            ['kramkit_pdf/printing/rules', 'store', 2, json_encode([self::RULE, $wildcard, $invoice], JSON_THROW_ON_ERROR)]
        ]);
        $settings = $this->createStub(Settings::class);
        $settings->method('enabled')->willReturnMap([[2, true], [3, true], [4, false]]);
        $rules = new Rules($config, $settings);

        self::assertSame([self::RULE, $wildcard], $rules->matching(2, 'order_created', 4));
        self::assertSame([$wildcard], $rules->matching(2, 'order_created', 7));
        self::assertSame([$invoice], $rules->matching(2, 'invoice_created', 4));
        self::assertSame([], $rules->matching(3, 'order_created', 4));
        self::assertSame([], $rules->matching(4, 'order_created', 4));
        self::assertFalse($rules->permits(self::JOB, 7));
    }

    public function testObserverEnqueuesOnlyNewCommittedRecordsAndDoesNotBreakCheckout(): void
    {
        $object = $this->order(0);
        $rules = $this->createMock(Rules::class);
        $rules->expects(self::once())->method('matching')->with(2, 'order_created', 4)->willReturn([self::RULE]);
        $jobs = $this->createMock(Repository::class);
        $jobs->expects(self::once())->method('enqueue')->with(2, 77, self::RULE)
            ->willThrowException(new \RuntimeException('Temporary database issue'));
        $observer = new QueuePrint($rules, $jobs, new NullLogger());
        $event = static fn(string $stage) => new Observer(['event' => new Event(['name' => 'sales_order_' . $stage, 'order' => $object])]);

        $observer->execute($event('save_before'));
        $object->id = 77;
        $observer->execute($event('save_commit_after'));
        $observer->execute($event('save_before'));
        $observer->execute($event('save_commit_after'));
    }

    public function testWorkerMarksHandoffBeforeSendingAndStoresDestinationReference(): void
    {
        $record = $this->order(77);
        $jobs = $this->jobs();
        $sending = false;
        $jobs->expects(self::once())->method('sending')->with(self::JOB)->willReturnCallback(static function () use (&$sending): bool {
            return $sending = true;
        });
        $jobs->expects(self::once())->method('complete')->with(self::JOB, 'sending', 'submitted', '', 'warehouse-14')->willReturn('submitted');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('send')->with(self::JOB, '%PDF-1.4 sample')->willReturnCallback(
            static function () use (&$sending): array {
                self::assertTrue($sending);
                return ['submitted', '', 'warehouse-14'];
            }
        );
        $rules = $this->createStub(Rules::class);
        $rules->method('permits')->willReturn(true);
        self::assertSame('submitted', $this->worker($jobs, $rules, $dispatcher, $record)->run());
    }

    public function testWorkerStopsWhenAStoreRemovesTheRuleDuringRendering(): void
    {
        $jobs = $this->jobs();
        $jobs->expects(self::never())->method('sending');
        $jobs->expects(self::once())->method('complete')->with(self::JOB, 'rendering', 'cancelled', 'rule_disabled')->willReturn('cancelled');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('send');
        $rules = $this->createStub(Rules::class);
        $rules->method('permits')->willReturnOnConsecutiveCalls(true, false);
        self::assertSame('cancelled', $this->worker($jobs, $rules, $dispatcher, $this->order(77))->run());
    }

    public function testWorkerDoesNotRetryAnInterruptedPhysicalHandoff(): void
    {
        $jobs = $this->jobs();
        $jobs->expects(self::once())->method('sending')->willReturn(true);
        $jobs->expects(self::once())->method('complete')->with(self::JOB, 'sending', 'uncertain', 'handoff_interrupted')->willReturn('uncertain');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('send')->willThrowException(new \RuntimeException('Lost connection'));
        $rules = $this->createStub(Rules::class);
        $rules->method('permits')->willReturn(true);
        self::assertSame('uncertain', $this->worker($jobs, $rules, $dispatcher, $this->order(77))->run());
    }

    private function jobs(): Repository
    {
        $jobs = $this->createMock(Repository::class);
        $jobs->method('process')->willReturnCallback(static fn(callable $work): string => $work(self::JOB));
        return $jobs;
    }

    private function worker(Repository $jobs, Rules $rules, Dispatcher $dispatcher, object $record): Worker
    {
        $source = $this->createStub(Source::class);
        $source->method('load')->willReturn($record);
        $documents = $this->createStub(Documents::class);
        $documents->method('render')->willReturn('%PDF-1.4 sample');
        $area = $this->createStub(State::class);
        $area->method('emulateAreaCode')->willReturnCallback(static fn($state, $generate): string => $generate());
        return new Worker($jobs, $rules, $source, $documents, $dispatcher, $area, new NullLogger());
    }

    private function order(int $id): object
    {
        return new class($id) {
            public function __construct(public int $id)
            {
            }

            public function getId(): int
            {
                return $this->id;
            }

            public function getStoreId(): int
            {
                return 2;
            }

            public function getCustomerGroupId(): int
            {
                return 4;
            }
        };
    }
}
