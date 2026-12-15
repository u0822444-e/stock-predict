<?php
/**
 * views/pages/history.php – monthly stock history that the forecast learns from
 *
 * One row per commodity per month, in the layout of the facility's own sheet:
 *   Year | Month | Commodity | Incoming (Farmers) | Outgoing (Consumers)
 *        | Milling In (Raw to Mill) | Milling Out (Processed) | Ending Stocks
 *
 * For each commodity: ending = previous ending + incoming + milling out
 *                              - outgoing - milling in
 * The page checks recorded ending stocks against that rule and flags months
 * that do not add up. Only completed months are accepted, because a part-month
 * would drag the forecast down. Table definition: schema-forecasting.sql.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_once __DIR__ . '/../../app/services/InventoryService.php';
require_permission('history.manage');

$pdo         = db();
$pageTitle   = 'Historical Data';
$currentPage = 'history';
$pageScripts = ['history.js'];
$perPage     = 24;
$maxRows     = 5000;
$lastClosed  = date('Y-m-01', strtotime('first day of last month'));   // newest month that may be added

/* amount in the file => kilograms */
$units = ['kg' => ['Kilograms (kg)', 1], 'bag' => ['Bags of 50 kg', 50], 'ton' => ['Metric tons', 1000]];

if (!function_exists('parse_month')) {
    /** Accepts 2025-01, 2025-01-31, 1/2025, 1/31/2025, Jan 2025, January 2025, Jan-25. Returns 'Y-m-01' or null. */
    function parse_month(string $text): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        foreach (['!Y-m', '!Y-m-d', '!n/Y', '!n/j/Y', '!Y/m', '!Y/m/d', '!M Y', '!F Y', '!M-y', '!M-Y'] as $format) {
            $d = DateTime::createFromFormat($format, $text);
            $errors = DateTime::getLastErrors();
            if ($d && (!$errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                $year = (int) $d->format('Y');
                if ($year >= 1990 && $year <= 2100) {
                    return $d->format('Y-m-01');
                }
            }
        }
        return null;
    }

    /** A month cell that holds only the month: 1 to 12, January, Jan, Sept. Returns 1 to 12 or null. */
    function parse_month_part(string $text): ?int
    {
        $text = strtolower(trim($text, " \t."));
        if ($text === '') {
            return null;
        }
        if (ctype_digit($text)) {
            $n = (int) $text;
            return ($n >= 1 && $n <= 12) ? $n : null;
        }
        $names = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
        $i = array_search(substr($text, 0, 3), $names, true);
        return $i === false ? null : $i + 1;
    }

    /** Year column plus month column, or a month column that holds a full date. Returns 'Y-m-01' or null. */
    function parse_period(?string $year, string $month): ?string
    {
        if ($year !== null && trim($year) !== '') {
            $year = trim($year);
            $m = parse_month_part($month);
            if (!ctype_digit($year) || strlen($year) !== 4 || (int) $year < 1990 || (int) $year > 2100 || $m === null) {
                return null;
            }
            return sprintf('%04d-%02d-01', (int) $year, $m);
        }
        return parse_month($month);
    }

    function is_blank_cell(string $text): bool
    {
        return in_array(trim($text), ['', '-', '–', '—'], true);
    }

    /** Plain or comma-grouped number, never negative. Returns null when it is not a valid amount. */
    function parse_amount(string $text): ?float
    {
        $text = str_replace([',', ' '], '', trim($text));
        if ($text === '' || !preg_match('/^\d+(\.\d+)?$/', $text)) {
            return null;
        }
        return (float) $text;
    }
}

/* ---------- CSV template (before any output) ---------- */

if (isset($_GET['template'])) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="stock-history-template.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Year', 'Month', 'Commodity', 'Incoming (Farmers)', 'Outgoing (Consumers)', 'Milling In (Raw to Mill)', 'Milling Out (Processed)', 'Ending Stocks']);
    fputcsv($out, [2025, 'January', 'Palay', 2100000, '', 1500000, '', 3400000]);
    fputcsv($out, [2025, 'January', 'Rice', '', 980000, '', 975000, 2050000]);
    fclose($out);
    exit;
}

/* ---------- form handling (before any output) ---------- */

