<?php
$footerBase = htmlspecialchars((string) ($basePath ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cookieText = static function (string $key) use ($tr, $htmlLang): string {
    if (isset($tr) && is_callable($tr)) {
        return $tr($key);
    }
    $english = str_starts_with((string) ($htmlLang ?? 'de'), 'en');
    $texts = $english ? [
        'cookies.footer' => 'Cookies',
        'cookies.banner_title' => 'Cookies on this site',
        'cookies.banner' => 'For sign-in, qsl-mail sets the necessary cookies qslmail_session and qslmail_login_csrf, even before this question. The language cookie qslmail_lang is set only after you allow it.',
        'cookies.necessary' => 'Necessary cookies only',
        'cookies.all' => 'Allow the language cookie',
    ] : [
        'cookies.footer' => 'Cookies',
        'cookies.banner_title' => 'Cookies auf dieser Seite',
        'cookies.banner' => 'Für die Anmeldung setzt qsl-mail die notwendigen Cookies qslmail_session und qslmail_login_csrf, auch ohne diese Frage. Das Sprach-Cookie qslmail_lang wird erst gesetzt, wenn Sie zustimmen.',
        'cookies.necessary' => 'Nur notwendige Cookies',
        'cookies.all' => 'Sprach-Cookie erlauben',
    ];
    return $texts[$key] ?? $key;
};
?>
  <footer class="qsl-footer navbar-light bg-light">
    <div class="footer-bar">
      <span class="footer-logo-chip"><img class="footer-logo" src="<?= $footerBase ?>/logo" alt="AppStrakt"></span>
      <span class="footer-copyright">© 2026 Appstrakt</span>
      <a class="footer-cookies" href="<?= $footerBase ?>/cookies"><?= htmlspecialchars($cookieText('cookies.footer'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></a>
    </div>
  </footer>
<?php if (!empty($cookieAsk)): ?>
  <div class="cookie-banner" role="dialog" aria-labelledby="cookie-banner-title">
    <p id="cookie-banner-title"><strong><?= htmlspecialchars($cookieText('cookies.banner_title'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong></p>
    <p><?= htmlspecialchars($cookieText('cookies.banner'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
    <form method="post" action="<?= $footerBase ?>/cookies">
      <?= $csrfField ?? '' ?>
      <input type="hidden" name="weiter" value="<?= htmlspecialchars((string) ($cookieReturn ?? '/'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
      <button type="submit" name="wahl" value="notwendig" class="secondary"><?= htmlspecialchars($cookieText('cookies.necessary'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></button>
      <button type="submit" name="wahl" value="alle"><?= htmlspecialchars($cookieText('cookies.all'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></button>
    </form>
    <p><a href="<?= $footerBase ?>/cookies"><?= htmlspecialchars($cookieText('cookies.footer'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></a></p>
  </div>
<?php endif; ?>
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
      document.documentElement.setAttribute('data-qsl-page', luminance(document.body) >= 0.6 ? 'light' : 'dark');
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
