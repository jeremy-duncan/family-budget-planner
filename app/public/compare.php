<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/budget.php';

$user = require_login();
$budget = owned_budget((int)($_GET['budget'] ?? 0), (int)$user['id']);
$cats = load_budget_tree($budget);
$st = db()->prepare('SELECT * FROM scenario WHERE budget_id = ? ORDER BY created_at, id');
$st->execute([$budget['id']]);
$all = $st->fetchAll();

$selected = array_map('intval', (array)($_GET['s'] ?? []));
if (!$selected) {
    $selected = array_map(fn($s) => (int)$s['id'], $all);
}
$H = max(1, min(360, (int)($_GET['months'] ?? 24)));
$months = month_labels($budget['start_month'], $H);

$series = [];
$baselineId = null;
foreach ($all as $s) {
    if (!in_array((int)$s['id'], $selected, true)) {
        continue;
    }
    $adj = load_adjustments((int)$s['id']);
    $p = project($cats, $adj, $H, (float)$s['starting_balance']);
    // A selected scenario with no changes and no starting balance is the baseline itself.
    $isBase = $baselineId === null && !$adj && (float)$s['starting_balance'] == 0.0;
    if ($isBase) {
        $baselineId = (int)$s['id'];
    }
    $series[] = ['name' => $s['name'], 'baseline' => $isBase, 'balance' => array_column($p, 'balance'), 'net' => array_column($p, 'net'), 't' => projection_totals($p), 'id' => (int)$s['id']];
}
usort($series, fn($a, $b) => $b['baseline'] <=> $a['baseline']);
if ($baselineId === null) {
    $base = project($cats, [], $H, 0.0);
    array_unshift($series, ['name' => 'Current budget', 'baseline' => true, 'balance' => array_column($base, 'balance'), 'net' => array_column($base, 'net'), 't' => projection_totals($base), 'id' => null]);
}
$chart = ['type' => 'compare', 'months' => $months, 'series' => array_map(fn($x) => ['name' => $x['name'], 'baseline' => $x['baseline'], 'balance' => $x['balance'], 'net' => $x['net']], $series)];

render_header('Compare scenarios', $user);
?>
<p class="small"><a href="/budget.php?id=<?= (int)$budget['id'] ?>">&larr; <?= h($budget['name']) ?></a></p>
<h1>Compare scenarios</h1>
<form method="get" action="/compare.php" class="card no-print">
  <input type="hidden" name="budget" value="<?= (int)$budget['id'] ?>">
  <div class="row">
    <?php foreach ($all as $s): ?>
      <label><input type="checkbox" name="s[]" value="<?= (int)$s['id'] ?>"<?= in_array((int)$s['id'], $selected, true) ? ' checked' : '' ?>> <?= h($s['name']) ?></label>
    <?php endforeach; ?>
  </div>
  <p class="row"><label>Months <input class="short" name="months" value="<?= $H ?>" inputmode="numeric"></label><button type="submit">Update</button></p>
  <p class="small muted">The first 8 lines get distinct colors; select 8 or fewer scenarios for a readable chart. The table below always lists every selected scenario.</p>
</form>
<div class="grid2">
  <div class="card"><h2>Cumulative balance</h2><div class="chart-box tall"><canvas id="chart-cmp-balance" role="img" aria-label="Cumulative balance by scenario"></canvas></div></div>
  <div class="card"><h2>Monthly net</h2><div class="chart-box tall"><canvas id="chart-cmp-net" role="img" aria-label="Monthly net by scenario"></canvas></div></div>
</div>
<div class="card scroll mt">
  <table>
    <thead><tr><th>Scenario</th><th class="num">Total income</th><th class="num">Total expenses</th><th class="num">Avg monthly net</th><th class="num">Balance after <?= $H ?> months</th><th class="num">vs current budget</th><th class="num">Months short</th></tr></thead>
    <tbody>
    <?php foreach ($series as $x):
        $d = $x['t']['ending_balance'] - $series[0]['t']['ending_balance']; ?>
      <tr>
        <td><?= $x['id'] ? '<a href="/scenario.php?id=' . $x['id'] . '">' . h($x['name']) . '</a>' : h($x['name']) ?></td>
        <td class="num"><?= money($x['t']['income']) ?></td>
        <td class="num"><?= money($x['t']['expense']) ?></td>
        <td class="num <?= $x['t']['net'] < 0 ? 'neg' : '' ?>"><?= money($x['t']['net'] / $H) ?></td>
        <td class="num <?= $x['t']['ending_balance'] < 0 ? 'neg' : 'pos' ?>"><?= money((float)$x['t']['ending_balance']) ?></td>
        <td class="num <?= $d < 0 ? 'neg' : 'pos' ?>"><?= $x['baseline'] ? '' : ($d >= 0 ? '+' : '') . money($d) ?></td>
        <td class="num"><?= (int)$x['t']['negative_months'] ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<script type="application/json" id="chart-data"><?= json_encode($chart, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php render_footer(['/assets/chart.umd.min.js', '/assets/app.js']);
