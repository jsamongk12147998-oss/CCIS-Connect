<?php require 'inc/bootstrap.php';
$u = require_login();
$uid = (int) $u['id'];
$adm = $u['role'] === 'admin';
const EVT = ['meeting' => 'Faculty meeting', 'seminar' => 'Seminar', 'webinar' => 'Webinar', 'workshop' => 'Workshop', 'presentation' => 'Research presentation', 'training' => 'Training', 'university' => 'University activity', 'other' => 'Other'];
$dt = function ($s) {
    $t = strtotime(str_replace('T', ' ', (string) $s));
    return $t ? date('Y-m-d H:i:s', $t) : null;
};
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string) ($_POST['act'] ?? '');
    $eid = (int) ($_POST['id'] ?? 0);
    $ev = $eid ? q('SELECT * FROM events WHERE id=?', [$eid])->fetch() : null;
    if ($act === 'rsvp') {
        $st = (string) ($_POST['status'] ?? '');
        if (!$ev || $ev['status'] !== 'published') {
            abort(404);
        }
        if ($st === 'none') {
            q('DELETE FROM event_attendees WHERE event_id=? AND user_id=?', [$eid, $uid]);
        } elseif (in_array($st, ['going', 'interested'], true)) {
            q('INSERT INTO event_attendees(event_id,user_id,status) VALUES(?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status)', [$eid, $uid, $st]);
        }
        go('/events.php?id=' . $eid);
    }
    if (!$adm) {
        abort(403);
    }
    if ($act === 'save') {
        $d = fn($k, $n) => mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n);
        $start = $dt($_POST['starts_at'] ?? '');
        $end = ($_POST['ends_at'] ?? '') !== '' ? $dt($_POST['ends_at']) : null;
        $type = isset(EVT[$_POST['event_type'] ?? '']) ? $_POST['event_type'] : 'other';
        if ($d('title', 150) === '' || !$start || ($end && $end < $start)) {
            flash('Title and a valid start date are required, and the end must be after the start.', 'danger');
            go('/events.php?' . ($eid ? 'edit=' . $eid : 'new=1'));
        }
        $args = [$d('title', 150), mb_substr(trim((string) ($_POST['description'] ?? '')), 0, 4000), $type, $start, $end, $d('location', 160), $d('organizer', 120) ?: 'CCIS Administration'];
        if ($ev) {
            q('UPDATE events SET title=?,description=?,event_type=?,starts_at=?,ends_at=?,location=?,organizer=? WHERE id=?', array_merge($args, [$eid]));
            log_activity('event_updated', $args[0]);
            flash('Event updated.');
        } else {
            q('INSERT INTO events(title,description,event_type,starts_at,ends_at,location,organizer,created_by) VALUES(?,?,?,?,?,?,?,?)', array_merge($args, [$uid]));
            $eid = (int) db()->lastInsertId();
            foreach (q("SELECT id FROM users WHERE role='faculty' AND status='active'")->fetchAll() as $f) {
                notify($f['id'], 'New event: ' . mb_substr($args[0], 0, 80), date('M j, g:i A', strtotime($start)) . ' · ' . ($args[5] ?: 'TBA'), 'event', '/events.php?id=' . $eid);
            }
            log_activity('event_created', $args[0]);
            flash('Event published and faculty notified.');
        }
        go('/events.php?id=' . $eid);
    }
    if ($ev && $act === 'cancel') {
        q("UPDATE events SET status=IF(status='cancelled','published','cancelled') WHERE id=?", [$eid]);
        log_activity('event_status_changed', $ev['title']);
        flash('Event updated.');
        go('/events.php?id=' . $eid);
    }
    if ($ev && $act === 'delete') {
        q('DELETE FROM events WHERE id=?', [$eid]);
        log_activity('event_deleted', $ev['title']);
        flash('Event deleted.');
        go('/events.php');
    }
    abort(400);
}
$counts = "(SELECT COUNT(*) FROM event_attendees a WHERE a.event_id=e.id AND a.status='going') going,(SELECT COUNT(*) FROM event_attendees a WHERE a.event_id=e.id AND a.status='interested') interested,(SELECT status FROM event_attendees a WHERE a.event_id=e.id AND a.user_id=$uid) mine";
$rsvp = function ($e) {
    if ($e['status'] !== 'published') {
        return '<span class="bdg bad">' . ico('ban') . ' Cancelled</span>';
    }
    $b = fn($s, $l, $ic) => '<form method="post" class="d-inline" data-noload>' . csrf_field() . '<input type="hidden" name="act" value="rsvp"><input type="hidden" name="id" value="' . $e['id'] . '"><input type="hidden" name="status" value="' . ($e['mine'] === $s ? 'none' : $s) . '"><button class="btn btn-sm ' . ($e['mine'] === $s ? 'btn-success' : 'btn-outline-success') . '" aria-pressed="' . ($e['mine'] === $s ? 'true' : 'false') . '">' . ico($ic) . ' ' . $l . '</button></form> ';
    return $b('interested', 'Interested', 'star') . $b('going', 'Going', 'circle-check');
};
$card = function ($e) use ($rsvp) {
    $t = strtotime($e['starts_at']);
    return '<article class="card evc"><div class="dt"><i>' . strtoupper(date('M', $t)) . '</i><b>' . date('j', $t) . '</b></div><div style="min-width:0;flex:1"><div class="d-flex flex-wrap gap-2 align-items-center"><a class="nm" href="' . BASE . '/events.php?id=' . $e['id'] . '"><b>' . e($e['title']) . '</b></a><span class="bdg">' . e(EVT[$e['event_type']] ?? 'Event') . '</span></div>' .
        '<div class="ev-meta"><span>' . ico('clock') . ' ' . date('D, M j · g:i A', $t) . ($e['ends_at'] ? ' – ' . date('g:i A', strtotime($e['ends_at'])) : '') . '</span><span>' . ico('location-dot') . ' ' . e($e['location'] ?: 'To be announced') . '</span><span>' . ico('user-tie') . ' ' . e($e['organizer']) . '</span></div>' .
        ($e['description'] ? '<div class="small text-muted">' . e(mb_strimwidth($e['description'], 0, 150, '…')) . '</div>' : '') .
        '<div class="d-flex flex-wrap align-items-center gap-2 mt-2"><small class="text-muted">' . (int) $e['going'] . ' Going · ' . (int) $e['interested'] . ' Interested</small><span class="ms-auto d-flex gap-1 flex-wrap"><a class="btn btn-sm btn-light" href="' . BASE . '/events.php?id=' . $e['id'] . '">View Event</a>' . $rsvp($e) . '</span></div></div></article>';
};

