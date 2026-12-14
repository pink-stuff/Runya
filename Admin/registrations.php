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

function a_kit_status(array $r): string
{
    if (($r['status'] ?? '') !== 'confirmed') return 'not_eligible';
    return $r['kit_status'] === 'claimed' ? 'claimed' : 'unclaimed';
}
function a_age(?string $birth): ?int
{
    if (!$birth) return null;
    try { return (int)(new DateTime($birth))->diff(new DateTime())->y; } catch (Throwable $e) { return null; }
}
function a_qs(array $change = []): string
{
    $q = array_merge($_GET, $change);
    foreach ($q as $k => $v) if ($v === '' || $v === null) unset($q[$k]);
    return $q ? '?' . http_build_query($q) : '?';
}

/* ---------- filters (same as the Organizer's Registrations page, across every event) ---------- */
$event = (int)($_GET['event'] ?? 0);
$cat   = (int)($_GET['cat'] ?? 0);
$pay   = in_array($_GET['pay'] ?? '', ['paid', 'refunded'], true) ? $_GET['pay'] : '';
$status = in_array($_GET['status'] ?? '', ['confirmed', 'cancelled'], true) ? $_GET['status'] : '';
$kit   = in_array($_GET['kit'] ?? '', ['claimed', 'unclaimed'], true) ? $_GET['kit'] : '';
$q     = trim((string)($_GET['q'] ?? ''));

$w = ['1=1']; $args = [];
if ($event) { $w[] = 'r.marathon_id = ?'; $args[] = $event; }
if ($cat)   { $w[] = 'r.category_id = ?'; $args[] = $cat; }
if ($pay)   { $w[] = A_PAY_SQL . ' = ?'; $args[] = $pay; }
if ($status) { $w[] = 'r.status = ?'; $args[] = $status; }
if ($kit === 'claimed')        $w[] = 'r.status = "confirmed" AND r.kit_status = "claimed"';
elseif ($kit === 'unclaimed')  $w[] = 'r.status = "confirmed" AND r.kit_status = "unclaimed"';
elseif ($kit === 'not_eligible') $w[] = 'r.status <> "confirmed"';
if ($q !== '') {
    $w[] = '(CONCAT(u.first_name, " ", u.last_name) LIKE ? OR u.email LIKE ? OR r.order_ref LIKE ? OR r.payment_ref LIKE ? OR r.bib_number LIKE ?)';
    array_push($args, "%$q%", "%$q%", "%$q%", "%$q%", "$q%");
}
$where = 'WHERE ' . implode(' AND ', $w);

$COLS = 'r.registration_id, r.order_ref, r.marathon_id, r.bib_number, r.status, r.amount_due, r.created_at, r.paid_at, r.kit_status, r.kit_claimed_at, r.kit_method,
    r.singlet_size, r.shirt_size, r.address, r.emergency_name, r.emergency_phone, r.payment_method, r.payment_ref,
    u.first_name, u.last_name, u.email, u.contact_number, u.gender, u.birth_date, m.marathon_name, c.label AS cat,
    p.method AS pay_method, p.reference_no, p.paid_at AS pay_date, ' . A_PAY_SQL . ' AS pay_status';

/* ---------- CSV export ---------- */
if (isset($_GET['export'])) {
    $st = $pdo->prepare("SELECT $COLS" . A_FROM . "$where ORDER BY r.created_at DESC");
    $st->execute($args);
    audit('export.registrations', 'registrations', 'Exported registration list (CSV)');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="registrations-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Registration ID', 'Bib', 'Participant', 'Email', 'Contact', 'Emergency Contact', 'Emergency Phone Number', 'Event', 'Category', 'Fee', 'Payment', 'Registration', 'Kit', 'Registered at']);
    foreach ($st as $r) {
        $row = [$r['order_ref'], $r['bib_number'], $r['first_name'] . ' ' . $r['last_name'], $r['email'], $r['contact_number'], $r['emergency_name'] ?? '', $r['emergency_phone'] ?? '',
            $r['marathon_name'], $r['cat'], $r['amount_due'], ucfirst($r['pay_status']), ucfirst($r['status']), ucfirst(a_kit_status($r)), $r['created_at']];
        foreach ($row as &$cell) if (is_string($cell) && $cell !== '' && strpos("=+-@\t\r", $cell[0]) !== false) $cell = "'" . $cell;   // no spreadsheet formula injection
        unset($cell);
        fputcsv($out, $row);
    }
    exit;
}

