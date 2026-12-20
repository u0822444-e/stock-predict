<?php
/**
 * views/pages/settings.php – system settings (administrators only)
 *
 * Settings are stored as key/value rows in the `settings` table. To add a
 * setting, add one entry to $groups below: the form, validation and audit
 * entry are generated from it. Other parts of the system read the values with
 * SELECT setting_value FROM settings WHERE setting_key = ?
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_permission('settings.business', 'settings.security');

$pdo         = db();
$pageTitle   = 'Settings';
$currentPage = 'settings';
$pageScripts = ['settings.js'];

$groups = [
    'Service windows' => [
        'window_count'           => ['label' => 'Number of service windows', 'type' => 'int',  'min' => 1, 'max' => 20,   'default' => '2',     'help' => 'Windows that can serve customers at the same time (Window 1 to this number).'],
        'window_open'            => ['label' => 'Windows open',              'type' => 'time',                              'default' => '08:00', 'help' => 'Start of the daily service period.'],
        'window_close'           => ['label' => 'Windows close',             'type' => 'time',                              'default' => '17:00', 'help' => 'End of the daily service period.'],
        'purchase_limit_kg'      => ['label' => 'Purchase limit per customer', 'type' => 'int', 'min' => 1, 'max' => 1000, 'default' => '50',    'unit' => 'kg', 'help' => 'Maximum quantity released in a single transaction.'],
    ],
    'Stock prediction' => [
        'forecast_horizon_months' => ['label' => 'Forecast horizon',               'type' => 'int', 'min' => 3,  'max' => 24,  'default' => '12', 'unit' => 'months', 'help' => 'How many months ahead the forecast and the stock projection run.'],
        'history_months'          => ['label' => 'History used for forecasting',   'type' => 'int', 'min' => 24, 'max' => 120, 'default' => '60', 'unit' => 'months', 'help' => 'Only the most recent months are used. At least 24 are needed to detect seasonal patterns.'],
        'min_cover_months'        => ['label' => 'Safety stock',                   'type' => 'int', 'min' => 1,  'max' => 12,  'default' => '2',  'unit' => 'months', 'help' => 'Projected stock is flagged when it would last fewer months than this at the expected rate of stock going out (consumer demand, or milling for palay).'],
        'high_demand_pct'         => ['label' => 'High-demand threshold',          'type' => 'int', 'min' => 5,  'max' => 50,  'default' => '10', 'unit' => '%',      'help' => 'A month is marked high demand when it usually runs at least this far above an average month.'],
        'lead_time_months'        => ['label' => 'Purchasing lead time',           'type' => 'int', 'min' => 0,  'max' => 6,   'default' => '1',  'unit' => 'months', 'help' => 'How many months before stock is needed that purchasing should start.'],
    ],
    'Reservations' => [
        'reservation_advance_days' => ['label' => 'Reserve ahead', 'type' => 'int', 'min' => 0, 'max' => 14, 'default' => '2', 'unit' => 'days', 'help' => 'How many days in advance a reservation can be made. 0 means same day only.'],
        'sack_limit'               => ['label' => 'Sack limit',    'type' => 'int', 'min' => 1, 'max' => 50, 'default' => '5', 'unit' => 'sacks', 'help' => 'Most sacks (50 kg each) one sack reservation can hold. Regular and priority reservations use the purchase limit above.'],
    ],
    'Inventory entry' => [
        'large_entry_kg' => ['label' => 'Large-entry warning', 'type' => 'int', 'min' => 1000, 'max' => 5000000, 'default' => '100000', 'unit' => 'kg', 'help' => 'Encoders must tick a box to confirm any single weighing above this, which catches typing errors.'],
    ],
    'Security' => [
        'session_timeout_min'  => ['label' => 'Session timeout',          'type' => 'int', 'min' => 5,  'max' => 240, 'default' => '30', 'unit' => 'minutes', 'help' => 'Users are signed out after this much inactivity.'],
        'max_failed_logins'    => ['label' => 'Failed sign-ins before lockout', 'type' => 'int', 'min' => 3, 'max' => 10, 'default' => '5', 'help' => 'Consecutive wrong passwords allowed on one account.'],
        'lockout_minutes'      => ['label' => 'Lockout duration',         'type' => 'int', 'min' => 5,  'max' => 120, 'default' => '15', 'unit' => 'minutes', 'help' => 'How long a locked account must wait.'],
        'password_min_length'  => ['label' => 'Minimum password length',  'type' => 'int', 'min' => 8,  'max' => 32,  'default' => '10', 'unit' => 'characters', 'help' => 'Applies to new and changed passwords.'],
    ],
    'Backup' => [
        'backup_time'            => ['label' => 'Daily backup time',  'type' => 'time',                              'default' => '02:00', 'help' => 'When the daily backup is expected. Set the same time in Windows Task Scheduler (see tools/backup.php).'],
        'backup_retention_days'  => ['label' => 'Keep backups for',   'type' => 'int', 'min' => 7, 'max' => 365,     'default' => '30', 'unit' => 'days', 'help' => 'Older backup files are deleted after each backup. The newest successful one is always kept.'],
    ],
];

/* Management edits the business settings; the IT administrator also edits security and backup. */
$groupAccess = [
    'Service windows'  => 'settings.business',
    'Stock prediction' => 'settings.business',
    'Reservations'     => 'settings.business',
    'Inventory entry'  => 'settings.business',
    'Security'         => 'settings.security',
    'Backup'           => 'settings.security',
];
foreach (array_keys($groups) as $groupName) {
    if (!can($groupAccess[$groupName] ?? 'settings.security')) {
        unset($groups[$groupName]);
    }
}

