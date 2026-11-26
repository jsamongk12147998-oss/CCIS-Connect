<?php
// Shared helpers for the HTTP tests.
$pass = $fail = 0;
function t($n, $c, $extra = '') { global $pass, $fail; if ($c) { $pass++; echo "  ok   $n\n"; } else { $fail++; echo "  FAIL $n $extra\n"; } }
function client() { return ['jar' => tempnam(sys_get_temp_dir(), 'cj')]; }
function req(&$c, $method, $url, $data = null, $hdr = []) {
    $h = curl_init($url);
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HEADER => 1, CURLOPT_COOKIEJAR => $c['jar'], CURLOPT_COOKIEFILE => $c['jar'], CURLOPT_FOLLOWLOCATION => 0, CURLOPT_HTTPHEADER => $hdr]);
    if ($method === 'POST') { curl_setopt($h, CURLOPT_POST, 1); curl_setopt($h, CURLOPT_POSTFIELDS, http_build_query($data ?? [])); }
    $r = curl_exec($h); $code = curl_getinfo($h, CURLINFO_HTTP_CODE); $hs = curl_getinfo($h, CURLINFO_HEADER_SIZE); curl_close($h);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
function csrf_of($html) { preg_match('/name="csrf"[^>]*value="([a-f0-9]{64})"|name="csrf" content="([a-f0-9]{64})"|<meta name="csrf" content="([a-f0-9]{64})"/', $html, $m); return $m[1] ?: ($m[2] ?? '') ?: ($m[3] ?? ''); }
function pdo() { static $p; return $p ??= new PDO('mysql:host=127.0.0.1;dbname=' . (getenv('CCIS_TEST_DB') ?: 'ccis_connect') . ';charset=utf8mb4', 'ccis_test', 'testpass', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
function cleanup() {
    $ids = pdo()->query("SELECT id FROM users WHERE username LIKE 'tst_%'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        foreach (['notifications', 'password_resets', 'faculty_totp', 'faculty_backup_codes', 'remember_tokens', 'activity_logs', 'connections'] as $t) {
            try { pdo()->exec("DELETE FROM $t WHERE " . ($t === 'connections' ? "requester_id=$id OR addressee_id=$id" : "user_id=$id")); } catch (Throwable $e) {}
        }
        pdo()->exec("DELETE FROM users WHERE id=$id");
    }
}
function login(&$c, $B, $user, $pw) { $r = req($c, 'GET', "$B/auth/login.php"); $r = req($c, 'POST', "$B/auth/login.php", ['csrf' => csrf_of($r['body']), 'login' => $user, 'password' => $pw]); return $r; }
function flash_text($html) { return preg_match('/class="alert alert-(\w+)"[^>]*>(.*?)<\/div>/s', $html, $m) ? [$m[1], html_entity_decode(strip_tags($m[2]))] : [null, '']; }

