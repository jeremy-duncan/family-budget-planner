<?php
declare(strict_types=1);
// Create a user, reset a password, or clear MFA from the command line (run as www-data).
//
//   sudo -u www-data php create-user.php <username> ["Display Name"] [--role admin|editor|viewer]
//       Creates the user, or resets the password of an existing one (and clears a lockout).
//       The password is read from BUDGETAPP_PASSWORD if set, otherwise prompted for without echo.
//       New users must enroll an authenticator app at their first sign-in.
//       Default role: admin if no administrator exists yet, otherwise editor.
//
//   sudo -u www-data php create-user.php <username> --reset-mfa
//       Clears the user's authenticator and recovery codes (break-glass, e.g. lost phone).

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$_SERVER['REQUEST_METHOD'] = 'CLI';
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/mfa.php';

$args = array_slice($argv, 1);
$role = null;
$resetMfa = false;
$pos = [];
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '--role') {
        $role = $args[++$i] ?? '';
    } elseif ($args[$i] === '--reset-mfa') {
        $resetMfa = true;
    } else {
        $pos[] = $args[$i];
    }
}
$user = $pos[0] ?? '';
$display = $pos[1] ?? '';
if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $user) || ($role !== null && !isset(ROLES[$role]))) {
    fwrite(STDERR, "Usage: php create-user.php <username> [\"Display Name\"] [--role admin|editor|viewer]\n"
        . "       php create-user.php <username> --reset-mfa\n");
    exit(2);
}

$cli = 'cli:' . (getenv('SUDO_USER') ?: get_current_user());

if ($resetMfa) {
    $st = db()->prepare('UPDATE app_user SET totp_secret = NULL, totp_enabled = false, totp_last_step = 0, failed_logins = 0, locked_until = NULL
                         WHERE username = ? RETURNING id');
    $st->execute([$user]);
    $id = $st->fetchColumn();
    if (!$id) {
        fwrite(STDERR, "No user named $user.\n");
        exit(3);
    }
    db()->prepare('DELETE FROM mfa_recovery_code WHERE user_id = ?')->execute([$id]);
    audit('mfa_reset', (int)$id, $user, 'command line', null, $cli);
    echo "MFA cleared for $user; they must set up an authenticator app at their next sign-in.\n";
    exit(0);
}

$pass = getenv('BUDGETAPP_PASSWORD');
if ($pass === false || $pass === '') {
    fwrite(STDOUT, 'Password (15+ characters): ');
    shell_exec('stty -echo');
    $pass = rtrim((string)fgets(STDIN), "\r\n");
    shell_exec('stty echo');
    fwrite(STDOUT, "\nConfirm password: ");
    shell_exec('stty -echo');
    $pass2 = rtrim((string)fgets(STDIN), "\r\n");
    shell_exec('stty echo');
    fwrite(STDOUT, "\n");
    if ($pass !== $pass2) {
        fwrite(STDERR, "Passwords do not match.\n");
        exit(3);
    }
}
if ($problem = password_problem($pass, $user)) {
    fwrite(STDERR, $problem . "\n");
    exit(3);
}

$hasAdmin = (bool)db()->query("SELECT 1 FROM app_user WHERE role = 'admin' AND is_active LIMIT 1")->fetchColumn();
$newRole = $role ?? ($hasAdmin ? 'editor' : 'admin');
$hash = password_hash($pass, password_algo());
$st = db()->prepare('INSERT INTO app_user (username, display_name, password_hash, role) VALUES (?, ?, ?, ?)
                     ON CONFLICT (username) DO UPDATE SET password_hash = EXCLUDED.password_hash, failed_logins = 0, locked_until = NULL,
                       must_change_password = false, is_active = true,
                       role = CASE WHEN ?::text IS NULL THEN app_user.role ELSE EXCLUDED.role END,
                       display_name = CASE WHEN EXCLUDED.display_name <> \'\' THEN EXCLUDED.display_name ELSE app_user.display_name END
                     RETURNING id, (xmax = 0) AS inserted, role');
$st->execute([$user, $display, $hash, $newRole, $role]);
$r = $st->fetch();
audit($r['inserted'] ? 'user_created' : 'password_reset', (int)$r['id'], $user, 'command line, role ' . $r['role'], null, $cli);
echo ($r['inserted'] ? "Created user $user" : "Updated password for $user (account enabled, lockout cleared)") . " with role {$r['role']}.\n";
echo "At sign-in they will be asked to set up an authenticator app if they have not already.\n";
