<?php require '../inc/bootstrap.php';
require_once '../auth/forgot-lib.php';
$adm = require_role('admin');
$act = (string) ($_POST['action'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int) ($_POST['id'] ?? 0);
    $target = $id ? q("SELECT * FROM users WHERE id=? AND role='faculty'", [$id])->fetch() : null; // admins can never be modified here
    if (in_array($act, ['activate', 'deactivate', 'reset', 'reset2fa', 'edit'], true) && !$target) {
        abort(404);
    }
    if (in_array($act, ['deactivate', 'reset', 'reset2fa'], true)) {
        // High-risk: needs the admin password confirmed within the last few minutes (server-side window), then the action is repeated.
        sec_require_recent('/admin/security.php', '/admin/faculty.php');
    }
    if ($act === 'activate' || $act === 'deactivate') {
        $s = $act === 'activate' ? 'active' : 'inactive';
        q('UPDATE users SET status=? WHERE id=?', [$s, $id]);
        if ($s === 'inactive') {
            q('DELETE FROM remember_tokens WHERE user_id=?', [$id]);
            revoke_sessions($id, null, 'admin', (int) $adm['id']);
        } // sessions also die on next request (require_login re-checks status)
        audit('faculty_status_changed', $id, 'ok', "-> $s");
        flash('Account ' . ($s === 'active' ? 'activated' : 'deactivated') . '.');
    } elseif ($act === 'reset') {
        $_SESSION['reset_link'] = [$target['id'], issue_reset_link($target['id'])];
        audit('password_reset_issued', $id, 'ok', 'one-time link created');
        flash('One-time reset link created. Share it only with the faculty member.');
    } elseif ($act === 'reset2fa') {
        // Lost phone / lost authenticator. The target is always a faculty row (admins are excluded above).
        reset_totp((int) $target['id']);
        revoke_sessions((int) $target['id'], null, 'admin', (int) $adm['id']);
        audit('faculty_2fa_reset', (int) $target['id'], 'ok', 'Admin #' . (int) $adm['id'] . ' reset 2FA'); // actor = admin, target recorded; no secrets are ever logged
        notify(
            (int) $target['id'],
            'Two-factor authentication reset',
            'An administrator reset your Google Authenticator. You will set it up again at your next login.',
            'security',
        );
        if (!empty($target['email'])) {
            send_mail(
                $target['email'],
                'CCIS Connect: two-factor authentication reset',
                "Hello {$target['first_name']},\n\nA CCIS administrator reset the Google Authenticator on your account. At your next login you will be asked to scan a new QR code. If you did not ask for this, contact the CCIS office.",
                $target['first_name'],
            );
        }
        flash('Two-factor authentication reset. The faculty member must set up Google Authenticator again at next login.');
    } elseif ($act === 'edit') {
        $d = fn($k, $n) => mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n);
        $contactRaw = (string) ($_POST['contact'] ?? ''); // never trimmed or truncated: validated exactly as typed
        if ($contactRaw !== '' && ($ce = contact_error($contactRaw))) {
            flash($ce, 'danger');
        } elseif (
            !filter_var($d('email', 120), FILTER_VALIDATE_EMAIL) ||
            $d('first_name', 60) === '' ||
            $d('last_name', 60) === ''
        ) {
            flash('Name and a valid email are required.', 'danger');
        } else {
            try {
                q(
                    'UPDATE users SET first_name=?,last_name=?,email=?,department=?,position=?,contact_number=? WHERE id=?',
                    [
                        $d('first_name', 60),
                        $d('last_name', 60),
                        $d('email', 120),
                        $d('department', 80),
                        $d('position', 80),
                        $contactRaw,
                        $id,
                    ],
                );
                log_activity('faculty_updated', "User $id");
                flash('Faculty details updated.');
            } catch (PDOException $x) {
                flash('That email is already in use.', 'danger');
            };
        }
    } else {
        $d = array_map(fn($v) => is_string($v) ? trim($v) : '', $_POST);
        foreach (
            ['faculty_id', 'first_name', 'last_name', 'email', 'username', 'department', 'position']
            as $k
        ) {
            $d[$k] = mb_substr($d[$k] ?? '', 0, 120);
        }
        if (
            !filter_var($d['email'], FILTER_VALIDATE_EMAIL) ||
            $d['faculty_id'] === '' ||
            $d['first_name'] === '' ||
            $d['last_name'] === '' ||
            !preg_match('/^[A-Za-z0-9._-]{3,60}$/', $d['username'])
        ) {
            flash('Please complete all required fields with a valid email and username.', 'danger');
        } elseif (($d['contact_raw'] = (string) ($_POST['contact'] ?? '')) !== '' && ($ce = contact_error($d['contact_raw']))) {
            flash($ce, 'danger');
        } elseif ($e = password_error((string) ($_POST['password'] ?? ''))) {
            flash($e, 'danger');
        } else {
            try {
                q(
                    'INSERT INTO users(faculty_id,first_name,last_name,email,username,password,role,department,position,contact_number,must_change_password) VALUES(?,?,?,?,?,?,?,?,?,?,1)',
                    [
                        $d['faculty_id'],
                        $d['first_name'],
                        $d['last_name'],
                        $d['email'],
                        $d['username'],
                        password_hash((string) $_POST['password'], PASSWORD_DEFAULT), // raw value, never trimmed
                        'faculty',
                        $d['department'],
                        $d['position'],
                        $d['contact_raw'],
                    ],
                );
                $newId = (int) db()->lastInsertId();
                try {
                    ensure_totp_row($newId); // enabled=0, verified=0 until they scan the QR code at first login
                } catch (Throwable $x) {
                    error_log('[ccis] could not pre-create TOTP row: ' . $x->getMessage()); // created lazily at first login
                }
                log_activity('faculty_created', $d['username']);
                flash(
                    'Faculty account created. At first login they change the temporary password and set up Google Authenticator.',
                );
            } catch (PDOException $x) {
                flash('Faculty ID, email or username already exists.', 'danger');
            };
        }
    }
    go('/admin/faculty.php');
}
$f = [
    'q' => trim((string) ($_GET['q'] ?? '')),
    'status' => in_array($_GET['status'] ?? '', ['active', 'inactive'], true)
        ? $_GET['status']
        : '',
    'sort' => $_GET['sort'] ?? 'newest',
];
$f['dept'] = mb_substr(trim((string) ($_GET['dept'] ?? '')), 0, 80);
$f['pos'] = mb_substr(trim((string) ($_GET['pos'] ?? '')), 0, 80);
$f['twofa'] = in_array($_GET['twofa'] ?? '', ['on', 'off'], true) ? $_GET['twofa'] : '';
$w = " WHERE role='faculty'";
$a = [];
if ($f['q'] !== '') {
    $w .=
        " AND (CONCAT(first_name,' ',last_name) LIKE ? OR faculty_id LIKE ? OR email LIKE ? OR department LIKE ?)";
    $l = '%' . addcslashes($f['q'], '%_') . '%';
    $a = [$l, $l, $l, $l];
}
if ($f['status']) {
    $w .= ' AND status=?';
    $a[] = $f['status'];
}
if ($f['dept'] !== '') {
    $w .= ' AND department=?';
    $a[] = $f['dept'];
}
if ($f['pos'] !== '') {
    $w .= ' AND position=?';
    $a[] = $f['pos'];
}
if ($f['twofa'] !== '') {
    $w .= ($f['twofa'] === 'on' ? '' : ' NOT') . ' AND_PLACEHOLDER';
    $w = str_replace(' AND_PLACEHOLDER', ' AND EXISTS(SELECT 1 FROM faculty_totp t WHERE t.user_id=users.id AND t.enabled=1 AND t.verified=1)', $w);
    $w = str_replace(' NOT AND EXISTS', ' AND NOT EXISTS', $w);
}
$ord =
    ['name' => 'last_name,first_name', 'id' => 'faculty_id', 'newest' => 'id DESC'][$f['sort']] ??
    'id DESC';
