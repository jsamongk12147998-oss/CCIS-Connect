<?php require '../inc/bootstrap.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$u = require_login();
$uid = $u['id'];
$a = $_POST['action'] ?? ($_GET['action'] ?? 'list');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
} elseif ($a !== 'list') {
    abort(400);
}
$unread = fn() => unread_count($uid);
if ($a === 'read') {
    q('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?', [(int) ($_POST['id'] ?? 0), $uid]);
    echo json_encode(['unread' => $unread()]);
    exit();
}
if ($a === 'read_all') {
    q('UPDATE notifications SET is_read=1 WHERE user_id=? AND is_read=0', [$uid]);
    echo json_encode(['unread' => 0]);
    exit();
}
// Optional category filter (all | unread | one of NOTIF_CATS)
$cat = (string) ($_GET['cat'] ?? 'all');
$w = '';
$args = [$uid];
if ($cat === 'unread') {
    $w = ' AND is_read=0';
} elseif (isset(NOTIF_CATS[$cat])) {
    $types = NOTIF_CATS[$cat];
    $w = ' AND type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
    $args = array_merge($args, $types);
}
$rows = q("SELECT id,title,message,type,is_read,created_at FROM notifications WHERE user_id=?$w ORDER BY id DESC LIMIT 10", $args)->fetchAll();
foreach ($rows as &$r) {
    $r['ago'] = time_ago($r['created_at']);
    $r['href'] = BASE . '/notifications.php?go=' . $r['id'];
    unset($r['created_at']);
}
echo json_encode(['unread' => $unread(), 'items' => $rows]);
