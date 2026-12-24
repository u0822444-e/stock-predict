<?php
/**
 * views/pages/coupons.php – coupon batches (generate, print, void)
 *
 * Management and the IT administrator (coupons.manage) generate batches of coupons with the prefix
 * set in Settings, print them, and void a coupon that was lost or misprinted.
 * Rules live in app/services/CouponService.php. Tables: schema-coupons.sql.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_once __DIR__ . '/../../app/services/CouponService.php';
require_permission('coupons.manage');

$pdo         = db();
$pageTitle   = 'Coupons';
$currentPage = 'coupons';
$pageScripts = ['coupons.js'];
$perPage     = 50;
$me          = current_user();
$prefix      = CouponService::prefix($pdo);

/* ---------- print sheet (standalone page, before any other output) ---------- */

if ($pdo && isset($_GET['print'])) {
    try {
        $batch = CouponService::batch($pdo, (int) $_GET['print']);
        $from  = ($_GET['from'] ?? '') !== '' ? max(1, (int) $_GET['from']) : null;
        $to    = ($_GET['to'] ?? '') !== '' ? max(1, (int) $_GET['to']) : null;
        $coupons = $batch ? CouponService::forPrint($pdo, (int) $batch['id'], $from, $to) : [];
    } catch (Throwable $ex) {
        error_log('[coupons] ' . $ex->getMessage());
        $batch = null;
        $coupons = [];
    }
    if (!$batch || !$coupons) {
        flash_set('danger', !$batch ? 'That batch was not found.' : 'There are no coupons to print in that range.');
        redirect('coupons', $batch ? ['batch' => $batch['id']] : []);
    }
    CouponService::markPrinted($pdo, (int) $batch['id'], $me);
    $batch['print_count'] = (int) $batch['print_count'] + 1;
    $rangeText = ($from !== null || $to !== null)
        ? 'numbers ' . ($from ?? $batch['first_seq']) . ' to ' . ($to ?? $batch['last_seq'])
        : '';
    audit_log($pdo, 'other',
        'Opened the print sheet for coupon batch #' . (int) $batch['id'] . ' (' . count($coupons) . ' coupons' . ($rangeText !== '' ? ', ' . $rangeText : '') . ')',
        'Coupons');
    require __DIR__ . '/../components/coupon-sheet.php';
    exit;
}

/* ---------- actions ---------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        flash_set('danger', 'The database is not available.');
        redirect('coupons');
    }
    if (!csrf_valid()) {
        flash_set('danger', 'The form expired. Reload the page and try again.');
        redirect('coupons');
    }
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'generate') {
            $r = CouponService::generate($pdo, (int) ($_POST['quantity'] ?? 0), (string) ($_POST['label'] ?? ''), $me);
            if ($r['ok']) {
                audit_log($pdo, 'create',
                    'Generated coupon batch #' . $r['batch_id'] . ': ' . $r['quantity'] . ' coupons, ' . CouponService::format($r['prefix'], $r['first'], '****') . ' to ' . CouponService::format($r['prefix'], $r['last'], '****'),
                    'Coupons');
                flash_set('success', 'Generated ' . number_format($r['quantity']) . ' coupons (' . $r['prefix'] . '-' . str_pad((string) $r['first'], 6, '0', STR_PAD_LEFT)
                    . ' to ' . $r['prefix'] . '-' . str_pad((string) $r['last'], 6, '0', STR_PAD_LEFT) . '). Print them from this page.');
                redirect('coupons', ['batch' => $r['batch_id']]);
            }
            flash_set('danger', $r['error']);
            redirect('coupons');

        } elseif ($action === 'void') {
            $r = CouponService::void($pdo, (int) ($_POST['id'] ?? 0), (string) ($_POST['reason'] ?? ''), $me);
            if ($r['ok']) {
                audit_log($pdo, 'update', 'Voided coupon ' . $r['coupon_no'] . ': ' . mb_substr(trim((string) $_POST['reason']), 0, 120), 'Coupons');
                flash_set('success', $r['coupon_no'] . ' was voided. It can no longer be reserved.');
            } else {
                flash_set('danger', $r['error']);
            }
            redirect('coupons', array_filter(['batch' => (int) ($_POST['batch'] ?? 0)]));
        }
    } catch (Throwable $ex) {
        error_log('[coupons] ' . $ex->getMessage());
        flash_set('danger', 'That could not be completed. Nothing was changed. Check that schema-coupons.sql has been run.');
        redirect('coupons');
    }
}

/* ---------- data ---------- */

