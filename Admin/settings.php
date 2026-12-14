<?php
require_once __DIR__ . '/includes/bootstrap.php';
$me = require_admin();
$pdo = getDbConnection();
$tab = ($_GET['tab'] ?? '') === 'account' ? 'account' : 'general';
$missing = setup_missing();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_guard('settings.php?tab=' . $tab);
    $back = 'settings.php?tab=' . $tab;
    if (($_POST['action'] ?? '') === 'general' && !$missing) {
        $em = trim($_POST['contact_email'] ?? '');
        if ($em !== '' && !filter_var($em, FILTER_VALIDATE_EMAIL)) { flash('Enter a valid contact email or leave it blank.'); header("Location: $back"); exit; }
        $vals = ['site_name' => trim($_POST['site_name'] ?? ''), 'contact_email' => $em, 'contact_phone' => trim($_POST['contact_phone'] ?? ''), 'description' => trim($_POST['description'] ?? '')];
        if ($vals['site_name'] === '') { flash('Platform name can\'t be empty.'); header("Location: $back"); exit; }
        $up = $pdo->prepare('INSERT INTO site_setting (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($vals as $k => $v) $up->execute([$k, substr($v, 0, 500)]);
        audit('settings_update', 'settings', 'Updated general settings'); flash('General settings saved.');
    } elseif (($_POST['action'] ?? '') === 'remove_photo') {
        admin_delete_upload($me['avatar_path'] ?? null);
        $pdo->prepare('UPDATE user SET avatar_path = NULL WHERE user_id = ?')->execute([$me['user_id']]);
        audit('photo_remove', 'settings', 'Removed profile photo', (int)$me['user_id']); flash('Profile photo removed.');
    } elseif (($_POST['action'] ?? '') === 'photo') {
        // validated, cropped to a square and re-encoded
        $fl = $_FILES['photo'] ?? null; $err = '';
        if (!$fl || $fl['error'] === UPLOAD_ERR_NO_FILE) $err = 'Choose a photo first.';
        elseif ($fl['error'] !== UPLOAD_ERR_OK) $err = 'The upload failed. Please try again.';
        elseif ($fl['size'] > 2_000_000) $err = 'The photo is too large (max 2 MB).';
        else {
            $info = @getimagesize($fl['tmp_name']); $type = $info[2] ?? 0;
            if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) $err = 'Use a JPG, PNG or WebP image.';
            elseif ($info[0] < 200 || $info[1] < 200) $err = 'The photo is too small (at least 200x200 px).';
            elseif ($info[0] > 6000 || $info[1] > 6000) $err = 'The photo is too large in pixels (max 6000x6000).';
        }
        if (!$err) {
            $dir = __DIR__ . '/../Runner/uploads/avatars';
            if (!is_dir($dir) && !@mkdir($dir, 0775, true)) $err = 'The uploads folder is not writable.';
            else {
                $name = 'adm' . (int)$me['user_id'] . '_' . bin2hex(random_bytes(6)); $rel = null;
                if (function_exists('imagecreatefromstring')) {   // centre-crop to a 400x400 square, re-encode as JPEG
                    $src = @imagecreatefromstring((string)file_get_contents($fl['tmp_name']));
                    if ($src) {
                        $w = imagesx($src); $h = imagesy($src); $side = min($w, $h);
                        $dst = imagecreatetruecolor(400, 400);
                        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));   // transparent PNGs get a white background
                        imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), 400, 400, $side, $side);
                        if (@imagejpeg($dst, "$dir/$name.jpg", 88)) $rel = "uploads/avatars/$name.jpg";
                    }
                } else {
                    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$type];
                    if (move_uploaded_file($fl['tmp_name'], "$dir/$name.$ext")) $rel = "uploads/avatars/$name.$ext";
                }
                if ($rel) {
                    admin_delete_upload($me['avatar_path'] ?? null);
                    $pdo->prepare('UPDATE user SET avatar_path = ? WHERE user_id = ?')->execute([$rel, $me['user_id']]);
                    audit('photo_update', 'settings', 'Updated profile photo', (int)$me['user_id']); flash('Profile photo updated.');
                } else $err = 'Could not process that image.';
            }
        }
        if ($err) flash($err);
    } elseif (($_POST['action'] ?? '') === 'account') {
        $f = trim($_POST['first_name'] ?? ''); $l = trim($_POST['last_name'] ?? ''); $em = trim($_POST['email'] ?? ''); $un = trim($_POST['username'] ?? '');
        $cur = (string)($_POST['current_password'] ?? ''); $new = (string)($_POST['new_password'] ?? '');
        $hash = $pdo->prepare('SELECT password FROM user WHERE user_id=?'); $hash->execute([$me['user_id']]); $hash = $hash->fetchColumn();
        if ($f === '' || $l === '' || !filter_var($em, FILTER_VALIDATE_EMAIL)) flash('Enter your name and a valid email.');
        elseif ($un !== '' && !preg_match('/^[A-Za-z0-9_.]{3,30}$/', $un)) flash('Username: 3–30 letters, numbers, dots or underscores.');
        elseif (!password_verify($cur, $hash)) flash('Enter your current password to save account changes.');
        elseif ($new !== '' && ($pe = password_rule_error($new)) !== '') flash($pe);
        elseif ($new !== '' && $new !== ($_POST['confirm'] ?? '')) flash('The new password and its confirmation do not match.');
        else {
            try {
                $pdo->prepare('UPDATE user SET first_name=?, last_name=?, email=?, username=? WHERE user_id=?')->execute([$f, $l, $em, $un ?: null, $me['user_id']]);
                if ($new !== '') { $pdo->prepare('UPDATE user SET password=? WHERE user_id=?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['user_id']]); session_regenerate_id(true); }
                audit($new !== '' ? 'password_change' : 'account_update', 'settings', 'Updated own account', (int)$me['user_id']); flash('Account updated.');
            } catch (PDOException $ex) { flash('That email or username is already in use.'); }
        }
    }
    header("Location: $back"); exit;
}

$pageTitle = 'Settings'; $active = 'settings'; $welcome = 'Platform details and your admin account.';
require __DIR__ . '/includes/layout.php';
if ($m = flash()): ?><p class="note"><?= ico('info') ?><?= e($m) ?></p><?php endif; ?>
<nav class="tabs" aria-label="Settings sections"><a href="settings.php" class="<?= $tab === 'general' ? 'on' : '' ?>">General</a><a href="settings.php?tab=account" class="<?= $tab === 'account' ? 'on' : '' ?>">Account</a></nav>

<?php if ($tab === 'general'): if ($missing) setup_notice(); ?>
<section class="card">
  <div class="card-h"><h2><?= ico('settings') ?>General</h2></div>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="general">
    <div class="form-grid">
      <div class="field full"><label for="sn">Platform name</label><input id="sn" name="site_name" required maxlength="120" value="<?= e(setting('site_name', 'Runya: Southern Leyte Fun Run Hub')) ?>"></div>
      <div class="field"><label for="ce">Contact email</label><input id="ce" type="email" name="contact_email" value="<?= e(setting('contact_email')) ?>"></div>
      <div class="field"><label for="cp">Contact phone</label><input id="cp" name="contact_phone" maxlength="40" value="<?= e(setting('contact_phone')) ?>"></div>
      <div class="field full"><label for="ds">Description</label><textarea id="ds" name="description" maxlength="500"><?= e(setting('description')) ?></textarea></div>
    </div>
    <div class="form-actions"><button class="btn" type="submit">Save changes</button></div>
  </form>
  <p class="muted" style="margin-top:1rem">The logo is the shared <code>assets/img/runya-logo.png</code> file. These details are stored for the Runner portal to read via <code>site_setting</code>.</p>
</section>
<?php else: ?>
<section class="card">
  <div class="card-h"><h2><?= ico('manage_accounts') ?>Admin account</h2></div>
  <div class="photo-row">
    <span id="photoPreview"><?= avatar_html($me, 'lg') ?></span>
    <div class="photo-ctl">
      <div class="photo-btns">
        <form method="post" enctype="multipart/form-data" id="photoForm" class="photo-btns"><?= csrf_field() ?><input type="hidden" name="action" value="photo">
          <input type="file" name="photo" id="photoInput" accept="image/jpeg,image/png,image/webp" hidden>
          <button type="button" class="btn sm ghost" id="pickPhoto"><?= ico('photo_camera') ?><?= !empty($me['avatar_path']) ? 'Change photo' : 'Upload photo' ?></button>
          <button type="submit" class="btn sm" id="savePhoto" hidden>Save photo</button>
        </form>
        <?php if (!empty($me['avatar_path'])): ?>
        <form method="post" data-confirm="Remove your profile photo?" data-confirm-text="Your initials will show instead." data-confirm-btn="Remove photo"><?= csrf_field() ?><input type="hidden" name="action" value="remove_photo"><button type="submit" class="btn sm ghost"><?= ico('delete') ?>Remove</button></form>
        <?php endif; ?>
      </div>
      <p class="muted" id="photoHint" style="margin:0">JPG, PNG or WebP · up to 2 MB · at least 200×200 px. It is cropped to a square.</p>
    </div>
  </div>
  <form method="post" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="account">
    <div class="form-grid">
      <div class="field"><label for="fn">First name</label><input id="fn" name="first_name" required value="<?= e($me['first_name']) ?>"></div>
      <div class="field"><label for="ln">Last name</label><input id="ln" name="last_name" required value="<?= e($me['last_name']) ?>"></div>
      <div class="field"><label for="un">Username</label><input id="un" name="username" value="<?= e($me['username']) ?>"></div>
      <div class="field"><label for="em">Email</label><input id="em" type="email" name="email" required value="<?= e($me['email']) ?>"></div>
      <div class="field"><label for="rl">Role</label><input id="rl" value="Admin" disabled><small>Roles are changed in User Management.</small></div>
      <div class="field"><label for="cu">Current password</label><input id="cu" type="password" name="current_password" required autocomplete="current-password"><small>Required to save any change.</small></div>
      <div class="field"><label for="np">New password</label><input id="np" type="password" name="new_password" autocomplete="new-password" data-pwrules="#pwRules"><small>Leave blank to keep your current password.</small><ul class="pw-rules" id="pwRules"><li data-rule="length"><span class="pw-ic"></span>8+ characters</li><li data-rule="number"><span class="pw-ic"></span>Number</li><li data-rule="upper"><span class="pw-ic"></span>Uppercase letter</li><li data-rule="lower"><span class="pw-ic"></span>Lowercase letter</li></ul></div>
      <div class="field"><label for="cf">Confirm new password</label><input id="cf" type="password" name="confirm" autocomplete="new-password"></div>
    </div>
    <div class="form-actions"><button class="btn" type="submit">Save account</button></div>
  </form>
</section>
<script>
(function () {
  var pick = document.getElementById('pickPhoto'), inp = document.getElementById('photoInput'), save = document.getElementById('savePhoto'),
      prev = document.getElementById('photoPreview'), hint = document.getElementById('photoHint'), orig = hint.textContent;
  function msg(t, bad) { hint.textContent = t; hint.classList.toggle('err', !!bad); }
  pick.addEventListener('click', function () { inp.click(); });
  inp.addEventListener('change', function () {
    var f = inp.files[0]; if (!f) return;
    if (!/^image\/(jpeg|png|webp)$/.test(f.type)) { msg('Use a JPG, PNG or WebP image.', true); inp.value = ''; save.hidden = true; return; }
    if (f.size > 2000000) { msg('That photo is over 2 MB. Choose a smaller one.', true); inp.value = ''; save.hidden = true; return; }
    msg(orig, false);
    prev.innerHTML = '<span class="avatar avatar-lg has-photo"><img src="' + URL.createObjectURL(f) + '" alt=""></span>';
    save.hidden = false;
  });
})();
</script>
<?php endif;
require __DIR__ . '/includes/layout_end.php';