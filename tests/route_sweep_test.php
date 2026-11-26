<?php
/**
 * Runtime audit of every major route as admin, as faculty (real TOTP login) and anonymous.
 * Fails on HTTP 5xx/404, PHP warnings/notices/fatal errors, SQL errors or leaked internals.
 * Usage: php tests/route_sweep_test.php http://127.0.0.1:8088
 */
$_SERVER['SCRIPT_NAME'] = '/tests/route_sweep_test.php';
require __DIR__ . '/../inc/bootstrap.php';
require __DIR__ . '/http_test_lib.php';
$B = rtrim($argv[1] ?? 'http://127.0.0.1:8088', '/');
function flogin($B, $name, $uid)
{
    pdo()->exec("UPDATE faculty_totp SET last_used_step=NULL WHERE user_id=$uid");
    $c = client();
    $r = req($c, 'GET', "$B/auth/login.php");
    req($c, 'POST', "$B/auth/login.php", ['csrf' => csrf_of($r['body']), 'login' => $name, 'password' => 'Campus@123']);
    $r = req($c, 'GET', "$B/auth/verify-2fa.php");
    $s = twofa_decrypt_secret(totp_row($uid)['secret_encrypted'], $uid);
    req($c, 'POST', "$B/auth/verify-2fa.php", ['csrf' => csrf_of($r['body']), 'code' => totp_lib()->setSecret($s)->code(floor(time() / 30) * 30)]);
    return $c;
}
function wipe_w()
{
    foreach (pdo()->query("SELECT id FROM users WHERE username LIKE 'tsw_%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        foreach (['notifications', 'faculty_totp', 'faculty_backup_codes', 'remember_tokens', 'user_sessions', 'bookmarks', 'notification_preferences', 'faculty_bills', 'research_members'] as $t) {
            try { pdo()->exec("DELETE FROM $t WHERE user_id=$id"); } catch (Throwable $e) {}
        }
        pdo()->exec("DELETE FROM activity_logs WHERE user_id=$id");
        pdo()->exec("DELETE FROM users WHERE id=$id");
    }
    foreach (['login_attempts', 'rate_limits'] as $t) {
        try { pdo()->exec("DELETE FROM $t"); } catch (Throwable $e) {}
    }
}
$bad = function ($h) {
    return preg_match('/(Warning|Notice|Fatal error|Deprecated|Parse error|Uncaught|PDOException|SQLSTATE|Stack trace|Undefined (variable|index|array key|offset))/', $h) ? 'PHP/SQL error text in page' : null;
};
function sweep($label, &$c, $B, array $routes, $bad, array $okCodes = [200])
{
    foreach ($routes as $p) {
        $r = req($c, 'GET', $B . $p);
        $e = $bad($r['body']);
        $okc = in_array($r['code'], $okCodes, true) || ($r['code'] >= 300 && $r['code'] < 400 && in_array('redir', $okCodes, true));
        t("$label $p -> {$r['code']}", $okc && !$e, ($e ?: '') . ' (' . $r['code'] . ')');
    }
}
wipe_w();
q("INSERT INTO users(faculty_id,first_name,last_name,email,username,password,role,status,department,position) VALUES('T-w','Sweep','Tsw','tsw_f@ccis.edu.ph','tsw_f',?,'faculty','active','CCIS','Instructor')", [password_hash('Campus@123', PASSWORD_DEFAULT)]);
$fid = (int) db()->lastInsertId();
ensure_totp_row($fid);
enable_totp($fid);
$ids = [];
foreach (['post' => 'SELECT id FROM posts ORDER BY id DESC LIMIT 1', 'event' => 'SELECT id FROM events ORDER BY id DESC LIMIT 1', 'research' => 'SELECT id FROM research_projects ORDER BY id DESC LIMIT 1', 'thread' => 'SELECT id FROM discussion_threads ORDER BY id DESC LIMIT 1', 'user' => "SELECT id FROM users WHERE role='faculty' AND username NOT LIKE 'tsw_%' LIMIT 1"] as $k => $sql) {
    $ids[$k] = (int) (pdo()->query($sql)->fetchColumn() ?: 0);
}
pdo()->exec("UPDATE users SET must_change_password=0 WHERE username='admin'");

