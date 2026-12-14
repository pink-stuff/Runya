<?php
require_once __DIR__ . '/includes/stats.php';
$me  = require_org();
$pdo = getDbConnection();
$id  = (int)($_GET['id'] ?? 0);
$ev  = require_event($id);

$loc = $pdo->prepare('SELECT bg.barangay_name, mu.municipality_name FROM barangay bg JOIN municipality mu ON mu.municipality_id = bg.municipality_id WHERE bg.barangay_id = ?');
$loc->execute([$ev['barangay_id']]);
$loc = $loc->fetch() ?: ['barangay_name' => '', 'municipality_name' => ''];

$cs = $pdo->prepare(
    'SELECT c.*, (SELECT COUNT(*) FROM registration r WHERE r.category_id = c.category_id AND r.status <> "cancelled") AS regs,
            (SELECT COUNT(*) FROM registration r WHERE r.category_id = c.category_id AND r.status = "confirmed") AS paid
       FROM category c WHERE c.marathon_id = ? ORDER BY c.distance_km'
);
$cs->execute([$id]);
$cats = $cs->fetchAll();

$inc = $pdo->prepare('SELECT DISTINCT i.inclusion_name FROM category_inclusion ci JOIN category c ON c.category_id = ci.category_id JOIN inclusion i ON i.inclusion_id = ci.inclusion_id WHERE c.marathon_id = ? ORDER BY i.inclusion_name');
$inc->execute([$id]);
$inclusions = $inc->fetchAll(PDO::FETCH_COLUMN);

$fin  = finance_totals($pdo, $id);
$race = race_day_totals($pdo, $id);
$regs = array_sum(array_column($cats, 'regs'));

$anns = $pdo->prepare('SELECT COUNT(*) FROM announcement WHERE marathon_id = ? AND status = "published"');
$anns->execute([$id]);
$annCount = (int)$anns->fetchColumn();

$flow = ['draft' => 'Draft', 'pending_review' => 'Pending review', 'published' => 'Published'];
$order = ['draft' => 1, 'needs_revision' => 1, 'pending_review' => 2, 'published' => 3, 'cancelled' => 3];
$cur = $order[$ev['status']] ?? 1;
$canEdit = !in_array($ev['status'], ['pending_review', 'cancelled'], true) && !event_locked($ev);

$pageTitle = $ev['marathon_name'];
$active = 'events';
include __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <div><a class="back-link" href="events.php"><?php echo ico('arrow_back'); ?> My events</a>
        <h1 style="margin-top:.4rem"><?php echo e($ev['marathon_name']); ?></h1></div>
    <div class="head-actions">
        <?php if ($canEdit): ?><a class="btn btn-ghost" href="event_form.php?id=<?php echo $id; ?>"><?php echo ico('edit'); ?> Edit</a><?php endif; ?>
        <?php if (in_array($ev['status'], ['draft', 'needs_revision'], true)): ?>
            <form method="post" action="event_action.php" data-confirm="Submit for review?" data-confirm-text="The Admin will check the event and either publish it or ask for changes." data-confirm-btn="Submit" data-confirm-icon="question">
                <?php echo csrf_field(); ?><input type="hidden" name="id" value="<?php echo $id; ?>"><input type="hidden" name="do" value="submit">
                <button class="btn btn-pink" type="submit"><?php echo ico('send'); ?> Submit for review</button></form>
        <?php elseif ($ev['status'] === 'pending_review'): ?>
            <a class="btn btn-ghost" href="event_form.php?id=<?php echo $id; ?>"><?php echo ico('edit'); ?> Edit submission</a>
            <form method="post" action="event_action.php" data-confirm="Withdraw from review?" data-confirm-text="The event goes back to draft so you can edit it." data-confirm-btn="Withdraw">
                <?php echo csrf_field(); ?><input type="hidden" name="id" value="<?php echo $id; ?>"><input type="hidden" name="do" value="withdraw">
                <button class="btn btn-ghost" type="submit">Withdraw submission</button></form>
        <?php endif; ?>
    </div>
</div>

<?php if ($ev['status'] === 'needs_revision'): ?>
<div class="note-box pink"><?php echo ico('rate_review'); ?><div><b>The Admin asked for changes</b><p><?php echo $ev['review_note'] ? nl2br(e($ev['review_note'])) : 'Review the event details, update them, then submit again.'; ?></p></div></div>
<?php elseif ($ev['status'] === 'pending_review'): ?>
<div class="note-box"><?php echo ico('hourglass_top'); ?><div><b>Waiting for Admin approval</b><p>Submitted <?php echo e(ago($ev['submitted_at'])); ?>. Runners cannot see this event until it is approved.</p></div></div>
<?php elseif ($ev['status'] === 'draft'): ?>
<div class="note-box cyan"><?php echo ico('edit_note'); ?><div><b>This event is a draft</b><p>Only you can see it. Submit it for review when the details, poster and categories are ready.</p></div></div>
<?php endif; ?>

