<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Warehouse;

use KramKit\PdfStudio\Model\Data\Fields;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Profile\Schema;

class PrintList
{
    public function __construct(private Renderer $renderer, private Schema $schema)
    {
    }

    public function render(array $plan): string
    {
        $profile = [
            'title' => (string)__('Warehouse pick list'), 'show_logo' => false,
            'show_billing' => false, 'show_delivery' => false, 'show_shipping' => false, 'barcode' => 'none',
            'columns' => ['check', 'sku', 'name', 'qty'],
            'column_style' => ['name' => ['label' => (string)__('Location and allocation')], 'qty' => ['label' => (string)__('Pick')]],
            'brand' => Fields::plain($plan['source']['name'], 120),
            'intro' => (string)__('Store view %1 · Warehouse %2', Fields::plain($plan['store']), $plan['source']['code'])
        ] + $this->schema->defaults('pick');
        $items = [];
        foreach ($plan['rows'] as $row) {
            $location = implode(' / ', array_filter([$row['zone'], $row['aisle'], $row['bin']],
                static fn(string $value): bool => $value !== ''));
            $options = [];
            foreach ($row['orders'] as $order) {
                $options[] = (string)__('Order #%1 · Pick %2 of %3 · Packed %4', $order['number'],
                    Run::display($order['allocated']), Run::display($order['required']), Run::display($order['packed']));
            }
            if ($row['shortage']) {
                $options[] = (string)__('Shortage %1', Run::display($row['shortage']));
            }
            $items[] = [
                'sku' => $row['sku'], 'name' => $location ?: (string)__('Location unavailable'),
                'qty' => Run::display($row['allocated']), 'options' => implode("\n", $options)
            ];
        }
        $data = [
            'type' => 'pick', 'items' => $items, 'store' => $plan['store'], 'date' => $plan['created'] . ' UTC',
            'number' => $plan['source']['code'], 'order_number' => '', 'customer_name' => '', 'notes' => '',
            'currency' => '', 'shipping' => '', 'tracking' => '', 'billing' => '', 'delivery' => '', 'payment' => '',
            'totals' => []
        ];
        return $this->renderer->render([[$profile, $data]]);
    }
}
