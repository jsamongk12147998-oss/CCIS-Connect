<?php require '../inc/bootstrap.php';
require '../inc/paymongo.php';
require_role('admin');
$fac = q(
    "SELECT id,first_name,last_name FROM users WHERE role='faculty' AND status='active' ORDER BY last_name,first_name",
)->fetchAll();
$valid = array_column($fac, 'id');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'reconcile') {
        $n = reconcile_pending();
        log_activity('payments_reconciled', "paid {$n['paid']}, cancelled {$n['cancelled']}");
        flash(
            "Reconciled: {$n['paid']} payment(s) confirmed, {$n['cancelled']} stale checkout(s) cancelled.",
        );
        go('/admin/billing.php');
    }
    $period = mb_substr(trim((string) ($_POST['period'] ?? '')), 0, 40);
    $desc = mb_substr(trim((string) ($_POST['desc'] ?? '')), 0, 500);
    $due = (string) ($_POST['due'] ?? '');
    $total = round((float) ($_POST['total'] ?? 0), 2);
    $d = DateTime::createFromFormat('Y-m-d', $due);
    $amts = [];
    foreach ((array) ($_POST['amt'] ?? []) as $fid => $a) {
        if ((float) $a > 0 && in_array((int) $fid, $valid, true)) {
            $amts[(int) $fid] = round((float) $a, 2);
        }
    } // only real, active faculty
    if ($period === '' || !$d || $d->format('Y-m-d') !== $due) {
        flash('Enter a billing period and a valid due date.', 'danger');
    } elseif ($total <= 0 || !$amts || abs(array_sum($amts) - $total) > 0.01) {
        flash('Assigned amounts must be positive and add up to the total bill.', 'danger');
    } else {
        $db = db();
        $db->beginTransaction();
        try {
            q(
                'INSERT INTO water_bills(billing_period,total_bill,due_date,description,created_by) VALUES(?,?,?,?,?)',
                [$period, $total, $due, $desc, me()['id']],
            );
            $wid = $db->lastInsertId();
            foreach ($amts as $fid => $a) {
                q(
                    'INSERT INTO faculty_bills(water_bill_id,faculty_id,amount_due,amount_paid,balance,due_date) VALUES(?,?,?,0,?,?)',
                    [$wid, $fid, $a, $a, $due],
                );
                notify(
                    $fid,
                    'New water bill',
                    $period . ': ' . peso($a) . ' due ' . $due,
                    'bill',
                    '/faculty/billing.php',
                );
            }
            $db->commit();
            log_activity('water_bill_created', $period . ' ' . $total);
            refresh_bills();
            flash('Bill created and assigned.');
        } catch (Throwable $x) {
            $db->rollBack();
            error_log('[ccis] create bill: ' . $x->getMessage());
            flash('The bill could not be saved. Nothing was changed.', 'danger');
        }
    }
    go('/admin/billing.php');
}
refresh_bills();
$s = q(
    "SELECT COALESCE(SUM(amount_due),0) b,COALESCE(SUM(amount_paid),0) c,COALESCE(SUM(balance),0) o,COALESCE(SUM(status='paid'),0) p,COALESCE(SUM(status='unpaid'),0) u,COALESCE(SUM(status='partially_paid'),0) pp,COALESCE(SUM(status='overdue'),0) od FROM faculty_bills",
)->fetch();
$w = trim((string) ($_GET['q'] ?? ''));
$st = in_array($_GET['status'] ?? '', ['unpaid', 'partially_paid', 'paid', 'overdue'], true)
    ? $_GET['status']
    : '';
$pr = trim((string) ($_GET['period'] ?? ''));
$periods = q('SELECT DISTINCT billing_period FROM water_bills ORDER BY id DESC LIMIT 36')->fetchAll(
    PDO::FETCH_COLUMN,
);
$cond = " WHERE CONCAT(u.first_name,' ',u.last_name) LIKE ?";
$args = ['%' . addcslashes($w, '%_') . '%'];
if ($st) {
    $cond .= ' AND fb.status=?';
    $args[] = $st;
}
if ($pr !== '') {
    $cond .= ' AND wb.billing_period=?';
    $args[] = $pr;
}
$base =
    ' FROM faculty_bills fb JOIN water_bills wb ON wb.id=fb.water_bill_id JOIN users u ON u.id=fb.faculty_id' .
    $cond;
$sel =
    "SELECT fb.*,wb.billing_period,u.first_name,u.last_name,u.faculty_id fid,(SELECT id FROM payments WHERE faculty_bill_id=fb.id AND status='paid' ORDER BY id DESC LIMIT 1) pid,(SELECT reference_number FROM payments WHERE faculty_bill_id=fb.id AND status='paid' ORDER BY id DESC LIMIT 1) ref,(SELECT paid_at FROM payments WHERE faculty_bill_id=fb.id AND status='paid' ORDER BY id DESC LIMIT 1) paid_at" .
    $base .
    ' ORDER BY fb.id DESC';
