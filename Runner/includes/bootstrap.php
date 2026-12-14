<?php
/**
 * Runya: Southern Leyte Fun Run Hub - shared bootstrap: session, database, and small helpers used by every page.
 */
// "Public view" mode (opened from the Organizer/Admin portal): use a separate, empty session so nobody is
// signed in as a runner and no existing runner session is touched. Set/cleared by public_view.php.
if (session_status() === PHP_SESSION_NONE) {
    // NB: the flag cookie (runya_public_view) must not share a name with the guest session cookie (runya_public), or PHP overwrites it
    if (($_COOKIE['runya_public_view'] ?? '') === '1') {
        session_name('runya_public');
    }
    session_start();
}
// Public view: nobody is ever signed in as a runner while browsing from the Organizer portal. is_logged_in() / current_user()
// then report a guest on every page, whatever else happens (navigation, forms, ajax), and any runner keys are wiped from this session.
if (($_COOKIE['runya_public_view'] ?? '') === '1') {
    $GLOBALS['RUNYA_GUEST_VIEW'] = true;
    foreach (['user_id', 'first_name', 'last_name', 'role', 'welcome_back'] as $k) unset($_SESSION[$k]);
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_guard.php';
require_once __DIR__ . '/audit_trail.php';
require_once __DIR__ . '/bib_format.php';

/** Records a runner action in the shared audit trail (shown to the Admin). Never breaks the page. */
function runner_audit(string $action, string $module, string $detail = '', ?int $recordId = null, $old = null, $new = null): void
{
    trail_log('runner', isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null, $action, $module, $detail, $recordId, $old, $new);
}
try { runya_session_guard(getDbConnection()); } catch (Throwable $e) { /* database not reachable yet: pages report it themselves */ }

date_default_timezone_set('Asia/Manila');

// Fallbacks so the site still runs on PHP builds without the mbstring extension.
if (!function_exists('mb_substr')) {
    function mb_substr(string $s, int $start, ?int $len = null): string
    {
        $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return implode('', array_slice($chars, $start, $len));
    }
}
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $s): int
    {
        return count(preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }
}

const HOLD_MINUTES = 10;
const SITE_NAME    = 'Runya: Southern Leyte Fun Run Hub';
const SHIRT_SIZES  = ['XS', 'S', 'M', 'L', 'XL', 'XXL'];

/* ---------- output helpers ---------- */
function e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function peso($amount, bool $forceDecimals = false): string
{
    $amount   = (float)$amount;
    $decimals = ($forceDecimals || floor($amount) != $amount) ? 2 : 0;
    return '₱' . number_format($amount, $decimals);
}

function ico(string $name, string $class = ''): string
{
    return '<span class="ms ' . e($class) . '" aria-hidden="true">' . e($name) . '</span>';
}

function fmt_duration(int $sec): string
{
    $h = intdiv($sec, 3600);
    $m = intdiv($sec % 3600, 60);
    $s = $sec % 60;
    return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%02d:%02d', $m, $s);
}

function fmt_pace(int $sec): string
{
    return intdiv($sec, 60) . ':' . sprintf('%02d', $sec % 60);
}

function fmt_clock(?string $time): string
{
    return $time ? date('g:i A', strtotime($time)) : '';
}

function fmt_km($km): string
{
    $km = (float)$km;
    return rtrim(rtrim(number_format($km, 2), '0'), '.');
}

/* ---------- auth ---------- */
function is_logged_in(): bool
{
    // pages such as the organizer login set this so the runner's session is never read or shown there
    if (!empty($GLOBALS['RUNYA_GUEST_VIEW'])) {
        return false;
    }
    return !empty($_SESSION['user_id']);
}

function current_user(): ?array
{
    static $cache = false;
    if (!is_logged_in()) {
        return null;
    }
    if ($cache === false) {
        $cols = 'user_id, first_name, last_name, username, email, gender, birth_date, contact_number, location, bio, role';
        try {
            $stmt = getDbConnection()->prepare("SELECT $cols, avatar_path FROM user WHERE user_id = ?");
            $stmt->execute([$_SESSION['user_id']]);
        } catch (PDOException $e) {          // avatar_path column not added yet (run db/migration_profile_photo.sql)
            $stmt = getDbConnection()->prepare("SELECT $cols FROM user WHERE user_id = ?");
            $stmt->execute([$_SESSION['user_id']]);
        }
        $cache = $stmt->fetch() ?: null;
        if (!$cache) {                       // account was removed while logged in
            $_SESSION = [];
        }
    }
    return $cache;
}

