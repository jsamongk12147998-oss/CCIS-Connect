<?php
/** Analytics date filter + CSV export + permission boundary. */
require __DIR__ . '/http_test_lib.php';
$B = rtrim($argv[1] ?? 'http://127.0.0.1:8088', '/');
$an = client(); $adm = client(); login($adm, $B, 'admin', 'Admin@12345');
pdo()->exec("UPDATE users SET must_change_password=0 WHERE username='admin'");
t('anonymous export -> login redirect', str_contains(req($an, 'GET', "$B/admin/analytics.php?export=csv")['head'], 'login.php'));
$r = req($adm, 'GET', "$B/admin/analytics.php");
t('page renders with date filter + export link', $r['code'] === 200 && str_contains($r['body'], 'name="from"') && str_contains($r['body'], 'export=csv'));
$r = req($adm, 'GET', "$B/admin/analytics.php?from=2020-01-01&to=2020-02-01");
t('valid custom range accepted (200, shows range)', $r['code'] === 200 && str_contains($r['body'], 'value="2020-01-01"'));
$r = req($adm, 'GET', "$B/admin/analytics.php?from=garbage&to=2020-13-45");
t('invalid dates fall back safely (no error)', $r['code'] === 200 && !str_contains($r['body'], 'garbage'));
$r = req($adm, 'GET', "$B/admin/analytics.php?from=1990-01-01&to=" . date('Y-m-d'));
t('huge range is capped to 53 weeks', $r['code'] === 200 && !str_contains($r['body'], 'value="1990-01-01"'));
$r = req($adm, 'GET', "$B/admin/analytics.php?from=" . date('Y-m-d', strtotime('-30 day')) . "&to=" . date('Y-m-d') . "&export=csv");
$rows = array_map('str_getcsv', array_filter(explode("\n", trim($r['body']))));
t('CSV headers + attachment', stripos($r['head'], 'text/csv') !== false && stripos($r['head'], 'attachment') !== false && $rows[0] === ['week_starting', 'posts', 'comments', 'reactions', 'new_connections']);
t('CSV has one row per week in range', count($rows) - 1 >= 4 && count($rows) - 1 <= 6, count($rows) - 1);
t('CSV numeric cells are integers', (bool) array_product(array_map(fn($x) => ctype_digit($x), array_slice($rows[1], 1))));
t('export is written to the activity log', (int) pdo()->query("SELECT COUNT(*) FROM activity_logs WHERE action='analytics_export'")->fetchColumn() >= 1);
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
