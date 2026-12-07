<?php
declare(strict_types=1);

// Budget loading, summaries and the scenario projection engine.

/** Load categories with their line items. Amounts are padded to the budget's period count. */
function load_budget_tree(array $budget): array
{
    $n = max(1, count($budget['period_labels']));
    $st = db()->prepare('SELECT * FROM category WHERE budget_id = ? ORDER BY kind DESC, sort_order, id');
    $st->execute([$budget['id']]);
    $cats = [];
    foreach ($st->fetchAll() as $c) {
        $c['items'] = [];
        $cats[(int)$c['id']] = $c;
    }
    if ($cats) {
        $ids = implode(',', array_map('intval', array_keys($cats)));
        $rows = db()->query("SELECT * FROM line_item WHERE category_id IN ($ids) ORDER BY sort_order, id")->fetchAll();
        foreach ($rows as $r) {
            $a = array_map(fn($x) => $x === null ? 0.0 : (float)$x, pg_array_parse($r['amounts']));
            $a = array_slice(array_pad($a, $n, 0.0), 0, $n);
            $r['amounts'] = $a;
            $r['monthly'] = array_sum($a);
            $r['ends_after_months'] = $r['ends_after_months'] === null ? null : (int)$r['ends_after_months'];
            $cats[(int)$r['category_id']]['items'][] = $r;
        }
    }
    foreach ($cats as &$c) {
        $c['period_totals'] = array_fill(0, $n, 0.0);
        foreach ($c['items'] as $it) {
            foreach ($it['amounts'] as $i => $v) {
                $c['period_totals'][$i] += $v;
            }
        }
        $c['monthly'] = array_sum($c['period_totals']);
    }
    unset($c);
    return array_values($cats);
}

/** Per-period and monthly totals, matching the spreadsheet's Total Expenses / Remaining block. */
function budget_summary(array $budget, array $cats): array
{
    $n = max(1, count($budget['period_labels']));
    $inc = array_fill(0, $n, 0.0);
    $exp = array_fill(0, $n, 0.0);
    foreach ($cats as $c) {
        foreach ($c['period_totals'] as $i => $v) {
            if ($c['kind'] === 'income') {
                $inc[$i] += $v;
            } else {
                $exp[$i] += $v;
            }
        }
    }
    $rem = [];
    foreach ($inc as $i => $v) {
        $rem[$i] = round($v - $exp[$i], 2);
    }
    return [
        'income'    => array_map(fn($v) => round($v, 2), $inc),
        'expense'   => array_map(fn($v) => round($v, 2), $exp),
        'remaining' => $rem,
        'income_month'  => round(array_sum($inc), 2),
        'expense_month' => round(array_sum($exp), 2),
        'net_month'     => round(array_sum($inc) - array_sum($exp), 2),
    ];
}

function load_adjustments(int $scenarioId): array
{
    $st = db()->prepare('SELECT * FROM scenario_adjustment WHERE scenario_id = ? ORDER BY sort_order, id');
    $st->execute([$scenarioId]);
    $out = [];
    foreach ($st->fetchAll() as $a) {
        $a['value'] = (float)$a['value'];
        $a['start_month'] = (int)$a['start_month'];
        $a['end_month'] = $a['end_month'] === null ? null : (int)$a['end_month'];
        $a['target_id'] = $a['target_id'] === null ? null : (int)$a['target_id'];
        $out[] = $a;
    }
    return $out;
}

/** Month labels ("Jan 2027") for a projection starting at the budget's start month. */
function month_labels(string $startMonth, int $horizon): array
{
    $d = new DateTimeImmutable(substr($startMonth, 0, 10));
    $out = [];
    for ($m = 0; $m < $horizon; $m++) {
        $out[] = $d->modify("+$m month")->format('M Y');
    }
    return $out;
}

