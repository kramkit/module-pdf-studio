<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use KramKit\PdfStudio\Model\Data\ItemSort;
use KramKit\PdfStudio\Model\Profile\Schema;

class Sample
{
    private const LOGO = 'data:image/png;base64,'
        . 'iVBORw0KGgoAAAANSUhEUgAAAHAAAAAmCAIAAACTVYj2AAAACXBIWXMAAA7EAAAOxAGVKw4bAAABGUlEQVRoge2ZMQ6DMAxFS9WL'
        . 'dOUElToxcmJGbsF5OiBZUUSNgU+I2vcmFILsPJxYLc3z9b6BjvvVCfwaCBWDUDEIFYNQMQgVg1AxCBWDUDEP5940Dnbddn1w5M+h'
        . 'QsUgVAxCxSBUjNeUVPitzMbnwXSCDUYeXwzk5JMFiuQZSf70CrVI2QJswen1NyKPLwZaTczPMx7dKFGhaWYlw13C6ULn7WAvvCqn'
        . 'q1WcTVtNfhqHEk1p3hfBnViMra82Mr/t+qMVWlXFnYRtsshiSzSleqoyI14N8e1V0RnqzMwG04WlnffIYa066xvnMzJ/hexgW4Uic'
        . 'RV+eopBqBiEivGaEuyAChWDUDEIFYNQMQgVg1AxCBWDUDEIFfMBQwShCGiU6m4AAAAASUVORK5CYII=';

    public const ROWS = [
        ['Linen notebook', 'LN-207', 'Cover · Olive', '2', '24.00', '48.00', '9.60', '57.60'],
        ['Brass ruler', 'BR-045', 'Length · 20 cm', '1', '16.00', '16.00', '3.20', '19.20'],
        ['Mechanical pencil', 'MP-103', 'Finish · Graphite', '1', '12.00', '12.00', '2.40', '14.40']
    ];

    public function data(string $type, array $profile = []): array
    {
        $catalog = in_array($type, Schema::CATALOG, true);
        $items = [];
        $sortValues = [];
        $profile['type'] = $type;
        $sortKey = ItemSort::numericKey($profile);
        $rows = $type === 'product' ? [self::ROWS[0]] : self::ROWS;
        foreach ($rows as [$name, $sku, $option, $qty, $unit, $total, $tax, $inclusive]) {
            $unitInclusive = (float)$unit * 1.2;
            if ($sortKey !== null) {
                $sortValues[] = match ($sortKey) {
                    'qty' => $qty, 'price' => $unit, 'price_incl' => $unitInclusive, 'total' => $total,
                    'tax' => $tax, 'tax_rate' => 20, 'total_incl' => $inclusive, 'discount' => 0
                };
            }
            $items[] = [
                'name' => (string)__($name), 'sku' => $sku, 'options' => (string)__($option),
                'brochure_text' => (string)__($option) . "\n" . (string)__('A practical addition to the everyday collection.'),
                'qty' => $qty, 'price' => '€' . $unit, 'price_incl' => '€' . number_format($unitInclusive, 2),
                'total' => '€' . $total, 'tax' => '€' . $tax, 'tax_rate' => '20%', 'total_incl' => '€' . $inclusive,
                'discount' => '€0.00', 'attribute' => (string)__('Studio collection'), 'image' => ''
            ];
        }
        return [
            'number' => $catalog ? ($type === 'product' ? 'LN-207' : '2026') : '1000482',
            'type' => $type, 'store' => 'Studio North', 'currency' => 'EUR', 'customer_name' => 'Zoë Müller',
            'logo' => self::LOGO,
            'order_number' => in_array($type, Schema::CHILD, true) ? '1000461' : ($catalog ? '' : '1000482'),
            'date' => (string)__('12 May 2026'), 'payment' => (string)__('Bank transfer'),
            'shipping' => (string)__('Standard delivery'), 'tracking' => $type === 'shipment' ? 'ST 9327914' : '',
            'tracking_number' => $type === 'shipment' ? '9327914' : '', 'is_virtual' => false,
            'billing_postal' => "Zoë Müller\nLindenweg 21\n10115 Berlin\nDE",
            'delivery_postal' => "Zoë Müller\nAtelier Nord\nRosenstraße 6\n10178 Berlin\nDE",
            'billing' => "Zoë Müller\nLindenweg 21\n10115 Berlin\nDE",
            'delivery' => "Zoë Müller\nAtelier Nord\nRosenstraße 6\n10178 Berlin\nDE",
            'notes' => (string)__('Please use the side entrance.'),
            'has_tax' => !$catalog && !in_array($type, Schema::NO_PRICE, true), 'has_discount' => false,
            'items' => $type === 'terms' ? [] : ItemSort::rows($items, $profile, $sortValues),
            'totals' => [
                ['label' => (string)__('Subtotal'), 'value' => '€76.00', 'strong' => false],
                ['label' => (string)__('Tax'), 'value' => '€15.20', 'strong' => false],
                ['label' => (string)__('Grand total'), 'value' => '€91.20', 'strong' => true]
            ]
        ];
    }
}
