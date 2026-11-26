<?php require '../../inc/paymongo.php';
require_role('faculty');
$p = q("SELECT id FROM payments WHERE reference_number=? AND faculty_id=? AND status='pending'", [
    (string) ($_GET['ref'] ?? ''),
    me()['id'],
])->fetch();
if ($p && !finalize_payment($p['id'])) {
    cancel_pending_payment($p['id']);
    notify(
        me()['id'],
        'Payment not completed',
        'Your payment was cancelled or failed. You were not charged.',
        'payment',
        '/faculty/billing.php',
    );
    log_activity('payment_failed', (string) $_GET['ref']);
}
head('Payment Failed');
?><div class="card p-4 col-md-6 mx-auto"><h4 class="text-danger">Payment Not Completed</h4><p>The payment was not completed. You have not been charged and your bill is unchanged.</p><a class="btn btn-primary" href="../../faculty/billing.php">Back to Billing</a></div><?php foot();
