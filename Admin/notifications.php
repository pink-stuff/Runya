<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_admin();
$pdo = getDbConnection();
$st = in_array($_GET['status'] ?? '', ['new', 'in_progress', 'resolved'], true) ? $_GET['status'] : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_guard('notifications.php');
    $act = $_POST['action'] ?? '';
    if ($act === 'read') {
        mark_notif_read((string)($_POST['kind'] ?? ''), (int)($_POST['id'] ?? 0));
        if (isset($_POST['back'])) { header('Location: notifications.php' . ($st ? "?status=$st" : '') . (($_POST['kind'] ?? '') === 'rating' ? '#ratings' : '')); exit; }
        header('Content-Type: text/plain'); echo unread_notif_count(); exit;
    }
    if ($act === 'reply') {
        $id = (int)($_POST['id'] ?? 0); $msg = trim((string)($_POST['reply'] ?? ''));
        $q = $pdo->prepare('SELECT * FROM inquiry WHERE inquiry_id=?'); $q->execute([$id]); $row = $q->fetch();
        if (!$row) flash('Inquiry not found.');
        elseif ($msg === '' || mb_strlen($msg) > 2000) flash('Write a reply of up to 2000 characters.');
        else {
            if (empty($row['user_id'])) require_once __DIR__ . '/includes/reply_mail.php';
            $link = trim((string)($_POST['link'] ?? '')); $images = []; $bad = '';
            if ($link !== '' && (!filter_var($link, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $link) || strlen($link) > 500)) $bad = 'Enter a valid link starting with http:// or https://.';
            $f = $_FILES['photos'] ?? null;
            if (!$bad && $f && is_array($f['name'])) {
                $fi = new finfo(FILEINFO_MIME_TYPE); $n = 0;
                foreach ($f['name'] as $k => $name) {
                    if ($f['error'][$k] === UPLOAD_ERR_NO_FILE) continue;
                    if (++$n > 3) { $bad = 'You can attach up to 3 photos.'; break; }
                    $mime = $f['error'][$k] === UPLOAD_ERR_OK ? $fi->file($f['tmp_name'][$k]) : '';
                    if ($f['error'][$k] !== UPLOAD_ERR_OK || $f['size'][$k] > 5 * 1024 * 1024) { $bad = 'Each photo must be 5MB or smaller.'; break; }
                    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) { $bad = 'Only JPG, PNG, GIF or WebP photos can be attached.'; break; }
                    $images[] = ['name' => basename($name), 'mime' => $mime, 'data' => file_get_contents($f['tmp_name'][$k])];
                }
            }
            $viaSystem = !empty($row['user_id']);
            if ($bad) $err = $bad;
            elseif ($viaSystem) {
                // in-app reply: shown on the runner's Notifications page as "From Runya"
                require_once __DIR__ . '/../Runner/includes/runner_messages.php';
                $err = null; $paths = [];
                try {
                    runner_msg_table($pdo);
                    $dir = __DIR__ . '/../Runner/uploads/replies';
                    if ($images && !is_dir($dir)) @mkdir($dir, 0775, true);
                    foreach ($images as $img) {
                        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'][$img['mime']];
                        $fn = bin2hex(random_bytes(12)) . '.' . $ext;
                        if (@file_put_contents($dir . '/' . $fn, $img['data']) === false) throw new RuntimeException('Could not save the photo.');
                        $paths[] = 'uploads/replies/' . $fn;
                    }
                    $pdo->prepare('INSERT INTO runner_message (user_id, inquiry_id, body, original, link, photos) VALUES (?,?,?,?,?,?)')
                        ->execute([(int)$row['user_id'], $id, $msg, $row['message'], $link !== '' ? $link : null, $paths ? json_encode($paths) : null]);
                } catch (Throwable $e) { $err = 'Could not save the reply: ' . $e->getMessage(); }
            } else {
                // guest sender (not logged in): no account to notify, so email is the only way to reach them
                $err = reply_mail_send($row['email'], 'Re: your message to Runya', $msg, $row['message'], $link, $images);
            }
            if ($err) flash('Reply not sent: ' . $err);
            else {
                $pdo->prepare("UPDATE inquiry SET status='resolved' WHERE inquiry_id=?")->execute([$id]);
                mark_notif_read('inquiry', $id);
                audit('inquiry_reply', 'notifications', ($viaSystem ? 'Replied in-app to ' : 'Replied by email to ') . $row['email'] . ': ' . $msg . ($link !== '' ? ' [link]' : '') . ($images ? ' [' . count($images) . ' photo(s)]' : ''), $id);
                flash($viaSystem ? 'Reply sent. It now shows in the runner\'s Notifications (From Runya) and the inquiry was marked resolved.' : 'Sender is a guest, so the reply was emailed to ' . $row['email'] . '. Inquiry marked resolved.');
            }
        }
        if (($_POST['return'] ?? '') === 'messages') { header('Location: messages.php?c=i' . $id); exit; }
        header('Location: notifications.php' . ($st ? "?status=$st" : '')); exit;
    }
    if ($act === 'read_all') { mark_all_notifs_read(); header('Location: notifications.php' . ($st ? "?status=$st" : '')); exit; }
    $to = $_POST['status'] ?? '';
    if (in_array($to, ['new', 'in_progress', 'resolved'], true)) {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE inquiry SET status=? WHERE inquiry_id=?')->execute([$to, $id]);
        mark_notif_read('inquiry', $id);
        audit('inquiry_status', 'notifications', 'Inquiry marked ' . $to, $id);
        flash('Inquiry marked ' . str_replace('_', ' ', $to) . '.');
    }
    header('Location: notifications.php' . ($st ? "?status=$st" : '')); exit;
}

