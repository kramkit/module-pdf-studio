<?php

declare(strict_types=1);

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Settings;
use KramKit\PdfStudio\Plugin\EmailAttachment;
use KramKit\PdfStudio\Plugin\EmailContext;
use KramKit\PdfStudio\Plugin\NativePdf;
use Magento\Framework\DataObject;
use Magento\Framework\Mail\EmailMessage;
use Magento\Framework\Mail\TransportInterface;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Pdf\Invoice;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\Part\Multipart\MixedPart;
use Symfony\Component\Mime\Part\TextPart;

if (!class_exists(Documents::class)) {
    require_once __DIR__ . '/../../Model/Documents.php';
}
require_once __DIR__ . '/../../Model/Settings.php';
require_once __DIR__ . '/../../Plugin/EmailContext.php';
require_once __DIR__ . '/../../Plugin/EmailAttachment.php';
require_once __DIR__ . '/../../Plugin/NativePdf.php';

final class DeliveryTest extends TestCase
{
    public function testEmailAddsPdfOnlyWithinMatchingSenderAndKeepsExistingBody(): void
    {
        $context = new EmailContext();
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::exactly(2))->method('render')->willReturnCallback(
            function (string $type): string {
                if ($type === 'terms') {
                    throw new RuntimeException('Missing terms profile');
                }
                return '%PDF-test';
            }
        );
        $documents->method('filename')->willReturn('order.pdf');
        $settings = $this->createStub(Settings::class);
        $settings->method('channel')->willReturn(true);
        $plugin = new EmailAttachment($context, $documents, $settings, new NullLogger(), $this->createStub(\KramKit\PdfStudio\Model\Invoice\Service::class));
        $original = new TextPart('hello', 'utf-8', 'html');
        $symfony = new Message(null, $original);
        $message = $this->createStub(EmailMessage::class);
        $message->method('getSymfonyMessage')->willReturn($symfony);
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('getMessage')->willReturn($message);
        $builder = $this->createStub(\Magento\Framework\Mail\Template\TransportBuilder::class);
        $plugin->beforeSetTemplateVars($builder, ['order' => new DataObject()]);
        $plugin->afterGetTransport($builder, $transport);
        self::assertSame($original, $symfony->getBody());
        $order = new DataObject(['store_id' => 3]);
        $sender = $this->createStub(OrderSender::class);
        $senderBuilder = $this->createStub(\Magento\Sales\Model\Order\Email\SenderBuilder::class);
        $property = new ReflectionProperty(\Magento\Sales\Model\Order\Email\SenderBuilder::class, 'transportBuilder');
        $property->setValue($senderBuilder, $builder);
        $context->aroundSend($sender, function () use ($plugin, $transport, $builder, $senderBuilder, $order): void {
            $plugin->aroundSend($senderBuilder, function () use ($plugin, $transport, $builder, $order): void {
                $unrelated = $this->createStub(\Magento\Framework\Mail\Template\TransportBuilder::class);
                $plugin->beforeSetTemplateVars($unrelated, ['order' => $order]);
                $plugin->afterGetTransport($unrelated, $transport);
                self::assertNotInstanceOf(MixedPart::class, $transport->getMessage()->getSymfonyMessage()->getBody());
                $plugin->beforeSetTemplateVars($builder, ['order' => $order]);
                $plugin->afterGetTransport($builder, $transport);
            });
        }, $order);
        self::assertInstanceOf(MixedPart::class, $symfony->getBody());
        self::assertSame($original, $symfony->getBody()->getParts()[0]);
        self::assertStringContainsString('order.pdf', $symfony->getBody()->toString());
        self::assertNull($context->current());
    }

    public function testTermsSurviveFailureOfThePrimaryPdf(): void
    {
        $context = new EmailContext();
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::exactly(2))->method('render')->willReturnCallback(
            function (string $type): string {
                if ($type === 'order') {
                    throw new RuntimeException('Missing order profile');
                }
                return '%PDF-test';
            }
        );
        $documents->method('filename')->willReturn('order.pdf');
        $settings = $this->createStub(Settings::class);
        $settings->method('channel')->willReturn(true);
        $plugin = new EmailAttachment($context, $documents, $settings, new NullLogger(), $this->createStub(\KramKit\PdfStudio\Model\Invoice\Service::class));
        $original = new TextPart('hello', 'utf-8', 'html');
        $symfony = new Message(null, $original);
        $message = $this->createStub(EmailMessage::class);
        $message->method('getSymfonyMessage')->willReturn($symfony);
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('getMessage')->willReturn($message);
        $builder = $this->createStub(\Magento\Framework\Mail\Template\TransportBuilder::class);
        $plugin->beforeSetTemplateVars($builder, ['order' => new DataObject()]);
        $plugin->afterGetTransport($builder, $transport);
        self::assertSame($original, $symfony->getBody());
        $order = new DataObject(['store_id' => 3]);
        $sender = $this->createStub(OrderSender::class);
        $senderBuilder = $this->createStub(\Magento\Sales\Model\Order\Email\SenderBuilder::class);
        $property = new ReflectionProperty(\Magento\Sales\Model\Order\Email\SenderBuilder::class, 'transportBuilder');
        $property->setValue($senderBuilder, $builder);
        $context->aroundSend($sender, function () use ($plugin, $transport, $builder, $senderBuilder, $order): void {
            $plugin->aroundSend($senderBuilder, function () use ($plugin, $transport, $builder, $order): void {
                $unrelated = $this->createStub(\Magento\Framework\Mail\Template\TransportBuilder::class);
                $plugin->beforeSetTemplateVars($unrelated, ['order' => $order]);
                $plugin->afterGetTransport($unrelated, $transport);
                self::assertNotInstanceOf(MixedPart::class, $transport->getMessage()->getSymfonyMessage()->getBody());
                $plugin->beforeSetTemplateVars($builder, ['order' => $order]);
                $plugin->afterGetTransport($builder, $transport);
            });
        }, $order);
        self::assertInstanceOf(MixedPart::class, $symfony->getBody());
        self::assertSame($original, $symfony->getBody()->getParts()[0]);
        self::assertStringContainsString('order.pdf', $symfony->getBody()->toString());
        self::assertNull($context->current());
    }

    public function testFacturXFailureDoesNotFallBackToOrdinaryPdf(): void
    {
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::never())->method('render');
        $settings = $this->createStub(Settings::class);
        $settings->method('invoice')->willReturnCallback(fn($channel, $format) => $format === 'facturx');
        $settings->method('channel')->willReturn(true);
        $export = $this->createMock(\KramKit\PdfStudio\Model\Invoice\Service::class);
        $export->expects(self::once())->method('export')->willThrowException(new RuntimeException('private data'));
        $plugin = new EmailAttachment(new EmailContext(), $documents, $settings, new NullLogger(), $export);
        $parts = [];
        $entity = new DataObject(['store_id' => 3]);
        $method = new ReflectionMethod(EmailAttachment::class, 'addPart');
        $method->invokeArgs($plugin, [&$parts, 'email', 'invoice', $entity, 'invoice', $entity]);
        self::assertSame([], $parts);
    }

    public function testXrechnungAndOptedInPdfAreBothAttached(): void
    {
        $documents = $this->createStub(Documents::class);
        $documents->method('render')->willReturn('%PDF-data');
        $documents->method('filename')->willReturn('invoice.pdf');
        $settings = $this->createStub(Settings::class);
        $settings->method('invoice')->willReturnCallback(fn($channel, $format) => $format === 'xrechnung');
        $settings->method('channel')->willReturn(true);
        $export = $this->createStub(\KramKit\PdfStudio\Model\Invoice\Service::class);
        $export->method('export')->willReturn('<invoice/>');
        $export->method('filename')->willReturn('invoice.xml');
        $export->method('mime')->willReturn('application/xml');
        $plugin = new EmailAttachment(new EmailContext(), $documents, $settings, new NullLogger(), $export);
        $parts = [];
        $entity = new DataObject(['store_id' => 3]);
        (new ReflectionMethod(EmailAttachment::class, 'addPart'))->invokeArgs($plugin,
            [&$parts, 'email', 'invoice', $entity, 'invoice', $entity]);
        self::assertCount(2, $parts);
        self::assertStringContainsString('invoice.xml', $parts[0]->toString());
        self::assertStringContainsString('invoice.pdf', $parts[1]->toString());
    }

    public function testCreditMemoElectronicAttachmentUsesCreditMemoEligibility(): void
    {
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::never())->method('render');
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::once())->method('invoice')->with('email', 'facturx', 3, 'creditmemo')->willReturn(true);
        $entity = new DataObject(['store_id' => 3]);
        $export = $this->createMock(\KramKit\PdfStudio\Model\Invoice\Service::class);
        $export->expects(self::once())->method('export')->with('facturx', $entity)->willReturn('%PDF-data');
        $export->method('filename')->willReturn('creditmemo.pdf');
        $export->method('mime')->willReturn('application/pdf');
        $plugin = new EmailAttachment(new EmailContext(), $documents, $settings, new NullLogger(), $export);
        $parts = [];
        (new ReflectionMethod(EmailAttachment::class, 'addPart'))->invokeArgs($plugin,
            [&$parts, 'email', 'creditmemo', $entity, 'creditmemo', $entity]);
        self::assertCount(1, $parts);
        self::assertStringContainsString('creditmemo.pdf', $parts[0]->toString());
    }

    public function testNativeFallbackIsCalledOnceOnRenderingFailure(): void
    {
        $documents = $this->createStub(Documents::class);
        $documents->method('render')->willThrowException(new RuntimeException('render failed'));
        $settings = $this->createStub(Settings::class);
        $settings->method('channel')->willReturn(true);
        $plugin = new NativePdf($documents, $settings, new NullLogger());
        $invoicePdf = $this->createStub(Invoice::class);
        $calls = 0;
        $result = $plugin->aroundGetPdf($invoicePdf, function ($entities) use (&$calls) {
            ++$calls;
            return 'native';
        }, [new DataObject(['store_id' => 1])]);
        self::assertSame('native', $result);
        self::assertSame(1, $calls);
    }
    public function testNativeUsesOneRenderedPdfWhenEveryStoreAllowsIt(): void
    {
        $pdf = new \Zend_Pdf();
        $pdf->pages[] = $pdf->newPage(\Zend_Pdf_Page::SIZE_A4);
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::once())->method('render')->willReturn($pdf->render());
        $settings = $this->createStub(Settings::class);
        $settings->method('channel')->willReturn(true);
        $plugin = new NativePdf($documents, $settings, new NullLogger());
        $native = $this->createStub(Invoice::class);
        $result = $plugin->aroundGetPdf($native, function () {
            self::fail('Native fallback should not be used.');
        }, [new DataObject(['store_id' => 1])]);
        self::assertInstanceOf(\Zend_Pdf::class, $result);
        self::assertCount(1, $result->pages);
    }

    public function testNativeUsesWholeFallbackWhenAnyStoreDisablesReplacement(): void
    {
        $documents = $this->createMock(Documents::class);
        $documents->expects(self::never())->method('render');
        $settings = $this->createStub(Settings::class);
        $settings->method('channel')->willReturnCallback(fn($channel, $type, $store) => $store === 1);
        $plugin = new NativePdf($documents, $settings, new NullLogger());
        $native = $this->createStub(Invoice::class);
        $entities = [new DataObject(['store_id' => 1]), new DataObject(['store_id' => 2])];
        $result = $plugin->aroundGetPdf($native, fn($received) => $received, $entities);
        self::assertSame($entities, $result);
    }

}
