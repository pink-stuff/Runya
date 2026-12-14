<?php
require_once __DIR__ . '/includes/stats.php';
require_once __DIR__ . '/includes/lists.php';
$me  = require_org();
$pdo = getDbConnection();

[$where, $args] = reg_where(['bib_in_q' => true]);
$evId = chosen_event();

if (isset($_GET['export'])) {
    $st = $pdo->prepare('SELECT ' . REG_COLS . REG_FROM . LATEST_PAYMENT_JOIN . " $where ORDER BY r.created_at DESC");
    $st->execute($args);
    audit('export.registrations', 'event', $evId ?: null, $evId ?: null, 'Exported registration list');
    $rows = (function () use ($st) {
        foreach ($st as $r) yield [$r['order_ref'], $r['bib_number'], $r['first_name'] . ' ' . $r['last_name'], $r['email'], $r['contact_number'], $r['emergency_name'] ?? '', $r['emergency_phone'] ?? '', $r['marathon_name'], $r['cat'],
            $r['amount_due'], ucfirst($r['pay_status']), ucfirst($r['status']), ucfirst(kit_status_of($r)), $r['created_at']];
    })();
    csv_download('registrations-' . date('Ymd') . '.csv', ['Registration ID', 'Bib', 'Participant', 'Email', 'Contact', 'Emergency Contact', 'Emergency Phone Number', 'Event', 'Category', 'Fee', 'Payment', 'Registration', 'Kit', 'Registered at'], $rows);
}

$cnt = $pdo->prepare('SELECT COUNT(*)' . REG_FROM . LATEST_PAYMENT_JOIN . " $where");
$cnt->execute($args);
$total = (int)$cnt->fetchColumn();
[$off, $pagerHtml] = pager($total);

$st = $pdo->prepare('SELECT ' . REG_COLS . REG_FROM . LATEST_PAYMENT_JOIN . " $where ORDER BY r.created_at DESC LIMIT 25 OFFSET $off");
$st->execute($args);
$rows = $st->fetchAll();

$events = my_events_simple($pdo);
$cats = my_categories($pdo, $evId);
$filtered = array_filter(['event', 'cat', 'pay', 'status', 'kit', 'bib', 'q', 'from', 'to'], fn($k) => ($_GET[$k] ?? '') !== '');

$pageTitle = 'Registrations';
$active = 'registrations';
include __DIR__ . '/includes/header.php';
if (approval_gate($pdo, $events, $pageTitle)) { include __DIR__ . '/includes/footer.php'; exit; }
?>
<div class="page-head">
    <div><h1>Registrations</h1><p>Every registration for your events, with its payment, kit and bib status.</p></div>
</div>