<section class="panel">
    <div class="ev-hero">
        <div class="poster"><?php echo $ev['poster_image'] ? '<img src="' . e(poster_url($ev['poster_image'])) . '" alt="Poster for ' . e($ev['marathon_name']) . '">' : '<div class="poster-fallback poster-night">' . e($ev['marathon_name']) . '</div>'; ?></div>
        <div>
            <div style="display:flex;gap:.6rem;align-items:center;flex-wrap:wrap;margin-bottom:.9rem"><?php echo event_badge($ev); ?><?php if ($ev['event_type']) echo badge($ev['event_type'], 'cyan'); ?></div>
            <div class="steps" aria-label="Review progress">
                <?php $n = 0; foreach ($flow as $k => $l): $n++; $cls = $ev['status'] === 'cancelled' ? '' : ($n < $cur || $ev['status'] === 'published' ? 'done' : ($n === $cur ? 'now' : '')); ?>
                    <?php if ($n > 1) echo '<span class="sep"></span>'; ?>
                    <span class="st <?php echo $cls; ?>"><i><?php echo $cls === 'done' ? '✓' : $n; ?></i><?php echo e($l); ?></span>
                <?php endforeach; ?>
            </div>
            <?php if ($ev['tagline']): ?><p style="margin-top:1rem;font-weight:600"><?php echo e($ev['tagline']); ?></p><?php endif; ?>
            <?php if ($ev['description']): ?><p style="margin-top:.5rem;color:#475569;white-space:pre-line;max-width:48rem"><?php echo e($ev['description']); ?></p><?php endif; ?>
            <dl class="ev-meta">
                <div><dt>Date</dt><dd><?php echo e(!empty($ev['date_tba']) ? 'To be announced' : date('l, F j, Y', strtotime($ev['event_datetime']))); ?></dd></div>
                <div><dt>Start time</dt><dd><?php echo e(!empty($ev['time_tba']) || !empty($ev['date_tba']) ? 'To be announced' : date('g:i A', strtotime($ev['event_datetime']))); ?></dd></div>
                <div><dt>Venue</dt><dd><?php echo e($ev['venue_name']); ?></dd></div>
                <div><dt>Municipality</dt><dd><?php echo e($loc['barangay_name'] . ', ' . $loc['municipality_name']); ?></dd></div>
                <div><dt>Registration</dt><dd><?php echo e(($ev['reg_opens'] ? date('M j', strtotime($ev['reg_opens'])) . ' to ' : 'Until ') . ($ev['reg_deadline'] ? date('M j, Y g:i A', strtotime($ev['reg_deadline'])) : 'not set')); ?></dd></div>
                <div><dt>Contact</dt><dd><?php echo e(trim(($ev['contact_email'] ?: '') . ' ' . ($ev['contact_phone'] ?: '')) ?: '—'); ?></dd></div>
                <div><dt>Bib numbers</dt><dd>From <?php echo e($ev['bib_start']); ?></dd></div>
                <div><dt>Organizer</dt><dd><?php echo e($ev['organizer'] ?: org_name($me)); ?></dd></div>
            </dl>
        </div>
    </div>
</section>

<section class="kpis" style="grid-template-columns:repeat(5,minmax(0,1fr))">
    <div class="kpi"><span class="icon-chip pink"><?php echo ico('how_to_reg'); ?></span><b><?php echo num($regs); ?></b><span>Registrations</span></div>
    <div class="kpi"><span class="icon-chip green"><?php echo ico('payments'); ?></span><b><?php echo e(peso($fin['gross'])); ?></b><span>Fees collected</span></div>
    <div class="kpi"><span class="icon-chip amber"><?php echo ico('hourglass_top'); ?></span><b><?php echo e(peso($fin['pending'])); ?></b><span>Pending</span></div>
    <div class="kpi"><span class="icon-chip violet"><?php echo ico('inventory_2'); ?></span><b><?php echo num($race['claimed']); ?>/<?php echo num($race['eligible']); ?></b><span>Kits claimed</span></div>
    <div class="kpi"><span class="icon-chip"><?php echo ico('confirmation_number'); ?></span><b><?php echo num($race['bibs']); ?>/<?php echo num($race['eligible']); ?></b><span>Bibs generated</span></div>
</section>

