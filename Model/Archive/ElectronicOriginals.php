<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Archive;

use KramKit\PdfStudio\Model\Invoice\CreditEligibility;
use KramKit\PdfStudio\Model\Invoice\Service;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;

class ElectronicOriginals
{
    private const KEY = ['document_type' => true, 'entity_id' => true, 'store_id' => true];
    private const FACTURX = ['facturx', 'facturx_xml'];
    private const MAX_ENCRYPTED_BYTES = 12 * 1024 * 1024;

    public function __construct(private ElectronicRepository $repository, private EncryptorInterface $encryptor)
    {
    }

    public function issue(string $format, object $entity, callable $render): string
    {
        try {
            $key = $this->identity($entity, $format);
            $this->requireDocument($key);
            $formats = $this->family($format);
            $records = $this->repository->records($key, $formats);
            if (isset($records[$format])) {
                return $this->existing($records, $format, $key['order_id']);
            }
            // Render outside the source row lock. Recheck both formats under that lock before storing anything.
            $bytes = $format === 'facturx_xml' && isset($records['facturx'])
                ? ElectronicAttachment::xml($this->decode($records['facturx'], $key['order_id'])) : $render();
            $this->validate($bytes, $format, $key['document_type'], $key['increment_id']);
            return $this->repository->transaction(function () use ($key, $formats, $format, $bytes) {
                $this->requireDocument($key, true);
                $records = $this->repository->records($key, $formats, true);
                if (isset($records[$format])) {
                    return $this->existing($records, $format, $key['order_id']);
                }
                if ($format === 'facturx_xml' && isset($records['facturx'])) {
                    $bytes = ElectronicAttachment::xml($this->decode($records['facturx'], $key['order_id']));
                    $this->validate($bytes, $format, $key['document_type'], $key['increment_id']);
                } elseif ($format === 'facturx' && isset($records['facturx_xml'])) {
                    $this->assertPair($bytes, $this->decode($records['facturx_xml'], $key['order_id']));
                }
                $record = array_intersect_key($key, self::KEY) + [
                    'format' => $format, 'order_id' => $key['order_id'], 'bytes' => strlen($bytes),
                    'issued_at' => gmdate('Y-m-d H:i:s'), 'purged_at' => null
                ];
                $plain = $this->prefix($record) . $bytes . '!';
                $content = $this->encryptor->encrypt($plain);
                if (!$content || $content === $plain || strlen($content) > self::MAX_ENCRYPTED_BYTES) {
                    throw new Unavailable(__('The electronic original could not be encrypted.'));
                }
                $record['content'] = $content;
                if ($this->decode($record, $key['order_id']) !== $bytes) {
                    throw new Unavailable(__('The electronic original could not be verified.'));
                }
                $this->repository->insert($record);
                return $bytes;
            });
        } catch (LocalizedException $error) {
            throw $error;
        } catch (\Throwable) {
            throw new Unavailable(__('The electronic original could not be issued. Check document generation and archive storage.'));
        }
    }

    public function export(string $type, int $entityId, int $storeId, string $format): string
    {
        try {
            $key = $this->key($type, $entityId, $storeId, $format);
            $records = $this->repository->records($key, $this->family($format));
            if (!isset($records[$format])) {
                throw new Unavailable(__('No electronic original exists for this document, store and format.'));
            }
            return $this->existing($records, $format, (int)$records[$format]['order_id']);
        } catch (Unavailable $error) {
            throw $error;
        } catch (\Throwable) {
            throw new Unavailable(__('The electronic original could not be read.'));
        }
    }

    public function purge(string $type, int $entityId, int $storeId, string $format): bool
    {
        try {
            $key = $this->key($type, $entityId, $storeId, $format);
            return $this->repository->transaction(function () use ($key, $format) {
                $this->repository->lockDocument($key);
                $formats = $this->family($format);
                $records = $this->repository->records($key, $formats, true);
                $active = array_filter($records, static fn(array $record): bool => $record['purged_at'] === null);
                if (!$active) {
                    return false;
                }
                $orderId = (int)reset($active)['order_id'];
                $time = gmdate('Y-m-d H:i:s');
                foreach ($formats as $item) {
                    if (!isset($records[$item]) || $records[$item]['purged_at'] === null) {
                        $this->repository->tombstone($key + [
                            'format' => $item, 'order_id' => $orderId, 'bytes' => 0, 'content' => null,
                            'issued_at' => null, 'purged_at' => $time
                        ]);
                    }
                }
                return true;
            });
        } catch (Unavailable $error) {
            throw $error;
        } catch (\Throwable) {
            throw new Unavailable(__('The electronic original could not be purged.'));
        }
    }

    private function existing(array $records, string $format, int $orderId): string
    {
        $bytes = $this->decode($records[$format], $orderId);
        if (isset($records['facturx'], $records['facturx_xml'])) {
            $this->assertPair(
                $format === 'facturx' ? $bytes : $this->decode($records['facturx'], $orderId),
                $format === 'facturx_xml' ? $bytes : $this->decode($records['facturx_xml'], $orderId)
            );
        }
        return $bytes;
    }

    private function assertPair(string $pdf, string $xml): void
    {
        if (ElectronicAttachment::xml($pdf) !== $xml) {
            throw new Unavailable(__('The Factur-X PDF and the issued XML differ. Review the saved original and issuing configuration.'));
        }
    }

