<?php
/** AJAX: "Forgot password?" on Account Settings -> emails the signed-in organizer a reset link (sent to their own address). */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../Runner/includes/password_reset.php';

require_post_json();

$me    = current_org();
$email = $me ? (string)$me['email'] : strtolower(trim((string)($_POST['email'] ?? '')));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_out(['success' => false, 'message' => 'Please enter a valid email address.']);
}

try {
    $err = send_password_reset(getDbConnection(), $email);
} catch (Throwable $e) {
    error_log('Runya organizer password reset: ' . $e->getMessage());
    json_out(['success' => false, 'message' => 'Something went wrong. Please try again.'], 500);
}
if ($err !== null) {
    error_log('Runya organizer password reset email: ' . $err);
    json_out(['success' => false, 'message' => strpos($err, 'wait') !== false ? $err : 'We could not send the email right now. Please try again in a moment.']);
}
if ($me) audit('account.password_reset_requested', 'user', (int)$me['user_id'], null, 'Requested a password reset email');

// same answer whether or not the address has an account, so nobody can probe which emails are registered
[$local, $domain] = explode('@', $email, 2);
json_out(['success' => true, 'message' => 'If that email has a Runya account, a reset link is on its way to ' . substr($local, 0, 2) . str_repeat('*', max(1, strlen($local) - 2)) . '@' . $domain . '.']);