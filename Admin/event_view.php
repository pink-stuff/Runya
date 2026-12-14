<?php
/**
 * Admin: every detail of one event (including events organizers submitted for review), with the review actions:
 * approve & publish, ask the organizer for changes, edit, unpublish or cancel.
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_admin();
$pdo = getDbConnection();
$id  = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$self = 'event_view.php?id=' . $id;

$ev = $pdo->prepare("SELECT m.*, b.barangay_name, mu.municipality_name, pr.province_name
    FROM marathon m JOIN barangay b ON b.barangay_id = m.barangay_id JOIN municipality mu ON mu.municipality_id = b.municipality_id JOIN province pr ON pr.province_id = mu.province_id
    WHERE m.marathon_id = ?");
$ev->execute([$id]);
$m = $ev->fetch();
if (!$m) { flash('That event was not found.'); header('Location: events.php'); exit; }

/* ---------- review actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_guard($self);
    $act   = $_POST['action'] ?? '';
    $name  = $m['marathon_name'];
    $owner = $m['organizer_id'] ? (int)$m['organizer_id'] : null;
    if ($act === 'approve') {
        $pdo->prepare("UPDATE marathon SET status = 'published', review_note = NULL WHERE marathon_id = ?")->execute([$id]);
        audit('event_approve', 'events', 'Approved and published: ' . $name, $id);
        notify_organizer($owner, $id, 'event', 'Your event was approved: ' . $name, 'It is now published and visible to runners.', 'event_view.php?id=' . $id);
        flash('Event approved and published. The organizer was notified.');
    } elseif ($act === 'revise') {
        $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 1000);
        if ($note === '') { flash('Write what the organizer should change.'); header('Location: ' . $self); exit; }
        $pdo->prepare("UPDATE marathon SET status = 'needs_revision', review_note = ? WHERE marathon_id = ?")->execute([$note, $id]);
        audit('event_revise', 'events', 'Asked for changes: ' . $name . ' (' . mb_substr($note, 0, 120) . ')', $id);
        notify_organizer($owner, $id, 'event', 'Changes requested: ' . $name, mb_substr($note, 0, 250), 'event_view.php?id=' . $id);
        flash('Sent back to the organizer with your note.');
    } elseif (in_array($act, ['unpublish', 'cancel'], true)) {
        $to = $act === 'cancel' ? 'cancelled' : 'draft';
        $pdo->prepare('UPDATE marathon SET status = ? WHERE marathon_id = ?')->execute([$to, $id]);
        audit('event_' . $to, 'events', 'Event status set to ' . $to . ': ' . $name, $id);
        notify_organizer($owner, $id, 'event', ($act === 'cancel' ? 'Event cancelled by the Admin: ' : 'Event unpublished by the Admin: ') . $name, null, 'event_view.php?id=' . $id);
        flash('Event updated: ' . label_for($to) . '.');
    }
    header('Location: ' . $self); exit;
}

/* ---------- opening it from the bell / Notifications page clears the unread marker ---------- */
try {
    notif_read_table($pdo);
    $pdo->prepare("INSERT IGNORE INTO admin_notif_read (kind, ref_id) SELECT 'event', submission_id FROM event_submission WHERE marathon_id = ?")->execute([$id]);
} catch (Throwable $e) {}

/* ---------- everything else about the event ---------- */
$one = function (string $sql, array $a = []) use ($pdo) { $q = $pdo->prepare($sql); $q->execute($a); return $q->fetchAll(); };
$owner  = $m['organizer_id'] ? ($one('SELECT user_id, first_name, last_name, email, username, contact_number, organization FROM user WHERE user_id = ?', [$m['organizer_id']])[0] ?? null) : null;
$cats   = $one('SELECT c.*, (SELECT COUNT(*) FROM registration r WHERE r.category_id = c.category_id AND r.status = \'confirmed\') paid, (SELECT COUNT(*) FROM registration r WHERE r.category_id = c.category_id) regs FROM category c WHERE c.marathon_id = ? ORDER BY c.distance_km, c.category_id', [$id]);
$incl   = $one('SELECT DISTINCT i.inclusion_name FROM category_inclusion ci JOIN category c ON c.category_id = ci.category_id JOIN inclusion i ON i.inclusion_id = ci.inclusion_id WHERE c.marathon_id = ? ORDER BY i.inclusion_name', [$id]);
$prizes = [];
foreach ($one('SELECT p.category_id, p.division, p.cash_amount, r.rank_place FROM prize p JOIN `rank` r ON r.rank_id = p.rank_id JOIN category c ON c.category_id = p.category_id WHERE c.marathon_id = ? AND p.cash_amount IS NOT NULL ORDER BY r.rank_place', [$id]) as $pz)
    $prizes[$pz['category_id']][$pz['division']][] = $pz['rank_place'] . ['', 'st', 'nd', 'rd'][min((int)$pz['rank_place'], 3)] . ' ' . peso($pz['cash_amount']);
