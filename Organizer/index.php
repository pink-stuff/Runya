<?php
require_once __DIR__ . '/includes/stats.php';
$me  = require_org();
$pdo = getDbConnection();

$evFilter = chosen_event('event', false);   // dashboard: every event, approved or not
$fin  = finance_totals($pdo);
$race = race_day_totals($pdo);
$trend = registration_trend($pdo, $evFilter);

/* my events with registration counts */
$events = $pdo->query(
    'SELECT m.*, bg.barangay_name, mu.municipality_name,
            (SELECT COUNT(*) FROM registration r WHERE r.marathon_id = m.marathon_id AND r.status <> "cancelled") AS regs,
            (SELECT COUNT(*) FROM registration r WHERE r.marathon_id = m.marathon_id AND r.status = "confirmed") AS confirmed,
            (SELECT COALESCE(SUM(c.slots), 0) FROM category c WHERE c.marathon_id = m.marathon_id AND c.slots IS NOT NULL) AS slot_total
       FROM marathon m
       JOIN barangay bg ON bg.barangay_id = m.barangay_id
       JOIN municipality mu ON mu.municipality_id = bg.municipality_id
      WHERE ' . scope('m') . ' ORDER BY m.event_datetime ASC'
)->fetchAll();

$today = date('Y-m-d');
$activeEvents = array_filter($events, fn($m) => $m['status'] !== 'cancelled' && (!empty($m['date_tba']) || date('Y-m-d', strtotime($m['event_datetime'])) >= $today));
$upcoming = array_values(array_filter($activeEvents, fn($m) => $m['status'] === 'published' && empty($m['date_tba'])));
$totalRegs = array_sum(array_column($events, 'regs'));
$next = $upcoming[0] ?? null;

/* recent registrations */
$recent = $pdo->query(
    'SELECT r.registration_id, r.order_ref, r.status, r.created_at, r.amount_due, r.bib_number, u.first_name, u.last_name, m.marathon_name, c.label AS cat, ' . PAY_STATUS_SQL . ' AS pay
       FROM registration r JOIN marathon m ON m.marathon_id = r.marathon_id JOIN user u ON u.user_id = r.user_id JOIN category c ON c.category_id = r.category_id
       ' . LATEST_PAYMENT_JOIN . ' WHERE ' . scope('m') . ' ORDER BY r.created_at DESC LIMIT 6'
)->fetchAll();

/* recent activity: registrations + payments + audit entries, newest first */
$acts = [];
foreach ($pdo->query(
    'SELECT u.first_name, u.last_name, m.marathon_name, c.label, r.created_at AS at, r.status
       FROM registration r JOIN user u ON u.user_id = r.user_id JOIN marathon m ON m.marathon_id = r.marathon_id JOIN category c ON c.category_id = r.category_id
      WHERE ' . scope('m') . ' ORDER BY r.created_at DESC LIMIT 5'
) as $r) {
    $acts[] = ['at' => $r['at'], 'icon' => 'how_to_reg', 'tone' => 'cyan', 'html' => '<b>' . e($r['first_name'] . ' ' . $r['last_name']) . '</b> registered for ' . e($r['label']) . ' · ' . e($r['marathon_name'])];
}
$auditIcons = ['bib' => ['confirmation_number', 'violet'], 'kit' => ['inventory_2', 'green'], 'event' => ['edit_calendar', 'pink'], 'payment' => ['payments', 'amber'], 'announcement' => ['campaign', 'cyan']];
foreach ($pdo->query(
    'SELECT a.action, a.details, a.created_at, m.marathon_name FROM audit_log a LEFT JOIN marathon m ON m.marathon_id = a.marathon_id
      WHERE a.user_id = ' . (int)$me['user_id'] . ' OR (a.marathon_id IS NOT NULL AND ' . scope('m') . ') ORDER BY a.created_at DESC LIMIT 6'
) as $a) {
    $grp = explode('.', $a['action'])[0];
    [$ic, $tn] = $auditIcons[$grp] ?? ['history', 'cyan'];
    $acts[] = ['at' => $a['created_at'], 'icon' => $ic, 'tone' => $tn, 'html' => e($a['details'] ?: $a['action']) . ($a['marathon_name'] ? ' · <b>' . e($a['marathon_name']) . '</b>' : '')];
}
usort($acts, fn($x, $y) => strcmp($y['at'], $x['at']));
$acts = array_slice($acts, 0, 7);

