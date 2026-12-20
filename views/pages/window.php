<?php
/**
 * views/pages/window.php – queueing and release at the service windows
 *
 * Window staff (queue.release) pick their window, call the next number, check
 * the coupon the consumer shows, and release the rice, which takes it out of
 * stock. Management (queue.view) sees every window read-only.
 * Rules live in app/services/QueueService.php. Needs schema-window-update.sql.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_once __DIR__ . '/../../app/services/InventoryService.php';
require_once __DIR__ . '/../../app/services/ReservationService.php';
require_once __DIR__ . '/../../app/services/QueueService.php';
require_permission('queue.release', 'queue.view');

$pdo         = db();
$pageTitle   = 'Window';
$currentPage = 'window';
$pageScripts = ['window.js'];
$canWork     = can('queue.release');
$me          = current_user();
$cats        = ReservationService::CATEGORIES;
$windowCount = min(20, max(1, (int) setting($pdo, 'window_count', '2')));

$myWindow = (int) ($_SESSION['window_no'] ?? 0);
if ($myWindow < 1 || $myWindow > $windowCount) {
    $myWindow = 0;
}
$lines = $_SESSION['window_lines'] ?? array_keys($cats);
$lines = array_values(array_intersect(array_keys($cats), (array) $lines)) ?: array_keys($cats);

/* ---------- actions (before any output) ---------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        flash_set('danger', 'The database is not available.');
        redirect('window');
    }
    if (!csrf_valid() || !$canWork) {
        flash_set('danger', $canWork ? 'The form expired. Reload the page and try again.' : 'You do not have permission to do that.');
        redirect('window');
    }
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'choose_window') {
            $w = (int) ($_POST['window'] ?? 0);
            if ($w < 1 || $w > $windowCount) {
                flash_set('danger', 'Choose a window from the list.');
            } elseif ($myWindow && $w !== $myWindow && QueueService::serving($pdo, $myWindow)) {
                flash_set('danger', 'Finish or return the number you are serving at Window ' . $myWindow . ' before changing windows.');
            } else {
                $_SESSION['window_no'] = $w;
                audit_log($pdo, 'other', 'Started at Window ' . $w, 'Queueing');
            }

        } elseif ($action === 'set_lines') {
            $chosen = array_values(array_intersect(array_keys($cats), (array) ($_POST['lines'] ?? [])));
            if (!$chosen) {
                flash_set('danger', 'Pick at least one line for this window to serve.');
            } else {
                $_SESSION['window_lines'] = $chosen;
                flash_set('success', 'This window now serves: ' . implode(', ', array_map(function ($k) use ($cats) {
                    return $cats[$k]['label'];
                }, $chosen)) . '.');
            }

        } elseif (!$myWindow) {
            flash_set('danger', 'Choose your window first.');

        } elseif ($action === 'call_next' || $action === 'call_number') {
            $r = $action === 'call_next'
                ? QueueService::callNext($pdo, $myWindow, $lines, $me)
                : QueueService::callNumber($pdo, $myWindow, (string) ($_POST['q'] ?? ''), $me);
            if ($r['ok']) {
                audit_log($pdo, 'update', 'Called ' . $r['queue_no'] . ' at Window ' . $myWindow, 'Queueing');
            } else {
                flash_set('danger', $r['error']);
            }

        } elseif ($action === 'release') {
            $id = (int) ($_POST['id'] ?? 0);
            $r = QueueService::release($pdo, $id, $myWindow, (string) ($_POST['coupon'] ?? ''), (string) ($_POST['quantity'] ?? ''), $me);
            if ($r['ok']) {
                audit_log($pdo, 'update',
                    'Released ' . $r['queue_no'] . ': ' . rtrim(rtrim(number_format($r['kg'], 2), '0'), '.') . ' kg Rice at Window ' . $myWindow . ' [' . $r['txn_no'] . ']',
                    'Queueing');
                flash_set('success', 'Released ' . $r['queue_no'] . ': ' . rtrim(rtrim(number_format($r['kg'], 2), '0'), '.') . ' kg. Stock entry ' . $r['txn_no'] . '.');
            } else {
                if (!empty($r['mismatch'])) {
                    audit_log($pdo, 'other', 'Coupon did not match ' . $r['queue_no'] . ' at Window ' . $myWindow, 'Queueing', 'failed');
                }
                flash_set('danger', $r['error']);
            }

        } elseif ($action === 'recall') {
            $r = QueueService::recall($pdo, (int) ($_POST['id'] ?? 0), $myWindow);
            if ($r['ok']) {
                audit_log($pdo, 'update', 'Called ' . $r['queue_no'] . ' again at Window ' . $myWindow, 'Queueing');
                flash_set('info', 'Calling ' . $r['queue_no'] . ' again on the display.');
            } else {
                flash_set('danger', $r['error']);
            }

        } elseif ($action === 'skip') {
            $r = QueueService::skip($pdo, (int) ($_POST['id'] ?? 0), $myWindow);
            if ($r['ok']) {
                audit_log($pdo, 'update', 'Skipped ' . $r['queue_no'] . ' at Window ' . $myWindow . ' (' . $r['skips'] . ')', 'Queueing');
                flash_set('info', $r['queue_no'] . ' went back in line.');
            } else {
                flash_set('danger', $r['error']);
            }

        } elseif ($action === 'no_show') {
            $r = QueueService::noShow($pdo, (int) ($_POST['id'] ?? 0), $myWindow, $me);
            if ($r['ok']) {
                audit_log($pdo, 'update', 'No-show: cancelled ' . $r['queue_no'] . ' at Window ' . $myWindow, 'Queueing');
                flash_set('info', $r['queue_no'] . ' was cancelled as a no-show. Its rice and coupon are free again.');
            } else {
                flash_set('danger', $r['error']);
            }
        }
    } catch (Throwable $ex) {
        error_log('[window] ' . $ex->getMessage());
        flash_set('danger', 'That could not be completed. Nothing was changed.');
    }
    redirect('window');
}

/* ---------- data ---------- */

