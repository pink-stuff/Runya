<?php
/** Numbers shared by the dashboard, Registration Fees, Kit Claiming and Bib Generation. All scoped to MY events. */
require_once __DIR__ . '/bootstrap.php';

/**
 * Registration-fee totals for my events (optionally one event, and optional extra WHERE on r/m/p aliases).
 * gross  = everything recorded as received (paid + refunded)   refunds = money returned   net = gross - refunds
 * pending = fees awaiting verification                          total   = gross + pending
 */
function finance_totals(PDO $pdo, int $eventId = 0): array
{
    $sql = 'SELECT
              COALESCE(SUM(CASE WHEN ps IN ("paid","refunded") THEN amt END), 0) AS gross,
              COALESCE(SUM(CASE WHEN ps = "pending" THEN amt END), 0)            AS pending,
              COALESCE(SUM(refunded), 0)                                         AS refunds,
              COALESCE(SUM(CASE WHEN ps = "paid" THEN 1 END), 0)                 AS paid_n,
              COALESCE(SUM(CASE WHEN ps = "pending" THEN 1 END), 0)              AS pending_n
            FROM (
              SELECT ' . PAY_STATUS_SQL . ' AS ps, COALESCE(p.amount, r.amount_due) AS amt, COALESCE(p.refunded_amount, 0) AS refunded
                FROM registration r
                JOIN marathon m ON m.marathon_id = r.marathon_id
                ' . LATEST_PAYMENT_JOIN . '
               WHERE ' . scope('m') . event_clause($eventId) . '
            ) t';
    $t = $pdo->query($sql)->fetch();
    $t['net']   = $t['gross'] - $t['refunds'];
    $t['total'] = $t['gross'] + $t['pending'];
    return $t;
}

/** Kit + bib progress: eligible = confirmed registrations. */
function race_day_totals(PDO $pdo, int $eventId = 0): array
{
    $t = $pdo->query(
        'SELECT COUNT(*) AS eligible,
                COALESCE(SUM(r.kit_status = "claimed"), 0)          AS claimed,
                COALESCE(SUM(r.bib_generated_at IS NOT NULL), 0)    AS bibs
           FROM registration r JOIN marathon m ON m.marathon_id = r.marathon_id
          WHERE r.status = "confirmed" AND ' . scope('m') . event_clause($eventId)
    )->fetch();
    $t = array_map('intval', $t);
    $t['unclaimed'] = $t['eligible'] - $t['claimed'];
    $t['remaining'] = $t['eligible'] - $t['bibs'];
    return $t;
}

/** Registrations (not cancelled) per calendar month for the last $months months. */
function registration_trend(PDO $pdo, int $eventId = 0, int $months = 6): array
{
    $out = [];
    for ($i = $months - 1; $i >= 0; $i--) $out[date('Y-m', strtotime("first day of -$i month"))] = 0;
    $st = $pdo->query(
        'SELECT DATE_FORMAT(r.created_at, "%Y-%m") AS ym, COUNT(*) AS n
           FROM registration r JOIN marathon m ON m.marathon_id = r.marathon_id
          WHERE r.status <> "cancelled" AND r.created_at >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL ' . ($months - 1) . ' MONTH), "%Y-%m-01")
            AND ' . scope('m') . event_clause($eventId) . ' GROUP BY ym'
    );
    foreach ($st as $row) if (isset($out[$row['ym']])) $out[$row['ym']] = (int)$row['n'];
    return $out;
}

/** Inline SVG column chart for [label => value]. No external library, so it always renders. */
function chart_svg(array $series): string
{
    $w = 640; $h = 250; $padL = 36; $padB = 34; $padT = 22; $padR = 10;
    $max = max(1, max($series));
    $top = (int)(ceil($max / 5) * 5) ?: 5;
    $plotW = $w - $padL - $padR; $plotH = $h - $padT - $padB;
    $n = count($series); $slot = $plotW / max(1, $n); $bw = min(58, $slot * .56);
    $svg = '<svg class="chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="Registrations per month">'
         . '<defs><linearGradient id="barGrad" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#e61b72"/><stop offset="1" stop-color="#2caee2"/></linearGradient></defs>';
    for ($g = 0; $g <= 4; $g++) {
        $y = $padT + $plotH - ($plotH * $g / 4);
        $svg .= '<line class="grid" x1="' . $padL . '" x2="' . ($w - $padR) . '" y1="' . $y . '" y2="' . $y . '"/>'
              . '<text class="axis" x="' . ($padL - 8) . '" y="' . ($y + 4) . '" text-anchor="end">' . round($top * $g / 4) . '</text>';
    }
    $i = 0;
    foreach ($series as $ym => $v) {
        $cx = $padL + $slot * $i + $slot / 2;
        $bh = $plotH * $v / $top;
        $svg .= '<rect class="bar-fill" x="' . round($cx - $bw / 2, 1) . '" y="' . round($padT + $plotH - $bh, 1) . '" width="' . round($bw, 1) . '" height="' . round(max($bh, $v ? 3 : 0), 1) . '" rx="8"/>';
        if ($v > 0) $svg .= '<text class="val" x="' . round($cx, 1) . '" y="' . round($padT + $plotH - $bh - 7, 1) . '">' . $v . '</text>';
        $svg .= '<text class="lbl" x="' . round($cx, 1) . '" y="' . ($h - 10) . '">' . e(date('M', strtotime($ym . '-01'))) . '</text>';
        $i++;
    }
    return $svg . '</svg>';
}
