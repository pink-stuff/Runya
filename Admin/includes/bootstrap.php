<?php
/** Runya Admin - session, auth guard and helpers. Admin uses its own session name so it never mixes with a Runner login. */
session_name('runya_admin');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../../Runner/includes/session_guard.php';   // clears sessions left over from a previous copy of the database
try { runya_session_guard(getDbConnection()); } catch (Throwable $e) { /* database not reachable yet */ }
date_default_timezone_set('Asia/Manila');

function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function peso($n): string { $n = (float)$n; return '₱' . number_format($n, floor($n) != $n ? 2 : 0); }
function ico(string $n, string $c = ''): string { return '<span class="ms ' . e($c) . '" aria-hidden="true">' . e($n) . '</span>'; }

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24));
    return $_SESSION['csrf'];
}
function csrf_ok(): bool
{
    $s = $_POST['csrf'] ?? '';
    return is_string($s) && $s !== '' && hash_equals(csrf_token(), $s);
}

/** The signed-in admin, or null. Role is re-checked on every request, so demoting an account takes effect at once. */
function current_admin(): ?array
{
    static $c = false;
    if (empty($_SESSION['admin_id'])) return null;
    if ($c === false) {
        $st = getDbConnection()->prepare("SELECT user_id, first_name, last_name, email, username, avatar_path FROM user WHERE user_id = ? AND role = 'admin'");
        $st->execute([$_SESSION['admin_id']]);
        $c = $st->fetch() ?: null;
        if (!$c) $_SESSION = [];
    }
    return $c;
}

function require_admin(): array
{
    $a = current_admin();
    if (!$a) { header('Location: login.php'); exit; }
    return $a;
}

