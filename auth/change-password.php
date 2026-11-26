<?php require '../inc/bootstrap.php';
$u = require_login();
$err = '';
$forced = (bool) q('SELECT must_change_password FROM users WHERE id=?', [$u['id']])->fetchColumn();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $err = change_own_password((string) ($_POST['current'] ?? ''), (string) ($_POST['new'] ?? ''), (string) ($_POST['confirm'] ?? ''));
    if ($err === null) {
        flash('Password updated.');
        go($u['role'] === 'admin' ? '/admin/dashboard.php' : '/feed.php');
    }
}
head('Change password');
$f = fn($n, $l, $a) => '<div class="mb-3"><label class="form-label" for="' .
    $n .
    '">' .
    $l .
    '</label><input class="form-control" type="password" id="' .
    $n .
    '" name="' .
    $n .
    '" autocomplete="' .
    $a .
    '"' . ($n === 'new' ? ' data-pw-new data-pw-confirm="#confirm"' : '') . ' required></div>';
?>
<div class="card p-4 col-md-6 col-xl-4 mx-auto"><h1 class="h4">Change password</h1>
<?php
if ($forced) {
    echo '<p class="text-muted small">For your security, please replace the temporary password before continuing.</p>';
}
if ($err) {
    echo '<div class="alert alert-danger" role="alert">' . e($err) . '</div>';
}
?>
<form method="post"><?= csrf_field() .
    $f('current', 'Current password', 'current-password') .
    $f('new', 'New password', 'new-password') .
    $f('confirm', 'Confirm new password', 'new-password') ?>
<p class="small text-muted">Use at least 8 characters with a number and a special character. No spaces.</p><button class="btn btn-success w-100">Update password</button></form></div>
<?php foot();
