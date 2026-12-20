<?php
/**
 * views/components/window-side.php – "all windows right now" panel, included by views/pages/window.php
 * Expects $overview, $allTotals, $myWindow, $stockKg, $kgText, $mins.
 */
?>
<section class="card h-100" aria-labelledby="side-h">
    <div class="card-header"><h2 id="side-h" class="card-heading">All windows right now</h2></div>
    <div class="table-responsive">
        <table class="table table-sm mb-0">
            <thead><tr><th>Window</th><th>Serving</th><th class="text-end">Released today</th></tr></thead>
            <tbody>
            <?php foreach ($overview as $w => $r):
                $t = $allTotals[$w] ?? null; ?>
                <tr<?= $w === $myWindow ? ' class="table-active"' : '' ?>>
                    <td><?= (int) $w ?><?= $w === $myWindow ? ' <span class="text-muted small">(you)</span>' : '' ?></td>
                    <td>
                        <?php if ($r): ?>
                            <strong><?= e($r['queue_no']) ?></strong>
                            <span class="text-muted small"><?= $mins($r['called_at']) ?> min</span>
                        <?php else: ?>
                            <span class="text-muted">Idle</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end"><?= $t ? (int) $t['n'] . ' (' . e(number_format($t['kg'], 0)) . ' kg)' : '<span class="text-muted">0</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer small">
        Rice on hand:
        <?php if ($stockKg === null): ?>
            <span class="text-muted">not known (no opening stock on file)</span>
        <?php else: ?>
            <strong class="<?= $stockKg <= 0 ? 'st-bad' : '' ?>"><?= e(number_format($stockKg, 0)) ?> kg</strong>
        <?php endif; ?>
    </div>
</section>