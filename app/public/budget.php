<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/budget.php';

$user = require_login();
$budget = budget_for((int)($_GET['id'] ?? 0), $user, 'view');
$canEdit = ACCESS_RANK[$budget['access']] >= ACCESS_RANK['edit'];
$canManage = $budget['access'] === 'manage';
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

/** Column labels repeated at the top of each category block and of the totals section. */
function col_head(array $labels, string $first, bool $withCategory): void
{ ?>
    <tr class="col-head">
      <th><?php if ($withCategory): ?><div class="name-cell"><span class="grow"><?= h($first) ?></span><span class="cat-col">Category</span></div><?php else: ?><?= h($first) ?><?php endif; ?></th>
      <?php foreach ($labels as $l): ?><th class="num"><?= h($l) ?></th><?php endforeach; ?>
      <th class="num">Monthly</th>
      <th title="Months until the item ends; blank means ongoing"><?= $withCategory ? 'Ends after (mo)' : '' ?></th>
      <th><?= $withCategory ? 'Note' : '' ?></th><th></th>
    </tr>
<?php }

function cat_rows(array $c, string $key, array $labels, array $catOpts): void
{
    $n = count($labels); ?>
  <tbody class="cat" data-key="<?= h($key) ?>">
    <tr class="cat-head"><td colspan="<?= $n + 5 ?>">
      <div class="row">
        <label class="cat-label">Category <input class="catname" name="cats[<?= h($key) ?>][name]" value="<?= h($c['name']) ?>" required maxlength="120" placeholder="Category name"></label>
        <label class="cat-label">Type <select class="kind" name="cats[<?= h($key) ?>][kind]">
          <option value="expense"<?= $c['kind'] === 'expense' ? ' selected' : '' ?>>Expense</option>
          <option value="income"<?= $c['kind'] === 'income' ? ' selected' : '' ?>>Income</option>
        </select></label>
        <span class="grow"></span>
        <button type="button" class="secondary add-item">+ Add item</button>
        <button type="button" class="danger del-cat">Remove category</button>
      </div>
    </td></tr>
    <?php col_head($labels, 'Item', true); ?>
    <tr class="empty<?= $c['items'] ? ' hidden' : '' ?>"><td colspan="<?= $n + 5 ?>" class="muted small">No items in this category yet. Click <strong>+ Add item</strong>, or move items here with the Category dropdown on any item.</td></tr>
    <?php foreach ($c['items'] as $it):
        $k = 'e' . (int)$it['id']; ?>
      <tr class="item">
        <td><div class="name-cell"><input class="name" name="items[<?= $k ?>][name]" value="<?= h($it['name']) ?>" required maxlength="120" aria-label="Item name">
            <select class="item-cat" name="items[<?= $k ?>][cat]" aria-label="Category for <?= h($it['name']) ?>" title="Choose a category to move this item">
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
    <tr class="cat-total"><td><span class="cat-total-name"><?= h($c['name']) ?></span> total</td>
      <?php for ($i = 0; $i < $n; $i++): ?><td class="num cat-period"></td><?php endfor; ?>
      <td class="num cat-month"></td><td colspan="3"></td></tr>
  </tbody>
<?php }

render_header($budget['name'], $user);
?>
<?php if (!$canEdit): ?><div class="flash">You have view-only access to this budget. You can explore what-ifs, but changes cannot be saved.</div><?php endif; ?>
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
  <?php if ($canEdit): ?>
  <form method="post" action="/scenario_save.php" class="row no-print mt-s">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="quick">
    <input type="hidden" name="budget_id" value="<?= (int)$budget['id'] ?>">
    <input type="hidden" name="income_pct" id="qs-income" value="0">
    <input type="hidden" name="expense_pct" id="qs-expense" value="0">
    <label>Save as scenario <input name="name" required maxlength="120" placeholder="e.g. Income +8%, expenses +3%"></label>
    <button type="submit">Save scenario</button>
  </form>
  <?php else: ?><input type="hidden" id="qs-income"><input type="hidden" id="qs-expense"><?php endif; ?>
</div>

<div class="card">
  <div class="row between"><h2>Scenarios</h2>
    <?php if ($canEdit): ?><form method="post" action="/scenario_save.php" class="inline no-print"><?= csrf_field() ?>
      <input type="hidden" name="action" value="seed"><input type="hidden" name="budget_id" value="<?= (int)$budget['id'] ?>">
      <button class="secondary" type="submit" title="Adds any built-in scenarios that are missing">Restore built-in scenarios</button></form><?php endif; ?>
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
  <?php if ($canEdit): ?>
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
  <?php endif; ?>
</div>