echo "ADMIN\n";
$ad = client();
login($ad, $B, 'admin', 'Admin@12345');
sweep('admin', $ad, $B, ['/admin/dashboard.php', '/admin/faculty.php', '/admin/faculty.php?q=a&status=active&sort=name&page=1', '/admin/faculty.php?dept=CCIS&pos=Instructor&tfa=1', '/admin/billing.php', '/admin/analytics.php', '/admin/analytics.php?from=2026-01-01&to=2026-10-01', '/admin/logs.php', '/admin/logs.php?q=login&page=2', '/admin/moderation.php', '/admin/security.php', '/admin/security.php?tab=events', '/admin/security.php?tab=users', '/admin/security.php?tab=sessions', '/admin/security.php?tab=audit', '/feed.php', '/directory.php', '/events.php', '/research.php', '/discussions.php', '/announcements.php', '/notifications.php', '/saved.php', '/search.php?q=ccis', '/profile.php', '/notification-settings.php', '/api/notifications.php?action=list'], $bad);

echo "FACULTY (real login with TOTP)\n";
$fa = flogin($B, 'tsw_f', $fid);
$r = [
    '/feed.php', '/feed.php?type=research', '/directory.php', '/directory.php?view=suggested', '/directory.php?view=invites', '/directory.php?view=connections', '/directory.php?q=a&dept=CCIS',
    '/events.php', '/events.php?view=past', '/research.php', '/discussions.php', '/announcements.php', '/notifications.php', '/notifications.php?tab=unread', '/saved.php', '/search.php?q=ccis', '/search.php?q=ccis&cat=faculty&sort=newest',
    '/profile.php', '/profile.php?tab=connections', '/profile.php?tab=posts', '/notification-settings.php', '/faculty/dashboard.php', '/faculty/billing.php', '/faculty/security.php', '/auth/change-password.php',
];
if ($ids['user']) { $r[] = '/profile.php?id=' . $ids['user']; }
if ($ids['event']) { $r[] = '/events.php?id=' . $ids['event']; }
if ($ids['research']) { $r[] = '/research.php?id=' . $ids['research']; }
if ($ids['thread']) { $r[] = '/discussions.php?id=' . $ids['thread']; }
if ($ids['post']) { $r[] = '/feed.php?post=' . $ids['post']; }
sweep('faculty', $fa, $B, $r, $bad);
$pay = req($fa, 'GET', "$B/faculty/payments.php");
t('faculty /faculty/payments.php -> ' . $pay['code'], in_array($pay['code'], [200, 302, 303], true) && !$bad($pay['body']));
sweep('faculty->admin boundary', $fa, $B, ['/admin/dashboard.php', '/admin/faculty.php', '/admin/security.php', '/admin/billing.php', '/admin/analytics.php', '/admin/logs.php', '/admin/moderation.php'], fn($h) => preg_match('/Total faculty|Security events|Recent security events|Billing overview/', $h) ? 'admin content leaked to faculty' : null, [403, 'redir', 302, 303, 200]);
t('faculty is denied admin dashboard (403 or redirect, never content)', in_array(req($fa, 'GET', "$B/admin/dashboard.php")['code'], [302, 303, 403], true));
t('nonexistent profile -> 404, not 500', req($fa, 'GET', "$B/profile.php?id=99999999")['code'] === 404);
t('garbage ids do not 500', (function () use ($fa, $B) { foreach (['/profile.php?id=abc', '/events.php?id=-1', '/research.php?id=999999999', '/discussions.php?id=x', '/feed.php?post=0', '/search.php?q=' . str_repeat('a', 500), '/directory.php?view=zzz&page=-4'] as $p) { if (req($fa, 'GET', $B . $p)['code'] >= 500) { return false; } } return true; })());

echo "ANONYMOUS / AUTH\n";
$an = client();
foreach (['/feed.php', '/saved.php', '/notification-settings.php', '/directory.php', '/admin/dashboard.php', '/faculty/dashboard.php', '/faculty/security.php', '/api/notifications.php'] as $p) {
    $r = req($an, 'GET', $B . $p, null, ['Accept: application/json']);
    t("anonymous $p is not served ({$r['code']})", in_array($r['code'], [302, 303, 401, 403], true));
}
sweep('auth', $an, $B, ['/auth/login.php', '/auth/forgot.php', '/auth/reset.php?token=' . str_repeat('a', 64), '/auth/reset.php', '/index.php'], $bad, [200, 'redir', 302]);
$nf = req($an, 'GET', "$B/nonexistent-page.php");
t('unknown URL gives a friendly 404 with no internals', $nf['code'] === 404 && !preg_match('#/home/|/var/www|Stack trace|PDOException#', $nf['body']));
t('no stack traces / paths / SQL in a forced error response', (function () use ($ad, $B) { $r = req($ad, 'GET', "$B/search.php?q=" . urlencode("'\"\\%")); return !preg_match('#/home/|C:\\\\|SQLSTATE|PDOException#', $r['body']); })());

wipe_w();
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
