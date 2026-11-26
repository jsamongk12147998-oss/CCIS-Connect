<?php
require 'inc/bootstrap.php';
$u = require_login();
$uid = (int) $u['id']; // a user only ever sees their own collection: the id comes from the session, never from the request
$tab = isset(BM_TYPES[$_GET['type'] ?? '']) ? $_GET['type'] : 'all';
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$sort = ($_GET['sort'] ?? '') === 'oldest' ? 'oldest' : 'newest';
// Each content type has its own query. A failure in one type must never take the whole page down.
$sql = [
    'post' => "SELECT b.created_at saved_at,p.id,LEFT(p.content,140) title,CONCAT(a.first_name,' ',a.last_name) sub,CONCAT('/feed.php?post=',p.id) href FROM bookmarks b JOIN posts p ON p.id=b.item_id AND p.status='visible' JOIN users a ON a.id=p.user_id WHERE b.user_id=? AND b.item_type='post'",
    'research' => "SELECT b.created_at saved_at,r.id,r.title,COALESCE(NULLIF(r.area,''),'Research') sub,CONCAT('/research.php?id=',r.id) href FROM bookmarks b JOIN research_projects r ON r.id=b.item_id AND r.visibility='visible' WHERE b.user_id=? AND b.item_type='research'",
    'discussion' => "SELECT b.created_at saved_at,t.id,t.title,t.category sub,CONCAT('/discussions.php?id=',t.id) href FROM bookmarks b JOIN discussion_threads t ON t.id=b.item_id AND t.status='visible' WHERE b.user_id=? AND b.item_type='discussion'",
    'event' => "SELECT b.created_at saved_at,e.id,e.title,DATE_FORMAT(e.starts_at,'%b %e, %Y %l:%i %p') sub,CONCAT('/events.php?id=',e.id) href FROM bookmarks b JOIN events e ON e.id=b.item_id AND e.status='published' WHERE b.user_id=? AND b.item_type='event'",
];
// Housekeeping: drop bookmarks whose source row no longer exists at all (deleted content). Hidden/unpublished items are kept, just not listed.
$gone = ['post' => 'posts', 'research' => 'research_projects', 'discussion' => 'discussion_threads', 'event' => 'events'];
foreach ($gone as $k => $tbl) {
    try {
        q("DELETE b FROM bookmarks b LEFT JOIN $tbl s ON s.id=b.item_id WHERE b.user_id=? AND b.item_type=? AND s.id IS NULL", [$uid, $k]);
    } catch (Throwable $t) {
        error_log("[ccis] saved cleanup ($k) failed: " . $t->getMessage());
    }
}
$rows = [];
$failed = [];
foreach ($tab === 'all' ? array_keys($sql) : [$tab] as $k) {
    try {
        foreach (q($sql[$k] . ' ORDER BY b.created_at DESC LIMIT 200', [$uid])->fetchAll() as $r) {
            if ($q === '' || mb_stripos($r['title'] . ' ' . $r['sub'], $q) !== false) {
                $rows[] = $r + ['type' => $k];
            }
        }
    } catch (Throwable $t) {
        $failed[] = BM_TYPES[$k];
        error_log("[ccis] saved list ($k) failed: " . $t->getMessage());
    }
}
usort($rows, fn($a, $b) => $sort === 'oldest' ? strcmp($a['saved_at'], $b['saved_at']) : strcmp($b['saved_at'], $a['saved_at']));
head('Saved items');
echo page_header('Saved items', 'Posts, research, discussions and events you bookmarked. Only you can see this list.');
echo '<form class="card filters" method="get" aria-label="Filter saved items"><input class="form-control grow" name="q" value="' . e($q) . '" placeholder="Search saved items" aria-label="Search saved items" maxlength="80"><select class="form-select" name="type" aria-label="Type"><option value="">All types</option>';
foreach (BM_TYPES as $k => $l) {
    echo '<option value="' . $k . '"' . ($tab === $k ? ' selected' : '') . '>' . e($l) . '</option>';
}
echo '</select><select class="form-select" name="sort" aria-label="Sort"><option value="newest">Newest saved</option><option value="oldest"' . ($sort === 'oldest' ? ' selected' : '') . '>Oldest saved</option></select><button class="btn btn-success">Apply</button>' . ($q !== '' || $tab !== 'all' || $sort !== 'newest' ? '<a class="btn btn-outline-secondary" href="?">Reset</a>' : '') . '</form>';
if ($failed) {
    echo '<div class="alert alert-warning py-2 small" role="alert">Some saved ' . e(strtolower(implode(', ', $failed))) . ' could not be loaded right now.</div>';
}
if (!$rows) {
    $filtered = $q !== '' || $tab !== 'all';
    echo empty_card('bookmark', $filtered ? 'No saved items match' : 'No saved items yet', $filtered ? 'Try another keyword or clear the filters.' : 'Save useful content and it will appear here.', $filtered ? ['Clear filters', '?'] : ['Explore the feed', BASE . '/feed.php']);
} else {
    $ic = ['post' => 'pen', 'research' => 'flask', 'discussion' => 'comments', 'event' => 'calendar-days'];
    echo '<section class="card wg">';
    foreach ($rows as $r) {
        echo '<div class="mini sr-hit"><a class="d-flex gap-2 flex-grow-1 text-decoration-none text-reset" style="min-width:0" href="' . BASE . e($r['href']) . '"><span class="gi">' . ico($ic[$r['type']]) . '</span><div class="t"><b>' . e($r['title']) . '</b><small>' . e(BM_TYPES[$r['type']]) . ' · ' . e($r['sub']) . ' · saved ' . time_ago($r['saved_at']) . '</small></div></a>' .
            '<button type="button" class="btn btn-sm btn-light bm-btn on" data-bm="' . e($r['type']) . ':' . (int) $r['id'] . '" data-remove-row aria-label="Remove from saved">' . ico('xmark') . '</button></div>';
    }
    echo '</section>';
}
foot();
