<?php
/**
 * CCIS Connect — Faculty Google Authenticator (RFC 6238 TOTP) two-factor authentication.
 *
 * Loaded by inc/bootstrap.php. This file is the ONLY place that knows how 2FA works;
 * login.php, the 2FA pages, require_login() and the admin reset all call these helpers.
 *
 *  - TOTP maths are done by chillerlan/php-authenticator (RFC 4226/6238). Nothing here
 *    implements an OTP algorithm.
 *  - The shared secret is encrypted at rest (libsodium XChaCha20-Poly1305, key from APP_KEY).
 *  - Backup codes are stored only as keyed HMAC-SHA256 hashes and are single-use.
 *  - A faculty member who has only entered their password lives in a "pending" session
 *    ($_SESSION['2fa_pending_*']); there is NO $_SESSION['user'] until the second factor passes.
 *
 * Admins never use any of this.
 */
if (!function_exists('e')) {
    http_response_code(403);
    exit();
}

const TOTP_ISSUER = 'CCIS Connect';
const TOTP_PERIOD = 30;
const TOTP_DIGITS = 6;
const TWOFA_PENDING_TTL = 600; // seconds a password-verified login may wait for the 2nd factor
const TWOFA_MAX_SESSION_FAILS = 5; // wrong codes before the pending login is destroyed
const TWOFA_MAX_USER_FAILS = 10; // wrong codes per account per 15 min (survives re-entering the password)
const BACKUP_CODE_COUNT = 10;

// ---------------------------------------------------------------- crypto helpers
/** 32-byte master key from APP_KEY (base64). Throws if missing so 2FA fails closed, never open. */
function twofa_master_key(): string
{
    $raw = (string) env('APP_KEY', '');
    if (str_starts_with($raw, 'base64:')) {
        $raw = substr($raw, 7);
    }
    $key = base64_decode($raw, true);
    if ($key === false || strlen($key) !== 32) {
        throw new RuntimeException('APP_KEY is missing or invalid (needs 32 random bytes, base64 encoded).');
    }
    return $key;
}
function twofa_subkey(string $purpose): string
{
    return hash_hmac('sha256', 'ccis-connect:' . $purpose, twofa_master_key(), true);
}
function twofa_encrypt_secret(string $secret, int $uid): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
        $secret,
        'totp-secret:' . $uid, // binds the ciphertext to its owner: rows cannot be swapped between users
        $nonce,
        twofa_subkey('totp-secret-v1'),
    );
    return 'v1:' . base64_encode($nonce . $ct);
}
function twofa_decrypt_secret(string $stored, int $uid): ?string
{
    if (!str_starts_with($stored, 'v1:')) {
        return null;
    }
    $bin = base64_decode(substr($stored, 3), true);
    $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    if ($bin === false || strlen($bin) <= $n) {
        return null;
    }
    $pt = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
        substr($bin, $n),
        'totp-secret:' . $uid,
        substr($bin, 0, $n),
        twofa_subkey('totp-secret-v1'),
    );
    return $pt === false ? null : $pt;
}

