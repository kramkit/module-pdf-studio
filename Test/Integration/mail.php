<?php
declare(strict_types=1);

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Invoice\Service;
use KramKit\PdfStudio\Model\Settings;
use KramKit\PdfStudio\Plugin\EmailAttachment;
use KramKit\PdfStudio\Plugin\EmailContext;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\EmailMessage;
use Magento\Framework\Mail\MimeInterface;
use Magento\Framework\Mail\MimeMessage;
use Magento\Framework\Mail\MimePart;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\SenderBuilder;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\AbstractLogger;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Part\AbstractMultipartPart;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\AlternativePart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$check = static function (bool $valid, string $test): void {
    if (!$valid) {
        throw new RuntimeException('Failed ' . $test);
    }
    echo 'PASS ' . $test . PHP_EOL;
};

$config = new class implements ScopeConfigInterface {
    public string $formats = 'xrechnung';

    public function getValue($path, $scopeType = self::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        if ($scopeType !== ScopeInterface::SCOPE_STORE || $scopeCode !== 7) {
            return null;
        }
        return match ($path) {
            'kramkit_pdf/delivery/enabled' => '1',
            'kramkit_pdf/delivery/email', 'kramkit_pdf/delivery/terms' => 'invoice',
            'kramkit_pdf/invoice/admin' => 'facturx,xrechnung',
            'kramkit_pdf/invoice/email' => $this->formats,
            default => null,
        };
    }

    public function isSetFlag($path, $scopeType = self::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        return (bool)$this->getValue($path, $scopeType, $scopeCode);
    }
};
$documents = new class extends Documents {
    public bool $fail = false;
    public array $rendered = [];

    public function __construct()
    {
    }

    public function render(string $type, array $entities): string
    {
        $this->rendered[] = [$type, $entities[0]->getIncrementId()];
        if ($this->fail) {
            throw new RuntimeException('Fixture PDF render failure.');
        }
        return '%PDF-' . $type . '-' . $entities[0]->getIncrementId();
    }

    public function filename(string $type, object $entity): string
    {
        return $type . '-' . $entity->getIncrementId() . '.pdf';
    }
};
$export = new class extends Service {
    public bool $fail = false;
    public array $formats = [];

    public function __construct()
    {
    }

    public function export(string $format, object $invoice, ?array $profile = null): string
    {
        $this->formats[] = $format;
        if ($this->fail) {
            throw new RuntimeException('Fixture electronic invoice export failure.');
        }
        return $format === 'facturx' ? '%PDF-Factur-X' : '<invoice>9001</invoice>';
    }
};
$logger = new class extends AbstractLogger {
    public array $levels = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->levels[] = $level;
    }
};
$context = new EmailContext();
$attachment = new EmailAttachment($context, $documents, new Settings($config), $logger, $export);

// Keep the fixture independent of Magento's database, configuration, and transport services.
$fixture = static fn(string $class) => (new ReflectionClass($class))->newInstanceWithoutConstructor();
$order = $fixture(Order::class)->setData(['increment_id' => '8001', 'store_id' => 7]);
$invoice = $fixture(Order\Invoice::class)->setData(['increment_id' => '9001'])->setOrder($order);
$optOut = $fixture(Order\Invoice::class)->setData(['increment_id' => '9002', 'store_id' => 8]);
$sender = $fixture(InvoiceSender::class);
$builder = $fixture(TransportBuilder::class);
$senderBuilder = new class ($builder) extends SenderBuilder {
    public function __construct(TransportBuilder $builder)
    {
        $this->transportBuilder = $builder;
    }
};

$newTransport = static function (string $recipient, ?string $bcc = null) use ($fixture): array {
    $plain = new MimePart('Café order receipt', MimeInterface::TYPE_TEXT);
    $html = new MimePart('<p>Café order receipt</p>', MimeInterface::TYPE_HTML);
    $alternative = new AlternativePart($plain->getMimePart(), $html->getMimePart());
    $existing = new MimePart(
        'Original merchant attachment',
        type: 'application/octet-stream',
        fileName: 'merchant.txt',
        disposition: MimeInterface::DISPOSITION_ATTACHMENT,
        encoding: MimeInterface::ENCODING_BASE64
    );
    $original = new MixedPart($alternative, $existing->getMimePart());
    $mime = (new MimeMessage([$html]))->getMimeMessage();
    $mime->setBody($original);
    $mime->getHeaders()->addMailboxListHeader('From', [new Address('store@example.invalid', 'Fixture Store')]);
    $mime->getHeaders()->addMailboxListHeader('To', [new Address($recipient)]);
    if ($bcc !== null) {
        $mime->getHeaders()->addMailboxListHeader('Bcc', [new Address($bcc)]);
    }
    $message = $fixture(EmailMessage::class)->setBody($mime)->setSubject('Fixture invoice');
    $transport = new class ($message) implements TransportInterface {
        public function __construct(private EmailMessage $message)
        {
        }

        public function getMessage(): EmailMessage
        {
            return $this->message;
        }

        public function sendMessage(): void
        {
            throw new LogicException('This fixture cannot deliver messages.');
        }
    };
    return [$transport, $original, $alternative];
};
$prepare = static function (TransportInterface $transport, Order\Invoice $entity) use ($attachment, $builder) {
    $builder->setTemplateVars(...$attachment->beforeSetTemplateVars($builder, ['invoice' => $entity]));
    return $attachment->afterGetTransport($builder, $transport);
};
$send = static function (Order\Invoice $entity, callable $prepareMail, bool $copies = false) use (
    $context, $attachment, $sender, $senderBuilder
) {
    return $context->aroundSend($sender, static function () use ($attachment, $senderBuilder, $prepareMail, $copies) {
        return $copies
            ? $attachment->aroundSendCopyTo($senderBuilder, $prepareMail)
            : $attachment->aroundSend($senderBuilder, $prepareMail);
    }, $entity);
};
$attachments = static function (AbstractPart $part) use (&$attachments): array {
    if ($part instanceof DataPart) {
        return [[$part->getFilename(), $part->getContentType(), $part->getBody()]];
    }
    if ($part instanceof AbstractMultipartPart) {
        return array_merge([], ...array_map($attachments, $part->getParts()));
    }
    return [];
};

