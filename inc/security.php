<?php
/**
 * Security Center core: session registry, step-up (password re-authentication) and audit logging.
 * Every check here runs on the server; nothing relies on hidden HTML, JavaScript or client-side flags.
 *  - Re-authentication state lives ONLY in $_SESSION['sec_verified_at'] (a server timestamp). The password itself is never stored.
 *  - Sessions are tracked with a random per-login key (sha256 stored in user_sessions), so they survive session_regenerate_id().
 */
const SEC_TTL_FACULTY = 600; // 10 minutes
const SEC_TTL_ADMIN = 300;   // 5 minutes: admin pages are more sensitive
const SEC_MAX_FAILS = 5;     // failed re-auth attempts per 15 minutes before a temporary pause

/** action => [label, severity (low|medium|high), result (ok|failed)] */
const SEC_EVENTS = [
    'login_failed' => ['Failed sign-in', 'medium', 'failed'],
    'admin_login' => ['Admin sign-in', 'low', 'ok'],
    'login_remembered' => ['Sign-in (remembered device)', 'low', 'ok'],
    'faculty_password_verified' => ['Password accepted (step 1)', 'low', 'ok'],
    'faculty_2fa_verified' => ['2FA verified, signed in', 'low', 'ok'],
    'faculty_2fa_failed' => ['2FA code rejected', 'medium', 'failed'],
    'faculty_2fa_backup_used' => ['Backup code used', 'medium', 'ok'],
    'faculty_2fa_backup_regenerated' => ['Backup codes regenerated', 'low', 'ok'],
    'faculty_2fa_setup' => ['Authenticator set up', 'low', 'ok'],
    'faculty_2fa_reset' => ['2FA reset by administrator', 'high', 'ok'],
    'faculty_2fa_self_reset' => ['Authenticator reconfigured', 'medium', 'ok'],
    'password_changed' => ['Password changed', 'medium', 'ok'],
    'password_reset_requested' => ['Password reset requested', 'low', 'ok'],
    'password_reset_issued' => ['Reset link issued by administrator', 'high', 'ok'],
    'password_reset_completed' => ['Password reset completed', 'medium', 'ok'],
    'password_reset_required' => ['Password change required by administrator', 'high', 'ok'],
    'security_reauth_ok' => ['Identity verified', 'low', 'ok'],
    'security_reauth_failed' => ['Identity check failed', 'medium', 'failed'],
    'security_reauth_throttled' => ['Identity checks paused (too many failures)', 'high', 'failed'],
    'session_revoked' => ['Session signed out', 'medium', 'ok'],
    'sessions_revoked_all' => ['Other sessions signed out', 'medium', 'ok'],
    'account_unlocked' => ['Account unlocked', 'high', 'ok'],
    'faculty_status_changed' => ['Account status changed', 'high', 'ok'],
    'admin_security_access' => ['Admin opened Security Center', 'low', 'ok'],
    'logout' => ['Signed out', 'low', 'ok'],
];
/** Events a faculty member may see about their own account. */
const SEC_FACULTY_EVENTS = ['login_failed', 'faculty_password_verified', 'faculty_2fa_verified', 'faculty_2fa_failed', 'faculty_2fa_backup_used', 'faculty_2fa_backup_regenerated', 'faculty_2fa_setup', 'faculty_2fa_reset', 'faculty_2fa_self_reset', 'password_changed', 'password_reset_requested', 'password_reset_completed', 'password_reset_required', 'security_reauth_ok', 'security_reauth_failed', 'security_reauth_throttled', 'session_revoked', 'sessions_revoked_all', 'account_unlocked', 'logout'];
/** Events counted as "admin actions" in the audit trail. */
const SEC_ADMIN_ACTIONS = ['faculty_2fa_reset', 'password_reset_issued', 'password_reset_required', 'account_unlocked', 'session_revoked', 'sessions_revoked_all', 'faculty_status_changed', 'admin_security_access'];

