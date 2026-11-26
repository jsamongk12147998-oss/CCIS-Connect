<?php require 'inc/bootstrap.php';
$me = require_login();
$mid = (int) $me['id'];
$view = in_array($_GET['view'] ?? '', ['invites', 'connections', 'suggested'], true) ? $_GET['view'] : 'all';
$f = [];
foreach (['q', 'dept', 'pos', 'spec', 'interest'] as $k) {
    $f[$k] = $view === 'all' ? mb_substr(trim((string) ($_GET[$k] ?? '')), 0, 80) : '';
}
$like = fn($s) => '%' . addcslashes($s, '%_\\') . '%';
$cons = [];
foreach (q('SELECT * FROM connections WHERE requester_id=? OR addressee_id=?', [$mid, $mid])->fetchAll() as $c) {
    $cons[$c['requester_id'] == $mid ? $c['addressee_id'] : $c['requester_id']] = $c;
}
$nInv = count(array_filter($cons, fn($c) => $c['status'] === 'pending' && $c['addressee_id'] == $mid));
$nCon = count(array_filter($cons, fn($c) => $c['status'] === 'accepted'));
if ($view === 'suggested') {
    $users = pymk($mid, 30);
} else {
    $w = "role='faculty' AND status='active' AND id<>?";
    $a = [$mid];
    if ($f['q'] !== '') {
        $w .= " AND (CONCAT(first_name,' ',last_name) LIKE ? OR headline LIKE ? OR skills LIKE ?)";
        array_push($a, $like($f['q']), $like($f['q']), $like($f['q']));
    }
    foreach (['dept' => 'department', 'pos' => 'position'] as $k => $col) {
        if ($f[$k] !== '') {
            $w .= " AND $col=?";
            $a[] = $f[$k];
        }
    }
    if ($f['spec'] !== '') {
        $w .= ' AND specialization LIKE ?';
        $a[] = $like($f['spec']);
    }
    if ($f['interest'] !== '') {
        $w .= ' AND (research_interests LIKE ? OR skills LIKE ?)';
        array_push($a, $like($f['interest']), $like($f['interest']));
    }
    if ($view === 'invites' || $view === 'connections') {
        $ids = array_keys(array_filter($cons, fn($c) => $view === 'invites' ? ($c['status'] === 'pending' && $c['addressee_id'] == $mid) : $c['status'] === 'accepted'));
        $w .= $ids ? ' AND id IN (' . implode(',', array_map('intval', $ids)) . ')' : ' AND 1=0';
    }
    $users = q("SELECT * FROM users WHERE $w ORDER BY first_name,last_name LIMIT 120", $a)->fetchAll();
}
$opts = fn($col) => q("SELECT DISTINCT $col FROM users WHERE role='faculty' AND status='active' AND $col IS NOT NULL AND $col<>'' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
$here = '/directory.php' . ($view !== 'all' ? '?view=' . $view : '');
head('Faculty Directory');
echo page_header('CCIS Faculty Directory', 'Find colleagues by name, department, specialization or research interest.');
$tab = fn($v, $l, $n = 0) => '<a href="?' . ($v === 'all' ? '' : 'view=' . $v) . '" class="' . ($view === $v ? 'on' : '') . '">' . $l . ($n ? '<span class="n">' . $n . '</span>' : '') . '</a>';
?>
<div class="lay"><div>
<nav class="tabs" aria-label="Network sections"><?= $tab('all', 'Directory') . $tab('suggested', 'People you may know') . $tab('invites', 'Invitations', $nInv) . $tab('connections', 'My connections', $nCon) ?></nav>
<?php if ($view === 'all') { ?>
<form class="card filters" role="search" aria-label="Search faculty">
<input class="form-control form-control-sm grow" name="q" value="<?= e($f['q']) ?>" placeholder="Search faculty..." aria-label="Search faculty">
<?php foreach ([['dept', 'Department', 'department'], ['pos', 'Position', 'position']] as [$k, $l, $col]) {
    echo '<select name="' . $k . '" class="form-select form-select-sm" aria-label="' . $l . '"><option value="">' . $l . ': all</option>';
    foreach ($opts($col) as $o) {
        echo '<option' . ($o === $f[$k] ? ' selected' : '') . '>' . e($o) . '</option>';
    }
    echo '</select>';
} ?>
<input class="form-control form-control-sm" name="spec" value="<?= e($f['spec']) ?>" placeholder="Specialization" aria-label="Specialization" list="dl-spec">
<datalist id="dl-spec"><?php foreach ($opts('specialization') as $o) { echo '<option value="' . e($o) . '">'; } ?></datalist>
<input class="form-control form-control-sm" name="interest" value="<?= e($f['interest']) ?>" placeholder="Research interest" aria-label="Research interest">
<button class="btn btn-success btn-sm"><?= ico('magnifying-glass') ?> Search</button>
<?php if (array_filter($f)) { echo '<a class="btn btn-light btn-sm" href="?">Clear</a>'; } ?>
</form>
<?php } ?>
<div class="grid-auto">
<?php
foreach ($users as $x) {
    $c = $cons[$x['id']] ?? null;
    $mut = $x['mutual'] ?? mutual_count($mid, $x['id']);
    $ints = array_slice(array_values(array_filter(array_map('trim', explode(',', (string) $x['research_interests'])))), 0, 3);
    echo '<article class="card pcard"><div class="top">' . avatar($x, 'av-md') . '<div class="who"><a class="nm" href="' . BASE . '/profile.php?id=' . $x['id'] . '"><b>' . e($x['first_name'] . ' ' . $x['last_name']) . '</b></a><small>' . e($x['position'] ?: 'Faculty') . '</small><small>' . e($x['department']) . '</small></div></div>' .
        ($x['specialization'] ? '<div class="small">' . ico('bullseye', 'text-success') . ' ' . e($x['specialization']) . '</div>' : '') .
        ($ints ? '<div>' . implode('', array_map(fn($i) => '<span class="chip chip-sm">' . e($i) . '</span>', $ints)) . '</div>' : '') .
        (isset($x['why']) ? '<small class="text-muted">' . e($x['why']) . '</small>' : ($mut ? '<small class="text-muted">' . ico('user-group') . ' ' . $mut . ' mutual connection' . ($mut > 1 ? 's' : '') . '</small>' : '')) .
        '<div class="foot">' . conn_buttons($mid, $x['id'], $c, $here) . '<a class="btn btn-sm btn-light" href="' . BASE . '/profile.php?id=' . $x['id'] . '">View</a></div></article>';
}
if (!$users) {
    $msg = [
        'invites' => ['envelope-open', 'No pending invitations', 'When a colleague wants to connect, you will see the request here.', ['Browse the directory', '?']],
        'connections' => ['user-group', 'No connections yet', 'Connect with faculty who share your interests to build your network.', ['Find faculty', '?']],
        'suggested' => ['wand-magic-sparkles', 'No suggestions right now', 'Complete your profile with research interests so we can suggest people.', ['Edit profile', BASE . '/profile.php?tab=edit']],
    ][$view] ?? ['magnifying-glass', 'No faculty match your search', 'Try a different name or clear some filters.', ['Clear filters', '?']];
    echo '<div style="grid-column:1/-1">' . empty_card(...$msg) . '</div>';
}
?>
</div></div>
<?= rail(['events', 'announcements', 'new']) ?></div>
<?php foot();
