<?php
/**
 * views/partials/footer.php
 * Closes <main>, prints the footer and loads scripts.
 * Optional: $pageScripts (file names in assets/js) and $footerInline (trusted JS, e.g. json_encode output).
 */
$appVersion = defined('APP_VERSION') ? APP_VERSION : '1.0';
?>
</main>

<footer class="app-footer">
    <div class="container-xl d-flex justify-content-between flex-wrap gap-2">
        <span>&copy; <?= date('Y') ?> National Food Authority. Authorized use only.</span>
        <span>NFA Stock Prediction System v<?= e($appVersion) ?></span>
    </div>
</footer>

<?php if (!empty($footerInline)): ?>
<script><?= $footerInline ?></script>
<?php endif; ?>
<script src="<?= e(app_base()) ?>/assets/js/bootstrap.bundle.min.js"></script>
<?php foreach (($pageScripts ?? []) as $script): ?>
<script src="<?= e(app_base()) ?>/assets/js/<?= e($script) ?>"></script>
<?php endforeach; ?>
</body>
</html>