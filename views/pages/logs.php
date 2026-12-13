<?php
/**
 * views/pages/logs.php – audit trail viewer (administrators only, read-only)
 *
 * Filters: date range, user, module, result, text in the action.
 * "Export CSV" downloads the same filtered result (up to 50,000 rows).
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_permission('logs.view');

$pdo         = db();
$pageTitle   = 'Audit Logs';
$currentPage = 'logs';
$perPage     = 25;

if (!function_exists('valid_date')) {
    function valid_date(string $s): bool
    {
        $d = DateTime::createFromFormat('Y-m-d', $s);
        return $d && $d->format('Y-m-d') === $s;
    }
}

if (!function_exists('csv_safe')) {
    /** Stop spreadsheet programs from running cell content that starts with a formula character. */
    function csv_safe($value): string
    {
        $s = (string) $value;
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $s;
        }
        return $s;
    }
}

/* ---------- filters ---------- */

$from   = trim((string) ($_GET['from'] ?? ''));
$to     = trim((string) ($_GET['to'] ?? ''));
$user   = trim((string) ($_GET['user'] ?? ''));
$module = trim((string) ($_GET['module'] ?? ''));
$result = (string) ($_GET['result'] ?? '');
$q      = trim((string) ($_GET['q'] ?? ''));
$pageNo = max(1, (int) ($_GET['p'] ?? 1));

$where  = [];
$params = [];

/* Only the IT administrator sees technical entries (backups, health checks). */
$hiddenModules = can('logs.technical') ? [] : ['System Health'];
foreach ($hiddenModules as $i => $hidden) {
    $where[] = 'module <> :hm' . $i;
    $params[':hm' . $i] = $hidden;
}
$canExport = can('logs.export');

if (valid_date($from)) {
    $where[] = 'created_at >= :from';
    $params[':from'] = $from . ' 00:00:00';
} else {
    $from = '';
}
if (valid_date($to)) {
    $where[] = 'created_at < :to';
    $params[':to'] = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
} else {
    $to = '';
}
if ($user !== '') {
    $where[] = 'username LIKE :user';
    $params[':user'] = like_pattern($user);
}
if ($module !== '') {
    $where[] = 'module = :module';
    $params[':module'] = $module;
}
if ($result === 'success' || $result === 'failed') {
    $where[] = 'status = :status';
    $params[':status'] = $result;
} else {
    $result = '';
}
if ($q !== '') {
    $where[] = 'action LIKE :q';
    $params[':q'] = like_pattern($q);
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$keep = ['from' => $from, 'to' => $to, 'user' => $user, 'module' => $module, 'result' => $result, 'q' => $q];

/* ---------- CSV export (before any output) ---------- */

if ($pdo && $canExport && (($_GET['export'] ?? '') === 'csv')) {
    try {
        $st = $pdo->prepare(
            'SELECT created_at, username, action, module, ip_address, status FROM audit_logs'
            . $whereSql . ' ORDER BY created_at DESC, id DESC LIMIT 50000'
        );
        $st->execute($params);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="audit-log-' . date('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");   // lets Excel read UTF-8 correctly
        fputcsv($out, ['Time', 'User', 'Action', 'Module', 'IP address', 'Result']);
        $count = 0;
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($out, [
                $r['created_at'], csv_safe($r['username']), csv_safe($r['action']),
                csv_safe($r['module']), csv_safe($r['ip_address']), $r['status'],
            ]);
            $count++;
        }
        fclose($out);
        audit_log($pdo, 'other', 'Exported audit log (' . $count . ' rows)', 'Audit Logs');
        exit;
    } catch (Throwable $ex) {
        error_log('[logs export] ' . $ex->getMessage());
        flash_set('danger', 'The export failed. Check the server log.');
        redirect('logs', $keep);
    }
}

/* ---------- list ---------- */

$rows      = [];
$modules   = [];
$pg        = paginate(0, 1, $perPage);
$loadError = false;