$secs = [];
foreach ($one('SELECT section_type, title, body, icon FROM marathon_section WHERE marathon_id = ? ORDER BY section_type, sort_order, section_id', [$id]) as $r) $secs[$r['section_type']][] = $r;
$sched  = $one('SELECT start_time, title, body, tag, is_highlight FROM marathon_schedule WHERE marathon_id = ? ORDER BY start_time, schedule_id', [$id]);
$media  = $one('SELECT image_path, caption FROM marathon_media WHERE marathon_id = ? ORDER BY sort_order, media_id', [$id]);
$history = [];
try { $history = $one('SELECT resubmission, created_at FROM event_submission WHERE marathon_id = ? ORDER BY created_at DESC, submission_id DESC LIMIT 10', [$id]); } catch (Throwable $e) {}

$dt  = fn($v) => $v ? date('M j, Y · g:i A', strtotime($v)) : '—';
$val = fn($v) => ($v === null || trim((string)$v) === '') ? '<span class="muted">—</span>' : e($v);
$txt = fn($v) => ($v === null || trim((string)$v) === '') ? '<span class="muted">—</span>' : nl2br(e($v));
$yes = fn($v) => $v ? 'Yes' : 'No';
$modeL = ['none' => 'Not offered', 'included' => 'Included', 'optional' => 'Optional add-on'];
$secL = ['highlight' => 'Highlights', 'entitlement' => 'Race kit entitlements', 'award' => 'Special awards', 'aid' => 'Aid stations', 'policy' => 'Safety and race rules'];
$when = $m['date_tba'] ? 'Date to be announced' : date('l, M j, Y', strtotime($m['event_datetime'])) . ($m['time_tba'] ? ' (start time to be announced)' : ' · ' . date('g:i A', strtotime($m['event_datetime'])));

