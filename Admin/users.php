<?php
require_once __DIR__ . '/includes/bootstrap.php';
$me = require_admin();
$pdo = getDbConnection();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_guard('users.php');
    $act = $_POST['action'] ?? '';
    if ($act === 'toggle_pay') {   // the explicit Admin grant an organizer needs to record payments
        $id = (int)($_POST['id'] ?? 0);
        $t = $pdo->prepare("SELECT user_id, email, can_record_payments FROM user WHERE user_id = ? AND role = 'organizer'"); $t->execute([$id]);
        if (!($target = $t->fetch())) flash('That organizer was not found.');
        else {
            $new = (int)$target['can_record_payments'] === 1 ? 0 : 1;
            $pdo->prepare('UPDATE user SET can_record_payments = ? WHERE user_id = ?')->execute([$new, $id]);
            audit($new ? 'payment_grant' : 'payment_revoke', 'users', ($new ? 'Allowed ' : 'Removed payment recording for ') . $target['email'] . ($new ? ' to record payments' : ''), $id, $new ? 'View only' : 'Can record', $new ? 'Can record' : 'View only');
            flash($new ? 'This organizer can now record payments.' : 'Payment recording was turned off for this organizer.');
        }
        header('Location: users.php' . (!empty($_GET['role']) ? '?role=' . urlencode($_GET['role']) : '')); exit;
    }
    if ($act === 'edit_user' || $act === 'delete_user') {
        $id = (int)($_POST['id'] ?? 0);
        $t = $pdo->prepare('SELECT user_id, role FROM user WHERE user_id = ?'); $t->execute([$id]);
        $target = $t->fetch();
        if (!$target) flash('That account was not found.');
        elseif ($id === (int)$me['user_id'] || $target['role'] === 'admin') flash('Admin accounts can\'t be edited or deleted here.');
        elseif ($act === 'delete_user') {
            $r = $pdo->prepare('SELECT COUNT(*) FROM registration WHERE user_id = ?'); $r->execute([$id]); $nReg = (int)$r->fetchColumn();
            $ev = $pdo->prepare('SELECT COUNT(*) FROM marathon WHERE organizer_id = ?'); $ev->execute([$id]); $nEv = (int)$ev->fetchColumn();
            if ($nReg > 0) flash('This account has ' . $nReg . ' race registration' . ($nReg === 1 ? '' : 's') . ' and can\'t be deleted.');
            elseif ($nEv > 0) flash('This organizer has ' . $nEv . ' event' . ($nEv === 1 ? '' : 's') . ' and can\'t be deleted.');
            else {
                try {
                    $pdo->prepare('DELETE FROM user WHERE user_id = ?')->execute([$id]);
                    audit('user_delete', 'users', 'Deleted ' . $target['role'] . ' account', $id); flash('Account deleted.');
                } catch (PDOException $ex) { flash('This account is still linked to other records and can\'t be deleted.'); }
            }
        } else {
            $f = mb_substr(trim($_POST['first_name'] ?? ''), 0, 50); $l = mb_substr(trim($_POST['last_name'] ?? ''), 0, 50);
            $em = trim($_POST['email'] ?? ''); $un = trim($_POST['username'] ?? '');
            $ph = mb_substr(trim($_POST['contact_number'] ?? ''), 0, 20); $org = mb_substr(trim($_POST['organization'] ?? ''), 0, 120);
            if ($f === '' || $l === '' || !filter_var($em, FILTER_VALIDATE_EMAIL) || strlen($em) > 100) { flash('Enter a first name, last name and a valid email.'); header('Location: users.php?edit=' . $id); exit; }
            if ($un !== '' && !preg_match('/^[A-Za-z0-9_.]{3,30}$/', $un)) { flash('Username: 3–30 letters, numbers, dots or underscores.'); header('Location: users.php?edit=' . $id); exit; }
            if ($target['role'] === 'organizer' && $org === '') { flash('An organizer must have an organization.'); header('Location: users.php?edit=' . $id); exit; }
            try {
                $pdo->prepare('UPDATE user SET first_name=?, last_name=?, username=?, email=?, contact_number=?' . ($target['role'] === 'organizer' ? ', organization=?' : '') . ' WHERE user_id=?')
                    ->execute(array_merge([$f, $l, $un ?: null, $em, $ph ?: null], $target['role'] === 'organizer' ? [$org ?: null] : [], [$id]));
                audit('user_edit', 'users', 'Edited ' . $target['role'] . ' account ' . $em, $id); flash('Account updated.');
            } catch (PDOException $ex) { flash('That email or username is already in use.'); header('Location: users.php?edit=' . $id); exit; }
        }
    } elseif ($act === 'create_admin') {
        $f = trim($_POST['first_name'] ?? ''); $l = trim($_POST['last_name'] ?? ''); $em = trim($_POST['email'] ?? '');
        $un = trim($_POST['username'] ?? ''); $pw = (string)($_POST['password'] ?? '');
        if ($f === '' || $l === '' || !filter_var($em, FILTER_VALIDATE_EMAIL)) flash('Enter a first name, last name and a valid email.');
        elseif (($pe = password_rule_error($pw)) !== '') flash($pe);
        elseif ($pw !== ($_POST['confirm'] ?? '')) flash('The two passwords do not match.');
        elseif ($un !== '' && !preg_match('/^[A-Za-z0-9_.]{3,30}$/', $un)) flash('Username: 3–30 letters, numbers, dots or underscores.');
        else {
            try {
                $pdo->prepare("INSERT INTO user (first_name, last_name, username, email, password, role) VALUES (?,?,?,?,?, 'admin')")
                    ->execute([$f, $l, $un ?: null, $em, password_hash($pw, PASSWORD_DEFAULT)]);
                audit('admin_created', 'users', 'Created admin ' . $em, (int)$pdo->lastInsertId()); flash('Admin account created.');
            } catch (PDOException $ex) { flash('That email or username is already in use.'); }
        }
    }
    header('Location: users.php'); exit;
}

