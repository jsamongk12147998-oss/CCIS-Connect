<?php
/** HTTP tests: bookmarks, saved page, notification preferences, ICS export. Usage: php tests/features_test.php http://127.0.0.1:8088 */
require __DIR__ . '/http_test_lib.php';
$B = rtrim($argv[1] ?? 'http://127.0.0.1:8088', '/');
$an = client(); $adm = client(); login($adm, $B, 'admin', 'Admin@12345');
pdo()->exec("UPDATE users SET must_change_password=0 WHERE username='admin'");
pdo()->exec("DELETE FROM bookmarks; DELETE FROM notification_preferences; DELETE FROM rate_limits");
pdo()->exec("INSERT INTO events(title,description,event_type,starts_at,ends_at,location,organizer,status,created_by) VALUES ('TST Event, with; special\nchars','Line1\nLine2','seminar',DATE_ADD(NOW(),INTERVAL 3 DAY),DATE_ADD(NOW(),INTERVAL 3 DAY)+INTERVAL 2 HOUR,'Room 1','CCIS','published',1),('TST Cancelled','x','other',NOW(),NULL,'','CCIS','cancelled',1)");
$ev = (int) pdo()->query("SELECT id FROM events WHERE title LIKE 'TST Event%'")->fetchColumn();
$cx = (int) pdo()->query("SELECT id FROM events WHERE title='TST Cancelled'")->fetchColumn();
$cs = csrf_of(req($adm, 'GET', "$B/saved.php")['body']);
$bm = fn($c, $t, $i, $tok = null) => req($c, 'POST', "$B/api/bookmarks.php", ['csrf' => $tok ?? $cs, 'type' => $t, 'id' => $i], ['Accept: application/json']);

echo "Bookmarks\n";
t('anonymous bookmark -> 401', req($an, 'POST', "$B/api/bookmarks.php", ['type' => 'event', 'id' => $ev], ['Accept: application/json'])['code'] === 401);
t('GET not allowed -> 405', req($adm, 'GET', "$B/api/bookmarks.php")['code'] === 405);
t('missing CSRF -> 419', req($adm, 'POST', "$B/api/bookmarks.php", ['type' => 'event', 'id' => $ev], ['Accept: application/json'])['code'] === 419);
t('unknown type -> 404', $bm($adm, 'user', 1)['code'] === 404);
t('nonexistent item -> 404', $bm($adm, 'event', 999999)['code'] === 404);
t('cancelled (non-visible) event cannot be saved', $bm($adm, 'event', $cx)['code'] === 404);
$r = $bm($adm, 'event', $ev); t('save event -> saved:true', json_decode($r['body'], true)['saved'] === true, $r['body']);
t('row stored for admin only', (int) pdo()->query("SELECT COUNT(*) FROM bookmarks WHERE user_id=1 AND item_type='event' AND item_id=$ev")->fetchColumn() === 1);
$pg = req($adm, 'GET', "$B/saved.php")['body'];
t('saved page lists the event', str_contains($pg, 'TST Event, with; special'));
t('event page shows pressed Save state', str_contains(req($adm, 'GET', "$B/events.php?id=$ev")['body'], 'aria-pressed="true"'));
$r = $bm($adm, 'event', $ev); t('second toggle removes -> saved:false', json_decode($r['body'], true)['saved'] === false);
t('row removed', (int) pdo()->query("SELECT COUNT(*) FROM bookmarks")->fetchColumn() === 0);
$bm($adm, 'event', $ev); pdo()->exec("UPDATE events SET status='cancelled' WHERE id=$ev");
t('saved page hides items that became unavailable', !str_contains(req($adm, 'GET', "$B/saved.php")['body'], 'TST Event, with'));
pdo()->exec("UPDATE events SET status='published' WHERE id=$ev");
pdo()->exec("DELETE FROM rate_limits");

echo "Calendar export (ICS)\n";
$r = req($adm, 'GET', "$B/events.php?ics=$ev");
t('content-type text/calendar + attachment', stripos($r['head'], 'text/calendar') !== false && stripos($r['head'], 'attachment') !== false);
t('valid VCALENDAR/VEVENT envelope, CRLF endings', str_starts_with($r['body'], "BEGIN:VCALENDAR\r\n") && str_contains($r['body'], "END:VEVENT\r\nEND:VCALENDAR\r\n"));
t('commas/semicolons/newlines escaped in SUMMARY', str_contains($r['body'], 'SUMMARY:TST Event\, with\; special\nchars'), $r['body']);
t('DTSTART in UTC', (bool) preg_match('/DTSTART:\d{8}T\d{6}Z/', $r['body']));
t('no raw LF inside content lines', !preg_match('/[^\r]\n/', $r['body']));
t('cancelled event -> 404', req($adm, 'GET', "$B/events.php?ics=$cx")['code'] === 404);
t('anonymous ICS -> redirect to login', str_contains(req($an, 'GET', "$B/events.php?ics=$ev")['head'], 'login.php'));

echo "Notification preferences\n";
$np = req($adm, 'GET', "$B/notification-settings.php"); $tok = csrf_of($np['body']);
t('settings page renders all switches on by default', substr_count($np['body'], 'role="switch"') === 10 && substr_count($np['body'], ' checked') === 10);
pdo()->exec("DELETE FROM notifications WHERE user_id=1");
req($adm, 'POST', "$B/notification-settings.php", ['csrf' => $tok, 'on' => ['comment', 'event']]);
t('unchecked categories stored as disabled', (int) pdo()->query("SELECT COUNT(*) FROM notification_preferences WHERE user_id=1 AND enabled=0")->fetchColumn() === 8);
$notify = fn($type) => shell_exec('php -r ' . escapeshellarg('$_SERVER["SCRIPT_NAME"]="/t.php"; require "' . realpath(__DIR__ . '/../inc/bootstrap.php') . '"; notify(1,"T","m","' . $type . '");') . ' 2>/dev/null');
$notify('connection'); $notify('event'); $notify('security');
$types = pdo()->query("SELECT type FROM notifications WHERE user_id=1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
t('muted category (connection) is NOT delivered', !in_array('connection', $types, true), implode(',', $types));
t('enabled category (event) IS delivered', in_array('event', $types, true));
t('security notices are always delivered', in_array('security', $types, true));
req($adm, 'POST', "$B/notification-settings.php", ['csrf' => 'bad', 'on' => []]);
t('bad CSRF does not change settings', (int) pdo()->query("SELECT COUNT(*) FROM notification_preferences WHERE user_id=1 AND enabled=0")->fetchColumn() === 8);
t('tampered category names are ignored', req($adm, 'POST', "$B/notification-settings.php", ['csrf' => $tok, 'on' => ['security', 'x\' OR 1=1', 'comment']])['code'] === 302 && (int) pdo()->query("SELECT COUNT(*) FROM notification_preferences WHERE user_id=1")->fetchColumn() === 10);

pdo()->exec("DELETE FROM events WHERE title LIKE 'TST%'; DELETE FROM bookmarks; DELETE FROM notification_preferences; DELETE FROM notifications WHERE user_id=1; DELETE FROM rate_limits");
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
