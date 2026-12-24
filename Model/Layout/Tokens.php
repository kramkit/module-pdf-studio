<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

class Tokens
{
    public function expand(string $text, array $data): string
    {
        if (in_array($data['type'] ?? '', ['gift', 'terms'], true)) {
            $data['customer_name'] = '';
        }
        $map = [];
        foreach (['number', 'order_number', 'date', 'store', 'customer_name', 'currency', 'type'] as $name) {
            $map['{{' . $name . '}}'] = (string)($data[$name] ?? '');
        }
        return strtr($text, $map);
    }

    public function filename(string $pattern, array $data): string
    {
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '-', $this->expand($pattern, $data));
        $name = trim(substr($name, 0, 130), '-_');
        return ($name ?: 'document') . '.pdf';
    }
}
