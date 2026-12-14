<?php
require_once __DIR__ . '/includes/bootstrap.php';
$me  = require_org();
$pdo = getDbConnection();
$errors = [];
$form = $me;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post();
    $do = (string)($_POST['do'] ?? 'profile');

    /* ----- photo: remove ----- */
    if ($do === 'remove_photo') {
        delete_upload($me['avatar_path']);
        $pdo->prepare('UPDATE user SET avatar_path = NULL WHERE user_id = ?')->execute([$me['user_id']]);
        audit('account.photo_remove', 'user', (int)$me['user_id']);
        flash('Profile photo removed.');
        redirect('account.php');
    }

    /* ----- photo: upload (validated, cropped to a square and re-encoded) ----- */
    if ($do === 'photo') {
        $f = $_FILES['photo'] ?? null;
        $err = '';
        if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) $err = 'Choose a photo first.';
        elseif ($f['error'] !== UPLOAD_ERR_OK) $err = 'The upload failed. Please try again.';
        elseif ($f['size'] > 2_000_000) $err = 'The photo is too large (max 2 MB).';
        else {
            $info = @getimagesize($f['tmp_name']);
            $type = $info[2] ?? 0;
            if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) $err = 'Use a JPG, PNG or WebP image.';
            elseif ($info[0] < 200 || $info[1] < 200) $err = 'The photo is too small (at least 200×200 px).';
            elseif ($info[0] > 6000 || $info[1] > 6000) $err = 'The photo is too large in pixels (max 6000×6000).';
        }
        if (!$err) {
            $dir = __DIR__ . '/../Runner/uploads/avatars';
            if (!is_dir($dir) && !@mkdir($dir, 0775, true)) $err = 'The uploads folder is not writable.';
            else {
                $name = 'org' . (int)$me['user_id'] . '_' . bin2hex(random_bytes(6));
                $rel = null;
                if (function_exists('imagecreatefromstring')) {   // center-crop to a 400×400 square and re-encode as JPEG
                    $src = @imagecreatefromstring((string)file_get_contents($f['tmp_name']));
                    if ($src) {
                        $w = imagesx($src); $h = imagesy($src); $side = min($w, $h);
                        $dst = imagecreatetruecolor(400, 400);
                        imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), 400, 400, $side, $side);
                        if (@imagejpeg($dst, "$dir/$name.jpg", 88)) $rel = "uploads/avatars/$name.jpg";
                    }
                } else {
                    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$type];
                    if (move_uploaded_file($f['tmp_name'], "$dir/$name.$ext")) $rel = "uploads/avatars/$name.$ext";
                }
                if ($rel) {
                    delete_upload($me['avatar_path']);
                    $pdo->prepare('UPDATE user SET avatar_path = ? WHERE user_id = ?')->execute([$rel, $me['user_id']]);
                    audit('account.photo', 'user', (int)$me['user_id']);
                    flash('Profile photo updated.');
                    redirect('account.php');
                }
                $err = 'Could not process that image.';
            }
        }
        flash($err, 'error');
        redirect('account.php');
    }

    /* ----- profile details ----- */
    $v = [];
    foreach (['first_name' => 50, 'last_name' => 50, 'display_name' => 60, 'contact_number' => 30, 'organization' => 120, 'username' => 30] as $k => $max) $v[$k] = post_str($k, $max);
    if ($v['first_name'] === '') $errors['first_name'] = 'Enter your first name.';
    if ($v['last_name'] === '')  $errors['last_name']  = 'Enter your last name.';
    if ($v['organization'] === '') $errors['organization'] = 'Enter your organization name.';
    if ($v['contact_number'] !== '' && !preg_match('/^[0-9+()\-\s]{7,20}$/', $v['contact_number'])) $errors['contact_number'] = 'Enter a valid phone number.';
    if ($v['username'] !== '') {
        if (!preg_match('/^[A-Za-z0-9_.]{3,30}$/', $v['username'])) $errors['username'] = 'Use 3–30 letters, numbers, dots or underscores.';
        else {
            $q = $pdo->prepare('SELECT COUNT(*) FROM user WHERE username = ? AND user_id <> ?'); $q->execute([$v['username'], $me['user_id']]);
            if ($q->fetchColumn()) $errors['username'] = 'That username is taken.';
        }
    }
    if (!$errors) {
        $pdo->prepare('UPDATE user SET first_name=?, last_name=?, display_name=?, contact_number=?, organization=?, username=? WHERE user_id=?')
            ->execute([$v['first_name'], $v['last_name'], $v['display_name'] ?: null, $v['contact_number'] ?: null, $v['organization'] ?: null, $v['username'] ?: null, $me['user_id']]);
        audit('account.update', 'user', (int)$me['user_id'], null, 'Updated profile details');
        flash('Profile saved.');
        redirect('account.php');
    }
    $form = array_merge($me, $v);   // keep what the user typed (header.php reloads $me)
}

$er = fn($k) => isset($errors[$k]) ? '<span class="err">' . e($errors[$k]) . '</span>' : '';
$hc = fn($k) => isset($errors[$k]) ? ' has-err' : '';

$pageTitle = 'My Account';
$active = 'account';
include __DIR__ . '/includes/header.php';
?>
<div class="page-head"><div><h1>My account</h1><p>Your organizer profile. Runners see your organization name as the host of your events.</p></div></div>

