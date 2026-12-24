<?php
/**
 * views/pages/batch.php – reserve many coupons at once
 *
 * For a group that arrives together, such as a barangay bringing its coupons: the front desk pastes
 * or scans the coupon numbers (or takes a range from a printed batch), chooses the type, quantity
 * and date once, and every coupon gets its own queue number. The slips are printed together.
 * Each coupon is checked on its own, so one bad coupon is reported without stopping the rest.
 * Rules live in app/services/ReservationService.php.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_once __DIR__ . '/../../app/services/InventoryService.php';
require_once __DIR__ . '/../../app/services/CouponService.php';
require_once __DIR__ . '/../../app/services/ReservationService.php';
require_permission('reservations.manage');

$pdo         = db();
$pageTitle   = 'Batch reservation';
$currentPage = 'reservations';
$pageScripts = ['batch.js'];
$me          = current_user();
$cats        = ReservationService::CATEGORIES;
$limits      = ReservationService::limits($pdo);
$today       = date('Y-m-d');
$maxDate     = date('Y-m-d', strtotime('+' . $limits['advance'] . ' days'));

/* ---------- slips for printing (standalone page, before any other output) ---------- */

if ($pdo && isset($_GET['slips'])) {
    $ids  = array_slice(array_map('intval', explode(',', (string) $_GET['slips'])), 0, ReservationService::MAX_BATCH);
    try {
        $rows = ReservationService::findMany($pdo, $ids);
    } catch (Throwable $ex) {
        error_log('[batch] ' . $ex->getMessage());
        $rows = [];
    }
    $rows = array_values(array_filter($rows, function ($r) {
        return $r['status'] !== 'cancelled';
    }));
    if (!$rows) {
        flash_set('danger', 'There are no slips to print.');
        redirect('batch');
    }
    $layout    = ($_GET['layout'] ?? 'receipt') === 'sheet' ? 'sheet' : 'receipt';
    $autoPrint = !empty($_GET['print']);
    require __DIR__ . '/../components/queue-slips.php';
    exit;
}

$errors = [];
$old = ['mode' => 'list', 'coupons' => '', 'batch_id' => '', 'from' => '', 'to' => '', 'category' => 'regular', 'quantity' => '', 'date' => $today];
$oldChecked = false;

/* ---------- action ---------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        flash_set('danger', 'The database is not available.');
        redirect('batch');
    }
    if (!csrf_valid()) {
        flash_set('danger', 'The form expired. Reload the page and try again.');
        redirect('batch');
    }

    try {
        foreach (array_keys($old) as $k) {
            $old[$k] = trim((string) ($_POST[$k] ?? ''));
        }
        $oldChecked = !empty($_POST['eligibility_checked']);
        $numbers = [];

        if ($old['mode'] === 'range') {
            $bid = (int) $old['batch_id'];
            $from = (int) $old['from'];
            $to = (int) $old['to'];
            if (!$bid || $from < 1 || $to < $from) {
                $errors[] = 'Choose a batch and a range of numbers (from must not be after to).';
            } else {
                $numbers = CouponService::range($pdo, $bid, $from, $to);
                if (count($numbers) > ReservationService::MAX_BATCH) {
                    $errors[] = 'That range holds more than ' . ReservationService::MAX_BATCH . ' coupons. Use a smaller range.';
                    $numbers = [];
                } elseif (!$numbers) {
                    $errors[] = 'No usable coupons in that range (they may be void or outside the batch).';
                }
            }
        } else {
            $numbers = ReservationService::parseList($old['coupons']);
        }

        if (!$errors) {
            $result = ReservationService::createBatch(
                $pdo, $numbers,
                ['category' => $old['category'], 'quantity' => $old['quantity'], 'date' => $old['date'], 'eligibility_checked' => $oldChecked],
                $me, $limits
            );
            if (!$result['ok']) {
                $errors = $result['errors'];
            } else {
                $done = count(array_filter($result['results'], function ($r) { return $r['ok']; }));
                $refused = count($result['results']) - $done;
                $_SESSION['batch_result'] = [
                    'rows'     => $result['results'],
                    'category' => $old['category'],
                    'date'     => $old['date'],
                    'quantity' => $old['quantity'],
                ];
                audit_log($pdo, 'create',
                    'Batch reservation (' . strtolower($cats[$old['category']]['label']) . ', ' . $old['date'] . '): ' . $done . ' reserved, ' . $refused . ' refused',
                    'Reservations');
                redirect('batch', ['done' => 1]);
            }
        }
    } catch (Throwable $ex) {
        error_log('[batch] ' . $ex->getMessage());
        flash_set('danger', 'The batch could not be completed. Some coupons may already have been reserved: check the reservation list. ' . (stripos($ex->getMessage(), "doesn't exist") !== false ? 'Run schema-coupons.sql and schema-reservations.sql first.' : ''));
        redirect('batch');
    }
}

/* ---------- data ---------- */