<form class="filters" method="get">
    <div class="grow"><input type="search" name="q" value="<?php echo e($_GET['q'] ?? ''); ?>" placeholder="Type name, bib no. or registration ID" aria-label="Search runner"></div>
    <?php echo event_select($events, $evId); ?>
    <select name="cat" data-auto aria-label="Race category"><option value="">All categories</option>
        <?php foreach ($cats as $c): ?><option value="<?php echo (int)$c['category_id']; ?>"<?php echo (int)($_GET['cat'] ?? 0) === (int)$c['category_id'] ? ' selected' : ''; ?>><?php echo e(($evId ? '' : $c['marathon_name'] . ' · ') . $c['label']); ?></option><?php endforeach; ?></select>
    <select name="pay" data-auto aria-label="Payment status"><option value="">Any payment</option>
        <?php foreach (['paid', 'refunded'] as $s): ?><option value="<?php echo $s; ?>"<?php echo ($_GET['pay'] ?? '') === $s ? ' selected' : ''; ?>><?php echo ucfirst($s); ?></option><?php endforeach; ?></select>
    <select name="status" data-auto aria-label="Registration status"><option value="">Any registration</option>
        <?php foreach (['confirmed', 'cancelled'] as $s): ?><option value="<?php echo $s; ?>"<?php echo ($_GET['status'] ?? '') === $s ? ' selected' : ''; ?>><?php echo ucfirst($s); ?></option><?php endforeach; ?></select>
    <select name="kit" data-auto aria-label="Kit status"><option value="">Any kit status</option>
        <?php foreach (['claimed' => 'Claimed', 'unclaimed' => 'Unclaimed'] as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo ($_GET['kit'] ?? '') === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select>
    <button type="submit" hidden aria-hidden="true" tabindex="-1"></button>
    <a class="btn" style="margin-left:auto;background:var(--cyan);color:#fff;box-shadow:0 8px 24px -4px rgba(44,174,226,.45)" onmouseover="this.style.background='var(--cyan-deep)'" onmouseout="this.style.background='var(--cyan)'" href="<?php echo e(qs(['export' => 1, 'p' => null])); ?>"><?php echo ico('download'); ?> Export CSV</a>
</form>

<div class="panel flush">
<?php if (!$rows): ?>
    <div class="empty"><?php echo ico('search_off'); ?><b><?php echo $filtered ? 'No registrations match these filters' : 'No registrations yet'; ?></b><p><?php echo $filtered ? 'Try removing a filter.' : 'Once runners register for your published events they show up here.'; ?></p></div>
<?php else: ?>
    <div class="table-wrap"><table class="tbl wide">
        <thead><tr><th>Registration</th><th>Participant</th><th>Event · Category</th><th class="r">Fee</th><th>Payment</th><th>Kit</th><th>Registered</th><th class="r"></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $d = [
            'ref' => $r['order_ref'], 'bib' => $r['bib_number'], 'name' => $r['first_name'] . ' ' . $r['last_name'], 'email' => $r['email'], 'phone' => $r['contact_number'] ?: '—',
            'gender' => ucfirst((string)$r['gender']) . (age_of($r['birth_date']) !== null ? ', ' . age_of($r['birth_date']) . ' yrs' : ''), 'address' => $r['address'] ?: '—',
            'emergency' => $r['emergency_name'] ? $r['emergency_name'] . ' · ' . $r['emergency_phone'] : '—', 'event' => $r['marathon_name'], 'cat' => $r['cat'],
            'sizes' => trim(($r['singlet_size'] ? 'Singlet ' . $r['singlet_size'] : '') . ' ' . ($r['shirt_size'] ? 'Shirt ' . $r['shirt_size'] : '')) ?: '—',
            'fee' => peso($r['amount_due'], true), 'pay' => ucfirst($r['pay_status']), 'method' => $r['pay_method'] ? strtoupper($r['pay_method']) : '—',
            'payref' => $r['reference_no'] ?: ($r['payment_ref'] ?: '—'), 'paid' => ($r['pay_date'] ?: $r['paid_at']) ? date('M j, Y g:i A', strtotime($r['pay_date'] ?: $r['paid_at'])) : '—',
            'kit' => ucwords(str_replace('_', ' ', kit_status_of($r))) . ($r['kit_claimed_at'] ? ' · ' . date('M j, g:i A', strtotime($r['kit_claimed_at'])) : ''),
            'kitmethod' => $r['kit_method'] ?: 'onsite', 'regat' => date('M j, Y g:i A', strtotime($r['created_at'])),
        ]; ?>
            <tr>
                <td><span class="name mono"><?php echo e($r['order_ref']); ?></span><span class="sub">Bib <?php echo e($r['bib_number']); ?></span></td>
                <td><span class="name"><?php echo e($r['first_name'] . ' ' . $r['last_name']); ?></span><span class="sub"><?php echo e($r['email']); ?></span></td>
                <td><?php echo e($r['marathon_name']); ?><span class="sub"><?php echo e($r['cat']); ?></span></td>
                <td class="r mono"><?php echo e(peso($r['amount_due'])); ?></td>
                <td><?php echo in_array($r['pay_status'], ['paid', 'refunded'], true) ? pay_badge($r['pay_status']) : '<span class="sub">—</span>'; ?></td>
                <td><?php echo kit_status_of($r) !== 'not_eligible' ? kit_badge(kit_status_of($r)) : '<span class="sub">—</span>'; ?></td>
                <td class="nw"><?php echo e(date('M j, Y', strtotime($r['created_at']))); ?><span class="sub"><?php echo e(date('g:i A', strtotime($r['created_at']))); ?></span></td>
                <td class="r"><button type="button" class="icon-act" data-open="regModal" data-d='<?php echo e(json_encode($d)); ?>' aria-label="View details for <?php echo e($r['first_name'] . ' ' . $r['last_name']); ?>" title="View details"><?php echo ico('visibility'); ?></button></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php echo $pagerHtml; ?>
<?php endif; ?>
</div>

<dialog class="modal" id="regModal" aria-labelledby="rmTitle">
    <div class="m-body">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1rem"><div><h2 id="rmTitle" data-d="name"></h2><p class="sub mono" data-d="ref" style="color:var(--muted)"></p></div><button type="button" class="icon-act" data-close aria-label="Close"><?php echo ico('close'); ?></button></div>
        <dl class="kv">
            <dt>Event</dt><dd data-d="event"></dd><dt>Category</dt><dd data-d="cat"></dd><dt>Bib number</dt><dd data-d="bib"></dd>
            <dt>Email</dt><dd data-d="email"></dd><dt>Phone</dt><dd data-d="phone"></dd><dt>Gender / age</dt><dd data-d="gender"></dd>
            <dt>Address</dt><dd data-d="address"></dd><dt>Emergency contact</dt><dd data-d="emergency"></dd><dt>Sizes</dt><dd data-d="sizes"></dd>
            <dt>Fee</dt><dd data-d="fee"></dd><dt>Payment</dt><dd><span data-d="pay"></span> · <span data-d="method"></span></dd><dt>Reference</dt><dd data-d="payref"></dd><dt>Paid on</dt><dd data-d="paid"></dd>
            <dt>Kit</dt><dd><span data-d="kit"></span> (<span data-d="kitmethod"></span>)</dd><dt>Registered</dt><dd data-d="regat"></dd>
        </dl>
    </div>
</dialog>
<script>
document.querySelectorAll('[data-open="regModal"]').forEach(function (b) {
  b.addEventListener('click', function () {
    var d = JSON.parse(b.getAttribute('data-d')), m = document.getElementById('regModal');
    m.querySelectorAll('[data-d]').forEach(function (el) { el.textContent = d[el.getAttribute('data-d')] || ''; });
  }, true);
});
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>