$batchId = (int) ($_GET['batch'] ?? 0);
$filter  = in_array($_GET['show'] ?? '', ['unused', 'used', 'void'], true) ? (string) $_GET['show'] : '';
$pageNo  = max(1, (int) ($_GET['p'] ?? 1));
$batches = [];
$batch   = null;
$list    = ['total' => 0, 'rows' => []];
$pg      = paginate(0, 1, $perPage);
$lastSeq = 0;
$loadError = false;

if ($pdo) {
    try {
        $batches = CouponService::batches($pdo);
        $st = $pdo->prepare('SELECT last_seq FROM coupon_counters WHERE prefix = ?');
        $st->execute([$prefix]);
        $lastSeq = (int) $st->fetchColumn();

        if ($batchId) {
            $batch = CouponService::batch($pdo, $batchId);
            if ($batch) {
                $count = CouponService::coupons($pdo, $batchId, 0, 1, $filter)['total'];
                $pg    = paginate($count, $pageNo, $perPage);
                $list  = CouponService::coupons($pdo, $batchId, $pg['offset'], $perPage, $filter);
            }
        }
    } catch (Throwable $ex) {
        error_log('[coupons] ' . $ex->getMessage());
        $loadError = true;
    }
}

$fmt = function (string $p, int $n): string {
    return $p . '-' . str_pad((string) $n, 6, '0', STR_PAD_LEFT);
};

require __DIR__ . '/../components/header.php';
render_page_head('Coupons', $batch ? '<a href="' . e(page_url('coupons')) . '">All batches</a>' : '');
render_flash();

if (!$pdo || $loadError) {
    echo '<div class="alert alert-danger py-2" role="alert">Coupons could not be loaded. Check that MySQL is running and that '
        . '<strong>schema-coupons.sql</strong> has been run in the stock_db database.</div>';
    require __DIR__ . '/../components/footer.php';
    return;
}
?>

<?php if (!$batch): ?>
    <div class="row g-3 mb-3">
        <div class="col-lg-5">
            <section class="card h-100" aria-labelledby="gen-h">
                <div class="card-header"><h2 id="gen-h" class="card-heading">Generate a batch of coupons</h2></div>
                <form method="post" class="card-body" id="gen-form" novalidate autocomplete="off">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="generate">
                    <p class="mb-3">
                        New coupons start with <strong class="coupon-cell"><?= e($prefix) ?>-</strong> and continue from
                        <strong class="coupon-cell"><?= e($fmt($prefix, $lastSeq + 1)) ?></strong>.
                        <?php if (can('settings.security')): ?>
                            <a href="<?= e(page_url('settings')) ?>">Change the prefix in Settings</a>.
                        <?php else: ?>
                            The prefix is set by the administrator in Settings.
                        <?php endif; ?>
                    </p>
                    <div class="row g-2 mb-3">
                        <div class="col-5">
                            <label class="form-label" for="quantity">How many</label>
                            <input type="text" inputmode="numeric" id="quantity" name="quantity" class="form-control input-lg-num" value="100" required>
                            <div class="form-text">1 to <?= number_format(CouponService::MAX_BATCH) ?></div>
                        </div>
                        <div class="col-7">
                            <label class="form-label" for="label">Label (optional)</label>
                            <input type="text" id="label" name="label" class="form-control" maxlength="80" placeholder="For example: December distribution">
                            <div class="form-text">Do not enter personal details.</div>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary w-100" id="gen-btn">Generate coupons</button>
                    <p class="form-text mt-2 mb-0">Each number has a random check code, so a number cannot be guessed from the one before it.
                        Once coupons exist, only coupons in this register can be reserved.</p>
                </form>
            </section>
        </div>
        <div class="col-lg-7">
            <section class="card h-100" aria-labelledby="how-h">
                <div class="card-header"><h2 id="how-h" class="card-heading">How coupons work</h2></div>
                <div class="card-body">
                    <ol class="mb-0 ps-3">
                        <li class="mb-1">Generate a batch here and print it. Each coupon has its control number and a barcode.</li>
                        <li class="mb-1">At the front desk, a consumer's coupon is reserved by typing its number or scanning the barcode. A coupon can be reserved once.</li>
                        <li class="mb-1">At the window, the number on the coupon is checked against the reservation before rice is released.</li>
                        <li>A coupon that is lost or misprinted can be voided here, as long as it has not been reserved.</li>
                    </ol>
                </div>
            </section>
        </div>
    </div>

    <section class="card" aria-labelledby="batches-h">
        <div class="card-header"><h2 id="batches-h" class="card-heading">Batches</h2></div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead>
                <tr>
                    <th>Batch</th><th>Label</th><th>Numbers</th><th class="text-end">Coupons</th>
                    <th class="text-end">Reserved</th><th class="text-end">Released</th><th class="text-end">Void</th>
                    <th>Printed</th><th>Created</th><th class="text-end">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php if (!$batches): ?>
                    <tr><td colspan="10" class="text-center text-muted py-4">No coupons yet. Generate the first batch above.</td></tr>
                <?php endif; ?>
                <?php foreach ($batches as $b): ?>
                    <tr>
                        <td class="fw-semibold">#<?= (int) $b['id'] ?></td>
                        <td><?= e($b['label'] ?? '') ?></td>
                        <td class="text-nowrap coupon-cell small"><?= e($fmt($b['prefix'], (int) $b['first_seq'])) ?> to <?= e(str_pad((string) $b['last_seq'], 6, '0', STR_PAD_LEFT)) ?></td>
                        <td class="text-end"><?= number_format((int) $b['quantity']) ?></td>
                        <td class="text-end"><?= (int) $b['reserved'] ?></td>
                        <td class="text-end"><?= (int) $b['released'] ?></td>
                        <td class="text-end"><?= (int) $b['voided'] ?></td>
                        <td class="small">
                            <?php if ((int) $b['print_count']): ?>
                                <?= (int) $b['print_count'] ?>&times;
                                <span class="text-muted" title="<?= e($b['last_printed_by']) ?>"><?= e(date('M j', strtotime($b['last_printed_at']))) ?></span>
                            <?php else: ?>
                                <span class="st st-warn">Not yet</span>
                            <?php endif; ?>
                        </td>
                        <td class="small text-nowrap" title="<?= e($b['created_by']) ?>"><?= e(date('M j, Y', strtotime($b['created_at']))) ?></td>
                        <td class="text-end text-nowrap table-actions">
                            <a class="btn btn-link btn-sm" href="<?= e(page_url('coupons', ['batch' => $b['id']])) ?>">View</a>
                            <a class="btn btn-link btn-sm" href="<?= e(page_url('coupons', ['print' => $b['id']])) ?>" target="_blank" rel="noopener">Print all</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

