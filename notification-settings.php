<?php
require 'inc/bootstrap.php';
$u = require_login();
const NPREF = [
    'connection' => ['Connections', 'Requests and accepted connections', 'user-group'],
    'comment' => ['Comments', 'Comments on your posts', 'comment'],
    'reaction' => ['Reactions', 'Reactions to your posts', 'thumbs-up'],
    'mention' => ['Mentions', 'When someone @mentions you', 'at'],
    'discussion' => ['Discussions', 'Replies in threads you follow', 'comments'],
    'announcement' => ['Announcements', 'New college announcements', 'bullhorn'],
    'event' => ['Events & reminders', 'Event updates and 24-hour reminders', 'calendar-day'],
    'research' => ['Research', 'Collaboration requests and project updates', 'flask'],
    'bill' => ['Billing', 'New bills and due dates', 'droplet'],
    'payment' => ['Payments', 'Payment receipts and refunds', 'receipt'],
];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $on = (array) ($_POST['on'] ?? []);
    foreach (array_keys(NPREF) as $k) {
        q('INSERT INTO notification_preferences(user_id,ntype,enabled) VALUES(?,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled)', [$u['id'], $k, in_array($k, $on, true) ? 1 : 0]);
    }
    flash('Notification settings saved.');
    go('/notification-settings.php');
}
$off = q('SELECT ntype FROM notification_preferences WHERE user_id=? AND enabled=0', [$u['id']])->fetchAll(PDO::FETCH_COLUMN);
head('Settings');
echo page_header('Settings', 'Choose which activity creates a notification and manage your account.');
echo '<div class="row g-3"><div class="col-lg-7"><form method="post" class="card panel">' . csrf_field() . '<div class="section-header"><h2 class="mb-0">Notifications</h2><span class="small text-muted">Security alerts are always on</span></div><fieldset><legend class="visually-hidden">Notification categories</legend>';
foreach (NPREF as $k => [$l, $d, $i]) {
    echo '<div class="form-check form-switch d-flex align-items-center gap-3 py-2 border-bottom"><input class="form-check-input flex-shrink-0 m-0" type="checkbox" role="switch" name="on[]" value="' . $k . '" id="np_' . $k . '"' . (in_array($k, $off, true) ? '' : ' checked') . '><label class="form-check-label flex-grow-1" for="np_' . $k . '"><b>' . ico($i, 'fa-fw text-success') . ' ' . e($l) . '</b><br><small class="text-muted">' . e($d) . '</small></label></div>';
}
echo '<div class="d-flex align-items-center gap-2 py-2 text-muted small">' . ico('shield-halved', 'fa-fw') . ' Sign-in, password and 2FA alerts cannot be turned off.</div></fieldset><div class="form-actions"><button class="btn btn-success">Save notification settings</button></div></form></div>';
$adm = $u['role'] === 'admin';
echo '<div class="col-lg-5"><section class="card panel"><h2>Account</h2>' .
    '<a class="mini sr-hit" href="' . BASE . '/profile.php?tab=edit"><span class="gi">' . ico('id-card') . '</span><div class="t"><b>Edit profile</b><small>Photo, headline, bio, skills and interests</small></div></a>' .
    '<a class="mini sr-hit" href="' . BASE . ($adm ? '/admin/security.php' : '/faculty/security.php') . '"><span class="gi">' . ico('lock') . '</span><div class="t"><b>Security Center</b><small>Password, two-factor authentication and sessions (asks for your password)</small></div></a>' .
    '<a class="mini sr-hit" href="' . BASE . '/saved.php"><span class="gi">' . ico('bookmark') . '</span><div class="t"><b>Saved items</b><small>Posts, research, discussions and events you saved</small></div></a>' .
    ($adm ? '' : '<a class="mini sr-hit" href="' . BASE . '/faculty/billing.php"><span class="gi">' . ico('peso-sign') . '</span><div class="t"><b>Billing &amp; payments</b><small>Bills, receipts and payment history</small></div></a>') .
    '</section></div></div>';
foot();