/* ---------- paging ---------- */
$cnt = $pdo->prepare('SELECT COUNT(*)' . A_FROM . $where);
$cnt->execute($args);
$total = (int)$cnt->fetchColumn();
$per = 25;
$pages = max(1, (int)ceil($total / $per));
$p = min(max(1, (int)($_GET['p'] ?? 1)), $pages);
$off = ($p - 1) * $per;
$st = $pdo->prepare("SELECT $COLS" . A_FROM . "$where ORDER BY r.created_at DESC LIMIT $per OFFSET $off");
$st->execute($args);
$rows = $st->fetchAll();

$events = $pdo->query('SELECT marathon_id, marathon_name FROM marathon ORDER BY event_datetime DESC')->fetchAll();
$cats = $pdo->prepare('SELECT c.category_id, c.label, m.marathon_name FROM category c JOIN marathon m ON m.marathon_id = c.marathon_id' . ($event ? ' WHERE c.marathon_id = ?' : '') . ' ORDER BY m.event_datetime DESC, c.distance_km');
$cats->execute($event ? [$event] : []);
$cats = $cats->fetchAll();
$filtered = array_filter(['event', 'cat', 'pay', 'status', 'kit', 'q'], fn($k) => ($_GET[$k] ?? '') !== '');

function a_pay_pill(string $s): string
{
    $cls = ['paid' => 'ok', 'pending' => 'warn', 'failed' => 'bad', 'refunded' => 'violet'][$s] ?? 'muted-pill';
    return '<span class="pill ' . $cls . '">' . e(ucfirst($s)) . '</span>';
}
function a_kit_pill(string $s): string
{
    return ['claimed' => '<span class="pill ok">Claimed</span>', 'unclaimed' => '<span class="pill warn">Unclaimed</span>'][$s] ?? '<span class="pill muted-pill">Not eligible</span>';
}

