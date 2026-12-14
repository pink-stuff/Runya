<?php
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
require_once __DIR__ . '/includes/bootstrap.php';
if (current_admin()) { header('Location: index.php'); exit; }

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['fails'] = array_filter($_SESSION['fails'] ?? [], fn($t) => $t > time() - 300);
    $login = trim($_POST['login'] ?? '');
    $pass  = (string)($_POST['password'] ?? '');
    if (!csrf_ok()) {
        $error = 'Your session expired. Refresh the page and try again.';
    } elseif (count($_SESSION['fails']) >= 6) {
        $error = 'Too many attempts. Wait a few minutes, then try again.';
    } elseif ($login === '' || $pass === '') {
        $error = 'Enter your email or username and your password.';
    } else {
        $st = getDbConnection()->prepare("SELECT user_id, password FROM user WHERE (email = :a OR username = :b) AND role = 'admin' LIMIT 1");
        $st->execute(['a' => $login, 'b' => $login]);
        $u = $st->fetch();
        if ($u && password_verify($pass, $u['password'])) {
            session_regenerate_id(true);
            $ep = $_SESSION['db_epoch'] ?? null;   // keep the database-copy marker, or the session guard logs the admin out on the very next page
            $_SESSION = ['admin_id' => (int)$u['user_id']];
            if ($ep !== null) $_SESSION['db_epoch'] = $ep;
            audit('login', 'auth', 'Signed in');
            header('Location: index.php'); exit;
        }
        $_SESSION['fails'][] = time();
        $error = 'Email, username or password is wrong, or this account is not an admin.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in · Runya Admin</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/css/admin.css?v=<?= @filemtime(__DIR__ . '/assets/css/admin.css') ?: 1 ?>">
<style>
.pw-field{position:relative}
.pw-field input{padding-right:3.2rem;width:100%;box-sizing:border-box}
.pw-eye{position:absolute;right:.5rem;top:50%;transform:translateY(-50%);width:40px;height:40px;display:grid;place-items:center;background:none;border:0;border-radius:50%;color:#94a3b8;cursor:pointer;padding:0}
.pw-eye:hover,.pw-eye[aria-pressed="true"]{color:#e91e72}
.pw-eye .ms,.pw-eye .material-symbols-outlined{font-size:22px}
input[type="password"]::-ms-reveal,input[type="password"]::-ms-clear{display:none!important}
</style>
</head>
<body class="auth">
<main class="auth-card">
  <div class="auth-brand"><img src="assets/img/runya-logo.png" alt="Runya"><span class="chip">Admin</span></div>
  <h1>Sign in to the admin panel</h1>
  <p class="muted">Southern Leyte Fun Run Hub. Admin accounts only.</p>
  <?php if ($error): ?><p class="alert" role="alert"><?= ico('error') ?><?= e($error) ?></p><?php endif; ?>
  <form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <label for="login">Email or username</label>
    <input id="login" name="login" type="text" value="<?= e($_POST['login'] ?? '') ?>" autocomplete="off" readonly onfocus="this.removeAttribute('readonly')" required autofocus>
    <label for="password">Password</label>
    <div class="pw-field">
      <input id="password" name="password" type="password" autocomplete="new-password" readonly onfocus="this.removeAttribute('readonly')" required>
      <button type="button" class="pw-eye" id="pwEye" aria-label="Show password" aria-pressed="false"><?= ico('visibility') ?></button>
    </div>
    <button class="btn" type="submit">Sign in</button>
  </form>
</main>
<script>
(function () {
  var i = document.getElementById('password'), b = document.getElementById('pwEye');
  b.addEventListener('click', function () {
    var show = i.type === 'password';
    i.type = show ? 'text' : 'password';
    b.setAttribute('aria-pressed', show ? 'true' : 'false');
    b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    var g = b.querySelector('span, i'); if (g) g.textContent = show ? 'visibility_off' : 'visibility';
    i.removeAttribute('readonly'); i.focus();
  });
})();
</script>
</body>
</html>