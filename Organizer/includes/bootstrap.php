<?php
/**
 * Runya Organizer portal - shared bootstrap: session, database, role checks, event scoping and small helpers.
 *
 * The Organizer portal lives next to the Runner portal (runya_final/Runner, runya_final/Organizer) and uses the
 * same database. It has its OWN session cookie so an organizer login never leaks into the runner site.
 */
session_name('runya_org');
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}
require_once __DIR__ . '/../../Runner/includes/db.php';   // one set of database credentials for both portals
require_once __DIR__ . '/../../Runner/includes/session_guard.php';
require_once __DIR__ . '/../../Runner/includes/audit_trail.php';
try { runya_session_guard(getDbConnection()); } catch (Throwable $e) { /* database not reachable yet */ }
date_default_timezone_set('Asia/Manila');

if (!function_exists('mb_substr')) {
    function mb_substr(string $s, int $start, ?int $len = null): string
    {
        return implode('', array_slice(preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [], $start, $len));
    }
}

const ORG_SITE          = 'Runya Organizer';
const ORG_SIGNUP_STATUS = 'active';          // organizer sign-up is open; events still need Admin approval before they go public
const RUNNER_URL        = '../Runner/';      // where the public runner site lives, relative to this folder
const HOLD_MINUTES      = 10;

/* ---------- output helpers ---------- */
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function peso($amount, bool $decimals = false): string
{
    $amount = (float)$amount;
    return '₱' . number_format($amount, ($decimals || floor($amount) != $amount) ? 2 : 0);
}

function ico(string $name, string $class = ''): string
{
    return '<span class="ms ' . e($class) . '" aria-hidden="true">' . e($name) . '</span>';
}

function num($n): string { return number_format((float)$n); }

function pct($part, $whole): int { return $whole > 0 ? (int)round($part / $whole * 100) : 0; }

function fmt_date(?string $dt, string $fmt = 'M j, Y'): string { return $dt ? date($fmt, strtotime($dt)) : '—'; }

function ago(?string $dt): string
{
    if (!$dt) return '';
    $s = time() - strtotime($dt);
    if ($s < 60) return 'just now';
    if ($s < 3600) return intdiv($s, 60) . ' min ago';
    if ($s < 86400) return intdiv($s, 3600) . ' hr ago';
    if ($s < 86400 * 7) return intdiv($s, 86400) . ' d ago';
    return date('M j', strtotime($dt));
}

function poster_url(?string $path): string
{
    if (!$path) return '';
    return preg_match('#^https?://#', $path) ? $path : RUNNER_URL . ltrim($path, '/');
}

function initials(array $u): string
{
    return strtoupper(mb_substr($u['first_name'] ?? 'O', 0, 1) . mb_substr($u['last_name'] ?? '', 0, 1));
}

function avatar_html(array $u, string $size = 'sm'): string
{
    $cls = 'avatar avatar-' . $size;
    if (!empty($u['avatar_path'])) {
        return '<span class="' . $cls . ' has-photo"><img src="' . e(poster_url($u['avatar_path'])) . '" alt=""></span>';
    }
    return '<span class="' . $cls . '">' . e(initials($u)) . '</span>';
}

/* ---------- flash messages ---------- */
function flash(string $msg, string $type = 'success'): void { $_SESSION['flash'][] = ['m' => $msg, 't' => $type]; }

function take_flash(): array { $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f; }

function redirect(string $url): void { header('Location: ' . $url); exit; }

/* ---------- CSRF ---------- */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'; }
function csrf_ok(): bool
{
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($sent) && $sent !== '' && hash_equals(csrf_token(), $sent);
}
function require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_ok()) {
        flash('Your session expired. Please try again.', 'error');
        redirect($_SERVER['HTTP_REFERER'] ?? 'index.php');
    }
}
function json_out(array $payload, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($payload);
    exit;
}
function require_post_json(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_out(['success' => false, 'message' => 'Method not allowed.'], 405);
    if (!csrf_ok()) json_out(['success' => false, 'message' => 'Your session expired. Refresh the page and try again.'], 403);
}

