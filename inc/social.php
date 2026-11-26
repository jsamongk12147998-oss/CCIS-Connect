<?php
const REACTS = [
    'like' => '👍 Like',
    'love' => '❤️ Love',
    'celebrate' => '👏 Celebrate',
    'helpful' => '💡 Helpful',
];
function time_ago($t)
{
    $d = time() - strtotime($t);
    return $d < 60
        ? 'just now'
        : ($d < 3600
            ? floor($d / 60) . ' min ago'
            : ($d < 86400
                ? floor($d / 3600) . ' hr ago'
                : ($d < 172800
                    ? 'Yesterday'
                    : date('M j, Y', strtotime($t)))));
}
function avatar($u, $cls = '')
{
    $c = 'av' . ($cls ? ' ' . e($cls) : '');
    return !empty($u['profile_photo'])
        ? '<img class="' . $c . '" src="' . BASE . '/uploads/profiles/' . e($u['profile_photo']) . '" alt="" loading="lazy">'
        : '<div class="' . $c . '" aria-hidden="true">' . e(strtoupper(mb_substr($u['first_name'] ?? '?', 0, 1) . mb_substr($u['last_name'] ?? '', 0, 1))) . '</div>';
}
/** Post categories shown in the composer: key => [label, icon]. 'announcement' is admin-only and handled separately. */
const PTYPES = [
    'normal' => 'General',
    'research' => 'Research',
    'achievement' => 'Achievement',
    'article' => 'Article',
    'event' => 'Event',
    'discussion' => 'Discussion',
];
const PTYPE_META = [
    'normal' => ['General', 'pen'],
    'announcement' => ['Announcement', 'bullhorn'],
    'research' => ['Research', 'flask'],
    'achievement' => ['Achievement', 'award'],
    'article' => ['Article', 'newspaper'],
    'event' => ['Event', 'calendar-day'],
    'discussion' => ['Discussion', 'comments'],
];
function ptag($t, $priority = 'normal')
{
    if ($t === 'announcement') {
        return '<div class="ann-tag">' . ico('bullhorn') . ' OFFICIAL CCIS ANNOUNCEMENT ' . priority_badge($priority) . '</div>';
    }
    if ($t === 'normal' || !isset(PTYPE_META[$t])) {
        return '';
    }
    return '<div class="ann-tag">' . ico(PTYPE_META[$t][1]) . ' ' . strtoupper(PTYPE_META[$t][0]) . '</div>';
}

