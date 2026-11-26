<?php
/**
 * Shared search engine for search.php (full page) and api/search.php (suggestions).
 * - Prepared statements only; every LIKE pattern is escaped.
 * - Every category applies the same visibility rules as its own module (visible/published rows,
 *   active authors, faculty role only). Contact numbers, emails and hidden/deleted content are never searched.
 * - Relevance: exact title/name > prefix > contains in title > contains elsewhere; ties break on recency.
 */
const SEARCH_CATS = [
    'faculty' => ['Faculty', 'user-group'],
    'research' => ['Research', 'flask'],
    'events' => ['Events', 'calendar-days'],
    'discussions' => ['Discussions', 'comments'],
    'announcements' => ['Announcements', 'bullhorn'],
    'posts' => ['Posts', 'pen'],
];

function search_tokens($qs)
{
    $t = preg_split('/\s+/u', trim($qs), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $t = array_values(array_filter($t, fn($x) => mb_strlen($x) >= 2));
    return array_slice(array_unique(array_map(fn($x) => mb_substr($x, 0, 40), $t)), 0, 5);
}
/** Per-category SQL definition. Placeholders are filled by search_build(). */
function search_def($cat)
{
    $d = [
        'faculty' => [
            'from' => "users u",
            'where' => "u.role='faculty' AND u.status='active'",
            'title' => "CONCAT(u.first_name,' ',u.last_name)",
            'cols' => ["CONCAT(u.first_name,' ',u.last_name)", 'u.headline', 'u.specialization', 'u.research_interests', 'u.skills', 'u.department', 'u.position'],
            'select' => 'u.id,u.first_name,u.last_name,u.headline,u.position,u.department,u.specialization,u.profile_photo',
            'recency' => 'u.id',
        ],
        'research' => [
            'from' => 'research_projects r',
            'where' => "r.visibility='visible'",
            'title' => 'r.title',
            'cols' => ['r.title', 'r.area', 'r.summary'],
            'select' => 'r.id,r.title,r.area,r.summary,r.status,r.kind,r.seeking_collaborators',
            'recency' => 'r.id',
        ],
        'events' => [
            'from' => 'events ev',
            'where' => "ev.status='published'",
            'title' => 'ev.title',
            'cols' => ['ev.title', 'ev.description', 'ev.location', 'ev.organizer'],
            'select' => 'ev.id,ev.title,ev.description,ev.starts_at,ev.location',
            'recency' => 'ev.starts_at',
        ],
        'discussions' => [
            'from' => 'discussion_threads t',
            'where' => "t.status='visible'",
            'title' => 't.title',
            'cols' => ['t.title', 't.body', 't.category'],
            'select' => 't.id,t.title,t.category,t.body,t.created_at',
            'recency' => 't.id',
        ],
        'announcements' => [
            'from' => 'posts p LEFT JOIN announcements a ON a.id=p.announcement_id JOIN users u ON u.id=p.user_id',
            'where' => "p.status='visible' AND p.post_type='announcement' AND u.status='active'",
            'title' => "COALESCE(a.title,'')",
            'cols' => ['a.title', 'p.content'],
            'select' => "p.id,p.content,p.created_at,a.title,COALESCE(a.priority,'normal') pr",
            'recency' => 'p.id',
        ],
        'posts' => [
            'from' => 'posts p JOIN users u ON u.id=p.user_id',
            'where' => "p.status='visible' AND p.post_type<>'announcement' AND u.status='active'",
            'title' => 'p.content',
            'cols' => ['p.content'],
            'select' => 'p.id,p.content,p.created_at,u.first_name,u.last_name',
            'recency' => 'p.id',
        ],
    ];
    return $d[$cat];
}
/** @return array{0:string,1:array} WHERE sql and params */
function search_where($def, $qs, $tokens)
{
    $sql = $def['where'];
    $par = [];
    foreach ($tokens as $tok) {
        $or = [];
        foreach ($def['cols'] as $c) {
            $or[] = "$c LIKE ?";
            $par[] = like_pat($tok);
        }
        $sql .= ' AND (' . implode(' OR ', $or) . ')';
    }
    return [$sql, $par];
}
function search_count($cat, $qs, $tokens)
{
    $def = search_def($cat);
    [$w, $p] = search_where($def, $qs, $tokens);
    return (int) q("SELECT COUNT(*) FROM {$def['from']} WHERE $w", $p)->fetchColumn();
}
/** @return array rows (with 'score') */
function search_rows($cat, $qs, $tokens, $sort = 'relevance', $limit = 10, $offset = 0)
{
    $def = search_def($cat);
    [$w, $p] = search_where($def, $qs, $tokens);
    $t = $def['title'];
    $score = "(CASE WHEN LOWER($t)=LOWER(?) THEN 100 WHEN $t LIKE ? THEN 60 WHEN $t LIKE ? THEN 40 ELSE 10 END)";
    $sp = [$qs, addcslashes($qs, '%_\\') . '%', like_pat($qs)];
    $order = $sort === 'newest' ? $def['recency'] . ' DESC' : 'score DESC, ' . $def['recency'] . ' DESC';
    $sql = "SELECT {$def['select']}, $score AS score FROM {$def['from']} WHERE $w ORDER BY $order LIMIT " . (int) $limit . ' OFFSET ' . (int) $offset;
    return q($sql, array_merge($sp, $p))->fetchAll();
}
/** Render text with matching terms wrapped in <mark>. Input is escaped first; output is safe HTML. */
function hl($text, $tokens)
{
    $text = (string) $text;
    if (!$tokens) {
        return e($text);
    }
    $re = '/(' . implode('|', array_map(fn($t) => preg_quote($t, '/'), $tokens)) . ')/iu';
    $parts = preg_split($re, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return e($text);
    }
    $out = '';
    foreach ($parts as $i => $p) {
        $out .= $i % 2 ? '<mark>' . e($p) . '</mark>' : e($p);
    }
    return $out;
}
/** Short excerpt around the first match so the preview shows why the row matched. */
function snippet($text, $tokens, $len = 140)
{
    $text = trim(preg_replace('/\s+/u', ' ', (string) $text));
    if (mb_strlen($text) <= $len) {
        return $text;
    }
    $pos = 0;
    foreach ($tokens as $t) {
        $p = mb_stripos($text, $t);
        if ($p !== false) {
            $pos = $p;
            break;
        }
    }
    $start = max(0, $pos - 40);
    return ($start ? '…' : '') . mb_substr($text, $start, $len) . (($start + $len) < mb_strlen($text) ? '…' : '');
}
/** Normalised {title, sub, href, icon} for any category row (plain text; callers escape). */
function search_item($cat, $x)
{
    $B = BASE;
    switch ($cat) {
        case 'faculty':
            return ['title' => $x['first_name'] . ' ' . $x['last_name'], 'sub' => trim(($x['position'] ?: 'Faculty') . ' · ' . $x['department'], ' ·'), 'href' => "$B/profile.php?id=" . $x['id'], 'body' => $x['headline'] ?: $x['specialization']];
        case 'research':
            return ['title' => $x['title'], 'sub' => ($x['area'] ?: 'Research') . ' · ' . (RSTATUS[$x['status']][0] ?? '') . ($x['seeking_collaborators'] ? ' · Seeking collaborators' : ''), 'href' => "$B/research.php?id=" . $x['id'], 'body' => $x['summary']];
        case 'events':
            return ['title' => $x['title'], 'sub' => date('M j, Y g:i A', strtotime($x['starts_at'])) . ' · ' . ($x['location'] ?: 'TBA'), 'href' => "$B/events.php?id=" . $x['id'], 'body' => $x['description']];
        case 'discussions':
            return ['title' => $x['title'], 'sub' => $x['category'] . ' · ' . time_ago($x['created_at']), 'href' => "$B/discussions.php?id=" . $x['id'], 'body' => $x['body']];
        case 'announcements':
            return ['title' => $x['title'] ?: mb_strimwidth($x['content'], 0, 80, '…'), 'sub' => ucfirst($x['pr']) . ' · ' . time_ago($x['created_at']), 'href' => "$B/announcements.php#a" . $x['id'], 'body' => $x['content']];
        default:
            return ['title' => mb_strimwidth($x['content'], 0, 90, '…'), 'sub' => $x['first_name'] . ' ' . $x['last_name'] . ' · ' . time_ago($x['created_at']), 'href' => "$B/feed.php?post=" . $x['id'], 'body' => $x['content']];
    }
}