    private function requireDocument(array $key, bool $lock = false): void
    {
        if (!$this->repository->verified($key, $lock)) {
            throw new Unavailable(__('Save the eligible document in this store before issuing an electronic original.'));
        }
    }

    private function identity(object $entity, string $format): array
    {
        if (!$entity instanceof Invoice && !$entity instanceof Creditmemo) {
            throw new Unavailable(__('Select a saved invoice or credit memo.'));
        }
        $isCredit = $entity instanceof Creditmemo;
        $key = $this->key($isCredit ? 'creditmemo' : 'invoice', (int)$entity->getId(), (int)$entity->getStoreId(), $format);
        if ($isCredit && ($issue = CreditEligibility::issue($entity)) !== null) {
            throw new Unavailable($issue);
        }
        $order = $entity->getOrder();
        if ((int)$entity->getOrderId() < 1 || (int)$order->getId() !== (int)$entity->getOrderId()
            || (int)$order->getStoreId() !== $key['store_id'] || (string)$entity->getIncrementId() === '') {
            throw new Unavailable(__('The issuing order and store could not be verified.'));
        }
        if ($isCredit) {
            $original = $entity->getInvoice();
            if (!$original || (int)$original->getId() !== (int)$entity->getInvoiceId()
                || (int)$original->getOrderId() !== (int)$entity->getOrderId() || (int)$original->getStoreId() !== $key['store_id']) {
                throw new Unavailable(__('The credit memo needs a valid original invoice recorded for the same order and store.'));
            }
        }
        return $key + [
            'order_id' => (int)$entity->getOrderId(), 'increment_id' => (string)$entity->getIncrementId(),
            'invoice_id' => $isCredit ? (int)$entity->getInvoiceId() : null
        ];
    }

    private function key(string $type, int $entityId, int $storeId, string $format): array
    {
        if (!in_array($type, ['invoice', 'creditmemo'], true) || $entityId < 1 || $entityId > 4294967295
            || $storeId < 1 || $storeId > 65535 || !isset(Service::FORMATS[$format])) {
            throw new Unavailable(__('Choose a supported electronic document type, format and store.'));
        }
        return ['document_type' => $type, 'entity_id' => $entityId, 'store_id' => $storeId];
    }

    private function family(string $format): array
    {
        return in_array($format, self::FACTURX, true) ? self::FACTURX : [$format];
    }

    private function decode(array $record, int $orderId): string
    {
        if ($record['purged_at'] !== null) {
            throw new Unavailable(__('This electronic original was purged.'));
        }
        $bytes = (int)$record['bytes'];
        $prefix = $this->prefix($record);
        if ($bytes < 1 || $bytes > Originals::MAX_BYTES || (int)$record['order_id'] !== $orderId
            || !$record['content'] || strlen($record['content']) > self::MAX_ENCRYPTED_BYTES) {
            throw new Unavailable(__('The electronic original could not be verified.'));
        }
        $plain = $this->encryptor->decrypt($record['content']);
        if (strlen($plain) !== strlen($prefix) + $bytes + 1 || !str_starts_with($plain, $prefix) || !str_ends_with($plain, '!')) {
            throw new Unavailable(__('The electronic original could not be verified.'));
        }
        $content = substr($plain, strlen($prefix), $bytes);
        $this->validate($content, $record['format'], $record['document_type']);
        return $content;
    }

    private function validate(string $bytes, string $format, string $type, ?string $number = null): void
    {
        if ($bytes === '' || strlen($bytes) > Originals::MAX_BYTES) {
            throw new Unavailable(__('The electronic original must contain up to 8 MiB of document data.'));
        }
        if ($format === 'facturx') {
            if (!str_starts_with($bytes, '%PDF-')) {
                throw new Unavailable(__('The electronic PDF could not be verified.'));
            }
            $bytes = ElectronicAttachment::xml($bytes);
            if ($bytes === '' || strlen($bytes) > Originals::MAX_BYTES) {
                throw new Unavailable(__('The embedded Factur-X XML has an invalid size.'));
            }
        }
        $xml = new \DOMDocument();
        if (stripos($bytes, '<!DOCTYPE') !== false || !$xml->loadXML($bytes, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $xml->documentElement?->localName !== 'CrossIndustryInvoice'
            || $xml->documentElement?->namespaceURI !== 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100') {
            throw new Unavailable(__('The electronic invoice XML could not be verified.'));
        }
        $xpath = new \DOMXPath($xml);
        $xpath->registerNamespace('rsm', $xml->documentElement->namespaceURI);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        $root = '/rsm:CrossIndustryInvoice';
        $document = $root . '/rsm:ExchangedDocument';
        $guideline = 'urn:cen.eu:en16931:2017' . ($format === 'xrechnung' ? '#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0' : '');
        if ($xpath->evaluate('string(' . $root . '/rsm:ExchangedDocumentContext/ram:GuidelineSpecifiedDocumentContextParameter/ram:ID)') !== $guideline
            || $xpath->evaluate('string(' . $document . '/ram:TypeCode)') !== ($type === 'creditmemo' ? '381' : '380')
            || ($number !== null && $xpath->evaluate('string(' . $document . '/ram:ID)') !== trim($number))) {
            throw new Unavailable(__('The electronic original XML does not match this document or format.'));
        }
    }

    private function prefix(array $record): string
    {
        return 'electronic-original-v1:' . $record['document_type'] . ':' . $record['format'] . ':'
            . $record['store_id'] . ':' . $record['entity_id'] . ':' . $record['order_id'] . ':';
    }
}
