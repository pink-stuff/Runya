</main>

<footer class="site-footer">
    <div class="footer-brand">
        <a href="index.php" aria-label="Runya home"><img src="assets/img/runya-logo.png" alt="Runya" width="96" height="28"></a>
        <span class="footer-tagline">Southern Leyte Fun Run Hub</span>
    </div>
    <nav class="footer-links" aria-label="Footer">
        <a href="about.php">About Runya</a>
        <a href="../Organizer/login.php">Organizer Portal</a>
        <a href="community_guidelines.php">Community Guidelines</a>
        <a href="rate_us.php">Rate Us</a>
        <a href="privacy_policy.php">Privacy Policy</a>
    </nav>
    <p class="footer-copy">&copy; <?php echo date('Y'); ?> Runya: Southern Leyte Fun Run Hub. All rights reserved.</p>
</footer>

</div><!-- /.stage -->
</div><!-- /.frame -->

<script src="<?php echo e(asset('assets/js/runya.js')); ?>"></script>
<?php foreach (($pageJs ?? []) as $js): ?>
<script src="<?php echo e(asset($js)); ?>"></script>
<?php endforeach; ?>
<?php if (!empty($_GET['logged_out']) || !empty($_GET['welcome'])): ?>
<script>
  /* show once: drop the flag from the address bar so a refresh (or Back/Forward) does not show the popup again */
  (function () {
    try {
      var u = new URL(window.location.href);
      u.searchParams.delete('logged_out'); u.searchParams.delete('welcome');
      history.replaceState(null, '', u.pathname + (u.search || '') + u.hash);
    } catch (e) {}
  })();
  window.addEventListener('load', function () {
    if (!window.Swal) return;
    Swal.fire({
      icon: 'success',
      title: <?php echo !empty($_GET['logged_out']) ? "'Logged out'" : "'Welcome to Runya Southern Leyte!'"; ?>,
      text: <?php echo !empty($_GET['logged_out']) ? "'You have been logged out successfully.'" : "'Your account is ready. Lace up!'"; ?>,
      timer: 1800, showConfirmButton: false, timerProgressBar: true
    });
  });
</script>
<?php endif; ?>
<?php if (!empty($_SESSION['welcome_back'])): $wbName = (string)$_SESSION['welcome_back']; unset($_SESSION['welcome_back']); ?>
<script>
  window.addEventListener('load', function () {
    if (!window.Swal) return;
    Swal.fire({
      icon: 'success',
      title: <?php echo json_encode('Welcome back, ' . $wbName . '!'); ?>,
      text: 'You have logged in successfully.',
      timer: 1800, showConfirmButton: false, timerProgressBar: true
    });
  });
</script>
<?php endif; ?>
</body>
</html>