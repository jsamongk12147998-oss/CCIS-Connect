<?php require 'inc/bootstrap.php';
require_once 'inc/social.php';
$me = require_login();
$mid = $me['id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int) ($_POST['id'] ?? 0);
    $act = $_POST['act'] ?? '';
    $back = preg_match('#^/[A-Za-z0-9._?=&/-]*$#', (string) ($_POST['back'] ?? ''))
        ? $_POST['back']
        : '/directory.php';
    if (!in_array($act, ['connect', 'accept', 'reject', 'remove'], true) || $id < 1) {
        flash('That action is not available.', 'danger');
    } else {
        // Identity is the session user; $id is only ever a target user (connect) or a request row that the helper re-checks against $mid.
        [$ok, $msg] = $act === 'connect' ? conn_request($mid, $id) : ($act === 'remove' ? conn_end($mid, $id) : conn_respond($mid, $id, $act === 'accept'));
        flash($msg, $ok ? 'success' : 'warning');
    }
    go($back);
}
// GET: the network views now live in the Faculty Directory.
$t = $_GET['tab'] ?? '';
go('/directory.php' . (['invites' => '?view=invites', 'connections' => '?view=connections'][$t] ?? ''));
