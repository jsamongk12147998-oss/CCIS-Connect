<?php require '../../inc/bootstrap.php';
require_once '../../inc/social.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
function out($a, $c = 200)
{
    http_response_code($c);
    echo json_encode($a);
    exit();
}
$u = require_login();
if (
    $_SERVER['REQUEST_METHOD'] !== 'POST' ||
    !hash_equals(csrf(), (string) ($_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')))
) {
    out(['error' => 'Your session expired. Please refresh the page.'], 419);
}
$a = (string) ($_POST['action'] ?? '');
$pid = (int) ($_POST['post_id'] ?? 0);
$post = $pid ? q("SELECT * FROM posts WHERE id=? AND status='visible'", [$pid])->fetch() : null;
$cnt = fn($t) => q("SELECT COUNT(*) FROM $t WHERE post_id=?" . ($t === 'comments' ? " AND status='visible'" : ''), [$pid])->fetchColumn();
if ($a === 'list') {
    $r = fetch_posts((int) ($_POST['before'] ?? 0), 11, $u['id'], 0, 0, (string) ($_POST['type'] ?? ''));
    $more = count($r) > 10;
    $r = array_slice($r, 0, 10);
    out([
        'html' => implode('', array_map(fn($p) => render_post($p, $u), $r)),
        'last' => $r ? end($r)['id'] : 0,
        'more' => $more,
    ]);
}
if (!$post) {
    out(['error' => 'The requested record does not exist.'], 404);
}
switch ($a) {
    case 'react':
        $t = $_POST['type'] ?? '';
        if (!isset(REACTS[$t])) {
            out(['error' => 'Invalid reaction.'], 400);
        }
        $cur = q('SELECT reaction_type FROM post_reactions WHERE post_id=? AND user_id=?', [
            $pid,
            $u['id'],
        ])->fetchColumn();
        if ($cur === $t) {
            q('DELETE FROM post_reactions WHERE post_id=? AND user_id=?', [$pid, $u['id']]);
            $mine = '';
        } else {
            q(
                'INSERT INTO post_reactions(post_id,user_id,reaction_type) VALUES(?,?,?) ON DUPLICATE KEY UPDATE reaction_type=VALUES(reaction_type)',
                [$pid, $u['id'], $t],
            );
            $mine = $t;
            if (!$cur && $post['user_id'] != $u['id']) {
                notify(
                    $post['user_id'],
                    'New reaction',
                    $u['name'] . ' reacted to your post.',
                    'reaction',
                    '/feed.php?post=' . $pid,
                );
            }
        }
        $rt = q('SELECT GROUP_CONCAT(t ORDER BY n DESC) FROM (SELECT reaction_type t,COUNT(*) n FROM post_reactions WHERE post_id=? GROUP BY reaction_type) x', [$pid])->fetchColumn();
        out(['rc' => (int) $cnt('post_reactions'), 'mine' => $mine, 'icons' => react_icons($rt)]);
    case 'comments':
        $r = q(
            'SELECT c.*,u.first_name,u.last_name,u.profile_photo FROM comments c JOIN users u ON u.id=c.user_id WHERE c.post_id=? AND c.status="visible" ORDER BY c.id LIMIT 200',
            [$pid],
        )->fetchAll();
        out(['html' => implode('', array_map(fn($c) => render_comment($c, $u), $r))]);
    case 'comment':
        $c = trim((string) ($_POST['content'] ?? ''));
        if (
            q(
                'SELECT COUNT(*) FROM comments WHERE user_id=? AND created_at>NOW()-INTERVAL 1 MINUTE',
                [$u['id']],
            )->fetchColumn() >= 15
        ) {
            out(['error' => 'You are commenting too quickly. Please wait a moment.'], 429);
        }
        if ($c === '' || mb_strlen($c) > 1000) {
            out(['error' => 'Comment must be 1-1000 characters.'], 400);
        }
        q('INSERT INTO comments(post_id,user_id,content) VALUES(?,?,?)', [$pid, $u['id'], $c]);
        $newId = (int) db()->lastInsertId(); // read before log_activity() inserts its own row
        if ($post['user_id'] != $u['id']) {
            notify(
                $post['user_id'],
                'New comment',
                $u['name'] . ' commented on your post.',
                'comment',
                '/feed.php?post=' . $pid,
            );
        }
        log_activity('comment_created', 'Post ' . $pid);
        $row = q(
            'SELECT c.*,u.first_name,u.last_name,u.profile_photo FROM comments c JOIN users u ON u.id=c.user_id WHERE c.id=?',
            [$newId],
        )->fetch();
        out(['html' => render_comment($row, $u), 'cc' => (int) $cnt('comments')]);
    case 'delete_comment':
        $c = q("SELECT * FROM comments WHERE id=? AND post_id=? AND status='visible'", [
            (int) ($_POST['comment_id'] ?? 0),
            $pid,
        ])->fetch();
        if (!$c || ($c['user_id'] != $u['id'] && $u['role'] !== 'admin')) {
            out(['error' => 'You are not authorized to do that.'], 403);
        }
        q("UPDATE comments SET status='deleted',moderated_by=?,moderated_at=NOW() WHERE id=?", [$u['id'], $c['id']]);
        log_activity('comment_deleted', 'Comment ' . $c['id']);
        out(['cc' => (int) $cnt('comments')]);
    case 'delete_post':
        if ($post['user_id'] != $u['id'] && $u['role'] !== 'admin') {
            out(['error' => 'You are not authorized to do that.'], 403);
        }
        // Soft delete: admins can review and restore it under Moderation.
        q("UPDATE posts SET status='deleted',moderated_by=?,moderated_at=NOW() WHERE id=?", [$u['id'], $pid]);
        log_activity($post['user_id'] == $u['id'] ? 'post_deleted' : 'post_moderated', 'Post ' . $pid);
        out(['ok' => 1]);
    case 'report_post':
    case 'report_comment':
        $isC = $a === 'report_comment';
        $tid = $isC ? (int) ($_POST['comment_id'] ?? 0) : $pid;
        $own = $isC ? q('SELECT user_id FROM comments WHERE id=? AND post_id=?', [$tid, $pid])->fetchColumn() : $post['user_id'];
        if (!$own || $own == $u['id']) {
            out(['error' => 'You cannot report this content.'], 400);
        }
        $why = mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 255);
        if ($why === '') {
            out(['error' => 'Please tell us why you are reporting this.'], 400);
        }
        $ins = q('INSERT IGNORE INTO reports(reporter_id,target_type,target_id,reason) VALUES(?,?,?,?)', [$u['id'], $isC ? 'comment' : 'post', $tid, $why]);
        if ($ins->rowCount()) {
            foreach (q("SELECT id FROM users WHERE role='admin' AND status='active'")->fetchAll() as $ad) {
                notify($ad['id'], 'Content reported', 'A ' . ($isC ? 'comment' : 'post') . ' was reported for review.', 'security', '/admin/moderation.php');
            }
            log_activity('content_reported', ($isC ? 'Comment ' : 'Post ') . $tid);
        }
        out(['ok' => 1]);
}
out(['error' => 'Unknown action.'], 400);
