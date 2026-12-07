<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/mfa.php';

// Second step of sign-in for accounts that already use an authenticator app.
$u = pending_user();
if (!$u) {
    flash('Your sign-in timed out. Start again.', 'err');
    redirect('/login.php');
}
if (!$u['totp_enabled']) {
    redirect('/mfa_setup.php');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (isset($_POST['cancel'])) {
        unset($_SESSION['pending']);
        redirect('/login.php');
    }
    if (account_locked($u)) {
        $error = 'Too many failed attempts. Wait 15 minutes and try again.';
    } else {
        $how = mfa_check_user($u, (string)($_POST['code'] ?? ''));
        if ($how) {
            session_regenerate_id(true);
            $_SESSION['pending']['mfa_ok'] = true;
            if ($how === 'recovery') {
                $left = recovery_codes_left((int)$u['id']);
                audit('mfa_recovery_code_used', (int)$u['id'], $u['username'], "$left left", (int)$u['id'], $u['username']);
                flash("You signed in with a recovery code. $left recovery codes left; create new ones from Account if you are running low.", $left <= 3 ? 'err' : 'ok');
            }
            redirect(login_next_step());
        }
        record_failed_attempt($u, 'mfa');
        $error = 'That code is not valid. Codes change every 30 seconds; enter the current one.';
    }
}

render_header('Verification code');
?>
<div class="card login">
  <h1>Verification code</h1>
  <p>Enter the 6-digit code from Google Authenticator (or your authenticator app) for <strong><?= h($u['username']) ?></strong>.</p>
  <?php if ($error): ?><div class="flash err"><?= h($error) ?></div><?php endif; ?>
  <form method="post" action="/mfa.php">
    <?= csrf_field() ?>
    <label for="code">Code</label>
    <input id="code" name="code" autocomplete="one-time-code" required autofocus maxlength="11" pattern="[0-9 ]{6,7}|[A-Za-z0-9]{5}-?[A-Za-z0-9]{5}">
    <p class="row"><button type="submit">Verify</button><button type="submit" name="cancel" value="1" class="secondary" formnovalidate>Cancel</button></p>
  </form>
  <details class="small"><summary>Lost your phone?</summary>
    <p>Enter one of your recovery codes (format <code>ABCDE-FGHJK</code>) in the box above. Each code works once. If you have none left, ask an administrator to reset your MFA.</p>
  </details>
</div>
<?php render_footer();
