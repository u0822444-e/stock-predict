<?php
/**
 * views/pages/health.php – system health and database backups (administrators only)
 *
 * Backups are written by app/services/BackupService.php into BACKUP_PATH
 * (config/config.php). Old files are removed after each backup according to
 * the "Keep backups for" setting.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_once __DIR__ . '/../../app/services/BackupService.php';
require_permission('health.view');

$pdo         = db();
$pageTitle   = 'System Health';
$currentPage = 'health';
$pageScripts = ['health.js'];

/* ---------- actions (run before any output) ---------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'backup') {
    if (!$pdo) {
        flash_set('danger', 'The database is not available, so no backup was made.');
        redirect('health');
    }
    if (!csrf_valid()) {
        flash_set('danger', 'The form expired. Reload the page and try again.');
        redirect('health');
    }

    $r = BackupService::run($pdo, current_user(), 'manual', (int) setting($pdo, 'backup_retention_days', '30'));

    if ($r['ok']) {
        audit_log($pdo, 'other', 'Created database backup ' . $r['file'] . ' (manual)', 'System Health');
        flash_set('success', 'Backup completed: ' . $r['file'] . ' (' . format_bytes($r['size']) . ').'
            . ($r['pruned'] ? ' ' . $r['pruned'] . ' old file' . ($r['pruned'] > 1 ? 's' : '') . ' removed by the retention setting.' : ''));
    } else {
        audit_log($pdo, 'other', 'Database backup failed: ' . mb_substr($r['message'], 0, 150), 'System Health', 'failed');
        flash_set('danger', 'Backup failed. ' . $r['message']);
    }
    redirect('health');
}

if ($pdo && isset($_GET['download'])) {
    $st = $pdo->prepare("SELECT file_name FROM backups WHERE id = ? AND status = 'success'");
    $st->execute([(int) $_GET['download']]);
    $name = (string) $st->fetchColumn();
    $full = BackupService::path($name);

    if (!$full) {
        flash_set('danger', 'That backup file is no longer available.');
        redirect('health');
    }

    audit_log($pdo, 'other', 'Downloaded backup file ' . $name, 'System Health');
    while (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($full));
    header('X-Content-Type-Options: nosniff');
    readfile($full);
    exit;
}

/* ---------- checks ---------- */

$root   = dirname(__DIR__, 2);   // views/pages -> project root
$checks = [];
$add = function (string $name, string $level, string $detail) use (&$checks) {
    $checks[] = ['name' => $name, 'level' => $level, 'detail' => $detail];
};

$add('PHP version', version_compare(PHP_VERSION, '8.2', '>=') ? 'ok' : 'warn',
    PHP_VERSION . (version_compare(PHP_VERSION, '8.2', '>=') ? '' : '. This version no longer receives security fixes; plan an upgrade.'));

$missing = [];
foreach (['pdo_mysql', 'mbstring', 'json', 'openssl'] as $ext) {
    if (!extension_loaded($ext)) {
        $missing[] = $ext;
    }
}
$add('PHP extensions', $missing ? 'bad' : 'ok',
    $missing ? 'Missing: ' . implode(', ', $missing) : 'pdo_mysql, mbstring, json and openssl are loaded');

$displayErrors = strtolower((string) ini_get('display_errors'));
$errorsShown   = in_array($displayErrors, ['1', 'on', 'true', 'stdout', 'yes'], true);
$add('Error display', $errorsShown ? 'warn' : 'ok',
    $errorsShown
        ? 'display_errors is on. Turn it off in production so errors are logged instead of shown to users.'
        : 'Errors are logged, not shown to users');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$add('Connection security', $https ? 'ok' : 'warn',
    $https ? 'This page was served over HTTPS' : 'This page was served over plain HTTP. Passwords and sessions are sent unencrypted.');

$dbVersion       = null;
$backups         = [];
$tableRows       = [];
$backupColsOk    = true;
$retentionDays   = (int) setting($pdo, 'backup_retention_days', '30');