/**
 * Project a budget month by month.
 *
 * Adjustments apply in their saved order. Each month starts from the base line items
 * (items past ends_after_months drop to 0), then every adjustment active in that month
 * is applied to the rows in its scope:
 *   percent : value is +/- % of the current amount
 *   growth  : value is an annual % compounding monthly from start_month
 *   delta   : value is +/- $ per month added to the scope
 *   set     : the scope's monthly total becomes value
 * Scope "new_item" adds a new monthly income or expense of value dollars.
 */
function project(array $cats, array $adjustments, int $horizon, float $startBalance): array
{
    $catKind = [];
    $catName = [];
    foreach ($cats as $c) {
        $catKind[(int)$c['id']] = $c['kind'];
        $catName[(int)$c['id']] = $c['name'];
    }
    $months = [];
    $balance = $startBalance;
    for ($m = 1; $m <= $horizon; $m++) {
        $rows = [];
        foreach ($cats as $c) {
            foreach ($c['items'] as $it) {
                $active = $it['ends_after_months'] === null || $m <= $it['ends_after_months'];
                $rows[] = [
                    'item' => (int)$it['id'],
                    'cat'  => (int)$c['id'],
                    'kind' => $c['kind'],
                    'v'    => $active ? $it['monthly'] : 0.0,
                ];
            }
        }
        foreach ($adjustments as $a) {
            if ($m < $a['start_month'] || ($a['end_month'] !== null && $m > $a['end_month'])) {
                continue;
            }
            if ($a['target'] === 'new_item') {
                $rows[] = ['item' => null, 'cat' => null, 'kind' => $a['new_kind'] ?: 'expense', 'v' => $a['value']];
                continue;
            }
            $inScope = function (array $r) use ($a, $catKind): bool {
                return match ($a['target']) {
                    'all_income'  => $r['kind'] === 'income',
                    'all_expense' => $r['kind'] === 'expense',
                    'category'    => $r['cat'] === $a['target_id'],
                    'item'        => $r['item'] === $a['target_id'],
                    default       => false,
                };
            };
            switch ($a['mode']) {
                case 'percent':
                case 'growth':
                    $f = $a['mode'] === 'percent'
                        ? 1 + $a['value'] / 100
                        : (1 + $a['value'] / 100) ** (($m - $a['start_month']) / 12);
                    foreach ($rows as &$r) {
                        if ($inScope($r)) {
                            $r['v'] *= $f;
                        }
                    }
                    unset($r);
                    break;
                case 'delta':
                case 'set':
                    $cur = 0.0;
                    foreach ($rows as $r) {
                        if ($inScope($r)) {
                            $cur += $r['v'];
                        }
                    }
                    $add = $a['mode'] === 'delta' ? $a['value'] : $a['value'] - $cur;
                    $kind = match ($a['target']) {
                        'all_income'  => 'income',
                        'all_expense' => 'expense',
                        default       => $a['target'] === 'category'
                            ? ($catKind[$a['target_id']] ?? 'expense')
                            : (function () use ($rows, $a) {
                                foreach ($rows as $r) {
                                    if ($r['item'] === $a['target_id']) {
                                        return $r['kind'];
                                    }
                                }
                                return 'expense';
                            })(),
                    };
                    $row = ['item' => null, 'cat' => null, 'kind' => $kind, 'v' => $add];
                    if ($a['target'] === 'category') {
                        $row['cat'] = $a['target_id'];
                    } elseif ($a['target'] === 'item') {
                        // Keep item-level dollar changes attached to the item so later item rules see them.
                        foreach ($rows as &$r) {
                            if ($r['item'] === $a['target_id']) {
                                $r['v'] += $add;
                                $row = null;
                                break;
                            }
                        }
                        unset($r);
                    }
                    if ($row) {
                        $rows[] = $row;
                    }
                    break;
            }
        }
        $inc = 0.0;
        $exp = 0.0;
        $byCat = [];
        foreach ($rows as $r) {
            if ($r['kind'] === 'income') {
                $inc += $r['v'];
            } else {
                $exp += $r['v'];
            }
            $key = $r['cat'] !== null ? $catName[$r['cat']] : ($r['kind'] === 'income' ? 'Scenario income' : 'Scenario expenses');
            $byCat[$key] = ($byCat[$key] ?? 0) + $r['v'];
        }
        $net = $inc - $exp;
        $balance += $net;
        $months[] = [
            'month'   => $m,
            'income'  => round($inc, 2),
            'expense' => round($exp, 2),
            'net'     => round($net, 2),
            'balance' => round($balance, 2),
            'by_category' => array_map(fn($v) => round($v, 2), $byCat),
        ];
    }
    return $months;
}

