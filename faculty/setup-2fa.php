<?php require '../inc/bootstrap.php';
// First-time Google Authenticator enrollment. Reachable only with a password-verified "pending" session.
$u = require_2fa_pending();
$uid = (int) $u['id'];
if (totp_is_enabled($uid)) {
    go('/auth/verify-2fa.php'); // already enrolled: normal verification instead
}
$err = '';
try {
    twofa_master_key(); // fail closed (with a clear admin hint in the log) if the encryption key is not configured
    $secret = totp_secret_for_enrollment($uid);
} catch (Throwable $t) {
    error_log('[ccis] 2FA setup unavailable: ' . $t->getMessage());
    twofa_page_head('Secure your account');
    echo '<h3>Setup unavailable</h3><div class="err" role="alert">Two-factor setup is temporarily unavailable. Please contact the CCIS administrator.</div><p class="tf-alt"><a href="' . BASE . '/auth/login.php">Back to login</a></p>';
    twofa_page_foot();
    exit();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf(), (string) ($_POST['csrf'] ?? ''))) {
        $err = 'Your form expired. Please try again.';
    } elseif (twofa_throttled($uid)) {
        $err = 'Too many incorrect codes. Please wait 15 minutes and try again.';
    } elseif (verify_totp_code($uid, (string) ($_POST['code'] ?? ''))) {
        // Only now — after a real code from the user's phone was accepted — is 2FA switched on.
        $codes = [];
        $db = db();
        $db->beginTransaction();
        try {
            enable_totp($uid);
            $codes = generate_backup_codes($uid);
            $db->commit();
        } catch (Throwable $t) {
            $db->rollBack();
            error_log('[ccis] 2FA enable failed: ' . $t->getMessage());
            abort(500);
        }
        complete_2fa_login($uid);
        log_activity('faculty_2fa_setup', 'Google Authenticator enabled', $uid);
        notify($uid, 'Two-factor authentication enabled', 'Google Authenticator now protects your account.', 'security', '/faculty/security.php');
        twofa_page_head('Backup codes');
        twofa_render_backup_codes($codes, BASE . home_for('faculty'));
        twofa_page_foot();
        exit();
    } else {
        if (twofa_register_failure($uid) === 0) {
            go('/auth/login.php?locked=1');
        }
        $err = 'That code is not correct. Make sure your phone clock is automatic, then enter the current code.';
    }
}
$uri = create_totp_provisioning_uri($secret, $u['email']);
twofa_page_head('Secure your account');
?>
<h3>Secure your CCIS account</h3>
<p class="sub">Set up Google Authenticator to protect your CCIS Connect account.</p>
<ol class="tf-steps">
<li>Open <b>Google Authenticator</b> (or any TOTP app) on your phone.</li>
<li>In the app choose <b>Add account → Scan a QR code</b> and scan the code below. It will appear as <b>CCIS Connect</b>.</li>
<li>Enter the 6-digit code the app shows, then press <b>Verify and Continue</b>.</li></ol>
<div class="tf-qr"><img src="<?= e(totp_qr_data_uri($uri)) ?>" alt="QR code for Google Authenticator" width="220" height="220"></div>
<details><summary>Can't scan? Enter the key manually</summary>Account: <?= e($u['email']) ?> · Type: time-based<span class="tf-key"><?= e(trim(chunk_split($secret, 4, ' '))) ?></span></details>
<?php if ($err) {
    echo '<div class="err" role="alert"><i class="fa fa-circle-exclamation" aria-hidden="true"></i> ' . e($err) . '</div>';
} ?>
<form method="post" id="tf" autocomplete="off" novalidate><?= csrf_field() ?>
<label class="fld tf-code"><i class="fa fa-mobile-screen" aria-hidden="true"></i><input name="code" placeholder="123456" aria-label="6-digit code from Google Authenticator" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required></label>
<button class="go" id="go"><span><i class="fa fa-shield-halved" aria-hidden="true"></i> Verify and Continue</span></button></form>
<p class="tf-alt"><a href="<?= BASE ?>/auth/logout.php?t=<?= e(csrf()) ?>">Cancel and sign out</a></p>
<script>
document.getElementById('tf').addEventListener('submit', function (e) {
    var i = this.querySelector('input[name=code]');
    if (!i.value.trim()) { e.preventDefault(); i.closest('.fld').style.borderColor = '#ff6b78'; return; }
    document.getElementById('go').disabled = true;
});
</script>
<?php twofa_page_foot();