$role = in_array($_GET['role'] ?? '', ['admin', 'organizer', 'user'], true) ? $_GET['role'] : '';
$q = trim($_GET['q'] ?? '');
$s = $pdo->prepare("SELECT u.user_id, u.first_name, u.last_name, u.username, u.email, u.role, u.contact_number, u.created_at,
    u.can_record_payments, (SELECT COUNT(*) FROM registration r WHERE r.user_id=u.user_id) entries
  FROM user u WHERE (?='' OR u.role=?) AND (?='' OR u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ? OR u.username LIKE ?)
  ORDER BY u.role='admin' DESC, u.created_at DESC LIMIT 200");
$s->execute([$role, $role, $q, "%$q%", "%$q%", "%$q%", "%$q%"]);
$rows = $s->fetchAll();

$editUser = null;
if (isset($_GET['edit'])) {
    $eq = $pdo->prepare("SELECT user_id, first_name, last_name, username, email, contact_number, organization, role FROM user WHERE user_id = ? AND role <> 'admin'");
    $eq->execute([(int)$_GET['edit']]); $editUser = $eq->fetch() ?: null;
}
$pageTitle = 'User Management'; $active = 'users'; $welcome = 'Manage admin, organizer and runner accounts.';
require __DIR__ . '/includes/layout.php';
if ($m = flash()): ?><p class="note"><?= ico('info') ?><?= e($m) ?></p><?php endif; ?>
<?php if ($editUser): ?>
<section class="card">
  <div class="card-h"><h2><?= ico('edit') ?>Edit <?= $editUser['role'] === 'organizer' ? 'organizer' : 'runner' ?> account</h2><a href="users.php">Cancel</a></div>
  <form method="post" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="edit_user"><input type="hidden" name="id" value="<?= (int)$editUser['user_id'] ?>">
    <div class="form-grid">
      <div class="field"><label for="efn">First name</label><input id="efn" name="first_name" maxlength="50" required value="<?= e($editUser['first_name']) ?>"></div>
      <div class="field"><label for="eln">Last name</label><input id="eln" name="last_name" maxlength="50" required value="<?= e($editUser['last_name']) ?>"></div>
      <div class="field"><label for="eem">Email</label><input id="eem" type="email" name="email" maxlength="100" required value="<?= e($editUser['email']) ?>"></div>
      <div class="field"><label for="eun">Username</label><input id="eun" name="username" maxlength="30" placeholder="Optional" value="<?= e($editUser['username']) ?>"></div>
      <div class="field"><label for="ecn">Contact number</label><input id="ecn" name="contact_number" maxlength="20" value="<?= e($editUser['contact_number']) ?>"></div>
      <?php if ($editUser['role'] === 'organizer'): ?><div class="field"><label for="eor">Organization</label><input id="eor" name="organization" maxlength="120" required value="<?= e($editUser['organization']) ?>"></div><?php endif; ?>
    </div>
    <div class="form-actions"><button class="btn" type="submit">Save changes</button><a class="btn ghost" href="users.php">Cancel</a></div>
  </form>
</section>
<?php endif; ?>
<form class="filters card" method="get" id="userFilters">
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search name, email or username" aria-label="Search">
  <select name="role" aria-label="Role"><option value="">All roles</option><option value="admin"<?= $role === 'admin' ? ' selected' : '' ?>>Admins</option><option value="organizer"<?= $role === 'organizer' ? ' selected' : '' ?>>Organizers</option><option value="user"<?= $role === 'user' ? ' selected' : '' ?>>Runners</option></select>
  <noscript><button class="btn sm" type="submit">Filter</button></noscript>
</form>
<section class="card">
  <div class="card-h"><h2><?= ico('admin_panel_settings') ?>Accounts</h2><span class="muted"><?= count($rows) ?> shown</span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Name</th><th>Username</th><th>Contact</th><th>Role</th><th>Entries</th><th>Created</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($rows as $u): $self = (int)$u['user_id'] === (int)$me['user_id']; ?>
      <tr><td><?= e($u['first_name'] . ' ' . $u['last_name']) ?><?= $self ? ' <span class="pill">You</span>' : '' ?><br><small class="muted"><?= e($u['email']) ?></small></td>
        <td><?= e($u['username'] ?: '—') ?></td><td><?= e($u['contact_number'] ?: '—') ?></td>
        <td><span class="pill <?= $u['role'] === 'admin' ? 'warn' : '' ?>"><?= $u['role'] === 'admin' ? 'Admin' : ($u['role'] === 'organizer' ? 'Organizer' : 'Runner') ?></span></td>
        <td><?= (int)$u['entries'] ?></td><td><?= e(date('M j, Y', strtotime($u['created_at']))) ?></td>
        <td class="acts"><?php if (!$self && $u['role'] !== 'admin'): ?>
          <?php if ($u['role'] === 'organizer'): $canPay = (int)$u['can_record_payments'] === 1; ?>
          <form method="post" data-confirm="<?= $canPay ? 'Turn off payment recording?' : 'Allow this organizer to record payments?' ?>" data-confirm-text="<?= e($u['first_name'] . ' ' . $u['last_name']) ?> <?= $canPay ? 'will only be able to view payments.' : 'will be able to verify and record payments for their events.' ?>" data-confirm-btn="<?= $canPay ? 'Turn off' : 'Allow' ?>"><?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int)$u['user_id'] ?>"><input type="hidden" name="action" value="toggle_pay">
            <button class="btn sm ghost" type="submit" title="<?= $canPay ? 'Can record payments' : 'View only' ?>"><?= ico($canPay ? 'toggle_on' : 'toggle_off') ?>Payments: <?= $canPay ? 'On' : 'Off' ?></button></form>
          <?php endif; ?>
          <a class="btn sm ghost" href="users.php?edit=<?= (int)$u['user_id'] ?>"><?= ico('edit') ?>Edit</a>
          <form method="post" data-confirm="Delete this account?" data-confirm-text="<?= e($u['first_name'] . ' ' . $u['last_name']) ?> will be removed permanently. This can't be undone." data-confirm-btn="Delete account" data-cancel-btn="Keep account"><?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int)$u['user_id'] ?>"><input type="hidden" name="action" value="delete_user">
            <button class="btn sm ghost" type="submit"><?= ico('delete') ?>Delete</button></form>
        <?php else: ?><span class="muted">—</span><?php endif; ?></td></tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="7" class="muted">No accounts match.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>