// ---------------------------------------------------------------- TOTP
function totp_lib()
{
    static $ready = false;
    if (!$ready) {
        require_once __DIR__ . '/../vendor/autoload.php';
        $ready = true;
    }
    $o = new chillerlan\Authenticator\AuthenticatorOptions();
    $o->mode = 'totp';
    $o->algorithm = 'SHA1'; // what Google Authenticator implements
    $o->digits = TOTP_DIGITS;
    $o->period = TOTP_PERIOD;
    $o->adjacent = 1; // +/- one 30 s step of clock drift
    return new chillerlan\Authenticator\Authenticator($o);
}
/** New random 160-bit secret, Base32 (what authenticator apps expect). */
function generate_totp_secret(): string
{
    return totp_lib()->createSecret(20); // argument is BYTES: 20 bytes = 160 bits = 32 Base32 characters (RFC 4226 recommended)
}
/** otpauth:// provisioning URI per the Google Authenticator Key URI format. */
function create_totp_provisioning_uri(string $secret, string $accountName): string
{
    return 'otpauth://totp/' .
        rawurlencode(TOTP_ISSUER) .
        ':' .
        rawurlencode($accountName) .
        '?secret=' .
        rawurlencode($secret) .
        '&issuer=' .
        rawurlencode(TOTP_ISSUER) .
        '&algorithm=SHA1&digits=' .
        TOTP_DIGITS .
        '&period=' .
        TOTP_PERIOD;
}
/** QR rendered locally as an inline SVG data URI. The secret never goes to a third-party QR service. */
function totp_qr_data_uri(string $uri): string
{
    totp_lib();
    $opt = new chillerlan\QRCode\QROptions([
        'outputType' => chillerlan\QRCode\Output\QROutputInterface::MARKUP_SVG,
        'eccLevel' => chillerlan\QRCode\Common\EccLevel::M,
        'outputBase64' => true,
        'addQuietzone' => true,
        'drawLightModules' => false,
    ]);
    return (new chillerlan\QRCode\QRCode($opt))->render($uri);
}

function totp_row(int $uid): ?array
{
    return q('SELECT * FROM faculty_totp WHERE user_id=?', [$uid])->fetch() ?: null;
}
/** Returns the user's TOTP row, creating an UNVERIFIED one (enabled=0, verified=0) with a fresh secret if needed. */
function ensure_totp_row(int $uid): array
{
    if ($r = totp_row($uid)) {
        return $r;
    }
    q('INSERT IGNORE INTO faculty_totp(user_id,secret_encrypted,enabled,verified) VALUES(?,?,0,0)', [
        $uid,
        twofa_encrypt_secret(generate_totp_secret(), $uid),
    ]);
    return totp_row($uid);
}
function totp_is_enabled(int $uid): bool
{
    $r = totp_row($uid);
    return $r && $r['enabled'] && $r['verified'];
}
/** Decrypted secret for the enrollment page only. Never call this from an API or normal page. */
function totp_secret_for_enrollment(int $uid): string
{
    $r = ensure_totp_row($uid);
    $s = twofa_decrypt_secret($r['secret_encrypted'], $uid);
    if ($s === null) { // undecryptable (e.g. APP_KEY rotated): replace the unverified secret
        $s = generate_totp_secret();
        q('UPDATE faculty_totp SET secret_encrypted=?,enabled=0,verified=0,last_used_step=NULL WHERE user_id=?', [
            twofa_encrypt_secret($s, $uid),
            $uid,
        ]);
    }
    return $s;
}
/**
 * Verify a 6-digit code. Accepts the current step +/-1. Each time-step can be used once per user
 * (replay protection): the matching step is stored atomically and must be newer than the last one.
 */
function verify_totp_code(int $uid, string $code): bool
{
    $code = preg_replace('/\s+/', '', $code);
    if (!preg_match('/^\d{6}$/', $code)) {
        return false;
    }
    $r = totp_row($uid);
    $secret = $r ? twofa_decrypt_secret($r['secret_encrypted'], $uid) : null;
    if ($secret === null) {
        return false;
    }
    $auth = totp_lib()->setSecret($secret);
    $now = (int) floor(time() / TOTP_PERIOD);
    $matched = null;
    for ($off = -1; $off <= 1; $off++) { // evaluate all three: no early exit, no timing signal
        $step = $now + $off;
        if (hash_equals($auth->code($step * TOTP_PERIOD), $code)) {
            $matched = $step;
        }
    }
    if ($matched === null) {
        return false;
    }
    // atomic replay guard: only one request can advance last_used_step to $matched
    return q(
        'UPDATE faculty_totp SET last_used_step=?,last_used_at=NOW() WHERE user_id=? AND (last_used_step IS NULL OR last_used_step<?)',
        [$matched, $uid, $matched],
    )->rowCount() === 1;
}
function enable_totp(int $uid): void
{
    q('UPDATE faculty_totp SET enabled=1,verified=1 WHERE user_id=?', [$uid]);
}
function disable_totp(int $uid): void
{
    q('UPDATE faculty_totp SET enabled=0,verified=0,last_used_step=NULL,last_used_at=NULL WHERE user_id=?', [$uid]);
}
/**
 * Admin reset (lost phone): invalidates the old secret by replacing it with a fresh unverified one,
 * deletes every backup code and remember token. The faculty member must enroll again at next login.
 */