/* ---------- auth ---------- */
function org_cols(): string
{
    return 'user_id, first_name, last_name, display_name, username, email, contact_number, organization, role, account_status, '
         . 'avatar_path, created_at, last_login_at, session_version, can_record_payments';
}

/** The signed-in organizer, or null. Re-checks role, status and session version on every request. */
function current_org(): ?array
{
    static $cache = false;
    if ($cache !== false) return $cache;
    $cache = null;
    if (empty($_SESSION['org_id'])) return null;
    $st = getDbConnection()->prepare('SELECT ' . org_cols() . ' FROM user WHERE user_id = ?');
    $st->execute([(int)$_SESSION['org_id']]);
    $u = $st->fetch();
    if ($u && $u['role'] === 'organizer' && $u['account_status'] === 'active' && (int)$u['session_version'] === (int)($_SESSION['org_sv'] ?? 0)) {
        $cache = $u;
    } else {
        unset($_SESSION['org_id'], $_SESSION['org_sv']);
    }
    return $cache;
}

function require_org(): array
{
    $u = current_org();
    if (!$u) redirect('login.php');
    return $u;
}

function org_name(array $u): string { return $u['display_name'] ?: trim($u['first_name'] . ' ' . $u['last_name']); }

function login_org(array $u, string $welcome = 'back'): void
{
    session_regenerate_id(true);
    $_SESSION['org_welcome'] = $welcome;   // includes/footer.php shows the "Welcome back" popup once on the next page
    $_SESSION['org_id'] = (int)$u['user_id'];
    $_SESSION['org_sv'] = (int)$u['session_version'];
    getDbConnection()->prepare('UPDATE user SET last_login_at = NOW() WHERE user_id = ?')->execute([$u['user_id']]);
    require_once __DIR__ . '/../../Runner/includes/audit_trail.php';
    trail_log('organizer', (int)$u['user_id'], 'login', 'auth', 'Signed in', (int)$u['user_id']);
}

/* ---------- event scoping (every organizer query goes through these) ---------- */
/** SQL predicate limiting a marathon alias to events this organizer owns or is assigned to. */
function scope(string $alias = 'm'): string
{
    $uid = (int)(current_org()['user_id'] ?? 0);
    return "($alias.organizer_id = $uid OR $alias.marathon_id IN (SELECT mo.marathon_id FROM marathon_organizer mo WHERE mo.user_id = $uid))";
}

/** Ids of this organizer's events. */
function my_event_ids(): array
{
    static $ids = null;
    if ($ids === null) {
        $ids = array_map('intval', getDbConnection()->query('SELECT m.marathon_id FROM marathon m WHERE ' . scope('m'))->fetchAll(PDO::FETCH_COLUMN));
    }
    return $ids;
}

/** Loads one of MY events or sends the organizer back with an error. */
function require_event(int $id, string $back = 'events.php'): array
{
    $st = getDbConnection()->prepare('SELECT m.* FROM marathon m WHERE m.marathon_id = ? AND ' . scope('m'));
    $st->execute([$id]);
    $ev = $st->fetch();
    if (!$ev) {
        flash('That event was not found in your account.', 'error');
        redirect($back);
    }
    return $ev;
}

/** SQL predicate: events the Admin has approved (published, or cancelled after being published). */
function approved_clause(string $alias = 'm'): string
{
    return "$alias.status IN ('published','cancelled')";
}

/** Like require_event(), but only for Admin-approved events (bibs and kit claiming need these). */
function require_approved_event(int $id, string $back = 'events.php'): array
{
    $ev = require_event($id, $back);
    if (!in_array($ev['status'], ['published', 'cancelled'], true)) {
        flash('This event has not been approved yet, so this tool is not available for it.', 'error');
        redirect($back === 'bibs.php' ? 'events.php' : $back);
    }
    return $ev;
}

/** True when an event row (needs 'status') has been approved by the Admin. */
function event_approved(array $m): bool
{
    return in_array($m['status'] ?? '', ['published', 'cancelled'], true);
}

