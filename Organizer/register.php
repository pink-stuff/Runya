<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../Runner/includes/mail_config.php';   // same Gmail sender + verification mailer as the runner site

if (current_org()) redirect('index.php');

$f = ['first_name' => '', 'last_name' => '', 'organization' => '', 'email' => '', 'contact_number' => '', 'username' => ''];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($f as $k => $_) $f[$k] = post_str($k, $k === 'email' ? 100 : 120);
    $pw  = (string)($_POST['password'] ?? '');
    $pw2 = (string)($_POST['password2'] ?? '');
    $pdo = getDbConnection();

    if (!csrf_ok()) $errors['_'] = 'Your session expired. Please try again.';
    if ($f['first_name'] === '') $errors['first_name'] = 'Enter your first name.';
    if ($f['last_name'] === '')  $errors['last_name']  = 'Enter your last name.';
    if ($f['organization'] === '') $errors['organization'] = 'Enter your organization name.';
    if (!filter_var($f['email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Enter a valid email address.';
    if ($f['contact_number'] !== '' && !preg_match('/^[0-9+()\-\s]{7,20}$/', $f['contact_number'])) $errors['contact_number'] = 'Enter a valid phone number.';
    if ($f['username'] !== '' && !preg_match('/^[A-Za-z0-9_.]{3,30}$/', $f['username'])) $errors['username'] = 'Use 3–30 letters, numbers, dots or underscores.';
    if (strlen($pw) < 8 || !preg_match('/[A-Z]/', $pw) || !preg_match('/[a-z]/', $pw) || !preg_match('/\d/', $pw)) $errors['password'] = 'Use at least 8 characters with a number, an uppercase letter and a lowercase letter.';
    if ($pw !== $pw2) $errors['password2'] = 'The passwords do not match.';

    if (empty($errors['email']) || empty($errors['username'])) {
        pending_ensure_table($pdo);
        // an older sign-up that was saved as an unconfirmed account (before this change): drop it, it never became an account
        if (empty($errors['email'])) {
            $pdo->prepare("DELETE FROM user WHERE email = ? AND email_verified_at IS NULL AND verify_token IS NOT NULL AND role IN ('user','organizer')")->execute([$f['email']]);
        }
        $st = $pdo->prepare('SELECT email, username FROM user WHERE email = ? OR (? <> "" AND username = ?)');
        $st->execute([$f['email'], $f['username'], $f['username']]);
        foreach ($st->fetchAll() as $d) {
            if (empty($errors['email']) && strcasecmp($d['email'], $f['email']) === 0) $errors['email'] = 'That email is already registered. Log in instead, or use another email.';
            if (empty($errors['username']) && $f['username'] !== '' && strcasecmp((string)$d['username'], $f['username']) === 0) $errors['username'] = 'That username is taken.';
        }
        // a username already reserved by somebody else's pending sign-up
        if (empty($errors['username']) && $f['username'] !== '') {
            $pu = $pdo->prepare('SELECT 1 FROM pending_signup WHERE username = ? AND email <> ? LIMIT 1');
            $pu->execute([$f['username'], $f['email']]);
            if ($pu->fetch()) $errors['username'] = 'That username is taken.';
        }
    }
    if (!$errors && !mail_configured()) $errors['_'] = 'Sign-up is temporarily unavailable because the verification email is not set up yet (see Runner/includes/mail_config.php).';

    if (!$errors) {
        // nothing goes into the user table yet: the details wait in pending_signup until the emailed link is opened
        $pendingId = pending_save($pdo, [
            'email' => $f['email'], 'role' => 'organizer', 'first_name' => $f['first_name'], 'last_name' => $f['last_name'],
            'username' => $f['username'], 'password' => password_hash($pw, PASSWORD_DEFAULT),
            'contact_number' => $f['contact_number'], 'organization' => $f['organization'],
        ]);
        if ($mailErr = send_verification_email($pdo, $pendingId, $f['email'], $f['first_name'], true)) {
            error_log('Runya organizer verification email failed: ' . $mailErr);
            $pdo->prepare('DELETE FROM pending_signup WHERE pending_id = ?')->execute([$pendingId]);
            $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
            $errors['_'] = 'We could not send the verification email, so your account was not created. Please check the address and try again.' . ($local ? ' [' . $mailErr . ']' : '');
        } else {
            $_SESSION['org_verify_email'] = $f['email'];
            redirect('check_email.php');
        }
    }
}

$err = fn($k) => isset($errors[$k]) ? '<span class="err">' . e($errors[$k]) . '</span>' : '';
$cls = fn($k) => isset($errors[$k]) ? ' has-err' : '';

auth_open('Create organizer account', 'Put your fun run <em>on the map</em>.', 'Create an organizer account to publish your event, collect GCash registrations and run race day without spreadsheets.', [
    ['edit_calendar', 'Create events with categories, fees and slot limits'],
    ['verified', 'Every event is reviewed by Runya Admin before it goes public'],
    ['payments', 'Track registration fees for your own events'],
]);
?>
        <h2>Create organizer account</h2>
        <p class="sub">Free to set up. Your events stay private until the Runya Admin approves them.</p>

        <?php if (!empty($errors['_'])): ?><div class="form-error" role="alert"><?php echo e($errors['_']); ?></div><?php endif; ?>

        <a class="btn btn-ghost btn-block" href="google_login.php" style="display:flex;align-items:center;justify-content:center;gap:.6rem"><svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.5 5.4 2.6 13.2l7.9 6.1C12.4 13.6 17.7 9.5 24 9.5z"/><path fill="#4285F4" d="M46.5 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.7c-.6 3-2.3 5.5-4.8 7.2l7.6 5.9c4.4-4.1 7-10.1 7-17.6z"/><path fill="#FBBC05" d="M10.5 28.7c-.5-1.4-.8-3-.8-4.7s.3-3.2.8-4.7l-7.9-6.1C.9 16.4 0 20.1 0 24s.9 7.6 2.6 10.8l7.9-6.1z"/><path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.6-5.9c-2.1 1.4-4.9 2.3-8.3 2.3-6.3 0-11.6-4.1-13.5-9.8l-7.9 6.1C6.5 42.6 14.6 48 24 48z"/></svg> Sign up with Google</a>
        <p class="auth-switch" style="margin:.9rem 0">or</p>
        <form method="post" novalidate>
            <?php echo csrf_field(); ?>
            <div class="fg">
                <div class="fld s6<?php echo $cls('first_name'); ?>"><label for="first_name">First name</label><input id="first_name" name="first_name" value="<?php echo e($f['first_name']); ?>" autocomplete="given-name"><?php echo $err('first_name'); ?></div>
                <div class="fld s6<?php echo $cls('last_name'); ?>"><label for="last_name">Last name</label><input id="last_name" name="last_name" value="<?php echo e($f['last_name']); ?>" autocomplete="family-name"><?php echo $err('last_name'); ?></div>
                <div class="fld<?php echo $cls('organization'); ?>"><label for="organization">Organization</label><input id="organization" name="organization" maxlength="120" required value="<?php echo e($f['organization']); ?>" placeholder="e.g. Sangguniang Kabataan, Brgy. Himakilo"><?php echo $err('organization'); ?></div>
                <div class="fld s6<?php echo $cls('email'); ?>"><label for="email">Email</label><input id="email" type="email" name="email" value="<?php echo e($f['email']); ?>" autocomplete="email"><?php echo $err('email'); ?></div>
                <div class="fld s6<?php echo $cls('contact_number'); ?>"><label for="contact_number">Contact number <span class="opt">(optional)</span></label><input id="contact_number" type="tel" name="contact_number" value="<?php echo e($f['contact_number']); ?>" autocomplete="tel"><?php echo $err('contact_number'); ?></div>
                <div class="fld<?php echo $cls('username'); ?>"><label for="username">Username <span class="opt">(optional, can be used to log in)</span></label><input id="username" name="username" value="<?php echo e($f['username']); ?>" autocomplete="username" autocapitalize="none"><?php echo $err('username'); ?></div>
                <div class="fld s6<?php echo $cls('password'); ?>">
                    <label for="password">Password</label>
                    <div class="pw-wrap"><input id="password" type="password" name="password" autocomplete="new-password" value="<?php echo e((string)($_POST['password'] ?? '')); ?>" data-pwrules="#pwRules"><button type="button" aria-label="Show password" aria-pressed="false"><?php echo ico('visibility'); ?></button></div>
                    <ul class="pw-rules" id="pwRules">
                        <li data-rule="length"><span class="pw-ic"></span>8+ characters</li>
                        <li data-rule="number"><span class="pw-ic"></span>Number</li>
                        <li data-rule="upper"><span class="pw-ic"></span>Uppercase letter</li>
                        <li data-rule="lower"><span class="pw-ic"></span>Lowercase letter</li>
                    </ul>
                    <?php echo $err('password'); ?>
                </div>
                <div class="fld s6<?php echo $cls('password2'); ?>">
                    <label for="password2">Confirm password</label>
                    <div class="pw-wrap"><input id="password2" type="password" name="password2" autocomplete="new-password" value="<?php echo e((string)($_POST['password2'] ?? '')); ?>"><button type="button" aria-label="Show password" aria-pressed="false"><?php echo ico('visibility'); ?></button></div>
                    <?php echo $err('password2'); ?>
                </div>
            </div>
            <button type="submit" class="btn btn-pink btn-block btn-lg" style="margin-top:1rem">Create organizer account</button>
        </form>
        <p class="auth-switch">Already an organizer? <a href="login.php">Log in</a></p>
<?php auth_close(); ?>