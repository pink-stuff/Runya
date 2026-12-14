<?php
/**
 * Step 3 for a brand-new Google visitor: choose Runner or Event Organizer, confirm the name, accept the terms.
 * Nothing exists in the database until this form is submitted.
 */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../Runner/includes/google_auth.php';

if (current_org()) redirect('index.php');

$pending = google_pending();
if (!$pending) redirect('login.php?google_error=expired');

$pdo = getDbConnection();
$errors = [];
$role  = (string)($_POST['role'] ?? '');
$first = trim((string)($_POST['first_name'] ?? $pending['first_name']));
$last  = trim((string)($_POST['last_name']  ?? $pending['last_name']));
$org   = mb_substr(trim((string)($_POST['organization'] ?? '')), 0, 120);

if (($_POST['cancel'] ?? '') === '1' && csrf_ok()) {
    google_clear_pending();
    redirect('login.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['cancel'] ?? '') !== '1') {
    if (!csrf_ok()) $errors['_'] = 'Your session expired. Please try again.';
    if (!in_array($role, ['user', 'organizer'], true)) $errors['role'] = 'Please choose how you will use Runya.';
    if ($first === '' || mb_strlen($first) > 50) $errors['first_name'] = 'Enter your first name (up to 50 characters).';
    if (mb_strlen($last) > 50) $errors['last_name'] = 'Last name is too long.';
    if ($role === 'organizer' && $org === '') $errors['organization'] = 'Enter your organization name.';
    $pw = (string)($_POST['password'] ?? ''); $pw2 = (string)($_POST['password2'] ?? '');
    if ($pw === '') $errors['password'] = 'Create a password.';
    elseif (in_array($role, ['user', 'organizer'], true) && ($pe = google_password_error($pw, $role)) !== '') $errors['password'] = $pe;
    if ($pw2 === '' || $pw2 !== $pw) $errors['password2'] = 'The two passwords do not match.';
    if (empty($_POST['terms'])) $errors['terms'] = 'You need to agree to the Terms & Conditions and Privacy Policy.';

    if (!$errors) {
        try {
            if (google_is_confirmed(google_find_user($pdo, $pending['sub'], $pending['email']))) {
                google_clear_pending();
                redirect('login.php?google_error=exists');
            }
            $uid = google_create_account($pdo, $pending, $first, $last, $role, $pw, $org);
            google_clear_pending();

            if ($role === 'user') {                                                // runners sign in on the Runner site (own session)
                header('Location: ' . google_handoff_url('Runner', $pending['email']));
                exit;
            }
            $st = $pdo->prepare('SELECT ' . org_cols() . ' FROM user WHERE user_id = ?');
            $st->execute([$uid]);
            login_org($st->fetch(), 'new');
            redirect('index.php?welcome=1&new=1');
        } catch (Throwable $e) {
            error_log('Runya organizer Google account creation failed: ' . $e->getMessage());
            $errors['_'] = 'We could not create your account right now. Please try again.';
        }
    }
}

auth_open('Choose your role', 'One last <em>step</em>.', 'Google confirmed your email, so there is nothing to verify. Choose how you will use Runya and set a password.', [
    ['verified_user', 'Email already confirmed by Google'],
    ['flag', 'Runners register for fun runs'],
    ['groups', 'Organizers list and manage events'],
]);
?>
        <style>
        .role-opt{display:block;position:relative;border:1.5px solid #e2e8f0;border-radius:16px;padding:1rem 1.1rem;margin:0 0 .75rem;cursor:pointer;background:#fff}
        .role-opt input{position:absolute;opacity:0;pointer-events:none}
        .role-opt:has(input:checked){border-color:#e91e72;background:#fff7fb;box-shadow:0 10px 24px -12px rgba(226,30,124,.45)}
        .role-opt:has(input:focus-visible){outline:3px solid rgba(44,174,226,.4)}
        .role-opt strong{display:block;font-size:1.05rem}.role-opt small{opacity:.75}
        .g-email{background:#f1f5f9;border-radius:12px;padding:.7rem 1rem;font-weight:600;margin:0 0 1rem;word-break:break-all}
        </style>
        <h2>Complete your Runya profile</h2>
        <p class="sub">Signing up with Google as:</p>
        <div class="g-email"><?php echo ico('mark_email_read'); ?> <?php echo e($pending['email']); ?></div>
        <?php if (!empty($errors['_'])): ?><div class="form-error" role="alert"><?php echo e($errors['_']); ?></div><?php endif; ?>
        <form method="post" novalidate>
            <?php echo csrf_field(); ?>
            <label class="role-opt"><input type="radio" name="role" value="user" <?php echo $role === 'user' ? 'checked' : ''; ?>>
                <strong><?php echo ico('flag'); ?> I'm a Runner</strong><small>Find fun runs, register for events, and keep your bibs and results.</small></label>
            <label class="role-opt"><input type="radio" name="role" value="organizer" <?php echo $role === 'organizer' ? 'checked' : ''; ?>>
                <strong><?php echo ico('groups'); ?> I'm an Event Organizer</strong><small>List and manage your fun runs and reach Southern Leyte runners.</small></label>
            <?php if (!empty($errors['role'])): ?><div class="form-error"><?php echo e($errors['role']); ?></div><?php endif; ?>

            <div class="fld"><label for="first_name">First name</label>
                <input type="text" id="first_name" name="first_name" maxlength="50" value="<?php echo e($first); ?>" required>
                <?php if (!empty($errors['first_name'])): ?><div class="form-error"><?php echo e($errors['first_name']); ?></div><?php endif; ?></div>
            <div class="fld"><label for="last_name">Last name</label>
                <input type="text" id="last_name" name="last_name" maxlength="50" value="<?php echo e($last); ?>">
                <?php if (!empty($errors['last_name'])): ?><div class="form-error"><?php echo e($errors['last_name']); ?></div><?php endif; ?></div>

            <div class="fld" id="orgField"<?php echo $role === 'organizer' ? '' : ' hidden'; ?>><label for="organization">Organization</label>
                <input type="text" id="organization" name="organization" maxlength="120" value="<?php echo e($org); ?>" placeholder="e.g. Sangguniang Kabataan, Brgy. Himakilo">
                <?php if (!empty($errors['organization'])): ?><div class="form-error"><?php echo e($errors['organization']); ?></div><?php endif; ?></div>
            <div class="fld"><label for="password">Password</label>
                <div class="pw-wrap"><input type="password" id="password" name="password" autocomplete="new-password" value="<?php echo e((string)($_POST['password'] ?? '')); ?>" data-pwrules="#pwRules" required><button type="button" aria-label="Show password" aria-pressed="false"><?php echo ico('visibility'); ?></button></div>
                <ul class="pw-rules" id="pwRules">
                    <li data-rule="length"><span class="pw-ic"></span>8+ characters</li>
                    <li data-rule="number"><span class="pw-ic"></span>Number</li>
                    <li data-rule="upper"><span class="pw-ic"></span>Uppercase letter</li>
                    <li data-rule="lower"><span class="pw-ic"></span>Lowercase letter</li>
                </ul>
                <?php if (!empty($errors['password'])): ?><div class="form-error"><?php echo e($errors['password']); ?></div><?php endif; ?></div>
            <div class="fld"><label for="password2">Confirm password</label>
                <div class="pw-wrap"><input type="password" id="password2" name="password2" autocomplete="new-password" value="<?php echo e((string)($_POST['password2'] ?? '')); ?>" required><button type="button" aria-label="Show password" aria-pressed="false"><?php echo ico('visibility'); ?></button></div>
                <?php if (!empty($errors['password2'])): ?><div class="form-error"><?php echo e($errors['password2']); ?></div><?php endif; ?></div>

            <label style="display:flex;gap:.6rem;align-items:flex-start;margin:.6rem 0 1rem;font-size:.92rem">
                <input type="checkbox" name="terms" value="1" <?php echo !empty($_POST['terms']) ? 'checked' : ''; ?> style="margin-top:.25rem">
                <span>I agree to the <a href="<?php echo e(RUNNER_URL); ?>community_guidelines.php" target="_blank" rel="noopener">Terms &amp; Community Guidelines</a> and <a href="<?php echo e(RUNNER_URL); ?>privacy_policy.php" target="_blank" rel="noopener">Privacy Policy</a> of Runya.</span></label>
            <?php if (!empty($errors['terms'])): ?><div class="form-error"><?php echo e($errors['terms']); ?></div><?php endif; ?>

            <button type="submit" class="btn btn-pink btn-block btn-lg">Create my account</button>
        </form>
        <form method="post" style="margin-top:.7rem"><?php echo csrf_field(); ?><input type="hidden" name="cancel" value="1">
            <button type="submit" class="btn btn-ghost btn-block">Cancel</button></form>
<script>
(function () {
  var box = document.getElementById('orgField'); if (!box) return;
  function sync() { var r = document.querySelector('input[name="role"]:checked'); box.hidden = !(r && r.value === 'organizer'); }
  document.querySelectorAll('input[name="role"]').forEach(function (i) { i.addEventListener('change', sync); });
  sync();
})();
</script>
<?php auth_close(); ?>