<?php
/**
 * views/pages/inventory.php – inventory entry and ledger
 *
 * Encoders (inventory.entry) record weighings and movements and can void their
 * own entries from today. Management (inventory.view, inventory.void) sees the
 * same ledger read-only and can void any entry in an open month.
 * Rules live in app/services/InventoryService.php. Table: schema-inventory.sql.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_once __DIR__ . '/../../app/services/InventoryService.php';
require_permission('inventory.entry', 'inventory.view');

$pdo         = db();
$pageTitle   = 'Inventory';
$currentPage = 'inventory';
$pageScripts = ['inventory.js'];
$canEnter    = can('inventory.entry');
$canVoidAny  = can('inventory.void');
$me          = current_user();
$types       = InventoryService::TYPES;                                  // everything the ledger holds
$entryTypes  = array_filter($types, function ($t) { return !empty($t['entry']); });   // what an encoder may type in
$perPage     = 25;
$today       = date('Y-m-d');
$oldest      = date('Y-m-d', strtotime('-' . InventoryService::BACKDATE_DAYS . ' days'));
$largeKg     = max(0, (int) setting($pdo, 'large_entry_kg', '100000'));

$entryErrors  = [];
$needsConfirm = false;
$last         = $_SESSION['inv_last'] ?? ['type' => 'receive_farmer'];
$old = [
    'type'      => $last['type'] ?? 'receive_farmer',
    'commodity' => '',
    'date'      => $today,
    'quantity'  => '',
    'sacks'     => '',
    'party'     => '',
    'reference' => '',
    'remarks'   => '',
];

/* ---------- actions (before any output) ---------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        flash_set('danger', 'The database is not available.');
        redirect('inventory');
    }
    if (!csrf_valid()) {
        flash_set('danger', 'The form expired. Reload the page and try again.');
        redirect('inventory');
    }
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'record' && $canEnter) {
            $old = [
                'type'      => (string) ($_POST['type'] ?? ''),
                'commodity' => trim((string) ($_POST['commodity'] ?? '')),
                'date'      => trim((string) ($_POST['date'] ?? '')),
                'quantity'  => trim((string) ($_POST['quantity'] ?? '')),
                'sacks'     => trim((string) ($_POST['sacks'] ?? '')),
                'party'     => trim((string) ($_POST['party'] ?? '')),
                'reference' => trim((string) ($_POST['reference'] ?? '')),
                'remarks'   => trim((string) ($_POST['remarks'] ?? '')),
            ];
            $result = InventoryService::record($pdo, $old + ['confirm_large' => !empty($_POST['confirm_large'])], $me, $largeKg);

            if ($result['ok']) {
                $def = $types[$old['type']];
                audit_log($pdo, 'create',
                    $def['label'] . ': ' . number_format($result['kg'], 2) . ' kg ' . $old['commodity']
                    . ($old['party'] !== '' ? ' (' . mb_substr($old['party'], 0, 40) . ')' : '') . ' [' . $result['txn_no'] . ']',
                    'Inventory');
                $_SESSION['inv_last'] = ['type' => $old['type']];
                flash_set('success', 'Saved ' . $result['txn_no'] . ': ' . number_format($result['kg'], 2) . ' kg of ' . $old['commodity']
                    . ' (' . strtolower($def['label']) . ')' . ($old['party'] !== '' ? ', ' . $old['party'] : '') . '.');
                redirect('inventory');
            }
            $entryErrors  = $result['errors'];
            $needsConfirm = $result['needs_confirm'];

        } elseif ($action === 'void' && ($canEnter || $canVoidAny)) {
            $result = InventoryService::void($pdo, (int) ($_POST['id'] ?? 0), (string) ($_POST['reason'] ?? ''), $me, $canVoidAny);
            if ($result['ok']) {
                audit_log($pdo, 'update', 'Voided ' . $result['txn_no'] . ': ' . mb_substr(trim((string) $_POST['reason']), 0, 120), 'Inventory');
                flash_set('success', $result['txn_no'] . ' was voided.');
            } else {
                flash_set('danger', $result['error']);
            }
            redirect('inventory', array_filter([
                'from' => $_POST['from'] ?? '', 'to' => $_POST['to'] ?? '',
            ]));
        }
    } catch (Throwable $ex) {
        error_log('[inventory] ' . $ex->getMessage());
        $hint = stripos($ex->getMessage(), "doesn't exist") !== false ? ' Run schema-inventory.sql in phpMyAdmin first.' : '';
        flash_set('danger', 'The entry could not be saved. Nothing was changed.' . $hint);
        redirect('inventory');
    }
}

/* ---------- data ---------- */

