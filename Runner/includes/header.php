<?php
/**
 * Runya - shared page opening: <head>, indigo frame, white stage and the site header.
 * Set before including:  $pageTitle, $activeNav ('home'|'calendar'|'gallery'|'contact'|'notifications'|''), $bodyClass, $pageCss (array), $headExtra
 * Close the page with includes/footer.php
 */
require_once __DIR__ . '/bootstrap.php';

$pageTitle = $pageTitle ?? SITE_NAME;
$activeNav = $activeNav ?? '';
$bodyClass = $bodyClass ?? '';
$pageCss   = $pageCss ?? [];
$headExtra = $headExtra ?? '';

$me = current_user();
$bellCount = 0;   // unread notifications (from Runya admin and event organizers)
if ($me) {
    try {
        $st = getDbConnection()->prepare(
            "SELECT COUNT(*) FROM notification n
              WHERE (n.audience = 'all'
                     OR EXISTS (SELECT 1 FROM registration g WHERE g.user_id = ? AND g.marathon_id = n.marathon_id AND g.status IN ('pending','confirmed')))
                AND NOT EXISTS (SELECT 1 FROM notification_read r WHERE r.notification_id = n.notification_id AND r.user_id = ?)"
        );
        $st->execute([$me['user_id'], $me['user_id']]);
        $bellCount = (int)$st->fetchColumn();
        require_once __DIR__ . '/runner_messages.php';
        $bellCount += runner_msg_unread(getDbConnection(), (int)$me['user_id']);
        $bellCount += announcement_unread(getDbConnection(), (int)$me['user_id']);
    } catch (Throwable $e) {
        $bellCount = 0;
    }
}

$navLinks = [
    ['key' => 'home',     'label' => 'Home',           'href' => 'index.php'],
    ['key' => 'calendar', 'label' => 'Event Calendar', 'href' => 'event_calendar.php'],
    ['key' => 'gallery',  'label' => 'Gallery',        'href' => 'gallery.php'],
    ['key' => 'contact',  'label' => 'Contact Us',     'href' => 'contact.php'],
];