function sec_ttl(): int
{
    return (me()['role'] ?? '') === 'admin' ? SEC_TTL_ADMIN : SEC_TTL_FACULTY;
}
function sec_verified(): bool
{
    $t = (int) ($_SESSION['sec_verified_at'] ?? 0);
    return $t > 0 && time() - $t >= 0 && time() - $t <= sec_ttl();
}
function sec_seconds_left(): int
{
    return max(0, sec_ttl() - (time() - (int) ($_SESSION['sec_verified_at'] ?? 0)));
}
function sec_forget(): void
{
    unset($_SESSION['sec_verified_at']);
}
/** Write an audit record with an explicit target and result. Never pass secrets in $meta. */
function audit(string $action, ?int $target = null, string $result = 'ok', string $meta = '', ?int $actor = null): void
{
    try {
        q('INSERT INTO activity_logs(user_id,action,description,ip_address,user_agent,target_user_id,result) VALUES(?,?,?,?,?,?,?)', [
            $actor ?? (me()['id'] ?? null), substr($action, 0, 80), mb_substr(preg_replace('/[\x00-\x1f]/', ' ', $meta), 0, 500),
            client_ip(), substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250), $target, $result === 'failed' ? 'failed' : 'ok',
        ]);
    } catch (Throwable $t) {
        error_log('[ccis] audit failed (run migration_005): ' . $t->getMessage());
        log_activity($action, $meta, $actor);
    }
}
/** "Chrome on Windows" style label. Deliberately coarse: no version numbers or fingerprinting. */
function ua_label(?string $ua): string
{
    $ua = (string) $ua;
    $b = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/OPR\/|Opera/', $ua) ? 'Opera' : (preg_match('/Firefox\//', $ua) ? 'Firefox' : (preg_match('/Chrome\//', $ua) ? 'Chrome' : (preg_match('/Safari\//', $ua) ? 'Safari' : ''))));
    $o = preg_match('/Windows/', $ua) ? 'Windows' : (preg_match('/Android/', $ua) ? 'Android' : (preg_match('/iPhone|iPad|iOS/', $ua) ? 'iOS' : (preg_match('/Mac OS X|Macintosh/', $ua) ? 'macOS' : (preg_match('/Linux|X11/', $ua) ? 'Linux' : ''))));
    return $b || $o ? trim($b . ($b && $o ? ' on ' : '') . $o) : 'Unknown device';
}

