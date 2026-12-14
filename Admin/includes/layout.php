<?php
/** Opens the admin shell. Set $pageTitle, $active (nav key) before including; close with layout_end.php */
$admin = require_admin();
$pageTitle = $pageTitle ?? 'Dashboard';
$active = $active ?? 'dashboard';
$welcome = $welcome ?? '';
$unread = unread_notif_count((int)$admin['user_id']);
$msgUnread = admin_msg_unread();
$photoPending = pending_photo_count();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?> · Runya Admin</title>
<meta name="theme-color" content="#1b164f">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/css/admin.css?v=<?= @filemtime(__DIR__ . '/../assets/css/admin.css') ?: 1 ?>">
<link rel="stylesheet" href="assets/css/admin-alerts.css?v=<?= @filemtime(__DIR__ . '/../assets/css/admin-alerts.css') ?: 1 ?>">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" defer></script>
</head>
<body>
<div class="shell">
  <aside class="side" id="side">
    <a class="brand" href="index.php"><img src="assets/img/runya-logo.png" alt="Runya"><span class="chip">Admin</span></a>
    <nav>
      <?php foreach (nav_groups() as $group => $items): ?>
        <p class="nav-h"><?= e($group) ?></p>
        <?php foreach ($items as [$key, $label, $icon, $href]): ?>
          <a href="<?= e($href) ?>" class="nav-a<?= $key === $active ? ' on' : '' ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>><?= ico($icon) ?><?= e($label) ?><?php if ($key === 'messages' && $msgUnread): ?><span class="notif-badge" style="position:static;margin-left:auto"><?= $msgUnread > 99 ? '99+' : $msgUnread ?></span><?php endif; ?><?php if ($key === 'gallery' && $photoPending): ?><span class="notif-badge" style="position:static;margin-left:auto" title="Photos waiting for review"><?= $photoPending > 99 ? '99+' : $photoPending ?></span><?php endif; ?></a>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </nav>
    <div class="side-card"><b>Run Together.</b><span>Stronger Southern Leyte.</span></div>
  </aside>
  <div class="scrim" id="scrim"></div>
  <div class="main">
    <header class="top">
      <button class="icon-btn menu-btn" id="menuBtn" aria-label="Open menu"><?= ico('menu') ?></button>
      <div class="top-title">
        <h1><?= e($pageTitle) ?></h1>
        <?php if ($welcome): ?><p><?= e($welcome) ?></p><?php endif; ?>
      </div>
      <div class="top-r">
        <a class="icon-btn<?= $active === 'notifications' ? ' on' : '' ?>" href="notifications.php"<?= $active === 'notifications' ? ' aria-current="page"' : '' ?> aria-label="Notifications<?= $unread ? ' (' . $unread . ' unread)' : '' ?>"><?= ico('notifications') ?><?php if ($unread): ?><span class="notif-badge"><?= $unread > 99 ? '99+' : $unread ?></span><?php endif; ?></a>
        <details class="me">
          <summary><?= avatar_html($admin) ?><span class="me-n"><?= e($admin['first_name']) ?></span><?= ico('expand_more') ?></summary>
          <div class="me-menu">
            <p><b><?= e($admin['first_name'] . ' ' . $admin['last_name']) ?></b><span><?= e($admin['email']) ?></span></p>
            <a href="settings.php"><?= ico('manage_accounts') ?>Account settings</a>
            <a href="logout.php"><?= ico('logout') ?>Sign out</a>
          </div>
        </details>
      </div>
    </header>
    <main class="content">