<?php else: ?>
    <div class="row g-3 mb-3">
        <div class="col-lg-7">
            <section class="card h-100" aria-labelledby="b-h">
                <div class="card-header"><h2 id="b-h" class="card-heading">Batch #<?= (int) $batch['id'] ?><?= $batch['label'] ? ': ' . e($batch['label']) : '' ?></h2></div>
                <table class="table table-sm status-table mb-0">
                    <tbody>
                    <tr><th scope="row">Numbers</th><td class="coupon-cell"><?= e($fmt($batch['prefix'], (int) $batch['first_seq'])) ?> to <?= e($fmt($batch['prefix'], (int) $batch['last_seq'])) ?></td></tr>
                    <tr><th scope="row">Coupons</th><td><?= number_format((int) $batch['quantity']) ?></td></tr>
                    <tr><th scope="row">Created</th><td><?= e(date('M j, Y g:i A', strtotime($batch['created_at']))) ?> by <?= e($batch['created_by']) ?></td></tr>
                    <tr><th scope="row">Printed</th><td>
                        <?php if ((int) $batch['print_count']): ?>
                            Opened for printing <?= (int) $batch['print_count'] ?> time<?= (int) $batch['print_count'] === 1 ? '' : 's' ?>, last on
                            <?= e(date('M j, g:i A', strtotime($batch['last_printed_at']))) ?> by <?= e($batch['last_printed_by']) ?>
                        <?php else: ?><span class="st st-warn">Not printed yet</span><?php endif; ?>
                    </td></tr>
                    </tbody>
                </table>
            </section>
        </div>
        <div class="col-lg-5">
            <section class="card h-100" aria-labelledby="p-h">
                <div class="card-header"><h2 id="p-h" class="card-heading">Print</h2></div>
                <div class="card-body">
                    <a class="btn btn-primary w-100 mb-3" target="_blank" rel="noopener" href="<?= e(page_url('coupons', ['print' => $batch['id']])) ?>">
                        Print all <?= number_format((int) $batch['quantity']) ?> coupons
                    </a>
                    <form method="get" action="<?= e(app_base()) ?>/index.php" target="_blank" class="row g-2 align-items-end">
                        <input type="hidden" name="page" value="coupons">
                        <input type="hidden" name="print" value="<?= (int) $batch['id'] ?>">
                        <div class="col"><label class="form-label" for="from">From no.</label>
                            <input type="text" inputmode="numeric" id="from" name="from" class="form-control form-control-sm" placeholder="<?= (int) $batch['first_seq'] ?>"></div>
                        <div class="col"><label class="form-label" for="to">To no.</label>
                            <input type="text" inputmode="numeric" id="to" name="to" class="form-control form-control-sm" placeholder="<?= (int) $batch['last_seq'] ?>"></div>
                        <div class="col-auto"><button type="submit" class="btn btn-sm btn-outline-secondary">Print a range</button></div>
                    </form>
                    <p class="form-text mt-2 mb-0">10 coupons per A4 sheet. Voided coupons are left out.</p>
                </div>
            </section>
        </div>
    </div>

    <section class="card" aria-labelledby="list-h">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <h2 id="list-h" class="card-heading">Coupons in this batch</h2>
            <div class="d-flex gap-3 small">
                <?php foreach (['' => 'All', 'unused' => 'Unused', 'used' => 'Reserved or used', 'void' => 'Void'] as $key => $label): ?>
                    <?php if ($filter === $key): ?><strong><?= e($label) ?></strong>
                    <?php else: ?><a href="<?= e(page_url('coupons', ['batch' => $batch['id'], 'show' => $key])) ?>"><?= e($label) ?></a><?php endif; ?>
                <?php endforeach; ?>
                <span class="text-muted"><?= $list['total'] ? 'Showing ' . (int) $pg['from'] . ' to ' . (int) $pg['to'] . ' of ' . number_format($list['total']) : 'None' ?></span>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead><tr><th class="text-end">No.</th><th>Coupon number</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
                <tbody>
                <?php if (!$list['rows']): ?>
                    <tr><td colspan="4" class="text-center text-muted py-4">No coupons match.</td></tr>
                <?php endif; ?>
                <?php foreach ($list['rows'] as $c):
                    $use = $c['used'] ? explode('|', $c['used']) : null; ?>
                    <tr<?= $c['status'] === 'void' ? ' class="row-void"' : '' ?>>
                        <td class="text-end text-muted"><?= (int) $c['seq'] ?></td>
                        <td class="coupon-cell fw-semibold"><?= e($c['coupon_no']) ?></td>
                        <td>
                            <?php if ($c['status'] === 'void'): ?>
                                <span class="st st-bad">Void</span> <span class="text-muted small"><?= e($c['void_reason']) ?></span>
                            <?php elseif ($use && $use[0] === 'released'): ?>
                                <span class="st st-ok">Released</span> <span class="text-muted small"><?= e($use[1]) ?>, <?= e(date('M j', strtotime($use[2]))) ?></span>
                            <?php elseif ($use): ?>
                                <span class="st st-info">Reserved</span> <span class="text-muted small"><?= e($use[1]) ?>, <?= e(date('M j', strtotime($use[2]))) ?></span>
                            <?php else: ?>
                                <span class="text-muted">Unused</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end table-actions">
                            <?php if ($c['status'] === 'issued' && !$use): ?>
                                <button type="button" class="btn btn-link btn-sm" data-bs-toggle="modal" data-bs-target="#voidModal"
                                        data-id="<?= (int) $c['id'] ?>" data-no="<?= e($c['coupon_no']) ?>">Void</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pg['pages'] > 1): ?>
            <div class="card-footer d-flex justify-content-end">
                <?php render_pagination($pg, 'coupons', ['batch' => $batch['id'], 'show' => $filter]); ?>
            </div>
        <?php endif; ?>
    </section>

    <div class="modal fade" id="voidModal" tabindex="-1" aria-labelledby="voidTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="void">
                <input type="hidden" name="id" value="">
                <input type="hidden" name="batch" value="<?= (int) $batch['id'] ?>">
                <div class="modal-header">
                    <h2 class="modal-title" id="voidTitle">Void a coupon</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p>Void <strong class="coupon-cell" id="void-no"></strong>? It can no longer be reserved, and cannot be undone.</p>
                    <label class="form-label" for="void-reason">Reason</label>
                    <input type="text" id="void-reason" name="reason" class="form-control" maxlength="255" required placeholder="For example: misprinted">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep it</button>
                    <button type="submit" class="btn btn-danger">Void coupon</button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../components/footer.php'; ?>