// ---------- Create / edit form (admin) ----------
if ($adm && (isset($_GET['new']) || isset($_GET['edit']))) {
    $ev = isset($_GET['edit']) ? q('SELECT * FROM events WHERE id=?', [(int) $_GET['edit']])->fetch() : null;
    if (isset($_GET['edit']) && !$ev) {
        abort(404);
    }
    $v = fn($k, $d = '') => e($ev[$k] ?? $d);
    $loc = fn($k) => $ev && $ev[$k] ? date('Y-m-d\TH:i', strtotime($ev[$k])) : '';
    head($ev ? 'Edit event' : 'Create event');
    echo page_header($ev ? 'Edit event' : 'Create event', 'Faculty are notified when a new event is published.');
    ?>
<section class="card p-3" style="max-width:760px"><form method="post" class="row g-2"><?= csrf_field() ?><input type="hidden" name="act" value="save"><input type="hidden" name="id" value="<?= (int) ($ev['id'] ?? 0) ?>">
<div class="col-md-8"><label class="small" for="t">Title</label><input id="t" name="title" class="form-control" maxlength="150" value="<?= $v('title') ?>" required></div>
<div class="col-md-4"><label class="small" for="ty">Type</label><select id="ty" name="event_type" class="form-select"><?php foreach (EVT as $k => $l) { echo '<option value="' . $k . '"' . (($ev['event_type'] ?? '') === $k ? ' selected' : '') . '>' . e($l) . '</option>'; } ?></select></div>
<div class="col-md-6"><label class="small" for="s">Starts</label><input id="s" type="datetime-local" name="starts_at" class="form-control" value="<?= $loc('starts_at') ?>" required></div>
<div class="col-md-6"><label class="small" for="en">Ends (optional)</label><input id="en" type="datetime-local" name="ends_at" class="form-control" value="<?= $loc('ends_at') ?>"></div>
<div class="col-md-6"><label class="small" for="l">Location</label><input id="l" name="location" class="form-control" maxlength="160" value="<?= $v('location') ?>" placeholder="Faculty Room / Zoom"></div>
<div class="col-md-6"><label class="small" for="o">Organizer</label><input id="o" name="organizer" class="form-control" maxlength="120" value="<?= $v('organizer', 'CCIS Administration') ?>"></div>
<div class="col-12"><label class="small" for="d">Description</label><textarea id="d" name="description" rows="4" class="form-control" maxlength="4000"><?= $v('description') ?></textarea></div>
<div class="col-12 d-flex gap-2"><button class="btn btn-success btn-sm"><?= $ev ? 'Save changes' : 'Publish event' ?></button><a class="btn btn-light btn-sm" href="<?= BASE ?>/events.php">Cancel</a></div></form></section>
<?php
    foot();
    exit();
}

