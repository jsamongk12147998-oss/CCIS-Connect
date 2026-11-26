<?php require '../inc/bootstrap.php';
require __DIR__ . '/forgot-lib.php';
$A = BASE . '/assets';
$done = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals(csrf(), (string) ($_POST['csrf'] ?? ''))) {
    $id = mb_substr(trim((string) ($_POST['login'] ?? '')), 0, 120);
    $u =
        $id !== ''
            ? q(
                "SELECT id,email,first_name FROM users WHERE (username=? OR email=?) AND status='active'",
                [$id, $id],
            )->fetch()
            : false;
    // max 3 requests/hour per account; the visitor sees the same message regardless of outcome.
    if (
        $u &&
        q(
            'SELECT COUNT(*) FROM password_resets WHERE user_id=? AND created_at>NOW()-INTERVAL 1 HOUR',
            [$u['id']],
        )->fetchColumn() < 3
    ) {
        $link = issue_reset_link($u['id']);
        log_activity('password_reset_requested', 'Reset link issued', $u['id']);
        $sent = send_mail(
            $u['email'],
            'CCIS Connect password reset',
            "Hello {$u['first_name']},\n\nUse this one-time link within 60 minutes to set a new password:\n$link\n\nAfter resetting it you will still confirm with Google Authenticator when you sign in. If you did not request this, ignore this email.",
            $u['first_name'],
        );
        if (!$sent && is_local()) {
            error_log('[ccis] DEV password reset link: ' . $link);
        } // local development only
    }
    $done = true;
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Forgot password - CCIS Connect</title><link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;600&display=swap" rel="stylesheet"><link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet"><link href="<?= $A ?>/css/login.css" rel="stylesheet"></head>
<body><div class="bg"></div><main class="stage" style="justify-content:center"><section class="glass"><h3>Forgot password?</h3>
<?php if ($done) {
    echo '<p class="sub" role="status">If an active account matches, a reset link has been sent to its email, or your CCIS administrator can issue one. The link works once and expires in 60 minutes.</p>';
} else {
     ?>
<p class="sub">Enter your username or email.</p><form method="post"><?= csrf_field() ?><label class="fld"><i class="fa-regular fa-user" aria-hidden="true"></i><input name="login" placeholder="Username or Email" aria-label="Username or email" required></label><button class="go"><span>Send request</span></button></form><?php
} ?>
<div class="foot"><a href="login.php" style="color:#3ddc97">Back to login</a></div></section></main></body></html>
