<?php
/** GET /api/search.php?q=...  ->  grouped suggestions (max 3 per category, 9 total). Auth + rate limited. */
require '../inc/bootstrap.php';
require_once '../inc/search.php';
$u = require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    abort(405, 'Method not allowed.');
}
if (!rate_ok('search_api', 90, 60, $u['id'])) {
    http_response_code(429);
    header('Retry-After: 30');
    exit(json_encode(['error' => 'Too many searches. Please wait a moment.']));
}
$qs = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$tokens = search_tokens($qs);
if (mb_strlen($qs) < 2 || !$tokens) {
    exit(json_encode(['q' => $qs, 'groups' => [], 'total' => 0, 'min' => true]));
}
$groups = [];
$total = 0;
foreach (SEARCH_CATS as $cat => [$label, $icon]) {
    if ($total >= 9) {
        break;
    }
    $rows = search_rows($cat, $qs, $tokens, 'relevance', min(3, 9 - $total));
    if (!$rows) {
        continue;
    }
    $items = array_map(function ($r) use ($cat) {
        $i = search_item($cat, $r);
        return ['title' => $i['title'], 'sub' => $i['sub'], 'href' => $i['href']];
    }, $rows);
    $total += count($items);
    $groups[] = ['cat' => $cat, 'label' => $label, 'icon' => $icon, 'items' => $items];
}
echo json_encode(['q' => $qs, 'groups' => $groups, 'total' => $total, 'tokens' => $tokens], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
