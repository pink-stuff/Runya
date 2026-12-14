<?php
/** Shared opening/closing markup for the organizer login and sign-up pages (no sidebar). */
require_once __DIR__ . '/bootstrap.php';

function auth_open(string $title, string $heading, string $lead, array $perks): void
{
    $v = fn($p) => $p . '?v=' . (@filemtime(dirname(__DIR__) . '/' . $p) ?: 1);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo e($title); ?> — <?php echo e(ORG_SITE); ?></title>
    <meta name="theme-color" content="#ffffff">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800;900&amp;family=Plus+Jakarta+Sans:ital,wght@0,400;0,500;0,600;0,700;0,800;1,700;1,800&amp;display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&amp;display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(RUNNER_URL . 'assets/css/runya.css'); ?>">
    <link rel="stylesheet" href="<?php echo e(RUNNER_URL . 'assets/css/auth.css'); ?>">
    <link rel="stylesheet" href="<?php echo e($v('assets/css/organizer.css')); ?>">
    <script>
      document.documentElement.classList.add('no-icons');
      if (document.fonts && document.fonts.load) {
        document.fonts.load('24px "Material Symbols Outlined"', 'search').then(function (f) { if (f && f.length) document.documentElement.classList.remove('no-icons'); });
      }
    </script>
</head>
<body class="org org-auth" data-csrf="<?php echo e(csrf_token()); ?>">
<div class="frame auth-wrap"><div class="stage">
<div class="auth-grid">
    <aside class="auth-side">
        <a class="auth-brand" href="login.php"><img src="<?php echo e(RUNNER_URL); ?>assets/img/runya-logo.png" alt="Runya"><span>Organizer</span></a>
        <h1 style="margin-top:1rem"><?php echo $heading; ?></h1>
        <p><?php echo e($lead); ?></p>
        <ul class="auth-perks">
            <?php foreach ($perks as [$icon, $text]): ?><li><?php echo ico($icon); ?> <?php echo e($text); ?></li><?php endforeach; ?>
        </ul>
        <dl class="auth-stats">
            <div><dt>Southern Leyte</dt><dd>Fun run hub</dd></div>
            <div><dt class="pink">GCash</dt><dd>Paid registrations</dd></div>
        </dl>
    </aside>
    <div class="auth-form">
<?php
}

function auth_close(): void
{
    ?>
    </div>
</div>
</div></div>
<script src="<?php echo e('assets/js/organizer.js?v=' . (@filemtime(dirname(__DIR__) . '/assets/js/organizer.js') ?: 1)); ?>"></script>
</body>
</html>
<?php
}
