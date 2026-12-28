<?php
$footerBase = htmlspecialchars((string) ($basePath ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
  <footer class="qsl-footer navbar-light bg-light">
    <div class="footer-bar">
      <span class="footer-logo-chip"><img class="footer-logo" src="<?= $footerBase ?>/logo" alt="AppStrakt"></span>
      <span class="footer-copyright">© 2026 Appstrakt</span>
    </div>
  </footer>
