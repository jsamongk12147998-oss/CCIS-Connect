<?php
// Shared by auth/forgot.php and admin/faculty.php. Not a page: direct access is blocked.
if (!function_exists('e')) {
    http_response_code(403);
    exit();
}
/** Issue a one-time reset link (hash stored, 60-minute expiry). Returns the plaintext link, never stored. */
function issue_reset_link($uid)
{
    q('UPDATE password_resets SET used_at=NOW() WHERE user_id=? AND used_at IS NULL', [$uid]);
    $tok = bin2hex(random_bytes(32));
    q(
        'INSERT INTO password_resets(user_id,token_hash,expires_at) VALUES(?,?,DATE_ADD(NOW(),INTERVAL 60 MINUTE))',
        [$uid, hash('sha256', $tok)],
    );
    return rtrim(env('APP_URL', 'http://localhost' . BASE), '/') . '/auth/reset.php?token=' . $tok;
}
