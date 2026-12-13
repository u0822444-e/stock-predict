<?php
/**
 * views/pages/login.php – sign-in page, shown by index.php when nobody is signed in.
 * Expects $loginError (string|null) and $loginUser (string).
 */
$loginError = $loginError ?? null;
$loginUser  = $loginUser ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in | NFA Stock Prediction</title>
    <link rel="icon" type="image/png" href="<?= e(app_base()) ?>/assets/img/nfa-logo.png">
    <link rel="stylesheet" href="<?= e(app_base()) ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= e(app_base()) ?>/assets/css/dashboard.css">
</head>
<body class="login-page d-flex flex-column min-vh-100">

<main class="flex-grow-1 d-flex align-items-center justify-content-center p-3">
    <div class="login-box">
        <div class="card">
            <div class="login-head">
                <img src="<?= e(app_base()) ?>/assets/img/nfa-logo.png" alt="" width="40" height="40">
                <div>
                    <div class="fw-semibold">NFA Stock Prediction</div>
                    <div class="small">Staff sign-in</div>
                </div>
            </div>

            <div class="card-body p-3">
                <?php render_flash(); ?>
                <?php if ($loginError): ?>
                    <div class="alert alert-danger py-2" role="alert"><?= e($loginError) ?></div>
                <?php endif; ?>

                <form method="post" action="<?= e(page_url('login')) ?>" novalidate>
                    <?= csrf_field() ?>
                    <div class="mb-3">
                        <label class="form-label" for="username">Username</label>
                        <input type="text" id="username" name="username" class="form-control"
                               value="<?= e($loginUser) ?>" maxlength="30" placeholder="Enter your username"
                               autocomplete="username" autocapitalize="none" spellcheck="false" autofocus required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="password">Password</label>
                        <input type="password" id="password" name="password" class="form-control"
                               placeholder="Enter your password"
                               autocomplete="current-password" required>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Sign in</button>
                </form>
            </div>
        </div>
        <p class="login-note small text-center mt-3 mb-0">
            National Food Authority. Authorized use only.
        </p>
    </div>
</main>

</body>
</html>