<?php
/**
 * Concurrency: A->B and B->A fired at the same instant must never leave two relationship rows.
 * Needs a multi-process server, e.g.  PHP_CLI_SERVER_WORKERS=6 php -S 127.0.0.1:8088 -t .   (or Apache/XAMPP).
 * Usage: php tests/connections_race_test.php http://127.0.0.1:8088 [rounds]
 */
$_SERVER['SCRIPT_NAME'] = '/tests/connections_race_test.php';
require __DIR__ . '/../inc/bootstrap.php';
require __DIR__ . '/http_test_lib.php';
$B = rtrim($argv[1] ?? 'http://127.0.0.1:8088', '/');
$rounds = (int) ($argv[2] ?? 40);
function mk($n)
{
    q('DELETE FROM users WHERE username=?', [$n]);
    q('INSERT INTO users(faculty_id,first_name,last_name,email,username,password,role,status,department,position) VALUES(?,?,?,?,?,?,?,?,?,?)', ['T-' . $n, 'Race', $n, $n . '@ccis.edu.ph', $n, password_hash('Campus@123', PASSWORD_DEFAULT), 'faculty', 'active', 'CCIS', 'Instructor']);
    $id = (int) db()->lastInsertId();
    ensure_totp_row($id);
    enable_totp($id);
    return $id;
}
function flogin($B, $name, $uid)
{
    pdo()->exec("UPDATE faculty_totp SET last_used_step=NULL WHERE user_id=$uid");
    $c = client();
    $r = req($c, 'GET', "$B/auth/login.php");
    req($c, 'POST', "$B/auth/login.php", ['csrf' => csrf_of($r['body']), 'login' => $name, 'password' => 'Campus@123']);
    $r = req($c, 'GET', "$B/auth/verify-2fa.php");
    $s = twofa_decrypt_secret(totp_row($uid)['secret_encrypted'], $uid);
    req($c, 'POST', "$B/auth/verify-2fa.php", ['csrf' => csrf_of($r['body']), 'code' => totp_lib()->setSecret($s)->code((floor(time() / 30)) * 30)]);
    return $c;
}
function cleanup_r()
{
    foreach (pdo()->query("SELECT id FROM users WHERE username LIKE 'tsr_%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        foreach (['notifications', 'faculty_totp', 'faculty_backup_codes', 'remember_tokens', 'user_sessions'] as $t) {
            try { pdo()->exec("DELETE FROM $t WHERE user_id=$id"); } catch (Throwable $e) {}
        }
        pdo()->exec("DELETE FROM connections WHERE requester_id=$id OR addressee_id=$id");
        pdo()->exec("DELETE FROM activity_logs WHERE user_id=$id");
        pdo()->exec("DELETE FROM users WHERE id=$id");
    }
    try { pdo()->exec('DELETE FROM login_attempts'); } catch (Throwable $e) {}
}
function post_multi($jobs)
{
    $mh = curl_multi_init();
    $hs = [];
    foreach ($jobs as [$c, $url, $data]) {
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_POSTFIELDS => http_build_query($data), CURLOPT_COOKIEFILE => $c['jar'], CURLOPT_COOKIEJAR => $c['jar']]);
        curl_multi_add_handle($mh, $h);
        $hs[] = $h;
    }
    do {
        curl_multi_exec($mh, $run);
        curl_multi_select($mh, 0.05);
    } while ($run);
    foreach ($hs as $h) {
        curl_multi_remove_handle($mh, $h);
    }
    curl_multi_close($mh);
}
cleanup_r();
$a = mk('tsr_a');
$b = mk('tsr_b');
$ca = flogin($B, 'tsr_a', $a);
$cb = flogin($B, 'tsr_b', $b);
$ta = csrf_of(req($ca, 'GET', "$B/directory.php")['body']);
$tb = csrf_of(req($cb, 'GET', "$B/directory.php")['body']);
$dups = 0;
$none = 0;
for ($i = 0; $i < $rounds; $i++) {
    pdo()->exec("DELETE FROM connections WHERE requester_id IN ($a,$b) OR addressee_id IN ($a,$b)");
    post_multi([
        [$ca, "$B/network.php", ['csrf' => $ta, 'act' => 'connect', 'id' => $b, 'back' => '/directory.php']],
        [$cb, "$B/network.php", ['csrf' => $tb, 'act' => 'connect', 'id' => $a, 'back' => '/directory.php']],
    ]);
    $n = (int) pdo()->query("SELECT COUNT(*) FROM connections WHERE (requester_id=$a AND addressee_id=$b) OR (requester_id=$b AND addressee_id=$a)")->fetchColumn();
    $dups += $n > 1 ? 1 : 0;
    $none += $n < 1 ? 1 : 0;
}
t("$rounds simultaneous A<->B requests never produce two relationship rows", $dups === 0, "$dups of $rounds rounds produced duplicate rows");
t("...and always leave one relationship", $none === 0, "$none rounds left none");
cleanup_r();
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