$importErrors = [];
$entryErrors  = [];
$old          = ['month' => '', 'commodity' => 'Rice', 'incoming' => '', 'outgoing' => '', 'mill_in' => '', 'mill_out' => '', 'ending' => ''];
$reopen       = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        flash_set('danger', 'The database is not available.');
        redirect('history');
    }
    if (!csrf_valid()) {
        flash_set('danger', 'The form expired. Reload the page and try again.');
        redirect('history');
    }

    $action = (string) ($_POST['action'] ?? '');
    $upsert = 'INSERT INTO stock_history
                   (commodity, period, incoming_kg, outgoing_kg, milling_in_kg, milling_out_kg, ending_stock_kg, source, updated_by, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
               ON DUPLICATE KEY UPDATE incoming_kg = VALUES(incoming_kg), outgoing_kg = VALUES(outgoing_kg),
                                       milling_in_kg = VALUES(milling_in_kg), milling_out_kg = VALUES(milling_out_kg),
                                       ending_stock_kg = VALUES(ending_stock_kg), source = VALUES(source),
                                       updated_by = VALUES(updated_by), updated_at = NOW()';

    try {
        /* ----- CSV import ----- */
        if ($action === 'import') {
            $reopen = 'importModal';
            $defaultCommodity = trim((string) ($_POST['commodity'] ?? ''));
            $unitKey = (string) ($_POST['unit'] ?? 'kg');
            $factor  = $units[$unitKey][1] ?? null;
            $file    = $_FILES['csv'] ?? null;

            if ($factor === null) {
                $importErrors[] = 'Choose the unit the amounts in the file are in.';
            }
            if ($defaultCommodity === '' || mb_strlen($defaultCommodity) > 30) {
                $importErrors[] = 'Enter a commodity name (up to 30 characters) for rows that do not have one.';
            }
            if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
                $importErrors[] = 'Choose a CSV file to import.';
            } elseif ($file['size'] > 2 * 1024 * 1024) {
                $importErrors[] = 'The file is larger than 2 MB.';
            } elseif (!preg_match('/\.(csv|txt)$/i', (string) $file['name'])) {
                $importErrors[] = 'The file must be a .csv file.';
            }

            $records = [];
            if (!$importErrors) {
                $handle = fopen($file['tmp_name'], 'rb');
                $firstLine = (string) fgets($handle);
                rewind($handle);
                $delimiter = (substr_count($firstLine, ';') > substr_count($firstLine, ',')) ? ';' : ',';

                $header = fgetcsv($handle, 0, $delimiter);
                if (!$header) {
                    $importErrors[] = 'The file is empty.';
                } else {
                    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);   // Excel adds a BOM
                    // "Incoming (Farmers)" and incoming_kg both become letters and digits only
                    $cols = [];
                    foreach ($header as $i => $name) {
                        $cols[preg_replace('/[^a-z0-9]/', '', strtolower((string) $name))] = $i;
                    }
                    $aliases = [
                        'year'      => ['year'],
                        'month'     => ['month', 'period', 'date'],
                        'commodity' => ['commodity'],
                        'incoming'  => ['incomingfarmers', 'incoming', 'incomingkg', 'farmers', 'receivedkg'],
                        'outgoing'  => ['outgoingconsumers', 'outgoing', 'outgoingkg', 'consumers', 'releasedkg'],
                        'mill_in'   => ['millinginrawtomill', 'millingin', 'millinginkg', 'rawtomill', 'tomill'],
                        'mill_out'  => ['millingoutprocessed', 'millingout', 'millingoutkg', 'processed', 'frommill'],
                        'ending'    => ['endingstocks', 'endingstock', 'endingstockkg', 'ending'],
                    ];
                    $col = [];
                    foreach ($aliases as $key => $names) {
                        foreach ($names as $name) {
                            if (isset($cols[$name])) {
                                $col[$key] = $cols[$name];
                                break;
                            }
                        }
                    }
                    $need = ['month' => 'Month', 'incoming' => 'Incoming (Farmers)', 'outgoing' => 'Outgoing (Consumers)'];
                    foreach ($need as $key => $label) {
                        if (!isset($col[$key])) {
                            $importErrors[] = 'The first row must have a column named "' . $label . '".';
                        }
                    }
                }

                if (!$importErrors) {
                    $line = 1;
                    $seen = [];
                    while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                        $line++;
                        if (count(array_filter($row, function ($c) {
                            return trim((string) $c) !== '';
                        })) === 0) {
                            continue;   // blank line
                        }
                        if (count($records) >= $maxRows) {
                            $importErrors[] = 'The file has more than ' . $maxRows . ' rows. Split it into smaller files.';
                            break;
                        }

                        $get = function (string $key) use ($row, $col): string {
                            return isset($col[$key], $row[$col[$key]]) ? trim((string) $row[$col[$key]]) : '';
                        };
                        // an empty or "-" amount means none; anything else must be a number
                        $flowNames = ['incoming' => 'Incoming (Farmers)', 'outgoing' => 'Outgoing (Consumers)',
                                      'mill_in' => 'Milling In', 'mill_out' => 'Milling Out'];
                        $flow = function (string $key) use ($get, $factor, &$problems, $flowNames) {
                            $text = $get($key);
                            if (is_blank_cell($text)) {
                                return 0.0;
                            }
                            $v = parse_amount($text);
                            if ($v === null) {
                                $problems[] = '"' . $text . '" in ' . $flowNames[$key] . ' is not a number of 0 or more';
                                return 0.0;
                            }
                            return round($v * $factor, 2);
                        };

                        $problems  = [];
                        $period    = parse_period(isset($col['year']) ? $get('year') : null, $get('month'));
                        $commodity = $get('commodity') !== '' ? $get('commodity') : $defaultCommodity;

                        if ($period === null) {
                            $shown = isset($col['year']) ? trim($get('year') . ' ' . $get('month')) : $get('month');
                            $problems[] = 'the month "' . $shown . '" is not valid (needs a Year column and a month name or number, or a date like 2025-01)';
                        } elseif ($period > $lastClosed) {
                            $problems[] = 'only completed months can be added (the newest allowed is ' . date('F Y', strtotime($lastClosed)) . ')';
                        }
                        if (mb_strlen($commodity) > 30) {
                            $problems[] = 'the commodity is longer than 30 characters';
                        }

                        $in      = $flow('incoming');
                        $out     = $flow('outgoing');
                        $millIn  = isset($col['mill_in']) ? $flow('mill_in') : 0.0;
                        $millOut = isset($col['mill_out']) ? $flow('mill_out') : 0.0;

                        $endText = isset($col['ending']) ? $get('ending') : '';
                        $end = null;
                        if (!is_blank_cell($endText)) {
                            $v = parse_amount($endText);
                            if ($v === null) {
                                $problems[] = '"' . $endText . '" in Ending Stocks is not a number of 0 or more';
                            } else {
                                $end = round($v * $factor, 2);
                            }
                        }
                        foreach ([$in, $out, $millIn, $millOut, $end] as $v) {
                            if ($v !== null && $v > 999999999999.99) {
                                $problems[] = 'an amount is too large';
                                break;
                            }
                        }

                        if (!$problems) {
                            $key = strtolower($commodity) . '|' . $period;
                            if (isset($seen[$key])) {
                                $problems[] = 'the same month and commodity already appears on line ' . $seen[$key];
                            } else {
                                $seen[$key] = $line;
                            }
                        }

                        if ($problems) {
                            $importErrors[] = 'Line ' . $line . ': ' . implode('; ', array_unique($problems)) . '.';
                        } else {
                            $records[] = [$commodity, $period, $in, $out, $millIn, $millOut, $end];
                        }
                    }
                    if (!$records && !$importErrors) {
                        $importErrors[] = 'The file has a header row but no data.';
                    }
                }
                fclose($handle);
            }

            if (!$importErrors) {
                $new = $updated = $same = 0;
                $pdo->beginTransaction();
                $st = $pdo->prepare($upsert);
                foreach ($records as [$commodity, $period, $in, $out, $millIn, $millOut, $end]) {
                    $st->execute([$commodity, $period, $in, $out, $millIn, $millOut, $end, 'import', current_user()]);
                    $n = $st->rowCount();
                    if ($n === 1) {
                        $new++;
                    } elseif ($n >= 2) {
                        $updated++;
                    } else {
                        $same++;
                    }
                }
                $pdo->commit();

                $detail = $new . ' new, ' . $updated . ' updated, ' . $same . ' unchanged';
                audit_log($pdo, $new ? 'create' : 'update',
                    'Imported ' . count($records) . ' monthly records from ' . mb_substr(basename((string) $file['name']), 0, 60) . ' (' . $detail . ')',
                    'Historical Data');
                flash_set('success', 'Imported ' . count($records) . ' rows: ' . $detail . '.');
                redirect('history');
            }

        /* ----- add or correct one month ----- */
        } elseif ($action === 'save') {
            $reopen = 'entryModal';
            $old = [
                'month'     => trim((string) ($_POST['month'] ?? '')),
                'commodity' => trim((string) ($_POST['commodity'] ?? '')),
                'incoming'  => trim((string) ($_POST['incoming'] ?? '')),
                'outgoing'  => trim((string) ($_POST['outgoing'] ?? '')),
                'mill_in'   => trim((string) ($_POST['mill_in'] ?? '')),
                'mill_out'  => trim((string) ($_POST['mill_out'] ?? '')),
                'ending'    => trim((string) ($_POST['ending'] ?? '')),
            ];
            $period = parse_month($old['month']);
            $amount = function (string $text, string $label) use (&$entryErrors): float {
                if (is_blank_cell($text)) {
                    return 0.0;
                }
                $v = parse_amount($text);
                if ($v === null || $v > 999999999999.99) {
                    $entryErrors[] = $label . ' must be a number of 0 or more.';
                    return 0.0;
                }
                return round($v, 2);
            };

            if ($period === null) {
                $entryErrors[] = 'Choose a valid month and year.';
            } elseif ($period > $lastClosed) {
                $entryErrors[] = 'Only completed months can be added (the newest allowed is ' . date('F Y', strtotime($lastClosed)) . ').';
            }
            if ($old['commodity'] === '' || mb_strlen($old['commodity']) > 30) {
                $entryErrors[] = 'Enter the commodity (up to 30 characters).';
            }
            $in      = $amount($old['incoming'], 'Incoming (Farmers)');
            $out     = $amount($old['outgoing'], 'Outgoing (Consumers)');
            $millIn  = $amount($old['mill_in'], 'Milling In');
            $millOut = $amount($old['mill_out'], 'Milling Out');
            $end     = null;
            if (!is_blank_cell($old['ending'])) {
                $end = parse_amount($old['ending']);
                if ($end === null || $end > 999999999999.99) {
                    $entryErrors[] = 'Ending Stocks must be a number of 0 or more, or left empty.';
                }
            }

            if (!$entryErrors) {
                $pdo->prepare($upsert)->execute([$old['commodity'], $period, $in, $out, $millIn, $millOut, $end, 'manual', current_user()]);
                audit_log($pdo, 'update', 'Saved stock history for ' . $old['commodity'] . ' ' . date('M Y', strtotime($period)), 'Historical Data');
                flash_set('success', 'Saved ' . $old['commodity'] . ' for ' . date('F Y', strtotime($period)) . '.');
                redirect('history');
            }

        /* ----- close a month from the inventory ledger ----- */
        } elseif ($action === 'close_month') {
            $ym = (string) ($_POST['month'] ?? '');
            $r  = InventoryService::closeMonth($pdo, $ym, current_user());
            if ($r['ok']) {
                $names = implode(', ', array_column($r['rows'], 'commodity'));
                audit_log($pdo, 'create', 'Closed ' . date('F Y', strtotime($ym . '-01')) . ' from inventory entries (' . $names . ')', 'Historical Data');
                flash_set('success', 'Closed ' . date('F Y', strtotime($ym . '-01')) . ' from inventory entries: ' . $names . '. The figures are now in the monthly records below.');
            } else {
                flash_set('danger', $r['error']);
            }
            redirect('history');

        /* ----- delete one month ----- */
        } elseif ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            $st = $pdo->prepare('SELECT commodity, period FROM stock_history WHERE id = ?');
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $pdo->prepare('DELETE FROM stock_history WHERE id = ?')->execute([$id]);
                audit_log($pdo, 'delete', 'Deleted stock history for ' . $row['commodity'] . ' ' . date('M Y', strtotime($row['period'])), 'Historical Data');
                flash_set('success', 'Deleted ' . $row['commodity'] . ' for ' . date('F Y', strtotime($row['period'])) . '.');
            } else {
                flash_set('danger', 'That record no longer exists.');
            }
            redirect('history');
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[history] ' . $ex->getMessage());
        $hint = stripos($ex->getMessage(), 'milling') !== false
            ? ' The milling columns are missing: run schema-forecasting-update.sql in phpMyAdmin.'
            : ' Check that schema-forecasting.sql has been run.';
        flash_set('danger', 'The change could not be saved. Nothing was changed.' . $hint);
        redirect('history');
    }
}

