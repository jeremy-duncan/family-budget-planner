<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $user = trim((string)($_POST['username'] ?? ''));
    $pass = (string)($_POST['password'] ?? '');

    // Simple per-session throttle against password guessing.
    $_SESSION['login_fail'] = $_SESSION['login_fail'] ?? 0;
    if ($_SESSION['login_fail'] >= 5 && time() - ($_SESSION['login_fail_at'] ?? 0) < 300) {
        $error = 'Too many failed attempts. Wait 5 minutes and try again.';
    } else {
        $st = db()->prepare('SELECT id, password_hash FROM app_user WHERE username = ?');
        $st->execute([$user]);
        $row = $st->fetch();
        if ($row && password_verify($pass, $row['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$row['id'];
            $_SESSION['login_fail'] = 0;
            if (password_needs_rehash($row['password_hash'], password_algo())) {
                db()->prepare('UPDATE app_user SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($pass, password_algo()), $row['id']]);
            }
            db()->prepare('UPDATE app_user SET last_login = now() WHERE id = ?')->execute([$row['id']]);
            redirect('/');
        }
        $_SESSION['login_fail']++;
        $_SESSION['login_fail_at'] = time();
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
