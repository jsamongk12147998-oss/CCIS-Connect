<?php require '../../inc/paymongo.php';
require_role('faculty');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    go('/faculty/billing.php');
}
csrf_check();
$uid = me()['id'];
$fid = (int) ($_POST['faculty_bill_id'] ?? 0);
if (!paymongo_configured()) {
    error_log('[ccis] checkout blocked: PAYMONGO_SECRET_KEY is not configured');
    flash('Online payment is not available right now. Please contact the CCIS administrator.', 'danger');
    go('/faculty/billing.php');
}
// Ownership first (before taking any lock): another faculty member's bill id simply does not exist for this user.
if (!$fid || !q('SELECT 1 FROM faculty_bills WHERE id=? AND faculty_id=?', [$fid, $uid])->fetchColumn()) {
    flash('The requested record does not exist.', 'danger');
    go('/faculty/billing.php');
}
// One checkout creation per bill at a time: stops double-clicks / two tabs from creating two payable checkouts.
$lock = 'ccis_pay_bill_' . $fid;
if ((int) q('SELECT GET_LOCK(?,10)', [$lock])->fetchColumn() !== 1) {
    flash('A payment for this bill is already being started. Please wait a moment and try again.', 'warning');
    go('/faculty/billing.php');
}
$release = fn() => q('SELECT RELEASE_LOCK(?)', [$lock]);
// Settle or expire any earlier attempt first, so only one checkout can ever be payable per bill.
foreach (
    q("SELECT id FROM payments WHERE faculty_bill_id=? AND faculty_id=? AND status='pending'", [
        $fid,
        $uid,
    ])->fetchAll()
    as $o
) {
    if (!finalize_payment($o['id'])) {
        cancel_pending_payment($o['id']);
    }
}
refresh_bills($fid);
// Ownership is part of the query: another faculty member's bill simply does not exist for this user.
$b = q(
    'SELECT fb.*,wb.billing_period FROM faculty_bills fb JOIN water_bills wb ON wb.id=fb.water_bill_id WHERE fb.id=? AND fb.faculty_id=?',
    [$fid, $uid],
)->fetch();
if (!$b) {
    $release();
    flash('The requested record does not exist.', 'danger');
    go('/faculty/billing.php');
}
if ($b['balance'] <= 0) {
    $release();
    flash('This bill has already been paid.', 'warning');
    go('/faculty/billing.php');
}
if (
    (int) q("SELECT COUNT(*) FROM payments WHERE faculty_bill_id=? AND created_at>NOW()-INTERVAL 1 HOUR", [$fid])->fetchColumn() >= 5
) {
    $release(); // abuse guard: at most 5 checkout attempts per bill per hour
    flash('Too many payment attempts for this bill. Please wait a while and try again.', 'warning');
    go('/faculty/billing.php');
}
$amount = round((float) $b['balance'], 2); // always from the database, never from the browser
if ($amount < 20) {
    $release();
    flash(
        'Online payment requires a minimum of ₱20.00. Please contact the CCIS administrator to settle this balance.',
        'warning',
    );
    go('/faculty/billing.php');
}
$ref = 'CCIS-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
q(
    "INSERT INTO payments(faculty_bill_id,faculty_id,amount,payment_method,reference_number) VALUES(?,?,?,'paymongo',?)",
    [$fid, $uid, $amount, $ref],
);
$pid = db()->lastInsertId();
$app = rtrim(env('APP_URL', 'http://localhost' . BASE), '/');
$r = pm('POST', '/checkout_sessions', [
    'data' => [
        'attributes' => [
            'line_items' => [
                [
                    'currency' => 'PHP',
                    'amount' => (int) round($amount * 100),
                    'name' => 'Water Bill ' . $b['billing_period'],
                    'quantity' => 1,
                ],
            ],
            'payment_method_types' => ['gcash', 'paymaya', 'card'],
            'reference_number' => $ref,
            'description' => 'CCIS water utility contribution',
            'success_url' => "$app/api/payments/success.php?ref=$ref",
            'cancel_url' => "$app/api/payments/failed.php?ref=$ref",
            'metadata' => ['payment_id' => (string) $pid],
        ],
    ],
]);
$url = $r['data']['attributes']['checkout_url'] ?? '';
if (empty($r['data']['id']) || strpos($url, 'https://') !== 0) {
    mark_payment_failed($pid); // local record only; the bill balance is untouched
    $release();
    log_activity('payment_failed', 'Checkout creation failed ' . $ref);
    error_log('[ccis] checkout creation failed for ' . $ref . ': HTTP ' . ($r['_http'] ?? 0) . ' ' . ($r['_err'] ?? ''));
    flash(pm_user_error($r), 'danger');
    go('/faculty/billing.php');
}
q('UPDATE payments SET paymongo_checkout_id=? WHERE id=?', [$r['data']['id'], $pid]);
log_activity('payment_initiated', $ref);
$release();
header('Location: ' . $url);
exit();