/* ---------- data ---------- */

$fCommodity  = trim((string) ($_GET['commodity'] ?? ''));
$pageNo      = max(1, (int) ($_GET['p'] ?? 1));
$rows        = [];
$summary     = [];
$commodities = [];
$pg          = paginate(0, 1, $perPage);
$loadError   = false;
$histKeys    = [];     // 'Commodity|Y-m' => true, for every month on file
$ledgerMonths = [];    // completed months that have inventory entries

if ($pdo) {
    try {
        // One pass over every month: coverage, gaps, and whether ending stock matches the movements.
        $scan = $pdo->query(
            'SELECT commodity, period, incoming_kg, outgoing_kg, milling_in_kg, milling_out_kg, ending_stock_kg
             FROM stock_history ORDER BY commodity, period LIMIT 50000'
        );
        foreach ($scan as $r) {
            $c = $r['commodity'];
            $ord = (int) substr($r['period'], 0, 4) * 12 + (int) substr($r['period'], 5, 2);
            if (!isset($summary[$c])) {
                $summary[$c] = ['commodity' => $c, 'first' => $r['period'], 'last' => $r['period'], 'months' => 0,
                                'span' => 0, 'checked' => 0, 'bad' => [], 'prev' => null, 'first_ord' => $ord];
            }
            $histKeys[$c . '|' . substr($r['period'], 0, 7)] = true;
            $s = &$summary[$c];
            if ($s['prev'] !== null && $ord - $s['prev']['ord'] === 1
                && $s['prev']['end'] !== null && $r['ending_stock_kg'] !== null) {
                $expected = $s['prev']['end'] + (float) $r['incoming_kg'] + (float) $r['milling_out_kg']
                          - (float) $r['outgoing_kg'] - (float) $r['milling_in_kg'];
                $tolerance = max(100.0, 0.01 * abs((float) $r['ending_stock_kg']));
                $s['checked']++;
                if (abs((float) $r['ending_stock_kg'] - $expected) > $tolerance) {
                    $s['bad'][] = $r['period'];
                }
            }
            $s['last'] = $r['period'];
            $s['months']++;
            $s['span'] = $ord - $s['first_ord'] + 1;
            $s['prev'] = ['ord' => $ord, 'end' => $r['ending_stock_kg'] === null ? null : (float) $r['ending_stock_kg']];
            unset($s);
        }
        $summary     = array_values($summary);
        $commodities = array_column($summary, 'commodity');

        // Months entered through the Inventory module that can be closed into history.
        try {
            $lm = $pdo->prepare(
                "SELECT DATE_FORMAT(txn_date, '%Y-%m') AS ym, commodity, COUNT(*) AS n FROM inventory_transactions
                 WHERE status = 'posted' AND txn_date < ? GROUP BY ym, commodity ORDER BY ym DESC, commodity LIMIT 60"
            );
            $lm->execute([date('Y-m-01')]);
            foreach ($lm->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $m = &$ledgerMonths[$r['ym']];
                $m = $m ?? ['ym' => $r['ym'], 'entries' => 0, 'commodities' => [], 'closed' => 0];
                $m['entries'] += (int) $r['n'];
                $m['commodities'][] = $r['commodity'];
                if (isset($histKeys[$r['commodity'] . '|' . $r['ym']])) {
                    $m['closed']++;
                }
                unset($m);
            }
            $ledgerMonths = array_slice(array_values($ledgerMonths), 0, 12);
        } catch (Throwable $ex) {
            // inventory_transactions does not exist yet: the Inventory module has not been set up
            $ledgerMonths = [];
        }

        $where  = '';
        $params = [];
        if ($fCommodity !== '' && in_array($fCommodity, $commodities, true)) {
            $where = ' WHERE commodity = :c';
            $params[':c'] = $fCommodity;
        } else {
            $fCommodity = '';
        }

        $st = $pdo->prepare('SELECT COUNT(*) FROM stock_history' . $where);
        $st->execute($params);
        $pg = paginate((int) $st->fetchColumn(), $pageNo, $perPage);

        $st = $pdo->prepare(
            'SELECT id, commodity, period, incoming_kg, outgoing_kg, milling_in_kg, milling_out_kg, ending_stock_kg, source, updated_by, updated_at
             FROM stock_history' . $where . ' ORDER BY period DESC, commodity LIMIT :lim OFFSET :off'
        );
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v);
        }
        $st->bindValue(':lim', $pg['per'], PDO::PARAM_INT);
        $st->bindValue(':off', $pg['offset'], PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) {
        error_log('[history] ' . $ex->getMessage());
        $loadError = true;
    }
}

