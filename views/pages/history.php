<?php
/**
 * views/pages/history.php – monthly stock history that the forecast learns from
 *
 * Management loads one row per commodity per month (kg received, kg released,
 * and optionally the stock left at month end) by CSV import or one at a time.
 * Only completed months are accepted, because a part-month would drag the
 * forecast down. Table definition: schema-forecasting.sql.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_permission('history.manage');

$pdo         = db();
$pageTitle   = 'Historical Data';
$currentPage = 'history';
$pageScripts = ['history.js'];
$perPage     = 24;
$maxRows     = 5000;
$lastClosed  = date('Y-m-01', strtotime('first day of last month'));   // newest month that may be added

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
}

if (!function_exists('parse_kg')) {
    /** Plain or comma-grouped number, never negative. Returns null when it is not a valid amount. */
    function parse_kg(string $text): ?float
    {
        $text = str_replace([',', ' '], '', trim($text));
        if ($text === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $text)) {
            return null;
        }
        $value = (float) $text;
        return $value <= 999999999999.99 ? $value : null;
    }
}

/* ---------- CSV template (before any output) ---------- */

if (isset($_GET['template'])) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="stock-history-template.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['month', 'commodity', 'incoming_kg', 'outgoing_kg', 'ending_stock_kg']);
    fputcsv($out, ['2025-01', 'Rice', '650000', '820000', '1630000']);
    fputcsv($out, ['2025-02', 'Rice', '790000', '810000', '1610000']);
    fclose($out);
    exit;
}

/* ---------- form handling (before any output) ---------- */