/** Ids of this organizer's Admin-approved events. */
function my_approved_event_ids(): array
{
    static $ids = null;
    if ($ids === null) {
        $ids = array_map('intval', getDbConnection()->query('SELECT m.marathon_id FROM marathon m WHERE ' . scope('m') . ' AND ' . approved_clause('m'))->fetchAll(PDO::FETCH_COLUMN));
    }
    return $ids;
}

/**
 * Race-day tools (registrations, participants, fees, kits, bibs) only work for Admin-approved events.
 * Call after the header is included. Prints a notice and returns true when the page should stop.
 */
function approval_gate(PDO $pdo, array $events, string $title = ''): bool
{
    $approved = array_filter($events, fn($m) => in_array($m['status'], ['published', 'cancelled'], true));
    $chosen = chosen_event();
    $chosenEv = null;
    foreach ($events as $m) if ((int)$m['marathon_id'] === $chosen) $chosenEv = $m;

    if ($chosenEv && !in_array($chosenEv['status'], ['published', 'cancelled'], true)) {
        $msg = '"' . $chosenEv['marathon_name'] . '" has not been approved by the Admin yet. ' . ($title !== '' ? $title : 'This page') . ' becomes available once the event is published.';
    } elseif (!$approved) {
        $msg = 'You have no published events yet. ' . ($title !== '' ? $title : 'This page') . ' becomes available once the Admin approves and publishes one of your events.';
    } else {
        return false;
    }
    echo '<div class="page-head"><div><h1>' . e($title) . '</h1></div></div>'
       . '<div class="panel"><div class="empty">' . ico('lock') . '<b>Not available yet</b><p>' . e($msg) . '</p>'
       . '<p><a class="btn btn-soft" href="events.php">Go to My Events</a></p></div></div>';
    return true;
}

/** The event filter chosen in the page query string, validated against my events (0 = all). */
function chosen_event(string $key = 'event'): int
{
    $id = (int)($_GET[$key] ?? 0);
    return in_array($id, my_event_ids(), true) ? $id : 0;
}

/** "AND m.marathon_id = X" or an "all my events" clause for queries that already join marathon m. */
function event_clause(int $eventId, string $alias = 'm'): string
{
    return $eventId ? " AND $alias.marathon_id = " . (int)$eventId : '';
}

/* ---------- statuses ---------- */
function event_stage(array $m): array
{
    $st = $m['status'];
    $map = [
        'draft'          => ['Draft', 'grey'],
        'pending_review' => ['Pending review', 'amber'],
        'needs_revision' => ['Needs revision', 'pink'],
        'cancelled'      => ['Cancelled', 'red'],
    ];
    if (isset($map[$st])) return $map[$st];
    if (!empty($m['date_tba'])) return ['Published', 'green'];
    $start = strtotime($m['event_datetime']);
    $day   = date('Y-m-d', $start);
    $today = date('Y-m-d');
    if ($day > $today)  return ['Upcoming', 'cyan'];
    if ($day === $today) return ['Ongoing', 'green'];
    return ['Completed', 'violet'];
}

function badge(string $label, string $tone = 'grey'): string
{
    return '<span class="badge badge-' . e($tone) . '">' . e($label) . '</span>';
}

/** A published event that has not happened yet is locked: organizers can no longer edit it (cancelling and announcements still work). */
function event_locked(array $m): bool
{
    if (($m['status'] ?? '') !== 'published') return false;
    if (!empty($m['date_tba'])) return true;
    return date('Y-m-d', strtotime($m['event_datetime'])) >= date('Y-m-d');
}

function event_badge(array $m): string { [$l, $t] = event_stage($m); return badge($l, $t); }

function pay_badge(string $s): string
{
    $tone = ['paid' => 'green', 'pending' => 'amber', 'failed' => 'red', 'refunded' => 'violet'][$s] ?? 'grey';
    return badge(ucfirst($s), $tone);
}

/** Payment status of a registration: its latest payment row, falling back to the registration's own status. */
const PAY_STATUS_SQL = "COALESCE(p.status, CASE r.status WHEN 'confirmed' THEN 'paid' WHEN 'pending' THEN 'pending' ELSE 'failed' END)";
/** JOIN that attaches each registration's latest payment row as p. */
const LATEST_PAYMENT_JOIN = 'LEFT JOIN payment p ON p.payment_id = (SELECT MAX(p2.payment_id) FROM payment p2 WHERE p2.registration_id = r.registration_id)';