function projection_totals(array $months): array
{
    $inc = array_sum(array_column($months, 'income'));
    $exp = array_sum(array_column($months, 'expense'));
    return [
        'income'  => round($inc, 2),
        'expense' => round($exp, 2),
        'net'     => round($inc - $exp, 2),
        'ending_balance' => $months ? end($months)['balance'] : 0,
        'negative_months' => count(array_filter($months, fn($x) => $x['net'] < 0)),
    ];
}

/**
 * Built-in scenario presets. Each is [name, description, adjustments[]].
 * Presets that target a specific item or category are filled in from the budget's own data.
 */
function default_scenarios(array $cats): array
{
    $p = [
        ['Current budget', 'No changes: the budget exactly as entered, including items that end (e.g. DONE IN 3 MOS).', []],
        ['Raise: income +5%', 'All income rises 5% starting month 1.', [
            ['target' => 'all_income', 'mode' => 'percent', 'value' => 5, 'start_month' => 1]]],
        ['Raise: income +10% in 6 months', 'All income rises 10% starting month 7.', [
            ['target' => 'all_income', 'mode' => 'percent', 'value' => 10, 'start_month' => 7]]],
        ['Income cut: -20%', 'All income drops 20% (reduced hours, lost overtime) starting month 1.', [
            ['target' => 'all_income', 'mode' => 'percent', 'value' => -20, 'start_month' => 1]]],
        ['Expenses +10%', 'Every expense rises 10% starting month 1.', [
            ['target' => 'all_expense', 'mode' => 'percent', 'value' => 10, 'start_month' => 1]]],
        ['Inflation: expenses +4%/yr', 'Expenses grow 4% per year, compounding monthly; income stays flat.', [
            ['target' => 'all_expense', 'mode' => 'growth', 'value' => 4, 'start_month' => 1]]],
        ['Cost of living: income +3%/yr, expenses +4%/yr', 'Annual raises lag inflation by one point.', [
            ['target' => 'all_income', 'mode' => 'growth', 'value' => 3, 'start_month' => 1],
            ['target' => 'all_expense', 'mode' => 'growth', 'value' => 4, 'start_month' => 1]]],
        ['Emergency: $2,500 one-time expense', 'A single unplanned $2,500 bill in month 2 (car, medical, appliance).', [
            ['target' => 'new_item', 'new_name' => 'Emergency expense', 'new_kind' => 'expense', 'mode' => 'set', 'value' => 2500, 'start_month' => 2, 'end_month' => 2]]],
    ];

    // Lose one income: the smallest non-zero income item stops in month 1.
    $incomeItems = [];
    foreach ($cats as $c) {
        if ($c['kind'] === 'income') {
            foreach ($c['items'] as $it) {
                if ($it['monthly'] > 0) {
                    $incomeItems[] = $it;
                }
            }
        }
    }
    if (count($incomeItems) >= 2) {
        usort($incomeItems, fn($a, $b) => $a['monthly'] <=> $b['monthly']);
        $it = $incomeItems[0];
        $p[] = ['Lose income: ' . $it['name'], $it['name'] . ' stops starting month 1; all other income continues.', [
            ['target' => 'item', 'target_id' => (int)$it['id'], 'mode' => 'set', 'value' => 0, 'start_month' => 1]]];
    }

    // Pay off debt: a credit/loan/debt category drops to zero after month 6.
    foreach ($cats as $c) {
        if ($c['kind'] === 'expense' && preg_match('/credit|loan|debt/i', $c['name'])) {
            $p[] = ['Debt paid off after 6 months', $c['name'] . ' payments stop starting month 7.', [
                ['target' => 'category', 'target_id' => (int)$c['id'], 'mode' => 'set', 'value' => 0, 'start_month' => 7]]];
            break;
        }
    }
    return $p;
}

