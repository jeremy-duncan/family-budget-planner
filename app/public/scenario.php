<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/budget.php';

$user = require_login();
[$s, $budget] = scenario_for((int)($_GET['id'] ?? 0), $user, 'view');
$canEdit = ACCESS_RANK[$budget['access']] >= ACCESS_RANK['edit'];
$cats = load_budget_tree($budget);
$adjs = load_adjustments((int)$s['id']);
$H = (int)$s['horizon_months'];
$start = (float)$s['starting_balance'];
$base = project($cats, [], $H, $start);
$scen = project($cats, $adjs, $H, $start);
$tb = projection_totals($base);
$ts = projection_totals($scen);
$months = month_labels($budget['start_month'], $H);

// Stacked expense categories (scenario), in budget order.
$names = [];
foreach ($cats as $c) {
    if ($c['kind'] === 'expense') {
        $names[] = $c['name'];
    }
}
foreach ($scen as $m) {
    if (isset($m['by_category']['Scenario expenses']) && !in_array('Scenario expenses', $names, true)) {
        $names[] = 'Scenario expenses';
    }
}
$stack = [];
foreach ($names as $nm) {
    $stack[$nm] = array_map(fn($m) => max(0, $m['by_category'][$nm] ?? 0), $scen);
}

$chart = [
    'type'   => 'scenario',
    'name'   => $s['name'],
    'months' => $months,
    'base'   => ['net' => array_column($base, 'net'), 'balance' => array_column($base, 'balance')],
    'scen'   => [
        'net' => array_column($scen, 'net'), 'balance' => array_column($scen, 'balance'),
        'income' => array_column($scen, 'income'), 'expense' => array_column($scen, 'expense'),
    ],
    'stack'  => ['names' => $names, 'data' => $stack],
];

function target_options(array $cats, ?string $sel): string
{
    $o = '';
    $opt = function (string $v, string $label) use ($sel, &$o) {
        $o .= '<option value="' . h($v) . '"' . ($v === $sel ? ' selected' : '') . '>' . h($label) . '</option>';
    };
    $opt('all_income', 'All income');
    $opt('all_expense', 'All expenses');
    $opt('new_item', 'Add a new item...');
    $o .= '<optgroup label="Category">';
    foreach ($cats as $c) {
        $opt('category:' . $c['id'], $c['name'] . ' (' . $c['kind'] . ')');
    }
    $o .= '</optgroup>';
    foreach ($cats as $c) {
        $o .= '<optgroup label="' . h($c['name']) . ' items">';
        foreach ($c['items'] as $it) {
            $opt('item:' . $it['id'], $it['name'] . ' (' . money($it['monthly']) . '/mo)');
        }
        $o .= '</optgroup>';
    }
    return $o;
}

function adj_row(string $key, array $a, array $cats): void
{
    $sel = match ($a['target']) {
        'category', 'item' => $a['target'] . ':' . $a['target_id'],
        default => $a['target'],
    };
    $modes = ['percent' => '% change', 'growth' => '% per year (compounding)', 'delta' => '$ per month +/-', 'set' => 'Set to $ per month'];
    $v = $a['value'];
    ?>
    <tr class="adj">
      <td><select class="target" name="adj[<?= h($key) ?>][target]" aria-label="Applies to"><?= target_options($cats, $sel) ?></select>
        <span class="new-only"><input name="adj[<?= h($key) ?>][new_name]" value="<?= h($a['new_name'] ?? '') ?>" placeholder="New item name" maxlength="120">
        <select name="adj[<?= h($key) ?>][new_kind]"><option value="expense"<?= ($a['new_kind'] ?? '') !== 'income' ? ' selected' : '' ?>>Expense</option><option value="income"<?= ($a['new_kind'] ?? '') === 'income' ? ' selected' : '' ?>>Income</option></select></span></td>
      <td><select class="mode" aria-label="Change type"><?php foreach ($modes as $mv => $ml): ?><option value="<?= $mv ?>"<?= $a['mode'] === $mv ? ' selected' : '' ?>><?= h($ml) ?></option><?php endforeach; ?></select>
        <input type="hidden" class="mode-hidden" name="adj[<?= h($key) ?>][mode]" value="<?= h($a['mode']) ?>"></td>
      <td class="num"><input class="amt" name="adj[<?= h($key) ?>][value]" value="<?= h(rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.')) ?>" inputmode="decimal" aria-label="Value"> <span class="unit muted small"></span></td>
      <td><input class="short" name="adj[<?= h($key) ?>][start]" value="<?= (int)$a['start_month'] ?>" inputmode="numeric" aria-label="Start month"></td>
      <td><input class="short" name="adj[<?= h($key) ?>][end]" value="<?= $a['end_month'] === null ? '' : (int)$a['end_month'] ?>" inputmode="numeric" placeholder="end" aria-label="End month"></td>
      <td><button type="button" class="icon del-adj" title="Remove change">&#x2715;</button></td>
    </tr>
<?php }

render_header($s['name'], $user);
$diff = $ts['ending_balance'] - $tb['ending_balance'];
?>
<p class="small"><a href="/budget.php?id=<?= (int)$budget['id'] ?>">&larr; <?= h($budget['name']) ?></a></p>
<div class="row between">
  <h1><?= h($s['name']) ?></h1>
  <div class="row no-print">
    <a class="btn secondary" href="/compare.php?budget=<?= (int)$budget['id'] ?>&amp;s[]=<?= (int)$s['id'] ?>">Compare</a>
    <?php if ($canEdit): ?><form method="post" action="/scenario_save.php" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="duplicate"><input type="hidden" name="scenario_id" value="<?= (int)$s['id'] ?>"><button class="secondary" type="submit">Duplicate</button></form>
    <form method="post" action="/scenario_save.php" class="inline" data-confirm="Delete this scenario?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="scenario_id" value="<?= (int)$s['id'] ?>"><button class="danger" type="submit">Delete</button></form><?php endif; ?>
  </div>