[$customer, $original, $alternative] = $newTransport('buyer@example.invalid', 'bcc@example.invalid');
$preserved = $send($invoice, static function () use ($prepare, $customer, $invoice, $attachment, $builder): bool {
    $transport = $prepare($customer, $invoice);
    $body = $transport->getMessage()->getBody();
    $attachment->afterGetTransport($builder, $transport);
    return $transport === $customer && $transport->getMessage()->getBody() === $body;
});
$check($preserved, 'transport identity and no duplicate attachment on repeated inspection');
$expected = [
    ['merchant.txt', 'application/octet-stream', 'Original merchant attachment'],
    ['xrechnung-9001.xml', 'application/xml', '<invoice>9001</invoice>'],
    ['invoice-9001.pdf', 'application/pdf', '%PDF-invoice-9001'],
    ['terms-8001.pdf', 'application/pdf', '%PDF-terms-8001'],
];
$message = $customer->getMessage();
$body = $message->getBody();
$check(
    $body instanceof MixedPart && $body->getParts()[0] === $alternative
    && $attachments($body) === $expected,
    'original multipart alternative, merchant attachment, electronic document, PDF and terms'
);
$wire = $message->toString();
$headers = $message->getSymfonyMessage()->getHeaders();
$check(
    $message->getSubject() === 'Fixture invoice'
    && $headers->get('Bcc')->getAddresses()[0]->getAddress() === 'bcc@example.invalid'
    && str_contains($wire, 'To: buyer@example.invalid')
    && !str_contains($wire, 'Bcc:')
    && substr_count($wire, 'Content-Type: multipart/mixed') === 1
    && str_contains($wire, 'Content-Type: multipart/alternative')
    && substr_count($wire, 'Caf=C3=A9 order receipt') === 2
    && substr_count($wire, 'filename=invoice-9001.pdf') === 1,
    'serialized MIME preserves the body, recipient, subject and envelope-only Bcc'
);

$send($invoice, static function () use ($newTransport, $prepare, $invoice, $attachments, $expected, $check): void {
    foreach (['finance@example.invalid', 'archive@example.invalid'] as $copyAddress) {
        [$copy] = $newTransport($copyAddress);
        $message = $prepare($copy, $invoice)->getMessage();
        $check(
            str_contains($message->toString(), 'To: ' . $copyAddress)
            && $attachments($message->getBody()) === $expected,
            'separate copy receives one of each attachment'
        );
    }
}, true);
$check($attachments($customer->getMessage()->getBody()) === $expected, 'separate copies leave the customer message intact');

[$disabled, $disabledBody] = $newTransport('buyer@example.invalid');
$before = [$documents->rendered, $export->formats];
$send($optOut, static fn() => $prepare($disabled, $optOut));
$check(
    $disabled->getMessage()->getBody() === $disabledBody && [$documents->rendered, $export->formats] === $before,
    'store opt-out leaves the original body untouched without rendering'
);

[$unrelated, $unrelatedBody] = $newTransport('buyer@example.invalid');
$send($invoice, static fn() => $prepare($unrelated, $optOut));
$prepare($unrelated, $invoice);
$check(
    $context->current() === null && $unrelated->getMessage()->getBody() === $unrelatedBody
    && [$documents->rendered, $export->formats] === $before,
    'mismatched and out-of-scope messages receive no attachments'
);

$config->formats = 'facturx,xrechnung';
[$combined] = $newTransport('buyer@example.invalid');
$send($invoice, static fn() => $prepare($combined, $invoice));
$check(
    $attachments($combined->getMessage()->getBody()) === [
        $expected[0], ['facturx-9001.pdf', 'application/pdf', '%PDF-Factur-X'], $expected[3]
    ],
    'Factur-X replaces the ordinary invoice PDF and takes precedence over XRechnung'
);

$config->formats = 'xrechnung';
$export->fail = true;
[$fallback] = $newTransport('buyer@example.invalid');
$send($invoice, static fn() => $prepare($fallback, $invoice));
$check(
    $attachments($fallback->getMessage()->getBody()) === [$expected[0], $expected[2], $expected[3]],
    'XRechnung export failure retains the standard PDF and terms'
);

$documents->fail = true;
[$failed, $failedBody] = $newTransport('buyer@example.invalid');
$send($invoice, static fn() => $prepare($failed, $invoice));
$check(
    $failed->getMessage()->getBody() === $failedBody && count($logger->levels) === 4
    && array_unique($logger->levels) === ['warning'],
    'render failures preserve the original message and log warnings'
);
