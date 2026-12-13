<?php
/**
 * views/pages/dashboard.php – loaded by public/index.php (signed-in users only)
 *
 * Uses the PDO connection from db() (config/config.php). If the database
 * cannot be reached, the page shows clearly labelled sample data.
 * Table definitions are in database/schema.sql.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_permission('dashboard.view');

$pdo         = db();
$isTech      = can('health.view');   // IT administrator: sees database, backup and sign-in security figures
$pageTitle   = 'Dashboard';
$currentPage = 'dashboard';
$pageScripts = ['chart.umd.min.js', 'dashboard.js'];

/* ---------- data ---------- */

$dbOnline     = false;
$dbLatencyMs  = null;
$totalUsers   = 0;
$activeUsers  = 0;
$activeSess   = 0;
$failedLogins = 0;
$lastBackup   = null;   // ['created_at' => ts, 'status' => string, 'size' => int]
$roleCounts   = [];     // role => count
$activityRaw  = [];     // 'Y-m-d' => ['logins' => n, 'edits' => n]
$recentLogs   = [];
$isSample     = false;

if ($pdo) {
    try {
        $t0 = microtime(true);
        $pdo->query('SELECT 1');
        $dbLatencyMs = (int) round((microtime(true) - $t0) * 1000);
        $dbOnline = true;

        $row = $pdo->query('SELECT COUNT(*) AS total, COALESCE(SUM(is_active = 1), 0) AS active FROM users')->fetch(PDO::FETCH_ASSOC);
        $totalUsers  = (int) $row['total'];
        $activeUsers = (int) $row['active'];

        $activeSess = (int) $pdo->query(
            'SELECT COUNT(*) FROM users WHERE is_active = 1 AND last_activity_at >= NOW() - INTERVAL 15 MINUTE'
        )->fetchColumn();

        $failedLogins = (int) $pdo->query(
            "SELECT COUNT(*) FROM audit_logs WHERE action_type = 'login_failed' AND created_at >= NOW() - INTERVAL 1 DAY"
        )->fetchColumn();

        $b = $pdo->query('SELECT created_at, status, size_bytes FROM backups ORDER BY created_at DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if ($b) {
            $lastBackup = [
                'created_at' => strtotime($b['created_at']),
                'status'     => $b['status'],
                'size'       => (int) $b['size_bytes'],
            ];
        }

        $roleCounts = $pdo->query(
            'SELECT role, COUNT(*) AS c FROM users WHERE is_active = 1 GROUP BY role ORDER BY c DESC'
        )->fetchAll(PDO::FETCH_KEY_PAIR);

        $stmt = $pdo->query(
            "SELECT DATE(created_at) AS d,
                    SUM(action_type = 'login') AS logins,
                    SUM(action_type IN ('create','update','delete')) AS edits
             FROM audit_logs
             WHERE created_at >= CURDATE() - INTERVAL 6 DAY
             GROUP BY DATE(created_at)"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $activityRaw[$r['d']] = ['logins' => (int) $r['logins'], 'edits' => (int) $r['edits']];
        }

        $recentLogs = $pdo->query(
            'SELECT username, action, module, ip_address, status, created_at
             FROM audit_logs' . ($isTech ? '' : " WHERE module <> 'System Health'") . ' ORDER BY created_at DESC, id DESC LIMIT 10'
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) {
        error_log('[dashboard] ' . $ex->getMessage());
        $dbOnline = false;
    }
} else {
    // Sample data for layout review only.
    $isSample     = true;
    $dbOnline     = true;
    $dbLatencyMs  = 9;
    $totalUsers   = 26;
    $activeUsers  = 24;
    $activeSess   = 7;
    $failedLogins = 4;
    $lastBackup   = ['created_at' => strtotime('today 02:00'), 'status' => 'success', 'size' => 48234496];
    $roleCounts   = ['Window Staff' => 9, 'Encoder' => 8, 'Management' => 5, 'System Administrator' => 2];
    $sampleActs   = [[14, 9], [17, 22], [16, 14], [19, 27], [18, 31], [4, 2], [0, 0]];
    foreach ($sampleActs as $i => [$l, $ed]) {
        $activityRaw[date('Y-m-d', strtotime('-' . (6 - $i) . ' day'))] = ['logins' => $l, 'edits' => $ed];
    }
    $recentLogs = [
        ['username' => 'rsantos',   'action' => 'Updated Window 2 operating hours', 'module' => 'System Settings', 'ip_address' => '10.10.4.21', 'status' => 'success', 'created_at' => date('Y-m-d H:i:s', strtotime('-12 minutes'))],
        ['username' => 'mdelacruz', 'action' => 'Recorded incoming stock, 500 bags', 'module' => 'Inventory',       'ip_address' => '10.10.4.35', 'status' => 'success', 'created_at' => date('Y-m-d H:i:s', strtotime('-48 minutes'))],
        ['username' => 'jbautista', 'action' => 'Released reservation #1004',        'module' => 'Queueing',        'ip_address' => '10.10.5.12', 'status' => 'success', 'created_at' => date('Y-m-d H:i:s', strtotime('-2 hours'))],
        ['username' => 'cnavarro',  'action' => 'Login failed (wrong password)',     'module' => 'Authentication',  'ip_address' => '10.10.5.40', 'status' => 'failed',  'created_at' => date('Y-m-d H:i:s', strtotime('-3 hours'))],
        ['username' => 'cnavarro',  'action' => 'Login failed (wrong password)',     'module' => 'Authentication',  'ip_address' => '10.10.5.40', 'status' => 'failed',  'created_at' => date('Y-m-d H:i:s', strtotime('-3 hours -2 minutes'))],
        ['username' => 'lreyes',    'action' => 'Exported monthly stock report',     'module' => 'Reports',         'ip_address' => '10.10.2.8',  'status' => 'success', 'created_at' => date('Y-m-d H:i:s', strtotime('-5 hours'))],
    ];
}

/* Fill every one of the last 7 days so the chart has no gaps. */
$chartLabels = $chartLogins = $chartEdits = [];
for ($i = 6; $i >= 0; $i--) {
    $key = date('Y-m-d', strtotime("-$i day"));
    $chartLabels[] = date('D j', strtotime($key));
    $chartLogins[] = $activityRaw[$key]['logins'] ?? 0;
    $chartEdits[]  = $activityRaw[$key]['edits']  ?? 0;
}

$footerInline = 'window.DASH = ' . json_encode([
    'labels' => $chartLabels,
    'logins' => $chartLogins,
    'edits'  => $chartEdits,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';';

/* ---------- alerts: only what needs attention ---------- */

$alerts = [];
if (!$dbOnline) {
    $alerts[] = ['danger', 'The database is not responding.', 'Check the connection details and the database service.', 'health', 'System Health'];
}
if ($dbOnline && !$lastBackup) {
    $alerts[] = ['danger', 'No backup has been recorded.', 'Run one from System Health and check the scheduled job.', 'health', 'System Health'];
} elseif ($lastBackup && $lastBackup['status'] !== 'success') {
    $alerts[] = ['danger', 'The last backup failed (' . date('M j, g:i A', $lastBackup['created_at']) . ').', 'Data is not protected until a backup completes.', 'health', 'System Health'];
} elseif ($lastBackup && (time() - $lastBackup['created_at']) > 36 * 3600) {
    $alerts[] = ['warning', 'The last successful backup was ' . time_ago($lastBackup['created_at']) . '.', 'Scheduled backups are expected daily.', 'health', 'System Health'];
}
if ($failedLogins >= 3) {
    $alerts[] = ['warning', $failedLogins . ' failed login attempts in the last 24 hours.', 'Review the audit log for repeated attempts on the same account.', 'logs', 'Audit Logs'];
}

if (!$isTech) {
    $alerts = [];   // database, backup and failed-login alerts are for the IT administrator
}

$roleTotal = array_sum($roleCounts) ?: 1;

require __DIR__ . '/../components/header.php';

render_page_head(
    'Dashboard',
    '<span class="d-none d-sm-inline">As of ' . e(date('M j, Y g:i A'))
    . ' &nbsp;|&nbsp; <a href="' . e(page_url('dashboard')) . '">Refresh</a></span>'
);
?>

    <?php if ($isSample): ?>
        <div class="alert alert-secondary py-2 mb-3" role="note">
            Could not connect to the database, so the figures below are sample data. Check config/config.php and that MySQL is running.
        </div>
    <?php endif; ?>

    <?php foreach ($alerts as [$level, $headline, $detail, $slug, $linkLabel]): ?>
        <div class="alert alert-<?= e($level) ?> d-flex justify-content-between align-items-center py-2 mb-2" role="alert">
            <div><strong><?= e($headline) ?></strong> <?= e($detail) ?></div>
            <a class="alert-link ms-3 text-nowrap" href="<?= e(page_url($slug)) ?>"><?= e($linkLabel) ?></a>
        </div>
    <?php endforeach; ?>

    <div class="row g-3 mt-0 mb-3">
        <div class="col-lg-4">
            <section class="card h-100" aria-labelledby="status-h">
                <div class="card-header"><h2 id="status-h" class="card-heading"><?= $isTech ? 'System status' : 'Staff overview' ?></h2></div>
                <table class="table table-sm status-table mb-0">
                    <tbody>
                    <?php if ($isTech): ?>
                    <tr>
                        <th scope="row">Database</th>
                        <td>
                            <?php if ($dbOnline): ?>
                                <span class="st st-ok">Online</span>
                                <span class="text-muted">(<?= (int) $dbLatencyMs ?> ms)</span>
                            <?php else: ?>
                                <span class="st st-bad">Unreachable</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Last backup</th>
                        <td>
                            <?php if ($lastBackup): ?>
                                <?= e(date('M j, g:i A', $lastBackup['created_at'])) ?>
                                <span class="st <?= $lastBackup['status'] === 'success' ? 'st-ok' : 'st-bad' ?>">
                                    <?= $lastBackup['status'] === 'success' ? 'OK' : 'Failed' ?>
                                </span>
                                <?php if ($lastBackup['size'] > 0): ?>
                                    <div class="text-muted"><?= e(format_bytes($lastBackup['size'])) ?></div>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="st st-bad">None recorded</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <th scope="row">Active sessions</th>
                        <td><?= (int) $activeSess ?> <span class="text-muted">(last 15 min)</span></td>
                    </tr>
                    <tr>
                        <th scope="row">Staff accounts</th>
                        <td><?= (int) $activeUsers ?> active <span class="text-muted">of <?= (int) $totalUsers ?></span></td>
                    </tr>
                    <?php if ($isTech): ?>
                    <tr>
                        <th scope="row">Failed logins</th>
                        <td><?= (int) $failedLogins ?> <span class="text-muted">(last 24 hr)</span></td>
                    </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </section>
        </div>

        <div class="col-lg-8">
            <section class="card h-100" aria-labelledby="activity-h">
                <div class="card-header"><h2 id="activity-h" class="card-heading">Activity, last 7 days</h2></div>
                <div class="card-body">
                    <div class="chart-box">
                        <canvas id="activityChart" role="img"
                                aria-label="Line chart of daily logins and record changes for the last 7 days">
                            Logins: <?= e(implode(', ', $chartLogins)) ?>.
                            Record changes: <?= e(implode(', ', $chartEdits)) ?>.
                        </canvas>
                    </div>
                </div>
            </section>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-8">
            <section class="card" aria-labelledby="recent-h">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 id="recent-h" class="card-heading">Recent audit log entries</h2>
                    <a href="<?= e(page_url('logs')) ?>" class="small">View all</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 log-table">
                        <thead>
                        <tr>
                            <th>Time</th>
                            <th>User</th>
                            <th>Action</th>
                            <th>Module</th>
                            <th>IP address</th>
                            <th>Result</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php if (!$recentLogs): ?>
                            <tr><td colspan="6" class="text-center text-muted py-4">No activity has been recorded yet.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($recentLogs as $log):
                            $ts     = strtotime($log['created_at']);
                            $failed = ($log['status'] ?? '') === 'failed'; ?>
                            <tr<?= $failed ? ' class="row-failed"' : '' ?>>
                                <td class="text-nowrap" title="<?= e(date('Y-m-d H:i:s', $ts)) ?>"><?= e(date('M j, g:i A', $ts)) ?></td>
                                <td><?= e($log['username']) ?></td>
                                <td><?= e($log['action']) ?></td>
                                <td><?= e($log['module']) ?></td>
                                <td class="text-nowrap"><?= e($log['ip_address']) ?></td>
                                <td><span class="st <?= $failed ? 'st-bad' : 'st-ok' ?>"><?= $failed ? 'Failed' : 'Success' ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <div class="col-lg-4">
            <section class="card" aria-labelledby="roles-h">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 id="roles-h" class="card-heading">Active accounts by role</h2>
                    <a href="<?= e(page_url('users')) ?>" class="small">Manage</a>
                </div>
                <table class="table table-sm mb-0 role-table">
                    <tbody>
                    <?php if (!$roleCounts): ?>
                        <tr><td class="text-center text-muted py-4">No active accounts.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($roleCounts as $roleName => $count): ?>
                        <tr>
                            <td>
                                <div class="d-flex justify-content-between">
                                    <span><?= e($roleName) ?></span>
                                    <span class="fw-semibold"><?= (int) $count ?></span>
                                </div>
                                <div class="role-bar" aria-hidden="true">
                                    <span style="width: <?= round($count / $roleTotal * 100) ?>%"></span>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        </div>
    </div>

<?php require __DIR__ . '/../components/footer.php'; ?>