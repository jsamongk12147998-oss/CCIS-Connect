<?php require 'inc/bootstrap.php';
require_once 'inc/social.php';
$u = require_login();
$uid = $u['id'];
// Click-through: mark read, then open the linked page (internal paths only).
if (isset($_GET['go'])) {
    $n = q('SELECT id,link FROM notifications WHERE id=? AND user_id=?', [
        (int) $_GET['go'],
        $uid,
    ])->fetch();
    if ($n) {
        q('UPDATE notifications SET is_read=1 WHERE id=?', [$n['id']]);
        if ($n['link']) {
            go(safe_path($n['link'], '/notifications.php'));
        }
    }
    go('/notifications.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    q('UPDATE notifications SET is_read=1 WHERE user_id=?', [$uid]);
    flash('All notifications marked as read.');
    go('/notifications.php');
}
$per = 20;
$pg = max(1, (int) ($_GET['page'] ?? 1));
$f = (string) ($_GET['f'] ?? 'all');
$w = '';
$args = [$uid];
if ($f === 'unread') {
    $w = ' AND is_read=0';
} elseif (isset(NOTIF_CATS[$f])) {
    $w = ' AND type IN (' . implode(',', array_fill(0, count(NOTIF_CATS[$f]), '?')) . ')';
    $args = array_merge($args, NOTIF_CATS[$f]);
} else {
    $f = 'all';
}
$tot = (int) q("SELECT COUNT(*) FROM notifications WHERE user_id=?$w", $args)->fetchColumn();
$pages = max(1, (int) ceil($tot / $per));
$pg = min($pg, $pages);
$rows = q("SELECT * FROM notifications WHERE user_id=?$w ORDER BY id DESC LIMIT $per OFFSET " . ($pg - 1) * $per, $args)->fetchAll();
$unread = unread_count($uid);
head('Notifications');
echo page_header('Notifications', $unread ? $unread . ' unread' : 'You are all caught up.', '<form method="post" class="d-inline" data-noload>' . csrf_field() . '<button class="btn btn-outline-success btn-sm"' . ($unread ? '' : ' disabled') . '>' . ico('check-double') . ' Mark all as read</button></form>');
$labels = ['all' => 'All', 'unread' => 'Unread', 'connections' => 'Connections', 'activity' => 'Activity', 'announcements' => 'Announcements', 'events' => 'Events', 'research' => 'Research', 'security' => 'Security', 'billing' => 'Billing'];
?>
<nav class="tabs" aria-label="Notification categories"><?php foreach ($labels as $k => $l) { echo '<a href="?f=' . $k . '" class="' . ($f === $k ? 'on' : '') . '">' . $l . ($k === 'unread' && $unread ? '<span class="n">' . $unread . '</span>' : '') . '</a>'; } ?></nav>
<section class="card">
<?php
foreach ($rows as $n) {
    echo '<div class="notif-item' . ($n['is_read'] ? '' : ' unread') . '"><span class="ni">' . ico(NOTIF_ICONS[$n['type']] ?? 'bell') . '</span><div style="min-width:0;flex:1"><a class="text-reset" href="?go=' . $n['id'] . '"><b>' . e($n['title']) . '</b></a><span>' . e($n['message']) . '</span><small>' . time_ago($n['created_at']) . '</small></div>' .
        ($n['is_read'] ? '' : '<span class="bdg ok align-self-start">New</span>') . '</div>';
}
if (!$rows) {
    echo empty_state('bell-slash', $f === 'all' ? 'No notifications yet' : 'Nothing here', $f === 'all' ? 'Connection requests, comments, announcements and event reminders will appear here.' : 'No notifications in this category.');
}
?></section>
<?php if ($pages > 1) {
    echo '<nav class="mt-3" aria-label="Pages"><ul class="pagination pagination-sm justify-content-center">';
    for ($i = 1; $i <= $pages; $i++) {
        echo '<li class="page-item' . ($i == $pg ? ' active' : '') . '"><a class="page-link" href="?f=' . e($f) . '&page=' . $i . '">' . $i . '</a></li>';
    }
    echo '</ul></nav>';
} ?>
<?php foot();
