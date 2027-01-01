<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
$templates = is_array($templates ?? null) ? $templates : [];
$adminTemplates = is_array($admin_templates ?? null) ? $admin_templates : [];
$editing = is_array($editing ?? null) ? $editing : \QslMail\MailTemplates::defaultTemplate();
$thanks = is_array($thanks ?? null) ? $thanks : \QslMail\MailTemplates::thanksTemplate();
$isNew = !empty($is_new);
$editingAdmin = !empty($editing_admin);
$canEdit = !isset($can_edit) || !empty($can_edit);
$isAdmin = !empty($is_admin);
$thanksOwn = !empty($thanks_own);
$editKind = (string) ($editing['kind'] ?? '');
$variables = is_array($variables ?? null) ? $variables : [];
$sampleVariables = is_array($sample_variables ?? null) ? $sample_variables : [];
$sampleAttachment = (string) ($sample_attachment ?? 'qsl-DO4XY-DL1SEP.png');
$previewCardUrl = (string) ($preview_card_url ?? ($basePath . '/design/0'));
$previewLogoUrl = (string) ($preview_logo_url ?? ($basePath . '/app-logo'));
$preview = is_array($preview ?? null) ? $preview : ['subject' => '', 'text' => '', 'html' => null, 'uses_inline_card' => false, 'uses_logo' => false];
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$langSwitchPath = '/vorlagen';
$langSwitchQuery = [];
if ($stationId > 0) {
    $langSwitchQuery['station_id'] = (string) $stationId;
}
if ($isNew) {
    $langSwitchQuery['neu'] = '1';
    if ($editKind !== '') {
        $langSwitchQuery['art'] = $editKind;
    }
} elseif ($editingAdmin && $editKind !== '') {
    $langSwitchQuery['vorgabe'] = $editKind;
} elseif (!empty($editing['id'])) {
    $langSwitchQuery['id'] = (string) (int) $editing['id'];
}

$groups = [];
foreach ($variables as $item) {
    $groups[$item['group']][] = $item;
}

$editorToolbar = static function (string $target) use ($h, $tr): void {
    ?>
    <div class="mail-editor-toolbar" data-editor-toolbar="<?= $h($target) ?>">
      <button type="button" class="mail-editor-btn" data-cmd="bold" title="<?= $h($tr('templates.fmt_bold')) ?>"><strong>B</strong></button>
      <button type="button" class="mail-editor-btn" data-cmd="italic" title="<?= $h($tr('templates.fmt_italic')) ?>"><em>I</em></button>
      <button type="button" class="mail-editor-btn" data-cmd="underline" title="<?= $h($tr('templates.fmt_underline')) ?>"><span style="text-decoration:underline">U</span></button>
      <button type="button" class="mail-editor-btn" data-cmd="insertUnorderedList" title="<?= $h($tr('templates.fmt_ul')) ?>">• Liste</button>
      <button type="button" class="mail-editor-btn" data-cmd="insertOrderedList" title="<?= $h($tr('templates.fmt_ol')) ?>">1. Liste</button>
      <button type="button" class="mail-editor-btn" data-cmd="createLink" title="<?= $h($tr('templates.fmt_link')) ?>"><?= $h($tr('templates.fmt_link')) ?></button>
      <button type="button" class="mail-editor-btn" data-insert="logo" title="<?= $h($tr('templates.insert_logo')) ?>"><?= $h($tr('templates.insert_logo')) ?></button>
      <button type="button" class="mail-editor-btn" data-insert="card" title="<?= $h($tr('templates.insert_card')) ?>"><?= $h($tr('templates.insert_card')) ?></button>
    </div>
    <?php
};
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h($tr('templates.title')) ?></title>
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
          <p><?= $h($tr('templates.subtitle')) ?></p>
        </div>
      </div>