function reset_totp(int $uid): void
{
    $db = db();
    $db->beginTransaction();
    try {
        q('DELETE FROM faculty_backup_codes WHERE user_id=?', [$uid]);
        q('DELETE FROM remember_tokens WHERE user_id=?', [$uid]);
        if (totp_row($uid)) {
            q('UPDATE faculty_totp SET secret_encrypted=?,enabled=0,verified=0,last_used_step=NULL,last_used_at=NULL WHERE user_id=?', [
                twofa_encrypt_secret(generate_totp_secret(), $uid),
                $uid,
            ]);
        } else {
            ensure_totp_row($uid);
        }
        $db->commit();
    } catch (Throwable $t) {
        $db->rollBack();
        throw $t;
    }
}

// ---------------------------------------------------------------- backup codes
function backup_code_hash(string $code): string
{
    $norm = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    return hash_hmac('sha256', $norm, twofa_subkey('backup-code-v1'));
}
/** Replaces all codes with BACKUP_CODE_COUNT new ones. Returns the plaintext codes — show them once, never store them. */
function generate_backup_codes(int $uid, int $n = BACKUP_CODE_COUNT): array
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O/1/I
    $codes = [];
    $db = db();
    $own = !$db->inTransaction(); // may be called inside the caller's transaction
    if ($own) {
        $db->beginTransaction();
    }
    try {
        q('DELETE FROM faculty_backup_codes WHERE user_id=?', [$uid]);
        for ($i = 0; $i < $n; $i++) {
            $c = '';
            for ($j = 0; $j < 10; $j++) {
                $c .= $alphabet[random_int(0, 31)];
            } // 50 bits each
            q('INSERT INTO faculty_backup_codes(user_id,code_hash) VALUES(?,?)', [$uid, backup_code_hash($c)]);
            $codes[] = substr($c, 0, 5) . '-' . substr($c, 5);
        }
        if ($own) {
            $db->commit();
        }
    } catch (Throwable $t) {
        if ($own) {
            $db->rollBack();
        }
        throw $t;
    }
    return $codes;
}
/** Single-use: the UPDATE only matches an unused row, so two simultaneous requests cannot both succeed. */
function verify_backup_code(int $uid, string $code): bool
{
    if (strlen(preg_replace('/[^A-Za-z0-9]/', '', $code)) !== 10) {
        return false;
    }
    return q('UPDATE faculty_backup_codes SET used_at=NOW() WHERE user_id=? AND code_hash=? AND used_at IS NULL', [
        $uid,
        backup_code_hash($code),
    ])->rowCount() === 1;
}
function backup_codes_remaining(int $uid): int
{
    return (int) q('SELECT COUNT(*) FROM faculty_backup_codes WHERE user_id=? AND used_at IS NULL', [$uid])->fetchColumn();
}

