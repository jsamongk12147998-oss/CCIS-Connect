<?php
/**
 * Outgoing email (password reset, account/security notices). NOT used for 2FA codes —
 * faculty 2FA is Google Authenticator only.
 *
 * Configure SMTP in .env (MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_ENCRYPTION,
 * MAIL_FROM, MAIL_FROM_NAME). With MAIL_HOST empty it falls back to PHP mail() when MAIL_FROM is set.
 */
if (!function_exists('e')) {
    http_response_code(403);
    exit();
}

function mail_configured(): bool
{
    return env('MAIL_FROM') !== '' && (env('MAIL_HOST') !== '' || function_exists('mail'));
}
/** Plain-text email. Returns true if handed to the transport. Never throws and never logs credentials. */
function send_mail(string $to, string $subject, string $body, string $toName = ''): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !mail_configured()) {
        return false;
    }
    $subject = str_replace(["\r", "\n"], ' ', $subject); // header-injection guard
    $from = env('MAIL_FROM');
    $fromName = env('MAIL_FROM_NAME', 'CCIS Connect');
    try {
        if (env('MAIL_HOST') !== '') {
            require_once __DIR__ . '/../vendor/autoload.php';
            $m = new PHPMailer\PHPMailer\PHPMailer(true);
            $m->isSMTP();
            $m->Host = env('MAIL_HOST');
            $m->Port = (int) env('MAIL_PORT', '587');
            $enc = strtolower(env('MAIL_ENCRYPTION', 'tls'));
            $m->SMTPSecure =
                $enc === 'ssl' ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                : ($enc === 'tls' ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS : '');
            $m->SMTPAutoTLS = $enc !== 'none' && $enc !== '';
            if (env('MAIL_USERNAME') !== '') {
                $m->SMTPAuth = true;
                $m->Username = env('MAIL_USERNAME');
                $m->Password = env('MAIL_PASSWORD');
            }
            $m->Timeout = 15;
            $m->CharSet = 'UTF-8';
            $m->setFrom($from, $fromName);
            $m->addAddress($to, $toName);
            $m->Subject = $subject;
            $m->Body = $body;
            $m->isHTML(false);
            return $m->send();
        }
        return @mail($to, $subject, $body, 'From: ' . $fromName . ' <' . $from . '>');
    } catch (Throwable $t) {
        error_log('[ccis] send_mail failed: ' . get_class($t) . ': ' . $t->getMessage());
        return false;
    }
}
