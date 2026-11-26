<?php require '../../inc/paymongo.php';
require_role('faculty');
$p = q('SELECT * FROM payments WHERE reference_number=? AND faculty_id=?', [
    (string) ($_GET['ref'] ?? ''),
    me()['id'],
])->fetch();
if (!$p) {
    flash('The requested record does not exist.', 'danger');
    go('/faculty/billing.php');
}
finalize_payment($p['id']); // server-side verification with PayMongo
$p = q('SELECT * FROM payments WHERE id=?', [$p['id']])->fetch();
$per = q(
    'SELECT wb.billing_period FROM faculty_bills fb JOIN water_bills wb ON wb.id=fb.water_bill_id WHERE fb.id=?',
    [$p['faculty_bill_id']],
)->fetchColumn();
head('Payment');
if (
    $p['status'] === 'paid'
) { ?><div class="card p-4 col-md-6 mx-auto"><h4 class="text-success">Payment Successful</h4><p>Reference: <?= e(
    $p['reference_number'],
) ?><br>Billing Period: <?= e($per) ?><br>Amount Paid: <?= peso($p['amount']) ?><br>Method: <?= e(
    $p['payment_method'],
) ?><br>Date: <?= e($p['paid_at']) ?><br>Status: <?= badge(
    'paid',
) ?></p><a class="btn btn-primary" href="../../receipt.php?id=<?= $p[
    'id'
] ?>">View Receipt</a></div>
<?php } else {echo '<div class="alert alert-warning">Payment not yet verified by PayMongo. Refresh in a moment, or check My Payments.</div><a class="btn btn-primary" href="../../faculty/payments.php">My Payments</a>';}
foot();
