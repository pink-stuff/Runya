<?php
require_once __DIR__ . '/includes/stats.php';
require_once __DIR__ . '/includes/lists.php';
$me  = require_org();
$pdo = getDbConnection();
$canRecord = (int)$me['can_record_payments'] === 1;

[$where, $args] = reg_where(['extra' => ['(r.status <> "cancelled" OR p.payment_id IS NOT NULL)']]);
$evId = chosen_event();
// cards follow the same filters as the records list (event, category, payment, dates, search)
$ft = $pdo->prepare('SELECT
        COALESCE(SUM(CASE WHEN ps IN ("paid","refunded") THEN amt END), 0) AS gross,
        COALESCE(SUM(CASE WHEN ps = "pending" THEN amt END), 0)            AS pending,
        COALESCE(SUM(refunded), 0)                                         AS refunds,
        COALESCE(SUM(CASE WHEN ps = "paid" THEN 1 END), 0)                 AS paid_n,
        COALESCE(SUM(CASE WHEN ps = "pending" THEN 1 END), 0)              AS pending_n
    FROM (SELECT ' . PAY_STATUS_SQL . ' AS ps, COALESCE(p.amount, r.amount_due) AS amt, COALESCE(p.refunded_amount, 0) AS refunded'
    . REG_FROM . LATEST_PAYMENT_JOIN . " $where) t");
$ft->execute($args);
$fin = $ft->fetch();
$fin['net']   = $fin['gross'] - $fin['refunds'];
$fin['total'] = $fin['gross'] + $fin['pending'];

if (isset($_GET['export'])) {
    $expName = '';
    if ($evId) { foreach (my_events_simple($pdo) as $ee) if ((int)$ee['marathon_id'] === $evId) $expName = $ee['marathon_name']; }
    $st = $pdo->prepare('SELECT ' . REG_COLS . REG_FROM . LATEST_PAYMENT_JOIN . " $where ORDER BY COALESCE(p.paid_at, r.created_at) DESC");
    $st->execute($args);
    audit('export.fees', 'event', $evId ?: null, $evId ?: null, 'Exported registration fee records (' . ($expName ?: 'all events') . ')');
    $rows = (function () use ($st) {
        foreach ($st as $r) {
            $recv = in_array($r['pay_status'], ['paid', 'refunded'], true) ? ($r['paid_amount'] ?? $r['amount_due']) : 0;
            yield [$r['order_ref'], $r['bib_number'] ?? '', $r['first_name'] . ' ' . $r['last_name'], $r['marathon_name'], $r['cat'], $r['amount_due'], $recv, $r['refunded_amount'] ?? 0,
                $r['pay_method'] ?: $r['payment_method'], $r['reference_no'] ?: $r['payment_ref'], $r['pay_date'] ?: $r['paid_at'], ucfirst($r['pay_status'])];
        }
    })();
    csv_download('registration-fees-' . ($expName ? trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($expName)), '-') . '-' : 'all-events-') . date('Ymd') . '.csv', ['Registration ID', 'Bib number', 'Participant', 'Event', 'Category', 'Fee', 'Amount paid', 'Refunded', 'Method', 'Reference', 'Payment date', 'Status'], $rows);
}

$cnt = $pdo->prepare('SELECT COUNT(*)' . REG_FROM . LATEST_PAYMENT_JOIN . " $where");
$cnt->execute($args);
[$off, $pagerHtml] = pager((int)$cnt->fetchColumn());
$st = $pdo->prepare('SELECT ' . REG_COLS . REG_FROM . LATEST_PAYMENT_JOIN . " $where ORDER BY COALESCE(p.paid_at, r.created_at) DESC LIMIT 25 OFFSET $off");
$st->execute($args);
$rows = $st->fetchAll();

