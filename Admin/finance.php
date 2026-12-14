<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_admin();
$pdo = getDbConnection();

/* Payment of a registration: its latest payment row, falling back to the registration's own status. */
const A_PAY_SQL = "COALESCE(p.status, CASE r.status WHEN 'confirmed' THEN 'paid' WHEN 'pending' THEN 'pending' ELSE 'failed' END)";
const A_FROM = ' FROM registration r
    JOIN marathon m ON m.marathon_id = r.marathon_id
    JOIN user u ON u.user_id = r.user_id
    JOIN category c ON c.category_id = r.category_id
    LEFT JOIN payment p ON p.payment_id = (SELECT MAX(p2.payment_id) FROM payment p2 WHERE p2.registration_id = r.registration_id) ';

function a_qs(array $change = []): string
{
    $q = array_merge($_GET, $change);
    foreach ($q as $k => $v) if ($v === '' || $v === null) unset($q[$k]);
    return $q ? '?' . http_build_query($q) : '?';
}
function a_day(string $s): bool { return (bool)preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]); }

/* ---------- filters (same as the Organizer's Registration fees page, across every event) ---------- */
$event = (int)($_GET['event'] ?? 0);
$cat   = (int)($_GET['cat'] ?? 0);
$pay   = in_array($_GET['pay'] ?? '', ['paid', 'refunded'], true) ? $_GET['pay'] : '';
$from  = a_day((string)($_GET['from'] ?? '')) ? $_GET['from'] : '';
$to    = a_day((string)($_GET['to'] ?? '')) ? $_GET['to'] : '';
$q     = trim((string)($_GET['q'] ?? ''));