// ---------------------------------------------------------------- sessions
function home_for(string $role): string
{
    return $role === 'admin' ? '/admin/dashboard.php' : '/feed.php';
}
/** Create the one and only authenticated session. $via2fa is true only when the second factor was completed. */
function establish_session(array $u, bool $via2fa): void
{
    session_regenerate_id(true);
    $_SESSION = [
        'user' => [
            'id' => (int) $u['id'],
            'role' => $u['role'],
            'name' => $u['first_name'] . ' ' . $u['last_name'],
        ],
        'last' => time(),
    ];
    $_SESSION['born'] = time();
    if ($via2fa) {
        $_SESSION['auth_2fa'] = true;
    }
    register_session((int) $u['id']); // appears under Security Center > Sessions
}
function destroy_session(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}
function clear_2fa_pending(): void
{
    unset($_SESSION['2fa_pending_user_id'], $_SESSION['2fa_pending_at'], $_SESSION['2fa_attempts']);
}
/** Faculty has proven the password. Store ONLY the user id + timestamp — no password, no role, no profile data. */
function start_2fa_pending_login(array $u): void
{
    session_regenerate_id(true);
    $_SESSION = [
        '2fa_pending_user_id' => (int) $u['id'],
        '2fa_pending_at' => time(),
        '2fa_attempts' => 0,
    ];
}
function is_2fa_pending(): bool
{
    if (!empty($_SESSION['user']) || empty($_SESSION['2fa_pending_user_id'])) {
        return false;
    }
    if (time() - (int) ($_SESSION['2fa_pending_at'] ?? 0) > TWOFA_PENDING_TTL) {
        clear_2fa_pending();
        return false;
    }
    return true;
}
/** Where a pending faculty member must go next (enroll vs. verify). */
function twofa_next_path(int $uid): string
{
    return totp_is_enabled($uid) ? '/auth/verify-2fa.php' : '/faculty/setup-2fa.php';
}
/** Guard for the 2FA pages. Returns the (fresh, DB-verified) faculty row or sends the visitor back to login. */
function require_2fa_pending(): array
{
    if (!empty($_SESSION['user'])) {
        go(home_for($_SESSION['user']['role']));
    }
    if (!is_2fa_pending()) {
        go('/auth/login.php');
    }
    $u = q("SELECT id,email,first_name,last_name,username,role,status FROM users WHERE id=? AND role='faculty'", [
        (int) $_SESSION['2fa_pending_user_id'],
    ])->fetch();
    if (!$u || $u['status'] !== 'active') {
        clear_2fa_pending();
        go('/auth/login.php');
    }
    return $u;
}
function twofa_throttle_ident(int $uid): string
{
    return hash('sha256', 'totp:' . $uid);
}
function twofa_throttled(int $uid): bool
{
    try {
        return q('SELECT COUNT(*) FROM login_attempts WHERE ident_hash=? AND created_at>NOW()-INTERVAL 15 MINUTE', [
            twofa_throttle_ident($uid),
        ])->fetchColumn() >= TWOFA_MAX_USER_FAILS;
    } catch (Throwable $x) {
        error_log('[ccis] 2FA throttle unavailable (run migration_001): ' . $x->getMessage());
        return true; // fail closed
    }
}
/**
 * Count a wrong second-factor attempt. After TWOFA_MAX_SESSION_FAILS the pending login is destroyed and
 * the user must enter their password again. (The account itself is never locked or disabled.)
 * Returns the number of attempts left, or 0 when the pending login was just invalidated.
 */
function twofa_register_failure(int $uid): int
{
    try {
        q('INSERT INTO login_attempts(ident_hash,ip_address) VALUES(?,?)', [twofa_throttle_ident($uid), client_ip()]);
    } catch (Throwable $x) {
    }
    $_SESSION['2fa_attempts'] = (int) ($_SESSION['2fa_attempts'] ?? 0) + 1;
    log_activity('faculty_2fa_failed', 'Attempt ' . $_SESSION['2fa_attempts'] . ' of ' . TWOFA_MAX_SESSION_FAILS, $uid);
    $left = TWOFA_MAX_SESSION_FAILS - $_SESSION['2fa_attempts'];
    if ($left <= 0) {
        clear_2fa_pending();
        return 0;
    }
    return $left;
}
/** Second factor accepted: swap the pending state for the real authenticated session. */
function complete_2fa_login(int $uid): void
{
    $u = q("SELECT * FROM users WHERE id=? AND role='faculty' AND status='active'", [$uid])->fetch();
    if (!$u) {
        clear_2fa_pending();
        go('/auth/login.php');
    }
    establish_session($u, true); // regenerates the id and wipes every 2fa_pending_* variable
    try {
        q('DELETE FROM login_attempts WHERE ident_hash=?', [twofa_throttle_ident($uid)]);
    } catch (Throwable $x) {
    }
}
/** True when this request is an authenticated faculty session that did NOT pass 2FA, or whose 2FA was reset. */
function faculty_session_lacks_2fa(array $dbRow): bool
{
    return $dbRow['role'] === 'faculty' && (empty($_SESSION['auth_2fa']) || !$dbRow['has2fa']);
}