function safe_next(?string $url): string
{
    $url = (string)$url;
    // only same-site relative paths such as "event_details.php?id=3"
    if ($url !== '' && preg_match('#^[A-Za-z0-9_\-./?=&%\#]+$#', $url) && strpos($url, '//') === false && $url[0] !== '/') {
        return $url;
    }
    return '';
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        $next = basename($_SERVER['SCRIPT_NAME'] ?? '') . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
        header('Location: login.php?next=' . urlencode($next));
        exit;
    }
    return $user;
}

function initials(?array $u): string
{
    if (!$u) return 'R';
    return strtoupper(mb_substr($u['first_name'], 0, 1) . mb_substr($u['last_name'], 0, 1));
}

/* Round avatar: the runner's uploaded photo if they have one, otherwise their initials. $size = sm | lg */
function avatar_html(?array $u, string $size = 'sm'): string
{
    $cls = 'avatar avatar-' . $size;
    if ($u && !empty($u['avatar_path'])) {
        return '<span class="' . $cls . ' has-photo"><img src="' . e($u['avatar_path']) . '" alt=""></span>';
    }
    return '<span class="' . $cls . '">' . e(initials($u)) . '</span>';
}

/* ---------- CSRF ---------- */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_ok(): bool
{
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($sent) && $sent !== '' && hash_equals(csrf_token(), $sent);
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
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        json_out(['success' => false, 'message' => 'Method not allowed.'], 405);
    }
    if (!csrf_ok()) {
        json_out(['success' => false, 'message' => 'Your session expired. Please refresh the page and try again.'], 403);
    }
}

/* ---------- event helpers ---------- */
function event_poster_class(array $m): string
{
    $t = strtolower(($m['event_type'] ?? '') . ' ' . ($m['marathon_name'] ?? ''));
    if (strpos($t, 'trail') !== false)                                   return 'poster-night';
    if (strpos($t, 'christmas') !== false)                               return 'poster-pink';
    if (strpos($t, 'color') !== false)                                   return 'poster-color';
    if (strpos($t, 'pink') !== false || strpos($t, 'charity') !== false) return 'poster-pink';
    if (strpos($t, 'half') !== false || strpos($t, 'marathon') !== false || strpos($t, 'midnight') !== false) return 'poster-night';
    if (strpos($t, 'sunrise') !== false || strpos($t, 'coastal') !== false) return 'poster-sun';
    return 'poster-cyan';
}

/** Releases bibs held by unpaid registrations whose 10-minute hold has run out. */
function release_expired_holds(PDO $pdo): void
{
    $pdo->exec("DELETE FROM registration WHERE status = 'pending' AND reserved_until IS NOT NULL AND reserved_until < NOW()");
}

/** Runya takes payment through GCash only, inside the system (see includes/payment.php). */
function payment_methods(): array
{
    return [
        'gcash' => ['label' => 'GCash', 'tag' => 'Pay in Runya', 'hint' => 'Pay with your GCash-registered mobile number and approve the payment right here', 'needs_mobile' => true],
    ];
}

/* ---------- event date / time helpers (some runs have no announced date or start time yet) ---------- */
function ev_clock(array $m, ?string $gun = null): string
{
    if ($gun) return date('g:i A', strtotime($gun));
    return !empty($m['time_tba']) ? 'Time TBA' : date('g:i A', strtotime($m['event_datetime']));
}

