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

function current_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    static $u = null;
    if ($u === null) {
        $st = db()->prepare('SELECT id, username, display_name FROM app_user WHERE id = ?');
        $st->execute([$_SESSION['uid']]);
        $u = $st->fetch() ?: null;
    }
    return $u;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        header('Location: /login.php');
        exit;
    }
    return $u;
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

/** Fetch a budget the current user owns, or stop with 404. */
function owned_budget(int $budgetId, int $userId): array
{
    $st = db()->prepare('SELECT * FROM budget WHERE id = ? AND owner_id = ?');
    $st->execute([$budgetId, $userId]);
    $b = $st->fetch();
    if (!$b) {
        http_response_code(404);
        exit('Budget not found.');
    }
    $b['period_labels'] = pg_array_parse($b['period_labels']);
    return $b;
}

/** Fetch a scenario whose budget the current user owns, or stop with 404. */
function owned_scenario(int $scenarioId, int $userId): array
{
    $st = db()->prepare('SELECT s.* FROM scenario s JOIN budget b ON b.id = s.budget_id WHERE s.id = ? AND b.owner_id = ?');
    $st->execute([$scenarioId, $userId]);
    $s = $st->fetch();
    if (!$s) {
        http_response_code(404);
        exit('Scenario not found.');
    }
    return $s;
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
        echo '<nav><a href="/">Budgets</a><a href="/import.php">Import spreadsheet</a>';
        echo '<span class="who">' . h($user['display_name'] ?: $user['username']) . '</span>';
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
