<?php require '../inc/bootstrap.php';
$u = require_role('faculty');
$id = (int) $u['id'];
refresh_bills($id);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    q('UPDATE notifications SET is_read=1 WHERE user_id=?', [$id]);
    go('/faculty/dashboard.php');
}
send_event_reminders($id);
$row = q('SELECT * FROM users WHERE id=?', [$id])->fetch();
$n = fn($sql, $a = null) => (int) q($sql, $a ?? [$id])->fetchColumn();
$stats = [
    ['Posts', $n("SELECT COUNT(*) FROM posts WHERE user_id=? AND status='visible'"), 'pen', '', '/profile.php?tab=posts'],
    ['Connections', conn_count($id), 'user-group', 'blue', '/directory.php?view=connections'],
    ['Research', $n("SELECT COUNT(*) FROM research_members WHERE user_id=? AND status='member'"), 'flask', 'teal', '/profile.php?tab=research'],
    ['Events going', $n("SELECT COUNT(*) FROM event_attendees a JOIN events e ON e.id=a.event_id WHERE a.user_id=? AND a.status='going' AND e.starts_at>=NOW() AND e.status='published'"), 'calendar-check', 'warn', '/events.php?tab=mine'],
];
$week = [
    'Reactions received' => $n("SELECT COUNT(*) FROM post_reactions r JOIN posts p ON p.id=r.post_id WHERE p.user_id=? AND r.user_id<>? AND r.created_at>NOW()-INTERVAL 7 DAY", [$id, $id]),
    'Comments received' => $n("SELECT COUNT(*) FROM comments c JOIN posts p ON p.id=c.post_id WHERE p.user_id=? AND c.user_id<>? AND c.created_at>NOW()-INTERVAL 7 DAY AND c.status='visible'", [$id, $id]),
    'New connections' => $n("SELECT COUNT(*) FROM connections WHERE (requester_id=? OR addressee_id=?) AND status='accepted' AND updated_at>NOW()-INTERVAL 7 DAY", [$id, $id]),
    'Mentions' => $n('SELECT COUNT(*) FROM mentions WHERE user_id=? AND created_at>NOW()-INTERVAL 7 DAY'),
];
$bill = q("SELECT fb.*,wb.billing_period FROM faculty_bills fb JOIN water_bills wb ON wb.id=fb.water_bill_id WHERE fb.faculty_id=? ORDER BY (fb.balance>0) DESC,fb.due_date ASC LIMIT 1", [$id])->fetch();
$out = $n('SELECT COALESCE(SUM(balance),0) FROM faculty_bills WHERE faculty_id=?');
$feed = fetch_posts(0, 3, $id);
$nt = q('SELECT * FROM notifications WHERE user_id=? ORDER BY id DESC LIMIT 5', [$id])->fetchAll();
$unread = unread_count($id);
page_script('feed.js');
// "Needs your attention": only things that really need action, all counted from the database.
$inv = pending_invites($id);
$dueBills = $n("SELECT COUNT(*) FROM faculty_bills WHERE faculty_id=? AND balance>0");
$todayEv = $n("SELECT COUNT(*) FROM event_attendees a JOIN events e ON e.id=a.event_id WHERE a.user_id=? AND a.status='going' AND DATE(e.starts_at)=CURDATE() AND e.status='published'");
$attn = array_filter([
    $inv ? [$inv . ' connection request' . ($inv > 1 ? 's' : ''), 'user-clock', '/directory.php?view=invites', 'Review'] : null,
    $unread ? [$unread . ' unread notification' . ($unread > 1 ? 's' : ''), 'bell', '/notifications.php?tab=unread', 'Open'] : null,
    $dueBills ? [$dueBills . ' bill' . ($dueBills > 1 ? 's' : '') . ' with a balance (' . peso($out) . ')', 'peso-sign', '/faculty/billing.php', 'View bill'] : null,
    $todayEv ? [$todayEv . ' event' . ($todayEv > 1 ? 's' : '') . ' today', 'calendar-check', '/events.php', 'Open'] : null,
]);
head('My dashboard');
?>
<section class="card welcome" aria-label="Welcome">
<?= avatar($row, 'av-md') ?><div style="min-width:0"><div class="tagline">Connect. Collaborate. Grow.</div><h1><?= e(greeting()) ?>, <?= e($row['first_name']) ?></h1><p>Here's what's happening in CCIS today.</p></div>
<div class="ms-auto d-flex gap-2 flex-wrap"><a class="btn btn-light btn-sm" href="<?= BASE ?>/feed.php?compose=1"><?= ico('plus') ?> Create post</a><a class="btn btn-outline-light btn-sm" href="<?= BASE ?>/profile.php"><?= ico('id-card') ?> My profile</a></div></section>
<section class="card attn" aria-label="Needs your attention"><b class="attn-t"><?= ico('bolt') ?> Needs your attention</b>
<?php foreach ($attn as [$t, $i, $h, $b]) { echo '<a class="attn-i" href="' . BASE . $h . '">' . ico($i) . '<span>' . e($t) . '</span><span class="go">' . e($b) . ' ›</span></a>'; } if (!$attn) { echo '<span class="text-muted small">You are all caught up.</span>'; } ?>
</section>
<div class="row g-2 mb-2">
<?php foreach ($stats as [$l, $v, $i, $c, $h]) {
    echo '<div class="col-6 col-md-3"><a class="card stat text-reset" href="' . BASE . $h . '"><span class="ic ' . $c . '">' . ico($i) . '</span><div><small>' . e($l) . '</small><b>' . $v . '</b></div></a></div>';
} ?>
</div>
<div class="lay"><div>
<div class="row g-2 mb-2">
<div class="col-md-6"><section class="card panel h-100"><h2>My activity <small class="text-muted fw-normal">last 7 days</small></h2>
<?php foreach ($week as $l => $v) { echo '<div class="d-flex justify-content-between small py-1 border-bottom"><span>' . e($l) . '</span><b>' . $v . '</b></div>'; } ?>
</section></div>
<div class="col-md-6"><section class="card panel h-100"><h2>My billing <a href="billing.php">View bill</a></h2>
<?php if ($bill) { ?>
<div class="d-flex justify-content-between align-items-start"><div><small class="text-muted">Balance</small><div class="fs-5 fw-bold"><?= peso($bill['balance']) ?></div></div><?= badge($bill['status']) ?></div>
<div class="small text-muted mb-2"><?= e($bill['billing_period']) ?> · due <?= date('M j, Y', strtotime($bill['due_date'])) ?></div>
<div class="d-flex gap-1"><a class="btn btn-outline-success btn-sm" href="billing.php">View Bill</a><?= $bill['balance'] > 0 ? '<a class="btn btn-success btn-sm" href="billing.php?pay=' . (int) $bill['id'] . '">Pay Now</a>' : '<span class="bdg ok">' . ico('check') . ' All settled</span>' ?></div>
<?php } else { echo '<p class="empty">No bills assigned.</p>'; } ?>
</section></div></div>
<h2 class="h6 mb-2">From your feed <a class="small fw-normal ms-2" href="<?= BASE ?>/feed.php">Open feed</a></h2>
<div id="feed"><?php foreach ($feed as $p) { echo render_post($p, $u); } if (!$feed) { echo empty_card('newspaper', 'No posts yet', 'Share something with your colleagues.', ['Create a post', BASE . '/feed.php?compose=1']); } ?></div>
</div>
<aside class="rail" aria-label="Highlights"><?= widget_events() . widget_announcements() ?>
<section class="card wg"><h2><span>Recent notifications</span><?php if ($unread) { ?><form method="post" class="m-0" data-noload><?= csrf_field() ?><button class="btn btn-link p-0 small">Mark all read</button></form><?php } ?></h2>
<?php foreach ($nt as $x) { echo '<a class="mini" href="' . BASE . '/notifications.php?go=' . $x['id'] . '"><div class="t"><b>' . e($x['title']) . '</b><small>' . ($x['is_read'] ? '' : '● ') . e(mb_strimwidth((string) $x['message'], 0, 60, '…')) . ' · ' . time_ago($x['created_at']) . '</small></div></a>'; } echo $nt ? '' : '<p class="empty">You are all caught up.</p>'; ?></section>
<?= widget_suggested($id) . widget_discussions() ?></aside></div>
<?php foot();