// revenue per event
$peSt = $pdo->prepare(
    'SELECT m.marathon_id, m.marathon_name, COUNT(*) AS regs,
            SUM(CASE WHEN ' . PAY_STATUS_SQL . ' IN ("paid","refunded") THEN COALESCE(p.amount, r.amount_due) ELSE 0 END) AS gross,
            SUM(CASE WHEN ' . PAY_STATUS_SQL . ' = "pending" THEN COALESCE(p.amount, r.amount_due) ELSE 0 END) AS pending,
            SUM(COALESCE(p.refunded_amount, 0)) AS refunds'
    . REG_FROM . LATEST_PAYMENT_JOIN . " $where GROUP BY m.marathon_id, m.marathon_name ORDER BY gross DESC"
);
$peSt->execute($args);
$perEvent = $peSt->fetchAll();

$events = my_events_simple($pdo);
$cats = my_categories($pdo, $evId);
$filtered = array_filter(['event', 'cat', 'pay', 'q', 'from', 'to'], fn($k) => ($_GET[$k] ?? '') !== '');

$pageTitle = 'Registration Fees';
$active = 'finance';
include __DIR__ . '/includes/header.php';
if (approval_gate($pdo, $events, $pageTitle)) { include __DIR__ . '/includes/footer.php'; exit; }
?>
<div class="page-head">
    <div><h1>Registration fees</h1><p>Fees and payment records for your own events. Platform fees, payouts and refunds are handled by the Admin.</p></div>
</div>

<section class="kpis" style="grid-template-columns:repeat(3,minmax(0,1fr))" aria-label="Financial summary">
    <div class="kpi"><span class="icon-chip green"><?php echo ico('check_circle'); ?></span><b><?php echo e(peso($fin['gross'])); ?></b><span>Paid / collected</span><small><?php echo num($fin['paid_n']); ?> confirmed payments</small></div>
    <div class="kpi"><span class="icon-chip violet"><?php echo ico('undo'); ?></span><b><?php echo e(peso($fin['refunds'])); ?></b><span>Refunded</span><small>Recorded by Admin</small></div>
    <div class="kpi" style="border-color:var(--pink)"><span class="icon-chip pink"><?php echo ico('savings'); ?></span><b style="color:var(--pink)"><?php echo e(peso($fin['net'])); ?></b><span>Net event revenue</span><small>Collected minus refunds</small></div>
</section>

    <div class="head-actions" style="justify-content:flex-end">
        <form method="get" style="display:flex;gap:.6rem;align-items:center;flex-wrap:wrap">
            <?php foreach (['q', 'cat', 'pay', 'from', 'to'] as $hk): if (($_GET[$hk] ?? '') !== ''): ?><input type="hidden" name="<?php echo $hk; ?>" value="<?php echo e($_GET[$hk]); ?>"><?php endif; endforeach; ?>
            <select name="event" data-auto aria-label="Filter by event">
                <option value="">All events</option>
                <?php foreach ($events as $ev): ?><option value="<?php echo (int)$ev['marathon_id']; ?>"<?php echo $evId === (int)$ev['marathon_id'] ? ' selected' : ''; ?>><?php echo e($ev['marathon_name']); ?></option><?php endforeach; ?>
            </select>
            <a class="btn" style="background:var(--cyan);color:#fff;box-shadow:0 8px 24px -4px rgba(44,174,226,.45)" onmouseover="this.style.background='var(--cyan-deep)'" onmouseout="this.style.background='var(--cyan)'" href="<?php echo e(qs(['export' => 1, 'p' => null])); ?>"><?php echo ico('download'); ?> Export CSV</a>
        </form>
    </div>

