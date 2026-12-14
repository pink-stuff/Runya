<?php
// Step 2 of "Continue with Google" for organizers: Google sends the visitor back here with a one-time code.
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../Runner/includes/google_config.php';
require_once __DIR__ . '/../Runner/includes/google_auth.php';

function org_google_fail(string $code): void
{
    unset($_SESSION['org_google_state']);
    redirect('login.php?google_error=' . $code);
}

if (!google_configured()) org_google_fail('not_configured');
if (isset($_GET['error'])) org_google_fail('denied');

$state = (string)($_SESSION['org_google_state'] ?? '');
unset($_SESSION['org_google_state']);
if ($state === '' || !hash_equals($state, (string)($_GET['state'] ?? ''))) org_google_fail('state');

$code = (string)($_GET['code'] ?? '');
if ($code === '') org_google_fail('failed');

$tok = google_http('POST', 'https://oauth2.googleapis.com/token', [
    'code'          => $code,
    'client_id'     => GOOGLE_CLIENT_ID,
    'client_secret' => GOOGLE_CLIENT_SECRET,
    'redirect_uri'  => google_redirect_uri(),
    'grant_type'    => 'authorization_code',
]);
if (empty($tok['access_token'])) {
    error_log('Runya organizer Google token error: ' . json_encode($tok));
    org_google_fail('failed');
}

$info  = google_http('GET', 'https://openidconnect.googleapis.com/v1/userinfo', null, $tok['access_token']);
$email = strtolower(trim((string)($info['email'] ?? '')));
if ($email === '' || empty($info['email_verified'])) org_google_fail('unverified');   // only trust addresses Google has verified

$sub = (string)($info['sub'] ?? '');
if ($sub === '') org_google_fail('failed');

try {
    $pdo = getDbConnection();
    $u   = google_find_user($pdo, $sub, $email);
    if ($u && !google_is_confirmed($u)) $u = null;   // never-confirmed email sign-up: treated as new

    // ---- Case B: no Runya account yet. Create NOTHING; let the person choose Runner / Event Organizer first. ----
    if (!$u) {
        $first = trim((string)($info['given_name'] ?? ''));
        $last  = trim((string)($info['family_name'] ?? ''));
        if ($first === '') $first = trim((string)strstr($email, '@', true));
        google_set_pending($sub, $email, $first, $last);
        redirect('complete_google_signup.php');
    }

    // ---- Case A: existing account ----
    if ($u['role'] === 'user') {                               // runners live on the Runner site (separate session)
        header('Location: ' . google_handoff_url('Runner', $email));
        exit;
    }
    if ($u['role'] !== 'organizer') org_google_fail('wrongrole');
    if ($u['account_status'] !== 'active') org_google_fail('suspended');

    // Google proved who they are; now ask for their Runya password before signing in
    google_set_login_pending((int)$u['user_id'], $email, $sub);
    redirect('google_password.php');
} catch (Throwable $e) {
    error_log('Runya organizer Google sign-in failed: ' . $e->getMessage());
    org_google_fail('failed');
}