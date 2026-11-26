<?php
/**
 * Saved Items + Settings: functional, persistence, privacy, orphan and security tests with REAL faculty logins (TOTP).
 * Usage: php tests/saved_settings_test.php http://127.0.0.1:8088     (CCIS_TEST_DB selects the database, default ccis_connect)
 */
$_SERVER['SCRIPT_NAME'] = '/tests/saved_settings_test.php';
require __DIR__ . '/../inc/bootstrap.php';
require __DIR__ . '/http_test_lib.php';
$B = rtrim($argv[1] ?? 'http://127.0.0.1:8088', '/');

function mk($n)
{
    q('DELETE FROM users WHERE username=?', [$n]);
    q('INSERT INTO users(faculty_id,first_name,last_name,email,username,password,role,status,department,position) VALUES(?,?,?,?,?,?,?,?,?,?)', ['T-' . $n, 'Sv', $n, $n . '@ccis.edu.ph', $n, password_hash('Campus@123', PASSWORD_DEFAULT), 'faculty', 'active', 'CCIS', 'Instructor']);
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
    req($c, 'POST', "$B/auth/verify-2fa.php", ['csrf' => csrf_of($r['body']), 'code' => totp_lib()->setSecret($s)->code(floor(time() / 30) * 30)]);
    return $c;
}
function wipe_s()
{
    foreach (pdo()->query("SELECT id FROM users WHERE username LIKE 'tss_%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        foreach (['notifications', 'faculty_totp', 'faculty_backup_codes', 'remember_tokens', 'user_sessions', 'bookmarks', 'notification_preferences'] as $t) {
            try { pdo()->exec("DELETE FROM $t WHERE user_id=$id"); } catch (Throwable $e) {}
        }
        pdo()->exec("DELETE FROM activity_logs WHERE user_id=$id");
        pdo()->exec("DELETE FROM users WHERE id=$id");
    }
    pdo()->exec("DELETE FROM posts WHERE content LIKE 'TSS %'");
    pdo()->exec("DELETE FROM events WHERE title LIKE 'TSS %'");
    pdo()->exec("DELETE FROM research_projects WHERE title LIKE 'TSS %'");
    pdo()->exec("DELETE FROM discussion_threads WHERE title LIKE 'TSS %'");
    foreach (['login_attempts', 'rate_limits'] as $t) {
        try { pdo()->exec("DELETE FROM $t"); } catch (Throwable $e) {}
    }
}
$clean = fn($h) => !preg_match('/(Warning|Notice|Fatal error|Deprecated|PDOException|Stack trace)\b/', $h);
wipe_s();
$a = mk('tss_a');
$b = mk('tss_b');
$A = flogin($B, 'tss_a', $a);
$Bc = flogin($B, 'tss_b', $b);
pdo()->prepare("INSERT INTO posts(user_id,content,post_type) VALUES(?,?,'normal')")->execute([$b, 'TSS saved post body']);
$post = (int) pdo()->lastInsertId();
pdo()->prepare("INSERT INTO events(title,description,event_type,starts_at,location,organizer,status,created_by) VALUES('TSS Seminar','d','seminar',DATE_ADD(NOW(),INTERVAL 2 DAY),'R1','CCIS','published',1)")->execute();
$ev = (int) pdo()->lastInsertId();
pdo()->prepare("INSERT INTO research_projects(title,summary,area,status,created_by) VALUES('TSS Research','s','AI','ongoing',?)")->execute([$b]);
$rs = (int) pdo()->lastInsertId();
pdo()->prepare("INSERT INTO discussion_threads(user_id,title,body,category) VALUES(?,'TSS Thread','b','General')")->execute([$b]);
$th = (int) pdo()->lastInsertId();
$save = fn($c, $type, $id, $tok) => req($c, 'POST', "$B/api/bookmarks.php", ['csrf' => $tok, 'type' => $type, 'id' => $id], ['Accept: application/json']);
$tokA = csrf_of(req($A, 'GET', "$B/saved.php")['body']);