$defs = [];
foreach ($groups as $groupDefs) {
    foreach ($groupDefs as $key => $def) {
        $defs[$key] = $def;
    }
}

/* ---------- load current values ---------- */

$values    = [];
$lastSaved = null;
$loadError = false;
$stored    = [];

if ($pdo) {
    try {
        $stored = $pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        $lastSaved = $pdo->query('SELECT updated_by, updated_at FROM settings ORDER BY updated_at DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $ex) {
        error_log('[settings] ' . $ex->getMessage());
        $loadError = true;
    }
}
foreach ($defs as $key => $def) {
    $values[$key] = isset($stored[$key]) ? (string) $stored[$key] : (string) $def['default'];
}

/* ---------- save ---------- */

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo || $loadError) {
        flash_set('danger', 'The database is not available.');
        redirect('settings');
    }
    if (!csrf_valid()) {
        flash_set('danger', 'The form expired. Reload the page and try again.');
        redirect('settings');
    }

    /* The waiting-area display link has its own button and is not part of the settings form. */
    if (($_POST['action'] ?? '') === 'display_key') {
        if (!can('display.manage')) {
            flash_set('danger', 'You do not have permission to do that.');
            redirect('settings');
        }
        try {
            $replacing = !empty($stored['display_key']);
            $pdo->prepare(
                'INSERT INTO settings (setting_key, setting_value, updated_by, updated_at) VALUES (?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()'
            )->execute(['display_key', bin2hex(random_bytes(16)), current_user()]);
            audit_log($pdo, 'update', ($replacing ? 'Replaced' : 'Created') . ' the waiting-area display link', 'System Settings');
            flash_set('success', $replacing
                ? 'A new display link was created. Screens using the old link have stopped working: open the new link on each one.'
                : 'The display link was created.');
        } catch (Throwable $ex) {
            error_log('[settings] ' . $ex->getMessage());
            flash_set('danger', 'The display link could not be created.');
        }
        redirect('settings');
    }

    $input = isset($_POST['s']) && is_array($_POST['s']) ? $_POST['s'] : [];
    $new   = [];

    foreach ($defs as $key => $def) {
        $raw = trim((string) ($input[$key] ?? ''));
        $new[$key] = $raw;

        if ($def['type'] === 'int') {
            if (!preg_match('/^\d+$/', $raw) || (int) $raw < $def['min'] || (int) $raw > $def['max']) {
                $errors[$key] = 'Enter a whole number from ' . $def['min'] . ' to ' . $def['max'] . '.';
            } else {
                $new[$key] = (string) (int) $raw;
            }
        } else {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $raw)) {
                $errors[$key] = 'Enter a time such as 08:00.';
            }
        }
    }
    if (isset($new['window_open'], $new['window_close'])
        && !isset($errors['window_open']) && !isset($errors['window_close'])
        && $new['window_open'] >= $new['window_close']) {
        $errors['window_close'] = 'Closing time must be later than opening time.';
    }

    if ($errors) {
        $values = $new;   // keep what the administrator typed
    } else {
        $changed = [];
        foreach ($defs as $key => $def) {
            if ($new[$key] !== $values[$key]) {
                $changed[$key] = [$values[$key], $new[$key]];
            }
        }

        if (!$changed) {
            flash_set('info', 'No changes to save.');
            redirect('settings');
        }

        try {
            $pdo->beginTransaction();
            $st = $pdo->prepare(
                'INSERT INTO settings (setting_key, setting_value, updated_by, updated_at)
                 VALUES (?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value),
                                         updated_by = VALUES(updated_by),
                                         updated_at = NOW()'
            );
            foreach ($changed as $key => [$oldVal, $newVal]) {
                $st->execute([$key, $newVal, current_user()]);
            }
            $pdo->commit();

            foreach ($changed as $key => [$oldVal, $newVal]) {
                audit_log($pdo, 'update', 'Changed ' . $defs[$key]['label'] . ': ' . $oldVal . ' to ' . $newVal, 'System Settings');
            }
            flash_set('success', 'Settings saved (' . count($changed) . ' changed).');
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[settings] ' . $ex->getMessage());
            flash_set('danger', 'The settings could not be saved. Nothing was changed.');
        }
        redirect('settings');
    }
}

require __DIR__ . '/../components/header.php';

