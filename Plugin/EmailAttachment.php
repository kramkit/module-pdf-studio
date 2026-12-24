<?php

declare(strict_types=1);

namespace KramKit\PdfStudio\Plugin;

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Settings;
use Magento\Framework\Mail\EmailMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;

class EmailAttachment
{
    private array $builders = [];
    private \WeakMap $templateVars;

    public function __construct(
        private EmailContext $context,
        private Documents $documents,
        private Settings $settings,
        private LoggerInterface $logger,
        private \KramKit\PdfStudio\Model\Invoice\Service $invoiceExport
    ) {
        $this->templateVars = new \WeakMap();
    }

    public function aroundSend($subject, callable $proceed)
    {
        $getBuilder = \Closure::bind(
            static fn($sender) => $sender->transportBuilder,
            null,
            \Magento\Sales\Model\Order\Email\SenderBuilder::class
        );
        try {
            $builder = $getBuilder($subject);
        } catch (\Throwable $e) {
            $this->logger->warning('PDF Studio could not identify the sales mail builder.', ['exception' => $e]);
            return $proceed();
        }
        $this->builders[] = $builder;
        try {
            return $proceed();
        } finally {
            unset($this->templateVars[$builder]);
            array_pop($this->builders);
        }
    }

    public function aroundSendCopyTo($subject, callable $proceed)
    {
        return $this->aroundSend($subject, $proceed);
    }

    public function beforeSetTemplateVars($subject, $vars): array
    {
        if ($this->builders && $this->builders[array_key_last($this->builders)] === $subject) {
            $this->templateVars[$subject] = $vars;
        }
        return [$vars];
    }

    public function afterGetTransport($subject, $transport)
    {
        $vars = $this->templateVars[$subject] ?? null;
        unset($this->templateVars[$subject]);
        $context = $this->context->current();
        if (
            !$this->builders || $this->builders[array_key_last($this->builders)] !== $subject
            || !$context || !$context[0] || !is_array($vars)
        ) {
            return $transport;
        }
        [$type, $entity] = $context;
        if (($vars[$type] ?? null) !== $entity || (int) $entity->getStoreId() <= 0) {
            return $transport;
        }
        try {
            $message = $transport->getMessage();
            if (!$message instanceof EmailMessage || !$message->getSymfonyMessage()->getBody()) {
                return $transport;
            }
            $symfony = $message->getSymfonyMessage();
            $body = $symfony->getBody();
            $parts = $body instanceof MixedPart ? $body->getParts() : [$body];
            $originalCount = count($parts);
            $this->addPart($parts, 'email', $type, $entity, $type, $entity);
            try {
                if ($this->settings->channel('terms', $type, (int) $entity->getStoreId())) {
                    $order = $type === 'order' ? $entity : $entity->getOrder();
                    if ($order) {
                        $this->addPart($parts, 'terms', $type, $entity, 'terms', $order);
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->warning('PDF Studio could not prepare email terms.', ['exception' => $e]);
            }
            if (count($parts) > $originalCount) {
                $symfony->setBody(new MixedPart(...$parts));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('PDF Studio could not attach documents to the sales email.', ['exception' => $e]);
        }
        return $transport;
    }

    private function addPart(array &$parts, string $channel, string $eventType, object $event, string $documentType, object $entity): void
    {
        if ($channel === 'email' && in_array($eventType, ['invoice', 'creditmemo'], true)) {
            $storeId = (int)$event->getStoreId();
            if ($this->settings->invoice('email', 'facturx', $storeId, $eventType)) {
                try {
                    $parts[] = new DataPart($this->invoiceExport->export('facturx', $entity),
                        $this->invoiceExport->filename('facturx', $entity), $this->invoiceExport->mime('facturx'));
                } catch (\Throwable $e) {
                    $this->logger->warning('PDF Studio could not render an email attachment.');
                }
                return;
            }
            if ($this->settings->invoice('email', 'xrechnung', $storeId, $eventType)) {
                try {
                    $parts[] = new DataPart($this->invoiceExport->export('xrechnung', $entity),
                        $this->invoiceExport->filename('xrechnung', $entity), $this->invoiceExport->mime('xrechnung'));
                } catch (\Throwable $e) {
                    $this->logger->warning('PDF Studio could not render an email attachment.');
                }
            }
        }
        try {
            if (!$this->settings->channel($channel, $eventType, (int) $event->getStoreId())) {
                return;
            }
            $parts[] = new DataPart(
                $this->documents->render($documentType, [$entity]),
                $this->documents->filename($documentType, $entity),
                'application/pdf'
            );
        } catch (\Throwable $e) {
            $this->logger->warning('PDF Studio could not render an email attachment.');
        }
    }
}