<section class="grid-2">
    <div class="panel flush">
        <div class="panel-head"><h2>Categories and fees</h2></div>
        <div class="table-wrap"><table class="tbl">
            <thead><tr><th>Category</th><th class="r">Fee</th><th class="c">Registered</th><th class="c">Slots left</th><th>Add-ons</th></tr></thead>
            <tbody>
            <?php foreach ($cats as $c): $left = $c['slots'] === null ? null : max(0, (int)$c['slots'] - (int)$c['slots_offline'] - (int)$c['regs']); ?>
                <tr>
                    <td><span class="name"><?php echo e($c['label']); ?></span><span class="sub"><?php echo e(rtrim(rtrim(number_format($c['distance_km'], 2), '0'), '.')); ?> km</span></td>
                    <td class="r mono"><?php echo e(peso($c['reg_fee'])); ?></td>
                    <td class="c mono"><?php echo num($c['regs']); ?></td>
                    <td class="c"><?php echo $left === null ? 'Unlimited' : ($left === 0 ? badge('Full', 'red') : '<span class="mono">' . num($left) . '</span>'); ?></td>
                    <td style="font-size:13px;color:var(--muted)"><?php
                        $a = [];
                        if ($c['singlet_mode'] !== 'none') $a[] = 'Singlet ' . ($c['singlet_mode'] === 'included' ? 'included' : '+' . peso($c['singlet_fee']));
                        if ($c['shirt_mode'] !== 'none')   $a[] = 'Shirt ' . ($c['shirt_mode'] === 'included' ? 'included' : '+' . peso($c['shirt_fee']));
                        echo e($a ? implode(' · ', $a) : '—'); ?></td>
                </tr>
            <?php endforeach; if (!$cats): ?><tr><td colspan="5"><div class="empty" style="padding:1.5rem"><b>No categories yet</b><p>Add at least one in Edit.</p></div></td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>

    <div class="panel">
        <div class="panel-head"><h2>Manage this event</h2></div>
        <div class="quick">
            <a href="registrations.php?event=<?php echo $id; ?>"><?php echo ico('how_to_reg'); ?> Registrations</a>
            <a href="participants.php?event=<?php echo $id; ?>"><?php echo ico('groups'); ?> Participants</a>
            <a href="finance.php?event=<?php echo $id; ?>"><?php echo ico('payments'); ?> Financial overview</a>
            <a href="kits.php?event=<?php echo $id; ?>"><?php echo ico('inventory_2'); ?> Kit claiming</a>
            <a href="bibs.php?event=<?php echo $id; ?>"><?php echo ico('confirmation_number'); ?> Bibs</a>
            <?php if (in_array($ev['status'], ['published', 'cancelled'], true)): ?><a href="announcements.php?event=<?php echo $id; ?>"><?php echo ico('campaign'); ?> Announcements<?php echo $annCount ? ' (' . $annCount . ')' : ''; ?></a><?php endif; ?>
        </div>
        <?php if ($inclusions): ?><p class="lbl-t" style="margin:1.25rem 0 .5rem">Kit inclusions</p><div class="checks"><?php foreach ($inclusions as $i) echo '<span class="badge badge-cyan">' . e($i) . '</span>'; ?></div><?php endif; ?>
        <?php if ($ev['kit_claim_note']): ?><p style="margin-top:.9rem;font-size:13.5px;color:var(--muted)"><?php echo e($ev['kit_claim_note']); ?></p><?php endif; ?>
        <?php if ($ev['status'] === 'published'): ?><p style="margin-top:1rem"><a class="link-more" href="<?php echo e(RUNNER_URL); ?>event_details.php?id=<?php echo $id; ?>" target="_blank" rel="noopener">View public event page</a></p><?php endif; ?>
        <?php if ($ev['status'] === 'published' && (!empty($ev['date_tba']) || strtotime($ev['event_datetime']) > time())): ?>
            <form method="post" action="event_action.php" style="margin-top:1.25rem" data-confirm="Cancel this event?" data-confirm-text="Runners will no longer see it. Refunds are handled by the Admin, so contact them if runners have paid." data-confirm-input="Reason for cancelling (shown in the audit log)" data-confirm-btn="Cancel event">
                <?php echo csrf_field(); ?><input type="hidden" name="id" value="<?php echo $id; ?>"><input type="hidden" name="do" value="cancel"><input type="hidden" name="reason" value="">
                <button class="btn btn-danger btn-sm" type="submit">Cancel event</button></form>
        <?php endif; ?>
        <?php if ($ev['status'] === 'draft' && !$regs): ?>
            <form method="post" action="event_action.php" style="margin-top:1.25rem" data-confirm="Delete this draft?" data-confirm-text="This cannot be undone." data-confirm-btn="Delete draft">
                <?php echo csrf_field(); ?><input type="hidden" name="id" value="<?php echo $id; ?>"><input type="hidden" name="do" value="delete">
                <button class="btn btn-danger btn-sm" type="submit"><?php echo ico('delete'); ?> Delete draft</button></form>
        <?php endif; ?>
    </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>