<?php
/**
 * views/components/queue-ticket.php – printable queue slip (standalone page)
 * Expects $r (reservation row with 'ahead'), $limits, $autoPrint, $cats.
 */
$cat = ReservationService::CATEGORIES[$r['category']];
$qty = $r['sacks'] !== null
    ? (int) $r['sacks'] . ' sack' . ((int) $r['sacks'] === 1 ? '' : 's') . ' (' . number_format((float) $r['quantity_kg'], 0) . ' kg)'
    : rtrim(rtrim(number_format((float) $r['quantity_kg'], 2), '0'), '.') . ' kg';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Queue slip <?= e($r['queue_no']) ?></title>
    <link rel="stylesheet" href="<?= e(app_base()) ?>/assets/css/ticket.css">
</head>
<body class="ticket-page"<?= $autoPrint ? ' data-autoprint="1"' : '' ?>>

<div class="no-print toolbar">
    <button type="button" id="print-btn">Print slip</button>
    <a href="<?= e(page_url('reservations')) ?>">Back to reservations</a>
</div>

<?php if ($r['status'] === 'cancelled'): ?>
    <p class="no-print cancelled-note">This reservation was cancelled. The slip is no longer valid.</p>
<?php endif; ?>

<main class="slip">
    <header class="slip-head">
        <img src="<?= e(app_base()) ?>/assets/img/nfa-logo.png" alt="" width="44" height="44">
        <div>
            <strong>National Food Authority</strong><br>
            Rice reservation
        </div>
    </header>

    <div class="slip-label">Your queue number</div>
    <div class="slip-number"><?= e($r['queue_no']) ?></div>
    <div class="slip-line"><?= e($cat['label']) ?> line</div>

    <table class="slip-table">
        <tr><th>Coupon no.</th><td class="slip-coupon"><?= $r['coupon_no'] !== '' ? e($r['coupon_no']) : '-' ?></td></tr>
        <tr><th>Quantity</th><td><?= e($qty) ?> of <?= e($r['commodity']) ?></td></tr>
        <tr><th>Serve on</th><td><?= e(date('l, F j, Y', strtotime($r['queue_date']))) ?></td></tr>
        <tr><th>Ahead of you</th><td><?= (int) $r['ahead'] ?> in the <?= e(strtolower($cat['label'])) ?> line (as of now)</td></tr>
    </table>

    <p class="slip-note">
        Show this slip and your <strong>coupon</strong> at the window when your number is called. The coupon number must match the one above.
    </p>
    <p class="slip-small">
        Windows open <?= e(date('g:i A', strtotime($limits['open']))) ?> to <?= e(date('g:i A', strtotime($limits['close']))) ?>.
        A reservation not claimed on its date expires.
    </p>

    <footer class="slip-foot">
        Issued <?= e(date('M j, Y g:i A', strtotime($r['created_at']))) ?> by <?= e($r['created_by']) ?>
    </footer>
</main>

<script src="<?= e(app_base()) ?>/assets/js/ticket.js"></script>
</body>
</html>