<?php
/** Polled by register_payment.php while the runner is paying in GCash. Returns {status: paid|pending|failed|none, message}. */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/reg_flow.php';
require_once __DIR__ . '/../includes/payment.php';
require_post_json();
if (!is_logged_in()) json_out(['status' => 'error', 'message' => 'Please log in again.'], 401);

$pdo = getDbConnection();
release_expired_holds($pdo);

$r = load_registration($pdo, (int)($_POST['id'] ?? 0), (int)$_SESSION['user_id']);
if (!$r) json_out(['status' => 'failed', 'message' => 'Your slot hold expired. Please start your registration again.']);

json_out(gcash_settle($pdo, $r));
