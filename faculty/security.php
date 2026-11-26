<?php require '../inc/bootstrap.php';
$u = require_role('faculty');
$uid = (int) $u['id']; // identity ALWAYS comes from the authenticated session: no user_id is ever read from the request
sec_gate('/faculty/security.php'); // nothing below runs (or is queried) until the password was confirmed recently
$self = '/faculty/security.php';
$tabs = ['overview' => ['Overview', 'shield-halved'], 'password' => ['Password', 'key'], '2fa' => ['Two-factor', 'mobile-screen'], 'sessions' => ['Sessions', 'laptop'], 'activity' => ['Activity & logs', 'clock-rotate-left']];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'overview';
$row = totp_row($uid);
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string) ($_POST['action'] ?? '');
    if ($act === 'lock') {
        sec_forget();
        flash('Security Center locked.');
        go($self);
    } elseif ($act === 'password') {
        $err = change_own_password((string) ($_POST['current'] ?? ''), (string) ($_POST['new'] ?? ''), (string) ($_POST['confirm'] ?? ''));
        if ($err === null) {
            flash('Password changed. Your other sessions were signed out.');
            go($self); // the verification window was closed: the gate asks again
        }
        $tab = 'password';
    } elseif ($act === 'revoke_session') {
        $sid = (int) ($_POST['sid'] ?? 0);
        // Ownership is enforced in SQL: the row must belong to the signed-in user and must not be the current session.
        $n = revoke_sessions($uid, null, 'user', $uid, $sid);
        if ($n) {
            audit('session_revoked', $uid, 'ok', 'session #' . $sid);
            notify($uid, 'A session was signed out', 'A device was signed out of your account from the Security Center.', 'security', $self . '?tab=sessions');
            flash('Session signed out.');
        } else {
            flash('That session could not be found.', 'danger');
        }
        go($self . '?tab=sessions');
    } elseif ($act === 'revoke_others') {
        $n = revoke_sessions($uid, sess_key_hash(), 'user', $uid);
        audit('sessions_revoked_all', $uid, 'ok', $n . ' session(s)');
        if ($n) {
            notify($uid, 'Other sessions signed out', $n . ' other session(s) were signed out of your account.', 'security', $self . '?tab=sessions');
        }
        flash($n ? $n . ' other session(s) signed out.' : 'There were no other sessions.');
        go($self . '?tab=sessions');
    } elseif ($act === 'reconfigure' || $act === 'backup') {
        // High-risk 2FA changes need the password AND a current authenticator code, on top of the recent verification.
        $pw = (string) q('SELECT password FROM users WHERE id=?', [$uid])->fetchColumn();
        $tab = '2fa';
        if (twofa_throttled($uid)) {
            $err = 'Too many incorrect attempts. Please wait 15 minutes and try again.';
        } elseif (!password_verify((string) ($_POST['password'] ?? ''), $pw) || !verify_totp_code($uid, (string) ($_POST['code'] ?? ''))) {
            try {
                q('INSERT INTO login_attempts(ident_hash,ip_address) VALUES(?,?)', [twofa_throttle_ident($uid), client_ip()]);
            } catch (Throwable $x) {
            }
            audit('faculty_2fa_failed', $uid, 'failed', $act === 'backup' ? 'backup code regeneration refused' : 'reconfigure refused');
            $err = 'Your password or authenticator code was not correct.';
        } elseif ($act === 'backup') {
            $codes = generate_backup_codes($uid); // previous codes stop working
            audit('faculty_2fa_backup_regenerated', $uid, 'ok', BACKUP_CODE_COUNT . ' new codes issued');
            notify($uid, 'New backup codes generated', 'Your previous backup codes no longer work.', 'security', $self . '?tab=2fa');
            twofa_page_head('Backup codes');
            twofa_render_backup_codes($codes, BASE . $self . '?tab=2fa', 'Your new backup codes');
            twofa_page_foot();
            exit();
        } else {
            // Reconfigure: the old authenticator and backup codes are invalidated; every session is signed out; the next sign-in enrols a new device.
            reset_totp($uid);
            revoke_sessions($uid, null, 'user', $uid);
            audit('faculty_2fa_self_reset', $uid, 'ok', 'authenticator reconfigure started');
            notify($uid, 'Authenticator reconfigured', 'Your authenticator was reset on ' . date('F j, Y \a\t g:i A') . '. You will scan a new QR code at your next sign-in. If this was not you, contact the CCIS administrator.', 'security', '/auth/login.php');
            destroy_session();
            header('Location: ' . BASE . '/auth/login.php?revoked=1');
            exit();
        }
    }
}
$enabled = $row && $row['enabled'] && $row['verified'];
$left = backup_codes_remaining($uid);
$sessions = active_sessions($uid);
$me = sess_key_hash();
$failed30 = (int) q("SELECT COUNT(*) FROM activity_logs WHERE user_id=? AND action IN ('login_failed','faculty_2fa_failed','security_reauth_failed') AND created_at>NOW()-INTERVAL 30 DAY", [$uid])->fetchColumn();
$lastPw = q("SELECT MAX(created_at) FROM activity_logs WHERE user_id=? AND action IN ('password_changed','password_reset_completed')", [$uid])->fetchColumn();
$mustChange = (bool) q('SELECT must_change_password FROM users WHERE id=?', [$uid])->fetchColumn();
$B = fn($t, $c = '', $i = '') => '<span class="bdg ' . $c . '">' . ($i ? ico($i) . ' ' : '') . e($t) . '</span>';
$status = fn($ok, $yes = 'Secure', $no = 'Action required') => $ok ? $B($yes, 'ok', 'check') : $B($no, 'warn', 'triangle-exclamation');
head('Security Center');
echo page_header('Security Center', 'Manage your account security, sessions, authentication methods, and security activity.',
    '<span class="bdg ok">' . ico('shield-halved') . ' Protected</span><span class="small text-muted" id="sec-left" data-left="' . sec_seconds_left() . '">Verified for ' . (int) ceil(sec_seconds_left() / 60) . ' min</span><form method="post" class="d-inline">' . csrf_field() . '<input type="hidden" name="action" value="lock"><button class="btn btn-outline-secondary btn-sm">' . ico('lock') . ' Lock now</button></form>');
