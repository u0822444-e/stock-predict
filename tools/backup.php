<?php
/**
 * tools/backup.php
 * Scheduled database backup. Command line only.
 *
 * Run it by hand to test:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\stock-predict\tools\backup.php
 *
 * Schedule it daily with Windows Task Scheduler (open Command Prompt as Administrator):
 *   schtasks /Create /TN "NFA Stock Backup" /SC DAILY /ST 02:00 ^
 *     /TR "C:\xampp\php\php.exe C:\xampp\htdocs\stock-predict\tools\backup.php" /RU SYSTEM
 *
 * The time given to /ST is what actually triggers the backup. The "Daily backup
 * time" setting only records when one is expected, so keep the two the same.
 * MySQL must be running when the task starts.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this script from the command line.');
}

require __DIR__ . '/../config/config.php';
require __DIR__ . '/../app/services/BackupService.php';

$pdo = db();
if (!$pdo) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] Backup failed: cannot connect to database '" . DB_NAME . "'.\n");
    exit(1);
}

$retention = 30;
try {
    $v = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'backup_retention_days'")->fetchColumn();
    if ($v !== false && (int) $v > 0) {
        $retention = (int) $v;
    }
} catch (Throwable $ex) {
    // settings table not available: keep the default
}

$r = BackupService::run($pdo, 'system', 'scheduled', $retention);

try {
    $pdo->prepare(
        'INSERT INTO audit_logs (username, action_type, action, module, ip_address, status, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())'
    )->execute([
        'system', 'other',
        $r['ok'] ? 'Created database backup ' . $r['file'] . ' (scheduled)' : 'Scheduled database backup failed: ' . mb_substr($r['message'], 0, 150),
        'System Health', 'cli', $r['ok'] ? 'success' : 'failed',
    ]);
} catch (Throwable $ex) {
    error_log('[backup cli] ' . $ex->getMessage());
}

if ($r['ok']) {
    echo '[' . date('Y-m-d H:i:s') . '] Backup created: ' . $r['file'] . ' (' . round($r['size'] / 1024) . " KB)\n";
    if ($r['pruned']) {
        echo '  Removed ' . $r['pruned'] . " old file(s).\n";
    }
    exit(0);
}

fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Backup failed: ' . $r['message'] . "\n");
exit(1);