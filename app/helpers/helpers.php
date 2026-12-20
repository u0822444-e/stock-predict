<?php
/**
 * app/helpers/helpers.php
 * Shared helpers for the administrator pages. Every page includes this first.
 * Written for PHP 7.4 or newer.
 */
require_once __DIR__ . '/../../config/config.php';   // constants, time zone and db()
//require_once __DIR__ . '/../../libs/PHPMailer/language/phpmailer.lang-st_br.php';


if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/* Role that may open the administrator pages. Change it here if your login
   stores the role under a different name. */
if (!defined('ADMIN_ROLE')) {
    define('ADMIN_ROLE', 'System Administrator');
}
if (!defined('MANAGEMENT_ROLE')) {
    define('MANAGEMENT_ROLE', 'Management');
}
if (!defined('ENCODER_ROLE')) {
    define('ENCODER_ROLE', 'Encoder');
}
if (!defined('WINDOW_ROLE')) {
    define('WINDOW_ROLE', 'Window Staff');
}
if (!defined('RESERVATION_ROLE')) {
    define('RESERVATION_ROLE', 'Reservation Staff');
}
if (!defined('USER_ROLES')) {
    define('USER_ROLES', [ADMIN_ROLE, MANAGEMENT_ROLE, ENCODER_ROLE, WINDOW_ROLE, RESERVATION_ROLE]);
}

$baseUrl = BASE_URL;
$GLOBALS['baseUrl'] = $baseUrl;

/* ---------- output and URLs ---------- */

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function app_base(): string
{
    return BASE_URL;
}

/** Build an index.php?page=... URL. Empty parameters are dropped. */
function page_url(string $slug, array $params = []): string
{
    $params = array_filter($params, function ($v) {
        return $v !== '' && $v !== null;
    });
    return app_base() . '/index.php?' . http_build_query(array_merge(['page' => $slug], $params));
}

function redirect(string $slug, array $params = []): void
{
    header('Location: ' . page_url($slug, $params));
    exit;
}

/* ---------- session, access and CSRF ---------- */

function current_user(): string
{
    return (string) ($_SESSION['user'] ?? '');
}

function current_role(): string
{
    return (string) ($_SESSION['role'] ?? '');
}

/**
 * What each role may do. Pages ask can('users.manage'), never "is this an admin?",
 * so changing who may do what is a one-line edit here.
 *
 * Window Staff (queue.release) work the Window page: they call numbers
 * and release rice, which takes it out of stock.
 */
function role_permissions(string $role): array
{
    static $map = null;
    if ($map === null) {
        $map = [
            ADMIN_ROLE => [
                'dashboard.view', 'users.manage',
                'logs.view', 'logs.technical', 'logs.export',
                'settings.business', 'settings.security',
                'health.view', 'backup.run', 'display.manage',
            ],
            MANAGEMENT_ROLE => [
                'dashboard.view', 'forecast.view', 'history.manage', 'inventory.view', 'inventory.void', 'reservations.view', 'queue.view', 'display.manage',
                'users.manage', 'logs.view', 'settings.business',
            ],
            ENCODER_ROLE     => ['inventory.entry'],   // enters weighings; voids only their own entries from today
            WINDOW_ROLE      => ['queue.release'],
            RESERVATION_ROLE => ['reservations.manage'],
        ];
    }
    return $map[$role] ?? [];
}

function can(string $permission): bool
{
    return in_array($permission, role_permissions(current_role()), true);
}

/** True when the signed-in role has at least one of the permissions. */
function can_any(array $permissions): bool
{
    foreach ($permissions as $permission) {
        if (can($permission)) {
            return true;
        }
    }
    return false;
}

/** First page a signed-in user should see. */
function landing_page(): string
{
    if (can('forecast.view')) {
        return 'forecast';
    }
    if (can('inventory.entry')) {
        return 'inventory';
    }
    if (can('reservations.manage')) {
        return 'reservations';
    }
    if (can('queue.release')) {
        return 'window';
    }
    return can('dashboard.view') ? 'dashboard' : 'home';
}

function access_denied(): void
{
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Access denied</title></head>'
        . '<body style="font-family:system-ui,Arial,sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem">'
        . '<h1 style="font-size:1.3rem">Access denied</h1>'
        . '<p>Your account does not have permission to open this page.</p>'
        . '<p><a href="' . e(app_base()) . '/index.php">Return to the home page</a> | '
        . '<form method="post" action="' . e(page_url('logout')) . '" style="display:inline">' . csrf_field()
        . '<button type="submit" style="background:none;border:0;padding:0;color:#3D5284;text-decoration:underline;cursor:pointer;font:inherit">Sign out</button>'
        . '</form></p></body></html>';
    exit;
}

