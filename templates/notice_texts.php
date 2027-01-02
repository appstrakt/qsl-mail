<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
$texts = is_array($texts ?? null) ? $texts : [];
$languages = is_array($languages ?? null) ? $languages : [];
$variables = is_array($variables ?? null) ? $variables : [];
$groups = [];
foreach ($variables as $item) {
    $groups[$item['group']][] = $item;
}
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$langSwitchPath = '/benachrichtigung';
$langSwitchQuery = $stationId > 0 ? ['station_id' => (string) $stationId] : [];
require __DIR__ . '/_mail_toolbar.php';
$fields = [
    'mail_received' => ['label' => 'notices.received', 'tip' => 'notice_received'],
    'mail_requested' => ['label' => 'notices.requested', 'tip' => 'notice_requested'],
    'mail_footer' => ['label' => 'notices.footer', 'tip' => 'notice_footer'],
];
$json = static fn(mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h($tr('notices.title')) ?></title>
<?php require __DIR__ . '/_theme_head.php'; ?>
</head>
<body>
  <header class="navbar navbar-light bg-light qsl-header">
    <div class="header-bar">
      <div class="header-brand">
        <a class="brand-logo-link" href="<?= $h($basePath) ?>/<?= $h($stationQuery) ?>">
          <img class="brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="QSL-Mail">
        </a>
        <div>
          <h1>QSL-Mail</h1>
          <p><?= $h($tr('notices.subtitle')) ?></p>
        </div>
      </div>
<?php $navCurrent = 'notices'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <div class="auth-wide notice-texts">
      <?php if (!empty($error)): ?><div class="banner error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>

      <section class="panel card">
        <h2><?= $h($tr('notices.heading')) ?> <?= qsl_help_tip('notice_texts') ?></h2>
        <p class="muted"><?= $h($tr('notices.intro')) ?></p>
        <form class="auth-form" method="post" action="<?= $h($basePath) ?>/benachrichtigung<?= $h($stationQuery) ?>" id="notice-texts-form">
          <?= $csrfField ?? '' ?>
          <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
          <div class="var-panel">
            <div class="var-panel-head">
              <strong><?= $h($tr('templates.vars')) ?></strong> <?= qsl_help_tip('notice_vars') ?>
              <span class="muted"><?= $h($tr('templates.vars_help')) ?></span>
            </div>
            <?php foreach ($groups as $groupName => $items): ?>
            <div class="var-group">
              <span class="var-group-label"><?= $h($groupName) ?></span>
              <div class="var-chips">
                <?php foreach ($items as $var): ?>
                <button type="button" class="var-chip" data-token="<?= $h($var['token']) ?>" title="<?= $h($var['description']) ?>">
                  <code><?= $h($var['token']) ?></code>
                  <span><?= $h($var['label']) ?></span>
                </button>
                <?php endforeach; ?>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
<?php foreach ($languages as $code => $language): ?>
          <fieldset class="notice-language" data-notice-lang="<?= $h($code) ?>">
            <legend><?= $h($language['label'] ?? $code) ?></legend>
            <label><?= $h($tr('notices.subject')) ?> <?= qsl_help_tip('notice_subject') ?>
              <span class="auth-field">
                <?php $authIcon = 'envelope'; require __DIR__ . '/_auth_icon.php'; ?>
                <input type="text" name="<?= $h($code) ?>_mail_subject" data-notice-field="mail_subject" class="text-input" value="<?= $h($texts[$code]['mail_subject'] ?? '') ?>" maxlength="180">
              </span>
            </label>
<?php foreach ($fields as $key => $field): $id = 'notice-' . $code . '-' . $key; ?>
            <div class="mail-editor-block">
              <span class="mail-editor-label"><?= $h($tr($field['label'])) ?> <?= qsl_help_tip($field['tip']) ?></span>
              <span class="muted notice-hint"><?= $h($tr($key === 'mail_footer' ? 'notices.hint_url' : 'notices.hint_calls')) ?></span>
              <?php $editorToolbar($id . '-editor', false); ?>
              <div class="mail-editor" id="<?= $h($id) ?>-editor" contenteditable="true" role="textbox" aria-multiline="true" aria-label="<?= $h($tr($field['label'])) ?>"><?= $texts[$code][$key] ?? '' ?></div>
              <textarea name="<?= $h($code . '_' . $key) ?>" id="<?= $h($id) ?>" data-notice-field="<?= $h($key) ?>" class="template-textarea mail-editor-source" hidden><?= $h($texts[$code][$key] ?? '') ?></textarea>
            </div>
<?php endforeach; ?>
            <div class="mail-editor-block">
              <span class="mail-editor-label"><?= $h($tr('templates.preview')) ?></span>
              <span class="muted notice-hint"><?= $h($tr('templates.sample')) ?><strong class="callsign"><?= $h($sample_variables['{{callsign}}'] ?? '') ?></strong> · <?= $h($sample_variables['{{band}}'] ?? '') ?> · <?= $h($sample_variables['{{freq}}'] ?? '') ?> MHz</span>
              <div class="mail-preview-box">
                <div class="mail-preview-header"><span class="muted"><?= $h($tr('templates.subject_label')) ?></span> <strong data-notice-preview-subject><?= $h($previews[$code]['subject'] ?? '') ?></strong></div>
                <div class="mail-preview-body" data-notice-preview-body><div class="mail-preview-html"><?= $previews[$code]['html'] ?? '' ?></div></div>
              </div>
            </div>
          </fieldset>
<?php endforeach; ?>
          <div class="row actions">
            <button type="submit"><?= $h($tr('notices.save')) ?></button>
          </div>
        </form>
      </section>
      <?php qsl_page_help('notices'); ?>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
  <script>
  window.QSL_MAIL_EDITOR = {
    sampleVars: <?= $json($sample_variables) ?>,
    logoUrl: <?= $json($preview_logo_url) ?>,
    linkPrompt: <?= $json($tr('templates.link_prompt')) ?>,
    notice: {
      language: <?= $json(\QslMail\I18n::language()) ?>,
      url: <?= $json($received_url) ?>,
      defaults: <?= $json($defaults) ?>
    }
  };
  </script>
  <script src="<?= $h($basePath) ?>/static/mail-editor.js"></script>
</body>
</html>
