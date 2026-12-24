<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use Magento\GiftMessage\Model\ResourceModel\Message\CollectionFactory;

class GiftNotes
{
    public const TYPES = ['gift', 'order', 'packing', 'shipment'];

    public function __construct(private CollectionFactory $messages)
    {
    }

    /** Fetch only the messages linked to this order or the items actually being printed. */
    public function load(object $order, array $items, bool $child): array
    {
        $ids = [(int)$order->getData('gift_message_id')];
        foreach ($items as $item) {
            $ids[] = (int)($child ? $item->getOrderItem() : $item)?->getData('gift_message_id');
        }
        $ids = array_values(array_unique(array_filter($ids, static fn($id) => $id > 0)));
        if (!$ids) {
            return [];
        }
        $lines = [];
        foreach ($this->messages->create()->addFieldToFilter('gift_message_id', ['in' => $ids]) as $message) {
            $note = self::format($message);
            if ($note !== '') {
                $lines[(int)$message->getId()] = $note;
            }
        }
        return $lines;
    }

    public static function format(object $message): string
    {
        $body = Fields::plain($message->getData('message'), 1500);
        if ($body === '') {
            return '';
        }
        $to = Fields::plain($message->getData('recipient'), 100);
        $from = Fields::plain($message->getData('sender'), 100);
        return implode("\n", array_filter([
            $to !== '' ? (string)__('To %1', $to) : '', $body, $from !== '' ? (string)__('From %1', $from) : ''
        ], static fn($line) => $line !== ''));
    }
}
