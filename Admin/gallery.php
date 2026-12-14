<?php
require_once __DIR__ . '/includes/bootstrap.php';
$me = require_admin();
$pdo = getDbConnection();

require_once __DIR__ . '/../Runner/includes/runner_messages.php';
/** puts a "From Runya" notice on the runner's Notifications page */
function notify_runner_photo(PDO $pdo, array $ph, string $title, string $body): void
{
    if (empty($ph['user_id'])) return;
    try {
        runner_msg_table($pdo);
        $pdo->prepare('INSERT INTO runner_message (user_id, title, marathon_id, body, link) VALUES (?,?,?,?,?)')
            ->execute([(int)$ph['user_id'], $title, $ph['marathon_id'] ?: null, $body, 'gallery.php']);
    } catch (Throwable $e) {
        try { $pdo->prepare('INSERT INTO runner_message (user_id, body, link) VALUES (?,?,?)')->execute([(int)$ph['user_id'], $title . ': ' . $body, 'gallery.php']); } catch (Throwable $e2) {}
    }
}

// the review columns come from db/migration_gallery_review.sql
$ready = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'gallery_photo' AND column_name = 'orig_name'")->fetchColumn() > 0;

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    post_guard('gallery.php');
    $act = $_POST['action'] ?? '';
    $id  = (int)($_POST['id'] ?? 0);
    $tab = in_array($_POST['tab'] ?? '', ['pending', 'published', 'rejected'], true) ? $_POST['tab'] : 'pending';
    $row = $pdo->prepare('SELECT photo_id, user_id, marathon_id, title, image_path FROM gallery_photo WHERE photo_id = ?');
    $row->execute([$id]);
    $ph = $row->fetch();
    if ($ph) {
        if ($act === 'approve') {
            $pdo->prepare("UPDATE gallery_photo SET status = 'published', created_at = NOW() WHERE photo_id = ?")->execute([$id]);
            audit('gallery_publish', 'gallery', $ph['title'], $id); flash('Photo published to the gallery.');
            notify_runner_photo($pdo, $ph, 'Your photo was published', 'Good news! Your photo "' . $ph['title'] . '" was approved and is now live in the Runya Gallery.');
        } elseif ($act === 'reject') {
            $reason = trim((string)($_POST['reason'] ?? ''));
            if ($reason === '' || mb_strlen($reason) > 500) {
                flash('Please type a reason (up to 500 characters) so the runner knows why the photo was rejected.');
            } else {
                $pdo->prepare("UPDATE gallery_photo SET status = 'rejected' WHERE photo_id = ?")->execute([$id]);
                audit('gallery_reject', 'gallery', $ph['title'] . ' - ' . $reason, $id); flash('Photo rejected. The runner was notified with your reason.');
                notify_runner_photo($pdo, $ph, 'Your photo was not published', 'Your photo "' . $ph['title'] . '" was reviewed and could not be published in the Runya Gallery.' . "\nReason: " . $reason . "\nYou can upload a different photo anytime.");
            }
        } elseif ($act === 'unpublish') {
            $pdo->prepare("UPDATE gallery_photo SET status = 'pending' WHERE photo_id = ?")->execute([$id]);
            audit('gallery_unpublish', 'gallery', $ph['title'], $id); flash('Photo moved back to pending.');
        } elseif ($act === 'delete') {
            $pdo->prepare('DELETE FROM gallery_photo WHERE photo_id = ?')->execute([$id]);
            if ($ph['image_path'] && strpos($ph['image_path'], 'uploads/gallery/') === 0) @unlink(__DIR__ . '/../Runner/' . $ph['image_path']);
            audit('gallery_delete', 'gallery', $ph['title'], $id); flash('Photo deleted.');
        }
    }
    header('Location: gallery.php?tab=' . $tab); exit;
}

$tab = in_array($_GET['tab'] ?? '', ['pending', 'published', 'rejected'], true) ? $_GET['tab'] : 'pending';
$pageTitle = 'Gallery Review'; $active = 'gallery'; $welcome = 'Runner photos are published only after you approve them.';
require __DIR__ . '/includes/layout.php';

if (!$ready) {
    echo '<section class="card empty">' . ico('database', 'big') . '<h2>One more import needed</h2><p>Run <code>Admin/db/migration_gallery_review.sql</code> in MySQL Workbench, then reload.</p></section>';
    require __DIR__ . '/includes/layout_end.php'; exit;
}