</div>
<?php if ($s['description']): ?><p class="muted"><?= h($s['description']) ?></p><?php endif; ?>

<div class="stats">
  <div class="stat"><div class="label">Ending balance after <?= $H ?> months</div><div class="value <?= $ts['ending_balance'] < 0 ? 'neg' : 'pos' ?>"><?= money((float)$ts['ending_balance']) ?></div>
    <div class="sub">Current budget: <?= money((float)$tb['ending_balance']) ?></div></div>
  <div class="stat"><div class="label">Difference vs current budget</div><div class="value <?= $diff < 0 ? 'neg' : 'pos' ?>"><?= ($diff >= 0 ? '+' : '') . money($diff) ?></div></div>
  <div class="stat"><div class="label">Average monthly net</div><div class="value <?= $ts['net'] < 0 ? 'neg' : '' ?>"><?= money($ts['net'] / $H) ?></div>
    <div class="sub">Current budget: <?= money($tb['net'] / $H) ?></div></div>
  <div class="stat"><div class="label">Months spending more than income</div><div class="value <?= $ts['negative_months'] ? 'neg' : '' ?>"><?= (int)$ts['negative_months'] ?></div>
    <div class="sub">Current budget: <?= (int)$tb['negative_months'] ?></div></div>
</div>

<div class="grid2">
  <div class="card"><h2>Cumulative balance</h2><div class="chart-box"><canvas id="chart-balance" role="img" aria-label="Cumulative balance, scenario versus current budget"></canvas></div></div>
  <div class="card"><h2>Monthly net (income minus expenses)</h2><div class="chart-box"><canvas id="chart-net" role="img" aria-label="Monthly net, scenario versus current budget"></canvas></div></div>
  <div class="card"><h2>Income and expenses</h2><div class="chart-box"><canvas id="chart-incexp" role="img" aria-label="Scenario income and expenses by month"></canvas></div></div>
  <div class="card"><h2>Expenses by category</h2><div class="chart-box"><canvas id="chart-stack" role="img" aria-label="Scenario expenses by category by month"></canvas></div></div>
</div>

<?php if (!$canEdit): ?><div class="flash">You have view-only access to this budget, so this scenario cannot be changed.</div><?php endif; ?>
<form method="post" action="/scenario_save.php" id="adj-form" class="card scroll mt">
  <fieldset class="plain"<?= $canEdit ? '' : ' disabled' ?>>
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="update">
  <input type="hidden" name="scenario_id" value="<?= (int)$s['id'] ?>">
  <h2>Scenario settings</h2>
  <div class="row">
    <label>Name <input name="name" value="<?= h($s['name']) ?>" required maxlength="120"></label>
    <label>Months <input class="short" name="horizon_months" value="<?= $H ?>" inputmode="numeric"></label>
    <label>Starting balance <input class="amt" name="starting_balance" value="<?= number_format((float)$s['starting_balance'], 2, '.', '') ?>" inputmode="decimal"></label>
  </div>
  <p><label>Description<br><textarea name="description" rows="2" cols="80" maxlength="1000"><?= h($s['description']) ?></textarea></label></p>
  <h3>Changes</h3>
  <p class="small muted">Changes apply in the order listed. Month 1 is <?= h($months[0]) ?>. "Set to" replaces the monthly total of what it applies to; leave End blank for no end.</p>
  <table class="adj-table">
    <thead><tr><th>Applies to</th><th>Change</th><th class="num">Value</th><th>Start month</th><th>End month</th><th></th></tr></thead>
    <tbody class="adj-body">
      <?php foreach ($adjs as $i => $a) { adj_row('e' . $i, $a, $cats); } ?>
    </tbody>
  </table>
  <?php if ($canEdit): ?><p class="row no-print"><button type="button" class="secondary" id="add-adj">+ Add change</button><button type="submit">Save scenario</button></p><?php endif; ?>
  <?php if ($adjs): ?>
    <ul class="small muted"><?php foreach ($adjs as $a): ?><li><?= h(describe_adjustment($a, $cats)) ?></li><?php endforeach; ?></ul>
  <?php endif; ?>
  </fieldset>
</form>
<template id="adj-template"><?php adj_row('__KEY__', ['target' => 'all_expense', 'target_id' => null, 'mode' => 'percent', 'value' => 0, 'start_month' => 1, 'end_month' => null, 'new_name' => '', 'new_kind' => 'expense'], $cats); ?></template>

<div class="card scroll">
  <h2>Month by month</h2>
  <table>
    <thead><tr><th>Month</th><th class="num">Income</th><th class="num">Expenses</th><th class="num">Net</th><th class="num">Balance</th><th class="num">Current budget balance</th></tr></thead>
    <tbody>
    <?php foreach ($scen as $i => $m): ?>
      <tr><td><?= h($months[$i]) ?> <span class="muted small">(<?= $i + 1 ?>)</span></td>
        <td class="num"><?= money($m['income']) ?></td><td class="num"><?= money($m['expense']) ?></td>
        <td class="num <?= $m['net'] < 0 ? 'neg' : '' ?>"><?= money($m['net']) ?></td>
        <td class="num <?= $m['balance'] < 0 ? 'neg' : '' ?>"><?= money($m['balance']) ?></td>
        <td class="num muted"><?= money($base[$i]['balance']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<script type="application/json" id="chart-data"><?= json_encode($chart, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php render_footer(['/assets/chart.umd.min.js', '/assets/app.js']);
