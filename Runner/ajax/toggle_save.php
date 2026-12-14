<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_post_json();
if (!is_logged_in()) json_out(['success' => false, 'message' => 'Please log in to save events.'], 401);

$mid = (int)($_POST['marathon_id'] ?? 0);
$pdo = getDbConnection();
$uid = (int)$_SESSION['user_id'];

$chk = $pdo->prepare("SELECT 1 FROM marathon WHERE marathon_id = ? AND status = 'published'");
$chk->execute([$mid]);
if (!$chk->fetchColumn()) json_out(['success' => false, 'message' => 'Event not found.'], 404);

$del = $pdo->prepare('DELETE FROM saved_event WHERE user_id = ? AND marathon_id = ?');
$del->execute([$uid, $mid]);
if ($del->rowCount() > 0) {
    json_out(['success' => true, 'saved' => false]);
}
$pdo->prepare('INSERT IGNORE INTO saved_event (user_id, marathon_id) VALUES (?, ?)')->execute([$uid, $mid]);
json_out(['success' => true, 'saved' => true]);
