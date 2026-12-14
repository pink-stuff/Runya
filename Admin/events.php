<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../Runner/includes/geo.php';   // province > municipality > barangay lists
/** Shown when an event has no organizer of its own (poster names none), meaning the platform admin listed it. */
const ADMIN_ORGANIZER = 'Runya Admin';
require_admin();
$pdo = getDbConnection();

$errors = [];
$old = [];
$showForm = isset($_GET['new']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_guard('events.php');
    $act = $_POST['action'] ?? '';

    if ($act === 'create_event') {
        $old = $_POST; $showForm = true;
        $name  = trim($_POST['marathon_name'] ?? '');
        $venue = trim($_POST['venue_name'] ?? '');
        $brgy  = (int)($_POST['barangay_id'] ?? 0);
        $type  = trim($_POST['event_type'] ?? '') ?: 'Fun Run';
        $tba   = !empty($_POST['date_tba']);
        $status = ($_POST['status'] ?? '') === 'published' ? 'published' : 'draft';
        $fmt = 'Y-m-d\TH:i';

        if ($name === '' || strlen($name) > 150) $errors[] = 'Enter an event name (150 characters or fewer).';
        if ($venue === '' || strlen($venue) > 150) $errors[] = 'Enter the venue name (150 characters or fewer).';

        $loc = geo_resolve($pdo, (int)($_POST['province_id'] ?? 0), (int)($_POST['municipality_id'] ?? 0), $brgy);
        if ($loc) $loc = ['municipality_name' => $loc['municipality'], 'province_name' => $loc['province']];
        else $errors[] = 'Choose the province, city / municipality and barangay where the event is held.';

        $when = null;
        if ($tba) {
            $when = date('Y-12-31 00:00:00', strtotime('+1 year'));          // placeholder, same approach as the Kawajan seed
        } else {
            $d = DateTime::createFromFormat($fmt, $_POST['event_datetime'] ?? '');
            if (!$d) $errors[] = 'Enter the event date and start time, or tick "Date to be announced".';
            else {
                $when = $d->format('Y-m-d H:i:s');
                if ($when < date('Y-m-d 00:00:00', strtotime('tomorrow'))) $errors[] = 'The event must be tomorrow or later. Pick ' . date('M j, Y', strtotime('tomorrow')) . ' or later.';
            }
        }
        $deadline = null;
        if (trim($_POST['reg_deadline'] ?? '') !== '') {
            $d = DateTime::createFromFormat($fmt, $_POST['reg_deadline']);
            if (!$d) $errors[] = 'Registration deadline is not a valid date.';
            else {
                $deadline = $d->format('Y-m-d H:i:s');
                if (!$tba && $when && $deadline >= $when) $errors[] = 'Registration must close before the event start date and time (not at the same time or later).';
            }
        }
        $bibStart = (int)($_POST['bib_start'] ?? 1001);
        if ($bibStart < 1 || $bibStart > 900000) $errors[] = 'First bib number must be between 1 and 900000.';
        $fb = trim($_POST['facebook_url'] ?? '');
        if ($fb !== '' && !preg_match('~^https?://~i', $fb)) $errors[] = 'Facebook link must start with http:// or https://.';

        // race categories: blank rows are skipped
        $cats = []; $seen = [];
        foreach (($_POST['cat_km'] ?? []) as $i => $km) {
            $km = trim((string)$km); $fee = trim((string)($_POST['cat_fee'][$i] ?? '')); $slots = trim((string)($_POST['cat_slots'][$i] ?? ''));
            if ($km === '' && $fee === '' && $slots === '') continue;
            if (!is_numeric($km) || $km <= 0 || $km > 200) { $errors[] = 'Race ' . ($i + 1) . ': enter a distance in km (for example 5).'; continue; }
            if (!is_numeric($fee) || $fee < 0 || $fee > 100000) { $errors[] = 'Race ' . ($i + 1) . ': enter the registration fee in pesos.'; continue; }
            if ($slots !== '' && (!ctype_digit($slots) || (int)$slots < 1 || (int)$slots > 60000)) { $errors[] = 'Race ' . ($i + 1) . ': slots must be a whole number, or blank for unlimited.'; continue; }
            $label = rtrim(rtrim(number_format((float)$km, 3, '.', ''), '0'), '.') . 'KM';
            if (isset($seen[$label])) { $errors[] = "Two races are both $label. Each distance can only be listed once."; continue; }
            $seen[$label] = 1;
            $cats[] = [(float)$km, $label, (float)$fee, $slots === '' ? null : (int)$slots];
        }
        if (!$cats && !array_filter($errors, fn($m) => str_starts_with($m, 'Race'))) $errors[] = 'Add at least one race with a distance and fee.';

        // poster upload (optional)
        $posterPath = null;
        $up = $_FILES['poster'] ?? null;
        if ($up && $up['error'] !== UPLOAD_ERR_NO_FILE) {
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            $mime = $up['error'] === UPLOAD_ERR_OK ? (new finfo(FILEINFO_MIME_TYPE))->file($up['tmp_name']) : '';
            if ($up['error'] !== UPLOAD_ERR_OK) $errors[] = 'The poster could not be uploaded. Try a smaller file.';
            elseif ($up['size'] > 4 * 1024 * 1024) $errors[] = 'Poster must be 4 MB or smaller.';
            elseif (!isset($ext[$mime]) || !@getimagesize($up['tmp_name'])) $errors[] = 'Poster must be a JPG, PNG or WebP image.';
            else $posterExt = $ext[$mime];
        }

        if (!$errors) {
            if (isset($posterExt)) {
                $dir = __DIR__ . '/../Runner/assets/img/events';
                $file = 'event-' . bin2hex(random_bytes(6)) . '.' . $posterExt;
                if (is_dir($dir) && is_writable($dir) && move_uploaded_file($up['tmp_name'], "$dir/$file")) $posterPath = "assets/img/events/$file";
                else $errors[] = 'Couldn\'t save the poster. Check that Runner/assets/img/events is writable.';
            }
        }
        if (!$errors) {
            try {
                $pdo->beginTransaction();
                $pdo->prepare("INSERT INTO marathon (marathon_name, venue_name, barangay_id, event_datetime, status, event_type, tagline, poster_image, description, organizer, venue_area, reg_deadline, date_tba, time_tba, bib_start, facebook_url, register_note)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute([
                    $name, $venue, $brgy, $when, $status, $type, trim($_POST['tagline'] ?? '') ?: null, $posterPath,
                    trim($_POST['description'] ?? '') ?: null, trim($_POST['organizer'] ?? '') ?: null,
                    trim($_POST['venue_area'] ?? '') ?: ($loc['municipality_name'] . ', ' . $loc['province_name']),
                    $deadline, $tba ? 1 : 0, $tba ? 1 : 0, $bibStart, $fb ?: null, trim($_POST['register_note'] ?? '') ?: null]);
                $mid = (int)$pdo->lastInsertId();
                $ci = $pdo->prepare('INSERT INTO category (marathon_id, distance_km, label, reg_fee, slots, title) VALUES (?,?,?,?,?,?)');
                foreach ($cats as $i => [$km, $label, $fee, $slots]) $ci->execute([$mid, $km, $label, $fee, $slots, "$label $type"]);
                $pdo->commit();
                audit('event_create', 'events', "Created $status event: $name", $mid);
                flash('Event created as ' . $status . '.');
                header('Location: events.php'); exit;
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($posterPath) @unlink(__DIR__ . '/../Runner/' . $posterPath);
                $errors[] = 'The event couldn\'t be saved. Please check the details and try again.';
            }
        }
    } else {
        $id = (int)($_POST['id'] ?? 0);
        $to = ['publish' => 'published', 'unpublish' => 'draft', 'cancel' => 'cancelled'][$act] ?? null;
        if ($to) {
            $pdo->prepare('UPDATE marathon SET status=? WHERE marathon_id=?')->execute([$to, $id]);
            audit('event_' . $to, 'events', 'Event status set to ' . $to, $id);
            if ($to === 'published') $pdo->prepare('UPDATE marathon SET review_note = NULL WHERE marathon_id = ?')->execute([$id]);
            $o = $pdo->prepare('SELECT organizer_id, marathon_name FROM marathon WHERE marathon_id = ?'); $o->execute([$id]);
            if (($orow = $o->fetch()) && $orow['organizer_id'])
                notify_organizer((int)$orow['organizer_id'], $id, 'event', ['published' => 'Your event is now published: ', 'draft' => 'Event unpublished by the Admin: ', 'cancelled' => 'Event cancelled by the Admin: '][$to] . $orow['marathon_name'], null, 'event_view.php?id=' . $id);
            flash('Event updated: ' . ucfirst($to) . '.');
        }
        header('Location: events.php'); exit;
    }
}

