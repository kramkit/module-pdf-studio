<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use DOMDocument;
use DOMElement;
use DOMNode;
use KramKit\PdfStudio\Model\Data\Fields;
use Magento\Framework\Exception\LocalizedException;

/** Parse a bounded print layout. Only generated slots and escaped values reach the PDF engine. */
final class SourceLayout
{
    public const DEFAULTS = [
        'source_enabled' => false,
        'source_html' => "{{letterhead}}\n{{barcode}}\n{{content}}",
        'source_css' => ''
    ];
    private const SLOTS = ['letterhead', 'barcode', 'content', 'intro', 'details', 'items', 'totals', 'notes', 'body', 'blocks'];
    private const TEXT = ['number', 'order_number', 'date', 'store', 'customer_name', 'currency', 'type'];
    private const TAGS = [
        'div', 'p', 'span', 'b', 'strong', 'i', 'em', 'u', 'small', 'h1', 'h2', 'h3', 'h4',
        'br', 'hr', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tr', 'td', 'th'
    ];
    private const ROW = [
        'position', 'sku', 'name', 'qty', 'options', 'price', 'price_incl', 'tax', 'tax_rate',
        'total', 'total_incl', 'discount', 'attribute', 'barcode', 'image', 'check'
    ];
    private array $available;
    private array $seen = [];
    private int $nodes = 0;

    private function __construct(private array $profile, private array $slots, private array $rows, private array $values)
    {
        $this->available = array_fill_keys(Fields::columns($profile), true);
        $this->available['position'] = true;
        foreach ($profile['data_fields'] as $field) {
            $id = 'field.' . $field['source'] . '.' . $field['code'];
            if (in_array($field['slot'], ['item', 'column'], true)) {
                $this->available[$id] = true;
            } else {
                $this->values[$id] ??= '';
            }
        }
        if ($profile['show_options'] && $profile['type'] !== 'gift') {
            $this->available['options'] = true;
        }
    }

    public static function validate(array $profile): void
    {
        foreach (['source_html' => 24000, 'source_css' => 12000] as $key => $limit) {
            if (!is_string($profile[$key]) || strlen($profile[$key]) > $limit) {
                throw new LocalizedException(__('Use up to %1 UTF-8 bytes for %2.', $limit, $key));
            }
        }
        if ($profile['source_enabled']) {
            (new self($profile, [], [[]], []))->compose();
        }
    }

    public static function render(array $p, array $data, array $slots, array $rows, Tokens $tokens): string
    {
        $values = [];
        foreach (self::TEXT as $field) {
            $values[$field] = self::escape($tokens->expand('{{' . $field . '}}', $data));
        }
        foreach ($p['data_fields'] as $field) {
            $id = $field['source'] . '.' . $field['code'];
            if (in_array($field['slot'], ['details', 'totals'], true)) {
                $values['field.' . $id] = self::escape((string)($data['field_values'][$id]['value'] ?? ''));
            }
        }
        return (new self($p, $slots, $rows, $values))->compose();
    }