$w = ['(r.status <> "cancelled" OR p.payment_id IS NOT NULL)']; $args = [];
if ($event) { $w[] = 'r.marathon_id = ?'; $args[] = $event; }
if ($cat)   { $w[] = 'r.category_id = ?'; $args[] = $cat; }
if ($pay)   { $w[] = A_PAY_SQL . ' = ?'; $args[] = $pay; }
if ($from)  { $w[] = 'DATE(COALESCE(p.paid_at, r.created_at)) >= ?'; $args[] = $from; }
if ($to)    { $w[] = 'DATE(COALESCE(p.paid_at, r.created_at)) <= ?'; $args[] = $to; }
if ($q !== '') {
    $w[] = '(CONCAT(u.first_name, " ", u.last_name) LIKE ? OR u.email LIKE ? OR r.order_ref LIKE ? OR p.reference_no LIKE ? OR r.payment_ref LIKE ?)';
    array_push($args, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%");
}
$where = 'WHERE ' . implode(' AND ', $w);

/* ---------- cards (follow the same filters as the records list) ---------- */
$ft = $pdo->prepare('SELECT
        COALESCE(SUM(CASE WHEN ps IN ("paid","refunded") THEN amt END), 0) AS gross,
        COALESCE(SUM(refunded), 0)                                         AS refunds,
        COALESCE(SUM(CASE WHEN ps = "paid" THEN 1 END), 0)                 AS paid_n
    FROM (SELECT ' . A_PAY_SQL . ' AS ps, COALESCE(p.amount, r.amount_due) AS amt, COALESCE(p.refunded_amount, 0) AS refunded' . A_FROM . "$where) t");
$ft->execute($args);
$fin = $ft->fetch();
$fin['net'] = $fin['gross'] - $fin['refunds'];

$COLS = 'r.registration_id, r.order_ref, r.bib_number, r.status, r.amount_due, r.created_at, r.paid_at, r.payment_method, r.payment_ref,
    u.first_name, u.last_name, m.marathon_name, c.label AS cat,
    p.amount AS paid_amount, p.refunded_amount, p.method AS pay_method, p.reference_no, p.paid_at AS pay_date, ' . A_PAY_SQL . ' AS pay_status';
$ORDER = 'ORDER BY COALESCE(p.paid_at, r.created_at) DESC';

/* ---------- CSV export ---------- */
if (isset($_GET['export'])) {
    $st = $pdo->prepare("SELECT $COLS" . A_FROM . "$where $ORDER");
    $st->execute($args);
    audit('export.fees', 'finance', 'Exported registration fee records (CSV)');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="registration-fees-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Registration ID', 'Bib number', 'Participant', 'Event', 'Category', 'Fee', 'Amount paid', 'Refunded', 'Method', 'Reference', 'Payment date', 'Status']);
    foreach ($st as $r) {
        $recv = in_array($r['pay_status'], ['paid', 'refunded'], true) ? ($r['paid_amount'] ?? $r['amount_due']) : 0;
        $row = [$r['order_ref'], $r['bib_number'] ?? '', $r['first_name'] . ' ' . $r['last_name'], $r['marathon_name'], $r['cat'], $r['amount_due'], $recv, $r['refunded_amount'] ?? 0,
            $r['pay_method'] ?: $r['payment_method'], $r['reference_no'] ?: $r['payment_ref'], $r['pay_date'] ?: $r['paid_at'], ucfirst($r['pay_status'])];
        foreach ($row as &$cell) if (is_string($cell) && $cell !== '' && strpos("=+-@\t\r", $cell[0]) !== false) $cell = "'" . $cell;   // no spreadsheet formula injection
        unset($cell);
        fputcsv($out, $row);
    }
    exit;
}

/* ---------- revenue per event (follows the filters) ---------- */
$pe = $pdo->prepare('SELECT m.marathon_id, m.marathon_name, COUNT(*) AS regs,
        SUM(CASE WHEN ' . A_PAY_SQL . ' = "paid" THEN 1 ELSE 0 END) AS paid_n,
        SUM(CASE WHEN ' . A_PAY_SQL . ' IN ("paid","refunded") THEN COALESCE(p.amount, r.amount_due) ELSE 0 END) AS gross,
        SUM(COALESCE(p.refunded_amount, 0)) AS refunds' . A_FROM . "$where GROUP BY m.marathon_id, m.marathon_name ORDER BY gross DESC");
$pe->execute($args);
$perEvent = $pe->fetchAll();

/* ---------- records (paged) ---------- */
$cnt = $pdo->prepare('SELECT COUNT(*)' . A_FROM . $where);
$cnt->execute($args);
$total = (int)$cnt->fetchColumn();
$per = 25;
$pages = max(1, (int)ceil($total / $per));
$pg = min(max(1, (int)($_GET['p'] ?? 1)), $pages);
$off = ($pg - 1) * $per;
$st = $pdo->prepare("SELECT $COLS" . A_FROM . "$where $ORDER LIMIT $per OFFSET $off");
$st->execute($args);
$rows = $st->fetchAll();

$events = $pdo->query('SELECT marathon_id, marathon_name FROM marathon ORDER BY event_datetime DESC')->fetchAll();
$cats = $pdo->prepare('SELECT c.category_id, c.label, m.marathon_name FROM category c JOIN marathon m ON m.marathon_id = c.marathon_id' . ($event ? ' WHERE c.marathon_id = ?' : '') . ' ORDER BY m.event_datetime DESC, c.distance_km');
$cats->execute($event ? [$event] : []);
$cats = $cats->fetchAll();
$filtered = array_filter(['event', 'cat', 'pay', 'q', 'from', 'to'], fn($k) => ($_GET[$k] ?? '') !== '');

function a_pay_pill(string $s): string
{
    $cls = ['paid' => 'ok', 'refunded' => 'violet'][$s] ?? '';
    return $cls ? '<span class="pill ' . $cls . '">' . e(ucfirst($s)) . '</span>' : '<span class="reg-sub">—</span>';
}

$pageTitle = 'Financial Management'; $active = 'finance'; $welcome = 'Fees and payment records across all events.';
require __DIR__ . '/includes/layout.php';
$n = (int)$fin['paid_n'];
?>
<style>
  .pill.violet { background: #ece4fb; color: #5b2fb3; }
  .reg-sub { display: block; font-size: 12.5px; color: var(--muted); margin-top: .1rem; }
  .reg-name { display: block; font-weight: 600; }
  .reg-filters select { max-width: 100%; }
  .reg-filters .export { margin-left: auto; background: var(--cyan); color: #fff; box-shadow: 0 8px 24px -4px rgba(44,174,226,.45); }
  .reg-filters .export:hover { background: var(--cyan-deep); }
  .reg-filters label { display: flex; align-items: center; gap: .4rem; font-size: 12.5px; color: var(--muted); font-weight: 600; }
  .reg-filters input[type=date] { flex: 0 0 auto; }
  .r { text-align: right; } .nw { white-space: nowrap; }
  .fin-gap { margin: 1.1rem 0; }
  .reg-filters { margin-top: 1.1rem; }
  .reg-pager { display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; padding: .9rem 1.15rem; border-top: 1px solid var(--line); color: var(--muted); font-size: 14px; }
  .reg-pager nav { display: flex; gap: .3rem; }
  .reg-pager a, .reg-pager span.cur { min-width: 34px; text-align: center; padding: .35rem .6rem; border-radius: 999px; font: 700 13px var(--font-display); text-decoration: none; color: var(--navy); }
  .reg-pager a:hover { background: var(--surface-2); }
  .reg-pager span.cur { background: var(--pink); color: #fff; }
</style>
<section class="kpis" style="grid-template-columns:repeat(3,minmax(0,1fr))" aria-label="Financial summary">
  <article class="kpi k-green"><div class="kpi-h"><span>Paid / collected</span><?= ico('check_circle') ?></div><strong><?= e(peso($fin['gross'])) ?></strong><small><?= $n ?> confirmed payment<?= $n === 1 ? '' : 's' ?></small></article>
  <article class="kpi k-cyan"><div class="kpi-h"><span>Refunded</span><?= ico('undo') ?></div><strong><?= e(peso($fin['refunds'])) ?></strong><small>Recorded by Admin</small></article>
  <article class="kpi k-pink"><div class="kpi-h"><span>Net event revenue</span><?= ico('savings') ?></div><strong><?= e(peso($fin['net'])) ?></strong><small>Collected minus refunds</small></article>
</section>


<form class="filters card reg-filters" method="get" id="feeFilters">
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search participant, registration ID or payment reference" aria-label="Search" autocomplete="off">
  <select name="event" data-auto aria-label="Event"><option value="">All events</option>
    <?php foreach ($events as $ev): ?><option value="<?= (int)$ev['marathon_id'] ?>"<?= $event == $ev['marathon_id'] ? ' selected' : '' ?>><?= e($ev['marathon_name']) ?></option><?php endforeach; ?></select>
  <select name="cat" data-auto aria-label="Category"><option value="">All categories</option>
    <?php foreach ($cats as $c): ?><option value="<?= (int)$c['category_id'] ?>"<?= $cat === (int)$c['category_id'] ? ' selected' : '' ?>><?= e(($event ? '' : $c['marathon_name'] . ' · ') . $c['label']) ?></option><?php endforeach; ?></select>
  <select name="pay" data-auto aria-label="Payment status"><option value="">Any status</option>
    <?php foreach (['paid' => 'Paid', 'refunded' => 'Refunded'] as $k => $l): ?><option value="<?= $k ?>"<?= $pay === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
  <label>From <input type="date" name="from" value="<?= e($from) ?>"></label>
  <label>To <input type="date" name="to" value="<?= e($to) ?>"></label>
  <?php if ($filtered): ?><a class="btn sm ghost" href="finance.php">Clear</a><?php endif; ?>
  <button type="submit" hidden aria-hidden="true" tabindex="-1"></button>
  <a class="btn export" href="<?= e(a_qs(['export' => 1, 'p' => null])) ?>"><?= ico('download') ?> Export CSV</a>
</form>

<section class="card fin-gap">
  <div class="card-h"><h2><?= ico('emoji_events') ?>Revenue by event</h2></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Event</th><th class="r">Paid entries</th><th class="r">Gross collected</th><th class="r">Refunds</th><th class="r">Net</th></tr></thead>
    <tbody>
    <?php foreach ($perEvent as $b): ?>
      <tr><td><a class="reg-name" style="text-decoration:none;color:inherit" href="<?= e(a_qs(['event' => (int)$b['marathon_id'], 'cat' => null, 'p' => null])) ?>"><?= e($b['marathon_name']) ?></a><span class="reg-sub"><?= number_format($b['regs']) ?> registration<?= (int)$b['regs'] === 1 ? '' : 's' ?></span></td>
        <td class="r"><?= (int)$b['paid_n'] ?></td><td class="r nw"><?= e(peso($b['gross'])) ?></td><td class="r nw"><?= e(peso($b['refunds'])) ?></td><td class="r nw"><b><?= e(peso($b['gross'] - $b['refunds'])) ?></b></td></tr>
    <?php endforeach; if (!$perEvent): ?><tr><td colspan="5" class="muted">No fee records match these filters.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>

<section class="card">
  <div class="card-h"><h2><?= ico('receipt_long') ?>Registration fee records</h2><span class="muted"><?= number_format($total) ?> total</span></div>
  <?php if (!$rows): ?>
    <p class="muted" style="padding:1.5rem"><?= $filtered ? 'No records match these filters. Try removing a filter.' : 'Payment records appear as runners register and pay.' ?></p>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Participant</th><th>Event · Category</th><th class="r">Fee</th><th class="r">Amount paid</th><th>Method · Reference</th><th>Payment date</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
        $recv = in_array($r['pay_status'], ['paid', 'refunded'], true) ? (float)($r['paid_amount'] ?? $r['amount_due']) : 0;
        $when = $r['pay_date'] ?: $r['paid_at']; ?>
      <tr>
        <td><span class="reg-name"><?= e($r['first_name'] . ' ' . $r['last_name']) ?></span><span class="reg-sub"><?= e($r['order_ref']) ?></span></td>
        <td><?= e($r['marathon_name']) ?><span class="reg-sub"><?= e($r['cat']) ?></span></td>
        <td class="r nw"><?= e(peso($r['amount_due'])) ?></td>
        <td class="r nw"><?= $recv ? e(peso($recv)) : '—' ?><?php if ((float)$r['refunded_amount'] > 0): ?><span class="reg-sub">−<?= e(peso($r['refunded_amount'])) ?> refunded</span><?php endif; ?></td>
        <td class="nw"><?= e(strtoupper($r['pay_method'] ?: ($r['payment_method'] ?: '—'))) ?><span class="reg-sub"><?= e($r['reference_no'] ?: ($r['payment_ref'] ?: 'No reference')) ?></span></td>
        <td class="nw"><?= $when ? e(date('M j, Y', strtotime($when))) . '<span class="reg-sub">' . e(date('g:i A', strtotime($when))) . '</span>' : '—' ?></td>
        <td><?= a_pay_pill($r['pay_status']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <div class="reg-pager"><span>Showing <?= number_format($off + 1) ?>–<?= number_format(min($off + $per, $total)) ?> of <?= number_format($total) ?></span>
    <?php if ($pages > 1): ?><nav aria-label="Pages">
      <?php $prev = 0; foreach (array_unique(array_filter([1, $pg - 1, $pg, $pg + 1, $pages], fn($x) => $x >= 1 && $x <= $pages)) as $x):
          if ($prev && $x - $prev > 1) echo '<span class="cur" style="background:none;color:#94a3b8">…</span>';
          echo $x === $pg ? '<span class="cur" aria-current="page">' . $x . '</span>' : '<a href="' . e(a_qs(['p' => $x])) . '">' . $x . '</a>';
          $prev = $x; endforeach; ?>
    </nav><?php endif; ?></div>
  <?php endif; ?>
</section>
<p class="muted">Platform fees and organizer payouts aren't tracked yet.</p>
<script>
(function () {
  var f = document.getElementById('feeFilters'), q = f.elements['q'], t;
  f.querySelectorAll('select[data-auto]').forEach(function (s) {
    s.addEventListener('change', function () {
      if (s.name === 'event') { var c = f.elements['cat']; if (c) c.value = ''; }   // categories belong to one event
      f.submit();
    });
  });
  f.querySelectorAll('input[type="date"]').forEach(function (d) { d.addEventListener('change', function () { f.submit(); }); });
  q.addEventListener('input', function () { clearTimeout(t); t = setTimeout(function () { f.submit(); }, 450); });
  if (q.value) { q.focus(); q.setSelectionRange(q.value.length, q.value.length); }
})();
</script>
<?php require __DIR__ . '/includes/layout_end.php';