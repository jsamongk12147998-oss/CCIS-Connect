<?php
/** POST /api/bookmarks.php  type=post|research|discussion|event  id=N  -> toggles; returns {saved:bool}. */
require '../inc/bootstrap.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$u = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    abort(405, 'Method not allowed.');
}
csrf_check();
if (!rate_ok('bookmark', 60, 60, $u['id'])) {
    abort(429);
}
$type = (string) ($_POST['type'] ?? '');
$id = (int) ($_POST['id'] ?? 0);
// Only content the user is allowed to see can be saved (same visibility rules as search).
$exists = [
    'post' => "SELECT 1 FROM posts WHERE id=? AND status='visible'",
    'research' => "SELECT 1 FROM research_projects WHERE id=? AND visibility='visible'",
    'discussion' => "SELECT 1 FROM discussion_threads WHERE id=? AND status='visible'",
    'event' => "SELECT 1 FROM events WHERE id=? AND status='published'",
][$type] ?? null;
if (!$exists || $id < 1 || !q($exists, [$id])->fetchColumn()) {
    abort(404, 'That item is not available.');
}
$had = q('DELETE FROM bookmarks WHERE user_id=? AND item_type=? AND item_id=?', [$u['id'], $type, $id])->rowCount();
if (!$had) {
    q('INSERT IGNORE INTO bookmarks(user_id,item_type,item_id) VALUES(?,?,?)', [$u['id'], $type, $id]);
}
echo json_encode(['saved' => !$had]);
