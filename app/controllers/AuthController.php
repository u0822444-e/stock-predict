<?php
/**
 * app/controllers/AuthController.php
 * Sign-in, sign-out and per-request session checks.
 *
 * Session keys set on sign-in:
 *   user_id, user (username), full_name, role, must_change_password, last_seen
 *
 * Uses these rows from the settings table (defaults in brackets):
 *   session_timeout_min [30], max_failed_logins [5], lockout_minutes [15]
 */
class AuthController
{
    /**
     * True when a valid, current session exists. Re-reads the account on every
     * request so deactivation and role changes take effect immediately.
     */
    public static function check(?PDO $pdo): bool
    {
        if (empty($_SESSION['user_id'])) {
            return false;
        }
        if (!$pdo) {
            return false;
        }

        try {
            $timeout = max(5, (int) setting($pdo, 'session_timeout_min', '30')) * 60;
            if (isset($_SESSION['last_seen']) && (time() - (int) $_SESSION['last_seen']) > $timeout) {
                self::clear();
                flash_set('info', 'You were signed out after ' . (int) ($timeout / 60) . ' minutes of inactivity.');
                return false;
            }

            $st = $pdo->prepare('SELECT username, full_name, role, is_active, must_change_password FROM users WHERE id = ?');
            $st->execute([(int) $_SESSION['user_id']]);
            $u = $st->fetch(PDO::FETCH_ASSOC);

            if (!$u || (int) $u['is_active'] !== 1) {
                self::clear();
                flash_set('danger', 'This account is no longer active. Contact an administrator.');
                return false;
            }

            $_SESSION['user']                 = $u['username'];
            $_SESSION['full_name']            = $u['full_name'];
            $_SESSION['role']                 = $u['role'];
            $_SESSION['must_change_password'] = (int) $u['must_change_password'] === 1;
            $_SESSION['last_seen']            = time();

            // Record activity at most once a minute (drives "Active sessions").
            if (time() - (int) ($_SESSION['activity_written'] ?? 0) >= 60) {
                $pdo->prepare('UPDATE users SET last_activity_at = NOW() WHERE id = ?')->execute([(int) $_SESSION['user_id']]);
                $_SESSION['activity_written'] = time();
            }
            return true;
        } catch (Throwable $ex) {
            error_log('[auth] ' . $ex->getMessage());
            return false;
        }
    }

    /**
     * Handle the login form. Returns an error message, or null when nothing
     * was submitted. On success it redirects and does not return.
     */
    public static function handleLogin(?PDO $pdo): ?string
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return null;
        }
        if (!csrf_valid()) {
            return 'The form expired. Reload the page and try again.';
        }
        if (!$pdo) {
            return 'The system cannot reach the database. Try again shortly.';
        }

        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        if ($username === '' || $password === '') {
            return 'Enter your username and password.';
        }

        try {
            $lockMin = max(1, (int) setting($pdo, 'lockout_minutes', '15'));
            $maxFail = max(1, (int) setting($pdo, 'max_failed_logins', '5'));

            if (self::isLocked($pdo, $username, $maxFail, $lockMin)) {
                audit_log($pdo, 'other', 'Sign-in blocked (too many failed attempts)', 'Authentication', 'failed', $username);
                return 'Too many failed attempts. Try again in about ' . $lockMin . ' minutes.';
            }

            $st = $pdo->prepare(
                'SELECT id, username, full_name, role, password_hash, is_active, must_change_password
                 FROM users WHERE username = ?'
            );
            $st->execute([$username]);
            $u = $st->fetch(PDO::FETCH_ASSOC);

            if (!$u || !password_verify($password, $u['password_hash'])) {
                audit_log($pdo, 'login_failed', 'Failed sign-in (wrong username or password)', 'Authentication', 'failed', $username);
                return 'Incorrect username or password.';
            }
            if ((int) $u['is_active'] !== 1) {
                audit_log($pdo, 'other', 'Sign-in refused (inactive account)', 'Authentication', 'failed', $u['username']);
                return 'This account is inactive. Contact an administrator.';
            }

            if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), (int) $u['id']]);
            }

            session_regenerate_id(true);
            $_SESSION['user_id']              = (int) $u['id'];
            $_SESSION['user']                 = $u['username'];
            $_SESSION['full_name']            = $u['full_name'];
            $_SESSION['role']                 = $u['role'];
            $_SESSION['must_change_password'] = (int) $u['must_change_password'] === 1;
            $_SESSION['last_seen']            = time();
            $_SESSION['activity_written']     = time();

            $pdo->prepare('UPDATE users SET last_login_at = NOW(), last_activity_at = NOW() WHERE id = ?')
                ->execute([(int) $u['id']]);
            audit_log($pdo, 'login', 'Signed in', 'Authentication');

            redirect($_SESSION['must_change_password'] ? 'password' : landing_page());
        } catch (Throwable $ex) {
            error_log('[auth] ' . $ex->getMessage());
            return 'Sign-in is unavailable right now. Try again shortly.';
        }
        return null;
    }

    public static function logout(?PDO $pdo): void
    {
        if (!empty($_SESSION['user_id'])) {
            audit_log($pdo, 'other', 'Signed out', 'Authentication');
        }
        self::clear();
        flash_set('success', 'You have been signed out.');
        redirect('login');
    }

    /** Failed attempts since the last successful sign-in, inside the lockout window. */
    private static function isLocked(PDO $pdo, string $username, int $maxFail, int $lockMin): bool
    {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM audit_logs
             WHERE username = ? AND action_type = 'login_failed'
               AND created_at >= NOW() - INTERVAL " . (int) $lockMin . " MINUTE
               AND created_at > COALESCE(
                    (SELECT MAX(created_at) FROM audit_logs WHERE username = ? AND action_type = 'login'),
                    '1970-01-01')"
        );
        $u = substr($username, 0, 30);
        $st->execute([$u, $u]);
        return (int) $st->fetchColumn() >= $maxFail;
    }

    /** Drop the sign-in but keep the session (so flash messages still show). */
    private static function clear(): void
    {
        foreach (['user_id', 'user', 'full_name', 'role', 'must_change_password', 'last_seen', 'activity_written'] as $key) {
            unset($_SESSION[$key]);
        }
        session_regenerate_id(true);
    }
}