$pageTitle = 'Registrations'; $active = 'registrations'; $welcome = 'Every registration across all events, with its payment, kit and bib status.';
require __DIR__ . '/includes/layout.php';
?>
<style>
  .pill.violet { background: #ece4fb; color: #5b2fb3; }
  .reg-sub { display: block; font-size: 12.5px; color: var(--muted); margin-top: .1rem; }
  .reg-name { display: block; font-weight: 600; }
  .reg-filters select { max-width: 100%; }
  .reg-filters .export { margin-left: auto; }
  .r { text-align: right; } .nw { white-space: nowrap; }
  .eye { width: 34px; height: 34px; display: inline-grid; place-items: center; border-radius: 50%; border: 1px solid var(--line); background: var(--white); color: var(--navy); cursor: pointer; }
  .eye:hover { background: var(--surface-2); }
  .reg-pager { display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; padding: .9rem 1.15rem; border-top: 1px solid var(--line); color: var(--muted); font-size: 14px; }
  .reg-pager nav { display: flex; gap: .3rem; }
  .reg-pager a, .reg-pager span.cur { min-width: 34px; text-align: center; padding: .35rem .6rem; border-radius: 999px; font: 700 13px var(--font-display); text-decoration: none; color: var(--navy); }
  .reg-pager a:hover { background: var(--surface-2); }
  .reg-pager span.cur { background: var(--pink); color: #fff; }
  dialog.reg-modal { border: 0; border-radius: 20px; padding: 0; width: min(560px, 94vw); box-shadow: 0 30px 80px -20px rgba(22, 25, 56, .45); }
  dialog.reg-modal::backdrop { background: rgba(22, 25, 56, .45); }
  dialog.reg-modal .m-body { padding: 1.4rem 1.5rem 1.6rem; }
  dialog.reg-modal h2 { margin: 0; font-size: 1.25rem; }
  dialog.reg-modal dl { display: grid; grid-template-columns: 9.5rem 1fr; gap: .45rem 1rem; margin: 1rem 0 0; font-size: 14px; }
  dialog.reg-modal dt { color: var(--muted); } dialog.reg-modal dd { margin: 0; font-weight: 600; word-break: break-word; }
</style>
<form class="filters card reg-filters" method="get" id="regFilters">
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="Type name, bib no. or registration ID" aria-label="Search runner" autocomplete="off">
  <select name="event" data-auto aria-label="Event"><option value="">All events</option>
    <?php foreach ($events as $ev): ?><option value="<?= (int)$ev['marathon_id'] ?>"<?= $event == $ev['marathon_id'] ? ' selected' : '' ?>><?= e($ev['marathon_name']) ?></option><?php endforeach; ?></select>
  <select name="cat" data-auto aria-label="Race category"><option value="">All categories</option>
    <?php foreach ($cats as $c): ?><option value="<?= (int)$c['category_id'] ?>"<?= $cat === (int)$c['category_id'] ? ' selected' : '' ?>><?= e(($event ? '' : $c['marathon_name'] . ' · ') . $c['label']) ?></option><?php endforeach; ?></select>
  <select name="pay" data-auto aria-label="Payment status"><option value="">Any payment</option>
    <?php foreach (['paid' => 'Paid', 'refunded' => 'Refunded'] as $k => $l): ?><option value="<?= $k ?>"<?= $pay === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
  <select name="status" data-auto aria-label="Registration status"><option value="">Any registration</option>
    <?php foreach (['confirmed', 'cancelled'] as $s): ?><option value="<?= $s ?>"<?= $status === $s ? ' selected' : '' ?>><?= ucfirst($s) ?></option><?php endforeach; ?></select>
  <select name="kit" data-auto aria-label="Kit status"><option value="">Any kit status</option>
    <?php foreach (['claimed' => 'Claimed', 'unclaimed' => 'Unclaimed'] as $k => $l): ?><option value="<?= $k ?>"<?= $kit === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
  <button type="submit" hidden aria-hidden="true" tabindex="-1"></button>
  <a class="btn sm export" href="<?= e(a_qs(['export' => 1, 'p' => null])) ?>"><?= ico('download') ?> Export CSV</a>
</form>

<section class="card">
  <div class="card-h"><h2><?= ico('groups') ?>Registrations</h2><span class="muted"><?= number_format($total) ?> total</span></div>
  <?php if (!$rows): ?>
    <p class="muted" style="padding:1.5rem"><?= $filtered ? 'No registrations match these filters. Try removing a filter.' : 'No registrations yet.' ?></p>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Registration</th><th>Participant</th><th>Event · Category</th><th class="r">Fee</th><th>Payment</th><th>Kit</th><th>Registered</th><th class="r"></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
        $age = a_age($r['birth_date']);
        $d = [
            'ref' => $r['order_ref'], 'bib' => $r['bib_number'], 'name' => $r['first_name'] . ' ' . $r['last_name'], 'email' => $r['email'], 'phone' => $r['contact_number'] ?: '—',
            'gender' => ucfirst((string)$r['gender']) . ($age !== null ? ', ' . $age . ' yrs' : ''), 'address' => $r['address'] ?: '—',
            'emergency' => $r['emergency_name'] ? $r['emergency_name'] . ' · ' . $r['emergency_phone'] : '—', 'event' => $r['marathon_name'], 'cat' => $r['cat'],
            'sizes' => trim(($r['singlet_size'] ? 'Singlet ' . $r['singlet_size'] : '') . ' ' . ($r['shirt_size'] ? 'Shirt ' . $r['shirt_size'] : '')) ?: '—',
            'fee' => peso($r['amount_due']), 'pay' => ucfirst($r['pay_status']), 'method' => $r['pay_method'] ? strtoupper($r['pay_method']) : '—',
            'payref' => $r['reference_no'] ?: ($r['payment_ref'] ?: '—'), 'paid' => ($r['pay_date'] ?: $r['paid_at']) ? date('M j, Y g:i A', strtotime($r['pay_date'] ?: $r['paid_at'])) : '—',
            'kit' => ucwords(str_replace('_', ' ', a_kit_status($r))) . ($r['kit_claimed_at'] ? ' · ' . date('M j, g:i A', strtotime($r['kit_claimed_at'])) : ''),
            'kitmethod' => $r['kit_method'] ?: 'onsite', 'regat' => date('M j, Y g:i A', strtotime($r['created_at'])),
        ]; ?>
      <tr>
        <td><span class="reg-name"><?= e($r['order_ref']) ?></span><span class="reg-sub">Bib <?= e($r['bib_number']) ?></span></td>
        <td><span class="reg-name"><?= e($r['first_name'] . ' ' . $r['last_name']) ?></span><span class="reg-sub"><?= e($r['email']) ?></span></td>
        <td><?= e($r['marathon_name']) ?><span class="reg-sub"><?= e($r['cat']) ?></span></td>
        <td class="r nw"><?= e(peso($r['amount_due'])) ?></td>
        <td><?= in_array($r['pay_status'], ['paid', 'refunded'], true) ? a_pay_pill($r['pay_status']) : '<span class="reg-sub">—</span>' ?></td>
        <td><?= a_kit_status($r) !== 'not_eligible' ? a_kit_pill(a_kit_status($r)) : '<span class="reg-sub">—</span>' ?></td>
        <td class="nw"><?= e(date('M j, Y', strtotime($r['created_at']))) ?><span class="reg-sub"><?= e(date('g:i A', strtotime($r['created_at']))) ?></span></td>
        <td class="r"><button type="button" class="eye" data-d='<?= e(json_encode($d)) ?>' aria-label="View details for <?= e($r['first_name'] . ' ' . $r['last_name']) ?>" title="View details"><?= ico('visibility') ?></button></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <div class="reg-pager"><span>Showing <?= number_format($off + 1) ?>–<?= number_format(min($off + $per, $total)) ?> of <?= number_format($total) ?></span>
    <?php if ($pages > 1): ?><nav aria-label="Pages">
      <?php $prev = 0; foreach (array_unique(array_filter([1, $p - 1, $p, $p + 1, $pages], fn($x) => $x >= 1 && $x <= $pages)) as $x):
          if ($prev && $x - $prev > 1) echo '<span class="cur" style="background:none;color:#94a3b8">…</span>';
          echo $x === $p ? '<span class="cur" aria-current="page">' . $x . '</span>' : '<a href="' . e(a_qs(['p' => $x])) . '">' . $x . '</a>';
          $prev = $x; endforeach; ?>
    </nav><?php endif; ?></div>
  <?php endif; ?>
</section>

<dialog class="reg-modal" id="regModal" aria-labelledby="rmTitle">
  <div class="m-body">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1rem"><div><h2 id="rmTitle" data-d="name"></h2><p class="reg-sub" data-d="ref"></p></div><button type="button" class="eye" id="rmClose" aria-label="Close"><?= ico('close') ?></button></div>
    <dl>
      <dt>Event</dt><dd data-d="event"></dd><dt>Category</dt><dd data-d="cat"></dd><dt>Bib number</dt><dd data-d="bib"></dd>
      <dt>Email</dt><dd data-d="email"></dd><dt>Phone</dt><dd data-d="phone"></dd><dt>Gender / age</dt><dd data-d="gender"></dd>
      <dt>Address</dt><dd data-d="address"></dd><dt>Emergency contact</dt><dd data-d="emergency"></dd><dt>Sizes</dt><dd data-d="sizes"></dd>
      <dt>Fee</dt><dd data-d="fee"></dd><dt>Payment</dt><dd><span data-d="pay"></span> · <span data-d="method"></span></dd><dt>Reference</dt><dd data-d="payref"></dd><dt>Paid on</dt><dd data-d="paid"></dd>
      <dt>Kit</dt><dd><span data-d="kit"></span> (<span data-d="kitmethod"></span>)</dd><dt>Registered</dt><dd data-d="regat"></dd>
    </dl>
  </div>
</dialog>
<script>
(function () {
  var f = document.getElementById('regFilters'), m = document.getElementById('regModal');
  f.querySelectorAll('select[data-auto]').forEach(function (s) {
    s.addEventListener('change', function () {
      if (s.name === 'event') { var c = f.elements['cat']; if (c) c.value = ''; }   // categories belong to one event
      f.submit();
    });
  });
  var timer, q = f.elements['q'];
  q.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(function () { f.submit(); }, 450); });
  if (q.value) { q.focus(); q.setSelectionRange(q.value.length, q.value.length); }
  document.querySelectorAll('.eye[data-d]').forEach(function (b) {
    b.addEventListener('click', function () {
      var d = JSON.parse(b.getAttribute('data-d'));
      m.querySelectorAll('[data-d]').forEach(function (el) { el.textContent = d[el.getAttribute('data-d')] || ''; });
      if (m.showModal) m.showModal(); else m.setAttribute('open', '');
    });
  });
  document.getElementById('rmClose').addEventListener('click', function () { m.close(); });
  m.addEventListener('click', function (e) { if (e.target === m) m.close(); });
})();
</script>
<?php require __DIR__ . '/includes/layout_end.php';
