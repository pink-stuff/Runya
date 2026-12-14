<?php
/** "Check your inbox" page shown after organizer sign-up (or a login attempt before the email is confirmed). */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../Runner/includes/mail_config.php';

if (current_org()) redirect('index.php');

$email = (string)($_SESSION['org_verify_email'] ?? '');
if ($email === '') redirect('register.php');

$msg = ''; $ok = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        $msg = 'Your session expired. Please try again.';
    } elseif (!mail_configured()) {
        $msg = 'Email is not set up yet. Please try again later.';
    } else {
        $pdoR = getDbConnection();
        pending_ensure_table($pdoR);
        $pq = $pdoR->prepare("SELECT pending_id, first_name, TIMESTAMPDIFF(SECOND, verify_sent_at, NOW()) AS since FROM pending_signup WHERE email = ? AND role = 'organizer' LIMIT 1");
        $pq->execute([$email]);
        $pd = $pq->fetch();
        if ($pd) {
            if ($pd['since'] !== null && (int)$pd['since'] < VERIFY_RESEND_SECONDS) {
                $msg = 'Please wait ' . (VERIFY_RESEND_SECONDS - (int)$pd['since']) . ' seconds before asking for another link.';
            } elseif ($err = send_verification_email($pdoR, (int)$pd['pending_id'], $email, $pd['first_name'], true)) {
                error_log('Runya organizer verification resend failed: ' . $err);
                $msg = 'We could not send the email right now. Please try again in a moment.';
            } else {
                $ok = true; $msg = 'A new confirmation link is on its way. Please check your inbox.';
            }
        } else {
        $st = getDbConnection()->prepare("SELECT user_id, first_name, email_verified_at, TIMESTAMPDIFF(SECOND, verify_sent_at, NOW()) AS since FROM user WHERE email = ? AND role = 'organizer' LIMIT 1");
        $st->execute([$email]);
        $u = $st->fetch();
        if (!$u) {
            $msg = 'We could not find that sign-up. Please create your account again.';
        } elseif ($u['email_verified_at'] !== null) {
            unset($_SESSION['org_verify_email']);
            redirect('login.php?verified=1');
        } elseif ($u['since'] !== null && (int)$u['since'] < VERIFY_RESEND_SECONDS) {
            $msg = 'Please wait ' . (VERIFY_RESEND_SECONDS - (int)$u['since']) . ' seconds before asking for another link.';
        } elseif ($err = send_verification_email(getDbConnection(), (int)$u['user_id'], $email, $u['first_name'])) {
            error_log('Runya organizer verification resend failed: ' . $err);
            $msg = 'We could not send the email right now. Please try again in a moment.';
        } else {
            $ok = true; $msg = 'A new confirmation link is on its way. Please check your inbox.';
        }
        }
    }
}

[$local, $domain] = explode('@', $email, 2) + ['', ''];
$masked = mb_substr($local, 0, 2) . str_repeat('*', max(1, mb_strlen($local) - 2)) . '@' . $domain;

auth_open('Check your email', 'Confirm your <em>email</em>.', 'Your organizer account is activated as soon as you open the link we emailed you. Until then you cannot log in.', [
    ['mark_email_read', 'We email a one-time confirmation link'],
    ['schedule', 'The link works for ' . (int)VERIFY_HOURS . ' hours'],
    ['shield', 'It proves the email address is really yours'],
]);
?>
        <h2>Check your inbox</h2>
        <p class="sub">We sent a confirmation link to <strong><?php echo e($masked); ?></strong>. Can't find it? Look in Spam or Promotions.</p>
        <?php if ($msg): ?><div class="<?php echo $ok ? 'flash' : 'form-error'; ?>" role="status"><?php echo e($msg); ?></div><?php endif; ?>
        <form method="post" novalidate>
            <?php echo csrf_field(); ?>
            <button type="submit" class="btn btn-pink btn-block btn-lg">Resend link</button>
        </form>
        <p class="auth-switch">Wrong address? <a href="register.php">Sign up again</a> &nbsp;·&nbsp; <a href="login.php">Log in</a></p>
<?php auth_close(); ?>