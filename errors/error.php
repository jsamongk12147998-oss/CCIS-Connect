<?php require '../inc/bootstrap.php';
$c = (int) ($_GET['code'] ?? 404);
abort(in_array($c, [403, 404, 500], true) ? $c : 404);
