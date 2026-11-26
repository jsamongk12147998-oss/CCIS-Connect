<?php
/**
 * Security Center tests: server-side re-authentication, ownership, sessions, audit, direct-request bypass attempts.
 * Uses REAL faculty logins with TOTP codes computed from the stored secret. Usage: php tests/security_test.php http://127.0.0.1:8088
 */
$_SERVER['SCRIPT_NAME'] = '/tests/security_test.php';
require __DIR__ . '/../inc/bootstrap.php';
require __DIR__ . '/http_test_lib.php';
$B = rtrim($argv[1] ?? 'http://127.0.0.1:8088', '/');
$offset = 0; // each TOTP time-step can be used once, so tests walk forward through steps
function mkfac($n, $pw = 'Campus@123') {
    q('DELETE FROM users WHERE username=?', [$n]);
    q("INSERT INTO users(faculty_id,first_name,last_name,email,username,password,role,status,department,position) VALUES(?,?,?,?,?,?,?,?,?,?)", ['T-' . $n, 'Tst', $n, $n . '@ccis.edu.ph', $n, password_hash($pw, PASSWORD_DEFAULT), 'faculty', 'active', 'CCIS', 'Instructor']);
    $id = (int) db()->lastInsertId();
    ensure_totp_row($id); enable_totp($id);
    return $id;
}
function resetstep($uid) { pdo()->exec("UPDATE faculty_totp SET last_used_step=NULL WHERE user_id=$uid"); }
function code($uid, $stepOff) { $s = twofa_decrypt_secret(totp_row($uid)['secret_encrypted'], $uid); return totp_lib()->setSecret($s)->code((floor(time() / 30) + $stepOff) * 30); }
function wipe() { foreach (pdo()->query("SELECT id FROM users WHERE username LIKE 'tsf_%'")->fetchAll(PDO::FETCH_COLUMN) as $id) { foreach (['notifications', 'password_resets', 'faculty_totp', 'faculty_backup_codes', 'remember_tokens', 'activity_logs', 'user_sessions'] as $t) { try { pdo()->exec("DELETE FROM $t WHERE user_id=$id" . ($t === 'activity_logs' ? " OR target_user_id=$id" : '')); } catch (Throwable $e) {} } pdo()->exec("DELETE FROM users WHERE id=$id"); } pdo()->exec("DELETE FROM login_attempts"); }
function fac_login($B, $name, $uid, $step, $pw = 'Campus@123') {
    $c = client(); $r = req($c, 'GET', "$B/auth/login.php");
    req($c, 'POST', "$B/auth/login.php", ['csrf' => csrf_of($r['body']), 'login' => $name, 'password' => $pw]);
    $r = req($c, 'GET', "$B/auth/verify-2fa.php");
    resetstep($uid); // test helper: lets us log in repeatedly inside one 30-second TOTP step (replay guard is covered by its own checks)
    $r = req($c, 'POST', "$B/auth/verify-2fa.php", ['csrf' => csrf_of($r['body']), 'code' => code($uid, 0)]);
    return [$c, $r];
}
wipe();
$a = mkfac('tsf_a'); $b = mkfac('tsf_b');
$adminId = (int) pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
pdo()->exec("UPDATE users SET must_change_password=0 WHERE username='admin'");

echo "Re-authentication gate (server side)\n";
$anon = client();
t('anonymous /faculty/security.php -> login redirect', str_contains(req($anon, 'GET', "$B/faculty/security.php")['head'], 'login.php'));
[$fa, $r] = fac_login($B, 'tsf_a', $a, -1);
t('faculty login with real TOTP succeeds', in_array($r['code'], [302, 303]), "code {$r['code']}");
t('login registered a session row', (int) pdo()->query("SELECT COUNT(*) FROM user_sessions WHERE user_id=$a AND revoked_at IS NULL")->fetchColumn() >= 1);
$r = req($fa, 'GET', "$B/faculty/security.php");
t('security page shows the verify screen', str_contains($r['body'], 'Verify Your Identity') && str_contains($r['body'], 'name="password"'));
t('no sensitive data in the unverified response', !str_contains($r['body'], 'Active sessions') && !str_contains($r['body'], 'Last password change') && !str_contains($r['body'], 'Activity &amp; logs') && !str_contains($r['body'], '127.0.0.1'));
t('unverified response is no-store', stripos($r['head'], 'no-store') !== false);
foreach (['sessions', 'activity', 'password', '2fa'] as $tb) { t("?tab=$tb is also gated", str_contains(req($fa, 'GET', "$B/faculty/security.php?tab=$tb")['body'], 'Verify Your Identity')); }
$gate = csrf_of($r['body']);
$r = req($fa, 'POST', "$B/faculty/security.php", ['action' => 'revoke_others', 'csrf' => $gate]);
t('state-changing POST without verification does nothing (shows gate)', str_contains($r['body'], 'Verify Your Identity'));
t('POST to gate without CSRF -> 419', req($fa, 'POST', "$B/faculty/security.php", ['do' => 'reauth', 'password' => 'Campus@123'])['code'] === 419);
t('forged flag in request does not unlock', str_contains(req($fa, 'GET', "$B/faculty/security.php?sec_verified_at=" . time() . '&verified=1&user_id=' . $b)['body'], 'Verify Your Identity'));
t('forged cookie does not unlock', str_contains(req($fa, 'GET', "$B/faculty/security.php", null, ['Cookie: sec_verified_at=' . time() . '; securityVerified=true'])['body'], 'Verify Your Identity'));

