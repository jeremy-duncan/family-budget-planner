<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/budget.php';

$user = require_login();
$budget = owned_budget((int)($_GET['id'] ?? 0), (int)$user['id']);
$cats = load_budget_tree($budget);
$sum = budget_summary($budget, $cats);
$labels = $budget['period_labels'];
$n = count($labels);

$st = db()->prepare('SELECT * FROM scenario WHERE budget_id = ? ORDER BY created_at, id');
$st->execute([$budget['id']]);
$scenarios = $st->fetchAll();

// 24-month baseline used by the quick what-if sliders.
$base = project($cats, [], 24, 0.0);
$chart = [
    'type'      => 'budget',
    'periods'   => $labels,
    'income'    => $sum['income'],
    'expense'   => $sum['expense'],
    'remaining' => $sum['remaining'],
    'cats'      => array_values(array_map(fn($c) => ['name' => $c['name'], 'monthly' => round($c['monthly'], 2)],
        array_filter($cats, fn($c) => $c['kind'] === 'expense'))),
    'base'      => [
        'months'  => month_labels($budget['start_month'], 24),
        'income'  => array_column($base, 'income'),
        'expense' => array_column($base, 'expense'),
    ],
];

function cat_rows(array $c, string $key, int $n, array $catOpts): void
{ ?>
  <tbody class="cat" data-key="<?= h($key) ?>">
    <tr class="cat-head"><td colspan="<?= $n + 5 ?>">
      <div class="row">
        <input class="catname" name="cats[<?= h($key) ?>][name]" value="<?= h($c['name']) ?>" required maxlength="120" aria-label="Category name">
        <select class="kind" name="cats[<?= h($key) ?>][kind]" aria-label="Category type">
          <option value="expense"<?= $c['kind'] === 'expense' ? ' selected' : '' ?>>Expense</option>
          <option value="income"<?= $c['kind'] === 'income' ? ' selected' : '' ?>>Income</option>
        </select>
        <button type="button" class="secondary add-item">+ Item</button>
        <button type="button" class="danger del-cat">Remove category</button>
      </div>
    </td></tr>
    <?php foreach ($c['items'] as $it):
        $k = 'e' . (int)$it['id']; ?>
      <tr class="item">
        <td><div class="name-cell"><input class="name" name="items[<?= $k ?>][name]" value="<?= h($it['name']) ?>" required maxlength="120">
            <select class="item-cat" name="items[<?= $k ?>][cat]" aria-label="Category for <?= h($it['name']) ?>" title="Move to another category">
            <?php foreach ($catOpts as $ok => $on): ?><option value="<?= h($ok) ?>"<?= $ok === $key ? ' selected' : '' ?>><?= h($on) ?></option><?php endforeach; ?>
            </select></div></td>
        <?php foreach ($it['amounts'] as $i => $v): ?>
          <td class="num"><input class="amt" name="items[<?= $k ?>][a][<?= $i ?>]" value="<?= number_format($v, 2, '.', '') ?>" inputmode="decimal"></td>
        <?php endforeach; ?>
        <td class="num item-month"><?= money($it['monthly']) ?></td>
        <td><input class="short" name="items[<?= $k ?>][ends]" value="<?= h((string)($it['ends_after_months'] ?? '')) ?>" inputmode="numeric" placeholder="ongoing" title="Months until this item ends (blank = ongoing)"></td>
        <td><input class="note" name="items[<?= $k ?>][note]" value="<?= h($it['note']) ?>" maxlength="500"></td>
        <td><button type="button" class="icon del-item" title="Remove item">&#x2715;</button></td>
      </tr>
    <?php endforeach; ?>
    <tr class="cat-total"><td>Total</td>
      <?php for ($i = 0; $i < $n; $i++): ?><td class="num cat-period"></td><?php endfor; ?>
      <td class="num cat-month"></td><td colspan="3"></td></tr>
  </tbody>
<?php }

render_header($budget['name'], $user);
?>
<div class="row between">
  <h1><?= h($budget['name']) ?></h1>
  <div class="row no-print">
    <a class="btn secondary" href="/compare.php?budget=<?= (int)$budget['id'] ?>">Compare scenarios</a>
    <a class="btn secondary" href="/export.php?id=<?= (int)$budget['id'] ?>">Export CSV</a>
  </div>
