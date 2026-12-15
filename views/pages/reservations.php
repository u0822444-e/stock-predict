<?php
/**
 * views/pages/reservations.php – walk-in reservations and queue numbers
 *
 * Front desk staff (reservations.manage) register consumers, choose the type
 * (regular, sack, priority) and print a queue slip. Management
 * (reservations.view) sees the same list read-only, with personal details
 * masked. Rules live in app/services/ReservationService.php.
 * Tables: schema-reservations.sql.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_once __DIR__ . '/../../app/services/InventoryService.php';
require_once __DIR__ . '/../../app/services/ReservationService.php';
require_permission('reservations.manage', 'reservations.view');

$pdo         = db();
$pageTitle   = 'Reservations';
$currentPage = 'reservations';
$pageScripts = ['reservations.js'];
$canManage   = can('reservations.manage');
$me          = current_user();
$cats        = ReservationService::CATEGORIES;
$perPage     = 30;
$today       = date('Y-m-d');

$limits = [
    'kg'      => max(1, (int) setting($pdo, 'purchase_limit_kg', '50')),
    'sacks'   => max(1, (int) setting($pdo, 'sack_limit', '5')),
    'advance' => max(0, (int) setting($pdo, 'reservation_advance_days', '2')),
    'open'    => setting($pdo, 'window_open', '08:00'),
    'close'   => setting($pdo, 'window_close', '17:00'),
];
$maxDate = date('Y-m-d', strtotime('+' . $limits['advance'] . ' days'));

/* ---------- queue slip (standalone page, before any other output) ---------- */

if ($pdo && isset($_GET['ticket'])) {
    try {
        $r = ReservationService::find($pdo, (int) $_GET['ticket']);
    } catch (Throwable $ex) {
        error_log('[reservations] ' . $ex->getMessage());
        $r = null;
    }
    if (!$r) {
        flash_set('danger', 'That reservation was not found.');
        redirect('reservations');
    }
    $autoPrint = !empty($_GET['print']);
    require __DIR__ . '/../components/queue-ticket.php';
    exit;
}

$errors       = [];
$needsConfirm = false;
$old = ['category' => 'regular', 'name' => '', 'contact' => '', 'id_type' => '', 'id_no' => '', 'quantity' => '', 'date' => $today, 'notes' => ''];

/* ---------- actions ---------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        flash_set('danger', 'The database is not available.');
        redirect('reservations');
    }
    if (!csrf_valid()) {
        flash_set('danger', 'The form expired. Reload the page and try again.');
        redirect('reservations');
    }
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'reserve' && $canManage) {
            foreach (array_keys($old) as $k) {
                $old[$k] = trim((string) ($_POST[$k] ?? ''));
            }
            $result = ReservationService::create($pdo, $old + ['confirm_dup' => !empty($_POST['confirm_dup'])], $me, $limits);

            if ($result['ok']) {
                $c = $cats[$old['category']];
                audit_log($pdo, 'create', 'Reserved ' . $result['queue_no'] . ' (' . strtolower($c['label']) . ') for ' . $old['date'], 'Reservations');
                redirect('reservations', ['ticket' => $result['id'], 'print' => 1]);
            }
            $errors       = $result['errors'];
            $needsConfirm = $result['needs_confirm'];

        } elseif ($action === 'cancel' && $canManage) {
            $result = ReservationService::cancel($pdo, (int) ($_POST['id'] ?? 0), (string) ($_POST['reason'] ?? ''), $me);
            if ($result['ok']) {
                audit_log($pdo, 'update', 'Cancelled ' . $result['queue_no'] . ': ' . mb_substr(trim((string) $_POST['reason']), 0, 120), 'Reservations');
                flash_set('success', $result['queue_no'] . ' was cancelled. Its rice is available again.');
            } else {
                flash_set('danger', $result['error']);
            }
            redirect('reservations', array_filter(['date' => $_POST['date'] ?? '']));
        }
    } catch (Throwable $ex) {
        error_log('[reservations] ' . $ex->getMessage());
        $hint = stripos($ex->getMessage(), "doesn't exist") !== false ? ' Run schema-reservations.sql in phpMyAdmin first.' : '';
        flash_set('danger', 'The reservation could not be saved. Nothing was changed.' . $hint);
        redirect('reservations');
    }
}

/* ---------- data ---------- */

