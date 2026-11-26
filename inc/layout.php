<?php
/**
 * CCIS Connect application shell + reusable UI pieces.
 * head()/foot() wrap every authenticated page; rail() renders the right-hand "What's happening" widgets.
 */
require_once __DIR__ . '/social.php';

const NOTIF_ICONS = [
    'connection' => 'user-group',
    'reaction' => 'thumbs-up',
    'comment' => 'comment',
    'mention' => 'at',
    'announcement' => 'bullhorn',
    'bill' => 'droplet',
    'payment' => 'receipt',
    'event' => 'calendar-day',
    'security' => 'shield-halved',
    'research' => 'flask',
    'discussion' => 'comments',
];
/** Notification category tabs -> types. */
const NOTIF_CATS = [
    'connections' => ['connection'],
    'activity' => ['comment', 'reaction', 'mention', 'discussion'],
    'announcements' => ['announcement'],
    'events' => ['event'],
    'research' => ['research'],
    'security' => ['security'],
    'billing' => ['bill', 'payment'],
];

function ico($n, $extra = '')
{
    return '<i class="fa fa-' . e($n) . ($extra ? ' ' . e($extra) : '') . '" aria-hidden="true"></i>';
}
function is_admin()
{
    return (me()['role'] ?? '') === 'admin';
}
/** Friendly empty state. $btn = [label, href] optional. */
function empty_state($icon, $title, $text, $btn = null)
{
    return '<div class="empty-st">' .
        '<div class="ei">' . ico($icon) . '</div><h3>' . e($title) . '</h3><p>' . e($text) . '</p>' .
        ($btn ? '<a class="btn btn-success btn-sm" href="' . e($btn[1]) . '">' . e($btn[0]) . '</a>' : '') .
        '</div>';
}
function empty_card($icon, $title, $text, $btn = null)
{
    return '<div class="card">' . empty_state($icon, $title, $text, $btn) . '</div>';
}
function page_header($title, $sub = '', $actions = '')
{
    return '<div class="pghead"><div><h1>' . e($title) . '</h1>' . ($sub ? '<p>' . e($sub) . '</p>' : '') .
        '</div>' . ($actions ? '<div class="qa">' . $actions . '</div>' : '') . '</div>';
}
function priority_badge($p)
{
    return [
        'urgent' => '<span class="bdg bad">' . ico('triangle-exclamation') . ' Urgent</span>',
        'important' => '<span class="bdg warn">' . ico('circle-exclamation') . ' Important</span>',
    ][$p] ?? '<span class="bdg">' . ico('circle-info') . ' Normal</span>';
}
function greeting()
{
    $h = (int) date('G');
    return $h < 12 ? 'Good morning' : ($h < 18 ? 'Good afternoon' : 'Good evening');
}
/** 0-100 profile completeness. */
function profile_completion($u)
{
    $f = ['profile_photo', 'headline', 'bio', 'specialization', 'skills', 'research_interests', 'cover_photo', 'position'];
    $n = 0;
    foreach ($f as $k) {
        if (!empty($u[$k])) {
            $n++;
        }
    }
    return (int) round(($n / count($f)) * 100);
}
const BM_TYPES = ['post' => 'Posts', 'research' => 'Research', 'discussion' => 'Discussions', 'event' => 'Events'];
function is_bookmarked($type, $id)
{
    static $set;
    $u = me();
    if (!$u) {
        return false;
    }
    if ($set === null) {
        $set = [];
        try {
            foreach (q('SELECT item_type,item_id FROM bookmarks WHERE user_id=?', [$u['id']])->fetchAll() as $r) {
                $set[$r['item_type'] . ':' . $r['item_id']] = true;
            }
        } catch (Throwable $t) {
        }
    }
    return isset($set[$type . ':' . (int) $id]);
}
/** Save/unsave toggle (handled by app.js -> api/bookmarks.php). */
function bookmark_btn($type, $id, $cls = 'btn btn-sm btn-outline-secondary')
{
    $on = is_bookmarked($type, $id);
    return '<button type="button" class="' . $cls . ' bm-btn' . ($on ? ' on' : '') . '" data-bm="' . e($type) . ':' . (int) $id . '" aria-pressed="' . ($on ? 'true' : 'false') . '" aria-label="' . ($on ? 'Remove from saved' : 'Save for later') . '">' . ico($on ? 'bookmark' : 'bookmark', $on ? 'fa-solid' : 'fa-regular') . ' <span class="t">' . ($on ? 'Saved' : 'Save') . '</span></button>';
}
function unread_count($uid)
{
    return (int) q('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0', [$uid])->fetchColumn();
}
function pending_invites($uid)
{
    return (int) q("SELECT COUNT(*) FROM connections WHERE addressee_id=? AND status='pending'", [$uid])->fetchColumn();
}
function open_reports()
{
    try {
        return (int) q("SELECT COUNT(*) FROM reports WHERE status='open'")->fetchColumn();
    } catch (Throwable $t) {
        return 0;
    }
}