/** Insert the built-in scenarios that the budget does not already have (matched by name). */
function seed_default_scenarios(array $budget): int
{
    $cats = load_budget_tree($budget);
    $pdo = db();
    $have = $pdo->prepare('SELECT name FROM scenario WHERE budget_id = ?');
    $have->execute([$budget['id']]);
    $existing = array_flip($have->fetchAll(PDO::FETCH_COLUMN));
    $ins = $pdo->prepare('INSERT INTO scenario (budget_id, name, description) VALUES (?, ?, ?) RETURNING id');
    $added = 0;
    foreach (default_scenarios($cats) as [$name, $desc, $adjs]) {
        if (isset($existing[$name])) {
            continue;
        }
        $ins->execute([$budget['id'], $name, $desc]);
        save_adjustments((int)$ins->fetchColumn(), $adjs);
        $added++;
    }
    return $added;
}

/** Replace a scenario's adjustments with $adjs (already validated). */
function save_adjustments(int $scenarioId, array $adjs): void
{
    $pdo = db();
    $pdo->prepare('DELETE FROM scenario_adjustment WHERE scenario_id = ?')->execute([$scenarioId]);
    $st = $pdo->prepare('INSERT INTO scenario_adjustment (scenario_id, target, target_id, new_name, new_kind, mode, value, start_month, end_month, sort_order)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach (array_values($adjs) as $i => $a) {
        $st->execute([
            $scenarioId, $a['target'], $a['target_id'] ?? null, $a['new_name'] ?? '', $a['new_kind'] ?? null,
            $a['mode'], $a['value'], $a['start_month'] ?? 1, $a['end_month'] ?? null, $i,
        ]);
    }
    $pdo->prepare('UPDATE scenario SET updated_at = now() WHERE id = ?')->execute([$scenarioId]);
}

/** Human-readable description of one adjustment. */
function describe_adjustment(array $a, array $cats): string
{
    $names = [];
    foreach ($cats as $c) {
        $names['category:' . $c['id']] = $c['name'];
        foreach ($c['items'] as $it) {
            $names['item:' . $it['id']] = $it['name'];
        }
    }
    $what = match ($a['target']) {
        'all_income'  => 'All income',
        'all_expense' => 'All expenses',
        'category'    => 'Category "' . ($names['category:' . $a['target_id']] ?? '(deleted)') . '"',
        'item'        => 'Item "' . ($names['item:' . $a['target_id']] ?? '(deleted)') . '"',
        'new_item'    => 'New ' . ($a['new_kind'] ?: 'expense') . ' "' . $a['new_name'] . '"',
        default       => $a['target'],
    };
    $v = $a['value'];
    $how = match ($a['mode']) {
        'percent' => ($v >= 0 ? '+' : '') . rtrim(rtrim(number_format($v, 2), '0'), '.') . '%',
        'growth'  => ($v >= 0 ? '+' : '') . rtrim(rtrim(number_format($v, 2), '0'), '.') . '% per year',
        'delta'   => ($v >= 0 ? '+' : '-') . money(abs($v)) . ' per month',
        'set'     => 'set to ' . money($v) . ' per month',
        default   => '',
    };
    $when = 'from month ' . $a['start_month'] . ($a['end_month'] !== null ? ' through month ' . $a['end_month'] : '');
    return "$what: $how, $when";
}
