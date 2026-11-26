<?php require 'inc/bootstrap.php';
$u = require_login();
$uid = (int) $u['id'];
$adm = $u['role'] === 'admin';
const DCATS = ['General CCIS', 'Research', 'Cybersecurity', 'Programming', 'Networking', 'AI', 'Teaching', 'Student Concerns', 'Faculty Development'];
$thread = fn($id) => q("SELECT t.*,u.first_name,u.last_name,u.position,u.profile_photo FROM discussion_threads t JOIN users u ON u.id=t.user_id WHERE t.id=? AND t.status='visible'", [(int) $id])->fetch();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string) ($_POST['act'] ?? '');
    $tid = (int) ($_POST['id'] ?? 0);
    if ($act === 'create') {
        $title = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 180);
        $body = trim((string) ($_POST['body'] ?? ''));
        $cat = in_array($_POST['category'] ?? '', DCATS, true) ? $_POST['category'] : DCATS[0];
        if ($title === '' || $body === '' || mb_strlen($body) > 5000) {
            flash('A title and message (up to 5000 characters) are required.', 'danger');
            go('/discussions.php?new=1');
        }
        if (q('SELECT COUNT(*) FROM discussion_threads WHERE user_id=? AND created_at>NOW()-INTERVAL 1 MINUTE', [$uid])->fetchColumn() >= 3) {
            flash('You are posting too quickly. Please wait a minute.', 'danger');
            go('/discussions.php');
        }
        q('INSERT INTO discussion_threads(user_id,category,title,body,last_reply_at) VALUES(?,?,?,?,NOW())', [$uid, $cat, $title, $body]);
        $tid = (int) db()->lastInsertId();
        q('INSERT IGNORE INTO discussion_follows(thread_id,user_id) VALUES(?,?)', [$tid, $uid]);
        log_activity('discussion_created', $title);
        flash('Discussion started.');
        go('/discussions.php?id=' . $tid);
    }
    $t = $thread($tid);
    if (!$t) {
        abort(404);
    }
    if ($act === 'reply') {
        $body = trim((string) ($_POST['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > 3000) {
            flash('Reply must be 1-3000 characters.', 'danger');
            go('/discussions.php?id=' . $tid . '#reply');
        }
        if (q('SELECT COUNT(*) FROM discussion_replies WHERE user_id=? AND created_at>NOW()-INTERVAL 1 MINUTE', [$uid])->fetchColumn() >= 10) {
            flash('You are replying too quickly. Please wait a moment.', 'danger');
            go('/discussions.php?id=' . $tid);
        }
        q('INSERT INTO discussion_replies(thread_id,user_id,body) VALUES(?,?,?)', [$tid, $uid, $body]);
        $rid = (int) db()->lastInsertId();
        q('UPDATE discussion_threads SET last_reply_at=NOW() WHERE id=?', [$tid]);
        q('INSERT IGNORE INTO discussion_follows(thread_id,user_id) VALUES(?,?)', [$tid, $uid]);
        $notified = [];
        foreach (q('SELECT user_id FROM discussion_follows WHERE thread_id=?', [$tid])->fetchAll(PDO::FETCH_COLUMN) as $f) {
            if ((int) $f !== $uid) {
                notify($f, 'New reply in a discussion', $u['name'] . ' replied to "' . mb_substr($t['title'], 0, 70) . '".', 'discussion', '/discussions.php?id=' . $tid . '#r' . $rid);
            }
        }
        log_activity('discussion_replied', 'Thread ' . $tid);
        go('/discussions.php?id=' . $tid . '#r' . $rid);
    }
    if ($act === 'follow') {
        $has = q('SELECT 1 FROM discussion_follows WHERE thread_id=? AND user_id=?', [$tid, $uid])->fetchColumn();
        $has ? q('DELETE FROM discussion_follows WHERE thread_id=? AND user_id=?', [$tid, $uid]) : q('INSERT IGNORE INTO discussion_follows(thread_id,user_id) VALUES(?,?)', [$tid, $uid]);
        go('/discussions.php?id=' . $tid);
    }
    if ($act === 'vote') {
        $type = ($_POST['target'] ?? '') === 'reply' ? 'reply' : 'thread';
        $target = $type === 'reply' ? (int) ($_POST['rid'] ?? 0) : $tid;
        if ($type === 'reply' && !q("SELECT 1 FROM discussion_replies WHERE id=? AND thread_id=? AND status='visible'", [$target, $tid])->fetchColumn()) {
            abort(404);
        }
        $del = q('DELETE FROM discussion_votes WHERE user_id=? AND target_type=? AND target_id=?', [$uid, $type, $target]);
        if (!$del->rowCount()) {
            q('INSERT IGNORE INTO discussion_votes(target_type,target_id,user_id) VALUES(?,?,?)', [$type, $target, $uid]);
        }
        go('/discussions.php?id=' . $tid . ($type === 'reply' ? '#r' . $target : ''));
    }
    if ($act === 'delete_thread' && ($adm || (int) $t['user_id'] === $uid)) {
        q("UPDATE discussion_threads SET status='deleted' WHERE id=?", [$tid]);
        log_activity($adm && (int) $t['user_id'] !== $uid ? 'discussion_moderated' : 'discussion_deleted', 'Thread ' . $tid);
        flash('Discussion deleted.');
        go('/discussions.php');
    }
    if ($act === 'delete_reply') {
        $rp = q("SELECT * FROM discussion_replies WHERE id=? AND thread_id=? AND status='visible'", [(int) ($_POST['rid'] ?? 0), $tid])->fetch();
        if ($rp && ($adm || (int) $rp['user_id'] === $uid)) {
            q("UPDATE discussion_replies SET status='deleted' WHERE id=?", [$rp['id']]);
            log_activity('discussion_reply_deleted', 'Reply ' . $rp['id']);
            flash('Reply deleted.');
        }
        go('/discussions.php?id=' . $tid);
    }
    abort(403);
}
$votes = fn($type, $id) => (int) q('SELECT COUNT(*) FROM discussion_votes WHERE target_type=? AND target_id=?', [$type, $id])->fetchColumn();
$voted = fn($type, $id) => (bool) q('SELECT 1 FROM discussion_votes WHERE target_type=? AND target_id=? AND user_id=?', [$type, $id, $uid])->fetchColumn();
$post = fn($act, $label, $extra = '', $cls = 'btn-light', $confirm = '') => '<form method="post" class="d-inline" data-noload' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field() . '<input type="hidden" name="act" value="' . $act . '">' . $extra . '<button class="btn btn-sm ' . $cls . '">' . $label . '</button></form> ';

// ---------- New thread ----------
if (isset($_GET['new'])) {
    head('Start a discussion');
    echo page_header('Start a discussion', 'Ask a question or share a topic with fellow CCIS faculty.');
    ?>
<section class="card p-3" style="max-width:760px"><form method="post" class="row g-2"><?= csrf_field() ?><input type="hidden" name="act" value="create">
<div class="col-md-4"><label class="small" for="c">Category</label><select id="c" name="category" class="form-select"><?php foreach (DCATS as $c) { echo '<option>' . e($c) . '</option>'; } ?></select></div>
<div class="col-md-8"><label class="small" for="t">Title</label><input id="t" name="title" class="form-control" maxlength="180" placeholder="Does anyone have recommendations for a cybersecurity research dataset?" required></div>
<div class="col-12"><label class="small" for="b">Details</label><textarea id="b" name="body" rows="6" class="form-control" maxlength="5000" required></textarea></div>
<div class="col-12 d-flex gap-2"><button class="btn btn-success btn-sm">Start discussion</button><a class="btn btn-light btn-sm" href="<?= BASE ?>/discussions.php">Cancel</a></div></form></section>
<?php
    foot();
    exit();
}

// ---------- Thread ----------
if (isset($_GET['id'])) {
    $t = $thread($_GET['id']);
    if (!$t) {
        abort(404);
    }
    $replies = q("SELECT r.*,u.first_name,u.last_name,u.position,u.profile_photo FROM discussion_replies r JOIN users u ON u.id=r.user_id WHERE r.thread_id=? AND r.status='visible' ORDER BY r.id LIMIT 300", [$t['id']])->fetchAll();
    $following = (bool) q('SELECT 1 FROM discussion_follows WHERE thread_id=? AND user_id=?', [$t['id'], $uid])->fetchColumn();
    $nf = (int) q('SELECT COUNT(*) FROM discussion_follows WHERE thread_id=?', [$t['id']])->fetchColumn();
    $tv = fn($type, $id, $extra) => $post('vote', ico('lightbulb') . ' Helpful <span class="bdg">' . $votes($type, $id) . '</span>', '<input type="hidden" name="id" value="' . $t['id'] . '">' . $extra, $voted($type, $id) ? 'btn-success' : 'btn-light');
    head($t['title']);
    ?>
<div class="lay"><div>
<nav class="small mb-2" aria-label="Breadcrumb"><a href="<?= BASE ?>/discussions.php">&larr; Discussions</a></nav>
<article class="card p-3"><span class="bdg info mb-1" style="width:fit-content"><?= e($t['category']) ?></span>
<div class="d-flex align-items-start gap-2"><h1 class="h5 mb-0 flex-grow-1"><?= e($t['title']) ?></h1><?= bookmark_btn('discussion', $t['id']) ?></div>
<div class="ph mb-2"><?= avatar($t, 'av-sm') ?><div class="who"><a class="nm" href="<?= BASE ?>/profile.php?id=<?= $t['user_id'] ?>"><b><?= e($t['first_name'] . ' ' . $t['last_name']) ?></b></a><small><?= e($t['position']) ?> · <?= time_ago($t['created_at']) ?></small></div></div>
<p><?= render_text($t['body']) ?></p>
<div class="d-flex flex-wrap gap-1 align-items-center">
<?= $tv('thread', $t['id'], '<input type="hidden" name="target" value="thread">') ?>
<?= $post('follow', ico($following ? 'bell-slash' : 'bell') . ($following ? ' Unfollow' : ' Follow') . ' <span class="bdg">' . $nf . '</span>', '<input type="hidden" name="id" value="' . $t['id'] . '">', $following ? 'btn-success' : 'btn-light') ?>
<a class="btn btn-sm btn-light" href="#reply"><?= ico('reply') ?> Reply</a>
<?= ($adm || (int) $t['user_id'] === $uid) ? $post('delete_thread', ico('trash') . ' Delete', '<input type="hidden" name="id" value="' . $t['id'] . '">', 'btn-outline-danger', 'Delete this discussion?') : '' ?></div></article>
<h2 class="h6 mt-3 mb-2"><?= count($replies) ?> repl<?= count($replies) == 1 ? 'y' : 'ies' ?></h2>
<?php
foreach ($replies as $r) {
    echo '<article class="card p-3 mb-2" id="r' . $r['id'] . '"><div class="ph mb-1">' . avatar($r, 'av-sm') . '<div class="who"><a class="nm" href="' . BASE . '/profile.php?id=' . $r['user_id'] . '"><b>' . e($r['first_name'] . ' ' . $r['last_name']) . '</b></a><small>' . e($r['position']) . ' · ' . time_ago($r['created_at']) . '</small></div></div><div>' . render_text($r['body']) . '</div><div class="mt-2">' .
        $tv('reply', $r['id'], '<input type="hidden" name="target" value="reply"><input type="hidden" name="rid" value="' . $r['id'] . '">') .
        (($adm || (int) $r['user_id'] === $uid) ? $post('delete_reply', ico('trash') . ' Delete', '<input type="hidden" name="id" value="' . $t['id'] . '"><input type="hidden" name="rid" value="' . $r['id'] . '">', 'btn-outline-danger', 'Delete this reply?') : '') . '</div></article>';
}
if (!$replies) {
    echo empty_card('comments', 'No replies yet', 'Be the first to share your thoughts.');
}
?>
<section class="card p-3 mt-2" id="reply"><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="reply"><input type="hidden" name="id" value="<?= $t['id'] ?>"><label class="small" for="rb">Your reply</label><textarea id="rb" name="body" rows="3" class="form-control mb-2" maxlength="3000" required></textarea><button class="btn btn-success btn-sm">Post reply</button></form></section>
</div><?= rail(['events', 'research']) ?></div>
<?php
    foot();
    exit();
}

// ---------- List ----------
$cat = in_array($_GET['cat'] ?? '', DCATS, true) ? $_GET['cat'] : '';
$sort = ($_GET['sort'] ?? '') === 'popular' ? 'popular' : 'recent';
$qs = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$w = "t.status='visible'";
$a = [];
if ($cat) { $w .= ' AND t.category=?'; $a[] = $cat; }
if ($qs !== '') { $w .= ' AND (t.title LIKE ? OR t.body LIKE ?)'; $l = '%' . addcslashes($qs, '%_\\') . '%'; array_push($a, $l, $l); }
$rows = q("SELECT t.*,u.first_name,u.last_name,u.profile_photo,(SELECT COUNT(*) FROM discussion_replies r WHERE r.thread_id=t.id AND r.status='visible') rc,(SELECT COUNT(*) FROM discussion_votes v WHERE v.target_type='thread' AND v.target_id=t.id) vc FROM discussion_threads t JOIN users u ON u.id=t.user_id WHERE $w ORDER BY " . ($sort === 'popular' ? 'rc DESC,vc DESC,' : '') . 'COALESCE(t.last_reply_at,t.created_at) DESC LIMIT 60', $a)->fetchAll();
$catCounts = q("SELECT category,COUNT(*) n FROM discussion_threads WHERE status='visible' GROUP BY category")->fetchAll(PDO::FETCH_KEY_PAIR);
head('Discussions');
echo page_header('Discussions', 'Ask questions, share ideas and help each other.', '<a class="btn btn-success btn-sm" href="?new=1">' . ico('plus') . ' Start discussion</a>');
?>
<div class="lay"><div>
<nav class="tabs" aria-label="Categories"><a href="?" class="<?= $cat === '' ? 'on' : '' ?>">All</a><?php foreach (DCATS as $c) { echo '<a href="?cat=' . urlencode($c) . '" class="' . ($cat === $c ? 'on' : '') . '">' . e($c) . (isset($catCounts[$c]) ? '<span class="n">' . (int) $catCounts[$c] . '</span>' : '') . '</a>'; } ?></nav>
<form class="card filters" role="search" aria-label="Search discussions"><input type="hidden" name="cat" value="<?= e($cat) ?>"><input class="form-control form-control-sm grow" name="q" value="<?= e($qs) ?>" placeholder="Search discussions..." aria-label="Search discussions"><select name="sort" class="form-select form-select-sm" aria-label="Sort"><option value="recent">Most recent activity</option><option value="popular"<?= $sort === 'popular' ? ' selected' : '' ?>>Most replies</option></select><button class="btn btn-light btn-sm">Apply</button></form>
<section class="card">
<?php
foreach ($rows as $t) {
    echo '<a class="thread" href="' . BASE . '/discussions.php?id=' . $t['id'] . '"><div class="cnt"><b>' . (int) $t['rc'] . '</b>repl' . ($t['rc'] == 1 ? 'y' : 'ies') . '</div><div style="min-width:0"><b>' . e($t['title']) . '</b><div class="small text-muted">' . e(mb_strimwidth($t['body'], 0, 110, '…')) . '</div><small class="text-muted"><span class="bdg info">' . e($t['category']) . '</span> ' . e($t['first_name'] . ' ' . $t['last_name']) . ' · ' . time_ago($t['last_reply_at'] ?: $t['created_at']) . ($t['vc'] ? ' · ' . ico('lightbulb') . ' ' . (int) $t['vc'] : '') . '</small></div></a>';
}
if (!$rows) {
    echo empty_state('comments', 'No discussions yet', 'Start a conversation with your fellow CCIS faculty.', ['Start Discussion', '?new=1']);
}
?></section></div><?= rail(['events', 'research']) ?></div>
<?php foot();
