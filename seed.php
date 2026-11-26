<?php // Run once: http://localhost/ccis-connect/seed.php  (DELETE after use). DEMO credentials only.
require 'inc/bootstrap.php';
if (!is_local()) {
    die('Seeding is disabled unless APP_ENV=local.');
}
if (q('SELECT COUNT(*) FROM users')->fetchColumn()) {
    die('Already seeded.');
}
$ins = fn($fid, $f, $l, $u, $pw, $r) => q(
    'INSERT INTO users(faculty_id,first_name,last_name,email,username,password,role,department,position) VALUES(?,?,?,?,?,?,?,?,?)',
    [
        $fid,
        $f,
        $l,
        "$u@ccis.edu.ph",
        $u,
        password_hash($pw, PASSWORD_DEFAULT),
        $r,
        'CCIS',
        'Faculty',
    ],
);
$ins('ADMIN-001', 'System', 'Administrator', 'admin', 'Admin@12345', 'admin');
$aid = db()->lastInsertId();
$names = [
    ['Juan', 'Dela Cruz', 'juan.delacruz'],
    ['Maria', 'Santos', 'maria.santos'],
    ['Jose', 'Reyes', 'jose.reyes'],
    ['Ana', 'Garcia', 'ana.garcia'],
    ['Pedro', 'Lopez', 'pedro.lopez'],
    ['Rosa', 'Cruz', 'rosa.cruz'],
    ['Luis', 'Ramos', 'luis.ramos'],
    ['Elena', 'Torres', 'elena.torres'],
];
q(
    'INSERT INTO water_bills(billing_period,total_bill,due_date,description,created_by) VALUES(?,?,?,?,?)',
    ['September 2026', 2400, '2026-09-30', 'Office drinking water', $aid],
);
$w = db()->lastInsertId();
foreach ($names as $i => $n) {
    $ins(
        'CCIS-' . str_pad($i + 1, 3, '0', STR_PAD_LEFT),
        $n[0],
        $n[1],
        $n[2],
        'Faculty@12345',
        'faculty',
    );
    $id = db()->lastInsertId();
    q(
        'INSERT INTO faculty_bills(water_bill_id,faculty_id,amount_due,balance,due_date) VALUES(?,?,300,300,?)',
        [$w, $id, '2026-09-30'],
    );
    notify($id, 'New water bill', 'September 2026: ₱300.00', 'bill', '/faculty/billing.php');
}
q('INSERT INTO announcements(title,content,priority,created_by) VALUES(?,?,?,?)', [
    'Welcome to CCIS Connect',
    'Faculty meeting every first Monday.',
    'important',
    $aid,
]);
refresh_bills();
echo 'Seeded. Admin: admin / Admin@12345 | Faculty: juan.delacruz / Faculty@12345 — change these before real use. Delete seed.php.';
