<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Data\Totals;
use Magento\Framework\DataObject;
use Magento\Sales\Model\Order\Pdf\Config;
use Magento\Sales\Model\Order\Pdf\Total\Factory;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Model/Data/Totals.php';

class TotalsTest extends TestCase
{
    public function testStoredDeductionsAndConfiguredFeeKeepTheirSigns(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getTotals')->willReturn([
            ['source_field' => 'subtotal', 'title' => 'Subtotal', 'sort_order' => 100],
            ['source_field' => 'custom_fee', 'title' => 'Handling fee', 'sort_order' => 200],
            ['source_field' => 'gift_cards_amount', 'title' => 'Gift cards', 'sort_order' => 300],
            ['source_field' => 'grand_total', 'title' => 'Grand total', 'sort_order' => 700]
        ]);
        $order = new DataObject([
            'subtotal' => '100', 'custom_fee' => '5', 'gift_cards_amount' => 20, 'customer_balance_amount' => 4,
            'grand_total' => '81'
        ]);
        $totals = (new Totals($config, $this->createStub(Factory::class)))->build(
            $order, $order, static fn($value) => number_format($value, 2)
        );
        self::assertSame(['100.00', '5.00', '-20.00', '-4.00', '81.00'], array_column($totals, 'value'));
        self::assertTrue($totals[4]['strong']);
    }
}
