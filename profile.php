<?php require 'inc/bootstrap.php';
$me = require_login();
$id = (int) ($_GET['id'] ?? $me['id']);
$p = q("SELECT * FROM users WHERE id=? AND status='active'", [$id])->fetch();
if (!$p) {
    abort(404);
}
$own = $id == $me['id'];
if ($own && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        $ph = save_image($_FILES['photo'] ?? null, 'profiles');
        $cv = save_image($_FILES['cover'] ?? null, 'covers');
        $f = fn($k, $n) => mb_substr(trim($_POST[$k] ?? ''), 0, $n);
        q(
            'UPDATE users SET headline=?,bio=?,specialization=?,skills=?,research_interests=?,profile_photo=COALESCE(?,profile_photo),cover_photo=COALESCE(?,cover_photo) WHERE id=?',
            [$f('headline', 160), $f('bio', 3000), $f('specialization', 160), $f('skills', 500), $f('research_interests', 500), $ph, $cv, $id],
        );
        log_activity('profile_updated');
        flash('Profile updated.');
    } catch (Exception $x) {
        flash($x->getMessage(), 'danger');
    }
    go('/profile.php');
}
$tabs = ['overview' => 'Overview', 'posts' => 'Posts', 'research' => 'Research', 'achievements' => 'Achievements', 'connections' => 'Connections'];
if ($own) {
    $tabs['edit'] = 'Edit profile';
}
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'overview';
$chips = fn($s) => implode('', array_map(fn($x) => '<span class="chip">' . e(trim($x)) . '</span>', array_slice(array_filter(explode(',', (string) $s), fn($x) => trim($x) !== ''), 0, 20))) ?: '<small class="text-muted">Not added yet.</small>';
$c = $own || $p['role'] === 'admin' ? null : conn_row($me['id'], $id);
$nPosts = (int) q("SELECT COUNT(*) FROM posts WHERE user_id=? AND status='visible'", [$id])->fetchColumn();
$nRes = (int) q("SELECT COUNT(*) FROM research_members WHERE user_id=? AND status='member'", [$id])->fetchColumn();
$nEv = (int) q("SELECT COUNT(*) FROM event_attendees WHERE user_id=? AND status='going'", [$id])->fetchColumn();
$nCon = conn_count($id);
$mut = $own ? 0 : mutual_count($me['id'], $id);
$base = '?id=' . $id . '&tab=';
if ($own && $tab === 'edit') {
    $base = '?tab=';
}
page_script('feed.js');
head($p['first_name'] . ' ' . $p['last_name']);
?>
<div class="lay"><div>
<section class="card pf">
<div class="cover" style="<?= $p['cover_photo'] ? 'background-image:url(' . BASE . '/uploads/covers/' . e($p['cover_photo']) . ')' : '' ?>" role="img" aria-label="Cover photo"></div>
<div class="pfb"><?= avatar($p, 'av-xl') ?>
<div class="info"><h2><?= e($p['first_name'] . ' ' . $p['last_name']) ?><?= $p['role'] === 'admin' ? ' <span class="bdg gold">' . ico('shield-halved') . ' CCIS Admin</span>' : '' ?></h2>
<div><?= e($p['headline'] ?: $p['position']) ?></div>
<small class="text-muted">College of Computing and Information Sciences<?= $p['department'] ? ' · ' . e($p['department']) : '' ?></small>
<?php if ($p['specialization']) { echo '<div class="mt-1 small">' . ico('bullseye', 'text-success') . ' ' . e($p['specialization']) . '</div>'; } ?>
<div class="mt-1 small text-muted"><?= ico('user-group') ?> <a href="<?= $base ?>connections"><?= $nCon ?> connection<?= $nCon == 1 ? '' : 's' ?></a><?= $mut ? ' · ' . $mut . ' mutual' : '' ?></div></div>
<div class="act"><?= $own ? '<a class="btn btn-outline-success btn-sm" href="?tab=edit">' . ico('pen') . ' Edit profile</a>' : ($p['role'] === 'admin' ? '' : conn_buttons($me['id'], $id, $c, '/profile.php?id=' . $id)) ?></div></div>
</section>
<nav class="tabs" aria-label="Profile sections">
<?php foreach ($tabs as $k => $l) {
    echo '<a href="' . ($k === 'edit' ? '?tab=edit' : '?id=' . $id . '&tab=' . $k) . '" class="' . ($tab === $k ? 'on' : '') . '"' . ($tab === $k ? ' aria-current="page"' : '') . '>' . e($l) . '</a>';
} ?></nav>
<?php
if ($tab === 'overview') {
    $recent = fetch_posts(0, 3, $me['id'], $id);
    echo '<section class="card p-3 mb-2"><h2 class="h6">About</h2><p class="mb-2">' . nl2br(e($p['bio'] ?: 'No biography yet.')) . '</p>' .
        '<dl class="kv mb-0"><dt>Position</dt><dd>' . e($p['position'] ?: '—') . '</dd><dt>Department</dt><dd>' . e($p['department'] ?: '—') . '</dd><dt>Specialization</dt><dd>' . e($p['specialization'] ?: '—') . '</dd><dt>Skills</dt><dd>' . $chips($p['skills']) . '</dd><dt>Research interests</dt><dd>' . $chips($p['research_interests']) . '</dd><dt>Email</dt><dd>' . e($p['email']) . '</dd><dt>Joined</dt><dd>' . date('F Y', strtotime($p['created_at'])) . '</dd></dl></section>';
    echo '<div class="row g-2 mb-2">' . implode('', array_map(fn($a) => '<div class="col-6 col-md-3"><a class="card stat text-reset" href="' . $base . $a[3] . '"><span class="ic ' . $a[2] . '">' . ico($a[1]) . '</span><div><small>' . $a[0][0] . '</small><b>' . $a[0][1] . '</b></div></a></div>', [
        [['Posts', $nPosts], 'pen', '', 'posts'], [['Connections', $nCon], 'user-group', 'blue', 'connections'], [['Research', $nRes], 'flask', 'teal', 'research'], [['Events going', $nEv], 'calendar-check', 'warn', 'overview'],
    ])) . '</div>';
    echo '<h2 class="h6 mt-3">Recent posts</h2><div id="feed">';
    foreach ($recent as $x) { echo render_post($x, $me); }
    echo $recent ? '' : empty_card('pen', 'No posts yet', $own ? 'Share an update with your colleagues.' : 'Nothing shared yet.', $own ? ['Create a post', BASE . '/feed.php?compose=1'] : null);
    echo '</div>';
} elseif ($tab === 'posts' || $tab === 'achievements') {
    $list = fetch_posts(0, 30, $me['id'], $id, 0, $tab === 'achievements' ? 'achievement' : '');
    echo '<div id="feed">';
    foreach ($list as $x) { echo render_post($x, $me); }
    if (!$list) {
        echo $tab === 'achievements'
            ? empty_card('award', 'No achievements yet', $own ? 'Share an achievement and it will appear here.' : 'No achievements shared yet.', $own ? ['Share an achievement', BASE . '/feed.php?compose=1'] : null)
            : empty_card('pen', 'No posts yet', $own ? 'Share your first update with CCIS.' : 'Nothing shared yet.', $own ? ['Create a post', BASE . '/feed.php?compose=1'] : null);
    }
    echo '</div>';
} elseif ($tab === 'research') {
    $rs = q("SELECT r.*,m.role FROM research_projects r JOIN research_members m ON m.project_id=r.id AND m.user_id=? AND m.status='member' WHERE r.visibility='visible' ORDER BY r.id DESC", [$id])->fetchAll();
    echo '<div class="grid-auto">';
    foreach ($rs as $r) { echo research_card($r); }
    echo '</div>';
    if (!$rs) {
        echo empty_card('flask', 'No research listed', $own ? 'Add a project or publication to the Research hub.' : 'No research projects yet.', $own ? ['Add research', BASE . '/research.php?new=1'] : null);
    }
} elseif ($tab === 'connections') {
    $g = array_keys(accepted_graph()[$id] ?? []);
    $us = $g ? q("SELECT * FROM users WHERE status='active' AND id IN (" . implode(',', array_map('intval', $g)) . ') ORDER BY first_name') ->fetchAll() : [];
    echo '<div class="grid-auto">';
    foreach ($us as $x) {
        echo '<article class="card pcard"><div class="top">' . avatar($x, 'av-md') . '<div class="who"><a class="nm" href="' . BASE . '/profile.php?id=' . $x['id'] . '"><b>' . e($x['first_name'] . ' ' . $x['last_name']) . '</b></a><small>' . e($x['position']) . '</small><small>' . e($x['department']) . '</small></div></div></article>';
    }
    echo '</div>';
    if (!$us) {
        echo empty_card('user-group', 'No connections yet', $own ? 'Connect with colleagues to build your network.' : 'No connections to show.', $own ? ['Find faculty', BASE . '/directory.php'] : null);
    }
} elseif ($tab === 'edit') { ?>
<section class="card p-3"><form method="post" enctype="multipart/form-data" class="row g-2"><?= csrf_field() ?>
<div class="col-12"><label class="small" for="f1">Professional headline</label><input id="f1" name="headline" class="form-control" maxlength="160" value="<?= e($p['headline']) ?>" placeholder="Associate Professor · Cybersecurity Researcher"></div>
<div class="col-md-6"><label class="small" for="f2">Specialization</label><input id="f2" name="specialization" class="form-control" maxlength="160" value="<?= e($p['specialization']) ?>"></div>
<div class="col-md-6"><label class="small" for="f3">Skills (comma-separated)</label><input id="f3" name="skills" class="form-control" maxlength="500" value="<?= e($p['skills']) ?>"></div>
<div class="col-12"><label class="small" for="f4">Research interests (comma-separated)</label><input id="f4" name="research_interests" class="form-control" maxlength="500" value="<?= e($p['research_interests']) ?>"></div>
<div class="col-12"><label class="small" for="f5">Biography</label><textarea id="f5" name="bio" rows="4" class="form-control" maxlength="3000"><?= e($p['bio']) ?></textarea></div>
<div class="col-md-6"><label class="small" for="f6">Profile photo</label><input id="f6" type="file" name="photo" class="form-control" accept="image/jpeg,image/png,image/webp"></div>
<div class="col-md-6"><label class="small" for="f7">Cover photo</label><input id="f7" type="file" name="cover" class="form-control" accept="image/jpeg,image/png,image/webp"></div>
<div class="col-12 d-flex gap-2 align-items-center"><button class="btn btn-success btn-sm">Save profile</button><small class="text-muted">Position and department are managed by the CCIS administrator.</small></div></form></section>
<?php } ?>
</div>
<?= rail($own ? ['events', 'suggested', 'discussions'] : ['suggested', 'events']) ?></div>
<?php foot();