    private function compose(): string
    {
        $css = StyleRules::sheet($this->profile['source_css']);
        $text = $this->profile['source_html'];
        if (str_contains($text, '<!') || str_contains($text, '<?') || str_contains($text, "\0")) {
            throw new LocalizedException(__('Use an HTML fragment without declarations, comments or executable code.'));
        }
        $text = str_replace('&nbsp;', '&#160;', $text);
        $text = preg_replace('~<(br|hr)\s*>~i', '<$1/>', $text);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $old = libxml_use_internal_errors(true);
        try {
            libxml_clear_errors();
            if (!$doc->loadXML('<layout>' . $text . '</layout>', LIBXML_NONET | LIBXML_COMPACT)) {
                throw new LocalizedException(__('Check HTML near line %1. Close each tag and use &amp; for a literal ampersand.',
                    (int)(libxml_get_last_error()->line ?? 1)));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
        $body = $this->children($doc->documentElement, 0, null);
        $terms = $this->profile['type'] === 'terms';
        if (isset($this->seen['content'])) {
            if (array_intersect(['intro', 'details', 'items', 'totals', 'notes', 'body', 'blocks'], array_keys($this->seen))) {
                throw new LocalizedException(__('Use {{content}} once or arrange individual sections.'));
            }
        } elseif ($terms ? !isset($this->seen['body']) : !isset($this->seen['items'])) {
            throw new LocalizedException($terms ? __('Include {{body}} or {{content}} for the published terms.')
                : __('Include {{items}}, a repeating item row or {{content}}.'));
        } elseif ($this->profile['show_totals'] && !isset($this->seen['totals'])) {
            throw new LocalizedException(__('Include {{totals}} when totals are enabled.'));
        }
        return ($css !== '' ? '<style>' . $css . '</style>' : '') . $body;
    }

    private function children(DOMNode $parent, int $depth, ?array $row): string
    {
        $html = '';
        foreach ($parent->childNodes as $child) {
            if (++$this->nodes > 22000 || $depth > 12) {
                throw new LocalizedException(__('Simplify the nested HTML or shorten the repeating row.'));
            }
            if ($child->nodeType === XML_TEXT_NODE) {
                if (in_array($parent->nodeName, ['table', 'thead', 'tbody', 'tr', 'ol', 'ul'], true)
                    && trim($child->nodeValue) !== '') {
                    throw new LocalizedException(__('Place table or list text inside a cell or list item.'));
                }
                $html .= $this->text($child->nodeValue, $row, $parent->nodeName);
            } elseif ($child instanceof DOMElement) {
                $html .= $this->element($child, $depth, $row);
            } else {
                throw new LocalizedException(__('Use text and supported HTML elements only.'));
            }
            if (strlen($html) > 8000000) {
                throw new LocalizedException(__('Reduce the length of the custom layout or the number of item rows.'));
            }
        }
        return $html;
    }

    private function element(DOMElement $node, int $depth, ?array $row): string
    {
        $tag = $node->tagName;
        $parent = $node->parentNode->nodeName;
        $parents = [
            'tr' => ['table', 'thead', 'tbody'], 'td' => ['tr'], 'th' => ['tr'],
            'thead' => ['table'], 'tbody' => ['table'], 'li' => ['ul', 'ol']
        ];
        $children = [
            'table' => ['thead', 'tbody', 'tr'], 'tbody' => ['tr'], 'thead' => ['tr'],
            'tr' => ['td', 'th'], 'ol' => ['li'], 'ul' => ['li']
        ];
        if (!in_array($tag, self::TAGS, true) || $node->namespaceURI !== null
            || (isset($parents[$tag]) && !in_array($parent, $parents[$tag], true))
            || (isset($children[$parent]) && !in_array($tag, $children[$parent], true))
            || (isset($children[$tag]) && !$node->childElementCount)
            || (in_array($tag, ['br', 'hr'], true) && $node->hasChildNodes())) {
            throw new LocalizedException(__('Unsupported or misplaced HTML element on line %1.', $node->getLineNo()));
        }
        $attributes = '';
        $repeat = false;
        foreach ($node->attributes as $attr) {
            $name = $attr->nodeName;
            $value = $attr->nodeValue;
            if ($name === 'repeat' && $value === 'items' && $tag === 'tr' && $row === null && $parent !== 'thead') {
                $repeat = true;
                continue;
            }
            if ($name === 'style') {
                $value = StyleRules::declarations($value);
            } elseif (!match ($name) {
                'class' => preg_match('/\A[a-z][a-z0-9_-]{0,49}(?: +[a-z][a-z0-9_-]{0,49}){0,4}\z/i', $value),
                'align' => in_array($value, ['left', 'center', 'right'], true),
                'width' => preg_match('/\A(?:[1-9][0-9]?|100)%\z/', $value),
                'colspan' => in_array($tag, ['th', 'td'], true) && preg_match('/\A(?:[1-9]|1[0-6])\z/', $value),
                default => false
            }) {
                throw new LocalizedException(__('Check HTML attributes on line %1. Use class, style, align, width or colspan.', $node->getLineNo()));
            }
            $attributes .= ' ' . $name . '="' . self::escape($value) . '"';
        }
        $start = '<' . $tag . $attributes . '>';
        if ($repeat) {
            $this->take('items');
            if ($this->profile['type'] === 'terms' || !preg_match('/\{\{item\.(?:name|sku)\}\}/', $node->textContent)) {
                throw new LocalizedException(__('Use a repeating item row with a product name or SKU on an item document.'));
            }
            $html = '';
            foreach ($this->rows as $item) {
                $html .= $start . $this->children($node, $depth + 1, $item) . '</tr>';
                if (strlen($html) > 850000) {
                    throw new LocalizedException(__('Shorten the repeating item row or use a smaller selection.'));
                }
            }
            return $html;
        }
        return in_array($tag, ['hr', 'br'], true) ? $start
            : $start . $this->children($node, $depth + 1, $row) . '</' . $tag . '>';
    }

    private function text(string $text, ?array $row, string $parent): string
    {
        if (preg_match('/\{\{|\}\}/', preg_replace('/\{\{[a-z0-9_.]+\}\}/', '', $text))) {
            throw new LocalizedException(__('Check the braces around each HTML placeholder.'));
        }
        return preg_replace_callback('/\{\{([a-z0-9_.]+)\}\}/', function ($match) use ($row, $parent) {
            $key = $match[1];
            if (in_array($key, self::TEXT, true) || array_key_exists($key, $this->values)) {
                return $this->values[$key] ?? '';
            }
            if ($row !== null && str_starts_with($key, 'item.') && (in_array(substr($key, 5), self::ROW, true) || str_starts_with($key, 'item.field.'))) {
                $column = substr($key, 5);
                if (!isset($this->available[$column])) {
                    throw new LocalizedException(__('Enable the matching column or remove %1 from the item row.', $match[0]));
                }
                return $row[$column] ?? '';
            }
            if ($row === null && in_array($key, self::SLOTS, true) && in_array($parent, ['layout', 'div', 'td'], true)) {
                $this->take($key);
                return $this->slots[$key] ?? '';
            }
            throw new LocalizedException(__('Unknown or misplaced placeholder %1.', $match[0]));
        }, self::escape($text));
    }

    private function take(string $key): void
    {
        if (isset($this->seen[$key])) {
            throw new LocalizedException(__('Place %1 only once.', '{{' . $key . '}}'));
        }
        $this->seen[$key] = true;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
