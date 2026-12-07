<?php
declare(strict_types=1);

// Common bootstrap: config, database, session, CSRF, auth, output helpers.

const APP_ROOT = __DIR__ . '/..';

function config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $path = getenv('BUDGETAPP_CONFIG') ?: '/etc/budgetapp/config.php';
        if (!is_readable($path)) {
            http_response_code(500);
            exit('Configuration file not readable: ' . htmlspecialchars($path));
        }
        $cfg = require $path;
    }
    return $cfg;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = config();
        try {
            $pdo = new PDO($c['db_dsn'], $c['db_user'], $c['db_pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            error_log('budgetapp: database connection failed: ' . $e->getMessage());
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, "Database connection failed: " . $e->getMessage() . "\n");
                exit(1);
            }
            http_response_code(503);
            header('Retry-After: 30');
            exit('The budget database is not available right now. Try again shortly; if it continues, check that PostgreSQL is running.');
        }
    }
    return $pdo;
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_name('BUDGETSESS');
    if (!session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Strict',
    ])) {
        error_log('budgetapp: session_set_cookie_params failed; check for php_admin_value session.* overrides');
    }
    ini_set('session.use_strict_mode', '1');
    session_start();
    $idle = (int)(config()['session_idle_minutes'] ?? 30) * 60;
    if (isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > $idle) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = time();
}

function send_security_headers(): void
{
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
    // HSTS, X-Content-Type-Options, X-Frame-Options and Referrer-Policy are set by Apache.
    header('Cache-Control: no-store');
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function money(float $v): string
{
    $neg = $v < 0;
    $s = '$' . number_format(abs($v), 2);
    return $neg ? '-' . $s : $s;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function require_csrf(): void
{
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(400);
        exit('Invalid or expired form token. Go back, reload the page and try again.');
    }
}

const ROLES = ['admin' => 'Administrator', 'editor' => 'Editor', 'viewer' => 'Viewer'];
const PENDING_LOGIN_SECONDS = 600;

/** The fully signed-in user (password + MFA + password change done), or null. */
function current_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    static $u = null;
    if ($u === null) {
        $st = db()->prepare('SELECT id, username, display_name, role, is_active, totp_enabled, must_change_password
                             FROM app_user WHERE id = ?');
        $st->execute([$_SESSION['uid']]);
        $u = $st->fetch() ?: null;
        if (!$u || !$u['is_active']) {
            // Account removed or disabled: end the session immediately.
            $_SESSION = [];
            session_regenerate_id(true);
            $u = null;
        }
    }
    return $u;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        redirect('/login.php');
    }
    // An admin reset MFA or the password while this session was open: finish setup first.
    if (!$u['totp_enabled'] || $u['must_change_password']) {
        $_SESSION['pending'] = ['uid' => (int)$u['id'], 'at' => time(), 'mfa_ok' => (bool)$u['totp_enabled']];
        unset($_SESSION['uid']);
        redirect(login_next_step());
    }
    return $u;
}

function is_admin(array $u): bool
{
    return $u['role'] === 'admin';
}

function can_create_budgets(array $u): bool
{
    return in_array($u['role'], ['admin', 'editor'], true);
}

function require_role(array $u, string ...$roles): void
{
    if (!in_array($u['role'], $roles, true)) {
        http_response_code(403);
        exit('You do not have permission to do that.');
    }
}

// ---- Staged sign-in: password, then MFA (enroll or verify), then forced password change ----

/** The account in the middle of signing in, or null if there is none or it timed out. */
function pending_user(): ?array
{
    $p = $_SESSION['pending'] ?? null;
    if (!$p || time() - $p['at'] > PENDING_LOGIN_SECONDS) {
        unset($_SESSION['pending']);
        return null;
    }
    $st = db()->prepare('SELECT * FROM app_user WHERE id = ? AND is_active');
    $st->execute([$p['uid']]);
    return $st->fetch() ?: null;
}

/** Where the signing-in user goes next; completes sign-in when nothing is left. */
function login_next_step(): string
{
    $u = pending_user();
    if (!$u) {
        unset($_SESSION['pending']);
        return '/login.php';
    }
    if (!$u['totp_enabled']) {
        return '/mfa_setup.php';
    }
    if (empty($_SESSION['pending']['mfa_ok'])) {
        return '/mfa.php';
    }
    if ($u['must_change_password']) {
        return '/change_password.php';
    }
    session_regenerate_id(true);
    unset($_SESSION['pending']);
    $_SESSION['uid'] = (int)$u['id'];
    db()->prepare('UPDATE app_user SET last_login = now(), failed_logins = 0, locked_until = NULL WHERE id = ?')->execute([$u['id']]);
    audit('login', (int)$u['id'], $u['username'], '', (int)$u['id'], $u['username']);
    return '/';
}