$one = fn(string $sql) => (int)$pdo->query($sql)->fetchColumn();
$pendingPay = $one("SELECT COUNT(*) FROM registration WHERE status='pending' AND (reserved_until IS NULL OR reserved_until>=NOW())");
$toReview = $one("SELECT COUNT(*) FROM marathon WHERE status='pending_review'");
$hasInq = true; $newInq = 0; $inq = []; $ratings = []; $newRatings = 0;
try {
    $newInq = $one("SELECT COUNT(*) FROM inquiry WHERE status='new'");
    $q = $pdo->prepare("SELECT i.*, CONCAT(u.first_name,' ',u.last_name) sender FROM inquiry i LEFT JOIN user u ON u.user_id=i.user_id WHERE (?='' OR i.status=?) ORDER BY i.created_at DESC LIMIT 50");
    $q->execute([$st, $st]); $inq = $q->fetchAll();
    $newRatings = $one("SELECT COUNT(*) FROM system_rating WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
    $ratings = $pdo->query("SELECT s.rating_id, s.rating, s.comment, s.created_at, CONCAT(u.first_name,' ',u.last_name) runner FROM system_rating s JOIN user u ON u.user_id=s.user_id ORDER BY s.created_at DESC LIMIT 5")->fetchAll();
} catch (Throwable $e) { $hasInq = false; }

// conversation history per inquiry: runner's first message + Runya's replies + runner's follow-ups
$thread = []; $fuUnreadInq = []; $unreadFu = unread_ids('followup');
try {
    require_once __DIR__ . '/../Runner/includes/runner_messages.php'; runner_msg_table($pdo);
    $ids = implode(',', array_map('intval', array_column($inq, 'inquiry_id')));
    if ($ids !== '') {
        foreach ($pdo->query("SELECT inquiry_id, body, link, photos, created_at FROM runner_message WHERE inquiry_id IN ($ids)") as $m)
            $thread[$m['inquiry_id']][] = ['who' => 'admin', 'body' => $m['body'], 'link' => $m['link'], 'photos' => json_decode((string)$m['photos'], true) ?: [], 'at' => $m['created_at']];
        foreach ($pdo->query("SELECT followup_id, inquiry_id, body, photos, created_at FROM inquiry_followup WHERE inquiry_id IN ($ids)") as $m) {
            $thread[$m['inquiry_id']][] = ['who' => 'runner', 'body' => $m['body'], 'link' => null, 'photos' => json_decode((string)($m['photos'] ?? ''), true) ?: [], 'at' => $m['created_at']];
            if (in_array((int)$m['followup_id'], $unreadFu, true)) $fuUnreadInq[(int)$m['inquiry_id']] = true;
        }
        foreach ($thread as &$tl) usort($tl, fn($a, $b) => strcmp($a['at'], $b['at'])); unset($tl);
    }
} catch (Throwable $e) {}

$orgMsgs = [];
try {
    require_once __DIR__ . '/../Runner/includes/org_messages.php'; adm_msg_table($pdo);
    $orgMsgs = $pdo->query("SELECT g.user_id, CONCAT(u.first_name, ' ', u.last_name) name, u.organization, SUM(g.sender = 'user' AND g.admin_read = 0) unread, MAX(g.created_at) last_at,
            (SELECT x.body FROM admin_message x WHERE x.user_id = g.user_id AND x.sender = 'user' ORDER BY x.created_at DESC, x.message_id DESC LIMIT 1) last_body
        FROM admin_message g JOIN user u ON u.user_id = g.user_id
        GROUP BY g.user_id, u.first_name, u.last_name, u.organization HAVING SUM(g.sender = 'user') > 0 ORDER BY unread DESC, last_at DESC LIMIT 10")->fetchAll();
} catch (Throwable $e) {}
$unreadInq = unread_ids('inquiry'); $unreadRat = unread_ids('rating');
$subs = event_submissions(30); $unreadSub = unread_ids('event');
$orgAnn = organizer_announcement_notices(30); $unreadAnn = unread_ids('annc');
$pendingPhotos = []; $pendingPhotoN = pending_photo_count();
try {
    $pendingPhotos = $pdo->query("SELECT p.photo_id, p.title, p.image_path, p.event_label, p.created_at, CONCAT(u.first_name,' ',u.last_name) runner FROM gallery_photo p LEFT JOIN user u ON u.user_id=p.user_id WHERE p.status='pending' ORDER BY p.created_at DESC LIMIT 10")->fetchAll();
} catch (Throwable $e) {}
$pageTitle = 'Notifications'; $active = 'notifications'; $welcome = 'What needs your attention, and messages from runners and organizers.';
require __DIR__ . '/includes/layout.php';
if (!empty($NOTIF_ERR)): ?><p class="note"><?= ico('info') ?>Unread tracking could not start: <?= e($NOTIF_ERR) ?>. Import <code>Admin/db/admin_notif_read.sql</code> in phpMyAdmin (database solrunnerdb), then refresh.</p><?php endif;
if ($m = flash()): ?><p class="note"><?= ico('info') ?><?= e($m) ?></p><?php endif;
$cards = [['Events to review', $toReview, 'events.php?status=pending_review', 'event', 'k-violet'],
          ['Photos to review', $pendingPhotoN, 'gallery.php', 'photo_library', 'k-cyan'],
          ['New inquiries', $newInq, 'notifications.php?status=new', 'mail', 'k-pink'], ['Ratings this week', $newRatings, '#ratings', 'star', 'k-cyan']]; ?>
<section class="attn" aria-label="Needs attention">
  <?php foreach ($cards as [$l, $n, $href, $i, $c]): ?>
    <a href="<?= e($href) ?>" class="kpi <?= $c ?>"><div class="kpi-h"><span><?= e($l) ?></span><?= ico($i) ?></div><strong><?= (int)$n ?></strong><small><?= $n ? 'Open to review' : 'All clear' ?></small></a>
  <?php endforeach; ?>
</section>
<?php if ($unreadInq || $unreadRat || $unreadSub || $unreadAnn): ?>
<style>.btn.btn-cyan { background: var(--cyan); box-shadow: 0 10px 22px -10px rgba(44, 174, 226, .85); } .btn.btn-cyan:hover { background: var(--cyan-deep); }</style>
<form method="post" style="margin:1rem 0 1.2rem;text-align:right"><?= csrf_field() ?><input type="hidden" name="action" value="read_all"><button class="btn btn-cyan" type="submit"><?= ico('done_all') ?>Mark all as read (<?= count($unreadInq) + count($unreadRat) + count($unreadSub) + count($unreadAnn) ?>)</button></form>
<?php endif; ?>

<?php if ($orgMsgs): ?>
<section class="card" id="org-messages">
  <div class="card-h"><h2><?= ico('forum') ?>Organizer messages</h2><span class="muted">Organizers who wrote to the Runya admin</span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Last message</th><th>Organizer</th><th>Message</th><th></th></tr></thead><tbody>
    <?php foreach ($orgMsgs as $om): $isNew = (int)$om['unread'] > 0; ?>
      <tr class="<?= $isNew ? 'unread' : '' ?>">
        <td><?php if ($isNew): ?><span class="udot" title="Unread"></span><?php endif; ?><?= e(date('M j, g:i A', strtotime($om['last_at']))) ?><br><small class="muted"><?= e(time_ago($om['last_at'])) ?></small></td>
        <td class="wrap"><b><?= e($om['name']) ?></b><?php if ($om['organization']): ?><br><small class="muted"><?= e($om['organization']) ?></small><?php endif; ?></td>
        <td class="wrap"><?= e(mb_strimwidth((string)$om['last_body'], 0, 120, '…')) ?><?php if ($isNew): ?> <span class="pill warn"><?= (int)$om['unread'] ?> new</span><?php endif; ?></td>
        <td><a class="btn sm" href="messages.php?c=o<?= (int)$om['user_id'] ?>" style="color:#fff"><?= ico('reply') ?><?= $isNew ? 'Open &amp; reply' : 'Open chat' ?></a></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>

<?php if ($pendingPhotos): ?>
<section class="card" id="photo-reviews">
  <div class="card-h"><h2><?= ico('photo_library') ?>Photos to review</h2><span class="muted">Runner photos waiting for your approval</span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Uploaded</th><th>Photo</th><th>Runner</th><th>Fun run</th><th></th></tr></thead><tbody>
    <?php foreach ($pendingPhotos as $ph): ?>
      <tr class="unread">
        <td><span class="udot" title="New"></span><?= e(date('M j, g:i A', strtotime($ph['created_at']))) ?><br><small class="muted"><?= e(time_ago($ph['created_at'])) ?></small></td>
        <td><div class="top-row" style="padding:0"><?php if ($ph['image_path']): ?><span class="thumb sm" style="background-image:url(<?= e('../Runner/' . $ph['image_path']) ?>)"></span><?php endif; ?><b><?= e($ph['title']) ?></b></div></td>
        <td class="wrap"><?= e($ph['runner'] ?: 'Runner') ?></td>
        <td class="wrap"><?= e($ph['event_label'] ?: '-') ?></td>
        <td><a class="btn sm" href="gallery.php" style="color:#fff"><?= ico('visibility') ?>Review</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>

<?php if ($orgAnn): ?>
<section class="card" id="org-announcements">
  <div class="card-h"><h2><?= ico('campaign') ?>Organizer announcements</h2><span class="muted">Announcements organizers published to their runners. Only you are notified.</span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Published</th><th>Announcement</th><th>Organizer</th><th>Event</th><th></th></tr></thead><tbody>
    <?php foreach ($orgAnn as $an): $isNew = in_array((int)$an['notice_id'], $unreadAnn, true); ?>
      <tr class="<?= $isNew ? 'unread' : '' ?>">
        <td><?php if ($isNew): ?><span class="udot" title="Unread"></span><?php endif; ?><?= e(date('M j, g:i A', strtotime($an['created_at']))) ?><br><small class="muted"><?= e(time_ago($an['created_at'])) ?></small></td>
        <td class="wrap"><b><?= e($an['title']) ?></b></td>
        <td class="wrap"><b><?= e($an['organizer_name'] ?: 'Organizer') ?></b><?php if ($an['organization']): ?><br><small class="muted"><?= e($an['organization']) ?></small><?php endif; ?></td>
        <td class="wrap"><?= e($an['marathon_name'] ?: '—') ?></td>
        <td><?php if ($isNew): ?><form method="post" class="acts"><?= csrf_field() ?><input type="hidden" name="action" value="read"><input type="hidden" name="back" value="1"><input type="hidden" name="kind" value="annc"><input type="hidden" name="id" value="<?= (int)$an['notice_id'] ?>"><button class="read-btn" type="submit"><?= ico('done') ?>Mark as read</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>

<?php if ($subs): ?>
<section class="card" id="submissions">
  <div class="card-h"><h2><?= ico('event_available') ?>Event submissions</h2><span class="muted">Events organizers sent for your review</span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Submitted</th><th>Event</th><th>Organizer</th><th>Event date</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($subs as $sb): $isNew = in_array((int)$sb['submission_id'], $unreadSub, true); ?>
      <tr class="<?= $isNew ? 'unread' : '' ?>" data-kind="event" data-id="<?= (int)$sb['submission_id'] ?>">
        <td><?php if ($isNew): ?><span class="udot" title="Unread"></span><?php endif; ?><?= e(date('M j, g:i A', strtotime($sb['created_at']))) ?><br><small class="muted"><?= e(time_ago($sb['created_at'])) ?></small></td>
        <td><div class="top-row" style="padding:0"><span class="thumb sm"<?= $sb['poster_image'] ? ' style="background-image:url(' . e(poster($sb['poster_image'])) . ')"' : '' ?>></span>
          <div><b><?= e($sb['marathon_name']) ?></b><?php if ($sb['resubmission']): ?> <span class="pill warn">Resubmitted</span><?php else: ?> <span class="pill">New</span><?php endif; ?><br><small class="muted"><?= e($sb['venue_name']) ?></small></div></div></td>
        <td class="wrap"><b><?= e($sb['organizer_name'] ?: 'Organizer') ?></b><?php if ($sb['organization']): ?><br><small class="muted"><?= e($sb['organization']) ?></small><?php endif; ?></td>
        <td><?= $sb['date_tba'] ? 'To be announced' : e(date('M j, Y', strtotime($sb['event_datetime']))) ?></td>
        <td><span class="pill <?= chip_for($sb['status']) ?>"><?= e(label_for($sb['status'])) ?></span></td>
        <td><a class="btn sm" href="event_view.php?id=<?= (int)$sb['marathon_id'] ?>&amp;n=<?= (int)$sb['submission_id'] ?>" style="color:#fff"><?= ico('visibility') ?><?= $sb['status'] === 'pending_review' ? 'Review event' : 'View event' ?></a></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>

<section class="card">
  <div class="card-h"><h2><?= ico('mail') ?>Inquiries</h2>
    <nav class="tabs" aria-label="Filter inquiries">
      <?php foreach (['' => 'All', 'new' => 'New', 'in_progress' => 'In progress', 'resolved' => 'Resolved'] as $k => $l): ?><a href="notifications.php<?= $k ? "?status=$k" : '' ?>" class="<?= $st === $k ? 'on' : '' ?>"><?= $l ?></a><?php endforeach; ?>
    </nav></div>
  <?php if (!$hasInq): ?><p class="muted">The inquiry tables aren't in this database yet. Import the updated <code>solrunnerdb.sql</code> to receive runner messages here.</p><?php endif; ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Received</th><th>Type</th><th>From</th><th>Message</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($inq as $i): ?>
      <?php $hasFu = isset($fuUnreadInq[(int)$i['inquiry_id']]); $isNew = $hasFu || in_array((int)$i['inquiry_id'], $unreadInq, true); ?>
      <tr class="<?= $isNew ? 'unread' : '' ?>" data-kind="inquiry" data-id="<?= (int)$i['inquiry_id'] ?>"><td><?php if ($isNew): ?><span class="udot" title="Unread"></span><?php endif; ?><?= e(date('M j, g:i A', strtotime($i['created_at']))) ?><?php if ($hasFu): ?><br><span class="pill warn">New reply</span><?php endif; ?></td>
        <td><span class="pill <?= $i['inquiry_type'] === 'host_fun_run' ? 'warn' : '' ?>"><?= $i['inquiry_type'] === 'host_fun_run' ? 'Host a fun run' : 'General' ?></span></td>
        <td class="wrap"><?= e($i['sender'] ?: 'Guest') ?><br><small class="muted"><?= e($i['email']) ?> · FB: <?= e($i['facebook']) ?></small></td>
        <td class="wrap"><details class="more"><summary><?= e(mb_strimwidth($i['message'], 0, 70, '…')) ?></summary><p><?= e($i['message']) ?></p>
          <?php if ($i['attachment_path']): ?><p><a href="<?= e(poster($i['attachment_path'])) ?>" target="_blank" rel="noopener"><?= e($i['attachment_name'] ?: 'Attachment') ?></a></p><?php endif; ?></details>
          <?php $tl = $thread[(int)$i['inquiry_id']] ?? []; if ($tl): ?>
          <details class="more thread-d"><summary>Show full conversation (<?= count($tl) + 1 ?>)</summary>
            <div class="thread">
              <div class="tmsg runner"><b><?= e($i['sender'] ?: 'Runner') ?></b> <small><?= e(date('M j, g:i A', strtotime($i['created_at']))) ?></small><p><?= e($i['message']) ?></p></div>
              <?php foreach ($tl as $m): $fromAdmin = $m['who'] === 'admin'; ?>
                <div class="tmsg <?= $fromAdmin ? 'admin' : 'runner' ?>"><b><?= $fromAdmin ? 'Runya (you)' : e($i['sender'] ?: 'Runner') ?></b> <small><?= e(date('M j, g:i A', strtotime($m['at']))) ?></small>
                  <p><?= e($m['body']) ?></p>
                  <?php foreach ($m['photos'] as $ph): ?><a href="<?= e(poster($ph)) ?>" target="_blank" rel="noopener"><img class="tphoto" src="<?= e(poster($ph)) ?>" alt=""></a><?php endforeach; ?>
                  <?php if ($m['link']): ?><p><a href="<?= e($m['link']) ?>" target="_blank" rel="noopener noreferrer"><?= e($m['link']) ?></a></p><?php endif; ?></div>
              <?php endforeach; ?>
            </div></details>
          <?php endif; ?>
          <details class="reply"><summary class="read-btn reply-btn"><?= ico('reply') ?>Reply</summary>
            <form method="post" class="reply-form" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="action" value="reply"><input type="hidden" name="id" value="<?= (int)$i['inquiry_id'] ?>">
              <small class="muted"><?= $i['user_id'] ? 'Shown in the runner\'s Notifications (From Runya)' : 'Guest sender: will be emailed to ' . e($i['email']) ?></small>
              <textarea name="reply" rows="4" maxlength="2000" required placeholder="Write your reply…"></textarea>
              <input type="url" name="link" maxlength="500" placeholder="Add a link (optional), e.g. https://…" class="reply-in">
              <label class="reply-file"><?= ico('image') ?><span>Attach photos (up to 3, 5MB each)</span><input type="file" name="photos[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple></label>
              <button type="submit" class="read-btn"><?= ico('send') ?>Send reply</button></form></details></td>
        <td><?php if ($isNew): ?><form method="post" class="acts" style="margin-bottom:.4rem"><?= csrf_field() ?><input type="hidden" name="action" value="read"><input type="hidden" name="back" value="1"><input type="hidden" name="kind" value="inquiry"><input type="hidden" name="id" value="<?= (int)$i['inquiry_id'] ?>"><button type="submit" class="read-btn"><?= ico('done') ?>Mark as read</button></form><?php endif; ?>
          <form method="post" class="acts"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $i['inquiry_id'] ?>">
          <select name="status" aria-label="Status" onchange="this.form.submit()" class="mini">
            <?php foreach (['new' => 'New', 'in_progress' => 'In progress', 'resolved' => 'Resolved'] as $k => $l): ?><option value="<?= $k ?>"<?= $i['status'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></form></td></tr>
    <?php endforeach; if ($hasInq && !$inq): ?><tr><td colspan="5" class="muted">No inquiries<?= $st ? ' with this status' : ' yet' ?>.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>

<?php if ($ratings): ?>
<section class="card" id="ratings">
  <div class="card-h"><h2><?= ico('star') ?>Latest platform ratings</h2></div>
  <ul class="feed">
    <?php foreach ($ratings as $r): $isNew = in_array((int)$r['rating_id'], $unreadRat, true); ?><li class="<?= $isNew ? 'unread' : '' ?>" data-kind="rating" data-id="<?= (int)$r['rating_id'] ?>"><span class="dot warn"><?= ico('star') ?></span><p><span class="stars"><?= str_repeat('★', (int)$r['rating']) . str_repeat('☆', 5 - (int)$r['rating']) ?></span> <?= e($r['runner']) ?><br><small><?= e($r['comment'] ?: 'No comment') ?></small></p><small><?= e(time_ago($r['created_at'])) ?><?php if ($isNew): ?><form method="post" style="margin-top:.35rem"><?= csrf_field() ?><input type="hidden" name="action" value="read"><input type="hidden" name="back" value="1"><input type="hidden" name="kind" value="rating"><input type="hidden" name="id" value="<?= (int)$r['rating_id'] ?>"><button type="submit" class="read-btn"><?= ico('done') ?>Mark as read</button></form><?php endif; ?></small></li><?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<script>
(function () {
  var tok = <?= json_encode(csrf_token()) ?>;
  function markRead(el) {
    if (!el.classList.contains('unread')) return;
    el.classList.remove('unread');
    var d = el.querySelector('.udot'); if (d) d.remove();
    var f = new FormData(); f.append('csrf', tok); f.append('action', 'read'); f.append('kind', el.dataset.kind); f.append('id', el.dataset.id);
    fetch('notifications.php', { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (txt) {
      var n = parseInt(txt, 10), b = document.querySelector('.notif-badge');
      if (isNaN(n)) return;
      if (n > 0) { if (!b) { b = document.createElement('span'); b.className = 'notif-badge'; var bell = document.querySelector('a.icon-btn[href="notifications.php"]'); if (bell) bell.appendChild(b); } if (b) b.textContent = n > 99 ? '99+' : n; }
      else if (b) b.remove();
    });
    return;
  }
  document.querySelectorAll('tr.unread details.more').forEach(function (d) { d.addEventListener('toggle', function () { if (d.open) markRead(d.closest('tr')); }); });
  document.querySelectorAll('tr.unread details.reply').forEach(function (d) { d.addEventListener('toggle', function () { if (d.open) markRead(d.closest('tr')); }); });
  document.querySelectorAll('tr.unread select').forEach(function (s) { s.addEventListener('focus', function () { markRead(s.closest('tr')); }); });
  document.querySelectorAll('li.unread').forEach(function (li) { li.addEventListener('click', function () { markRead(li); }); });
})();
</script>
<?php require __DIR__ . '/includes/layout_end.php';