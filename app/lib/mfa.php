<?php
declare(strict_types=1);

// TOTP (RFC 6238, as used by Google Authenticator), secret encryption and recovery codes.

const TOTP_PERIOD = 30;
const TOTP_DIGITS = 6;
const TOTP_WINDOW = 1;            // accept one step before and after (clock drift)
const RECOVERY_CODE_COUNT = 10;
const B32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function base32_encode(string $bin): string
{
    $bits = '';
    foreach (str_split($bin) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= B32_ALPHABET[bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
}

function base32_decode(string $b32): string
{
    $b32 = strtoupper(preg_replace('/[\s=-]/', '', $b32));
    $bits = '';
    foreach (str_split($b32) as $c) {
        $v = strpos(B32_ALPHABET, $c);
        if ($v === false) {
            throw new InvalidArgumentException('Invalid base32');
        }
        $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

/** HOTP value for one counter step (RFC 4226 dynamic truncation). */
function hotp(string $key, int $counter, int $digits = TOTP_DIGITS, string $algo = 'sha1'): string
{
    $msg = pack('J', $counter);
    $h = hash_hmac($algo, $msg, $key, true);
    $o = ord($h[strlen($h) - 1]) & 0x0f;
    $bin = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($bin % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

function totp_new_secret(): string
{
    return base32_encode(random_bytes(20)); // 160-bit secret, 32 base32 characters
}

/**
 * Verify a code for a base32 secret. Returns the matched time step, or null.
 * $lastStep is the last step already accepted for this user; codes at or before it
 * are refused, so a code cannot be replayed.
 */
function totp_verify(string $secretB32, string $code, int $lastStep = 0, ?int $now = null): ?int
{
    $code = preg_replace('/\s+/', '', $code);
    if (!preg_match('/^\d{' . TOTP_DIGITS . '}$/', $code)) {
        return null;
    }
    $key = base32_decode($secretB32);
    $step = intdiv($now ?? time(), TOTP_PERIOD);
    for ($i = -TOTP_WINDOW; $i <= TOTP_WINDOW; $i++) {
        $s = $step + $i;
        if ($s > $lastStep && hash_equals(hotp($key, $s), $code)) {
            return $s;
        }
    }
    return null;
}

function totp_uri(string $secretB32, string $account, string $issuer): string
{
    return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
        . '?secret=' . $secretB32 . '&issuer=' . rawurlencode($issuer)
        . '&algorithm=SHA1&digits=' . TOTP_DIGITS . '&period=' . TOTP_PERIOD;
}

/** 32-byte key from config('secret_key'), base64 encoded in /etc/budgetapp/config.php. */
function app_secret_key(): string
{
    $k = base64_decode((string)(config()['secret_key'] ?? ''), true);
    if ($k === false || strlen($k) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('secret_key missing or invalid in config.php (re-run install.sh to create it)');
    }
    return $k;
}

function seal_secret(string $plain): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, app_secret_key()));
}

function open_secret(string $sealed): string
{
    if (!str_starts_with($sealed, 'v1:')) {
        throw new RuntimeException('Unknown secret format');
    }
    $raw = base64_decode(substr($sealed, 3), true);
    $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, app_secret_key());
    if ($plain === false) {
        throw new RuntimeException('Secret could not be decrypted (wrong secret_key?)');
    }
    return $plain;
}

function recovery_hash(string $code): string
{
    return hash_hmac('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code)), app_secret_key());
}

/** Replace a user's recovery codes; returns the new plain codes (shown once). */
function recovery_codes_issue(int $userId): array
{
    $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O or 1/I
    $codes = [];
    for ($i = 0; $i < RECOVERY_CODE_COUNT; $i++) {
        $c = '';
        for ($j = 0; $j < 10; $j++) {
            $c .= $alpha[random_int(0, strlen($alpha) - 1)];
        }
        $codes[] = substr($c, 0, 5) . '-' . substr($c, 5);
    }
    $pdo = db();
    $pdo->prepare('DELETE FROM mfa_recovery_code WHERE user_id = ?')->execute([$userId]);
    $st = $pdo->prepare('INSERT INTO mfa_recovery_code (user_id, code_hash) VALUES (?, ?)');
    foreach ($codes as $c) {
        $st->execute([$userId, recovery_hash($c)]);
    }
    return $codes;
}

/** Use a recovery code: true once per code. */
function recovery_code_use(int $userId, string $code): bool
{
    $st = db()->prepare('UPDATE mfa_recovery_code SET used_at = now()
                         WHERE id = (SELECT id FROM mfa_recovery_code WHERE user_id = ? AND code_hash = ? AND used_at IS NULL LIMIT 1)
                         RETURNING id');
    $st->execute([$userId, recovery_hash($code)]);
    return (bool)$st->fetchColumn();
}

function recovery_codes_left(int $userId): int
{
    $st = db()->prepare('SELECT count(*) FROM mfa_recovery_code WHERE user_id = ? AND used_at IS NULL');
    $st->execute([$userId]);
    return (int)$st->fetchColumn();
}

/** Check a user's TOTP code (or a recovery code) and record the step to stop replay. */
function mfa_check_user(array $user, string $input): string|false
{
    $input = trim($input);
    if (preg_match('/^\d{6}$/', preg_replace('/\s+/', '', $input)) && !empty($user['totp_secret'])) {
        $step = totp_verify(open_secret($user['totp_secret']), $input, (int)$user['totp_last_step']);
        if ($step !== null) {
            // Conditional update: a concurrent request with the same code cannot also succeed.
            $st = db()->prepare('UPDATE app_user SET totp_last_step = ? WHERE id = ? AND totp_last_step < ? RETURNING id');
            $st->execute([$step, $user['id'], $step]);
            return $st->fetchColumn() ? 'totp' : false;
        }
        return false;
    }
    if (preg_match('/^[A-Za-z0-9]{5}-?[A-Za-z0-9]{5}$/', $input) && recovery_code_use((int)$user['id'], $input)) {
        return 'recovery';
    }
    return false;
}

/** Generate a random password for new accounts and resets. */
function generate_password(int $len = 20): string
{
    $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%*-_=+';
    $p = '';
    for ($i = 0; $i < $len; $i++) {
        $p .= $alpha[random_int(0, strlen($alpha) - 1)];
    }
    return $p;
}

/** Password rules for passwords users choose themselves. Returns an error message or null. */
function password_problem(string $pw, string $username): ?string
{
    if (strlen($pw) < 15) {
        return 'Use at least 15 characters.';
    }
    if (strlen($pw) > 256) {
        return 'Use 256 characters or fewer.';
    }
    if (stripos($pw, $username) !== false) {
        return 'Do not include your username in the password.';
    }
    return null;
}