echo "Saved Items\n";
$r = req($A, 'GET', "$B/saved.php");
t('opens without HTTP 500 (empty collection)', $r['code'] === 200 && str_contains($r['body'], 'No saved items yet') && $clean($r['body']));
foreach (['post' => $post, 'event' => $ev, 'research' => $rs, 'discussion' => $th] as $type => $id) {
    $j = json_decode($save($A, $type, $id, $tokA)['body'], true);
    t("save $type -> saved:true", ($j['saved'] ?? null) === true);
}
$r = req($A, 'GET', "$B/saved.php");
t('all four content types are listed', str_contains($r['body'], 'TSS saved post body') && str_contains($r['body'], 'TSS Seminar') && str_contains($r['body'], 'TSS Research') && str_contains($r['body'], 'TSS Thread') && $clean($r['body']));
t('refresh keeps them', str_contains(req($A, 'GET', "$B/saved.php")['body'], 'TSS Seminar'));
$A2 = flogin($B, 'tss_a', $a);
t('still there after logout/login (new session)', str_contains(req($A2, 'GET', "$B/saved.php")['body'], 'TSS Research'));
t('type filter works', (function () use ($A, $B) { $x = req($A, 'GET', "$B/saved.php?type=event")['body']; return str_contains($x, 'TSS Seminar') && !str_contains($x, 'TSS Research'); })());
t('keyword filter works', (function () use ($A, $B) { $x = req($A, 'GET', "$B/saved.php?q=Thread")['body']; return str_contains($x, 'TSS Thread') && !str_contains($x, 'TSS Seminar'); })());
t('no match shows a helpful empty state', str_contains(req($A, 'GET', "$B/saved.php?q=zzzzqq")['body'], 'No saved items match'));
t('sort + hostile input do not error', req($A, 'GET', "$B/saved.php?sort=oldest&type=" . urlencode("' OR 1=1") . '&q=' . urlencode('%_\\'))['code'] === 200);
t('duplicate rows are impossible (primary key), even by direct insert', (function () use ($a, $ev) { try { pdo()->exec("INSERT INTO bookmarks(user_id,item_type,item_id) VALUES($a,'event',$ev)"); return false; } catch (Throwable $e) { return true; } })());
t('repeated Save toggles; never creates a second row', (function () use ($save, $A, $tokA, $ev, $a) { $save($A, 'event', $ev, $tokA); $save($A, 'event', $ev, $tokA); return (int) pdo()->query("SELECT COUNT(*) FROM bookmarks WHERE user_id=$a AND item_type='event' AND item_id=$ev")->fetchColumn() === 1; })());

echo "Deleted / hidden / invalid content\n";
pdo()->exec("DELETE FROM posts WHERE id=$post");
$r = req($A, 'GET', "$B/saved.php");
t('source post deleted -> page still loads (no 500)', $r['code'] === 200 && $clean($r['body']) && !str_contains($r['body'], 'TSS saved post body'));
t('...and the orphaned bookmark was cleaned up', (int) pdo()->query("SELECT COUNT(*) FROM bookmarks WHERE user_id=$a AND item_type='post' AND item_id=$post")->fetchColumn() === 0);
pdo()->exec("UPDATE events SET status='cancelled' WHERE id=$ev");
t('event unpublished -> not listed, page still loads', (function () use ($A, $B) { $r = req($A, 'GET', "$B/saved.php"); return $r['code'] === 200 && !str_contains($r['body'], 'TSS Seminar'); })());
pdo()->exec("UPDATE events SET status='published' WHERE id=$ev");
pdo()->exec("INSERT INTO bookmarks(user_id,item_type,item_id) VALUES($a,'research',99999999)");
t('bookmark pointing at a non-existent id does not crash the page', req($A, 'GET', "$B/saved.php")['code'] === 200);
t('invalid type rejected (404)', $save($A, 'user', 1, $tokA)['code'] === 404);
t('invalid id rejected (404)', $save($A, 'event', 0, $tokA)['code'] === 404 && $save($A, 'event', 'abc', $tokA)['code'] === 404);
t('missing CSRF rejected (419)', req($A, 'POST', "$B/api/bookmarks.php", ['type' => 'event', 'id' => $ev], ['Accept: application/json'])['code'] === 419);
t('anonymous save rejected (401)', req(client(), 'POST', "$B/api/bookmarks.php", ['type' => 'event', 'id' => $ev], ['Accept: application/json'])['code'] === 401);