if (!$pdo) {
    $add('Database', 'bad', 'Could not connect to the database. Check config/config.php and that MySQL is running.');
} else {
    try {
        $t0 = microtime(true);
        $pdo->query('SELECT 1');
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $dbVersion = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $add('Database', $ms > 500 ? 'warn' : 'ok', 'Connected, ' . $ms . ' ms response' . ($ms > 500 ? ' (slow)' : '') . '. Server ' . $dbVersion);

        $dbNow = strtotime((string) $pdo->query('SELECT NOW()')->fetchColumn());
        $drift = abs($dbNow - time());
        $add('Clock match', $drift > 120 ? 'warn' : 'ok',
            $drift > 120
                ? 'The database time differs from the application time by ' . $drift . ' seconds, so dashboard figures and timestamps will be off.'
                : 'Database and application times agree');

        try {
            $backups = $pdo->query(
                'SELECT id, created_at, status, size_bytes, file_name, created_by, backup_type, message
                 FROM backups ORDER BY created_at DESC, id DESC LIMIT 10'
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ex) {
            $backupColsOk = false;
            $backups = $pdo->query('SELECT id, created_at, status, size_bytes FROM backups ORDER BY created_at DESC, id DESC LIMIT 10')
                ->fetchAll(PDO::FETCH_ASSOC);
            foreach ($backups as &$row) {
                $row += ['file_name' => null, 'created_by' => '', 'backup_type' => 'manual', 'message' => null];
            }
            unset($row);
        }

        if (!$backupColsOk) {
            $add('Backup table', 'bad', 'The backups table is missing columns used by the backup feature. Run schema-backup-update.sql in phpMyAdmin.');
        }

        if (!$backups) {
            $add('Latest backup', 'bad', 'No backup has been recorded. Use "Back up now" below.');
        } else {
            $b   = $backups[0];
            $ts  = strtotime($b['created_at']);
            $age = time() - $ts;
            if ($b['status'] !== 'success') {
                $add('Latest backup', 'bad', 'The last attempt failed on ' . date('M j, Y g:i A', $ts) . '.');
            } elseif ($age > 36 * 3600) {
                $add('Latest backup', 'warn', 'Last success was ' . time_ago($ts) . '. A daily backup is expected.');
            } else {
                $add('Latest backup', 'ok', date('M j, Y g:i A', $ts) . ' (' . time_ago($ts) . ', ' . format_bytes((int) $b['size_bytes']) . ')');
            }
        }

        foreach (['users', 'audit_logs', 'backups', 'settings'] as $table) {   // fixed list, safe to interpolate
            try {
                $tableRows[$table] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
            } catch (Throwable $ex) {
                $tableRows[$table] = null;
            }
        }
        $missingTables = array_keys(array_filter($tableRows, function ($v) {
            return $v === null;
        }));
        if ($missingTables) {
            $add('Database tables', 'bad', 'Missing or unreadable: ' . implode(', ', $missingTables));
        }
    } catch (Throwable $ex) {
        error_log('[health] ' . $ex->getMessage());
        $add('Database', 'bad', 'The connection failed or a query returned an error. See the server log.');
    }
}

/* Folders. The backup folder is created by the first backup; the log folder by config.php on any request. */
$dirs = [
    'Backup folder' => [BACKUP_PATH, 'Does not exist yet: ' . BACKUP_PATH . ' (it is created by the first backup)'],
    'Log folder'    => [LOG_PATH, 'Could not be created: ' . LOG_PATH . '. Create it yourself or check folder permissions, otherwise PHP errors are not saved.'],
];
foreach ($dirs as $label => [$path, $missingMsg]) {
    if (!is_dir($path)) {
        $add($label, 'warn', $missingMsg);
    } elseif (!is_writable($path)) {
        $add($label, 'bad', 'The web server cannot write to ' . $path);
    } else {
        $add($label, 'ok', $path . ' is writable');
    }
}

$backupReal = @realpath(BACKUP_PATH);
$docRoot    = @realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
if ($backupReal && $docRoot && stripos($backupReal, $docRoot) === 0) {
    $protected = is_file($backupReal . DIRECTORY_SEPARATOR . '.htaccess');
    $add('Backup access', $protected ? 'ok' : 'warn',
        $protected
            ? 'The backup folder is inside the web folder but blocked by .htaccess. A folder outside htdocs is safer: set BACKUP_PATH in config/config.local.php.'
            : 'The backup folder is inside the web folder with no .htaccess, so files could be downloaded by URL. Run a backup (it adds the protection) or move the folder outside htdocs.');
}

$free  = @disk_free_space($root);
$total = @disk_total_space($root);
if ($free !== false && $total) {
    $pct = $free / $total * 100;
    $add('Disk space', $pct < 5 ? 'bad' : ($pct < 10 ? 'warn' : 'ok'),
        format_bytes((int) $free) . ' free of ' . format_bytes((int) $total) . ' (' . round($pct) . '% free)');
}

$counts = array_count_values(array_column($checks, 'level'));
$nBad   = $counts['bad'] ?? 0;
$nWarn  = $counts['warn'] ?? 0;
$labels = ['ok' => 'OK', 'warn' => 'Warning', 'bad' => 'Problem'];
$cls    = ['ok' => 'st-ok', 'warn' => 'st-warn', 'bad' => 'st-bad'];

require __DIR__ . '/../components/header.php';

render_page_head(
    'System Health',
    '<span class="d-none d-sm-inline">Checked ' . e(date('M j, Y g:i:s A')) . ' &nbsp;|&nbsp; <a href="' . e(page_url('health')) . '">Run checks again</a></span>'
);
render_flash();
?>

    <?php if ($nBad): ?>
        <div class="alert alert-danger py-2 mb-3" role="alert">
            <strong><?= (int) $nBad ?> check<?= $nBad > 1 ? 's' : '' ?> failed.</strong>
            <?= $nWarn ? (int) $nWarn . ' more need attention.' : '' ?>
        </div>
    <?php elseif ($nWarn): ?>
        <div class="alert alert-warning py-2 mb-3" role="alert">
            <strong><?= (int) $nWarn ?> check<?= $nWarn > 1 ? 's need' : ' needs' ?> attention.</strong> Nothing is failing.
        </div>
    <?php else: ?>
        <div class="alert alert-success py-2 mb-3" role="status">All checks passed.</div>
    <?php endif; ?>

    <section class="card mb-3" aria-labelledby="checks-h">
        <div class="card-header"><h2 id="checks-h" class="card-heading">Checks</h2></div>
        <div class="table-responsive">
            <table class="table table-sm mb-0 check-table">
                <thead>
                <tr><th>Check</th><th>Result</th><th>Details</th></tr>
                </thead>
                <tbody>
                <?php foreach ($checks as $c): ?>
                    <tr>
                        <td class="text-nowrap"><?= e($c['name']) ?></td>
                        <td><span class="st <?= e($cls[$c['level']]) ?>"><?= e($labels[$c['level']]) ?></span></td>
                        <td><?= e($c['detail']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="card mb-3" aria-labelledby="bk-h">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 id="bk-h" class="card-heading">Database backups</h2>
            <form method="post" id="backup-form" class="mb-0">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="backup">
                <button type="submit" class="btn btn-sm btn-primary"<?= (!$pdo || !$backupColsOk) ? ' disabled' : '' ?>>Back up now</button>
            </form>
        </div>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead>
                <tr>
                    <th>Created</th>
                    <th>Type</th>
                    <th>By</th>
                    <th>Result</th>
                    <th class="text-end">Size</th>
                    <th>File</th>
                </tr>
                </thead>
                <tbody>
                <?php if (!$backups): ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No backups recorded yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($backups as $b):
                    $ok   = $b['status'] === 'success';
                    $path = ($ok && $b['file_name']) ? BackupService::path((string) $b['file_name']) : null; ?>
                    <tr>
                        <td class="text-nowrap"><?= e(date('M j, Y g:i A', strtotime($b['created_at']))) ?></td>
                        <td><?= e($b['backup_type'] === 'scheduled' ? 'Scheduled' : 'Manual') ?></td>
                        <td><?= $b['created_by'] !== '' ? e($b['created_by']) : '<span class="text-muted">Unknown</span>' ?></td>
                        <td>
                            <span class="st <?= $ok ? 'st-ok' : 'st-bad' ?>"><?= $ok ? 'Success' : 'Failed' ?></span>
                            <?php if (!$ok && $b['message']): ?>
                                <div class="text-muted small"><?= e($b['message']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap"><?= $ok && (int) $b['size_bytes'] > 0 ? e(format_bytes((int) $b['size_bytes'])) : '<span class="text-muted">None</span>' ?></td>
                        <td class="text-nowrap">
                            <?php if ($path): ?>
                                <a href="<?= e(page_url('health', ['download' => (int) $b['id']])) ?>">Download</a>
                            <?php elseif ($ok && !$b['file_name']): ?>
                                <span class="text-muted">Removed</span>
                            <?php elseif ($ok): ?>
                                <span class="text-muted">File missing</span>
                            <?php else: ?>
                                <span class="text-muted">None</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer text-muted small">
            Files are kept for <?= (int) $retentionDays ?> days (Settings, "Keep backups for"); the newest successful backup is never deleted.
            To restore, import the .sql file in phpMyAdmin (unzip .gz first). Backups contain password hashes, so store copies securely.
        </div>
    </section>

    <section class="card" aria-labelledby="env-h">
        <div class="card-header"><h2 id="env-h" class="card-heading">Environment</h2></div>
        <table class="table table-sm status-table mb-0">
            <tbody>
            <tr><th scope="row">Web server</th><td><?= e($_SERVER['SERVER_SOFTWARE'] ?? 'Unknown') ?></td></tr>
            <tr><th scope="row">PHP interface</th><td><?= e(PHP_SAPI) ?></td></tr>
            <tr><th scope="row">Memory limit</th><td><?= e(ini_get('memory_limit')) ?></td></tr>
            <tr><th scope="row">Upload limit</th><td><?= e(ini_get('upload_max_filesize')) ?></td></tr>
            <tr><th scope="row">Time zone</th><td><?= e(date_default_timezone_get()) ?></td></tr>
            <?php foreach ($tableRows as $table => $n): ?>
                <tr>
                    <th scope="row">Rows in <?= e($table) ?></th>
                    <td><?= $n === null ? '<span class="st st-bad">Unreadable</span>' : e(number_format($n)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

<?php require __DIR__ . '/../components/footer.php'; ?>