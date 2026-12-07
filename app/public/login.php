<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

if (current_user()) {
    redirect('/');
}

// Valid Argon2id hash of a random string, so an unknown username costs the same time as a wrong password.
const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$UzR0TWM5ejd5LlY0Ry9Xcg$DWCu5Vk8GYIEsAIOmSFXcR1jBXE5XWHS0BB1PeTcAOs';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $username = trim((string)($_POST['username'] ?? ''));
    $pass = (string)($_POST['password'] ?? '');
    $st = db()->prepare('SELECT * FROM app_user WHERE username = ?');
    $st->execute([$username]);
    $u = $st->fetch() ?: null;

    if (account_locked($u)) {
        $error = 'Too many failed attempts. Wait 15 minutes and try again.';
    } elseif ($u && $u['is_active'] && password_verify($pass, $u['password_hash'])) {
        if (password_needs_rehash($u['password_hash'], password_algo())) {
            db()->prepare('UPDATE app_user SET password_hash = ? WHERE id = ?')->execute([password_hash($pass, password_algo()), $u['id']]);
        }
        session_regenerate_id(true);
        $_SESSION['login_fail'] = 0;
        $_SESSION['pending'] = ['uid' => (int)$u['id'], 'at' => time(), 'mfa_ok' => false];
        redirect(login_next_step());
    } else {
        if (!$u) {
            password_verify($pass, DUMMY_HASH);
        }
        record_failed_attempt($u, 'password');
        error_log('budgetapp: failed login for "' . substr(preg_replace('/[^A-Za-z0-9._-]/', '?', $username), 0, 64) . '" from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
        // Same message for unknown, disabled and wrong-password accounts.
        $error = 'Invalid username or password.';
    }
}

render_header('Sign in');
?>
<div class="card login">
  <h1>Sign in</h1>
  <?php if ($error): ?><div class="flash err"><?= h($error) ?></div><?php endif; ?>
  <form method="post" action="/login.php">
    <?= csrf_field() ?>
    <label for="u">Username</label>
    <input id="u" name="username" autocomplete="username" required autofocus value="<?= h($_POST['username'] ?? '') ?>">
    <label for="p">Password</label>
    <input id="p" name="password" type="password" autocomplete="current-password" required>
    <p><button type="submit">Continue</button></p>
  </form>
  <p class="small muted">You will be asked for a code from your authenticator app next.</p>
  <?php if (!empty(config()['allow_registration'])): ?>
    <p class="small">No account? <a href="/register.php">Create one</a>.</p>
  <?php endif; ?>
</div>
<?php render_footer();
