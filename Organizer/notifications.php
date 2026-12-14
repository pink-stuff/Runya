<?php
require_once __DIR__ . '/includes/lists.php';
$me  = require_org();
$pdo = getDbConnection();
$uid = (int)$me['user_id'];

// open a notification: mark it read, then go to its page (links are always local pages)
if (isset($_GET['go'])) {
    $st = $pdo->prepare('SELECT link FROM organizer_notification WHERE notification_id = ? AND user_id = ?');
    $st->execute([(int)$_GET['go'], $uid]);
    $link = $st->fetchColumn();
    $pdo->prepare('UPDATE organizer_notification SET is_read = 1 WHERE notification_id = ? AND user_id = ?')->execute([(int)$_GET['go'], $uid]);
    redirect($link && preg_match('#^[A-Za-z_]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$#', $link) ? $link : 'notifications.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post();
    if (($_POST['do'] ?? '') === 'read_all') { $pdo->prepare('UPDATE organizer_notification SET is_read = 1 WHERE user_id = ?')->execute([$uid]); flash('All notifications marked as read.'); }
    if (($_POST['do'] ?? '') === 'clear_read') { $pdo->prepare('DELETE FROM organizer_notification WHERE user_id = ? AND is_read = 1')->execute([$uid]); flash('Read notifications cleared.'); }
    redirect('notifications.php' . (!empty($_GET['filter']) ? '?filter=' . urlencode($_GET['filter']) : ''));
}

$filter = ($_GET['filter'] ?? '') === 'unread' ? 'unread' : 'all';
$w = 'user_id = ' . $uid . ($filter === 'unread' ? ' AND is_read = 0' : '');
$total = (int)$pdo->query("SELECT COUNT(*) FROM organizer_notification WHERE $w")->fetchColumn();
[$off, $pagerHtml] = pager($total, 20);
$rows = $pdo->query("SELECT * FROM organizer_notification WHERE $w ORDER BY created_at DESC, notification_id DESC LIMIT 20 OFFSET $off")->fetchAll();
$unread = (int)$pdo->query("SELECT COUNT(*) FROM organizer_notification WHERE user_id = $uid AND is_read = 0")->fetchColumn();

$icons = ['registration' => ['how_to_reg', 'cyan'], 'payment' => ['payments', 'green'], 'slots' => ['group_off', 'amber'], 'kit' => ['inventory_2', 'violet'], 'bib' => ['confirmation_number', 'violet'], 'event' => ['event', 'pink'], 'inquiry' => ['mail', 'cyan']];

$pageTitle = 'Notifications';
$active = 'notifications';
include __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <div><h1>Notifications</h1><p>Event approvals, new registrations, payments, slot limits and reminders for your events.</p></div>
    <div class="head-actions">
        <?php if ($unread): ?><form method="post"><?php echo csrf_field(); ?><input type="hidden" name="do" value="read_all"><button class="btn btn-ghost" type="submit"><?php echo ico('done_all'); ?> Mark all read</button></form><?php endif; ?>
        <form method="post" data-confirm="Clear read notifications?" data-confirm-btn="Clear"><?php echo csrf_field(); ?><input type="hidden" name="do" value="clear_read"><button class="btn btn-soft" type="submit">Clear read</button></form>
    </div>
</div>
<div class="tabs"><a href="notifications.php" class="<?php echo $filter === 'all' ? 'is-active' : ''; ?>">All</a><a href="notifications.php?filter=unread" class="<?php echo $filter === 'unread' ? 'is-active' : ''; ?>">Unread<?php echo $unread ? ' (' . $unread . ')' : ''; ?></a></div>
<div class="panel flush">
<?php if (!$rows): ?>
    <div class="empty"><?php echo ico('notifications_off'); ?><b><?php echo $filter === 'unread' ? 'You are all caught up' : 'No notifications yet'; ?></b><p>New registrations, payments and approvals will appear here.</p></div>
<?php else: foreach ($rows as $n): [$ic, $tn] = $icons[$n['type']] ?? ['notifications', 'cyan']; ?>
    <a class="notif <?php echo $n['is_read'] ? '' : 'unread'; ?>" href="notifications.php?go=<?php echo (int)$n['notification_id']; ?>">
        <span class="feed"><span class="dot <?php echo $tn; ?>" style="display:grid"><?php echo ico($ic); ?></span></span>
        <div><b><?php echo e($n['title']); ?></b><?php if ($n['body']): ?><p><?php echo e($n['body']); ?></p><?php endif; ?></div>
        <small><?php echo e(ago($n['created_at'])); ?></small>
    </a>
<?php endforeach; echo $pagerHtml; endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
