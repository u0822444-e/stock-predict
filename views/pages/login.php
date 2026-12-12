<?php
/**
 * views/pages/login.php
 * NFA Stock Prediction – Login page
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Change this if your project lives somewhere else.
// http://localhost/stock-predict/public  ->  '/stock-predict/public'
$baseUrl = $baseUrl ?? '/stock-predict/public';

// ---- CSRF token ------------------------------------------------------------
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

// ---- TODO: replace with a real lookup (config/database.php + users table) --
// Use password_hash() when you create users and password_verify() here.
function authenticate(string $username, string $password): bool
{
    $devUser = 'admin';
    $devPass = 'admin123';          // DEV ONLY – remove before deployment
    return hash_equals($devUser, $username) && hash_equals($devPass, $password);
}

$error = '';
$old   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $old      = $username;

    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($username === '' || $password === '') {
        $error = 'Enter your username and password.';
    } elseif (authenticate($username, $password)) {
        session_regenerate_id(true);
        $_SESSION['user'] = $username;
        header('Location: ' . $baseUrl . '/index.php');   // change to your dashboard route
        exit;
    } else {
        $error = 'Username or password is incorrect.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in | NFA Stock Prediction</title>
    <link rel="icon" type="image/png" href="<?= $baseUrl ?>/assets/img/nfa-logo.png">
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/login.css">
</head>
<body>
<main class="login-shell">

    <!-- Form side -->
    <section class="login-form-side">
        <div class="login-card">
            <img src="<?= $baseUrl ?>/assets/img/nfa-logo.png" alt="National Food Authority seal" class="login-logo">
            <h1 class="login-title">Welcome back</h1>
            <p class="login-sub">Sign in to the NFA Stock Prediction system.</p>

            <?php if ($error): ?>
                <div class="alert login-alert" role="alert"><?= htmlspecialchars($error, ENT_QUOTES) ?></div>
            <?php endif; ?>

            <form method="post" action="" id="loginForm" novalidate>
                <input type="hidden" name="csrf" value="<?= $_SESSION['csrf'] ?>">

                <div class="mb-3">
                    <label for="username" class="form-label">Username</label>
                    <input type="text" class="form-control" id="username" name="username"
                           value="<?= htmlspecialchars($old, ENT_QUOTES) ?>"
                           placeholder="Enter your username" autocomplete="username" required autofocus>
                    <div class="invalid-feedback">Enter your username.</div>
                </div>

                <div class="mb-4">
                    <label for="password" class="form-label">Password</label>
                    <div class="input-group">
                        <input type="password" class="form-control" id="password" name="password"
                               placeholder="Enter your password" autocomplete="current-password" required>
                        <button type="button" class="btn toggle-pass" id="togglePass"
                                aria-label="Show password" aria-pressed="false">
                            <svg class="eye-on" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                            <svg class="eye-off d-none" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 5.1A10 10 0 0 1 12 5c6.4 0 10 7 10 7a17 17 0 0 1-3.2 4M6.5 6.6C3.7 8.4 2 12 2 12s3.6 7 10 7a9.8 9.8 0 0 0 4.2-.9"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
                        </button>
                        <div class="invalid-feedback">Enter your password.</div>
                    </div>
                </div>

                <button type="submit" class="btn btn-login w-100">Sign in</button>
            </form>

            <p class="login-foot">National Food Authority &middot; Since 1972</p>
        </div>
    </section>

    <!-- Image side -->
    <aside class="login-image-side" aria-hidden="true">
        <div class="login-image-caption">
            <h2>Know your rice stock before it runs low.</h2>
            <p>Forecast warehouse inventory and plan releases with confidence.</p>
        </div>
    </aside>

</main>

<script src="<?= $baseUrl ?>/assets/js/bootstrap.bundle.min.js"></script>
<script src="<?= $baseUrl ?>/assets/js/login.js"></script>
</body>
</html>
