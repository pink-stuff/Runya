<?php
/**
 * Organizer log in now lives on the shared login page (Runner/login.php), which lets people pick
 * "Runner" or "Event Organizer" just like sign-up. This file keeps every old link working:
 * it forwards to the shared page with Organizer pre-selected and keeps any ?verified / ?google_error / ?out flags.
 */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/includes/bootstrap.php';

if (current_org()) redirect('index.php');

$q = $_GET;
unset($q['role']);
redirect(RUNNER_URL . 'login.php?' . http_build_query(['role' => 'organizer'] + $q));