/** date() for an event row; understands date_tba / time_tba. Format may contain a time part written as "g:i A". */
function ev_dt(string $fmt, array $m): string
{
    $ts = strtotime($m['event_datetime']);
    $hasTime = strpos($fmt, 'g:i') !== false;
    if (!empty($m['date_tba'])) {
        if (trim($fmt) === 'Y') return date('Y', $ts);
        return strpos($fmt, 'Y') !== false ? date('Y', $ts) . ' • Date TBA' : 'Date TBA';
    }
    if ($hasTime && !empty($m['time_tba'])) {
        $datePart = trim(preg_replace('/\s*(•|—|-|,|@)?\s*g:i\s*A/u', '', $fmt));
        return date($datePart, $ts) . ' • Time TBA';
    }
    return date($fmt, $ts);
}

/** "Wave 1 (4:35 AM)" / "Gun start 4:30 AM" / "Start time TBA" */
function ev_wave(array $r): string
{
    $gun = $r['gun_start'] ?? null;
    if ($gun) {
        $c = date('g:i A', strtotime($gun));
        return !empty($r['wave_no']) ? 'Wave ' . (int)$r['wave_no'] . ' (' . $c . ')' : 'Gun start ' . $c;
    }
    return !empty($r['time_tba']) ? 'Start time TBA' : 'Gun start ' . date('g:i A', strtotime($r['event_datetime']));
}

/* ---------- registration rules ---------- */
function reg_deadline_passed(array $ev): bool
{
    return !empty($ev['reg_deadline']) && strtotime($ev['reg_deadline']) <= time();
}

function reg_is_closed(array $ev): bool
{
    return (empty($ev['date_tba']) && strtotime($ev['event_datetime']) < time()) || reg_deadline_passed($ev);
}

function reg_deadline_label(array $ev): string
{
    return $ev['reg_deadline'] ? date('F j, Y', strtotime($ev['reg_deadline'])) . ', ' . (date('H:i', strtotime($ev['reg_deadline'])) === '12:00' ? '12:00 noon' : date('g:i A', strtotime($ev['reg_deadline']))) : '';
}

/** Lowest fee a runner could pay for this category (resident rate if there is one). */
function cat_min_fee(array $c): float
{
    return isset($c['resident_fee']) && $c['resident_fee'] !== null ? min((float)$c['reg_fee'], (float)$c['resident_fee']) : (float)$c['reg_fee'];
}

/** Price breakdown for one category. $optSinglet / $optShirt only matter when that item is optional. */
function reg_quote(array $c, bool $resident, bool $optSinglet, bool $optShirt): array
{
    $base = ($resident && $c['resident_fee'] !== null) ? (float)$c['resident_fee'] : (float)$c['reg_fee'];
    $singlet = $c['singlet_mode'] === 'included' || ($c['singlet_mode'] === 'optional' && $optSinglet);
    $shirt   = $c['shirt_mode']   === 'included' || ($c['shirt_mode']   === 'optional' && $optShirt);
    $singletFee = ($c['singlet_mode'] === 'optional' && $optSinglet) ? (float)$c['singlet_fee'] : 0.0;
    $shirtFee   = ($c['shirt_mode']   === 'optional' && $optShirt)   ? (float)$c['shirt_fee']   : 0.0;
    return ['base' => $base, 'singlet' => $singlet, 'shirt' => $shirt, 'singlet_fee' => $singletFee, 'shirt_fee' => $shirtFee, 'total' => $base + $singletFee + $shirtFee];
}

/** Slots still open in a category (null = unlimited). Counts confirmed + currently held entries and the organizer's offline count. */
function category_slots_left(PDO $pdo, array $c, int $excludeRegId = 0): ?int
{
    if ($c['slots'] === null) return null;
    $st = $pdo->prepare("SELECT COUNT(*) FROM registration WHERE category_id = ? AND registration_id <> ? AND (status = 'confirmed' OR (status = 'pending' AND reserved_until >= NOW()))");
    $st->execute([$c['category_id'], $excludeRegId]);
    return max(0, (int)$c['slots'] - (int)$c['slots_offline'] - (int)$st->fetchColumn());
}