/* ---------------- Session registry ---------------- */
function sess_key_hash(): ?string
{
    return !empty($_SESSION['sk']) ? hash('sha256', (string) $_SESSION['sk']) : null;
}
/** Called whenever an authenticated session is established (and lazily for sessions that pre-date this feature). */
function register_session(int $uid): void
{
    try {
        $_SESSION['sk'] = bin2hex(random_bytes(32));
        q('INSERT INTO user_sessions(user_id,key_hash,ip_address,user_agent) VALUES(?,?,?,?)', [$uid, sess_key_hash(), client_ip(), substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250)]);
    } catch (Throwable $t) {
        error_log('[ccis] session registry unavailable (run migration_005): ' . $t->getMessage());
    }
}
/** Enforce revocation. Returns false when this session was signed out remotely. Fails open if the table is missing. */
function session_still_valid(int $uid): bool
{
    try {
        $h = sess_key_hash();
        if (!$h) {
            register_session($uid);
            return true;
        }
        $r = q('SELECT id,user_id,revoked_at,last_seen<NOW()-INTERVAL 60 SECOND stale FROM user_sessions WHERE key_hash=?', [$h])->fetch();
        if (!$r) {
            register_session($uid); // row was purged: treat as a fresh registration
            return true;
        }
        if ((int) $r['user_id'] !== $uid || $r['revoked_at'] !== null) {
            return false;
        }
        if ($r['stale']) {
            q('UPDATE user_sessions SET last_seen=NOW(),ip_address=? WHERE id=?', [client_ip(), $r['id']]);
        }
    } catch (Throwable $t) {
        error_log('[ccis] session check skipped: ' . $t->getMessage());
    }
    return true;
}
/** Revoke a user's sessions (optionally keeping the current one). Returns how many were revoked. */
function revoke_sessions(int $uid, ?string $exceptHash, string $reason, ?int $by = null, ?int $onlyId = null): int
{
    try {
        $sql = 'UPDATE user_sessions SET revoked_at=NOW(),revoked_by=?,revoke_reason=? WHERE user_id=? AND revoked_at IS NULL';
        $a = [$by, $reason, $uid];
        if ($exceptHash) {
            $sql .= ' AND key_hash<>?';
            $a[] = $exceptHash;
        }
        if ($onlyId) {
            $sql .= ' AND id=?';
            $a[] = $onlyId;
        }
        return q($sql, $a)->rowCount();
    } catch (Throwable $t) {
        error_log('[ccis] revoke_sessions failed: ' . $t->getMessage());
        return 0;
    }
}
/** Sessions seen within the normal inactivity window. */
function active_sessions(int $uid): array
{
    try {
        return q('SELECT id,key_hash,ip_address,user_agent,created_at,last_seen FROM user_sessions WHERE user_id=? AND revoked_at IS NULL AND last_seen>NOW()-INTERVAL 30 MINUTE ORDER BY last_seen DESC', [$uid])->fetchAll();
    } catch (Throwable $t) {
        return [];
    }
}
/** Temporary throttle only (never a permanent lock): clears the sign-in and 2FA counters for an account. */
function clear_login_throttle(array $user): void
{
    foreach (array_unique([mb_strtolower((string) $user['username']), mb_strtolower((string) $user['email'])]) as $i) {
        q('DELETE FROM login_attempts WHERE ident_hash=?', [hash('sha256', $i)]);
    }
    q('DELETE FROM login_attempts WHERE ident_hash=?', [twofa_throttle_ident((int) $user['id'])]);
}
function is_throttled_account(array $user): bool
{
    $ids = [hash('sha256', mb_strtolower((string) $user['username'])), hash('sha256', mb_strtolower((string) $user['email'])), twofa_throttle_ident((int) $user['id'])];
    $in = implode(',', array_fill(0, count($ids), '?'));
    try {
        return (int) q("SELECT MAX(c) FROM (SELECT COUNT(*) c FROM login_attempts WHERE ident_hash IN ($in) AND created_at>NOW()-INTERVAL 15 MINUTE GROUP BY ident_hash) x", $ids)->fetchColumn() >= 5;
    } catch (Throwable $t) {
        return false;
    }
}

/* ---------------- Step-up gate ---------------- */
function safe_next(?string $p): string
{
    $p = (string) $p;
    return preg_match('#^/(admin|faculty)/[a-z0-9_\-]+\.php(\?[a-zA-Z0-9_=&%\-]*)?$#', $p) ? $p : '';
}
/**
 * Stop the request unless the user confirmed their password recently. Handles the verification POST itself.
 * Nothing sensitive is rendered or queried before this returns. $self = path used as the form target.
 */
