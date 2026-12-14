<?php
require_once __DIR__ . '/includes/stats.php';
require_once __DIR__ . '/includes/lists.php';
$me  = require_org();
$pdo = getDbConnection();

[$where, $args] = reg_where(['extra' => ['r.status = "confirmed"'], 'bib_in_q' => true]);
$evId = chosen_event();

if (isset($_GET['export'])) {
    $st = $pdo->prepare('SELECT ' . REG_COLS . REG_FROM . LATEST_PAYMENT_JOIN . " $where ORDER BY m.marathon_name, c.distance_km, r.bib_number");
    $st->execute($args);
    audit('export.participants', 'event', $evId ?: null, $evId ?: null, 'Exported participant list');
    $rows = (function () use ($st) {
        foreach ($st as $r) yield [$r['bib_number'], $r['first_name'] . ' ' . $r['last_name'], ucfirst((string)$r['gender']), age_of($r['birth_date']), $r['marathon_name'], $r['cat'],
            $r['singlet_size'], $r['shirt_size'], $r['contact_number'], $r['emergency_name'], $r['emergency_phone'], ucfirst(kit_status_of($r))];
    })();
    csv_download('participants-' . date('Ymd') . '.csv', ['Bib', 'Name', 'Gender', 'Age', 'Event', 'Category', 'Singlet size', 'Shirt size', 'Contact', 'Emergency contact', 'Emergency phone', 'Kit'], $rows);
}

$cnt = $pdo->prepare('SELECT COUNT(*)' . REG_FROM . LATEST_PAYMENT_JOIN . " $where");
$cnt->execute($args);
$total = (int)$cnt->fetchColumn();
[$off, $pagerHtml] = pager($total, 30);
$st = $pdo->prepare('SELECT ' . REG_COLS . REG_FROM . LATEST_PAYMENT_JOIN . " $where ORDER BY m.marathon_name, c.distance_km, r.bib_number LIMIT 30 OFFSET $off");
$st->execute($args);
$rows = $st->fetchAll();

$events = my_events_simple($pdo);
$cats = my_categories($pdo, $evId);
$filtered = array_filter(['event', 'cat', 'gender', 'kit', 'bib', 'q'], fn($k) => ($_GET[$k] ?? '') !== '');

$pageTitle = 'Participants';
$active = 'participants';
include __DIR__ . '/includes/header.php';
if (approval_gate($pdo, $events, $pageTitle)) { include __DIR__ . '/includes/footer.php'; exit; }
?>
<div class="page-head">
    <div><h1>Participants</h1><p>Confirmed runners in your events. Only people who have completed registration appear here.</p></div>
</div>

<form class="filters" method="get">
    <div class="grow"><input type="search" name="q" value="<?php echo e($_GET['q'] ?? ''); ?>" placeholder="Search by name, email or bib no." aria-label="Search participants"></div>
    <?php echo event_select($events, $evId); ?>
    <select name="cat" data-auto aria-label="Race category"><option value="">All categories</option>
        <?php foreach ($cats as $c): ?><option value="<?php echo (int)$c['category_id']; ?>"<?php echo (int)($_GET['cat'] ?? 0) === (int)$c['category_id'] ? ' selected' : ''; ?>><?php echo e(($evId ? '' : $c['marathon_name'] . ' · ') . $c['label']); ?></option><?php endforeach; ?></select>
    <select name="gender" data-auto aria-label="Gender"><option value="">Any gender</option><option value="male"<?php echo ($_GET['gender'] ?? '') === 'male' ? ' selected' : ''; ?>>Male</option><option value="female"<?php echo ($_GET['gender'] ?? '') === 'female' ? ' selected' : ''; ?>>Female</option></select>
    <select name="kit" data-auto aria-label="Kit status"><option value="">Any kit status</option><option value="claimed"<?php echo ($_GET['kit'] ?? '') === 'claimed' ? ' selected' : ''; ?>>Claimed</option><option value="unclaimed"<?php echo ($_GET['kit'] ?? '') === 'unclaimed' ? ' selected' : ''; ?>>Unclaimed</option></select>
    <button type="submit" hidden aria-hidden="true" tabindex="-1"></button>
    <a class="btn" style="margin-left:auto;background:var(--cyan);color:#fff;box-shadow:0 8px 24px -4px rgba(44,174,226,.45)" onmouseover="this.style.background='var(--cyan-deep)'" onmouseout="this.style.background='var(--cyan)'" href="<?php echo e(qs(['export' => 1, 'p' => null])); ?>"><?php echo ico('download'); ?> Export CSV</a>
</form>

<div class="panel flush">
<?php if (!$rows): ?>
    <div class="empty"><?php echo ico('groups'); ?><b><?php echo $filtered ? 'No participants match these filters' : 'No confirmed participants yet'; ?></b><p>Runners appear here once their payment is confirmed.</p></div>
<?php else: ?>
    <div class="table-wrap"><table class="tbl wide">
        <thead><tr><th>Bib</th><th>Participant</th><th>Gender / age</th><th>Event · Category</th><th>Sizes</th><th>Contact</th><th>Emergency contact</th><th>Kit</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $age = age_of($r['birth_date']); ?>
            <tr>
                <td class="mono"><?php echo e($r['bib_number']); ?></td>
                <td><span class="name"><?php echo e($r['first_name'] . ' ' . $r['last_name']); ?></span><span class="sub"><?php echo e($r['email']); ?></span></td>
                <td><?php echo e(ucfirst((string)$r['gender']) ?: '—'); ?><?php echo $age !== null ? '<span class="sub">' . $age . ' yrs</span>' : ''; ?></td>
                <td><?php echo e($r['marathon_name']); ?><span class="sub"><?php echo e($r['cat']); ?></span></td>
                <td class="nw"><?php echo e(trim(($r['singlet_size'] ? 'Singlet ' . $r['singlet_size'] : '') . ' ' . ($r['shirt_size'] ? 'Shirt ' . $r['shirt_size'] : '')) ?: '—'); ?></td>
                <td class="nw"><?php echo e($r['contact_number'] ?: '—'); ?></td>
                <td><?php echo $r['emergency_name'] ? e($r['emergency_name']) . '<span class="sub">' . e($r['emergency_phone']) . '</span>' : '—'; ?></td>
                <td><?php echo kit_badge(kit_status_of($r)); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php echo $pagerHtml; ?>
<?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>