<section class="grid-2" style="grid-template-columns:minmax(0,1.6fr) minmax(0,1fr)">
    <div class="panel flush">
        <div class="panel-head"><h2>Revenue by event</h2></div>
        <div class="table-wrap"><table class="tbl">
            <thead><tr><th>Event</th><th class="r">Gross collected</th><th class="r">Refunds</th><th class="r">Net</th><th class="r">Pending</th></tr></thead>
            <tbody>
            <?php foreach ($perEvent as $pe): ?>
                <tr><td><a class="name" style="text-decoration:none" href="finance.php?event=<?php echo (int)$pe['marathon_id']; ?>"><?php echo e($pe['marathon_name']); ?></a><span class="sub"><?php echo num($pe['regs']); ?> registrations</span></td>
                    <td class="r mono"><?php echo e(peso($pe['gross'])); ?></td><td class="r mono"><?php echo e(peso($pe['refunds'])); ?></td><td class="r mono" style="color:var(--pink)"><?php echo e(peso($pe['gross'] - $pe['refunds'])); ?></td><td class="r mono"><?php echo e(peso($pe['pending'])); ?></td></tr>
            <?php endforeach; if (!$perEvent): ?><tr><td colspan="5"><div class="empty" style="padding:1.5rem"><b>No fee records yet</b></div></td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>
    <div class="panel">
        <div class="panel-head"><h2>Gross vs net</h2></div>
        <dl class="fin-rows">
            <div><dt>Gross collected registration fees</dt><dd><?php echo e(peso($fin['gross'], true)); ?></dd></div>
            <div><dt>Less: refunds</dt><dd>− <?php echo e(peso($fin['refunds'], true)); ?></dd></div>
            <div class="net"><dt>Net event amount</dt><dd><?php echo e(peso($fin['net'], true)); ?></dd></div>
        </dl>
        <div class="note-box cyan" style="margin-top:1.1rem"><?php echo ico('shield'); ?><div><p><?php echo $canRecord
            ? 'The Admin has allowed you to record payment references. Every payment you record is saved in the audit log.'
            : 'You can view and export fee records. Recording or verifying payments needs Admin permission, and refunds or payouts always stay with the Admin or Finance team.'; ?></p></div></div>
    </div>
</section>

<form class="filters" method="get" id="feeFilters">
    <div class="grow"><input type="search" name="q" value="<?php echo e($_GET['q'] ?? ''); ?>" placeholder="Search participant, registration ID or payment reference" aria-label="Search"></div>
    <?php echo event_select($events, $evId); ?>
    <select name="cat" data-auto aria-label="Category"><option value="">All categories</option>
        <?php foreach ($cats as $c): ?><option value="<?php echo (int)$c['category_id']; ?>"<?php echo (int)($_GET['cat'] ?? 0) === (int)$c['category_id'] ? ' selected' : ''; ?>><?php echo e(($evId ? '' : $c['marathon_name'] . ' · ') . $c['label']); ?></option><?php endforeach; ?></select>
    <select name="pay" data-auto aria-label="Payment status"><option value="">Any status</option>
        <?php foreach (['paid', 'pending', 'failed', 'refunded'] as $s): ?><option value="<?php echo $s; ?>"<?php echo ($_GET['pay'] ?? '') === $s ? ' selected' : ''; ?>><?php echo ucfirst($s); ?></option><?php endforeach; ?></select>
    <label style="display:flex;align-items:center;gap:.4rem;font-size:12.5px;color:var(--muted);font-weight:600">From <input type="date" name="from" value="<?php echo e($_GET['from'] ?? ''); ?>" style="width:auto"></label>
    <label style="display:flex;align-items:center;gap:.4rem;font-size:12.5px;color:var(--muted);font-weight:600">To <input type="date" name="to" value="<?php echo e($_GET['to'] ?? ''); ?>" style="width:auto"></label>
    <noscript><button class="btn btn-soft btn-sm" type="submit">Apply</button></noscript>
    <?php if ($filtered): ?><a class="reset" href="finance.php">Clear</a><?php endif; ?>
</form>

<div class="panel flush">
    <div class="panel-head"><h2>Registration fee records</h2></div>
<?php if (!$rows): ?>
    <div class="empty"><?php echo ico('receipt_long'); ?><b>No records match</b><p>Payment records appear as runners register and pay.</p></div>
