<?php
/**
 * tools/create_admin.php
 * Creates the first System Administrator account. Command line only.
 *
 * Usage (Command Prompt):
 *   cd C:\xampp\htdocs\stock-predict
 *   C:\xampp\php\php.exe tools\create_admin.php admin "Your Full Name"
 *
 * A random password is generated and printed once. The script refuses to run
 * from a browser, and refuses to run if an administrator already exists.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this script from the command line.');
}

require __DIR__ . '/../config/config.php';

$username = trim($argv[1] ?? '');
$fullName = trim($argv[2] ?? 'System Administrator');
$role     = 'System Administrator';

if (!preg_match('/^[a-z][a-z0-9._-]{3,29}$/i', $username)) {
    fwrite(STDERR, "Usage: php tools\\create_admin.php <username> [\"Full Name\"]\n"
        . "Username: 4 to 30 characters, starts with a letter, letters/numbers/dot/dash/underscore only.\n");
    exit(1);
}

$pdo = db();
if (!$pdo) {
    fwrite(STDERR, "Could not connect to database '" . DB_NAME . "'. Is MySQL running in the XAMPP Control Panel, and does the database exist?\n");
    exit(1);
}

try {
    $pdo->query('SELECT 1 FROM users LIMIT 1');
} catch (Throwable $ex) {
    fwrite(STDERR, "The 'users' table does not exist in '" . DB_NAME . "'. Import schema-admin-pages.sql in phpMyAdmin first.\n");
    exit(1);
}

try {
    $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE role = ?');
    $st->execute([$role]);
    if ((int) $st->fetchColumn() > 0) {
        fwrite(STDERR, "An administrator already exists. Sign in with that account, or add users from the Users page.\n");
        exit(1);
    }

    $st = $pdo->prepare('SELECT 1 FROM users WHERE username = ?');
    $st->execute([$username]);
    if ($st->fetchColumn()) {
        fwrite(STDERR, "The username '$username' is already taken.\n");
        exit(1);
    }

    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    $password = '';
    for ($i = 0; $i < 12; $i++) {
        $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }

    $st = $pdo->prepare(
        'INSERT INTO users (username, full_name, role, password_hash, is_active, must_change_password, created_at)
         VALUES (?, ?, ?, ?, 1, 0, NOW())'
    );
    $st->execute([$username, $fullName, $role, password_hash($password, PASSWORD_DEFAULT)]);
} catch (Throwable $ex) {
    fwrite(STDERR, "Could not create the account: " . $ex->getMessage() . "\n"
        . "If your users table has different columns, compare it with schema-admin-pages.sql.\n");
    exit(1);
}

echo "Administrator created.\n";
echo "  Username: $username\n";
echo "  Password: $password\n";
echo "Write the password down now; it is not stored anywhere in readable form.\n";