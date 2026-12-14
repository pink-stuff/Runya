<?php
require_once __DIR__ . '/includes/bootstrap.php';
$me = require_admin();
$pdo = getDbConnection();
$missing = setup_missing();

if (!$missing && $_SERVER['REQUEST_METHOD'] === 'POST') {
    post_guard('announcements.php');
    $act = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    if ($act === 'save_draft' || $act === 'publish') {
        $title = trim($_POST['title'] ?? ''); $msg = trim($_POST['message'] ?? '');
        $aud = ($_POST['audience'] ?? '') === 'event_participants' ? 'event_participants' : 'all';
        $mid = $aud === 'event_participants' ? (int)($_POST['marathon_id'] ?? 0) : null;
        $exp = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['expires_at'] ?? '') ? $_POST['expires_at'] . ' 23:59:59' : null;
        if ($title === '' || $msg === '' || strlen($title) > 150) { flash('Add a title (150 characters or fewer) and a message.'); header('Location: announcements.php' . ($id ? "?edit=$id" : '')); exit; }
        if ($aud === 'event_participants' && !$mid) { flash('Choose the event whose participants should see this.'); header('Location: announcements.php' . ($id ? "?edit=$id" : '')); exit; }
        $status = $act === 'publish' ? 'published' : 'draft';
        if ($id) {
            $pdo->prepare("UPDATE announcement SET title=?, message=?, audience=?, marathon_id=?, expires_at=?, status=?, publish_at=IF(?='published', COALESCE(publish_at, NOW()), publish_at) WHERE announcement_id=? AND author_id IS NOT NULL")
                ->execute([$title, $msg, $aud, $mid, $exp, $status, $status, $id]);
        } else {
            $pdo->prepare("INSERT INTO announcement (title, message, audience, marathon_id, expires_at, status, publish_at, author_id) VALUES (?,?,?,?,?,?,IF(?='published', NOW(), NULL),?)")
                ->execute([$title, $msg, $aud, $mid, $exp, $status, $status, $me['user_id']]);
            $id = (int)$pdo->lastInsertId();
        }
        audit($status === 'published' ? 'announcement_publish' : 'announcement_save', 'announcements', $title, $id);
        flash($status === 'published' ? 'Announcement published.' : 'Draft saved.');
    } elseif ($act === 'unpublish') {
        $pdo->prepare("UPDATE announcement SET status='draft' WHERE announcement_id=? AND author_id IS NOT NULL")->execute([$id]);
        audit('announcement_unpublish', 'announcements', 'Moved back to draft', $id); flash('Announcement unpublished.');
    } elseif ($act === 'delete') {
        $pdo->prepare('DELETE FROM announcement WHERE announcement_id=? AND author_id IS NOT NULL')->execute([$id]);
        audit('announcement_delete', 'announcements', 'Deleted announcement', $id); flash('Announcement deleted.');
    }
    header('Location: announcements.php'); exit;
}

$pageTitle = 'Announcements'; $active = 'announcements'; $welcome = 'Publish updates for all runners or one event.';
require __DIR__ . '/includes/layout.php';
if ($missing) setup_notice();

