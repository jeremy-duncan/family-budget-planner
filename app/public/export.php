<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/budget.php';

$user = require_login();
$budget = owned_budget((int)($_GET['id'] ?? 0), (int)$user['id']);
$cats = load_budget_tree($budget);

$fname = preg_replace('/[^A-Za-z0-9 _.-]/', '', $budget['name']) ?: 'budget';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $fname . '.csv"');
header('X-Content-Type-Options: nosniff');

// Neutralize values that a spreadsheet would treat as a formula.
$safe = fn(string $v): string => preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;

$out = fopen('php://output', 'w');
fputcsv($out, array_merge(['Category', 'Type', 'Item'], $budget['period_labels'], ['Monthly', 'Ends after months', 'Note']), ',', '"', '');
foreach ($cats as $c) {
    foreach ($c['items'] as $it) {
        fputcsv($out, array_merge(
            [$safe($c['name']), $c['kind'], $safe($it['name'])],
            array_map(fn($v) => number_format($v, 2, '.', ''), $it['amounts']),
            [number_format($it['monthly'], 2, '.', ''), $it['ends_after_months'] ?? '', $safe($it['note'])]
        ), ',', '"', '');
    }
}
fclose($out);