/** Count a failed password or MFA attempt; 5 in a row lock the account for 15 minutes. */
function record_failed_attempt(?array $u, string $what): void
{
    if ($u) {
        db()->prepare("UPDATE app_user SET failed_logins = failed_logins + 1,
                       locked_until = CASE WHEN failed_logins + 1 >= 5 THEN now() + interval '15 minutes' ELSE locked_until END
                       WHERE id = ?")->execute([$u['id']]);
        audit($what . '_failed', (int)$u['id'], $u['username'], '', (int)$u['id'], $u['username']);
    }
    $_SESSION['login_fail'] = ($_SESSION['login_fail'] ?? 0) + 1;
    $_SESSION['login_fail_at'] = time();
}

function account_locked(?array $u): bool
{
    if (($_SESSION['login_fail'] ?? 0) >= 5 && time() - ($_SESSION['login_fail_at'] ?? 0) < 900) {
        return true;
    }
    if (!$u || empty($u['locked_until'])) {
        return false;
    }
    return strtotime($u['locked_until']) > time();
}

/** Write one security event. Actor defaults to the signed-in user. */
function audit(string $action, ?int $targetId = null, string $target = '', string $detail = '', ?int $actorId = null, string $actorName = ''): void
{
    if ($actorId === null && ($cu = current_user())) {
        $actorId = (int)$cu['id'];
        $actorName = $cu['username'];
    }
    db()->prepare('INSERT INTO audit_log (actor_id, actor_name, action, target_id, target, detail, ip) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$actorId, $actorName, $action, $targetId, mb_substr($target, 0, 200), mb_substr($detail, 0, 1000), $_SERVER['REMOTE_ADDR'] ?? 'cli']);
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function flash(?string $msg = null, string $type = 'ok'): ?array
{
    if ($msg !== null) {
        $_SESSION['flash'] = ['msg' => $msg, 'type' => $type];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function password_algo(): string|int
{
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
}

/**
 * Access level a user has to a budget:
 *   manage  owner (editor or admin role) or any admin: edit, share, delete
 *   edit    shared with edit access, user role editor or admin
 *   view    shared with view access, or the user's role is viewer
 *   none
 */
function budget_access_level(array $budget, array $user): string
{
    if (is_admin($user)) {
        return 'manage';
    }
    $owner = (int)$budget['owner_id'] === (int)$user['id'];
    $share = null;
    if (!$owner) {
        $st = db()->prepare('SELECT access FROM budget_share WHERE budget_id = ? AND user_id = ?');
        $st->execute([$budget['id'], $user['id']]);
        $share = $st->fetchColumn() ?: null;
        if (!$share) {
            return 'none';
        }
    }
    if ($user['role'] === 'viewer') {
        return 'view';
    }
    return $owner ? 'manage' : ($share === 'edit' ? 'edit' : 'view');
}

const ACCESS_RANK = ['none' => 0, 'view' => 1, 'edit' => 2, 'manage' => 3];

/** Load a budget the user may use at level $need (view, edit, manage), or stop with 404/403. */
function budget_for(int $budgetId, array $user, string $need = 'view'): array
{
    $st = db()->prepare('SELECT * FROM budget WHERE id = ?');
    $st->execute([$budgetId]);
    $b = $st->fetch();
    $level = $b ? budget_access_level($b, $user) : 'none';
    if ($level === 'none') {
        http_response_code(404);
        exit('Budget not found.');
    }
    if (ACCESS_RANK[$level] < ACCESS_RANK[$need]) {
        http_response_code(403);
        exit('You have ' . $level . ' access to this budget; this needs ' . $need . ' access.');
    }
    $b['period_labels'] = pg_array_parse($b['period_labels']);
    $b['access'] = $level;
    return $b;
}

/** Load a scenario through its budget's access check. Returns [scenario, budget]. */
function scenario_for(int $scenarioId, array $user, string $need = 'view'): array
{
    $st = db()->prepare('SELECT * FROM scenario WHERE id = ?');
    $st->execute([$scenarioId]);
    $s = $st->fetch();
    if (!$s) {
        http_response_code(404);
        exit('Scenario not found.');
    }
    return [$s, budget_for((int)$s['budget_id'], $user, $need)];
}

/** Budgets visible to the user, with their access level. Admins see all. */
function visible_budgets(array $user): array
{
    if (is_admin($user)) {
        $st = db()->query('SELECT b.*, u.username AS owner_name FROM budget b JOIN app_user u ON u.id = b.owner_id ORDER BY b.updated_at DESC');
    } else {
        $st = db()->prepare('SELECT b.*, u.username AS owner_name FROM budget b JOIN app_user u ON u.id = b.owner_id
                             WHERE b.owner_id = :u OR EXISTS (SELECT 1 FROM budget_share s WHERE s.budget_id = b.id AND s.user_id = :u)
                             ORDER BY b.updated_at DESC');
        $st->execute(['u' => $user['id']]);
    }
    $out = [];
    foreach ($st->fetchAll() as $b) {
        $b['access'] = budget_access_level($b, $user);
        $out[] = $b;
    }
    return $out;
}

/** Parse a one-dimensional PostgreSQL array literal ({a,"b c",3.5}) into a PHP array of strings. */
function pg_array_parse(?string $lit): array
{
    if ($lit === null || $lit === '' || $lit === '{}') {
        return [];
    }
    $s = substr($lit, 1, -1);
    $out = [];
    $len = strlen($s);
    $i = 0;
    while ($i < $len) {
        if ($s[$i] === '"') {
            $i++;
            $val = '';
            while ($i < $len && $s[$i] !== '"') {
                if ($s[$i] === '\\') {
                    $i++;
                }
                $val .= $s[$i];
                $i++;
            }
            $i++; // closing quote
            $out[] = $val;
        } else {
            $j = strpos($s, ',', $i);
            if ($j === false) {
                $j = $len;
            }
            $tok = substr($s, $i, $j - $i);
            $out[] = ($tok === 'NULL') ? null : $tok;
            $i = $j;
        }
        if ($i < $len && $s[$i] === ',') {
            $i++;
        }
    }
    return $out;
}

/** Build a PostgreSQL array literal from PHP values. */
function pg_array_literal(array $vals): string
{
    $parts = [];
    foreach ($vals as $v) {
        if ($v === null) {
            $parts[] = 'NULL';
        } elseif (is_int($v) || is_float($v)) {
            $parts[] = (string)$v;
        } else {
            $parts[] = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$v) . '"';
        }
    }
    return '{' . implode(',', $parts) . '}';
}

/** Parse user-typed money ("$1,234.50", "", "-20") into a float rounded to cents. */
function parse_money(mixed $v): float
{
    if (!is_string($v) && !is_numeric($v)) {
        return 0.0;
    }
    $s = preg_replace('/[^0-9.\-]/', '', (string)$v);
    if ($s === '' || $s === '-' || !is_numeric($s)) {
        return 0.0;
    }
    return round((float)$s, 2);
}

function render_header(string $title, ?array $user = null): void
{
    send_security_headers();
    $app = config()['app_name'] ?? 'Family Budget Planner';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . h($title) . ' | ' . h($app) . '</title>';
    echo '<link rel="stylesheet" href="/assets/app.css">';
    echo '</head><body>';
    echo '<header class="topbar"><a class="brand" href="/">' . h($app) . '</a>';
    if ($user) {
        echo '<nav><a href="/">Budgets</a>';
        if (can_create_budgets($user)) {
            echo '<a href="/import.php">Import spreadsheet</a>';
        }
        if (is_admin($user)) {
            echo '<a href="/users.php">Users</a><a href="/audit.php">Audit log</a>';
        }
        echo '<a class="who" href="/account.php" title="Account and security">' . h($user['display_name'] ?: $user['username'])
            . ' <span class="role-badge">' . h(ROLES[$user['role']] ?? $user['role']) . '</span></a>';
        echo '<form method="post" action="/logout.php" class="inline">' . csrf_field() . '<button class="link">Sign out</button></form></nav>';
    }
    echo '</header><main>';
    if ($f = flash()) {
        echo '<div class="flash ' . h($f['type']) . '">' . h($f['msg']) . '</div>';
    }
}

function render_footer(array $scripts = []): void
{
    echo '</main>';
    foreach ($scripts as $s) {
        echo '<script src="' . h($s) . '"></script>';
    }
    echo '</body></html>';
}

if (PHP_SAPI !== 'cli') {
    start_session();
}
