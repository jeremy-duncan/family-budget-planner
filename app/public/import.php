<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/budget.php';
require __DIR__ . '/../lib/xlsx.php';

$user = require_login();
require_role($user, 'admin', 'editor');
$action = $_POST['action'] ?? '';
$preview = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if ($action === 'upload') {
        $f = $_FILES['file'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
            flash('Upload failed. Choose an .xlsx file under 5 MB.', 'err');
            redirect('/import.php');
        }
        if ($f['size'] > 5 * 1024 * 1024 || !preg_match('/\.xlsx$/i', (string)$f['name'])) {
            flash('Only .xlsx files under 5 MB can be imported.', 'err');
            redirect('/import.php');
        }
        try {
            $data = import_budget_workbook(xlsx_read($f['tmp_name']));
        } catch (Throwable $e) {
            flash('Could not read that workbook: ' . $e->getMessage(), 'err');
            redirect('/import.php');
        }
        if (!$data['categories']) {
            flash('No budget rows were found in that workbook.', 'err');
            redirect('/import.php');
        }
        $_SESSION['import'] = $data;
        $preview = $data;
    } elseif ($action === 'confirm' && !empty($_SESSION['import'])) {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            $name = 'Imported budget';
        }
        $data = $_SESSION['import'];
        $bid = save_imported_budget((int)$user['id'], $name, $data);
        $start = (string)($_POST['start_month'] ?? '');
        if (preg_match('/^\d{4}-\d{2}$/', $start)) {
            db()->prepare('UPDATE budget SET start_month = ? WHERE id = ?')->execute([$start . '-01', $bid]);
        }
        $n = seed_default_scenarios(budget_for($bid, $user, 'manage'));
        audit('budget_imported', $bid, $name);
        unset($_SESSION['import']);
        flash("Imported \"$name\" with $n built-in scenarios.");
        redirect('/budget.php?id=' . $bid);
    }
}

render_header('Import spreadsheet', $user);
if (!$preview): ?>
<h1>Import a budget spreadsheet</h1>
<div class="card">
  <form method="post" action="/import.php" enctype="multipart/form-data" class="row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="upload">
    <input type="file" name="file" accept=".xlsx" required>
    <button type="submit">Read workbook</button>
  </form>
  <h3>Layout the importer understands</h3>
  <ul class="small">
    <li>The first sheet is the budget. A header row with pay-period names (for example <em>1st PAY</em>, <em>2nd PAY</em>) sets the amount columns.</li>
    <li>Rows above the first section heading are income. Rows like <em>Net Income</em> and <em>TOTALS</em> are skipped and checked against the items.</li>
    <li>An all-caps row with no amounts (for example <em>HOUSING</em>, <em>AUTO</em>) starts a new expense category.</li>
    <li>A cell that points to another sheet (for example <code>=expenses!B28</code>) imports that sheet's rows as their own category in the same pay period.</li>
    <li>Notes such as <em>DONE IN 3 MOS</em> are kept and end that item after 3 months in projections.</li>
  </ul>
  <p class="small muted">You review everything before it is saved, and every value can be edited afterward.</p>
</div>
<?php else:
    $n = count($preview['period_labels']);
    $inc = array_fill(0, $n, 0.0);
    $exp = array_fill(0, $n, 0.0); ?>
<h1>Review import</h1>
<?php foreach ($preview['warnings'] as $w): ?><div class="warn"><?= h($w) ?></div><?php endforeach; ?>
<div class="card">
  <form method="post" action="/import.php" class="row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="confirm">
    <label>Budget name <input name="name" required maxlength="120" value="<?= h($preview['title'] ?: 'Family Budget') ?>"></label>
    <label>Projection starts <input type="month" name="start_month" value="<?= date('Y-m') ?>"></label>
    <button type="submit">Save budget</button>
    <a class="btn secondary" href="/import.php">Start over</a>
  </form>
</div>
<div class="card scroll">
  <table>
    <thead><tr><th>Item</th><?php foreach ($preview['period_labels'] as $l): ?><th class="num"><?= h($l) ?></th><?php endforeach; ?><th class="num">Monthly</th><th>Note</th></tr></thead>
    <?php foreach ($preview['categories'] as $c):
        $tot = array_fill(0, $n, 0.0); ?>
      <tbody>
        <tr class="cat-head"><td colspan="<?= $n + 3 ?>"><?= h($c['name']) ?> <span class="muted small">(<?= h($c['kind']) ?>)</span></td></tr>
        <?php foreach ($c['items'] as $it): ?>
          <tr><td><?= h($it['name']) ?></td>
          <?php foreach ($it['amounts'] as $i => $v): $tot[$i] += $v; ?><td class="num"><?= money($v) ?></td><?php endforeach; ?>
          <td class="num"><?= money(array_sum($it['amounts'])) ?></td>
          <td class="small"><?= h($it['note']) ?><?= $it['ends_after_months'] ? ' <span class="muted">(ends after month ' . (int)$it['ends_after_months'] . ')</span>' : '' ?></td></tr>
        <?php endforeach; ?>
        <tr class="cat-total"><td>Total</td><?php foreach ($tot as $i => $v):
            if ($c['kind'] === 'income') { $inc[$i] += $v; } else { $exp[$i] += $v; } ?><td class="num"><?= money($v) ?></td><?php endforeach; ?>
          <td class="num"><?= money(array_sum($tot)) ?></td><td></td></tr>
      </tbody>
    <?php endforeach; ?>
    <tbody>
      <tr class="cat-total"><td>Income</td><?php foreach ($inc as $v): ?><td class="num"><?= money($v) ?></td><?php endforeach; ?><td class="num"><?= money(array_sum($inc)) ?></td><td></td></tr>
      <tr class="cat-total"><td>Total expenses</td><?php foreach ($exp as $v): ?><td class="num"><?= money($v) ?></td><?php endforeach; ?><td class="num"><?= money(array_sum($exp)) ?></td><td></td></tr>
      <tr class="cat-total"><td>Remaining</td><?php foreach ($inc as $i => $v): ?><td class="num <?= $v - $exp[$i] < 0 ? 'neg' : 'pos' ?>"><?= money($v - $exp[$i]) ?></td><?php endforeach; ?><td class="num"><?= money(array_sum($inc) - array_sum($exp)) ?></td><td></td></tr>
    </tbody>
  </table>
</div>
<?php endif;
render_footer();
