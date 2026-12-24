<?php

declare(strict_types=1);

namespace App;

use PDO;

/**
 * Учёт поверх SQLite: запись операций, пересчёт FIFO и отчёты.
 * Все суммы в БД в копейках.
 */
final class Ledger
{
    public function __construct(private readonly PDO $db)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec('PRAGMA foreign_keys = ON');
    }

    public static function open(string $path): self
    {
        return new self(new PDO('sqlite:' . $path));
    }

    public function pdo(): PDO
    {
        return $this->db;
    }

    /** Создаёт схему и заливает данные из JSON (суммы в рублях). */
    public function install(string $schemaFile, ?string $seedFile = null): void
    {
        $this->db->exec(file_get_contents($schemaFile));
        $this->db->exec("INSERT INTO marketplaces(code, name) VALUES ('ozon','Ozon'), ('wb','Wildberries')");
        if ($seedFile === null) {
            return;
        }

        $seed = json_decode(file_get_contents($seedFile), true, flags: JSON_THROW_ON_ERROR);
        $this->db->beginTransaction();
        foreach ($seed['products'] as $p) {
            $id = $this->addProduct($p['sku'], $p['name']);
            foreach ($p['ids'] ?? [] as $mp => $ext) {
                $this->db->prepare('INSERT INTO marketplace_products(product_id, marketplace, external_id) VALUES (?,?,?)')
                    ->execute([$id, $mp, $ext]);
            }
        }
        foreach ($seed['receipts'] as $r) {
            $this->insertReceipt($r['date'], $this->productIdBySku($r['sku']), $r['qty'], $r['unit_cost'] * 100);
        }
        foreach ($seed['sales'] as $s) {
            $exp = array_map(fn ($v) => $v * 100, $s['expenses'] ?? []);
            $this->insertSale($s['date'], $s['marketplace'], $this->productIdBySku($s['sku']), $s['qty'], $s['unit_price'] * 100, $exp, $s['external_id'] ?? null);
        }
        $this->recalculate();
        $this->db->commit();
    }

    public function addProduct(string $sku, string $name): int
    {
        $this->db->prepare('INSERT INTO products(sku, name) VALUES (?,?)')->execute([$sku, $name]);
        return (int) $this->db->lastInsertId();
    }

    public function productIdBySku(string $sku): int
    {
        $st = $this->db->prepare('SELECT id FROM products WHERE sku = ?');
        $st->execute([$sku]);
        return (int) ($st->fetchColumn() ?: throw new \InvalidArgumentException("Нет товара {$sku}"));
    }

    /** Новое поступление + пересчёт. Всё в одной транзакции. */
    public function addReceipt(string $date, int $productId, int $qty, int $unitCost): int
    {
        return $this->inTransaction(function () use ($date, $productId, $qty, $unitCost) {
            $id = $this->insertReceipt($date, $productId, $qty, $unitCost);
            $this->recalculate();
            return $id;
        });
    }

    /**
     * Новая продажа + её расходы + пересчёт. Если товара не хватает, откат и InsufficientStock.
     * @param array<string,int> $expenses type => копейки
     */
    public function addSale(string $date, string $mp, int $productId, int $qty, int $unitPrice, array $expenses = [], ?string $externalId = null): int
    {
        return $this->inTransaction(function () use ($date, $mp, $productId, $qty, $unitPrice, $expenses, $externalId) {
            $id = $this->insertSale($date, $mp, $productId, $qty, $unitPrice, $expenses, $externalId);
            $this->recalculate();
            return $id;
        });
    }

    /** Полный пересчёт FIFO. Детерминирован, поэтому изменения задним числом просто пересчитываются. */
    public function recalculate(): void
    {
        $result = Fifo::run($this->receiptsFor(), $this->salesFor());
        $this->db->exec('DELETE FROM fifo_allocations');
        $ins = $this->db->prepare('INSERT INTO fifo_allocations(sale_id, receipt_id, qty, unit_cost) VALUES (?,?,?,?)');
        foreach ($result['allocations'] as $a) {
            $ins->execute([$a['sale_id'], $a['receipt_id'], $a['qty'], $a['unit_cost']]);
        }
    }

    // ---------- отчёты ----------

    /** Итоговые показатели за период. */
    public function totals(string $from, string $to): array
    {
        $rows = $this->profitBy($from, $to, 'product');
        $t = ['qty' => 0, 'revenue' => 0, 'cogs' => 0, 'expenses' => 0, 'profit' => 0];
        foreach ($rows as $r) {
            foreach ($t as $k => $_) {
                $t[$k] += $r[$k];
            }
        }
        $t['margin'] = $t['revenue'] > 0 ? $t['profit'] / $t['revenue'] : 0.0;
        $t['stock_value'] = array_sum(array_column($this->stock($to), 'value'));
        return $t;
    }

    /**
     * Прибыль по товарам, площадкам или их паре. Тот же запрос лежит в database/report.sql.
     * @param 'product'|'marketplace'|'product_marketplace' $by
     */
    public function profitBy(string $from, string $to, string $by): array
    {
        $group = match ($by) {
            'product' => 'p.id',
            'marketplace' => 's.marketplace',
            'product_marketplace' => 'p.id, s.marketplace',
        };
        $sql = <<<SQL
            WITH cogs AS (
                SELECT sale_id, SUM(qty * unit_cost) AS cogs FROM fifo_allocations GROUP BY sale_id
            ), exp AS (
                SELECT sale_id, SUM(amount) AS expenses FROM expenses WHERE sale_id IS NOT NULL GROUP BY sale_id
            )
            SELECT p.name                                   AS product,
                   m.name                                   AS marketplace,
                   SUM(s.qty)                               AS qty,
                   SUM(s.qty * s.unit_price)                AS revenue,
                   SUM(COALESCE(c.cogs, 0))                 AS cogs,
                   SUM(COALESCE(e.expenses, 0))             AS expenses,
                   SUM(s.qty * s.unit_price - COALESCE(c.cogs, 0) - COALESCE(e.expenses, 0)) AS profit
            FROM sales s
            JOIN products p     ON p.id = s.product_id
            JOIN marketplaces m ON m.code = s.marketplace
            LEFT JOIN cogs c    ON c.sale_id = s.id
            LEFT JOIN exp e     ON e.sale_id = s.id
            WHERE s.sold_at BETWEEN :from AND :to
            GROUP BY {$group}
            ORDER BY profit DESC
            SQL;
        $st = $this->db->prepare($sql);
        $st->execute(['from' => $from, 'to' => $to]);
        return array_map(fn ($r) => array_map(fn ($v) => is_numeric($v) ? (int) $v : $v, $r), $st->fetchAll());
    }

    /** Расходы по статьям и площадкам за период. */
    public function expensesByType(string $from, string $to): array
    {
        $st = $this->db->prepare(
            'SELECT m.name AS marketplace, e.type, SUM(e.amount) AS amount
             FROM expenses e JOIN marketplaces m ON m.code = e.marketplace
             WHERE e.incurred_at BETWEEN :from AND :to
             GROUP BY e.marketplace, e.type ORDER BY amount DESC'
        );
        $st->execute(['from' => $from, 'to' => $to]);
        return $st->fetchAll();
    }

    /** Остатки на дату: открытые слои FIFO с ценой партии. */
    public function stock(string $asOf): array
    {
        $receipts = array_filter($this->receiptsFor(), fn ($r) => $r['date'] <= $asOf);
        $sales = array_filter($this->salesFor(), fn ($s) => $s['date'] <= $asOf);
        $layers = Fifo::run(array_values($receipts), array_values($sales))['layers'];
        $names = $this->db->query('SELECT id, name FROM products')->fetchAll(PDO::FETCH_KEY_PAIR);

        return array_map(fn ($l) => $l + [
            'product' => $names[$l['product_id']],
            'value' => $l['qty'] * $l['unit_cost'],
        ], $layers);
    }

    /** Список продаж за период с выручкой, себестоимостью, расходами и прибылью по каждой. */
    public function sales(string $from, string $to): array
    {
        $st = $this->db->prepare(
            'SELECT s.id, s.sold_at, m.name AS marketplace, p.name AS product, s.qty, s.unit_price,
                    s.qty * s.unit_price AS revenue,
                    COALESCE((SELECT SUM(qty * unit_cost) FROM fifo_allocations WHERE sale_id = s.id), 0) AS cogs,
                    COALESCE((SELECT SUM(amount) FROM expenses WHERE sale_id = s.id), 0) AS expenses
             FROM sales s JOIN products p ON p.id = s.product_id JOIN marketplaces m ON m.code = s.marketplace
             WHERE s.sold_at BETWEEN :from AND :to ORDER BY s.sold_at, s.id'
        );
        $st->execute(['from' => $from, 'to' => $to]);
        return array_map(fn ($r) => $r + ['profit' => $r['revenue'] - $r['cogs'] - $r['expenses']], $st->fetchAll());
    }

    public function receipts(string $from, string $to): array
    {
        $st = $this->db->prepare(
            'SELECT r.id, r.received_at, p.name AS product, r.qty, r.unit_cost, r.qty * r.unit_cost AS total
             FROM receipts r JOIN products p ON p.id = r.product_id
             WHERE r.received_at BETWEEN :from AND :to ORDER BY r.received_at, r.id'
        );
        $st->execute(['from' => $from, 'to' => $to]);
        return $st->fetchAll();
    }

    /** Из чего сложилась прибыль конкретной продажи. */
    public function saleBreakdown(int $saleId): array
    {
        $sale = $this->db->prepare(
            'SELECT s.*, p.name AS product, m.name AS mp_name FROM sales s
             JOIN products p ON p.id = s.product_id JOIN marketplaces m ON m.code = s.marketplace WHERE s.id = ?'
        );
        $sale->execute([$saleId]);
        $alloc = $this->db->prepare(
            'SELECT a.qty, a.unit_cost, a.qty * a.unit_cost AS total, r.id AS receipt_id, r.received_at
             FROM fifo_allocations a JOIN receipts r ON r.id = a.receipt_id WHERE a.sale_id = ? ORDER BY r.received_at, r.id'
        );
        $alloc->execute([$saleId]);
        $exp = $this->db->prepare('SELECT type, amount FROM expenses WHERE sale_id = ?');
        $exp->execute([$saleId]);

        return ['sale' => $sale->fetch() ?: null, 'allocations' => $alloc->fetchAll(), 'expenses' => $exp->fetchAll()];
    }

    public function products(): array
    {
        return $this->db->query('SELECT id, sku, name FROM products ORDER BY name')->fetchAll();
    }

    // ---------- внутреннее ----------

    private function insertReceipt(string $date, int $productId, int $qty, int $unitCost): int
    {
        $this->db->prepare('INSERT INTO receipts(received_at, product_id, qty, unit_cost) VALUES (?,?,?,?)')
            ->execute([$date, $productId, $qty, $unitCost]);
        return (int) $this->db->lastInsertId();
    }

    private function insertSale(string $date, string $mp, int $productId, int $qty, int $unitPrice, array $expenses, ?string $externalId): int
    {
        $this->db->prepare('INSERT INTO sales(sold_at, marketplace, product_id, qty, unit_price, external_id) VALUES (?,?,?,?,?,?)')
            ->execute([$date, $mp, $productId, $qty, $unitPrice, $externalId]);
        $saleId = (int) $this->db->lastInsertId();
        $ins = $this->db->prepare('INSERT INTO expenses(incurred_at, marketplace, product_id, sale_id, type, amount) VALUES (?,?,?,?,?,?)');
        foreach ($expenses as $type => $amount) {
            if ($amount > 0) {
                $ins->execute([$date, $mp, $productId, $saleId, $type, $amount]);
            }
        }
        return $saleId;
    }

    private function receiptsFor(): array
    {
        return array_map(fn ($r) => [
            'id' => (int) $r['id'], 'product_id' => (int) $r['product_id'], 'date' => $r['date'],
            'qty' => (int) $r['qty'], 'unit_cost' => (int) $r['unit_cost'],
        ], $this->db->query('SELECT id, product_id, received_at AS date, qty, unit_cost FROM receipts')->fetchAll());
    }

    private function salesFor(): array
    {
        return array_map(fn ($r) => [
            'id' => (int) $r['id'], 'product_id' => (int) $r['product_id'], 'date' => $r['date'], 'qty' => (int) $r['qty'],
        ], $this->db->query('SELECT id, product_id, sold_at AS date, qty FROM sales')->fetchAll());
    }

    private function inTransaction(callable $fn): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $fn();
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
