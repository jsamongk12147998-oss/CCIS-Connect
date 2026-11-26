<?php require '../inc/bootstrap.php';
$adm = require_role('admin');
$aid = (int) $adm['id']; // identity from the session only
sec_gate('/admin/security.php'); // password re-confirmation (5 minutes) before anything sensitive is queried or shown
$self = '/admin/security.php';
$tabs = ['overview' => ['Overview', 'gauge-high'], 'events' => ['Security events', 'list-check'], 'users' => ['User security', 'user-shield'], 'sessions' => ['Active sessions', 'laptop'], 'audit' => ['Audit log', 'clipboard-list']];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'overview';
$FAILED = array_keys(array_filter(SEC_EVENTS, fn($m) => $m[2] === 'failed'));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string) ($_POST['action'] ?? '');
    if ($act === 'lock') {
        sec_forget();
        flash('Security Center locked.');
        go($self);
    }
    // High-risk actions: admin role (above) + recent password confirmation (gate) + CSRF (above) + confirmation dialog (client) + server validation + audit entry.
    $tid = (int) ($_POST['id'] ?? 0);
    $t = in_array($act, ['unlock', 'revoke', 'require_reset', 'reset2fa'], true) ? q("SELECT * FROM users WHERE id=? AND role='faculty'", [$tid])->fetch() : null; // other administrators and yourself can never be targeted
    $back = $self . '?tab=users';
    if ($act === 'unlock' && $t) {
        clear_login_throttle($t);
        audit('account_unlocked', $tid, 'ok', 'sign-in throttle cleared');
        notify($tid, 'Account unlocked', 'An administrator cleared the temporary sign-in pause on your account.', 'security', '/faculty/security.php');
        flash('Sign-in pause cleared for ' . $t['first_name'] . ' ' . $t['last_name'] . '.');
    } elseif ($act === 'revoke' && $t) {
        $n = revoke_sessions($tid, null, 'admin', $aid);
        q('DELETE FROM remember_tokens WHERE user_id=?', [$tid]);
        audit('sessions_revoked_all', $tid, 'ok', $n . ' session(s) revoked');
        notify($tid, 'Sessions signed out', 'An administrator signed you out of all sessions.', 'security', '/auth/login.php');
        flash($n . ' session(s) revoked.');
    } elseif ($act === 'require_reset' && $t) {
        q('UPDATE users SET must_change_password=1 WHERE id=?', [$tid]);
        revoke_sessions($tid, null, 'admin', $aid);
        q('DELETE FROM remember_tokens WHERE user_id=?', [$tid]);
        audit('password_reset_required', $tid, 'ok', 'must change password at next sign-in');
        notify($tid, 'Password change required', 'An administrator requires you to choose a new password at your next sign-in.', 'security', '/auth/login.php');
        flash('They must choose a new password at next sign-in.');
    } elseif ($act === 'reset2fa' && $t) {
        reset_totp($tid);
        revoke_sessions($tid, null, 'admin', $aid);
        audit('faculty_2fa_reset', $tid, 'ok', 'Admin #' . $aid . ' reset 2FA');
        notify($tid, 'Two-factor authentication reset', 'An administrator reset your Google Authenticator. You will set it up again at your next login.', 'security', '/auth/login.php');
        flash('2FA reset. They will enrol a new authenticator at next sign-in.');
    } elseif ($act === 'revoke_session') {
        $sid = (int) ($_POST['sid'] ?? 0);
        $s = q('SELECT id,user_id,key_hash FROM user_sessions WHERE id=? AND revoked_at IS NULL', [$sid])->fetch();
        if ($s && !($s['user_id'] == $aid && hash_equals(sess_key_hash() ?? '', $s['key_hash']))) {
            revoke_sessions((int) $s['user_id'], null, 'admin', $aid, $sid);
            audit('session_revoked', (int) $s['user_id'], 'ok', 'session #' . $sid);
            flash('Session signed out.');
        } else {
            flash('That session could not be revoked.', 'danger');
        }
        $back = $self . '?tab=sessions';
    } else {
        flash('That action is not available.', 'danger');
    }
    go($back);
}
$n = fn($s, $a = []) => (int) q($s, $a)->fetchColumn();
$B = fn($t, $c = '', $i = '') => '<span class="bdg ' . $c . '">' . ($i ? ico($i) . ' ' : '') . e($t) . '</span>';
$inF = implode(',', array_fill(0, count($FAILED), '?'));
head('Security Center');
echo page_header('Security Center', 'Monitor sign-ins, two-factor enrolment, sessions and administrative actions.',
    '<span class="bdg ok">' . ico('shield-halved') . ' Protected</span><span class="small text-muted">Verified for ' . (int) ceil(sec_seconds_left() / 60) . ' min</span><form method="post" class="d-inline">' . csrf_field() . '<input type="hidden" name="action" value="lock"><button class="btn btn-outline-secondary btn-sm">' . ico('lock') . ' Lock now</button></form>');