<?php else: ?>
    <div class="table-wrap"><table class="tbl wide">
        <thead><tr><th>Participant</th><th>Event · Category</th><th class="r">Fee</th><th class="r">Amount paid</th><th>Method · Reference</th><th>Payment date</th><th>Status</th><?php if ($canRecord): ?><th></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($rows as $r):
            $recv = in_array($r['pay_status'], ['paid', 'refunded'], true) ? (float)($r['paid_amount'] ?? $r['amount_due']) : 0;
            $when = $r['pay_date'] ?: $r['paid_at']; ?>
            <tr>
                <td><span class="name"><?php echo e($r['first_name'] . ' ' . $r['last_name']); ?></span><span class="sub mono" style="font-size:11.5px"><?php echo e($r['order_ref']); ?></span></td>
                <td><?php echo e($r['marathon_name']); ?><span class="sub"><?php echo e($r['cat']); ?></span></td>
                <td class="r mono"><?php echo e(peso($r['amount_due'])); ?></td>
                <td class="r mono"><?php echo $recv ? e(peso($recv)) : '—'; ?><?php if ((float)$r['refunded_amount'] > 0): ?><span class="sub">−<?php echo e(peso($r['refunded_amount'])); ?> refunded</span><?php endif; ?></td>
                <td class="nw"><?php echo e(strtoupper($r['pay_method'] ?: ($r['payment_method'] ?: '—'))); ?><span class="sub mono" style="font-size:11.5px"><?php echo e($r['reference_no'] ?: ($r['payment_ref'] ?: 'No reference')); ?></span></td>
                <td class="nw"><?php echo $when ? e(date('M j, Y', strtotime($when))) . '<span class="sub">' . e(date('g:i A', strtotime($when))) . '</span>' : '—'; ?></td>
                <td><?php echo pay_badge($r['pay_status']); ?></td>
                <?php if ($canRecord): ?><td class="r"><?php if ($r['pay_status'] === 'pending' && $r['status'] !== 'cancelled'): ?>
                    <button type="button" class="btn btn-soft btn-xs" data-open="payModal" data-reg="<?php echo (int)$r['registration_id']; ?>" data-amount="<?php echo e(rtrim(rtrim(number_format($r['amount_due'], 2, '.', ''), '0'), '.')); ?>" data-who="<?php echo e($r['first_name'] . ' ' . $r['last_name'] . ' · ' . $r['order_ref']); ?>">Record payment</button>
                <?php endif; ?></td><?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php echo $pagerHtml; ?>
<?php endif; ?>
</div>

<?php if ($canRecord): ?>
<dialog class="modal" id="payModal" aria-labelledby="pmTitle">
    <form method="post" action="finance_action.php">
        <?php echo csrf_field(); ?><input type="hidden" name="registration_id" data-fill="reg"><input type="hidden" name="return" value="<?php echo e($_SERVER['REQUEST_URI']); ?>">
        <div><h2 id="pmTitle">Record payment</h2><p style="color:var(--muted);font-size:14px;margin-top:.25rem" data-fill="who"></p></div>
        <div class="fg">
            <div class="fld s6"><label for="pm_amount">Amount received (₱)</label><input id="pm_amount" name="amount" inputmode="decimal" data-fill="amount" required></div>
            <div class="fld s6"><label for="pm_method">Method</label><select id="pm_method" name="method"><option value="gcash">GCash</option><option value="cash">Cash</option><option value="bank">Bank transfer</option><option value="other">Other</option></select></div>
            <div class="fld s6"><label for="pm_ref">Reference number</label><input id="pm_ref" name="reference" maxlength="60" required placeholder="e.g. GC-1234567"></div>
            <div class="fld s6"><label for="pm_date">Payment date</label><input id="pm_date" type="date" name="paid_date" value="<?php echo date('Y-m-d'); ?>" max="<?php echo date('Y-m-d'); ?>" required></div>
        </div>
        <p class="hint" style="font-size:12.5px;color:#94a3b8">This confirms the registration. The action is recorded in the audit log under your name.</p>
        <div class="m-foot"><button type="button" class="btn btn-ghost" data-close>Cancel</button><button class="btn btn-pink" type="submit">Confirm payment</button></div>
    </form>
</dialog>
<?php endif; ?>
<script>
(function () {
  // the records update by themselves: as soon as a date is picked, or shortly after typing in the search box (the dropdowns already do)
  var f = document.getElementById('feeFilters'); if (!f) return;
  f.querySelectorAll('input[type="date"]').forEach(function (d) { d.addEventListener('change', function () { f.submit(); }); });
  var q = f.querySelector('input[name="q"]'), t;
  if (q) {
    q.addEventListener('input', function () { clearTimeout(t); t = setTimeout(function () { f.submit(); }, 450); });
    if (q.value) { q.focus(); q.setSelectionRange(q.value.length, q.value.length); }
  }
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>