$edit = null;
if (!empty($_GET['edit'])) { $s = $pdo->prepare('SELECT * FROM announcement WHERE announcement_id=? AND author_id IS NOT NULL'); $s->execute([(int)$_GET['edit']]); $edit = $s->fetch() ?: null; }
$events = $pdo->query('SELECT marathon_id, marathon_name FROM marathon ORDER BY event_datetime DESC')->fetchAll();
$rows = $pdo->query("SELECT a.*, m.marathon_name, CONCAT(u.first_name,' ',u.last_name) author FROM announcement a
  LEFT JOIN marathon m ON m.marathon_id=a.marathon_id LEFT JOIN user u ON u.user_id=a.author_id WHERE a.author_id IS NOT NULL ORDER BY a.created_at DESC LIMIT 100")->fetchAll();
if ($m = flash()): ?><p class="note"><?= ico('info') ?><?= e($m) ?></p><?php endif; ?>

<section class="card">
  <div class="card-h"><h2><?= ico('campaign') ?><?= $edit ? 'Edit announcement' : 'New announcement' ?></h2><?php if ($edit): ?><a href="announcements.php">Start a new one</a><?php endif; ?></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)($edit['announcement_id'] ?? 0) ?>">
    <div class="form-grid">
      <div class="field full"><label for="title">Title</label><input id="title" name="title" maxlength="150" required value="<?= e($edit['title'] ?? '') ?>" placeholder="e.g. Kit claiming schedule"></div>
      <div class="field full"><label for="message">Message</label><textarea id="message" name="message" required placeholder="Registration opening, kit claiming, venue changes, route updates, reminders, cancellation notices"><?= e($edit['message'] ?? '') ?></textarea></div>
      <div class="field"><label for="audience">Who sees it</label>
        <select id="audience" name="audience"><option value="all">All users</option><option value="event_participants"<?= ($edit['audience'] ?? '') === 'event_participants' ? ' selected' : '' ?>>Participants of one event</option></select></div>
      <div class="field"><label for="marathon_id">Event</label>
        <select id="marathon_id" name="marathon_id"><option value="">Choose an event</option>
          <?php foreach ($events as $ev): ?><option value="<?= $ev['marathon_id'] ?>"<?= ($edit['marathon_id'] ?? 0) == $ev['marathon_id'] ? ' selected' : '' ?>><?= e($ev['marathon_name']) ?></option><?php endforeach; ?></select>
        <small>Only used when the audience is one event.</small></div>
      <div class="field"><label for="expires_at">Expires on</label><input id="expires_at" type="date" name="expires_at" value="<?= e(!empty($edit['expires_at']) ? substr($edit['expires_at'], 0, 10) : '') ?>"><small>Optional. It stops showing after this date.</small></div>
    </div>
    <div class="form-actions"><button class="btn" name="action" value="publish">Publish</button><button class="btn ghost" name="action" value="save_draft">Save draft</button></div>
  </form>
</section>

<section class="card">
  <div class="card-h"><h2><?= ico('list') ?>All announcements</h2><span class="muted"><?= count($rows) ?> total</span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Title</th><th>Audience</th><th>Status</th><th>Published</th><th>Expires</th><th>Author</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($rows as $a):
        $expired = $a['status'] === 'published' && $a['expires_at'] && strtotime($a['expires_at']) < time(); ?>
      <tr><td class="wrap"><b><?= e($a['title']) ?></b><br><small class="muted"><?= e(mb_strimwidth($a['message'], 0, 90, '…')) ?></small></td>
        <td><?= $a['audience'] === 'all' ? 'All users' : e($a['marathon_name'] ?: 'Deleted event') ?></td>
        <td><span class="pill <?= $expired ? 'muted-pill' : chip_for($a['status']) ?>"><?= $expired ? 'Expired' : e(label_for($a['status'])) ?></span></td>
        <td><?= $a['publish_at'] ? e(date('M j, Y', strtotime($a['publish_at']))) : '—' ?></td>
        <td><?= $a['expires_at'] ? e(date('M j, Y', strtotime($a['expires_at']))) : '—' ?></td>
        <td><?= e($a['author'] ?: '—') ?></td>
        <td class="acts"><a class="btn sm ghost" href="announcements.php?edit=<?= $a['announcement_id'] ?>">Edit</a>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $a['announcement_id'] ?>">
            <?php if ($a['status'] === 'published'): ?><button class="btn sm ghost" name="action" value="unpublish" data-confirm="Unpublish this announcement?" data-confirm-text="Runners will no longer see it." data-confirm-btn="Unpublish">Unpublish</button><?php endif; ?>
            <button class="btn sm danger" name="action" value="delete" data-confirm="Delete this announcement?" data-confirm-text="This cannot be undone." data-confirm-btn="Delete">Delete</button></form></td></tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="7" class="muted">No announcements yet. Write the first one above.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>
<?php require __DIR__ . '/includes/layout_end.php';