// ---------- Connections: "People you may know" ----------
/** @return array<int,int[]> user id => accepted connection ids */
function accepted_graph()
{
    static $g;
    if ($g === null) {
        $g = [];
        foreach (q("SELECT requester_id a,addressee_id b FROM connections WHERE status='accepted' LIMIT 20000")->fetchAll() as $r) {
            $g[$r['a']][$r['b']] = true;
            $g[$r['b']][$r['a']] = true;
        }
    }
    return $g;
}
function mutual_count($a, $b)
{
    $g = accepted_graph();
    return count(array_intersect_key($g[$a] ?? [], $g[$b] ?? []));
}
function conn_count($uid)
{
    return count(accepted_graph()[$uid] ?? []);
}
function csv_set($s)
{
    return array_values(array_filter(array_map(fn($x) => mb_strtolower(trim($x)), explode(',', (string) $s)), fn($x) => $x !== ''));
}
/** Suggest faculty by shared department, specialization, research interests and mutual connections. */
function pymk($uid, $limit = 3)
{
    $me = q('SELECT * FROM users WHERE id=?', [$uid])->fetch();
    if (!$me) {
        return [];
    }
    $linked = [$uid => 1];
    foreach (q('SELECT requester_id a,addressee_id b FROM connections WHERE requester_id=? OR addressee_id=?', [$uid, $uid])->fetchAll() as $r) {
        $linked[$r['a']] = $linked[$r['b']] = 1;
    }
    $mine = array_merge(csv_set($me['research_interests']), csv_set($me['skills']));
    $out = [];
    foreach (q("SELECT * FROM users WHERE role='faculty' AND status='active' AND id<>? LIMIT 500", [$uid])->fetchAll() as $c) {
        if (isset($linked[$c['id']])) {
            continue;
        }
        $mut = mutual_count($uid, $c['id']);
        $why = [];
        $s = $mut * 3;
        if ($mut) {
            $why[] = $mut . ' mutual connection' . ($mut > 1 ? 's' : '');
        }
        if ($me['specialization'] && strcasecmp($me['specialization'], (string) $c['specialization']) === 0) {
            $s += 3;
            $why[] = 'Same specialization';
        }
        if ($me['department'] && $me['department'] === $c['department']) {
            $s += 2;
            $why[] = 'Same department';
        }
        $shared = array_intersect($mine, array_merge(csv_set($c['research_interests']), csv_set($c['skills'])));
        if ($shared) {
            $s += 2 * count($shared);
            $why[] = 'Shared interests';
        }
        $c['score'] = $s;
        $c['why'] = $why ? implode(' · ', array_slice($why, 0, 2)) : 'CCIS faculty';
        $c['mutual'] = $mut;
        $out[] = $c;
    }
    usort($out, fn($x, $y) => [$y['score'], $y['id']] <=> [$x['score'], $x['id']]);
    return array_slice($out, 0, $limit);
}

// ---------- Event reminders (lazy, once per event per user) ----------
function send_event_reminders($uid)
{
    try {
        $rows = q(
            "SELECT e.id,e.title,e.starts_at FROM events e JOIN event_attendees a ON a.event_id=e.id AND a.user_id=? AND a.status='going' WHERE e.status='published' AND e.starts_at BETWEEN NOW() AND NOW()+INTERVAL 24 HOUR AND NOT EXISTS (SELECT 1 FROM event_reminders_sent r WHERE r.event_id=e.id AND r.user_id=?)",
            [$uid, $uid],
        )->fetchAll();
        foreach ($rows as $r) {
            q('INSERT IGNORE INTO event_reminders_sent(event_id,user_id) VALUES(?,?)', [$r['id'], $uid]);
            notify($uid, 'Event reminder', $r['title'] . ' starts ' . date('M j, g:i A', strtotime($r['starts_at'])) . '.', 'event', '/events.php?id=' . $r['id']);
        }
    } catch (Throwable $t) {
        error_log('[ccis] reminders: ' . $t->getMessage());
    }
}

