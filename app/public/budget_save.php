<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/budget.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/');
}
require_csrf();
$action = $_POST['action'] ?? 'grid';
// Delete and sharing need manage access (owner or admin); everything else needs edit.
$budget = budget_for((int)($_POST['budget_id'] ?? 0), $user, in_array($action, ['delete', 'share_add', 'share_remove'], true) ? 'manage' : 'edit');
$bid = (int)$budget['id'];
$n = count($budget['period_labels']);
$pdo = db();
if ($action === 'delete') {
    $pdo->prepare('DELETE FROM budget WHERE id = ?')->execute([$bid]);
    audit('budget_deleted', $bid, $budget['name']);
    flash('Budget deleted.');
    redirect('/');
}

if ($action === 'share_add') {
    $target = trim((string)($_POST['username'] ?? ''));
    $access = ($_POST['access'] ?? '') === 'edit' ? 'edit' : 'view';
    $st = $pdo->prepare('SELECT id, username, role, is_active FROM app_user WHERE username = ?');
    $st->execute([$target]);
    $t = $st->fetch();
    if (!$t || !$t['is_active']) {
        flash("No active user named \"$target\".", 'err');
    } elseif ((int)$t['id'] === (int)$budget['owner_id']) {
        flash("$target owns this budget already.", 'err');
    } else {
        $pdo->prepare('INSERT INTO budget_share (budget_id, user_id, access, granted_by) VALUES (?, ?, ?, ?)
                       ON CONFLICT (budget_id, user_id) DO UPDATE SET access = EXCLUDED.access, granted_by = EXCLUDED.granted_by, granted_at = now()')
            ->execute([$bid, $t['id'], $access, $user['id']]);
        audit('budget_shared', $bid, $budget['name'], "{$t['username']}: $access");
        $note = ($t['role'] === 'viewer' && $access === 'edit') ? " (their Viewer role limits them to viewing)" : '';
        flash("Shared with {$t['username']} ($access access)$note.");
    }
    redirect('/budget.php?id=' . $bid);
}

if ($action === 'share_remove') {
    $uid = (int)($_POST['user_id'] ?? 0);
    $st = $pdo->prepare('DELETE FROM budget_share s USING app_user u WHERE s.budget_id = ? AND s.user_id = ? AND u.id = s.user_id RETURNING u.username');
    $st->execute([$bid, $uid]);
    if ($name = $st->fetchColumn()) {
        audit('budget_unshared', $bid, $budget['name'], $name);
        flash("$name no longer has access.");
    }
    redirect('/budget.php?id=' . $bid);
}

if ($action === 'settings') {
    $name = trim((string)($_POST['name'] ?? ''));
    $labels = array_values(array_filter(array_map('trim', explode(',', (string)($_POST['periods'] ?? '')))));
    $labels = array_slice(array_map(fn($l) => mb_substr($l, 0, 30), $labels), 0, 12) ?: $budget['period_labels'];
    $start = (string)($_POST['start_month'] ?? '');
    $start = preg_match('/^\d{4}-\d{2}$/', $start) ? $start . '-01' : $budget['start_month'];
    if ($name === '' || mb_strlen($name) > 120) {
        flash('Budget name is required (up to 120 characters).', 'err');
        redirect('/budget.php?id=' . $bid);
    }
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE budget SET name = ?, period_labels = ?::text[], start_month = ?, updated_at = now() WHERE id = ?')
        ->execute([$name, pg_array_literal($labels), $start, $bid]);
    // Resize every item's amounts array to the new period count.
    $newN = count($labels);
    if ($newN !== $n) {
        $items = $pdo->prepare('SELECT li.id, li.amounts FROM line_item li JOIN category c ON c.id = li.category_id WHERE c.budget_id = ?');
        $items->execute([$bid]);
        $up = $pdo->prepare('UPDATE line_item SET amounts = ?::numeric[] WHERE id = ?');
        foreach ($items->fetchAll() as $it) {
            $a = array_map('floatval', pg_array_parse($it['amounts']));
            $a = array_slice(array_pad($a, $newN, 0.0), 0, $newN);
            $up->execute([pg_array_literal($a), $it['id']]);
        }
    }
    $pdo->commit();
    flash('Settings saved.');
    redirect('/budget.php?id=' . $bid);
}

// ---- Grid save: reconcile posted categories and items with the database ----
$postedCats = is_array($_POST['cats'] ?? null) ? $_POST['cats'] : [];
$postedItems = is_array($_POST['items'] ?? null) ? $_POST['items'] : [];
if (count($postedCats) > 200 || count($postedItems) > 2000) {
    http_response_code(413);
    exit('Too many rows.');
}

$pdo->beginTransaction();
try {
    $existingCats = $pdo->prepare('SELECT id FROM category WHERE budget_id = ?');
    $existingCats->execute([$bid]);
    $existingCatIds = array_map('intval', $existingCats->fetchAll(PDO::FETCH_COLUMN));

    $catMap = []; // posted key => category id
    $order = 0;
    $updCat = $pdo->prepare('UPDATE category SET name = ?, kind = ?, sort_order = ? WHERE id = ? AND budget_id = ?');
    $insCat = $pdo->prepare('INSERT INTO category (budget_id, name, kind, sort_order) VALUES (?, ?, ?, ?) RETURNING id');
    foreach ($postedCats as $key => $c) {
        $name = mb_substr(trim((string)($c['name'] ?? '')), 0, 120) ?: 'Category';
        $kind = ($c['kind'] ?? '') === 'income' ? 'income' : 'expense';
        if (preg_match('/^c(\d+)$/', (string)$key, $m) && in_array((int)$m[1], $existingCatIds, true)) {
            $updCat->execute([$name, $kind, $order, (int)$m[1], $bid]);
            $catMap[$key] = (int)$m[1];
        } elseif (preg_match('/^n\d+$/', (string)$key)) {
            $insCat->execute([$bid, $name, $kind, $order]);
            $catMap[$key] = (int)$insCat->fetchColumn();
        }
        $order++;
    }
    $removedCats = array_diff($existingCatIds, array_values($catMap));
    if ($removedCats) {
        $pdo->exec('DELETE FROM category WHERE budget_id = ' . $bid . ' AND id IN (' . implode(',', array_map('intval', $removedCats)) . ')');
    }

    $existingItems = $pdo->prepare('SELECT li.id FROM line_item li JOIN category c ON c.id = li.category_id WHERE c.budget_id = ?');
    $existingItems->execute([$bid]);
    $existingItemIds = array_map('intval', $existingItems->fetchAll(PDO::FETCH_COLUMN));

    $kept = [];
    $order = 0;
    $updItem = $pdo->prepare('UPDATE line_item SET category_id = ?, name = ?, amounts = ?::numeric[], ends_after_months = ?, note = ?, sort_order = ? WHERE id = ?');
    $insItem = $pdo->prepare('INSERT INTO line_item (category_id, name, amounts, ends_after_months, note, sort_order) VALUES (?, ?, ?::numeric[], ?, ?, ?)');
    foreach ($postedItems as $key => $it) {
        $catKey = (string)($it['cat'] ?? '');
        if (!isset($catMap[$catKey])) {
            continue; // its category was removed
        }
        $name = mb_substr(trim((string)($it['name'] ?? '')), 0, 120);
        if ($name === '') {
            continue;
        }
        $a = [];
        for ($i = 0; $i < $n; $i++) {
            $a[] = parse_money($it['a'][$i] ?? 0);
        }
        $endsRaw = trim((string)($it['ends'] ?? ''));
        $ends = ctype_digit($endsRaw) && (int)$endsRaw >= 1 && (int)$endsRaw <= 600 ? (int)$endsRaw : null;
        $note = mb_substr(trim((string)($it['note'] ?? '')), 0, 500);
        $args = [$catMap[$catKey], $name, pg_array_literal($a), $ends, $note, $order++];
        if (preg_match('/^e(\d+)$/', (string)$key, $m) && in_array((int)$m[1], $existingItemIds, true)) {
            $updItem->execute(array_merge($args, [(int)$m[1]]));
            $kept[] = (int)$m[1];
        } else {
            $insItem->execute($args);
        }
    }
    $removedItems = array_diff($existingItemIds, $kept);
    if ($removedItems) {
        $pdo->exec('DELETE FROM line_item WHERE id IN (' . implode(',', array_map('intval', $removedItems)) . ')');
    }
    $pdo->prepare('UPDATE budget SET updated_at = now() WHERE id = ?')->execute([$bid]);
    $pdo->commit();
    flash('Budget saved.');
} catch (Throwable $e) {
    $pdo->rollBack();
    error_log('budget save failed: ' . $e->getMessage());
    flash('Save failed. No changes were made.', 'err');
}
redirect('/budget.php?id=' . $bid);
