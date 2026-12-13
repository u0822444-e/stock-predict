<?php
/**
 * config/config.php
 * Central settings for NFA Stock Prediction. Included once by app/helpers/helpers.php.
 *
 * To change a value on a particular machine (for example a database password on
 * the production server) create config/config.local.php and define() it there.
 * Values defined in that file win, and it should not be committed to version control.
 */
if (defined('APP_CONFIG_LOADED')) {
    return;
}
define('APP_CONFIG_LOADED', true);

$localConfig = __DIR__ . '/config.local.php';
if (is_file($localConfig)) {
    require $localConfig;
}

/* ---------- application ---------- */

defined('APP_NAME')    || define('APP_NAME', 'NFA Stock Prediction');
defined('APP_VERSION') || define('APP_VERSION', '1.0');
defined('APP_TIMEZONE') || define('APP_TIMEZONE', 'Asia/Manila');

/* Show PHP errors in the browser. Keep true on your own computer, set false on a live server. */
defined('APP_DEBUG') || define('APP_DEBUG', true);

/* URL of the project folder as seen by the browser (no trailing slash). */
defined('BASE_URL') || define('BASE_URL', '/stock-predict');

/* Folder paths */
defined('ROOT_PATH')   || define('ROOT_PATH', dirname(__DIR__));
defined('BACKUP_PATH') || define('BACKUP_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups');
defined('LOG_PATH')    || define('LOG_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs');

/* ---------- database (XAMPP defaults: user root, no password) ---------- */

defined('DB_HOST')    || define('DB_HOST', '127.0.0.1');
defined('DB_PORT')    || define('DB_PORT', '3306');
defined('DB_NAME')    || define('DB_NAME', 'stock_db');
defined('DB_USER')    || define('DB_USER', 'root');
defined('DB_PASS')    || define('DB_PASS', '');
defined('DB_CHARSET') || define('DB_CHARSET', 'utf8mb4');

/* ---------- runtime ---------- */

date_default_timezone_set(APP_TIMEZONE);

error_reporting(E_ALL);
ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('log_errors', '1');

/* Create the log folder on first use and keep it from being served by the web server. */
if (!is_dir(LOG_PATH)) {
    @mkdir(LOG_PATH, 0775, true);
}
if (is_dir(LOG_PATH) && is_writable(LOG_PATH)) {
    if (!is_file(LOG_PATH . '/.htaccess')) {
        @file_put_contents(LOG_PATH . '/.htaccess',
            "# Logs must never be downloaded directly.\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
    }
    ini_set('error_log', LOG_PATH . '/php-error.log');
}

/**
 * Shared PDO connection, created on first use.
 * Returns null (and logs the reason) when the database cannot be reached, so
 * pages can show a message instead of a fatal error.
 */
function db(): ?PDO
{
    static $pdo = false;

    if ($pdo === false) {
        try {
            $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
            $offset = (new DateTime('now', new DateTimeZone(APP_TIMEZONE)))->format('P');   // e.g. +08:00

            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);

            // Keep MySQL's NOW() in the same time zone as PHP. Done as a normal query
            // (not a driver constant) so it works on every PHP version.
            $pdo->exec("SET time_zone = '" . $offset . "'");
        } catch (PDOException $ex) {
            error_log('[db] Connection failed: ' . $ex->getMessage());
            $pdo = null;
        }
    }

    return $pdo;
}