<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_admin();
$pdo = getDbConnection();
require_once __DIR__ . '/../Runner/includes/org_messages.php';
adm_msg_table($pdo);

/* ---------- reply to an organizer ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $uid = (int)($_POST['user_id'] ?? 0);
    post_guard('messages.php?c=o' . $uid);
    $body = trim((string)($_POST['body'] ?? ''));
    $q = $pdo->prepare("SELECT user_id FROM user WHERE user_id = ? AND role = 'organizer'"); $q->execute([$uid]);
    if (!$q->fetchColumn()) flash('Organizer not found.');
    elseif ($body === '' || mb_strlen($body) > 2000) flash('Write a message of up to 2000 characters.');
    else {
        [$path, $fname, $err] = org_msg_upload($_FILES['attachment'] ?? null);
        if ($err) flash($err);
        else {
            adm_msg_add($pdo, $uid, 'admin', $body, $path, $fname);
            try {
                $pdo->prepare('INSERT INTO organizer_notification (user_id, marathon_id, type, title, body, link) VALUES (?,NULL,?,?,?,?)')
                    ->execute([$uid, 'inquiry', 'Message from Runya Admin', mb_substr($body, 0, 250), 'messages.php?admin=1']);
            } catch (Throwable $e) {}
            audit('message_reply', 'messages', 'Replied to organizer #' . $uid . ': ' . mb_substr($body, 0, 200), $uid);
            flash('Reply sent. It shows in the organizer\'s Messages.');
        }
    }
    header('Location: messages.php?c=o' . $uid); exit;
}

/* ---------- conversations: organizers + runner inquiries ---------- */
$convs = [];
foreach ($pdo->query("SELECT g.user_id, MAX(g.created_at) last_at, SUM(g.sender = 'user' AND g.admin_read = 0) unread, CONCAT(u.first_name, ' ', u.last_name) name, u.email, u.organization
        FROM admin_message g JOIN user u ON u.user_id = g.user_id GROUP BY g.user_id, u.first_name, u.last_name, u.email, u.organization")->fetchAll() as $r) {
    $convs['o' . $r['user_id']] = ['key' => 'o' . $r['user_id'], 'kind' => 'org', 'id' => (int)$r['user_id'], 'name' => $r['name'], 'sub' => 'Organizer' . ($r['organization'] ? ' · ' . $r['organization'] : ''), 'email' => $r['email'], 'at' => $r['last_at'], 'unread' => (int)$r['unread']];
}
$unreadInq = unread_inquiry_ids();
try {
    foreach ($pdo->query("SELECT i.inquiry_id, i.inquiry_type, i.email, i.message, i.created_at, i.user_id, CONCAT(u.first_name, ' ', u.last_name) sender,
            GREATEST(i.created_at, COALESCE((SELECT MAX(f.created_at) FROM inquiry_followup f WHERE f.inquiry_id = i.inquiry_id), i.created_at)) last_at
        FROM inquiry i LEFT JOIN user u ON u.user_id = i.user_id ORDER BY i.created_at DESC LIMIT 100")->fetchAll() as $r) {
        $convs['i' . $r['inquiry_id']] = ['key' => 'i' . $r['inquiry_id'], 'kind' => 'inq', 'id' => (int)$r['inquiry_id'], 'name' => $r['sender'] ?: 'Guest', 'row' => $r,
            'sub' => $r['inquiry_type'] === 'host_fun_run' ? 'Runner · Host a fun run' : 'Runner · ' . mb_strimwidth($r['message'], 0, 32, '…'), 'email' => $r['email'], 'at' => $r['last_at'], 'unread' => in_array((int)$r['inquiry_id'], $unreadInq, true) ? 1 : 0];
    }
} catch (Throwable $e) {}
uasort($convs, fn($a, $b) => strcmp($b['at'], $a['at']));

$sel = (string)($_GET['c'] ?? '');
if (!isset($convs[$sel])) $sel = $convs ? array_key_first($convs) : '';
$cur = $convs[$sel] ?? null;
$msgs = []; $thread = [];
if ($cur && $cur['kind'] === 'org') {
    $pdo->prepare("UPDATE admin_message SET admin_read = 1 WHERE user_id = ? AND sender = 'user'")->execute([$cur['id']]);
    $m = $pdo->prepare('SELECT * FROM admin_message WHERE user_id = ? ORDER BY created_at, message_id'); $m->execute([$cur['id']]);
    $msgs = $m->fetchAll();
    $cur['unread'] = 0; $convs[$sel]['unread'] = 0;
} elseif ($cur) {
    mark_notif_read('inquiry', $cur['id']);
    $convs[$sel]['unread'] = 0;
    $r = $cur['row'];
    $thread[] = ['who' => 'runner', 'body' => $r['message'], 'photos' => [], 'link' => null, 'at' => $r['created_at']];
    try {
        require_once __DIR__ . '/../Runner/includes/runner_messages.php'; runner_msg_table($pdo);
        foreach ($pdo->query('SELECT body, link, photos, created_at FROM runner_message WHERE inquiry_id = ' . (int)$cur['id']) as $m)
            $thread[] = ['who' => 'admin', 'body' => $m['body'], 'link' => $m['link'], 'photos' => json_decode((string)$m['photos'], true) ?: [], 'at' => $m['created_at']];
        foreach ($pdo->query('SELECT body, photos, created_at FROM inquiry_followup WHERE inquiry_id = ' . (int)$cur['id']) as $m)
            $thread[] = ['who' => 'runner', 'body' => $m['body'], 'link' => null, 'photos' => json_decode((string)($m['photos'] ?? ''), true) ?: [], 'at' => $m['created_at']];
    } catch (Throwable $e) {}
    usort($thread, fn($a, $b) => strcmp($a['at'], $b['at']));
}

$pageTitle = 'Messages'; $active = 'messages'; $welcome = 'Conversations with organizers and runners who wrote to the Runya team.';
require __DIR__ . '/includes/layout.php';
if ($m = flash()): ?><p class="note"><?= ico('info') ?><?= e($m) ?></p><?php endif;
echo org_msg_css();
?>
<?php if (!$convs): ?>
  <section class="card"><p class="muted" style="padding:1.5rem;text-align:center"><?= ico('forum') ?> No messages yet. Runner inquiries and organizer messages will appear here.</p></section>
<?php else: ?>
<div class="chat">
  <nav class="chat-list" aria-label="Conversations">
    <?php foreach ($convs as $c): ?>
      <a href="messages.php?c=<?= e($c['key']) ?>" class="<?= $c['key'] === $sel ? 'on' : '' ?>">
        <?php if ($c['unread'] > 0): ?><span class="dot"><?= $c['kind'] === 'org' ? (int)$c['unread'] : '•' ?></span><?php endif; ?>
        <b><?= e($c['name']) ?></b><small><?= e($c['sub']) ?> · <?= e(date('M j', strtotime($c['at']))) ?></small>
      </a>
    <?php endforeach; ?>
  </nav>
  <div class="chat-box">
    <?php if ($cur): ?>
      <div class="chat-head"><h2><?= e($cur['name']) ?></h2><p><?= e($cur['sub']) ?> · <?= e($cur['email']) ?></p></div>
      <?php if ($cur['kind'] === 'org'): ?>
        <div class="chat-log"><?= org_msg_bubbles($msgs, 'admin', '../Runner/') ?></div>
        <form class="chat-form" method="post" enctype="multipart/form-data">
          <?= csrf_field() ?><input type="hidden" name="user_id" value="<?= (int)$cur['id'] ?>">
          <textarea name="body" maxlength="2000" placeholder="Write a reply…" required></textarea>
          <div class="row"><input type="file" name="attachment" accept="image/*,application/pdf" aria-label="Attach a photo or PDF"><button class="btn" type="submit"><?= ico('send') ?>Send reply</button></div>
        </form>
      <?php else: ?>
        <div class="chat-log">
          <?php foreach ($thread as $t): $mine = $t['who'] === 'admin'; ?>
            <div class="msg-b<?= $mine ? ' me' : '' ?>"><?= nl2br(e($t['body'])) ?>
              <?php foreach ($t['photos'] as $ph): ?><a href="<?= e(poster($ph)) ?>" target="_blank" rel="noopener"><img src="<?= e(poster($ph)) ?>" alt=""></a><?php endforeach; ?>
              <?php if ($t['link']): ?><br><a class="att" href="<?= e($t['link']) ?>" target="_blank" rel="noopener noreferrer"><?= e($t['link']) ?></a><?php endif; ?>
              <time><?= e(date('M j, g:i A', strtotime($t['at']))) ?></time></div>
          <?php endforeach; ?>
        </div>
        <form class="chat-form" method="post" action="notifications.php">
          <?= csrf_field() ?><input type="hidden" name="action" value="reply"><input type="hidden" name="id" value="<?= (int)$cur['id'] ?>"><input type="hidden" name="return" value="messages">
          <small class="muted"><?= $cur['row']['user_id'] ? 'Shown in the runner\'s Notifications (From Runya).' : 'Guest sender: the reply is emailed to ' . e($cur['email']) . '.' ?></small>
          <textarea name="reply" maxlength="2000" placeholder="Write a reply…" required></textarea>
          <div class="row"><span></span><button class="btn" type="submit"><?= ico('send') ?>Send reply</button></div>
        </form>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout_end.php';