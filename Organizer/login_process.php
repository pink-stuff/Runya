<?php
/**
 * JSON login endpoint for event organizers. Called by the shared login page (Runner/login.php) when
 * "Event Organizer" is chosen. Organizers have their own session cookie, so the session is started here.
 */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../Runner/includes/mail_config.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_out(['success' => false, 'message' => 'Method not allowed.'], 405);
}

// light brute-force guard: 6 failed attempts per session per 5 minutes
$_SESSION['login_fail'] = array_filter($_SESSION['login_fail'] ?? [], fn($t) => $t > time() - 300);
if (count($_SESSION['login_fail']) >= 6) {
    json_out(['success' => false, 'message' => 'Too many attempts. Please wait a few minutes and try again.']);
}

$login    = trim((string)($_POST['email'] ?? ''));
$password = (string)($_POST['password'] ?? '');
if ($login === '' || $password === '') {
    json_out(['success' => false, 'message' => 'Username/email and password are both required.']);
}

try {
    $st = getDbConnection()->prepare('SELECT ' . org_cols() . ', password, email_verified_at FROM user WHERE email = ? OR username = ? LIMIT 1');
    $st->execute([$login, $login]);
    $u = $st->fetch();

    if (!$u) {   // right credentials but the email was never confirmed: the sign-up is still pending (no account yet)
        $pdo = getDbConnection();
        pending_ensure_table($pdo);
        $pq = $pdo->prepare("SELECT email, password FROM pending_signup WHERE role = 'organizer' AND (email = ? OR username = ?) LIMIT 1");
        $pq->execute([$login, $login]);
        if (($pd = $pq->fetch()) && password_verify($password, $pd['password'])) {
            $_SESSION['org_verify_email'] = $pd['email'];
            json_out([
                'success'    => false,
                'unverified' => true,
                'message'    => 'Please confirm your email first. We sent a verification link to ' . $pd['email'] . '.',
                'resend_url' => '../Organizer/check_email.php',
            ]);
        }
    }

    // same message for every failure so the form never reveals which accounts exist
    if (!$u || !password_verify($password, $u['password']) || $u['role'] !== 'organizer') {
        $_SESSION['login_fail'][] = time();
        trail_log('organizer', $u ? (int)$u['user_id'] : null, 'login failed', 'auth', 'Wrong password, unknown account or not an organizer: ' . mb_substr($login ?? '', 0, 80));
        json_out(['success' => false, 'message' => 'Invalid username/email or password, or this is not an organizer account.']);
    }
    if ($u['account_status'] !== 'active') {
        json_out(['success' => false, 'message' => 'This organizer account is suspended. Contact the Runya admin.']);
    }
    if ($u['email_verified_at'] === null) {
        $_SESSION['org_verify_email'] = $u['email'];
        json_out([
            'success'    => false,
            'unverified' => true,
            'message'    => 'Please confirm your email first. We sent a verification link to ' . $u['email'] . '.',
            'resend_url' => '../Organizer/check_email.php',
        ]);
    }

    unset($_SESSION['login_fail']);
    login_org($u);
    json_out([
        'success'  => true,
        'message'  => 'Login successful.',
        'user'     => ['user_id' => $u['user_id'], 'first_name' => $u['first_name'], 'last_name' => $u['last_name'], 'email' => $u['email'], 'role' => 'organizer'],
        'redirect' => '../Organizer/index.php',
    ]);
} catch (PDOException $e) {
    json_out(['success' => false, 'message' => 'Something went wrong. Please try again.'], 500);
}