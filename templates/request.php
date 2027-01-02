<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$htmlLang = (string) $html_lang;
$langUrls = $lang_urls;
$langAuto = !empty($lang_auto);
$values = $values ?? [];
$invalid = $invalid ?? '';
$fields = [
    'call' => 'type="text" maxlength="32" autocapitalize="characters" autocomplete="off" spellcheck="false" placeholder="DL1ABC"',
    'target' => 'type="text" maxlength="32" autocapitalize="characters" autocomplete="off" spellcheck="false" placeholder="DL2XYZ"',
    'date' => 'type="date" min="1900-01-01" max="' . gmdate('Y-m-d', time() + 86400) . '"',
    'time' => 'type="time"',
    'freq' => 'type="text" maxlength="20" autocomplete="off" placeholder="14.200"',
    'mode' => 'type="text" maxlength="16" list="request-modes" autocapitalize="characters" autocomplete="off" placeholder="SSB"',
    'rst' => 'type="text" maxlength="8" autocomplete="off" placeholder="59"',
    'email' => 'type="email" maxlength="254" autocomplete="email"',
];
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>" dir="<?= $h($dir) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h($r['title']) ?></title>
<?php require __DIR__ . '/_theme_head.php'; ?>
  <?php if ($langAuto && $langUrls !== []): ?>
  <script>
  (() => {
    try {
      const params = new URLSearchParams(window.location.search);
      if (params.has('lang')) {
        return;
      }
      const langUrls = <?= json_encode($langUrls, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      const aliases = {
        deu: 'de', ger: 'de', eng: 'en', spa: 'es', fra: 'fr', fre: 'fr',
        ita: 'it', por: 'pt', rus: 'ru', ukr: 'uk', tur: 'tr',
        zho: 'zh', chi: 'zh', cmn: 'zh', jpn: 'ja'
      };
      const current = <?= json_encode($lang, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      const prefs = Array.isArray(navigator.languages) && navigator.languages.length > 0
        ? navigator.languages
        : (navigator.language ? [navigator.language] : []);
      let detected = null;
      for (const raw of prefs) {
        if (typeof raw !== 'string') {
          continue;
        }
        const clean = raw.trim().toLowerCase().replace(/_/g, '-');
        const primary = clean.split('-')[0];
        const code = langUrls[clean] ? clean
          : (aliases[clean] && langUrls[aliases[clean]] ? aliases[clean]
          : (langUrls[primary] ? primary
          : (aliases[primary] && langUrls[aliases[primary]] ? aliases[primary] : null)));
        if (code) {
          detected = code;
          break;
        }
      }
      if (detected && detected !== current && langUrls[detected]) {
        window.location.replace(langUrls[detected]);
      }
    } catch (_err) {
    }
  })();
  </script>
  <?php endif; ?>
</head>
<body>
  <header class="navbar navbar-light bg-light qsl-header">
    <div class="header-bar confirm-header-bar">
      <div class="header-brand">
        <img class="brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="QSL-Mail">
        <div>
          <h1><?= $h($r['title']) ?></h1>
          <p>QSL-Mail</p>
        </div>
      </div>
      <?php if ($langUrls !== []): ?>
      <nav class="lang-switcher" aria-label="<?= $h($t['lang_label']) ?>">
        <?php foreach ($languages as $code => $item): ?>
        <?php $href = $langUrls[$code] ?? ('?lang=' . rawurlencode($code)); ?>
        <a href="<?= $h($href) ?>" lang="<?= $h($item['html_lang']) ?>" hreflang="<?= $h($item['html_lang']) ?>"<?= $code === $lang ? ' class="active" aria-current="true"' : '' ?>><?= $h($item['label']) ?></a>
        <?php endforeach; ?>
      </nav>
      <?php endif; ?>
    </div>
  </header>
  <main class="confirm-card" data-request-state="<?= $h($state) ?>">
    <div class="auth-brand">
      <img class="brand-logo auth-brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="">
      <p class="auth-brand-name">QSL-Mail</p>
    </div>
    <?php if (!empty($error)): ?><div class="banner error" role="alert"<?= !empty($miss) ? ' id="request-miss"' : '' ?>><?= $h($error) ?></div><?php endif; ?>
    <?php if ($state === 'form'): ?>
    <section class="panel card">
      <p><?= $h($r['intro']) ?></p>
      <form method="post" action="<?= $h($form_action) ?>" id="request-form">
        <input type="hidden" name="lang" value="<?= $h($lang) ?>">
        <div class="request-grid">
          <?php foreach ($fields as $name => $attrs): ?>
          <label><?= $h($r[$name]) ?>
            <?php if ($name === 'email'): ?>
            <span class="auth-field">
              <?php $authIcon = 'envelope'; require __DIR__ . '/_auth_icon.php'; ?>
              <input class="text-input" name="<?= $name ?>" <?= $attrs ?> value="<?= $h($values[$name] ?? '') ?>"<?= $invalid === $name ? ' aria-invalid="true"' : '' ?> required>
            </span>
            <?php else: ?>
            <input class="text-input" name="<?= $name ?>" <?= $attrs ?> value="<?= $h($values[$name] ?? '') ?>"<?= $invalid === $name ? ' aria-invalid="true"' : '' ?> required>
            <?php endif; ?>
          </label>
          <?php endforeach; ?>
        </div>
        <datalist id="request-modes"><?php foreach (\QslMail\QslRequest::MODES as $mode): ?><option value="<?= $h($mode) ?>"><?php endforeach; ?></datalist>
        <p class="row actions" style="margin-top:1.25rem"><button type="submit" id="request-check"><?= $h($r['check']) ?></button></p>
      </form>
    </section>
    <script>
    (() => {
      // Keeps typed values across a language switch without putting them into the URL.
      const key = 'qsl-request-draft';
      const inputs = document.querySelectorAll('#request-form input.text-input');
      try {
        const draft = JSON.parse(sessionStorage.getItem(key) || 'null');
        sessionStorage.removeItem(key);
        if (draft) {
          inputs.forEach((input) => { if (!input.value && typeof draft[input.name] === 'string') { input.value = draft[input.name]; } });
        }
        document.querySelectorAll('.lang-switcher a').forEach((link) => link.addEventListener('click', () => {
          const data = {};
          inputs.forEach((input) => { data[input.name] = input.value; });
          sessionStorage.setItem(key, JSON.stringify(data));
        }));
      } catch (_err) {
      }
    })();
    </script>
    <?php elseif ($state === 'matched'): ?>
    <div class="banner notice" role="status"><?= $h($r['matched']) ?></div>
    <section class="panel card">
      <dl class="request-summary">
        <?php foreach (array_keys($fields) as $name): ?>
        <div><dt><?= $h($r[$name]) ?></dt><dd><?= $h($input[$name]) ?></dd></div>
        <?php endforeach; ?>
      </dl>
      <form id="confirm-form" method="post" action="<?= $h($form_action) ?>" enctype="multipart/form-data" style="margin-top:1rem">
        <input type="hidden" name="lang" value="<?= $h($lang) ?>">
        <div class="file-field" id="confirm-drop" data-max-bytes="<?= 8 * 1024 * 1024 ?>" data-err-size="<?= $h($t['err_upload_too_large']) ?>" data-err-format="<?= $h($t['err_upload_format']) ?>" data-err-image="<?= $h($t['err_upload_invalid_image']) ?>">
          <span class="file-field-label" id="confirm-file-label"><?= $h($t['upload_label']) ?></span>
          <span class="file-pick">
            <input id="confirm-file" class="file-pick-input" type="file" name="card" accept="image/png,image/jpeg,image/webp" aria-labelledby="confirm-file-label" aria-describedby="confirm-file-name">
            <label class="button secondary file-pick-button" for="confirm-file"><?= $h($t['file_choose']) ?></label>
            <span class="file-pick-name" id="confirm-file-name" aria-live="polite" data-empty="<?= $h($t['file_none']) ?>"><?= $h($t['file_none']) ?></span>
          </span>
          <span class="confirm-drop-hint" id="confirm-drop-hint" hidden><?= $h($t['drop_hint']) ?></span>
          <div class="banner error" id="confirm-drop-error" role="alert" hidden></div>
        </div>
        <p class="row actions" id="confirm-actions" style="margin-top:1rem">
          <button type="submit" id="confirm-submit">
            <?= $h($r['send']) ?>
          </button>
          <a class="button secondary" href="<?= $h($start_url) ?>"><?= $h($r['again']) ?></a>
        </p>
        <div class="confirm-ask" id="confirm-ask" role="group" aria-labelledby="confirm-ask-title" aria-describedby="confirm-ask-text" tabindex="-1" hidden>
          <p id="confirm-ask-title"><strong><?= $h($t['nocard_title']) ?></strong></p>
          <p id="confirm-ask-text"><?= $h($t['nocard_text']) ?></p>
          <p class="row actions">
            <button type="button" id="confirm-ask-back"><?= $h($t['nocard_upload']) ?></button>
            <button type="submit" class="secondary" id="confirm-ask-send"><?= $h($r['nocard']) ?></button>
          </p>
        </div>
      </form>
    </section>
    <?php else: ?>
    <?php if ($state === 'sent' || $state === 'queued'): ?>
    <div class="banner notice" role="status"><?= $h(str_replace('%s', $input['email'], $r[$state])) ?></div>
    <?php else: ?>
    <section class="panel card"><p style="margin:0"><?= $h($state === 'disabled' ? $r['disabled'] : $message) ?></p></section>
    <?php endif; ?>
    <?php if ($state !== 'disabled'): ?>
    <p class="row actions" style="margin-top:1rem"><a class="button secondary" href="<?= $h($start_url) ?>"><?= $h($r['again']) ?></a></p>
    <?php endif; ?>
    <?php endif; ?>
<?php require __DIR__ . '/_landing_teaser.php'; ?>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
<?php if ($state === 'matched') { require __DIR__ . '/_file_pick_script.php'; require __DIR__ . '/_confirm_upload_script.php'; } ?>
</body>
</html>
