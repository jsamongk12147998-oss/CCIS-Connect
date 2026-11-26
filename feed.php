<?php require 'inc/bootstrap.php';
$u = require_login();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $c = trim((string) ($_POST['content'] ?? ''));
    try {
        if (q('SELECT COUNT(*) FROM posts WHERE user_id=? AND created_at>NOW()-INTERVAL 1 MINUTE', [$u['id']])->fetchColumn() >= 5) {
            throw new Exception('You are posting too quickly. Please wait a minute.');
        }
        $t = (string) ($_POST['ptype'] ?? 'normal');
        $isAnn = $t === 'announcement' && $u['role'] === 'admin';
        $type = $isAnn ? 'announcement' : (isset(PTYPES[$t]) ? $t : 'normal');
        $link = clean_link($_POST['link_url'] ?? '');
        $img = save_image($_FILES['image'] ?? null);
        if ($c === '' && !$img && $link === '') {
            throw new Exception('Write something, add a link or attach a photo.');
        }
        if (mb_strlen($c) > 5000) {
            throw new Exception('Post is too long (5000 characters maximum).');
        }
        if ($isAnn) {
            $title = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 150);
            $pr = in_array($_POST['priority'] ?? '', ['normal', 'important', 'urgent'], true) ? $_POST['priority'] : 'normal';
            if ($title === '' || $c === '') {
                throw new Exception('Announcements need a title and a message.');
            }
            $npid = create_announcement($u['id'], $title, $c, $pr);
            if ($img || $link !== '') {
                q('UPDATE posts SET image_path=?,link_url=? WHERE id=?', [$img, $link ?: null, $npid]);
            }
        } else {
            q('INSERT INTO posts(user_id,content,image_path,post_type,link_url) VALUES(?,?,?,?,?)', [$u['id'], $c, $img, $type, $link ?: null]);
            $npid = (int) db()->lastInsertId();
            process_mentions($npid, $c, $u['id'], $u['name']);
            log_activity('post_created', $type);
        }
        flash($isAnn ? 'Announcement published.' : 'Posted.');
    } catch (Exception $x) {
        flash($x->getMessage(), 'danger');
    }
    go('/feed.php');
}
$row = q('SELECT * FROM users WHERE id=?', [$u['id']])->fetch();
send_event_reminders($u['id']);
$ft = isset(PTYPE_META[$_GET['type'] ?? '']) ? $_GET['type'] : '';
$linked = isset($_GET['post']) ? fetch_posts(0, 1, $u['id'], 0, (int) $_GET['post']) : [];
$posts = fetch_posts(0, 11, $u['id'], 0, 0, $ft);
$more = count($posts) > 10;
$posts = array_slice($posts, 0, 10);
$posts = array_values(array_filter($posts, fn($p) => !$linked || $p['id'] != $linked[0]['id']));
$pc = profile_completion($row);
$people = [];
foreach (q("SELECT first_name,last_name,position FROM users WHERE status='active' AND id<>? ORDER BY first_name LIMIT 500", [$u['id']])->fetchAll() as $r) {
    $people[] = ['n' => trim($r['first_name'] . ' ' . $r['last_name']), 'p' => (string) $r['position']];
}
page_script('feed.js');
head('Home');
$flt = '<div class="dropdown"><button class="btn btn-link text-decoration-none text-body fw-medium d-inline-flex align-items-center gap-1" id="fbtn" type="button" data-bs-toggle="dropdown" aria-expanded="false">' . e($ft ? PTYPE_META[$ft][0] : 'Latest') . ico('chevron-down', 'small') . '</button><ul class="dropdown-menu dropdown-menu-end" aria-labelledby="fbtn"><li><a class="dropdown-item' . ($ft === '' ? ' active' : '') . '" href="?">Latest</a></li>';
foreach (PTYPE_META as $k => [$l, $i]) {
    if ($k !== 'normal') {
        $flt .= '<li><a class="dropdown-item' . ($ft === $k ? ' active' : '') . '" href="?type=' . $k . '">' . ico($i, 'fa-fw') . '<span>' . e($l) . '</span></a></li>';
    }
}
$flt .= '</ul></div><a class="btn btn-success btn-sm" href="?compose=1">New post</a>';
echo page_header('Feed', '', $flt);
?>
<div class="lay"><div>
<section class="card welcome" aria-label="Welcome">
    <?= avatar($row, 'av-md') ?>
    <div style="min-width:0">
        <div class="tagline">Connect. Collaborate. Grow.</div>
        <h1><?= e(greeting()) ?>, <?= e($row['first_name']) ?></h1>
        <p>Your CCIS community at a glance.</p>
        <div class="meta"><?= e(trim(($row['position'] ?: 'Faculty') . ' · ' . ($row['department'] ?: 'CCIS') . ($row['specialization'] ? ' · ' . $row['specialization'] : ''), ' ·')) ?></div>
    </div>
    <?php if ($pc < 100) { ?><div class="pc"><a class="text-white fw-semibold" href="<?= BASE ?>/profile.php?tab=edit">Profile <?= $pc ?>% complete</a><div class="bar" role="progressbar" aria-label="Profile completion" aria-valuenow="<?= $pc ?>" aria-valuemin="0" aria-valuemax="100"><i style="width:<?= $pc ?>%"></i></div></div><?php } ?>
