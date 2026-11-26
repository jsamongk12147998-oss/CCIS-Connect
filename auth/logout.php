<?php require '../inc/bootstrap.php';
// Logout needs the CSRF token (?t= on the sidebar link, or csrf in a POST) so another site cannot force a sign-out.
$tok = (string) ($_POST['csrf'] ?? ($_GET['t'] ?? ''));
if ((me() || is_2fa_pending()) && !hash_equals(csrf(), $tok)) {
    go(me() ? home_for(me()['role']) : '/auth/login.php');
}
if ($u = me()) {
    log_activity('logout');
    if ($h = sess_key_hash()) {
        try {
            q("UPDATE user_sessions SET revoked_at=NOW(),revoke_reason='logout' WHERE key_hash=? AND revoked_at IS NULL", [$h]);
        } catch (Throwable $x) {
        }
    }
    try {
        q('DELETE FROM remember_tokens WHERE user_id=?', [$u['id']]);
    } catch (Throwable $x) {
    }
}
setcookie('remember', '', [
    'expires' => time() - 3600,
    'path' => '/',
    'secure' => IS_HTTPS,
    'httponly' => true,
    'samesite' => 'Lax',
]);
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $c = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => $c['path'],
        'secure' => $c['secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
session_destroy();
go('/auth/login.php');