$fDate = trim((string) ($_GET['date'] ?? ''));
$dt = DateTime::createFromFormat('!Y-m-d', $fDate);
if (!$dt || $dt->format('Y-m-d') !== $fDate) {
    $fDate = $today;
}
$fCat    = isset($cats[$_GET['category'] ?? '']) ? (string) $_GET['category'] : '';
$fStatus = in_array($_GET['status'] ?? '', ['queued', 'serving', 'released', 'cancelled'], true) ? (string) $_GET['status'] : '';
$fQ      = trim((string) ($_GET['q'] ?? ''));
$pageNo  = max(1, (int) ($_GET['p'] ?? 1));

$av = ['stock' => null, 'committed' => 0.0, 'available' => null];
$board = [];
$rows = [];
$pg = paginate(0, 1, $perPage);
$loadError = false;

if ($pdo) {
    try {
        $av = ReservationService::availability($pdo);

        $st = $pdo->prepare(
            "SELECT category, COUNT(*) AS n, SUM(quantity_kg) AS kg FROM reservations
             WHERE queue_date = ? AND status = 'queued' GROUP BY category"
        );
        $st->execute([$today]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $board[$r['category']] = $r;
        }

        $where  = ['queue_date = :d'];
        $params = [':d' => $fDate];
        if ($fCat !== '')    { $where[] = 'category = :c'; $params[':c'] = $fCat; }
        if ($fStatus !== '') { $where[] = 'status = :s';   $params[':s'] = $fStatus; }
        if ($fQ !== '') {
            $where[] = '(consumer_name LIKE :q1 OR queue_no LIKE :q2 OR contact LIKE :q3)';
            $params[':q1'] = $params[':q2'] = $params[':q3'] = like_pattern($fQ);
        }
        $whereSql = ' WHERE ' . implode(' AND ', $where);

        $st = $pdo->prepare('SELECT COUNT(*) FROM reservations' . $whereSql);
        $st->execute($params);
        $pg = paginate((int) $st->fetchColumn(), $pageNo, $perPage);

        $st = $pdo->prepare('SELECT * FROM reservations' . $whereSql . ' ORDER BY category = \'priority\' DESC, seq, id LIMIT :lim OFFSET :off');
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v);
        }
        $st->bindValue(':lim', $pg['per'], PDO::PARAM_INT);
        $st->bindValue(':off', $pg['offset'], PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) {
        error_log('[reservations] ' . $ex->getMessage());
        $loadError = true;
    }
}

$open = date('H:i') >= $limits['open'] && date('H:i') < $limits['close'];
$keep = ['date' => $fDate, 'category' => $fCat, 'status' => $fStatus, 'q' => $fQ];
if (!isset($cats[$old['category']])) {
    $old['category'] = 'regular';
}

