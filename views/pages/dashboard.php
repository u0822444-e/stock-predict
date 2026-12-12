<?php
/** views/pages/dashboard.php – loaded by public/index.php (signed-in users only) */
$baseUrl = $baseUrl ?? '/stock-predict/public';
$user    = $_SESSION['user'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard | NFA Stock Prediction</title>
    <link rel="icon" type="image/png" href="<?= $baseUrl ?>/assets/img/nfa-logo.png">
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/dashboard.css">
</head>
<body>
<header class="app-bar">
    <div class="container d-flex align-items-center justify-content-between py-2">
        <a class="d-flex align-items-center gap-2 text-decoration-none brand" href="<?= $baseUrl ?>/index.php">
            <img src="<?= $baseUrl ?>/assets/img/nfa-logo.png" alt="" width="40" height="40">
            <span>NFA Stock Prediction</span>
        </a>
        <div class="d-flex align-items-center gap-3">
            <span class="user-name"><?= htmlspecialchars($user, ENT_QUOTES) ?></span>
            <a class="btn btn-sm btn-signout" href="<?= $baseUrl ?>/index.php?page=logout">Sign out</a>
        </div>
    </div>
</header>

<main class="container py-5">
    <h1 class="page-title">Dashboard</h1>
    <p class="page-sub">You're signed in. Stock levels and forecasts will appear here.</p>
</main>

<script src="<?= $baseUrl ?>/assets/js/bootstrap.bundle.min.js"></script>
</body>
</html>