/** Unread admin notifications: every inquiry and rating counts until it is opened (or marked read). */
function notif_read_table(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS inquiry_followup (
            followup_id INT PRIMARY KEY AUTO_INCREMENT,
            inquiry_id  INT NOT NULL,
            user_id     INT NOT NULL,
            body        TEXT NOT NULL,
            created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_followup (inquiry_id, created_at)
        ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4');
    // one row each time an organizer submits (or re-submits) an event for review: this feeds the bell and the Notifications page
    $pdo->exec('CREATE TABLE IF NOT EXISTS event_submission (
            submission_id INT PRIMARY KEY AUTO_INCREMENT,
            marathon_id   INT NOT NULL,
            organizer_id  INT DEFAULT NULL,
            resubmission  TINYINT(1) NOT NULL DEFAULT 0,
            created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_sub_event (marathon_id)
        ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4');
    // one row each time an organizer publishes an announcement: it only notifies the Admin (bell + Notifications page)
    $pdo->exec('CREATE TABLE IF NOT EXISTS organizer_announcement_notice (
            notice_id       INT PRIMARY KEY AUTO_INCREMENT,
            announcement_id INT DEFAULT NULL,
            marathon_id     INT DEFAULT NULL,
            organizer_id    INT DEFAULT NULL,
            title           VARCHAR(150) NOT NULL,
            created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_annotice (marathon_id)
        ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS admin_notif_read (kind VARCHAR(10) NOT NULL, ref_id INT NOT NULL, read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (kind, ref_id))');
    try { if (!$pdo->query("SHOW COLUMNS FROM inquiry_followup LIKE 'photos'")->fetchColumn()) $pdo->exec('ALTER TABLE inquiry_followup ADD COLUMN photos TEXT DEFAULT NULL AFTER body'); } catch (Throwable $e) {}
}
const NOTIF_SRC = ['inquiry' => ['inquiry', 'inquiry_id'], 'rating' => ['system_rating', 'rating_id'], 'followup' => ['inquiry_followup', 'followup_id'], 'event' => ['event_submission', 'submission_id'], 'annc' => ['organizer_announcement_notice', 'notice_id']];
/** announcements organizers published, newest first (feeds the Notifications page) */
function organizer_announcement_notices(int $limit = 30): array
{
    try {
        $pdo = getDbConnection(); notif_read_table($pdo);
        return $pdo->query("SELECT n.notice_id, n.announcement_id, n.title, n.created_at, m.marathon_name,
                CONCAT(u.first_name,' ',u.last_name) organizer_name, COALESCE(NULLIF(m.organizer,''), u.organization) organization
            FROM organizer_announcement_notice n LEFT JOIN marathon m ON m.marathon_id = n.marathon_id LEFT JOIN user u ON u.user_id = n.organizer_id
            ORDER BY n.created_at DESC, n.notice_id DESC LIMIT " . (int)$limit)->fetchAll();
    } catch (Throwable $e) { return []; }
}
/** runner photos waiting for admin review (feeds the bell, the Notifications page and the Gallery Review menu badge) */
function pending_photo_count(): int
{
    try { return (int)getDbConnection()->query("SELECT COUNT(*) FROM gallery_photo WHERE status='pending'")->fetchColumn(); }
    catch (Throwable $e) { return 0; }
}
function unread_notif_count(int $adminId = 0): int
{
    global $NOTIF_ERR;
    try {
        $pdo = getDbConnection(); notif_read_table($pdo); $n = 0;
        foreach (NOTIF_SRC as $kind => [$tbl, $pk]) {
            $n += (int)$pdo->query("SELECT COUNT(*) FROM $tbl x WHERE NOT EXISTS (SELECT 1 FROM admin_notif_read r WHERE r.kind='$kind' AND r.ref_id=x.$pk)")->fetchColumn();
        }
        require_once __DIR__ . '/../../Runner/includes/org_messages.php';
        return $n + pending_photo_count() + adm_msg_unread_admin($pdo);   // + organizer messages the admin has not opened
    } catch (Throwable $e) { $NOTIF_ERR = $e->getMessage(); return 0; }
}
function mark_notif_read(string $kind, int $id): void
{
    if (!isset(NOTIF_SRC[$kind]) || $id <= 0) return;
    try {
        $pdo = getDbConnection(); notif_read_table($pdo);
        $pdo->prepare('INSERT IGNORE INTO admin_notif_read (kind, ref_id) VALUES (?, ?)')->execute([$kind, $id]);
        if ($kind === 'inquiry') $pdo->prepare("INSERT IGNORE INTO admin_notif_read (kind, ref_id) SELECT 'followup', followup_id FROM inquiry_followup WHERE inquiry_id = ?")->execute([$id]);
    } catch (Throwable $e) {}
}
function mark_all_notifs_read(): void
{
    try {
        $pdo = getDbConnection(); notif_read_table($pdo);
        foreach (NOTIF_SRC as $kind => [$tbl, $pk]) $pdo->exec("INSERT IGNORE INTO admin_notif_read (kind, ref_id) SELECT '$kind', $pk FROM $tbl");
    } catch (Throwable $e) {}
}
/** ids of unread items of one kind */
function unread_ids(string $kind): array
{
    global $NOTIF_ERR;
    try {
        $pdo = getDbConnection(); notif_read_table($pdo); [$tbl, $pk] = NOTIF_SRC[$kind];
        return array_map('intval', $pdo->query("SELECT $pk FROM $tbl x WHERE NOT EXISTS (SELECT 1 FROM admin_notif_read r WHERE r.kind='$kind' AND r.ref_id=x.$pk)")->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { $NOTIF_ERR = $e->getMessage(); return []; }
}

function chip_for(string $s): string { return ['confirmed' => 'ok', 'pending' => 'warn', 'cancelled' => 'bad', 'published' => 'ok', 'draft' => 'warn', 'pending_review' => 'warn', 'needs_revision' => 'bad'][$s] ?? ''; }
function label_for(string $s): string { return ['confirmed' => 'Paid', 'pending' => 'Pending', 'cancelled' => 'Cancelled', 'published' => 'Published', 'draft' => 'Draft', 'pending_review' => 'Pending review', 'needs_revision' => 'Needs revision'][$s] ?? $s; }
function poster(?string $p): string { return $p ? '../Runner/' . $p : ''; }
function flash(?string $msg = null): ?string
{
    if ($msg !== null) { $_SESSION['flash'] = $msg; return null; }
    $m = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $m;
}
/** Password rule shared by the Admin forms (matches the on-screen checklist): '' when the password is acceptable, otherwise the message to show. */
function password_rule_error(string $pw): string
{
    if (strlen($pw) < 8) return 'The password needs at least 8 characters.';
    if (strlen($pw) > 72) return 'The password can be at most 72 characters.';
    if (!preg_match('/[A-Z]/', $pw)) return 'The password needs an uppercase letter.';
    if (!preg_match('/[a-z]/', $pw)) return 'The password needs a lowercase letter.';
    if (!preg_match('/[0-9]/', $pw)) return 'The password needs a number.';
    return '';
}
/** Handles a POST action safely: CSRF check, then redirect back (PRG). */
function post_guard(string $back): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    if (!csrf_ok()) { flash('Your session expired. Refresh and try again.'); header('Location: ' . $back); exit; }
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'; }

/** Records a sensitive admin action in the shared audit trail (admin_log). Never breaks the page. */
function audit(string $action, string $module, string $detail = '', ?int $recordId = null, $old = null, $new = null): void
{
    require_once __DIR__ . '/../../Runner/includes/audit_trail.php';
    trail_log('admin', isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null, $action, $module, $detail, $recordId, $old, $new);
}

/** True until db/admin_modules.sql has been imported (announcement, admin_log, site_setting). */
function setup_missing(): bool
{
    try {
        return (int)getDbConnection()->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('announcement','admin_log','site_setting')")->fetchColumn() < 3;
    } catch (Throwable $e) {
        return true;
    }
}

/** Shows the setup notice and finishes the page. Call after layout.php. */
function setup_notice(): void
{
    echo '<section class="card empty">' . ico('database', 'big') . '<h2>One more import needed</h2><p>This page stores its data in new tables. Run <code>mysql -u root -p solrunnerdb &lt; Admin/db/admin_modules.sql</code>, then reload.</p></section>';
    require __DIR__ . '/layout_end.php';
    exit;
}

function setting(string $key, string $default = ''): string
{
    static $all = null;
    if ($all === null) {
        try { $all = getDbConnection()->query('SELECT setting_key, setting_value FROM site_setting')->fetchAll(PDO::FETCH_KEY_PAIR); }
        catch (Throwable $e) { $all = []; }
    }
    return $all[$key] ?? $default;
}

function initials(array $u): string { return strtoupper(substr($u['first_name'], 0, 1) . substr($u['last_name'], 0, 1)); }

/** Round profile picture: the uploaded photo when there is one, otherwise the initials. $size: 'sm' (header) or 'lg' (settings). */
function avatar_html(array $u, string $size = 'sm'): string
{
    $cls = 'avatar' . ($size === 'lg' ? ' avatar-lg' : '');
    if (!empty($u['avatar_path'])) return '<span class="' . $cls . ' has-photo"><img src="' . e(poster($u['avatar_path'])) . '" alt=""></span>';
    return '<span class="' . $cls . '">' . e(initials($u)) . '</span>';
}

function time_ago(string $ts): string
{
    $d = time() - strtotime($ts);
    if ($d < 60) return 'just now';
    if ($d < 3600) return intdiv($d, 60) . 'm ago';
    if ($d < 86400) return intdiv($d, 3600) . 'h ago';
    if ($d < 172800) return 'yesterday';
    return date('M j', strtotime($ts));
}

/** Unread conversations for the sidebar badge: organizer messages + runner inquiries (and their follow-ups) not yet opened. */
function admin_msg_unread(): int
{
    try {
        require_once __DIR__ . '/../../Runner/includes/org_messages.php';
        return adm_msg_unread_admin(getDbConnection()) + count(unread_inquiry_ids());
    } catch (Throwable $e) { return 0; }
}

/** Inquiry ids that are unread themselves or have an unread follow-up from the runner. */
function unread_inquiry_ids(): array
{
    $ids = unread_ids('inquiry');
    $fu = unread_ids('followup');
    if ($fu) {
        try {
            $in = implode(',', array_map('intval', $fu));
            $ids = array_merge($ids, array_map('intval', getDbConnection()->query("SELECT DISTINCT inquiry_id FROM inquiry_followup WHERE followup_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN)));
        } catch (Throwable $e) {}
    }
    return array_values(array_unique($ids));
}

/** Sidebar structure, taken from the RUNYA Admin Panel Guide (section 1.2). */
function nav_groups(): array
{
    return [
        'Main menu' => [
            ['dashboard', 'Dashboard', 'dashboard', 'index.php'],
            ['events', 'Events', 'event', 'events.php'],
            ['registrations', 'Registrations', 'groups', 'registrations.php'],
            ['participants', 'Participants', 'person', 'participants.php'],
            ['gallery', 'Gallery Review', 'photo_library', 'gallery.php'],
            ['finance', 'Financial Management', 'account_balance_wallet', 'finance.php'],
        ],
        'Communication' => [
            ['announcements', 'Announcements', 'campaign', 'announcements.php'],
            ['messages', 'Messages', 'forum', 'messages.php'],
            ['notifications', 'Notifications', 'notifications', 'notifications.php'],
        ],
        'Management' => [
            ['users', 'User Management', 'admin_panel_settings', 'users.php'],
            ['reports', 'Reports & Analytics', 'bar_chart', 'reports.php'],
            ['logs', 'Activity Logs', 'receipt_long', 'logs.php'],
            ['settings', 'Settings', 'settings', 'settings.php'],
        ],
    ];
}

/* ---------- events submitted by organizers ---------- */

/** Tells an organizer something happened to their event (shows on the organizer's bell and Notifications page). Never breaks the page. */
function notify_organizer(?int $userId, ?int $marathonId, string $type, string $title, ?string $body = null, ?string $link = null): void
{
    if (!$userId) return;
    try {
        $pdo = getDbConnection();
        $pdo->exec('CREATE TABLE IF NOT EXISTS organizer_notification (
            notification_id INT PRIMARY KEY AUTO_INCREMENT,
            user_id         INT NOT NULL,
            marathon_id     INT DEFAULT NULL,
            type            VARCHAR(30)  NOT NULL,
            title           VARCHAR(150) NOT NULL,
            body            VARCHAR(255) DEFAULT NULL,
            link            VARCHAR(255) DEFAULT NULL,
            is_read         TINYINT(1) NOT NULL DEFAULT 0,
            created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_notif (user_id, is_read, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->prepare('INSERT INTO organizer_notification (user_id, marathon_id, type, title, body, link) VALUES (?,?,?,?,?,?)')
            ->execute([$userId, $marathonId, $type, mb_substr($title, 0, 150), $body !== null ? mb_substr($body, 0, 255) : null, $link]);
    } catch (Throwable $e) {
    }
}

/** Saves an uploaded JPG/PNG/WebP under Runner/uploads/<folder>/. Returns [relative path|null, error|null]. */
function admin_save_image(array $file, string $folder, int $maxBytes = 3_000_000, int $minSide = 120): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [null, null];
    if ($file['error'] !== UPLOAD_ERR_OK) return [null, 'The upload failed. Please try again.'];
    if ($file['size'] > $maxBytes) return [null, 'The image is too large (max ' . round($maxBytes / 1_000_000) . ' MB).'];
    $info = @getimagesize($file['tmp_name']);
    $ext  = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if (!$info || !$ext) return [null, 'Use a JPG, PNG or WebP image.'];
    if ($info[0] < $minSide || $info[1] < $minSide) return [null, "The image is too small (at least {$minSide}x{$minSide} px)."];
    $dir = __DIR__ . '/../../Runner/uploads/' . $folder;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return [null, 'The uploads folder is not writable.'];
    $name = bin2hex(random_bytes(10)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) return [null, 'Could not save the image.'];
    return ['uploads/' . $folder . '/' . $name, null];
}

/** Deletes a file saved by admin_save_image() (or the organizer portal). Older poster paths outside uploads/ are left alone. */
function admin_delete_upload(?string $path): void
{
    if ($path && strpos($path, 'uploads/') === 0 && strpos($path, '..') === false) @unlink(__DIR__ . '/../../Runner/' . $path);
}

/** Admin notifications about submitted events that are still unread, newest first, with event + organizer details. */
function event_submissions(int $limit = 30): array
{
    try {
        $pdo = getDbConnection(); notif_read_table($pdo);
        return $pdo->query("SELECT s.submission_id, s.marathon_id, s.resubmission, s.created_at, m.marathon_name, m.status, m.poster_image, m.event_datetime, m.date_tba, m.venue_name,
                CONCAT(u.first_name,' ',u.last_name) organizer_name, COALESCE(NULLIF(m.organizer,''), u.organization) organization,
                (SELECT COUNT(*) FROM admin_notif_read r WHERE r.kind='event' AND r.ref_id=s.submission_id) is_read
            FROM event_submission s JOIN marathon m ON m.marathon_id = s.marathon_id LEFT JOIN user u ON u.user_id = s.organizer_id
            ORDER BY s.created_at DESC, s.submission_id DESC LIMIT " . (int)$limit)->fetchAll();
    } catch (Throwable $e) { return []; }
}