$footerInline = 'window.RES = ' . json_encode([
    'limitKg'    => $limits['kg'],
    'limitSacks' => $limits['sacks'],
    'sackKg'     => ReservationService::SACK_KG,
    'units'      => array_map(function ($c) { return $c['unit']; }, $cats),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';';

$statusLabel = function (array $r) use ($today): array {
    if ($r['status'] === 'queued' && $r['queue_date'] < $today) {
        return ['text-muted', 'Expired'];
    }
    return [
        'queued'    => ['st-info', 'Waiting'],
        'serving'   => ['st-warn', 'Being served'],
        'released'  => ['st-ok', 'Released'],
        'cancelled' => ['text-muted', 'Cancelled'],
    ][$r['status']];
};

require __DIR__ . '/../components/header.php';
render_page_head('Reservations', $canManage ? '' : '<span class="text-muted">View only</span>');
render_flash();

if (!$pdo || $loadError) {
    echo '<div class="alert alert-danger py-2" role="alert">Reservations could not be loaded. Check that MySQL is running and that '
        . 'schema-reservations.sql has been run in the stock_db database.</div>';
    require __DIR__ . '/../components/footer.php';
    return;
}
?>

    <div class="row g-3 mb-3">
        <?php if ($canManage): ?>
        <div class="col-lg-5">
            <section class="card h-100" aria-labelledby="res-h">
                <div class="card-header"><h2 id="res-h" class="card-heading">New reservation</h2></div>
                <form method="post" id="res-form" class="card-body" novalidate autocomplete="off">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="reserve">

                    <?php if ($errors): ?>
                        <div class="alert alert-danger py-2" role="alert">
                            <ul class="mb-0 ps-3">
                                <?php foreach ($errors as $msg): ?><li><?= e($msg) ?></li><?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <div class="mb-3">
                        <span class="form-label d-block" id="cat-label">Type of reservation</span>
                        <div class="type-picker three" role="radiogroup" aria-labelledby="cat-label">
                            <?php foreach ($cats as $key => $c): ?>
                                <input type="radio" class="btn-check" name="category" id="cat-<?= e($key) ?>" value="<?= e($key) ?>"
                                       <?= $old['category'] === $key ? 'checked' : '' ?>>
                                <label class="btn btn-outline-primary" for="cat-<?= e($key) ?>">
                                    <?= e($c['label']) ?><span class="d-block small cat-hint"><?= e($c['hint']) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="name">Consumer's full name</label>
                        <input type="text" id="name" name="name" class="form-control" maxlength="80" value="<?= e($old['name']) ?>" required>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label" for="quantity" id="qty-label">Quantity (kg)</label>
                            <input type="text" inputmode="decimal" id="quantity" name="quantity" class="form-control input-lg-num"
                                   value="<?= e($old['quantity']) ?>" required>
                            <div class="form-text" id="qty-hint"></div>
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="contact">Mobile number (optional)</label>
                            <input type="text" inputmode="tel" id="contact" name="contact" class="form-control" maxlength="20"
                                   value="<?= e($old['contact']) ?>" placeholder="09171234567">
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label" for="id_type">ID to present <span class="text-muted" id="id-req"></span></label>
                            <select id="id_type" name="id_type" class="form-select">
                                <option value="">None</option>
                                <?php foreach (ReservationService::ID_TYPES as $t): ?>
                                    <option value="<?= e($t) ?>"<?= $old['id_type'] === $t ? ' selected' : '' ?>><?= e($t) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="id_no">ID number</label>
                            <input type="text" id="id_no" name="id_no" class="form-control" maxlength="40" value="<?= e($old['id_no']) ?>">
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label" for="date">For date</label>
                            <input type="date" id="date" name="date" class="form-control" min="<?= e($today) ?>" max="<?= e($maxDate) ?>" value="<?= e($old['date']) ?>" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="notes">Notes (optional)</label>
                            <input type="text" id="notes" name="notes" class="form-control" maxlength="255" value="<?= e($old['notes']) ?>">
                        </div>
                    </div>

                    <?php if ($needsConfirm): ?>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="confirm_dup" value="1" id="confirm-dup">
                            <label class="form-check-label" for="confirm-dup">This is a different person with the same name.</label>
                        </div>
                    <?php endif; ?>

                    <button type="submit" class="btn btn-primary btn-lg w-100" id="res-submit">Reserve and print queue slip</button>
                </form>
            </section>
        </div>
        <?php endif; ?>

        <div class="<?= $canManage ? 'col-lg-7' : 'col-12' ?>">
            <section class="card mb-3" aria-labelledby="av-h">
                <div class="card-header"><h2 id="av-h" class="card-heading">Rice available to reserve</h2></div>
                <table class="table table-sm status-table mb-0">
                    <tbody>
                    <tr>
                        <th scope="row">On hand</th>
                        <td><?= $av['stock'] === null ? '<span class="text-muted">Not known. No opening stock is on file, so reservations are not checked against stock.</span>' : e(number_format($av['stock'], 0)) . ' kg' ?></td>
                    </tr>
                    <tr>
                        <th scope="row">Already reserved</th>
                        <td><?= e(number_format($av['committed'], 0)) ?> kg <span class="text-muted">(waiting reservations for today and later)</span></td>
                    </tr>
                    <tr>
                        <th scope="row">Still available</th>
                        <td>
                            <?php if ($av['available'] === null): ?>
                                <span class="text-muted">Not known</span>
                            <?php else: ?>
                                <strong class="<?= $av['available'] <= 0 ? 'st-bad' : '' ?>"><?= e(number_format(max(0, $av['available']), 0)) ?> kg</strong>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Windows</th>
                        <td>
                            <?= e(date('g:i A', strtotime($limits['open']))) ?> to <?= e(date('g:i A', strtotime($limits['close']))) ?>:
                            <span class="st <?= $open ? 'st-ok' : 'st-bad' ?>"><?= $open ? 'open now' : 'closed now' ?></span>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Limits</th>
                        <td><?= (int) $limits['kg'] ?> kg per regular or priority customer, <?= (int) $limits['sacks'] ?> sack<?= $limits['sacks'] == 1 ? '' : 's' ?> per sack reservation;
                            up to <?= (int) $limits['advance'] ?> day<?= $limits['advance'] == 1 ? '' : 's' ?> ahead</td>
                    </tr>
                    </tbody>
                </table>
            </section>

            <section class="card" aria-labelledby="queue-h">
                <div class="card-header"><h2 id="queue-h" class="card-heading">Waiting today, <?= e(date('F j')) ?></h2></div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Line</th><th class="text-end">Waiting</th><th class="text-end">Rice reserved (kg)</th></tr></thead>
                        <tbody>
                        <?php $totalN = 0; $totalKg = 0.0;
                        foreach ($cats as $key => $c):
                            $b = $board[$key] ?? null;
                            $totalN += $b ? (int) $b['n'] : 0;
                            $totalKg += $b ? (float) $b['kg'] : 0; ?>
                            <tr>
                                <td><?= e($c['label']) ?> <span class="text-muted small">(<?= e($c['prefix']) ?>)</span></td>
                                <td class="text-end"><?= $b ? (int) $b['n'] : '<span class="text-muted">0</span>' ?></td>
                                <td class="text-end"><?= $b ? e(number_format((float) $b['kg'], 0)) : '<span class="text-muted">0</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="fw-semibold"><td>Total</td><td class="text-end"><?= (int) $totalN ?></td><td class="text-end"><?= e(number_format($totalKg, 0)) ?></td></tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>

    <form method="get" action="<?= e(app_base()) ?>/index.php" class="filter-bar mb-3">
        <input type="hidden" name="page" value="reservations">
        <div class="row g-2 align-items-end">
            <div class="col-6 col-md-3">
                <label class="form-label" for="f-date">Date</label>
                <input type="date" id="f-date" name="date" class="form-control form-control-sm" value="<?= e($fDate) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="f-cat">Type</label>
                <select id="f-cat" name="category" class="form-select form-select-sm">
                    <option value="">All</option>
                    <?php foreach ($cats as $key => $c): ?>
                        <option value="<?= e($key) ?>"<?= $fCat === $key ? ' selected' : '' ?>><?= e($c['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="f-status">Status</label>
                <select id="f-status" name="status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="queued"<?= $fStatus === 'queued' ? ' selected' : '' ?>>Waiting</option>
                    <option value="serving"<?= $fStatus === 'serving' ? ' selected' : '' ?>>Being served</option>
                    <option value="released"<?= $fStatus === 'released' ? ' selected' : '' ?>>Released</option>
                    <option value="cancelled"<?= $fStatus === 'cancelled' ? ' selected' : '' ?>>Cancelled</option>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label" for="f-q">Search name, number or mobile</label>
                <input type="search" id="f-q" name="q" class="form-control form-control-sm" value="<?= e($fQ) ?>">
            </div>
            <div class="col-12 col-md-auto d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary">Apply filters</button>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e(page_url('reservations')) ?>">Today</a>
            </div>
        </div>
    </form>

    <section class="card" aria-labelledby="list-h">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 id="list-h" class="card-heading">Reservations for <?= e(date('F j, Y', strtotime($fDate))) ?></h2>
            <span class="text-muted small">
                <?= $pg['total'] ? 'Showing ' . (int) $pg['from'] . ' to ' . (int) $pg['to'] . ' of ' . (int) $pg['total'] : 'No reservations' ?>
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 ledger-table">
                <thead>
                <tr>
                    <th>Queue no.</th>
                    <th>Type</th>
                    <th>Name</th>
                    <th class="text-end">Quantity</th>
                    <th>Mobile</th>
                    <th>ID</th>
                    <th>Status</th>
                    <th>Entered by</th>
                    <th class="text-end">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="9" class="text-center text-muted py-4">No reservations for this date.</td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $r):
                    [$stClass, $stText] = $statusLabel($r);
                    $cancelled = $r['status'] === 'cancelled'; ?>
                    <tr<?= $cancelled ? ' class="row-void"' : '' ?>>
                        <td class="text-nowrap fw-semibold"><?= e($r['queue_no']) ?></td>
                        <td><?= e($cats[$r['category']]['label']) ?></td>
                        <td><?= e($r['consumer_name']) ?></td>
                        <td class="text-end text-nowrap">
                            <?php if ($r['sacks'] !== null): ?>
                                <?= (int) $r['sacks'] ?> sack<?= (int) $r['sacks'] === 1 ? '' : 's' ?> <span class="text-muted small">(<?= e(number_format((float) $r['quantity_kg'], 0)) ?> kg)</span>
                            <?php else: ?>
                                <?= e(rtrim(rtrim(number_format((float) $r['quantity_kg'], 2), '0'), '.')) ?> kg
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap"><?= $canManage ? e($r['contact'] ?? '') : e(ReservationService::mask($r['contact'])) ?></td>
                        <td class="text-nowrap small">
                            <?php if ($r['id_type']): ?>
                                <?= e($r['id_type']) ?><br><span class="text-muted"><?= $canManage ? e($r['id_no']) : e(ReservationService::mask($r['id_no'])) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="st <?= e($stClass) ?>"><?= e($stText) ?></span>
                            <?php if ($cancelled && $r['cancel_reason']): ?>
                                <div class="text-muted small" title="Cancelled by <?= e($r['cancelled_by']) ?>"><?= e($r['cancel_reason']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap" title="Saved <?= e(date('M j, Y g:i A', strtotime($r['created_at']))) ?>"><?= e($r['created_by']) ?></td>
                        <td class="text-end text-nowrap table-actions">
                            <?php if ($canManage && !$cancelled): ?>
                                <a class="btn btn-link btn-sm" href="<?= e(page_url('reservations', ['ticket' => $r['id'], 'print' => 1])) ?>" target="_blank" rel="noopener">Print slip</a>
                            <?php endif; ?>
                            <?php if ($canManage && $r['status'] === 'queued' && $r['queue_date'] >= $today): ?>
                                <button type="button" class="btn btn-link btn-sm" data-bs-toggle="modal" data-bs-target="#cancelModal"
                                        data-id="<?= (int) $r['id'] ?>" data-queue="<?= e($r['queue_no']) ?>">Cancel</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pg['pages'] > 1): ?>
            <div class="card-footer d-flex justify-content-end">
                <?php render_pagination($pg, 'reservations', $keep); ?>
            </div>
        <?php endif; ?>
        <?php if (!$canManage): ?>
            <div class="card-footer text-muted small">Mobile numbers and ID numbers are masked in this view.</div>
        <?php endif; ?>
    </section>

    <?php if ($canManage): ?>
    <!-- Cancel a reservation -->
    <div class="modal fade" id="cancelModal" tabindex="-1" aria-labelledby="cancelTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="cancel">
                <input type="hidden" name="id" value="">
                <input type="hidden" name="date" value="<?= e($fDate) ?>">
                <div class="modal-header">
                    <h2 class="modal-title" id="cancelTitle">Cancel reservation</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p>Cancel <strong id="cancel-queue"></strong>? Its place in line is released and the rice it held becomes available again.</p>
                    <label class="form-label" for="cancel-reason">Reason</label>
                    <input type="text" id="cancel-reason" name="reason" class="form-control" maxlength="255" required placeholder="For example: consumer will not come">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep it</button>
                    <button type="submit" class="btn btn-danger">Cancel reservation</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

<?php require __DIR__ . '/../components/footer.php'; ?>