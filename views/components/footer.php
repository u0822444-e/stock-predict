<?php
/**
 * views/components/footer.php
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

<!-- Sign-out confirmation -->
<div class="modal fade" id="signoutModal" tabindex="-1" aria-labelledby="signoutTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" action="<?= e(page_url('logout')) ?>" class="modal-content">
            <?= csrf_field() ?>
            <div class="modal-header">
                <h2 class="modal-title" id="signoutTitle">Sign out</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                Are you sure you want to sign out?
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Sign out</button>
            </div>
        </form>
    </div>
</div>

<?php if (!empty($footerInline)): ?>
<script><?= $footerInline ?></script>
<?php endif; ?>
<script src="<?= e(app_base()) ?>/assets/js/bootstrap.bundle.min.js"></script>
<?php foreach (($pageScripts ?? []) as $script): ?>
<script src="<?= e(app_base()) ?>/assets/js/<?= e($script) ?>"></script>
<?php endforeach; ?>
</body>
</html>