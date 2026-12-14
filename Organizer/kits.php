<?php
require_once __DIR__ . '/includes/stats.php';
require_once __DIR__ . '/includes/lists.php';
$me  = require_org();
$pdo = getDbConnection();
$evId = chosen_event();

$view = in_array($_GET['view'] ?? '', ['unclaimed', 'claimed', 'all'], true) ? $_GET['view'] : 'unclaimed';
$extra = ['r.status = "confirmed"'];
if ($view !== 'all') $extra[] = 'r.kit_status = "' . $view . '"';
unset($_GET['kit']);
[$where, $args] = reg_where(['extra' => $extra, 'bib_in_q' => true]);

if (isset($_GET['export'])) {
    $st = $pdo->prepare('SELECT ' . REG_COLS . REG_FROM . LATEST_PAYMENT_JOIN . " $where ORDER BY m.marathon_name, r.bib_number");
    $st->execute($args);
    audit('export.kits', 'event', $evId ?: null, $evId ?: null, 'Exported kit list (' . $view . ')');
    $rows = (function () use ($st) {
        foreach ($st as $r) yield [$r['bib_number'], $r['first_name'] . ' ' . $r['last_name'], $r['marathon_name'], $r['cat'], $r['singlet_size'], $r['shirt_size'], $r['kit_method'] ?: 'pickup', ucfirst(kit_status_of($r)), $r['kit_claimed_at']];
    })();
    csv_download('kits-' . $view . '-' . date('Ymd') . '.csv', ['Bib', 'Name', 'Event', 'Category', 'Singlet', 'Shirt', 'Method', 'Status', 'Claimed at'], $rows);
}

$race = race_day_totals($pdo, $evId);
$cnt = $pdo->prepare('SELECT COUNT(*)' . REG_FROM . LATEST_PAYMENT_JOIN . " $where");
$cnt->execute($args);
[$off, $pagerHtml] = pager((int)$cnt->fetchColumn(), 20);
$st = $pdo->prepare('SELECT ' . REG_COLS . ', r.kit_claimed_by, uc.first_name AS claimer, m.event_datetime, (m.date_tba = 1 OR DATE(m.event_datetime) >= CURDATE()) AS claim_open' . REG_FROM . 'LEFT JOIN user uc ON uc.user_id = r.kit_claimed_by ' . LATEST_PAYMENT_JOIN . " $where ORDER BY m.marathon_name, r.bib_number LIMIT 20 OFFSET $off");
$st->execute($args);
$rows = $st->fetchAll();
$events = my_events_simple($pdo);

$pageTitle = 'Kit Claiming';
$active = 'kits';
$pageJs = ['assets/js/kits.js'];
include __DIR__ . '/includes/header.php';
if (approval_gate($pdo, $events, $pageTitle)) { include __DIR__ . '/includes/footer.php'; exit; }
?>
<div class="page-head">
    <div><h1>Kit claiming</h1><p>Search by name, bib no. or registration ID, then mark the kit as claimed from the list.</p></div>
</div>

<section class="grid-3" style="grid-template-columns:repeat(4,minmax(0,1fr))">
    <div class="kpi"><span class="icon-chip"><?php echo ico('groups'); ?></span><b id="kEligible"><?php echo num($race['eligible']); ?></b><span>Eligible participants</span><small>Confirmed and paid</small></div>
    <div class="kpi"><span class="icon-chip green"><?php echo ico('inventory_2'); ?></span><b><?php echo num($race['claimed']); ?></b><span>Claimed</span></div>
    <div class="kpi"><span class="icon-chip amber"><?php echo ico('pending_actions'); ?></span><b><?php echo num($race['unclaimed']); ?></b><span>Unclaimed</span></div>
    <div class="kpi"><span class="icon-chip pink"><?php echo ico('donut_large'); ?></span><b><?php echo pct($race['claimed'], $race['eligible']); ?>%</b><span>Claiming progress</span><div class="bar" style="margin-top:.3rem"><i style="width:<?php echo pct($race['claimed'], $race['eligible']); ?>%"></i></div></div>
</section>

