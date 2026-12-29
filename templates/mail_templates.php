<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
$templates = is_array($templates ?? null) ? $templates : [];
$editing = is_array($editing ?? null) ? $editing : \QslMail\MailTemplates::defaultTemplate();
$isNew = !empty($is_new);
$variables = is_array($variables ?? null) ? $variables : [];
$sampleVariables = is_array($sample_variables ?? null) ? $sample_variables : [];
$sampleAttachment = (string) ($sample_attachment ?? 'qsl-DO4XY-DL1SEP.png');
$previewCardUrl = (string) ($preview_card_url ?? ($basePath . '/design/0'));
$preview = is_array($preview ?? null) ? $preview : ['subject' => '', 'text' => '', 'html' => null, 'uses_inline_card' => false];
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$langSwitchPath = '/vorlagen';
$langSwitchQuery = [];
if ($stationId > 0) {
    $langSwitchQuery['station_id'] = (string) $stationId;
}
if ($isNew) {
    $langSwitchQuery['neu'] = '1';
} elseif (!empty($editing['id'])) {
    $langSwitchQuery['id'] = (string) (int) $editing['id'];
}

$groups = [];
foreach ($variables as $item) {
    $groups[$item['group']][] = $item;
}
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
    <?php qsl_page_help('templates'); ?>

    <div class="template-layout">
      <aside class="panel card template-sidebar">
        <div class="sidebar-head">
          <h2><?= $h($tr('templates.heading')) ?></h2>
          <a class="button" href="<?= $h($basePath) ?>/vorlagen?neu=1<?= $stationId > 0 ? '&amp;station_id=' . $h($stationId) : '' ?>"><?= $h($tr('templates.new')) ?></a>
        </div>
        <ul class="template-list">
          <?php foreach ($templates as $item): ?>
          <?php $active = !$isNew && (int) $item['id'] === (int) ($editing['id'] ?? 0); ?>
          <li>
            <a class="template-item<?= $active ? ' active' : '' ?>" href="<?= $h($basePath) ?>/vorlagen?id=<?= $h($item['id']) ?><?= $stationId > 0 ? '&amp;station_id=' . $h($stationId) : '' ?>">
              <span class="template-item-title">
                <strong><?= $h($item['name']) ?></strong>
                <?php if (!empty($item['is_default'])): ?><span class="filter-badge"><?= $h($tr('templates.default_badge')) ?></span><?php endif; ?>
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
      </aside>

      <div class="template-main">
        <section class="panel card">
          <h2><?= $isNew ? $h($tr('templates.create')) : $h($tr('templates.edit', (string) ($editing['name'] ?? ''))) ?></h2>
          <form method="post" action="<?= $h($basePath) ?>/vorlagen/speichern" id="template-editor-form">
            <?= $csrfField ?? '' ?>
            <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
            <?php if (!$isNew && !empty($editing['id'])): ?>
            <input type="hidden" name="id" value="<?= $h($editing['id']) ?>">
            <?php endif; ?>

            <div class="editor-grid">
              <label><?= $h($tr('templates.name')) ?>
                <input type="text" name="name" id="tpl-name" class="text-input" value="<?= $h($editing['name'] ?? '') ?>" placeholder="<?= $h($tr('templates.name_placeholder')) ?>" maxlength="80" required>
              </label>
              <label><?= $h($tr('templates.subject')) ?>
                <input type="text" name="subject" id="tpl-subject" class="text-input" value="<?= $h($editing['subject'] ?? '') ?>" placeholder="QSL {{station}} &lt;&gt; {{rufzeichen}}" maxlength="180" required>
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

            <label style="margin-top:0.85rem"><?= $h($tr('templates.body')) ?>
              <textarea name="body" id="tpl-body" class="template-textarea" rows="13" required><?= $h($editing['body'] ?? '') ?></textarea>
            </label>
            <p class="muted" style="margin:0.4rem 0 0.85rem;font-size:0.84rem;">
              <?= $h($tr('templates.card_tip')) ?>
            </p>

            <label class="inline-check" style="margin-bottom:1rem;">
              <input type="checkbox" name="is_default" value="1"<?= !empty($editing['is_default']) ? ' checked' : '' ?>>
              <?= $h($tr('templates.default')) ?> <?= qsl_help_tip('template_default') ?>
            </label>

            <div class="row actions">
              <button type="submit"><?= $h($tr('templates.save')) ?></button>
              <?php if (!$isNew && !empty($editing['id'])): ?>
              <button type="submit" class="secondary" name="save_as_new" value="1"><?= $h($tr('templates.copy')) ?></button>
              <?php if (count($templates) > 1): ?>
              <button type="submit" class="danger" formaction="<?= $h($basePath) ?>/vorlagen/loeschen" formnovalidate onclick="return confirm(<?= $h(json_encode($tr('templates.delete_confirm'), JSON_UNESCAPED_UNICODE)) ?>);"><?= $h($tr('templates.delete')) ?></button>
              <?php endif; ?>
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
            <?= $h($tr('templates.sample')) ?><strong class="callsign"><?= $h($sampleVariables['{{rufzeichen}}'] ?? 'DL1SEP') ?></strong>
            (<?= $h($sampleVariables['{{name}}'] ?? '') ?>) ·
            <?= $h($sampleVariables['{{datum}}'] ?? '') ?> <?= $h($sampleVariables['{{zeit}}'] ?? '') ?> UTC ·
            <?= $h($sampleVariables['{{band}}'] ?? '') ?> MHz · <?= $h($sampleVariables['{{mode}}'] ?? '') ?> ·
            RST <?= $h($sampleVariables['{{rst}}'] ?? '') ?>
          </p>
          <div class="mail-preview-box">
            <div class="mail-preview-header">
              <div><span class="muted"><?= $h($tr('templates.subject_label')) ?></span> <strong id="preview-subject"><?= $h($preview['subject'] ?? '') ?></strong></div>
              <div class="muted" style="font-size:0.86rem;margin-top:0.2rem;">
                <?= $h($tr('templates.attachment')) ?><code id="preview-attachment"><?= $h($sampleAttachment) ?></code>
                <span id="preview-inline-badge" class="filter-badge" style="margin-left:0.4rem;<?= empty($preview['uses_inline_card']) ? 'display:none;' : '' ?>"><?= $h($tr('templates.inline')) ?></span>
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
          <p class="muted" style="margin-top:0"><?= $h($tr('templates.thanks_help')) ?></p>
          <div class="mail-preview-box">
            <div class="mail-preview-header"><span class="muted"><?= $h($tr('templates.subject_label')) ?></span> <strong><?= $h($thanks_preview['subject'] ?? '') ?></strong></div>
            <div class="mail-preview-body"><pre class="mail-preview-text"><?= $h($thanks_preview['text'] ?? '') ?></pre></div>
          </div>
        </section>
      </div>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
  <script>
  (() => {
    const subjectEl = document.getElementById('tpl-subject');
    const bodyEl = document.getElementById('tpl-body');
    const previewSubject = document.getElementById('preview-subject');
    const previewBody = document.getElementById('preview-body');
    const inlineBadge = document.getElementById('preview-inline-badge');
    if (!subjectEl || !bodyEl || !previewSubject || !previewBody) {
      return;
    }

    const sampleVars = <?= json_encode($sampleVariables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const attachmentName = <?= json_encode($sampleAttachment, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const cardUrl = <?= json_encode($previewCardUrl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const cardNote = <?= json_encode($tr('templates.card_note'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const cardAlt = <?= json_encode($tr('templates.card_alt'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let activeField = bodyEl;

    [subjectEl, bodyEl].forEach((field) => {
      field.addEventListener('focus', () => {
        activeField = field;
      });
    });

    function replaceAllVars(text, includeCardPlaceholder) {
      let out = text;
      Object.keys(sampleVars).forEach((token) => {
        out = out.split(token).join(sampleVars[token]);
      });
      if (includeCardPlaceholder) {
        out = out.split('{{qsl_karte}}').join(cardNote.replace('%s', attachmentName));
      }
      return out;
    }

    function escapeHtml(str) {
      return str
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
    }

    function renderPreview() {
      const renderedSubject = replaceAllVars(subjectEl.value, true).replace(/[\r\n]+/g, ' ').trim();
      previewSubject.textContent = renderedSubject || 'QSL';

      let rawBody = bodyEl.value.replace(/\r\n?/g, '\n');
<?php if (!empty($reply_hint)): ?>
      rawBody = rawBody.trimEnd() + '\n\n' + <?= json_encode($reply_hint, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?> + '\n';
<?php endif; ?>
      const usesInline = rawBody.indexOf('{{qsl_karte}}') !== -1;
      if (inlineBadge) {
        inlineBadge.style.display = usesInline ? 'inline-block' : 'none';
      }

      if (!usesInline) {
        previewBody.textContent = '';
        const pre = document.createElement('pre');
        pre.className = 'mail-preview-text';
        pre.textContent = replaceAllVars(rawBody, true);
        previewBody.appendChild(pre);
        return;
      }

      const cardSentinel = '__QSL_CARD_PREVIEW_TOKEN__';
      const linkSentinel = '__QSL_LINK_PREVIEW_TOKEN__';
      const confirmUrl = sampleVars['{{bestaetigungslink}}'] || '';
      let staged = rawBody;
      Object.keys(sampleVars).forEach((token) => {
        if (token === '{{bestaetigungslink}}' && confirmUrl) {
          staged = staged.split(token).join(linkSentinel);
        } else {
          staged = staged.split(token).join(sampleVars[token]);
        }
      });
      staged = staged.split('{{qsl_karte}}').join(cardSentinel);

      let html = escapeHtml(staged).replace(/\n/g, '<br>');
      const imgHtml = '<div style="margin:12px 0;"><img src="' + escapeHtml(cardUrl)
        + '" alt="' + escapeHtml(cardAlt) + '" style="display:block;max-width:100%;width:440px;height:auto;border:1px solid #d7d1c4;border-radius:6px;"></div>';
      html = html.split(cardSentinel).join(imgHtml);
      if (confirmUrl) {
        const safeUrl = escapeHtml(confirmUrl);
        html = html.split(linkSentinel).join('<a href="' + safeUrl + '">' + safeUrl + '</a>');
      }
      previewBody.innerHTML = '<div class="mail-preview-html">' + html + '</div>';
    }

    document.querySelectorAll('.var-chip').forEach((btn) => {
      btn.addEventListener('click', () => {
        const token = btn.dataset.token || '';
        const target = activeField || bodyEl;
        const start = typeof target.selectionStart === 'number' ? target.selectionStart : target.value.length;
        const end = typeof target.selectionEnd === 'number' ? target.selectionEnd : target.value.length;
        target.value = target.value.slice(0, start) + token + target.value.slice(end);
        const caret = start + token.length;
        target.focus();
        if (typeof target.setSelectionRange === 'function') {
          target.setSelectionRange(caret, caret);
        }
        renderPreview();
      });
    });

    subjectEl.addEventListener('input', renderPreview);
    bodyEl.addEventListener('input', renderPreview);
    renderPreview();
  })();
  </script>
</body>
</html>
