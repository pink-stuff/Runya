<?php
/** One query builder for every registration-based list (Registrations, Participants, Fees, Kits, Bibs). Always scoped to my events. */
require_once __DIR__ . '/bootstrap.php';

const REG_FROM = ' FROM registration r
    JOIN marathon m ON m.marathon_id = r.marathon_id
    JOIN user u ON u.user_id = r.user_id
    JOIN category c ON c.category_id = r.category_id ';

const REG_COLS = 'r.registration_id, r.order_ref, r.marathon_id, r.category_id, r.bib_number, r.status, r.amount_due, r.created_at, r.paid_at, r.kit_status, r.kit_claimed_at,
    r.qr_token, r.bib_generated_at, r.kit_method, r.singlet_size, r.shirt_size, r.address, r.emergency_name, r.emergency_phone, r.payment_method, r.payment_ref,
    u.first_name, u.last_name, u.email, u.contact_number, u.gender, u.birth_date,
    m.marathon_name, m.bib_start, c.label AS cat, c.distance_km,
    p.payment_id, p.amount AS paid_amount, p.refunded_amount, p.method AS pay_method, p.reference_no, p.paid_at AS pay_date, p.recorded_by,
    ' . PAY_STATUS_SQL . ' AS pay_status';

/** @return array{0:string,1:array} WHERE clause (starting with WHERE) and its bound arguments. */
function reg_where(array $o = []): array
{
    $w = [scope('m')];
    $a = [];
    $ev = chosen_event();
    if ($ev) $w[] = 'm.marathon_id = ' . $ev;

    $cat = (int)($_GET['cat'] ?? 0);
    if ($cat) $w[] = 'r.category_id = ' . $cat;

    $pay = $_GET['pay'] ?? '';
    if (in_array($pay, ['paid', 'pending', 'failed', 'refunded'], true)) $w[] = PAY_STATUS_SQL . ' = ' . getDbConnection()->quote($pay);

    $st = $_GET['status'] ?? '';
    if (in_array($st, ['confirmed', 'pending', 'cancelled'], true)) $w[] = 'r.status = ' . getDbConnection()->quote($st);

    $kit = $_GET['kit'] ?? '';
    if ($kit === 'claimed')       $w[] = 'r.status = "confirmed" AND r.kit_status = "claimed"';
    elseif ($kit === 'unclaimed') $w[] = 'r.status = "confirmed" AND r.kit_status = "unclaimed"';
    elseif ($kit === 'not_eligible') $w[] = 'r.status <> "confirmed"';

    $gender = $_GET['gender'] ?? '';
    if (in_array($gender, ['male', 'female'], true)) $w[] = 'u.gender = ' . getDbConnection()->quote($gender);

    $bib = trim((string)($_GET['bib'] ?? ''));
    if ($bib !== '' && ctype_digit($bib)) { $w[] = 'r.bib_number LIKE ?'; $a[] = $bib . '%'; }

    $from = $_GET['from'] ?? ''; $to = $_GET['to'] ?? '';
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $w[] = 'DATE(COALESCE(p.paid_at, r.created_at)) >= ?'; $a[] = $from; }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   { $w[] = 'DATE(COALESCE(p.paid_at, r.created_at)) <= ?'; $a[] = $to; }

    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $bibQ = !empty($o['bib_in_q']) ? ' OR r.bib_number LIKE ?' : '';
        $w[] = '(CONCAT(u.first_name, " ", u.last_name) LIKE ? OR u.email LIKE ? OR r.order_ref LIKE ? OR p.reference_no LIKE ? OR r.payment_ref LIKE ?' . $bibQ . ')';
        array_push($a, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%");
        if ($bibQ) $a[] = "$q%";
    }
    foreach (($o['extra'] ?? []) as $x) $w[] = $x;
    return ['WHERE ' . implode(' AND ', $w), $a];
}

/** Categories of my events for filter dropdowns. */
function my_categories(PDO $pdo, int $eventId = 0): array
{
    return $pdo->query('SELECT c.category_id, c.label, m.marathon_name, m.marathon_id FROM category c JOIN marathon m ON m.marathon_id = c.marathon_id WHERE ' . scope('m') . event_clause($eventId) . ' ORDER BY m.marathon_name, c.distance_km')->fetchAll();
}

function my_events_simple(PDO $pdo): array
{
    return $pdo->query('SELECT m.marathon_id, m.marathon_name, m.status, m.event_datetime FROM marathon m WHERE ' . scope('m') . ' ORDER BY m.event_datetime DESC')->fetchAll();
}

/** Renders the event + category <select>s shared by list pages. */
function event_select(array $events, int $chosen, string $name = 'event', string $all = 'All my events'): string
{
    $h = '<select name="' . e($name) . '" data-auto aria-label="Event"><option value="">' . e($all) . '</option>';
    foreach ($events as $m) $h .= '<option value="' . (int)$m['marathon_id'] . '"' . ($chosen === (int)$m['marathon_id'] ? ' selected' : '') . '>' . e($m['marathon_name']) . '</option>';
    return $h . '</select>';
}

function age_of(?string $birth): ?int
{
    if (!$birth) return null;
    try { return (int)(new DateTime($birth))->diff(new DateTime())->y; } catch (Throwable $e) { return null; }
}

/** Simple numbered pager. Returns [offset, html]. */
function pager(int $total, int $per = 25): array
{
    $pages = max(1, (int)ceil($total / $per));
    $p = min(max(1, (int)($_GET['p'] ?? 1)), $pages);
    $off = ($p - 1) * $per;
    $html = '<div class="pager"><span>' . ($total ? 'Showing ' . num($off + 1) . '–' . num(min($off + $per, $total)) . ' of ' . num($total) : 'No results') . '</span>';
    if ($pages > 1) {
        $html .= '<nav aria-label="Pages">';
        $win = array_unique(array_filter([1, $p - 1, $p, $p + 1, $pages], fn($x) => $x >= 1 && $x <= $pages));
        sort($win);
        $prev = 0;
        foreach ($win as $x) {
            if ($prev && $x - $prev > 1) $html .= '<span class="cur" style="background:none;color:#94a3b8">…</span>';
            $html .= $x === $p ? '<span class="cur" aria-current="page">' . $x . '</span>' : '<a href="' . e(qs(['p' => $x])) . '">' . $x . '</a>';
            $prev = $x;
        }
        $html .= '</nav>';
    }
    return [$off, $html . '</div>'];
}
