<?php require 'inc/bootstrap.php';
$u = require_login();
$uid = (int) $u['id'];
$adm = $u['role'] === 'admin';
$proj = fn($id) => q("SELECT r.*,(SELECT user_id FROM research_members m WHERE m.project_id=r.id AND m.role='lead' LIMIT 1) lead_id FROM research_projects r WHERE r.id=? AND r.visibility='visible'", [(int) $id])->fetch();
$canEdit = fn($r) => $adm || (int) $r['created_by'] === $uid;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string) ($_POST['act'] ?? '');
    $pid = (int) ($_POST['id'] ?? 0);
    $r = $pid ? $proj($pid) : null;
    if ($act === 'save') {
        $d = fn($k, $n) => mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n);
        try {
            $link = clean_link($_POST['link_url'] ?? '');
        } catch (Exception $x) {
            flash($x->getMessage(), 'danger');
            go('/research.php?' . ($pid ? 'edit=' . $pid : 'new=1'));
        }
        if ($d('title', 180) === '' || $d('summary', 4000) === '') {
            flash('A title and summary are required.', 'danger');
            go('/research.php?' . ($pid ? 'edit=' . $pid : 'new=1'));
        }
        $kind = isset(RKIND[$_POST['kind'] ?? '']) ? $_POST['kind'] : 'project';
        $st = isset(RSTATUS[$_POST['status'] ?? '']) ? $_POST['status'] : 'ongoing';
        $seek = !empty($_POST['seeking']) ? 1 : 0;
        $args = [$d('title', 180), $d('summary', 4000), $d('area', 100), $kind, $st, $seek, $link ?: null];
        if ($r) {
            if (!$canEdit($r)) {
                abort(403);
            }
            q('UPDATE research_projects SET title=?,summary=?,area=?,kind=?,status=?,seeking_collaborators=?,link_url=? WHERE id=?', array_merge($args, [$pid]));
            log_activity('research_updated', $args[0]);
        } else {
            q('INSERT INTO research_projects(title,summary,area,kind,status,seeking_collaborators,link_url,created_by) VALUES(?,?,?,?,?,?,?,?)', array_merge($args, [$uid]));
            $pid = (int) db()->lastInsertId();
            q("INSERT INTO research_members(project_id,user_id,role,status) VALUES(?,?, 'lead','member')", [$pid, $uid]);
            log_activity('research_created', $args[0]);
        }
        flash('Research saved.');
        go('/research.php?id=' . $pid);
    }
    if (!$r) {
        abort(404);
    }
    if ($act === 'delete') {
        if (!$canEdit($r)) {
            abort(403);
        }
        q('DELETE FROM research_projects WHERE id=?', [$pid]);
        log_activity('research_deleted', $r['title']);
        flash('Research removed.');
        go('/research.php');
    }
    if ($act === 'request') {
        if (!$r['seeking_collaborators'] || $adm) {
            abort(400);
        }
        $msg = mb_substr(trim((string) ($_POST['message'] ?? '')), 0, 500);
        $ins = q("INSERT IGNORE INTO research_members(project_id,user_id,role,status,message) VALUES(?,?, 'member','requested',?)", [$pid, $uid, $msg]);
        if ($ins->rowCount()) {
            notify($r['created_by'], 'Research collaboration request', $u['name'] . ' wants to collaborate on "' . mb_substr($r['title'], 0, 60) . '".', 'research', '/research.php?id=' . $pid);
            log_activity('research_collab_requested', $r['title']);
            flash('Request sent to the project lead.');
        } else {
            flash('You already have a request or membership for this project.', 'warning');
        }
        go('/research.php?id=' . $pid);
    }
    if ($act === 'respond' && $canEdit($r)) {
        $m = q("SELECT * FROM research_members WHERE id=? AND project_id=? AND status='requested'", [(int) ($_POST['mid'] ?? 0), $pid])->fetch();
        if ($m) {
            $ok = ($_POST['decision'] ?? '') === 'accept';
            q('UPDATE research_members SET status=? WHERE id=?', [$ok ? 'member' : 'declined', $m['id']]);
            notify($m['user_id'], $ok ? 'Collaboration accepted' : 'Collaboration request declined', '"' . mb_substr($r['title'], 0, 70) . '"', 'research', '/research.php?id=' . $pid);
            flash($ok ? 'Collaborator added.' : 'Request declined.');
        }
        go('/research.php?id=' . $pid);
    }
    if ($act === 'leave') {
        q("DELETE FROM research_members WHERE project_id=? AND user_id=? AND role<>'lead'", [$pid, $uid]);
        flash('You left the project.');
        go('/research.php?id=' . $pid);
    }
    abort(400);
}
$memberLine = function ($pid) {
    $n = q("SELECT CONCAT(u.first_name,' ',u.last_name) n FROM research_members m JOIN users u ON u.id=m.user_id WHERE m.project_id=? AND m.status='member' ORDER BY m.role='lead' DESC,m.id LIMIT 4", [$pid])->fetchAll(PDO::FETCH_COLUMN);
    return implode(', ', $n);
};