echo '<nav class="tabs" aria-label="Security sections">';
foreach ($tabs as $k => [$l, $i]) {
    echo '<a href="?tab=' . $k . '" class="' . ($tab === $k ? 'on' : '') . '"' . ($tab === $k ? ' aria-current="page"' : '') . '>' . ico($i) . ' ' . e($l) . '</a>';
}
echo '</nav>';
$d = fn($v) => ($x = DateTime::createFromFormat('!Y-m-d', (string) $v)) && $x->format('Y-m-d') === $v ? $v : '';
$pager = function ($total, $per, $pg, $qs) {
    $pages = (int) ceil($total / $per);
    return $pages > 1 ? '<nav aria-label="Pages"><ul class="pagination pagination-sm justify-content-center mt-2"><li class="page-item' . ($pg <= 1 ? ' disabled' : '') . '"><a class="page-link" href="' . e($qs(['page' => max(1, $pg - 1)])) . '">Previous</a></li><li class="page-item disabled"><span class="page-link">Page ' . $pg . ' of ' . $pages . '</span></li><li class="page-item' . ($pg >= $pages ? ' disabled' : '') . '"><a class="page-link" href="' . e($qs(['page' => min($pages, $pg + 1)])) . '">Next</a></li></ul></nav>' : '';
};
$evRow = function ($x) use ($B) {
    $m = SEC_EVENTS[$x['action']] ?? [$x['action'], 'low', 'ok'];
    $bad = ($x['result'] ?? '') === 'failed' || $m[2] === 'failed';
    return '<tr><td class="text-nowrap text-muted">' . e(date('M j, g:i A', strtotime($x['created_at']))) . '</td><td>' . e($x['username'] ?? '—') . '</td><td>' . e($x['role'] ?? '—') . '</td><td>' . e($m[0]) . '</td><td>' . e($x['ip_address']) . '</td><td>' . ($bad ? $B('Failed', 'bad', 'xmark') : $B('Success', 'ok', 'check')) . '</td><td><span class="sev-' . $m[1] . '">' . ucfirst($m[1]) . '</span></td></tr>';
};
$evHead = '<thead><tr><th>Date/Time</th><th>User</th><th>Role</th><th>Event</th><th>IP address</th><th>Result</th><th>Severity</th></tr></thead>';

