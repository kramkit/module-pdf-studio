<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Warehouse\Run;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Model/Warehouse/Run.php';
require_once dirname((new \ReflectionClass(Phrase::class))->getFileName()) . '/Phrase/__.php';

final class WarehouseRunTest extends TestCase
{
    public function testAllocationHonorsInputOrderAndSortsLocationsNaturally(): void
    {
        $rows = Run::allocate([
            'X-光' => [['number' => '1008', 'required' => 20000], ['number' => '1009', 'required' => 30000]],
            'Ü-7' => [['number' => '1009', 'required' => 10000]],
            'M-6' => [['number' => '1009', 'required' => 30000]]
        ], ['X-光' => 43250, 'Ü-7' => 20000], [
            'X-光' => ['zone' => 'Á', 'aisle' => '10', 'bin' => 'B-3'], 'Ü-7' => ['zone' => 'Á', 'aisle' => '2', 'bin' => 'C-6']
        ]);
        self::assertSame(['Ü-7', 'X-光', 'M-6'], array_column($rows, 'sku'));
        self::assertSame([20000, 23250], array_column($rows[1]['orders'], 'allocated'));
        self::assertSame(6750, $rows[1]['shortage']);
        self::assertSame(30000, $rows[2]['shortage']);
        self::assertSame('2.325', Run::display($rows[1]['orders'][1]['allocated']));
    }

    public function testRepeatedAndFractionalScansStopAtThisOrdersAllocation(): void
    {
        $plan = ['rows' => Run::allocate([
            'X-光' => [['number' => '1', 'required' => 25000], ['number' => '2', 'required' => 10000]]
        ], ['X-光' => 40000], ['X-光' => ['barcode' => '0123456789012']])];
        self::assertSame(10000, Run::scan($plan, '1', '0123456789012', '1')['packed']);
        self::assertSame(20000, Run::scan($plan, '1', 'X-光', '1')['packed']);
        self::assertSame(25000, Run::scan($plan, '1', 'X-光', '0.5')['packed']);
        self::assertSame(10000, Run::scan($plan, '2', 'X-光', '1')['packed']);
        $snapshot = $plan;
        try {
            Run::scan($plan, '1', 'X-光', '0.0001');
            self::fail('An overpacked quantity was accepted.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString('exceeds', $error->getMessage());
        }
        self::assertSame($snapshot, $plan);
    }

    public function testAmbiguousBarcodeDoesNotVerifyAnItem(): void
    {
        $plan = ['rows' => Run::allocate([
            'K-1' => [['number' => '18', 'required' => 10000]], 'N-2' => [['number' => '18', 'required' => 10000]]
        ], ['K-1' => 20000, 'N-2' => 20000], ['K-1' => ['barcode' => '0123'], 'N-2' => ['barcode' => '0123']])];
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('matches several items');
        Run::scan($plan, '18', '0123', '1');
    }
}
