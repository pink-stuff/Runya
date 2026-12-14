<?php
require_once __DIR__ . '/includes/stats.php';
require_once __DIR__ . '/includes/lists.php';
require_once __DIR__ . '/../Runner/includes/org_messages.php';
$me  = require_org();
$pdo = getDbConnection();
org_msg_table($pdo);
adm_msg_table($pdo);
$adminMode = !empty($_GET['admin']) || !empty($_POST['to_admin']);

$evId = (int)($_GET['event'] ?? $_POST['event_id'] ?? 0);
$runId = (int)($_GET['runner'] ?? $_POST['runner_id'] ?? 0);
$back = 'messages.php?event=' . $evId . '&runner=' . $runId;

/* ---------- reply ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post();
    $body = trim((string)($_POST['body'] ?? ''));
    if (!empty($_POST['to_admin'])) {
        if ($body === '' || mb_strlen($body) > 2000) { flash('Write a message of up to 2000 characters.', 'error'); redirect('messages.php?admin=1'); }
        [$path, $fname, $err] = org_msg_upload($_FILES['attachment'] ?? null);
        if ($err) { flash($err, 'error'); redirect('messages.php?admin=1'); }
        adm_msg_add($pdo, (int)$me['user_id'], 'user', $body, $path, $fname);
        try {   // receipt in my own Notifications (already read)
            $pdo->prepare('INSERT INTO organizer_notification (user_id, marathon_id, type, title, body, link, is_read) VALUES (?,NULL,?,?,?,?,1)')
                ->execute([$me['user_id'], 'inquiry', 'Message sent to Runya Admin', mb_substr($body, 0, 250), 'messages.php?admin=1']);
        } catch (Throwable $e) {}
        audit('message.admin', null, null, null, 'Sent a message to the Runya admin');
        flash('Message sent to the Runya admin. Their reply will appear here.');
        redirect('messages.php?admin=1');
    }
    $q = $pdo->prepare('SELECT 1 FROM org_message WHERE marathon_id = ? AND runner_id = ? LIMIT 1');
    $q->execute([$evId, $runId]);
    if (!in_array($evId, my_event_ids(), true) || !$q->fetchColumn()) { flash('That conversation was not found in your events.', 'error'); redirect('messages.php'); }
    if ($body === '' || mb_strlen($body) > 2000) { flash('Write a reply of up to 2000 characters.', 'error'); redirect($back); }
    [$path, $fname, $err] = org_msg_upload($_FILES['attachment'] ?? null);
    if ($err) { flash($err, 'error'); redirect($back); }
    org_msg_add($pdo, $evId, $runId, (int)$me['user_id'], 'organizer', $body, $path, $fname);
    $en = $pdo->prepare('SELECT marathon_name, organizer FROM marathon WHERE marathon_id = ?'); $en->execute([$evId]);
    $evRow = $en->fetch();
    org_msg_notify_runner($pdo, $runId, $evId, org_msg_person($me, (string)($evRow['organizer'] ?? '')), (string)($evRow['marathon_name'] ?? ''), $body);
    audit('message.reply', 'event', $evId, $evId, 'Replied to a runner message');
    flash('Reply sent.');
    redirect($back);
}

/* ---------- conversations in my events ---------- */
$st = $pdo->query("SELECT g.marathon_id, g.runner_id, MAX(g.created_at) AS last_at, SUM(g.sender = 'runner' AND g.organizer_read = 0) AS unread,
        m.marathon_name, u.first_name, u.last_name, u.email
    FROM org_message g JOIN marathon m ON m.marathon_id = g.marathon_id JOIN user u ON u.user_id = g.runner_id
    WHERE " . scope('m') . " GROUP BY g.marathon_id, g.runner_id, m.marathon_name, u.first_name, u.last_name, u.email ORDER BY last_at DESC");
$threads = $st->fetchAll();

$cur = null;
foreach ($threads as $t) if ((int)$t['marathon_id'] === $evId && (int)$t['runner_id'] === $runId) $cur = $t;
if (!$cur && $threads && !$evId && !$adminMode) { $cur = $threads[0]; $evId = (int)$cur['marathon_id']; $runId = (int)$cur['runner_id']; }
if (!$cur && !$threads) $adminMode = true;
if ($cur) $adminMode = false;
$admMsgs = []; $admUnread = adm_msg_unread_user($pdo, (int)$me['user_id']);
if ($adminMode) {
    $pdo->prepare("UPDATE admin_message SET user_read = 1 WHERE user_id = ? AND sender = 'admin'")->execute([$me['user_id']]);
    $admUnread = 0;
}
$am = $pdo->prepare('SELECT * FROM admin_message WHERE user_id = ? ORDER BY created_at, message_id'); $am->execute([$me['user_id']]);
$admMsgs = $am->fetchAll();
$hasAdm = !empty($admMsgs);   // already talking with the Runya admin: show that conversation in the list, like the runner's Messages page
$lastAdm = $hasAdm ? end($admMsgs) : null;
$msgs = [];
if ($cur) {
    $pdo->prepare("UPDATE org_message SET organizer_read = 1 WHERE marathon_id = ? AND runner_id = ? AND sender = 'runner'")->execute([$evId, $runId]);
    $m = $pdo->prepare('SELECT * FROM org_message WHERE marathon_id = ? AND runner_id = ? ORDER BY created_at, message_id');
    $m->execute([$evId, $runId]);
    $msgs = $m->fetchAll();
}

$pageTitle = 'Messages';
$active = 'messages';
include __DIR__ . '/includes/header.php';
echo org_msg_css();
?>
<div class="page-head">
    <div><h1>Messages</h1><p>Conversations with runners who wrote to you about your events. Replies show up in the runner's Messages page and bell.</p></div>
    <?php if (!$hasAdm): ?><div class="head-actions" style="margin-left:auto"><a class="btn btn-pink" href="messages.php?admin=1"><?php echo ico('support_agent'); ?> Message Runya Admin<?php if ($admUnread > 0): ?> <span class="dot" style="background:#fff;color:var(--pink);min-width:1.35rem;padding:0 .4rem;border-radius:99px;font:700 11.5px/1.35rem sans-serif;text-align:center"><?php echo $admUnread; ?></span><?php endif; ?></a></div><?php endif; ?>
</div>

<?php $showList = $threads || $hasAdm; ?>
<div class="chat<?php echo $showList ? '' : ' solo'; ?>"<?php echo $showList ? '' : ' style="grid-template-columns:1fr"'; ?>>
    <?php if ($showList): ?>
    <nav class="chat-list" aria-label="Conversations">
        <?php if ($hasAdm): ?>
            <a href="messages.php?admin=1" class="<?php echo $adminMode ? 'on' : ''; ?>">
                <?php if ($admUnread > 0): ?><span class="dot"><?php echo (int)$admUnread; ?></span><?php endif; ?>
                <b>Runya Admin</b>
                <small><?php echo e(mb_strimwidth(preg_replace('/\s+/', ' ', (string)$lastAdm['body']), 0, 40, '…')); ?> · <?php echo e(date('M j', strtotime($lastAdm['created_at']))); ?></small>
            </a>
        <?php endif; ?>
        <?php foreach ($threads as $t): $on = !$adminMode && (int)$t['marathon_id'] === $evId && (int)$t['runner_id'] === $runId; ?>
            <a href="messages.php?event=<?php echo (int)$t['marathon_id']; ?>&amp;runner=<?php echo (int)$t['runner_id']; ?>" class="<?php echo $on ? 'on' : ''; ?>">
                <?php if ((int)$t['unread'] > 0): ?><span class="dot"><?php echo (int)$t['unread']; ?></span><?php endif; ?>
                <b><?php echo e($t['first_name'] . ' ' . $t['last_name']); ?></b>
                <small><?php echo e($t['marathon_name']); ?> · <?php echo e(date('M j', strtotime($t['last_at']))); ?></small>
            </a>
        <?php endforeach; ?>
    </nav>
    <?php endif; ?>
    <div class="chat-box">
        <?php if ($adminMode): ?>
        <div class="chat-head"><h2>Runya Admin</h2><p><?php echo $hasAdm ? 'Runya Admin' : 'Message the Runya team. Their replies show here and in your Notifications.'; ?></p></div>
        <div class="chat-log"><?php echo $admMsgs ? org_msg_bubbles(array_map(fn($m) => $m + ['sender' => $m['sender'] === 'user' ? 'organizer' : 'admin'], $admMsgs), 'organizer', RUNNER_URL) : '<div class="chat-empty">No messages with the admin yet. Write one below.</div>'; ?></div>
        <form class="chat-form" method="post" enctype="multipart/form-data">
            <?php echo csrf_field(); ?><input type="hidden" name="to_admin" value="1">
            <textarea name="body" maxlength="2000" placeholder="<?php echo $hasAdm ? 'Write a message…' : 'Write a message to the Runya admin…'; ?>" required></textarea>
            <div class="row"><input type="file" name="attachment" accept="image/*,application/pdf" aria-label="Attach a photo or PDF"><button class="btn btn-pink" type="submit"><?php echo $hasAdm ? 'Send' : 'Send message'; ?></button></div>
        </form>
        <?php elseif ($cur): ?>
        <div class="chat-head"><h2><?php echo e($cur['first_name'] . ' ' . $cur['last_name']); ?></h2><p><?php echo e($cur['marathon_name']); ?> · <?php echo e($cur['email']); ?></p></div>
        <div class="chat-log"><?php echo org_msg_bubbles($msgs, 'organizer', RUNNER_URL); ?></div>
        <form class="chat-form" method="post" enctype="multipart/form-data">
            <?php echo csrf_field(); ?><input type="hidden" name="event_id" value="<?php echo $evId; ?>"><input type="hidden" name="runner_id" value="<?php echo $runId; ?>">
            <textarea name="body" maxlength="2000" placeholder="Write a reply…" required></textarea>
            <div class="row"><input type="file" name="attachment" accept="image/*,application/pdf" aria-label="Attach a photo or PDF"><button class="btn btn-pink" type="submit">Send reply</button></div>
        </form>
        <?php else: ?><div class="chat-empty">Choose a conversation.</div><?php endif; ?>
    </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>