$num = function ($v): string {
    return (float) $v == 0 ? '<span class="text-muted">0</span>' : e(number_format((float) $v, 0));
};

require __DIR__ . '/../components/header.php';

render_page_head(
    'Historical Data',
    '<a class="btn btn-sm btn-outline-secondary me-1" href="' . e(page_url('history', ['template' => 1])) . '">Download template</a>'
    . '<button type="button" class="btn btn-sm btn-outline-secondary me-1" data-bs-toggle="modal" data-bs-target="#importModal">Import CSV</button>'
    . '<button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#entryModal" data-mode="add">Add month</button>'
);
render_flash();

if (!$pdo || $loadError) {
    echo '<div class="alert alert-danger py-2" role="alert">The history could not be loaded. Check that MySQL is running, that '
        . 'schema-forecasting.sql has been run, and, if the table already existed, schema-forecasting-update.sql.</div>';
    require __DIR__ . '/../components/footer.php';
    return;
}
?>
    <?php if ($summary): ?>
    <section class="card mb-3" aria-labelledby="cov-h">
        <div class="card-header"><h2 id="cov-h" class="card-heading">Data on file</h2></div>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead>
                <tr><th>Commodity</th><th>From</th><th>To</th><th class="text-end">Months</th><th>Gaps</th><th>Stock check</th></tr>
                </thead>
                <tbody>
                <?php foreach ($summary as $s):
                    $missing = max(0, $s['span'] - $s['months']);
                    $badCount = count($s['bad']); ?>
                    <tr>
                        <td><a href="<?= e(page_url('history', ['commodity' => $s['commodity']])) ?>"><?= e($s['commodity']) ?></a></td>
                        <td><?= e(date('M Y', strtotime($s['first']))) ?></td>
                        <td><?= e(date('M Y', strtotime($s['last']))) ?></td>
                        <td class="text-end"><?= (int) $s['months'] ?></td>
                        <td>
                            <?php if ($missing): ?>
                                <span class="st st-warn"><?= $missing ?> missing</span>
                            <?php else: ?>
                                <span class="st st-ok">None</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($s['checked'] === 0): ?>
                                <span class="text-muted">No consecutive ending stocks to check</span>
                            <?php elseif ($badCount === 0): ?>
                                <span class="st st-ok">All <?= (int) $s['checked'] ?> months add up</span>
                            <?php else: ?>
                                <span class="st st-warn"><?= $badCount ?> of <?= (int) $s['checked'] ?> months do not add up</span>
                                <div class="text-muted small">
                                    e.g. <?= e(implode(', ', array_map(function ($p) {
                                        return date('M Y', strtotime($p));
                                    }, array_slice($s['bad'], 0, 4)))) ?>.
                                    The recorded ending stock differs from last month's plus the movements.
                                </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($ledgerMonths): ?>
    <section class="card mb-3" aria-labelledby="close-h">
        <div class="card-header"><h2 id="close-h" class="card-heading">Close a month from Inventory entries</h2></div>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead>
                <tr><th>Month</th><th class="text-end">Entries</th><th>Commodities</th><th>Status</th><th class="text-end">Action</th></tr>
                </thead>
                <tbody>
                <?php foreach ($ledgerMonths as $m):
                    $all   = $m['closed'] === count($m['commodities']);
                    $none  = $m['closed'] === 0;
                    $label = date('F Y', strtotime($m['ym'] . '-01')); ?>
                    <tr>
                        <td><?= e($label) ?></td>
                        <td class="text-end"><?= (int) $m['entries'] ?></td>
                        <td><?= e(implode(', ', $m['commodities'])) ?></td>
                        <td>
                            <?php if ($all): ?><span class="st st-ok">In monthly records</span>
                            <?php elseif ($none): ?><span class="st st-warn">Not closed</span>
                            <?php else: ?><span class="st st-warn">Partly closed</span><?php endif; ?>
                        </td>
                        <td class="text-end table-actions">
                            <form method="post" class="d-inline"
                                  data-confirm-title="<?= $none ? 'Close month' : 'Close month again' ?>"
                                  data-confirm-message="<?= e($none
                                      ? 'Close ' . $label . ' from inventory entries? The month\'s totals are written to the monthly records, and encoders can no longer add or void entries for it.'
                                      : 'Close ' . $label . ' again from inventory entries? This replaces the figures already on file for that month.') ?>"
                                  data-confirm-button="Close month"<?= $none ? '' : ' data-confirm-danger' ?>>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="close_month">
                                <input type="hidden" name="month" value="<?= e($m['ym']) ?>">
                                <button type="submit" class="btn btn-link btn-sm"><?= $none ? 'Close month' : 'Close again' ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer text-muted small">
            Closing adds up the month's posted entries per commodity (voided entries are left out) and starts month-end stock from the previous month's recorded stock.
            After a month is closed, encoders can no longer add or void entries dated in it; correct it here instead.
        </div>
    </section>
    <?php endif; ?>

    <section class="card" aria-labelledby="hist-h">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <h2 id="hist-h" class="card-heading">Monthly records<?= $fCommodity !== '' ? ': ' . e($fCommodity) : '' ?></h2>
            <div class="d-flex align-items-center gap-3">
                <?php if ($fCommodity !== ''): ?>
                    <a href="<?= e(page_url('history')) ?>" class="small">Show all commodities</a>
                <?php endif; ?>
                <span class="text-muted small">
                    <?= $pg['total'] ? 'Showing ' . (int) $pg['from'] . ' to ' . (int) $pg['to'] . ' of ' . (int) $pg['total'] : 'No records' ?>
                </span>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead>
                <tr>
                    <th>Year</th>
                    <th>Month</th>
                    <th>Commodity</th>
                    <th class="text-end">Incoming (Farmers)</th>
                    <th class="text-end">Outgoing (Consumers)</th>
                    <th class="text-end">Milling In (Raw to Mill)</th>
                    <th class="text-end">Milling Out (Processed)</th>
                    <th class="text-end">Ending Stocks</th>
                    <th>Source</th>
                    <th class="text-end">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="10" class="text-center text-muted py-4">
                        No history yet. Use <strong>Import CSV</strong> to load past records, or <strong>Add month</strong> to enter one.
                    </td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $r): $label = date('F Y', strtotime($r['period'])); ?>
                    <tr>
                        <td><?= e(date('Y', strtotime($r['period']))) ?></td>
                        <td><?= e(date('F', strtotime($r['period']))) ?></td>
                        <td><?= e($r['commodity']) ?></td>
                        <td class="text-end"><?= $num($r['incoming_kg']) ?></td>
                        <td class="text-end"><?= $num($r['outgoing_kg']) ?></td>
                        <td class="text-end"><?= $num($r['milling_in_kg']) ?></td>
                        <td class="text-end"><?= $num($r['milling_out_kg']) ?></td>
                        <td class="text-end"><?= $r['ending_stock_kg'] === null ? '<span class="text-muted">Not given</span>' : e(number_format((float) $r['ending_stock_kg'], 0)) ?></td>
                        <td title="Last changed by <?= e($r['updated_by']) ?> on <?= e(date('M j, Y', strtotime($r['updated_at']))) ?>"><?= e(ucfirst($r['source'])) ?></td>
                        <td class="text-end text-nowrap table-actions">
                            <button type="button" class="btn btn-link btn-sm"
                                    data-bs-toggle="modal" data-bs-target="#entryModal" data-mode="edit"
                                    data-month="<?= e(date('Y-m', strtotime($r['period']))) ?>"
                                    data-commodity="<?= e($r['commodity']) ?>"
                                    data-incoming="<?= e($r['incoming_kg']) ?>"
                                    data-outgoing="<?= e($r['outgoing_kg']) ?>"
                                    data-mill-in="<?= e($r['milling_in_kg']) ?>"
                                    data-mill-out="<?= e($r['milling_out_kg']) ?>"
                                    data-ending="<?= e($r['ending_stock_kg'] ?? '') ?>">Edit</button>
                            <form method="post" class="d-inline"
                                  data-confirm-title="Delete record"
                                  data-confirm-message="<?= e('Delete the ' . $r['commodity'] . ' record for ' . $label . '? The forecast will be recalculated without it.') ?>"
                                  data-confirm-button="Delete" data-confirm-danger>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                <button type="submit" class="btn btn-link btn-sm">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pg['pages'] > 1): ?>
            <div class="card-footer d-flex justify-content-end">
                <?php render_pagination($pg, 'history', ['commodity' => $fCommodity]); ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- Import CSV -->
    <div class="modal fade" id="importModal" tabindex="-1" aria-labelledby="importTitle" aria-hidden="true"<?= $reopen === 'importModal' ? ' data-auto-open' : '' ?>>
        <div class="modal-dialog modal-lg">
            <form method="post" enctype="multipart/form-data" class="modal-content" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="import">
                <div class="modal-header">
                    <h2 class="modal-title" id="importTitle">Import monthly history from CSV</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php if ($importErrors): ?>
                        <div class="alert alert-danger py-2" role="alert">
                            <strong>Nothing was imported.</strong> Fix these and try again:
                            <ul class="mb-0 ps-3">
                                <?php foreach (array_slice($importErrors, 0, 10) as $msg): ?><li><?= e($msg) ?></li><?php endforeach; ?>
                                <?php if (count($importErrors) > 10): ?><li>and <?= count($importErrors) - 10 ?> more.</li><?php endif; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                    <p>
                        Save your sheet as CSV with these columns in the first row:
                        <code>Year</code>, <code>Month</code>, <code>Commodity</code>, <code>Incoming (Farmers)</code>, <code>Outgoing (Consumers)</code>,
                        <code>Milling In (Raw to Mill)</code>, <code>Milling Out (Processed)</code>, <code>Ending Stocks</code>.
                        <a href="<?= e(page_url('history', ['template' => 1])) ?>">Download a template</a>.
                    </p>
                    <ul class="text-muted small ps-3">
                        <li>Month can be a name (January, Jan) or a number. If there is no Year column, Month must be a full date such as 2025-01.</li>
                        <li>Year, Month, Incoming and Outgoing are required. The milling columns and Ending Stocks are optional; an empty cell or "-" counts as 0 (or "not given" for Ending Stocks).</li>
                        <li>A month that already exists is updated with the new figures. If any row has a problem, nothing is imported.</li>
                    </ul>
                    <div class="row g-3">
                        <div class="col-md-5">
                            <label class="form-label" for="i-file">CSV file</label>
                            <input type="file" id="i-file" name="csv" class="form-control" accept=".csv,text/csv" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="i-unit">Amounts in the file are in</label>
                            <select id="i-unit" name="unit" class="form-select">
                                <?php foreach ($units as $key => [$label, $factor]): ?>
                                    <option value="<?= e($key) ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="i-commodity">If a row has no commodity</label>
                            <input type="text" id="i-commodity" name="commodity" class="form-control" maxlength="30" value="Rice" list="commodityList" required>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Import</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Add or edit one month -->
    <div class="modal fade" id="entryModal" tabindex="-1" aria-labelledby="entryTitle" aria-hidden="true"<?= $reopen === 'entryModal' ? ' data-auto-open' : '' ?>>
        <div class="modal-dialog modal-lg">
            <form method="post" class="modal-content" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <div class="modal-header">
                    <h2 class="modal-title" id="entryTitle">Add month</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php if ($entryErrors): ?>
                        <div class="alert alert-danger py-2" role="alert">
                            <ul class="mb-0 ps-3">
                                <?php foreach ($entryErrors as $msg): ?><li><?= e($msg) ?></li><?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="m-month">Month and year</label>
                            <input type="month" id="m-month" name="month" class="form-control" max="<?= e(date('Y-m', strtotime($lastClosed))) ?>" value="<?= e($old['month']) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="m-commodity">Commodity</label>
                            <input type="text" id="m-commodity" name="commodity" class="form-control" maxlength="30" list="commodityList" value="<?= e($old['commodity']) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="m-incoming">Incoming (Farmers), kg</label>
                            <input type="number" id="m-incoming" name="incoming" class="form-control" min="0" step="0.01" value="<?= e($old['incoming']) ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="m-outgoing">Outgoing (Consumers), kg</label>
                            <input type="number" id="m-outgoing" name="outgoing" class="form-control" min="0" step="0.01" value="<?= e($old['outgoing']) ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="m-mill-in">Milling In (Raw to Mill), kg</label>
                            <input type="number" id="m-mill-in" name="mill_in" class="form-control" min="0" step="0.01" value="<?= e($old['mill_in']) ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="m-mill-out">Milling Out (Processed), kg</label>
                            <input type="number" id="m-mill-out" name="mill_out" class="form-control" min="0" step="0.01" value="<?= e($old['mill_out']) ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="m-ending">Ending Stocks, kg (optional)</label>
                            <input type="number" id="m-ending" name="ending" class="form-control" min="0" step="0.01" value="<?= e($old['ending']) ?>">
                            <div class="form-text">Stock on hand at the end of the month. Leave empty if unknown. Empty amounts above count as 0.</div>
                        </div>
                    </div>
                    <datalist id="commodityList">
                        <?php foreach ($commodities as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?>
                    </datalist>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Shared confirmation (delete) -->
    <div class="modal fade" id="confirmModal" tabindex="-1" aria-labelledby="confirmTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title" id="confirmTitle">Confirm</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body"><p id="confirmMessage" class="mb-0"></p></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" id="confirmCancel">Cancel</button>
                    <button type="button" class="btn btn-primary" id="confirmOk">Confirm</button>
                </div>
            </div>
        </div>
    </div>

<?php require __DIR__ . '/../components/footer.php'; ?>