// ---------- Form ----------
if (isset($_GET['new']) || isset($_GET['edit'])) {
    $r = isset($_GET['edit']) ? $proj($_GET['edit']) : null;
    if (isset($_GET['edit']) && (!$r || !$canEdit($r))) {
        abort(404);
    }
    $v = fn($k, $d = '') => e($r[$k] ?? $d);
    head($r ? 'Edit research' : 'Add research');
    echo page_header($r ? 'Edit research' : 'Add research', 'Share projects, publications and collaboration opportunities with CCIS faculty.');
    ?>
<section class="card p-3" style="max-width:760px"><form method="post" class="row g-2"><?= csrf_field() ?><input type="hidden" name="act" value="save"><input type="hidden" name="id" value="<?= (int) ($r['id'] ?? 0) ?>">
<div class="col-12"><label class="small" for="t">Research title</label><input id="t" name="title" class="form-control" maxlength="180" value="<?= $v('title') ?>" required></div>
<div class="col-md-4"><label class="small" for="k">Type</label><select id="k" name="kind" class="form-select"><?php foreach (RKIND as $k => $l) { echo '<option value="' . $k . '"' . (($r['kind'] ?? '') === $k ? ' selected' : '') . '>' . $l . '</option>'; } ?></select></div>
<div class="col-md-4"><label class="small" for="s">Status</label><select id="s" name="status" class="form-select"><?php foreach (RSTATUS as $k => [$l]) { echo '<option value="' . $k . '"' . (($r['status'] ?? 'ongoing') === $k ? ' selected' : '') . '>' . $l . '</option>'; } ?></select></div>
<div class="col-md-4"><label class="small" for="a">Research area</label><input id="a" name="area" class="form-control" maxlength="100" value="<?= $v('area') ?>" placeholder="Cybersecurity"></div>
<div class="col-12"><label class="small" for="d">Summary</label><textarea id="d" name="summary" rows="5" class="form-control" maxlength="4000" required><?= $v('summary') ?></textarea></div>
<div class="col-md-8"><label class="small" for="l">Link (optional)</label><input id="l" name="link_url" class="form-control" maxlength="500" value="<?= $v('link_url') ?>" placeholder="https://"></div>
<div class="col-md-4 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" name="seeking" id="sk" value="1"<?= !empty($r['seeking_collaborators']) ? ' checked' : '' ?>><label class="form-check-label" for="sk">Looking for research collaborators</label></div></div>
<div class="col-12 d-flex gap-2"><button class="btn btn-success btn-sm">Save research</button><a class="btn btn-light btn-sm" href="<?= BASE ?>/research.php">Cancel</a></div></form></section>
<?php
    foot();
    exit();
}