<?php $navCurrent = 'templates'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>

    <div class="template-layout">
      <aside class="panel card template-sidebar">
        <div class="sidebar-head">
          <h2><?= $h($tr('templates.heading')) ?></h2>
          <a class="button" href="<?= $h($basePath) ?>/vorlagen?neu=1<?= $stationId > 0 ? '&amp;station_id=' . $h($stationId) : '' ?>"><?= $h($tr('templates.new')) ?></a>
        </div>
        <h3 class="template-group"><?= $h($tr('templates.admin_heading')) ?></h3>
        <ul class="template-list">
          <?php foreach ($adminTemplates as $item): ?>
          <?php $active = $editingAdmin && (string) ($item['kind'] ?? '') === $editKind; ?>
          <li>
            <a class="template-item<?= $active ? ' active' : '' ?>" href="<?= $h($basePath) ?>/vorlagen?vorgabe=<?= $h($item['kind']) ?><?= $stationId > 0 ? '&amp;station_id=' . $h($stationId) : '' ?>">
              <span class="template-item-title">
                <strong><?= $h($item['name']) ?></strong>
                <span class="filter-badge"><?= $h(($item['kind'] ?? '') === 'tnx' ? $tr('templates.tnx_badge') : $tr('templates.pse_badge')) ?></span>
              </span>
              <span class="muted template-item-sub"><?= $h($item['subject']) ?></span>
            </a>
          </li>
          <?php endforeach; ?>
        </ul>
        <h3 class="template-group"><?= $h($tr('templates.own_heading')) ?></h3>
        <ul class="template-list">
          <?php if ($templates === []): ?>
          <li class="muted"><?= $h($tr('templates.own_empty')) ?></li>
          <?php endif; ?>
          <?php foreach ($templates as $item): ?>
          <?php $active = !$isNew && !$editingAdmin && (int) $item['id'] === (int) ($editing['id'] ?? 0); ?>
          <li>
            <a class="template-item<?= $active ? ' active' : '' ?>" href="<?= $h($basePath) ?>/vorlagen?id=<?= $h($item['id']) ?><?= $stationId > 0 ? '&amp;station_id=' . $h($stationId) : '' ?>">
              <span class="template-item-title">
                <strong><?= $h($item['name']) ?></strong>
                <?php if (($item['kind'] ?? '') === 'pse'): ?><span class="filter-badge"><?= $h($tr('templates.own_pse_badge')) ?></span><?php endif; ?>
                <?php if (($item['kind'] ?? '') === 'tnx'): ?><span class="filter-badge"><?= $h($tr('templates.own_tnx_badge')) ?></span><?php endif; ?>
              </span>
              <span class="muted template-item-sub"><?= $h($item['subject']) ?></span>
            </a>
          </li>
          <?php endforeach; ?>
        </ul>
        <p class="muted" style="margin-top:0.85rem;font-size:0.85rem;">
          <?= $h($tr('templates.pick_on_overview')) ?>
          <a href="<?= $h($basePath) ?>/<?= $h($stationQuery) ?>"><?= $h($tr('nav.overview')) ?></a>
        </p>
        <?php if ($isAdmin): ?>
        <div class="mail-texts-io">
          <h3><?= $h($tr('templates.io_heading')) ?></h3>
          <p class="muted"><?= $h($tr('templates.io_help')) ?></p>
          <a class="button secondary" href="<?= $h($basePath) ?>/vorlagen/export<?= $h($stationQuery) ?>"><?= $h($tr('templates.export')) ?></a>
          <form method="post" action="<?= $h($basePath) ?>/vorlagen/import" enctype="multipart/form-data" class="mail-texts-import">
            <?= $csrfField ?? '' ?>
            <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
            <div class="file-field">
              <span class="file-field-label"><?= $h($tr('templates.import_file')) ?></span>
              <span class="file-pick">
                <input id="mailtexte-file" class="file-pick-input" type="file" name="mailtexte" accept="application/json,.json" required>
                <label class="button secondary file-pick-button" for="mailtexte-file"><?= $h($tr('design.file_choose')) ?></label>
                <span class="file-pick-name" data-empty="<?= $h($tr('design.file_none')) ?>"><?= $h($tr('design.file_none')) ?></span>
              </span>
            </div>
            <button type="submit"><?= $h($tr('templates.import')) ?></button>
          </form>
        </div>
        <?php endif; ?>
      </aside>

      <div class="template-main">
        <section class="panel card">
          <h2><?= $isNew ? $h($tr('templates.create')) : $h($tr($editingAdmin ? 'templates.edit_admin' : 'templates.edit', (string) ($editing['name'] ?? ''))) ?></h2>
          <?php if ($editingAdmin && !$canEdit): ?><p class="muted"><?= $h($tr('templates.admin_readonly')) ?></p><?php endif; ?>
          <form method="post" action="<?= $h($basePath) ?>/vorlagen/speichern" id="template-editor-form">
            <?= $csrfField ?? '' ?>
            <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
            <?php if ($editingAdmin && $editKind !== ''): ?>
            <input type="hidden" name="vorgabe" value="<?= $h($editKind) ?>">
            <?php endif; ?>
            <?php if (!$isNew && !$editingAdmin && !empty($editing['id'])): ?>
            <input type="hidden" name="id" value="<?= $h($editing['id']) ?>">
            <?php endif; ?>
            <input type="hidden" name="kind" value="<?= $h($editKind) ?>">

            <div class="editor-grid">
              <label><?= $h($tr('templates.name')) ?>
                <input type="text" name="name" id="tpl-name" class="text-input" value="<?= $h($editing['name'] ?? '') ?>" placeholder="<?= $h($tr('templates.name_placeholder')) ?>" maxlength="80" required<?= $canEdit ? '' : ' readonly' ?>>
              </label>
              <label><?= $h($tr('templates.subject')) ?>
                <input type="text" name="subject" id="tpl-subject" class="text-input" value="<?= $h($editing['subject'] ?? '') ?>" placeholder="QSL {{station}} &lt;&gt; {{callsign}}" maxlength="180" required<?= $canEdit ? '' : ' readonly' ?>>
              </label>
            </div>

            <div class="var-panel">
              <div class="var-panel-head">
                <strong><?= $h($tr('templates.vars')) ?></strong> <?= qsl_help_tip('template_vars') ?>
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

            <div class="mail-editor-block">
              <span class="mail-editor-label"><?= $h($tr('templates.body')) ?></span>
              <?php $editorToolbar('tpl-body-editor'); ?>
              <div class="mail-editor" id="tpl-body-editor" contenteditable="<?= $canEdit ? 'true' : 'false' ?>" role="textbox" aria-multiline="true" aria-label="<?= $h($tr('templates.body')) ?>"><?= $editing['body'] ?? '' ?></div>
              <textarea name="body" id="tpl-body" class="template-textarea mail-editor-source" hidden required><?= $h($editing['body'] ?? '') ?></textarea>
            </div>
            <p class="muted" style="margin:0.4rem 0 0.85rem;font-size:0.84rem;">
              <?= $h($tr('templates.card_tip')) ?>
            </p>

            <?php if (!$editingAdmin): ?>
            <label class="inline-check" style="margin-bottom:1rem;">
              <input type="checkbox" name="is_default" value="1"<?= !empty($editing['is_default']) || $isNew ? ' checked' : '' ?>>
              <?= $h($editKind === 'tnx' ? $tr('templates.default_tnx') : $tr('templates.default_pse')) ?> <?= qsl_help_tip('template_default') ?>
            </label>
            <?php endif; ?>

            <div class="row actions">
              <?php if ($canEdit): ?>
              <button type="submit"><?= $h($tr('templates.save')) ?></button>
              <?php endif; ?>
              <?php if (!$isNew): ?>
              <button type="submit" class="secondary" name="save_as_new" value="1"><?= $h($tr('templates.copy')) ?></button>
              <?php endif; ?>
              <?php if (!$isNew && !$editingAdmin && !empty($editing['id'])): ?>
              <button type="submit" class="danger" formaction="<?= $h($basePath) ?>/vorlagen/loeschen" formnovalidate onclick="return confirm(<?= $h(json_encode($tr('templates.delete_confirm'), JSON_UNESCAPED_UNICODE)) ?>);"><?= $h($tr('templates.delete')) ?></button>
              <?php endif; ?>
              <a class="button secondary" href="<?= $h($basePath) ?>/<?= $h($stationQuery) ?>"><?= $h($tr('templates.back')) ?></a>
            </div>
          </form>
        </section>

        <section class="panel card" id="template-preview-panel">
          <div class="sidebar-head">
            <h2><?= $h($tr('templates.preview')) ?></h2>
            <a class="button secondary" href="<?= $h($basePath) ?>/bestaetigen/vorschau<?= $h($stationQuery) ?>" target="_blank" rel="noopener"><?= $h($tr('templates.confirm_preview')) ?></a>
          </div>
          <p class="muted" style="margin-top:0">
            <?= $h($tr('templates.sample')) ?><strong class="callsign"><?= $h($sampleVariables['{{callsign}}'] ?? 'DL1SEP') ?></strong>
            (<?= $h($sampleVariables['{{name}}'] ?? '') ?>) ·
            <?= $h($sampleVariables['{{date}}'] ?? '') ?> <?= $h($sampleVariables['{{time}}'] ?? '') ?> UTC ·
            <?= $h($sampleVariables['{{band}}'] ?? '') ?> · <?= $h($sampleVariables['{{freq}}'] ?? '') ?> MHz · <?= $h($sampleVariables['{{mode}}'] ?? '') ?> ·
            RST <?= $h($sampleVariables['{{rst}}'] ?? '') ?>
          </p>
          <div class="mail-preview-box">
            <div class="mail-preview-header">
              <div><span class="muted"><?= $h($tr('templates.subject_label')) ?></span> <strong id="preview-subject"><?= $h($preview['subject'] ?? '') ?></strong></div>
              <div class="muted" style="font-size:0.86rem;margin-top:0.2rem;">
                <?= $h($tr('templates.attachment')) ?><code id="preview-attachment"><?= $h($sampleAttachment) ?></code>
                <span id="preview-inline-badge" class="filter-badge" style="margin-left:0.4rem;<?= empty($preview['uses_inline_card']) ? 'display:none;' : '' ?>"><?= $h($tr('templates.inline')) ?></span>
                <span id="preview-logo-badge" class="filter-badge" style="margin-left:0.4rem;<?= empty($preview['uses_logo']) ? 'display:none;' : '' ?>"><?= $h($tr('templates.logo_inline')) ?></span>
              </div>
            </div>
            <div class="mail-preview-body" id="preview-body">
              <?php if (!empty($preview['html_fragment'])): ?>
                <div class="mail-preview-html"><?= $preview['html_fragment'] ?></div>
              <?php else: ?>
                <pre class="mail-preview-text"><?= $h($preview['text'] ?? '') ?></pre>
              <?php endif; ?>
            </div>
          </div>
        </section>

        <section class="panel card" id="thanks-mail-panel">
          <h2><?= $h($tr('templates.thanks')) ?></h2>
          <p class="muted" style="margin-top:0"><?= $h($tr($thanksOwn ? 'templates.thanks_help_own' : 'templates.thanks_help')) ?></p>
          <form method="post" action="<?= $h($basePath) ?>/vorlagen/dank" id="thanks-editor-form">
            <?= $csrfField ?? '' ?>
            <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
            <div class="editor-grid">
              <label><?= $h($tr('templates.name')) ?>
                <input type="text" name="thanks_name" id="thanks-name" class="text-input" value="<?= $h($thanks['name'] ?? '') ?>" maxlength="80" required>
              </label>
              <label><?= $h($tr('templates.subject')) ?>
                <input type="text" name="thanks_subject" id="thanks-subject" class="text-input" value="<?= $h($thanks['subject'] ?? '') ?>" maxlength="180" required>
              </label>
            </div>
            <div class="mail-editor-block">
              <span class="mail-editor-label"><?= $h($tr('templates.body')) ?></span>
              <?php $editorToolbar('thanks-body-editor'); ?>
              <div class="mail-editor" id="thanks-body-editor" contenteditable="true" role="textbox" aria-multiline="true" aria-label="<?= $h($tr('templates.thanks')) ?>"><?= $thanks['body'] ?? '' ?></div>
              <textarea name="thanks_body" id="thanks-body" class="template-textarea mail-editor-source" hidden required><?= $h($thanks['body'] ?? '') ?></textarea>
            </div>
            <div class="row actions">
              <button type="submit"><?= $h($tr('templates.thanks_save')) ?></button>
            </div>
          </form>
          <div class="mail-preview-box" style="margin-top:1rem;">
            <div class="mail-preview-header"><span class="muted"><?= $h($tr('templates.subject_label')) ?></span> <strong id="thanks-preview-subject"><?= $h($thanks_preview['subject'] ?? '') ?></strong></div>
            <div class="mail-preview-body" id="thanks-preview-body">
              <?php if (!empty($thanks_preview['html_fragment'])): ?>
                <div class="mail-preview-html"><?= $thanks_preview['html_fragment'] ?></div>
              <?php else: ?>
                <pre class="mail-preview-text"><?= $h($thanks_preview['text'] ?? '') ?></pre>
              <?php endif; ?>
            </div>
          </div>
        </section>
      </div>
    </div>
    <?php qsl_page_help('templates'); ?>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
<?php require __DIR__ . '/_file_pick_script.php'; ?>
  <script>
  window.QSL_MAIL_EDITOR = {
    sampleVars: <?= json_encode($sampleVariables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    attachmentName: <?= json_encode($sampleAttachment, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>,
    cardUrl: <?= json_encode($previewCardUrl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>,
    logoUrl: <?= json_encode($previewLogoUrl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>,
    cardNote: <?= json_encode($tr('templates.card_note'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    cardAlt: <?= json_encode($tr('templates.card_alt'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    linkPrompt: <?= json_encode($tr('templates.link_prompt'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
  };
  </script>
  <script src="<?= $h($basePath) ?>/static/mail-editor.js"></script>
</body>
</html>
