<?php
require_once __DIR__ . '/bootstrap.php';

/** True for empty values and the placeholders shipped in .env.example. */
function paymongo_is_placeholder($v): bool
{
    $v = (string) $v;
    return $v === '' || str_contains($v, 'your_') || str_contains($v, 'xxxx');
}
function paymongo_configured(): bool
{
    return !paymongo_is_placeholder(env('PAYMONGO_SECRET_KEY'));
}
/** 'live' when a live secret key is configured (or PAYMENT_MODE=live), otherwise 'test'. */
function paymongo_mode(): string
{
    $k = (string) env('PAYMONGO_SECRET_KEY');
    return str_starts_with($k, 'sk_live_') || (!$k && env('PAYMENT_MODE', 'test') === 'live') ? 'live' : 'test';
}
/** The only text a user may see after a payment error. Technical detail is appended in APP_ENV=local only. */
function pm_user_error(array $r = []): string
{
    return 'Payment could not be processed. Please try again later.' .
        (is_local() ? ' [DEV: HTTP ' . ($r['_http'] ?? '?') . ' - ' . (($r['_err'] ?? '') ?: 'no detail') . ']' : '');
}

/**
 * Allowed payment state changes. refunded is terminal (never re-applied). failed/cancelled -> paid exists only for the
 * case where PayMongo itself reports the checkout as paid after we gave up on it (money was really received).
 */
function payment_transition_allowed(string $from, string $to): bool
{
    return in_array($to, [
        'pending' => ['paid', 'failed', 'cancelled'],
        'paid' => ['refunded'],
        'failed' => ['paid'],
        'cancelled' => ['paid'],
        'refunded' => [],
    ][$from] ?? [], true);
}
/** pending -> failed (e.g. checkout creation failed). Never touches the bill. */
function mark_payment_failed($pid): bool
{
    return q("UPDATE payments SET status='failed' WHERE id=? AND status='pending'", [$pid])->rowCount() === 1;
}