// ---------- Right rail widgets ----------
function w_open($title, $link = null, $label = 'See all')
{
    return '<section class="card wg" aria-label="' . e($title) . '"><h2><span>' . e($title) . '</span>' .
        ($link ? '<a href="' . BASE . $link . '">' . e($label) . '</a>' : '') . '</h2>';
}
function widget_events($n = 3)
{
    $r = q("SELECT e.*,(SELECT COUNT(*) FROM event_attendees a WHERE a.event_id=e.id AND a.status='going') going FROM events e WHERE status='published' AND COALESCE(ends_at,starts_at+INTERVAL 2 HOUR)>=NOW() ORDER BY starts_at LIMIT " . (int) $n)->fetchAll();
    $h = w_open('Upcoming events', '/events.php');
    foreach ($r as $x) {
        $t = strtotime($x['starts_at']);
        $h .= '<a class="mini" href="' . BASE . '/events.php?id=' . $x['id'] . '"><div class="dt sm"><i>' . strtoupper(date('M', $t)) . '</i><b>' . date('j', $t) . '</b></div><div class="t"><b>' . e($x['title']) . '</b><small>' . date('D g:i A', $t) . ' · ' . e($x['location'] ?: 'TBA') . '</small></div></a>';
    }
    if (!$r) {
        $h .= '<p class="empty">No upcoming events yet.' . (is_admin() ? ' <a href="' . BASE . '/events.php?new=1">Create one</a>' : '') . '</p>';
    }
    return $h . '</section>';
}
function widget_announcements($n = 2)
{
    $r = q("SELECT p.id,p.content,p.created_at,a.title,COALESCE(a.priority,'normal') pr FROM posts p LEFT JOIN announcements a ON a.id=p.announcement_id WHERE p.post_type='announcement' AND p.status='visible' ORDER BY FIELD(COALESCE(a.priority,'normal'),'urgent','important','normal'), p.id DESC LIMIT " . (int) $n)->fetchAll();
    $h = w_open('Announcements', '/announcements.php');
    foreach ($r as $x) {
        $h .= '<a class="mini" href="' . BASE . '/announcements.php#a' . $x['id'] . '"><div class="t"><b>' . e($x['title'] ?: mb_strimwidth($x['content'], 0, 60, '…')) . '</b><small>' . priority_badge($x['pr']) . ' ' . time_ago($x['created_at']) . '</small></div></a>';
    }
    if (!$r) {
        $h .= '<p class="empty">No announcements yet.</p>';
    }
    return $h . '</section>';
}
function widget_discussions($n = 3)
{
    $r = q("SELECT t.id,t.title,t.category,(SELECT COUNT(*) FROM discussion_replies x WHERE x.thread_id=t.id AND x.status='visible') rc FROM discussion_threads t WHERE t.status='visible' ORDER BY COALESCE(t.last_reply_at,t.created_at) DESC LIMIT " . (int) $n)->fetchAll();
    $h = w_open('Active discussions', '/discussions.php');
    foreach ($r as $x) {
        $h .= '<a class="mini" href="' . BASE . '/discussions.php?id=' . $x['id'] . '"><div class="t"><b>' . e($x['title']) . '</b><small>' . e($x['category']) . ' · ' . (int) $x['rc'] . ' repl' . ($x['rc'] == 1 ? 'y' : 'ies') . '</small></div></a>';
    }
    if (!$r) {
        $h .= '<p class="empty">No discussions yet. <a href="' . BASE . '/discussions.php?new=1">Start one</a></p>';
    }
    return $h . '</section>';
}
function widget_research($n = 2)
{
    $r = q("SELECT id,title,area FROM research_projects WHERE visibility='visible' AND seeking_collaborators=1 ORDER BY id DESC LIMIT " . (int) $n)->fetchAll();
    $h = w_open('Looking for collaborators', '/research.php?collab=1');
    foreach ($r as $x) {
        $h .= '<a class="mini" href="' . BASE . '/research.php?id=' . $x['id'] . '"><div class="t"><b>' . e($x['title']) . '</b><small>' . e($x['area'] ?: 'Research') . '</small></div></a>';
    }
    if (!$r) {
        $h .= '<p class="empty">No open collaboration calls.</p>';
    }
    return $h . '</section>';
}
/** Current internal path (without BASE) for post-redirects. */
function back_path()
{
    $p = preg_replace('#^' . preg_quote(BASE, '#') . '#', '', $_SERVER['REQUEST_URI'] ?? '/feed.php');
    return preg_match('#^/[A-Za-z0-9._?=&/-]*$#', $p) ? $p : '/feed.php';
}
function widget_suggested($uid, $n = 3)
{
    $h = w_open('People you may know', '/directory.php');
    $r = pymk($uid, $n);
    foreach ($r as $x) {
        $h .= '<div class="mini">' . avatar($x, 'av-sm') . '<div class="t"><a class="nm" href="' . BASE . '/profile.php?id=' . $x['id'] . '"><b>' . e($x['first_name'] . ' ' . $x['last_name']) . '</b></a><small>' . e($x['why']) . '</small></div>' .
            '<form method="post" action="' . BASE . '/network.php">' . csrf_field() . '<input type="hidden" name="act" value="connect"><input type="hidden" name="id" value="' . (int) $x['id'] . '"><input type="hidden" name="back" value="' . e(back_path()) . '"><button class="btn btn-outline-success btn-sm" aria-label="Connect with ' . e($x['first_name']) . '">' . ico('user-plus') . '</button></form></div>';
    }
    if (!$r) {
        $h .= '<p class="empty">You are connected with everyone suggested. Browse the <a href="' . BASE . '/directory.php">directory</a>.</p>';
    }
    return $h . '</section>';
}
function widget_new_faculty($n = 3)
{
    $r = q("SELECT * FROM users WHERE role='faculty' AND status='active' ORDER BY id DESC LIMIT " . (int) $n)->fetchAll();
    $h = w_open('New faculty', '/directory.php');
    foreach ($r as $x) {
        $h .= '<a class="mini" href="' . BASE . '/profile.php?id=' . $x['id'] . '">' . avatar($x, 'av-sm') . '<div class="t"><b>' . e($x['first_name'] . ' ' . $x['last_name']) . '</b><small>Joined ' . date('M Y', strtotime($x['created_at'])) . '</small></div></a>';
    }
    return $h . '</section>';
}
/** Render the right rail. $which: widget keys in display order. */
function rail($which = ['events', 'announcements', 'suggested', 'discussions', 'research'])
{
    $u = me();
    $h = '<aside class="rail" aria-label="What\'s happening">';
    foreach ($which as $k) {
        $h .= match ($k) {
            'events' => widget_events(),
            'announcements' => widget_announcements(),
            'suggested' => widget_suggested($u['id']),
            'discussions' => widget_discussions(),
            'research' => widget_research(),
            'new' => widget_new_faculty(),
            default => '',
        };
    }
    return $h . '</aside>';
}