$pageTitle = 'Event details'; $active = 'events'; $welcome = $m['marathon_name'];
require __DIR__ . '/includes/layout.php';
if ($f = flash()): ?><p class="note"><?= ico('info') ?><?= e($f) ?></p><?php endif; ?>
<style>
.ev-head{display:grid;grid-template-columns:200px 1fr;gap:1.4rem;align-items:start}
.ev-poster{width:100%;border-radius:var(--r-sm);border:1px solid var(--line);background:var(--surface-2);aspect-ratio:3/4;object-fit:cover;display:block}
.ev-poster.none{display:grid;place-items:center;color:var(--muted);font-size:13px}
.dl{display:grid;grid-template-columns:minmax(130px,190px) 1fr;gap:.55rem 1.2rem;margin:0}
.dl dt{font-weight:700;font-size:13px;color:var(--muted)}.dl dd{margin:0;font-size:14px;overflow-wrap:anywhere}
.gal{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:.9rem}
.gal figure{margin:0}.gal img{width:100%;aspect-ratio:3/4;object-fit:cover;border-radius:var(--r-sm);border:1px solid var(--line);display:block}
.gal figcaption{font-size:12px;color:var(--muted);margin-top:.3rem}
.rv{display:flex;flex-wrap:wrap;gap:.6rem;align-items:center}
.rv form{margin:0}
.revise{margin-top:.9rem;display:none;gap:.6rem}.revise.open{display:grid}
.revise textarea{font:inherit;font-size:14px;padding:.65rem .9rem;border:1.5px solid var(--line);border-radius:var(--r-sm);min-height:90px;width:100%}
.sec-list{margin:.2rem 0 0;padding-left:1.1rem}.sec-list li{margin:.35rem 0}
.rv-note{background:#fff0cc;border-radius:var(--r-sm);padding:.8rem 1rem;margin-bottom:1rem}
@media(max-width:760px){.ev-head{grid-template-columns:1fr}.dl{grid-template-columns:1fr}.dl dt{margin-top:.5rem}}
</style>

<p style="margin:0 0 1rem"><a href="events.php"><?= ico('arrow_back') ?> All events</a></p>

<section class="card">
  <div class="card-h"><h2><?= ico('rate_review') ?><?= $m['status'] === 'pending_review' ? 'Waiting for your review' : 'Review and actions' ?></h2>
    <span class="pill <?= chip_for($m['status']) ?>"><?= e(label_for($m['status'])) ?></span></div>
  <?php if ($m['status'] === 'pending_review'): ?><p class="muted" style="margin-top:0">Submitted <?= e($dt($m['submitted_at'])) ?><?= $owner ? ' by ' . e($owner['first_name'] . ' ' . $owner['last_name']) : '' ?>. Runners cannot see this event until you approve it.</p><?php endif; ?>
  <?php if ($m['status'] === 'needs_revision' && $m['review_note']): ?><div class="rv-note"><b>Your note to the organizer</b><br><?= nl2br(e($m['review_note'])) ?></div><?php endif; ?>
  <div class="rv">
    <?php if ($m['status'] !== 'published' && $m['status'] !== 'cancelled'): ?>
      <form method="post" data-confirm="Approve this event?" data-confirm-text="It will be published and visible to runners right away." data-confirm-btn="Approve and publish" data-confirm-icon="question"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><button class="btn" name="action" value="approve"><?= ico('check_circle') ?>Approve &amp; publish</button></form>
      <?php if ($owner): ?><button type="button" class="btn ghost" id="reviseBtn"><?= ico('edit_note') ?>Request changes</button><?php endif; ?>
    <?php endif; ?>
    <a class="btn ghost" href="event_edit.php?id=<?= $id ?>"><?= ico('edit') ?>Edit event</a>
    <?php if ($m['status'] === 'published'): ?>
      <form method="post" data-confirm="Unpublish this event?" data-confirm-text="Runners will no longer see it. It goes back to draft." data-confirm-btn="Unpublish"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><button class="btn ghost" name="action" value="unpublish">Unpublish</button></form>
    <?php endif; ?>
    <?php if ($m['status'] !== 'cancelled'): ?>
      <form method="post" data-confirm="Cancel this event?" data-confirm-text="It will be marked as cancelled." data-confirm-btn="Cancel event" data-cancel-btn="Keep event" data-confirm-last="1"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><button class="btn ghost" name="action" value="cancel">Cancel event</button></form>
    <?php endif; ?>
  </div>
  <?php if ($owner): ?>
  <form method="post" class="revise" id="reviseBox"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="revise">
    <label for="note"><b>What should the organizer change?</b></label>
    <textarea id="note" name="note" maxlength="1000" required placeholder="e.g. The poster is blurry and the registration deadline is after the event date."></textarea>
    <div><button class="btn" type="submit"><?= ico('send') ?>Send back to organizer</button></div>
  </form>
  <script>document.getElementById('reviseBtn')&&document.getElementById('reviseBtn').addEventListener('click',function(){var b=document.getElementById('reviseBox');b.classList.toggle('open');if(b.classList.contains('open'))document.getElementById('note').focus();});</script>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-h"><h2><?= ico('info') ?>Event information</h2></div>
  <div class="ev-head">
    <?php if ($m['poster_image']): ?><a href="<?= e(poster($m['poster_image'])) ?>" target="_blank" rel="noopener" title="Open the full poster"><img class="ev-poster" src="<?= e(poster($m['poster_image'])) ?>" alt="Event poster"></a>
    <?php else: ?><div class="ev-poster none">No poster uploaded</div><?php endif; ?>
    <dl class="dl">
      <dt>Event name</dt><dd><b><?= e($m['marathon_name']) ?></b></dd>
      <dt>Event type</dt><dd><?= $val($m['event_type']) ?></dd>
      <dt>Tagline</dt><dd><?= $val($m['tagline']) ?></dd>
      <dt>Description</dt><dd><?= $txt($m['description']) ?></dd>
      <dt>Organizer shown</dt><dd><?= $val($m['organizer']) ?></dd>
      <dt>Contact email</dt><dd><?= $val($m['contact_email']) ?></dd>
      <dt>Contact phone</dt><dd><?= $val($m['contact_phone']) ?></dd>
      <dt>Facebook link</dt><dd><?php if ($m['facebook_url']): ?><a href="<?= e($m['facebook_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($m['facebook_url']) ?></a><?php else: ?><span class="muted">—</span><?php endif; ?></dd>
      <dt>Registration note</dt><dd><?= $txt($m['register_note']) ?></dd>
    </dl>
  </div>
</section>

<div class="grid g2">
<section class="card">
  <div class="card-h"><h2><?= ico('location_on') ?>Location and schedule</h2></div>
  <dl class="dl">
    <dt>Date and time</dt><dd><?= e($when) ?></dd>
    <dt>Registration opens</dt><dd><?= e($dt($m['reg_opens'])) ?></dd>
    <dt>Registration deadline</dt><dd><?= e($dt($m['reg_deadline'])) ?></dd>
    <dt>Venue</dt><dd><?= e($m['venue_name']) ?></dd>
    <dt>Barangay</dt><dd><?= e($m['barangay_name']) ?></dd>
    <dt>City / municipality</dt><dd><?= e($m['municipality_name']) ?></dd>
    <dt>Province</dt><dd><?= e($m['province_name']) ?></dd>
    <dt>Start location</dt><dd><?= $val($m['start_location']) ?></dd>
    <dt>Start-time caption</dt><dd><?= $val($m['assembly_note']) ?></dd>
    <dt>Bag drop</dt><dd><?= $val($m['bag_drop_note']) ?></dd>
    <dt>Route</dt><dd><?= $val(trim(($m['route_title'] ?? '') . ($m['route_km'] !== null ? ' (' . rtrim(rtrim(number_format((float)$m['route_km'], 2), '0'), '.') . ' km)' : ''))) ?></dd>
  </dl>
</section>
<section class="card">
  <div class="card-h"><h2><?= ico('tune') ?>Registration settings</h2></div>
  <dl class="dl">
    <dt>First bib number</dt><dd><?= (int)$m['bib_start'] ?></dd>
    <dt>Shirt sizes</dt><dd><?= $val(str_replace(',', ', ', (string)$m['shirt_sizes'])) ?></dd>
    <dt>Singlet name</dt><dd><?= $val($m['singlet_label']) ?></dd>
    <dt>Shirt name</dt><dd><?= $val($m['shirt_label']) ?></dd>
    <dt>Resident rate label</dt><dd><?= $val($m['resident_label']) ?></dd>
    <dt>Requirements</dt><dd><?= $txt($m['requirements']) ?></dd>
    <dt>Payment instructions</dt><dd><?= $txt($m['payment_instructions']) ?></dd>
    <dt>Kit claiming</dt><dd><?= $val($m['kit_claim_note']) ?></dd>
    <dt>Kit inclusions</dt><dd><?php if ($incl): foreach ($incl as $i): ?><span class="pill" style="margin:0 .25rem .25rem 0"><?= e($i['inclusion_name']) ?></span><?php endforeach; else: ?><span class="muted">—</span><?php endif; ?></dd>
  </dl>
</section>
</div>

<section class="card">
  <div class="card-h"><h2><?= ico('route') ?>Race categories</h2><span class="muted"><?= count($cats) ?> total</span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Category</th><th>Distance</th><th>Fee</th><th>Slots</th><th>Registered</th><th>Singlet</th><th>Shirt</th><th>Other</th><th>Cash prizes</th></tr></thead><tbody>
    <?php foreach ($cats as $c): $pz = $prizes[$c['category_id']] ?? []; ?>
      <tr>
        <td class="wrap"><b><?= e($c['label']) ?></b><?php if ($c['title'] && $c['title'] !== $c['label']): ?><br><small class="muted"><?= e($c['title']) ?></small><?php endif; ?><?php if ($c['summary']): ?><br><small class="muted"><?= e($c['summary']) ?></small><?php endif; ?></td>
        <td><?= e(rtrim(rtrim(number_format((float)$c['distance_km'], 3), '0'), '.')) ?> km</td>
        <td><?= peso($c['reg_fee']) ?><?php if ($c['regular_fee'] !== null): ?><br><small class="muted">regular <?= peso($c['regular_fee']) ?></small><?php endif; ?><?php if ($c['resident_fee'] !== null): ?><br><small class="muted">resident <?= peso($c['resident_fee']) ?></small><?php endif; ?></td>
        <td><?= $c['slots'] === null ? 'Unlimited' : (int)$c['slots'] ?><?php if ((int)$c['slots_offline']): ?><br><small class="muted"><?= (int)$c['slots_offline'] ?> offline</small><?php endif; ?></td>
        <td><?= (int)$c['regs'] ?> (<?= (int)$c['paid'] ?> paid)</td>
        <td><?= e($modeL[$c['singlet_mode']] ?? $c['singlet_mode']) ?><?= $c['singlet_mode'] === 'optional' ? ' +' . peso($c['singlet_fee']) : '' ?></td>
        <td><?= e($modeL[$c['shirt_mode']] ?? $c['shirt_mode']) ?><?= $c['shirt_mode'] === 'optional' ? ' +' . peso($c['shirt_fee']) : '' ?></td>
        <td class="wrap"><small><?= $c['tier_label'] ? 'Badge: ' . e($c['tier_label']) . '<br>' : '' ?><?= $c['gun_start'] ? 'Gun start ' . e(substr($c['gun_start'], 0, 5)) . '<br>' : '' ?><?= $c['wave_no'] ? 'Wave ' . (int)$c['wave_no'] . '<br>' : '' ?><?= $c['is_popular'] ? 'Most popular' : '' ?></small></td>
        <td class="wrap"><small><?php if ($pz): foreach (['overall' => 'Overall', 'female' => 'Female', 'male' => 'Male'] as $dv => $dl): if (!empty($pz[$dv])): ?><b><?= $dl ?>:</b> <?= e(implode(', ', $pz[$dv])) ?><br><?php endif; endforeach; else: ?><span class="muted">—</span><?php endif; ?></small></td>
      </tr>
    <?php endforeach; if (!$cats): ?><tr><td colspan="9" class="muted">No categories yet.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>

<?php if ($media || $m['schedule_image']): ?>
<section class="card">
  <div class="card-h"><h2><?= ico('image') ?>Posters and photos</h2></div>
  <div class="gal">
    <?php foreach ($media as $i => $md): ?><figure><a href="<?= e(poster($md['image_path'])) ?>" target="_blank" rel="noopener"><img src="<?= e(poster($md['image_path'])) ?>" alt="Official poster <?= $i + 1 ?>"></a><figcaption>Official poster <?= $i + 1 ?><?= $md['caption'] ? ': ' . e($md['caption']) : '' ?></figcaption></figure><?php endforeach; ?>
    <?php if ($m['schedule_image']): ?><figure><a href="<?= e(poster($m['schedule_image'])) ?>" target="_blank" rel="noopener"><img src="<?= e(poster($m['schedule_image'])) ?>" alt="Schedule photo"></a><figcaption>Schedule of activities photo</figcaption></figure><?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($sched): ?>
<section class="card">
  <div class="card-h"><h2><?= ico('schedule') ?>Schedule of activities</h2></div>
  <div class="table-wrap"><table><thead><tr><th>Time</th><th>Activity</th><th>Tag</th><th>Details</th></tr></thead><tbody>
    <?php foreach ($sched as $r): ?><tr><td><?= e(substr($r['start_time'], 0, 5)) ?></td><td><b><?= e($r['title']) ?></b><?= $r['is_highlight'] ? ' <span class="pill warn">Highlight</span>' : '' ?></td><td><?= $val($r['tag']) ?></td><td class="wrap"><?= $val($r['body']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>
<?php endif; ?>

<?php if ($secs): ?>
<section class="card">
  <div class="card-h"><h2><?= ico('emoji_events') ?>Event page content</h2></div>
  <dl class="dl">
    <?php foreach ($secL as $t => $label): if (empty($secs[$t])) continue; ?>
      <dt><?= e($label) ?></dt><dd><ul class="sec-list"><?php foreach ($secs[$t] as $r): ?><li><b><?= e($r['title']) ?></b><?= $r['body'] ? ' — ' . e($r['body']) : '' ?></li><?php endforeach; ?></ul></dd>
    <?php endforeach; ?>
  </dl>
</section>
<?php endif; ?>

<section class="card">
  <div class="card-h"><h2><?= ico('badge') ?>Submitted by</h2></div>
  <dl class="dl">
    <?php if ($owner): ?>
      <dt>Organizer</dt><dd><b><?= e($owner['first_name'] . ' ' . $owner['last_name']) ?></b></dd>
      <dt>Organization</dt><dd><?= $val($owner['organization']) ?></dd>
      <dt>Account email</dt><dd><?= e($owner['email']) ?></dd>
      <dt>Username</dt><dd><?= $val($owner['username']) ?></dd>
      <dt>Contact number</dt><dd><?= $val($owner['contact_number']) ?></dd>
    <?php else: ?><dt>Organizer</dt><dd><?= 'Runya Admin' ?> <span class="muted">(listed by the admin, no organizer account)</span></dd><?php endif; ?>
    <dt>Submitted for review</dt><dd><?= e($dt($m['submitted_at'])) ?></dd>
    <dt>Created</dt><dd><?= e($dt($m['created_at'])) ?></dd>
    <dt>Last updated</dt><dd><?= e($dt($m['updated_at'])) ?></dd>
    <?php if ($history): ?><dt>Submission history</dt><dd><?php foreach ($history as $h): ?><?= e($dt($h['created_at'])) ?> · <?= $h['resubmission'] ? 'resubmitted after changes' : 'submitted' ?><br><?php endforeach; ?></dd><?php endif; ?>
  </dl>
</section>
<?php require __DIR__ . '/includes/layout_end.php';