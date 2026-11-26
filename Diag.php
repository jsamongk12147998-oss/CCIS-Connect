<?php
/**
 * CCIS Connect diagnostic. Copy to  C:\xampp\htdocs\ccis-connect\diag.php
 * open  http://localhost/ccis-connect/diag.php   then DELETE THIS FILE.
 * Works only from localhost. Never prints passwords, keys or key values.
 */
if (!in_array($_SERVER['REMOTE_ADDR'] ?? 'cli', ['127.0.0.1', '::1', 'cli'], true)) {
    http_response_code(403);
    exit('Local access only.');
}
ini_set('display_errors', '1');
error_reporting(E_ALL);
$root = __DIR__;
$rows = [];
function row($label, $ok, $detail = '')
{
    global $rows;
    $rows[] = [$label, $ok, $detail];
}
function h($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

// 1. PHP
row('PHP version (needs 8.2+)', version_compare(PHP_VERSION, '8.2.0', '>='), PHP_VERSION);
foreach (['pdo_mysql', 'curl', 'mbstring', 'sodium', 'openssl', 'json'] as $x) {
    row("PHP extension: $x", extension_loaded($x), extension_loaded($x) ? 'loaded' : 'MISSING: enable extension=' . $x . ' in php.ini, restart Apache');
}
row('php.ini in use', true, php_ini_loaded_file() ?: 'none');

// 2. .env
$envFile = $root . '/.env';
$env = [];
if (!is_file($envFile)) {
    $alts = array_filter(glob($root . '/.env*') ?: [], fn($f) => basename($f) !== '.env.example');
    row('.env file in project root', false, 'NOT FOUND at ' . $envFile . ($alts ? ' — found instead: ' . implode(', ', array_map('basename', $alts)) . ' (rename to exactly ".env")' : ' — copy .env.example to .env; make sure Windows did not name it ".env.txt"'));
} else {
    row('.env file in project root', true, $envFile);
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        $l = trim($l);
        if ($l === '' || $l[0] === '#' || strpos($l, '=') === false) {
            continue;
        }
        [$k, $v] = explode('=', $l, 2);
        $env[trim($k)] = trim($v, " \t\"'");
    }
}
$e = fn($k, $d = '') => $env[$k] ?? $d;
row('APP_ENV in .env', true, $e('APP_ENV', '(not set => production)'));
$key = base64_decode(preg_replace('/^base64:/', '', $e('APP_KEY')), true);
row('APP_KEY set and valid (32 bytes, base64)', $key !== false && strlen($key) === 32, $e('APP_KEY') === '' ? 'EMPTY: generate one' : ($key === false || strlen($key) !== 32 ? 'wrong format (need 44 chars ending in =)' : 'ok'));
row('BASE_PATH', true, $e('BASE_PATH', '/ccis-connect (default)') . ' — must match the URL folder');
row('DB settings', true, 'host=' . $e('DB_HOST', '127.0.0.1') . ' db=' . $e('DB_NAME', 'ccis_connect') . ' user=' . $e('DB_USER', 'root') . ' password=' . ($e('DB_PASS') === '' ? '(empty)' : '(set)'));

// 3. Files
foreach (['inc/bootstrap.php', 'inc/twofa.php', 'inc/mail.php', 'vendor/autoload.php', 'vendor/chillerlan/php-authenticator/src/Authenticator.php', 'auth/verify-2fa.php', 'faculty/setup-2fa.php', 'assets/css/twofa.css'] as $f) {
    row("file exists: $f", is_file("$root/$f"), is_file("$root/$f") ? '' : 'MISSING: copy the whole updated project over, including inc/ and vendor/');
}

