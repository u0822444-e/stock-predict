<?php
/**
 * views/components/queue-slips.php – many queue slips on one printable page (standalone)
 * Expects $rows (reservations with 'ahead'), $limits, $layout ('receipt' or 'sheet'), $autoPrint.
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Queue slips (<?= count($rows) ?>)</title>
    <link rel="stylesheet" href="<?= e(app_base()) ?>/assets/css/ticket.css">
</head>
<body class="ticket-page layout-<?= e($layout) ?>"<?= $autoPrint ? ' data-autoprint="1"' : '' ?>>

<div class="no-print toolbar">
    <button type="button" id="print-btn">Print <?= count($rows) ?> slip<?= count($rows) === 1 ? '' : 's' ?></button>
    <a href="<?= e(page_url('batch', ['done' => 1])) ?>">Back to the batch</a>
    <span>
        <?php if ($layout === 'sheet'): ?>
            <a href="<?= e(page_url('batch', ['slips' => $_GET['slips'] ?? '', 'layout' => 'receipt'])) ?>">One slip per page (receipt printer)</a>
        <?php else: ?>
            <a href="<?= e(page_url('batch', ['slips' => $_GET['slips'] ?? '', 'layout' => 'sheet'])) ?>">Several per A4 sheet</a>
        <?php endif; ?>
    </span>
</div>

<div class="slips">
    <?php foreach ($rows as $r): ?>
        <?php if ($r['status'] === 'cancelled') { continue; } ?>
        <?php require __DIR__ . '/queue-slip.php'; ?>
    <?php endforeach; ?>
</div>

<script src="<?= e(app_base()) ?>/assets/js/ticket.js"></script>
</body>
</html>