<?php require '../inc/bootstrap.php';
require_role('faculty');
$r = q(
    'SELECT p.*,wb.billing_period FROM payments p JOIN faculty_bills fb ON fb.id=p.faculty_bill_id JOIN water_bills wb ON wb.id=fb.water_bill_id WHERE p.faculty_id=? ORDER BY p.id DESC',
    [me()['id']],
)->fetchAll();
head('My Payments');
?>
<div class="card p-3"><table class="table"><tr><th>Date</th><th>Period</th><th>Amount</th><th>Method</th><th>Reference</th><th>Status</th><th></th></tr><?php foreach (
    $r
    as $x
) {
    echo '<tr><td>' .
        e($x['paid_at'] ?: $x['created_at']) .
        '</td><td>' .
        e($x['billing_period']) .
        '</td><td>' .
        peso($x['amount']) .
        '</td><td>' .
        e($x['payment_method']) .
        '</td><td>' .
        e($x['reference_number']) .
        '</td><td>' .
        badge($x['status']) .
        '</td><td>' .
        ($x['status'] === 'paid'
            ? '<a href="../receipt.php?id=' . $x['id'] . '">Receipt</a>'
            : '') .
        '</td></tr>';
} ?></table></div><?php foot();
