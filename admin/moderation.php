<?php require '../inc/bootstrap.php';
$adm = require_role('admin');
$aid = (int) $adm['id'];
const MOD_TABS = ['recent' => 'Recent posts', 'rposts' => 'Reported posts', 'rcomments' => 'Reported comments', 'announcements' => 'Announcements', 'deleted' => 'Deleted content'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string) ($_POST['act'] ?? '');
    $type = ($_POST['type'] ?? '') === 'comment' ? 'comment' : 'post';
    $tid = (int) ($_POST['id'] ?? 0);
    $tbl = $type === 'comment' ? 'comments' : 'posts';
    $row = q("SELECT * FROM $tbl WHERE id=?", [$tid])->fetch();
    if (!$row) {
        abort(404);
    }
    $resolve = fn($s) => q("UPDATE reports SET status=?,handled_by=?,handled_at=NOW() WHERE target_type=? AND target_id=? AND status='open'", [$s, $aid, $type, $tid]);
    if (in_array($act, ['hide', 'delete', 'restore'], true)) {
        $st = ['hide' => 'hidden', 'delete' => 'deleted', 'restore' => 'visible'][$act];
        q("UPDATE $tbl SET status=?,moderated_by=?,moderated_at=NOW() WHERE id=?", [$st, $aid, $tid]);
        if ($act !== 'restore') {
            $resolve('resolved');
        }
        log_activity('moderation_' . $act, ucfirst($type) . ' ' . $tid);
        flash(ucfirst($type) . ' ' . ['hide' => 'hidden', 'delete' => 'deleted', 'restore' => 'restored'][$act] . '.');
    } elseif ($act === 'purge') {
        if ($row['status'] !== 'deleted') {
            abort(400);
        }
        if ($type === 'post' && $row['image_path']) {
            @unlink(__DIR__ . '/../uploads/posts/' . basename($row['image_path']));
        }
        q("DELETE FROM $tbl WHERE id=?", [$tid]);
        q('DELETE FROM reports WHERE target_type=? AND target_id=?', [$type, $tid]);
        log_activity('moderation_purge', ucfirst($type) . ' ' . $tid);
        flash('Permanently deleted.');
    } elseif ($act === 'dismiss') {
        $resolve('dismissed');
        log_activity('moderation_dismiss', ucfirst($type) . ' ' . $tid);
        flash('Report dismissed.');
    } elseif ($act === 'warn') {
        $msg = mb_substr(trim((string) ($_POST['message'] ?? '')), 0, 400);
        if ($msg === '') {
            flash('Write a short warning message.', 'danger');
        } else {
            notify($row['user_id'], 'Notice from CCIS administration', $msg, 'security', $type === 'post' ? '/feed.php?post=' . $tid : '/notifications.php');
            $resolve('resolved');
            log_activity('moderation_warn', ucfirst($type) . ' ' . $tid . ' author #' . (int) $row['user_id']);
            flash('Warning sent to the author.');
        }
    }
    go('/admin/moderation.php?tab=' . urlencode($_POST['tab'] ?? 'recent'));
}
$tab = isset(MOD_TABS[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'recent';
$cnt = [
    'rposts' => (int) q("SELECT COUNT(DISTINCT target_id) FROM reports WHERE status='open' AND target_type='post'")->fetchColumn(),
    'rcomments' => (int) q("SELECT COUNT(DISTINCT target_id) FROM reports WHERE status='open' AND target_type='comment'")->fetchColumn(),
];
$sel = fn($kind) => $kind === 'post'
    ? "SELECT 'post' kind,p.id,p.user_id,p.content,p.status,p.post_type sub,p.created_at,u.first_name,u.last_name,p.image_path,"
    : "SELECT 'comment' kind,c.id,c.user_id,c.content,c.status,'' sub,c.created_at,u.first_name,u.last_name,NULL image_path,";
$rep = fn($kind) => "(SELECT COUNT(*) FROM reports r WHERE r.target_type='$kind' AND r.target_id=%s.id AND r.status='open') open_reports,(SELECT GROUP_CONCAT(r.reason SEPARATOR ' | ') FROM reports r WHERE r.target_type='$kind' AND r.target_id=%s.id AND r.status='open') reasons";
$P = $sel('post') . sprintf($rep('post'), 'p', 'p') . ' FROM posts p JOIN users u ON u.id=p.user_id';
$C = $sel('comment') . sprintf($rep('comment'), 'c', 'c') . ' FROM comments c JOIN users u ON u.id=c.user_id';
$rows = match ($tab) {
    'recent' => q("$P WHERE p.status IN ('visible','hidden') AND p.post_type<>'announcement' ORDER BY p.id DESC LIMIT 40")->fetchAll(),
    'rposts' => q("$P WHERE EXISTS(SELECT 1 FROM reports r WHERE r.target_type='post' AND r.target_id=p.id AND r.status='open') ORDER BY p.id DESC LIMIT 60")->fetchAll(),
    'rcomments' => q("$C WHERE EXISTS(SELECT 1 FROM reports r WHERE r.target_type='comment' AND r.target_id=c.id AND r.status='open') ORDER BY c.id DESC LIMIT 60")->fetchAll(),
    'announcements' => q("$P WHERE p.post_type='announcement' ORDER BY p.id DESC LIMIT 40")->fetchAll(),
    'deleted' => array_merge(q("$P WHERE p.status='deleted' ORDER BY p.id DESC LIMIT 30")->fetchAll(), q("$C WHERE c.status='deleted' ORDER BY c.id DESC LIMIT 30")->fetchAll()),
};
$stBadge = ['visible' => '<span class="bdg ok">' . ico('eye') . ' Visible</span>', 'hidden' => '<span class="bdg warn">' . ico('eye-slash') . ' Hidden</span>', 'deleted' => '<span class="bdg bad">' . ico('trash') . ' Deleted</span>'];
head('Content moderation');
echo page_header('Content Moderation', 'Review posts, comments and reports. Moderation tools are visible to administrators only.');
?>
<nav class="tabs" aria-label="Moderation sections"><?php foreach (MOD_TABS as $k => $l) { echo '<a href="?tab=' . $k . '" class="' . ($tab === $k ? 'on' : '') . '">' . $l . (!empty($cnt[$k]) ? '<span class="n">' . $cnt[$k] . '</span>' : '') . '</a>'; } ?></nav>
<section class="card"><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Author</th><th>Content</th><th>Status</th><th>When</th><th class="text-end">Actions</th></tr></thead><tbody>
<?php
$form = fn($act, $r, $label, $icon, $cls = '', $confirm = '') => '<li><form method="post" data-noload' . ($confirm ? ' data-confirm="' . e($confirm) . '" data-ok-label="' . e($label) . '"' . ($act === 'restore' ? ' data-safe="1"' : '') : '') . '>' . csrf_field() . '<input type="hidden" name="act" value="' . $act . '"><input type="hidden" name="type" value="' . $r['kind'] . '"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="tab" value="' . e($GLOBALS['tab']) . '"><button class="dropdown-item ' . $cls . '">' . ico($icon) . ' ' . $label . '</button></form></li>';
foreach ($rows as $r) {
    $view = $r['kind'] === 'post' ? '<li><a class="dropdown-item" href="' . BASE . '/feed.php?post=' . $r['id'] . '" target="_blank" rel="noopener">' . ico('eye') . ' View</a></li>' : '';
    $items = $view;
    if ($r['status'] === 'visible') {
        $items .= $form('hide', $r, 'Hide', 'eye-slash', '', 'Hide this ' . $r['kind'] . ' from faculty?') . $form('delete', $r, 'Delete', 'trash', 'text-danger', 'Delete this ' . $r['kind'] . '? You can restore it later from Deleted content.');
    } else {
        $items .= $form('restore', $r, 'Restore', 'rotate-left', '', 'Restore this ' . $r['kind'] . '?');
        if ($r['status'] === 'hidden') {
            $items .= $form('delete', $r, 'Delete', 'trash', 'text-danger', 'Delete this ' . $r['kind'] . '?');
        } else {
            $items .= $form('purge', $r, 'Delete permanently', 'fire', 'text-danger', 'Permanently delete? This cannot be undone.');
        }
    }
    $items .= '<li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#warnModal" data-kind="' . $r['kind'] . '" data-id="' . $r['id'] . '">' . ico('triangle-exclamation') . ' Warn author</button></li>';
    if ($r['open_reports']) {
        $items .= $form('dismiss', $r, 'Dismiss reports', 'check');
    }
    echo '<tr><td class="text-nowrap"><a href="' . BASE . '/profile.php?id=' . $r['user_id'] . '">' . e($r['first_name'] . ' ' . $r['last_name']) . '</a><br><small class="text-muted">' . e(ucfirst($r['kind'])) . ($r['sub'] && $r['sub'] !== 'normal' ? ' · ' . e($r['sub']) : '') . '</small></td>' .
        '<td style="max-width:420px"><div>' . e(mb_strimwidth((string) $r['content'], 0, 140, '…')) . '</div>' . ($r['image_path'] ? '<small class="text-muted">' . ico('image') . ' has image</small> ' : '') .
        ($r['open_reports'] ? '<div class="small text-danger">' . ico('flag') . ' ' . (int) $r['open_reports'] . ' report(s): ' . e(mb_strimwidth((string) $r['reasons'], 0, 120, '…')) . '</div>' : '') . '</td>' .
        '<td>' . ($stBadge[$r['status']] ?? '') . '</td><td class="text-nowrap small">' . time_ago($r['created_at']) . '</td>' .
        '<td class="text-end"><div class="dropdown"><button class="btn btn-sm btn-light" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for this ' . $r['kind'] . '">' . ico('ellipsis') . '</button><ul class="dropdown-menu dropdown-menu-end">' . $items . '</ul></div></td></tr>';
}
if (!$rows) {
    echo '<tr><td colspan="5">' . empty_state('shield-halved', $tab === 'rposts' || $tab === 'rcomments' ? 'No open reports' : 'Nothing to review', 'This section is clear.') . '</td></tr>';
}
?>
</tbody></table></div></section>
<div class="modal fade" id="warnModal" tabindex="-1" aria-labelledby="wmt" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form method="post" class="modal-content"><?= csrf_field() ?><input type="hidden" name="act" value="warn"><input type="hidden" name="type" id="w_type"><input type="hidden" name="id" id="w_id"><input type="hidden" name="tab" value="<?= e($tab) ?>">
<div class="modal-header"><h2 class="modal-title h6" id="wmt">Warn author</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><label class="small" for="w_msg">Message to the author</label><textarea id="w_msg" name="message" class="form-control" rows="3" maxlength="400" required placeholder="Please keep discussions professional and respectful."></textarea></div>
<div class="modal-footer border-0"><button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success btn-sm">Send warning</button></div></form></div></div>
<script>document.getElementById('warnModal').addEventListener('show.bs.modal',e=>{document.getElementById('w_type').value=e.relatedTarget.dataset.kind;document.getElementById('w_id').value=e.relatedTarget.dataset.id})</script>
<?php foot();