$d = function (string $key, string $default) {
    $v = trim((string) ($_GET[$key] ?? ''));
    $dt = DateTime::createFromFormat('!Y-m-d', $v);
    return ($dt && $dt->format('Y-m-d') === $v) ? $v : $default;
};
$fFrom   = $d('from', date('Y-m-d', strtotime('-6 days')));
$fTo     = $d('to', $today);
$fType   = isset($types[$_GET['type'] ?? '']) ? (string) $_GET['type'] : '';
$fStatus = in_array($_GET['status'] ?? '', ['posted', 'void'], true) ? (string) $_GET['status'] : '';
$fCom    = trim((string) ($_GET['commodity'] ?? ''));
$fBy     = trim((string) ($_GET['by'] ?? ''));
$fQ      = trim((string) ($_GET['q'] ?? ''));
$pageNo  = max(1, (int) ($_GET['p'] ?? 1));

$stock = $commodities = $todayRows = $rows = $parties = [];
$pg = paginate(0, 1, $perPage);
$loadError = false;

if ($pdo) {
    try {
        $commodities = InventoryService::commodities($pdo);
        $stock       = InventoryService::stockOnHand($pdo);

        $st = $pdo->prepare(
            "SELECT type, COUNT(*) AS n, SUM(quantity_kg) AS kg FROM inventory_transactions
             WHERE txn_date = ? AND status = 'posted' GROUP BY type"
        );
        $st->execute([$today]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $todayRows[$r['type']] = $r;
        }

        foreach (array_keys($types) as $t) {
            $st = $pdo->prepare(
                "SELECT party FROM inventory_transactions WHERE type = ? AND party IS NOT NULL AND party <> ''
                 GROUP BY party ORDER BY MAX(id) DESC LIMIT 40"
            );
            $st->execute([$t]);
            $parties[$t] = $st->fetchAll(PDO::FETCH_COLUMN);
        }

        $where  = ['txn_date >= :from', 'txn_date <= :to'];
        $params = [':from' => $fFrom, ':to' => $fTo];
        if ($fType !== '')   { $where[] = 'type = :type';          $params[':type'] = $fType; }
        if ($fStatus !== '') { $where[] = 'status = :status';      $params[':status'] = $fStatus; }
        if ($fCom !== '')    { $where[] = 'commodity = :com';      $params[':com'] = $fCom; }
        if ($fBy !== '')     { $where[] = 'created_by LIKE :by';   $params[':by'] = like_pattern($fBy); }
        if ($fQ !== '') {
            $where[] = '(party LIKE :q1 OR reference LIKE :q2 OR txn_no LIKE :q3)';
            $params[':q1'] = $params[':q2'] = $params[':q3'] = like_pattern($fQ);
        }
        $whereSql = ' WHERE ' . implode(' AND ', $where);

        $st = $pdo->prepare('SELECT COUNT(*) FROM inventory_transactions' . $whereSql);
        $st->execute($params);
        $pg = paginate((int) $st->fetchColumn(), $pageNo, $perPage);

        $st = $pdo->prepare(
            'SELECT * FROM inventory_transactions' . $whereSql . ' ORDER BY txn_date DESC, id DESC LIMIT :lim OFFSET :off'
        );
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v);
        }
        $st->bindValue(':lim', $pg['per'], PDO::PARAM_INT);
        $st->bindValue(':off', $pg['offset'], PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) {
        error_log('[inventory] ' . $ex->getMessage());
        $loadError = true;
    }
}