// ---------- Detail ----------
if (isset($_GET['id'])) {
    $r = $proj($_GET['id']);
    if (!$r) {
        abort(404);
    }
    $mem = q("SELECT m.*,u.first_name,u.last_name,u.position,u.profile_photo FROM research_members m JOIN users u ON u.id=m.user_id WHERE m.project_id=? ORDER BY m.role='lead' DESC,m.id", [$r['id']])->fetchAll();
    $mine = null;
    foreach ($mem as $m) {
        if ((int) $m['user_id'] === $uid) {
            $mine = $m;
        }
    }
    [$sl, $sc] = RSTATUS[$r['status']];
    head($r['title']);
    ?>
<div class="lay"><div>
<nav class="small mb-2" aria-label="Breadcrumb"><a href="<?= BASE ?>/research.php">&larr; CCIS Research</a></nav>
<article class="card p-3"><div class="d-flex flex-wrap gap-2 mb-1"><span class="bdg <?= $sc ?>"><?= e($sl) ?></span><span class="bdg"><?= e(RKIND[$r['kind']]) ?></span><?php if ($r['area']) { echo '<span class="bdg info">' . e($r['area']) . '</span>'; } if ($r['seeking_collaborators']) { echo '<span class="bdg gold">' . ico('handshake') . ' Seeking collaborators</span>'; } ?></div>
<div class="d-flex align-items-start gap-2"><h1 class="h5 mb-0 flex-grow-1"><?= e($r['title']) ?></h1><?= bookmark_btn('research', $r['id']) ?></div><p class="mb-2"><?= nl2br(e($r['summary'])) ?></p>
<?php if ($r['link_url']) { echo link_card($r['link_url']); } ?>
<div class="d-flex flex-wrap gap-2 mt-2">
<?php
if ($canEdit($r)) {
    echo '<a class="btn btn-sm btn-outline-secondary" href="?edit=' . $r['id'] . '">' . ico('pen') . ' Edit</a><form method="post" class="d-inline" data-noload data-confirm="Remove this research entry?" data-ok-label="Remove">' . csrf_field() . '<input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="' . $r['id'] . '"><button class="btn btn-sm btn-outline-danger">' . ico('trash') . ' Remove</button></form>';
}
if ($mine && $mine['role'] !== 'lead' && $mine['status'] === 'member') {
    echo '<form method="post" class="d-inline" data-confirm="Leave this project?" data-ok-label="Leave">' . csrf_field() . '<input type="hidden" name="act" value="leave"><input type="hidden" name="id" value="' . $r['id'] . '"><button class="btn btn-sm btn-outline-secondary">Leave project</button></form>';
}
if (!$mine && !$adm && $r['seeking_collaborators']) {
    echo '<form method="post" class="d-flex gap-2 flex-grow-1">' . csrf_field() . '<input type="hidden" name="act" value="request"><input type="hidden" name="id" value="' . $r['id'] . '"><input name="message" class="form-control form-control-sm" maxlength="500" placeholder="Introduce yourself (optional)" aria-label="Message to project lead"><button class="btn btn-success btn-sm text-nowrap">' . ico('handshake') . ' Request to collaborate</button></form>';
} elseif ($mine && $mine['status'] === 'requested') {
    echo '<span class="bdg">' . ico('clock') . ' Collaboration request pending</span>';
} elseif ($mine && $mine['status'] === 'declined') {
    echo '<span class="bdg">Request not accepted</span>';
}
?></div></article>
<section class="card p-3 mt-2"><h2 class="h6">Researchers</h2>
<?php
foreach ($mem as $m) {
    if ($m['status'] === 'member') {
        echo '<a class="mini" href="' . BASE . '/profile.php?id=' . $m['user_id'] . '">' . avatar($m, 'av-sm') . '<div class="t"><b>' . e($m['first_name'] . ' ' . $m['last_name']) . '</b><small>' . e($m['position']) . '</small></div>' . ($m['role'] === 'lead' ? '<span class="bdg gold">Lead</span>' : '') . '</a>';
    }
}
$req = array_filter($mem, fn($m) => $m['status'] === 'requested');
if ($req && $canEdit($r)) {
    echo '<h2 class="h6 mt-3">Collaboration requests</h2>';
    foreach ($req as $m) {
        echo '<div class="mini">' . avatar($m, 'av-sm') . '<div class="t"><b>' . e($m['first_name'] . ' ' . $m['last_name']) . '</b><small>' . e($m['message'] ?: 'No message') . '</small></div>';
        foreach (['accept' => ['Accept', 'btn-success'], 'decline' => ['Decline', 'btn-outline-secondary']] as $d => [$l, $cls]) {
            echo '<form method="post" class="d-inline" data-noload>' . csrf_field() . '<input type="hidden" name="act" value="respond"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="mid" value="' . $m['id'] . '"><input type="hidden" name="decision" value="' . $d . '"><button class="btn btn-sm ' . $cls . '">' . $l . '</button></form> ';
        }
        echo '</div>';
    }
}
?></section></div>
<?= rail(['events', 'suggested']) ?></div>
<?php
    foot();
    exit();
}