$serving = null;
$waiting = $overview = [];
$released = ['rows' => [], 'totals' => []];
$allTotals = [];
$stockKg = null;
$counts = [];
$loadError = false;

if ($pdo) {
    try {
        $pdo->query('SELECT window_no, called_at, skips, released_kg, release_txn FROM reservations LIMIT 1');   // fails clearly if the update has not been run

        $serving  = $myWindow ? QueueService::serving($pdo, $myWindow) : null;
        $waiting  = QueueService::waiting($pdo, $canWork ? $lines : array_keys($cats), 25);
        $overview = QueueService::overview($pdo, $windowCount);
        $released = QueueService::releasedToday($pdo, $canWork ? ($myWindow ?: null) : null, 15);
        $allTotals = QueueService::releasedToday($pdo, null, 0)['totals'];

        $st = $pdo->prepare("SELECT category, COUNT(*) FROM reservations WHERE queue_date = ? AND status = 'queued' GROUP BY category");
        $st->execute([date('Y-m-d')]);
        $counts = $st->fetchAll(PDO::FETCH_KEY_PAIR);

        $all = InventoryService::stockOnHand($pdo);
        $stockKg = isset($all[ReservationService::COMMODITY]) ? $all[ReservationService::COMMODITY]['kg'] : null;
    } catch (Throwable $ex) {
        error_log('[window] ' . $ex->getMessage());
        $loadError = true;
    }
}

$mins = function (?string $ts): int {
    return $ts ? max(0, (int) floor((time() - strtotime($ts)) / 60)) : 0;
};
$kgText = function ($v): string {
    return rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
};
$qtyText = function (array $r) use ($kgText): string {
    return $r['sacks'] !== null
        ? (int) $r['sacks'] . ' sack' . ((int) $r['sacks'] === 1 ? '' : 's') . ' (' . $kgText($r['quantity_kg']) . ' kg)'
        : $kgText($r['quantity_kg']) . ' kg';
};

require __DIR__ . '/../components/header.php';
render_page_head('Window', $canWork ? '' : '<span class="text-muted">View only</span>');
render_flash();

