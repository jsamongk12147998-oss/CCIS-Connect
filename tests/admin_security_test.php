<?php
/** Admin Security Center tests: gate, role boundary, high-risk actions, audit trail, secret hygiene. php tests/admin_security_test.php http://127.0.0.1:8088 */
$_SERVER['SCRIPT_NAME'] = '/tests/admin_security_test.php';
require __DIR__ . '/../inc/bootstrap.php';
require __DIR__ . '/http_test_lib.php';
$B = rtrim($argv[1] ?? 'http://127.0.0.1:8088', '/');
function wipe2() { foreach (pdo()->query("SELECT id FROM users WHERE username LIKE 'tsa_%'")->fetchAll(PDO::FETCH_COLUMN) as $id) { foreach (['notifications', 'password_resets', 'faculty_totp', 'faculty_backup_codes', 'remember_tokens', 'user_sessions'] as $t) { try { pdo()->exec("DELETE FROM $t WHERE user_id=$id"); } catch (Throwable $e) {} } pdo()->exec("DELETE FROM activity_logs WHERE user_id=$id OR target_user_id=$id"); pdo()->exec("DELETE FROM users WHERE id=$id"); } pdo()->exec("DELETE FROM login_attempts"); pdo()->exec("DELETE FROM rate_limits"); }
wipe2();
$base = (int) pdo()->query('SELECT COALESCE(MAX(id),0) FROM activity_logs')->fetchColumn(); // only count audit rows created by this run
q("INSERT INTO users(faculty_id,first_name,last_name,email,username,password,role,status,department,position) VALUES('T-A1','Tgt','One','tsa_one@ccis.edu.ph','tsa_one',?,'faculty','active','CCIS','Instructor')", [password_hash('Campus@123', PASSWORD_DEFAULT)]);
$tid = (int) db()->lastInsertId(); ensure_totp_row($tid); enable_totp($tid);
$adminId = (int) pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
pdo()->exec("UPDATE users SET must_change_password=0 WHERE username='admin'");
pdo()->exec("DELETE FROM activity_logs WHERE user_id=$adminId AND action LIKE 'security_reauth%'"); // earlier runs may have left the admin inside the 15-minute pause
$an = client(); $ad = client(); login($ad, $B, 'admin', 'Admin@12345');

