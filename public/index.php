<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\InsufficientStock;
use App\Ledger;

$dbPath = __DIR__ . '/../database/app.sqlite';
if (!file_exists($dbPath)) {
    Ledger::open($dbPath)->install(__DIR__ . '/../database/schema.sql', __DIR__ . '/../database/seed.json');
}
$ledger = Ledger::open($dbPath);

$from = $_GET['from'] ?? '2026-12-01';
$to = $_GET['to'] ?? '2026-12-31';
$error = null;

// ---------- добавление операций ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rub = fn (string $k) => (int) round(((float) str_replace(',', '.', $_POST[$k] ?? '0')) * 100);
    try {
        $date = $_POST['date'] ?? '';
        $productId = (int) ($_POST['product_id'] ?? 0);
        $qty = (int) ($_POST['qty'] ?? 0);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $qty <= 0 || $productId <= 0) {
            throw new InvalidArgumentException('Проверьте дату, товар и количество');
        }
        if (($_POST['kind'] ?? '') === 'receipt') {
            $ledger->addReceipt($date, $productId, $qty, $rub('price'));
        } else {
            $mp = in_array($_POST['marketplace'] ?? '', ['ozon', 'wb'], true) ? $_POST['marketplace'] : throw new InvalidArgumentException('Неизвестная площадка');
            $ledger->addSale($date, $mp, $productId, $qty, $rub('price'), [
                'commission' => $rub('commission'), 'logistics' => $rub('logistics'), 'ads' => $rub('ads'),
            ]);
        }
        header('Location: ?' . http_build_query(['from' => $from, 'to' => $to]));
        exit;
    } catch (InsufficientStock $e) {
        $error = "Продажа не сохранена: на эту дату не хватает {$e->missingQty} шт. товара.";
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}

$totals = $ledger->totals($from, $to);
$byProduct = $ledger->profitBy($from, $to, 'product');
$byMarketplace = $ledger->profitBy($from, $to, 'marketplace');
$byPair = $ledger->profitBy($from, $to, 'product_marketplace');
$expenses = $ledger->expensesByType($from, $to);
$stock = $ledger->stock($to);
$sales = $ledger->sales($from, $to);
$receipts = $ledger->receipts($from, $to);
$products = $ledger->products();
$detail = isset($_GET['sale']) ? $ledger->saleBreakdown((int) $_GET['sale']) : null;

