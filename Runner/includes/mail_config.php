<?php
/**
 * Email (Gmail SMTP) for Runya: sends the "verify your email" link before an account can be used.
 *
 * SET-UP (one time):
 *  1. Use the Gmail account that will send the emails and turn on 2-Step Verification
 *     (https://myaccount.google.com/security).
 *  2. Create an App Password: https://myaccount.google.com/apppasswords  (16 letters; spaces are fine).
 *     Your normal Gmail password will NOT work here.
 *  3. Paste the Gmail address and the App Password below.
 *  4. Put the real values in includes/secrets.php (not in this file); that file is in .gitignore so it never reaches GitHub.
 */

// Private settings (Gmail App Password, Google secret) live in includes/secrets.php, which git ignores.
// Anything defined there wins over the defaults below. Copy secrets.example.php to secrets.php on each computer/server.
if (is_file(__DIR__ . '/secrets.php')) require_once __DIR__ . '/secrets.php';
if (!defined('MAIL_USERNAME'))     define('MAIL_USERNAME',     'sheilamaeomalay@gmail.com');
if (!defined('MAIL_APP_PASSWORD')) define('MAIL_APP_PASSWORD', 'tvkyarbpwdyqwbee');   // <- paste the 16-letter App Password for runyasoleyte@gmail.com here
if (!defined('MAIL_FROM_NAME'))    define('MAIL_FROM_NAME',    'Runya Southern Leyte');
if (!defined('MAIL_HOST'))         define('MAIL_HOST',         'smtp.gmail.com');
if (!defined('MAIL_PORT'))         define('MAIL_PORT',         587);
if (!defined('MAIL_ENCRYPTION'))   define('MAIL_ENCRYPTION',   'tls');   // 'tls' = STARTTLS on 587, 'ssl' = SMTPS on 465, 'none' = local testing only

/** How long a verification link stays valid, and how long a user must wait before asking for another one. */
if (!defined('VERIFY_HOURS'))          define('VERIFY_HOURS', 24);
if (!defined('VERIFY_RESEND_SECONDS')) define('VERIFY_RESEND_SECONDS', 60);

/**
 * Public URL of this Runner folder, used for the link inside the email.
 * Leave '' to detect it automatically (e.g. http://localhost/runya_final/Runner).
 * Set it by hand when running behind a tunnel or a real domain, e.g. 'https://yourdomain.com/Runner'.
 * (If includes/paymongo_config.php is loaded first, its RUNYA_SITE_URL is reused.)
 */
if (!defined('RUNYA_SITE_URL')) define('RUNYA_SITE_URL', '');

function mail_configured(): bool
{
    return mail_config_problem() === null;
}

/** Why the sender is not usable yet (a short sentence for the developer), or null when it is ready. */
function mail_config_problem(): ?string
{
    if (!preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', MAIL_USERNAME) || stripos(MAIL_USERNAME, 'your.gmail') !== false) {
        return 'MAIL_USERNAME is not set in Runner/includes/mail_config.php.';
    }
    $pw = str_replace(' ', '', MAIL_APP_PASSWORD);
    if (stripos(MAIL_APP_PASSWORD, 'xxxx') !== false || strlen($pw) < 8) {
        return 'MAIL_APP_PASSWORD is still the placeholder. Create a Gmail App Password for ' . MAIL_USERNAME . ' and paste it in Runner/includes/mail_config.php.';
    }
    return null;
}

/**
 * URL of the Runner folder, e.g. http://localhost/runya_final/Runner.
 * The emailed confirmation link always points here (Runner/verify_email.php confirms runners AND organizers),
 * even when the email is triggered from the Organizer folder.
 */
function mail_site_url(): string
{
    if (RUNYA_SITE_URL !== '') return rtrim(RUNYA_SITE_URL, '/');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $base  = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');

    // locate the Runner folder from its place on disk, so this works from any sibling folder (Organizer, Admin)
    $root = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $here = realpath(__DIR__ . '/..');
    if ($root !== false && $here !== false) {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $here = str_replace('\\', '/', $here);
        if (stripos($here, $root . '/') === 0) return $base . substr($here, strlen($root));
    }
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    if (substr($dir, -5) === '/ajax') $dir = dirname($dir);
    return $base . rtrim($dir, '/');
}

function mail_ca_file(): ?string
{
    if ((string)ini_get('openssl.cafile') !== '' || (string)ini_get('curl.cainfo') !== '') return null;   // PHP already has one
    foreach (['C:/xampp/php/extras/ssl/cacert.pem', 'C:/xampp/php/cacert.pem', 'C:/PHP/cacert.pem'] as $p) {
        if (is_file($p)) return $p;
    }
    return null;
}

/** Reads one (possibly multi-line) SMTP reply. Returns [code, text]. */
function smtp_read($fp): array
{
    $text = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $text .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') break;
    }
    return [(int)substr($text, 0, 3), trim($text)];
}

