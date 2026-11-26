<?php require '../inc/bootstrap.php';
$adm = require_role('admin');
refresh_bills();
$n = fn($s, $a = []) => q($s, $a)->fetchColumn();
$noTfa = (int) $n("SELECT COUNT(*) FROM users u WHERE u.role='faculty' AND u.status='active' AND NOT EXISTS(SELECT 1 FROM faculty_totp t WHERE t.user_id=u.id AND t.enabled=1 AND t.verified=1)");
$openRep = open_reports();
// Four groups, every figure comes straight from the database.
$groups = [
    'Users' => [
        ['Total faculty', $n("SELECT COUNT(*) FROM users WHERE role='faculty'"), 'users', '', '/admin/faculty.php'],
        ['Active faculty', $n("SELECT COUNT(*) FROM users WHERE role='faculty' AND status='active'"), 'user-check', 'teal', '/admin/faculty.php?status=active'],
        ['Without 2FA', $noTfa, 'mobile-screen', $noTfa ? 'warn' : 'teal', '/admin/faculty.php?twofa=off'],
        ['Pending connections', $n("SELECT COUNT(*) FROM connections WHERE status='pending'"), 'user-clock', 'blue', '/directory.php'],
    ],
    'Engagement' => [
        ['Posts today', $n("SELECT COUNT(*) FROM posts WHERE status='visible' AND DATE(created_at)=CURDATE()"), 'pen', '', '/feed.php'],
        ['Active discussions (7 days)', $n("SELECT COUNT(DISTINCT t.id) FROM discussion_threads t LEFT JOIN discussion_replies r ON r.thread_id=t.id WHERE t.status='visible' AND (t.created_at>NOW()-INTERVAL 7 DAY OR r.created_at>NOW()-INTERVAL 7 DAY)"), 'comments', 'blue', '/discussions.php'],
        ['Upcoming events', $n("SELECT COUNT(*) FROM events WHERE status='published' AND starts_at>=NOW()"), 'calendar-days', 'warn', '/events.php'],
    ],
    'Operations' => [
        ['Open reports', $openRep, 'flag', $openRep ? 'bad' : '', '/admin/moderation.php?tab=rposts'],
        ['Overdue balances', $n("SELECT COUNT(*) FROM faculty_bills WHERE status='overdue'"), 'clock', 'bad', '/admin/billing.php'],
    ],
];
$bill = [
    'Outstanding' => peso($n('SELECT COALESCE(SUM(balance),0) FROM faculty_bills')),
    'Collected' => peso($n("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='paid'")),
    'Overdue' => peso($n("SELECT COALESCE(SUM(balance),0) FROM faculty_bills WHERE status='overdue'")),
];
$pay = q('SELECT p.*,u.first_name,u.last_name FROM payments p JOIN users u ON u.id=p.faculty_id ORDER BY p.id DESC LIMIT 5')->fetchAll();
$logs = q('SELECT a.action,a.description,a.created_at,u.username FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT 8')->fetchAll();
$rep = q("SELECT r.*,u.first_name,u.last_name FROM reports r JOIN users u ON u.id=r.reporter_id WHERE r.status='open' ORDER BY r.id DESC LIMIT 4")->fetchAll();
$failed = (int) $n("SELECT COUNT(*) FROM activity_logs WHERE action IN ('login_failed','faculty_2fa_failed') AND created_at>NOW()-INTERVAL 24 HOUR");
$days = [];
for ($i = 6; $i >= 0; $i--) {
    $days[date('Y-m-d', strtotime("-$i day"))] = 0;
}
foreach (q("SELECT DATE(created_at) d,COUNT(*) c FROM posts WHERE status='visible' AND created_at>=CURDATE()-INTERVAL 6 DAY GROUP BY d")->fetchAll() as $r) {
    $days[$r['d']] = (int) $r['c'];
}
head('Admin dashboard');
echo page_header('CCIS Administration', 'System overview', '');
?>
<?php foreach ($groups as $gl => $items) {
    echo '<section aria-label="' . e($gl) . '" class="mb-2"><h2 class="dash-h">' . e($gl) . '</h2><div class="row g-2">';
    foreach ($items as [$k, $v, $i, $c, $h]) {
        echo '<div class="col-6 col-md-4 col-xl-3"><a class="card stat text-reset" href="' . BASE . $h . '"><span class="ic ' . $c . '">' . ico($i) . '</span><div><small>' . e($k) . '</small><b>' . e($v) . '</b></div></a></div>';
    }
    echo '</div></section>';
} ?>
<nav class="qa mb-2" aria-label="Quick actions">
<?php foreach ([
    ['/admin/faculty.php?add=1', 'user-plus', 'Add Faculty', 'btn-success'],
    ['/admin/faculty.php', 'users', 'Manage Faculty', 'btn-outline-success'],
    ['/announcements.php', 'bullhorn', 'Create Announcement', 'btn-outline-success'],
    ['/events.php?new=1', 'calendar-plus', 'Create Event', 'btn-outline-success'],
    ['/admin/moderation.php', 'shield-halved', 'Moderate Posts', 'btn-outline-success'],
    ['/admin/moderation.php?tab=rposts', 'flag', 'View Reports', 'btn-outline-success'],
    ['/admin/logs.php', 'clock-rotate-left', 'Security Logs', 'btn-outline-success'],
] as [$h, $i, $l, $c]) { echo '<a class="btn btn-sm ' . $c . '" href="' . BASE . $h . '">' . ico($i) . ' ' . $l . '</a>'; } ?>
</nav>
<div class="row g-2">
<div class="col-xl-7">
<section class="card panel mb-2"><h2>Billing overview <a href="billing.php">Billing management</a></h2>
<div class="row g-2 text-center mb-2"><?php foreach ($bill as $k => $v) { echo '<div class="col-4"><small class="text-muted d-block">' . $k . '</small><b class="fs-6">' . e($v) . '</b></div>'; } ?></div>
<?php if (!$pay) { echo '<p class="empty">No payments yet.</p>'; } else { ?><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Recent payment</th><th>Amount</th><th>Status</th><th>Date</th><th></th></tr></thead><tbody>
<?php foreach ($pay as $p) {
    echo '<tr><td>' . e($p['first_name'] . ' ' . $p['last_name']) . '</td><td>' . peso($p['amount']) . '</td><td>' . badge($p['status']) . '</td><td class="text-nowrap">' . e(date('M j, g:i A', strtotime($p['paid_at'] ?: $p['created_at']))) . '</td><td>' . ($p['status'] === 'paid' ? '<a href="../receipt.php?id=' . (int) $p['id'] . '">Receipt</a>' : '') . '</td></tr>';
} ?></tbody></table></div><?php } ?></section>
<section class="card panel"><h2>Recent activity <a href="logs.php">All logs</a></h2>
<?php if (!$logs) { echo '<p class="empty">No activity recorded.</p>'; } else { echo '<div class="table-responsive"><table class="table table-sm"><tbody>'; foreach ($logs as $l) {
    echo '<tr><td class="text-nowrap text-muted">' . e(date('M j, g:i A', strtotime($l['created_at']))) . '</td><td>' . e($l['username'] ?? '—') . '</td><td><code>' . e($l['action']) . '</code></td></tr>';
} echo '</tbody></table></div>'; } ?></section></div>
<div class="col-xl-5">
<section class="card panel mb-2"><h2>Posts this week <a href="analytics.php">Analytics</a></h2>
<div class="bars" role="img" aria-label="Posts per day for the last 7 days: <?= e(implode(', ', $days)) ?>"><?php $mx = max(1, max($days)); foreach ($days as $d => $c) { echo '<span title="' . date('D', strtotime($d)) . ': ' . $c . '" style="height:' . max(4, round($c / $mx * 100)) . '%"></span>'; } ?></div>
<div class="bars-x"><?php foreach ($days as $d => $c) { echo '<span>' . date('D', strtotime($d)) . '</span>'; } ?></div></section>
<section class="card panel mb-2"><h2>Moderation queue <a href="moderation.php?tab=rposts">Open</a></h2>
<?php foreach ($rep as $r) { echo '<div class="mini"><div class="t"><b>' . ico('flag', 'text-danger') . ' Reported ' . e($r['target_type']) . '</b><small>' . e(mb_strimwidth($r['reason'], 0, 70, '…')) . ' · ' . time_ago($r['created_at']) . '</small></div></div>'; }
if (!$rep) { echo '<p class="empty">No open reports.</p>'; } ?></section>
<section class="card panel"><h2>Security <a href="security.php">Security center</a></h2>
<div class="d-flex justify-content-between small py-1 border-bottom"><span>Failed sign-in attempts (24h)</span><b><?= $failed ?></b></div>
<div class="d-flex justify-content-between small py-1"><span>Faculty without 2FA</span><b><?= (int) $n("SELECT COUNT(*) FROM users u WHERE u.role='faculty' AND u.status='active' AND NOT EXISTS(SELECT 1 FROM faculty_totp t WHERE t.user_id=u.id AND t.enabled=1 AND t.verified=1)") ?></b></div></section>
</div></div>
<?php foot();
