<?php
declare(strict_types=1);

// Minimal .xlsx reader (ZipArchive + SimpleXML, no Composer) and a budget-layout importer.

/** Read every sheet: returns [sheetName => [rowNum => [colLetter => ['v'=>mixed,'f'=>?string]]]] */
function xlsx_read(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('Not a valid .xlsx file.');
    }
    $get = function (string $name) use ($zip): ?SimpleXMLElement {
        $raw = $zip->getFromName($name);
        if ($raw === false) {
            return null;
        }
        if (strlen($raw) > 20 * 1024 * 1024) {
            throw new RuntimeException('Worksheet too large.');
        }
        $x = simplexml_load_string($raw, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        if ($x === false) {
            throw new RuntimeException("Could not parse $name.");
        }
        return $x;
    };

    $shared = [];
    if ($ss = $get('xl/sharedStrings.xml')) {
        foreach ($ss->si as $si) {
            if (isset($si->t)) {
                $shared[] = (string)$si->t;
            } else {
                $t = '';
                foreach ($si->r as $r) {
                    $t .= (string)$r->t;
                }
                $shared[] = $t;
            }
        }
    }

    $wb = $get('xl/workbook.xml');
    $rels = $get('xl/_rels/workbook.xml.rels');
    if (!$wb || !$rels) {
        throw new RuntimeException('Workbook structure missing.');
    }
    $relMap = [];
    foreach ($rels->Relationship as $r) {
        $relMap[(string)$r['Id']] = (string)$r['Target'];
    }
    $out = [];
    foreach ($wb->sheets->sheet as $sh) {
        $rid = (string)$sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $target = $relMap[$rid] ?? '';
        $target = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
        $xml = $get($target);
        if (!$xml) {
            continue;
        }
        $rows = [];
        foreach ($xml->sheetData->row as $row) {
            foreach ($row->c as $c) {
                $ref = (string)$c['r'];
                if (!preg_match('/^([A-Z]+)(\d+)$/', $ref, $m)) {
                    continue;
                }
                $type = (string)$c['t'];
                $f = isset($c->f) ? (string)$c->f : null;
                $v = isset($c->v) ? (string)$c->v : null;
                if ($type === 's' && $v !== null) {
                    $v = $shared[(int)$v] ?? '';
                } elseif ($type === 'inlineStr') {
                    $v = (string)$c->is->t;
                } elseif ($type === 'b') {
                    $v = $v === '1';
                } elseif ($v !== null && is_numeric($v) && $type !== 'str') {
                    $v = (float)$v;
                }
                if ($v === null && $f === null) {
                    continue;
                }
                $rows[(int)$m[2]][$m[1]] = ['v' => $v, 'f' => $f];
            }
        }
        ksort($rows);
        $out[(string)$sh['name']] = $rows;
    }
    $zip->close();
    return $out;
}

function col_index(string $col): int
{
    $n = 0;
    foreach (str_split($col) as $ch) {
        $n = $n * 26 + (ord($ch) - 64);
    }
    return $n;
}

function col_letter(int $n): string
{
    $s = '';
    while ($n > 0) {
        $m = ($n - 1) % 26;
        $s = chr(65 + $m) . $s;
        $n = intdiv($n - 1, 26);
    }
    return $s;
}

/**
 * Convert a family-budget workbook into categories and line items.
 *
 * Layout understood (first sheet is the main budget):
 *  - A header row with column A empty and text in B.. gives the pay-period labels (e.g. "1st PAY", "2nd PAY").
 *  - Rows above the first section heading are income. A row whose amounts are SUM() formulas
 *    (e.g. "Net Income", "TOTALS") is a total row and is skipped, but checked against the items.
 *  - A row with text in A and no amounts (e.g. "HOUSING") starts a new expense category.
 *  - An amount cell that references another sheet (e.g. =expenses!B28) imports that sheet's
 *    Payee/amount rows as their own category, in the same pay-period column.
 *  - Free text to the right of an item (e.g. "DONE IN 3 MOS") is kept as the item note;
 *    "DONE IN n MO(S)" also sets the item to end after n months.
 */
