<?php
require_once __DIR__ . '/includes/stats.php';
require_once __DIR__ . '/includes/lists.php';
$me  = require_org();
$pdo = getDbConnection();

function ann_state(array $a): array
{
    $now = time();
    if ($a['status'] === 'archived') return ['Archived', 'grey'];
    if ($a['status'] === 'draft') return ['Draft', 'amber'];
    if ($a['publish_at'] && strtotime($a['publish_at']) > $now) return ['Scheduled', 'violet'];
    if ($a['expires_at'] && strtotime($a['expires_at']) < $now) return ['Expired', 'grey'];
    return ['Live', 'green'];
}

/** Only live events can have announcements: published ones, and cancelled ones (so runners can be told). Drafts, events under review and events needing revision cannot. */
function announceable(array $m): bool
{
    return in_array($m['status'], ['published', 'cancelled'], true);
}
$allEvents = my_events_simple($pdo);
$announceIds = array_map(fn($m) => (int)$m['marathon_id'], array_filter($allEvents, 'announceable'));

/** Tell the Admin (bell + Notifications page) that an organizer published an announcement. Nobody else is notified. */
function notify_admin_announcement(PDO $pdo, int $announcementId, ?int $marathonId, string $title, int $organizerId): void
{
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS organizer_announcement_notice (
            notice_id INT PRIMARY KEY AUTO_INCREMENT, announcement_id INT DEFAULT NULL, marathon_id INT DEFAULT NULL, organizer_id INT DEFAULT NULL,
            title VARCHAR(150) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_annotice (marathon_id)
        ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4');
        $pdo->prepare('INSERT INTO organizer_announcement_notice (announcement_id, marathon_id, organizer_id, title) VALUES (?,?,?,?)')
            ->execute([$announcementId, $marathonId, $organizerId, mb_substr($title, 0, 150)]);
    } catch (Throwable $e) {
    }
}