/** Sends a command and checks the reply code. Returns an error string, or null when the reply was one of $ok. */
function smtp_cmd($fp, ?string $cmd, array $ok): ?string
{
    if ($cmd !== null) fwrite($fp, $cmd . "\r\n");
    [$code, $text] = smtp_read($fp);
    return in_array($code, $ok, true) ? null : 'SMTP error ' . ($text !== '' ? $text : 'no reply (connection closed)');
}

/**
 * Minimal SMTP client (no libraries needed). Returns null when sent, or an error message.
 */
function mail_send(string $to, string $subject, string $html, string $text): ?string
{
    if (!mail_configured()) return 'Email is not set up yet (see includes/mail_config.php).';

    $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
    if (($ca = mail_ca_file()) !== null) $ssl['cafile'] = $ca;
    $ctx    = stream_context_create(['ssl' => $ssl]);
    $scheme = MAIL_ENCRYPTION === 'ssl' ? 'ssl' : 'tcp';
    $fp = @stream_socket_client($scheme . '://' . MAIL_HOST . ':' . MAIL_PORT, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return 'Could not connect to ' . MAIL_HOST . ' (' . $errstr . '). Check your internet connection and the SSL certificate note in mail_config.php.';
    stream_set_timeout($fp, 20);

    $domain = 'localhost';
    $user   = MAIL_USERNAME;
    $pass   = str_replace(' ', '', MAIL_APP_PASSWORD);

    try {
        if ($e = smtp_cmd($fp, null, [220])) return $e;
        if ($e = smtp_cmd($fp, 'EHLO ' . $domain, [250])) return $e;
        if (MAIL_ENCRYPTION === 'tls') {
            if ($e = smtp_cmd($fp, 'STARTTLS', [220])) return $e;
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                return 'Could not start a secure connection to Gmail. On XAMPP, download https://curl.se/ca/cacert.pem to C:\\xampp\\php\\extras\\ssl\\cacert.pem and restart Apache.';
            }
            if ($e = smtp_cmd($fp, 'EHLO ' . $domain, [250])) return $e;
        }
        if ($e = smtp_cmd($fp, 'AUTH LOGIN', [334])) return $e;
        if ($e = smtp_cmd($fp, base64_encode($user), [334])) return $e;
        if ($e = smtp_cmd($fp, base64_encode($pass), [235])) {
            return 'Gmail refused the login. Use a Gmail App Password (not your normal password) in includes/mail_config.php.';
        }
        if ($e = smtp_cmd($fp, 'MAIL FROM:<' . $user . '>', [250])) return $e;
        if ($e = smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251])) return $e;
        if ($e = smtp_cmd($fp, 'DATA', [354])) return $e;

        $boundary = 'runya_' . bin2hex(random_bytes(8));
        $fromName = '=?UTF-8?B?' . base64_encode(MAIL_FROM_NAME) . '?=';
        $headers  = [
            'Date: ' . date('r'),
            'From: ' . $fromName . ' <' . $user . '>',
            'To: <' . $to . '>',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@runya.local>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];
        $part = function (string $type, string $body) use ($boundary): string {
            return '--' . $boundary . "\r\nContent-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                 . chunk_split(base64_encode($body), 76, "\r\n");
        };
        $data = implode("\r\n", $headers) . "\r\n\r\n" . $part('text/plain', $text) . $part('text/html', $html) . '--' . $boundary . "--\r\n";
        $data = preg_replace('/^\./m', '..', $data);   // dot-stuffing
        fwrite($fp, $data . "\r\n.\r\n");
        if ($e = smtp_cmd($fp, null, [250])) return $e;
        smtp_cmd($fp, 'QUIT', [221]);
    } finally {
        fclose($fp);
    }
    return null;
}

/**
 * Creates a fresh single-use token for the user, stores only its hash, and emails the link.
 * Returns null on success, or an error message.
 */
function send_verification_email(PDO $pdo, int $userId, string $email, string $firstName, bool $pending = false): ?string
{
    $token = bin2hex(random_bytes(32));
    // $pending = true: $userId is a pending_signup id (the sign-up has no user row until the link is opened)
    $tbl = $pending ? 'pending_signup' : 'user';
    $col = $pending ? 'pending_id' : 'user_id';
    $pdo->prepare(
        'UPDATE ' . $tbl . ' SET verify_token = :h, verify_expires = DATE_ADD(NOW(), INTERVAL ' . (int)VERIFY_HOURS . ' HOUR), verify_sent_at = NOW() WHERE ' . $col . ' = :id'
    )->execute(['h' => hash('sha256', $token), 'id' => $userId]);

    $link = mail_site_url() . '/verify_email.php?token=' . $token;
    $name = htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8');
    $hrs  = (int)VERIFY_HOURS;

    $html = '<div style="font-family:Arial,Helvetica,sans-serif;background:#f4f6fc;padding:24px">'
          . '<div style="max-width:520px;margin:0 auto;background:#fff;border-radius:16px;padding:32px;color:#1b164f">'
          . '<h2 style="margin:0 0 8px;color:#e61b72">Confirm your Runya account</h2>'
          . '<p style="font-size:15px;line-height:1.6">Hi ' . $name . ',<br>thanks for signing up for Runya: Southern Leyte Fun Run Hub. '
          . 'Tap the button below to confirm this email address and activate your account.</p>'
          . '<p style="text-align:center;margin:28px 0"><a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '" '
          . 'style="background:#e61b72;color:#fff;text-decoration:none;font-weight:bold;padding:14px 28px;border-radius:999px;display:inline-block">Verify my email</a></p>'
          . '<p style="font-size:13px;color:#64748b;line-height:1.6">This link works once and expires in ' . $hrs . ' hours. '
          . 'If the button does not work, copy this address into your browser:<br><span style="word-break:break-all">' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '</span></p>'
          . '<p style="font-size:13px;color:#64748b">If you did not create a Runya account, you can safely ignore this email.</p>'
          . '</div></div>';
    $text = "Hi $firstName,\n\nConfirm your Runya account by opening this link (valid for $hrs hours, works once):\n$link\n\n"
          . "If you did not sign up for Runya, ignore this email.";

    return mail_send($email, 'Confirm your Runya account', $html, $text);
}

