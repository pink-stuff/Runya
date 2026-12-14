<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_admin();
$pdo = getDbConnection();
$pageTitle = 'Activity Logs'; $active = 'logs'; $welcome = 'A read-only record of what admins, organizers and runners do on Runya.';
if (setup_missing()) { require __DIR__ . '/includes/layout.php'; setup_notice(); }

require_once __DIR__ . '/../Runner/includes/audit_trail.php';
trail_table($pdo);   // creates/upgrades admin_log (role, actor, before/after, device)

$module = preg_match('/^[a-z_]{1,40}$/', $_GET['module'] ?? '') ? $_GET['module'] : '';
$role = in_array($_GET['role'] ?? '', ['admin', 'organizer', 'runner'], true) ? $_GET['role'] : '';
$q = trim($_GET['q'] ?? '');
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : '';
$to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : '';
$where = "(?='' OR l.module=?) AND (?='' OR l.role=?) AND (?='' OR l.action LIKE ? OR l.detail LIKE ? OR l.old_value LIKE ? OR l.new_value LIKE ? OR l.ip_address LIKE ? OR COALESCE(l.actor_name, CONCAT(u.first_name,' ',u.last_name)) LIKE ?)
    AND (?='' OR l.created_at >= ?) AND (?='' OR l.created_at <= ?)";
$like = "%$q%";
$args = [$module, $module, $role, $role, $q, $like, $like, $like, $like, $like, $like, $from, "$from 00:00:00", $to, "$to 23:59:59"];
$base = "FROM admin_log l LEFT JOIN user u ON u.user_id = l.user_id WHERE $where";

if (($_GET['export'] ?? '') === 'csv') {   // CSV of everything the current filters match
    $x = $pdo->prepare("SELECT l.created_at, l.role, COALESCE(NULLIF(l.actor_name,''), TRIM(CONCAT(u.first_name,' ',u.last_name))) actor, l.action, l.module, l.record_id, l.detail, l.old_value, l.new_value, l.ip_address, l.user_agent $base ORDER BY l.created_at DESC, l.log_id DESC LIMIT 20000");
    $x->execute($args);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="runya-audit-trail-' . date('Ymd-His') . '.csv"');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['When', 'Role', 'User', 'Action', 'Module', 'Record', 'Detail', 'Before', 'After', 'IP address', 'Device']);
    foreach ($x as $r) fputcsv($o, array_map(fn($v) => preg_match('/^[=+\-@]/', (string)$v) ? "'" . $v : $v, array_values($r)));
    audit('export.logs', 'logs', 'Exported the audit trail (CSV)');
    exit;
}