$importErrors = [];
$entryErrors  = [];
$old          = ['month' => '', 'commodity' => 'Rice', 'incoming' => '', 'outgoing' => '', 'ending' => ''];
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
    $upsert = 'INSERT INTO stock_history (commodity, period, incoming_kg, outgoing_kg, ending_stock_kg, source, updated_by, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
               ON DUPLICATE KEY UPDATE incoming_kg = VALUES(incoming_kg), outgoing_kg = VALUES(outgoing_kg),
                                       ending_stock_kg = VALUES(ending_stock_kg), source = VALUES(source),
                                       updated_by = VALUES(updated_by), updated_at = NOW()';

    try {
        /* ----- CSV import ----- */
        if ($action === 'import') {
            $reopen = 'importModal';
            $defaultCommodity = trim((string) ($_POST['commodity'] ?? ''));
            $file = $_FILES['csv'] ?? null;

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
                    $cols = [];
                    foreach ($header as $i => $name) {
                        $cols[strtolower(trim((string) $name))] = $i;
                    }
                    $aliases = [
                        'month'           => ['month', 'period', 'date'],
                        'commodity'       => ['commodity'],
                        'incoming'        => ['incoming_kg', 'incoming', 'received_kg'],
                        'outgoing'        => ['outgoing_kg', 'outgoing', 'released_kg'],
                        'ending'          => ['ending_stock_kg', 'ending_stock', 'ending'],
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
                    foreach (['month' => 'month', 'incoming' => 'incoming_kg', 'outgoing' => 'outgoing_kg'] as $key => $label) {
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
                        if (count($row) === 1 && trim((string) $row[0]) === '') {
                            continue;   // blank line
                        }
                        if (count($records) >= $maxRows) {
                            $importErrors[] = 'The file has more than ' . $maxRows . ' rows. Split it into smaller files.';
                            break;
                        }

                        $get = function (string $key) use ($row, $col): string {
                            return isset($col[$key], $row[$col[$key]]) ? trim((string) $row[$col[$key]]) : '';
                        };

                        $period    = parse_month($get('month'));
                        $commodity = $get('commodity') !== '' ? $get('commodity') : $defaultCommodity;
                        $in        = parse_kg($get('incoming'));
                        $out       = parse_kg($get('outgoing'));
                        $endText   = $get('ending');
                        $end       = $endText === '' ? null : parse_kg($endText);

                        $problems = [];
                        if ($period === null) {
                            $problems[] = 'month "' . $get('month') . '" is not a valid month (use YYYY-MM, for example 2025-01)';
                        } elseif ($period > $lastClosed) {
                            $problems[] = 'only completed months can be added (the newest allowed is ' . date('F Y', strtotime($lastClosed)) . ')';
                        }
                        if (mb_strlen($commodity) > 30) {
                            $problems[] = 'commodity is longer than 30 characters';
                        }
                        if ($in === null) {
                            $problems[] = 'incoming_kg must be a number of 0 or more';
                        }
                        if ($out === null) {
                            $problems[] = 'outgoing_kg must be a number of 0 or more';
                        }
                        if ($endText !== '' && $end === null) {
                            $problems[] = 'ending_stock_kg must be a number of 0 or more, or left empty';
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
                            $importErrors[] = 'Line ' . $line . ': ' . implode('; ', $problems) . '.';
                        } else {
                            $records[] = [$commodity, $period, $in, $out, $end];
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
                foreach ($records as [$commodity, $period, $in, $out, $end]) {
                    $st->execute([$commodity, $period, $in, $out, $end, 'import', current_user()]);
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
                    'Imported ' . count($records) . ' months of stock history from ' . mb_substr(basename((string) $file['name']), 0, 60) . ' (' . $detail . ')',
                    'Historical Data');
                flash_set('success', 'Imported ' . count($records) . ' months: ' . $detail . '.');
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
                'ending'    => trim((string) ($_POST['ending'] ?? '')),
            ];
            $period = parse_month($old['month']);
            $in     = parse_kg($old['incoming']);
            $out    = parse_kg($old['outgoing']);
            $end    = $old['ending'] === '' ? null : parse_kg($old['ending']);

            if ($period === null) {
                $entryErrors[] = 'Choose a valid month.';
            } elseif ($period > $lastClosed) {
                $entryErrors[] = 'Only completed months can be added (the newest allowed is ' . date('F Y', strtotime($lastClosed)) . ').';
            }
            if ($old['commodity'] === '' || mb_strlen($old['commodity']) > 30) {
                $entryErrors[] = 'Enter the commodity (up to 30 characters).';
            }
            if ($in === null) {
                $entryErrors[] = 'Incoming must be a number of 0 or more.';
            }
            if ($out === null) {
                $entryErrors[] = 'Outgoing must be a number of 0 or more.';
            }
            if ($old['ending'] !== '' && $end === null) {
                $entryErrors[] = 'Ending stock must be a number of 0 or more, or left empty.';
            }

            if (!$entryErrors) {
                $pdo->prepare($upsert)->execute([$old['commodity'], $period, $in, $out, $end, 'manual', current_user()]);
                audit_log($pdo, 'update', 'Saved stock history for ' . $old['commodity'] . ' ' . date('M Y', strtotime($period)), 'Historical Data');
                flash_set('success', 'Saved ' . $old['commodity'] . ' for ' . date('F Y', strtotime($period)) . '.');
                redirect('history');
            }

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
        flash_set('danger', 'The change could not be saved. Nothing was changed. Check that schema-forecasting.sql has been run.');
        redirect('history');
    }
}

/* ---------- data ---------- */

$fCommodity = trim((string) ($_GET['commodity'] ?? ''));
$pageNo     = max(1, (int) ($_GET['p'] ?? 1));
$rows       = [];
$summary    = [];
$commodities = [];
$pg         = paginate(0, 1, $perPage);
$loadError  = false;

if ($pdo) {
    try {
        $summary = $pdo->query(
            'SELECT commodity, MIN(period) AS first_month, MAX(period) AS last_month, COUNT(*) AS months
             FROM stock_history GROUP BY commodity ORDER BY commodity'
        )->fetchAll(PDO::FETCH_ASSOC);
        $commodities = array_column($summary, 'commodity');

        $where = '';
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
            'SELECT id, commodity, period, incoming_kg, outgoing_kg, ending_stock_kg, source, updated_by, updated_at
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

require __DIR__ . '/../components/header.php';

render_page_head(
    'Historical Data',
    '<a class="btn btn-sm btn-outline-secondary me-1" href="' . e(page_url('history', ['template' => 1])) . '">Download template</a>'
    . '<button type="button" class="btn btn-sm btn-outline-secondary me-1" data-bs-toggle="modal" data-bs-target="#importModal">Import CSV</button>'
    . '<button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#entryModal" data-mode="add">Add month</button>'
);
render_flash();

if (!$pdo || $loadError) {
    echo '<div class="alert alert-danger py-2" role="alert">The history could not be loaded. Check that MySQL is running and that '
        . 'schema-forecasting.sql has been run in the stock_db database.</div>';
    require __DIR__ . '/../components/footer.php';
    return;
}
?>

    <div class="alert alert-info py-2 mb-3" role="note">
        The forecast learns from this data. Enter one row per month for the kilograms received and released
        (<?= e(date('F Y', strtotime($lastClosed))) ?> is the newest month that can be added). Five or more years gives the best results; at least two are needed to detect seasons.
    </div>

    <?php if ($summary): ?>
    <section class="card mb-3" aria-labelledby="cov-h">
        <div class="card-header"><h2 id="cov-h" class="card-heading">Data on file</h2></div>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead>
                <tr><th>Commodity</th><th>From</th><th>To</th><th class="text-end">Months on file</th><th>Gaps</th></tr>
                </thead>
                <tbody>
                <?php foreach ($summary as $s):
                    $span    = (int) ((strtotime($s['last_month']) !== false)
                        ? (((int) date('Y', strtotime($s['last_month'])) - (int) date('Y', strtotime($s['first_month']))) * 12
                            + (int) date('n', strtotime($s['last_month'])) - (int) date('n', strtotime($s['first_month'])) + 1)
                        : 0);
                    $missing = max(0, $span - (int) $s['months']); ?>
                    <tr>
                        <td><a href="<?= e(page_url('history', ['commodity' => $s['commodity']])) ?>"><?= e($s['commodity']) ?></a></td>
                        <td><?= e(date('M Y', strtotime($s['first_month']))) ?></td>
                        <td><?= e(date('M Y', strtotime($s['last_month']))) ?></td>
                        <td class="text-end"><?= (int) $s['months'] ?></td>
                        <td>
                            <?php if ($missing): ?>
                                <span class="st st-warn"><?= $missing ?> month<?= $missing > 1 ? 's' : '' ?> missing</span>
                                <span class="text-muted small">(filled by averaging neighbours when forecasting)</span>
                            <?php else: ?>
                                <span class="st st-ok">None</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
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
                    <th>Month</th>
                    <th>Commodity</th>
                    <th class="text-end">Incoming (kg)</th>
                    <th class="text-end">Outgoing (kg)</th>
                    <th class="text-end">Ending stock (kg)</th>
                    <th>Source</th>
                    <th>Last changed</th>
                    <th class="text-end">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="8" class="text-center text-muted py-4">
                        No history yet. Use <strong>Import CSV</strong> to load past records, or <strong>Add month</strong> to enter one.
                    </td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $r): $label = date('F Y', strtotime($r['period'])); ?>
                    <tr>
                        <td class="text-nowrap"><?= e($label) ?></td>
                        <td><?= e($r['commodity']) ?></td>
                        <td class="text-end"><?= e(number_format((float) $r['incoming_kg'], 0)) ?></td>
                        <td class="text-end"><?= e(number_format((float) $r['outgoing_kg'], 0)) ?></td>
                        <td class="text-end"><?= $r['ending_stock_kg'] === null ? '<span class="text-muted">Not given</span>' : e(number_format((float) $r['ending_stock_kg'], 0)) ?></td>
                        <td><?= e(ucfirst($r['source'])) ?></td>
                        <td class="text-nowrap text-muted small"><?= e($r['updated_by']) ?>, <?= e(date('M j, Y', strtotime($r['updated_at']))) ?></td>
                        <td class="text-end text-nowrap table-actions">
                            <button type="button" class="btn btn-link btn-sm"
                                    data-bs-toggle="modal" data-bs-target="#entryModal" data-mode="edit"
                                    data-month="<?= e(date('Y-m', strtotime($r['period']))) ?>"
                                    data-commodity="<?= e($r['commodity']) ?>"
                                    data-incoming="<?= e($r['incoming_kg']) ?>"
                                    data-outgoing="<?= e($r['outgoing_kg']) ?>"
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
                        The first row must name the columns. Required: <code>month</code>, <code>incoming_kg</code>, <code>outgoing_kg</code>.
                        Optional: <code>commodity</code>, <code>ending_stock_kg</code>.
                        Use months like <code>2025-01</code>. <a href="<?= e(page_url('history', ['template' => 1])) ?>">Download a template</a>.
                    </p>
                    <p class="text-muted small">
                        Excel often turns 2025-01 into "Jan-25". That is understood, but if months look wrong, format the month column as Text before typing.
                        A month that already exists is updated with the new figures. If any row has a problem, nothing is imported.
                    </p>
                    <div class="row g-3">
                        <div class="col-md-7">
                            <label class="form-label" for="i-file">CSV file</label>
                            <input type="file" id="i-file" name="csv" class="form-control" accept=".csv,text/csv" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label" for="i-commodity">Commodity for rows without one</label>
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
        <div class="modal-dialog">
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
                        <div class="col-6">
                            <label class="form-label" for="m-month">Month</label>
                            <input type="month" id="m-month" name="month" class="form-control" max="<?= e(date('Y-m', strtotime($lastClosed))) ?>" value="<?= e($old['month']) ?>" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="m-commodity">Commodity</label>
                            <input type="text" id="m-commodity" name="commodity" class="form-control" maxlength="30" list="commodityList" value="<?= e($old['commodity']) ?>" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="m-incoming">Incoming (kg)</label>
                            <input type="number" id="m-incoming" name="incoming" class="form-control" min="0" step="0.01" value="<?= e($old['incoming']) ?>" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="m-outgoing">Outgoing (kg)</label>
                            <input type="number" id="m-outgoing" name="outgoing" class="form-control" min="0" step="0.01" value="<?= e($old['outgoing']) ?>" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="m-ending">Ending stock (kg), optional</label>
                            <input type="number" id="m-ending" name="ending" class="form-control" min="0" step="0.01" value="<?= e($old['ending']) ?>">
                            <div class="form-text">Stock on hand at the end of the month. Leave empty if unknown.</div>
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