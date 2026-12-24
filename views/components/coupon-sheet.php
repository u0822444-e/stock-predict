<?php
/**
 * views/components/coupon-sheet.php – printable coupons (standalone page)
 * Expects $batch (row), $coupons (rows with coupon_no, seq), $rangeText (string or '').
 * 10 coupons per A4 page, two columns by five rows, with a dashed border to cut along.
 */
require_once __DIR__ . '/../../app/helpers/barcode.php';

$perPage = 10;
$pages   = array_chunk($coupons, $perPage);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Coupons, batch <?= (int) $batch['id'] ?></title>
    <link rel="stylesheet" href="<?= e(app_base()) ?>/assets/css/coupon.css">
</head>
<body class="coupon-page">

<div class="no-print toolbar">
    <button type="button" id="print-btn">Print <?= count($coupons) ?> coupon<?= count($coupons) === 1 ? '' : 's' ?></button>
    <a href="<?= e(page_url('coupons', ['batch' => $batch['id']])) ?>">Back to the batch</a>
    <span class="tb-note">
        Batch <?= (int) $batch['id'] ?><?= $rangeText !== '' ? ', ' . e($rangeText) : '' ?>.
        A4 paper, <?= $perPage ?> per sheet, <?= count($pages) ?> sheet<?= count($pages) === 1 ? '' : 's' ?>. Cut along the dotted lines.
    </span>
</div>
<p class="no-print reprint-note">
    Printing the same coupons again makes duplicate paper coupons with the same number. The system accepts each number for one reservation only,
    but keep the extra copies under control. Every time this sheet is opened it is recorded.
    <?php if ((int) $batch['print_count'] > 1): ?><strong>This batch has been opened for printing <?= (int) $batch['print_count'] ?> times.</strong><?php endif; ?>
</p>

<?php foreach ($pages as $p => $chunk): ?>
    <section class="page">
        <div class="grid">
            <?php foreach ($chunk as $c): ?>
                <div class="coupon">
                    <div class="c-head">
                        <img src="<?= e(app_base()) ?>/assets/img/nfa-logo.png" alt="" width="34" height="34">
                        <div><strong>National Food Authority</strong><span>Rice coupon</span></div>
                    </div>
                    <div class="c-label">Control number</div>
                    <div class="c-no"><?= e($c['coupon_no']) ?></div>
                    <div class="c-bar"><?= code128_svg($c['coupon_no'], 44) ?></div>
                    <div class="c-foot">
                        <span>No. <?= (int) $c['seq'] ?> &middot; Batch <?= (int) $batch['id'] ?></span>
                        <span>Present this coupon at the front desk and again at the window.</span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endforeach; ?>

<script src="<?= e(app_base()) ?>/assets/js/ticket.js"></script>
</body>
</html>