$hour = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$days = $next ? max(0, (int)floor((strtotime(date('Y-m-d', strtotime($next['event_datetime']))) - strtotime($today)) / 86400)) : 0;

$pageTitle = 'Dashboard';
$active = 'dashboard';
include __DIR__ . '/includes/header.php';
?>
<section class="welcome">
    <div>
        <h1><?php echo e($greet); ?>, <em><?php echo e($me['first_name']); ?></em>.<br>Here is how your races stand.</h1>
        <p><?php echo $pending = (int)$fin['pending_n']; ?> payment<?php echo $pending === 1 ? '' : 's'; ?> waiting for confirmation and <?php echo num($race['remaining']); ?> bib<?php echo $race['remaining'] === 1 ? '' : 's'; ?> still to generate across your events.</p>
    </div>
    <?php if ($next): $nr = $next; ?>
    <div class="next-race">
        <small>Next race</small>
        <h2><?php echo e($nr['marathon_name']); ?></h2>
        <div class="when"><?php echo e(date('l, M j', strtotime($nr['event_datetime']))); ?> · <?php echo e($nr['municipality_name']); ?></div>
        <div class="countdown"><b><?php echo $days; ?></b><span><?php echo $days === 1 ? 'day' : 'days'; ?> to go</span></div>
        <div class="bar"><i style="width:<?php echo pct($nr['confirmed'], max($nr['confirmed'], $nr['slot_total'] ?: $nr['regs'])); ?>%"></i></div>
        <div class="bar-cap"><span><?php echo num($nr['confirmed']); ?> confirmed</span><span><?php echo num($nr['regs']); ?> registered</span></div>
    </div>
    <?php else: ?>
    <div class="next-race"><small>Next race</small><h2>No published race coming up</h2><div class="when">Create an event and submit it for review to see it here.</div></div>
    <?php endif; ?>
</section>

<section class="kpis" aria-label="Key numbers">
    <div class="kpi"><span class="icon-chip"><?php echo ico('event'); ?></span><b><?php echo num(count($activeEvents)); ?></b><span>My events</span><small>Active and upcoming</small></div>
    <div class="kpi"><span class="icon-chip pink"><?php echo ico('how_to_reg'); ?></span><b><?php echo num($totalRegs); ?></b><span>Total registrations</span><small>Across your events</small></div>
    <div class="kpi"><span class="icon-chip green"><?php echo ico('payments'); ?></span><b><?php echo e(peso($fin['gross'])); ?></b><span>Fees collected</span><small>Confirmed payments</small></div>
    <div class="kpi"><span class="icon-chip violet"><?php echo ico('inventory_2'); ?></span><b><?php echo num($race['claimed']); ?></b><span>Kits claimed</span><small>of <?php echo num($race['eligible']); ?> eligible</small></div>
    <div class="kpi"><span class="icon-chip"><?php echo ico('confirmation_number'); ?></span><b><?php echo num($race['bibs']); ?></b><span>Bibs generated</span><small>Ready for printing</small></div>
</section>