<form class="filters" method="get">
    <div class="grow"><input type="search" name="q" value="<?php echo e($_GET['q'] ?? ''); ?>" placeholder="Type name, bib no. or registration ID" aria-label="Search runner"></div>
    <?php echo event_select($events, $evId); ?>
    <select name="view" aria-label="Kit status"><?php foreach (['unclaimed' => 'Unclaimed', 'claimed' => 'Claimed', 'all' => 'All eligible'] as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $view === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select>
    <span id="kit-exports" style="margin-left:auto"><a class="btn" style="background:var(--cyan);color:#fff;box-shadow:0 8px 24px -4px rgba(44,174,226,.45)" onmouseover="this.style.background='var(--cyan-deep)'" onmouseout="this.style.background='var(--cyan)'" href="<?php echo e(qs(['export' => 1, 'p' => null])); ?>"><?php echo ico('download'); ?> Export CSV</a></span>
    <button type="submit" hidden aria-hidden="true" tabindex="-1"></button>
</form>

<div class="panel flush" id="kit-results">
<?php if (!$rows): ?>
    <div class="empty"><?php echo ico($view === 'claimed' ? 'inventory_2' : 'task_alt'); ?><b><?php echo $view === 'unclaimed' ? 'No unclaimed kits' : 'Nothing to show'; ?></b><p><?php echo $view === 'unclaimed' ? 'Everyone in this view has their kit, or nobody is confirmed yet.' : 'Try another tab or clear the filters.'; ?></p></div>
<?php else: ?>
    <div class="table-wrap"><table class="tbl wide">
        <thead><tr><th>Bib</th><th>Participant</th><th>Event · Category</th><th>Sizes</th><th>Method</th><th>Status</th><th>Claimed</th><th class="r"></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $claimed = $r['kit_status'] === 'claimed'; ?>
            <tr data-id="<?php echo (int)$r['registration_id']; ?>">
                <td class="mono"><?php echo e($r['bib_number']); ?></td>
                <td><span class="name"><?php echo e($r['first_name'] . ' ' . $r['last_name']); ?></span><span class="sub"><?php echo e($r['order_ref']); ?></span></td>
                <td><?php echo e($r['marathon_name']); ?><span class="sub"><?php echo e($r['cat']); ?></span></td>
                <td class="nw"><?php echo e(trim(($r['singlet_size'] ? 'Singlet ' . $r['singlet_size'] : '') . ' ' . ($r['shirt_size'] ? 'Shirt ' . $r['shirt_size'] : '')) ?: '—'); ?></td>
                <td><?php echo e(ucfirst($r['kit_method'] ?: 'onsite')); ?></td>
                <td><?php echo kit_badge(kit_status_of($r)); ?></td>
                <td class="nw"><?php echo $claimed ? e(date('M j, g:i A', strtotime($r['kit_claimed_at']))) . '<span class="sub">by ' . e($r['claimer'] ?: 'staff') . '</span>' : '—'; ?></td>
                <td class="r"><?php if ($claimed && !$r['claim_open']): ?>
                    <button type="button" class="btn btn-soft btn-xs" disabled title="Locked: kits can only be changed until the event date (<?php echo e(date('M j, Y', strtotime($r['event_datetime']))); ?>)">Mark as unclaimed</button>
                <?php elseif ($claimed): ?>
                    <button type="button" class="btn btn-soft btn-xs js-undo" data-id="<?php echo (int)$r['registration_id']; ?>" data-name="<?php echo e($r['first_name'] . ' ' . $r['last_name']); ?>">Mark as unclaimed</button>
                <?php elseif (!$r['claim_open']): ?>
                    <button type="button" class="btn btn-soft btn-xs" disabled title="Kits can only be marked as claimed until the event date (<?php echo e(date('M j, Y', strtotime($r['event_datetime']))); ?>)">Claiming closed</button>
                <?php else: ?>
                    <button type="button" class="btn btn-green btn-xs js-claim" data-id="<?php echo (int)$r['registration_id']; ?>">Mark claimed</button>
                <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php echo $pagerHtml; ?>
<?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>