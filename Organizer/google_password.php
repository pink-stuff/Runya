<?php
/** Step 2 of "Continue with Google" for an EXISTING organizer: Google confirmed who they are, now ask for their Runya password. */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../Runner/includes/google_auth.php';

if (current_org()) redirect('index.php');

$pend = google_login_pending();
if (!$pend) redirect('login.php?google_error=expired');

$pdo = getDbConnection();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['cancel'] ?? '') === '1' && csrf_ok()) {
        google_clear_login_pending();
        redirect('login.php');
    }
    $st = $pdo->prepare('SELECT ' . org_cols() . ", password, email_verified_at, google_sub FROM user WHERE user_id = ? AND role = 'organizer'");
    $st->execute([$pend['user_id']]);
    $u = $st->fetch();

    if (!csrf_ok()) {
        $error = 'Your session expired. Please try again.';
    } elseif (!$u) {
        google_clear_login_pending();
        redirect('login.php?google_error=failed');
    } elseif ($u['account_status'] !== 'active') {
        google_clear_login_pending();
        redirect('login.php?google_error=suspended');
    } elseif (password_verify((string)($_POST['password'] ?? ''), $u['password'])) {
        google_link_user($pdo, $u, $pend['sub']);
        google_clear_login_pending();
        login_org($u);
        redirect('index.php');
    } else {
        $_SESSION['pending_google_login']['tries']++;
        if ($_SESSION['pending_google_login']['tries'] >= GOOGLE_PASSWORD_TRIES) {
            google_clear_login_pending();
            redirect('login.php?google_error=failed');
        }
        $error = 'That password is not correct. ' . (GOOGLE_PASSWORD_TRIES - $_SESSION['pending_google_login']['tries']) . ' tries left.';
    }
}

auth_open('Enter your password', "Confirm it's <em>you</em>.", 'Google confirmed your email. Enter your Runya password to finish signing in.', [
    ['verified_user', 'Email confirmed by Google'],
    ['lock', 'Your Runya password keeps the account safe'],
]);
?>
        <h2>Enter your password</h2>
        <p class="sub">Signing in with Google as <strong><?php echo e($pend['email']); ?></strong></p>
        <?php if ($error): ?><div class="form-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
        <form method="post" novalidate>
            <?php echo csrf_field(); ?>
            <div class="fld"><label for="password">Password</label>
                <div class="pw-wrap"><input type="password" id="password" name="password" autocomplete="current-password" autofocus required><button type="button" aria-label="Show password" aria-pressed="false"><?php echo ico('visibility'); ?></button></div></div>
            <button type="submit" class="btn btn-pink btn-block btn-lg">Log in</button>
        </form>
        <form method="post" style="margin-top:.7rem"><?php echo csrf_field(); ?><input type="hidden" name="cancel" value="1">
            <button type="submit" class="btn btn-ghost btn-block">Cancel</button></form>
<?php auth_close(); ?>