// ---------- Hub ----------
$f = [
    'kind' => isset(RKIND[$_GET['kind'] ?? '']) ? $_GET['kind'] : '',
    'collab' => !empty($_GET['collab']) ? 1 : 0,
    'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80),
    'status' => isset(RSTATUS[$_GET['status'] ?? '']) ? $_GET['status'] : '',
];
$w = "r.visibility='visible'";
$a = [];
if ($f['kind']) { $w .= ' AND r.kind=?'; $a[] = $f['kind']; }
if ($f['collab']) { $w .= ' AND r.seeking_collaborators=1'; }
if ($f['status']) { $w .= ' AND r.status=?'; $a[] = $f['status']; }
if ($f['q'] !== '') { $w .= ' AND (r.title LIKE ? OR r.area LIKE ? OR r.summary LIKE ?)'; $l = '%' . addcslashes($f['q'], '%_\\') . '%'; array_push($a, $l, $l, $l); }
$rows = q("SELECT r.* FROM research_projects r WHERE $w ORDER BY r.seeking_collaborators DESC,r.id DESC LIMIT 60", $a)->fetchAll();
head('Research');
echo page_header('CCIS Research', 'Projects, publications and collaboration opportunities across the college.', '<a class="btn btn-success btn-sm" href="?new=1">' . ico('plus') . ' Add research</a>');
$tab = fn($label, $q, $on) => '<a href="?' . $q . '" class="' . ($on ? 'on' : '') . '">' . $label . '</a>';
?>
<div class="lay"><div>
<nav class="tabs" aria-label="Research types"><?= $tab('All', '', !$f['kind'] && !$f['collab']) . $tab('Looking for collaborators', 'collab=1', $f['collab']) . $tab('Projects', 'kind=project', $f['kind'] === 'project') . $tab('Publications', 'kind=publication', $f['kind'] === 'publication') . $tab('Opportunities', 'kind=opportunity', $f['kind'] === 'opportunity') ?></nav>
<form class="card filters" role="search" aria-label="Search research"><input type="hidden" name="kind" value="<?= e($f['kind']) ?>"><?= $f['collab'] ? '<input type="hidden" name="collab" value="1">' : '' ?>
<input class="form-control form-control-sm grow" name="q" value="<?= e($f['q']) ?>" placeholder="Search research..." aria-label="Search research">
<select name="status" class="form-select form-select-sm" aria-label="Status"><option value="">All statuses</option><?php foreach (RSTATUS as $k => [$l]) { echo '<option value="' . $k . '"' . ($f['status'] === $k ? ' selected' : '') . '>' . $l . '</option>'; } ?></select><button class="btn btn-light btn-sm">Filter</button></form>
<div class="grid-auto">
<?php foreach ($rows as $r) { echo research_card($r, $memberLine($r['id'])); } ?>
</div>
<?php if (!$rows) { echo empty_card('flask', 'No research found', $f['q'] || $f['kind'] || $f['collab'] ? 'Try clearing the filters.' : 'Share a project or look for collaborators to get started.', ['Add research', '?new=1']); } ?>
</div><?= rail(['events', 'discussions']) ?></div>
<?php foot();
