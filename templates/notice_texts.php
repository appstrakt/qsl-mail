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
$langSwitchPath = '/hinweistexte';
$langSwitchQuery = $stationId > 0 ? ['station_id' => (string) $stationId] : [];
$fields = [
    'mail_subject' => ['label' => 'notices.subject', 'tip' => 'notice_subject', 'rows' => 0, 'max' => 180],
    'mail_received' => ['label' => 'notices.received', 'tip' => 'notice_received', 'rows' => 3, 'max' => 300],
    'mail_requested' => ['label' => 'notices.requested', 'tip' => 'notice_requested', 'rows' => 3, 'max' => 300],
    'mail_footer' => ['label' => 'notices.footer', 'tip' => 'notice_footer', 'rows' => 3, 'max' => 500],
];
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
        <form class="auth-form" method="post" action="<?= $h($basePath) ?>/hinweistexte<?= $h($stationQuery) ?>" id="notice-texts-form">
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
          <fieldset class="notice-language">
            <legend><?= $h($language['label'] ?? $code) ?></legend>
<?php foreach ($fields as $key => $field): ?>
            <label><?= $h($tr($field['label'])) ?> <?= qsl_help_tip($field['tip']) ?>
              <span class="auth-field">
                <?php $authIcon = 'envelope'; require __DIR__ . '/_auth_icon.php'; ?>
<?php if ((int) $field['rows'] === 0): ?>
                <input type="text" name="<?= $h($code . '_' . $key) ?>" class="text-input notice-field" value="<?= $h($texts[$code][$key] ?? '') ?>" maxlength="<?= (int) $field['max'] ?>">
<?php else: ?>
                <textarea name="<?= $h($code . '_' . $key) ?>" class="text-input notice-field" rows="<?= (int) $field['rows'] ?>" maxlength="<?= (int) $field['max'] ?>"><?= $h($texts[$code][$key] ?? '') ?></textarea>
<?php endif; ?>
              </span>
            </label>
<?php endforeach; ?>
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
  (() => {
    const form = document.getElementById('notice-texts-form');
    if (!form) return;
    let active = form.querySelector('.notice-field');
    form.querySelectorAll('.notice-field').forEach((field) => {
      field.addEventListener('focus', () => { active = field; });
    });
    form.querySelectorAll('.var-chip').forEach((btn) => {
      btn.addEventListener('click', () => {
        const token = btn.dataset.token || '';
        const field = active || form.querySelector('.notice-field');
        if (!field || token === '') return;
        const start = typeof field.selectionStart === 'number' ? field.selectionStart : field.value.length;
        const end = typeof field.selectionEnd === 'number' ? field.selectionEnd : field.value.length;
        field.value = field.value.slice(0, start) + token + field.value.slice(end);
        const caret = start + token.length;
        field.focus();
        if (typeof field.setSelectionRange === 'function') field.setSelectionRange(caret, caret);
      });
    });
  })();
  </script>
</body>
</html>