if (!$pdo || $loadError) {
    echo '<div class="alert alert-danger py-2" role="alert">The window page could not be loaded. Check that MySQL is running, that schema-reservations.sql '
        . 'and schema-inventory.sql have been run, and that you ran <strong>schema-window-update.sql</strong> in phpMyAdmin.</div>';
    require __DIR__ . '/../components/footer.php';
    return;
}
?>

    <?php if ($canWork && !$myWindow): ?>
        <section class="card mb-3" style="max-width: 36rem;" aria-labelledby="pick-h">
            <div class="card-header"><h2 id="pick-h" class="card-heading">Which window are you at?</h2></div>
            <form method="post" class="card-body">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="choose_window">
                <div class="window-picker">
                    <?php for ($w = 1; $w <= $windowCount; $w++): ?>
                        <button type="submit" name="window" value="<?= $w ?>" class="btn btn-outline-primary btn-lg">Window <?= $w ?></button>
                    <?php endfor; ?>
                </div>
            </form>
        </section>
    <?php endif; ?>

    <?php if ($canWork && $myWindow): ?>
        <div class="filter-bar mb-3">
            <div class="d-flex flex-wrap align-items-center gap-3">
                <div><strong>Window <?= (int) $myWindow ?></strong>
                    <?php if ($windowCount > 1): ?>
                        <form method="post" class="d-inline ms-2">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="choose_window">
                            <span class="small text-muted">Change to</span>
                            <?php for ($w = 1; $w <= $windowCount; $w++): if ($w === $myWindow) { continue; } ?>
                                <button type="submit" name="window" value="<?= $w ?>" class="btn btn-link btn-sm p-0 ms-1">Window <?= $w ?></button>
                            <?php endfor; ?>
                        </form>
                    <?php endif; ?>
                </div>
                <form method="post" class="d-flex flex-wrap align-items-center gap-3 ms-md-auto">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="set_lines">
                    <span class="small text-muted">Lines this window serves:</span>
                    <?php foreach ($cats as $key => $c): ?>
                        <div class="form-check form-check-inline m-0">
                            <input class="form-check-input" type="checkbox" name="lines[]" value="<?= e($key) ?>" id="line-<?= e($key) ?>"<?= in_array($key, $lines, true) ? ' checked' : '' ?>>
                            <label class="form-check-label" for="line-<?= e($key) ?>"><?= e($c['label']) ?></label>
                        </div>
                    <?php endforeach; ?>
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Apply</button>
                </form>
            </div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-lg-7">
                <section class="card h-100" aria-labelledby="now-h">
                    <div class="card-header"><h2 id="now-h" class="card-heading">Now serving at Window <?= (int) $myWindow ?></h2></div>

                    <?php if ($serving): ?>
                        <div class="card-body">
                            <div class="now-number"><?= e($serving['queue_no']) ?></div>
                            <div class="text-center mb-3">
                                <span class="st st-info"><?= e($cats[$serving['category']]['label']) ?> line</span>
                                <span class="text-muted">, reserved <strong class="text-body"><?= e($qtyText($serving)) ?></strong> of <?= e($serving['commodity']) ?>,
                                called <?= $mins($serving['called_at']) ?> min ago<?= (int) $serving['skips'] ? ', skipped ' . (int) $serving['skips'] . ' time' . ((int) $serving['skips'] === 1 ? '' : 's') : '' ?></span>
                            </div>

                            <form method="post" id="release-form" novalidate autocomplete="off">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="release">
                                <input type="hidden" name="id" value="<?= (int) $serving['id'] ?>">
                                <div class="row g-2 mb-3">
                                    <div class="col-md-7">
                                        <label class="form-label" for="coupon">Coupon number on the consumer's coupon</label>
                                        <input type="text" id="coupon" name="coupon" class="form-control coupon-input" maxlength="40"
                                               placeholder="Type it to confirm" autocapitalize="characters" spellcheck="false" required
                                               <?= $serving['coupon_key'] === '' ? 'disabled' : '' ?>>
                                        <?php if ($serving['coupon_key'] === ''): ?>
                                            <div class="form-text">This is an earlier entry with no coupon number on file, so there is nothing to match.</div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="col-md-5">
                                        <label class="form-label" for="quantity"><?= $serving['category'] === 'sack' ? 'Sacks handed over' : 'Kg handed over' ?></label>
                                        <input type="text" id="quantity" name="quantity" class="form-control input-lg-num"
                                               inputmode="<?= $serving['category'] === 'sack' ? 'numeric' : 'decimal' ?>"
                                               value="<?= e($serving['sacks'] !== null ? (string) (int) $serving['sacks'] : $kgText($serving['quantity_kg'])) ?>" required>
                                        <div class="form-text">Not more than reserved.</div>
                                    </div>
                                </div>
                                <button type="submit" class="btn btn-primary btn-lg w-100" id="release-btn">Release rice and deduct from stock</button>
                            </form>

                            <form method="post" class="mt-3">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="recall">
                                <input type="hidden" name="id" value="<?= (int) $serving['id'] ?>">
                                <button type="submit" class="btn btn-outline-primary w-100">Call again (announce on the display)</button>
                            </form>

                            <div class="d-flex gap-2 mt-2">
                                <form method="post" class="flex-fill" data-confirm-title="Skip this number"
                                      data-confirm-message="<?= e($serving['queue_no'] . ' goes back in line, behind numbers that have not been called yet.') ?>" data-confirm-button="Skip">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="skip">
                                    <input type="hidden" name="id" value="<?= (int) $serving['id'] ?>">
                                    <button type="submit" class="btn btn-outline-secondary w-100"<?= (int) $serving['skips'] >= QueueService::MAX_SKIPS ? ' disabled title="Already skipped the most times. Use no-show."' : '' ?>>
                                        Not here: back to line
                                    </button>
                                </form>
                                <form method="post" class="flex-fill" data-confirm-title="Mark as no-show"
                                      data-confirm-message="<?= e($serving['queue_no'] . ' is cancelled. Its rice and its coupon become available again, and the consumer must go back to the front desk.') ?>"
                                      data-confirm-button="Mark no-show" data-confirm-danger>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="no_show">
                                    <input type="hidden" name="id" value="<?= (int) $serving['id'] ?>">
                                    <button type="submit" class="btn btn-outline-danger w-100">No-show: cancel</button>
                                </form>
                            </div>
                        </div>

                    <?php else: ?>
                        <div class="card-body">
                            <form method="post">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="call_next">
                                <button type="submit" class="btn btn-primary btn-lg w-100 call-next" id="call-next"<?= $waiting ? '' : ' disabled' ?>>
                                    <?php if ($waiting): ?>Call next: <strong><?= e($waiting[0]['queue_no']) ?></strong><?php else: ?>Nobody is waiting<?php endif; ?>
                                </button>
                            </form>
                            <p class="text-muted small mt-2 mb-3">Priority line first, then everyone else in the order they reserved.</p>

                            <form method="post" class="row g-2 align-items-end">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="call_number">
                                <div class="col">
                                    <label class="form-label" for="call-q">Serve a particular number</label>
                                    <input type="text" id="call-q" name="q" class="form-control form-control-sm" placeholder="Queue number (R-003) or coupon number" autocomplete="off">
                                </div>
                                <div class="col-auto"><button type="submit" class="btn btn-sm btn-outline-secondary">Call</button></div>
                            </form>
                        </div>
                    <?php endif; ?>
                </section>
            </div>

            <div class="col-lg-5">
                <?php require __DIR__ . '/../components/window-side.php'; ?>
            </div>
        </div>
    <?php elseif (!$canWork): ?>
        <div class="row g-3 mb-3">
            <div class="col-12"><?php require __DIR__ . '/../components/window-side.php'; ?></div>
        </div>
    <?php endif; ?>

    <?php if ($canWork ? $myWindow : true): ?>
    <div class="row g-3">
        <div class="col-lg-7">
            <section class="card" aria-labelledby="wait-h">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 id="wait-h" class="card-heading">Waiting<?= $canWork ? ' in your lines' : '' ?>, in calling order</h2>
                    <span class="text-muted small">
                        <?php foreach ($cats as $key => $c): ?><?= e($c['label']) ?> <?= (int) ($counts[$key] ?? 0) ?><?= $key !== array_key_last($cats) ? ', ' : '' ?><?php endforeach; ?>
                    </span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>#</th><th>Queue no.</th><th>Line</th><th class="text-end">Quantity</th><th class="text-end">Waiting</th><th></th></tr></thead>
                        <tbody>
                        <?php if (!$waiting): ?>
                            <tr><td colspan="6" class="text-center text-muted py-4">Nobody is waiting.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($waiting as $i => $r): ?>
                            <tr>
                                <td class="text-muted"><?= $i + 1 ?></td>
                                <td class="fw-semibold"><?= e($r['queue_no']) ?></td>
                                <td><?= e($cats[$r['category']]['label']) ?></td>
                                <td class="text-end text-nowrap"><?= e($qtyText($r)) ?></td>
                                <td class="text-end"><?= $mins($r['created_at']) ?> min</td>
                                <td class="small text-muted"><?= (int) $r['skips'] ? 'skipped ' . (int) $r['skips'] . '×' : '' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <div class="col-lg-5">
            <section class="card" aria-labelledby="done-h">
                <div class="card-header"><h2 id="done-h" class="card-heading">Released today<?= $canWork ? ' at Window ' . (int) $myWindow : '' ?></h2></div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Time</th><th>Queue no.</th><?php if (!$canWork): ?><th>Window</th><?php endif; ?><th class="text-end">Kg</th><th>Entry</th></tr></thead>
                        <tbody>
                        <?php if (!$released['rows']): ?>
                            <tr><td colspan="5" class="text-center text-muted py-4">Nothing released yet today.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($released['rows'] as $r): ?>
                            <tr>
                                <td class="text-nowrap"><?= e(date('g:i A', strtotime($r['released_at']))) ?></td>
                                <td class="fw-semibold"><?= e($r['queue_no']) ?></td>
                                <?php if (!$canWork): ?><td><?= (int) $r['window_no'] ?></td><?php endif; ?>
                                <td class="text-end"><?= e($kgText($r['released_kg'])) ?></td>
                                <td class="text-muted small"><?= e($r['release_txn']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
    <?php endif; ?>

    <!-- Confirmation (skip, no-show) -->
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