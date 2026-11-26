<?php require 'inc/bootstrap.php';
$u = require_login();
$adm = $u['role'] === 'admin';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$adm) {
        abort(403);
    }
    $act = (string) ($_POST['act'] ?? 'create');
    if ($act === 'create') {
        $t = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 150);
        $c = trim((string) ($_POST['content'] ?? ''));
        $pr = in_array($_POST['priority'] ?? '', ['normal', 'important', 'urgent'], true) ? $_POST['priority'] : 'normal';
        if ($t === '' || $c === '' || mb_strlen($c) > 5000) {
            flash('Title and message are required (message up to 5000 characters).', 'danger');
        } else {
            create_announcement($u['id'], $t, $c, $pr);
            flash('Announcement published to all active faculty.');
        }
    } elseif ($act === 'delete') {
        q("UPDATE posts SET status='deleted',moderated_by=?,moderated_at=NOW() WHERE id=? AND post_type='announcement'", [$u['id'], (int) ($_POST['id'] ?? 0)]);
        log_activity('announcement_deleted', 'Post ' . (int) ($_POST['id'] ?? 0));
        flash('Announcement removed. You can restore it under Moderation.');
    }
    go('/announcements.php');
}
$pr = in_array($_GET['p'] ?? '', ['urgent', 'important', 'normal'], true) ? $_GET['p'] : '';
$rows = q("SELECT p.id,p.content,p.created_at,p.image_path,p.link_url,u.first_name,u.last_name,a.title,COALESCE(a.priority,'normal') pr FROM posts p JOIN users u ON u.id=p.user_id LEFT JOIN announcements a ON a.id=p.announcement_id WHERE p.post_type='announcement' AND p.status='visible'" . ($pr ? " AND COALESCE(a.priority,'normal')=" . db()->quote($pr) : '') . " ORDER BY FIELD(COALESCE(a.priority,'normal'),'urgent','important','normal'),p.id DESC LIMIT 60")->fetchAll();
head('Announcements');
echo page_header('Announcements', 'Official updates from CCIS administration.', $adm ? '<button class="btn btn-success btn-sm" data-bs-toggle="collapse" data-bs-target="#newann" aria-controls="newann">' . ico('plus') . ' New announcement</button>' : '');
?>
<div class="lay"><div>
<?php if ($adm) { ?>
<section class="card p-3 mb-3 collapse" id="newann"><form method="post" class="row g-2"><?= csrf_field() ?><input type="hidden" name="act" value="create">
<div class="col-sm-8"><label class="small" for="at">Title</label><input id="at" name="title" class="form-control" maxlength="150" required></div>
<div class="col-sm-4"><label class="small" for="ap">Priority</label><select id="ap" name="priority" class="form-select"><option value="normal">Normal</option><option value="important">Important</option><option value="urgent">Urgent</option></select></div>
<div class="col-12"><label class="small" for="ac">Message</label><textarea id="ac" name="content" rows="4" class="form-control" maxlength="5000" required></textarea></div>
<div class="col-12"><button class="btn btn-success btn-sm">Publish announcement</button> <small class="text-muted">All active faculty are notified.</small></div></form></section>
<?php } ?>
<nav class="tabs" aria-label="Priority"><?php foreach (['' => 'All', 'urgent' => 'Urgent', 'important' => 'Important', 'normal' => 'Normal'] as $k => $l) { echo '<a href="?' . ($k ? 'p=' . $k : '') . '" class="' . ($pr === $k ? 'on' : '') . '">' . $l . '</a>'; } ?></nav>
<?php
foreach ($rows as $a) {
    $title = $a['title'] ?: mb_strimwidth(strtok($a['content'], "\n"), 0, 80, '…');
    $body = $a['title'] && strncmp($a['content'], $a['title'] . "\n\n", strlen($a['title']) + 2) === 0 ? substr($a['content'], strlen($a['title']) + 2) : $a['content'];
    echo '<article class="post ann pr-' . e($a['pr']) . '" id="a' . $a['id'] . '"><div class="ann-tag">' . ico('bullhorn') . ' OFFICIAL CCIS ANNOUNCEMENT ' . priority_badge($a['pr']) . '</div><h2 class="h6 mb-1">' . e($title) . '</h2><div class="pc mt-0">' . render_text(mb_strimwidth($body, 0, 400, '…')) . '</div>' .
        ($a['link_url'] ? link_card($a['link_url']) : '') .
        '<div class="d-flex flex-wrap align-items-center gap-2 pb-2"><small class="text-muted">' . ico('shield-halved') . ' ' . e($a['first_name'] . ' ' . $a['last_name']) . ' · ' . date('F j, Y', strtotime($a['created_at'])) . '</small><span class="ms-auto d-flex gap-1"><a class="btn btn-sm btn-outline-success" href="' . BASE . '/feed.php?post=' . $a['id'] . '">View Details</a>' .
        ($adm ? '<form method="post" class="d-inline" data-noload data-confirm="Remove this announcement from the feed?" data-ok-label="Remove">' . csrf_field() . '<input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="' . $a['id'] . '"><button class="btn btn-sm btn-outline-danger" aria-label="Remove announcement">' . ico('trash') . '</button></form>' : '') . '</span></div></article>';
}
if (!$rows) {
    echo empty_card('bullhorn', 'No announcements', $adm ? 'Publish an official announcement for CCIS faculty.' : 'Official CCIS announcements will appear here.');
}
?>
</div><?= rail(['events', 'discussions']) ?></div>
<?php foot();
