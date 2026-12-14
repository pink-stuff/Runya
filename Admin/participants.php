<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_admin();
$pdo = getDbConnection();

/* Participants = confirmed registrations. Payment of a registration: its latest payment row, falling back to the registration's own status. */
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

/* ---------- filters (same as the Organizer's Participants page, across every event) ---------- */
$event  = (int)($_GET['event'] ?? 0);
$cat    = (int)($_GET['cat'] ?? 0);
$gender = in_array($_GET['gender'] ?? '', ['male', 'female'], true) ? $_GET['gender'] : '';
$kit    = in_array($_GET['kit'] ?? '', ['claimed', 'unclaimed'], true) ? $_GET['kit'] : '';
$q      = trim((string)($_GET['q'] ?? ''));

$w = ['r.status = "confirmed"']; $args = [];
if ($event) { $w[] = 'r.marathon_id = ?'; $args[] = $event; }
if ($cat)   { $w[] = 'r.category_id = ?'; $args[] = $cat; }
if ($gender) { $w[] = 'u.gender = ?'; $args[] = $gender; }
if ($kit)   { $w[] = 'r.kit_status = ?'; $args[] = $kit; }
if ($q !== '') {
    $w[] = '(CONCAT(u.first_name, " ", u.last_name) LIKE ? OR u.email LIKE ? OR r.bib_number LIKE ?)';
    array_push($args, "%$q%", "%$q%", "$q%");
}
$where = 'WHERE ' . implode(' AND ', $w);

$COLS = 'r.registration_id, r.bib_number, r.status, r.kit_status, r.singlet_size, r.shirt_size, r.emergency_name, r.emergency_phone,
    u.first_name, u.last_name, u.email, u.contact_number, u.gender, u.birth_date, m.marathon_name, c.label AS cat';
$ORDER = 'ORDER BY m.marathon_name, c.distance_km, r.bib_number';