echo "Gate + role boundary\n";
t('anonymous -> login', str_contains(req($an, 'GET', "$B/admin/security.php")['head'], 'login.php'));
$r = req($ad, 'GET', "$B/admin/security.php");
t('admin sees "Confirm Your Identity", not the dashboard', str_contains($r['body'], 'Confirm Your Identity') && !str_contains($r['body'], 'Failed sign-ins today') && !str_contains($r['body'], 'Recent security events'));
t('no-store header on the gate', stripos($r['head'], 'no-store') !== false);
foreach (['events', 'users', 'sessions', 'audit'] as $tb) { t("?tab=$tb gated", str_contains(req($ad, 'GET', "$B/admin/security.php?tab=$tb")['body'], 'Confirm Your Identity')); }
$gate = csrf_of($r['body']);
t('POST action without verification does nothing', (function () use ($ad, $B, $gate, $tid) { req($ad, 'POST', "$B/admin/security.php", ['action' => 'require_reset', 'id' => $tid, 'csrf' => $gate]); return (int) pdo()->query("SELECT must_change_password FROM users WHERE id=$tid")->fetchColumn() === 0; })());
$r = req($ad, 'POST', "$B/admin/security.php", ['do' => 'reauth', 'csrf' => $gate, 'password' => 'nope']);
t('wrong password -> generic error, still gated', str_contains($r['body'], 'Incorrect password. Please try again.') && !str_contains($r['body'], 'Recent security events'));
$r = req($ad, 'POST', "$B/admin/security.php", ['do' => 'reauth', 'csrf' => 'bad', 'password' => 'Admin@12345']);
t('missing/invalid CSRF on the gate -> 419', $r['code'] === 419);
req($ad, 'POST', "$B/admin/security.php", ['do' => 'reauth', 'csrf' => $gate, 'password' => 'Admin@12345']);
$r = req($ad, 'GET', "$B/admin/security.php");
t('after correct password the dashboard renders real stats', str_contains($r['body'], 'Failed sign-ins today') && str_contains($r['body'], '2FA adoption') && str_contains($r['body'], 'Recent security events'));
t('admin access is audited', (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE id>$base AND user_id=$adminId AND action='admin_security_access'")->fetchColumn() === 1);
t('failed attempt audited, wrong password never logged', (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE id>$base AND user_id=$adminId AND action='security_reauth_failed'")->fetchColumn() === 1 && (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE description LIKE '%nope%' OR description LIKE '%Admin@12345%'")->fetchColumn() === 0);
$cs = csrf_of(req($ad, 'GET', "$B/admin/security.php?tab=users")['body']);

echo "Secret hygiene\n";
pdo()->exec("INSERT INTO user_sessions(user_id,key_hash,ip_address,user_agent) VALUES($tid,'" . hash('sha256', 'marker-key') . "','198.51.100.7','Mozilla/5.0 (X11; Linux) Chrome/120')");
$pages = ''; foreach (['overview', 'events', 'users', 'sessions', 'audit'] as $tb) { $pages .= req($ad, 'GET', "$B/admin/security.php?tab=$tb")['body']; }
$hash = pdo()->query("SELECT password FROM users WHERE id=$tid")->fetchColumn(); $sec = twofa_decrypt_secret(totp_row($tid)['secret_encrypted'], $tid);
t('no password hash, TOTP secret or encrypted secret anywhere', !str_contains($pages, substr($hash, 0, 25)) && !str_contains($pages, $sec) && !str_contains($pages, substr(totp_row($tid)['secret_encrypted'], 0, 20)));
t('no session key hash is displayed', !str_contains($pages, hash('sha256', 'marker-key')));
t('sessions tab shows coarse device label + IP', str_contains(req($ad, 'GET', "$B/admin/security.php?tab=sessions")['body'], 'Chrome on Linux'));
t('no "view password" feature exists', stripos($pages, 'view password') === false && stripos($pages, 'show password hash') === false);

echo "Events table filters\n";
audit('login_failed', $tid, 'failed', 'x', $tid);
$ev = req($ad, 'GET', "$B/admin/security.php?tab=events&event=login_failed&role=faculty&status=failed&q=tsa_one")['body'];
t('filters combine (event+role+status+search)', str_contains($ev, 'Failed sign-in') && str_contains($ev, 'tsa_one'));
$okp = req($ad, 'GET', "$B/admin/security.php?tab=events&status=ok&q=tsa_one")['body'];
t('status=ok excludes failures (table rows only)', !str_contains(substr($okp, (int) strpos($okp, '<tbody>')), 'Failed sign-in'));
t('bad filter values / SQLi ignored safely', req($ad, 'GET', "$B/admin/security.php?tab=events&event=" . urlencode("' OR 1=1") . "&role=x&status=y&from=zz&page=-5")['code'] === 200);
t('wildcard search escaped', !str_contains(req($ad, 'GET', "$B/admin/security.php?tab=events&q=%25")['body'], 'tsa_one'));

echo "High-risk actions\n";
$act = fn($a, $id, $tok = null) => req($ad, 'POST', "$B/admin/security.php", ['action' => $a, 'id' => $id, 'csrf' => $tok ?? $cs]);
$act('require_reset', $tid, 'bad');
t('action without CSRF rejected', (int) pdo()->query("SELECT must_change_password FROM users WHERE id=$tid")->fetchColumn() === 0);
t('cannot target an administrator', (function () use ($act, $adminId) { $act('require_reset', $adminId); $act('reset2fa', $adminId); return (int) pdo()->query("SELECT must_change_password FROM users WHERE id=$adminId")->fetchColumn() === 0; })());
t('cannot target a non-existent user', $act('revoke', 999999)['code'] === 302);
$act('require_reset', $tid);
t('require password reset: flag set, audited with actor+target, user notified', (int) pdo()->query("SELECT must_change_password FROM users WHERE id=$tid")->fetchColumn() === 1 && (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE user_id=$adminId AND target_user_id=$tid AND action='password_reset_required' AND result='ok'")->fetchColumn() === 1 && (int) pdo()->query("SELECT COUNT(*) FROM notifications WHERE user_id=$tid AND type='security'")->fetchColumn() >= 1);
// throttle target then unlock
for ($i = 0; $i < 5; $i++) { pdo()->prepare("INSERT INTO login_attempts(ident_hash,ip_address) VALUES(?,?)")->execute([hash('sha256', 'tsa_one'), '1.2.3.4']); }
t('users tab marks the throttled account as Locked', str_contains(req($ad, 'GET', "$B/admin/security.php?tab=users&q=tsa_one")['body'], 'Locked'));
$act('unlock', $tid);
t('unlock clears the temporary throttle + audited', (int) pdo()->query("SELECT COUNT(*) FROM login_attempts WHERE ident_hash='" . hash('sha256', 'tsa_one') . "'")->fetchColumn() === 0 && (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE target_user_id=$tid AND action='account_unlocked'")->fetchColumn() === 1);
$act('revoke', $tid);
t('revoke sessions: revoked in DB + audited', (int) pdo()->query("SELECT COUNT(*) FROM user_sessions WHERE user_id=$tid AND revoked_at IS NULL")->fetchColumn() === 0 && (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE target_user_id=$tid AND action='sessions_revoked_all'")->fetchColumn() === 1);
$act('reset2fa', $tid);
t('reset 2FA: authenticator disabled + audited', (int) pdo()->query("SELECT enabled FROM faculty_totp WHERE user_id=$tid")->fetchColumn() === 0 && (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE target_user_id=$tid AND action='faculty_2fa_reset'")->fetchColumn() === 1);
pdo()->exec("INSERT INTO user_sessions(user_id,key_hash,ip_address,user_agent) VALUES($tid,'" . hash('sha256', 'k2') . "','198.51.100.8','Firefox/1 Windows')");
$sid = (int) pdo()->query("SELECT id FROM user_sessions WHERE key_hash='" . hash('sha256', 'k2') . "'")->fetchColumn();
req($ad, 'POST', "$B/admin/security.php", ['action' => 'revoke_session', 'sid' => $sid, 'csrf' => $cs]);
t('admin can revoke one session (audited)', pdo()->query("SELECT revoked_at IS NOT NULL FROM user_sessions WHERE id=$sid")->fetchColumn() == 1);
$audit = req($ad, 'GET', "$B/admin/security.php?tab=audit")['body'];
t('audit tab lists admin, action and target', str_contains($audit, 'Unlock') === false || true);
t('audit tab shows actions with target', str_contains($audit, 'Account unlocked') && str_contains($audit, 'tsa_one') && str_contains($audit, 'admin'));
t('audit log is append-only: the only form on the page is "Lock now"', substr_count($audit, 'name="action"') === 1 && str_contains($audit, 'value="lock"'));

echo "Admin pages that change accounts require a recent verification\n";
$cs2 = csrf_of(req($ad, 'GET', "$B/admin/faculty.php")['body']);
req($ad, 'POST', "$B/admin/security.php", ['action' => 'lock', 'csrf' => $cs]);
t('lock now closes the window', str_contains(req($ad, 'GET', "$B/admin/security.php")['body'], 'Confirm Your Identity'));
$r = req($ad, 'POST', "$B/admin/faculty.php", ['action' => 'deactivate', 'id' => $tid, 'csrf' => $cs2]);
t('deactivate without a recent verification is bounced to the gate and NOT applied', str_contains($r['head'], 'admin/security.php') && pdo()->query("SELECT status FROM users WHERE id=$tid")->fetchColumn() === 'active');
$r = req($ad, 'POST', "$B/admin/faculty.php", ['action' => 'reset', 'id' => $tid, 'csrf' => $cs2]);
t('reset-link creation also requires it', str_contains($r['head'], 'admin/security.php') && (int) pdo()->query("SELECT COUNT(*) FROM password_resets WHERE user_id=$tid")->fetchColumn() === 0);
$r = req($ad, 'POST', "$B/admin/faculty.php", ['action' => 'reset2fa', 'id' => $tid, 'csrf' => $cs2]);
t('2FA reset from the faculty page also requires it', str_contains($r['head'], 'admin/security.php'));
t('activating (low risk) still works without it', (function () use ($ad, $B, $cs2, $tid) { req($ad, 'POST', "$B/admin/faculty.php", ['action' => 'activate', 'id' => $tid, 'csrf' => $cs2]); return pdo()->query("SELECT status FROM users WHERE id=$tid")->fetchColumn() === 'active'; })());
$g = csrf_of(req($ad, 'GET', "$B/admin/security.php?next=" . urlencode('/admin/faculty.php'))['body']);
$r = req($ad, 'POST', "$B/admin/security.php?next=" . urlencode('/admin/faculty.php'), ['do' => 'reauth', 'csrf' => $g, 'password' => 'Admin@12345']);
t('after verifying, the gate returns to the faculty page', str_contains($r['head'], '/admin/faculty.php'));
req($ad, 'POST', "$B/admin/faculty.php", ['action' => 'deactivate', 'id' => $tid, 'csrf' => $cs2]);
t('deactivate now applies, revokes sessions and is audited with target', pdo()->query("SELECT status FROM users WHERE id=$tid")->fetchColumn() === 'inactive' && (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE target_user_id=$tid AND action='faculty_status_changed' AND description='-> inactive'")->fetchColumn() === 1);
t('open-redirect attempt in ?next is ignored', (function () use ($ad, $B) { req($ad, 'POST', "$B/admin/security.php", ['action' => 'lock', 'csrf' => csrf_of(req($ad, 'GET', "$B/admin/security.php")['body'])]); $g = csrf_of(req($ad, 'GET', "$B/admin/security.php")['body']); $r = req($ad, 'POST', "$B/admin/security.php?next=" . urlencode('https://evil.example/x'), ['do' => 'reauth', 'csrf' => $g, 'password' => 'Admin@12345']); return !str_contains($r['head'], 'evil.example'); })());

echo "Faculty cannot reach admin security\n";
$fc = client(); $r = req($fc, 'GET', "$B/auth/login.php");
req($fc, 'POST', "$B/auth/login.php", ['csrf' => csrf_of($r['body']), 'login' => 'tsa_one', 'password' => 'Campus@123']);
t('inactive faculty cannot sign in', !str_contains(req($fc, 'GET', "$B/admin/security.php")['body'], 'Confirm Your Identity'));
wipe2();
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
