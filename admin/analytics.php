<?php require '../inc/bootstrap.php';
require_role('admin');
// Date range: ?from=YYYY-MM-DD&to=YYYY-MM-DD (validated, max 53 weeks). Default = last 8 weeks.
$vd = function ($v) {
    $d = DateTime::createFromFormat('!Y-m-d', (string) $v);
    return $d && $d->format('Y-m-d') === $v ? $d : null;
};
$toD = $vd($_GET['to'] ?? '') ?: new DateTime('today');
$fromD = $vd($_GET['from'] ?? '') ?: (clone $toD)->modify('monday this week -7 week');
if ($fromD > $toD) {
    [$fromD, $toD] = [$toD, $fromD];
}
if ($fromD < (clone $toD)->modify('-52 week')) {
    $fromD = (clone $toD)->modify('-52 week');
}
$from = $fromD->format('Y-m-d');
$to = $toD->format('Y-m-d');
$mon = [];
for ($d = (clone $fromD)->modify('monday this week'); $d <= $toD; $d->modify('+1 week')) {
    $mon[] = $d->format('Y-m-d');
}
$since = $from . ' 00:00:00';
$until = $to . ' 23:59:59';
$nw = count($mon);
/** Weekly counts aligned to $mon, restricted to the selected range. */
function weekly($table, $extra = '1=1')
{
    global $mon, $since, $until;
    $out = array_fill_keys($mon, 0);
    foreach (q("SELECT DATE(created_at - INTERVAL WEEKDAY(created_at) DAY) w,COUNT(*) c FROM $table WHERE created_at BETWEEN ? AND ? AND $extra GROUP BY w", [$since, $until])->fetchAll() as $r) {
        if (isset($out[$r['w']])) {
            $out[$r['w']] = (int) $r['c'];
        }
    }
    return array_values($out);
}
function chart($title, $vals, $labels, $alt = false)
{
    $mx = max(1, max($vals));
    $h = '<section class="card panel h-100"><h2><span>' . e($title) . '</span><small class="text-muted fw-normal">Total ' . array_sum($vals) . '</small></h2><div class="bars" role="img" aria-label="' . e($title) . ': ' . e(implode(', ', $vals)) . '">';
    foreach ($vals as $i => $v) {
        $h .= '<span class="' . ($alt ? 'alt' : '') . '" title="' . e($labels[$i]) . ': ' . $v . '" style="height:' . max(4, round($v / $mx * 100)) . '%"></span>';
    }
    $h .= '</div><div class="bars-x">';
    foreach ($labels as $l) {
        $h .= '<span>' . e($l) . '</span>';
    }
    return $h . '</div></section>';
}
$wl = array_map(fn($d) => date('M j', strtotime($d)), $mon);
$posts = weekly('posts', "status<>'deleted'");
$comments = weekly('comments', "status<>'deleted'");
$reacts = weekly('post_reactions');
$conns = weekly('connections', "status='accepted'");
if (($_GET['export'] ?? '') === 'csv') {
    log_activity('analytics_export', "$from to $to");
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ccis-engagement-' . $from . '_to_' . $to . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['week_starting', 'posts', 'comments', 'reactions', 'new_connections']);
    foreach ($mon as $i => $w) {
        fputcsv($o, [csv_cell($w), $posts[$i], $comments[$i], $reacts[$i], $conns[$i]]);
    }
    exit();
}
$dau = array_fill_keys(array_map(fn($i) => date('Y-m-d', strtotime("-$i day")), range(13, 0)), 0);
foreach (q("SELECT DATE(a.created_at) d,COUNT(DISTINCT a.user_id) c FROM activity_logs a JOIN users u ON u.id=a.user_id AND u.role='faculty' WHERE a.created_at>=CURDATE()-INTERVAL 13 DAY GROUP BY d")->fetchAll() as $r) {
    $dau[$r['d']] = (int) $r['c'];
}
$disc = q("SELECT t.id,t.title,COUNT(r.id) rc FROM discussion_threads t LEFT JOIN discussion_replies r ON r.thread_id=t.id AND r.status='visible' AND r.created_at>NOW()-INTERVAL 30 DAY WHERE t.status='visible' GROUP BY t.id ORDER BY rc DESC,t.id DESC LIMIT 5")->fetchAll();
$eng = q("SELECT u.id,u.first_name,u.last_name,
 (SELECT COUNT(*) FROM posts p WHERE p.user_id=u.id AND p.status='visible' AND p.created_at>NOW()-INTERVAL 30 DAY)*3
+(SELECT COUNT(*) FROM comments c WHERE c.user_id=u.id AND c.status='visible' AND c.created_at>NOW()-INTERVAL 30 DAY)*2
+(SELECT COUNT(*) FROM post_reactions r WHERE r.user_id=u.id AND r.created_at>NOW()-INTERVAL 30 DAY)
+(SELECT COUNT(*) FROM discussion_replies d WHERE d.user_id=u.id AND d.created_at>NOW()-INTERVAL 30 DAY)*2 score
 FROM users u WHERE u.role='faculty' AND u.status='active' ORDER BY score DESC,u.id LIMIT 5")->fetchAll();
$topics = [];
foreach (q("SELECT area FROM research_projects WHERE visibility='visible' AND area<>''")->fetchAll(PDO::FETCH_COLUMN) as $a) {
    $topics[mb_strtolower(trim($a))] = ($topics[mb_strtolower(trim($a))] ?? 0) + 2;
}
foreach (q("SELECT research_interests FROM users WHERE role='faculty' AND status='active' AND research_interests<>''")->fetchAll(PDO::FETCH_COLUMN) as $s) {
    foreach (csv_set($s) as $t) {
        $topics[$t] = ($topics[$t] ?? 0) + 1;
    }
}
arsort($topics);
$topics = array_slice($topics, 0, 6, true);
$tot = [
    ['Active faculty (14 days)', (int) q("SELECT COUNT(DISTINCT a.user_id) FROM activity_logs a JOIN users u ON u.id=a.user_id AND u.role='faculty' WHERE a.created_at>NOW()-INTERVAL 14 DAY")->fetchColumn(), 'user-check'],
    ['Posts (selected range)', array_sum($posts), 'pen'],
    ['Comments (selected range)', array_sum($comments), 'comment'],
    ['Reactions (selected range)', array_sum($reacts), 'thumbs-up'],
    ['New connections (selected range)', array_sum($conns), 'user-group'],
];
head('Engagement analytics');
echo page_header('Engagement Analytics', 'How CCIS faculty are using the platform.');
?>
<form class="card filters" method="get" aria-label="Date range"><label class="small" for="af">From</label><input id="af" type="date" class="form-control" name="from" value="<?= e($from) ?>" max="<?= date('Y-m-d') ?>"><label class="small" for="at">To</label><input id="at" type="date" class="form-control" name="to" value="<?= e($to) ?>" max="<?= date('Y-m-d') ?>"><button class="btn btn-success">Apply</button><a class="btn btn-outline-secondary" href="?">Last 8 weeks</a><a class="btn btn-outline-success ms-auto" href="?from=<?= e($from) ?>&amp;to=<?= e($to) ?>&amp;export=csv"><?= ico('download') ?> Export CSV</a></form>
<div class="row g-2 mb-2"><?php foreach ($tot as [$l, $v, $i]) { echo '<div class="col-6 col-md-4 col-xl"><div class="card stat"><span class="ic">' . ico($i) . '</span><div><small>' . e($l) . '</small><b>' . $v . '</b></div></div></div>'; } ?></div>
<div class="row g-2 mb-2">
<div class="col-md-6 col-xl-4"><?= chart('Daily active faculty (14 days)', array_values($dau), array_map(fn($d) => date('j', strtotime($d)), array_keys($dau))) ?></div>
<div class="col-md-6 col-xl-4"><?= chart('Posts per week', $posts, $wl) ?></div>
<div class="col-md-6 col-xl-4"><?= chart('Comments per week', $comments, $wl, true) ?></div>
<div class="col-md-6 col-xl-4"><?= chart('Reactions per week', $reacts, $wl) ?></div>
<div class="col-md-6 col-xl-4"><?= chart('New connections per week', $conns, $wl, true) ?></div>
</div>
<div class="row g-2">
<div class="col-lg-4"><section class="card panel h-100"><h2>Most active discussions <small class="text-muted fw-normal">30 days</small></h2>
<?php foreach ($disc as $d) { echo '<a class="mini" href="' . BASE . '/discussions.php?id=' . $d['id'] . '"><div class="t"><b>' . e($d['title']) . '</b></div><span class="bdg">' . (int) $d['rc'] . ' replies</span></a>'; } echo $disc ? '' : '<p class="empty">No discussions yet.</p>'; ?></section></div>
<div class="col-lg-4"><section class="card panel h-100"><h2>Most engaged faculty <small class="text-muted fw-normal">30 days</small></h2>
<?php $mx = max(1, (int) ($eng[0]['score'] ?? 1)); foreach ($eng as $x) { echo '<div class="mini"><div class="t"><a class="nm" href="' . BASE . '/profile.php?id=' . $x['id'] . '"><b>' . e($x['first_name'] . ' ' . $x['last_name']) . '</b></a><div class="hbar mt-1" role="img" aria-label="Score ' . (int) $x['score'] . '"><i style="width:' . round($x['score'] / $mx * 100) . '%"></i></div></div><b>' . (int) $x['score'] . '</b></div>'; } ?>
<small class="text-muted">Score = posts×3 + comments×2 + replies×2 + reactions.</small></section></div>
<div class="col-lg-4"><section class="card panel h-100"><h2>Popular research topics</h2>
<?php $mx = max(1, max($topics ?: [1])); foreach ($topics as $t => $c) { echo '<div class="mini"><div class="t"><b>' . e(ucfirst($t)) . '</b><div class="hbar mt-1"><i style="width:' . round($c / $mx * 100) . '%"></i></div></div><b>' . $c . '</b></div>'; } echo $topics ? '' : '<p class="empty">Add research interests to see topics.</p>'; ?></section></div>
</div>
<?php foot();
