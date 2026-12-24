<?php

declare(strict_types=1);

use KramKit\PdfStudio\Plugin\EmailContext;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Plugin/EmailContext.php';

final class EmailContextTest extends TestCase
{
    public function testNestedSendRestoresContextAndClearsAfterException(): void
    {
        $context = new EmailContext();
        $orderSender = $this->createStub(OrderSender::class);
        $invoiceSender = $this->createStub(InvoiceSender::class);
        $order = new stdClass();
        $invoice = new stdClass();
        try {
            $context->aroundSend($orderSender, function () use ($context, $invoiceSender, $order, $invoice): void {
                self::assertSame(['order', $order], $context->current());
                try {
                    $context->aroundSend($invoiceSender, function () use ($context, $invoice): void {
                        self::assertSame(['invoice', $invoice], $context->current());
                        throw new RuntimeException('test');
                    }, $invoice);
                } catch (RuntimeException $error) {
                    self::assertSame('test', $error->getMessage());
                }
                self::assertSame(['order', $order], $context->current());
                throw new RuntimeException('outer');
            }, $order);
            self::fail('Exception was not propagated');
        } catch (RuntimeException $error) {
            self::assertSame('outer', $error->getMessage());
        }
        self::assertNull($context->current());
    }
}
