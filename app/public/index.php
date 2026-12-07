<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/budget.php';

$user = require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    require_csrf();
    require_role($user, 'admin', 'editor');
    $name = trim((string)($_POST['name'] ?? ''));
    $labels = array_values(array_filter(array_map('trim', explode(',', (string)($_POST['periods'] ?? '')))));
    $labels = $labels ?: ['1st Pay', '2nd Pay'];
    $labels = array_slice(array_map(fn($l) => mb_substr($l, 0, 30), $labels), 0, 12);
    $start = (string)($_POST['start_month'] ?? '');
    $start = preg_match('/^\d{4}-\d{2}$/', $start) ? $start . '-01' : date('Y-m-01');
    if ($name === '' || mb_strlen($name) > 120) {
        flash('Give the budget a name (up to 120 characters).', 'err');
        redirect('/');
    }
    $pdo = db();
    $pdo->beginTransaction();
    $st = $pdo->prepare('INSERT INTO budget (owner_id, name, period_labels, start_month) VALUES (?, ?, ?::text[], ?) RETURNING id');
    $st->execute([$user['id'], $name, pg_array_literal($labels), $start]);
    $bid = (int)$st->fetchColumn();
    $zeros = pg_array_literal(array_fill(0, count($labels), 0));
    foreach ([['Income', 'income', 'Paycheck'], ['Housing', 'expense', 'Rent/Mortgage']] as $i => [$cn, $kind, $item]) {
        $c = $pdo->prepare('INSERT INTO category (budget_id, name, kind, sort_order) VALUES (?, ?, ?, ?) RETURNING id');
        $c->execute([$bid, $cn, $kind, $i]);
        $pdo->prepare('INSERT INTO line_item (category_id, name, amounts) VALUES (?, ?, ?::numeric[])')
            ->execute([(int)$c->fetchColumn(), $item, $zeros]);
    }
    seed_default_scenarios(budget_for($bid, $user, 'manage'));
    $pdo->commit();
    flash('Budget created. Enter your line items below, then click Save budget.');
    redirect('/budget.php?id=' . $bid);
}

$budgets = visible_budgets($user);
$canCreate = can_create_budgets($user);
$accessLabel = ['manage' => 'Owner', 'edit' => 'Can edit', 'view' => 'View only'];

render_header('Budgets', $user);
?>
<h1><?= is_admin($user) ? 'All budgets' : 'Your budgets' ?></h1>
<div class="card">
<?php if (!$budgets && $canCreate): ?>
  <p>No budgets yet. Import a spreadsheet like your current budget workbook, or start a blank budget below.</p>
  <p><a class="btn" href="/import.php">Import a spreadsheet</a></p>
<?php elseif (!$budgets): ?>
  <p>No budgets have been shared with you yet. Ask a budget's owner to share it with <strong><?= h($user['username']) ?></strong>.</p>
<?php else: ?>
  <table class="budget-list">
    <thead><tr><th>Budget</th><th>Owner</th><th>Your access</th><th class="num">Monthly income</th><th class="num">Monthly expenses</th><th class="num">Remaining</th><th class="num">Scenarios</th><th>Updated</th></tr></thead>
    <tbody>
    <?php foreach ($budgets as $b):
        $b['period_labels'] = pg_array_parse($b['period_labels']);
        $s = budget_summary($b, load_budget_tree($b));
        $sc = db()->prepare('SELECT count(*) FROM scenario WHERE budget_id = ?');
        $sc->execute([$b['id']]);
        $b['scenarios'] = (int)$sc->fetchColumn(); ?>
      <tr>
        <td><a href="/budget.php?id=<?= (int)$b['id'] ?>"><?= h($b['name']) ?></a></td>
        <td class="small"><?= (int)$b['owner_id'] === (int)$user['id'] ? 'You' : h($b['owner_name']) ?></td>
        <td class="small"><?= h(is_admin($user) && (int)$b['owner_id'] !== (int)$user['id'] ? 'Administrator' : $accessLabel[$b['access']]) ?></td>
        <td class="num"><?= money($s['income_month']) ?></td>
        <td class="num"><?= money($s['expense_month']) ?></td>
        <td class="num <?= $s['net_month'] < 0 ? 'neg' : 'pos' ?>"><?= money($s['net_month']) ?></td>
        <td class="num"><a href="/compare.php?budget=<?= (int)$b['id'] ?>"><?= (int)$b['scenarios'] ?></a></td>
        <td class="muted small"><?= h(substr($b['updated_at'], 0, 16)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</div>

<?php if ($canCreate): ?>
<div class="card">
  <h2>Start a blank budget</h2>
  <form method="post" action="/" class="row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <label>Name <input name="name" required maxlength="120" placeholder="Duncan Family Budget"></label>
    <label>Pay periods per month <input name="periods" value="1st Pay, 2nd Pay" title="Comma-separated column names"></label>
    <label>Projection starts <input type="month" name="start_month" value="<?= date('Y-m') ?>"></label>
    <button type="submit">Create</button>
  </form>
  <p class="muted small">Pay periods become the amount columns (for example "1st Pay, 2nd Pay" for twice-monthly pay, or "Monthly"). Monthly totals are the sum of all columns.</p>
</div>
<?php endif; ?>
<?php render_footer();