<section class="grid-2">
    <div class="panel">
        <div class="panel-head">
            <h2>Registration trends</h2>
            <form method="get"><select class="ctl" name="event" data-auto aria-label="Filter trends by event" style="width:auto;padding:.45rem .9rem">
                <option value="">All my events</option>
                <?php foreach ($events as $m): ?><option value="<?php echo (int)$m['marathon_id']; ?>"<?php echo $evFilter === (int)$m['marathon_id'] ? ' selected' : ''; ?>><?php echo e($m['marathon_name']); ?></option><?php endforeach; ?>
            </select></form>
        </div>
        <?php if (array_sum($trend) > 0): echo chart_svg($trend); else: ?>
            <div class="empty"><?php echo ico('bar_chart'); ?><b>No registrations in the last 6 months</b><p>Registrations will appear here as runners sign up.</p></div>
        <?php endif; ?>
    </div>

    <div class="panel flush">
        <div class="panel-head"><h2>My events</h2><a class="link-more" href="events.php">All events</a></div>
        <?php if (!$events): ?>
            <div class="empty"><?php echo ico('event'); ?><b>No events yet</b><p>Create your first fun run to start taking registrations.</p><a class="btn btn-pink btn-sm" href="event_form.php">Create event</a></div>
        <?php else: ?>
        <div class="table-wrap"><table class="tbl">
            <thead><tr><th>Event</th><th class="c">Regs</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach (array_slice($events, 0, 6) as $m): ?>
                <tr>
                    <td><div class="cell-ev">
                        <span class="thumb <?php echo $m['poster_image'] ? '' : 'poster-night'; ?>"><?php echo $m['poster_image'] ? '<img src="' . e(poster_url($m['poster_image'])) . '" alt="">' : e(mb_substr($m['marathon_name'], 0, 2)); ?></span>
                        <span><span class="name"><?php echo e($m['marathon_name']); ?></span><span class="sub"><?php echo e(!empty($m['date_tba']) ? 'Date TBA' : date('M j, Y', strtotime($m['event_datetime']))); ?> · <?php echo e($m['municipality_name']); ?></span></span>
                    </div></td>
                    <td class="c mono"><?php echo num($m['regs']); ?></td>
                    <td><?php echo event_badge($m); ?></td>
                    <td class="r"><a class="btn btn-soft btn-xs" href="event_view.php?id=<?php echo (int)$m['marathon_id']; ?>">Manage</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>
</section>

