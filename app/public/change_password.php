<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/mfa.php';

// Forced password change after signing in with an administrator-generated password.
$u = pending_user();
if (!$u || empty($_SESSION['pending']['mfa_ok'])) {
    redirect($u ? login_next_step() : '/login.php');
}
if (!$u['must_change_password']) {
    redirect(login_next_step());
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $p1 = (string)($_POST['password'] ?? '');
    $p2 = (string)($_POST['password2'] ?? '');
    if ($p1 !== $p2) {
        $error = 'The two passwords do not match.';
    } elseif ($problem = password_problem($p1, $u['username'])) {
        $error = $problem;
    } elseif (password_verify($p1, $u['password_hash'])) {
        $error = 'Choose a password different from the one you were given.';
    } else {
        db()->prepare('UPDATE app_user SET password_hash = ?, must_change_password = false, password_changed_at = now() WHERE id = ?')
            ->execute([password_hash($p1, password_algo()), $u['id']]);
        audit('password_changed', (int)$u['id'], $u['username'], 'first sign-in', (int)$u['id'], $u['username']);
        redirect(login_next_step());
    }
}

render_header('Choose your password');
?>
<div class="card login">
  <h1>Choose your password</h1>
  <p>You signed in with a temporary password. Set your own to finish.</p>
  <?php if ($error): ?><div class="flash err"><?= h($error) ?></div><?php endif; ?>
  <form method="post" action="/change_password.php">
    <?= csrf_field() ?>
    <input type="text" name="username" value="<?= h($u['username']) ?>" autocomplete="username" hidden>
    <label for="p1">New password (at least 15 characters)</label>
    <input id="p1" name="password" type="password" autocomplete="new-password" required minlength="15" autofocus>
    <label for="p2">Confirm new password</label>
    <input id="p2" name="password2" type="password" autocomplete="new-password" required minlength="15">
    <p><button type="submit">Save password and continue</button></p>
  </form>
</div>
<?php render_footer();
