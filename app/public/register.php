<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/mfa.php';

if (empty(config()['allow_registration'])) {
    http_response_code(404);
    exit('Registration is disabled. Ask the administrator to create your account.');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $u = trim((string)($_POST['username'] ?? ''));
    $d = trim((string)($_POST['display_name'] ?? ''));
    $p = (string)($_POST['password'] ?? '');
    $p2 = (string)($_POST['password2'] ?? '');
    if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $u)) {
        $error = 'Username must be 3 to 64 letters, digits, dot, dash or underscore.';
    } elseif ($problem = password_problem($p, $u)) {
        $error = $problem;
    } elseif ($p !== $p2) {
        $error = 'Passwords do not match.';
    } else {
        try {
            // Self-registered accounts start as Viewers and must enroll MFA before first use.
            $st = db()->prepare("INSERT INTO app_user (username, display_name, role, password_hash) VALUES (?, ?, 'viewer', ?) RETURNING id");
            $st->execute([$u, mb_substr($d, 0, 120), password_hash($p, password_algo())]);
            $id = (int)$st->fetchColumn();
            audit('user_registered', $id, $u, 'self-registration, viewer', $id, $u);
            session_regenerate_id(true);
            $_SESSION['pending'] = ['uid' => $id, 'at' => time(), 'mfa_ok' => false];
            redirect(login_next_step());
        } catch (PDOException $e) {
            $error = 'That username is already taken.';
        }
    }
}

render_header('Create account');
?>
<div class="card login">
  <h1>Create account</h1>
  <?php if ($error): ?><div class="flash err"><?= h($error) ?></div><?php endif; ?>
  <form method="post" action="/register.php">
    <?= csrf_field() ?>
    <label for="u">Username</label><input id="u" name="username" required value="<?= h($_POST['username'] ?? '') ?>">
    <label for="d">Display name</label><input id="d" name="display_name" value="<?= h($_POST['display_name'] ?? '') ?>">
    <label for="p">Password (15+ characters)</label><input id="p" name="password" type="password" autocomplete="new-password" required>
    <label for="p2">Confirm password</label><input id="p2" name="password2" type="password" autocomplete="new-password" required>
    <p><button type="submit">Create account</button></p>
  </form>
</div>
<?php render_footer();