$summary = null;
if (isset($_GET['done']) && !empty($_SESSION['batch_result'])) {
    $summary = $_SESSION['batch_result'];
}
$av = ['stock' => null, 'committed' => 0.0, 'available' => null];
$batches = [];
$loadError = false;
if ($pdo) {
    try {
        $av      = ReservationService::availability($pdo);
        $batches = CouponService::batches($pdo, 30);
    } catch (Throwable $ex) {
        error_log('[batch] ' . $ex->getMessage());
        $loadError = true;
    }
}

$footerInline = 'window.BATCH = ' . json_encode([
    'limitKg'    => $limits['kg'],
    'limitSacks' => $limits['sacks'],
    'sackKg'     => ReservationService::SACK_KG,
    'available'  => $av['available'],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';';

require __DIR__ . '/../components/header.php';
render_page_head('Batch reservation', '<a href="' . e(page_url('reservations')) . '">Back to reservations</a>');
render_flash();

if (!$pdo || $loadError) {
    echo '<div class="alert alert-danger py-2" role="alert">Batch reservation could not be loaded. Check that MySQL is running and that schema-coupons.sql and schema-reservations.sql have been run.</div>';
    require __DIR__ . '/../components/footer.php';
    return;
}

if ($summary):
    $ok  = array_values(array_filter($summary['rows'], function ($r) { return $r['ok']; }));
    $bad = array_values(array_filter($summary['rows'], function ($r) { return !$r['ok']; }));
    $ids = implode(',', array_column($ok, 'id')); ?>

    <section class="card mb-3" aria-labelledby="res-h">
        <div class="card-header"><h2 id="res-h" class="card-heading">Result</h2></div>
        <div class="card-body">
            <p class="mb-2 fs-5">
                <span class="st st-ok"><?= count($ok) ?> reserved</span>
                <?php if ($bad): ?> &middot; <span class="st st-bad"><?= count($bad) ?> refused</span><?php endif; ?>
                <span class="text-muted fs-6">(<?= e($cats[$summary['category']]['label']) ?>, <?= e($summary['quantity']) ?> <?= $summary['category'] === 'sack' ? 'sack(s)' : 'kg' ?> each, for <?= e(date('F j', strtotime($summary['date']))) ?>)</span>
            </p>
            <?php if ($ok): ?>
                <div class="d-flex flex-wrap gap-2 mb-2">
                    <a class="btn btn-primary" target="_blank" rel="noopener" href="<?= e(page_url('batch', ['slips' => $ids, 'layout' => 'receipt', 'print' => 1])) ?>">Print <?= count($ok) ?> slips (receipt printer)</a>
                    <a class="btn btn-outline-secondary" target="_blank" rel="noopener" href="<?= e(page_url('batch', ['slips' => $ids, 'layout' => 'sheet', 'print' => 1])) ?>">Print on A4 sheets</a>
                    <a class="btn btn-outline-secondary" href="<?= e(page_url('batch')) ?>">Another batch</a>
                </div>
            <?php endif; ?>
            <?php if ($bad): ?>
                <div class="alert alert-warning py-2 mb-0">The refused coupons were <strong>not</strong> reserved. Fix them and run them again, one by one or as a new batch.</div>
            <?php endif; ?>
        </div>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead><tr><th>Coupon</th><th>Result</th></tr></thead>
                <tbody>
                <?php foreach ($summary['rows'] as $r): ?>
                    <tr<?= $r['ok'] ? '' : ' class="row-failed"' ?>>
                        <td class="coupon-cell"><?= e($r['coupon']) ?></td>
                        <td><?= $r['ok'] ? '<span class="st st-ok">Reserved</span> <strong>' . e($r['queue_no']) . '</strong>' : '<span class="st st-bad">Refused</span> ' . e($r['error']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

<?php else: ?>

    <div class="row g-3">
        <div class="col-lg-7">
            <section class="card" aria-labelledby="form-h">
                <div class="card-header"><h2 id="form-h" class="card-heading">Reserve several coupons together</h2></div>
                <form method="post" id="batch-form" class="card-body" novalidate autocomplete="off">
                    <?= csrf_field() ?>

                    <?php if ($errors): ?>
                        <div class="alert alert-danger py-2" role="alert">
                            <ul class="mb-0 ps-3"><?php foreach ($errors as $msg): ?><li><?= e($msg) ?></li><?php endforeach; ?></ul>
                        </div>
                    <?php endif; ?>

                    <div class="mb-3">
                        <span class="form-label d-block" id="mode-label">Which coupons?</span>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="mode" id="mode-list" value="list"<?= $old['mode'] !== 'range' ? ' checked' : '' ?>>
                            <label class="form-check-label" for="mode-list">Paste or scan the numbers</label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="mode" id="mode-range" value="range"<?= $old['mode'] === 'range' ? ' checked' : '' ?>>
                            <label class="form-check-label" for="mode-range">A range from a printed batch</label>
                        </div>
                    </div>

                    <div id="pane-list" class="mb-3">
                        <label class="form-label" for="coupons">Coupon numbers</label>
                        <textarea id="coupons" name="coupons" rows="8" class="form-control coupon-cell" spellcheck="false"
                                  placeholder="One per line. With a scanner, click here and scan each coupon: it adds a new line by itself."><?= e($old['coupons']) ?></textarea>
                        <div class="form-text"><span id="count-note">0 coupons</span>. Up to <?= (int) ReservationService::MAX_BATCH ?> at a time. Spaces and dashes do not matter.</div>
                    </div>

                    <div id="pane-range" class="mb-3" hidden>
                        <div class="row g-2">
                            <div class="col-md-6">
                                <label class="form-label" for="batch_id">Batch</label>
                                <select id="batch_id" name="batch_id" class="form-select">
                                    <option value="">Choose a batch</option>
                                    <?php foreach ($batches as $b): ?>
                                        <option value="<?= (int) $b['id'] ?>"<?= (string) $b['id'] === $old['batch_id'] ? ' selected' : '' ?>>
                                            #<?= (int) $b['id'] ?> <?= $b['label'] ? e($b['label']) . ', ' : '' ?>numbers <?= (int) $b['first_seq'] ?> to <?= (int) $b['last_seq'] ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-3"><label class="form-label" for="from">From no.</label>
                                <input type="text" inputmode="numeric" id="from" name="from" class="form-control" value="<?= e($old['from']) ?>"></div>
                            <div class="col-6 col-md-3"><label class="form-label" for="to">To no.</label>
                                <input type="text" inputmode="numeric" id="to" name="to" class="form-control" value="<?= e($old['to']) ?>"></div>
                        </div>
                        <div class="form-text">The running numbers printed on the coupons (the "No." on each one). Void coupons are skipped.</div>
                    </div>

                    <div class="mb-3">
                        <span class="form-label d-block" id="cat-label">Type (the same for all of them)</span>
                        <div class="type-picker three" role="radiogroup" aria-labelledby="cat-label">
                            <?php foreach ($cats as $key => $c): ?>
                                <input type="radio" class="btn-check" name="category" id="cat-<?= e($key) ?>" value="<?= e($key) ?>"<?= $old['category'] === $key ? ' checked' : '' ?>>
                                <label class="btn btn-outline-primary" for="cat-<?= e($key) ?>"><?= e($c['label']) ?><span class="d-block small cat-hint"><?= e($c['hint']) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="form-check mb-3" id="priority-box" hidden>
                        <input class="form-check-input" type="checkbox" name="eligibility_checked" value="1" id="eligibility"<?= $oldChecked ? ' checked' : '' ?>>
                        <label class="form-check-label" for="eligibility">I checked each consumer's proof of priority eligibility. Nothing about the people is recorded.</label>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label" for="quantity" id="qty-label">Quantity each (kg)</label>
                            <input type="text" inputmode="decimal" id="quantity" name="quantity" class="form-control input-lg-num" value="<?= e($old['quantity']) ?>" required>
                            <div class="form-text" id="qty-hint"></div>
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="date">For date</label>
                            <input type="date" id="date" name="date" class="form-control" min="<?= e($today) ?>" max="<?= e($maxDate) ?>" value="<?= e($old['date']) ?>" required>
                        </div>
                    </div>

                    <div id="need-note" class="alert alert-secondary py-2" hidden></div>
                    <button type="submit" class="btn btn-primary btn-lg w-100" id="batch-btn">Reserve all</button>
                </form>
            </section>
        </div>

        <div class="col-lg-5">
            <section class="card" aria-labelledby="av-h">
                <div class="card-header"><h2 id="av-h" class="card-heading">Before you start</h2></div>
                <table class="table table-sm status-table mb-0">
                    <tbody>
                    <tr><th scope="row">Rice still available</th>
                        <td><?= $av['available'] === null ? '<span class="text-muted">Not known (no opening stock on file)</span>' : '<strong>' . e(number_format(max(0, $av['available']), 0)) . ' kg</strong>' ?></td></tr>
                    <tr><th scope="row">Limits</th>
                        <td><?= (int) $limits['kg'] ?> kg per regular or priority coupon, <?= (int) $limits['sacks'] ?> sacks per sack coupon</td></tr>
                    </tbody>
                </table>
                <div class="card-body small text-muted">
                    <ul class="ps-3 mb-0">
                        <li>Every coupon gets its own queue number, in the order listed.</li>
                        <li>If the rice runs out partway, the coupons after that point are refused and listed, and the ones before it stay reserved.</li>
                        <li>A coupon that is already reserved, used, void, or not in the coupon register is refused on its own and does not stop the rest.</li>
                        <li>After reserving you can print all the queue slips in one go.</li>
                    </ul>
                </div>
            </section>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../components/footer.php'; ?>