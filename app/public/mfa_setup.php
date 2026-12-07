<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/mfa.php';

// Required authenticator enrollment: new accounts, and accounts whose MFA an admin reset.
$u = pending_user();

// After enrolling, show the recovery codes once, then continue sign-in.
if (!empty($_SESSION['show_recovery_codes'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_csrf();
        unset($_SESSION['show_recovery_codes']);
        redirect(login_next_step());
    }
    $codes = $_SESSION['show_recovery_codes'];
    render_header('Save your recovery codes');
    ?>
    <div class="card login wide">
      <h1>Save your recovery codes</h1>
      <p>If you lose your phone, each of these codes signs you in once instead of an authenticator code. Store them somewhere safe, such as a password manager. <strong>They will not be shown again.</strong></p>
      <pre class="codes" id="recovery-codes"><?= h(implode("\n", $codes)) ?></pre>
      <p class="row no-print"><button type="button" class="secondary" data-copy="recovery-codes">Copy</button><button type="button" class="secondary" data-print>Print</button></p>
      <form method="post" action="/mfa_setup.php">
        <?= csrf_field() ?>
        <label class="check"><input type="checkbox" required> I have saved these codes</label>
        <p><button type="submit">Continue</button></p>
      </form>
    </div>
    <?php
    render_footer(['/assets/app.js']);
    exit;
}

if (!$u) {
    flash('Your sign-in timed out. Start again.', 'err');
    redirect('/login.php');
}
if ($u['totp_enabled']) {
    redirect(login_next_step());
}

$_SESSION['enroll'] ??= ['uid' => (int)$u['id'], 'secret' => totp_new_secret()];
if ($_SESSION['enroll']['uid'] !== (int)$u['id']) {
    $_SESSION['enroll'] = ['uid' => (int)$u['id'], 'secret' => totp_new_secret()];
}
$secret = $_SESSION['enroll']['secret'];
$issuer = config()['app_name'] ?? 'Family Budget Planner';
$uri = totp_uri($secret, $u['username'], $issuer);

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (isset($_POST['cancel'])) {
        unset($_SESSION['pending'], $_SESSION['enroll']);
        redirect('/login.php');
    }
    if (account_locked($u)) {
        $error = 'Too many failed attempts. Wait 15 minutes and try again.';
    } elseif (($step = totp_verify($secret, (string)($_POST['code'] ?? ''))) !== null) {
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE app_user SET totp_secret = ?, totp_enabled = true, totp_last_step = ? WHERE id = ?')
            ->execute([seal_secret($secret), $step, $u['id']]);
        $codes = recovery_codes_issue((int)$u['id']);
        $pdo->commit();
        audit('mfa_enrolled', (int)$u['id'], $u['username'], '', (int)$u['id'], $u['username']);
        unset($_SESSION['enroll']);
        session_regenerate_id(true);
        $_SESSION['pending']['mfa_ok'] = true;
        $_SESSION['pending']['at'] = time();
        $_SESSION['show_recovery_codes'] = $codes;
        redirect('/mfa_setup.php');
    } else {
        record_failed_attempt($u, 'mfa_enroll');
        $error = 'That code did not match. Check that your phone\'s clock is set automatically, then enter the current code.';
    }
}

render_header('Set up two-factor authentication');
?>
<div class="card login wide">
  <h1>Set up two-factor authentication</h1>
  <p>Your account <strong><?= h($u['username']) ?></strong> needs an authenticator app before you can continue.</p>
  <ol class="steps">
    <li>Install <strong>Google Authenticator</strong> (or another authenticator app) on your phone.</li>
    <li>In the app, tap <strong>+</strong> and scan this QR code:
      <div class="qr" id="qr" data-uri="<?= h($uri) ?>" role="img" aria-label="QR code for your authenticator app"></div>
      <details class="small"><summary>Can't scan it? Enter the key instead</summary>
        <p>Account: <strong><?= h($u['username']) ?></strong><br>Key: <code class="secret"><?= h(trim(chunk_split($secret, 4, ' '))) ?></code><br>Type: time based, 6 digits</p>
      </details>
    </li>
    <li>Enter the 6-digit code the app shows:</li>
  </ol>
  <?php if ($error): ?><div class="flash err"><?= h($error) ?></div><?php endif; ?>
  <form method="post" action="/mfa_setup.php">
    <?= csrf_field() ?>
    <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" required maxlength="7" pattern="[0-9 ]{6,7}" aria-label="6-digit code" placeholder="123456">
    <p class="row"><button type="submit">Verify and turn on</button><button type="submit" name="cancel" value="1" class="secondary" formnovalidate>Cancel</button></p>
  </form>
</div>
<?php render_footer(['/assets/qrcode.js', '/assets/app.js']);
