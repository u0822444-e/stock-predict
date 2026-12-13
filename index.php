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

$routes = ['dashboard', 'users', 'settings', 'logs', 'health', 'password'];

if ($page === 'logout') {
    AuthController::logout($pdo);   // redirects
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
    redirect('dashboard');
}
if (!empty($_SESSION['must_change_password']) && $page !== 'password') {
    redirect('password');
}

if (!in_array($page, $routes, true)) {
    http_response_code(404);
    $pageTitle   = 'Page not found';
    $currentPage = '';
    require __DIR__ . '/views/components/header.php';
    render_page_head('Page not found');
    echo '<p>That page does not exist. <a href="' . e(page_url('dashboard')) . '">Go to the dashboard</a>.</p>';
    require __DIR__ . '/views/components/footer.php';
    exit;
}

require __DIR__ . '/views/pages/' . $page . '.php';