<div class="acct">
    <aside class="panel profile-card">
        <span id="photoPreview"><?php echo avatar_html($me, 'lg'); ?></span>
        <h2><?php echo e(org_name($me)); ?></h2>
        <p><?php echo e($me['organization'] ?: 'Independent organizer'); ?></p>
        <form method="post" enctype="multipart/form-data" style="display:grid;gap:.6rem;justify-items:center;width:100%" id="photoForm">
            <?php echo csrf_field(); ?><input type="hidden" name="do" value="photo">
            <input type="file" name="photo" id="photoInput" accept="image/jpeg,image/png,image/webp" hidden>
            <div style="display:flex;gap:.5rem;flex-wrap:wrap;justify-content:center">
                <button type="button" class="btn btn-soft btn-sm" id="pickPhoto"><?php echo ico('photo_camera'); ?> <?php echo $me['avatar_path'] ? 'Change photo' : 'Upload photo'; ?></button>
                <button type="submit" class="btn btn-pink btn-sm" id="savePhoto" hidden>Save photo</button>
            </div>
            <span class="hint" style="font-size:12px;color:#94a3b8">JPG, PNG or WebP · up to 2 MB · at least 200×200 px. It is cropped to a square.</span>
        </form>
        <?php if ($me['avatar_path']): ?>
        <form method="post" data-confirm="Remove your profile photo?" data-confirm-btn="Remove"><?php echo csrf_field(); ?><input type="hidden" name="do" value="remove_photo"><button class="btn btn-danger btn-xs" type="submit">Remove photo</button></form>
        <?php endif; ?>
        <dl>
            <div><dt>Role</dt><dd><?php echo badge('Organizer', 'pink'); ?></dd></div>
            <div><dt>Status</dt><dd><?php echo badge(ucfirst($me['account_status']), $me['account_status'] === 'active' ? 'green' : 'red'); ?></dd></div>
            <div><dt>Registered</dt><dd><?php echo e(fmt_date($me['created_at'])); ?></dd></div>
            <div><dt>Payments</dt><dd><?php echo $me['can_record_payments'] ? badge('Can record', 'green') : badge('View only', 'grey'); ?></dd></div>
        </dl>
    </aside>

    <section class="fieldset">
        <header><span class="icon-chip"><?php echo ico('badge'); ?></span><div><h2>Profile details</h2><p>Update how you appear to runners and the Runya team.</p></div></header>
        <?php if ($errors): ?><div class="form-error">Some fields need your attention.</div><?php endif; ?>
        <form method="post" novalidate>
            <?php echo csrf_field(); ?><input type="hidden" name="do" value="profile">
            <div class="fg">
                <div class="fld s6<?php echo $hc('first_name'); ?>"><label for="first_name">First name</label><input id="first_name" name="first_name" value="<?php echo e($form['first_name']); ?>" autocomplete="given-name"><?php echo $er('first_name'); ?></div>
                <div class="fld s6<?php echo $hc('last_name'); ?>"><label for="last_name">Last name</label><input id="last_name" name="last_name" value="<?php echo e($form['last_name']); ?>" autocomplete="family-name"><?php echo $er('last_name'); ?></div>
                <div class="fld s6"><label for="display_name">Display name <span class="opt">(optional)</span></label><input id="display_name" name="display_name" value="<?php echo e($form['display_name']); ?>" placeholder="Shown in the header"></div>
                <div class="fld s6<?php echo $hc('username'); ?>"><label for="username">Username</label><input id="username" name="username" value="<?php echo e($form['username']); ?>" autocapitalize="none"><?php echo $er('username'); ?></div>
                <div class="fld s6"><label for="email">Email</label><input id="email" value="<?php echo e($me['email']); ?>" disabled><span class="hint">Change your email in Account Settings.</span></div>
                <div class="fld s6<?php echo $hc('contact_number'); ?>"><label for="contact_number">Contact number</label><input id="contact_number" type="tel" name="contact_number" value="<?php echo e($form['contact_number']); ?>"><?php echo $er('contact_number'); ?></div>
                <div class="fld<?php echo $hc('organization'); ?>"><label for="organization">Organization</label><input id="organization" name="organization" maxlength="120" required value="<?php echo e($form['organization']); ?>" placeholder="e.g. Sangguniang Kabataan, Brgy. Himakilo"><?php echo $er('organization'); ?></div>
                <div class="fld s4"><label>Role</label><input value="Organizer" disabled></div>
                <div class="fld s4"><label>Account status</label><input value="<?php echo e(ucfirst($me['account_status'])); ?>" disabled></div>
                <div class="fld s4"><label>Date registered</label><input value="<?php echo e(fmt_date($me['created_at'])); ?>" disabled></div>
            </div>
            <div style="display:flex;justify-content:flex-end;margin-top:1.25rem"><button class="btn btn-pink" type="submit">Save changes</button></div>
        </form>
    </section>
</div>
<script>
(function () {
  var pick = document.getElementById('pickPhoto'), inp = document.getElementById('photoInput'), save = document.getElementById('savePhoto'), prev = document.getElementById('photoPreview');
  pick.addEventListener('click', function () { inp.click(); });
  inp.addEventListener('change', function () {
    var f = inp.files[0]; if (!f) return;
    if (!/^image\/(jpeg|png|webp)$/.test(f.type)) { Org.toast('error', 'Use a JPG, PNG or WebP image'); inp.value = ''; return; }
    if (f.size > 2000000) { Org.toast('error', 'That photo is over 2 MB'); inp.value = ''; return; }
    prev.innerHTML = '<span class="avatar avatar-lg has-photo"><img src="' + URL.createObjectURL(f) + '" alt=""></span>';
    save.hidden = false;
  });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>