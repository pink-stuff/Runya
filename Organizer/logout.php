<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (!empty($_SESSION['org_id'])) trail_log('organizer', (int)$_SESSION['org_id'], 'logout', 'auth', 'Signed out', (int)$_SESSION['org_id']);
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', $p['secure'] ?? false, $p['httponly'] ?? true);
}
session_destroy();
// straight to the shared login page with Organizer pre-selected (no extra hop), so the runner session in another tab is never involved
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Location: ../Runner/login.php?role=organizer&logged_out=1');
exit;