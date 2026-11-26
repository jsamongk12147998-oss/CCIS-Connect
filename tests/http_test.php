<?php
/**
 * End-to-end HTTP tests against a running instance (direct requests: the frontend is bypassed on purpose).
 * Usage: php -S 127.0.0.1:8088 -t .   then   php tests/http_test.php http://127.0.0.1:8088
 * Needs a seeded database (admin / Admin@12345) with APP_ENV=local. Creates and deletes its own test rows.
 */
$B = rtrim($argv[1] ?? 'http://127.0.0.1:8088', '/');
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
function pdo() { static $p; return $p ??= new PDO('mysql:host=127.0.0.1;dbname=ccis_connect;charset=utf8mb4', 'ccis_test', 'testpass', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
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

cleanup();
pdo()->exec("DELETE FROM rate_limits");

echo "Admin login + permission boundaries\n";
$anon = client();
t('anonymous API search -> 401', req($anon, 'GET', "$B/api/search.php?q=juan", null, ['Accept: application/json'])['code'] === 401);
t('anonymous admin/faculty.php redirects to login', str_contains(req($anon, 'GET', "$B/admin/faculty.php")['head'], 'login.php'));
$adm = client();
$r = login($adm, $B, 'admin', 'Admin@12345');
t('admin login redirects', in_array($r['code'], [302, 303]), "code {$r['code']}");

echo "Admin: create faculty (contact + password enforced server-side)\n";
$page = req($adm, 'GET', "$B/admin/faculty.php")['body'];
$cs = csrf_of($page);
$base = ['csrf' => $cs, 'action' => 'create', 'faculty_id' => 'T-001', 'first_name' => 'Test', 'last_name' => 'User', 'email' => 'tst1@ccis.edu.ph', 'username' => 'tst_one', 'password' => 'Campus@123', 'department' => 'CCIS', 'position' => 'Instructor', 'contact' => '09171234567'];
function create(&$adm, $B, $over) { global $base; $r = req($adm, 'POST', "$B/admin/faculty.php", array_merge($base, $over)); $f = req($adm, 'GET', "$B/admin/faculty.php"); return flash_text($f['body']); }
foreach (['0917123456' => 'short', '091712345678' => 'long', '09171ABC567' => 'letters', '09171-234567' => 'hyphen', '0917 123 4567' => 'spaces', ' 09171234567' => 'leading space'] as $bad => $why) {
    [$k, $m] = create($adm, $B, ['contact' => $bad, 'username' => 'tst_bad', 'email' => 'tstbad@ccis.edu.ph', 'faculty_id' => 'T-BAD']);
    t("contact rejected ($why)", $k === 'danger' && stripos($m, 'contact') !== false, $m);
}
t('no row saved for rejected contacts', (int) pdo()->query("SELECT COUNT(*) FROM users WHERE username='tst_bad'")->fetchColumn() === 0);
foreach (['Abcdefg1' => 'no special', 'Campus@' => 'short, no digit', 'Campus@ 123' => 'whitespace', 'Abc!defg' => 'no digit'] as $bad => $why) {
    [$k, $m] = create($adm, $B, ['password' => $bad, 'username' => 'tst_bad', 'email' => 'tstbad@ccis.edu.ph', 'faculty_id' => 'T-BAD']);
    t("password rejected ($why)", $k === 'danger' && stripos($m, 'password') !== false, $m);
}
t('no row saved for rejected passwords', (int) pdo()->query("SELECT COUNT(*) FROM users WHERE username='tst_bad'")->fetchColumn() === 0);
[$k, $m] = create($adm, $B, []);
t('valid contact + password creates account', $k === 'success', "$k $m");
$row = pdo()->query("SELECT contact_number,password FROM users WHERE username='tst_one'")->fetch();
t('contact stored as string with leading zero', ($row['contact_number'] ?? '') === '09171234567');
t('password stored hashed (not plaintext)', isset($row['password']) && $row['password'] !== 'Campus@123' && password_verify('Campus@123', $row['password']));
[$k, $m] = create($adm, $B, ['contact' => '', 'username' => 'tst_two', 'email' => 'tst2@ccis.edu.ph', 'faculty_id' => 'T-002']);
t('empty contact still allowed (field is optional)', $k === 'success', $m);
$uid = (int) pdo()->query("SELECT id FROM users WHERE username='tst_one'")->fetchColumn();

echo "Admin: edit faculty contact\n";
$edit = ['csrf' => $cs, 'action' => 'edit', 'id' => $uid, 'first_name' => 'Test', 'last_name' => 'User', 'email' => 'tst1@ccis.edu.ph', 'department' => 'CCIS', 'position' => 'Instructor'];
req($adm, 'POST', "$B/admin/faculty.php", $edit + ['contact' => '12345']);
t('edit with 5-digit contact is rejected, old value kept', pdo()->query("SELECT contact_number FROM users WHERE id=$uid")->fetchColumn() === '09171234567');
req($adm, 'POST', "$B/admin/faculty.php", $edit + ['contact' => "09999999999\n"]);
t('edit with trailing newline rejected (no \\n bypass)', pdo()->query("SELECT contact_number FROM users WHERE id=$uid")->fetchColumn() === '09171234567');
req($adm, 'POST', "$B/admin/faculty.php", $edit + ['contact' => '09998887777']);
t('edit with valid contact saved', pdo()->query("SELECT contact_number FROM users WHERE id=$uid")->fetchColumn() === '09998887777');
t('edit without CSRF token -> 419', req($adm, 'POST', "$B/admin/faculty.php", array_diff_key($edit, ['csrf' => 1]) + ['contact' => '09998887777'])['code'] === 419);

echo "Password reset flow (token) enforces policy and is single-use\n";
$tok = bin2hex(random_bytes(32));
pdo()->prepare("INSERT INTO password_resets(user_id,token_hash,expires_at) VALUES(?,?,DATE_ADD(NOW(),INTERVAL 60 MINUTE))")->execute([$uid, hash('sha256', $tok)]);
$rc = client();
$pg = req($rc, 'GET', "$B/auth/reset.php?token=$tok");
t('reset page renders with checklist hook', str_contains($pg['body'], 'data-pw-new') && str_contains($pg['body'], 'validate.js'));
$post = fn($pw, $cf) => req($rc, 'POST', "$B/auth/reset.php", ['csrf' => csrf_of($pg['body']), 'token' => $tok, 'password' => $pw, 'confirm' => $cf]);
foreach ([['Abcdefg1', 'Abcdefg1', 'no special'], ['Campus@', 'Campus@', 'short'], ['Campus@123', 'Campus@124', 'mismatch'], ['Campus@ 123', 'Campus@ 123', 'space']] as [$p, $c2, $why]) {
    $r = $post($p, $c2);
    t("reset rejects $why", str_contains($r['body'], 'role="alert"') && !str_contains($r['body'], 'Your password was updated'));
}
t('token still unused after rejections', pdo()->query("SELECT used_at IS NULL FROM password_resets WHERE token_hash='" . hash('sha256', $tok) . "'")->fetchColumn() == 1);
$r = $post('CampusConnect@1', 'CampusConnect@1');
t('reset accepts CampusConnect@1', str_contains($r['body'], 'Your password was updated'));
t('new password verifies in DB', password_verify('CampusConnect@1', pdo()->query("SELECT password FROM users WHERE id=$uid")->fetchColumn()));
$r = req($rc, 'GET', "$B/auth/reset.php?token=$tok");
t('token cannot be reused', str_contains($r['body'], 'invalid or has expired'));
$etok = bin2hex(random_bytes(32));
pdo()->prepare("INSERT INTO password_resets(user_id,token_hash,expires_at) VALUES(?,?,DATE_SUB(NOW(),INTERVAL 1 MINUTE))")->execute([$uid, hash('sha256', $etok)]);
t('expired token rejected', str_contains(req($rc, 'GET', "$B/auth/reset.php?token=$etok")['body'], 'invalid or has expired'));

echo "Change password (admin session; same code path as faculty)\n";
pdo()->exec("UPDATE users SET must_change_password=0 WHERE username='admin'");
$cp = req($adm, 'GET', "$B/auth/change-password.php");
t('change-password page has checklist hooks', str_contains($cp['body'], 'data-pw-new') && str_contains($cp['body'], 'data-pw-confirm'));
$ccs = csrf_of($cp['body']);
$chg = fn($new, $conf, $cur = 'Admin@12345') => req($adm, 'POST', "$B/auth/change-password.php", ['csrf' => $ccs, 'current' => $cur, 'new' => $new, 'confirm' => $conf]);
foreach ([['Abcdefg1', 'Abcdefg1'], ['Campus@', 'Campus@'], ['Campus@ 123', 'Campus@ 123'], ['Campus@123', 'Different@1'], ['NoDigits!!', 'NoDigits!!']] as [$n, $c2]) {
    $r = $chg($n, $c2);
    t("change rejects '$n' / '$c2'", $r['code'] === 200 && str_contains($r['body'], 'alert-danger'));
}
t('admin password unchanged after rejections', password_verify('Admin@12345', pdo()->query("SELECT password FROM users WHERE username='admin'")->fetchColumn()));
$r = $chg('Wrong@pass1', 'Wrong@pass1', 'bad-current');
t('wrong current password rejected', str_contains($r['body'], 'current password is incorrect'));

echo "Search API + page\n";
$r = req($adm, 'GET', "$B/api/search.php?q=" . urlencode('juan'), null, ['Accept: application/json']);
$j = json_decode($r['body'], true);
t('suggestions return JSON groups', $r['code'] === 200 && !empty($j['groups']) && $j['groups'][0]['cat'] === 'faculty', $r['body']);
t('exact/prefix name ranks first', ($j['groups'][0]['items'][0]['title'] ?? '') === 'Juan Dela Cruz');
$j = json_decode(req($adm, 'GET', "$B/api/search.php?q=a")['body'], true);
t('1-char query returns min flag, no results', !empty($j['min']) && $j['total'] === 0);
$j = json_decode(req($adm, 'GET', "$B/api/search.php?q=" . urlencode('juan cruz'))['body'], true);
t('multi-word query matches across fields', ($j['groups'][0]['items'][0]['title'] ?? '') === 'Juan Dela Cruz');
$j = json_decode(req($adm, 'GET', "$B/api/search.php?q=" . urlencode("' OR 1=1 -- "))['body'], true);
t('SQL injection string handled safely (no error, 0 results)', isset($j['total']) && $j['total'] === 0);
$j = json_decode(req($adm, 'GET', "$B/api/search.php?q=" . urlencode('%%'))['body'], true);
t('LIKE wildcards are escaped (%% matches nothing)', ($j['total'] ?? -1) === 0);
$j = json_decode(req($adm, 'GET', "$B/api/search.php?q=" . urlencode('admin'))['body'], true);
t('admin accounts are not exposed in faculty results', empty(array_filter($j['groups'] ?? [], fn($g) => $g['cat'] === 'faculty')));
$page = req($adm, 'GET', "$B/search.php?q=" . urlencode('<script>alert(1)</script>'))['body'];
t('query is HTML-escaped on results page (no XSS)', !str_contains($page, '<script>alert(1)</script>'));
$page = req($adm, 'GET', "$B/search.php?q=juan&cat=faculty&sort=newest")['body'];
t('category tab keeps the query', str_contains($page, 'q=juan') && str_contains($page, 'value="juan"'));
t('results page shows highlighted match', str_contains($page, '<mark>Juan</mark>') || str_contains($page, '<mark>juan</mark>'));
t('result counts shown on tabs', (bool) preg_match('/Faculty <span class="bdg">\d+<\/span>/', $page));
pdo()->exec("UPDATE users SET status='inactive' WHERE username='juan.delacruz'");
$j = json_decode(req($adm, 'GET', "$B/api/search.php?q=juan")['body'], true);
t('inactive accounts are not searchable', ($j['total'] ?? -1) === 0);
pdo()->exec("UPDATE users SET status='active' WHERE username='juan.delacruz'");
pdo()->exec("DELETE FROM rate_limits");
$codes = [];
for ($i = 0; $i < 95; $i++) { $codes[] = req($adm, 'GET', "$B/api/search.php?q=juan")['code']; }
t('API rate limit kicks in (429 after 90/min)', in_array(429, $codes, true) && $codes[0] === 200, implode(',', array_unique($codes)));
pdo()->exec("DELETE FROM rate_limits");

cleanup();
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
