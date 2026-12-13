<?php
/**
 * views/pages/users.php – staff account management (administrators only)
 *
 * Handles: list/search/filter, add user, edit name and role, activate or
 * deactivate, reset password. Passwords are never typed by the administrator:
 * the system issues a temporary one that must be changed at first sign-in.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_permission('users.manage');

$pdo         = db();
$pageTitle   = 'Users';
$currentPage = 'users';
$pageScripts = ['users.js'];
$perPage     = 15;

$formErrors = [];
$old        = ['full_name' => '', 'username' => '', 'role' => ''];
$reopen     = false;

if (!function_exists('active_admin_count')) {
    /** Active administrators other than the given account. */
    function active_admin_count(PDO $pdo, int $exceptId = 0): int
    {
        $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE is_active = 1 AND role = ? AND id <> ?');
        $st->execute([ADMIN_ROLE, $exceptId]);
        return (int) $st->fetchColumn();
    }
}

/* ---------- form handling (runs before any output) ---------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        flash_set('danger', 'The database is not available.');
        redirect('users');
    }
    if (!csrf_valid()) {
        flash_set('danger', 'The form expired. Reload the page and try again.');
        redirect('users');
    }

    $action = (string) ($_POST['action'] ?? '');
    $id     = (int) ($_POST['id'] ?? 0);

    try {
        if ($action === 'create') {
            $old = [
                'full_name' => trim((string) ($_POST['full_name'] ?? '')),
                'username'  => trim((string) ($_POST['username'] ?? '')),
                'role'      => (string) ($_POST['role'] ?? ''),
            ];

            if (mb_strlen($old['full_name']) < 2 || mb_strlen($old['full_name']) > 80) {
                $formErrors[] = 'Enter the full name (2 to 80 characters).';
            }
            if (!preg_match('/^[a-z][a-z0-9._-]{3,29}$/i', $old['username'])) {
                $formErrors[] = 'Username must be 4 to 30 characters, start with a letter, and use only letters, numbers, dots, dashes or underscores.';
            }
            if (!in_array($old['role'], USER_ROLES, true)) {
                $formErrors[] = 'Choose a role.';
            }
            if (!$formErrors) {
                $st = $pdo->prepare('SELECT 1 FROM users WHERE username = ?');
                $st->execute([$old['username']]);
                if ($st->fetchColumn()) {
                    $formErrors[] = 'That username is already taken.';
                }
            }

            if (!$formErrors) {
                $temp = generate_password();
                $st = $pdo->prepare(
                    'INSERT INTO users (username, full_name, role, password_hash, is_active, must_change_password, created_at)
                     VALUES (?, ?, ?, ?, 1, 1, NOW())'
                );
                $st->execute([$old['username'], $old['full_name'], $old['role'], password_hash($temp, PASSWORD_DEFAULT)]);
                audit_log($pdo, 'create', 'Created user account ' . $old['username'] . ' (' . $old['role'] . ')', 'Users');
                $_SESSION['temp_credential'] = ['kind' => 'created', 'username' => $old['username'], 'password' => $temp];
                redirect('users');
            }
            $reopen = true;   // fall through and show the errors inside the modal

        } elseif (in_array($action, ['update', 'toggle', 'reset'], true)) {
            $st = $pdo->prepare('SELECT id, username, full_name, role, is_active FROM users WHERE id = ?');
            $st->execute([$id]);
            $target = $st->fetch(PDO::FETCH_ASSOC);

            if (!$target) {
                flash_set('danger', 'That account no longer exists.');
                redirect('users');
            }

            $isSelf   = strcasecmp($target['username'], current_user()) === 0;
            $wasAdmin = $target['role'] === ADMIN_ROLE && (int) $target['is_active'] === 1;

            if ($action === 'update') {
                $name    = trim((string) ($_POST['full_name'] ?? ''));
                $newRole = (string) ($_POST['role'] ?? '');

                if (mb_strlen($name) < 2 || mb_strlen($name) > 80 || !in_array($newRole, USER_ROLES, true)) {
                    flash_set('danger', 'Enter a full name (2 to 80 characters) and choose a role.');
                } elseif ($isSelf && $newRole !== $target['role']) {
                    flash_set('danger', 'You cannot change your own role.');
                } elseif ($wasAdmin && $newRole !== ADMIN_ROLE && active_admin_count($pdo, $id) === 0) {
                    flash_set('danger', 'At least one active System Administrator is required.');
                } else {
                    $pdo->prepare('UPDATE users SET full_name = ?, role = ? WHERE id = ?')->execute([$name, $newRole, $id]);
                    $detail = $newRole !== $target['role'] ? ' (role: ' . $target['role'] . ' to ' . $newRole . ')' : '';
                    audit_log($pdo, 'update', 'Updated user account ' . $target['username'] . $detail, 'Users');
                    flash_set('success', 'Account "' . $target['username'] . '" updated.');
                }

            } elseif ($action === 'toggle') {
                $activate = ((int) ($_POST['activate'] ?? 0)) === 1;

                if (!$activate && $isSelf) {
                    flash_set('danger', 'You cannot deactivate your own account.');
                } elseif (!$activate && $wasAdmin && active_admin_count($pdo, $id) === 0) {
                    flash_set('danger', 'At least one active System Administrator is required.');
                } else {
                    $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([$activate ? 1 : 0, $id]);
                    audit_log($pdo, 'update', ($activate ? 'Activated' : 'Deactivated') . ' user account ' . $target['username'], 'Users');
                    flash_set('success', 'Account "' . $target['username'] . '" ' . ($activate ? 'activated.' : 'deactivated.'));
                }

            } else { // reset
                if ($isSelf) {
                    flash_set('danger', 'You cannot reset your own password here. Ask another administrator.');
                } else {
                    $temp = generate_password();
                    $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?')
                        ->execute([password_hash($temp, PASSWORD_DEFAULT), $id]);
                    audit_log($pdo, 'update', 'Reset password for ' . $target['username'], 'Users');
                    $_SESSION['temp_credential'] = ['kind' => 'reset', 'username' => $target['username'], 'password' => $temp];
                }
            }
            redirect('users');
        }
    } catch (Throwable $ex) {
        error_log('[users] ' . $ex->getMessage());
        flash_set('danger', 'The change could not be saved. Try again, or check the server log.');
        redirect('users');
    }
}

/* ---------- list ---------- */