if (isset($_GET['export'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="faculty-' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, [
        'Faculty ID',
        'First name',
        'Last name',
        'Email',
        'Department',
        'Position',
        'Status',
    ]);
    foreach (
        q(
            'SELECT faculty_id,first_name,last_name,email,department,position,status FROM users' .
                $w .
                ' ORDER BY ' .
                $ord,
            $a,
        )->fetchAll()
        as $r
    ) {
        fputcsv($o, array_map('csv_cell', array_values($r)));
    }
    log_activity('faculty_exported');
    exit();
}
$per = 20;
$tot = (int) q('SELECT COUNT(*) FROM users' . $w, $a)->fetchColumn();
$pages = max(1, (int) ceil($tot / $per));
$pg = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
$rows = q(
    'SELECT users.*,(SELECT COUNT(*) FROM faculty_totp t WHERE t.user_id=users.id AND t.enabled=1 AND t.verified=1) totp_on,(SELECT MAX(created_at) FROM activity_logs al WHERE al.user_id=users.id) last_act FROM users' .
        $w .
        ' ORDER BY ' .
        $ord .
        ' LIMIT ' .
        $per .
        ' OFFSET ' .
        ($pg - 1) * $per,
    $a,
)->fetchAll();
$qs = fn($x = []) => http_build_query(array_filter($x + $f, fn($v) => $v !== ''));
$link = $_SESSION['reset_link'] ?? null;
unset($_SESSION['reset_link']);
head('Faculty');
if ($link) {
    echo '<div class="alert alert-warning"><b>One-time reset link</b> (shown once, valid 60 minutes):<br><input class="form-control mt-2" readonly value="' .
        e($link[1]) .
        '" onclick="this.select()" aria-label="Reset link"></div>';
}
$back = '?' . $qs(['page' => $pg]);
?>
<details class="card p-3 mb-3"<?= isset($_GET['add']) ? ' open' : '' ?>><summary class="fw-semibold">Add faculty</summary><form method="post" class="form-grid mt-3" style="align-items:start"><?= csrf_field() ?>
<?php
// Same field names / ids / POST keys as before; only the layout changed (two columns, logical pairs).
$fields = [
    'first_name' => 'First name', 'last_name' => 'Last name',
    'email' => 'Institutional email', 'faculty_id' => 'Faculty ID',
    'department' => 'Department', 'position' => 'Position',
    'contact' => 'Contact no.', 'password' => 'Temporary password',
    'username' => 'Username',
];
foreach ($fields as $k => $l) {
    echo '<div><label for="n_' . $k . '">' . $l . ($k === 'contact' ? ' <span class="text-muted fw-normal">(optional)</span>' : '') . '</label><div class="' . ($k === 'password' ? 'pw-wrap' : '') . '"><input id="n_' . $k . '" name="' . $k . '" class="form-control" ' .
        ($k === 'password' ? 'type="password" autocomplete="new-password" data-pw-new ' : '') .
        ($k === 'contact' ? 'type="tel" data-contact placeholder="09171234567" ' : '') .
        ($k === 'email' ? 'type="email" ' : '') .
        ($k === 'contact' ? '' : 'required') . '></div>' . ($k === 'username' ? '<div class="form-text">Used to sign in.</div>' : '') . '</div>';
}
?>
<div class="span-2 form-actions"><button class="btn btn-success">Create account</button><small class="text-muted">At first login they change this password and set up Google Authenticator (2FA).</small></div></form></details>
<form class="card filters" aria-label="Search faculty">
<input name="q" value="<?= e($f['q']) ?>" class="form-control grow filter-search" placeholder="Search faculty..." aria-label="Search faculty">
<select name="status" class="form-select" aria-label="Status"><option value="">Status: all</option><option value="active"<?= $f['status'] == 'active' ? ' selected' : '' ?>>Active</option><option value="inactive"<?= $f['status'] == 'inactive' ? ' selected' : '' ?>>Inactive</option></select>
<select name="dept" class="form-select" aria-label="Department"><option value="">Department: all</option><?php foreach (q("SELECT DISTINCT department FROM users WHERE role='faculty' AND department<>'' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $o) { echo '<option' . ($o === $f['dept'] ? ' selected' : '') . '>' . e($o) . '</option>'; } ?></select>
<select name="pos" class="form-select" aria-label="Position"><option value="">Position: all</option><?php foreach (q("SELECT DISTINCT position FROM users WHERE role='faculty' AND position<>'' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $o) { echo '<option' . ($o === $f['pos'] ? ' selected' : '') . '>' . e($o) . '</option>'; } ?></select>
<select name="twofa" class="form-select" aria-label="2FA status"><option value="">2FA: all</option><option value="on"<?= $f['twofa'] === 'on' ? ' selected' : '' ?>>2FA on</option><option value="off"<?= $f['twofa'] === 'off' ? ' selected' : '' ?>>2FA not set up</option></select>
<select name="sort" class="form-select" aria-label="Sort"><option value="newest">Newest</option><option value="name"<?= $f['sort'] == 'name' ? ' selected' : '' ?>>Name</option><option value="id"<?= $f['sort'] == 'id' ? ' selected' : '' ?>>Faculty ID</option></select>
<div class="filter-actions"><button class="btn btn-success">Filter</button><a class="btn btn-outline-secondary" href="?<?= $qs(['export' => 1]) ?>"><?= ico('download') ?> CSV</a></div></form>
<div class="card"><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Faculty</th><th>Department</th><th>Position</th><th>Status</th><th>2FA</th><th>Last activity</th><th class="text-end">Actions</th></tr></thead><tbody>
<?php
foreach ($rows as $r) {
    $full = $r['first_name'] . ' ' . $r['last_name'];
    $item = fn($act, $label, $icon, $confirm, $cls = '') => '<li><form method="post" data-confirm="' . e($confirm) . '" data-ok-label="' . e($label) . '">' . csrf_field() . '<input type="hidden" name="action" value="' . $act . '"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="back" value="' . e($back) . '"><button class="dropdown-item ' . $cls . '">' . ico($icon) . ' ' . $label . '</button></form></li>';
    $json = e(json_encode(['id' => $r['id'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'email' => $r['email'], 'department' => $r['department'], 'position' => $r['position'], 'contact' => $r['contact_number']]));
    echo '<tr><td><div class="d-flex align-items-center gap-2">' . avatar($r, 'av-sm') . '<div style="line-height:1.25"><a class="nm fw-semibold" href="../profile.php?id=' . $r['id'] . '">' . e($full) . '</a><br><small class="text-muted">' . e($r['faculty_id']) . ' · ' . e($r['email']) . '</small></div></div></td>' .
        '<td>' . e($r['department']) . '</td><td>' . e($r['position']) . '</td><td>' . badge($r['status']) . '</td>' .
        '<td>' . ($r['totp_on'] ? '<span class="bdg ok">' . ico('check') . ' On</span>' : '<span class="bdg">' . ico('minus') . ' Not set up</span>') . '</td>' .
        '<td class="text-nowrap small">' . ($r['last_act'] ? time_ago($r['last_act']) : '<span class="text-muted">Never</span>') . '</td>' .
        '<td class="text-end"><div class="dropdown"><button class="btn btn-sm btn-light" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for ' . e($full) . '">' . ico('ellipsis') . '</button><ul class="dropdown-menu dropdown-menu-end">' .
        '<li><a class="dropdown-item" href="../profile.php?id=' . $r['id'] . '">' . ico('eye') . ' View</a></li>' .
        "<li><button type=\"button\" class=\"dropdown-item\" data-bs-toggle=\"modal\" data-bs-target=\"#em\" data-u='" . $json . "'>" . ico('pen') . ' Edit</button></li>' .
        '<li><hr class="dropdown-divider"></li>' .
        ($r['status'] === 'active'
            ? $item('deactivate', 'Deactivate', 'user-slash', 'Deactivate ' . $full . '? They will be signed out and unable to log in.', 'text-danger')
            : $item('activate', 'Activate', 'user-check', 'Reactivate this account?')) .
        $item('reset', 'Reset password', 'key', 'Create a one-time password reset link for ' . $full . '?') .
        $item('reset2fa', 'Reset 2FA', 'mobile-screen', 'Reset Google Authenticator for ' . $full . '? Their authenticator and ALL backup codes stop working and they must enroll again at next login.', 'text-danger') .
        '</ul></div></td></tr>';
}
if (!$rows) {
    echo '<tr><td colspan="7">' . empty_state('users', 'No faculty match your filters', 'Try a different search or clear the filters.', ['Clear filters', '?']) . '</td></tr>';
}
?></tbody></table></div>
<?php if ($pages > 1) {
    echo '<nav aria-label="Pages"><ul class="pagination pagination-sm justify-content-center mb-0">';
    for ($i = 1; $i <= $pages; $i++) {
        echo '<li class="page-item' .
            ($i == $pg ? ' active' : '') .
            '"><a class="page-link" href="?' .
            $qs(['page' => $i]) .
            '">' .
            $i .
            '</a></li>';
    }
    echo '</ul></nav>';
} ?></div>
<div class="modal fade" id="em" tabindex="-1" aria-labelledby="emt" aria-hidden="true"><div class="modal-dialog"><form method="post" class="modal-content"><?= csrf_field() ?><input type="hidden" name="action" value="edit"><input type="hidden" name="id" id="e_id"><input type="hidden" name="back" value="<?= e(
    $back,
) ?>">
<div class="modal-header"><h2 class="modal-title h5" id="emt">Edit faculty</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body row g-2">
<?php foreach (
    [
        'first_name' => 'First name',
        'last_name' => 'Last name',
        'email' => 'Email',
        'department' => 'Department',
        'position' => 'Position',
        'contact' => 'Contact no.',
    ]
    as $k => $l
) {
    echo '<div class="col-md-6"><label class="small" for="e_' .
        $k .
        '">' .
        $l .
        '</label><input id="e_' .
        $k .
        '" name="' .
        $k .
        '" class="form-control"' . ($k == 'contact' ? ' type="tel" data-contact placeholder="09171234567"' : '') . '></div>';
} ?></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success">Save changes</button></div></form></div></div>
<script>document.getElementById('em').addEventListener('show.bs.modal',e=>{const d=JSON.parse(e.relatedTarget.dataset.u);for(const k in d){const i=document.getElementById(k==='id'?'e_id':'e_'+k);if(i){i.value=d[k]||'';if(i._ccisRecheck)i._ccisRecheck()}}})</script>
<?php foot();
