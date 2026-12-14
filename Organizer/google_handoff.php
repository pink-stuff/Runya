<?php
/**
 * Landing page for a brand-new organizer who chose "Event Organizer" on the Runner site's Google role page
 * (Runner/complete_google_signup.php). It verifies the one-time token and opens the organizer dashboard directly.
 */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../Runner/includes/google_auth.php';

$pdo = getDbConnection();
$tok = (string)($_GET['t'] ?? '');

if (current_org()) redirect('index.php');

$u = google_handoff_user($pdo, $tok);
if (!$u || $u['account_status'] !== 'active') redirect('login.php?google_error=expired');

$st = $pdo->prepare('SELECT ' . org_cols() . ' FROM user WHERE user_id = ?');
$st->execute([$u['user_id']]);
login_org($st->fetch());                      // also stamps last_login_at, which makes this token single-use
redirect('index.php?welcome=1&new=1');