render_page_head(
    'Settings',
    $lastSaved
        ? '<span class="d-none d-sm-inline">Last saved by ' . e($lastSaved['updated_by']) . ', '
          . e(date('M j, Y g:i A', strtotime($lastSaved['updated_at']))) . '</span>'
        : ''
);
render_flash();

if (!$pdo || $loadError) {
    echo '<div class="alert alert-danger py-2" role="alert">Settings could not be loaded because the database is not available.</div>';
    require __DIR__ . '/../components/footer.php';
    return;
}

if ($errors) {
    echo '<div class="alert alert-danger py-2 mb-3" role="alert">Nothing was saved. Fix the fields marked below and try again.</div>';
}
?>

    <form method="post" novalidate>
        <?= csrf_field() ?>

        <?php foreach ($groups as $groupName => $groupDefs): ?>
            <section class="card mb-3">
                <div class="card-header"><h2 class="card-heading"><?= e($groupName) ?></h2></div>
                <div class="card-body">
                    <?php foreach ($groupDefs as $key => $def):
                        $id  = 's-' . $key;
                        $bad = isset($errors[$key]); ?>
                        <div class="row setting-row">
                            <label class="col-md-4 col-form-label" for="<?= e($id) ?>"><?= e($def['label']) ?></label>
                            <div class="col-md-3">
                                <div class="input-group">
                                    <?php if ($def['type'] === 'time'): ?>
                                        <input type="time" id="<?= e($id) ?>" name="s[<?= e($key) ?>]"
                                               class="form-control<?= $bad ? ' is-invalid' : '' ?>"
                                               value="<?= e($values[$key]) ?>" required>
                                    <?php else: ?>
                                        <input type="number" id="<?= e($id) ?>" name="s[<?= e($key) ?>]"
                                               class="form-control<?= $bad ? ' is-invalid' : '' ?>"
                                               min="<?= (int) $def['min'] ?>" max="<?= (int) $def['max'] ?>" step="1"
                                               value="<?= e($values[$key]) ?>" required>
                                        <?php if (!empty($def['unit'])): ?>
                                            <span class="input-group-text"><?= e($def['unit']) ?></span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if ($bad): ?>
                                        <div class="invalid-feedback"><?= e($errors[$key]) ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="col-md-5 setting-help"><?= e($def['help']) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>

        <div class="d-flex gap-2 mb-3">
            <button type="submit" class="btn btn-primary">Save changes</button>
            <a class="btn btn-outline-secondary" href="<?= e(page_url('settings')) ?>">Discard changes</a>
        </div>
    </form>

    <?php if (can('display.manage')):
        $displayKey = (string) ($stored['display_key'] ?? '');
        $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $displayUrl = $scheme . '://' . $host . app_base() . '/index.php?page=display&key=' . $displayKey; ?>
    <section class="card mb-3" aria-labelledby="display-h">
        <div class="card-header"><h2 id="display-h" class="card-heading">Waiting-area display</h2></div>
        <div class="card-body">
            <p class="mb-2">A TV or monitor facing consumers can show what each window is serving and announce every call out loud.
                It has no login, so it is opened with a private link.</p>
            <?php if ($displayKey === ''): ?>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="display_key">
                    <button type="submit" class="btn btn-primary">Create the display link</button>
                </form>
            <?php else: ?>
                <label class="form-label" for="display-url">Display link</label>
                <div class="input-group mb-2">
                    <input type="text" id="display-url" class="form-control" value="<?= e($displayUrl) ?>" readonly>
                    <button type="button" class="btn btn-outline-secondary" id="copy-display">Copy</button>
                    <a class="btn btn-outline-secondary" href="<?= e($displayUrl) ?>" target="_blank" rel="noopener">Open</a>
                </div>
                <ul class="small text-muted ps-3 mb-3">
                    <li>On the TV's computer, replace <code><?= e($host) ?></code> with this server's address on your network, for example <code>192.168.1.10</code>.</li>
                    <li>Open the link, then tap <strong>Tap here to start</strong> once. Browsers only allow sound after a tap.</li>
                    <li>Add <code>&amp;lang=fil</code> to the end for Filipino announcements, or <code>&amp;lang=both</code> for English then Filipino.</li>
                    <li>Anyone with the link can view the screen, which shows only queue numbers. Create a new link if it gets out.</li>
                </ul>
                <form method="post" data-confirm-title="Create a new display link"
                      data-confirm-message="The old link stops working immediately. Every screen has to be opened again with the new link."
                      data-confirm-button="Create new link" data-confirm-danger>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="display_key">
                    <button type="submit" class="btn btn-outline-danger btn-sm">Create a new link</button>
                </form>
            <?php endif; ?>
        </div>
    </section>

    <div class="modal fade" id="confirmModal" tabindex="-1" aria-labelledby="confirmTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title" id="confirmTitle">Confirm</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body"><p id="confirmMessage" class="mb-0"></p></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" id="confirmCancel">Cancel</button>
                    <button type="button" class="btn btn-primary" id="confirmOk">Confirm</button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

<?php require __DIR__ . '/../components/footer.php'; ?>