<?php
/**
 * Runner <-> organizer conversations. One conversation per (event, runner).
 * Shared by Runner/contact.php, Runner/messages.php and Organizer/messages.php. Only needs a PDO connection.
 */
function org_msg_table(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $pdo->exec('CREATE TABLE IF NOT EXISTS org_message (
        message_id      INT PRIMARY KEY AUTO_INCREMENT,
        marathon_id     INT NOT NULL,
        runner_id       INT NOT NULL,
        organizer_id    INT DEFAULT NULL,
        sender          ENUM(\'runner\',\'organizer\') NOT NULL,
        body            TEXT NOT NULL,
        attachment_path VARCHAR(255) DEFAULT NULL,
        attachment_name VARCHAR(150) DEFAULT NULL,
        runner_read     TINYINT(1) NOT NULL DEFAULT 0,
        organizer_read  TINYINT(1) NOT NULL DEFAULT 0,
        created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_thread (marathon_id, runner_id, created_at),
        INDEX idx_runner_unread (runner_id, runner_read),
        INDEX idx_org_unread (organizer_read, sender)
    ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4');
    $done = true;
}

/**
 * Display name of an organizer: display name, else first + last name, followed by the organization in brackets.
 * $org = the "Organizer / organization shown" text typed in the EVENT form. When it is given (even empty) it is used
 * instead of the organization saved in the organizer's profile.
 */
function org_msg_person(array $u, ?string $org = null): string
{
    $n = trim((string)($u['display_name'] ?? ''));
    if ($n === '') $n = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
    if ($n === '') $n = trim((string)($u['username'] ?? ''));
    $org = trim($org !== null ? $org : (string)($u['organization'] ?? ''));
    return $org !== '' && stripos($n, $org) === false ? $n . ' (' . $org . ')' : $n;
}

/**
 * Validates and stores an optional attachment (photo or PDF, up to 5 MB) under Runner/uploads/messages.
 * @return array{0:?string,1:?string,2:?string} [path relative to Runner/, original name, error]
 */
function org_msg_upload(?array $f): array
{
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [null, null, null];
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 5 * 1024 * 1024) return [null, null, 'Attachment must be up to 5MB.'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'application/pdf' => 'pdf'][$mime] ?? null;
    if (!$ext || ($ext !== 'pdf' && !@getimagesize($f['tmp_name']))) return [null, null, 'Attach a photo (JPG, PNG, WebP, GIF) or a PDF.'];
    $dir = dirname(__DIR__) . '/uploads/messages';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!@move_uploaded_file($f['tmp_name'], "$dir/$name")) return [null, null, 'Could not save the attachment.'];
    return ['uploads/messages/' . $name, mb_substr(preg_replace('/[^\w .\-()]/u', '_', basename((string)$f['name'])), 0, 150), null];
}

