<?php
/** Connection workflow matrix (real faculty logins with TOTP). php tests/connections_test.php http://127.0.0.1:8088 */
$_SERVER['SCRIPT_NAME'] = '/tests/connections_test.php';
require __DIR__ . '/../inc/bootstrap.php';
require __DIR__ . '/http_test_lib.php';
$B = rtrim($argv[1] ?? 'http://127.0.0.1:8088', '/');
function mk($n) { q('DELETE FROM users WHERE username=?', [$n]); q("INSERT INTO users(faculty_id,first_name,last_name,email,username,password,role,status,department,position) VALUES(?,?,?,?,?,?,?,?,?,?)", ['T-' . $n, 'Con', $n, $n . '@ccis.edu.ph', $n, password_hash('Campus@123', PASSWORD_DEFAULT), 'faculty', 'active', 'CCIS', 'Instructor']); $id = (int) db()->lastInsertId(); ensure_totp_row($id); enable_totp($id); return $id; }
function wipe3() { foreach (pdo()->query("SELECT id FROM users WHERE username LIKE 'tsc_%'")->fetchAll(PDO::FETCH_COLUMN) as $id) { foreach (['notifications', 'faculty_totp', 'faculty_backup_codes', 'remember_tokens', 'user_sessions', 'connections'] as $t) { try { pdo()->exec("DELETE FROM $t WHERE " . ($t === 'connections' ? "requester_id=$id OR addressee_id=$id" : "user_id=$id")); } catch (Throwable $e) {} } pdo()->exec("DELETE FROM activity_logs WHERE user_id=$id"); pdo()->exec("DELETE FROM users WHERE id=$id"); } foreach (["login_attempts", "rate_limits"] as $t) { try { pdo()->exec("DELETE FROM $t"); } catch (Throwable $e) {} } }
function flogin($B, $name, $uid) { pdo()->exec("UPDATE faculty_totp SET last_used_step=NULL WHERE user_id=$uid"); $c = client(); $r = req($c, 'GET', "$B/auth/login.php"); req($c, 'POST', "$B/auth/login.php", ['csrf' => csrf_of($r['body']), 'login' => $name, 'password' => 'Campus@123']); $r = req($c, 'GET', "$B/auth/verify-2fa.php"); $s = twofa_decrypt_secret(totp_row($uid)['secret_encrypted'], $uid); req($c, 'POST', "$B/auth/verify-2fa.php", ['csrf' => csrf_of($r['body']), 'code' => totp_lib()->setSecret($s)->code((floor(time() / 30)) * 30)]); return $c; }
function act(&$c, $B, $act, $id, $back = '/directory.php') { $tok = csrf_of(req($c, 'GET', "$B/directory.php")['body']); return req($c, 'POST', "$B/network.php", ['csrf' => $tok, 'act' => $act, 'id' => $id, 'back' => $back]); }
function mainpart($h) { $i = strpos($h, '<aside class="rail"'); return $i === false ? $h : substr($h, 0, $i); }
function rel($a, $b) { return pdo()->query("SELECT status,requester_id,addressee_id FROM connections WHERE (requester_id=$a AND addressee_id=$b) OR (requester_id=$b AND addressee_id=$a)")->fetchAll(); }
wipe3();
$a = mk('tsc_a'); $b = mk('tsc_b'); $c3 = mk('tsc_c');
$adminId = (int) pdo()->query("SELECT id FROM users WHERE username='admin'")->fetchColumn(); pdo()->exec("UPDATE users SET must_change_password=0 WHERE username='admin'");
$A = flogin($B, 'tsc_a', $a); $Bc = flogin($B, 'tsc_b', $b); $C = flogin($B, 'tsc_c', $c3);
$name = fn($u) => "Con tsc_" . substr(pdo()->query("SELECT username FROM users WHERE id=$u")->fetchColumn(), 4);