function import_budget_workbook(array $sheets): array
{
    if (!$sheets) {
        throw new RuntimeException('The workbook has no sheets.');
    }
    $sheetNames = array_keys($sheets);
    $main = $sheets[$sheetNames[0]];
    $warnings = [];

    // Pay-period header row.
    $periodCols = [];
    $labels = [];
    $headerRow = 0;
    foreach ($main as $r => $cells) {
        if (isset($cells['A']) && trim((string)$cells['A']['v']) !== '') {
            continue;
        }
        $found = [];
        foreach ($cells as $col => $cell) {
            if (is_string($cell['v']) && trim($cell['v']) !== '' && $cell['f'] === null) {
                $found[$col] = trim($cell['v']);
            }
        }
        if (count($found) >= 1 && count($found) <= 12) {
            // Must be a contiguous run starting at column B.
            $cols = array_keys($found);
            usort($cols, fn($a, $b) => col_index($a) <=> col_index($b));
            if ($cols[0] === 'B' && col_index(end($cols)) - 2 + 1 === count($cols)) {
                $periodCols = $cols;
                foreach ($cols as $c) {
                    $labels[] = ucwords(strtolower($found[$c]));
                }
                $headerRow = $r;
                break;
            }
        }
    }
    if (!$periodCols) {
        $periodCols = ['B'];
        $labels = ['Monthly'];
        $warnings[] = 'No pay-period header row found; column B was imported as a single monthly amount.';
    }
    $nP = count($periodCols);
    $lastPeriodIdx = col_index(end($periodCols));

    $cats = [];
    $income = ['name' => 'Income', 'kind' => 'income', 'items' => []];
    $current = null;
    $seenSection = false;

    foreach ($main as $r => $cells) {
        if ($r <= $headerRow) {
            continue;
        }
        $label = isset($cells['A']) ? trim((string)$cells['A']['v']) : '';
        if ($label === '') {
            continue;
        }
        $amounts = array_fill(0, $nP, 0.0);
        $hasAmount = false;
        $isTotal = false;
        $refSheets = [];
        foreach ($periodCols as $i => $col) {
            if (!isset($cells[$col])) {
                continue;
            }
            $c = $cells[$col];
            if ($c['f'] !== null) {
                $f = $c['f'];
                if (preg_match('/^\s*SUM\(/i', $f)) {
                    $isTotal = true;
                } elseif (preg_match("/^'?([^'!]+)'?!\\$?[A-Z]+\\$?\\d+$/", $f, $m)) {
                    $refSheets[$i] = $m[1];
                    $hasAmount = true;
                } else {
                    $amounts[$i] = is_numeric($c['v']) ? round((float)$c['v'], 2) : 0.0;
                    $hasAmount = true;
                }
            } elseif (is_float($c['v']) || is_int($c['v'])) {
                $amounts[$i] = round((float)$c['v'], 2);
                $hasAmount = true;
            }
        }
        if ($isTotal || preg_match('/^(totals?|net income|grand total)$/i', $label)) {
            // Compare the spreadsheet's total with what the items actually add up to.
            $target = $current ?? ($seenSection ? null : $income);
            if ($target) {
                foreach ($periodCols as $i => $col) {
                    if (!isset($cells[$col]) || !is_numeric($cells[$col]['v'])) {
                        continue;
                    }
                    $sheetTotal = round((float)$cells[$col]['v'], 2);
                    $sum = 0.0;
                    foreach ($target['items'] as $it) {
                        $sum += $it['amounts'][$i];
                    }
                    $sum += $target['_external'][$i] ?? 0.0;
                    if (abs($sum - $sheetTotal) > 0.005) {
                        $warnings[] = sprintf(
                            'Row %d (%s, %s): the spreadsheet total is %s but the %s line items add up to %s. The app uses the line items.',
                            $r, $target['name'], $labels[$i], money($sheetTotal), $target['name'], money($sum)
                        );
                    }
                }
            }
            continue;
        }
        if (!$hasAmount) {
            if (mb_strtoupper($label) === $label && preg_match('/[A-Z]/', $label)) {
                if ($current) {
                    $cats[] = $current;
                }
                $current = ['name' => ucwords(strtolower($label)), 'kind' => 'expense', 'items' => []];
                $seenSection = true;
                continue;
            }
        }
        // Note: free text in a column past the period columns, unless it labels a formula to its right.
        $note = '';
        foreach ($cells as $col => $c) {
            $ci = col_index($col);
            if ($ci <= $lastPeriodIdx || !is_string($c['v']) || trim($c['v']) === '' || $c['f'] !== null) {
                continue;
            }
            $right = col_letter($ci + 1);
            if (isset($cells[$right]) && $cells[$right]['f'] !== null) {
                continue;
            }
            if (in_array(strtolower(trim($c['v'])), array_map('strtolower', $labels), true)) {
                continue; // a repeated period header, not a note
            }
            $note = trim($c['v']);
            break;
        }
        $ends = null;
        if (preg_match('/DONE\s+IN\s+(\d+)\s*MO/i', $note, $m)) {
            $ends = (int)$m[1];
        }

        if ($refSheets) {
            foreach ($refSheets as $i => $sn) {
                $sub = import_sub_sheet($sheets, $sn, $label, $i, $nP, $warnings);
                $cats[] = $sub;
                // Remember the split-out amount so this section's TOTALS row still reconciles.
                $subTotal = 0.0;
                foreach ($sub['items'] as $it) {
                    $subTotal += $it['amounts'][$i];
                }
                if ($current !== null) {
                    $current['_external'][$i] = ($current['_external'][$i] ?? 0.0) + $subTotal;
                }
            }
            // Any literal amounts on the same row stay as an item.
            if (array_sum($amounts) == 0) {
                continue;
            }
        }
        $item = ['name' => $label, 'amounts' => $amounts, 'note' => $note, 'ends_after_months' => $ends];
        if ($current === null && !$seenSection) {
            $income['items'][] = $item;
        } else {
            $current['items'][] = $item;
        }
    }
    if ($current) {
        $cats[] = $current;
    }
    array_unshift($cats, $income);
    $cats = array_values(array_filter($cats, fn($c) => count($c['items']) > 0));

    // Suggested budget name: first text cell above the header row (e.g. "Duncan Budget").
    $title = '';
    foreach ($main as $r => $cells) {
        if ($r >= max(1, $headerRow)) {
            break;
        }
        foreach ($cells as $c) {
            if (is_string($c['v']) && trim($c['v']) !== '') {
                $title = trim($c['v']);
                break 2;
            }
        }
    }
    return ['title' => $title, 'period_labels' => $labels, 'categories' => $cats, 'warnings' => $warnings];
}

