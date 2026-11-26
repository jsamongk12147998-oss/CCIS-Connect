<?php require '../inc/bootstrap.php';
// Second step of a FACULTY login. Reachable only with a password-verified "pending" session.
$u = require_2fa_pending();
$uid = (int) $u['id'];
if (!totp_is_enabled($uid)) {
    go('/faculty/setup-2fa.php'); // not enrolled yet (first login, or admin reset)
}
$backup = ($_GET['mode'] ?? ($_POST['mode'] ?? '')) === 'backup';
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf(), (string) ($_POST['csrf'] ?? ''))) {
        $err = 'Your form expired. Please try again.';
    } elseif (twofa_throttled($uid)) {
        $err = 'Too many incorrect codes. Please wait 15 minutes and try again.';
    } else {
        $code = (string) ($_POST['code'] ?? '');
        $ok = $backup ? verify_backup_code($uid, $code) : verify_totp_code($uid, $code);
        if ($ok) {
            complete_2fa_login($uid); // new session id, auth_2fa flag, pending state wiped
            if ($backup) {
                $left = backup_codes_remaining($uid);
                log_activity('faculty_2fa_backup_used', $left . ' backup code(s) left', $uid);
                notify(
                    $uid,
                    'Backup code used',
                    'A backup code was used to sign in. ' .
                        $left .
                        ' unused code(s) remain. If this was not you, contact the administrator.',
                    'security',
                    '/faculty/security.php',
                );
                if ($left <= 2) {
                    flash(
                        $left === 0
                            ? 'You have used your last backup code. Generate new ones under Security.'
                            : "Only $left backup code(s) left. Generate new ones under Security.",
                        'warning',
                    );
                }
            } else {
                log_activity('faculty_2fa_verified', '', $uid);
            }
            go(home_for('faculty'));
        }
        if (twofa_register_failure($uid) === 0) {
            go('/auth/login.php?locked=1');
        }
        $err = $backup ? 'That backup code is not valid or was already used.' : 'That code is not correct. Check the current code in Google Authenticator and try again.';
    }
}
twofa_page_head('Two-factor authentication');
?>
<h3><?= $backup ? 'Use a backup code' : 'Two-Factor Authentication' ?></h3>
<p class="sub"><?= $backup
    ? 'Enter one of the backup codes you saved when you set up two-factor authentication. Each code works once.'
    : 'Enter the 6-digit code from your Google Authenticator app.' ?></p>
<?php if ($err) {
    echo '<div class="err" role="alert"><i class="fa fa-circle-exclamation" aria-hidden="true"></i> ' . e($err) . '</div>';
} ?>
<form method="post" id="tf" autocomplete="off" novalidate><?= csrf_field() ?>
<?php if ($backup) { ?>
<input type="hidden" name="mode" value="backup">
<label class="fld"><i class="fa fa-key" aria-hidden="true"></i><input name="code" placeholder="XXXXX-XXXXX" aria-label="Backup code" maxlength="12" autocapitalize="characters" spellcheck="false" autocomplete="off" required autofocus></label>
<?php } else { ?>
<label class="fld tf-code"><i class="fa fa-mobile-screen" aria-hidden="true"></i><input name="code" placeholder="123456" aria-label="6-digit code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required autofocus></label>
<?php } ?>
<button class="go" id="go"><span><i class="fa fa-shield-halved" aria-hidden="true"></i> Verify</span></button></form>
<p class="tf-alt"><?= $backup
    ? '<a href="verify-2fa.php">Use Google Authenticator instead</a>'
    : '<a href="verify-2fa.php?mode=backup">Use a backup code</a>' ?> &nbsp;·&nbsp; <a href="login.php">Back to login</a></p>
<script>
document.getElementById('tf').addEventListener('submit', function (e) {
    var i = this.querySelector('input[name=code]');
    if (!i.value.trim()) { e.preventDefault(); i.closest('.fld').style.borderColor = '#ff6b78'; return; }
    var b = document.getElementById('go'); b.disabled = true;
});
</script>
<?php twofa_page_foot();