// ---------- Event detail ----------
if (isset($_GET['ics'])) { // calendar export (RFC 5545), published events only
    $e = q("SELECT * FROM events WHERE id=? AND status='published'", [(int) $_GET['ics']])->fetch();
    if (!$e) {
        abort(404);
    }
    $esc = fn($v) => str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\\;', '\\,', '\\n', '\\n', '\\n'], (string) $v);
    $utc = fn($d) => gmdate('Ymd\THis\Z', strtotime($d));
    $end = $e['ends_at'] ?: date('Y-m-d H:i:s', strtotime($e['starts_at']) + 7200);
    $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//CCIS Connect//Events//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'BEGIN:VEVENT',
        'UID:event-' . (int) $e['id'] . '@ccis-connect', 'DTSTAMP:' . gmdate('Ymd\THis\Z'), 'DTSTART:' . $utc($e['starts_at']), 'DTEND:' . $utc($end),
        'SUMMARY:' . $esc($e['title']), 'DESCRIPTION:' . $esc($e['description']), 'LOCATION:' . $esc($e['location']),
        'BEGIN:VALARM', 'TRIGGER:-PT1H', 'ACTION:DISPLAY', 'DESCRIPTION:' . $esc($e['title']), 'END:VALARM', 'END:VEVENT', 'END:VCALENDAR'];
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: attachment; filename="event-' . (int) $e['id'] . '.ics"');
    echo implode("\r\n", array_map(fn($l) => mb_strlen($l) > 70 ? implode("\r\n ", mb_str_split($l, 70)) : $l, $lines)) . "\r\n";
    exit();
}
if (isset($_GET['id'])) {
    $e = q("SELECT e.*,$counts FROM events e WHERE e.id=?", [(int) $_GET['id']])->fetch();
    if (!$e) {
        abort(404);
    }
    $t = strtotime($e['starts_at']);
    $who = q("SELECT u.*,a.status st FROM event_attendees a JOIN users u ON u.id=a.user_id WHERE a.event_id=? ORDER BY a.status='going' DESC,a.id LIMIT 40", [$e['id']])->fetchAll();
    head($e['title']);
    ?>
<div class="lay"><div>
<nav aria-label="Breadcrumb" class="small mb-2"><a href="<?= BASE ?>/events.php">&larr; All events</a></nav>
<article class="card p-3"><div class="d-flex gap-3"><div class="dt"><i><?= strtoupper(date('M', $t)) ?></i><b><?= date('j', $t) ?></b></div><div style="min-width:0"><h1 class="h5 mb-1"><?= e($e['title']) ?></h1><span class="bdg"><?= e(EVT[$e['event_type']] ?? 'Event') ?></span></div></div>
<div class="ev-meta mt-3"><span><?= ico('clock') ?> <?= date('l, F j, Y · g:i A', $t) ?><?= $e['ends_at'] ? ' – ' . date('g:i A', strtotime($e['ends_at'])) : '' ?></span><span><?= ico('location-dot') ?> <?= e($e['location'] ?: 'To be announced') ?></span><span><?= ico('user-tie') ?> <?= e($e['organizer']) ?></span></div>
<p class="mt-2 mb-3"><?= nl2br(e($e['description'] ?: 'No description provided.')) ?></p>
<div class="d-flex flex-wrap align-items-center gap-2"><small class="text-muted"><b><?= (int) $e['going'] ?></b> Going · <b><?= (int) $e['interested'] ?></b> Interested</small><span class="ms-auto d-flex gap-1 flex-wrap"><?= $rsvp($e) ?><?= bookmark_btn('event', $e['id']) ?><a class="btn btn-sm btn-outline-secondary" href="?ics=<?= (int) $e['id'] ?>"><?= ico('calendar-plus') ?> Add to calendar</a>
<?php if ($adm) {
    echo '<a class="btn btn-sm btn-outline-secondary" href="?edit=' . $e['id'] . '">' . ico('pen') . ' Edit</a>';
    foreach (['cancel' => [$e['status'] === 'cancelled' ? 'Reopen' : 'Cancel event', 'ban', 'Change this event\'s status?'], 'delete' => ['Delete', 'trash', 'Permanently delete this event and its responses?']] as $a => [$l, $i, $m]) {
        echo '<form method="post" class="d-inline" data-noload data-confirm="' . e($m) . '" data-ok-label="' . e($l) . '">' . csrf_field() . '<input type="hidden" name="act" value="' . $a . '"><input type="hidden" name="id" value="' . $e['id'] . '"><button class="btn btn-sm btn-outline-danger">' . ico($i) . ' ' . e($l) . '</button></form>';
    }
} ?></span></div></article>
<section class="card p-3 mt-2"><h2 class="h6">Who is attending</h2>
<?php foreach ($who as $x) {
    echo '<a class="mini" href="' . BASE . '/profile.php?id=' . $x['id'] . '">' . avatar($x, 'av-sm') . '<div class="t"><b>' . e($x['first_name'] . ' ' . $x['last_name']) . '</b><small>' . e($x['position']) . '</small></div><span class="bdg ' . ($x['st'] === 'going' ? 'ok' : '') . '">' . ucfirst($x['st']) . '</span></a>';
}
echo $who ? '' : '<p class="empty">No responses yet. Be the first to respond.</p>'; ?></section></div>
<?= rail(['events', 'announcements']) ?></div>
<?php
    foot();
    exit();
}

