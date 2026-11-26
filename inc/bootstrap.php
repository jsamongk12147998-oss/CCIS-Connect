<?php
/**
 * CCIS Connect core: config, DB, session, security helpers, layout.
 * Every page requires this file first.
 */

// ---------- Configuration (.env) ----------
foreach (
    @file(__DIR__ . '/../.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []
    as $line
) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
        continue;
    }
    [$k, $v] = explode('=', $line, 2);
    $_ENV[trim($k)] = trim($v, " \t\"'");
}
function env($k, $d = '')
{
    return $_ENV[$k] ?? (getenv($k) !== false ? getenv($k) : $d);
}
function is_local()
{
    return env('APP_ENV', 'production') === 'local';
}
define('BASE', rtrim(env('BASE_PATH', '/ccis-connect'), '/'));

ini_set('display_errors', is_local() ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// ---------- Security headers + hardened session ----------
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

$https =
    (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
    (env('TRUST_PROXY') && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
define('IS_HTTPS', $https);
if ($https) {
    header('Strict-Transport-Security: max-age=31536000');
}
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('ccis_sid');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $https,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

// ---------- Errors ----------
function is_api()
{
    return (strpos($_SERVER['SCRIPT_NAME'] ?? '', '/api/') !== false &&
        strpos($_SERVER['SCRIPT_NAME'], '/payments/') === false) ||
        str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
}
/** Stop the request with a friendly page (or JSON for API calls). Never leaks internals. */
function abort($code, $msg = null)
{
    $titles = [
        400 => 'Bad request',
        403 => 'Access denied',
        404 => 'Page not found',
        419 => 'Session expired',
        429 => 'Too many requests',
        500 => 'Something went wrong',
    ];
    $defaults = [
        403 => 'You are not authorized to access this page.',
        404 => 'The requested record does not exist.',
        419 => 'Your form expired. Please go back, refresh and try again.',
        429 => 'Too many requests. Please wait a moment and try again.',
        500 => 'An unexpected error occurred. Please try again later.',
    ];
    $msg = $msg ?: $defaults[$code] ?? 'Request could not be completed.';
    http_response_code($code);
    if (is_api()) {
        header('Content-Type: application/json');
        echo json_encode(['error' => $msg]);
        exit();
    }
    head($titles[$code] ?? 'Error');
    echo '<div class="card p-5 text-center col-md-6 mx-auto"><div class="display-4 text-success fw-bold">' .
        (int) $code .
        '</div><h1 class="h4">' .
        e($titles[$code] ?? 'Error') .
        '</h1><p class="text-muted">' .
        e($msg) .
        '</p><div><a class="btn btn-success" href="' .
        BASE .
        '/">Back to home</a></div></div>';
    foot();
    exit();
}
set_exception_handler(function (Throwable $t) {
    error_log(
        '[ccis] ' .
            get_class($t) .
            ': ' .
            $t->getMessage() .
            ' @ ' .
            $t->getFile() .
            ':' .
            $t->getLine(),
    );
    if (is_local()) {
        http_response_code(500);
        echo '<pre>' . e($t) . '</pre>';
        exit();
    }
    if (headers_sent()) {
        exit();
    }
    abort(500);
});

// ---------- Database ----------
function db()
{
    static $p;
    if (!$p) {
        $p = new PDO(
            'mysql:host=' .
                env('DB_HOST', '127.0.0.1') .
                ';dbname=' .
                env('DB_NAME', 'ccis_connect') .
                ';charset=utf8mb4',
            env('DB_USER', 'root'),
            env('DB_PASS', ''),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );
    }
    return $p;
}
function q($sql, $a = [])
{
    $s = db()->prepare($sql);
    $s->execute($a);
    return $s;
}

// ---------- Small helpers ----------
function e($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
} 
function peso($n)
{
    return '₱' . number_format((float) $n, 2);
}
function go($u)
{
    header('Location: ' . BASE . $u);
    exit();
}
/** Accept only internal paths ("/x/y"), never "//host" or schemes. */
function safe_path($p, $fallback = '/')
{
    return is_string($p) && preg_match('#^/(?!/)[A-Za-z0-9._~?=&%/\-\#]*$#', $p) ? $p : $fallback;
}
function flash($m = null, $t = 'success')
{
    if ($m) {
        $_SESSION['flash'] = [$m, $t];
        return;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}
function csrf()
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}
function csrf_field()
{
    return '<input type="hidden" name="csrf" value="' . csrf() . '">';
}
function csrf_check()
{
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($t) || !hash_equals(csrf(), $t)) {
        abort(419);
    }
}
function client_ip()
{
    return $_SERVER['REMOTE_ADDR'] ?? '';
}
function me()
{
    return $_SESSION['user'] ?? null;
}
/**
 * Password policy (authoritative, server side). Applies to every NEW or CHANGED password.
 * 8+ characters, at least one digit, at least one special character, no whitespace.
 * Equivalent to: ^(?=.*[0-9])(?=.*[^A-Za-z0-9\s])\S{8,}$
 * The value is never trimmed or altered. Returns an error string, or null when acceptable.
 * Existing accounts are NOT re-validated (only called when a password is being set).
 */
const PASSWORD_PATTERN = '/^(?=.*[0-9])(?=.*[^A-Za-z0-9\s])\S{8,}$/u';
function password_error($p)
{
    $p = (string) $p;
    if (preg_match('/\s/u', $p) || !preg_match('//u', $p)) {
        return 'Password cannot contain spaces.';
    }
    if (mb_strlen($p) < 8) {
        return 'Password must be at least 8 characters.';
    }
    if (!preg_match('/[0-9]/', $p)) {
        return 'Password must include at least one number.';
    }
    if (!preg_match('/[^A-Za-z0-9\s]/u', $p)) {
        return 'Password must include at least one special character (for example ! @ # $ % & *).';
    }
    return preg_match(PASSWORD_PATTERN, $p) ? null : 'Password does not meet the requirements.';
}
/**
 * Philippine mobile number: exactly 11 ASCII digits, nothing else. Never trims or rewrites the value.
 * Returns an error string, or null when valid. Empty is handled by the caller (optional vs required).
 */
function contact_error($v)
{
    $v = (string) $v;
    if (!preg_match('/^[0-9]{11}\z/', $v)) {
        if (preg_match('/[^0-9]/', $v)) {
            return 'Contact number may contain digits only (no letters, spaces or symbols).';
        }
        return 'Contact number must be exactly 11 digits (example: 09171234567).';
    }
    return null;
}
/**
 * Fixed-window rate limiter backed by the rate_limits table (migration 004).
 * Fails OPEN if the table is missing so a half-migrated install keeps working (and logs it).
 * Returns true when the request is allowed.
 */
function rate_ok($bucket, $max, $windowSec, $key = null)
{
    $key = hash('sha256', $bucket . '|' . ($key ?? (me()['id'] ?? client_ip())));
    try {
        q('DELETE FROM rate_limits WHERE hit_at<NOW()-INTERVAL 1 HOUR');
        $n = (int) q('SELECT COUNT(*) FROM rate_limits WHERE k=? AND hit_at>NOW()-INTERVAL ? SECOND', [$key, (int) $windowSec])->fetchColumn();
        if ($n >= $max) {
            return false;
        }
        q('INSERT INTO rate_limits(k) VALUES(?)', [$key]);
    } catch (Throwable $t) {
        error_log('[ccis] rate limiter unavailable (run migration_004): ' . $t->getMessage());
    }
    return true;
}
/** LIKE pattern with user wildcards escaped: '%' and '_' in the input match literally. */
function like_pat($s)
{
    return '%' . addcslashes((string) $s, '%_\\') . '%';
}
function csv_cell($v)
{
    $v = (string) $v;
    return isset($v[0]) && strpos("=+-@\t\r", $v[0]) !== false ? "'" . $v : $v;
} // blocks spreadsheet formula injection

require_once __DIR__ . '/twofa.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/schema.php'; // faculty Google Authenticator 2FA (TOTP, backup codes, pending-login state)
require_once __DIR__ . '/mail.php'; // SMTP / password-reset email

// ---------- Authentication / authorization ----------
/**
 * Require a signed-in, active user (and optionally a role). Re-checks the DB on every request so
 * deactivation, role changes and admin 2FA resets take effect immediately.
 *
 * Faculty additionally need a session that was created by completing 2FA ($_SESSION['auth_2fa']) and a
 * currently enabled+verified TOTP enrollment. A password-only ("pending") session has no $_SESSION['user'],
 * so it can never pass this function: it is redirected to the 2FA page instead.
 */
function require_login($role = null)
{
    $u = me();
    if (!$u) {
        if (is_2fa_pending()) {
            if (is_api()) {
                abort(401, 'Please finish signing in.');
            }
            go(twofa_next_path((int) $_SESSION['2fa_pending_user_id']));
        }
        if (is_api()) {
            abort(401, 'Please login again.');
        }
        go('/auth/login.php');
    }
    if (time() - ($_SESSION['last'] ?? 0) > 1800) {
        destroy_session();
        header('Location: ' . BASE . '/auth/login.php?timeout=1');
        exit();
    }
    if (time() - ($_SESSION['born'] ?? time()) > 28800) { // absolute lifetime: 8 hours, however active the session is
        destroy_session();
        header('Location: ' . BASE . '/auth/login.php?timeout=1');
        exit();
    }
    $_SESSION['last'] = time();
    schema_ensure(); // repairs databases that never received migrations 004/005 (Saved Items / Settings 500s)
    header('Cache-Control: private, no-store'); // authenticated pages are never kept in shared/back-button caches
    $row = q(
        "SELECT u.status,u.role,u.must_change_password,(SELECT COUNT(*) FROM faculty_totp t WHERE t.user_id=u.id AND t.enabled=1 AND t.verified=1) has2fa FROM users u WHERE u.id=?",
        [$u['id']],
    )->fetch();
    if (!$row || $row['status'] !== 'active' || faculty_session_lacks_2fa($row)) {
        destroy_session();
        header('Location: ' . BASE . '/auth/login.php');
        exit();
    }
    if (!session_still_valid((int) $u['id'])) { // signed out remotely (Security Center / administrator)
        destroy_session();
        if (is_api()) {
            abort(401, 'This session was signed out. Please login again.');
        }
        header('Location: ' . BASE . '/auth/login.php?revoked=1');
        exit();
    }
    $_SESSION['user']['role'] = $u['role'] = $row['role'];
    if (
        $row['must_change_password'] &&
        basename($_SERVER['SCRIPT_NAME']) !== 'change-password.php' &&
        basename($_SERVER['SCRIPT_NAME']) !== 'logout.php'
    ) {
        go('/auth/change-password.php');
    }
    if ($role && $u['role'] !== $role) {
        abort(403);
    }
    return $u;
}
function require_role($role)
{
    return require_login($role);
}

// ---------- Logging / notifications ----------
function log_activity($action, $desc = '', $uid = null)
{
    try {
        q(
            'INSERT INTO activity_logs(user_id,action,description,ip_address,user_agent) VALUES(?,?,?,?,?)',
            [
                $uid ?? (me()['id'] ?? null),
                substr($action, 0, 80),
                mb_substr(preg_replace('/[\x00-\x1f]/', ' ', (string) $desc), 0, 500),
                client_ip(),
                substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250),
            ],
        );
    } catch (Throwable $t) {
        error_log('[ccis] log_activity failed: ' . $t->getMessage());
    }
}
/** True when the user disabled this notification type. Security notices can never be muted. Fails open. */
function notif_muted($uid, $type)
{
    static $c = [];
    try {
        $c[$uid] ??= q('SELECT ntype FROM notification_preferences WHERE user_id=? AND enabled=0', [$uid])->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $t) {
        return false;
    }
    return in_array($type, $c[$uid], true);
}
/** $link is an internal path (e.g. "/faculty/billing.php") opened when the notification is clicked. */
function notify($uid, $title, $msg, $type = 'info', $link = null)
{
    if ($type !== 'security' && notif_muted((int) $uid, $type)) {
        return; // the recipient turned this category off in Notification settings
    }
    $link = $link ? safe_path($link, null) : null;
    try {
        q('INSERT INTO notifications(user_id,title,message,type,link) VALUES(?,?,?,?,?)', [
            $uid,
            mb_substr($title, 0, 120),
            $msg,
            $type,
            $link,
        ]);
    } catch (PDOException $x) {
        q('INSERT INTO notifications(user_id,title,message,type) VALUES(?,?,?,?)', [
            $uid,
            mb_substr($title, 0, 120),
            $msg,
            $type,
        ]);
    } // pre-migration fallback
}

// ---------- Billing ----------
// Recompute balance/status from amounts (never negative)
function refresh_bills($id = null)
{
    $w = $id ? ' AND id=' . (int) $id : '';
    db()->exec(
        "UPDATE faculty_bills SET amount_paid=LEAST(amount_paid,amount_due),balance=GREATEST(amount_due-LEAST(amount_paid,amount_due),0),status=IF(amount_paid>=amount_due,'paid',IF(due_date<CURDATE(),'overdue',IF(amount_paid>0,'partially_paid','unpaid'))) WHERE 1=1$w",
    );
}
function badge($s)
{
    $c =
        [
            'paid' => 'success',
            'unpaid' => 'secondary',
            'partially_paid' => 'warning',
            'overdue' => 'danger',
            'pending' => 'info',
            'failed' => 'danger',
            'cancelled' => 'dark',
            'refunded' => 'dark',
            'active' => 'success',
            'inactive' => 'secondary',
        ][$s] ?? 'secondary';
    return '<span class="badge text-bg-' .
        $c .
        '">' .
        e(strtoupper(str_replace('_', ' ', $s))) .
        '</span>';
}

// ---------- Layout (head(), foot(), shared widgets) ----------
require_once __DIR__ . '/layout.php';
