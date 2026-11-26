<?php require '../inc/bootstrap.php';
$A = BASE . '/assets';
$tok = (string) ($_GET['token'] ?? ($_POST['token'] ?? ''));
$r = preg_match('/^[a-f0-9]{64}$/', $tok)
    ? q(
        'SELECT * FROM password_resets WHERE token_hash=? AND used_at IS NULL AND expires_at>NOW()',
        [hash('sha256', $tok)],
    )->fetch()
    : false;
$err = '';
$ok = false;
if ($r && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $p = (string) ($_POST['password'] ?? '');
    if (!hash_equals(csrf(), (string) ($_POST['csrf'] ?? ''))) {
        $err = 'Your form expired. Please try again.';
    } elseif ($p !== (string) ($_POST['confirm'] ?? '')) {
        $err = 'Passwords do not match.';
    } elseif ($e = password_error($p)) {
        $err = $e;
    } else {
        $db = db();
        $db->beginTransaction();
        $used = q('UPDATE password_resets SET used_at=NOW() WHERE id=? AND used_at IS NULL', [
            $r['id'],
        ])->rowCount(); // atomic one-time use
        if ($used) {
            q('UPDATE users SET password=?,must_change_password=0 WHERE id=?', [
                password_hash($p, PASSWORD_DEFAULT),
                $r['user_id'],
            ]);
            q('DELETE FROM remember_tokens WHERE user_id=?', [$r['user_id']]); // sign out other devices
        }
        $db->commit();
        if ($used) {
            log_activity('password_reset_completed', '', $r['user_id']);
            notify(
                $r['user_id'],
                'Password changed',
                'Your password was reset. If this was not you, contact the administrator.',
                'security',
            );
            $ok = true;
        } else {
            $r = false;
        }
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Reset password - CCIS Connect</title><link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;600&display=swap" rel="stylesheet"><link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet"><link href="<?= $A ?>/css/login.css" rel="stylesheet"></head>
<body><div class="bg"></div><main class="stage" style="justify-content:center"><section class="glass"><h3>Reset password</h3>
<?php if ($ok) {
    echo '<p class="sub" role="status">Your password was updated. You can now sign in.</p>';
} elseif (!$r) {
    echo '<p class="sub" role="alert">This reset link is invalid or has expired. Please request a new one.</p>';
} else {
    if ($err) {
        echo '<div class="err" role="alert">' . e($err) . '</div>';
    } ?>
<p class="sub">Choose a new password: 8+ characters with a number and a special character, no spaces.</p>
<form method="post"><?= csrf_field() ?><input type="hidden" name="token" value="<?= e($tok) ?>">
<label class="fld"><i class="fa fa-lock" aria-hidden="true"></i><input type="password" name="password" id="pw" placeholder="New password" aria-label="New password" autocomplete="new-password" data-pw-new data-pw-confirm="#pw2" required></label>
<label class="fld"><i class="fa fa-lock" aria-hidden="true"></i><input type="password" name="confirm" id="pw2" placeholder="Confirm password" aria-label="Confirm password" autocomplete="new-password" required></label>
<button class="go"><span>Update password</span></button></form><?php
} ?>
<div class="foot"><a href="login.php" style="color:#3ddc97">Back to login</a></div></section></main><script src="<?= $A ?>/js/validate.js?v=4"></script></body></html>
