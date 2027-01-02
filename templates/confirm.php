<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$lang = (string) ($lang ?? \QslMail\ConfirmI18n::DEFAULT_LANG);
$meta = \QslMail\ConfirmI18n::languageMeta($lang);
$htmlLang = (string) ($html_lang ?? $meta['html_lang']);
$dir = (string) ($dir ?? $meta['dir']);
$t = is_array($t ?? null) ? $t : \QslMail\ConfirmI18n::messages($lang);
$languages = is_array($languages ?? null) ? $languages : \QslMail\ConfirmI18n::LANGUAGES;
$langUrls = is_array($lang_urls ?? null) ? $lang_urls : [];
$langAuto = !empty($lang_auto);
$previewMode = !empty($preview_mode);
$tnxClosed = !empty($tnx_closed);
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
$cardUrl = isset($card_url) && is_string($card_url) && $card_url !== ''
    ? $card_url
    : ($basePath . '/bestaetigen/' . ($record['token'] ?? '') . '/karte');
$formAction = isset($form_action) && is_string($form_action) && $form_action !== ''
    ? $form_action
    : ($basePath . '/bestaetigen/' . ($record['token'] ?? '') . '?lang=' . rawurlencode($lang));
require __DIR__ . '/_help.php';
$cardForHtml = !empty($record)
    ? str_replace('%s', '<strong class="callsign">' . $h($record['callsign']) . '</strong>', $h($t['card_for']))
    : '';
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>" dir="<?= $h($dir) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $previewMode ? $h($t['preview_prefix']) . ' · ' : '' ?><?= $h($tnxClosed ? $t['page_title_tnx'] : $t['page_title']) ?></title>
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
          <h1><?= $h($tnxClosed ? $t['page_title_tnx'] : $t['page_title']) ?></h1>
          <p><?= $h($tnxClosed ? $t['subtitle_tnx'] : $t['subtitle']) ?></p>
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
  <main class="confirm-card">
    <div class="auth-brand">
      <img class="brand-logo auth-brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="">
      <p class="auth-brand-name">QSL-Mail</p>
    </div>
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>

    <?php if (!empty($record)): ?>
    <section class="panel card">
      <p><?= $cardForHtml ?></p>
      <?php if ($previewMode && !empty($sample_fields) && is_array($sample_fields)): ?>
      <p class="muted" style="margin-top:-0.4rem;font-size:0.9rem;">
        <?= $h($t['sample_qso']) ?>: <?= $h($sample_fields['date_utc'] ?? '') ?> <?= $h($sample_fields['time_utc'] ?? '') ?> UTC
        · <?= $h($sample_fields['band_mhz'] ?? '') ?> MHz
        · <?= $h($sample_fields['mode'] ?? '') ?>
        · RST <?= $h($sample_fields['rst'] ?? '') ?>
      </p>
      <?php endif; ?>
      <img class="preview card-a6<?= !empty($card_portrait) ? ' card-a6-portrait' : '' ?>" src="<?= $h($cardUrl) ?>" alt="<?= $h($t['card_alt']) ?>">
      <?php if (!empty($record['confirmed_at'])): ?>
        <p><?= $h($t['confirmed_text']) ?></p>
      <?php endif; ?>
      <?php if (!empty($record['uploaded_at'])): ?>
        <p><?= $h($t['uploaded_text']) ?></p>
        <img class="preview" src="<?= $h($basePath) ?>/uploads/<?= $h($record['token']) ?>" alt="<?= $h($t['uploaded_alt']) ?>">
      <?php endif; ?>
      <?php if (!$tnxClosed): ?>
      <form id="confirm-form" method="post" action="<?= $h($formAction) ?>" enctype="multipart/form-data" style="margin-top:1rem">
        <?= $csrfField ?? '' ?>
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
            <?= !empty($record['confirmed_at']) ? $h($t['btn_upload']) : $h($t['btn_confirm']) ?>
          </button>
          <?php if ($previewMode): ?>
          <a class="button secondary" href="<?= $h($basePath) ?>/vorlagen<?= $h($stationQuery) ?>"><?= $h($t['btn_back_templates']) ?></a>
          <?php endif; ?>
        </p>
        <?php if (empty($record['confirmed_at']) && empty($record['uploaded_at'])): ?>
        <div class="confirm-ask" id="confirm-ask" role="group" aria-labelledby="confirm-ask-title" aria-describedby="confirm-ask-text" tabindex="-1" hidden>
          <p id="confirm-ask-title"><strong><?= $h($t['nocard_title']) ?></strong></p>
          <p id="confirm-ask-text"><?= $h($t['nocard_text']) ?></p>
          <p class="row actions">
            <button type="button" id="confirm-ask-back"><?= $h($t['nocard_upload']) ?></button>
            <button type="submit" class="secondary" id="confirm-ask-send"><?= $h($t['nocard_confirm']) ?></button>
          </p>
        </div>
        <?php endif; ?>
      </form>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php qsl_page_help($tnxClosed ? 'confirm_tnx' : 'confirm', false); ?>
<?php require __DIR__ . '/_landing_teaser.php'; ?>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
<?php if (!empty($record) && !$tnxClosed) { require __DIR__ . '/_file_pick_script.php'; require __DIR__ . '/_confirm_upload_script.php'; } ?>
</body>
</html>