</div>

<div class="stats">
  <div class="stat"><div class="label">Monthly income</div><div class="value"><?= money($sum['income_month']) ?></div></div>
  <div class="stat"><div class="label">Monthly expenses</div><div class="value"><?= money($sum['expense_month']) ?></div></div>
  <div class="stat"><div class="label">Remaining per month</div><div class="value <?= $sum['net_month'] < 0 ? 'neg' : 'pos' ?>"><?= money($sum['net_month']) ?></div></div>
  <?php foreach ($labels as $i => $l): ?>
    <div class="stat"><div class="label">Remaining, <?= h($l) ?></div><div class="value <?= $sum['remaining'][$i] < 0 ? 'neg' : 'pos' ?>"><?= money($sum['remaining'][$i]) ?></div>
      <div class="sub"><?= money($sum['income'][$i]) ?> in, <?= money($sum['expense'][$i]) ?> out</div></div>
  <?php endforeach; ?>
</div>

<div class="grid2">
  <div class="card"><h2>By pay period</h2><div class="chart-box"><canvas id="chart-periods" role="img" aria-label="Income, expenses and remaining by pay period"></canvas></div></div>
  <div class="card"><h2>Monthly expenses by category</h2><div class="chart-box"><canvas id="chart-categories" role="img" aria-label="Monthly expenses by category"></canvas></div></div>
</div>

<div class="card mt">
  <h2>Quick what-if</h2>
  <div class="slider-row"><label for="qi-income">Income change</label><input type="range" id="qi-income" min="-50" max="50" step="1" value="0"><span id="qi-income-val">0%</span></div>
  <div class="slider-row"><label for="qi-expense">Expense change</label><input type="range" id="qi-expense" min="-50" max="50" step="1" value="0"><span id="qi-expense-val">0%</span></div>
  <p>Month 1 remaining: <strong id="qi-net"></strong>. Cumulative after 24 months: <strong id="qi-end"></strong>.</p>
  <div class="chart-box"><canvas id="chart-quick" role="img" aria-label="Cumulative savings, current budget versus what-if"></canvas></div>
  <form method="post" action="/scenario_save.php" class="row no-print mt-s">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="quick">
    <input type="hidden" name="budget_id" value="<?= (int)$budget['id'] ?>">
    <input type="hidden" name="income_pct" id="qs-income" value="0">
    <input type="hidden" name="expense_pct" id="qs-expense" value="0">
    <label>Save as scenario <input name="name" required maxlength="120" placeholder="e.g. Income +8%, expenses +3%"></label>
    <button type="submit">Save scenario</button>
  </form>
</div>

<div class="card">
  <div class="row between"><h2>Scenarios</h2>
    <form method="post" action="/scenario_save.php" class="inline no-print"><?= csrf_field() ?>
      <input type="hidden" name="action" value="seed"><input type="hidden" name="budget_id" value="<?= (int)$budget['id'] ?>">
      <button class="secondary" type="submit" title="Adds any built-in scenarios that are missing">Restore built-in scenarios</button></form>
  </div>
  <?php if ($scenarios): ?>
  <table>
    <thead><tr><th>Scenario</th><th>Description</th><th class="num">Months</th><th class="num">Avg monthly net</th><th class="num">Ending balance</th><th class="num">Months short</th></tr></thead>
    <tbody>
    <?php foreach ($scenarios as $s):
        $p = project($cats, load_adjustments((int)$s['id']), (int)$s['horizon_months'], (float)$s['starting_balance']);
        $t = projection_totals($p); ?>
      <tr>
        <td><a href="/scenario.php?id=<?= (int)$s['id'] ?>"><?= h($s['name']) ?></a></td>
        <td class="small muted"><?= h($s['description']) ?></td>
        <td class="num"><?= (int)$s['horizon_months'] ?></td>
        <td class="num <?= $t['net'] < 0 ? 'neg' : '' ?>"><?= money($t['net'] / max(1, (int)$s['horizon_months'])) ?></td>
        <td class="num <?= $t['ending_balance'] < 0 ? 'neg' : 'pos' ?>"><?= money((float)$t['ending_balance']) ?></td>
        <td class="num <?= $t['negative_months'] ? 'neg' : '' ?>"><?= (int)$t['negative_months'] ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <h3>New scenario</h3>
  <form method="post" action="/scenario_save.php" class="row no-print">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <input type="hidden" name="budget_id" value="<?= (int)$budget['id'] ?>">
    <label>Name <input name="name" required maxlength="120"></label>
    <label>Months <input class="short" name="horizon_months" value="24" inputmode="numeric"></label>
    <label>Starting balance <input class="amt" name="starting_balance" value="0.00" inputmode="decimal"></label>
    <button type="submit">Create and edit</button>
  </form>
