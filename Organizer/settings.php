<?php
require_once __DIR__ . '/includes/bootstrap.php';
$me  = require_org();
$pdo = getDbConnection();
$errors = [];
$done = false;

function row_hash(PDO $pdo, int $uid): string
{
    $q = $pdo->prepare('SELECT password FROM user WHERE user_id = ?');
    $q->execute([$uid]);
    return (string)$q->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post();
    $do = (string)($_POST['do'] ?? '');

    if ($do === 'password') {
        $cur = (string)($_POST['current'] ?? ''); $new = (string)($_POST['new'] ?? ''); $conf = (string)($_POST['confirm'] ?? '');
        $_SESSION['pw_fail'] = array_filter($_SESSION['pw_fail'] ?? [], fn($t) => $t > time() - 600);
        if (count($_SESSION['pw_fail']) >= 5) $errors['current'] = 'Too many wrong attempts. Wait a few minutes and try again.';
        elseif ($cur === '' || !password_verify($cur, row_hash($pdo, (int)$me['user_id']))) { $errors['current'] = 'Your current password is not correct.'; $_SESSION['pw_fail'][] = time(); }
        if (strlen($new) < 8 || !preg_match('/[A-Z]/', $new) || !preg_match('/[a-z]/', $new) || !preg_match('/[0-9]/', $new)) $errors['new'] = 'Use at least 8 characters with a number, an uppercase letter and a lowercase letter.';
        elseif ($new === $cur) $errors['new'] = 'Choose a password different from your current one.';
        if ($new !== $conf) $errors['confirm'] = 'The passwords do not match.';
        if (!$errors) {
            $sv = (int)$me['session_version'] + 1;   // ends every other session; this one continues
            $pdo->prepare('UPDATE user SET password = ?, session_version = ? WHERE user_id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $sv, $me['user_id']]);
            $_SESSION['org_sv'] = $sv;
            unset($_SESSION['pw_fail']);
            audit('account.password', 'user', (int)$me['user_id'], null, 'Changed password');
            flash('Password updated. Other devices have been signed out.');
            redirect('settings.php');
        }
    }
}

$er = fn($k) => isset($errors[$k]) ? '<span class="err">' . e($errors[$k]) . '</span>' : '';
$hc = fn($k) => isset($errors[$k]) ? ' has-err' : '';

$pageTitle = 'Account Settings';
$active = 'settings';
include __DIR__ . '/includes/header.php';

function pw_field(string $id, string $name, string $label, string $auto, string $extra = ''): void
{ ?>
    <div class="pw-wrap"><input id="<?php echo $id; ?>" type="password" name="<?php echo $name; ?>" autocomplete="<?php echo $auto; ?>" <?php echo $extra; ?>><button type="button" aria-label="Show <?php echo e(strtolower($label)); ?>" aria-pressed="false"><?php echo ico('visibility'); ?></button></div>
<?php }
?>
<div class="page-head"><div><h1>Account settings</h1><p>Keep your sign-in secure: change your password.</p></div></div>

<div class="grid-2" style="grid-template-columns:minmax(0,1.3fr) minmax(0,1fr);align-items:start">
    <section class="fieldset">
        <header><span class="icon-chip"><?php echo ico('key'); ?></span><div><h2>Change password</h2><p>You will stay signed in here. Every other device is signed out.</p></div></header>
        <form method="post" novalidate>
            <?php echo csrf_field(); ?><input type="hidden" name="do" value="password">
            <div class="fg">
                <div class="fld<?php echo $hc('current'); ?>"><label for="current">Current password</label><?php pw_field('current', 'current', 'current password', 'current-password'); ?><?php echo $er('current'); ?></div>
                <div class="fld<?php echo $hc('new'); ?>"><label for="new">New password</label><?php pw_field('new', 'new', 'new password', 'new-password', 'data-pwrules="#pwRules"'); ?>
                    <ul class="pw-rules" id="pwRules"><li data-rule="length"><span class="pw-ic"></span>8+ characters</li><li data-rule="number"><span class="pw-ic"></span>Number</li><li data-rule="upper"><span class="pw-ic"></span>Uppercase letter</li><li data-rule="lower"><span class="pw-ic"></span>Lowercase letter</li></ul><?php echo $er('new'); ?></div>
                <div class="fld<?php echo $hc('confirm'); ?>"><label for="confirm">Confirm new password</label><?php pw_field('confirm', 'confirm', 'confirm password', 'new-password'); ?><span class="err" id="matchMsg" hidden>The passwords do not match.</span><?php echo $er('confirm'); ?></div>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;margin-top:1.25rem">
                <button class="btn btn-pink" type="submit">Update password</button>
                <a href="#" class="link-pink" id="forgotLink" style="font-size:15px">Forgot password?</a>
            </div>
        </form>
    </section>

    <div style="display:grid;gap:1.25rem">
        <section class="panel">
            <div class="panel-head"><h2>Security</h2></div>
            <dl class="kv">
                <dt>Account status</dt><dd><?php echo badge(ucfirst($me['account_status']), $me['account_status'] === 'active' ? 'green' : 'red'); ?></dd>
                <dt>Last login</dt><dd><?php echo e($me['last_login_at'] ? date('M j, Y g:i A', strtotime($me['last_login_at'])) : 'This is your first session'); ?></dd>
                <dt>Email</dt><dd><?php echo e($me['email']); ?></dd>
            </dl>
            <div class="note-box cyan" style="margin-top:1rem"><?php echo ico('mail_lock'); ?><div><p>Email changes are handled by the Runya Admin for now, so a new address can be verified before it replaces your sign-in email.</p></div></div>
        </section>
    </div>
</div>
<script>
(function () {
  var n = document.getElementById('new'), c = document.getElementById('confirm'), m = document.getElementById('matchMsg');
  function chk() { m.hidden = !c.value || n.value === c.value; }
  n.addEventListener('input', chk); c.addEventListener('input', chk);
  var fl = document.getElementById('forgotLink');
  fl.addEventListener('click', function (e) {
    e.preventDefault();
    if (fl.dataset.busy) return;
    fl.dataset.busy = '1';
    Org.post('forgot_password.php', {}).then(function (res) {
      delete fl.dataset.busy;
      if (window.Swal) Swal.fire({ icon: res.success ? 'success' : 'error', title: res.success ? 'Check your email' : 'Could not send', text: res.message });
    });
  });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>