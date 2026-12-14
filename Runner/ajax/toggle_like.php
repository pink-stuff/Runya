<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_post_json();
if (!is_logged_in()) json_out(['success' => false, 'message' => 'Please log in to like photos.'], 401);

$pid = (int)($_POST['photo_id'] ?? 0);
$uid = (int)$_SESSION['user_id'];
$pdo = getDbConnection();

$chk = $pdo->prepare("SELECT like_count FROM gallery_photo WHERE photo_id = ? AND status = 'published'");
$chk->execute([$pid]);
if ($chk->fetchColumn() === false) json_out(['success' => false, 'message' => 'Photo not found.'], 404);

$del = $pdo->prepare('DELETE FROM gallery_like WHERE photo_id = ? AND user_id = ?');
$del->execute([$pid, $uid]);
if ($del->rowCount() > 0) {
    $pdo->prepare('UPDATE gallery_photo SET like_count = GREATEST(like_count - 1, 0) WHERE photo_id = ?')->execute([$pid]);
    $liked = false;
} else {
    $pdo->prepare('INSERT IGNORE INTO gallery_like (photo_id, user_id) VALUES (?, ?)')->execute([$pid, $uid]);
    $pdo->prepare('UPDATE gallery_photo SET like_count = like_count + 1 WHERE photo_id = ?')->execute([$pid]);
    $liked = true;
}
$n = $pdo->prepare('SELECT like_count FROM gallery_photo WHERE photo_id = ?');
$n->execute([$pid]);
json_out(['success' => true, 'liked' => $liked, 'count' => (int)$n->fetchColumn()]);
