<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/mfa.php';

$me = require_login();
require_role($me, 'admin');
$pdo = db();

function load_user(int $id): array
{
    $st = db()->prepare('SELECT * FROM app_user WHERE id = ?');
    $st->execute([$id]);
    $u = $st->fetch();
    if (!$u) {
        flash('That user no longer exists.', 'err');
        redirect('/users.php');
    }
    return $u;
}

/** True if removing admin rights or access from $u would leave no active administrator. */
function last_admin(array $u): bool
{
    if ($u['role'] !== 'admin' || !$u['is_active']) {
        return false;
    }
    return (int)db()->query("SELECT count(*) FROM app_user WHERE role = 'admin' AND is_active")->fetchColumn() <= 1;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add') {
        $username = trim((string)($_POST['username'] ?? ''));
        $display = mb_substr(trim((string)($_POST['display_name'] ?? '')), 0, 120);
        $role = (string)($_POST['role'] ?? 'viewer');
        if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username)) {
            flash('Username must be 3 to 64 letters, digits, dot, dash or underscore.', 'err');
            redirect('/users.php');
        }
        if (!isset(ROLES[$role])) {
            flash('Choose a role.', 'err');
            redirect('/users.php');
        }
        $password = generate_password();
        try {
            $st = $pdo->prepare('INSERT INTO app_user (username, display_name, role, password_hash, must_change_password, created_by)
                                 VALUES (?, ?, ?, ?, true, ?) RETURNING id');
            $st->execute([$username, $display, $role, password_hash($password, password_algo()), $me['id']]);
        } catch (PDOException $e) {
            flash("The username \"$username\" is already taken.", 'err');
            redirect('/users.php');
        }
        $id = (int)$st->fetchColumn();
        audit('user_created', $id, $username, 'role ' . $role);
        $_SESSION['reveal'] = ['username' => $username, 'password' => $password, 'why' => 'created'];
        redirect('/users.php');
    }

    $u = load_user((int)($_POST['user_id'] ?? 0));
    $self = (int)$u['id'] === (int)$me['id'];

    switch ($action) {
        case 'role':
            $role = (string)($_POST['role'] ?? '');
            if (!isset(ROLES[$role]) || $role === $u['role']) {
                redirect('/users.php');
            }
            if ($self || ($role !== 'admin' && last_admin($u))) {
                flash($self ? 'You cannot change your own role.' : 'At least one active administrator is required.', 'err');
                redirect('/users.php');
            }
            $pdo->prepare('UPDATE app_user SET role = ? WHERE id = ?')->execute([$role, $u['id']]);
            audit('role_changed', (int)$u['id'], $u['username'], $u['role'] . ' -> ' . $role);
            flash("{$u['username']} is now " . ROLES[$role] . '.');
            break;

        case 'disable':
        case 'enable':
            $active = $action === 'enable';
            if ($self || (!$active && last_admin($u))) {
                flash($self ? 'You cannot disable your own account.' : 'At least one active administrator is required.', 'err');
                redirect('/users.php');
            }
            $pdo->prepare('UPDATE app_user SET is_active = ? WHERE id = ?')->execute([$active ? 'true' : 'false', $u['id']]);
            audit($active ? 'user_enabled' : 'user_disabled', (int)$u['id'], $u['username']);
            flash("{$u['username']} " . ($active ? 'can sign in again.' : 'is disabled and signed out.'));
            break;

        case 'reset_password':
            $password = generate_password();
            $pdo->prepare('UPDATE app_user SET password_hash = ?, must_change_password = true, failed_logins = 0, locked_until = NULL WHERE id = ?')
                ->execute([password_hash($password, password_algo()), $u['id']]);
            audit('password_reset', (int)$u['id'], $u['username']);
            $_SESSION['reveal'] = ['username' => $u['username'], 'password' => $password, 'why' => 'reset'];
            break;

        case 'reset_mfa':
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE app_user SET totp_secret = NULL, totp_enabled = false, totp_last_step = 0 WHERE id = ?')->execute([$u['id']]);
            $pdo->prepare('DELETE FROM mfa_recovery_code WHERE user_id = ?')->execute([$u['id']]);
            $pdo->commit();
            audit('mfa_reset', (int)$u['id'], $u['username']);
            flash("MFA reset for {$u['username']}. They must set up an authenticator app at their next sign-in.");
            break;

        case 'unlock':
            $pdo->prepare('UPDATE app_user SET failed_logins = 0, locked_until = NULL WHERE id = ?')->execute([$u['id']]);
            audit('user_unlocked', (int)$u['id'], $u['username']);
            flash("{$u['username']} is unlocked.");
            break;

        case 'delete':
            if ($self || last_admin($u)) {
                flash($self ? 'You cannot delete your own account.' : 'At least one active administrator is required.', 'err');
                redirect('/users.php');
            }
            $owned = $pdo->prepare('SELECT count(*) FROM budget WHERE owner_id = ?');
            $owned->execute([$u['id']]);
            $n = (int)$owned->fetchColumn();
            $pdo->beginTransaction();
            if ($n > 0) {
                $to = load_user((int)($_POST['transfer_to'] ?? 0));
                if ((int)$to['id'] === (int)$u['id'] || !$to['is_active'] || $to['role'] === 'viewer') {
                    $pdo->rollBack();
                    flash("{$u['username']} owns $n budget(s). Choose an active Editor or Administrator to receive them.", 'err');
                    redirect('/users.php');
                }
                $pdo->prepare('UPDATE budget SET owner_id = ? WHERE owner_id = ?')->execute([$to['id'], $u['id']]);
                // The new owner no longer needs a share on budgets they now own.
                $pdo->prepare('DELETE FROM budget_share s USING budget b WHERE s.budget_id = b.id AND b.owner_id = ? AND s.user_id = ?')
                    ->execute([$to['id'], $to['id']]);
            }
            $pdo->prepare('DELETE FROM app_user WHERE id = ?')->execute([$u['id']]);
            $pdo->commit();
            audit('user_deleted', (int)$u['id'], $u['username'], $n ? "$n budget(s) given to " . ($to['username'] ?? '') : '');
            flash("{$u['username']} deleted." . ($n ? " Their $n budget(s) now belong to {$to['username']}." : ''));
            break;
    }
    redirect('/users.php');
}

