<?php
/**
 * Admin reply email with optional link button and inline photos.
 * Reuses the Gmail SMTP settings and helpers from Runner/includes/mail_config.php.
 * $images = [['name' => 'a.jpg', 'mime' => 'image/jpeg', 'data' => <binary>], ...]
 * Returns null when sent, or an error message.
 */
require_once __DIR__ . '/../../Runner/includes/mail_config.php';

function reply_mail_send(string $to, string $subject, string $message, string $original, string $link, array $images): ?string
{
    if (!mail_configured()) return 'Email is not set up yet (see Runner/includes/mail_config.php).';
    $h = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    $html = '<div style="font-family:Arial,Helvetica,sans-serif;background:#f4f6fc;padding:24px"><div style="max-width:560px;margin:0 auto;background:#fff;border-radius:16px;padding:28px;color:#1b164f">'
          . '<h2 style="margin:0 0 12px;color:#e61b72">Reply from Runya</h2><p style="font-size:15px;line-height:1.6">' . nl2br($h($message)) . '</p>';
    $cids = [];
    foreach ($images as $i => $img) {
        $cids[$i] = 'img' . $i . '_' . bin2hex(random_bytes(6)) . '@runya.local';
        $html .= '<p style="margin:16px 0"><img src="cid:' . $cids[$i] . '" alt="' . $h($img['name']) . '" style="max-width:100%;border-radius:12px;display:block"></p>';
    }
    if ($link !== '') {
        $html .= '<p style="text-align:center;margin:24px 0"><a href="' . $h($link) . '" style="background:#e61b72;color:#fff;text-decoration:none;font-weight:bold;padding:12px 26px;border-radius:999px;display:inline-block">Open link</a></p>'
               . '<p style="font-size:12px;color:#64748b;word-break:break-all">' . $h($link) . '</p>';
    }
    $html .= '<hr style="border:0;border-top:1px solid #e5e7f2;margin:20px 0"><p style="font-size:12px;color:#64748b;line-height:1.5">Your message:<br>' . nl2br($h($original)) . '</p></div></div>';
    $text = $message . ($link !== '' ? "\n\nLink: $link" : '') . ($images ? "\n\n(" . count($images) . " photo(s) attached)" : '') . "\n\n---\nYour message:\n" . $original;

    $alt = 'alt_' . bin2hex(random_bytes(8)); $rel = 'rel_' . bin2hex(random_bytes(8));
    $b64 = fn(string $d) => chunk_split(base64_encode($d), 76, "\r\n");
    $body  = '--' . $alt . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($text);
    $body .= '--' . $alt . "\r\nContent-Type: multipart/related; boundary=\"$rel\"\r\n\r\n";
    $body .= '--' . $rel . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($html);
    foreach ($images as $i => $img) {
        $fn = preg_replace('/[^A-Za-z0-9._-]/', '_', $img['name']);
        $body .= '--' . $rel . "\r\nContent-Type: {$img['mime']}; name=\"$fn\"\r\nContent-Transfer-Encoding: base64\r\nContent-ID: <{$cids[$i]}>\r\nContent-Disposition: inline; filename=\"$fn\"\r\n\r\n" . $b64($img['data']);
    }
    $body .= '--' . $rel . "--\r\n--" . $alt . "--\r\n";

    $user = MAIL_USERNAME; $pass = str_replace(' ', '', MAIL_APP_PASSWORD); $domain = 'localhost';
    $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
    if (($ca = mail_ca_file()) !== null) $ssl['cafile'] = $ca;
    $scheme = MAIL_ENCRYPTION === 'ssl' ? 'ssl' : 'tcp';
    $fp = @stream_socket_client($scheme . '://' . MAIL_HOST . ':' . MAIL_PORT, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $ssl]));
    if (!$fp) return 'Could not connect to ' . MAIL_HOST . ' (' . $errstr . ').';
    stream_set_timeout($fp, 30);
    try {
        if ($e = smtp_cmd($fp, null, [220])) return $e;
        if ($e = smtp_cmd($fp, 'EHLO ' . $domain, [250])) return $e;
        if (MAIL_ENCRYPTION === 'tls') {
            if ($e = smtp_cmd($fp, 'STARTTLS', [220])) return $e;
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return 'Could not start a secure connection to Gmail (see the SSL note in mail_config.php).';
            if ($e = smtp_cmd($fp, 'EHLO ' . $domain, [250])) return $e;
        }
        if ($e = smtp_cmd($fp, 'AUTH LOGIN', [334])) return $e;
        if ($e = smtp_cmd($fp, base64_encode($user), [334])) return $e;
        if (smtp_cmd($fp, base64_encode($pass), [235])) return 'Gmail refused the login. Use a Gmail App Password in mail_config.php.';
        if ($e = smtp_cmd($fp, 'MAIL FROM:<' . $user . '>', [250])) return $e;
        if ($e = smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251])) return $e;
        if ($e = smtp_cmd($fp, 'DATA', [354])) return $e;
        $headers = ['Date: ' . date('r'), 'From: =?UTF-8?B?' . base64_encode(MAIL_FROM_NAME) . '?= <' . $user . '>', 'To: <' . $to . '>',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=', 'Message-ID: <' . bin2hex(random_bytes(12)) . '@runya.local>',
            'MIME-Version: 1.0', 'Content-Type: multipart/alternative; boundary="' . $alt . '"'];
        $data = preg_replace('/^\./m', '..', implode("\r\n", $headers) . "\r\n\r\n" . $body);
        fwrite($fp, $data . "\r\n.\r\n");
        if ($e = smtp_cmd($fp, null, [250])) return $e;
        smtp_cmd($fp, 'QUIT', [221]);
    } finally { fclose($fp); }
    return null;
}