/** The participant declarations shown above the waiver checkbox. */
function waiver_lines(string $eventName): array
{
    return [
        'I certify that all information I provided is true, accurate, and complete.',
        'I confirm that I am physically fit to participate in the ' . $eventName . ' and understand the physical demands and inherent risks associated with running events.',
        'I voluntarily assume the risks associated with my participation and agree to follow all event rules, safety instructions, and guidelines established by the organizers.',
        'I authorize the organizers to facilitate emergency assistance when necessary.',
        'I give consent for the use of photographs and videos taken during the event for documentation, publication, and promotional purposes.',
        'I understand that ALL REGISTRATION FEES ARE STRICTLY NON-REFUNDABLE ONCE THE REGISTRATION HAS BEEN SUBMITTED, regardless of withdrawal, non-attendance, or inability to participate, except that I may cancel within 1 hour of completing my registration (before my race kit is claimed and before the event starts) and receive a full refund to my GCash, subject to applicable laws and the event cancellation policy.',
        'I understand that my registration is subject to payment verification and confirmation by the organizing committee.',
    ];
}

/** Home / auth side-panel numbers, straight from the database. */
function site_stats(): array
{
    $out = ['runs' => '0+', 'runners' => '0', 'rating' => '—'];
    try {
        $pdo = getDbConnection();
        $runs    = (int)$pdo->query("SELECT COUNT(*) FROM marathon WHERE status = 'published'")->fetchColumn();
        $runners = (int)$pdo->query("SELECT COUNT(*) FROM user WHERE role = 'user'")->fetchColumn();
        $rating  = $pdo->query('SELECT AVG(rating) FROM marathon_review')->fetchColumn();
        $out['runs']    = $runs . '+';
        $out['runners'] = $runners >= 1000 ? rtrim(rtrim(number_format($runners / 1000, 1), '0'), '.') . 'K' : (string)$runners;
        $out['rating']  = ($rating !== null && $rating !== false) ? number_format((float)$rating, 1) : '—';
    } catch (Throwable $e) {
    }
    return $out;
}

/**
 * The organizer's bib artwork row for a registration: ['path' => relative to the Runner folder, 'x' => %, 'y' => %], or null for the standard look.
 * Only applies once the organizer has generated (or regenerated) that runner's bib on Organizer > Bib Generation.
 * $r is a registration row (needs marathon_id and bib_generated_at).
 */
function runner_bib_art_row(PDO $pdo, array $r): ?array
{
    if (empty($r['bib_generated_at'])) return null;
    static $cache = [];
    $mid = (int)($r['marathon_id'] ?? $r['mid'] ?? 0);
    if ($mid < 1) return null;
    if (!array_key_exists($mid, $cache)) {
        $cache[$mid] = null;
        try {
            try {
                $q = $pdo->prepare('SELECT file_path, num_x, num_y FROM bib_design WHERE marathon_id = ?');
                $q->execute([$mid]);
            } catch (Throwable $e) {   // older table without the movable number: centre it
                $q = $pdo->prepare('SELECT file_path, 50 AS num_x, 50 AS num_y FROM bib_design WHERE marathon_id = ?');
                $q->execute([$mid]);
            }
            $row = $q->fetch();
            if ($row && $row['file_path']) $cache[$mid] = ['path' => $row['file_path'], 'x' => (float)$row['num_x'], 'y' => (float)$row['num_y'], 'prefix' => bib_prefix_for($pdo, $mid)];
        } catch (Throwable $e) {}   // table not created yet: no design uploaded
    }
    return $cache[$mid];
}

/** Path of the organizer's bib design, or null (kept for callers that only need to know if there is one). */
function runner_bib_design(PDO $pdo, array $r): ?string
{
    $a = runner_bib_art_row($pdo, $r);
    return $a ? $a['path'] : null;
}

/** Bib shown with the organizer's artwork and the runner's number where the organizer placed it. */
function runner_bib_art(array $art, $bibNumber, string $class = ''): string
{
    $src = preg_match('#^https?://#', $art['path']) ? $art['path'] : ltrim($art['path'], '/');
    return '<div class="bib-art ' . e($class) . '"><img src="' . e($src) . '" alt="">'
         . '<div class="bib-art-no" style="left:' . round($art['x'], 2) . '%;top:' . round($art['y'], 2) . '%">' . e($art['prefix'] ?? '#') . (int)$bibNumber . '</div></div>';
}
