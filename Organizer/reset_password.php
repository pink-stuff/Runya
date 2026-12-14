<?php
/** The page the emailed link opens for organizers: type a new password + confirm, then they are signed in and taken to the dashboard. */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../Runner/includes/password_reset.php';

$token = (string)($_GET['token'] ?? $_POST['token'] ?? '');
$pdo   = getDbConnection();
$row   = reset_by_token($pdo, $token);
if ($row && ($row['role'] !== 'organizer' || ($row['account_status'] ?? 'active') !== 'active')) $row = null;
$error = ''; $errConfirm = '';

if ($row && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $new = (string)($_POST['new_password'] ?? '');
    $con = (string)($_POST['confirm_password'] ?? '');
    if (!csrf_ok())                            $error = 'Your session expired. Please reload this page and try again.';
    elseif (reset_password_error($new) !== '') $error = reset_password_error($new);
    elseif ($new !== $con)                     $errConfirm = "Passwords don't match.";
    else {
        $uid = (int)$row['user_id'];
        $sv  = $pdo->prepare('SELECT session_version FROM user WHERE user_id = ?');
        $sv->execute([$uid]);
        $newSv = (int)$sv->fetchColumn() + 1;   // signs out every other device, like Change password does
        $pdo->prepare('UPDATE user SET password = ?, session_version = ? WHERE user_id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $newSv, $uid]);
        $pdo->prepare('DELETE FROM password_reset WHERE user_id = ?')->execute([$uid]);   // single use

        $st = $pdo->prepare('SELECT ' . org_cols() . ' FROM user WHERE user_id = ?');
        $st->execute([$uid]);
        $u = $st->fetch();
        login_org($u);
        unset($_SESSION['login_fail'], $_SESSION['pw_fail'], $_SESSION['org_verify_email']);
        try {
            $pdo->prepare('INSERT INTO audit_log (user_id, marathon_id, action, entity_type, entity_id, details, ip_address) VALUES (?,?,?,?,?,?,?)')
                ->execute([$uid, null, 'account.password_reset', 'user', $uid, 'Reset password from the emailed link', $_SERVER['REMOTE_ADDR'] ?? null]);
        } catch (Throwable $ex) {}
        flash('Your password has been changed. Welcome back!');
        redirect('index.php');
    }
}

auth_open('Reset password', 'Choose a <em>new</em> password', "Pick something strong and unique. Once it's saved you'll be signed in and taken to your dashboard.", [
    ['lock_reset', 'The link works once and expires in 1 hour'],
    ['devices', 'Other devices are signed out when you save'],
]);
?>
        <?php if (!$row): ?>
        <h2>Link not valid</h2>
        <p class="sub">This reset link is invalid, was already used, or has expired. Ask for a new one and we'll email you a fresh link.</p>
        <a href="login.php" class="btn btn-pink btn-block btn-lg">Back to login</a>
        <?php else: ?>
        <h2>New password</h2>
        <p class="sub">Hi <?php echo e($row['first_name']); ?>, type your new password twice.</p>
        <?php if ($error): ?><div class="form-error" role="alert"><?php echo e($error); ?></div><?php endif; ?>
        <form method="post" id="resetForm" novalidate>
            <?php echo csrf_field(); ?>
            <input type="hidden" name="token" value="<?php echo e($token); ?>">
            <div class="fld"><label for="new_password">New password</label>
                <div class="pw-wrap"><input type="password" id="new_password" name="new_password" autocomplete="new-password" autofocus required><button type="button" aria-label="Show password" aria-pressed="false"><?php echo ico('visibility'); ?></button></div></div>
            <div class="fld"><label for="confirm_password">Confirm new password</label>
                <div class="pw-wrap"><input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" required><button type="button" aria-label="Show password" aria-pressed="false"><?php echo ico('visibility'); ?></button></div></div>
            <?php if ($errConfirm): ?><div class="form-error" role="alert"><?php echo e($errConfirm); ?></div><?php endif; ?>
            <div id="clientError"></div>
            <p class="sub" style="margin:.2rem 0 1rem">At least 8 characters, with an uppercase letter, a lowercase letter and a number.</p>
            <button type="submit" class="btn btn-pink btn-block btn-lg">Save password</button>
        </form>
        <script>
        (function () {
          var form = document.getElementById('resetForm');
          form.addEventListener('submit', function (e) {
            var a = form.new_password.value, b = form.confirm_password.value, msg = '';
            if (a.length < 8 || !/[A-Z]/.test(a) || !/[a-z]/.test(a) || !/[0-9]/.test(a)) msg = 'Use at least 8 characters with a number, an uppercase letter and a lowercase letter.';
            else if (a !== b) msg = "Passwords don't match.";
            if (msg) {
              e.preventDefault();
              var box = document.getElementById('clientError');
              box.innerHTML = ''; var d = document.createElement('div'); d.className = 'form-error'; d.setAttribute('role', 'alert'); d.textContent = msg; box.appendChild(d);
            }
          });
        })();
        </script>
        <?php endif; ?>
<?php auth_close(); ?>