// 4. Database
$pdo = null;
try {
    $pdo = new PDO('mysql:host=' . $e('DB_HOST', '127.0.0.1') . ';dbname=' . $e('DB_NAME', 'ccis_connect') . ';charset=utf8mb4', $e('DB_USER', 'root'), $e('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    row('database connection', true, 'ok, server ' . $pdo->query('select version()')->fetchColumn());
} catch (Throwable $t) {
    row('database connection', false, $t->getMessage());
}
if ($pdo) {
    $have = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['users', 'faculty_totp', 'faculty_backup_codes', 'webhook_events', 'login_attempts', 'password_resets', 'notifications', 'activity_logs', 'posts', 'connections'] as $t) {
        row("table: $t", in_array($t, $have, true), in_array($t, $have, true) ? '' : 'MISSING: run the SQL migrations');
    }
    $cols = fn($t) => in_array($t, $have, true) ? $pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN) : [];
    foreach (['notifications' => ['link'], 'payments' => ['refunded_at'], 'faculty_totp' => ['secret_encrypted', 'enabled', 'verified', 'last_used_step', 'last_used_at'], 'users' => ['headline', 'must_change_password']] as $t => $cs) {
        foreach ($cs as $c) {
            row("column: $t.$c", in_array($c, $cols($t), true), in_array($c, $cols($t), true) ? '' : 'MISSING: a migration was not applied');
        }
    }
    $qs = [
        'require_login lookup (every logged-in page)' => 'SELECT u.status,u.role,u.must_change_password,(SELECT COUNT(*) FROM faculty_totp t WHERE t.user_id=u.id AND t.enabled=1 AND t.verified=1) has2fa FROM users u WHERE u.id=1',
        'admin/faculty.php list' => "SELECT users.*,(SELECT COUNT(*) FROM faculty_totp t WHERE t.user_id=users.id AND t.enabled=1 AND t.verified=1) totp_on FROM users WHERE role='faculty' ORDER BY id DESC LIMIT 20",
        'admin/logs.php list' => 'SELECT a.*,u.username FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT 5',
        'notifications link lookup' => 'SELECT id,link FROM notifications LIMIT 1',
        'login throttle table' => 'SELECT COUNT(*) FROM login_attempts',
    ];
    foreach ($qs as $name => $sql) {
        try {
            $pdo->query($sql)->fetchAll();
            row("query: $name", true, 'ok');
        } catch (Throwable $t) {
            row("query: $name", false, $t->getMessage());
        }
    }
}

// 5. Load the real application code and see what throws
if (is_file("$root/inc/bootstrap.php")) {
    try {
        $_SERVER['SCRIPT_NAME'] = '/diag.php';
        ob_start();
        require "$root/inc/bootstrap.php";
        ob_end_clean();
        row('load inc/bootstrap.php (+ twofa.php, mail.php)', true, 'ok');
        row('APP_ENV as the app sees it', true, is_local() ? 'local (errors are shown)' : 'production (errors hidden) — the app is NOT reading APP_ENV=local from your .env');
        try {
            twofa_master_key();
            row('twofa_master_key()', true, 'ok');
        } catch (Throwable $t) {
            row('twofa_master_key()', false, $t->getMessage());
        }
        try {
            $s = generate_totp_secret();
            row('TOTP library + secret generation', strlen($s) === 32, strlen($s) . ' chars');
            row('QR rendering (no GD needed)', strlen(totp_qr_data_uri(create_totp_provisioning_uri($s, 'test@example.com'))) > 500, 'ok');
        } catch (Throwable $t) {
            row('TOTP library', false, get_class($t) . ': ' . $t->getMessage() . ' @ ' . basename($t->getFile()) . ':' . $t->getLine());
        }
    } catch (Throwable $t) {
        @ob_end_clean();
        row('load inc/bootstrap.php', false, get_class($t) . ': ' . $t->getMessage() . ' @ ' . basename($t->getFile()) . ':' . $t->getLine());
    }
}
$bad = count(array_filter($rows, fn($r) => !$r[1]));
?>
<!doctype html><meta charset="utf-8"><title>CCIS Connect diagnostic</title>
<style>body{font:14px system-ui,sans-serif;margin:24px;max-width:980px}table{border-collapse:collapse;width:100%}td{padding:5px 8px;border-bottom:1px solid #ddd;vertical-align:top}.ok{color:#0a7a3d;font-weight:600}.no{color:#c0182b;font-weight:700}tr.f{background:#fff0f0}</style>
<h2>CCIS Connect diagnostic</h2>
<p><b><?= $bad ? $bad . ' problem(s) found. Fix the red rows from the top down, then reload.' : 'No problems found by these checks.' ?></b> Delete this file when you are done.</p>
<table><?php foreach ($rows as [$l, $ok, $d]) {
    echo '<tr class="' . ($ok ? '' : 'f') . '"><td class="' . ($ok ? 'ok' : 'no') . '">' . ($ok ? 'OK' : 'FIX') . '</td><td>' . h($l) . '</td><td>' . h($d) . '</td></tr>';
} ?></table>