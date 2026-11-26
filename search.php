<?php
require 'inc/bootstrap.php';
require_once 'inc/search.php';
$u = require_login();
$qs = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$tokens = search_tokens($qs);
$cat = isset(SEARCH_CATS[$_GET['cat'] ?? '']) ? $_GET['cat'] : 'all';
$sort = ($_GET['sort'] ?? '') === 'newest' ? 'newest' : 'relevance';
$pg = max(1, min(200, (int) ($_GET['page'] ?? 1)));
$per = 10;
$ready = mb_strlen($qs) >= 2 && $tokens;
$err = false;
$counts = [];
$rows = [];
if ($ready) {
    if (!rate_ok('search_page', 120, 60, $u['id'])) {
        abort(429);
    }
    try {
        foreach (array_keys(SEARCH_CATS) as $c) {
            $counts[$c] = search_count($c, $qs, $tokens);
        }
        if ($cat === 'all') {
            foreach (SEARCH_CATS as $c => $_) {
                if ($counts[$c]) {
                    $rows[$c] = search_rows($c, $qs, $tokens, $sort, 4);
                }
            }
        } elseif ($counts[$cat]) {
            $rows[$cat] = search_rows($cat, $qs, $tokens, $sort, $per, ($pg - 1) * $per);
        }
    } catch (Throwable $t) {
        error_log('[ccis] search failed: ' . $t->getMessage());
        $err = true;
    }
}
$total = array_sum($counts);
$url = fn(array $o = []) => BASE . '/search.php?' . http_build_query(array_filter(array_merge(['q' => $qs, 'cat' => $cat === 'all' ? '' : $cat, 'sort' => $sort === 'relevance' ? '' : $sort, 'page' => 1], $o), fn($v) => $v !== '' && $v !== null && $v !== 1));
head($qs !== '' ? 'Search: ' . $qs : 'Search');
echo page_header('Search', $ready && !$err ? number_format($total) . ' result' . ($total == 1 ? '' : 's') . ' for “' . $qs . '”' : 'Find colleagues, research, events and conversations across the college.');
?>
<form class="card filters sr-form" role="search" action="<?= BASE ?>/search.php" method="get">
<input class="form-control grow" name="q" value="<?= e($qs) ?>" placeholder="Search CCIS Connect..." aria-label="Search CCIS Connect" maxlength="80" autocomplete="off"<?= $qs === '' ? ' autofocus' : '' ?>>
<?php if ($cat !== 'all') { echo '<input type="hidden" name="cat" value="' . e($cat) . '">'; } ?>
<select name="sort" class="form-select" aria-label="Sort results"><option value="relevance">Best match</option><option value="newest"<?= $sort === 'newest' ? ' selected' : '' ?>>Newest first</option></select>
<button class="btn btn-success"><?= ico('magnifying-glass') ?> Search</button>
<?php if ($qs !== '') { echo '<a class="btn btn-outline-secondary" href="' . BASE . '/search.php">' . ico('xmark') . ' Clear</a>'; } ?>
</form>
<?php
if ($qs === '') {
    echo empty_card('magnifying-glass', 'Search CCIS Connect', 'Type a name, topic or keyword. Try a colleague, a research area or an event.');
} elseif (!$ready) {
    echo empty_card('keyboard', 'Keep typing', 'Enter at least 2 characters to search.');
} elseif ($err) {
    echo empty_card('triangle-exclamation', 'Search is unavailable', 'Something went wrong while searching. Please try again in a moment.');
} else {
    // Category tabs keep the query and sort
    echo '<nav class="tabs sr-tabs" aria-label="Result categories"><a href="' . e($url(['cat' => ''])) . '"' . ($cat === 'all' ? ' class="on" aria-current="page"' : '') . '>All <span class="bdg">' . $total . '</span></a>';
    foreach (SEARCH_CATS as $c => [$label, $icon]) {
        echo '<a href="' . e($url(['cat' => $c])) . '"' . ($cat === $c ? ' class="on" aria-current="page"' : '') . '>' . ico($icon) . ' ' . e($label) . ' <span class="bdg">' . (int) $counts[$c] . '</span></a>';
    }
    echo '</nav>';
    if (!$total) {
        echo empty_card('magnifying-glass', 'No results for “' . $qs . '”', 'Check the spelling, try fewer words or a broader term.');
    } elseif ($cat !== 'all' && !$counts[$cat]) {
        echo empty_card(SEARCH_CATS[$cat][1], 'No ' . strtolower(SEARCH_CATS[$cat][0]) . ' matches', 'Other categories do have results: pick one of the tabs above.');
    } else {
        foreach ($rows as $c => $list) {
            [$label, $icon] = SEARCH_CATS[$c];
            echo '<section class="card wg mb-3 sr-sec" aria-label="' . e($label) . ' results"><h2><span>' . ico($icon, 'text-success me-1') . e($label) . ' <span class="bdg">' . (int) $counts[$c] . '</span></span>' .
                ($cat === 'all' && $counts[$c] > count($list) ? '<a href="' . e($url(['cat' => $c])) . '">See all ' . (int) $counts[$c] . '</a>' : '') . '</h2>';
            foreach ($list as $x) {
                $i = search_item($c, $x);
                $lead = $c === 'faculty' ? avatar($x, 'av-sm') : '<span class="gi">' . ico($icon) . '</span>';
                $body = $i['body'] ? '<p class="sr-sn">' . hl(snippet($i['body'], $tokens), $tokens) . '</p>' : '';
                echo '<a class="mini sr-hit" href="' . e($i['href']) . '">' . $lead . '<div class="t"><b>' . hl($i['title'], $tokens) . '</b><small>' . e($i['sub']) . '</small>' . $body . '</div></a>';
            }
            echo '</section>';
        }
        if ($cat !== 'all') {
            $pages = (int) ceil($counts[$cat] / $per);
            if ($pages > 1) {
                echo '<nav aria-label="Search pages"><ul class="pagination pagination-sm justify-content-center">';
                echo '<li class="page-item' . ($pg <= 1 ? ' disabled' : '') . '"><a class="page-link" href="' . e($url(['page' => max(1, $pg - 1)])) . '">Previous</a></li>';
                for ($i = max(1, $pg - 2); $i <= min($pages, $pg + 2); $i++) {
                    echo '<li class="page-item' . ($i === $pg ? ' active' : '') . '"><a class="page-link" href="' . e($url(['page' => $i])) . '">' . $i . '</a></li>';
                }
                echo '<li class="page-item' . ($pg >= $pages ? ' disabled' : '') . '"><a class="page-link" href="' . e($url(['page' => min($pages, $pg + 1)])) . '">Next</a></li></ul></nav>';
            }
        }
    }
}
foot();