<form method="post" action="/budget_save.php" id="grid-form" data-periods="<?= $n ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="budget_id" value="<?= (int)$budget['id'] ?>">
  <fieldset class="card scroll plain"<?= $canEdit ? '' : ' disabled' ?>>
    <div class="row between">
      <h2>Budget line items</h2>
      <?php if ($canEdit): ?><div class="row no-print"><button type="button" class="secondary" id="add-category">+ Add category</button><button type="submit">Save budget</button></div><?php endif; ?>
    </div>
    <table class="grid">
      <?php
      $catOpts = [];
      foreach ($cats as $c) {
          $catOpts['c' . (int)$c['id']] = $c['name'];
      }
      foreach ($cats as $c) {
          cat_rows($c, 'c' . (int)$c['id'], $labels, $catOpts);
      } ?>
      <tbody id="grid-summary">
        <tr class="cat-head summary-head"><td colspan="<?= $n + 5 ?>"><strong>Budget totals (all categories)</strong></td></tr>
        <?php col_head($labels, '', false); ?>
        <tr class="cat-total" id="sum-income"><td>Income</td><?php for ($i = 0; $i < $n; $i++): ?><td class="num p"></td><?php endfor; ?><td class="num m"></td><td colspan="3"></td></tr>
        <tr class="cat-total" id="sum-expense"><td>Expenses</td><?php for ($i = 0; $i < $n; $i++): ?><td class="num p"></td><?php endfor; ?><td class="num m"></td><td colspan="3"></td></tr>
        <tr class="cat-total" id="sum-remaining"><td>Remaining</td><?php for ($i = 0; $i < $n; $i++): ?><td class="num p"></td><?php endfor; ?><td class="num m"></td><td colspan="3"></td></tr>
      </tbody>
    </table>
    <?php if ($canEdit): ?><p class="no-print"><button type="submit">Save budget</button></p><?php endif; ?>
  </fieldset>
</form>
<template id="cat-template"><?php cat_rows(['name' => '', 'kind' => 'expense', 'items' => []], '__KEY__', $labels, $catOpts); ?></template>

<?php if ($canManage):
    $sh = db()->prepare('SELECT s.user_id, s.access, u.username, u.display_name, u.role, u.is_active FROM budget_share s JOIN app_user u ON u.id = s.user_id WHERE s.budget_id = ? ORDER BY u.username');
    $sh->execute([$budget['id']]);
    $shares = $sh->fetchAll();
    $ow = db()->prepare('SELECT username FROM app_user WHERE id = ?');
    $ow->execute([$budget['owner_id']]); ?>
<div class="card no-print" id="sharing">
  <h2>Sharing</h2>
  <p class="small muted">Owner: <strong><?= h((string)$ow->fetchColumn()) ?></strong>. Administrators can see every budget. A user with the Viewer role only ever gets view access, even if shared for editing.</p>
  <?php if ($shares): ?>
  <table class="small">
    <thead><tr><th>User</th><th>Role</th><th>Access</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($shares as $x): ?>
      <tr><td><?= h($x['username']) ?> <span class="muted"><?= h($x['display_name']) ?></span><?= $x['is_active'] ? '' : ' <span class="neg">(disabled)</span>' ?></td>
        <td><?= h(ROLES[$x['role']] ?? $x['role']) ?></td>
        <td><?= $x['access'] === 'edit' && $x['role'] !== 'viewer' ? 'Can edit' : 'View only' ?></td>
        <td><form method="post" action="/budget_save.php" class="inline"><?= csrf_field() ?>
          <input type="hidden" name="budget_id" value="<?= (int)$budget['id'] ?>"><input type="hidden" name="action" value="share_remove"><input type="hidden" name="user_id" value="<?= (int)$x['user_id'] ?>">
          <button class="secondary small-btn" type="submit">Remove</button></form></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?><p class="small">Not shared with anyone.</p><?php endif; ?>
  <form method="post" action="/budget_save.php" class="row mt-s">
    <?= csrf_field() ?>
    <input type="hidden" name="budget_id" value="<?= (int)$budget['id'] ?>"><input type="hidden" name="action" value="share_add">
    <label>Share with username <input name="username" required maxlength="64"></label>
    <label>Access <select name="access"><option value="view">View only</option><option value="edit">Can edit</option></select></label>
    <button type="submit">Share</button>
  </form>
</div>
<?php endif; ?>

<?php if ($canEdit): ?>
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
    <?php if ($canManage): ?>
    <form method="post" action="/budget_save.php" data-confirm="Delete this budget and all of its scenarios? This cannot be undone.">
      <?= csrf_field() ?>
      <input type="hidden" name="budget_id" value="<?= (int)$budget['id'] ?>">
      <input type="hidden" name="action" value="delete">
      <button class="danger" type="submit">Delete budget</button>
    </form>
    <?php endif; ?>
  </details>
</div>
<?php endif; ?>

<script type="application/json" id="chart-data"><?= json_encode($chart, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php render_footer(['/assets/chart.umd.min.js', '/assets/app.js']);