$h = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$money = fn (int $kop) => number_format($kop / 100, 0, ',', ' ') . ' ₽';
$pct = fn (int $profit, int $revenue) => $revenue > 0 ? number_format($profit / $revenue * 100, 1, ',', '') . ' %' : '—';
$date = fn (string $d) => date('d.m', strtotime($d));
$typeName = ['commission' => 'Комиссия', 'logistics' => 'Логистика', 'ads' => 'Реклама', 'other' => 'Прочее'];
$q = fn (array $extra = []) => '?' . http_build_query(['from' => $from, 'to' => $to] + $extra);
$maxExpense = max([1, ...array_column($expenses, 'amount')]);
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Управленческая аналитика</title>
<style>
    :root { --bg:#f6f7f9; --card:#fff; --line:#e4e7ec; --text:#1d2433; --muted:#667085; --pos:#12805c; --neg:#c4320a; --accent:#2f5bd3; }
    * { box-sizing: border-box; }
    body { margin:0; font:14px/1.45 -apple-system, "Segoe UI", Roboto, sans-serif; background:var(--bg); color:var(--text); }
    header { display:flex; flex-wrap:wrap; gap:16px; align-items:center; justify-content:space-between; padding:16px 24px; background:var(--card); border-bottom:1px solid var(--line); }
    h1 { font-size:18px; margin:0; }
    h2 { font-size:15px; margin:0 0 12px; }
    main { max-width:1200px; margin:0 auto; padding:20px 24px 48px; display:grid; gap:20px; }
    .card { background:var(--card); border:1px solid var(--line); border-radius:10px; padding:16px 18px; }
    .kpis { display:grid; grid-template-columns:repeat(auto-fit, minmax(160px, 1fr)); gap:12px; }
    .kpi { background:var(--card); border:1px solid var(--line); border-radius:10px; padding:14px 16px; text-decoration:none; color:inherit; }
    .kpi:hover { border-color:var(--accent); }
    .kpi small { color:var(--muted); display:block; }
    .kpi b { font-size:22px; display:block; margin-top:4px; }
    .kpi span { color:var(--muted); font-size:12px; }
    .grid2 { display:grid; grid-template-columns:repeat(auto-fit, minmax(420px, 1fr)); gap:20px; }
    table { width:100%; border-collapse:collapse; }
    th, td { text-align:right; padding:7px 8px; border-bottom:1px solid var(--line); white-space:nowrap; }
    th:first-child, td:first-child, th.l, td.l { text-align:left; }
    th { color:var(--muted); font-weight:500; font-size:12px; }
    tfoot td { font-weight:600; border-bottom:0; }
    .pos { color:var(--pos); } .neg { color:var(--neg); } .muted { color:var(--muted); }
    .bar { height:8px; background:#fde2d8; border-radius:4px; }
    .bar i { display:block; height:8px; background:var(--neg); border-radius:4px; }
    form.inline { display:flex; flex-wrap:wrap; gap:8px; align-items:end; }
    label { display:flex; flex-direction:column; font-size:12px; color:var(--muted); gap:3px; }
    input, select, button { font:inherit; padding:6px 8px; border:1px solid var(--line); border-radius:6px; background:#fff; }
    input[type=number] { width:96px; }
    button { background:var(--accent); color:#fff; border-color:var(--accent); cursor:pointer; }
    .error { background:#fef3f2; border-color:#fecdca; color:var(--neg); }
    a { color:var(--accent); }
    .detail td { white-space:normal; }
</style>
</head>
<body>
<header>
    <h1>Управленческая аналитика · Ozon и Wildberries</h1>
    <form class="inline" method="get">
        <label>С <input type="date" name="from" value="<?= $h($from) ?>"></label>
        <label>По <input type="date" name="to" value="<?= $h($to) ?>"></label>
        <button>Показать</button>
    </form>
</header>
<main>
<?php if ($error): ?><div class="card error"><?= $h($error) ?></div><?php endif; ?>

<section class="kpis">
    <a class="kpi" href="#sales"><small>Выручка</small><b><?= $money($totals['revenue']) ?></b><span><?= $totals['qty'] ?> шт. продано</span></a>
    <a class="kpi" href="#sales"><small>Себестоимость (FIFO)</small><b><?= $money($totals['cogs']) ?></b><span>по партиям закупки</span></a>
    <a class="kpi" href="#expenses"><small>Расходы площадок</small><b><?= $money($totals['expenses']) ?></b><span>комиссия, логистика, реклама</span></a>
    <a class="kpi" href="#products"><small>Прибыль</small><b class="<?= $totals['profit'] >= 0 ? 'pos' : 'neg' ?>"><?= $money($totals['profit']) ?></b><span>маржа <?= $pct($totals['profit'], $totals['revenue']) ?></span></a>
    <a class="kpi" href="#stock"><small>Деньги в остатках</small><b><?= $money($totals['stock_value']) ?></b><span>на <?= $date($to) ?> по цене партий</span></a>
</section>

<div class="grid2">
    <section class="card" id="products">
        <h2>Какие товары приносят прибыль</h2>
        <table>
            <tr><th>Товар</th><th>Шт.</th><th>Выручка</th><th>Себест.</th><th>Расходы</th><th>Прибыль</th><th>Маржа</th></tr>
            <?php foreach ($byProduct as $r): ?>
            <tr><td><?= $h($r['product']) ?></td><td><?= $r['qty'] ?></td><td><?= $money($r['revenue']) ?></td><td><?= $money($r['cogs']) ?></td><td><?= $money($r['expenses']) ?></td>
                <td class="<?= $r['profit'] >= 0 ? 'pos' : 'neg' ?>"><?= $money($r['profit']) ?></td><td><?= $pct($r['profit'], $r['revenue']) ?></td></tr>
            <?php endforeach; ?>
        </table>
        <h2 style="margin-top:18px">Товар × площадка</h2>
        <table>
            <tr><th>Товар</th><th class="l">Площадка</th><th>Выручка</th><th>Прибыль</th><th>Маржа</th></tr>
            <?php foreach ($byPair as $r): ?>
            <tr><td><?= $h($r['product']) ?></td><td class="l"><?= $h($r['marketplace']) ?></td><td><?= $money($r['revenue']) ?></td>
                <td class="<?= $r['profit'] >= 0 ? 'pos' : 'neg' ?>"><?= $money($r['profit']) ?></td><td><?= $pct($r['profit'], $r['revenue']) ?></td></tr>
            <?php endforeach; ?>
        </table>
    </section>

    <section class="card" id="expenses">
        <h2>Где выше всего расходы</h2>
        <table>
            <tr><th>Площадка</th><th class="l">Статья</th><th>Сумма</th><th class="l" style="width:40%"></th></tr>
            <?php foreach ($expenses as $e): ?>
            <tr><td><?= $h($e['marketplace']) ?></td><td class="l"><?= $h($typeName[$e['type']] ?? $e['type']) ?></td><td><?= $money((int) $e['amount']) ?></td>
                <td class="l"><div class="bar"><i style="width:<?= round($e['amount'] / $maxExpense * 100) ?>%"></i></div></td></tr>
            <?php endforeach; ?>
        </table>
        <h2 style="margin-top:18px">По площадкам</h2>
        <table>
            <tr><th>Площадка</th><th>Выручка</th><th>Расходы</th><th>Доля расходов</th><th>Прибыль</th></tr>
            <?php foreach ($byMarketplace as $r): ?>
            <tr><td><?= $h($r['marketplace']) ?></td><td><?= $money($r['revenue']) ?></td><td><?= $money($r['expenses']) ?></td><td><?= $pct($r['expenses'], $r['revenue']) ?></td>
                <td class="<?= $r['profit'] >= 0 ? 'pos' : 'neg' ?>"><?= $money($r['profit']) ?></td></tr>
            <?php endforeach; ?>
        </table>
    </section>
</div>

<?php if ($detail && $detail['sale']): $s = $detail['sale']; $rev = $s['qty'] * $s['unit_price']; $cogs = array_sum(array_column($detail['allocations'], 'total')); $exp = array_sum(array_column($detail['expenses'], 'amount')); ?>
<section class="card detail" id="detail">
    <h2>Расчёт продажи #<?= $s['id'] ?>: <?= $h($s['product']) ?>, <?= $h($s['mp_name']) ?>, <?= $date($s['sold_at']) ?></h2>
    <table>
        <tr><td>Выручка: <?= $s['qty'] ?> шт. × <?= $money((int) $s['unit_price']) ?></td><td><?= $money($rev) ?></td></tr>
        <?php foreach ($detail['allocations'] as $a): ?>
        <tr><td class="muted">− себестоимость: <?= $a['qty'] ?> шт. из партии #<?= $a['receipt_id'] ?> от <?= $date($a['received_at']) ?> по <?= $money((int) $a['unit_cost']) ?></td><td class="muted">−<?= $money((int) $a['total']) ?></td></tr>
        <?php endforeach; ?>
        <?php foreach ($detail['expenses'] as $e): ?>
        <tr><td class="muted">− <?= $h(mb_strtolower($typeName[$e['type']] ?? $e['type'])) ?></td><td class="muted">−<?= $money((int) $e['amount']) ?></td></tr>
        <?php endforeach; ?>
        <tfoot><tr><td>Прибыль (маржа <?= $pct($rev - $cogs - $exp, $rev) ?>)</td><td><?= $money($rev - $cogs - $exp) ?></td></tr></tfoot>
    </table>
    <p><a href="<?= $h($q()) ?>">закрыть</a></p>
</section>
<?php endif; ?>

<section class="card" id="sales">
    <h2>Продажи (по ссылке «расчёт» видно, из чего сложилась прибыль)</h2>
    <table>
        <tr><th>Дата</th><th class="l">Площадка</th><th class="l">Товар</th><th>Шт.</th><th>Цена</th><th>Выручка</th><th>Себест.</th><th>Расходы</th><th>Прибыль</th><th></th></tr>
        <?php foreach ($sales as $s): ?>
        <tr><td><?= $date($s['sold_at']) ?></td><td class="l"><?= $h($s['marketplace']) ?></td><td class="l"><?= $h($s['product']) ?></td><td><?= $s['qty'] ?></td><td><?= $money((int) $s['unit_price']) ?></td>
            <td><?= $money((int) $s['revenue']) ?></td><td><?= $money((int) $s['cogs']) ?></td><td><?= $money((int) $s['expenses']) ?></td>
            <td class="<?= $s['profit'] >= 0 ? 'pos' : 'neg' ?>"><?= $money((int) $s['profit']) ?></td><td><a href="<?= $h($q(['sale' => $s['id']])) ?>#detail">расчёт</a></td></tr>
        <?php endforeach; ?>
        <tfoot><tr><td colspan="5">Итого</td><td><?= $money($totals['revenue']) ?></td><td><?= $money($totals['cogs']) ?></td><td><?= $money($totals['expenses']) ?></td><td><?= $money($totals['profit']) ?></td><td></td></tr></tfoot>
    </table>
    <form class="inline" method="post" style="margin-top:14px">
        <input type="hidden" name="kind" value="sale">
        <label>Дата <input type="date" name="date" required value="<?= $h($to) ?>"></label>
        <label>Площадка <select name="marketplace"><option value="ozon">Ozon</option><option value="wb">Wildberries</option></select></label>
        <label>Товар <select name="product_id"><?php foreach ($products as $p): ?><option value="<?= $p['id'] ?>"><?= $h($p['name']) ?></option><?php endforeach; ?></select></label>
        <label>Шт. <input type="number" name="qty" min="1" required></label>
        <label>Цена, ₽ <input type="number" name="price" min="0" step="0.01" required></label>
        <label>Комиссия <input type="number" name="commission" min="0" step="0.01"></label>
        <label>Логистика <input type="number" name="logistics" min="0" step="0.01"></label>
        <label>Реклама <input type="number" name="ads" min="0" step="0.01"></label>
        <button>Добавить продажу</button>
    </form>
</section>

<div class="grid2">
    <section class="card" id="stock">
        <h2>Остатки на <?= $date($to) ?> (партии FIFO)</h2>
        <table>
            <tr><th>Товар</th><th class="l">Партия</th><th>Шт.</th><th>Цена</th><th>Стоимость</th></tr>
            <?php foreach ($stock as $l): ?>
            <tr><td><?= $h($l['product']) ?></td><td class="l">#<?= $l['receipt_id'] ?> от <?= $date($l['date']) ?></td><td><?= $l['qty'] ?></td><td><?= $money($l['unit_cost']) ?></td><td><?= $money($l['value']) ?></td></tr>
            <?php endforeach; ?>
            <tfoot><tr><td colspan="4">Итого в остатках</td><td><?= $money($totals['stock_value']) ?></td></tr></tfoot>
        </table>
    </section>

    <section class="card" id="receipts">
        <h2>Поступления</h2>
        <table>
            <tr><th>Дата</th><th class="l">Товар</th><th>Шт.</th><th>Цена</th><th>Сумма</th></tr>
            <?php foreach ($receipts as $r): ?>
            <tr><td><?= $date($r['received_at']) ?></td><td class="l"><?= $h($r['product']) ?></td><td><?= $r['qty'] ?></td><td><?= $money((int) $r['unit_cost']) ?></td><td><?= $money((int) $r['total']) ?></td></tr>
            <?php endforeach; ?>
        </table>
        <form class="inline" method="post" style="margin-top:14px">
            <input type="hidden" name="kind" value="receipt">
            <label>Дата <input type="date" name="date" required value="<?= $h($to) ?>"></label>
            <label>Товар <select name="product_id"><?php foreach ($products as $p): ?><option value="<?= $p['id'] ?>"><?= $h($p['name']) ?></option><?php endforeach; ?></select></label>
            <label>Шт. <input type="number" name="qty" min="1" required></label>
            <label>Цена закупки, ₽ <input type="number" name="price" min="0" step="0.01" required></label>
            <button>Добавить поступление</button>
        </form>
    </section>
</div>
<p class="muted">Все показатели пересчитываются сразу после добавления операции. Поступление можно внести задним числом: себестоимость более поздних продаж пересчитается по FIFO.</p>
</main>
</body>
</html>
