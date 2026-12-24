<?php

declare(strict_types=1);

use App\Fifo;
use App\InsufficientStock;
use App\Ledger;
use PHPUnit\Framework\TestCase;

final class LedgerTest extends TestCase
{
    private function ledgerWithSeed(): Ledger
    {
        $ledger = Ledger::open(':memory:');
        $ledger->install(__DIR__ . '/../database/schema.sql', __DIR__ . '/../database/seed.json');
        return $ledger;
    }

    public function test_fifo_takes_oldest_batch_first_and_splits_across_batches(): void
    {
        $result = Fifo::run(
            [
                ['id' => 1, 'product_id' => 1, 'date' => '2026-12-01', 'qty' => 1, 'unit_cost' => 800],
                ['id' => 2, 'product_id' => 1, 'date' => '2026-12-03', 'qty' => 3, 'unit_cost' => 1000],
            ],
            [['id' => 10, 'product_id' => 1, 'date' => '2026-12-05', 'qty' => 2]],
        );

        $this->assertSame([
            ['sale_id' => 10, 'receipt_id' => 1, 'qty' => 1, 'unit_cost' => 800],
            ['sale_id' => 10, 'receipt_id' => 2, 'qty' => 1, 'unit_cost' => 1000],
        ], $result['allocations']);
        $this->assertSame(2, $result['layers'][0]['qty']);
    }

    public function test_totals_on_test_data_match_hand_calculation(): void
    {
        $t = $this->ledgerWithSeed()->totals('2026-12-01', '2026-12-31');

        // Выручка 3000 + 1500 + 2400; себестоимость (800+1000) + 1000 + 2*600; расходы 550 + 300 + 440
        $this->assertSame(690000, $t['revenue']);
        $this->assertSame(400000, $t['cogs']);
        $this->assertSame(129000, $t['expenses']);
        $this->assertSame(161000, $t['profit']);
        // Остаток: А 1 шт. по 1000 + Б 3 шт. по 600
        $this->assertSame(280000, $t['stock_value']);
    }

    public function test_backdated_receipt_changes_cost_of_later_sales(): void
    {
        $ledger = $this->ledgerWithSeed();
        $a = $ledger->productIdBySku('A');

        // Задним числом пришла более ранняя и дешёвая партия А
        $ledger->addReceipt('2026-11-30', $a, 2, 500 * 100);

        $byProduct = array_column($ledger->profitBy('2026-12-01', '2026-12-31', 'product'), null, 'product');
        // 3 проданных шт. А теперь: 500 + 500 + 800
        $this->assertSame(180000, $byProduct['Товар А']['cogs']);
    }

    public function test_sale_above_stock_is_rejected_and_nothing_is_saved(): void
    {
        $ledger = $this->ledgerWithSeed();
        $b = $ledger->productIdBySku('B');

        try {
            $ledger->addSale('2026-12-08', 'wb', $b, 10, 1200 * 100);
            $this->fail('Ожидалась ошибка нехватки товара');
        } catch (InsufficientStock $e) {
            $this->assertSame(7, $e->missingQty);
        }
        $this->assertCount(3, $ledger->sales('2026-12-01', '2026-12-31'));
    }
}