<section class="card">
  <div class="card-h"><h2><?= ico('person_add') ?>Create an admin account</h2></div>
  <form method="post" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="create_admin">
    <div class="form-grid">
      <div class="field"><label for="fn">First name</label><input id="fn" name="first_name" required></div>
      <div class="field"><label for="ln">Last name</label><input id="ln" name="last_name" required></div>
      <div class="field"><label for="em">Email</label><input id="em" type="email" name="email" required></div>
      <div class="field"><label for="un">Username</label><input id="un" name="username" placeholder="Optional"></div>
      <div class="field"><label for="pw">Password</label><input id="pw" type="password" name="password" autocomplete="new-password" data-pwrules="#pwRules" required><ul class="pw-rules" id="pwRules"><li data-rule="length"><span class="pw-ic"></span>8+ characters</li><li data-rule="number"><span class="pw-ic"></span>Number</li><li data-rule="upper"><span class="pw-ic"></span>Uppercase letter</li><li data-rule="lower"><span class="pw-ic"></span>Lowercase letter</li></ul></div>
      <div class="field"><label for="cf">Confirm password</label><input id="cf" type="password" name="confirm" autocomplete="new-password" required></div>
    </div>
    <div class="form-actions"><button class="btn" type="submit">Create admin</button></div>
  </form>
</section>
<script>
(function () {
  // the list updates by itself: as soon as a role is chosen, or shortly after typing in the search box
  var f = document.getElementById('userFilters'); if (!f) return;
  var role = f.querySelector('select[name="role"]'), q = f.querySelector('input[name="q"]'), t;
  if (role) role.addEventListener('change', function () { f.submit(); });
  if (q) {
    q.addEventListener('input', function () { clearTimeout(t); t = setTimeout(function () { f.submit(); }, 450); });
    if (q.value) { q.focus(); q.setSelectionRange(q.value.length, q.value.length); }
  }
})();
</script>
<?php require __DIR__ . '/includes/layout_end.php';