$q       = trim((string) ($_GET['q'] ?? ''));
$fRole   = (string) ($_GET['role'] ?? '');
$fStatus = (string) ($_GET['status'] ?? '');
$pageNo  = max(1, (int) ($_GET['p'] ?? 1));

$where  = [];
$params = [];
if ($q !== '') {
    $where[] = '(username LIKE :q1 OR full_name LIKE :q2)';
    $params[':q1'] = like_pattern($q);
    $params[':q2'] = like_pattern($q);
}
if (in_array($fRole, USER_ROLES, true)) {
    $where[] = 'role = :role';
    $params[':role'] = $fRole;
}
if ($fStatus === 'active' || $fStatus === 'inactive') {
    $where[] = 'is_active = :active';
    $params[':active'] = $fStatus === 'active' ? 1 : 0;
}

$rows      = [];
$pg        = paginate(0, 1, $perPage);
$loadError = false;

if ($pdo) {
    try {
        $from = ' FROM users' . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

        $st = $pdo->prepare('SELECT COUNT(*)' . $from);
        $st->execute($params);
        $pg = paginate((int) $st->fetchColumn(), $pageNo, $perPage);

        $st = $pdo->prepare(
            'SELECT id, username, full_name, role, is_active, last_login_at' . $from
            . ' ORDER BY is_active DESC, full_name ASC LIMIT :lim OFFSET :off'
        );
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v);
        }
        $st->bindValue(':lim', $pg['per'], PDO::PARAM_INT);
        $st->bindValue(':off', $pg['offset'], PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) {
        error_log('[users] ' . $ex->getMessage());
        $loadError = true;
    }
}

$keep = ['q' => $q, 'role' => $fRole, 'status' => $fStatus];

/* A temporary password is shown once, in a modal, then forgotten. */
$credential = $_SESSION['temp_credential'] ?? null;
unset($_SESSION['temp_credential']);

require __DIR__ . '/../components/header.php';

render_page_head(
    'Users',
    '<button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#createUserModal">Add user</button>'
);
render_flash();

