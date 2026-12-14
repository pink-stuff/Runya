<?php
/** Replies from the Runya admin to a runner's Contact Us message. They are shown on the runner's Notifications page ("From Runya"). */
function runner_msg_table(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS runner_message (
        message_id INT PRIMARY KEY AUTO_INCREMENT,
        user_id    INT NOT NULL,
        inquiry_id INT DEFAULT NULL,
        body       TEXT NOT NULL,
        original   TEXT DEFAULT NULL,
        link       VARCHAR(500) DEFAULT NULL,
        photos     TEXT DEFAULT NULL,
        is_read    TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_runner_message (user_id, is_read, created_at)
    ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS inquiry_followup (
            followup_id INT PRIMARY KEY AUTO_INCREMENT,
            inquiry_id  INT NOT NULL,
            user_id     INT NOT NULL,
            body        TEXT NOT NULL,
            created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_followup (inquiry_id, created_at)
        ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4');
    try { if (!$pdo->query("SHOW COLUMNS FROM runner_message LIKE 'title'")->fetchColumn()) $pdo->exec('ALTER TABLE runner_message ADD COLUMN title VARCHAR(150) DEFAULT NULL AFTER inquiry_id'); } catch (Throwable $e) {}
    try { if (!$pdo->query("SHOW COLUMNS FROM runner_message LIKE 'marathon_id'")->fetchColumn()) $pdo->exec('ALTER TABLE runner_message ADD COLUMN marathon_id INT DEFAULT NULL AFTER title'); } catch (Throwable $e) {}
    try { if (!$pdo->query("SHOW COLUMNS FROM inquiry_followup LIKE 'photos'")->fetchColumn()) $pdo->exec('ALTER TABLE inquiry_followup ADD COLUMN photos TEXT DEFAULT NULL AFTER body'); } catch (Throwable $e) {}
}
/**
 * Puts a "Registration confirmed" notice on the runner's Notifications page (From Runya).
 * Safe to call more than once: a registration only ever gets one notice.
 */
function runner_notify_registration_confirmed(PDO $pdo, int $regId, int $userId): void
{
    try {
        require_once __DIR__ . '/reg_flow.php';
        runner_msg_table($pdo);
        $r = load_registration($pdo, $regId, $userId);
        if (!$r || $r['status'] !== 'confirmed') return;
        require_once __DIR__ . '/audit_trail.php';
        trail_log('runner', $userId, 'payment confirmed', 'payment', 'Payment confirmed — registration #' . $regId . ' (' . ($r['payment_method'] ?? 'gcash') . ')', $regId);

        $link = 'register_confirmed.php?id=' . $regId;
        $dup = $pdo->prepare('SELECT COUNT(*) FROM runner_message WHERE user_id = ? AND link = ?');
        $dup->execute([$userId, $link]);
        if ((int)$dup->fetchColumn() > 0) return;

        $when = !empty($r['date_tba']) ? 'Date to be announced' : date('F j, Y', strtotime($r['event_datetime']));
        if (empty($r['date_tba'])) $when .= !empty($r['time_tba']) ? ' (start time to be announced)' : ' at ' . date('g:i A', strtotime($r['event_datetime']));
        $body = 'Hi ' . $r['first_name'] . ", you're in! Your registration for " . $r['marathon_name']
              . ' (' . ($r['cat_title'] ?: $r['cat_label']) . ') is confirmed.'
              . "
Bib number: #" . $r['bib_number']
              . "
Order reference: " . $r['order_ref']
              . "
Amount paid: " . peso($r['amount_due'], true)
              . "
Event date: " . $when
              . "
Your receipt and race bib are ready in My Runs.";
        try {
            $pdo->prepare('INSERT INTO runner_message (user_id, title, marathon_id, body, link) VALUES (?,?,?,?,?)')
                ->execute([$userId, 'Registration confirmed', (int)$r['marathon_id'], $body, $link]);
        } catch (Throwable $e) {   // title / marathon_id columns could not be added (no ALTER right): still send the notice
            $pdo->prepare('INSERT INTO runner_message (user_id, body, link) VALUES (?,?,?)')->execute([$userId, $body, $link]);
        }
    } catch (Throwable $e) {
        error_log('Runya registration notice: ' . $e->getMessage());
    }
}

function runner_msg_unread(PDO $pdo, int $uid): int
{
    try {
        runner_msg_table($pdo);
        $st = $pdo->prepare('SELECT COUNT(*) FROM runner_message WHERE user_id = ? AND is_read = 0');
        $st->execute([$uid]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

/**
 * Who a runner messages about an event: the registered organizer account (marathon.organizer_id -> username).
 * With no organizer account yet, it is the Runya admin who published the event.
 */
function event_organizer(PDO $pdo, array $ev): array
{
    if (!empty($ev['organizer_id'])) {
        try {
            $st = $pdo->prepare("SELECT user_id, username, display_name, organization, first_name, last_name FROM user WHERE user_id = ? AND role = 'organizer'");
            $st->execute([(int)$ev['organizer_id']]);
            if ($u = $st->fetch()) {
                require_once __DIR__ . '/org_messages.php';
                $name = org_msg_person($u, (string)($ev['organizer'] ?? ''));   // organization comes from the event form, not the organizer's profile
                return ['user_id' => (int)$u['user_id'], 'name' => $name, 'label' => $name, 'is_admin' => false];
            }
        } catch (Throwable $e) {}
    }
    return ['user_id' => null, 'name' => 'Runya Admin', 'label' => 'Runya Admin', 'is_admin' => true];
}

/* ---------------------------------------------------------------------------------------------
 * Announcements (written by organizers and the Admin) shown on the runner's Notifications page.
 * A runner sees an announcement when it is published, already scheduled to go out, not expired and
 *   - it is for all users (Admin, no event), or
 *   - the runner is registered (pending / confirmed) for that event. "Runners who have not claimed kits"
 *     announcements only reach registered runners whose kit is still unclaimed.
 * Read / unread is kept per runner in announcement_read.
 * ------------------------------------------------------------------------------------------- */
function announcement_read_table(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS announcement_read (
        announcement_id INT NOT NULL,
        user_id         INT NOT NULL,
        read_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (announcement_id, user_id),
        INDEX idx_annread_user (user_id)
    ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4');
}

/** SQL condition (alias a = announcement). Needs the runner's user_id bound once for its "?" . */
const ANN_VISIBLE = "(a.status = 'published'
        AND (a.publish_at IS NULL OR a.publish_at <= NOW())
        AND (a.expires_at IS NULL OR a.expires_at >= NOW())
        AND (a.marathon_id IS NULL
             OR EXISTS (SELECT 1 FROM registration g
                         WHERE g.user_id = ? AND g.marathon_id = a.marathon_id AND g.status IN ('pending','confirmed')
                           AND (a.audience <> 'unclaimed_kits' OR g.kit_status = 'unclaimed'))))";

function announcement_unread(PDO $pdo, int $uid): int
{
    try {
        announcement_read_table($pdo);
        $st = $pdo->prepare('SELECT COUNT(*) FROM announcement a
                              WHERE ' . ANN_VISIBLE . ' AND NOT EXISTS (SELECT 1 FROM announcement_read r WHERE r.announcement_id = a.announcement_id AND r.user_id = ?)');
        $st->execute([$uid, $uid]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

/** Announcements this runner can see, shaped like the other Notifications items. */
function announcement_items(PDO $pdo, int $uid): array
{
    announcement_read_table($pdo);
    $st = $pdo->prepare("SELECT a.announcement_id, a.marathon_id, a.title, a.message, a.attachment_path,
                                COALESCE(a.publish_at, a.created_at) AS shown_at, a.created_by, a.author_id,
                                m.marathon_name, m.organizer AS event_organizer,
                                u.user_id AS org_uid, u.username, u.display_name, u.first_name, u.last_name, u.organization,
                                (r.user_id IS NOT NULL) AS is_read
                           FROM announcement a
                           LEFT JOIN marathon m ON m.marathon_id = a.marathon_id
                           LEFT JOIN `user` u ON u.user_id = a.created_by
                           LEFT JOIN announcement_read r ON r.announcement_id = a.announcement_id AND r.user_id = ?
                          WHERE " . ANN_VISIBLE . "
                       ORDER BY shown_at DESC, a.announcement_id DESC LIMIT 100");
    $st->execute([$uid, $uid]);
    $out = [];
    foreach ($st->fetchAll() as $a) {
        $fromOrg = !empty($a['created_by']) && empty($a['author_id']);
        if ($fromOrg) {
            require_once __DIR__ . '/org_messages.php';
            $name = org_msg_person($a, (string)($a['event_organizer'] ?? ''));
        } else {
            $name = 'Runya Admin';
        }
        $out[] = ['key' => 'a' . $a['announcement_id'], 'is_announcement' => true,
                  'sender_type' => $fromOrg ? 'organizer' : 'admin', 'sender_name' => $name,
                  'audience' => $a['marathon_id'] ? 'event' : 'all', 'marathon_id' => $a['marathon_id'],
                  'title' => $a['title'], 'body' => $a['message'], 'created_at' => $a['shown_at'],
                  'marathon_name' => $a['marathon_name'], 'is_read' => (int)$a['is_read'],
                  'attachment' => $a['attachment_path']];
    }
    return $out;
}