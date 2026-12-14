<?php
// Step 1 of "Continue with Google" for organizers: send the visitor to Google's sign-in page.
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../Runner/includes/google_config.php';   // same Google app as the runner site
require_once __DIR__ . '/../Runner/includes/google_auth.php';

if (current_org()) redirect('index.php');
if (!google_configured()) redirect('login.php?google_error=not_configured');

$_SESSION['org_google_state'] = 'org.' . bin2hex(random_bytes(16));   // blocks forged callbacks; the 'org.' prefix tells Runner/google_callback.php to pass it on here

header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
    'client_id'     => GOOGLE_CLIENT_ID,
    'redirect_uri'  => google_redirect_uri(),                   // the shared address: .../Runner/google_callback.php
    'response_type' => 'code',
    'scope'         => 'openid email profile',
    'state'         => $_SESSION['org_google_state'],
] + google_hint_params($_GET['hint'] ?? '')));
exit;