/* ---------- CSV export ---------- */
if (isset($_GET['export'])) {
    $st = $pdo->prepare("SELECT $COLS" . A_FROM . "$where $ORDER");
    $st->execute($args);
    audit('export.participants', 'participants', 'Exported participant list (CSV)');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="participants-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Bib', 'Name', 'Gender', 'Age', 'Event', 'Category', 'Singlet size', 'Shirt size', 'Contact', 'Emergency contact', 'Emergency phone', 'Kit']);
    foreach ($st as $r) {
        $row = [$r['bib_number'], $r['first_name'] . ' ' . $r['last_name'], ucfirst((string)$r['gender']), a_age($r['birth_date']), $r['marathon_name'], $r['cat'],
            $r['singlet_size'], $r['shirt_size'], $r['contact_number'], $r['emergency_name'], $r['emergency_phone'], ucfirst(a_kit_status($r))];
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
$per = 30;
$pages = max(1, (int)ceil($total / $per));
$p = min(max(1, (int)($_GET['p'] ?? 1)), $pages);
$off = ($p - 1) * $per;
$st = $pdo->prepare("SELECT $COLS" . A_FROM . "$where $ORDER LIMIT $per OFFSET $off");
$st->execute($args);
$rows = $st->fetchAll();

$events = $pdo->query('SELECT marathon_id, marathon_name FROM marathon ORDER BY event_datetime DESC')->fetchAll();
$cats = $pdo->prepare('SELECT c.category_id, c.label, m.marathon_name FROM category c JOIN marathon m ON m.marathon_id = c.marathon_id' . ($event ? ' WHERE c.marathon_id = ?' : '') . ' ORDER BY m.event_datetime DESC, c.distance_km');
$cats->execute($event ? [$event] : []);
$cats = $cats->fetchAll();
$filtered = array_filter(['event', 'cat', 'gender', 'kit', 'q'], fn($k) => ($_GET[$k] ?? '') !== '');

function a_kit_pill(string $s): string
{
    return ['claimed' => '<span class="pill ok">Claimed</span>', 'unclaimed' => '<span class="pill warn">Unclaimed</span>'][$s] ?? '<span class="reg-sub">—</span>';
}

$pageTitle = 'Participants'; $active = 'participants'; $welcome = 'Confirmed runners across all events. Only people who have completed registration appear here.';
require __DIR__ . '/includes/layout.php';
?>
<style>
  .reg-sub { display: block; font-size: 12.5px; color: var(--muted); margin-top: .1rem; }
  .reg-name { display: block; font-weight: 600; }
  .reg-filters select { max-width: 100%; }
  .reg-filters .export { margin-left: auto; }
  .nw { white-space: nowrap; }
  .reg-pager { display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; padding: .9rem 1.15rem; border-top: 1px solid var(--line); color: var(--muted); font-size: 14px; }
  .reg-pager nav { display: flex; gap: .3rem; }
  .reg-pager a, .reg-pager span.cur { min-width: 34px; text-align: center; padding: .35rem .6rem; border-radius: 999px; font: 700 13px var(--font-display); text-decoration: none; color: var(--navy); }
  .reg-pager a:hover { background: var(--surface-2); }
  .reg-pager span.cur { background: var(--pink); color: #fff; }
</style>
<form class="filters card reg-filters" method="get" id="pFilters">
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search by name, email or bib no." aria-label="Search participants" autocomplete="off">
  <select name="event" data-auto aria-label="Event"><option value="">All events</option>
    <?php foreach ($events as $ev): ?><option value="<?= (int)$ev['marathon_id'] ?>"<?= $event == $ev['marathon_id'] ? ' selected' : '' ?>><?= e($ev['marathon_name']) ?></option><?php endforeach; ?></select>
  <select name="cat" data-auto aria-label="Race category"><option value="">All categories</option>
    <?php foreach ($cats as $c): ?><option value="<?= (int)$c['category_id'] ?>"<?= $cat === (int)$c['category_id'] ? ' selected' : '' ?>><?= e(($event ? '' : $c['marathon_name'] . ' · ') . $c['label']) ?></option><?php endforeach; ?></select>
  <select name="gender" data-auto aria-label="Gender"><option value="">Any gender</option>
    <option value="male"<?= $gender === 'male' ? ' selected' : '' ?>>Male</option><option value="female"<?= $gender === 'female' ? ' selected' : '' ?>>Female</option></select>
  <select name="kit" data-auto aria-label="Kit status"><option value="">Any kit status</option>
    <option value="claimed"<?= $kit === 'claimed' ? ' selected' : '' ?>>Claimed</option><option value="unclaimed"<?= $kit === 'unclaimed' ? ' selected' : '' ?>>Unclaimed</option></select>
  <button type="submit" hidden aria-hidden="true" tabindex="-1"></button>
  <a class="btn sm export" href="<?= e(a_qs(['export' => 1, 'p' => null])) ?>"><?= ico('download') ?> Export CSV</a>
</form>

<section class="card">
  <div class="card-h"><h2><?= ico('person') ?>Participants</h2><span class="muted"><?= number_format($total) ?> total</span></div>
  <?php if (!$rows): ?>
    <p class="muted" style="padding:1.5rem"><?= $filtered ? 'No participants match these filters. Try removing a filter.' : 'No confirmed participants yet. Runners appear here once their payment is confirmed.' ?></p>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Bib</th><th>Participant</th><th>Gender / age</th><th>Event · Category</th><th>Sizes</th><th>Contact</th><th>Emergency contact</th><th>Kit</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $age = a_age($r['birth_date']); ?>
      <tr>
        <td class="nw"><b><?= e($r['bib_number']) ?></b></td>
        <td><span class="reg-name"><?= e($r['first_name'] . ' ' . $r['last_name']) ?></span><span class="reg-sub"><?= e($r['email']) ?></span></td>
        <td><?= e(ucfirst((string)$r['gender']) ?: '—') ?><?= $age !== null ? '<span class="reg-sub">' . $age . ' yrs</span>' : '' ?></td>
        <td><?= e($r['marathon_name']) ?><span class="reg-sub"><?= e($r['cat']) ?></span></td>
        <td class="nw"><?= e(trim(($r['singlet_size'] ? 'Singlet ' . $r['singlet_size'] : '') . ' ' . ($r['shirt_size'] ? 'Shirt ' . $r['shirt_size'] : '')) ?: '—') ?></td>
        <td class="nw"><?= e($r['contact_number'] ?: '—') ?></td>
        <td><?= $r['emergency_name'] ? e($r['emergency_name']) . '<span class="reg-sub">' . e($r['emergency_phone']) . '</span>' : '—' ?></td>
        <td><?= a_kit_pill(a_kit_status($r)) ?></td>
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
<script>
(function () {
  var f = document.getElementById('pFilters'), q = f.elements['q'], t;
  f.querySelectorAll('select[data-auto]').forEach(function (s) {
    s.addEventListener('change', function () {
      if (s.name === 'event') { var c = f.elements['cat']; if (c) c.value = ''; }   // categories belong to one event
      f.submit();
    });
  });
  q.addEventListener('input', function () { clearTimeout(t); t = setTimeout(function () { f.submit(); }, 450); });
  if (q.value) { q.focus(); q.setSelectionRange(q.value.length, q.value.length); }
})();
</script>
<?php require __DIR__ . '/includes/layout_end.php';