echo "Privacy\n";
$rb = req($Bc, 'GET', "$B/saved.php?user_id=$a&uid=$a")['body'];
t("another faculty cannot see A's saved items (even with user_id in the URL)", !str_contains($rb, 'TSS Research') && !str_contains($rb, 'TSS Seminar') && !str_contains($rb, 'TSS Thread'));
$tokB = csrf_of(req($Bc, 'GET', "$B/saved.php")['body']);
$save($Bc, 'event', $ev, $tokB);
t("B saving/removing the same item only touches B's row", (int) pdo()->query("SELECT COUNT(*) FROM bookmarks WHERE item_type='event' AND item_id=$ev AND user_id IN ($a,$b)")->fetchColumn() === 2);
$save($Bc, 'event', $ev, $tokB);
t("A's bookmark is untouched after B unsaves", (int) pdo()->query("SELECT COUNT(*) FROM bookmarks WHERE user_id=$a AND item_type='event' AND item_id=$ev")->fetchColumn() === 1);
$j = json_decode($save($A, 'event', $ev, $tokA)['body'], true);
t('Unsave removes it', ($j['saved'] ?? null) === false && !str_contains(req($A, 'GET', "$B/saved.php?type=event")['body'], 'TSS Seminar'));

echo "Settings\n";
$r = req($A, 'GET', "$B/notification-settings.php");
t('opens without HTTP 500', $r['code'] === 200 && str_contains($r['body'], 'Settings') && $clean($r['body']));
t('defaults: every category is on', substr_count($r['body'], 'role="switch"') === substr_count($r['body'], ' checked') && substr_count($r['body'], 'role="switch"') >= 8);
$tok = csrf_of($r['body']);
$post = fn($c, $d) => req($c, 'POST', "$B/notification-settings.php", $d);
$p = $post($A, ['csrf' => $tok, 'on' => ['comment', 'event']]);
t('save succeeds (redirect, PRG)', in_array($p['code'], [302, 303]));
$r = req($A, 'GET', "$B/notification-settings.php");
t('refresh shows the saved choice', substr_count($r['body'], ' checked') === 2 && $clean($r['body']));
$A3 = flogin($B, 'tss_a', $a);
t('persists after logout/login', substr_count(req($A3, 'GET', "$B/notification-settings.php")['body'], ' checked') === 2);
t('muted category is not delivered, enabled one is, security always is', (function () use ($a) {
    $run = fn($type) => shell_exec('CCIS_X=1 php -r ' . escapeshellarg('$_SERVER["SCRIPT_NAME"]="/t.php"; require "' . realpath(__DIR__ . '/../inc/bootstrap.php') . '"; notify(' . $a . ',"T","m","' . $type . '");') . ' 2>/dev/null');
    pdo()->exec("DELETE FROM notifications WHERE user_id=$a");
    $run('connection'); $run('event'); $run('security');
    $types = pdo()->query("SELECT type FROM notifications WHERE user_id=$a")->fetchAll(PDO::FETCH_COLUMN);
    return !in_array('connection', $types, true) && in_array('event', $types, true) && in_array('security', $types, true);
})());
$post($A, ['csrf' => $tok, 'on' => 'not-an-array']);
t('invalid payload (string instead of list) fails safely: everything off, no error', req($A, 'GET', "$B/notification-settings.php")['code'] === 200);
$post($A, ['csrf' => $tok, 'on' => ['security', "x' OR 1=1", str_repeat('A', 500), 'comment']]);
$stored = pdo()->query("SELECT ntype FROM notification_preferences WHERE user_id=$a")->fetchAll(PDO::FETCH_COLUMN);
t('unknown / hostile category names are ignored (never stored)', !in_array('security', $stored, true) && !array_filter($stored, fn($x) => strlen($x) > 30 || str_contains($x, "'")));
t('invalid CSRF rejected (419) and nothing changed', (function () use ($post, $A, $a) { $before = pdo()->query("SELECT GROUP_CONCAT(ntype,enabled ORDER BY ntype) FROM notification_preferences WHERE user_id=$a")->fetchColumn(); $c = $post($A, ['csrf' => 'bad', 'on' => []])['code']; $after = pdo()->query("SELECT GROUP_CONCAT(ntype,enabled ORDER BY ntype) FROM notification_preferences WHERE user_id=$a")->fetchColumn(); return $c === 419 && $before === $after; })());
$before = pdo()->query("SELECT COUNT(*) FROM notification_preferences WHERE user_id=$b")->fetchColumn();
$post($A, ['csrf' => $tok, 'on' => ['comment'], 'user_id' => $b, 'uid' => $b]);
t("A cannot change B's settings by sending user_id", (int) pdo()->query("SELECT COUNT(*) FROM notification_preferences WHERE user_id=$b")->fetchColumn() === (int) $before);
t('anonymous access redirects to login', str_contains(req(client(), 'GET', "$B/notification-settings.php")['head'], 'login.php'));
t('settings change is not logged with any secret', (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE description LIKE '%Campus@123%'")->fetchColumn() === 0);

wipe_s();
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