// ---------------------------------------------------------------- page shell (login look & feel)
function twofa_page_head(string $title, string $extraCss = ''): void
{
    header('Cache-Control: no-store, max-age=0');
    header('Pragma: no-cache');
    header('Referrer-Policy: no-referrer');
    $A = BASE . '/assets';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' .
        e($title) .
        ' - CCIS Connect</title><link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet"><link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet"><link href="' .
        $A .
        '/css/login.css" rel="stylesheet"><link href="' .
        $A .
        '/css/twofa.css" rel="stylesheet"></head><body><div class="bg"></div><header class="top"><img src="' .
        $A .
        '/images/umak-logo.png" alt="UMak"><span>UNIVERSITY OF MAKATI</span><i></i><b>CCIS CONNECT</b></header><main class="stage tf-stage"><section class="glass tf-card">';
}
function twofa_page_foot(): void
{
    echo '<div class="foot"><i class="fa fa-shield-halved" aria-hidden="true"></i> Secure &nbsp;|&nbsp; CCIS Connect</div></section></main></body></html>';
}

/**
 * One-time display of freshly generated backup codes. The plaintext exists only in this response:
 * it is not stored in the session, the database or any log. Downloading/copying happens client-side.
 */
function twofa_render_backup_codes(array $codes, string $continueHref, string $title = 'Save your backup codes'): void
{
    echo '<h3>' . e($title) . '</h3><p class="sub">Each code works <b>once</b> if you lose access to Google Authenticator. They are shown only now and cannot be retrieved later — store them somewhere safe (a password manager or a printed copy).</p><ul class="tf-codes" id="codes" aria-label="Backup codes">';
    foreach ($codes as $c) {
        echo '<li><code>' . e($c) . '</code></li>';
    }
    echo '</ul><div class="tf-actions"><button type="button" class="tf-btn" id="cp"><i class="fa fa-copy" aria-hidden="true"></i> Copy</button><button type="button" class="tf-btn" id="dl"><i class="fa fa-download" aria-hidden="true"></i> Download</button><button type="button" class="tf-btn" onclick="print()"><i class="fa fa-print" aria-hidden="true"></i> Print</button></div>';
    echo '<label class="chk tf-ack"><input type="checkbox" id="ack"> I have saved these backup codes</label><a class="go tf-go disabled" id="cont" aria-disabled="true" href="' . e($continueHref) . '"><span>Continue</span></a>';
    echo '<script>(function(){var t=[].map.call(document.querySelectorAll("#codes code"),function(c){return c.textContent}).join("\n");
document.getElementById("cp").onclick=function(){navigator.clipboard&&navigator.clipboard.writeText(t).then(function(){document.getElementById("cp").textContent="Copied"})};
document.getElementById("dl").onclick=function(){var a=document.createElement("a");a.href=URL.createObjectURL(new Blob(["CCIS Connect backup codes (each works once)\n\n"+t+"\n"],{type:"text/plain"}));a.download="ccis-connect-backup-codes.txt";a.click()};
var k=document.getElementById("ack"),c=document.getElementById("cont");k.onchange=function(){c.classList.toggle("disabled",!k.checked);c.setAttribute("aria-disabled",String(!k.checked))};
c.onclick=function(e){if(!k.checked)e.preventDefault()}})();</script>';
}
