<?php
/**
 * index.php – front controller
 *   index.php                 -> dashboard (or sign-in page)
 *   index.php?page=users      -> views/pages/users.php, and so on
 * Nothing may be printed before a page runs, because pages redirect after saving.
 */
require_once __DIR__ . '/app/helpers/helpers.php';
require_once __DIR__ . '/app/controllers/AuthController.php';

$pdo  = db();
$page = strtolower(preg_replace('/[^a-z]/i', '', (string) ($_GET['page'] ?? '')));

/* page => permissions of which at least one is needed (empty = any signed-in user) */
$routes = [
    'dashboard' => ['dashboard.view'],
    'inventory' => ['inventory.entry', 'inventory.view'],
    'reservations' => ['reservations.manage', 'reservations.view'],
    'window'    => ['queue.release', 'queue.view'],
    'forecast'  => ['forecast.view'],
    'history'   => ['history.manage'],
    'users'     => ['users.manage'],
    'settings'  => ['settings.business', 'settings.security'],
    'logs'      => ['logs.view'],
    'health'    => ['health.view'],
    'password'  => [],
    'home'      => [],
];

/* The waiting-area display has no login: it is opened with a secret key in its address. */
if ($page === 'display') {
    require __DIR__ . '/views/pages/display.php';
    exit;
}

if ($page === 'logout') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_valid()) {
        AuthController::logout($pdo);   // redirects
    }
    // A plain link or an expired form does not sign anyone out.
    redirect(!empty($_SESSION['user_id']) ? 'dashboard' : 'login');
}

/* Not signed in: show the sign-in page. */
if (!AuthController::check($pdo)) {
    $loginError = AuthController::handleLogin($pdo);   // redirects on success
    $loginUser  = trim((string) ($_POST['username'] ?? ''));
    require __DIR__ . '/views/pages/login.php';
    exit;
}

/* Signed in. */
if ($page === '' || $page === 'login') {
    redirect(landing_page());
}
if (!empty($_SESSION['must_change_password']) && $page !== 'password') {
    redirect('password');
}

if (!isset($routes[$page])) {
    http_response_code(404);
    $pageTitle   = 'Page not found';
    $currentPage = '';
    require __DIR__ . '/views/components/header.php';
    render_page_head('Page not found');
    echo '<p>That page does not exist. <a href="' . e(page_url(landing_page())) . '">Go back</a>.</p>';
    require __DIR__ . '/views/components/footer.php';
    exit;
}

if ($routes[$page] && !can_any($routes[$page])) {
    access_denied();
}

require __DIR__ . '/views/pages/' . $page . '.php';