/* ------------------------------------------------------------------------------------------------
 * Pending sign-ups
 * A new runner/organizer is NOT saved in the `user` table when they sign up. Their details wait in
 * `pending_signup` until the emailed link is opened; only then is the real account created (already
 * confirmed). Sign-ups that are never confirmed never become accounts and are purged after 7 days.
 * ---------------------------------------------------------------------------------------------- */
function pending_ensure_table(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS pending_signup (
        pending_id     INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email          VARCHAR(100) NOT NULL,
        role           ENUM('user','organizer') NOT NULL DEFAULT 'user',
        first_name     VARCHAR(50)  NOT NULL,
        last_name      VARCHAR(50)  NOT NULL,
        username       VARCHAR(30)  DEFAULT NULL,
        password       VARCHAR(255) NOT NULL,
        contact_number VARCHAR(20)  DEFAULT NULL,
        organization   VARCHAR(120) DEFAULT NULL,
        verify_token   CHAR(64)     DEFAULT NULL,
        verify_expires DATETIME     DEFAULT NULL,
        verify_sent_at DATETIME     DEFAULT NULL,
        created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_pending_email (email),
        KEY idx_pending_token (verify_token)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec('DELETE FROM pending_signup WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)');
}

/** Creates or refreshes the pending sign-up for this email and returns its pending_id. */
function pending_save(PDO $pdo, array $d): int
{
    $pdo->prepare(
        'INSERT INTO pending_signup (email, role, first_name, last_name, username, password, contact_number, organization)
         VALUES (:email, :role, :fn, :ln, :un, :pw, :cn, :org)
         ON DUPLICATE KEY UPDATE role = VALUES(role), first_name = VALUES(first_name), last_name = VALUES(last_name),
             username = VALUES(username), password = VALUES(password), contact_number = VALUES(contact_number),
             organization = VALUES(organization), verify_token = NULL, verify_expires = NULL, verify_sent_at = NULL, created_at = NOW()'
    )->execute([
        'email' => $d['email'], 'role' => $d['role'], 'fn' => $d['first_name'], 'ln' => $d['last_name'],
        'un' => ($d['username'] ?? '') !== '' ? $d['username'] : null, 'pw' => $d['password'],
        'cn' => ($d['contact_number'] ?? '') !== '' ? $d['contact_number'] : null,
        'org' => ($d['organization'] ?? '') !== '' ? $d['organization'] : null,
    ]);
    $q = $pdo->prepare('SELECT pending_id FROM pending_signup WHERE email = :e');
    $q->execute(['e' => $d['email']]);
    return (int)$q->fetchColumn();
}

/** Finds a pending sign-up by the raw token from the emailed link. */
function pending_by_token(PDO $pdo, string $token): ?array
{
    $q = $pdo->prepare('SELECT *, (verify_expires >= NOW()) AS fresh FROM pending_signup WHERE verify_token = :h LIMIT 1');
    $q->execute(['h' => hash('sha256', $token)]);
    return $q->fetch() ?: null;
}

/**
 * The link was opened in time: create the real, already-confirmed account and drop the pending row.
 * Returns the new user row, or null if the email/username was taken in the meantime.
 */
function pending_finalize(PDO $pdo, array $p, string $status = 'active'): ?array
{
    try {
        $pdo->beginTransaction();
        $pdo->prepare(
            'INSERT INTO user (first_name, last_name, username, email, password, role, contact_number, organization, account_status, email_verified_at)
             VALUES (?,?,?,?,?,?,?,?,?, NOW())'
        )->execute([$p['first_name'], $p['last_name'], $p['username'], $p['email'], $p['password'], $p['role'], $p['contact_number'], $p['organization'], $status]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('DELETE FROM pending_signup WHERE pending_id = ?')->execute([$p['pending_id']]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return null;
    }
    $q = $pdo->prepare('SELECT * FROM user WHERE user_id = ?');
    $q->execute([$id]);
    return $q->fetch() ?: null;
}