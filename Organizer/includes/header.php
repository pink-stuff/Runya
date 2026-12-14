<?php
/**
 * Organizer page shell: <head>, indigo frame, white stage, sidebar and top bar.
 * Set before including:  $pageTitle, $active (nav key), $pageCss (array), $pageJs (array)
 * Close with includes/footer.php
 */
require_once __DIR__ . '/bootstrap.php';
$me = require_org();

$pageTitle = $pageTitle ?? 'Dashboard';
$active    = $active ?? '';
$pageCss   = $pageCss ?? [];
$pageJs    = $pageJs ?? [];
$unread    = unread_count();
require_once __DIR__ . '/../../Runner/includes/org_messages.php';
$msgUnread = org_msg_unread_organizer(getDbConnection(), (int)current_org()['user_id']) + adm_msg_unread_user(getDbConnection(), (int)current_org()['user_id']);

function asset(string $path): string { return $path . '?v=' . (@filemtime(dirname(__DIR__) . '/' . $path) ?: 1); }

$nav = [
    ['group' => 'Overview'],
    ['key' => 'dashboard',     'label' => 'Dashboard',          'href' => 'index.php',         'icon' => 'space_dashboard'],
    ['key' => 'events',        'label' => 'My Events',          'href' => 'events.php',        'icon' => 'event'],
    ['group' => 'Participants'],
    ['key' => 'registrations', 'label' => 'Registrations',      'href' => 'registrations.php', 'icon' => 'how_to_reg'],
    ['key' => 'participants',  'label' => 'Participants',       'href' => 'participants.php',  'icon' => 'groups'],
    ['group' => 'Race day'],
    ['key' => 'finance',       'label' => 'Registration Fees',  'href' => 'finance.php',       'icon' => 'payments'],
    ['key' => 'kits',          'label' => 'Kit Claiming',       'href' => 'kits.php',          'icon' => 'inventory_2'],
    ['key' => 'bibs',          'label' => 'Bib Generation',     'href' => 'bibs.php',          'icon' => 'confirmation_number'],
    ['key' => 'certificates',  'label' => 'Finisher Certificates', 'href' => 'certificates.php', 'icon' => 'workspace_premium'],
    ['group' => 'Communicate'],
    ['key' => 'announcements', 'label' => 'Announcements',      'href' => 'announcements.php', 'icon' => 'campaign'],
    ['key' => 'messages',      'label' => 'Messages',           'href' => 'messages.php',      'icon' => 'forum', 'count' => $msgUnread],
    ['key' => 'notifications', 'label' => 'Notifications',      'href' => 'notifications.php', 'icon' => 'notifications', 'count' => $unread],
    ['group' => 'Account'],
    ['key' => 'account',       'label' => 'My Account',         'href' => 'account.php',       'icon' => 'person'],
    ['key' => 'settings',      'label' => 'Account Settings',   'href' => 'settings.php',      'icon' => 'lock'],
];
$flashes = take_flash();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo e($pageTitle); ?> — <?php echo e(ORG_SITE); ?></title>
    <meta name="theme-color" content="#ffffff">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800;900&amp;family=Plus+Jakarta+Sans:ital,wght@0,400;0,500;0,600;0,700;0,800;1,700;1,800&amp;display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&amp;display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(RUNNER_URL . 'assets/css/runya.css'); ?>">
    <link rel="stylesheet" href="<?php echo e(asset('assets/css/organizer.css')); ?>">
<?php foreach ($pageCss as $css): ?>
    <link rel="stylesheet" href="<?php echo e(asset($css)); ?>">
<?php endforeach; ?>
    <script>
      document.documentElement.classList.add('no-icons');
      if (document.fonts && document.fonts.load) {
        document.fonts.load('24px "Material Symbols Outlined"', 'search').then(function (f) {
          if (f && f.length) document.documentElement.classList.remove('no-icons');
        });
      }
    </script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" defer></script>
</head>
<body class="org" data-csrf="<?php echo e(csrf_token()); ?>">
<div class="frame">
<div class="stage org-stage">

<aside class="org-side" id="orgSide" aria-label="Organizer navigation">
    <a class="org-brand" href="index.php" aria-label="Runya Organizer home">
        <img src="<?php echo e(RUNNER_URL); ?>assets/img/runya-logo.png" alt="Runya" width="120" height="35">
        <span>Organizer</span>
    </a>
    <nav class="org-nav">
        <?php foreach ($nav as $n): ?>
            <?php if (isset($n['group'])): ?>
                <p class="nav-group"><?php echo e($n['group']); ?></p>
            <?php else: ?>
                <a href="<?php echo e($n['href']); ?>" class="<?php echo $active === $n['key'] ? 'active' : ''; ?>"<?php echo $active === $n['key'] ? ' aria-current="page"' : ''; ?>>
                    <?php echo ico($n['icon']); ?><span><?php echo e($n['label']); ?></span>
                    <?php if (!empty($n['count'])): ?><em class="nav-count"><?php echo (int)$n['count']; ?></em><?php endif; ?>
                </a>
            <?php endif; ?>
        <?php endforeach; ?>
    </nav>
    <div class="side-foot">
        <a href="<?php echo e(RUNNER_URL); ?>public_view.php" target="_blank" rel="noopener"><?php echo ico('open_in_new'); ?> View public site</a>
    </div>
</aside>
<div class="side-scrim" id="sideScrim"></div>

<div class="org-main">
    <header class="org-top">
        <button type="button" class="icon-btn side-toggle" id="sideToggle" aria-label="Open menu" aria-controls="orgSide" aria-expanded="false"><span class="burger" aria-hidden="true"><i></i><i></i><i></i></span></button>
        <div class="top-title">
            <b>Organizer Dashboard</b>
            <small><?php echo date('l, F j, Y'); ?></small>
        </div>
        <div class="top-actions">
            <a class="icon-btn bell" href="notifications.php" aria-label="Notifications<?php echo $unread ? ' (' . $unread . ' unread)' : ''; ?>">
                <?php echo ico('notifications'); ?>
                <?php if ($unread): ?><span class="bell-dot"></span><?php endif; ?>
            </a>
            <div class="dropdown user-dropdown">
                <button type="button" class="user-pill dropdown-toggle" aria-haspopup="true" aria-expanded="false">
                    <?php echo avatar_html($me, 'sm'); ?>
                    <span class="user-pill-name"><?php echo e(org_name($me)); ?></span>
                    <?php echo ico('expand_more', 'caret'); ?>
                </button>
                <div class="dropdown-menu" role="menu">
                    <a href="account.php" role="menuitem"><?php echo ico('person'); ?> My Account</a>
                    <a href="settings.php" role="menuitem"><?php echo ico('lock'); ?> Account Settings</a>
                    <a href="logout.php" id="logoutBtn" class="dropdown-danger" role="menuitem"><?php echo ico('logout'); ?> Log out</a>
                </div>
            </div>
        </div>
    </header>

    <main class="org-page" id="main">
<?php foreach ($flashes as $f): ?>
        <div class="flash flash-<?php echo e($f['t']); ?>" role="status"><?php echo ico($f['t'] === 'error' ? 'error' : 'check_circle'); ?> <?php echo e($f['m']); ?></div>
<?php endforeach; ?>