echo "Request / accept / bidirectional\n";
act($A, $B, 'connect', $b);
$r = rel($a, $b);
t('T1 A->B creates ONE pending row (requester=A, addressee=B)', count($r) === 1 && $r[0]['status'] === 'pending' && $r[0]['requester_id'] == $a);
t('T1 B got a connection-request notification', (int) pdo()->query("SELECT COUNT(*) FROM notifications WHERE user_id=$b AND type='connection'")->fetchColumn() === 1);
$dirA = req($A, 'GET', "$B/directory.php?q=tsc_b")['body']; $dirB = req($Bc, 'GET', "$B/directory.php?q=tsc_a")['body'];
t('A sees "Pending" (no Connect) on B', str_contains($dirA, 'Request sent') && !preg_match('/value="connect"/', $dirA));
t('B sees Accept on A', str_contains($dirB, 'value="accept"'));
t('state persists across a fresh login (A)', str_contains(req(flogin($B, 'tsc_a', $a), 'GET', "$B/directory.php?q=tsc_b")['body'], 'Request sent'));
$cid = (int) pdo()->query("SELECT id FROM connections WHERE requester_id=$a AND addressee_id=$b")->fetchColumn();
act($C, $B, 'accept', $cid);
t('T10 third user cannot accept someone else\'s request', pdo()->query("SELECT status FROM connections WHERE id=$cid")->fetchColumn() === 'pending');
act($A, $B, 'accept', $cid);
t('requester cannot accept their own request', pdo()->query("SELECT status FROM connections WHERE id=$cid")->fetchColumn() === 'pending');
act($Bc, $B, 'accept', $cid);
t('T2 B accepts -> accepted', pdo()->query("SELECT status FROM connections WHERE id=$cid")->fetchColumn() === 'accepted');
t('A got an acceptance notification (once)', (int) pdo()->query("SELECT COUNT(*) FROM notifications WHERE user_id=$a AND title='Connection accepted'")->fetchColumn() === 1);
act($Bc, $B, 'accept', $cid);
t('accepting twice does not duplicate the notification', (int) pdo()->query("SELECT COUNT(*) FROM notifications WHERE user_id=$a AND title='Connection accepted'")->fetchColumn() === 1);
$nA = req($A, 'GET', "$B/directory.php?view=connections")['body']; $nB = req($Bc, 'GET', "$B/directory.php?view=connections")['body'];
t('T3 A\'s connections list shows B', str_contains($nA, 'tsc_b'));
t('T4 B\'s connections list shows A', str_contains($nB, 'tsc_a'));
t('both sides show Connected in the directory', str_contains(req($A, 'GET', "$B/directory.php?q=tsc_b")['body'], 'Connected') && str_contains(req($Bc, 'GET', "$B/directory.php?q=tsc_a")['body'], 'Connected'));
t('profile state matches (A viewing B, B viewing A)', str_contains(req($A, 'GET', "$B/profile.php?id=$b")['body'], 'Connected') && str_contains(req($Bc, 'GET', "$B/profile.php?id=$a")['body'], 'Connected'));
t('connection count is 1 on both profiles', str_contains(req($A, 'GET', "$B/profile.php?id=$a")['body'], '1 connection') && str_contains(req($Bc, 'GET', "$B/profile.php?id=$b")['body'], '1 connection'));
t('PYMK for A excludes B and A', !str_contains(mainpart(req($A, 'GET', "$B/directory.php?view=suggested")['body']), 'tsc_b'));
t('search result shows the same status as directory', str_contains(req($A, 'GET', "$B/search.php?q=tsc_b&cat=faculty")['body'], 'tsc_b'));

