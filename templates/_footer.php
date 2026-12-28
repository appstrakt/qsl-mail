<?php
$footerBase = htmlspecialchars((string) ($basePath ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
  <footer class="qsl-footer navbar-light bg-light">
    <div class="footer-bar">
      <span class="footer-logo-chip"><img class="footer-logo" src="<?= $footerBase ?>/logo" alt="AppStrakt"></span>
      <span class="footer-copyright">© 2026 Appstrakt</span>
    </div>
  </footer>
  <script>
    (function () {
      // Wavelog themes colour header and footer in their own stylesheets, so the effective background is
      // measured: only surfaces light enough for the dark logo artwork (contrast >= 3:1) drop the light field.
      function luminance(el) {
        for (; el; el = el.parentElement) {
          var c = (getComputedStyle(el).backgroundColor.match(/[\d.]+/g) || []).map(Number);
          if (c.length >= 3 && (c.length < 4 || c[3] > 0)) {
            return [0.2126, 0.7152, 0.0722].reduce(function (sum, weight, i) {
              var v = c[i] / 255;
              return sum + weight * (v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4));
            }, 0);
          }
        }
        return 1;
      }
      ['header.qsl-header', 'footer.qsl-footer'].forEach(function (selector) {
        var el = document.querySelector(selector);
        if (el) {
          el.setAttribute('data-qsl-surface', luminance(el) >= 0.6 ? 'light' : 'dark');
        }
      });
    })();
  </script>
  <script>
    (function () {
      function closeAll(except) {
        document.querySelectorAll('.help-tip.is-open').forEach(function (tip) {
          if (tip === except) {
            return;
          }
          tip.classList.remove('is-open');
          var btn = tip.querySelector('.help-tip-btn');
          if (btn) {
            btn.setAttribute('aria-expanded', 'false');
          }
        });
      }
      document.querySelectorAll('.help-tip-btn').forEach(function (btn) {
        btn.addEventListener('click', function (event) {
          event.preventDefault();
          event.stopPropagation();
          var tip = btn.closest('.help-tip');
          if (!tip) {
            return;
          }
          var open = !tip.classList.contains('is-open');
          closeAll(tip);
          tip.classList.toggle('is-open', open);
          btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
      });
      document.addEventListener('click', function () {
        closeAll(null);
      });
      document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
          closeAll(null);
        }
      });
    })();
  </script>
  <script>
    (function () {
      function closeFlags(except) {
        document.querySelectorAll('.origin-flag.is-open').forEach(function (flag) {
          if (flag === except) {
            return;
          }
          flag.classList.remove('is-open');
          var btn = flag.querySelector('.origin-flag-btn');
          if (btn) {
            btn.setAttribute('aria-expanded', 'false');
          }
        });
      }
      document.querySelectorAll('.origin-flag-btn').forEach(function (btn) {
        btn.addEventListener('click', function (event) {
          event.preventDefault();
          event.stopPropagation();
          var flag = btn.closest('.origin-flag');
          if (!flag) {
            return;
          }
          var open = !flag.classList.contains('is-open');
          closeFlags(flag);
          flag.classList.toggle('is-open', open);
          btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
      });
      document.addEventListener('click', function () {
        closeFlags(null);
      });
      document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
          closeFlags(null);
        }
      });
    })();
  </script>
