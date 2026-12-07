<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/budget.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/');
}
require_csrf();
$pdo = db();
$action = (string)($_POST['action'] ?? '');
$uid = (int)$user['id'];

function unique_name(int $bid, string $name): string
{
    $st = db()->prepare('SELECT 1 FROM scenario WHERE budget_id = ? AND name = ?');
    $base = mb_substr($name, 0, 110);
    $try = $base;
    for ($i = 2; $i < 1000; $i++) {
        $st->execute([$bid, $try]);
        if (!$st->fetchColumn()) {
            return $try;
        }
        $try = "$base ($i)";
    }
    return $base . ' ' . bin2hex(random_bytes(3));
}

function clamp_int(mixed $v, int $min, int $max, int $default): int
{
    $s = trim((string)$v);
    if (!preg_match('/^-?\d+$/', $s)) {
        return $default;
    }
    return max($min, min($max, (int)$s));
}

switch ($action) {
    case 'create':
    case 'quick':
        $budget = budget_for((int)($_POST['budget_id'] ?? 0), $user, 'edit');
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') {
            flash('Scenario name is required.', 'err');
            redirect('/budget.php?id=' . $budget['id']);
        }
        $name = unique_name((int)$budget['id'], $name);
        $horizon = clamp_int($_POST['horizon_months'] ?? 24, 1, 360, 24);
        $startBal = parse_money($_POST['starting_balance'] ?? 0);
        $adjs = [];
        $desc = '';
        if ($action === 'quick') {
            $ip = max(-100, min(1000, (float)($_POST['income_pct'] ?? 0)));
            $ep = max(-100, min(1000, (float)($_POST['expense_pct'] ?? 0)));
            if ($ip != 0) {
                $adjs[] = ['target' => 'all_income', 'mode' => 'percent', 'value' => $ip, 'start_month' => 1];
            }
            if ($ep != 0) {
                $adjs[] = ['target' => 'all_expense', 'mode' => 'percent', 'value' => $ep, 'start_month' => 1];
            }
            $desc = sprintf('Quick what-if: income %+g%%, expenses %+g%%.', $ip, $ep);
        }
        $st = $pdo->prepare('INSERT INTO scenario (budget_id, name, description, horizon_months, starting_balance) VALUES (?, ?, ?, ?, ?) RETURNING id');
        $st->execute([$budget['id'], $name, $desc, $horizon, $startBal]);
        $sid = (int)$st->fetchColumn();
        save_adjustments($sid, $adjs);
        flash('Scenario created.');
        redirect('/scenario.php?id=' . $sid);

    case 'seed':
        $budget = budget_for((int)($_POST['budget_id'] ?? 0), $user, 'edit');
        $n = seed_default_scenarios($budget);
        flash($n ? "Added $n built-in scenario(s)." : 'All built-in scenarios are already present.');
        redirect('/budget.php?id=' . $budget['id']);

    case 'duplicate':
        [$s] = scenario_for((int)($_POST['scenario_id'] ?? 0), $user, 'edit');
        $name = unique_name((int)$s['budget_id'], $s['name'] . ' copy');
        $st = $pdo->prepare('INSERT INTO scenario (budget_id, name, description, horizon_months, starting_balance) VALUES (?, ?, ?, ?, ?) RETURNING id');
        $st->execute([$s['budget_id'], $name, $s['description'], $s['horizon_months'], $s['starting_balance']]);
        $nid = (int)$st->fetchColumn();
        $pdo->prepare('INSERT INTO scenario_adjustment (scenario_id, target, target_id, new_name, new_kind, mode, value, start_month, end_month, sort_order)
                       SELECT ?, target, target_id, new_name, new_kind, mode, value, start_month, end_month, sort_order
                       FROM scenario_adjustment WHERE scenario_id = ?')->execute([$nid, $s['id']]);
        flash('Scenario duplicated.');
        redirect('/scenario.php?id=' . $nid);

    case 'delete':
        [$s] = scenario_for((int)($_POST['scenario_id'] ?? 0), $user, 'edit');
        $pdo->prepare('DELETE FROM scenario WHERE id = ?')->execute([$s['id']]);
        flash('Scenario deleted.');
        redirect('/budget.php?id=' . $s['budget_id']);

    case 'update':
        [$s] = scenario_for((int)($_POST['scenario_id'] ?? 0), $user, 'edit');
        $bid = (int)$s['budget_id'];
        // Valid targets for this budget.
        $cs = $pdo->prepare('SELECT id FROM category WHERE budget_id = ?');
        $cs->execute([$bid]);
        $catIds = array_map('intval', $cs->fetchAll(PDO::FETCH_COLUMN));
        $is = $pdo->prepare('SELECT li.id FROM line_item li JOIN category c ON c.id = li.category_id WHERE c.budget_id = ?');
        $is->execute([$bid]);
        $itemIds = array_map('intval', $is->fetchAll(PDO::FETCH_COLUMN));

        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            flash('Scenario name is required (up to 120 characters).', 'err');
            redirect('/scenario.php?id=' . $s['id']);
        }
        $dup = $pdo->prepare('SELECT 1 FROM scenario WHERE budget_id = ? AND name = ? AND id <> ?');
        $dup->execute([$bid, $name, $s['id']]);
        if ($dup->fetchColumn()) {
            flash('Another scenario already uses that name.', 'err');
            redirect('/scenario.php?id=' . $s['id']);
        }
        $horizon = clamp_int($_POST['horizon_months'] ?? 24, 1, 360, 24);
        $adjs = [];
        $posted = is_array($_POST['adj'] ?? null) ? $_POST['adj'] : [];
        foreach (array_slice($posted, 0, 200) as $a) {
            $t = (string)($a['target'] ?? '');
            $row = ['target_id' => null, 'new_name' => '', 'new_kind' => null];
            if (in_array($t, ['all_income', 'all_expense', 'new_item'], true)) {
                $row['target'] = $t;
            } elseif (preg_match('/^category:(\d+)$/', $t, $m) && in_array((int)$m[1], $catIds, true)) {
                $row['target'] = 'category';
                $row['target_id'] = (int)$m[1];
            } elseif (preg_match('/^item:(\d+)$/', $t, $m) && in_array((int)$m[1], $itemIds, true)) {
                $row['target'] = 'item';
                $row['target_id'] = (int)$m[1];
            } else {
                continue;
            }
            $mode = (string)($a['mode'] ?? '');
            $row['mode'] = in_array($mode, ['percent', 'delta', 'set', 'growth'], true) ? $mode : 'percent';
            if ($row['target'] === 'new_item') {
                $row['mode'] = 'set';
                $row['new_name'] = mb_substr(trim((string)($a['new_name'] ?? '')), 0, 120) ?: 'New item';
                $row['new_kind'] = ($a['new_kind'] ?? '') === 'income' ? 'income' : 'expense';
            }
            $val = trim((string)($a['value'] ?? ''));
            $row['value'] = is_numeric(preg_replace('/[$,%\s]/', '', $val)) ? round((float)preg_replace('/[$,%\s]/', '', $val), 4) : 0.0;
            $row['value'] = max(-99999999, min(99999999, $row['value']));
            $row['start_month'] = clamp_int($a['start'] ?? 1, 1, 360, 1);
            $end = trim((string)($a['end'] ?? ''));
            $row['end_month'] = $end === '' ? null : max($row['start_month'], clamp_int($end, 1, 360, $row['start_month']));
            $adjs[] = $row;
        }
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE scenario SET name = ?, description = ?, horizon_months = ?, starting_balance = ?, updated_at = now() WHERE id = ?')
            ->execute([$name, mb_substr(trim((string)($_POST['description'] ?? '')), 0, 1000), $horizon, parse_money($_POST['starting_balance'] ?? 0), $s['id']]);
        save_adjustments((int)$s['id'], $adjs);
        $pdo->commit();
        flash('Scenario saved.');
        redirect('/scenario.php?id=' . $s['id']);
}

http_response_code(400);
exit('Unknown action.');
