</main>
    <footer class="org-foot">
        <span>&copy; <?php echo date('Y'); ?> Runya: Southern Leyte Fun Run Hub</span>
        <span>Organizer Portal</span>
    </footer>
</div><!-- /.org-main -->

</div><!-- /.stage -->
</div><!-- /.frame -->

<script src="<?php echo e(asset('assets/js/organizer.js')); ?>"></script>
<?php foreach (($pageJs ?? []) as $js): ?>
<script src="<?php echo e(asset($js)); ?>"></script>
<?php endforeach; ?>
<?php if (!empty($_SESSION['org_welcome']) && !empty($me)):
    $owNew = $_SESSION['org_welcome'] === 'new';
    unset($_SESSION['org_welcome']);   // shown once, right after signing in ?>
<script>
  window.addEventListener('load', function () {
    if (!window.Swal) return;
    Swal.fire({
      icon: 'success',
      title: <?php echo json_encode(($owNew ? 'Welcome to Runya, ' : 'Welcome back, ') . $me['first_name'] . '!'); ?>,
      text: <?php echo json_encode($owNew ? 'Email confirmed. Your organizer dashboard is ready.' : 'You have logged in successfully.'); ?>,
      timer: 1800, showConfirmButton: false, timerProgressBar: true
    });
  });
</script>
<?php endif; ?>
</body>
</html>