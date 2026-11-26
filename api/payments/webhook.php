<?php require '../../inc/paymongo.php';
// PayMongo webhook. Signature-verified; every action re-verifies with the PayMongo API, so replays and duplicates are harmless.
$secret = env('PAYMONGO_WEBHOOK_SECRET');
if (paymongo_is_placeholder($secret)) {
    error_log('[ccis] webhook rejected: PAYMONGO_WEBHOOK_SECRET not configured');
    http_response_code(503);
    exit('not configured');
}
$raw = file_get_contents('php://input');
if (strlen($raw) > 1048576) {
    http_response_code(413);
    exit();
}
$h = [];
foreach (explode(',', $_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? '') as $kv) {
    $x = explode('=', $kv, 2);
    if (count($x) == 2) {
        $h[trim($x[0])] = trim($x[1]);
    }
}
// PayMongo sends both a test (te) and a live (li) signature; only the one for our key mode is valid.
$expected = paymongo_mode() === 'live' ? $h['li'] ?? '' : $h['te'] ?? '';
if (
    !$expected ||
    !isset($h['t']) ||
    !hash_equals(hash_hmac('sha256', $h['t'] . '.' . $raw, $secret), $expected)
) {
    http_response_code(400);
    exit('bad signature');
}
$ev = json_decode($raw, true);
$type = (string) ($ev['data']['attributes']['type'] ?? '');
$obj = $ev['data']['attributes']['data'] ?? [];
$evId = (string) ($ev['data']['id'] ?? '');
// Duplicate deliveries: a processed event id is acknowledged and ignored. A delivery that failed earlier
// (processed_at still NULL) is processed again. Even without this table every handler below is idempotent.
$track = $evId !== '' && preg_match('/^[A-Za-z0-9_\-]{1,80}$/', $evId);
if ($track) {
    try {
        q('INSERT IGNORE INTO webhook_events(event_id,event_type) VALUES(?,?)', [$evId, substr($type, 0, 80)]);
        if (q('SELECT processed_at FROM webhook_events WHERE event_id=?', [$evId])->fetchColumn()) {
            http_response_code(200);
            exit('duplicate');
        }
    } catch (Throwable $t) {
        $track = false; // migration_002 not applied yet: continue without the event ledger
        error_log('[ccis] webhook_events unavailable (run migration_002): ' . $t->getMessage());
    }
}
try {
    if ($type === 'checkout_session.payment.paid') {
        // Never trust the body: finalize_payment re-fetches the checkout from PayMongo and checks amount + reference.
        $p = q('SELECT id FROM payments WHERE paymongo_checkout_id=?', [(string) ($obj['id'] ?? '')])->fetch();
        if ($p) {
            if (!finalize_payment($p['id'])) {
                throw new RuntimeException('paid event could not be verified yet'); // -> HTTP 500 so PayMongo retries
            }
        } else {
            log_activity('webhook_unknown_payment', 'Paid event for an unknown checkout', null);
        }
    } elseif ($type === 'payment.refunded' || $type === 'payment.refund.updated') {
        $pid = $obj['id'] ?? ($obj['attributes']['payment_id'] ?? '');
        if (is_string($pid) && $pid !== '') {
            verify_and_apply_refund($pid);
        }
    } elseif ($type === 'payment.failed') {
        // A failed attempt does not end a checkout session (the payer may retry), so the local payment stays
        // pending; stale ones are expired by checkout-expiry / the admin reconcile tool.
        log_activity('payment_attempt_failed', 'PayMongo reported a failed attempt', null);
    }
    if ($track) {
        q('UPDATE webhook_events SET processed_at=NOW() WHERE event_id=?', [$evId]);
    }
} catch (Throwable $t) {
    error_log('[ccis] webhook ' . $type . ': ' . $t->getMessage());
    http_response_code(500);
    exit('error');
} // 500 => PayMongo retries
http_response_code(200);
echo 'ok';