if ($pdo) {
    try {
        $modules = array_values(array_diff(
            $pdo->query('SELECT DISTINCT module FROM audit_logs ORDER BY module')->fetchAll(PDO::FETCH_COLUMN),
            $hiddenModules
        ));

        $st = $pdo->prepare('SELECT COUNT(*) FROM audit_logs' . $whereSql);
        $st->execute($params);
        $pg = paginate((int) $st->fetchColumn(), $pageNo, $perPage);

        $st = $pdo->prepare(
            'SELECT created_at, username, action, module, ip_address, status FROM audit_logs'
            . $whereSql . ' ORDER BY created_at DESC, id DESC LIMIT :lim OFFSET :off'
        );
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v);
        }
        $st->bindValue(':lim', $pg['per'], PDO::PARAM_INT);
        $st->bindValue(':off', $pg['offset'], PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) {
        error_log('[logs] ' . $ex->getMessage());
        $loadError = true;
    }
}

require __DIR__ . '/../components/header.php';

render_page_head('Audit Logs');
render_flash();

if (!$pdo || $loadError) {
    echo '<div class="alert alert-danger py-2" role="alert">The audit log could not be loaded because the database is not available.</div>';
    require __DIR__ . '/../components/footer.php';
    return;
}
?>

    <form method="get" action="<?= e(app_base()) ?>/index.php" class="filter-bar mb-3">
        <input type="hidden" name="page" value="logs">
        <div class="row g-2 align-items-end">
            <div class="col-6 col-md-2">
                <label class="form-label" for="f-from">From date</label>
                <input type="date" id="f-from" name="from" class="form-control form-control-sm" value="<?= e($from) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="f-to">To date</label>
                <input type="date" id="f-to" name="to" class="form-control form-control-sm" value="<?= e($to) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="f-user">User</label>
                <input type="text" id="f-user" name="user" class="form-control form-control-sm" value="<?= e($user) ?>">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label" for="f-module">Module</label>
                <select id="f-module" name="module" class="form-select form-select-sm">
                    <option value="">All modules</option>
                    <?php foreach ($modules as $m): ?>
                        <option value="<?= e($m) ?>"<?= $module === $m ? ' selected' : '' ?>><?= e($m) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label" for="f-result">Result</label>
                <select id="f-result" name="result" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="success"<?= $result === 'success' ? ' selected' : '' ?>>Success</option>
                    <option value="failed"<?= $result === 'failed' ? ' selected' : '' ?>>Failed</option>
                </select>
            </div>
            <div class="col-12 col-md-6">
                <label class="form-label" for="f-q">Action contains</label>
                <input type="search" id="f-q" name="q" class="form-control form-control-sm" value="<?= e($q) ?>">
            </div>
            <div class="col-12 col-md-6 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary">Apply filters</button>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e(page_url('logs')) ?>">Clear</a>
                <?php if ($canExport): ?>
                    <a class="btn btn-sm btn-outline-secondary ms-md-auto" href="<?= e(page_url('logs', $keep + ['export' => 'csv'])) ?>">Export CSV</a>
                <?php endif; ?>
            </div>
        </div>
    </form>

    <section class="card" aria-labelledby="logs-h">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 id="logs-h" class="card-heading">Entries</h2>
            <span class="text-muted small">
                <?= $pg['total'] ? 'Showing ' . (int) $pg['from'] . ' to ' . (int) $pg['to'] . ' of ' . number_format($pg['total']) : 'No matching entries' ?>
            </span>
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
                <?php if (!$rows): ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No entries match these filters.</td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $log):
                    $ts     = strtotime($log['created_at']);
                    $failed = $log['status'] === 'failed'; ?>
                    <tr<?= $failed ? ' class="row-failed"' : '' ?>>
                        <td class="text-nowrap"><?= e(date('M j, Y g:i:s A', $ts)) ?></td>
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
        <?php if ($pg['pages'] > 1): ?>
            <div class="card-footer d-flex justify-content-between align-items-center">
                <span class="text-muted small">Page <?= (int) $pg['page'] ?> of <?= (int) $pg['pages'] ?></span>
                <?php render_pagination($pg, 'logs', $keep); ?>
            </div>
        <?php endif; ?>
    </section>

<?php require __DIR__ . '/../components/footer.php'; ?>