$per = 50;
$cnt = $pdo->prepare("SELECT COUNT(*) $base"); $cnt->execute($args); $total = (int)$cnt->fetchColumn();
$pages = max(1, (int)ceil($total / $per));
$page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$s = $pdo->prepare("SELECT l.*, COALESCE(NULLIF(l.actor_name,''), TRIM(CONCAT(u.first_name,' ',u.last_name))) who $base ORDER BY l.created_at DESC, l.log_id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$s->execute($args);
$rows = $s->fetchAll();
$mods = $pdo->query('SELECT DISTINCT module FROM admin_log ORDER BY module')->fetchAll(PDO::FETCH_COLUMN);
$qs = fn(array $o = []) => '?' . http_build_query(array_filter(array_merge(['q' => $q, 'module' => $module, 'role' => $role, 'from' => $from, 'to' => $to], $o), fn($v) => $v !== '' && $v !== null));
function device_of(?string $ua): string
{
    if (!$ua) return '—';
    $os = preg_match('/Windows/i', $ua) ? 'Windows' : (preg_match('/Android/i', $ua) ? 'Android' : (preg_match('/iPhone|iPad|iOS/i', $ua) ? 'iOS' : (preg_match('/Mac OS/i', $ua) ? 'macOS' : (preg_match('/Linux/i', $ua) ? 'Linux' : 'Other'))));
    $br = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/OPR\//', $ua) ? 'Opera' : (preg_match('/Chrome\//', $ua) ? 'Chrome' : (preg_match('/Firefox\//', $ua) ? 'Firefox' : (preg_match('/Safari\//', $ua) ? 'Safari' : 'Browser'))));
    return $br . ' on ' . $os;
}

require __DIR__ . '/includes/layout.php'; ?>
<form class="filters card" method="get">
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search admin, action or detail" aria-label="Search">
  <select name="role" aria-label="Role"><option value="">All roles</option>
    <?php foreach (['admin' => 'Admin', 'organizer' => 'Organizer', 'runner' => 'Runner'] as $k => $lbl): ?><option value="<?= $k ?>"<?= $role === $k ? ' selected' : '' ?>><?= $lbl ?></option><?php endforeach; ?></select>
  <select name="module" aria-label="Module"><option value="">All modules</option>
    <?php foreach ($mods as $m): ?><option value="<?= e($m) ?>"<?= $module === $m ? ' selected' : '' ?>><?= e(ucfirst($m)) ?></option><?php endforeach; ?></select>
  <input type="date" name="from" value="<?= e($from) ?>" aria-label="From date"><input type="date" name="to" value="<?= e($to) ?>" aria-label="To date">
  <noscript><button class="btn sm" type="submit">Filter</button></noscript>
</form>
<script>
/* No Filter button: the list updates by itself as soon as a filter changes. */
(function () {
  var form = document.querySelector('form.filters'); if (!form) return;
  var q = form.elements['q'], timer = null;
  function go() { clearTimeout(timer); try { sessionStorage.setItem('logsFocusSearch', '1'); } catch (e) {} form.submit(); }
  form.elements['module'].addEventListener('change', go);
  form.elements['role'].addEventListener('change', go);
  form.elements['from'].addEventListener('change', go);
  form.elements['to'].addEventListener('change', go);
  q.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(go, 450); });          // wait until typing pauses
  q.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); go(); } });
  // after the page reloads with the new results, put the cursor back at the end of the search box
  try {
    if (sessionStorage.getItem('logsFocusSearch') === '1') {
      sessionStorage.removeItem('logsFocusSearch');
      q.focus(); var n = q.value.length; q.setSelectionRange(n, n);
    }
  } catch (e) {}
})();
</script>
<section class="card">
  <div class="card-h"><h2><?= ico('receipt_long') ?>Audit trail</h2>
    <span class="muted"><?= number_format($total) ?> record<?= $total === 1 ? '' : 's' ?>, newest first · page <?= $page ?> of <?= $pages ?></span>
    <a class="btn sm" href="<?= e($qs(['export' => 'csv'])) ?>"><?= ico('download') ?>Export CSV</a></div>
  <div class="table-wrap"><table>
    <thead><tr><th>When</th><th>Role</th><th>User</th><th>Action</th><th>Module</th><th>Detail</th><th>IP address</th><th>Device</th></tr></thead><tbody>
    <?php $roleCls = ['admin' => 'pill', 'organizer' => 'pill', 'runner' => 'pill'];
    foreach ($rows as $l): $r = $l['role'] ?: 'admin'; ?>
      <tr><td><?= e(date('M j, Y g:i A', strtotime($l['created_at']))) ?></td>
        <td><span class="pill"><?= e(ucfirst($r)) ?></span></td>
        <td><?= e($l['who'] ?: ($l['user_id'] ? 'Deleted account' : 'Not signed in')) ?></td>
        <td><span class="pill"><?= e(str_replace('_', ' ', $l['action'])) ?></span></td><td><?= e(ucfirst(str_replace('_', ' ', $l['module']))) ?></td>
        <td class="wrap"><?= e($l['detail'] ?: '—') ?></td>
        <td><?= e($l['ip_address'] ?: '—') ?></td><td title="<?= e($l['user_agent'] ?? '') ?>"><?= e(device_of($l['user_agent'] ?? null)) ?></td></tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="8" class="muted">Nothing matches. Sign-ins and the actions of admins, organizers and runners appear here.</td></tr><?php endif; ?>
    </tbody></table></div>
  <?php if ($pages > 1): ?><div class="card-h" style="justify-content:center;gap:.6rem">
    <?php if ($page > 1): ?><a class="btn sm" href="<?= e($qs(['page' => $page - 1])) ?>">← Newer</a><?php endif; ?>
    <span class="muted">Page <?= $page ?> of <?= $pages ?></span>
    <?php if ($page < $pages): ?><a class="btn sm" href="<?= e($qs(['page' => $page + 1])) ?>">Older →</a><?php endif; ?></div><?php endif; ?>
</section>
<?php require __DIR__ . '/includes/layout_end.php';