/** Active faculty name => id map, longest names first (used for @mentions). */
function mention_names()
{
    static $m;
    if ($m === null) {
        $m = [];
        foreach (q("SELECT id,first_name,last_name FROM users WHERE status='active' LIMIT 1000")->fetchAll() as $r) {
            $m[trim($r['first_name'] . ' ' . $r['last_name'])] = (int) $r['id'];
        }
        uksort($m, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    }
    return $m;
}
/** Escape + format user text: line breaks and @Name links. */
function render_text($text)
{
    $h = nl2br(e($text));
    $names = mention_names();
    if (!$names || strpos($h, '@') === false) {
        return $h;
    }
    $alt = implode('|', array_map(fn($n) => preg_quote(e($n), '/'), array_keys($names)));
    $byEsc = [];
    foreach ($names as $n => $id) {
        $byEsc[e($n)] = $id;
    }
    return preg_replace_callback('/@(' . $alt . ')(?![\p{L}\p{N}])/u', fn($m) => '<a class="mention" href="' . BASE . '/profile.php?id=' . $byEsc[$m[1]] . '">@' . $m[1] . '</a>', $h);
}
/** Create mention rows and notify mentioned faculty. Returns ids. */
function process_mentions($postId, $content, $authorId, $authorName)
{
    $ids = [];
    foreach (mention_names() as $name => $id) {
        if ($id !== (int) $authorId && preg_match('/@' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', $content)) {
            $ids[$id] = 1;
        }
    }
    foreach (array_slice(array_keys($ids), 0, 10) as $id) {
        q('INSERT IGNORE INTO mentions(post_id,user_id) VALUES(?,?)', [$postId, $id]);
        notify($id, 'You were mentioned', $authorName . ' mentioned you in a post.', 'mention', '/feed.php?post=' . $postId);
    }
    return array_keys($ids);
}
/** Validate an optional link. Returns normalized URL, '' for none, or throws. */
function clean_link($u)
{
    $u = trim((string) $u);
    if ($u === '') {
        return '';
    }
    if (!preg_match('#^https?://#i', $u)) {
        $u = 'https://' . $u;
    }
    $p = parse_url($u);
    if (!$p || empty($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || strlen($u) > 500 || !filter_var($u, FILTER_VALIDATE_URL)) {
        throw new Exception('Please enter a valid link (http or https).');
    }
    return $u;
}
function link_card($url)
{
    $p = parse_url($url);
    $host = preg_replace('/^www\./', '', $p['host'] ?? '');
    $path = trim($p['path'] ?? '', '/');
    return '<a class="lp" href="' . e($url) . '" target="_blank" rel="noopener noreferrer nofollow">' . ico('link') . '<span style="min-width:0"><b>' . e($host) . '</b><small>' . e(mb_strimwidth($path ?: $url, 0, 70, '…')) . '</small></span></a>';
}

/**
 * Posts visible to faculty. $only = author id, $one = single post id, $type = post_type filter, $incHidden for admin tools.
 */
function fetch_posts($before, $limit, $uid, $only = 0, $one = 0, $type = '')
{
    $w =
        ($before ? ' AND p.id<' . (int) $before : '') .
        ($only ? ' AND p.user_id=' . (int) $only : '') .
        ($one ? ' AND p.id=' . (int) $one : '');
    $a = [$uid];
    if ($type !== '' && isset(PTYPE_META[$type])) {
        $w .= ' AND p.post_type=?';
        $a[] = $type;
    }
    return q(
        "SELECT p.*,u.first_name,u.last_name,u.position,u.department,u.profile_photo,u.role author_role,a.title ann_title,COALESCE(a.priority,'normal') ann_priority,
        (SELECT COUNT(*) FROM post_reactions r WHERE r.post_id=p.id) rc,
        (SELECT GROUP_CONCAT(x.reaction_type ORDER BY x.n DESC) FROM (SELECT post_id,reaction_type,COUNT(*) n FROM post_reactions GROUP BY post_id,reaction_type) x WHERE x.post_id=p.id) rtypes,
        (SELECT COUNT(*) FROM comments c WHERE c.post_id=p.id AND c.status='visible') cc,
        (SELECT reaction_type FROM post_reactions r WHERE r.post_id=p.id AND r.user_id=?) mine
        FROM posts p JOIN users u ON u.id=p.user_id LEFT JOIN announcements a ON a.id=p.announcement_id
        WHERE p.status='visible' $w ORDER BY p.id DESC LIMIT " . (int) $limit,
        $a,
    )->fetchAll();
}
function react_icons($rtypes)
{
    $h = '';
    foreach (array_slice(array_unique(array_filter(explode(',', (string) $rtypes))), 0, 3) as $t) {
        $h .= isset(REACTS[$t]) ? strtok(REACTS[$t], ' ') : '';
    }
    return $h ?: '👍';
}
function render_comment($c, $me)
{
    $can = $c['user_id'] == $me['id'] || $me['role'] === 'admin';
    return '<div class="cm" data-cid="' . $c['id'] . '">' . avatar($c) .
        '<div class="bub"><b>' . e($c['first_name'] . ' ' . $c['last_name']) . '</b> <small class="d-inline">' . time_ago($c['created_at']) . '</small>' .
        ($can ? ' <a href="#" data-del-comment title="Delete comment" aria-label="Delete comment"><i class="fa fa-xmark" aria-hidden="true"></i></a>' : '') .
        ($c['user_id'] != $me['id'] ? ' <a href="#" data-report-comment title="Report comment" aria-label="Report comment" class="me-2"><i class="fa fa-flag" aria-hidden="true"></i></a>' : '') .
        '<div>' . nl2br(e($c['content'])) . '</div></div></div>';
}
function render_post($p, $me)
{
    $own = $p['user_id'] == $me['id'];
    $adm = $me['role'] === 'admin';
    $ann = $p['post_type'] === 'announcement';
    $pr = $p['ann_priority'] ?? 'normal';
    $h = '<article class="post' . ($ann ? ' ann pr-' . e($pr) : '') . '" id="post-' . $p['id'] . '" data-id="' . $p['id'] . '">' . ptag($p['post_type'], $pr);
    $menu = '<li><a class="dropdown-item" href="#" data-copy-link="' . e(BASE . '/feed.php?post=' . $p['id']) . '">' . ico('link') . ' Copy link</a></li>';
    if (!$own) {
        $menu .= '<li><a class="dropdown-item" href="#" data-report-post>' . ico('flag') . ' Report post</a></li>';
    }
    if ($own || $adm) {
        $menu .= '<li><a class="dropdown-item text-danger" href="#" data-del-post>' . ico('trash') . ' Delete post</a></li>';
    }
    $h .= '<div class="ph">' . avatar($p) . '<div class="who"><b><a class="nm" href="' . BASE . '/profile.php?id=' . $p['user_id'] . '">' . e($p['first_name'] . ' ' . $p['last_name']) . '</a></b>' .
        ($p['author_role'] === 'admin' ? ' <span class="bdg gold" title="CCIS administrator">' . ico('shield-halved') . ' Admin</span>' : '') .
        '<small>' . e($p['position'] ?: 'CCIS') . ($p['department'] ? ' · ' . e($p['department']) : '') . ' · <time datetime="' . e($p['created_at']) . '">' . time_ago($p['created_at']) . '</time></small></div>' .
        '<div class="ph-act">' . bookmark_btn('post', $p['id'], 'ph-btn') .
        '<button type="button" class="ph-btn" data-copy-link="' . e(BASE . '/feed.php?post=' . $p['id']) . '" aria-label="Copy link to share this post">' . ico('share-nodes') . '<span class="t">Share</span></button>' .
        '<div class="dropdown pmenu"><button class="ph-btn" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Post options"><i class="fa fa-ellipsis" aria-hidden="true"></i></button><ul class="dropdown-menu dropdown-menu-end">' . $menu . '</ul></div></div></div>';
    $body = $p['content'];
    $title = '';
    if ($ann && !empty($p['ann_title'])) {
        $title = '<span class="ptitle">' . e($p['ann_title']) . '</span>';
        $pre = $p['ann_title'] . "\n\n";
        if (strncmp($body, $pre, strlen($pre)) === 0) {
            $body = substr($body, strlen($pre));
        }
    }
    $h .= '<div class="pc">' . $title . render_text($body) . '</div>';
    if ($p['image_path']) {
        $h .= '<img class="pi" src="' . BASE . '/uploads/posts/' . e($p['image_path']) . '" alt="Image attached to the post" loading="lazy">';
    }
    if (!empty($p['link_url'])) {
        $h .= link_card($p['link_url']);
    }
    $mine = $p['mine'] ?: '';
    $h .= '<div class="pfoot"><div class="acts"><div class="rx"><button class="ab' . ($mine ? ' on' : '') . '" data-react="' . ($mine ?: 'like') . '" aria-label="React to post">' . REACTS[$mine ?: 'like'] . '</button><div class="menu" role="group" aria-label="Choose a reaction">';
    foreach (REACTS as $k => $l) {
        $h .= '<button data-react="' . $k . '" title="' . e(substr($l, strpos($l, ' ') + 1)) . '" aria-label="' . e(substr($l, strpos($l, ' ') + 1)) . '">' . strtok($l, ' ') . '</button>';
    }
    $h .= '</div></div><button class="ab" data-ctoggle>' . ico('comment') . ' <span class="t">Comment</span></button></div>' .
        '<div class="stats"><span class="rc" aria-label="Reactions">' . react_icons($p['rtypes'] ?? '') . ' <span class="n">' . (int) $p['rc'] . '</span> likes</span><span aria-hidden="true">·</span><a href="#" data-ctoggle><span class="cc">' . (int) $p['cc'] . '</span> comments</a></div></div>' .
        '<div class="cbox" hidden><div class="clist"></div><form class="cform"><input name="content" maxlength="1000" placeholder="Write a comment..." aria-label="Write a comment" autocomplete="off" required><button>Send</button></form></div></article>';
    return $h;
}

/** Create an announcement + its feed post + notifications. Returns post id. Admin only (caller checks). */
function create_announcement($uid, $title, $content, $priority)
{
    q('INSERT INTO announcements(title,content,priority,created_by) VALUES(?,?,?,?)', [$title, $content, $priority, $uid]);
    $aid = (int) db()->lastInsertId();
    q("INSERT INTO posts(user_id,content,post_type,announcement_id) VALUES(?,?, 'announcement',?)", [$uid, $title . "\n\n" . $content, $aid]);
    $pid = (int) db()->lastInsertId();
    foreach (q("SELECT id FROM users WHERE role='faculty' AND status='active'")->fetchAll() as $f) {
        notify($f['id'], ($priority === 'urgent' ? 'Urgent: ' : 'New announcement: ') . mb_substr($title, 0, 80), mb_substr($content, 0, 140), 'announcement', '/announcements.php#a' . $pid);
    }
    log_activity('announcement_created', $title);
    return $pid;
}

function save_image($f, $dir = 'posts')
{
    if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (
        $f['error'] !== UPLOAD_ERR_OK ||
        $f['size'] > 3145728 ||
        !is_uploaded_file($f['tmp_name'])
    ) {
        throw new Exception('Image must be under 3 MB.');
    }
    if (!in_array($dir, ['posts', 'profiles', 'covers'], true)) {
        throw new Exception('Invalid upload target.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    $info = $ext ? @getimagesize($f['tmp_name']) : false;
    if (!$ext || !$info || $info['mime'] !== $mime) {
        throw new Exception('Only JPG, PNG or WEBP images are allowed.');
    }
    [$w, $h] = $info;
    if ($w < 1 || $h < 1 || $w > 8000 || $h > 8000 || $w * $h > 40000000) {
        throw new Exception('Image dimensions are too large (max 8000 px).');
    }
    $n = bin2hex(random_bytes(16)) . '.' . $ext;
    $dest = __DIR__ . '/../uploads/' . $dir . '/' . $n;
    if (!function_exists('imagecreatefromjpeg')) {
        if (!move_uploaded_file($f['tmp_name'], $dest)) {
            throw new Exception('Upload failed.');
        }
        return $n;
    } // GD missing: validated copy
    // Re-encode through GD: strips EXIF/metadata and any payload hidden in the file, then resize.
    $im = [
        'jpg' => 'imagecreatefromjpeg',
        'png' => 'imagecreatefrompng',
        'webp' => 'imagecreatefromwebp',
    ][$ext]($f['tmp_name']);
    if (!$im) {
        throw new Exception('The image could not be processed.');
    }
    if ($ext === 'jpg' && function_exists('exif_read_data')) {
        $o = @exif_read_data($f['tmp_name'])['Orientation'] ?? 1;
        $rot = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        if ($rot) {
            $im = imagerotate($im, $rot, 0);
        }
    }
    $max = $dir === 'profiles' ? 600 : 1600;
    $W = imagesx($im);
    $H = imagesy($im);
    if (max($W, $H) > $max) {
        $r = $max / max($W, $H);
        $t = imagecreatetruecolor((int) round($W * $r), (int) round($H * $r));
        if ($ext !== 'jpg') {
            imagealphablending($t, false);
            imagesavealpha($t, true);
        }
        imagecopyresampled($t, $im, 0, 0, 0, 0, imagesx($t), imagesy($t), $W, $H);
        $im = $t;
    }
    $ok =
        $ext === 'jpg'
            ? imagejpeg($im, $dest, 85)
            : ($ext === 'png'
                ? imagepng($im, $dest, 6)
                : imagewebp($im, $dest, 82));
    if (!$ok) {
        throw new Exception('The image could not be saved.');
    }
    @chmod($dest, 0644);
    return $n;
}

/**
 * ---- Connections (one relationship row per UNORDERED pair, whichever direction it was requested) ----
 * Table: connections(requester_id, addressee_id, status pending|accepted|rejected|blocked).
 * The UNIQUE key only covers one direction, so every write goes through conn_lock(), a per-pair database lock;
 * without it two simultaneous requests (A->B and B->A) could both insert and leave two rows.
 * Only active faculty accounts take part: administrators are administrative-only and are never connectable.
 */
function conn_row($me, $o)
{
    // Deterministic even if legacy data holds both directions: accepted first, then pending, then the oldest row.
    return q(
        "SELECT * FROM connections WHERE (requester_id=? AND addressee_id=?) OR (requester_id=? AND addressee_id=?) ORDER BY FIELD(status,'accepted','pending','rejected','blocked'), id LIMIT 1",
        [$me, $o, $o, $me],
    )->fetch();
}
/** NONE | OUT (I sent, pending) | IN (they sent, pending) | CONNECTED | DECLINED_OUT (they ignored my request) */
function conn_state($me, $o, $row = false)
{
    $c = $row === false ? conn_row($me, $o) : $row;
    if (!$c) {
        return 'NONE';
    }
    if ($c['status'] === 'accepted') {
        return 'CONNECTED';
    }
    if ($c['status'] === 'pending') {
        return $c['requester_id'] == $me ? 'OUT' : 'IN';
    }
    if ($c['status'] === 'rejected') {
        return $c['requester_id'] == $me ? 'DECLINED_OUT' : 'NONE';
    }
    return 'NONE';
}
function conn_lock($a, $b)
{
    $k = 'ccis_conn_' . min((int) $a, (int) $b) . '_' . max((int) $a, (int) $b);
    return q('SELECT GET_LOCK(?,5)', [$k])->fetchColumn() == 1 ? $k : null;
}
function conn_unlock($k)
{
    if ($k) {
        q('SELECT RELEASE_LOCK(?)', [$k]);
    }
}
/** Run $fn while holding the pair lock. Returns [ok, message]. */
function conn_locked($a, $b, callable $fn)
{
    $k = conn_lock($a, $b);
    if (!$k) {
        return [false, 'The server is busy. Please try again.'];
    }
    try {
        return $fn();
    } finally {
        conn_unlock($k);
    }
}
function conn_name($uid)
{
    return (string) q("SELECT CONCAT(first_name,' ',last_name) FROM users WHERE id=?", [$uid])->fetchColumn();
}
/** Send a request. If the other person already asked me, that is mutual intent: connect straight away. */
function conn_request($me, $other)
{
    $me = (int) $me;
    $other = (int) $other;
    if ($other < 1 || $me === $other) {
        return [false, 'You cannot connect with yourself.'];
    }
    $t = q('SELECT role,status FROM users WHERE id=?', [$other])->fetch();
    if (!$t || $t['status'] !== 'active') {
        return [false, 'That account is not available.'];
    }
    if ($t['role'] !== 'faculty') {
        return [false, 'Administrator accounts are not part of the faculty network and cannot be connected with.'];
    }
    return conn_locked($me, $other, function () use ($me, $other) {
        $ex = conn_row($me, $other);
        $st = conn_state($me, $other, $ex);
        if ($st === 'CONNECTED') {
            return [false, 'You are already connected.'];
        }
        if ($st === 'OUT' || $st === 'DECLINED_OUT') {
            return [false, 'Your request has already been sent.'];
        }
        if ($st === 'IN') {
            q("UPDATE connections SET status='accepted' WHERE id=? AND status='pending'", [$ex['id']]);
            conn_notify_accept($me, $other);
            return [true, 'They had already asked to connect, so you are now connected.'];
        }
        if ($ex) { // my own earlier decline of their request: start a fresh request from me
            q('DELETE FROM connections WHERE id=?', [$ex['id']]);
        }
        q("INSERT INTO connections(requester_id,addressee_id,status) VALUES(?,?,'pending')", [$me, $other]);
        notify($other, 'Connection request', conn_name($me) . ' wants to connect with you.', 'connection', '/directory.php?view=invites');
        log_activity('connection_requested', 'User ' . $other);
        return [true, 'Connection request sent.'];
    });
}
function conn_notify_accept($acceptor, $requester)
{
    notify($requester, 'Connection accepted', conn_name($acceptor) . ' accepted your connection request.', 'connection', '/profile.php?id=' . (int) $acceptor);
    log_activity('connection_accepted', 'User ' . (int) $requester);
}
/** Accept/decline: only the ADDRESSEE of a still-pending request can answer it. $id is the connection row. */
function conn_respond($me, $id, $accept)
{
    $c = q("SELECT * FROM connections WHERE id=? AND addressee_id=? AND status='pending'", [(int) $id, (int) $me])->fetch();
    if (!$c) {
        return [false, 'That request is no longer available.'];
    }
    return conn_locked($me, $c['requester_id'], function () use ($me, $c, $accept) {
        $n = q("UPDATE connections SET status=? WHERE id=? AND addressee_id=? AND status='pending'", [$accept ? 'accepted' : 'rejected', $c['id'], $me])->rowCount();
        if (!$n) {
            return [false, 'That request was already answered.'];
        }
        if ($accept) {
            conn_notify_accept($me, $c['requester_id']); // exactly once: only the request that really changed the row notifies
            return [true, 'You are now connected.'];
        }
        return [true, 'Request declined.'];
    });
}
/** Withdraw my pending request, or remove an accepted connection (either side may remove). */
function conn_end($me, $id)
{
    $c = q("SELECT * FROM connections WHERE id=? AND (requester_id=? OR addressee_id=?)", [(int) $id, (int) $me, (int) $me])->fetch();
    if (!$c || !($c['status'] === 'accepted' || ($c['status'] === 'pending' && $c['requester_id'] == $me))) {
        return [false, 'Nothing to remove.'];
    }
    return conn_locked($c['requester_id'], $c['addressee_id'], function () use ($c) {
        q('DELETE FROM connections WHERE id=?', [$c['id']]);
        return [true, $c['status'] === 'accepted' ? 'Connection removed.' : 'Request withdrawn.'];
    });
}
/** One-off cleanup of legacy duplicates (both directions, or repeated rows): keep accepted > pending > rejected, then the oldest. */
function conn_repair_duplicates()
{
    $n = 0;
    foreach (q('SELECT LEAST(requester_id,addressee_id) lo, GREATEST(requester_id,addressee_id) hi FROM connections GROUP BY lo,hi HAVING COUNT(*)>1')->fetchAll() as $p) {
        $rows = q("SELECT id FROM connections WHERE (requester_id=? AND addressee_id=?) OR (requester_id=? AND addressee_id=?) ORDER BY FIELD(status,'accepted','pending','rejected','blocked'), id", [$p['lo'], $p['hi'], $p['hi'], $p['lo']])->fetchAll(PDO::FETCH_COLUMN);
        array_shift($rows);
        foreach ($rows as $id) {
            q('DELETE FROM connections WHERE id=?', [$id]);
            $n++;
        }
    }
    return $n;
}
function conn_form($act, $id, $label, $cls, $back, $confirm = '')
{
    return '<form method="post" action="' . BASE . '/network.php" class="d-inline"' . ($confirm ? ' data-confirm="' . e($confirm) . '" data-ok-label="' . e(strip_tags($label)) . '"' : '') . '>' .
        csrf_field() . '<input type="hidden" name="act" value="' . $act . '"><input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="back" value="' . e($back) . '"><button class="btn btn-sm ' . $cls . '">' . $label . '</button></form> ';
}
function conn_buttons($me, $o, $c, $back)
{
    if ($c && $c['status'] === 'rejected' && $c['requester_id'] == $me) {
        return '<span class="bdg">' . ico('clock') . ' Request sent</span> '; // a declined request is not announced to the sender
    }
    if (!$c || $c['status'] === 'rejected') {
        return conn_form('connect', $o, ico('user-plus') . ' Connect', 'btn-success', $back);
    }
    if ($c['status'] === 'accepted') {
        return '<span class="bdg ok">' . ico('check') . ' Connected</span> ' . conn_form('remove', $c['id'], 'Remove', 'btn-outline-secondary', $back, 'Remove this connection?');
    }
    if ($c['status'] === 'pending') {
        return $c['requester_id'] == $me
            ? '<span class="bdg">' . ico('clock') . ' Request sent</span> ' . conn_form('remove', $c['id'], 'Withdraw', 'btn-outline-secondary', $back, 'Withdraw this connection request?')
            : conn_form('accept', $c['id'], ico('check') . ' Accept', 'btn-success', $back) . conn_form('reject', $c['id'], 'Decline', 'btn-outline-secondary', $back);
    }
    return '';
}