if (!$pdo || $loadError) {
    echo '<div class="alert alert-danger py-2" role="alert">The user list could not be loaded because the database is not available.</div>';
    require __DIR__ . '/../components/footer.php';
    return;
}
?>

    <form method="get" action="<?= e(app_base()) ?>/index.php" class="filter-bar mb-3">
        <input type="hidden" name="page" value="users">
        <div class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label" for="f-q">Search</label>
                <input type="search" id="f-q" name="q" class="form-control form-control-sm" value="<?= e($q) ?>" placeholder="Username or name">
            </div>
            <div class="col-sm-6 col-md-3">
                <label class="form-label" for="f-role">Role</label>
                <select id="f-role" name="role" class="form-select form-select-sm">
                    <option value="">All roles</option>
                    <?php foreach (USER_ROLES as $r): ?>
                        <option value="<?= e($r) ?>"<?= $fRole === $r ? ' selected' : '' ?>><?= e($r) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-sm-6 col-md-2">
                <label class="form-label" for="f-status">Status</label>
                <select id="f-status" name="status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="active"<?= $fStatus === 'active' ? ' selected' : '' ?>>Active</option>
                    <option value="inactive"<?= $fStatus === 'inactive' ? ' selected' : '' ?>>Inactive</option>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary">Apply filters</button>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e(page_url('users')) ?>">Clear</a>
            </div>
        </div>
    </form>

    <section class="card" aria-labelledby="users-h">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 id="users-h" class="card-heading">Staff accounts</h2>
            <span class="text-muted small">
                <?= $pg['total'] ? 'Showing ' . (int) $pg['from'] . ' to ' . (int) $pg['to'] . ' of ' . (int) $pg['total'] : 'No matching accounts' ?>
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 users-table">
                <thead>
                <tr>
                    <th>Username</th>
                    <th>Full name</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Last sign-in</th>
                    <th class="text-end">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No accounts match these filters.</td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $u):
                    $active = (int) $u['is_active'] === 1;
                    $self   = strcasecmp($u['username'], current_user()) === 0; ?>
                    <tr<?= $active ? '' : ' class="row-inactive"' ?>>
                        <td>
                            <?= e($u['username']) ?>
                            <?php if ($self): ?><span class="text-muted">(you)</span><?php endif; ?>
                        </td>
                        <td><?= e($u['full_name']) ?></td>
                        <td><?= e($u['role']) ?></td>
                        <td><?= $active ? '<span class="st st-ok">Active</span>' : '<span class="text-muted">Inactive</span>' ?></td>
                        <td class="text-nowrap">
                            <?= $u['last_login_at'] ? e(date('M j, Y g:i A', strtotime($u['last_login_at']))) : '<span class="text-muted">Never</span>' ?>
                        </td>
                        <td class="text-end text-nowrap table-actions">
                            <button type="button" class="btn btn-link btn-sm"
                                    data-bs-toggle="modal" data-bs-target="#editUserModal"
                                    data-id="<?= (int) $u['id'] ?>"
                                    data-username="<?= e($u['username']) ?>"
                                    data-full-name="<?= e($u['full_name']) ?>"
                                    data-role="<?= e($u['role']) ?>">Edit</button>

                            <?php if (!$self): ?>
                                <form method="post" class="d-inline"
                                      data-confirm-title="Reset password"
                                      data-confirm-message="<?= e('Reset the password for ' . $u['username'] . '? Their current password stops working immediately, and they must choose a new one at their next sign-in.') ?>"
                                      data-confirm-button="Reset password">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="reset">
                                    <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                    <button type="submit" class="btn btn-link btn-sm">Reset password</button>
                                </form>

                                <form method="post" class="d-inline"
                                      data-confirm-title="<?= $active ? 'Deactivate account' : 'Activate account' ?>"
                                      data-confirm-message="<?= e($active
                                          ? 'Deactivate ' . $u['username'] . '? They will no longer be able to sign in.'
                                          : 'Allow ' . $u['username'] . ' to sign in again?') ?>"
                                      data-confirm-button="<?= $active ? 'Deactivate' : 'Activate' ?>"<?= $active ? ' data-confirm-danger' : '' ?>>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                    <input type="hidden" name="activate" value="<?= $active ? 0 : 1 ?>">
                                    <button type="submit" class="btn btn-link btn-sm"><?= $active ? 'Deactivate' : 'Activate' ?></button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pg['pages'] > 1): ?>
            <div class="card-footer d-flex justify-content-end">
                <?php render_pagination($pg, 'users', $keep); ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- Add user -->
    <div class="modal fade" id="createUserModal" tabindex="-1" aria-labelledby="createUserTitle" aria-hidden="true"<?= $reopen ? ' data-auto-open' : '' ?>>
        <div class="modal-dialog">
            <form method="post" class="modal-content" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create">
                <div class="modal-header">
                    <h2 class="modal-title" id="createUserTitle">Add user</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php if ($formErrors): ?>
                        <div class="alert alert-danger py-2" role="alert">
                            <ul class="mb-0 ps-3">
                                <?php foreach ($formErrors as $msg): ?><li><?= e($msg) ?></li><?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                    <div class="mb-3">
                        <label class="form-label" for="c-name">Full name</label>
                        <input type="text" id="c-name" name="full_name" class="form-control" maxlength="80" value="<?= e($old['full_name']) ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="c-user">Username</label>
                        <input type="text" id="c-user" name="username" class="form-control" maxlength="30" autocomplete="off" value="<?= e($old['username']) ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="c-role">Role</label>
                        <select id="c-role" name="role" class="form-select" required>
                            <option value="">Choose a role</option>
                            <?php foreach (USER_ROLES as $r): ?>
                                <option value="<?= e($r) ?>"<?= $old['role'] === $r ? ' selected' : '' ?>><?= e($r) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <p class="text-muted mb-0">A temporary password is generated when you save. It is shown once and must be changed at first sign-in.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create account</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit user -->
    <div class="modal fade" id="editUserModal" tabindex="-1" aria-labelledby="editUserTitle" aria-hidden="true">
        <div class="modal-dialog">
            <form method="post" class="modal-content" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="id" value="">
                <div class="modal-header">
                    <h2 class="modal-title" id="editUserTitle">Edit user</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <span class="form-label d-block">Username</span>
                        <span id="e-username" class="fw-semibold"></span>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="e-name">Full name</label>
                        <input type="text" id="e-name" name="full_name" class="form-control" maxlength="80" required>
                    </div>
                    <div class="mb-0">
                        <label class="form-label" for="e-role">Role</label>
                        <select id="e-role" name="role" class="form-select" required>
                            <?php foreach (USER_ROLES as $r): ?>
                                <option value="<?= e($r) ?>"><?= e($r) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save changes</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Confirmation (reset password, activate, deactivate) -->
    <div class="modal fade" id="confirmModal" tabindex="-1" aria-labelledby="confirmTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title" id="confirmTitle">Confirm</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p id="confirmMessage" class="mb-0"></p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" id="confirmCancel">Cancel</button>
                    <button type="button" class="btn btn-primary" id="confirmOk">Confirm</button>
                </div>
            </div>
        </div>
    </div>

    <?php if ($credential): ?>
    <!-- Temporary password, shown once -->
    <div class="modal fade" id="credentialModal" tabindex="-1" aria-labelledby="credentialTitle" aria-hidden="true"
         data-bs-backdrop="static" data-bs-keyboard="false" data-auto-open>
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title" id="credentialTitle">
                        <?= $credential['kind'] === 'created' ? 'Account created' : 'Password reset' ?>
                    </h2>
                </div>
                <div class="modal-body">
                    <p>
                        <?= $credential['kind'] === 'created'
                            ? 'Give these sign-in details to the new user.'
                            : 'Give this new temporary password to the user.' ?>
                    </p>
                    <dl class="credential mb-3">
                        <dt>Username</dt>
                        <dd><?= e($credential['username']) ?></dd>
                        <dt>Temporary password</dt>
                        <dd class="d-flex align-items-center justify-content-between gap-2">
                            <code id="credentialPassword"><?= e($credential['password']) ?></code>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="copyPassword">Copy</button>
                        </dd>
                    </dl>
                    <p class="text-muted small mb-0">
                        This password is shown only once. The user must choose a new one the first time they sign in.
                    </p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Done</button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

<?php require __DIR__ . '/../components/footer.php'; ?>