/** Stop unless the role has at least one of the given permissions. */
function require_permission(string ...$permissions): void
{
    if (!can_any($permissions)) {
        access_denied();
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_valid(): bool
{
    return isset($_POST['csrf'], $_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], (string) $_POST['csrf']);
}

/* ---------- flash messages ---------- */

function flash_set(string $type, string $message): void
{
    $_SESSION['flash'][] = [$type, $message];
}

function flash_take(): array
{
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $items;
}

function render_flash(): void
{
    foreach (flash_take() as [$type, $message]) {
        echo '<div class="alert alert-' . e($type) . ' py-2 mb-3" role="alert">' . e($message) . '</div>';
    }
}

/* ---------- formatting ---------- */

function time_ago(int $ts): string
{
    $diff = time() - $ts;
    if ($diff < 60) {
        return 'just now';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' min ago';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' hr ago';
    }
    $days = (int) floor($diff / 86400);
    return $days . ' day' . ($days > 1 ? 's' : '') . ' ago';
}

function format_bytes(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $n = (float) $bytes;
    while ($n >= 1024 && $i < count($units) - 1) {
        $n /= 1024;
        $i++;
    }
    return round($n, $i ? 1 : 0) . ' ' . $units[$i];
}

/** Escape a value for use inside a LIKE pattern, wrapped in wildcards. */
function like_pattern(string $value): string
{
    return '%' . addcslashes($value, '\\%_') . '%';
}

/* ---------- layout pieces ---------- */

/**
 * Breadcrumb and page title. $rightHtml is trusted HTML (escape it yourself).
 */
function render_page_head(string $title, string $rightHtml = ''): void
{
    echo '<nav aria-label="Breadcrumb"><ol class="breadcrumb mb-1">'
        . '<li class="breadcrumb-item"><a href="' . e(app_base()) . '/index.php">Home</a></li>'
        . '<li class="breadcrumb-item active" aria-current="page">' . e($title) . '</li>'
        . '</ol></nav>';
    echo '<div class="d-flex justify-content-between align-items-baseline mb-3">'
        . '<h1 class="page-title">' . e($title) . '</h1>'
        . '<div class="page-meta">' . $rightHtml . '</div></div>';
}

function paginate(int $total, int $page, int $perPage): array
{
    $pages = max(1, (int) ceil($total / $perPage));
    $page  = min(max(1, $page), $pages);
    $offset = ($page - 1) * $perPage;
    return [
        'total'  => $total,
        'page'   => $page,
        'pages'  => $pages,
        'per'    => $perPage,
        'offset' => $offset,
        'from'   => $total ? $offset + 1 : 0,
        'to'     => min($total, $page * $perPage),
    ];
}

function render_pagination(array $p, string $slug, array $params = []): void
{
    if ($p['pages'] <= 1) {
        return;
    }
    $start = max(1, $p['page'] - 2);
    $end   = min($p['pages'], $start + 4);
    $start = max(1, $end - 4);

    $item = function (string $label, int $n, bool $disabled = false, bool $active = false) use ($slug, $params) {
        $cls  = 'page-item' . ($disabled ? ' disabled' : '') . ($active ? ' active' : '');
        $href = $disabled ? '#' : e(page_url($slug, array_merge($params, ['p' => $n])));
        $aria = $active ? ' aria-current="page"' : '';
        echo '<li class="' . $cls . '"><a class="page-link" href="' . $href . '"' . $aria . '>' . e($label) . '</a></li>';
    };

    echo '<nav aria-label="Pages"><ul class="pagination pagination-sm mb-0">';
    $item('Previous', $p['page'] - 1, $p['page'] <= 1);
    for ($i = $start; $i <= $end; $i++) {
        $item((string) $i, $i, false, $i === $p['page']);
    }
    $item('Next', $p['page'] + 1, $p['page'] >= $p['pages']);
    echo '</ul></nav>';
}

/* ---------- data helpers ---------- */

/** Write one row to the audit trail. Never throws; a logging failure must not break the page. */
function audit_log(?PDO $pdo, string $type, string $action, string $module, string $status = 'success', ?string $username = null): void
{
    if (!$pdo) {
        return;
    }
    try {
        $st = $pdo->prepare(
            'INSERT INTO audit_logs (username, action_type, action, module, ip_address, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())'
        );
        $st->execute([substr($username ?? current_user(), 0, 30), $type, $action, $module, $_SERVER['REMOTE_ADDR'] ?? '', $status]);
    } catch (Throwable $ex) {
        error_log('[audit_log] ' . $ex->getMessage());
    }
}

/** Random temporary password without look-alike characters (0/O, 1/l/I). */
function generate_password(int $length = 12): string
{
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

/** Read one value from the settings table (cached for the request). */
function setting(?PDO $pdo, string $key, string $default = ''): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        if ($pdo) {
            try {
                $cache = $pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
            } catch (Throwable $ex) {
                error_log('[setting] ' . $ex->getMessage());
            }
        }
    }
    return isset($cache[$key]) ? (string) $cache[$key] : $default;
}