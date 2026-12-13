<?php
/**
 * views/components/header.php
 * Opens the page: <head>, app bar, navigation and <main>.
 * Set $pageTitle and $currentPage before including this file.
 */
$pageTitle   = $pageTitle   ?? 'Admin';
$currentPage = $currentPage ?? '';

$navItems = [
    'dashboard' => 'Dashboard',
    'users'     => 'Users',
    'settings'  => 'Settings',
    'logs'      => 'Activity Logs',
    'health'    => 'System Health',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> | NFA Stock Prediction</title>
    <link rel="icon" type="image/png" href="<?= e(app_base()) ?>/assets/img/nfa-logo.png">
    <link rel="stylesheet" href="<?= e(app_base()) ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= e(app_base()) ?>/assets/css/dashboard.css">
</head>
<body class="d-flex flex-column min-vh-100">

<header class="app-bar">
    <div class="container-xl d-flex align-items-center justify-content-between py-2 flex-wrap">
        <a class="d-flex align-items-center gap-2 text-decoration-none brand me-4" href="<?= e(app_base()) ?>/index.php">
            <img src="<?= e(app_base()) ?>/assets/img/nfa-logo.png" alt="" width="34" height="34">
            <span class="d-none d-sm-inline">NFA Stock Prediction</span>
        </a>

        <nav class="topbar-nav d-flex align-items-center gap-1 flex-grow-1 my-2 my-md-0" aria-label="Main">
            <?php foreach ($navItems as $slug => $label): ?>
                <a class="nav-link<?= $currentPage === $slug ? ' active' : '' ?>"
                   <?= $currentPage === $slug ? 'aria-current="page"' : '' ?>
                   href="<?= e(page_url($slug)) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>

        <div class="d-flex align-items-center gap-3 ms-md-auto">
            <div class="user-role d-none d-md-inline"><?= e(current_role()) ?></div>
            <a class="user-link d-none d-md-inline" href="<?= e(page_url('password')) ?>">Change password</a>
            <a class="btn btn-sm btn-signout" href="<?= e(page_url('logout')) ?>">Sign out</a>
        </div>
    </div>
</header>

<main class="container-xl py-3 flex-grow-1">