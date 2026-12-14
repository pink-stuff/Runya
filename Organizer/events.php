<?php
require_once __DIR__ . '/includes/stats.php';
$me  = require_org();
$pdo = getDbConnection();

$q      = trim((string)($_GET['q'] ?? ''));
$status = (string)($_GET['status'] ?? '');
$valid  = ['draft', 'pending_review', 'needs_revision', 'published', 'cancelled', 'upcoming', 'completed'];
if (!in_array($status, $valid, true)) $status = '';

$where = scope('m');
$args  = [];
if ($q !== '') { $where .= ' AND (m.marathon_name LIKE ? OR m.venue_name LIKE ? OR mu.municipality_name LIKE ?)'; $args = ["%$q%", "%$q%", "%$q%"]; }
if (in_array($status, ['draft', 'pending_review', 'needs_revision', 'cancelled'], true)) $where .= ' AND m.status = ' . $pdo->quote($status);
if ($status === 'published') $where .= ' AND m.status = "published"';
if ($status === 'upcoming')  $where .= ' AND m.status = "published" AND (m.date_tba = 1 OR DATE(m.event_datetime) >= CURDATE())';
if ($status === 'completed') $where .= ' AND m.status = "published" AND m.date_tba = 0 AND DATE(m.event_datetime) < CURDATE()';

$st = $pdo->prepare(
    "SELECT m.*, bg.barangay_name, mu.municipality_name,
            (SELECT COUNT(*) FROM registration r WHERE r.marathon_id = m.marathon_id AND r.status <> 'cancelled') AS regs,
            (SELECT SUM(c.slots) FROM category c WHERE c.marathon_id = m.marathon_id AND c.slots IS NOT NULL) AS slot_total,
            (SELECT MIN(c.reg_fee) FROM category c WHERE c.marathon_id = m.marathon_id) AS fee_min,
            (SELECT MAX(c.reg_fee) FROM category c WHERE c.marathon_id = m.marathon_id) AS fee_max,
            (SELECT COUNT(*) FROM category c WHERE c.marathon_id = m.marathon_id) AS cats,
            (m.organizer_id <> {$me['user_id']}) AS assigned
       FROM marathon m JOIN barangay bg ON bg.barangay_id = m.barangay_id JOIN municipality mu ON mu.municipality_id = bg.municipality_id
      WHERE $where ORDER BY (m.status = 'cancelled'), m.event_datetime ASC"
);
$st->execute($args);
$events = $st->fetchAll();

$pageTitle = 'My Events';
$active = 'events';
include __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <div><h1>My events</h1><p>Events you created or were assigned to manage. New events start as drafts and go public only after Runya Admin approves them.</p></div>
    <?php if ($events || $q || $status): ?><div class="head-actions" style="flex:1 1 100%;justify-content:flex-end"><a class="btn btn-pink" href="event_form.php"><?php echo ico('add'); ?> Create event</a></div><?php endif; ?>
</div>