function sec_gate(string $self): void
{
    $u = me();
    header('Cache-Control: no-store, max-age=0');
    header('Pragma: no-cache');
    if (sec_verified()) {
        return;
    }
    $uid = (int) $u['id'];
    $err = '';
    $next = safe_next($_GET['next'] ?? ($_POST['next'] ?? ''));
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'reauth') {
        csrf_check();
        $fails = (int) q("SELECT COUNT(*) FROM activity_logs WHERE user_id=? AND action='security_reauth_failed' AND created_at>NOW()-INTERVAL 15 MINUTE", [$uid])->fetchColumn();
        $hash = (string) q('SELECT password FROM users WHERE id=?', [$uid])->fetchColumn();
        if ($fails >= SEC_MAX_FAILS) {
            $err = 'Too many incorrect attempts. Please wait 15 minutes and try again.';
            password_verify('x', $hash); // keep timing uniform
        } elseif (password_verify((string) ($_POST['password'] ?? ''), $hash)) {
            session_regenerate_id(true);
            $_SESSION['sec_verified_at'] = time();
            audit($u['role'] === 'admin' ? 'admin_security_access' : 'security_reauth_ok', $uid, 'ok', 'window ' . sec_ttl() . 's');
            go($next !== '' ? $next : $self);
        } else {
            audit('security_reauth_failed', $uid, 'failed', 'attempt ' . ($fails + 1));
            if ($fails + 1 >= SEC_MAX_FAILS) {
                audit('security_reauth_throttled', $uid, 'failed', 'paused 15 min');
                notify($uid, 'Repeated failed identity checks', 'Several incorrect passwords were entered in your Security Center. If this was not you, change your password and contact the CCIS administrator.', 'security', $self);
            }
            $err = 'Incorrect password. Please try again.';
        }
    }
    $adm = $u['role'] === 'admin';
    head($adm ? 'Confirm your identity' : 'Verify your identity');
    echo '<div class="reauth"><section class="card reauth-card" aria-labelledby="rh"><div class="reauth-ic">' . ico('shield-halved') . '</div>' .
        '<h1 id="rh">' . ($adm ? 'Confirm Your Identity' : 'Verify Your Identity') . '</h1>' .
        '<p>' . ($adm ? 'For security, enter your administrator password to continue.' : 'For your security, please confirm your password before accessing sensitive account information.') . '</p>' .
        ($err ? '<div class="alert alert-danger py-2 small" role="alert">' . e($err) . '</div>' : '') .
        '<form method="post" action="' . e(BASE . $self . ($next !== '' ? '?next=' . rawurlencode($next) : '')) . '" autocomplete="off">' . csrf_field() . '<input type="hidden" name="do" value="reauth">' .
        '<label class="form-label small fw-semibold" for="rp">Password</label><div class="pw-wrap mb-3"><input class="form-control" id="rp" type="password" name="password" autocomplete="current-password" required autofocus' . ($err ? ' aria-invalid="true"' : '') . '></div>' .
        '<button class="btn btn-success w-100">' . ($adm ? 'Continue' : 'Verify Identity') . '</button></form>' .
        '<div class="small mt-3"><a href="' . BASE . '/auth/forgot.php">Forgot password?</a></div>' .
        '<p class="small text-muted mt-3 mb-0">' . ico('clock', 'me-1') . 'Access stays open for ' . (int) (sec_ttl() / 60) . ' minutes, then asks again.</p></section></div>';
    foot();
    exit();
}
/** For POST actions elsewhere (e.g. admin/faculty.php): bounce to the gate when the verification window has lapsed. */
function sec_require_recent(string $gatePath, string $returnTo): void
{
    if (!sec_verified()) {
        flash('Please confirm your password to continue with this sensitive action.', 'warning');
        go($gatePath . '?next=' . rawurlencode($returnTo));
    }
}

/**
 * Change the signed-in user's password. Shared by auth/change-password.php and the Security Center.
 * Returns an error message, or null on success. Passwords are never logged or stored in plain text.
 * On success: other sessions and remembered devices are signed out, the verification window closes,
 * the event is audited and the user gets a security notification.
 */
function change_own_password(string $current, string $new, string $confirm): ?string
{
    $u = me();
    $uid = (int) $u['id'];
    $hash = (string) q('SELECT password FROM users WHERE id=?', [$uid])->fetchColumn();
    if (!password_verify($current, $hash)) {
        audit('security_reauth_failed', $uid, 'failed', 'password change: wrong current password');
        return 'Your current password is incorrect.';
    }
    if ($new !== $confirm) {
        return 'New passwords do not match.';
    }
    if ($new === $current) {
        return 'Choose a password different from the current one.';
    }
    if ($e = password_error($new)) {
        return $e;
    }
    q('UPDATE users SET password=?,must_change_password=0 WHERE id=?', [password_hash($new, PASSWORD_DEFAULT), $uid]);
    q('DELETE FROM remember_tokens WHERE user_id=?', [$uid]);
    $n = revoke_sessions($uid, sess_key_hash(), 'password_change', $uid);
    session_regenerate_id(true);
    sec_forget();
    audit('password_changed', $uid, 'ok', $n . ' other session(s) signed out');
    notify($uid, 'Your password was changed', 'Your CCIS Connect password was changed on ' . date('F j, Y \a\t g:i A') . '. If this was not you, contact the CCIS system administrator.', 'security', $u['role'] === 'admin' ? '/admin/security.php' : '/faculty/security.php');
    return null;
}