/** Call the PayMongo API. Always returns an array; '_http' holds the HTTP status (0 = network error). Never throws. */
function pm($method, $path, $body = null)
{
    if (!paymongo_configured()) {
        error_log('[ccis] PayMongo call skipped: PAYMONGO_SECRET_KEY is not configured');
        return ['_http' => 0, '_err' => 'PAYMONGO_SECRET_KEY is not configured'];
    }
    // PAYMONGO_API_BASE is a local-development hook (point it at a mock server). It is ignored unless APP_ENV=local.
    $base = is_local() && env('PAYMONGO_API_BASE') !== '' ? rtrim(env('PAYMONGO_API_BASE'), '/') : 'https://api.paymongo.com/v1';
    $c = curl_init($base . $path);
    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => 1,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_USERPWD => env('PAYMONGO_SECRET_KEY') . ':',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if ($body) {
        curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = curl_exec($c);
    $http = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
    $curlError = $raw === false ? curl_error($c) : '';
    if ($raw === false) {
        error_log('[ccis] PayMongo cURL error: ' . $curlError);
    }
    curl_close($c);
    $j = json_decode($raw ?: '{}', true) ?: [];
    $j['_http'] = $http;
    // Human-readable reason, shown to users only when APP_ENV=local.
    $j['_err'] = $curlError ?: ($j['errors'][0]['detail'] ?? '');
    if ($http >= 400) {
        error_log('[ccis] PayMongo ' . $method . ' ' . $path . ' -> HTTP ' . $http . ' ' . $j['_err']);
    }
    return $j;
}

/**
 * Verify a checkout with PayMongo (server-to-server) and apply it exactly once.
 * State rules: see payment_transition_allowed(). paid stays paid (never applied twice); refunded is terminal.
 * Checks: amount in cents + currency + paid status + the checkout's reference/metadata must match THIS local payment.
 */
function finalize_payment($pid)
{
    $p = q('SELECT * FROM payments WHERE id=?', [$pid])->fetch();
    if (!$p || $p['status'] === 'refunded') {
        return false;
    }
    if ($p['status'] === 'paid') {
        return true;
    }
    if (!$p['paymongo_checkout_id']) {
        return false;
    }
    $s = pm('GET', '/checkout_sessions/' . $p['paymongo_checkout_id']);
    if (($s['_http'] ?? 0) !== 200) {
        return false;
    }
    // The checkout must be the one created for THIS local payment (reference + metadata), never just any paid session.
    $sa = $s['data']['attributes'] ?? [];
    if (
        (isset($sa['reference_number']) && $sa['reference_number'] !== $p['reference_number']) ||
        (isset($sa['metadata']['payment_id']) && (string) $sa['metadata']['payment_id'] !== (string) $p['id'])
    ) {
        log_activity('payment_mismatch', 'Checkout/reference mismatch for ' . $p['reference_number'], $p['faculty_id']);
        return false;
    }
    $paid = null;
    $cents = (int) round($p['amount'] * 100);
    foreach ($sa['payments'] ?? [] as $x) {
        if (
            ($x['attributes']['status'] ?? '') === 'paid' &&
            (int) ($x['attributes']['amount'] ?? 0) === $cents &&
            strtoupper($x['attributes']['currency'] ?? 'PHP') === 'PHP'
        ) {
            $paid = $x;
            break;
        }
    }
    if (!$paid) {
        return false;
    }
    $db = db();
    $db->beginTransaction();
    try {
        $l = q('SELECT status FROM payments WHERE id=? FOR UPDATE', [$pid])->fetch();
        if (payment_transition_allowed($l['status'], 'paid')) {
            $b = q('SELECT amount_due,amount_paid FROM faculty_bills WHERE id=? FOR UPDATE', [
                $p['faculty_bill_id'],
            ])->fetch();
            q(
                "UPDATE payments SET status='paid',paymongo_payment_id=?,payment_method=?,paid_at=NOW() WHERE id=?",
                [$paid['id'], $paid['attributes']['source']['type'] ?? 'checkout', $pid],
            );
            q('UPDATE faculty_bills SET amount_paid=LEAST(amount_due,amount_paid+?) WHERE id=?', [
                $p['amount'],
                $p['faculty_bill_id'],
            ]);
            refresh_bills($p['faculty_bill_id']);
            notify(
                $p['faculty_id'],
                'Payment successful',
                'Payment ' .
                    $p['reference_number'] .
                    ' of ' .
                    peso($p['amount']) .
                    ' was verified.',
                'payment',
                '/receipt.php?id=' . (int) $pid,
            );
            log_activity('payment_verified', 'Ref ' . $p['reference_number'], $p['faculty_id']);
            if ($b['amount_paid'] + $p['amount'] > $b['amount_due'] + 0.001) {
                log_activity(
                    'payment_overpaid',
                    'Ref ' .
                        $p['reference_number'] .
                        ' exceeds balance; needs manual refund/reconciliation',
                    $p['faculty_id'],
                );
            }
        }
        $db->commit();
        return true;
    } catch (Throwable $t) {
        $db->rollBack();
        error_log('[ccis] finalize_payment #' . $pid . ': ' . $t->getMessage());
        return false;
    }
}

/** Cancel a still-pending payment and expire its checkout so it can no longer be paid. */
function cancel_pending_payment($pid)
{
    $p = q("SELECT * FROM payments WHERE id=? AND status='pending'", [$pid])->fetch();
    if (!$p || !payment_transition_allowed('pending', 'cancelled')) {
        return;
    }
    if ($p['paymongo_checkout_id']) {
        pm('POST', '/checkout_sessions/' . $p['paymongo_checkout_id'] . '/expire');
    }
    q("UPDATE payments SET status='cancelled' WHERE id=? AND status='pending'", [$pid]);
}

/** Apply a verified full refund: paid -> refunded, balance restored. Idempotent. */
function mark_payment_refunded($pid)
{
    $db = db();
    $db->beginTransaction();
    try {
        $p = q('SELECT * FROM payments WHERE id=? FOR UPDATE', [$pid])->fetch();
        if (!$p || !payment_transition_allowed($p['status'], 'refunded')) {
            $db->commit();
            return false;
        }
        q("UPDATE payments SET status='refunded',refunded_at=NOW() WHERE id=?", [$pid]);
        q('UPDATE faculty_bills SET amount_paid=GREATEST(amount_paid-?,0) WHERE id=?', [
            $p['amount'],
            $p['faculty_bill_id'],
        ]);
        refresh_bills($p['faculty_bill_id']);
        notify(
            $p['faculty_id'],
            'Payment refunded',
            'Payment ' . $p['reference_number'] . ' of ' . peso($p['amount']) . ' was refunded.',
            'payment',
            '/faculty/payments.php',
        );
        log_activity('payment_refunded', 'Ref ' . $p['reference_number'], $p['faculty_id']);
        $db->commit();
        return true;
    } catch (Throwable $t) {
        $db->rollBack();
        error_log('[ccis] refund #' . $pid . ': ' . $t->getMessage());
        return false;
    }
}

/** Re-check a PayMongo payment id: refunded only if its refunds (per the API, not the webhook body) cover the full amount. */
function verify_and_apply_refund($pmPaymentId)
{
    $p = q("SELECT * FROM payments WHERE paymongo_payment_id=? AND status='paid'", [
        $pmPaymentId,
    ])->fetch();
    if (!$p) {
        return false;
    }
    $r = pm('GET', '/payments/' . rawurlencode($pmPaymentId));
    if (($r['_http'] ?? 0) !== 200) {
        return false;
    }
    $sum = 0;
    foreach ($r['data']['attributes']['refunds'] ?? [] as $f) {
        if (($f['attributes']['status'] ?? '') === 'succeeded') {
            $sum += (int) ($f['attributes']['amount'] ?? 0);
        }
    }
    if ($sum >= (int) round($p['amount'] * 100)) {
        return mark_payment_refunded($p['id']);
    }
    if ($sum > 0) {
        log_activity(
            'payment_partial_refund',
            'Ref ' . $p['reference_number'] . ' needs manual reconciliation',
            $p['faculty_id'],
        );
    }
    return false;
}

/** Admin tool: settle pending payments. Paid ones are applied; pending older than 24h are expired and cancelled. */
function reconcile_pending()
{
    $n = ['paid' => 0, 'cancelled' => 0];
    foreach (
        q(
            "SELECT id,created_at FROM payments WHERE status='pending' AND created_at<NOW()-INTERVAL 30 MINUTE ORDER BY id LIMIT 100",
        )->fetchAll()
        as $x
    ) {
        if (finalize_payment($x['id'])) {
            $n['paid']++;
        } elseif (strtotime($x['created_at']) < time() - 86400) {
            cancel_pending_payment($x['id']);
            $n['cancelled']++;
        }
    }
    return $n;
}
