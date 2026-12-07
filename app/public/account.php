<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/mfa.php';

$me = require_login();
$st = db()->prepare('SELECT * FROM app_user WHERE id = ?');
$st->execute([$me['id']]);
$full = $st->fetch();

$newCodes = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    // Security changes need a current authenticator code (or a recovery code).
    if ($action !== 'profile' && !mfa_check_user($full, (string)($_POST['code'] ?? ''))) {
        record_failed_attempt($full, 'account_mfa');
        flash('That authenticator code is not valid. Enter the current 6-digit code.', 'err');
        redirect('/account.php');
    }
    switch ($action) {
        case 'password':
            $cur = (string)($_POST['current'] ?? '');
            $p1 = (string)($_POST['password'] ?? '');
            $p2 = (string)($_POST['password2'] ?? '');
            if (!password_verify($cur, $full['password_hash'])) {
                record_failed_attempt($full, 'password_change');
                flash('Your current password is not correct.', 'err');
            } elseif ($p1 !== $p2) {
                flash('The two new passwords do not match.', 'err');
            } elseif ($problem = password_problem($p1, $full['username'])) {
                flash($problem, 'err');
            } else {
                db()->prepare('UPDATE app_user SET password_hash = ?, password_changed_at = now() WHERE id = ?')
                    ->execute([password_hash($p1, password_algo()), $me['id']]);
                session_regenerate_id(true);
                audit('password_changed', (int)$me['id'], $me['username'], 'by user');
                flash('Password changed.');
            }
            redirect('/account.php');

        case 'recovery':
            $newCodes = recovery_codes_issue((int)$me['id']);
            audit('mfa_recovery_codes_regenerated', (int)$me['id'], $me['username']);
            break;

        case 'replace_mfa':
            db()->prepare('UPDATE app_user SET totp_secret = NULL, totp_enabled = false, totp_last_step = 0 WHERE id = ?')->execute([$me['id']]);
            db()->prepare('DELETE FROM mfa_recovery_code WHERE user_id = ?')->execute([$me['id']]);
            audit('mfa_reset', (int)$me['id'], $me['username'], 'by user, to replace authenticator');
            // require_login() now sends the user straight to enrollment.
            redirect('/');

        case 'profile':
            $name = mb_substr(trim((string)($_POST['display_name'] ?? '')), 0, 120);
            db()->prepare('UPDATE app_user SET display_name = ? WHERE id = ?')->execute([$name, $me['id']]);
            flash('Name updated.');
            redirect('/account.php');
    }
}

$left = recovery_codes_left((int)$me['id']);
render_header('Account', $me);
?>
<h1>Account</h1>
<?php if ($newCodes): ?>
<div class="card reveal">
  <h2>New recovery codes</h2>
  <p>Your old recovery codes no longer work. Save these now; <strong>they will not be shown again.</strong></p>
  <pre class="codes" id="recovery-codes"><?= h(implode("\n", $newCodes)) ?></pre>
  <p class="row no-print"><button type="button" class="secondary" data-copy="recovery-codes">Copy</button><button type="button" class="secondary" data-print>Print</button></p>
</div>
<?php endif; ?>

<div class="grid2">
  <div class="card">
    <h2>Profile</h2>
    <p>Username: <strong><?= h($me['username']) ?></strong><br>Role: <strong><?= h(ROLES[$me['role']]) ?></strong></p>
    <form method="post" action="/account.php">
      <?= csrf_field() ?><input type="hidden" name="action" value="profile">
      <label>Display name<br><input name="display_name" value="<?= h($full['display_name']) ?>" maxlength="120"></label>
      <p><button type="submit">Save</button></p>
    </form>
  </div>

  <div class="card">
    <h2>Two-factor authentication</h2>
    <p>Status: <strong class="pos">On</strong> (Google Authenticator or compatible app)<br>
       Recovery codes left: <strong class="<?= $left <= 3 ? 'neg' : '' ?>"><?= $left ?></strong> of <?= RECOVERY_CODE_COUNT ?></p>
    <form method="post" action="/account.php" class="row">
      <?= csrf_field() ?><input type="hidden" name="action" value="recovery">
      <input name="code" class="short" required autocomplete="one-time-code" maxlength="11" placeholder="code" aria-label="Authenticator code">
      <button type="submit" class="secondary">Create new recovery codes</button>
    </form>
    <form method="post" action="/account.php" class="row mt-s" data-confirm="Replace your authenticator? You will set up a new one right away, and your recovery codes will be replaced.">
      <?= csrf_field() ?><input type="hidden" name="action" value="replace_mfa">
      <input name="code" class="short" required autocomplete="one-time-code" maxlength="11" placeholder="code" aria-label="Authenticator code">
      <button type="submit" class="secondary">Move to a new phone</button>
    </form>
  </div>
</div>

<div class="card mt">
  <h2>Change password</h2>
  <form method="post" action="/account.php" class="row">
    <?= csrf_field() ?><input type="hidden" name="action" value="password">
    <input type="text" name="username" value="<?= h($me['username']) ?>" autocomplete="username" hidden>
    <label>Current password <input name="current" type="password" autocomplete="current-password" required></label>
    <label>New password <input name="password" type="password" autocomplete="new-password" required minlength="15"></label>
    <label>Confirm <input name="password2" type="password" autocomplete="new-password" required minlength="15"></label>
    <label>Authenticator code <input name="code" class="short" required autocomplete="one-time-code" maxlength="11"></label>
    <button type="submit">Change password</button>
  </form>
  <p class="small muted">At least 15 characters, not containing your username.</p>
</div>
<?php render_footer(['/assets/app.js']);
