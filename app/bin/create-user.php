<?php
declare(strict_types=1);
// Create a user or reset a password from the command line.
// Usage: sudo -u www-data php create-user.php <username> ["Display Name"]
//        The password is read from the BUDGETAPP_PASSWORD environment variable if set,
//        otherwise prompted for without echo.

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$_SERVER['REQUEST_METHOD'] = 'CLI';
require __DIR__ . '/../lib/bootstrap.php';

$user = $argv[1] ?? '';
$display = $argv[2] ?? '';
if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $user)) {
    fwrite(STDERR, "Usage: php create-user.php <username> [\"Display Name\"]\n");
    exit(2);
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
if (strlen($pass) < 15) {
    fwrite(STDERR, "Password must be at least 15 characters.\n");
    exit(3);
}
$hash = password_hash($pass, password_algo());
$st = db()->prepare('INSERT INTO app_user (username, display_name, password_hash) VALUES (?, ?, ?)
                     ON CONFLICT (username) DO UPDATE SET password_hash = EXCLUDED.password_hash, failed_logins = 0, locked_until = NULL,
                     display_name = CASE WHEN EXCLUDED.display_name <> \'\' THEN EXCLUDED.display_name ELSE app_user.display_name END
                     RETURNING (xmax = 0) AS inserted');
$st->execute([$user, $display, $hash]);
echo $st->fetchColumn() ? "Created user $user\n" : "Updated password for $user\n";
