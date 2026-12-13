<?php
/**
 * views/pages/password.php – change own password (any signed-in user).
 * index.php sends users here when must_change_password = 1, until they change it.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
if (empty($_SESSION['user_id'])) {
    redirect('login');
}

$pdo         = db();
$pageTitle   = 'Change password';
$currentPage = '';
$forced      = !empty($_SESSION['must_change_password']);
$minLength   = max(8, (int) setting($pdo, 'password_min_length', '10'));
$errors      = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $errors[] = 'The form expired. Reload the page and try again.';
    } elseif (!$pdo) {
        $errors[] = 'The database is not available.';
    } else {
        $current = (string) ($_POST['current'] ?? '');
        $new     = (string) ($_POST['new'] ?? '');
        $confirm = (string) ($_POST['confirm'] ?? '');

        try {
            $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
            $st->execute([(int) $_SESSION['user_id']]);
            $hash = (string) $st->fetchColumn();

            if (!password_verify($current, $hash)) {
                $errors[] = 'Your current password is not correct.';
            }
            if (mb_strlen($new) < $minLength) {
                $errors[] = 'The new password must be at least ' . $minLength . ' characters.';
            }
            if ($new === $current && $new !== '') {
                $errors[] = 'The new password must be different from the current one.';
            }
            if (strcasecmp($new, current_user()) === 0) {
                $errors[] = 'The password cannot be the same as your username.';
            }
            if ($new !== $confirm) {
                $errors[] = 'The two new passwords do not match.';
            }

            if (!$errors) {
                $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')
                    ->execute([password_hash($new, PASSWORD_DEFAULT), (int) $_SESSION['user_id']]);
                $_SESSION['must_change_password'] = false;
                audit_log($pdo, 'update', 'Changed own password', 'Account');
                flash_set('success', 'Your password has been changed.');
                redirect(landing_page());
            }
        } catch (Throwable $ex) {
            error_log('[password] ' . $ex->getMessage());
            $errors[] = 'The password could not be changed. Try again, or check the server log.';
        }
    }
}

require __DIR__ . '/../components/header.php';
render_page_head('Change password');
render_flash();
?>

    <?php if ($forced): ?>
        <div class="alert alert-info py-2 mb-3" role="note">
            Your password was set by an administrator. Choose a new one to continue.
        </div>
    <?php endif; ?>

    <?php if ($errors): ?>
        <div class="alert alert-danger py-2 mb-3" role="alert">
            <ul class="mb-0 ps-3">
                <?php foreach ($errors as $msg): ?><li><?= e($msg) ?></li><?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <section class="card" style="max-width: 32rem;" aria-labelledby="pw-h">
        <div class="card-header"><h2 id="pw-h" class="card-heading">New password</h2></div>
        <form method="post" class="card-body" novalidate>
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="current">Current password</label>
                <input type="password" id="current" name="current" class="form-control" autocomplete="current-password" required>
            </div>
            <div class="mb-3">
                <label class="form-label" for="new">New password</label>
                <input type="password" id="new" name="new" class="form-control" autocomplete="new-password" minlength="<?= (int) $minLength ?>" required>
                <div class="form-text">At least <?= (int) $minLength ?> characters.</div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="confirm">Confirm new password</label>
                <input type="password" id="confirm" name="confirm" class="form-control" autocomplete="new-password" required>
            </div>
            <button type="submit" class="btn btn-primary">Change password</button>
        </form>
    </section>

<?php require __DIR__ . '/../components/footer.php'; ?>