function asset(string $path): string
{
    $file = dirname(__DIR__) . '/' . $path;
    return $path . '?v=' . (@filemtime($file) ?: 1);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo e($pageTitle); ?></title>
    <meta name="theme-color" content="#ffffff">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800;900&amp;family=Plus+Jakarta+Sans:ital,wght@0,400;0,500;0,600;0,700;0,800;1,700;1,800&amp;display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&amp;display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(asset('assets/css/runya.css')); ?>">
<?php foreach ($pageCss as $css): ?>
    <link rel="stylesheet" href="<?php echo e(asset($css)); ?>">
<?php endforeach; ?>
    <script>
      // keep icon names hidden until the Material Symbols font is really available
      document.documentElement.classList.add('no-icons');
      if (document.fonts && document.fonts.load) {
        document.fonts.load('24px "Material Symbols Outlined"', 'search').then(function (f) {
          if (f && f.length) document.documentElement.classList.remove('no-icons');
        });
      }
    </script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" defer></script>
    <?php echo $headExtra; ?>
    <style>.dropdown-menu .msg-count{margin-left:auto;min-width:1.4rem;padding:0 .45rem;border-radius:99px;background:var(--pink,#e61b72);color:#fff;font:700 11.5px/1.4rem var(--font-display,sans-serif);text-align:center}.dropdown-menu a:has(.msg-count){display:flex;align-items:center;gap:.6rem}</style>
</head>
<body class="<?php echo e($bodyClass); ?>" data-csrf="<?php echo e(csrf_token()); ?>" data-logged-in="<?php echo $me ? '1' : '0'; ?>">

<div class="frame">
<div class="stage">

<header class="site-header" id="siteHeader">
    <a class="logo" href="index.php" aria-label="Runya home">
        <img src="assets/img/runya-logo.png" alt="Runya" width="144" height="42"><span class="logo-tag">Southern Leyte Fun Run Hub</span>
    </a>

    <nav class="main-nav" id="mainNav" aria-label="Primary">
        <?php foreach ($navLinks as $l): ?>
            <a href="<?php echo e($l['href']); ?>" class="<?php echo $activeNav === $l['key'] ? 'active' : ''; ?>"<?php echo $activeNav === $l['key'] ? ' aria-current="page"' : ''; ?>><?php echo e($l['label']); ?></a>
        <?php endforeach; ?>
        <?php if (!$me): ?>
            <div class="nav-auth-mobile">
                <a href="login.php" class="btn btn-ghost">Login</a>
                <a href="register.php" class="btn btn-cyan">Sign Up</a>
            </div>
        <?php endif; ?>
    </nav>

    <div class="nav-actions">
        <?php if ($me): ?>
            <a class="icon-btn bell" href="notifications.php" aria-label="Notifications<?php echo $bellCount ? ' (' . $bellCount . ' unread)' : ''; ?>">
                <?php echo ico('notifications'); ?>
                <?php if ($bellCount): ?><span class="bell-dot"></span><?php endif; ?>
            </a>
            <div class="dropdown user-dropdown">
                <button type="button" class="user-pill dropdown-toggle" aria-haspopup="true" aria-expanded="false">
                    <?php echo avatar_html($me, 'sm'); ?>
                    <span class="user-pill-name"><?php echo e($me['first_name'] . ' ' . $me['last_name']); ?></span>
                    <?php echo ico('expand_more', 'caret'); ?>
                </button>
                <div class="dropdown-menu" role="menu">
                    <a href="profile.php?tab=upcoming" role="menuitem"><?php echo ico('person'); ?> Profile</a>
                    <?php require_once __DIR__ . '/org_messages.php'; $msgUnread = org_msg_unread_runner(getDbConnection(), (int)$me['user_id']); ?>
                    <a href="messages.php" role="menuitem"><?php echo ico('forum'); ?> Messages<?php if ($msgUnread): ?><span class="msg-count" aria-label="<?php echo $msgUnread; ?> unread"><?php echo $msgUnread > 99 ? '99+' : $msgUnread; ?></span><?php endif; ?></a>
                    <a href="account.php" role="menuitem"><?php echo ico('settings'); ?> Account Settings</a>
                    <a href="logout.php" id="logoutBtn" class="dropdown-danger" role="menuitem"><?php echo ico('logout'); ?> Logout</a>
                </div>
            </div>
        <?php else: ?>
            <div class="dropdown account-dropdown">
                <button type="button" class="icon-btn dropdown-toggle" aria-label="Account" aria-haspopup="true" aria-expanded="false"><?php echo ico('person'); ?></button>
                <div class="dropdown-menu" role="menu">
                    <a href="login.php" role="menuitem">Login</a>
                    <a href="register.php" class="btn btn-cyan" role="menuitem">Sign Up</a>
                </div>
            </div>
        <?php endif; ?>

        <button type="button" class="icon-btn menu-toggle" id="menuToggle" aria-label="Menu" aria-controls="mainNav" aria-expanded="false"><span class="burger" aria-hidden="true"><i></i><i></i><i></i></span></button>
    </div>

</header>

<main class="page" id="main">
<?php if (($_COOKIE['runya_public_view'] ?? '') === '1'): ?>
    <div class="flash-bar" role="status" style="display:flex;gap:.8rem;flex-wrap:wrap;align-items:center;justify-content:space-between"><span><?php echo ico('info'); ?> You are viewing the public site as a guest.</span>
        <span><a href="public_view.php?exit=1">Exit public view</a></span></div>
<?php endif; ?>
<?php if (!empty($_SESSION['flash'])): ?>
    <div class="flash-bar" role="status"><?php echo ico('info'); ?> <?php echo e($_SESSION['flash']); ?></div>
<?php unset($_SESSION['flash']); endif; ?>