<section class="grid-3">
    <div class="panel">
        <div class="panel-head"><h2>Financial summary</h2><a class="link-more" href="finance.php">Details</a></div>
        <dl class="fin-rows">
            <div><dt>Registration fees collected</dt><dd><?php echo e(peso($fin['gross'], true)); ?></dd></div>
            <div><dt>Pending payments</dt><dd><?php echo e(peso($fin['pending'], true)); ?></dd></div>
            <div><dt>Refunds recorded</dt><dd><?php echo e(peso($fin['refunds'], true)); ?></dd></div>
            <div class="net"><dt>Net event revenue</dt><dd><?php echo e(peso($fin['net'], true)); ?></dd></div>
        </dl>
        <?php
        $perEvent = $pdo->query(
            'SELECT m.marathon_name, SUM(CASE WHEN ' . PAY_STATUS_SQL . ' IN ("paid","refunded") THEN COALESCE(p.amount, r.amount_due) - COALESCE(p.refunded_amount, 0) ELSE 0 END) AS net
               FROM registration r JOIN marathon m ON m.marathon_id = r.marathon_id ' . LATEST_PAYMENT_JOIN . ' WHERE ' . scope('m') . ' GROUP BY m.marathon_id, m.marathon_name HAVING net > 0 ORDER BY net DESC LIMIT 4'
        )->fetchAll();
        if ($perEvent): ?>
        <p class="lbl-t" style="margin:1.1rem 0 .3rem">Revenue per event</p>
        <ul class="mini-list">
            <?php foreach ($perEvent as $pe): ?><li><span><?php echo e($pe['marathon_name']); ?></span><b><?php echo e(peso($pe['net'])); ?></b></li><?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </div>

    <div class="panel">
        <div class="panel-head"><h2>Race-day progress</h2></div>
        <div class="prog-row">
            <header><b>Kit claiming</b><span><?php echo num($race['claimed']); ?> claimed · <?php echo num($race['unclaimed']); ?> unclaimed</span></header>
            <div class="big-pct"><?php echo pct($race['claimed'], $race['eligible']); ?><small>% of <?php echo num($race['eligible']); ?> eligible</small></div>
            <div class="bar" style="margin-top:.5rem"><i style="width:<?php echo pct($race['claimed'], $race['eligible']); ?>%"></i></div>
        </div>
        <div class="prog-row">
            <header><b>Bib generation</b><span><?php echo num($race['bibs']); ?> generated · <?php echo num($race['remaining']); ?> remaining</span></header>
            <div class="bar green"><i style="width:<?php echo pct($race['bibs'], $race['eligible']); ?>%"></i></div>
        </div>
        <?php
        $dups = (int)$pdo->query('SELECT COUNT(*) FROM (SELECT r.marathon_id, r.bib_number FROM registration r JOIN marathon m ON m.marathon_id = r.marathon_id WHERE ' . scope('m') . ' GROUP BY r.marathon_id, r.bib_number HAVING COUNT(*) > 1) d')->fetchColumn();
        ?>
        <div class="warn<?php echo ($race['remaining'] > 0 || $dups) ? '' : ' ok'; ?>" style="margin-top:1.1rem">
            <?php echo ico($race['remaining'] > 0 || $dups ? 'warning' : 'check_circle'); ?>
            <span><?php
                if ($dups) echo e($dups) . ' duplicate bib number' . ($dups > 1 ? 's' : '') . ' found. Review them in Bib Generation.';
                elseif ($race['remaining'] > 0) echo e(num($race['remaining'])) . ' eligible runner' . ($race['remaining'] > 1 ? 's' : '') . ' still have no bib. <a class="link-pink" href="bibs.php">Generate bibs</a>';
                else echo 'Every eligible runner has a bib and there are no duplicate numbers.'; ?></span>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head"><h2>Recent activities</h2></div>
        <?php if (!$acts): ?><div class="empty"><?php echo ico('history'); ?><b>Nothing yet</b><p>New registrations, payments and bib or kit actions show up here.</p></div>
        <?php else: ?><ul class="feed">
            <?php foreach ($acts as $a): ?><li><span class="dot <?php echo e($a['tone']); ?>"><?php echo ico($a['icon']); ?></span><div><p><?php echo $a['html']; ?></p><small><?php echo e(ago($a['at'])); ?></small></div></li><?php endforeach; ?>
        </ul><?php endif; ?>
    </div>
</section>

<section class="grid-2">
    <div class="panel">
        <div class="panel-head"><h2>Upcoming events</h2></div>
        <?php if (!$upcoming): ?><div class="empty"><?php echo ico('event_upcoming'); ?><b>Nothing scheduled</b><p>Published events with a confirmed date appear here.</p></div>
        <?php else: ?><ul class="mini-list">
            <?php foreach (array_slice($upcoming, 0, 4) as $m): ?>
                <li><span><b><?php echo e($m['marathon_name']); ?></b><span class="sub"><?php echo e(date('D, M j', strtotime($m['event_datetime']))); ?> · <?php echo e($m['venue_name']); ?></span></span><a class="btn btn-soft btn-xs" href="event_view.php?id=<?php echo (int)$m['marathon_id']; ?>">Open</a></li>
            <?php endforeach; ?>
        </ul><?php endif; ?>
    </div>

    <div class="panel">
        <div class="panel-head"><h2>Recent registrations</h2><a class="link-more" href="registrations.php">View all</a></div>
        <?php if (!$recent): ?><div class="empty"><?php echo ico('how_to_reg'); ?><b>No registrations yet</b></div>
        <?php else: ?><ul class="mini-list">
            <?php foreach ($recent as $r): ?>
                <li><span><b><?php echo e($r['first_name'] . ' ' . $r['last_name']); ?></b><span class="sub"><?php echo e($r['cat'] . ' · ' . $r['marathon_name']); ?> · <?php echo e(ago($r['created_at'])); ?></span></span><?php echo pay_badge($r['pay']); ?></li>
            <?php endforeach; ?>
        </ul><?php endif; ?>
    </div>

</section>

<?php
include __DIR__ . '/includes/footer.php';