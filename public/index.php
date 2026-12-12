<?php
/**
 * public/index.php – front controller
 * http://localhost/stock-predict/public/
 *
 *   (not signed in)  -> login page
 *   (signed in)      -> dashboard
 *   ?page=logout     -> end session, back to login
 */
session_start();

$baseUrl  = '/stock-predict/public';           // keep in sync with your Apache setup
$viewsDir = dirname(__DIR__) . '/views/pages';

$page = $_GET['page'] ?? 'dashboard';

// Sign out
if ($page === 'logout') {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . $baseUrl . '/index.php');
    exit;
}

// Guest -> login (login.php handles its own POST)
if (empty($_SESSION['user'])) {
    require $viewsDir . '/login.php';
    exit;
}

// Signed in: only allow known pages
$routes = [
    'dashboard' => $viewsDir . '/dashboard.php',
    // 'stocks'    => $viewsDir . '/stocks.php',
    // 'forecast'  => $viewsDir . '/forecast.php',
];

if (!isset($routes[$page])) {
    http_response_code(404);
    $page = 'dashboard';
}

require $routes[$page];