// ---------- List ----------
$tab = in_array($_GET['tab'] ?? '', ['past', 'mine'], true) ? $_GET['tab'] : 'upcoming';
$type = isset(EVT[$_GET['type'] ?? '']) ? $_GET['type'] : '';
$w = "e.status IN ('published','cancelled')";
$a = [];
if ($tab === 'upcoming') {
    $w .= " AND e.status='published' AND COALESCE(e.ends_at,e.starts_at+INTERVAL 2 HOUR)>=NOW()";
} elseif ($tab === 'past') {
    $w .= ' AND COALESCE(e.ends_at,e.starts_at+INTERVAL 2 HOUR)<NOW()';
} else {
    $w .= " AND e.status='published' AND EXISTS(SELECT 1 FROM event_attendees m WHERE m.event_id=e.id AND m.user_id=$uid)";
}
if ($type) {
    $w .= ' AND e.event_type=?';
    $a[] = $type;
}
$rows = q("SELECT e.*,$counts FROM events e WHERE $w ORDER BY e.starts_at " . ($tab === 'past' ? 'DESC' : 'ASC') . ' LIMIT 100', $a)->fetchAll();
head('Events');
echo page_header('CCIS Events', 'Meetings, seminars, workshops and university activities.', $adm ? '<a class="btn btn-success btn-sm" href="?new=1">' . ico('plus') . ' Create event</a>' : '');
?>
<div class="lay"><div>
<nav class="tabs" aria-label="Event lists"><a href="?" class="<?= $tab === 'upcoming' ? 'on' : '' ?>">Upcoming</a><a href="?tab=mine" class="<?= $tab === 'mine' ? 'on' : '' ?>">My events</a><a href="?tab=past" class="<?= $tab === 'past' ? 'on' : '' ?>">Past</a></nav>
<form class="card filters" aria-label="Filter events"><input type="hidden" name="tab" value="<?= e($tab) ?>"><select name="type" class="form-select form-select-sm" aria-label="Event type"><option value="">All types</option><?php foreach (EVT as $k => $l) { echo '<option value="' . $k . '"' . ($type === $k ? ' selected' : '') . '>' . e($l) . '</option>'; } ?></select><button class="btn btn-light btn-sm">Filter</button></form>
<?php
$month = '';
foreach ($rows as $e) {
    $m = date('F Y', strtotime($e['starts_at']));
    if ($m !== $month) {
        echo '<h2 class="h6 text-muted mt-3 mb-2">' . $m . '</h2>';
        $month = $m;
    }
    echo '<div class="mb-2">' . $card($e) . '</div>';
}
if (!$rows) {
    echo $tab === 'mine'
        ? empty_card('calendar-check', 'You have not responded to any events', 'Mark events as Going or Interested to keep track of them here.', ['See upcoming events', '?'])
        : empty_card('calendar', $tab === 'past' ? 'No past events' : 'No upcoming events', $adm ? 'Create the first event for CCIS faculty.' : 'Check back soon for meetings, seminars and workshops.', $adm ? ['Create event', '?new=1'] : null);
}
?>
</div><?= rail(['announcements', 'discussions']) ?></div>
<?php foot();
