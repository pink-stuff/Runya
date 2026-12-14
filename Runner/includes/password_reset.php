<?php
/**
 * "Forgot password": emails a single-use link; the link opens reset_password.php where the person types a new password.
 * Tokens live in the `password_reset` table (created automatically, only the SHA-256 hash is stored).
 */
require_once __DIR__ . '/mail_config.php';

if (!defined('RESET_MINUTES'))        define('RESET_MINUTES', 60);
if (!defined('RESET_RESEND_SECONDS')) define('RESET_RESEND_SECONDS', 60);

function reset_ensure_table(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS password_reset (
        reset_id   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id    INT UNSIGNED NOT NULL,
        token_hash CHAR(64)     NOT NULL,
        expires_at DATETIME     NOT NULL,
        created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_reset_token (token_hash),
        KEY idx_reset_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec('DELETE FROM password_reset WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
}

/** Same password rule as the sign-up form. Returns an error message or ''. */
function reset_password_error(string $pw): string
{
    $ok = strlen($pw) >= 8 && preg_match('/[A-Z]/', $pw) && preg_match('/[a-z]/', $pw) && preg_match('/[0-9]/', $pw);
    return $ok ? '' : 'Use at least 8 characters with a number, an uppercase letter and a lowercase letter.';
}

/**
 * Creates a token for the runner OR organizer account that owns $email and emails the link.
 * Runners get a link to Runner/reset_password.php, organizers to Organizer/reset_password.php.
 * Returns null when it was sent OR when there is no eligible account (the caller never reveals which),
 * or an error string when the email could not be sent / the person asked again too soon.
 */
function send_password_reset(PDO $pdo, string $email): ?string
{
    reset_ensure_table($pdo);
    $st = $pdo->prepare("SELECT user_id, first_name, email, role, account_status FROM user WHERE email = ? AND role IN ('user', 'organizer') AND email_verified_at IS NOT NULL LIMIT 1");
    $st->execute([strtolower(trim($email))]);
    $u = $st->fetch();
    if (!$u || ($u['account_status'] ?? 'active') !== 'active') return null;

    $recent = $pdo->prepare('SELECT COUNT(*) FROM password_reset WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL ' . (int)RESET_RESEND_SECONDS . ' SECOND)');
    $recent->execute([$u['user_id']]);
    if ((int)$recent->fetchColumn() > 0) return 'Please wait a minute before asking for another email.';

    $token = bin2hex(random_bytes(32));
    $pdo->prepare('DELETE FROM password_reset WHERE user_id = ?')->execute([$u['user_id']]);
    $pdo->prepare('INSERT INTO password_reset (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ' . (int)RESET_MINUTES . ' MINUTE))')
        ->execute([$u['user_id'], hash('sha256', $token)]);

    // the Organizer portal has its own session, so organizers reset on their own page (a sibling of the Runner folder)
    $base = $u['role'] === 'organizer' ? preg_replace('#/Runner$#i', '/Organizer', mail_site_url()) : mail_site_url();
    $link = $base . '/reset_password.php?token=' . $token;
    $name = htmlspecialchars($u['first_name'], ENT_QUOTES, 'UTF-8');
    $mins = (int)RESET_MINUTES;
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;background:#f4f6fc;padding:24px">'
          . '<div style="max-width:520px;margin:0 auto;background:#fff;border-radius:16px;padding:32px;color:#1b164f">'
          . '<h2 style="margin:0 0 8px;color:#e61b72">Reset your Runya password</h2>'
          . '<p style="font-size:15px;line-height:1.6">Hi ' . $name . ',<br>we got a request to reset the password of your Runya account. Tap the button below to choose a new one.</p>'
          . '<p style="text-align:center;margin:28px 0"><a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '" '
          . 'style="background:#e61b72;color:#fff;text-decoration:none;font-weight:bold;padding:14px 28px;border-radius:999px;display:inline-block">Reset my password</a></p>'
          . '<p style="font-size:13px;color:#64748b;line-height:1.6">This link works once and expires in ' . $mins . ' minutes. '
          . 'If the button does not work, copy this address into your browser:<br><span style="word-break:break-all">' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '</span></p>'
          . '<p style="font-size:13px;color:#64748b">If you did not ask for this, you can safely ignore this email. Your password stays the same.</p>'
          . '</div></div>';
    $text = "Hi {$u['first_name']},\n\nReset your Runya password by opening this link (valid for $mins minutes, works once):\n$link\n\nIf you did not ask for this, ignore this email.";

    return mail_send($u['email'], 'Reset your Runya password', $html, $text);
}

/** The still-valid reset row for a raw token, or null. */
function reset_by_token(PDO $pdo, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    reset_ensure_table($pdo);
    $q = $pdo->prepare('SELECT r.reset_id, r.user_id, u.first_name, u.last_name, u.role, u.account_status
                          FROM password_reset r JOIN user u ON u.user_id = r.user_id
                         WHERE r.token_hash = ? AND r.expires_at >= NOW() LIMIT 1');
    $q->execute([hash('sha256', $token)]);
    return $q->fetch() ?: null;
}