$keep = ['from' => $fFrom, 'to' => $fTo, 'type' => $fType, 'status' => $fStatus, 'commodity' => $fCom, 'by' => $fBy, 'q' => $fQ];
if ($old['commodity'] === '' && isset($types[$old['type']])) {
    $old['commodity'] = $types[$old['type']]['commodity'];
}
if (!isset($entryTypes[$old['type']])) {
    $old['type'] = 'receive_farmer';
}

$typeMeta = [];
foreach ($entryTypes as $key => $def) {
    $typeMeta[$key] = ['commodity' => $def['commodity'], 'party' => $def['party']];
}
$footerInline = 'window.INV = ' . json_encode(['parties' => $parties, 'types' => $typeMeta],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';';

require __DIR__ . '/../components/header.php';
render_page_head('Inventory', $canEnter ? '' : '<span class="text-muted">View only</span>');
render_flash();

if (!$pdo || $loadError) {
    echo '<div class="alert alert-danger py-2" role="alert">Inventory could not be loaded. Check that MySQL is running and that '
        . 'schema-inventory.sql has been run in the stock_db database.</div>';
    require __DIR__ . '/../components/footer.php';
    return;
}
?>

    <div class="row g-3 mb-3">
        <?php if ($canEnter): ?>
        <div class="col-lg-5">
            <section class="card h-100" aria-labelledby="entry-h">
                <div class="card-header"><h2 id="entry-h" class="card-heading">New entry</h2></div>
                <form method="post" id="entry-form" class="card-body" novalidate autocomplete="off">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="record">

                    <?php if ($entryErrors): ?>
                        <div class="alert alert-danger py-2" role="alert">
                            <ul class="mb-0 ps-3">
                                <?php foreach ($entryErrors as $msg): ?><li><?= e($msg) ?></li><?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <div class="mb-3">
                        <span class="form-label d-block" id="type-label">What are you recording?</span>
                        <div class="type-picker" role="radiogroup" aria-labelledby="type-label">
                            <?php foreach ($entryTypes as $key => $def): ?>
                                <input type="radio" class="btn-check" name="type" id="type-<?= e($key) ?>" value="<?= e($key) ?>"
                                       <?= $old['type'] === $key ? 'checked' : '' ?>>
                                <label class="btn btn-outline-primary" for="type-<?= e($key) ?>"><?= e($def['label']) ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="quantity">Weight (kg)</label>
                        <input type="text" inputmode="decimal" id="quantity" name="quantity" class="form-control input-xl"
                               value="<?= e($old['quantity']) ?>" placeholder="0.00" required>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label" for="commodity">Commodity</label>
                            <select id="commodity" name="commodity" class="form-select" required>
                                <?php foreach ($commodities as $c): ?>
                                    <option value="<?= e($c) ?>"<?= $old['commodity'] === $c ? ' selected' : '' ?>><?= e($c) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="sacks">Sacks (optional)</label>
                            <input type="text" inputmode="numeric" id="sacks" name="sacks" class="form-control" value="<?= e($old['sacks']) ?>">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="party" id="party-label"><?= e($types[$old['type']]['party']) ?></label>
                        <input type="text" id="party" name="party" class="form-control" maxlength="80" list="partyList" value="<?= e($old['party']) ?>">
                        <datalist id="partyList"></datalist>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label" for="reference">Receipt / reference no.</label>
                            <input type="text" id="reference" name="reference" class="form-control" maxlength="40" value="<?= e($old['reference']) ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="date">Date</label>
                            <input type="date" id="date" name="date" class="form-control" min="<?= e($oldest) ?>" max="<?= e($today) ?>" value="<?= e($old['date']) ?>" required>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="remarks">Remarks (optional)</label>
                        <input type="text" id="remarks" name="remarks" class="form-control" maxlength="255" value="<?= e($old['remarks']) ?>">
                    </div>

                    <?php if ($needsConfirm): ?>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="confirm_large" value="1" id="confirm-large">
                            <label class="form-check-label" for="confirm-large">
                                I have checked the weight and it is correct.
                            </label>
                        </div>
                    <?php endif; ?>

                    <button type="submit" class="btn btn-primary btn-lg w-100" id="save-entry">Save entry</button>
                </form>
            </section>
        </div>
        <?php endif; ?>

        <div class="<?= $canEnter ? 'col-lg-7' : 'col-12' ?>">
            <section class="card mb-3" aria-labelledby="stock-h">
                <div class="card-header"><h2 id="stock-h" class="card-heading">Stock on hand</h2></div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Commodity</th><th class="text-end">On hand (kg)</th><th>Based on</th></tr></thead>
                        <tbody>
                        <?php foreach ($commodities as $c):
                            $s = $stock[$c] ?? ['kg' => 0.0, 'since' => null]; ?>
                            <tr>
                                <td><?= e($c) ?></td>
                                <td class="text-end fw-semibold"><?= e(number_format($s['kg'], 0)) ?></td>
                                <td class="text-muted small">
                                    <?php if ($s['since']): ?>
                                        <?= e(date('F Y', strtotime($s['since'] . '-01'))) ?> closing stock plus entries since
                                    <?php elseif (isset($stock[$c])): ?>
                                        No opening stock on file: entries only
                                    <?php else: ?>
                                        Nothing recorded yet
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="card" aria-labelledby="today-h">
                <div class="card-header"><h2 id="today-h" class="card-heading">Today, <?= e(date('F j')) ?></h2></div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Type</th><th class="text-end">Entries</th><th class="text-end">Total (kg)</th></tr></thead>
                        <tbody>
                        <?php foreach ($types as $key => $def):
                            $t = $todayRows[$key] ?? null; ?>
                            <tr>
                                <td><?= e($def['label']) ?></td>
                                <td class="text-end"><?= $t ? (int) $t['n'] : '<span class="text-muted">0</span>' ?></td>
                                <td class="text-end"><?= $t ? e(number_format((float) $t['kg'], 2)) : '<span class="text-muted">0</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>

    <form method="get" action="<?= e(app_base()) ?>/index.php" class="filter-bar mb-3">
        <input type="hidden" name="page" value="inventory">
        <div class="row g-2 align-items-end">
            <div class="col-6 col-md-2">
                <label class="form-label" for="f-from">From</label>
                <input type="date" id="f-from" name="from" class="form-control form-control-sm" value="<?= e($fFrom) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="f-to">To</label>
                <input type="date" id="f-to" name="to" class="form-control form-control-sm" value="<?= e($fTo) ?>">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label" for="f-type">Type</label>
                <select id="f-type" name="type" class="form-select form-select-sm">
                    <option value="">All types</option>
                    <?php foreach ($types as $key => $def): ?>
                        <option value="<?= e($key) ?>"<?= $fType === $key ? ' selected' : '' ?>><?= e($def['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="f-com">Commodity</label>
                <select id="f-com" name="commodity" class="form-select form-select-sm">
                    <option value="">All</option>
                    <?php foreach ($commodities as $c): ?>
                        <option value="<?= e($c) ?>"<?= $fCom === $c ? ' selected' : '' ?>><?= e($c) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label" for="f-status">Status</label>
                <select id="f-status" name="status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="posted"<?= $fStatus === 'posted' ? ' selected' : '' ?>>Posted</option>
                    <option value="void"<?= $fStatus === 'void' ? ' selected' : '' ?>>Voided</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="f-q">Search name, reference or entry no.</label>
                <input type="search" id="f-q" name="q" class="form-control form-control-sm" value="<?= e($fQ) ?>">
            </div>
            <?php if (!$canEnter): ?>
                <div class="col-6 col-md-3">
                    <label class="form-label" for="f-by">Entered by</label>
                    <input type="text" id="f-by" name="by" class="form-control form-control-sm" value="<?= e($fBy) ?>">
                </div>
            <?php endif; ?>
            <div class="col-12 col-md-auto d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary">Apply filters</button>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e(page_url('inventory')) ?>">Clear</a>
            </div>
        </div>
    </form>

    <section class="card" aria-labelledby="ledger-h">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 id="ledger-h" class="card-heading">Entries</h2>
            <span class="text-muted small">
                <?= $pg['total'] ? 'Showing ' . (int) $pg['from'] . ' to ' . (int) $pg['to'] . ' of ' . (int) $pg['total'] : 'No entries in this range' ?>
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 ledger-table">
                <thead>
                <tr>
                    <th>Entry no.</th>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Commodity</th>
                    <th class="text-end">Weight (kg)</th>
                    <th class="text-end">Sacks</th>
                    <th>Name</th>
                    <th>Reference</th>
                    <th>Entered by</th>
                    <th class="text-end">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="10" class="text-center text-muted py-4">No entries in this range.</td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $r):
                    $void   = $r['status'] === 'void';
                    $def    = $types[$r['type']];
                    $mine   = strcasecmp($r['created_by'], $me) === 0 && substr($r['created_at'], 0, 10) === $today;
                    $showVoid = !$void && ($canVoidAny || ($canEnter && $mine)); ?>
                    <tr<?= $void ? ' class="row-void"' : '' ?>>
                        <td class="text-nowrap"><?= e($r['txn_no']) ?></td>
                        <td class="text-nowrap"><?= e(date('M j, Y', strtotime($r['txn_date']))) ?></td>
                        <td><?= e($def['short']) ?><?= $void ? ' <span class="st st-bad">Void</span>' : '' ?></td>
                        <td><?= e($r['commodity']) ?></td>
                        <td class="text-end"><?= e(number_format((float) $r['quantity_kg'], 2)) ?></td>
                        <td class="text-end"><?= $r['sacks'] === null ? '' : e(number_format((int) $r['sacks'])) ?></td>
                        <td><?= e($r['party'] ?? '') ?></td>
                        <td><?= e($r['reference'] ?? '') ?></td>
                        <td class="text-nowrap" title="Saved <?= e(date('M j, Y g:i A', strtotime($r['created_at']))) ?>"><?= e($r['created_by']) ?></td>
                        <td class="text-end text-nowrap table-actions">
                            <?php if ($void): ?>
                                <span class="text-muted small" title="Voided by <?= e($r['voided_by']) ?>, <?= e(date('M j, g:i A', strtotime($r['voided_at']))) ?>"><?= e($r['void_reason']) ?></span>
                            <?php elseif ($showVoid): ?>
                                <button type="button" class="btn btn-link btn-sm" data-bs-toggle="modal" data-bs-target="#voidModal"
                                        data-id="<?= (int) $r['id'] ?>" data-txn="<?= e($r['txn_no']) ?>"
                                        data-detail="<?= e(number_format((float) $r['quantity_kg'], 2) . ' kg ' . $r['commodity']) ?>">Void</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php if ($r['remarks']): ?>
                        <tr class="remarks-row<?= $void ? ' row-void' : '' ?>"><td></td><td colspan="9" class="text-muted small pt-0">Remarks: <?= e($r['remarks']) ?></td></tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pg['pages'] > 1): ?>
            <div class="card-footer d-flex justify-content-end">
                <?php render_pagination($pg, 'inventory', $keep); ?>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($canEnter || $canVoidAny): ?>
    <!-- Void an entry -->
    <div class="modal fade" id="voidModal" tabindex="-1" aria-labelledby="voidTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="void">
                <input type="hidden" name="id" value="">
                <input type="hidden" name="from" value="<?= e($fFrom) ?>">
                <input type="hidden" name="to" value="<?= e($fTo) ?>">
                <div class="modal-header">
                    <h2 class="modal-title" id="voidTitle">Void entry</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p>Void <strong id="void-txn"></strong> (<span id="void-detail"></span>)? The stock it moved is put back. The entry stays in the list as voided.</p>
                    <label class="form-label" for="void-reason">Reason</label>
                    <input type="text" id="void-reason" name="reason" class="form-control" maxlength="255" required placeholder="For example: typed the wrong weight">
                    <?php if (!$canVoidAny): ?>
                        <div class="form-text">You can void your own entries from today. For older ones, ask Management.</div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger">Void entry</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

<?php require __DIR__ . '/../components/footer.php'; ?>