/* ---------- actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post();
    $do = (string)($_POST['do'] ?? 'save');
    $aid = (int)($_POST['announcement_id'] ?? 0);
    $own = null;
    if ($aid) {
        $q = $pdo->prepare('SELECT a.* FROM announcement a JOIN marathon m ON m.marathon_id = a.marathon_id WHERE a.announcement_id = ? AND ' . scope('m'));
        $q->execute([$aid]);
        $own = $q->fetch();
        if (!$own) { flash('That announcement was not found in your events.', 'error'); redirect('announcements.php'); }
    }
    $backUrl = 'announcements.php' . (!empty($_POST['filter_event']) ? '?event=' . (int)$_POST['filter_event'] : '');

    if ($do === 'delete' && $own) {
        $pdo->prepare('DELETE FROM announcement WHERE announcement_id = ?')->execute([$aid]);
        delete_upload($own['attachment_path']);
        audit('announcement.delete', 'announcement', $aid, (int)$own['marathon_id'], 'Deleted announcement "' . $own['title'] . '"');
        flash('Announcement deleted.');
        redirect($backUrl);
    }
    if (in_array($do, ['archive', 'publish'], true) && $own) {
        if ($do === 'publish' && !in_array((int)$own['marathon_id'], $announceIds, true)) {
            flash('This event is not published yet, so its announcements cannot be published.', 'error');
            redirect($backUrl);
        }
        $new = $do === 'archive' ? 'archived' : 'published';
        $pdo->prepare('UPDATE announcement SET status = ?, publish_at = IF(? = "published" AND publish_at IS NULL, NOW(), publish_at) WHERE announcement_id = ?')->execute([$new, $new, $aid]);
        if ($new === 'published' && $own['status'] !== 'published') notify_admin_announcement($pdo, $aid, (int)$own['marathon_id'], (string)$own['title'], (int)$me['user_id']);
        audit('announcement.' . $do, 'announcement', $aid, (int)$own['marathon_id'], ucfirst($do) . 'ed announcement "' . $own['title'] . '"');
        flash($do === 'archive' ? 'Announcement archived.' : 'Announcement published.');
        redirect($backUrl);
    }

    // save (create / edit)
    $evId = (int)($_POST['marathon_id'] ?? 0);
    $ev = in_array($evId, $announceIds, true) ? $evId : 0;
    $evOwned = in_array($evId, my_event_ids(), true);
    $title = post_str('title', 150);
    $msg = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 3000);
    $aud = in_array($_POST['audience'] ?? '', ['everyone', 'registered', 'unclaimed_kits'], true) ? $_POST['audience'] : 'everyone';
    $status = in_array($_POST['status'] ?? '', ['draft', 'published'], true) ? $_POST['status'] : 'draft';
    $pub = trim((string)($_POST['publish_at'] ?? '')); $exp = trim((string)($_POST['expires_at'] ?? ''));
    $pubTs = $pub !== '' ? strtotime($pub) : false; $expTs = $exp !== '' ? strtotime($exp) : false;

    $err = '';
    if (!$ev && $evOwned) $err = 'Announcements can only be made for published events. Publish this event first (it must be approved by the Admin).';
    elseif (!$ev) $err = 'Choose one of your events.';
    elseif ($title === '') $err = 'Add a title.';
    elseif (mb_strlen($msg) < 5) $err = 'Write the announcement message.';
    elseif ($pubTs && $expTs && $expTs <= $pubTs) $err = 'The expiry date must be after the publish date.';

    $attach = null;
    if (!$err && !empty($_FILES['attachment']['name'])) {
        $f = $_FILES['attachment'];
        if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 3_000_000) $err = 'The attachment must be under 3 MB.';
        else {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
            $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
            if (!$ext) $err = 'Attach a PDF, JPG, PNG or WebP file.';
            else {
                $dir = __DIR__ . '/../Runner/uploads/announcements';
                if (!is_dir($dir)) @mkdir($dir, 0775, true);
                $name = bin2hex(random_bytes(10)) . '.' . $ext;
                if (move_uploaded_file($f['tmp_name'], "$dir/$name")) $attach = 'uploads/announcements/' . $name; else $err = 'Could not save the attachment.';
            }
        }
    }
    if ($err) { flash($err, 'error'); redirect($backUrl); }

    $pubSql = $pubTs ? date('Y-m-d H:i:s', $pubTs) : null;
    if ($status === 'published' && !$pubSql) $pubSql = date('Y-m-d H:i:s');
    $expSql = $expTs ? date('Y-m-d H:i:s', $expTs) : null;
    if ($own) {
        $removeOld = $attach && $own['attachment_path'];
        $pdo->prepare('UPDATE announcement SET marathon_id=?, title=?, message=?, audience=?, publish_at=?, expires_at=?, status=?, attachment_path=COALESCE(?, attachment_path) WHERE announcement_id=?')
            ->execute([$ev, $title, $msg, $aud, $pubSql, $expSql, $status, $attach, $aid]);
        if ($removeOld) delete_upload($own['attachment_path']);
        if ($status === 'published' && $own['status'] !== 'published') notify_admin_announcement($pdo, $aid, $ev, $title, (int)$me['user_id']);
        audit('announcement.update', 'announcement', $aid, $ev, 'Edited announcement "' . $title . '"');
        flash('Announcement updated.');
    } else {
        $pdo->prepare('INSERT INTO announcement (marathon_id, title, message, audience, attachment_path, publish_at, expires_at, status, created_by) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$ev, $title, $msg, $aud, $attach, $pubSql, $expSql, $status, $me['user_id']]);
        $newId = (int)$pdo->lastInsertId();
        if ($status === 'published') notify_admin_announcement($pdo, $newId, $ev, $title, (int)$me['user_id']);
        audit('announcement.create', 'announcement', $newId, $ev, ($status === 'published' ? 'Published' : 'Saved draft of') . ' announcement "' . $title . '"');
        flash($status === 'published' ? 'Announcement published. Runners can see it on the event page.' : 'Draft saved.');
    }
    redirect('announcements.php?event=' . $ev);
}

/* ---------- list ---------- */
$evId = chosen_event();
$events = $allEvents;
$announceEvents = array_values(array_filter($allEvents, 'announceable'));
$evBlocked = $evId && !in_array($evId, $announceIds, true);
$st = $pdo->query('SELECT a.*, m.marathon_name FROM announcement a JOIN marathon m ON m.marathon_id = a.marathon_id WHERE ' . scope('m') . event_clause($evId) . ' ORDER BY FIELD(a.status, "published", "draft", "archived"), COALESCE(a.publish_at, a.created_at) DESC');
$anns = $st->fetchAll();
$audLabel = ['everyone' => 'Everyone', 'registered' => 'Registered runners', 'unclaimed_kits' => 'Runners who have not claimed kits'];

