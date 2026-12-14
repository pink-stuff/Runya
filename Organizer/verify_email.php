<?php
/** Opened from the emailed link: confirms the organizer's email, then sends them to the login page. */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../Runner/includes/mail_config.php';

$token  = (string)($_GET['token'] ?? '');
$status = 'invalid';   // invalid | expired | error

if (preg_match('/^[a-f0-9]{64}$/', $token)) {
    try {
        $pdo = getDbConnection();
        pending_ensure_table($pdo);

        // the sign-up is only a pending record so far: create the real, confirmed account now
        if (($pend = pending_by_token($pdo, $token)) && $pend['role'] === 'organizer') {
            if ((int)$pend['fresh'] === 1) {
                $new = pending_finalize($pdo, $pend, ORG_SIGNUP_STATUS);
                unset($_SESSION['org_verify_email']);
                if ($new && $new['account_status'] === 'active') {
                    login_org($new, 'new');
                    redirect('index.php?welcome=new');
                }
                redirect('login.php?verified=1');
            }
            $status = 'expired';
            $_SESSION['org_verify_email'] = $pend['email'];
        }

        $st  = $pdo->prepare("SELECT user_id, email, account_status, session_version, email_verified_at, (verify_expires >= NOW()) AS fresh FROM user WHERE verify_token = ? AND role = 'organizer' LIMIT 1");
        $st->execute([hash('sha256', $token)]);
        $u = $st->fetch();
        if ($status === 'invalid' && $u && $u['email_verified_at'] === null) {
            if ((int)$u['fresh'] === 1) {
                $pdo->prepare('UPDATE user SET email_verified_at = NOW(), verify_token = NULL, verify_expires = NULL WHERE user_id = ?')->execute([$u['user_id']]);
                unset($_SESSION['org_verify_email']);
                // signed straight in: open the organizer dashboard
                if ($u['account_status'] === 'active') {
                    login_org($u, 'new');
                    redirect('index.php?welcome=new');
                }
                redirect('login.php?verified=1');
            }
            $status = 'expired';
            $_SESSION['org_verify_email'] = $u['email'];
        }
    } catch (Throwable $e) {
        $status = 'error';
    }
}

auth_open('Confirm your email', 'One quick <em>check</em> first.', 'We confirm every email address before an organizer account is activated.', [
    ['mark_email_read', 'One-time link, sent to your inbox'],
    ['verified_user', 'Keeps fake accounts out of the hub'],
]);
?>
    <?php if ($status === 'expired'): ?>
        <h2>This link has expired</h2>
        <p class="sub">Confirmation links work for <?php echo (int)VERIFY_HOURS; ?> hours. We can send you a fresh one.</p>
        <a class="btn btn-pink btn-block btn-lg" href="check_email.php">Send a new link</a>
    <?php elseif ($status === 'error'): ?>
        <h2>Something went wrong</h2>
        <p class="sub">We couldn't check your link right now. Please try again in a moment.</p>
        <a class="btn btn-pink btn-block btn-lg" href="login.php">Back to login</a>
    <?php else: ?>
        <h2>Link not valid</h2>
        <p class="sub">This confirmation link is invalid, was already used, or was sent before the system was reset. If you already confirmed your email, just log in. Otherwise sign up again (or continue with Google) and we will send you a brand-new link.</p>
        <a class="btn btn-pink btn-block btn-lg" href="register.php">Sign up again</a>
        <p class="auth-switch"><a href="google_login.php">Continue with Google</a> &middot; <a href="login.php">Log in</a></p>
    <?php endif; ?>
<?php auth_close(); ?>