$fStatus = in_array($_GET['status'] ?? '', ['pending_review', 'needs_revision', 'draft', 'published', 'ongoing', 'finished', 'cancelled'], true) ? $_GET['status'] : '';
// no end time is stored: ongoing = published and the race day is today or still to come (or not announced yet); finished = race day already passed
$ongoingSql  = "m.status = 'published' AND (m.date_tba = 1 OR DATE(m.event_datetime) >= CURDATE())";
$finishedSql = "m.status = 'published' AND m.date_tba = 0 AND DATE(m.event_datetime) < CURDATE()";
$statusCounts = $pdo->query('SELECT status, COUNT(*) FROM marathon GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
$statusCounts['ongoing'] = (int)$pdo->query("SELECT COUNT(*) FROM marathon m WHERE $ongoingSql")->fetchColumn();
$statusCounts['finished'] = (int)$pdo->query("SELECT COUNT(*) FROM marathon m WHERE $finishedSql")->fetchColumn();
$rows = $pdo->query("SELECT m.marathon_id, m.marathon_name, m.venue_name, m.poster_image, m.event_datetime, m.date_tba, m.reg_deadline, m.status, m.organizer, m.organizer_id, m.submitted_at, mu.municipality_name,
    (SELECT COUNT(*) FROM registration r WHERE r.marathon_id=m.marathon_id AND r.status='confirmed') paid,
    (SELECT COUNT(*) FROM registration r WHERE r.marathon_id=m.marathon_id AND r.status='pending' AND (r.reserved_until IS NULL OR r.reserved_until>=NOW())) pend,
    (SELECT COALESCE(SUM(r.amount_due),0) FROM registration r WHERE r.marathon_id=m.marathon_id AND r.status='confirmed') revenue,
    (SELECT GROUP_CONCAT(CONCAT(c.label,' ',IF(c.reg_fee=FLOOR(c.reg_fee),FORMAT(c.reg_fee,0),c.reg_fee)) ORDER BY c.distance_km SEPARATOR ' · ') FROM category c WHERE c.marathon_id=m.marathon_id) cats
  FROM marathon m JOIN barangay b ON b.barangay_id=m.barangay_id JOIN municipality mu ON mu.municipality_id=b.municipality_id"
  . ($fStatus === 'finished' ? " WHERE $finishedSql" : ($fStatus === 'ongoing' ? " WHERE $ongoingSql" : ($fStatus ? ' WHERE m.status = ' . $pdo->quote($fStatus) : ''))) . "
  ORDER BY (m.status='pending_review') DESC, m.date_tba, m.event_datetime DESC")->fetchAll();

$geoP = $geoM = $geoB = []; $selP = (int)($old['province_id'] ?? 0); $selM = (int)($old['municipality_id'] ?? 0); $selB = (int)($old['barangay_id'] ?? 0);
if ($showForm) {
    $geoP = geo_provinces($pdo);
    if ($selP) $geoM = geo_municipalities($pdo, $selP);
    if ($selM) $geoB = geo_barangays($pdo, $selM);
}
$v = fn(string $k, string $d = '') => e($old[$k] ?? $d);

$pageTitle = 'Events'; $active = 'events'; $welcome = 'Create, publish and monitor fun runs.';
require __DIR__ . '/includes/layout.php';
if ($m = flash()): ?><p class="note"><?= ico('info') ?><?= e($m) ?></p><?php endif; ?>

<?php if ($showForm): ?>
<section class="card">
  <div class="card-h"><h2><?= ico('add_circle') ?>Create event</h2><a href="events.php">Cancel</a></div>
  <?php foreach ($errors as $er): ?><p class="alert" role="alert"><?= ico('error') ?><?= e($er) ?></p><?php endforeach; ?>
  <form method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="action" value="create_event">
    <div class="form-grid">
      <div class="field full"><label for="n">Event name</label><input id="n" name="marathon_name" maxlength="150" required value="<?= $v('marathon_name') ?>" placeholder="e.g. Sogod Foundation Day Fun Run 2027"></div>
      <div class="field"><label for="t">Event type</label><input id="t" name="event_type" maxlength="40" value="<?= $v('event_type', 'Fun Run') ?>"><small>Fun Run, Trail Run, Charity Run…</small></div>
      <div class="field"><label for="o">Organizer</label><input id="o" name="organizer" maxlength="100" value="<?= $v('organizer') ?>"><small>Use the organizer named on the poster. Leave blank if none, and it shows as <?= e(ADMIN_ORGANIZER) ?>.</small></div>
      <div class="field full"><label for="tg">Tagline</label><input id="tg" name="tagline" maxlength="120" value="<?= $v('tagline') ?>" placeholder="Optional one-liner"></div>
      <div class="field full"><label for="d">Description</label><textarea id="d" name="description"><?= $v('description') ?></textarea></div>

      <div class="field"><label for="pv">Province</label>
        <select id="pv" name="province_id" required data-geo-level="province" data-geo-group="admin" data-geo-url="ajax/geo.php"><?= geo_options($geoP, $selP, 'Choose a province') ?></select></div>
      <div class="field"><label for="mu">City / Municipality</label>
        <select id="mu" name="municipality_id" required data-geo-level="municipality" data-geo-group="admin"<?= $selP ? '' : ' disabled' ?>><?= $selP ? geo_options($geoM, $selM, 'Choose a city / municipality') : '<option value="">Choose a province first</option>' ?></select></div>
      <div class="field"><label for="b">Barangay</label>
        <select id="b" name="barangay_id" required data-geo-level="barangay" data-geo-group="admin"<?= $selM ? '' : ' disabled' ?>><?= $selM ? geo_options($geoB, $selB, 'Choose a barangay') : '<option value="">Choose a city / municipality first</option>' ?></select></div>
      <div class="field"><label for="vn">Venue name</label><input id="vn" name="venue_name" maxlength="150" required value="<?= $v('venue_name') ?>" placeholder="e.g. Brgy. Hall"></div>
      <div class="field"><label for="dt">Date and start time</label><input id="dt" type="datetime-local" name="event_datetime" min="<?= date('Y-m-d', strtotime('tomorrow')) ?>T00:00" value="<?= $v('event_datetime') ?>"></div>
      <div class="field"><label for="rd">Registration deadline</label><input id="rd" type="datetime-local" name="reg_deadline" value="<?= $v('reg_deadline') ?>"><small>Optional.</small></div>
      <div class="field full"><label class="check"><input type="checkbox" name="date_tba" value="1"<?= !empty($old['date_tba']) ? ' checked' : '' ?>> Date to be announced (shows as TBA to runners)</label></div>

      <div class="field"><label for="po">Poster</label><input id="po" type="file" name="poster" accept="image/jpeg,image/png,image/webp"><small>JPG, PNG or WebP, up to 4 MB. Saved to the Runner portal's event images.</small></div>
      <div class="field"><label for="bs">First bib number</label><input id="bs" type="number" name="bib_start" min="1" value="<?= $v('bib_start', '1001') ?>"></div>
      <div class="field"><label for="fb">Facebook link</label><input id="fb" type="url" name="facebook_url" maxlength="255" value="<?= $v('facebook_url') ?>" placeholder="https://facebook.com/…"></div>
      <div class="field"><label for="st">Status</label>
        <select id="st" name="status"><option value="draft">Save as draft (hidden from runners)</option><option value="published"<?= ($old['status'] ?? '') === 'published' ? ' selected' : '' ?>>Publish now</option></select></div>
      <div class="field full"><label for="rn">Other ways to register</label><input id="rn" name="register_note" maxlength="500" value="<?= $v('register_note') ?>" placeholder="Optional: walk-in, Facebook page, QR form…"></div>

      <div class="field full"><label>Races</label>
        <div id="raceRows">
        <?php $nRows = max(4, count($old['cat_km'] ?? [])); for ($i = 0; $i < $nRows; $i++): ?>
          <div class="cat-row">
            <input type="number" step="0.001" min="0" name="cat_km[]" aria-label="Distance in km, race <?= $i + 1 ?>" placeholder="Distance (km)" value="<?= e($old['cat_km'][$i] ?? '') ?>">
            <input type="number" step="0.01" min="0" name="cat_fee[]" aria-label="Fee in pesos, race <?= $i + 1 ?>" placeholder="Fee (₱)" value="<?= e($old['cat_fee'][$i] ?? '') ?>">
            <input type="number" min="1" name="cat_slots[]" aria-label="Slots, race <?= $i + 1 ?>" placeholder="Slots (blank = unlimited)" value="<?= e($old['cat_slots'][$i] ?? '') ?>">
            <button type="button" class="icon-btn rm" aria-label="Remove race <?= $i + 1 ?>"><?= ico('close') ?></button>
          </div>
        <?php endfor; ?>
        </div>
        <div><button type="button" class="btn sm ghost" id="addRace"><?= ico('add') ?>Add race</button></div>
        <small>Fill one row per race, and use Add race for more. Names are made from the distance (5 becomes 5KM). Empty rows are ignored.</small></div>
    </div>
    <div class="form-actions"><button class="btn" type="submit">Create event</button><a class="btn ghost" href="events.php">Cancel</a></div>
  </form>
</section>
<?php endif; ?>

<?php if (!empty($statusCounts['pending_review']) && $fStatus !== 'pending_review'): ?>
<p class="note"><?= ico('rate_review') ?><span><b><?= (int)$statusCounts['pending_review'] ?></b> event<?= $statusCounts['pending_review'] == 1 ? ' is' : 's are' ?> waiting for your review. <a href="events.php?status=pending_review">Show them</a></span></p>
<?php endif; ?>
<section class="card">
  <div class="card-h"><h2><?= ico('event') ?>All events</h2>
    <span style="display:flex;align-items:center;gap:1rem"><span class="muted"><?= count($rows) ?> total</span><?php if (!$showForm): ?><a class="btn sm" href="events.php?new=1" style="color:#fff"><?= ico('add') ?>Create event</a><?php endif; ?></span></div>
  <nav class="tabs" aria-label="Filter events" style="margin:0 0 1rem">
    <?php foreach (['' => 'All', 'published' => 'Published', 'finished' => 'Finished', 'ongoing' => 'Ongoing', 'cancelled' => 'Cancelled', 'draft' => 'Draft', 'pending_review' => 'Pending review'] as $k => $l):
      $n = $k === '' ? array_sum(array_diff_key($statusCounts, ['finished' => 1, 'ongoing' => 1])) : (int)($statusCounts[$k] ?? 0); ?><a href="events.php<?= $k ? '?status=' . $k : '' ?>" class="<?= $fStatus === $k ? 'on' : '' ?>"><?= e($l) ?> (<?= $n ?>)</a><?php endforeach; ?>
  </nav>
  <div class="table-wrap"><table>
    <thead><tr><th>Event</th><th>Organizer</th><th>Date</th><th>Location</th><th>Categories (₱)</th><th>Paid</th><th>Pending</th><th>Revenue</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><div class="top-row" style="padding:0"><span class="thumb sm"<?= $r['poster_image'] ? ' style="background-image:url(' . e(poster($r['poster_image'])) . ')"' : '' ?>></span>
          <div><a href="event_view.php?id=<?= (int)$r['marathon_id'] ?>"><b><?= e($r['marathon_name']) ?></b></a><br><small class="muted"><?= e($r['venue_name']) ?></small></div></div></td>
        <td class="wrap"><?php if (trim((string)$r['organizer']) !== ''): ?><b><?= e($r['organizer']) ?></b><br><small class="muted"><?= ico('verified', 'sm') ?> Event organizer</small>
          <?php else: ?><b><?= e(ADMIN_ORGANIZER) ?></b><br><small class="muted"><?= ico('shield_person', 'sm') ?> Listed by admin, no organizer named</small><?php endif; ?></td>
        <td><?= $r['date_tba'] ? 'To be announced' : e(date('M j, Y', strtotime($r['event_datetime']))) ?></td>
        <td><?= e($r['municipality_name']) ?></td><td><?= e($r['cats'] ?: '—') ?></td>
        <td><?= (int)$r['paid'] ?></td><td><?= (int)$r['pend'] ?></td><td><?= peso($r['revenue']) ?></td>
        <td><span class="pill <?= chip_for($r['status']) ?>"><?= e(label_for($r['status'])) ?></span></td>
        <td class="acts"><a class="btn sm<?= $r['status'] === 'pending_review' ? '' : ' ghost' ?>" href="event_view.php?id=<?= (int)$r['marathon_id'] ?>"<?= $r['status'] === 'pending_review' ? ' style="color:#fff"' : '' ?>><?= $r['status'] === 'pending_review' ? 'Review' : 'View' ?></a>
          <a class="btn sm ghost" href="event_edit.php?id=<?= (int)$r['marathon_id'] ?>">Edit</a>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $r['marathon_id'] ?>">
          <?php if ($r['status'] !== 'published'): ?><button class="btn sm" name="action" value="publish" data-confirm="Publish this event?" data-confirm-text="It becomes visible to runners right away." data-confirm-btn="Publish" data-confirm-icon="question">Publish</button><?php endif; ?>
          <?php if ($r['status'] === 'published'): ?><button class="btn sm ghost" name="action" value="unpublish" data-confirm="Unpublish this event?" data-confirm-text="Runners will no longer see it. It goes back to draft." data-confirm-btn="Unpublish">Unpublish</button><?php endif; ?>
          <?php if ($r['status'] !== 'cancelled'): ?><button class="btn sm ghost" name="action" value="cancel" data-confirm="Cancel this event?" data-confirm-text="It will be marked as cancelled." data-confirm-btn="Cancel event" data-cancel-btn="Keep event" data-confirm-last="1">Cancel event</button><?php endif; ?>
        </form></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>
<?php if ($showForm): ?>
<script>
(function () {
  var wrap = document.getElementById('raceRows'), add = document.getElementById('addRace');
  if (!wrap || !add) return;
  function renumber() {
    wrap.querySelectorAll('.cat-row').forEach(function (row, i) {
      var n = i + 1, ins = row.querySelectorAll('input');
      ins[0].setAttribute('aria-label', 'Distance in km, race ' + n);
      ins[1].setAttribute('aria-label', 'Fee in pesos, race ' + n);
      ins[2].setAttribute('aria-label', 'Slots, race ' + n);
      row.querySelector('.rm').setAttribute('aria-label', 'Remove race ' + n);
    });
  }
  add.addEventListener('click', function () {
    var row = wrap.querySelector('.cat-row').cloneNode(true);
    row.querySelectorAll('input').forEach(function (i) { i.value = ''; });
    wrap.appendChild(row); renumber(); row.querySelector('input').focus();
  });
  wrap.addEventListener('click', function (e) {
    var btn = e.target.closest('.rm'); if (!btn) return;
    var row = btn.closest('.cat-row');
    if (wrap.querySelectorAll('.cat-row').length > 1) row.remove();
    else row.querySelectorAll('input').forEach(function (i) { i.value = ''; });
    renumber();
  });
})();
</script>
<?php endif; ?>
<?php if ($showForm): ?><script src="assets/js/geo.js"></script><?php endif; ?>
<?php require __DIR__ . '/includes/layout_end.php';