$users = $pdo->query('SELECT u.*, (SELECT count(*) FROM budget b WHERE b.owner_id = u.id) AS budgets,
                             (SELECT count(*) FROM mfa_recovery_code r WHERE r.user_id = u.id AND r.used_at IS NULL) AS codes_left,
                             locked_until > now() AS locked
                      FROM app_user u ORDER BY u.username')->fetchAll();
$reveal = $_SESSION['reveal'] ?? null;
unset($_SESSION['reveal']);

render_header('Users', $me);
?>
<h1>Users</h1>

<?php if ($reveal): ?>
<div class="card reveal">
  <h2><?= $reveal['why'] === 'created' ? 'User created' : 'Password reset' ?>: <?= h($reveal['username']) ?></h2>
  <p>Give this temporary password to <strong><?= h($reveal['username']) ?></strong> privately. It is shown only now.
     At their next sign-in they must set up Google Authenticator<?= $reveal['why'] === 'created' ? '' : ' (if not already set up)' ?> and then choose their own password.</p>
  <p class="row"><code class="secret" id="temp-pw"><?= h($reveal['password']) ?></code><button type="button" class="secondary" data-copy="temp-pw">Copy</button></p>
</div>
<?php endif; ?>

<div class="card">
  <h2>Add a user</h2>
  <form method="post" action="/users.php" class="row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <label>Username <input name="username" required pattern="[A-Za-z0-9._\-]{3,64}" maxlength="64"></label>
    <label>Name <input name="display_name" maxlength="120"></label>
    <label>Role <select name="role">
      <?php foreach (ROLES as $k => $v): ?><option value="<?= $k ?>"<?= $k === 'viewer' ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?>
    </select></label>
    <button type="submit">Add user</button>
  </form>
  <p class="small muted">A temporary password is generated and shown once. At first sign-in the user must enroll an authenticator app, save their recovery codes, and choose a new password.</p>
  <table class="small roles-table">
    <tr><th>Role</th><th>Can do</th></tr>
    <tr><td>Administrator</td><td>Everything below, on every budget; manage users and roles; view the audit log</td></tr>
    <tr><td>Editor</td><td>Create and import budgets; edit, share and delete their own; edit budgets shared with them for editing; view budgets shared for viewing</td></tr>
    <tr><td>Viewer</td><td>View budgets shared with them and try what-if changes without saving; cannot create or change anything</td></tr>
  </table>
</div>

<div class="card scroll">
  <table class="users">
    <thead><tr><th>User</th><th>Role</th><th>Status</th><th>MFA</th><th>Password</th><th>Last sign-in</th><th>Budgets</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($users as $u):
        $self = (int)$u['id'] === (int)$me['id']; ?>
      <tr>
        <td><strong><?= h($u['username']) ?></strong><?= $self ? ' <span class="muted small">(you)</span>' : '' ?><br><span class="muted small"><?= h($u['display_name']) ?></span></td>
        <td>
          <?php if ($self): ?><?= h(ROLES[$u['role']]) ?>
          <?php else: ?>
          <form method="post" action="/users.php" class="inline">
            <?= csrf_field() ?><input type="hidden" name="action" value="role"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
            <select name="role" class="autosubmit" aria-label="Role for <?= h($u['username']) ?>">
              <?php foreach (ROLES as $k => $v): ?><option value="<?= $k ?>"<?= $k === $u['role'] ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?>
            </select>
            <noscript><button type="submit">Set</button></noscript>
          </form>
          <?php endif; ?>
        </td>
        <td><?= $u['is_active'] ? ($u['locked'] ? '<span class="neg">Locked</span>' : 'Active') : '<span class="neg">Disabled</span>' ?></td>
        <td><?= $u['totp_enabled'] ? 'On <span class="muted small">(' . (int)$u['codes_left'] . ' recovery codes)</span>' : '<span class="neg">Not set up</span>' ?></td>
        <td><?= $u['must_change_password'] ? '<span class="muted">Temporary</span>' : 'Set' ?></td>
        <td class="small"><?= $u['last_login'] ? h(substr($u['last_login'], 0, 16)) : '<span class="muted">Never</span>' ?></td>
        <td class="num"><?= (int)$u['budgets'] ?></td>
        <td class="actions">
          <?php if (!$self): ?>
          <form method="post" action="/users.php" class="inline" data-confirm="Generate a new temporary password for <?= h($u['username']) ?>? Their current password stops working."><?= csrf_field() ?><input type="hidden" name="action" value="reset_password"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><button class="secondary small-btn">Reset password</button></form>
          <form method="post" action="/users.php" class="inline" data-confirm="Reset MFA for <?= h($u['username']) ?>? Their authenticator and recovery codes stop working and they must set up a new one at next sign-in."><?= csrf_field() ?><input type="hidden" name="action" value="reset_mfa"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><button class="secondary small-btn">Reset MFA</button></form>
          <?php if ($u['locked']): ?><form method="post" action="/users.php" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="unlock"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><button class="secondary small-btn">Unlock</button></form><?php endif; ?>
          <form method="post" action="/users.php" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $u['is_active'] ? 'disable' : 'enable' ?>"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><button class="secondary small-btn"><?= $u['is_active'] ? 'Disable' : 'Enable' ?></button></form>
          <details class="inline-details"><summary class="small">Delete</summary>
            <form method="post" action="/users.php" data-confirm="Permanently delete <?= h($u['username']) ?>? This cannot be undone."><?= csrf_field() ?>
              <input type="hidden" name="action" value="delete"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
              <?php if ((int)$u['budgets'] > 0): ?>
                <label class="small">Give their <?= (int)$u['budgets'] ?> budget(s) to
                  <select name="transfer_to" required><option value="">Choose...</option>
                  <?php foreach ($users as $t): if ((int)$t['id'] === (int)$u['id'] || !$t['is_active'] || $t['role'] === 'viewer') { continue; } ?>
                    <option value="<?= (int)$t['id'] ?>"><?= h($t['username']) ?></option>
                  <?php endforeach; ?></select></label>
              <?php endif; ?>
              <button class="danger small-btn">Delete user</button>
            </form>
          </details>
          <?php else: ?><span class="muted small">Use <a href="/account.php">Account</a></span><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php render_footer(['/assets/app.js']);