$pageTitle = 'Announcements';
$active = 'announcements';
include __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <div><h1>Announcements</h1><p>Reminders, kit claiming schedules, route updates, race-day notices, postponements and cancellations for your events.</p></div>
    <div class="head-actions">
        <form method="get"><?php echo event_select($events, $evId); ?></form>
        <?php if ($announceEvents && !$evBlocked): ?>
        <button class="btn btn-pink" type="button" data-open="annModal" data-reset="1" data-marathon_id="<?php echo $evId ?: ''; ?>"><?php echo ico('add'); ?> New announcement</button>
        <?php else: ?>
        <button class="btn btn-pink" type="button" disabled title="Announcements are only available for published events"><?php echo ico('add'); ?> New announcement</button>
        <?php endif; ?>
    </div>
</div>
<?php if ($evBlocked): ?>
<div class="panel" style="margin-bottom:1rem"><p style="margin:0;font-size:14px;color:var(--muted)">This event is not published yet. You can make announcements once the Admin approves and publishes it.</p></div>
<?php elseif (!$announceEvents): ?>
<div class="panel" style="margin-bottom:1rem"><p style="margin:0;font-size:14px;color:var(--muted)">You have no published events yet. Announcements can be made once an event is approved and published.</p></div>
<?php endif; ?>

<?php if (!$anns): ?>
    <div class="panel"><div class="empty"><?php echo ico('campaign'); ?><b>No announcements yet</b><p>Tell runners about kit claiming, schedule changes or race-day reminders. Published announcements show on the event page.</p></div></div>
<?php else: ?>
<div class="ann-list">
<?php foreach ($anns as $a): [$sl, $stn] = ann_state($a); ?>
    <article class="ann">
        <header>
            <div><h3><?php echo e($a['title']); ?></h3>
                <div class="meta"><?php echo badge($sl, $stn); ?><span><?php echo e($a['marathon_name']); ?></span><span>For: <?php echo e($audLabel[$a['audience']]); ?></span>
                <span><?php echo $a['publish_at'] ? 'Publish ' . e(date('M j, g:i A', strtotime($a['publish_at']))) : 'Not scheduled'; ?></span>
                <?php if ($a['expires_at']): ?><span>Expires <?php echo e(date('M j, g:i A', strtotime($a['expires_at']))); ?></span><?php endif; ?>
                <?php if ($a['attachment_path']): ?><a class="link-pink" href="<?php echo e(poster_url($a['attachment_path'])); ?>" target="_blank" rel="noopener"><?php echo ico('attach_file'); ?> Attachment</a><?php endif; ?></div></div>
            <div style="display:flex;gap:.4rem;flex-wrap:wrap">
                <button type="button" class="btn btn-soft btn-xs" data-open="annModal"
                    data-announcement_id="<?php echo (int)$a['announcement_id']; ?>" data-marathon_id="<?php echo (int)$a['marathon_id']; ?>" data-title="<?php echo e($a['title']); ?>" data-message="<?php echo e($a['message']); ?>"
                    data-audience="<?php echo e($a['audience']); ?>" data-status="<?php echo $a['status'] === 'archived' ? 'draft' : e($a['status']); ?>"
                    data-publish_at="<?php echo $a['publish_at'] ? e(date('Y-m-d\TH:i', strtotime($a['publish_at']))) : ''; ?>" data-expires_at="<?php echo $a['expires_at'] ? e(date('Y-m-d\TH:i', strtotime($a['expires_at']))) : ''; ?>">Edit</button>
                <?php foreach ((($a['status'] === 'published') ? ['archive' => 'Archive'] : ['publish' => 'Publish now']) as $do => $lbl): ?>
                <form method="post"><?php echo csrf_field(); ?><input type="hidden" name="announcement_id" value="<?php echo (int)$a['announcement_id']; ?>"><input type="hidden" name="do" value="<?php echo $do; ?>"><input type="hidden" name="filter_event" value="<?php echo $evId; ?>"><button class="btn btn-soft btn-xs" type="submit"><?php echo $lbl; ?></button></form>
                <?php endforeach; ?>
                <form method="post" data-confirm="Delete this announcement?" data-confirm-text="Runners will no longer see it." data-confirm-btn="Delete"><?php echo csrf_field(); ?><input type="hidden" name="announcement_id" value="<?php echo (int)$a['announcement_id']; ?>"><input type="hidden" name="do" value="delete"><input type="hidden" name="filter_event" value="<?php echo $evId; ?>"><button class="btn btn-danger btn-xs" type="submit">Delete</button></form>
            </div>
        </header>
        <p class="msg"><?php echo e($a['message']); ?></p>
    </article>
