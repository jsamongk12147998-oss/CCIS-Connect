<?php require '../inc/bootstrap.php';
require_role('admin');
$f = [
    'q' => trim((string) ($_GET['q'] ?? '')),
    'action' => trim((string) ($_GET['action'] ?? '')),
    'user' => trim((string) ($_GET['user'] ?? '')),
    'from' => (string) ($_GET['from'] ?? ''),
    'to' => (string) ($_GET['to'] ?? ''),
];
$ok = fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
$w = ' WHERE 1=1';
$a = [];
if ($f['q'] !== '') {
    $w .= ' AND a.description LIKE ?';
    $a[] = '%' . addcslashes($f['q'], '%_') . '%';
}
if ($f['action'] !== '') {
    $w .= ' AND a.action=?';
    $a[] = $f['action'];
}
if ($f['user'] !== '') {
    $w .= ' AND u.username LIKE ?';
    $a[] = '%' . addcslashes($f['user'], '%_') . '%';
}
if ($ok($f['from'])) {
    $w .= ' AND a.created_at>=?';
    $a[] = $f['from'] . ' 00:00:00';
}
if ($ok($f['to'])) {
    $w .= ' AND a.created_at<=?';
    $a[] = $f['to'] . ' 23:59:59';
}
$from = ' FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id' . $w;
if (isset($_GET['export'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="activity-logs-' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['When', 'User', 'Action', 'Details', 'IP']);
    foreach (
        q(
            'SELECT a.created_at,u.username,a.action,a.description,a.ip_address' .
                $from .
                ' ORDER BY a.id DESC LIMIT 5000',
            $a,
        )->fetchAll()
        as $r
    ) {
        fputcsv($o, array_map('csv_cell', array_values($r)));
    }
    log_activity('logs_exported');
    exit();
}
$per = 50;
$tot = (int) q('SELECT COUNT(*)' . $from, $a)->fetchColumn();
$pages = max(1, (int) ceil($tot / $per));
$pg = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
$r = q(
    'SELECT a.*,u.username' .
        $from .
        ' ORDER BY a.id DESC LIMIT ' .
        $per .
        ' OFFSET ' .
        ($pg - 1) * $per,
    $a,
)->fetchAll();
$actions = q('SELECT DISTINCT action FROM activity_logs ORDER BY 1')->fetchAll(PDO::FETCH_COLUMN);
$qs = fn($x = []) => http_build_query(array_filter($x + $f, fn($v) => $v !== ''));
head('Activity Logs');
?>
<form class="card p-3 mb-3 row g-2 flex-row" aria-label="Filter logs"><div class="col-md-3"><label class="small" for="q">Details contain</label><input id="q" name="q" value="<?= e(
    $f['q'],
) ?>" class="form-control form-control-sm"></div>
<div class="col-md-2"><label class="small" for="user">User</label><input id="user" name="user" value="<?= e(
    $f['user'],
) ?>" class="form-control form-control-sm"></div>
<div class="col-md-2"><label class="small" for="action">Action</label><select id="action" name="action" class="form-select form-select-sm"><option value="">All</option><?php foreach (
    $actions
    as $x
) {
    echo '<option' . ($x === $f['action'] ? ' selected' : '') . '>' . e($x) . '</option>';
} ?></select></div>
<div class="col-md-2"><label class="small" for="from">From</label><input id="from" type="date" name="from" value="<?= e(
    $f['from'],
) ?>" class="form-control form-control-sm"></div><div class="col-md-2"><label class="small" for="to">To</label><input id="to" type="date" name="to" value="<?= e(
    $f['to'],
) ?>" class="form-control form-control-sm"></div>
<div class="col-md-1 d-flex align-items-end"><button class="btn btn-success btn-sm w-100">Filter</button></div></form>
<div class="d-flex justify-content-between align-items-center mb-2"><small class="text-muted"><?= number_format(
    $tot,
) ?> entries</small><a class="btn btn-sm btn-outline-success" href="?<?= $qs([
     'export' => 1,
 ]) ?>"><i class="fa fa-download" aria-hidden="true"></i> Export CSV</a></div>
<div class="card p-3"><div class="table-responsive"><table class="table table-sm"><thead><tr><th>When</th><th>User</th><th>Action</th><th>Details</th><th>IP</th></tr></thead><tbody>
<?php
foreach ($r as $x) {
    echo '<tr><td class="text-nowrap">' .
        e($x['created_at']) .
        '</td><td>' .
        e($x['username']) .
        '</td><td><code>' .
        e($x['action']) .
        '</code></td><td>' .
        e($x['description']) .
        '</td><td>' .
        e($x['ip_address']) .
        '</td></tr>';
}
if (!$r) {
    echo '<tr><td colspan="5" class="text-center text-muted py-4">No log entries match.</td></tr>';
}
?></tbody></table></div>
<?php if ($pages > 1) {
    echo '<nav aria-label="Pages"><ul class="pagination pagination-sm justify-content-center mb-0">';
    foreach (range(max(1, $pg - 3), min($pages, $pg + 3)) as $i) {
        echo '<li class="page-item' .
            ($i == $pg ? ' active' : '') .
            '"><a class="page-link" href="?' .
            $qs(['page' => $i]) .
            '">' .
            $i .
            '</a></li>';
    }
    echo '</ul></nav>';
} ?></div>
<?php foot();
