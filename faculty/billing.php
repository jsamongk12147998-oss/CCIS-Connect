<?php require '../inc/bootstrap.php';
require_role('faculty');
$id = me()['id'];
refresh_bills();
$bills = q(
    'SELECT fb.*,wb.billing_period FROM faculty_bills fb JOIN water_bills wb ON wb.id=fb.water_bill_id WHERE fb.faculty_id=? ORDER BY fb.id DESC',
    [$id],
)->fetchAll();
$pay = isset($_GET['pay'])
    ? q(
        'SELECT fb.*,wb.billing_period FROM faculty_bills fb JOIN water_bills wb ON wb.id=fb.water_bill_id WHERE fb.id=? AND fb.faculty_id=?',
        [(int) $_GET['pay'], $id],
    )->fetch()
    : null;
head('My Water Bill');
if ($pay && $pay['balance'] > 0) { ?>
<div class="card p-3 col-md-6 mx-auto"><h4>Payment Summary</h4><table class="table"><tr><td>Billing Period</td><td><?= e(
    $pay['billing_period'],
) ?></td></tr><tr><td>Original Amount</td><td><?= peso(
    $pay['amount_due'],
) ?></td></tr><tr><td>Already Paid</td><td><?= peso(
    $pay['amount_paid'],
) ?></td></tr><tr><td>Remaining Balance</td><td><?= peso(
    $pay['balance'],
) ?></td></tr><tr><td><b>Payment Amount</b></td><td><b><?= peso(
    $pay['balance'],
) ?></b></td></tr><tr><td>Method</td><td>PayMongo (GCash / Maya / Card)</td></tr></table>
<form method="post" action="../api/payments/create-checkout.php"><?= csrf_field() ?><input type="hidden" name="faculty_bill_id" value="<?= $pay[
    'id'
] ?>"><button class="btn btn-success w-100">Confirm &amp; Pay with PayMongo</button></form></div>
<?php } else {
    echo page_header('My Billing', 'Your water bills and payment status.', '<a class="btn btn-outline-success btn-sm" href="payments.php">' . ico('receipt') . ' Payment history</a>');
    echo '<div class="grid-auto">';
    foreach ($bills as $b) { ?>
<article class="card pcard"><div class="d-flex justify-content-between align-items-start"><div><small class="text-muted">Billing period</small><div class="fw-semibold"><?= e($b['billing_period']) ?></div></div><?= badge($b['status']) ?></div>
<div class="row g-2 text-center"><div class="col-4"><small class="text-muted d-block">Amount due</small><b><?= peso($b['amount_due']) ?></b></div><div class="col-4"><small class="text-muted d-block">Paid</small><b><?= peso($b['amount_paid']) ?></b></div><div class="col-4"><small class="text-muted d-block">Balance</small><b><?= peso($b['balance']) ?></b></div></div>
<div class="foot"><small class="text-muted"><?= ico('calendar') ?> Due <?= date('M j, Y', strtotime($b['due_date'])) ?></small><?= $b['balance'] > 0 ? '<a class="btn btn-success btn-sm ms-auto" href="?pay=' . $b['id'] . '">Pay Now</a>' : '<span class="bdg ok ms-auto">' . ico('check') . ' Settled</span>' ?></div></article>
<?php }
    echo '</div>';
}
if (!$bills) {
    echo empty_card('receipt', 'No bills assigned', 'Bills for your account will appear here when issued.');
}
foot();
