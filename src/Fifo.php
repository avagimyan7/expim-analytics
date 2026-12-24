<?php

declare(strict_types=1);

namespace App;

/**
 * Чистый расчёт FIFO без БД: на вход партии и продажи, на выход:
 * какие партии закрыли каждую продажу и что осталось на складе.
 */
final class Fifo
{
    /**
     * @param list<array{id:int, product_id:int, date:string, qty:int, unit_cost:int}> $receipts
     * @param list<array{id:int, product_id:int, date:string, qty:int}>                 $sales
     * @return array{
     *   allocations: list<array{sale_id:int, receipt_id:int, qty:int, unit_cost:int}>,
     *   layers: list<array{receipt_id:int, product_id:int, date:string, qty:int, unit_cost:int}>
     * }
     * @throws InsufficientStock если продано больше, чем было на дату продажи
     */
    public static function run(array $receipts, array $sales): array
    {
        // Одна шкала событий: в один день поступление обрабатывается раньше продажи.
        $events = [];
        foreach ($receipts as $r) {
            $events[] = [$r['date'], 0, $r['id'], 'receipt', $r];
        }
        foreach ($sales as $s) {
            $events[] = [$s['date'], 1, $s['id'], 'sale', $s];
        }
        usort($events, fn ($a, $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        $queues = [];      // product_id => list of open layers
        $allocations = [];

        foreach ($events as [, , , $kind, $e]) {
            $pid = $e['product_id'];
            if ($kind === 'receipt') {
                $queues[$pid][] = [
                    'receipt_id' => $e['id'], 'product_id' => $pid, 'date' => $e['date'],
                    'qty' => $e['qty'], 'unit_cost' => $e['unit_cost'],
                ];
                continue;
            }

            $need = $e['qty'];
            while ($need > 0) {
                if (empty($queues[$pid])) {
                    throw new InsufficientStock($e['id'], $pid, $need, $e['date']);
                }
                $layer = &$queues[$pid][0];
                $take = min($need, $layer['qty']);
                $allocations[] = [
                    'sale_id' => $e['id'], 'receipt_id' => $layer['receipt_id'],
                    'qty' => $take, 'unit_cost' => $layer['unit_cost'],
                ];
                $layer['qty'] -= $take;
                $need -= $take;
                if ($layer['qty'] === 0) {
                    array_shift($queues[$pid]);
                }
                unset($layer);
            }
        }

        $layers = array_merge([], ...array_values($queues));

        return ['allocations' => $allocations, 'layers' => $layers];
    }
}