function kit_status_of(array $r): string
{
    if (($r['status'] ?? '') !== 'confirmed') return 'not_eligible';
    return $r['kit_status'] === 'claimed' ? 'claimed' : 'unclaimed';
}

function kit_badge(string $s): string
{
    return match ($s) {
        'claimed'      => badge('Claimed', 'green'),
        'unclaimed'    => badge('Unclaimed', 'amber'),
        default        => badge('Not eligible', 'grey'),
    };
}

/* ---------- audit + notifications ---------- */
function audit(string $action, ?string $entityType = null, ?int $entityId = null, ?int $eventId = null, ?string $details = null): void
{
    try {
        getDbConnection()->prepare('INSERT INTO audit_log (user_id, marathon_id, action, entity_type, entity_id, details, ip_address) VALUES (?,?,?,?,?,?,?)')
            ->execute([current_org()['user_id'] ?? null, $eventId, $action, $entityType, $entityId, $details !== null ? mb_substr($details, 0, 500) : null, $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Throwable $ex) {
    }
    // mirror into the shared audit trail the Admin reads
    require_once __DIR__ . '/../../Runner/includes/audit_trail.php';
    trail_log('organizer', current_org()['user_id'] ?? null, $action, $entityType ?: 'organizer', ($details ?? '') . ($eventId ? ' (event #' . $eventId . ')' : ''), $entityId);
}

/**
 * An organizer sent an event for review: leave a note for the Admin (shows on the Admin bell and Notifications page).
 * Call it AFTER the database transaction is committed (it may create the table). Never breaks the page.
 */
function notify_admin_event_submitted(int $marathonId, bool $resubmission = false): void
{
    try {
        $pdo = getDbConnection();
        $pdo->exec('CREATE TABLE IF NOT EXISTS event_submission (
            submission_id INT PRIMARY KEY AUTO_INCREMENT,
            marathon_id   INT NOT NULL,
            organizer_id  INT DEFAULT NULL,
            resubmission  TINYINT(1) NOT NULL DEFAULT 0,
            created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_sub_event (marathon_id)
        ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4');
        $q = $pdo->prepare('SELECT organizer_id FROM marathon WHERE marathon_id = ?');
        $q->execute([$marathonId]);
        $pdo->prepare('INSERT INTO event_submission (marathon_id, organizer_id, resubmission) VALUES (?,?,?)')
            ->execute([$marathonId, $q->fetchColumn() ?: null, $resubmission ? 1 : 0]);
    } catch (Throwable $ex) {
    }
}

function notify_me(string $type, string $title, ?string $body = null, ?int $eventId = null, ?string $link = null): void
{
    try {
        getDbConnection()->prepare('INSERT INTO organizer_notification (user_id, marathon_id, type, title, body, link) VALUES (?,?,?,?,?,?)')
            ->execute([current_org()['user_id'], $eventId, $type, $title, $body, $link]);
    } catch (Throwable $ex) {
    }
}

function unread_count(): int
{
    static $n = null;
    if ($n === null) {
        $st = getDbConnection()->prepare('SELECT COUNT(*) FROM organizer_notification WHERE user_id = ? AND is_read = 0');
        $st->execute([current_org()['user_id']]);
        $n = (int)$st->fetchColumn();
    }
    return $n;
}

/* ---------- uploads ---------- */
/**
 * Saves an uploaded JPG/PNG/WebP under Runner/uploads/<folder>/ (so the public site can show it).
 * @return array{0:?string,1:?string} [relative path from the Runner folder, error message]
 */
function save_image(array $file, string $folder, int $maxBytes = 3_000_000, int $minSide = 120): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [null, null];
    if ($file['error'] !== UPLOAD_ERR_OK) return [null, 'The upload failed. Please try again.'];
    if ($file['size'] > $maxBytes) return [null, 'The image is too large (max ' . round($maxBytes / 1_000_000) . ' MB).'];
    $info = @getimagesize($file['tmp_name']);
    $ext  = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if (!$info || !$ext) return [null, 'Use a JPG, PNG or WebP image.'];
    if ($info[0] < $minSide || $info[1] < $minSide) return [null, "The image is too small (at least {$minSide}×{$minSide} px)."];
    $dir = __DIR__ . '/../../Runner/uploads/' . $folder;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return [null, 'The uploads folder is not writable.'];
    $name = bin2hex(random_bytes(10)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) return [null, 'Could not save the image.'];
    return ['uploads/' . $folder . '/' . $name, null];
}

/** Table for the certificate files organizers upload for finishers (shown to the runner under Race Bibs & Finisher Certificates). */
function cert_ensure_table(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS finisher_certificate (
        registration_id INT NOT NULL PRIMARY KEY,
        file_path       VARCHAR(255) NOT NULL,
        file_type       VARCHAR(10)  NOT NULL,
        original_name   VARCHAR(150) DEFAULT NULL,
        uploaded_by     INT DEFAULT NULL,
        uploaded_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/**
 * Saves a certificate file (JPG, PNG, WebP or PDF, max 5 MB) under Runner/uploads/certificates/.
 * The type is detected from the file itself, not from its name.
 * @return array{0:?string,1:?string,2:?string} [relative path from the Runner folder, 'image'|'pdf', error message]
 */
function save_certificate_file(array $file, int $maxBytes = 5_000_000): array
{
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_NO_FILE) return [null, null, 'Choose a file to upload.'];
    if ($err !== UPLOAD_ERR_OK) return [null, null, 'The upload failed. Please try again.'];
    if ($file['size'] > $maxBytes) return [null, null, 'The file is too large (max ' . round($maxBytes / 1_000_000) . ' MB).'];
    $ext = null; $type = null;
    $info = @getimagesize($file['tmp_name']);
    if ($info) {
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
        $type = 'image';
    } else {
        $fh = @fopen($file['tmp_name'], 'rb'); $head = $fh ? fread($fh, 5) : ''; if ($fh) fclose($fh);
        if ($head === '%PDF-') { $ext = 'pdf'; $type = 'pdf'; }
    }
    if (!$ext) return [null, null, 'Use a JPG, PNG, WebP image or a PDF file.'];
    $dir = __DIR__ . '/../../Runner/uploads/certificates';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return [null, null, 'The uploads folder is not writable.'];
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) return [null, null, 'Could not save the file.'];
    return ['uploads/certificates/' . $name, $type, null];
}

/** Deletes a certificate file from disk once no registration points to it any more (one file can be shared by many runners). */
function cert_release_file(PDO $pdo, ?string $path): void
{
    if (!$path) return;
    $q = $pdo->prepare('SELECT COUNT(*) FROM finisher_certificate WHERE file_path = ?');
    $q->execute([$path]);
    if (!(int)$q->fetchColumn()) delete_upload($path);
}

function delete_upload(?string $path): void
{
    if ($path && strpos($path, 'uploads/') === 0 && strpos($path, '..') === false) {
        @unlink(__DIR__ . '/../../Runner/' . $path);
    }
}

/* ---------- misc ---------- */
function post_str(string $k, int $max = 255): string { return mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max); }

function sizes_list(?string $csv): array
{
    $all = ['XS', 'S', 'M', 'L', 'XL', 'XXL'];
    $have = array_filter(array_map('trim', explode(',', (string)$csv)));
    return array_values(array_intersect($all, $have)) ?: $all;
}

function csv_download(string $filename, array $header, iterable $rows): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");                       // UTF-8 BOM so Excel shows ₱ and accents correctly
    fputcsv($out, $header);
    foreach ($rows as $r) {
        // neutralise spreadsheet formula injection
        fputcsv($out, array_map(fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v, $r));
    }
    fclose($out);
    exit;
}

/** Keeps a query string while changing/removing keys (for filter links and pagination). */
function qs(array $change = []): string
{
    $q = array_merge($_GET, $change);
    foreach ($q as $k => $v) if ($v === '' || $v === null) unset($q[$k]);
    return $q ? '?' . http_build_query($q) : '?';
}