</section>

<section class="card composer" id="composer" aria-label="Create a post">
<div class="cmp-top"><?= avatar($row) ?><div class="flex-grow-1" style="min-width:0">
<form method="post" enctype="multipart/form-data"><?= csrf_field() ?>
<textarea name="content" rows="1" maxlength="5000" class="form-control" placeholder="Start a post" aria-label="Post content"></textarea>
<div class="cmp-types" role="radiogroup" aria-label="Post type">
<?php
foreach (PTYPES as $k => $l) {
    echo '<label><input type="radio" name="ptype" value="' . $k . '"' . ($k === 'normal' ? ' checked' : '') . '><span>' . ico(PTYPE_META[$k][1]) . ' ' . e($k === 'normal' ? 'Create Post' : $l) . '</span></label>';
}
if ($u['role'] === 'admin') {
    echo '<label><input type="radio" name="ptype" value="announcement"><span>' . ico('bullhorn') . ' Announcement</span></label>';
}
?></div>
<div class="cmp-extra" id="cx-ann"><div class="row g-2"><div class="col-sm-8"><input name="title" class="form-control form-control-sm" maxlength="150" placeholder="Announcement title" aria-label="Announcement title"></div><div class="col-sm-4"><select name="priority" class="form-select form-select-sm" aria-label="Priority"><option value="normal">Normal</option><option value="important">Important</option><option value="urgent">Urgent</option></select></div></div></div>
<div class="cmp-extra" id="cx-link"><input name="link_url" type="text" inputmode="url" class="form-control form-control-sm" maxlength="500" placeholder="Paste a link (optional)" aria-label="Link"></div>
<div class="cmp-extra" id="cx-file-w"><span class="bdg info"><?= ico('image') ?> <span id="cx-file"></span></span></div>
<div class="cmp-bar">
<button type="button" class="tool" data-tool="photo"><?= ico('image', 'text-success') ?> Photo</button>
<button type="button" class="tool" data-tool="link"><?= ico('link', 'text-success') ?> Link</button>
<button type="button" class="tool" data-tool="tag"><?= ico('at', 'text-success') ?> Tag faculty</button>
<input type="file" name="image" accept="image/jpeg,image/png,image/webp" hidden aria-label="Photo">
<button class="btn btn-success btn-sm ms-auto px-3">Post</button></div>
</form></div></div></section>



<div id="feed"><?php
foreach ($linked as $p) {
    echo render_post($p, $u);
}
foreach ($posts as $p) {
    echo render_post($p, $u);
}
if (!$posts && !$linked) {
    echo empty_card('newspaper', $ft ? 'No ' . strtolower(PTYPE_META[$ft][0]) . ' posts yet' : 'No posts yet', 'Start the conversation with your fellow CCIS faculty.', ['Create a post', '?compose=1']);
}
?></div>
<?php if ($more) {
    echo '<button id="more" class="btn btn-outline-success w-100 mb-3" data-last="' . end($posts)['id'] . '" data-type="' . e($ft) . '">Load more posts</button>';
} ?>
</div>
<?= rail(['events', 'announcements', 'suggested', 'discussions', 'research']) ?>
</div>
<script>window.MENTIONS=<?= json_encode($people, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<?php foot();