function org_msg_add(PDO $pdo, int $eventId, int $runnerId, ?int $organizerId, string $sender, string $body, ?string $path = null, ?string $fname = null): int
{
    org_msg_table($pdo);
    $pdo->prepare('INSERT INTO org_message (marathon_id, runner_id, organizer_id, sender, body, attachment_path, attachment_name, runner_read, organizer_read) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$eventId, $runnerId, $organizerId, $sender, $body, $path, $fname, $sender === 'runner' ? 1 : 0, $sender === 'organizer' ? 1 : 0]);
    return (int)$pdo->lastInsertId();
}

/** Bell notice for the organizer (shows on the Organizer Notifications page). */
function org_msg_notify_organizer(PDO $pdo, ?int $organizerId, int $eventId, int $runnerId, string $runnerName, string $body): void
{
    if (!$organizerId) return;
    try {
        $pdo->prepare('INSERT INTO organizer_notification (user_id, marathon_id, type, title, body, link) VALUES (?,?,?,?,?,?)')
            ->execute([$organizerId, $eventId, 'inquiry', 'New message from ' . $runnerName, mb_substr($body, 0, 250), 'messages.php?event=' . $eventId . '&runner=' . $runnerId]);
    } catch (Throwable $e) {}
}

/** Notice on the runner's Notifications page (bell). */
function org_msg_notify_runner(PDO $pdo, int $runnerId, int $eventId, string $organizerName, string $eventName, string $body): void
{
    try {
        $link = 'messages.php?event=' . $eventId;
        try {
            $pdo->prepare('INSERT INTO runner_message (user_id, title, marathon_id, body, link) VALUES (?,?,?,?,?)')
                ->execute([$runnerId, 'Message from ' . $organizerName, $eventId, '[' . $eventName . "]\n" . mb_substr($body, 0, 400), $link]);
        } catch (Throwable $e) {
            $pdo->prepare('INSERT INTO runner_message (user_id, body, link) VALUES (?,?,?)')->execute([$runnerId, 'Message from ' . $organizerName . ' (' . $eventName . '): ' . mb_substr($body, 0, 400), $link]);
        }
    } catch (Throwable $e) {}
}

/** Receipt on the runner's own Notifications page for a message they sent (already marked read). */
function org_msg_notify_sent(PDO $pdo, int $runnerId, int $eventId, string $organizerName, string $eventName, string $body): void
{
    try {
        $link = 'messages.php?event=' . $eventId;
        $text = '[' . $eventName . "]\n" . mb_substr($body, 0, 400);
        try {
            $pdo->prepare('INSERT INTO runner_message (user_id, title, marathon_id, body, link, is_read) VALUES (?,?,?,?,?,1)')
                ->execute([$runnerId, 'Message sent to ' . $organizerName, $eventId, $text, $link]);
        } catch (Throwable $e) {
            $pdo->prepare('INSERT INTO runner_message (user_id, body, link, is_read) VALUES (?,?,?,1)')->execute([$runnerId, 'Message sent to ' . $organizerName . ' (' . $eventName . '): ' . mb_substr($body, 0, 400), $link]);
        }
    } catch (Throwable $e) {}
}

function org_msg_unread_runner(PDO $pdo, int $runnerId): int
{
    try {
        org_msg_table($pdo);
        $st = $pdo->prepare("SELECT COUNT(*) FROM org_message WHERE runner_id = ? AND sender = 'organizer' AND runner_read = 0");
        $st->execute([$runnerId]);
        $n = (int)$st->fetchColumn();
        // replies from the Runya admin to the runner's Contact Us messages
        $a = $pdo->prepare('SELECT COUNT(*) FROM runner_message WHERE user_id = ? AND inquiry_id IS NOT NULL AND is_read = 0');
        $a->execute([$runnerId]);
        return $n + (int)$a->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

/** Unread runner messages in the events this organizer owns or is assigned to. */
function org_msg_unread_organizer(PDO $pdo, int $organizerId): int
{
    try {
        org_msg_table($pdo);
        $st = $pdo->prepare("SELECT COUNT(*) FROM org_message g JOIN marathon m ON m.marathon_id = g.marathon_id
            WHERE g.sender = 'runner' AND g.organizer_read = 0
              AND (m.organizer_id = ? OR m.marathon_id IN (SELECT mo.marathon_id FROM marathon_organizer mo WHERE mo.user_id = ?))");
        $st->execute([$organizerId, $organizerId]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

/* ---------- organizer <-> Runya admin conversations (one per organizer) ---------- */
function adm_msg_table(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $pdo->exec('CREATE TABLE IF NOT EXISTS admin_message (
        message_id      INT PRIMARY KEY AUTO_INCREMENT,
        user_id         INT NOT NULL,
        sender          ENUM(\'user\',\'admin\') NOT NULL,
        body            TEXT NOT NULL,
        attachment_path VARCHAR(255) DEFAULT NULL,
        attachment_name VARCHAR(150) DEFAULT NULL,
        user_read       TINYINT(1) NOT NULL DEFAULT 0,
        admin_read      TINYINT(1) NOT NULL DEFAULT 0,
        created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_adm_thread (user_id, created_at),
        INDEX idx_adm_unread (admin_read, sender)
    ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4');
    $done = true;
}

function adm_msg_add(PDO $pdo, int $userId, string $sender, string $body, ?string $path = null, ?string $fname = null): int
{
    adm_msg_table($pdo);
    $pdo->prepare('INSERT INTO admin_message (user_id, sender, body, attachment_path, attachment_name, user_read, admin_read) VALUES (?,?,?,?,?,?,?)')
        ->execute([$userId, $sender, $body, $path, $fname, $sender === 'user' ? 1 : 0, $sender === 'admin' ? 1 : 0]);
    return (int)$pdo->lastInsertId();
}

/** Organizer messages the admin has not opened yet. */
function adm_msg_unread_admin(PDO $pdo): int
{
    try { adm_msg_table($pdo); return (int)$pdo->query("SELECT COUNT(*) FROM admin_message WHERE sender = 'user' AND admin_read = 0")->fetchColumn(); }
    catch (Throwable $e) { return 0; }
}

/** Admin replies an organizer has not opened yet. */
function adm_msg_unread_user(PDO $pdo, int $userId): int
{
    try {
        adm_msg_table($pdo);
        $st = $pdo->prepare("SELECT COUNT(*) FROM admin_message WHERE user_id = ? AND sender = 'admin' AND user_read = 0");
        $st->execute([$userId]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

/** Shared chat styles (both portals). */
function org_msg_css(): string
{
    return <<<'CSS'
<style>
.chat{display:grid;grid-template-columns:minmax(220px,300px) 1fr;gap:1rem;align-items:start}
@media(max-width:800px){.chat{grid-template-columns:1fr}}
.chat-list{background:#fff;border:1px solid var(--line,#e8eaf6);border-radius:1.1rem;overflow:hidden}
.chat-list a{display:block;padding:.85rem 1rem;border-bottom:1px solid var(--line,#e8eaf6);text-decoration:none;color:var(--ink,#161938)}
.chat-list a:last-child{border-bottom:0}
.chat-list a.on{background:var(--pink-soft,rgba(230,27,114,.08))}
.chat-list b{display:block;font-size:14px}
.chat-list small{display:block;color:var(--muted,#64748b);font-size:12.5px;margin-top:.15rem}
.chat-list .dot{float:right;min-width:1.35rem;padding:0 .4rem;border-radius:99px;background:var(--pink,#e61b72);color:#fff;font:700 11.5px/1.35rem sans-serif;text-align:center}
.chat-box{background:#fff;border:1px solid var(--line,#e8eaf6);border-radius:1.1rem;display:flex;flex-direction:column;min-height:22rem}
.chat-head{padding:1rem 1.25rem;border-bottom:1px solid var(--line,#e8eaf6)}
.chat-head h2{margin:0;font-size:1.1rem}
.chat-head p{margin:.15rem 0 0;color:var(--muted,#64748b);font-size:13px}
.chat-log{padding:1rem 1.25rem;display:flex;flex-direction:column;gap:.7rem;max-height:28rem;overflow:auto}
.msg-b{max-width:78%;padding:.65rem .9rem;border-radius:1rem;font-size:14.5px;line-height:1.5;background:#eff4ff;align-self:flex-start;word-wrap:break-word}
.msg-b.me{align-self:flex-end;background:var(--pink,#e61b72);color:#fff}
.msg-b time{display:block;font-size:11.5px;opacity:.7;margin-top:.25rem}
.msg-b a.att{display:inline-block;margin-top:.35rem;font-weight:700;color:inherit;text-decoration:underline}
.msg-b img{display:block;max-width:100%;max-height:14rem;border-radius:.6rem;margin-top:.4rem}
.chat-form{border-top:1px solid var(--line,#e8eaf6);padding:.9rem 1.25rem;display:grid;gap:.6rem}
.chat-form textarea{width:100%;min-height:4.2rem;padding:.7rem .9rem;border:1px solid var(--line-2,#e2e8f0);border-radius:.8rem;font:inherit;resize:vertical}
.chat-form .row{display:flex;gap:.7rem;align-items:center;justify-content:space-between;flex-wrap:wrap}
.chat-empty{padding:2.5rem 1.5rem;text-align:center;color:var(--muted,#64748b)}
</style>
CSS;
}

/** Renders the bubbles of a conversation. $mine = 'runner' or 'organizer'. $assetBase = path to the Runner folder from the current page. */
function org_msg_bubbles(array $msgs, string $mine, string $assetBase): string
{
    $h = '';
    foreach ($msgs as $m) {
        $h .= '<div class="msg-b' . ($m['sender'] === $mine ? ' me' : '') . '">' . nl2br(htmlspecialchars($m['body'], ENT_QUOTES, 'UTF-8'));
        if (!empty($m['attachment_path'])) {
            $u = htmlspecialchars($assetBase . $m['attachment_path'], ENT_QUOTES, 'UTF-8');
            $n = htmlspecialchars($m['attachment_name'] ?: 'Attachment', ENT_QUOTES, 'UTF-8');
            $h .= preg_match('/\.(jpe?g|png|webp|gif)$/i', $m['attachment_path'])
                ? '<a href="' . $u . '" target="_blank" rel="noopener"><img src="' . $u . '" alt="' . $n . '"></a>'
                : '<br><a class="att" href="' . $u . '" target="_blank" rel="noopener">' . $n . '</a>';
        }
        $h .= '<time>' . date('M j, g:i A', strtotime($m['created_at'])) . '</time></div>';
    }
    return $h;
}