if ($tab === 'overview') {
    $failedToday = $n("SELECT COUNT(*) FROM activity_logs WHERE (action IN ($inF) OR result='failed') AND created_at>=CURDATE()", $FAILED);
    $activeSess = $n('SELECT COUNT(*) FROM user_sessions WHERE revoked_at IS NULL AND last_seen>NOW()-INTERVAL 30 MINUTE');
    $locked = 0;
    foreach (q("SELECT id,username,email FROM users WHERE status='active'")->fetchAll() as $u2) {
        $locked += is_throttled_account($u2) ? 1 : 0;
    }
    $fac = $n("SELECT COUNT(*) FROM users WHERE role='faculty' AND status='active'");
    $with2 = $n("SELECT COUNT(*) FROM users u WHERE u.role='faculty' AND u.status='active' AND EXISTS(SELECT 1 FROM faculty_totp t WHERE t.user_id=u.id AND t.enabled=1 AND t.verified=1)");
    $pct = $fac ? (int) round($with2 * 100 / $fac) : 0;
    $stats = [['Failed sign-ins today', $failedToday, 'triangle-exclamation', $failedToday > 10 ? 'bad' : 'warn'], ['Active sessions', $activeSess, 'laptop', ''], ['Throttled accounts', $locked, 'hourglass-half', $locked ? 'bad' : 'blue'], ['2FA adoption', $pct . '%', 'mobile-screen', $pct < 100 ? 'warn' : 'teal'], ['Admin actions (30 days)', $n('SELECT COUNT(*) FROM activity_logs WHERE action IN (' . implode(',', array_fill(0, count(SEC_ADMIN_ACTIONS), '?')) . ') AND created_at>NOW()-INTERVAL 30 DAY', SEC_ADMIN_ACTIONS), 'clipboard-list', 'blue']];
    echo '<div class="row g-2 mb-2">';
    foreach ($stats as [$l, $v, $i, $c]) {
        echo '<div class="col-6 col-md-4 col-xl"><div class="card stat"><span class="ic ' . $c . '">' . ico($i) . '</span><div><small>' . e($l) . '</small><b>' . e((string) $v) . '</b></div></div></div>';
    }
    echo '</div><section class="card panel"><h2>Recent security events</h2><div class="table-responsive"><table class="table table-sm align-middle mb-0">' . $evHead . '<tbody>';
    $in = implode(',', array_fill(0, count(SEC_EVENTS), '?'));
    $rows = q("SELECT a.*,u.username,u.role FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id WHERE a.action IN ($in) ORDER BY a.id DESC LIMIT 8", array_keys(SEC_EVENTS))->fetchAll();
    foreach ($rows as $x) {
        echo $evRow($x);
    }
    echo $rows ? '' : '<tr><td colspan="7">' . empty_state('shield-halved', 'No security events yet', 'Sign-in and 2FA activity will be listed here.') . '</td></tr>';
    echo '</tbody></table></div><a class="small" href="?tab=events">View all events</a></section>';
} elseif ($tab === 'events') {
    $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);
    $ev = isset(SEC_EVENTS[$_GET['event'] ?? '']) ? $_GET['event'] : '';
    $role = in_array($_GET['role'] ?? '', ['admin', 'faculty'], true) ? $_GET['role'] : '';
    $st = in_array($_GET['status'] ?? '', ['ok', 'failed'], true) ? $_GET['status'] : '';
    $from = $d($_GET['from'] ?? ''); $to = $d($_GET['to'] ?? '');
    $in = implode(',', array_fill(0, count(SEC_EVENTS), '?'));
    $w = "a.action IN ($in)"; $a = array_keys(SEC_EVENTS);
    if ($ev) { $w .= ' AND a.action=?'; $a[] = $ev; }
    if ($role) { $w .= ' AND u.role=?'; $a[] = $role; }
    if ($st === 'failed') { $w .= " AND (a.result='failed' OR a.action IN ($inF))"; $a = array_merge($a, $FAILED); }
    if ($st === 'ok') { $w .= " AND COALESCE(a.result,'ok')<>'failed' AND a.action NOT IN ($inF)"; $a = array_merge($a, $FAILED); }
    if ($from) { $w .= ' AND a.created_at>=?'; $a[] = $from . ' 00:00:00'; }
    if ($to) { $w .= ' AND a.created_at<=?'; $a[] = $to . ' 23:59:59'; }
    if ($q !== '') { $w .= ' AND (u.username LIKE ? OR a.ip_address LIKE ?)'; $a[] = like_pat($q); $a[] = like_pat($q); }
    $per = 20; $pg = max(1, min(500, (int) ($_GET['page'] ?? 1)));
    $total = $n("SELECT COUNT(*) FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id WHERE $w", $a);
    $rows = q("SELECT a.*,u.username,u.role FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id WHERE $w ORDER BY a.id DESC LIMIT $per OFFSET " . (($pg - 1) * $per), $a)->fetchAll();
    $qs = fn($o = []) => '?' . http_build_query(array_filter(array_merge(['tab' => 'events', 'q' => $q, 'event' => $ev, 'role' => $role, 'status' => $st, 'from' => $from, 'to' => $to], $o), fn($v) => $v !== '' && $v !== null));
    echo '<form class="card filters" method="get" aria-label="Filter security events"><input type="hidden" name="tab" value="events"><input class="form-control grow" name="q" value="' . e($q) . '" placeholder="Search username or IP" aria-label="Search username or IP"><select class="form-select" name="event" aria-label="Event type"><option value="">All events</option>';
    foreach (SEC_EVENTS as $k => $m) { echo '<option value="' . $k . '"' . ($ev === $k ? ' selected' : '') . '>' . e($m[0]) . '</option>'; }
    echo '</select><select class="form-select" name="role" aria-label="User role"><option value="">Any role</option><option value="faculty"' . ($role === 'faculty' ? ' selected' : '') . '>Faculty</option><option value="admin"' . ($role === 'admin' ? ' selected' : '') . '>Admin</option></select><select class="form-select" name="status" aria-label="Result"><option value="">Any result</option><option value="ok"' . ($st === 'ok' ? ' selected' : '') . '>Success</option><option value="failed"' . ($st === 'failed' ? ' selected' : '') . '>Failed</option></select><label class="visually-hidden" for="df">From</label><input id="df" type="date" class="form-control" name="from" value="' . e($from) . '"><label class="visually-hidden" for="dt">To</label><input id="dt" type="date" class="form-control" name="to" value="' . e($to) . '"><button class="btn btn-success">Filter</button><a class="btn btn-outline-secondary" href="?tab=events">Reset</a></form>';
    echo '<section class="card panel"><div class="table-responsive"><table class="table table-sm align-middle mb-0">' . $evHead . '<tbody>';
    foreach ($rows as $x) { echo $evRow($x); }
    echo $rows ? '' : '<tr><td colspan="7">' . empty_state('list-check', 'No matching events', 'Try clearing a filter.') . '</td></tr>';
    echo '</tbody></table></div></section>' . $pager($total, $per, $pg, $qs) . '<small class="text-muted d-block mt-2">' . $total . ' record(s). Passwords, hashes, TOTP secrets and tokens are never recorded.</small>';
} elseif ($tab === 'users') {
    $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);
    $w = "u.role='faculty'"; $a = [];
    if ($q !== '') { $w .= " AND (u.username LIKE ? OR CONCAT(u.first_name,' ',u.last_name) LIKE ? OR u.email LIKE ?)"; array_push($a, like_pat($q), like_pat($q), like_pat($q)); }
    $per = 15; $pg = max(1, min(500, (int) ($_GET['page'] ?? 1)));
    $total = $n("SELECT COUNT(*) FROM users u WHERE $w", $a);
    $us = q("SELECT u.id,u.first_name,u.last_name,u.username,u.email,u.status,u.must_change_password,
        (SELECT COUNT(*) FROM faculty_totp t WHERE t.user_id=u.id AND t.enabled=1 AND t.verified=1) has2fa,
        (SELECT MAX(created_at) FROM activity_logs l WHERE l.user_id=u.id AND l.action IN ('faculty_2fa_verified','login_remembered')) last_login,
        (SELECT COUNT(*) FROM activity_logs l WHERE l.user_id=u.id AND l.action IN ('login_failed','faculty_2fa_failed') AND l.created_at>NOW()-INTERVAL 24 HOUR) failed24,
        (SELECT COUNT(*) FROM user_sessions s WHERE s.user_id=u.id AND s.revoked_at IS NULL AND s.last_seen>NOW()-INTERVAL 30 MINUTE) sessions
        FROM users u WHERE $w ORDER BY u.first_name,u.last_name LIMIT $per OFFSET " . (($pg - 1) * $per), $a)->fetchAll();
    $qs = fn($o = []) => '?' . http_build_query(array_filter(array_merge(['tab' => 'users', 'q' => $q], $o), fn($v) => $v !== '' && $v !== null));
    $fm = fn($act, $id, $icon, $label, $msg, $cls = '') => '<li><form method="post" data-confirm="' . e($msg) . '" data-ok-label="' . e($label) . '">' . csrf_field() . '<input type="hidden" name="action" value="' . $act . '"><input type="hidden" name="id" value="' . (int) $id . '"><button class="dropdown-item ' . $cls . '">' . ico($icon) . ' ' . e($label) . '</button></form></li>';
    echo '<form class="card filters" method="get"><input type="hidden" name="tab" value="users"><input class="form-control grow" name="q" value="' . e($q) . '" placeholder="Search name, username or email" aria-label="Search faculty"><button class="btn btn-success">Search</button><a class="btn btn-outline-secondary" href="?tab=users">Reset</a></form>';
    echo '<section class="card panel"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Faculty</th><th>Account</th><th>2FA</th><th>Last sign-in</th><th>Failed (24h)</th><th>Sessions</th><th>Lock</th><th><span class="visually-hidden">Actions</span></th></tr></thead><tbody>';
    foreach ($us as $x) {
        $thr = is_throttled_account($x);
        $full = $x['first_name'] . ' ' . $x['last_name'];
        echo '<tr><td><b>' . e($full) . '</b><br><small class="text-muted">' . e($x['username']) . '</small></td><td>' . ($x['status'] === 'active' ? $B('Active', 'ok') : $B('Inactive', 'warn')) . ($x['must_change_password'] ? ' ' . $B('Reset required', 'warn') : '') . '</td><td>' . ($x['has2fa'] ? $B('Enabled', 'ok', 'check') : $B('Disabled', 'bad', 'xmark')) . '</td><td class="text-nowrap">' . ($x['last_login'] ? e(date('M j, g:i A', strtotime($x['last_login']))) : '<span class="text-muted">—</span>') . '</td><td>' . (int) $x['failed24'] . '</td><td>' . (int) $x['sessions'] . '</td><td>' . ($thr ? $B('Locked', 'bad', 'lock') : '<span class="text-muted">—</span>') . '</td>' .
            '<td class="text-end"><div class="dropdown"><button class="tb-btn" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Security actions for ' . e($full) . '"><i class="fa fa-ellipsis" aria-hidden="true"></i></button><ul class="dropdown-menu dropdown-menu-end">' .
            ($thr ? $fm('unlock', $x['id'], 'unlock', 'Unlock account', 'Clear the temporary sign-in pause for ' . $full . '?') : '') .
            $fm('revoke', $x['id'], 'right-from-bracket', 'Revoke sessions', 'Revoke all sessions?\n\nThis will sign ' . $full . ' out of all active sessions.') .
            $fm('require_reset', $x['id'], 'key', 'Require password reset', $full . ' will be signed out and must choose a new password at next sign-in.') .
            $fm('reset2fa', $x['id'], 'mobile-screen', 'Reset 2FA', 'Reset Google Authenticator for ' . $full . '? Their authenticator and ALL backup codes stop working.', 'text-danger') .
            '</ul></div></td></tr>';
    }
    echo $us ? '' : '<tr><td colspan="8">' . empty_state('users', 'No faculty found', 'Try a different search.') . '</td></tr>';
    echo '</tbody></table></div></section>' . $pager($total, $per, $pg, $qs) . '<small class="text-muted d-block mt-2">Passwords, hashes, authenticator secrets, session tokens and CSRF tokens are never available to administrators. Locks are temporary (15 minutes) sign-in pauses, not permanent blocks.</small>';
} elseif ($tab === 'sessions') {
    $rows = q("SELECT s.id,s.key_hash,s.user_id,s.ip_address,s.user_agent,s.created_at,s.last_seen,u.username,u.role FROM user_sessions s JOIN users u ON u.id=s.user_id WHERE s.revoked_at IS NULL AND s.last_seen>NOW()-INTERVAL 30 MINUTE ORDER BY s.last_seen DESC LIMIT 100")->fetchAll();
    echo '<section class="card panel"><h2>Active sessions <span class="bdg">' . count($rows) . '</span></h2>';
    foreach ($rows as $s) {
        $cur = $s['user_id'] == $aid && hash_equals(sess_key_hash() ?? '', $s['key_hash']);
        echo '<div class="sess-row"><span class="gi">' . ico($s['role'] === 'admin' ? 'user-shield' : 'laptop') . '</span><div class="t"><b>' . e($s['username']) . ' · ' . e(ua_label($s['user_agent'])) . ($cur ? ' ' . $B('This session', 'ok') : '') . '</b><small>' . e(ucfirst($s['role'])) . ' · IP ' . e($s['ip_address']) . ' · last active ' . time_ago($s['last_seen']) . '</small></div>' .
            ($cur ? '' : '<form method="post" data-confirm="Sign this session out?" data-ok-label="Sign out">' . csrf_field() . '<input type="hidden" name="action" value="revoke_session"><input type="hidden" name="sid" value="' . (int) $s['id'] . '"><button class="btn btn-outline-secondary btn-sm">Sign out</button></form>') . '</div>';
    }
    echo $rows ? '' : '<p class="empty">No active sessions recorded.</p>';
    echo '<small class="text-muted d-block mt-2">Session keys are never displayed. Sessions idle for 30 minutes expire automatically.</small></section>';
} else {
    $in = implode(',', array_fill(0, count(SEC_ADMIN_ACTIONS), '?'));
    $per = 20; $pg = max(1, min(500, (int) ($_GET['page'] ?? 1)));
    $total = $n("SELECT COUNT(*) FROM activity_logs WHERE action IN ($in)", SEC_ADMIN_ACTIONS);
    $rows = q("SELECT a.action,a.result,a.created_at,a.description,a.ip_address,u.username admin_name,t.username target_name FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id LEFT JOIN users t ON t.id=a.target_user_id WHERE a.action IN ($in) ORDER BY a.id DESC LIMIT $per OFFSET " . (($pg - 1) * $per), SEC_ADMIN_ACTIONS)->fetchAll();
    $qs = fn($o = []) => '?' . http_build_query(array_merge(['tab' => 'audit'], $o));
    echo '<section class="card panel"><h2>Administrator audit trail</h2><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Date/Time</th><th>Admin</th><th>Action</th><th>Target</th><th>IP</th><th>Result</th></tr></thead><tbody>';
    foreach ($rows as $x) {
        $m = SEC_EVENTS[$x['action']] ?? [$x['action'], 'low', 'ok'];
        echo '<tr><td class="text-nowrap text-muted">' . e(date('M j, Y g:i A', strtotime($x['created_at']))) . '</td><td>' . e($x['admin_name'] ?? '—') . '</td><td>' . e($m[0]) . ($x['description'] ? '<br><small class="text-muted">' . e($x['description']) . '</small>' : '') . '</td><td>' . e($x['target_name'] ?? '—') . '</td><td>' . e($x['ip_address']) . '</td><td>' . ($x['result'] === 'failed' ? $B('Failed', 'bad') : $B('Success', 'ok')) . '</td></tr>';
    }
    echo $rows ? '' : '<tr><td colspan="6">' . empty_state('clipboard-list', 'No administrative actions yet', 'Unlocks, session revocations, 2FA resets and status changes are recorded here.') . '</td></tr>';
    echo '</tbody></table></div></section>' . $pager($total, $per, $pg, $qs) . '<small class="text-muted d-block mt-2">Audit records are append-only: there is no screen or request that edits or deletes them.</small>';
}
foot();