if (isset($_GET['export'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="billing-' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, [
        'Faculty ID',
        'Faculty',
        'Period',
        'Amount due',
        'Paid',
        'Balance',
        'Due date',
        'Status',
        'Paid on',
        'Reference',
    ]);
    foreach (q($sel . ' LIMIT 10000', $args)->fetchAll() as $r) {
        fputcsv(
            $o,
            array_map('csv_cell', [
                $r['fid'],
                $r['first_name'] . ' ' . $r['last_name'],
                $r['billing_period'],
                $r['amount_due'],
                $r['amount_paid'],
                $r['balance'],
                $r['due_date'],
                $r['status'],
                $r['paid_at'],
                $r['ref'],
            ]),
        );
    }
    log_activity('billing_exported');
    exit();
}
$per = 25;
$tot = (int) q('SELECT COUNT(*)' . $base, $args)->fetchColumn();
$pages = max(1, (int) ceil($tot / $per));
$pg = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
$rows = q($sel . ' LIMIT ' . $per . ' OFFSET ' . ($pg - 1) * $per, $args)->fetchAll();
$pend = (int) q("SELECT COUNT(*) FROM payments WHERE status='pending'")->fetchColumn();
$qs = fn($x = []) => http_build_query(
    array_filter($x + ['q' => $w, 'status' => $st, 'period' => $pr], fn($v) => $v !== ''),
);
head('Billing');
?>
<div class="row g-2 mb-4"><?php foreach (
    [
        'Total Billed' => peso($s['b']),
        'Collected' => peso($s['c']),
        'Outstanding' => peso($s['o']),
        'Paid' => (int) $s['p'],
        'Unpaid' => (int) $s['u'],
        'Partial' => (int) $s['pp'],
        'Overdue' => (int) $s['od'],
    ]
    as $k => $v
) {
    echo '<div class="col-6 col-md"><div class="card p-2"><small>' .
        $k .
        '</small><b>' .
        $v .
        '</b></div></div>';
} ?></div>
<div class="card p-3 mb-4"><h5>Create Water Bill</h5><form method="post" class="row g-2"><?= csrf_field() ?>
<div class="col-md-3"><input name="period" class="form-control" placeholder="September 2026" maxlength="40" aria-label="Billing period" required></div><div class="col-md-3"><input id="total" name="total" type="number" step="0.01" min="1" class="form-control" placeholder="Total bill" required></div><div class="col-md-3"><input name="due" type="date" class="form-control" aria-label="Due date" required></div><div class="col-md-3"><input name="desc" class="form-control" placeholder="Description"></div>
<div class="col-12"><button type="button" class="btn btn-sm btn-outline-primary mb-2" onclick="split()">Split equally</button><div class="row g-2"><?php foreach (
    $fac
    as $f
) {
    echo '<div class="col-md-3"><label class="small">' .
        e($f['first_name'] . ' ' . $f['last_name']) .
        '</label><input name="amt[' .
        $f['id'] .
        ']" type="number" step="0.01" min="0" class="form-control amt"></div>';
} ?></div></div>
<div class="col-12"><button class="btn btn-primary">Save &amp; Assign</button></div></form></div>
<script>function split(){let a=document.querySelectorAll('.amt'),t=+document.getElementById('total').value;a.forEach(i=>i.value=(t/a.length).toFixed(2))}</script>
<div class="card p-3" id="tx"><form class="row g-2 mb-2" aria-label="Filter bills"><div class="col-md-4"><input name="q" value="<?= e(
    $w,
) ?>" class="form-control" placeholder="Search faculty" aria-label="Search faculty"></div>
<div class="col-6 col-md-2"><select name="status" class="form-select" aria-label="Status"><option value="">All statuses</option><?php foreach (
    ['unpaid', 'partially_paid', 'paid', 'overdue']
    as $x
) {
    echo '<option value="' .
        $x .
        '"' .
        ($x === $st ? ' selected' : '') .
        '>' .
        ucwords(str_replace('_', ' ', $x)) .
        '</option>';
} ?></select></div>
<div class="col-6 col-md-2"><select name="period" class="form-select" aria-label="Billing period"><option value="">All periods</option><?php foreach (
    $periods
    as $x
) {
    echo '<option' . ($x === $pr ? ' selected' : '') . '>' . e($x) . '</option>';
} ?></select></div>
<div class="col-6 col-md-2"><button class="btn btn-success w-100">Filter</button></div><div class="col-6 col-md-2"><a class="btn btn-outline-success w-100" href="?<?= $qs(
    ['export' => 1],
) ?>">Export CSV</a></div></form>
<form method="post" class="mb-2" data-confirm="Check <?= $pend ?> pending payment(s) with PayMongo now?" data-ok-label="Reconcile"><?= csrf_field() ?><input type="hidden" name="action" value="reconcile"><button class="btn btn-sm btn-outline-secondary"<?= $pend
    ? ''
    : ' disabled' ?>><i class="fa fa-rotate" aria-hidden="true"></i> Reconcile pending payments (<?= $pend ?>)</button></form><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Faculty</th><th>Period</th><th>Due</th><th>Paid</th><th>Balance</th><th>Status</th><th>Paid on</th><th>Reference</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r) {
    echo '<tr><td>' .
        e($r['first_name'] . ' ' . $r['last_name']) .
        '</td><td>' .
        e($r['billing_period']) .
        '</td><td>' .
        peso($r['amount_due']) .
        '</td><td>' .
        peso($r['amount_paid']) .
        '</td><td>' .
        peso($r['balance']) .
        '</td><td>' .
        badge($r['status']) .
        '</td><td>' .
        e($r['paid_at']) .
        '</td><td>' .
        e($r['ref']) .
        '</td><td>' .
        ($r['pid'] ? '<a href="../receipt.php?id=' . $r['pid'] . '">Receipt</a>' : '') .
        '</td></tr>';
} ?></tbody></table></div><?php if ($pages > 1) {
    echo '<nav aria-label="Pages"><ul class="pagination pagination-sm justify-content-center mb-0">';
    for ($i = 1; $i <= $pages; $i++) {
        echo '<li class="page-item' .
            ($i == $pg ? ' active' : '') .
            '"><a class="page-link" href="?' .
            $qs(['page' => $i]) .
            '#tx">' .
            $i .
            '</a></li>';
    }
    echo '</ul></nav>';
} ?></div>
<?php foot();