$counts = ['pending' => 0, 'published' => 0, 'rejected' => 0];
foreach ($pdo->query("SELECT status, COUNT(*) c FROM gallery_photo WHERE user_id IS NOT NULL GROUP BY status") as $c) $counts[$c['status']] = (int)$c['c'];

$st = $pdo->prepare("SELECT g.*, CONCAT(u.first_name, ' ', u.last_name) runner, m.marathon_name
    FROM gallery_photo g LEFT JOIN user u ON u.user_id = g.user_id LEFT JOIN marathon m ON m.marathon_id = g.marathon_id
    WHERE g.user_id IS NOT NULL AND g.status = ? ORDER BY g.created_at DESC, g.photo_id DESC LIMIT 200");
$st->execute([$tab]);
$rows = $st->fetchAll();
$catLabels = ['marathon' => 'Race Days & Posters', 'sunrise' => 'Sunrise Runs', 'medal' => 'Medal Moments', 'club' => 'Club Meetups'];
$labels = ['pending' => 'Pending review', 'published' => 'Published', 'rejected' => 'Rejected'];
if ($m = flash()): ?><p class="note"><?= ico('info') ?><?= e($m) ?></p><?php endif; ?>

<section class="card">
  <div class="card-h"><h2><?= ico('photo_library') ?>Runner photos</h2>
    <div class="acts">
      <?php foreach ($labels as $k => $l): ?><a class="btn sm <?= $k === $tab ? '' : 'ghost' ?>" href="gallery.php?tab=<?= $k ?>"><?= e($l) ?> (<?= $counts[$k] ?>)</a><?php endforeach; ?>
    </div>
  </div>
  <div class="table-wrap"><table>
    <thead><tr><th>Photo</th><th>Caption</th><th>Fun run</th><th>Category</th><th>Uploaded by</th><th>File name</th><th>Sent</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($rows as $g): ?>
      <tr>
        <td><?php if ($g['image_path']): ?><a href="<?= e(poster($g['image_path'])) ?>" target="_blank" rel="noopener"><img src="<?= e(poster($g['image_path'])) ?>" alt="" style="width:84px;height:60px;object-fit:cover;border-radius:10px;display:block"></a><?php else: ?>—<?php endif; ?></td>
        <td class="wrap"><b><?= e($g['title']) ?></b></td>
        <td class="wrap"><?= e($g['marathon_name'] ?: $g['event_label']) ?></td>
        <td class="wrap"><?= e($catLabels[$g['category']] ?? ucfirst((string)$g['category'])) ?></td>
        <td><?= e($g['runner'] ?: '—') ?><br><small class="muted"><?= e($g['credit']) ?></small></td>
        <td class="wrap"><small><?= e($g['orig_name'] ?: '—') ?></small></td>
        <td><?= e(date('M j, Y g:i A', strtotime($g['created_at']))) ?></td>
        <td class="acts"><form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$g['photo_id'] ?>"><input type="hidden" name="tab" value="<?= e($tab) ?>">
          <?php if ($tab === 'pending'): ?>
            <button class="btn sm" name="action" value="approve">Publish</button>
            <button class="btn sm danger" name="action" value="reject">Reject</button>
            <input type="text" name="reason" maxlength="500" placeholder="Reason (required to reject)" aria-label="Reason for rejecting" style="display:block;margin-top:.5rem;width:100%;min-width:190px;padding:.45rem .7rem;border:1.5px solid #e2e8f0;border-radius:10px;font:inherit;font-size:13px">
          <?php elseif ($tab === 'published'): ?>
            <button class="btn sm ghost" name="action" value="unpublish">Unpublish</button>
          <?php else: ?>
            <button class="btn sm" name="action" value="approve">Publish</button>
            <button class="btn sm danger" name="action" value="delete" data-confirm="Delete this photo?" data-confirm-text="It will be removed for good." data-confirm-btn="Delete photo">Delete</button>
          <?php endif; ?>
        </form></td>
      </tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="8" class="muted">No <?= e(strtolower($labels[$tab])) ?> photos.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>
<script>
document.querySelectorAll('button[name="action"][value="reject"]').forEach(function (b) {
  b.addEventListener('click', function (e) {
    var r = b.form.querySelector('input[name="reason"]');
    if (r && !r.value.trim()) { e.preventDefault(); r.focus(); r.style.borderColor = '#e11d48'; r.placeholder = 'Type a reason first, then click Reject'; }
  });
});
</script>
<?php require __DIR__ . '/includes/layout_end.php';