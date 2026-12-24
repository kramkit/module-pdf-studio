<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Archive\Originals;
use KramKit\PdfStudio\Model\Archive\Repository;
use KramKit\PdfStudio\Model\Archive\Unavailable;
use KramKit\PdfStudio\Model\Settings;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\KeyValidator;
use Magento\Framework\Math\Random;
use Magento\Sales\Api\Data\InvoiceInterface;
use PHPUnit\Framework\TestCase;

require_once dirname((new \ReflectionClass(\Magento\Framework\Phrase::class))->getFileName()) . '/Phrase/__.php';

final class ArchiveTest extends TestCase
{
    public function testOptInOnlyAppliesToEnabledStoreAndSkipsStorageByDefault(): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(static fn($path, $scope, $id) => $scope === 'store'
            && ($path === 'kramkit_pdf/delivery/enabled' ? in_array($id, [1, 2], true) : in_array($id, [2, 3], true)));
        $settings = new Settings($config);
        self::assertFalse($settings->preserveInvoicePdf(0));
        self::assertFalse($settings->preserveInvoicePdf(1));
        self::assertTrue($settings->preserveInvoicePdf(2));
        self::assertFalse($settings->preserveInvoicePdf(3));
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::never())->method('persisted');
        $service = new Originals($settings, $repository, $this->encryptor());
        self::assertSame('%PDF-ordinary', $service->issue($this->invoice(1), static fn() => '%PDF-ordinary'));
    }

    public function testConcurrentFirstIssuanceKeepsTheWinningBinaryPdf(): void
    {
        $record = null;
        $repository = $this->createMock(Repository::class);
        $repository->method('persisted')->willReturn(true);
        $repository->method('find')->willReturnCallback(static function () use (&$record) {
            return $record;
        });
        $repository->expects(self::exactly(2))->method('insertOrRead')->willReturnCallback(
            static function (array $candidate) use (&$record): array {
                return $record ??= $candidate + ['purged_at' => null];
            }
        );
        $invoice = $this->invoice(2);
        $service = $this->archive($repository);
        $original = "%PDF-first Café\x00\xFF\n%%EOF\r\n\x00 ";
        $issued = $service->issue($invoice, function () use ($service, $invoice, $original) {
            self::assertSame($original, $service->issue($invoice, static fn() => $original));
            return '%PDF-overlapping-render';
        });
        self::assertSame($original, $issued);
        self::assertStringNotContainsString('Café', $record['content']);
        self::assertStringNotContainsString('%PDF-', $record['content']);
        self::assertSame($original, $service->issue($invoice, static fn() => throw new \RuntimeException('rendered again')));
        self::assertSame($original, $service->export(2, 42));
    }

    public function testRejectedRenderAndUnsavedInvoiceNeverWriteAnOriginal(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->method('persisted')->willReturn(true);
        $repository->expects(self::never())->method('insertOrRead');
        $service = $this->archive($repository);
        $invalid = [
            [$this->invoice(2, 0), static fn() => '%PDF-draft'],
            [$this->invoice(2), static fn() => throw new \RuntimeException('render failed')],
            [$this->invoice(2), static fn() => '<xml/>'],
            [$this->invoice(2), static fn() => '%PDF-' . str_repeat('x', Originals::MAX_BYTES)]
        ];
        foreach ($invalid as [$invoice, $render]) {
            try {
                $service->issue($invoice, $render);
                self::fail('An ineligible original was accepted.');
            } catch (Unavailable $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testMaximumSizeOriginalFitsInAnEncryptedRow(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->method('persisted')->willReturn(true);
        $repository->expects(self::once())->method('insertOrRead')->willReturnCallback(static function (array $record) {
            self::assertSame(Originals::MAX_BYTES, $record['bytes']);
            self::assertLessThan(16777215, strlen($record['content']));
            return $record + ['purged_at' => null];
        });
        $pdf = '%PDF-' . str_repeat('x', Originals::MAX_BYTES - 5);
        self::assertSame($pdf, $this->archive($repository)->issue($this->invoice(2), static fn() => $pdf));
    }

    public function testCorruptedAndPurgedRecordsBlockRecreation(): void
    {
        $record = [
            'store_id' => 2, 'invoice_id' => 42, 'order_id' => 21,
            'bytes' => 10, 'content' => 'corrupt', 'purged_at' => null
        ];
        $repository = $this->createMock(Repository::class);
        $repository->method('persisted')->willReturn(true);
        $repository->method('find')->willReturnOnConsecutiveCalls(
            $record,
            array_replace($record, ['bytes' => 0, 'content' => null, 'purged_at' => '2026-03-20 12:00:00'])
        );
        $repository->expects(self::never())->method('insertOrRead');
        $service = $this->archive($repository);
        foreach (['verified', 'purged'] as $failure) {
            $rendered = false;
            try {
                $service->issue($this->invoice(2), static function () use (&$rendered): string {
                    $rendered = true;
                    return '%PDF-replacement';
                });
                self::fail('A failed archive was replaced.');
            } catch (Unavailable $exception) {
                self::assertStringContainsString($failure, $exception->getMessage());
                self::assertFalse($rendered);
            }
        }
    }

    private function archive(Repository $repository): Originals
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('preserveInvoicePdf')->willReturnCallback(static fn(int $storeId) => $storeId === 2);
        return new Originals($settings, $repository, $this->encryptor());
    }

    private function invoice(int $storeId, int $invoiceId = 42): InvoiceInterface
    {
        $invoice = $this->createStub(InvoiceInterface::class);
        $invoice->method('getStoreId')->willReturn($storeId);
        $invoice->method('getEntityId')->willReturn($invoiceId);
        $invoice->method('getOrderId')->willReturn(21);
        $invoice->method('getIncrementId')->willReturn('INV-42');
        return $invoice;
    }

    private function encryptor(): Encryptor
    {
        $config = $this->createStub(DeploymentConfig::class);
        $config->method('get')->willReturn(str_repeat('a', 32));
        return new Encryptor(new Random(), $config, new KeyValidator());
    }
}
