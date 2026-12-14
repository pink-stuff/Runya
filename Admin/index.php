<?php
require_once __DIR__ . '/includes/bootstrap.php';
$me = require_admin();
$pdo = getDbConnection();
$one = fn(string $sql) => $pdo->query($sql)->fetchColumn();

/* ---- KPIs (revenue = confirmed payments only; see README for definitions) ---- */
$revenue   = (float)$one("SELECT COALESCE(SUM(amount_due),0) FROM registration WHERE status='confirmed'");
$paid      = (int)$one("SELECT COUNT(*) FROM registration WHERE status='confirmed'");
$pending   = (int)$one("SELECT COUNT(*) FROM registration WHERE status='pending' AND (reserved_until IS NULL OR reserved_until >= NOW())");
$cancelled = (int)$one("SELECT COUNT(*) FROM registration WHERE status='cancelled'");
$hosted    = (int)$one("SELECT COUNT(*) FROM marathon WHERE status='published'");   // all published events, past or upcoming
$activeEv  = (int)$one("SELECT COUNT(*) FROM marathon WHERE status='published' AND (date_tba=1 OR event_datetime >= NOW())");
$runners   = (int)$one("SELECT COUNT(DISTINCT user_id) FROM registration WHERE status='confirmed'");
$kits      = (int)$one("SELECT COUNT(*) FROM registration WHERE kit_status='claimed' AND status='confirmed'");   // same source the Organizer kit scanner writes to
$kitPct    = $paid ? round($kits / $paid * 100, 1) : 0;
$totalReg  = $paid + $cancelled;   // pending is not shown

/* ---- registrations per month, last 6 months ---- */
$months = [];
for ($i = 5; $i >= 0; $i--) $months[date('Y-m', strtotime("first day of -$i month"))] = 0;
foreach ($pdo->query("SELECT DATE_FORMAT(created_at,'%Y-%m') ym, COUNT(*) n FROM registration WHERE status<>'cancelled' AND created_at >= DATE_SUB(DATE_FORMAT(NOW(),'%Y-%m-01'), INTERVAL 5 MONTH) GROUP BY ym") as $r)
    if (isset($months[$r['ym']])) $months[$r['ym']] = (int)$r['n'];
$maxM = max(1, max($months));