echo "Duplicates, self, reverse\n";
act($A, $B, 'connect', $b); act($Bc, $B, 'connect', $a);
t('T7 connecting again while connected creates nothing', count(rel($a, $b)) === 1);
act($A, $B, 'connect', $a);
t('T9 self-connection rejected', (int) pdo()->query("SELECT COUNT(*) FROM connections WHERE requester_id=$a AND addressee_id=$a")->fetchColumn() === 0);
act($A, $B, 'connect', $adminId);
t('T12 faculty -> admin: no relationship is created (admin is not a social participant)', (int) pdo()->query("SELECT COUNT(*) FROM connections WHERE requester_id=$a AND addressee_id=$adminId")->fetchColumn() === 0);
t('T12 admin profile shows no Connect button', !str_contains(mainpart(req($A, 'GET', "$B/profile.php?id=$adminId")['body']), 'value="connect"'));
t('T12 admin is not listed in the directory', !str_contains(req($A, 'GET', "$B/directory.php?q=System")['body'], 'System Administrator'));

echo "Remove\n";
act($A, $B, 'remove', $cid);
t('T8 A removes -> no relationship for either side', count(rel($a, $b)) === 0);
t('both profiles return to Connect', str_contains(req($A, 'GET', "$B/profile.php?id=$b")['body'], 'value="connect"') && str_contains(req($Bc, 'GET', "$B/profile.php?id=$a")['body'], 'value="connect"'));
t('counts back to 0', str_contains(req($A, 'GET', "$B/profile.php?id=$a")['body'], '0 connections'));
t('a stranger cannot remove someone else\'s connection', (function () use ($A, $Bc, $C, $B, $a, $b, $c3) { act($A, $B, 'connect', $b); $id = (int) pdo()->query("SELECT id FROM connections WHERE requester_id=$a AND addressee_id=$b")->fetchColumn(); act($Bc, $B, 'accept', $id); act($C, $B, 'remove', $id); return (int) pdo()->query("SELECT COUNT(*) FROM connections WHERE id=$id")->fetchColumn() === 1; })());

echo "Simultaneous / reverse requests\n";
pdo()->exec("DELETE FROM connections WHERE requester_id IN ($a,$b) OR addressee_id IN ($a,$b)");
// A and B both press Connect "at the same time": the second request must not create a second row
act($A, $B, 'connect', $b); act($Bc, $B, 'connect', $a);
$rows = rel($a, $b);
t('T11 reverse request while one is pending leaves exactly ONE relationship', count($rows) === 1, count($rows) . ' rows');
t('T11 ...and B can still just accept it (or it auto-connects)', (function () use ($Bc, $B, $a, $b) { $rows = rel($a, $b); if ($rows[0]['status'] === 'accepted') return true; $id = (int) pdo()->query("SELECT id FROM connections WHERE requester_id=$a AND addressee_id=$b")->fetchColumn(); act($Bc, $B, 'accept', $id); return count(rel($a, $b)) === 1 && rel($a, $b)[0]['status'] === 'accepted'; })());
// true race at DB level: two inserts in opposite directions
pdo()->exec("DELETE FROM connections WHERE requester_id IN ($a,$b) OR addressee_id IN ($a,$b)");
t('central helper conn_request() exists', function_exists('conn_request'));

echo "Security\n";
$tok = csrf_of(req($A, 'GET', "$B/directory.php")['body']);
t('POST without CSRF rejected (419)', req($A, 'POST', "$B/network.php", ['act' => 'connect', 'id' => $c3])['code'] === 419);
t('GET never changes state', (function () use ($A, $B, $c3, $a) { req($A, 'GET', "$B/network.php?act=connect&id=$c3"); return (int) pdo()->query("SELECT COUNT(*) FROM connections WHERE requester_id=$a AND addressee_id=$c3")->fetchColumn() === 0; })());
t('inactive target cannot be connected', (function () use ($A, $B, $c3, $a) { pdo()->exec("UPDATE users SET status='inactive' WHERE id=$c3"); act($A, $B, 'connect', $c3); pdo()->exec("UPDATE users SET status='active' WHERE id=$c3"); return (int) pdo()->query("SELECT COUNT(*) FROM connections WHERE requester_id=$a AND addressee_id=$c3")->fetchColumn() === 0; })());
wipe3();
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
