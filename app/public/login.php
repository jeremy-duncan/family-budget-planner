<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $user = trim((string)($_POST['username'] ?? ''));
    $pass = (string)($_POST['password'] ?? '');

    // Throttle per session and per account: 5 failures lock the account for 15 minutes.
    $_SESSION['login_fail'] = $_SESSION['login_fail'] ?? 0;
    $st = db()->prepare('SELECT id, password_hash, failed_logins, locked_until > now() AS locked FROM app_user WHERE username = ?');
    $st->execute([$user]);
    $row = $st->fetch();
    if (($_SESSION['login_fail'] >= 5 && time() - ($_SESSION['login_fail_at'] ?? 0) < 900) || ($row && $row['locked'])) {
        $error = 'Too many failed attempts. Wait 15 minutes and try again.';
    } elseif ($row && password_verify($pass, $row['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$row['id'];
        $_SESSION['login_fail'] = 0;
        if (password_needs_rehash($row['password_hash'], password_algo())) {
            db()->prepare('UPDATE app_user SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($pass, password_algo()), $row['id']]);
        }
        db()->prepare('UPDATE app_user SET last_login = now(), failed_logins = 0, locked_until = NULL WHERE id = ?')->execute([$row['id']]);
        redirect('/');
    } else {
        if (!$row) {
            password_verify($pass, '$argon2id$v=19$m=65536,t=4,p=1$UzR0TWM5ejd5LlY0Ry9Xcg$DWCu5Vk8GYIEsAIOmSFXcR1jBXE5XWHS0BB1PeTcAOs'); // equalize timing
        } else {
            db()->prepare("UPDATE app_user SET failed_logins = failed_logins + 1,
                           locked_until = CASE WHEN failed_logins + 1 >= 5 THEN now() + interval '15 minutes' ELSE locked_until END
                           WHERE id = ?")->execute([$row['id']]);
        }
        $_SESSION['login_fail']++;
        $_SESSION['login_fail_at'] = time();
        error_log('budgetapp: failed login for "' . substr(preg_replace('/[^A-Za-z0-9._-]/', '?', $user), 0, 64) . '" from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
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
    <input id="u" name="username" autocomplete="username" required autofocus>
    <label for="p">Password</label>
    <input id="p" name="password" type="password" autocomplete="current-password" required>
    <p><button type="submit">Sign in</button></p>
  </form>
  <?php if (!empty(config()['allow_registration'])): ?>
    <p class="small">No account? <a href="/register.php">Create one</a>.</p>
  <?php endif; ?>
</div>
<?php render_footer();