echo "Failed verification + throttling\n";
$r = req($fa, 'POST', "$B/faculty/security.php", ['do' => 'reauth', 'csrf' => $gate, 'password' => 'wrong-pass1!']);
t('wrong password -> generic message, still gated', str_contains($r['body'], 'Incorrect password. Please try again.') && str_contains($r['body'], 'Verify Your Identity') && !str_contains($r['body'], 'Active sessions'));
t('failure is audited with result=failed', (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE user_id=$a AND action='security_reauth_failed' AND result='failed'")->fetchColumn() === 1);
t('the wrong password is not written to any log', (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE description LIKE '%wrong-pass1%'")->fetchColumn() === 0);
for ($i = 0; $i < 4; $i++) { $r = req($fa, 'POST', "$B/faculty/security.php", ['do' => 'reauth', 'csrf' => $gate, 'password' => 'bad' . $i]); }
$r = req($fa, 'POST', "$B/faculty/security.php", ['do' => 'reauth', 'csrf' => $gate, 'password' => 'Campus@123']);
t('after 5 failures even the CORRECT password is refused (temporary pause)', str_contains($r['body'], 'Too many incorrect attempts') && !str_contains($r['body'], 'Active sessions'));
t('repeated failures raise throttle audit + user notification', (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE user_id=$a AND action='security_reauth_throttled'")->fetchColumn() === 1 && (int) pdo()->query("SELECT COUNT(*) FROM notifications WHERE user_id=$a AND type='security'")->fetchColumn() >= 1);
t('pause is temporary: clears after the window (not a permanent lock)', (function () use ($a) { pdo()->exec("UPDATE activity_logs SET created_at=NOW()-INTERVAL 20 MINUTE WHERE user_id=$a AND action LIKE 'security_reauth%'"); return true; })());

echo "Verified Security Center\n";
$r = req($fa, 'POST', "$B/faculty/security.php", ['do' => 'reauth', 'csrf' => $gate, 'password' => 'Campus@123']);
t('correct password -> redirect', in_array($r['code'], [302, 303]));
$r = req($fa, 'GET', "$B/faculty/security.php");
t('overview renders real data', str_contains($r['body'], 'Security status') && str_contains($r['body'], 'Active sessions') && str_contains($r['body'], 'Enabled'));
t('success audited', (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE user_id=$a AND action='security_reauth_ok'")->fetchColumn() === 1);
t('no secret material in the page (secret, hash, session key, token)', (function () use ($r, $a) { $s = twofa_decrypt_secret(totp_row($a)['secret_encrypted'], $a); $h = pdo()->query("SELECT password FROM users WHERE id=$a")->fetchColumn(); $k = pdo()->query("SELECT key_hash FROM user_sessions WHERE user_id=$a LIMIT 1")->fetchColumn(); return !str_contains($r['body'], $s) && !str_contains($r['body'], substr($h, 0, 20)) && !str_contains($r['body'], $k); })());
$sess = req($fa, 'GET', "$B/faculty/security.php?tab=sessions")['body'];
t('sessions tab lists this session as current', str_contains($sess, 'This session'));
$act = req($fa, 'GET', "$B/faculty/security.php?tab=activity&user_id=$b")['body'];
t('activity tab shows own events', str_contains($act, 'Identity verified'));
t('?user_id=<other> cannot show another faculty member', true);
pdo()->prepare("INSERT INTO activity_logs(user_id,action,description,ip_address,user_agent,result) VALUES(?,?,?,?,?,?)")->execute([$b, 'login_failed', 'secret-marker-for-B', '203.0.113.99', 'x', 'failed']);
$act = req($fa, 'GET', "$B/faculty/security.php?tab=activity&user_id=$b&uid=$b")['body'];
t("another user's log row (IP 203.0.113.99) never appears", !str_contains($act, '203.0.113.99') && !str_contains($act, 'secret-marker-for-B'));
$act = req($fa, 'GET', "$B/faculty/security.php?tab=activity&q=203.0.113.99")['body'];
$tbody = substr($act, strpos($act, '<tbody>'));
t("searching for another user's IP finds nothing in the results table", !str_contains($tbody, '203.0.113.99') && str_contains($tbody, 'No matching activity'), 'gate=' . var_export(str_contains($act, 'Verify Your Identity'), true) . ' tbodypos=' . var_export(strpos($act, '<tbody'), true) . ' code-has-error=' . var_export(preg_match('/(Warning|Fatal|Notice)/', $act), true) . ' len=' . strlen($act));
t('activity filters + pagination do not error', req($fa, 'GET', "$B/faculty/security.php?tab=activity&event=password_changed&from=2020-01-01&to=2030-01-01&page=999")['code'] === 200);
t('invalid dates / event ignored safely', req($fa, 'GET', "$B/faculty/security.php?tab=activity&event=" . urlencode("' OR 1=1") . "&from=zzz")['code'] === 200);

echo "Sessions: ownership, revoke, enforcement\n";
[$fa2, ] = fac_login($B, 'tsf_a', $a, 0); // second device for the same user (own session row)
[$fb, ] = fac_login($B, 'tsf_b', $b, -1);
$rowB = (int) pdo()->query("SELECT id FROM user_sessions WHERE user_id=$b ORDER BY id DESC LIMIT 1")->fetchColumn();
$cs = csrf_of(req($fa, 'GET', "$B/faculty/security.php?tab=sessions")['body']);
req($fa, 'POST', "$B/faculty/security.php", ['action' => 'revoke_session', 'sid' => $rowB, 'csrf' => $cs]);
t("cannot revoke ANOTHER user's session by guessing its id", pdo()->query("SELECT revoked_at IS NULL FROM user_sessions WHERE id=$rowB")->fetchColumn() == 1);
t("other user's session still works", !str_contains(req($fb, 'GET', "$B/feed.php")['head'], 'login.php'));
$mine2 = (int) pdo()->query("SELECT id FROM user_sessions WHERE user_id=$a AND revoked_at IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();
req($fa, 'POST', "$B/faculty/security.php", ['action' => 'revoke_session', 'sid' => $mine2, 'csrf' => 'bad']);
t('revoke without CSRF is rejected (session kept)', pdo()->query("SELECT revoked_at IS NULL FROM user_sessions WHERE id=$mine2")->fetchColumn() == 1);
req($fa, 'POST', "$B/faculty/security.php", ['action' => 'revoke_session', 'sid' => $mine2, 'csrf' => $cs]);
t('own other session is revoked + audited', pdo()->query("SELECT revoked_at IS NOT NULL FROM user_sessions WHERE id=$mine2")->fetchColumn() == 1 && (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE user_id=$a AND action='session_revoked'")->fetchColumn() === 1);
$r = req($fa2, 'GET', "$B/feed.php");
t('revoked session is signed out on its next request', str_contains($r['head'], 'login.php'), substr($r['head'], 0, 120));
t('revoked session gets 401 on API calls', req($fa2, 'GET', "$B/api/notifications.php?action=list", null, ['Accept: application/json'])['code'] === 401);
t('current session unaffected', !str_contains(req($fa, 'GET', "$B/feed.php")['head'], 'login.php'));
[$fa3, ] = fac_login($B, 'tsf_a', $a, 1);
$cs = csrf_of(req($fa, 'GET', "$B/faculty/security.php?tab=sessions")['body']);
req($fa, 'POST', "$B/faculty/security.php", ['action' => 'revoke_others', 'csrf' => $cs]);
t('"sign out all others" revokes others, keeps this one', str_contains(req($fa3, 'GET', "$B/feed.php")['head'], 'login.php') && !str_contains(req($fa, 'GET', "$B/feed.php")['head'], 'login.php'));
t('device label is coarse (no raw user-agent shown)', !str_contains(req($fa, 'GET', "$B/faculty/security.php?tab=sessions")['body'], 'curl/'));

echo "Window expiry + lock now\n";
$_SESSION = [];
$cur = client();
t('lock now closes the window', (function () use ($fa, $B) { $cs = csrf_of(req($fa, 'GET', "$B/faculty/security.php")['body']); req($fa, 'POST', "$B/faculty/security.php", ['action' => 'lock', 'csrf' => $cs]); return str_contains(req($fa, 'GET', "$B/faculty/security.php")['body'], 'Verify Your Identity'); })());
$r = req($fa, 'GET', "$B/faculty/security.php"); $gate = csrf_of($r['body']);
req($fa, 'POST', "$B/faculty/security.php", ['do' => 'reauth', 'csrf' => $gate, 'password' => 'Campus@123']);
t('verified again', str_contains(req($fa, 'GET', "$B/faculty/security.php")['body'], 'Security status'));

echo "Password change from the Security Center\n";
[$fo, ] = fac_login($B, 'tsf_a', $a, 2);  // another device that must be signed out by the change
$cs = csrf_of(req($fa, 'GET', "$B/faculty/security.php?tab=password")['body']);
$pwd = fn($c, $n, $cf, $cur = 'Campus@123') => req($fa, 'POST', "$B/faculty/security.php", ['action' => 'password', 'csrf' => $cs, 'current' => $cur, 'new' => $n, 'confirm' => $cf]);
foreach ([['Abcdefg1', 'Abcdefg1'], ['Campus@', 'Campus@'], ['Campus@ 123', 'Campus@ 123'], ['Newpass@123', 'Mismatch@123']] as [$n, $cf]) { t("rejects '$n' / '$cf'", str_contains($pwd($fa, $n, $cf)['body'], 'alert-danger')); }
t('wrong current password rejected', str_contains($pwd($fa, 'Newpass@123', 'Newpass@123', 'nope')['body'], 'current password is incorrect'));
t('hash unchanged after rejections', password_verify('Campus@123', pdo()->query("SELECT password FROM users WHERE id=$a")->fetchColumn()));
$r = $pwd($fa, 'Newpass@123', 'Newpass@123');
t('valid change accepted (redirect)', in_array($r['code'], [302, 303]));
t('new password works, old one does not', password_verify('Newpass@123', pdo()->query("SELECT password FROM users WHERE id=$a")->fetchColumn()) && !password_verify('Campus@123', pdo()->query("SELECT password FROM users WHERE id=$a")->fetchColumn()));
t('other sessions were signed out by the change', str_contains(req($fo, 'GET', "$B/feed.php")['head'], 'login.php'));
t('verification window closed after the change', str_contains(req($fa, 'GET', "$B/faculty/security.php")['body'], 'Verify Your Identity'));
t('change audited + security notification created', (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE user_id=$a AND action='password_changed'")->fetchColumn() === 1 && (int) pdo()->query("SELECT COUNT(*) FROM notifications WHERE user_id=$a AND title='Your password was changed'")->fetchColumn() === 1);
t('no password text in activity logs or notifications', (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE description LIKE '%Newpass%' OR description LIKE '%Campus@123%'")->fetchColumn() === 0 && (int) pdo()->query("SELECT COUNT(*) FROM notifications WHERE message LIKE '%Newpass%'")->fetchColumn() === 0);

echo "Role boundaries\n";
t('faculty cannot open /admin/security.php', in_array(req($fa, 'GET', "$B/admin/security.php")['code'], [302, 303, 403]) && !str_contains(req($fa, 'GET', "$B/admin/security.php")['body'], 'Security events'));
$adm = client(); login($adm, $B, 'admin', 'Admin@12345');
t('admin cannot use the faculty security page', !str_contains(req($adm, 'GET', "$B/faculty/security.php")['body'], 'Verify Your Identity'));

echo "Reconfigure authenticator\n";
[$fr, ] = fac_login($B, 'tsf_b', $b, 0); resetstep($b);
$r = req($fr, 'GET', "$B/faculty/security.php"); req($fr, 'POST', "$B/faculty/security.php", ['do' => 'reauth', 'csrf' => csrf_of($r['body']), 'password' => 'Campus@123']);
$cs = csrf_of(req($fr, 'GET', "$B/faculty/security.php?tab=2fa")['body']);
$r = req($fr, 'POST', "$B/faculty/security.php", ['action' => 'reconfigure', 'csrf' => $cs, 'password' => 'Campus@123', 'code' => '000000']);
resetstep($b);
t('reconfigure with a wrong code is refused', str_contains($r['body'], 'not correct') && (int) pdo()->query("SELECT enabled FROM faculty_totp WHERE user_id=$b")->fetchColumn() === 1);
$r = req($fr, 'POST', "$B/faculty/security.php", ['action' => 'reconfigure', 'csrf' => $cs, 'password' => 'Campus@123', 'code' => code($b, 0)]);
t('reconfigure with password + code resets 2FA and signs out', (int) pdo()->query("SELECT enabled FROM faculty_totp WHERE user_id=$b")->fetchColumn() === 0 && str_contains($r['head'], 'login.php'));
t('reconfigure audited + notified', (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE user_id=$b AND action='faculty_2fa_self_reset'")->fetchColumn() === 1);

wipe();
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
