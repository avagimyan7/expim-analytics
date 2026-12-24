-- Прибыль по товарам и площадкам за период.
-- Себестоимость берётся из fifo_allocations (результат FIFO), расходы из expenses по sale_id.
-- Этот же запрос строит таблицы на главной странице (Ledger::profitBy).
WITH cogs AS (
    SELECT sale_id, SUM(qty * unit_cost) AS cogs
    FROM fifo_allocations
    GROUP BY sale_id
), exp AS (
    SELECT sale_id, SUM(amount) AS expenses
    FROM expenses
    WHERE sale_id IS NOT NULL
    GROUP BY sale_id
)
SELECT p.name                                            AS product,
       m.name                                            AS marketplace,
       SUM(s.qty)                                        AS qty,
       SUM(s.qty * s.unit_price) / 100.0                 AS revenue_rub,
       SUM(COALESCE(c.cogs, 0)) / 100.0                  AS cogs_rub,
       SUM(COALESCE(e.expenses, 0)) / 100.0              AS expenses_rub,
       SUM(s.qty * s.unit_price - COALESCE(c.cogs, 0) - COALESCE(e.expenses, 0)) / 100.0 AS profit_rub,
       ROUND(100.0 * SUM(s.qty * s.unit_price - COALESCE(c.cogs, 0) - COALESCE(e.expenses, 0))
             / NULLIF(SUM(s.qty * s.unit_price), 0), 1)  AS margin_pct
FROM sales s
JOIN products p     ON p.id = s.product_id
JOIN marketplaces m ON m.code = s.marketplace
LEFT JOIN cogs c    ON c.sale_id = s.id
LEFT JOIN exp e     ON e.sale_id = s.id
WHERE s.sold_at BETWEEN '2026-12-01' AND '2026-12-31'
GROUP BY p.id, s.marketplace
ORDER BY profit_rub DESC;