function import_sub_sheet(array $sheets, string $name, string $label, int $periodIdx, int $nP, array &$warnings): array
{
    $cat = ['name' => $label, 'kind' => 'expense', 'items' => []];
    $key = null;
    foreach (array_keys($sheets) as $k) {
        if (strcasecmp($k, $name) === 0) {
            $key = $k;
        }
    }
    if ($key === null) {
        $warnings[] = "Referenced sheet '$name' was not found.";
        return $cat;
    }
    foreach ($sheets[$key] as $r => $cells) {
        $lbl = isset($cells['A']) ? trim((string)$cells['A']['v']) : '';
        $b = $cells['B'] ?? null;
        if ($lbl === '' || $b === null) {
            continue;
        }
        if ($b['f'] !== null && preg_match('/^\s*SUM\(/i', $b['f'])) {
            continue;
        }
        if (!is_numeric($b['v'])) {
            continue; // header row such as Payee / amount
        }
        $amounts = array_fill(0, $nP, 0.0);
        $amounts[$periodIdx] = round((float)$b['v'], 2);
        $cat['items'][] = ['name' => $lbl, 'amounts' => $amounts, 'note' => '', 'ends_after_months' => null];
    }
    return $cat;
}

/** Store an imported structure as a new budget owned by $userId. Returns the budget id. */
function save_imported_budget(int $userId, string $name, array $data): int
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('INSERT INTO budget (owner_id, name, period_labels) VALUES (?, ?, ?::text[]) RETURNING id');
        $st->execute([$userId, $name, pg_array_literal($data['period_labels'])]);
        $bid = (int)$st->fetchColumn();
        $cs = $pdo->prepare('INSERT INTO category (budget_id, name, kind, sort_order) VALUES (?, ?, ?, ?) RETURNING id');
        $is = $pdo->prepare('INSERT INTO line_item (category_id, name, amounts, ends_after_months, note, sort_order) VALUES (?, ?, ?::numeric[], ?, ?, ?)');
        foreach ($data['categories'] as $ci => $c) {
            $cs->execute([$bid, mb_substr($c['name'], 0, 120), $c['kind'], $ci]);
            $cid = (int)$cs->fetchColumn();
            foreach ($c['items'] as $ii => $it) {
                $is->execute([
                    $cid, mb_substr($it['name'], 0, 120), pg_array_literal(array_map('floatval', $it['amounts'])),
                    $it['ends_after_months'], mb_substr($it['note'], 0, 500), $ii,
                ]);
            }
        }
        $pdo->commit();
        return $bid;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