<?php endforeach; ?>
</div>
<?php endif; ?>

<dialog class="modal" id="annModal" aria-labelledby="annTitle">
    <form method="post" enctype="multipart/form-data">
        <?php echo csrf_field(); ?><input type="hidden" name="announcement_id" data-fill="announcement_id"><input type="hidden" name="filter_event" value="<?php echo $evId; ?>">
        <h2 id="annTitle">Announcement</h2>
        <div class="fg">
            <div class="fld"><label for="a_event">Event</label><select id="a_event" name="marathon_id" data-fill="marathon_id" required><option value="">Choose…</option><?php foreach ($announceEvents as $m) echo '<option value="' . (int)$m['marathon_id'] . '">' . e($m['marathon_name']) . '</option>'; ?></select></div>
            <div class="fld"><label for="a_title">Title</label><input id="a_title" name="title" maxlength="150" data-fill="title" required placeholder="e.g. Kit claiming schedule"></div>
            <div class="fld"><label for="a_msg">Message</label><textarea id="a_msg" name="message" rows="5" maxlength="3000" data-fill="message" required></textarea></div>
            <div class="fld s6"><label for="a_aud">Target audience</label><select id="a_aud" name="audience" data-fill="audience"><option value="everyone">Everyone</option><option value="registered">Registered runners</option><option value="unclaimed_kits">Runners who have not claimed kits</option></select></div>
            <div class="fld s6"><label for="a_status">Status</label><select id="a_status" name="status" data-fill="status"><option value="published">Published</option><option value="draft">Draft</option></select></div>
            <div class="fld s6"><label for="a_pub">Publish on <span class="opt">(blank = now)</span></label><input id="a_pub" type="datetime-local" name="publish_at" data-fill="publish_at"></div>
            <div class="fld s6"><label for="a_exp">Expires on <span class="opt">(optional)</span></label><input id="a_exp" type="datetime-local" name="expires_at" data-fill="expires_at"></div>
            <div class="fld"><label for="a_file">Attachment <span class="opt">(PDF or image, up to 3 MB)</span></label><input id="a_file" type="file" name="attachment" accept="application/pdf,image/jpeg,image/png,image/webp"></div>
        </div>
        <div class="m-foot"><button type="button" class="btn btn-ghost" data-close>Cancel</button><button class="btn btn-pink" type="submit">Save announcement</button></div>
    </form>
</dialog>
<?php include __DIR__ . '/includes/footer.php'; ?>