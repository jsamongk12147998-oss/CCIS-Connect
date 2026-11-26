<?php require 'inc/bootstrap.php';
$u = require_login();
// Only the paying faculty member or an administrator may open a receipt; everyone else gets a plain 404.
$p = q(
    "SELECT p.*,wb.billing_period,u.first_name,u.last_name,u.faculty_id fid FROM payments p JOIN faculty_bills fb ON fb.id=p.faculty_bill_id JOIN water_bills wb ON wb.id=fb.water_bill_id JOIN users u ON u.id=p.faculty_id WHERE p.id=? AND p.status='paid'",
    [(int) ($_GET['id'] ?? 0)],
)->fetch();
if (!$p || ($u['role'] !== 'admin' && $p['faculty_id'] != $u['id'])) {
    abort(404);
}
$A = BASE . '/assets';
$no = 'RCPT-' . str_pad($p['id'], 6, '0', STR_PAD_LEFT);
$rows = [
    'Receipt No.' => $no,
    'Faculty Name' => $p['first_name'] . ' ' . $p['last_name'],
    'Faculty ID' => $p['fid'],
    'Billing Period' => $p['billing_period'],
    'Payment Method' => strtoupper($p['payment_method']),
    'Reference No.' => $p['reference_number'],
    'Payment Date' => date('F j, Y g:i A', strtotime($p['paid_at'])),
];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e(
    $no,
) ?> - Official Receipt</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&display=swap" rel="stylesheet">
<style>body{background:#f2f6fc;font-family:Poppins,system-ui,sans-serif}.rc{max-width:680px;margin:24px auto;background:#fff;border:1px solid #d9e2dc;border-top:8px solid #0b5d3b;border-radius:6px;padding:32px;position:relative}
.rc h1{font-size:1.05rem;letter-spacing:.06em;color:#0b5d3b;margin:0}.rc .lg{height:64px}.amt{font-size:2rem;font-weight:600;color:#0b5d3b}
.stamp{position:absolute;right:28px;top:120px;border:3px solid #198754;color:#198754;padding:2px 14px;font-weight:700;letter-spacing:.15em;transform:rotate(-8deg);border-radius:6px}
th{width:38%;color:#555;font-weight:500}@media print{body{background:#fff}.rc{border:1px solid #999;margin:0;box-shadow:none}.noprint{display:none!important}}</style></head>
<body><div class="noprint text-center mt-3"><button class="btn btn-success" onclick="print()">Print / Save as PDF</button> <a class="btn btn-outline-secondary" href="<?= BASE .
    ($u['role'] === 'admin' ? '/admin/billing.php' : '/faculty/payments.php') ?>">Back</a></div>
<article class="rc"><div class="d-flex align-items-center gap-3 border-bottom pb-3 mb-3"><img class="lg" src="<?= $A ?>/images/umak-logo.png" alt="University of Makati"><div class="flex-grow-1 text-center"><div class="small text-muted">UNIVERSITY OF MAKATI</div><h1>COLLEGE OF COMPUTING AND INFORMATION SCIENCES</h1><div class="small">CCIS Connect · Digital Water Utility Payment</div></div><img class="lg" src="<?= $A ?>/images/ccis-logo.png" alt="CCIS"></div>
<h2 class="h5 text-center mb-4">OFFICIAL RECEIPT</h2><div class="stamp" aria-label="Status: Paid">PAID</div>
<table class="table"><?php foreach ($rows as $k => $v) {
    echo '<tr><th scope="row">' . e($k) . '</th><td>' . e($v) . '</td></tr>';
} ?><tr><th scope="row">Status</th><td>PAID (verified with payment provider)</td></tr></table>
<div class="text-end"><div class="small text-muted">Amount Paid</div><div class="amt"><?= peso(
    $p['amount'],
) ?></div></div>
<p class="small text-muted mt-4 mb-0 text-center">This is a system-generated receipt and is valid without signature. Verify authenticity by receipt number <?= e(
    $no,
) ?> with the CCIS Office.</p></article></body></html>
