<?php require '../inc/bootstrap.php';
function remember_cookie($v, $exp)
{
    setcookie('remember', $v, [
        'expires' => $exp,
        'path' => '/',
        'secure' => IS_HTTPS,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
function issue_remember($uid)
{
    $sel = bin2hex(random_bytes(8));
    $val = bin2hex(random_bytes(32));
    q(
        'INSERT INTO remember_tokens(user_id,selector,token_hash,expires_at) VALUES(?,?,?,DATE_ADD(NOW(),INTERVAL 30 DAY))',
        [$uid, $sel, hash('sha256', $val)],
    );
    remember_cookie("$sel:$val", time() + 2592000);
}
/** DB-backed throttle: 5 failures per account name / 20 per IP in 15 minutes. Survives cookie clearing. */
function login_blocked($h)
{
    try {
        return q(
            'SELECT COUNT(*) FROM login_attempts WHERE ident_hash=? AND created_at>NOW()-INTERVAL 15 MINUTE',
            [$h],
        )->fetchColumn() >= 5 ||
            q(
                'SELECT COUNT(*) FROM login_attempts WHERE ip_address=? AND created_at>NOW()-INTERVAL 15 MINUTE',
                [client_ip()],
            )->fetchColumn() >= 20;
    } catch (Throwable $x) {
        error_log('[ccis] login_attempts unavailable (run migration_001): ' . $x->getMessage());
        return false;
    }
}
function login_failed($h)
{
    try {
        q('INSERT INTO login_attempts(ident_hash,ip_address) VALUES(?,?)', [$h, client_ip()]);
        q('DELETE FROM login_attempts WHERE created_at<NOW()-INTERVAL 1 DAY');
    } catch (Throwable $x) {
    }
}
if (me()) {
    go(home_for(me()['role']));
}
// Remember-me: selector + hashed validator; token is rotated on every use.
// ADMIN ONLY. A persistent token must never stand in for the faculty second factor, so a token that belongs
// to a faculty account (e.g. issued before 2FA existed) is deleted and ignored: they log in with password + TOTP.
if (
    !empty($_COOKIE['remember']) &&
    is_string($_COOKIE['remember']) &&
    strpos($_COOKIE['remember'], ':')
) {
    try {
        [$sel, $val] = explode(':', $_COOKIE['remember'], 2);
        $t = q(
            "SELECT t.id tid,t.token_hash,u.* FROM remember_tokens t JOIN users u ON u.id=t.user_id WHERE t.selector=? AND t.expires_at>NOW() AND u.status='active'",
            [$sel],
        )->fetch();
        if ($t && hash_equals($t['token_hash'], hash('sha256', $val)) && $t['role'] === 'admin') {
            q('DELETE FROM remember_tokens WHERE id=?', [$t['tid']]);
            establish_session($t, false);
            issue_remember($t['id']);
            log_activity('login_remembered', $t['username'], $t['id']);
            go(home_for($t['role']));
        } else {
            if ($t && $t['role'] !== 'admin') {
                q('DELETE FROM remember_tokens WHERE id=?', [$t['tid']]);
            }
            remember_cookie('', time() - 3600);
        }
    } catch (Throwable $x) {
    };
}
$err = isset($_GET['timeout'])
    ? 'Your session has expired. Please login again.'
    : (isset($_GET['revoked'])
        ? 'This session was signed out for your security. Please sign in again.'
        : (isset($_GET['locked'])
        ? 'Too many incorrect verification codes. Please sign in again.'
        : ''));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $login = mb_substr(trim((string) ($_POST['login'] ?? '')), 0, 120);
    $ih = hash('sha256', mb_strtolower($login));
    if (!hash_equals(csrf(), (string) ($_POST['csrf'] ?? ''))) {
        $err = 'Your form expired. Please try again.';
    } elseif (login_blocked($ih)) {
        $err = 'Too many failed attempts. Please wait 15 minutes and try again.';
    } else {
        $u =
            $login !== ''
                ? q('SELECT * FROM users WHERE username=? OR email=?', [$login, $login])->fetch()
                : false;
        $dummy = password_hash('timing-equalizer', PASSWORD_DEFAULT);
        $ok =
            password_verify((string) ($_POST['password'] ?? ''), $u ? $u['password'] : $dummy) &&
            $u; // always hash-compare: no timing leak of valid usernames
        if (!$ok) {
            login_failed($ih);
            log_activity('login_failed', $login, $u['id'] ?? null);
            $err = 'Invalid username or password.';
        } elseif ($u['status'] !== 'active') {
            $err = 'Your account is currently inactive. Please contact the system administrator.';
        } else {
            if (password_needs_rehash($u['password'], PASSWORD_DEFAULT)) {
                q('UPDATE users SET password=? WHERE id=?', [
                    password_hash($_POST['password'], PASSWORD_DEFAULT),
                    $u['id'],
                ]);
            }
            try {
                q('DELETE FROM login_attempts WHERE ident_hash=?', [$ih]);
            } catch (Throwable $x) {
            } // table is created by migration_001
            // The role comes from the database row, never from the request.
            if ($u['role'] === 'admin') {
                establish_session($u, false); // admins: password only, no OTP
                if (!empty($_POST['remember'])) {
                    issue_remember($u['id']);
                }
                log_activity('admin_login', $u['username'], $u['id']);
                go(home_for('admin'));
            }
            // Faculty: password is only the FIRST factor. No authenticated session exists yet.
            start_2fa_pending_login($u);
            log_activity('faculty_password_verified', $u['username'], $u['id']);
            go(twofa_next_path((int) $u['id']));
        }
    }
}
$A = BASE . '/assets';
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Login - CCIS Connect</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet"><link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet"><link href="<?= $A ?>/css/login.css" rel="stylesheet"></head>
<body><div class="bg"></div>
<header class="top"><img src="<?= $A ?>/images/umak-logo.png" alt="UMak"><span>UNIVERSITY OF MAKATI</span><i></i><b>CCIS CONNECT</b></header>
<main class="stage">
<section class="brand"><img class="logo" src="<?= $A ?>/images/ccis-logo.png" alt="CCIS logo">
<h1>Welcome to<br><span>CCIS</span> <em>Connect</em></h1><div class="bar"></div>
<h2>Faculty Engagement, Management and Digital Water Billing System</h2>
<p>A centralized platform for CCIS faculty and administrators to stay connected, informed, and manage important office utilities — all in one place.</p>
<div class="tag"><strong>RISE.</strong> SHINE.<br>ANYWHERE.<small>#UMakProudHerons®</small></div></section>
<section class="glass"><h3>Login</h3><p class="sub">Access your CCIS Connect account</p>
<?php if ($err) {
    echo '<div class="err" role="alert"><i class="fa fa-circle-exclamation" aria-hidden="true"></i> ' .
        e($err) .
        '</div>';
} ?>
<form method="post" id="lf" novalidate><?= csrf_field() ?>
<label class="fld"><i class="fa-regular fa-user"></i><input name="login" placeholder="Username or Email" autocomplete="username" required></label>
<label class="fld"><i class="fa fa-lock"></i><input type="password" id="pw" name="password" placeholder="Password" autocomplete="current-password" required><button type="button" id="eye" aria-label="Show password"><i class="fa-regular fa-eye-slash"></i></button></label>
<div class="row"><label class="chk" title="Administrators only. Faculty always confirm with Google Authenticator."><input type="checkbox" name="remember" value="1"> Remember me</label><a href="forgot.php">Forgot password?</a></div>
<button class="go" id="go"><span><i class="fa fa-right-to-bracket"></i> Login</span></button></form>
<div class="div"><span>Only authorized personnel can access this system.</span></div>
<div class="foot"><i class="fa fa-shield-halved"></i> Secure &nbsp;|&nbsp; CCIS Connect</div></section></main>
<script src="<?= $A ?>/js/login.js"></script></body></html>