</div>

<form method="post" action="/budget_save.php" id="grid-form" data-periods="<?= $n ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="budget_id" value="<?= (int)$budget['id'] ?>">
  <div class="card scroll">
    <div class="row between">
      <h2>Budget line items</h2>
      <div class="row no-print"><button type="button" class="secondary" id="add-category">+ Category</button><button type="submit">Save budget</button></div>
    </div>
    <table class="grid">
      <thead><tr><th>Item</th><?php foreach ($labels as $l): ?><th class="num"><?= h($l) ?></th><?php endforeach; ?>
        <th class="num">Monthly</th><th title="Months until the item ends; blank means ongoing">Ends after (mo)</th><th>Note</th><th></th></tr></thead>
      <?php
      $catOpts = [];
      foreach ($cats as $c) {
          $catOpts['c' . (int)$c['id']] = $c['name'];
      }
      foreach ($cats as $c) {
          cat_rows($c, 'c' . (int)$c['id'], $n, $catOpts);
      } ?>
      <tbody id="grid-summary">
        <tr class="cat-total" id="sum-income"><td>Income</td><?php for ($i = 0; $i < $n; $i++): ?><td class="num p"></td><?php endfor; ?><td class="num m"></td><td colspan="3"></td></tr>
        <tr class="cat-total" id="sum-expense"><td>Total expenses</td><?php for ($i = 0; $i < $n; $i++): ?><td class="num p"></td><?php endfor; ?><td class="num m"></td><td colspan="3"></td></tr>
        <tr class="cat-total" id="sum-remaining"><td>Remaining</td><?php for ($i = 0; $i < $n; $i++): ?><td class="num p"></td><?php endfor; ?><td class="num m"></td><td colspan="3"></td></tr>
      </tbody>
    </table>
    <p class="no-print"><button type="submit">Save budget</button></p>
  </div>
</form>
<template id="cat-template"><?php cat_rows(['name' => 'New category', 'kind' => 'expense', 'items' => []], '__KEY__', $n, $catOpts); ?></template>

<div class="card no-print">
  <details>
    <summary>Budget settings</summary>
    <form method="post" action="/budget_save.php" class="row mt-s">
      <?= csrf_field() ?>
      <input type="hidden" name="budget_id" value="<?= (int)$budget['id'] ?>">
      <input type="hidden" name="action" value="settings">
      <label>Name <input name="name" value="<?= h($budget['name']) ?>" required maxlength="120"></label>
      <label>Pay periods <input name="periods" value="<?= h(implode(', ', $labels)) ?>"></label>
      <label>Projection starts <input type="month" name="start_month" value="<?= h(substr($budget['start_month'], 0, 7)) ?>"></label>
      <button type="submit">Save settings</button>
    </form>
    <p class="small muted">Adding a pay period adds an empty column; removing one drops the amounts in that column.</p>
    <form method="post" action="/budget_save.php" data-confirm="Delete this budget and all of its scenarios? This cannot be undone.">
      <?= csrf_field() ?>
      <input type="hidden" name="budget_id" value="<?= (int)$budget['id'] ?>">
      <input type="hidden" name="action" value="delete">
      <button class="danger" type="submit">Delete budget</button>
    </form>
  </details>
</div>

<script type="application/json" id="chart-data"><?= json_encode($chart, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php render_footer(['/assets/chart.umd.min.js', '/assets/app.js']);