// ---------- Shell ----------
function head($title, $opts = [])
{
    $u = me();
    $adm = $u && $u['role'] === 'admin';
    $A = BASE . '/assets';
    $rel = ltrim(preg_replace('#^' . preg_quote(BASE, '#') . '#', '', parse_url($_SERVER['SCRIPT_NAME'] ?? '', PHP_URL_PATH)), '/');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf" content="' . ($u ? csrf() : '') . '"><meta name="base" content="' . e(BASE) . '"><meta name="theme-color" content="#0a5a3c"><title>' . e($title) . ' - CCIS Connect</title>' .
        '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' .
        '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">' .
        '<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">' .
        '<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">' .
        '<link href="' . $A . '/css/ui.css?v=4" rel="stylesheet"></head><body class="' . ($u ? 'app' : 'nosb') . '"><a class="skip-link" href="#main">Skip to content</a>';
    if ($u) {
        $unread = unread_count($u['id']);
        $row = q('SELECT * FROM users WHERE id=?', [$u['id']])->fetch() ?: [];
        $on = fn($paths) => in_array($rel, (array) $paths, true) ? ' on" aria-current="page' : '';
        $item = fn($path, $label, $icon, $paths = null, $badge = 0) => '<a href="' . BASE . '/' . $path . '" class="' . trim($on($paths ?? $path)) . '"' . '><i class="fa fa-' . $icon . '" aria-hidden="true"></i><span class="lbl">' . $label . '</span>' . ($badge ? '<span class="nbadge" aria-label="' . (int) $badge . ' new">' . ($badge > 99 ? '99+' : (int) $badge) . '</span>' : '') . '</a>';
        $inv = pending_invites($u['id']);
        $dash = $adm ? 'admin/dashboard.php' : 'faculty/dashboard.php';
        // Centre links of the top bar (existing pages only)
        $tl = [['feed.php', 'Home', ['feed.php']], [$dash, 'Dashboard', [$dash]], ['events.php', 'Events', ['events.php']], ['directory.php', 'Members', ['directory.php', 'network.php']], ['research.php', 'Research', ['research.php']], ['discussions.php', 'Discussions', ['discussions.php']]];
        $tn = '';
        foreach ($tl as [$h, $l, $ps]) {
            $tn .= '<a href="' . BASE . '/' . $h . '"' . (in_array($rel, $ps, true) ? ' class="on" aria-current="page"' : '') . '>' . $l . '</a>';
        }
        $qv = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
        $cat = array_map(null, ['all', 'unread', 'connections', 'activity', 'announcements', 'events', 'security'], ['All', 'Unread', 'People', 'Activity', 'News', 'Events', 'Security']);
        $mi = fn($href, $icon, $label) => '<li><a class="dropdown-item" href="' . BASE . $href . '">' . ico($icon, 'fa-fw') . '<span>' . $label . '</span></a></li>';
        echo '<header class="topbar" id="topbar">' .
            '<div class="tb-left"><button id="tg" class="tb-btn" type="button" aria-label="Open menu" aria-controls="sb" aria-expanded="false"><i class="fa fa-bars" aria-hidden="true"></i></button>' .
            '<button id="tgm" class="tb-btn tb-desk" type="button" aria-label="Collapse sidebar" aria-controls="sb"><i class="fa fa-bars-staggered" aria-hidden="true"></i></button></div>' .
            '<a class="tb-brand" href="' . BASE . '/feed.php" aria-label="CCIS Connect home"><img src="' . $A . '/images/ccis-logo.png" alt=""><span>CCIS <b>Connect</b></span></a>' .
            '<nav class="tb-nav" aria-label="Primary">' . $tn . '</nav>' .
            '<form class="gsearch" id="gsearch" role="search" action="' . BASE . '/search.php" method="get">' .
            '<button class="gs-back tb-btn" type="button" id="gsback" aria-label="Close search"><i class="fa fa-arrow-left" aria-hidden="true"></i></button>' .
            '<i class="fa fa-magnifying-glass gs-ico" aria-hidden="true"></i>' .
            '<input type="search" id="gsq" name="q" value="' . e($qv) . '" placeholder="Search CCIS Connect..." aria-label="Search CCIS Connect" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="gsug" maxlength="80" autocomplete="off" enterkeyhint="search">' .
            '<button class="gs-clear" id="gsclr" type="button" aria-label="Clear search"' . ($qv === '' ? ' hidden' : '') . '><i class="fa fa-xmark" aria-hidden="true"></i></button>' .
            '<div class="gs-sug" id="gsug" role="listbox" aria-label="Search suggestions" hidden></div></form>' .
            '<div class="tb-right">' .
            '<button class="tb-btn tb-sbtn" id="gsopen" type="button" aria-label="Open search" aria-controls="gsearch" aria-expanded="false"><i class="fa fa-magnifying-glass" aria-hidden="true"></i></button>' .
            '<div class="dropdown tb-create"><button class="btn btn-success tb-cta" id="cbtn" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-haspopup="menu">' . ico('plus') . '<span>Create</span></button>' .
            '<ul class="dropdown-menu dropdown-menu-end" aria-labelledby="cbtn">' .
            $mi('/feed.php?compose=1', 'pen-to-square', 'Post') . $mi('/discussions.php?new=1', 'comments', 'Discussion') . $mi('/research.php?new=1', 'flask', 'Research project') . ($adm ? $mi('/events.php?new=1', 'calendar-plus', 'Event') : '') . '</ul></div>' .
            '<a class="tb-btn tb-saved" href="' . BASE . '/saved.php" aria-label="Saved items" title="Saved items"><i class="fa fa-bookmark" aria-hidden="true"></i></a>' .
            '<div class="dropdown"><button class="tb-btn" id="nbtn" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Notifications"><i class="fa fa-bell" aria-hidden="true"></i><span id="ncount" hidden>0</span></button>' .
            '<div class="dropdown-menu dropdown-menu-end notif-menu"><div class="nf-head"><b>Notifications</b><button class="btn btn-link btn-sm p-0" id="nreadall" type="button">Mark all as read</button></div>' .
            '<div class="nf-tabs" role="tablist" aria-label="Notification categories">' .
            implode('', array_map(fn($c) => '<button type="button" role="tab" data-cat="' . $c[0] . '" aria-selected="' . ($c[0] === 'all' ? 'true' : 'false') . '">' . $c[1] . '</button>', $cat)) .
            '</div><div id="nlist" aria-live="polite"><div class="p-3"><div class="sk sk-line"></div><div class="sk sk-line w-75"></div><div class="sk sk-line w-50"></div></div></div>' .
            '<a class="nf-all" href="' . BASE . '/notifications.php">View all notifications</a></div></div>' .
            '<div class="dropdown"><button class="tb-btn" id="abtn" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Account menu">' . avatar($row ?: $u, 'av-sm') . '</button>' .
            '<ul class="dropdown-menu dropdown-menu-end" aria-labelledby="abtn"><li class="dd-head">' . e($u['name']) . '</li>' . $mi('/profile.php', 'id-card', 'My profile') . $mi('/saved.php', 'bookmark', 'Saved items') . $mi('/notification-settings.php', 'sliders', 'Notification settings') .
            ($adm ? $mi('/admin/security.php', 'lock', 'Security') : $mi('/faculty/security.php', 'lock', 'Security') . $mi('/faculty/billing.php', 'peso-sign', 'My billing')) .
            '<li><hr class="dropdown-divider"></li><li><a class="dropdown-item" href="' . BASE . '/auth/logout.php?t=' . e(csrf()) . '">' . ico('right-from-bracket', 'fa-fw') . '<span>Logout</span></a></li></ul></div></div></header>';
        echo '<aside id="sb" aria-label="Main navigation"><nav>';
        echo '<div class="sb-group first">Main</div>' . $item('feed.php', 'Feed', 'newspaper') . $item($dash, $adm ? 'Admin dashboard' : 'My dashboard', 'gauge-high') .
            '<div class="sb-group">Community</div>' . $item('directory.php', 'Faculty directory', 'user-group', ['directory.php', 'network.php'], $inv) . $item('discussions.php', 'Discussions', 'comments') . $item('events.php', 'Events', 'calendar-days') . $item('announcements.php', 'Announcements', 'bullhorn') .
            '<div class="sb-group">Academic</div>' . $item('research.php', 'Research', 'flask') . $item('saved.php', 'Saved items', 'bookmark');
        if ($adm) {
            echo '<div class="sb-group">Administration</div>' .
                $item('admin/faculty.php', 'Faculty management', 'users') .
                $item('admin/moderation.php', 'Moderation', 'shield-halved', null, open_reports()) .
                $item('admin/analytics.php', 'Analytics', 'chart-column') .
                $item('admin/billing.php', 'Billing', 'peso-sign') .
                $item('admin/security.php', 'Security', 'lock') .
                $item('admin/logs.php', 'Activity logs', 'clock-rotate-left');
        }
        echo '<div class="sb-group">Account</div>' . $item('profile.php', 'My profile', 'id-card') . $item('notifications.php', 'Notifications', 'bell', null, $unread) .
            ($adm ? '' : $item('faculty/security.php', 'Security', 'lock')) .
            ($adm ? '' : $item('faculty/billing.php', 'Billing & payments', 'peso-sign', ['faculty/billing.php', 'faculty/payments.php'])) . $item('notification-settings.php', 'Settings', 'sliders');
        echo '</nav><div class="sb-foot"><a class="sb-cta" href="' . BASE . '/feed.php?compose=1">' . ico('pen-to-square') . '<span class="lbl">New post</span></a></div></aside><div id="ov"></div>';
    }
    echo '<div class="content">';
    echo '<main id="main">';
    if ($fl = flash()) {
        echo '<div class="alert alert-' . e($fl[1]) . '" role="alert">' . e($fl[0]) . '</div>';
    }
}
function foot()
{
    $u = me();
    $A = BASE . '/assets';
    if ($u) {
        $rel = basename($_SERVER['SCRIPT_NAME'], '.php');
        $unread = unread_count($u['id']);
        $bn = fn($href, $label, $icon, $cur) => '<a href="' . BASE . $href . '" class="' . ($rel === $cur ? 'on' : '') . '"' . ($rel === $cur ? ' aria-current="page"' : '') . '><i class="fa fa-' . $icon . '" aria-hidden="true"></i>' . $label . '</a>';
        echo '</main></div><nav class="bnav" aria-label="Mobile navigation">' .
            $bn('/feed.php', 'Home', 'house', 'feed') .
            $bn('/directory.php', 'Network', 'user-group', 'directory') .
            '<a class="mk" href="' . BASE . '/feed.php?compose=1" aria-label="Create post"><span><i class="fa fa-plus" aria-hidden="true"></i></span></a>' .
            '<a href="' . BASE . '/notifications.php" class="' . ($rel === 'notifications' ? 'on' : '') . '"><i class="fa fa-bell" aria-hidden="true"></i>Alerts' . ($unread ? '<span class="nbadge">' . ($unread > 99 ? '99+' : $unread) . '</span>' : '') . '</a>' .
            $bn('/profile.php', 'Profile', 'id-card', 'profile') . '</nav>' .
            '<script>const CSRF=' . json_encode(csrf()) . ',BASEURL=' . json_encode(BASE) . ';</script>';
    } else {
        echo '</main></div>';
    }
    echo '<div id="toasts" class="toast-container position-fixed bottom-0 end-0 p-3" style="z-index:2000" aria-live="polite"></div><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="' . $A . '/js/validate.js?v=4"></script><script src="' . $A . '/js/app.js?v=4"></script>';
    foreach ($GLOBALS['page_scripts'] ?? [] as $s) {
        echo '<script src="' . $A . '/js/' . e($s) . '?v=4"></script>';
    }
    echo '</body></html>';
}
/** Pages register extra scripts: page_script('feed.js') before foot(). */
function page_script($f)
{
    $GLOBALS['page_scripts'][] = $f;
}

