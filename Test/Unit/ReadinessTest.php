<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Readiness;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use PHPUnit\Framework\TestCase;

final class ReadinessTest extends TestCase
{
    public function testDatabaseAndEncryptionFailuresKeepSensitiveMessagesPrivate(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::exactly(9))->method('getConnection')
            ->willThrowException(new \RuntimeException('private connection details'));
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->expects(self::once())->method('encrypt')
            ->willThrowException(new \RuntimeException('private encryption details'));
        $probe = new Readiness($resource, $encryptor);
        $results = $probe->inspect(true);
        self::assertSame(array_fill(0, 10, 'FAIL'), array_column($results, 0));
        self::assertStringNotContainsString('private', json_encode($results, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('kramkit_pdf_original', $results[4][1]);
    }

    public function testPlaintextFallbackIsRejected(): void
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willThrowException(new \RuntimeException('No database'));
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->expects(self::once())->method('encrypt')->willReturnArgument(0);
        $encryptor->expects(self::never())->method('decrypt');
        $results = (new Readiness($resource, $encryptor))->inspect(false);
        self::assertSame('FAIL', $results[array_key_last($results)][0]);
    }
}
