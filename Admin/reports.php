<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_admin();
$pdo = getDbConnection();

$event = (int)($_GET['event'] ?? 0);
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : '';
$to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : '';
$where = ['1=1']; $args = [];
if ($event) { $where[] = 'r.marathon_id = ?'; $args[] = $event; }
if ($from)  { $where[] = 'r.created_at >= ?'; $args[] = $from . ' 00:00:00'; }
if ($to)    { $where[] = 'r.created_at <= ?'; $args[] = $to . ' 23:59:59'; }
$W = implode(' AND ', $where);
$run = function (string $sql) use ($pdo, $args) { $s = $pdo->prepare($sql); $s->execute($args); return $s; };

/* ---- CSV export: registration report ---- */
if (isset($_GET['export'])) {
    $s = $run("SELECT r.order_ref, u.first_name, u.last_name, u.email, COALESCE(NULLIF(u.gender,''),'Not given'), m.marathon_name, c.label, r.bib_number, r.status, r.amount_due, r.payment_ref, r.created_at, r.paid_at, sr.rating
      FROM registration r JOIN user u ON u.user_id=r.user_id JOIN marathon m ON m.marathon_id=r.marathon_id JOIN category c ON c.category_id=r.category_id LEFT JOIN system_rating sr ON sr.user_id=u.user_id WHERE $W ORDER BY r.created_at DESC");
    audit('report_export', 'reports', 'Exported registration report (CSV)');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="runya-registrations-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Order', 'First name', 'Last name', 'Email', 'Gender', 'Event', 'Category', 'Bib', 'Status', 'Amount', 'GCash ref', 'Registered', 'Paid', 'Platform rating']);
    while ($row = $s->fetch(PDO::FETCH_NUM)) {
        // stop spreadsheet formula injection from user-entered text
        fputcsv($out, array_map(fn($v) => is_string($v) && $v !== '' && strpbrk($v[0], '=+-@') ? "'" . $v : $v, $row));
    }
    exit;
}

$t = $run("SELECT COUNT(*) n, SUM(r.status='confirmed') paid, SUM(r.status='pending') pend, SUM(r.status='cancelled') canc,
    COALESCE(SUM(CASE WHEN r.status='confirmed' THEN r.amount_due END),0) rev FROM registration r WHERE $W")->fetch();
$byEvent = $run("SELECT m.marathon_name, COUNT(*) n, SUM(r.status='confirmed') paid, SUM(r.status='pending') pend, SUM(r.status='cancelled') canc,
    COALESCE(SUM(CASE WHEN r.status='confirmed' THEN r.amount_due END),0) rev, SUM(r.status='confirmed' AND r.kit_status='claimed') kits
  FROM registration r JOIN marathon m ON m.marathon_id=r.marathon_id
  WHERE $W GROUP BY m.marathon_id, m.marathon_name ORDER BY rev DESC")->fetchAll();
$byCat = $run("SELECT m.marathon_name, c.label, SUM(r.status='confirmed') paid, COALESCE(SUM(CASE WHEN r.status='confirmed' THEN r.amount_due END),0) rev
  FROM registration r JOIN marathon m ON m.marathon_id=r.marathon_id JOIN category c ON c.category_id=r.category_id
  WHERE $W GROUP BY c.category_id, c.label, m.marathon_id, m.marathon_name ORDER BY m.marathon_name, c.label")->fetchAll();
$gender = $run("SELECT COALESCE(NULLIF(u.gender,''),'Not given') g, COUNT(DISTINCT u.user_id) n FROM registration r JOIN user u ON u.user_id=r.user_id
  WHERE $W AND r.status='confirmed' GROUP BY COALESCE(NULLIF(u.gender,''),'Not given') ORDER BY n DESC")->fetchAll();
$reviews = $pdo->query("SELECT m.marathon_name, ROUND(AVG(v.rating),1) avg_r, COUNT(*) n FROM marathon_review v JOIN marathon m ON m.marathon_id=v.marathon_id GROUP BY m.marathon_id, m.marathon_name ORDER BY avg_r DESC")->fetchAll();
$sys = null; try { $sys = $pdo->query('SELECT ROUND(AVG(rating),1) a, COUNT(*) n FROM system_rating')->fetch(); } catch (Throwable $e) {}
$events = $pdo->query('SELECT marathon_id, marathon_name FROM marathon ORDER BY event_datetime DESC')->fetchAll();
$qs = http_build_query(array_filter(['event' => $event, 'from' => $from, 'to' => $to]));

$pageTitle = 'Reports & Analytics'; $active = 'reports'; $welcome = 'Filter, compare, export or print.';
require __DIR__ . '/includes/layout.php'; ?>
<form class="filters card" method="get">
  <select name="event" aria-label="Event"><option value="">All events</option>
    <?php foreach ($events as $ev): ?><option value="<?= $ev['marathon_id'] ?>"<?= $event == $ev['marathon_id'] ? ' selected' : '' ?>><?= e($ev['marathon_name']) ?></option><?php endforeach; ?></select>
  <input type="date" name="from" value="<?= e($from) ?>" aria-label="From date"><input type="date" name="to" value="<?= e($to) ?>" aria-label="To date">
  <span class="no-print" style="margin-left:auto;display:flex;gap:.5rem">
    <a class="btn sm ghost" href="reports.php?<?= e($qs . ($qs ? '&' : '')) ?>export=1">Export CSV</a>
    <button class="btn sm ghost" type="button" onclick="window.print()">Print</button></span>
</form>
<script>
(function () {
  var f = document.querySelector('form.filters');
  if (!f) return;
  var ev = f.elements['event'], from = f.elements['from'], to = f.elements['to'];
  // Event dropdown: apply immediately
  ev.addEventListener('change', function () { f.submit(); });
  // Dates: apply once both are picked (or both cleared)
  function dateChanged() {
    if ((from.value && to.value) || (!from.value && !to.value)) f.submit();
  }
  from.addEventListener('change', dateChanged);
  to.addEventListener('change', dateChanged);
})();
</script>
<section class="kpis">
  <?php foreach ([['Registrations', (int)$t['n'], 'groups', 'k-blue'], ['Paid', (int)$t['paid'], 'how_to_reg', 'k-green'], ['Cancelled', (int)$t['canc'], 'cancel', 'k-pink'], ['Collected revenue', peso($t['rev']), 'account_balance_wallet', 'k-cyan']] as [$l, $v, $i, $c]): ?>
    <article class="kpi <?= $c ?>"><div class="kpi-h"><span><?= e($l) ?></span><?= ico($i) ?></div><strong><?= e($v) ?></strong></article><?php endforeach; ?>
</section>
<section class="card">
  <div class="card-h"><h2><?= ico('emoji_events') ?>Event performance</h2></div>
  <div class="table-wrap"><table><thead><tr><th>Event</th><th>Entries</th><th>Paid</th><th>Cancelled</th><th>Collected</th><th>Kits claimed</th></tr></thead><tbody>
    <?php foreach ($byEvent as $b): ?><tr><td><?= e($b['marathon_name']) ?></td><td><?= (int)$b['n'] ?></td><td><?= (int)$b['paid'] ?></td><td><?= (int)$b['canc'] ?></td><td><?= peso($b['rev']) ?></td><td><?= (int)$b['kits'] ?></td></tr>
    <?php endforeach; if (!$byEvent): ?><tr><td colspan="7" class="muted">No registrations in this range.</td></tr><?php endif; ?></tbody></table></div>
</section>
<div class="grid g2">
  <section class="card">
    <div class="card-h"><h2><?= ico('sports_score') ?>By race category</h2></div>
    <div class="table-wrap"><table><thead><tr><th>Event</th><th>Category</th><th>Paid</th><th>Collected</th></tr></thead><tbody>
      <?php foreach ($byCat as $c): ?><tr><td><?= e($c['marathon_name']) ?></td><td><?= e($c['label']) ?></td><td><?= (int)$c['paid'] ?></td><td><?= peso($c['rev']) ?></td></tr>
      <?php endforeach; if (!$byCat): ?><tr><td colspan="4" class="muted">No data.</td></tr><?php endif; ?></tbody></table></div>
  </section>
  <section class="card">
    <div class="card-h"><h2><?= ico('diversity_3') ?>Paid runners by gender</h2></div>
    <?php $gt = max(1, array_sum(array_column($gender, 'n'))); foreach ($gender as $g): ?>
      <div class="top-row"><div class="grow"><b><?= e(ucfirst($g['g'])) ?></b><div class="meter"><i style="width:<?= round($g['n'] / $gt * 100) ?>%"></i></div></div><strong class="num"><?= (int)$g['n'] ?></strong></div>
    <?php endforeach; if (!$gender): ?><p class="muted">No paid runners in this range.</p><?php endif; ?>
    <div class="card-h" style="margin-top:1.2rem"><h2><?= ico('star') ?>Runner satisfaction</h2></div>
    <?php if ($sys && $sys['n']): ?><p><span class="stars">★</span> <b><?= e($sys['a']) ?></b> / 5 platform rating from <?= (int)$sys['n'] ?> runner<?= $sys['n'] == 1 ? '' : 's' ?></p><?php endif; ?>
    <?php foreach ($reviews as $v): ?><p class="muted"><?= e($v['marathon_name']) ?>: <b><?= e($v['avg_r']) ?></b> / 5 (<?= (int)$v['n'] ?> review<?= $v['n'] == 1 ? '' : 's' ?>)</p><?php endforeach; ?>
    <?php if (!$reviews && !($sys && $sys['n'])): ?><p class="muted">No ratings yet.</p><?php endif; ?>
  </section>
</div>
<p class="muted">Attendance, check-in and race-results reports need data the Runner portal doesn't record yet. Kit claims come from the Organizer's kit scanner.</p>
<?php require __DIR__ . '/includes/layout_end.php';