/* ---- top events, upcoming runs, recent rows ---- */
$top = $pdo->query("SELECT m.marathon_name, m.poster_image, mu.municipality_name AS place, COUNT(r.registration_id) n
    FROM marathon m JOIN barangay b ON b.barangay_id=m.barangay_id JOIN municipality mu ON mu.municipality_id=b.municipality_id
    LEFT JOIN registration r ON r.marathon_id=m.marathon_id AND r.status='confirmed'
    WHERE m.status='published' GROUP BY m.marathon_id ORDER BY n DESC, m.event_datetime LIMIT 3")->fetchAll();
$maxTop = max(1, ...array_map(fn($t) => (int)$t['n'], $top ?: [['n' => 1]]));

$upcoming = $pdo->query("SELECT m.marathon_name, m.poster_image, m.event_datetime, m.date_tba, m.reg_deadline, mu.municipality_name AS place
    FROM marathon m JOIN barangay b ON b.barangay_id=m.barangay_id JOIN municipality mu ON mu.municipality_id=b.municipality_id
    WHERE m.status='published' AND (m.date_tba=1 OR m.event_datetime >= NOW()) ORDER BY m.date_tba, m.event_datetime LIMIT 3")->fetchAll();

$recent = $pdo->query("SELECT r.registration_id, r.order_ref, r.status, r.created_at, u.first_name, u.last_name, m.marathon_name, c.label
    FROM registration r JOIN user u ON u.user_id=r.user_id JOIN marathon m ON m.marathon_id=r.marathon_id JOIN category c ON c.category_id=r.category_id
    ORDER BY r.created_at DESC LIMIT 5")->fetchAll();

$feed = $pdo->query("(SELECT 'reg' k, CONCAT(u.first_name,' ',u.last_name,' registered for ',m.marathon_name) txt, r.created_at ts
      FROM registration r JOIN user u ON u.user_id=r.user_id JOIN marathon m ON m.marathon_id=r.marathon_id)
    UNION ALL (SELECT 'pay', CONCAT('Payment verified for ',r.order_ref), r.paid_at FROM registration r WHERE r.paid_at IS NOT NULL)
    ORDER BY ts DESC LIMIT 4")->fetchAll();


/* donut: conic-gradient from the three statuses */
$pp = $totalReg ? $paid / $totalReg * 100 : 0;
$donut = $totalReg
    ? sprintf('conic-gradient(var(--cyan) 0 %.2f%%, var(--pink) %.2f%% 100%%)', $pp, $pp)
    : 'conic-gradient(var(--line) 0 100%)';

$pageTitle = 'Dashboard';
$welcome = 'Welcome back, ' . $me['first_name'] . '.';
$active = 'dashboard';
require __DIR__ . '/includes/layout.php';
$kpis = [
    ['Total revenue', peso($revenue), 'Confirmed registration payments', 'account_balance_wallet', 'k-cyan'],
    ['Paid registrations', number_format($paid), 'Successfully paid', 'how_to_reg', 'k-green'],
    ['Hosted events', number_format($hosted), 'All published events', 'flag', 'k-violet'],
    ['Total participants', number_format($runners), 'Unique runners with a paid entry', 'person', 'k-blue'],
    ['Kit & bib claimed', number_format($kits), 'Kits handed out at the Organizer desk', 'inventory_2', 'k-pink'],
];
?>
<section class="kpis" aria-label="Key figures">
  <?php foreach ($kpis as [$l, $v, $s, $i, $c]): ?>
    <article class="kpi <?= $c ?>"><div class="kpi-h"><span><?= e($l) ?></span><?= ico($i) ?></div><strong><?= e($v) ?></strong><small><?= e($s) ?></small></article>
  <?php endforeach; ?>
</section>

<div class="grid g2">
  <section class="card">
    <div class="card-h"><h2><?= ico('bar_chart') ?>Registration trends</h2><span class="muted">Last 6 months</span></div>
    <div class="bars" role="img" aria-label="Registrations per month">
      <?php foreach ($months as $ym => $n): ?>
        <div class="bar"><b><?= $n ?></b><i style="height:<?= max(2, round($n / $maxM * 100)) ?>%"></i><span><?= e(date('M', strtotime($ym . '-01'))) ?></span></div>
      <?php endforeach; ?>
    </div>
  </section>
  <section class="card">
    <div class="card-h"><h2><?= ico('emoji_events') ?>Top events by registrations</h2><a href="events.php">View all</a></div>
    <?php if (!$top): ?><p class="muted">No published events yet.</p><?php endif; ?>
    <?php foreach ($top as $t): ?>
      <div class="top-row">
        <span class="thumb"<?= $t['poster_image'] ? ' style="background-image:url(' . e(poster($t['poster_image'])) . ')"' : '' ?>></span>
        <div class="grow"><b><?= e($t['marathon_name']) ?></b><small><?= ico('location_on') ?><?= e($t['place']) ?>, Southern Leyte</small>
          <div class="meter"><i style="width:<?= round($t['n'] / $maxTop * 100) ?>%"></i></div></div>
        <strong class="num"><?= (int)$t['n'] ?></strong>
      </div>
    <?php endforeach; ?>
  </section>
</div>

<div class="grid g3">
  <section class="card">
    <div class="card-h"><h2><?= ico('payments') ?>Registration payment status</h2></div>
    <div class="donut-wrap">
      <div class="donut" style="background:<?= $donut ?>"><div><strong><?= number_format($totalReg) ?></strong><small>Total</small></div></div>
      <ul class="legend">
        <?php foreach ([['Paid', $paid, 'var(--cyan)'], ['Cancelled', $cancelled, 'var(--pink)']] as [$l, $n, $col]): ?>
          <li><i style="background:<?= $col ?>"></i><span><?= $l ?></span><b><?= number_format($n) ?></b><small><?= $totalReg ? round($n / $totalReg * 100, 1) : 0 ?>%</small></li>
        <?php endforeach; ?>
      </ul>
    </div>
  </section>
  <section class="card">
    <div class="card-h"><h2><?= ico('event') ?>Upcoming fun runs</h2><a href="events.php">View all</a></div>
    <?php if (!$upcoming): ?><p class="muted">Nothing scheduled.</p><?php endif; ?>
    <?php foreach ($upcoming as $u):
        $open = !$u['reg_deadline'] || strtotime($u['reg_deadline']) > time(); ?>
      <div class="top-row">
        <span class="thumb"<?= $u['poster_image'] ? ' style="background-image:url(' . e(poster($u['poster_image'])) . ')"' : '' ?>></span>
        <div class="grow"><b><?= e($u['marathon_name']) ?></b>
          <small><?= ico('calendar_month') ?><?= $u['date_tba'] ? 'Date to be announced' : e(date('M j, Y', strtotime($u['event_datetime']))) ?> · <?= e($u['place']) ?></small></div>
        <span class="pill <?= $open ? 'ok' : 'muted-pill' ?>"><?= $open ? 'Registration open' : 'Closed' ?></span>
      </div>
    <?php endforeach; ?>
  </section>
  <section class="card">
    <div class="card-h"><h2><?= ico('bolt') ?>Recent activity</h2></div>
    <?php if (!$feed): ?><p class="muted">No activity yet.</p><?php endif; ?>
    <ul class="feed">
      <?php foreach ($feed as $f): ?>
        <li><span class="dot <?= $f['k'] === 'pay' ? 'ok' : 'warn' ?>"><?= ico($f['k'] === 'pay' ? 'check' : 'person_add') ?></span><p><?= e($f['txt']) ?></p><small><?= e(time_ago($f['ts'])) ?></small></li>
      <?php endforeach; ?>
    </ul>
  </section>
</div>

<section class="card">
  <div class="card-h"><h2><?= ico('groups') ?>Recent registrations</h2><a href="registrations.php">View all</a></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Order</th><th>Participant</th><th>Event</th><th>Category</th><th>Payment</th><th>Date</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $r): ?>
      <tr><td><?= e($r['order_ref']) ?></td><td><?= e($r['first_name'] . ' ' . $r['last_name']) ?></td><td><?= e($r['marathon_name']) ?></td><td><?= e($r['label']) ?></td>
          <td><span class="pill <?= chip_for($r['status']) ?>"><?= e(label_for($r['status'])) ?></span></td><td><?= e(date('M j, Y', strtotime($r['created_at']))) ?></td></tr>
    <?php endforeach; if (!$recent): ?><tr><td colspan="6" class="muted">No registrations yet.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>

<section class="summary" aria-label="Quick summary">
  <div><b><?= $activeEv ?></b><span>Active events</span></div>
  <div><b><?= number_format($paid) ?></b><span>Registrations</span></div>
  <div><b><?= peso($revenue) ?></b><span>Total revenue</span></div>
  <div><b><?= number_format($kits) ?></b><span>Kits claimed</span></div>
</section>
<?php require __DIR__ . '/includes/layout_end.php';