echo '<nav class="tabs" aria-label="Security sections">';
foreach ($tabs as $k => [$l, $i]) {
    echo '<a href="?tab=' . $k . '" class="' . ($tab === $k ? 'on' : '') . '"' . ($tab === $k ? ' aria-current="page"' : '') . '>' . ico($i) . ' ' . e($l) . '</a>';
}
echo '</nav>';
if ($err) {
    echo '<div class="alert alert-danger py-2 small" role="alert">' . e($err) . '</div>';
}
$kv = fn($l, $v) => '<div class="sec-row"><span>' . $l . '</span><span>' . $v . '</span></div>';

if ($tab === 'overview') {
    echo '<div class="row g-2"><div class="col-lg-7"><section class="card panel"><h2>Security status</h2>' .
        $kv('Password', $status(!$mustChange, 'Secure', 'Change required')) .
        $kv('Two-factor authentication', $enabled ? $B('Enabled', 'ok', 'check') : $B('Not set up', 'bad', 'xmark')) .
        $kv('Backup codes', $status($left > 2, $left . ' of ' . BACKUP_CODE_COUNT . ' unused', $left . ' left')) .
        $kv('Active sessions', '<b>' . count($sessions) . '</b>') .
        $kv('Failed attempts (30 days)', $failed30 ? $B((string) $failed30, 'warn', 'triangle-exclamation') : $B('0', 'ok')) .
        $kv('Last password change', $lastPw ? e(date('M j, Y g:i A', strtotime($lastPw))) : '<span class="text-muted">Not recorded</span>') .
        '</section></div><div class="col-lg-5"><section class="card panel"><h2>Quick actions</h2><div class="d-grid gap-2"><a class="btn btn-outline-success btn-sm" href="?tab=password">' . ico('key') . ' Change password</a><a class="btn btn-outline-success btn-sm" href="?tab=2fa">' . ico('mobile-screen') . ' Manage authenticator</a><a class="btn btn-outline-success btn-sm" href="?tab=sessions">' . ico('laptop') . ' Review sessions</a></div><p class="small text-muted mt-3 mb-0">If something looks unfamiliar, change your password and contact the CCIS system administrator.</p></section></div></div>';
} elseif ($tab === 'password') {
    echo '<section class="card panel col-lg-6"><h2>Change password</h2><p class="small text-muted">Changing it signs out all your other sessions and devices.</p>' .
        '<form method="post" autocomplete="off">' . csrf_field() . '<input type="hidden" name="action" value="password">' .
        '<div class="mb-3"><label class="form-label small fw-semibold" for="cur">Current password</label><div class="pw-wrap"><input class="form-control" id="cur" type="password" name="current" autocomplete="current-password" required></div></div>' .
        '<div class="mb-3"><label class="form-label small fw-semibold" for="new">New password</label><div class="pw-wrap"><input class="form-control" id="new" type="password" name="new" autocomplete="new-password" data-pw-new data-pw-confirm="#confirm" required></div></div>' .
        '<div class="mb-3"><label class="form-label small fw-semibold" for="confirm">Confirm new password</label><div class="pw-wrap"><input class="form-control" id="confirm" type="password" name="confirm" autocomplete="new-password" required></div></div>' .
        '<button class="btn btn-success btn-sm">Update password</button></form></section>';
} elseif ($tab === '2fa') {
    echo '<div class="row g-2"><div class="col-lg-6"><section class="card panel"><h2>Two-factor authentication</h2>' .
        $kv('Status', $enabled ? $B('Enabled', 'ok', 'check') : $B('Not set up', 'bad', 'xmark')) .
        $kv('Last verified', e($row['last_used_at'] ?? '—')) . $kv('Backup codes', $left . ' of ' . BACKUP_CODE_COUNT . ' unused') .
        '<p class="small text-muted mt-2 mb-0">' . ($enabled ? 'Your account is protected using an authenticator app.' : 'Set up an authenticator at your next sign-in.') . ' Two-factor authentication is required for all faculty accounts, so it cannot be switched off. You can move it to a new phone with <b>Reconfigure</b>. The secret is never shown again after enrolment.</p></section></div>' .
        '<div class="col-lg-6"><section class="card panel mb-2"><h2>Generate new backup codes</h2><p class="small text-muted">Invalidates all existing codes. Confirm with your password and a current authenticator code.</p>' .
        '<form method="post" autocomplete="off">' . csrf_field() . '<input type="hidden" name="action" value="backup"><input class="form-control form-control-sm mb-2" type="password" name="password" placeholder="Current password" aria-label="Current password" autocomplete="current-password" required><input class="form-control form-control-sm mb-2" name="code" placeholder="6-digit code" aria-label="6-digit code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required><button class="btn btn-success btn-sm w-100">Generate new codes</button></form></section>' .
        '<section class="card panel"><h2>Reconfigure authenticator</h2><p class="small text-muted">Use this when you change phones. Your current authenticator and backup codes stop working, every session is signed out, and you scan a new QR code at your next sign-in.</p>' .
        '<form method="post" autocomplete="off" data-confirm="Reconfigure your authenticator? You will be signed out everywhere and must enrol a new device at your next sign-in." data-ok-label="Reconfigure">' . csrf_field() . '<input type="hidden" name="action" value="reconfigure"><input class="form-control form-control-sm mb-2" type="password" name="password" placeholder="Current password" aria-label="Current password" autocomplete="current-password" required><input class="form-control form-control-sm mb-2" name="code" placeholder="6-digit code" aria-label="6-digit code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required><button class="btn btn-outline-danger btn-sm w-100">Reconfigure authenticator</button></form></section></div></div>';
} elseif ($tab === 'sessions') {
    echo '<section class="card panel"><div class="d-flex align-items-center justify-content-between gap-2 mb-2"><h2 class="mb-0">Active sessions</h2>' . (count($sessions) > 1 ? '<form method="post" data-confirm="Sign out of all other devices? Only this session will stay signed in." data-ok-label="Sign out all others">' . csrf_field() . '<input type="hidden" name="action" value="revoke_others"><button class="btn btn-outline-danger btn-sm">Sign out all other sessions</button></form>' : '') . '</div>';
    foreach ($sessions as $s) {
        $cur = $me && hash_equals($me, $s['key_hash']);
        echo '<div class="sess-row"><span class="gi">' . ico($cur ? 'laptop' : 'display') . '</span><div class="t"><b>' . e(ua_label($s['user_agent'])) . ($cur ? ' ' . $B('This session', 'ok') : '') . '</b><small>IP ' . e($s['ip_address']) . ' · ' . ($cur ? 'Active now' : 'Last active ' . time_ago($s['last_seen'])) . ' · signed in ' . e(date('M j, g:i A', strtotime($s['created_at']))) . '</small></div>' .
            ($cur ? '' : '<form method="post" data-confirm="Sign this device out?" data-ok-label="Sign out">' . csrf_field() . '<input type="hidden" name="action" value="revoke_session"><input type="hidden" name="sid" value="' . (int) $s['id'] . '"><button class="btn btn-outline-secondary btn-sm">Sign out</button></form>') . '</div>';
    }
    echo $sessions ? '' : '<p class="empty">No sessions recorded yet.</p>';
    echo '<small class="text-muted d-block mt-2">Sessions inactive for 30 minutes are signed out automatically. Only coarse browser and system names are stored.</small></section>';
} else {
    $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);
    $ev = isset(SEC_EVENTS[$_GET['event'] ?? '']) && in_array($_GET['event'], SEC_FACULTY_EVENTS, true) ? $_GET['event'] : '';
    $d = fn($v) => ($x = DateTime::createFromFormat('!Y-m-d', (string) $v)) && $x->format('Y-m-d') === $v ? $v : '';
    $from = $d($_GET['from'] ?? ''); $to = $d($_GET['to'] ?? '');
    $in = implode(',', array_fill(0, count(SEC_FACULTY_EVENTS), '?'));
    $w = "user_id=? AND action IN ($in)"; $a = array_merge([$uid], SEC_FACULTY_EVENTS);
    if ($ev) { $w .= ' AND action=?'; $a[] = $ev; }
    if ($from) { $w .= ' AND created_at>=?'; $a[] = $from . ' 00:00:00'; }
    if ($to) { $w .= ' AND created_at<=?'; $a[] = $to . ' 23:59:59'; }
    if ($q !== '') { $w .= ' AND (ip_address LIKE ? OR user_agent LIKE ?)'; $a[] = like_pat($q); $a[] = like_pat($q); }
    $per = 15; $pg = max(1, min(500, (int) ($_GET['page'] ?? 1)));
    $total = (int) q("SELECT COUNT(*) FROM activity_logs WHERE $w", $a)->fetchColumn();
    $rows = q("SELECT action,ip_address,user_agent,created_at,result FROM activity_logs WHERE $w ORDER BY id DESC LIMIT $per OFFSET " . (($pg - 1) * $per), $a)->fetchAll();
    $qs = fn($o = []) => '?' . http_build_query(array_filter(array_merge(['tab' => 'activity', 'q' => $q, 'event' => $ev, 'from' => $from, 'to' => $to], $o), fn($v) => $v !== '' && $v !== null));
    echo '<form class="card filters" method="get" aria-label="Filter activity"><input type="hidden" name="tab" value="activity"><input class="form-control grow" name="q" value="' . e($q) . '" placeholder="Search IP or device" aria-label="Search IP or device"><select class="form-select" name="event" aria-label="Event type"><option value="">All activity</option>';
    foreach (SEC_FACULTY_EVENTS as $k) { echo '<option value="' . $k . '"' . ($ev === $k ? ' selected' : '') . '>' . e(SEC_EVENTS[$k][0]) . '</option>'; }
    echo '</select><label class="visually-hidden" for="df">From</label><input id="df" type="date" class="form-control" name="from" value="' . e($from) . '"><label class="visually-hidden" for="dt">To</label><input id="dt" type="date" class="form-control" name="to" value="' . e($to) . '"><button class="btn btn-success">Filter</button><a class="btn btn-outline-secondary" href="?tab=activity">Reset</a></form>';
    echo '<section class="card panel"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Date/Time</th><th>Event</th><th>Device/Browser</th><th>IP address</th><th>Status</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $m = SEC_EVENTS[$r['action']] ?? [$r['action'], 'low', 'ok'];
        $bad = $r['result'] === 'failed' || $m[2] === 'failed';
        echo '<tr><td class="text-nowrap text-muted">' . e(date('M j, Y g:i A', strtotime($r['created_at']))) . '</td><td>' . e($m[0]) . '</td><td>' . e(ua_label($r['user_agent'])) . '</td><td>' . e($r['ip_address']) . '</td><td>' . ($bad ? $B('Failed', 'bad', 'xmark') : $B('Success', 'ok', 'check')) . '</td></tr>';
    }
    if (!$rows) { echo '<tr><td colspan="5">' . empty_state('clock-rotate-left', 'No matching activity', 'Sign-ins, 2FA checks and password changes on your account appear here.') . '</td></tr>'; }
    echo '</tbody></table></div></section>';
    $pages = (int) ceil($total / $per);
    if ($pages > 1) {
        echo '<nav aria-label="Pages"><ul class="pagination pagination-sm justify-content-center mt-2"><li class="page-item' . ($pg <= 1 ? ' disabled' : '') . '"><a class="page-link" href="' . e($qs(['page' => max(1, $pg - 1)])) . '">Previous</a></li><li class="page-item disabled"><span class="page-link">Page ' . $pg . ' of ' . $pages . '</span></li><li class="page-item' . ($pg >= $pages ? ' disabled' : '') . '"><a class="page-link" href="' . e($qs(['page' => min($pages, $pg + 1)])) . '">Next</a></li></ul></nav>';
    }
    echo '<small class="text-muted d-block mt-2">Only events on your own account are shown. ' . $total . ' record(s).</small>';
}
foot();