<form class="filters" method="get">
    <div class="grow"><input type="search" name="q" value="<?php echo e($q); ?>" placeholder="Search by event, venue or municipality" aria-label="Search events"></div>
    <select name="status" data-auto aria-label="Status">
        <option value="">All statuses</option>
        <?php foreach (['draft' => 'Draft', 'pending_review' => 'Pending review', 'needs_revision' => 'Needs revision', 'published' => 'Published', 'upcoming' => 'Upcoming', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $k => $l): ?>
            <option value="<?php echo $k; ?>"<?php echo $status === $k ? ' selected' : ''; ?>><?php echo $l; ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn btn-soft btn-sm" type="submit">Search</button>
    <?php if ($q !== '' || $status !== ''): ?><a class="reset" href="events.php">Clear</a><?php endif; ?>
</form>

<div class="panel flush">
<?php if (!$events): ?>
    <div class="empty"><?php echo ico('event_busy'); ?><b><?php echo ($q || $status) ? 'No events match your filters' : 'You have no events yet'; ?></b><p><?php echo ($q || $status) ? 'Try a different search or clear the filters.' : 'Create your first fun run: add the details, categories and fees, then submit it for review.'; ?></p>
        <?php if (!$q && !$status): ?><a class="btn btn-pink btn-sm" href="event_form.php">Create event</a><?php endif; ?></div>
<?php else: ?>
    <div class="table-wrap"><table class="tbl wide">
        <thead><tr><th>Event</th><th>Venue</th><th>Event date / deadline</th><th class="c">Registrations</th><th>Fee</th><th>Status</th><th class="r">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($events as $m): $id = (int)$m['marathon_id']; ?>
            <tr>
                <td><div class="cell-ev">
                    <span class="thumb <?php echo $m['poster_image'] ? '' : 'poster-night'; ?>"><?php echo $m['poster_image'] ? '<img src="' . e(poster_url($m['poster_image'])) . '" alt="">' : e(mb_substr($m['marathon_name'], 0, 2)); ?></span>
                    <span><a class="name" href="event_view.php?id=<?php echo $id; ?>" style="text-decoration:none"><?php echo e($m['marathon_name']); ?></a>
                    <span class="sub"><?php echo e($m['event_type'] ?: 'Fun Run'); ?><?php echo $m['assigned'] ? ' · Assigned to you' : ''; ?></span></span>
                </div></td>
                <td><?php echo e($m['venue_name']); ?><span class="sub"><?php echo e($m['municipality_name']); ?></span></td>
                <td><?php echo e(!empty($m['date_tba']) ? 'Date TBA' : date('M j, Y', strtotime($m['event_datetime']))); ?>
                    <span class="sub">Deadline <?php echo e($m['reg_deadline'] ? date('M j, Y', strtotime($m['reg_deadline'])) : 'not set'); ?></span></td>
                <td class="c"><span class="mono"><?php echo num($m['regs']); ?></span><?php if ($m['slot_total']): ?><span class="sub">of <?php echo num($m['slot_total']); ?> slots</span><?php endif; ?></td>
                <td class="nw mono"><?php echo !$m['cats'] ? '—' : ($m['fee_min'] == $m['fee_max'] ? e(peso($m['fee_min'])) : e(peso($m['fee_min']) . ' – ' . peso($m['fee_max']))); ?></td>
                <td><?php echo event_badge($m); ?></td>
                <td class="r"><div class="acts">
                    <a class="icon-act" href="event_view.php?id=<?php echo $id; ?>" title="View" aria-label="View <?php echo e($m['marathon_name']); ?>"><?php echo ico('visibility'); ?></a>
                    <?php if ($m['status'] !== 'cancelled' && !event_locked($m)): ?><a class="icon-act" href="event_form.php?id=<?php echo $id; ?>" title="Edit" aria-label="Edit <?php echo e($m['marathon_name']); ?>"><?php echo ico('edit'); ?></a><?php endif; ?>
                    <a class="icon-act" href="registrations.php?event=<?php echo $id; ?>" title="Registrations" aria-label="Registrations"><?php echo ico('how_to_reg'); ?></a>
                    <a class="icon-act" href="finance.php?event=<?php echo $id; ?>" title="Financial overview" aria-label="Financial overview"><?php echo ico('payments'); ?></a>
                    <a class="icon-act" href="kits.php?event=<?php echo $id; ?>" title="Kit claiming" aria-label="Kit claiming"><?php echo ico('inventory_2'); ?></a>
                    <a class="icon-act" href="bibs.php?event=<?php echo $id; ?>" title="Bibs" aria-label="Bibs"><?php echo ico('confirmation_number'); ?></a>
                    <?php if (in_array($m['status'], ['published', 'cancelled'], true)): ?><a class="icon-act" href="announcements.php?event=<?php echo $id; ?>" title="Announcements" aria-label="Announcements"><?php echo ico('campaign'); ?></a><?php endif; ?>
                </div></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>