// ---------- Research card (used by profile + research hub) ----------
const RSTATUS = ['planning' => ['Planning', 'info'], 'ongoing' => ['Ongoing', 'ok'], 'completed' => ['Completed', '']];
const RKIND = ['project' => 'Project', 'publication' => 'Publication', 'opportunity' => 'Opportunity'];
function research_card($r, $members = null)
{
    [$sl, $sc] = RSTATUS[$r['status']] ?? ['', ''];
    return '<article class="card pcard"><div class="top"><div class="who"><a class="nm" href="' . BASE . '/research.php?id=' . $r['id'] . '"><b>' . e($r['title']) . '</b></a><small>' . e($r['area'] ?: 'Research') . ' · ' . e(RKIND[$r['kind']] ?? '') . '</small></div></div>' .
        '<div class="small text-muted">' . e(mb_strimwidth((string) $r['summary'], 0, 130, '…')) . '</div>' .
        ($members ? '<small class="text-muted">' . ico('users') . ' ' . e($members) . '</small>' : '') .
        '<div class="foot"><span class="bdg ' . $sc . '">' . e($sl) . '</span>' . ($r['seeking_collaborators'] ? '<span class="bdg gold">' . ico('handshake') . ' Seeking collaborators</span>' : '') .
        '<a class="btn btn-sm btn-outline-success ms-auto" href="' . BASE . '/research.php?id=' . $r['id'] . '">View Research</a></div></article>';
}
