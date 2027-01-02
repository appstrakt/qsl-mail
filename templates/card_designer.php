<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$station = is_array($station ?? null) ? $station : null;
$design = is_array($design ?? null) ? $design : null;
$layout = is_array($layout ?? null) ? $layout : ['elements' => []];
$qsos = is_array($qsos ?? null) ? $qsos : [];
$qso = is_array($qso ?? null) ? $qso : null;
$values = is_array($values ?? null) ? $values : [];
$fields = is_array($fields ?? null) ? $fields : [];
$fonts = is_array($fonts ?? null) ? $fonts : [];
$stationId = (int) ($station['id'] ?? 0);
$navStationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
$isPortrait = !empty($design_portrait);
$designKey = (string) ($design['key'] ?? '');
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$langSwitchPath = '/kartendesigner';
$langSwitchQuery = [];
if ($designKey !== '') {
    $langSwitchQuery['design'] = $designKey;
}
if ($stationId > 0) {
    $langSwitchQuery['station_id'] = (string) $stationId;
}
$sampleOffered = !empty($sample_offered);
$sample = (string) ($sample ?? '');
$sampleUsed = $sample !== '';
$sampleLabel = static fn(bool $tnx): string => $tr('designer.sample') . ($tnx ? ' (TNX QSL)' : ' (PSE QSL)');
$qsoParam = $sampleUsed ? $sample : ($qso !== null ? (string) (int) $qso['id'] : '');
if ($qsoParam !== '') {
    $langSwitchQuery['qso_id'] = $qsoParam;
}
$imageUrl = $design !== null
    ? $basePath . '/kartendesign/bild?design=' . rawurlencode($designKey) . ($stationId > 0 ? '&station_id=' . $stationId : '')
    : '';
$previewUrl = ($design !== null && $qsoParam !== '')
    ? $basePath . '/kartendesigner/karte?design=' . rawurlencode($designKey) . '&station_id=' . $stationId . '&qso_id=' . $qsoParam
    : '';
$config = [
    'layout' => $layout,
    'values' => $values,
    'fields' => $fields,
    'freeText' => $tr('designer.free_text'),
    'fallbackText' => $tr('designer.fallback_text'),
    'portrait' => $isPortrait,
    'cardWidth' => $isPortrait ? 620 : 874,
    'cardHeight' => $isPortrait ? 874 : 620,
    'dpi' => 150,
    'defaultFont' => \QslMail\CardLayout::DEFAULT_FONT,
    'defaultSize' => \QslMail\CardLayout::DEFAULT_SIZE,
    'logoUrl' => (string) ($logo_url ?? ''),
    'sample' => $sampleUsed,
    'logoLabel' => $tr('designer.logo'),
    'saveFailed' => $tr('designer.autosave_failed'),
];
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h($tr('designer.title')) ?></title>
<?php require __DIR__ . '/_theme_head.php'; ?>
  <style>
<?php foreach (['DejaVuSans' => 'QslSans', 'DejaVuSerif' => 'QslSerif', 'DejaVuSansMono' => 'QslMono'] as $file => $family): ?>
    @font-face { font-family: "<?= $family ?>"; src: url("<?= $h($assetBase) ?>/static/fonts/<?= $file ?>.ttf") format("truetype"); font-weight: 400; font-style: normal; font-display: swap; }
    @font-face { font-family: "<?= $family ?>"; src: url("<?= $h($assetBase) ?>/static/fonts/<?= $file ?>-Bold.ttf") format("truetype"); font-weight: 700; font-style: normal; font-display: swap; }
<?php endforeach; ?>
  </style>
</head>
<body>
  <header class="navbar navbar-light bg-light qsl-header">
    <div class="header-bar">
      <div class="header-brand">
        <a class="brand-logo-link" href="<?= $h($basePath) ?>/<?= $h($navStationQuery) ?>">
          <img class="brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="QSL-Mail">
        </a>
        <div>
          <h1>QSL-Mail</h1>
          <p><?= $h($tr('designer.subtitle')) ?></p>
        </div>
      </div>
<?php $navCurrent = 'design'; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main class="designer-page">
    <div class="banner error" id="designer-error" role="alert" hidden></div>
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>

    <?php if ($design === null): ?>
    <section class="panel card">
      <p><?= $h($tr('designer.no_design')) ?> <a href="<?= $h($basePath) ?>/kartendesign<?= $h($navStationQuery) ?>"><?= $h($tr('designer.back_designs')) ?></a>.</p>
    </section>
    <?php else: ?>
    <section class="panel card designer-toolbar">
      <form method="get" action="<?= $h($basePath) ?>/kartendesigner" class="row" id="designer-qso-form">
        <input type="hidden" name="design" value="<?= $h($designKey) ?>">
        <?php if ($stationId > 0): ?><input type="hidden" name="station_id" value="<?= $h($stationId) ?>"><?php endif; ?>
        <label><?= $h($tr('designer.qso')) ?> <?= qsl_help_tip('designer_qso') ?>
          <select name="qso_id">
            <?php if ($sampleOffered): ?>
            <?php foreach (\QslMail\CardLayout::SAMPLES as $sampleKey => $sampleTnx): ?>
            <option value="<?= $h($sampleKey) ?>"<?= $sample === $sampleKey ? ' selected' : '' ?>><?= $h($sampleLabel($sampleTnx)) ?></option>
            <?php endforeach; ?>
            <?php elseif ($qsos === []): ?>
            <option value=""><?= $h($tr('designer.no_qso')) ?></option>
            <?php endif; ?>
            <?php foreach ($qsos as $item): ?>
            <option value="<?= $h($item['id'] ?? '') ?>" <?= ($qso && (int) ($item['id'] ?? 0) === (int) $qso['id']) ? 'selected' : '' ?>>
              <?= $h(strtoupper((string) ($item['call'] ?? ''))) ?> · <?= $h($item['qso_date'] ?? '') ?>
            </option>
            <?php endforeach; ?>
          </select>
        </label>
        <noscript><button type="submit"><?= $h($tr('designer.load_qso')) ?></button></noscript>
      </form>
      <p class="muted designer-meta">
        <?= $h($tr('designer.design')) ?><strong><?= $h($design['name']) ?></strong>
        · <?= $h($isPortrait ? $tr('designer.portrait') : $tr('designer.landscape')) ?>, 150 dpi
        <?php if ($sampleUsed): ?>
        · <?= $h($tr('designer.preview_with')) ?><?= $h($sampleLabel(\QslMail\CardLayout::SAMPLES[$sample])) ?> · <span class="callsign"><?= $h($values['call'] ?? '') ?></span>
        <?php elseif ($qso !== null): ?>
        · <?= $h($tr('designer.preview_with')) ?><span class="callsign"><?= $h(strtoupper((string) ($qso['call'] ?? ''))) ?></span>
        <?php else: ?>
        · <?= $h($tr('designer.no_qso_hint')) ?>
        <?php endif; ?>
        <?php if (!empty($layout_personal)): ?>
        · <?= $h($tr('designer.saved')) ?>
        <?php elseif (!empty($has_layout)): ?>
        · <?= $h($tr('designer.shared')) ?>
        <?php else: ?>
        · <?= $h($tr('designer.unsaved')) ?>
        <?php endif; ?>
      </p>
      <?php if (($design['kind'] ?? '') === 'blank'): ?>
      <p class="muted"><?= $h($tr(!empty($is_admin) ? 'designer.blank_note_admin' : 'designer.blank_note')) ?></p>
      <?php endif; ?>
    </section>

    <div class="designer-editor">
      <aside class="panel card designer-palette">
        <h2><?= $h($tr('designer.fields')) ?></h2>
        <p class="muted"><?= $h($tr('designer.fields_help')) ?></p>
        <div class="designer-fields">
          <?php foreach ($fields as $key => $label): ?>
          <button type="button" class="designer-field" draggable="true" data-field="<?= $h($key) ?>"><?= $h($label) ?></button>
          <?php endforeach; ?>
        </div>
        <label class="designer-custom"><?= $h($tr('designer.free_text')) ?> <?= qsl_help_tip('designer_text') ?>
          <input type="text" id="custom-text" class="text-input" maxlength="200" placeholder="<?= $h($tr('designer.text_placeholder')) ?>">
        </label>
        <button type="button" id="add-text" class="secondary"><?= $h($tr('designer.add_text')) ?></button>
        <form method="post" action="<?= $h($basePath) ?>/kartendesigner/logo" enctype="multipart/form-data" class="designer-logo" id="designer-logo-form">
          <?= $csrfField ?? '' ?>
          <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
          <input type="hidden" name="design" value="<?= $h($designKey) ?>">
          <?php if ($qsoParam !== ''): ?><input type="hidden" name="qso_id" value="<?= $h($qsoParam) ?>"><?php endif; ?>
          <div class="file-field">
            <span class="file-field-label"><?= $h($tr('designer.logo')) ?></span>
            <span class="file-pick">
              <input id="designer-logo-file" class="file-pick-input" type="file" name="logo" accept="image/png,image/jpeg,image/webp" required>
              <label class="button secondary file-pick-button" for="designer-logo-file"><?= $h($tr('design.file_choose')) ?></label>
              <span class="file-pick-name" data-empty="<?= $h($tr('design.file_none')) ?>"><?= $h($tr('design.file_none')) ?></span>
            </span>
          </div>
          <p class="muted"><?= $h($tr('designer.logo_help')) ?></p>
          <button type="submit" class="secondary"><?= $h($tr('designer.logo_upload')) ?></button>
        </form>
      </aside>

      <section class="panel card designer-canvas-wrap">
        <h2><?= $h($tr('designer.card')) ?></h2>
        <div id="designer-stage" class="designer-stage<?= $isPortrait ? ' is-portrait' : '' ?>" style="background-image:url('<?= $h($imageUrl) ?>')">
          <div id="designer-elements"></div>
        </div>
      </section>

      <aside class="panel card designer-props">
        <h2><?= $h($tr('designer.props')) ?></h2>
        <p id="prop-empty" class="muted"><?= $h($tr('designer.pick')) ?></p>
        <div id="prop-panel" hidden>
          <p><strong id="prop-label"></strong></p>
          <label id="prop-text-row" hidden><?= $h($tr('designer.text')) ?>
            <input type="text" id="prop-text" class="text-input" maxlength="200">
          </label>
          <label><?= $h($tr('designer.font')) ?> <?= qsl_help_tip('designer_font') ?>
            <select id="prop-font">
              <?php foreach ($fonts as $fontKey => $fontLabel): ?>
              <option value="<?= $h($fontKey) ?>"><?= $h($fontLabel) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label><?= $h($tr('designer.size')) ?> <?= qsl_help_tip('designer_size') ?>
            <input type="number" id="prop-size" min="6" max="48" step="1" value="<?= (int) \QslMail\CardLayout::DEFAULT_SIZE ?>">
          </label>
          <label class="inline-check"><input type="checkbox" id="prop-bold"> <?= $h($tr('designer.bold')) ?> <?= qsl_help_tip('designer_bold') ?></label>
          <label><?= $h($tr('designer.color')) ?> <?= qsl_help_tip('designer_color') ?>
            <input type="color" id="prop-color" value="#0c1c5c">
          </label>
          <fieldset class="designer-align">
            <legend><?= $h($tr('designer.align')) ?> <?= qsl_help_tip('designer_align') ?></legend>
            <label class="inline-check"><input type="radio" name="prop-align" value="left"> <?= $h($tr('designer.left')) ?></label>
            <label class="inline-check"><input type="radio" name="prop-align" value="center"> <?= $h($tr('designer.center')) ?></label>
            <label class="inline-check"><input type="radio" name="prop-align" value="right"> <?= $h($tr('designer.right')) ?></label>
          </fieldset>
          <label><?= $h($tr('designer.width')) ?> <?= qsl_help_tip('designer_width') ?>
            <input type="number" id="prop-width" min="5" max="100" step="1" value="28">
          </label>
          <div class="designer-nudge" role="group" aria-label="<?= $h($tr('designer.nudge')) ?>">
            <button type="button" data-nudge="0,-1"><?= $h($tr('designer.up')) ?></button>
            <button type="button" data-nudge="-1,0"><?= $h($tr('designer.move_left')) ?></button>
            <button type="button" data-nudge="1,0"><?= $h($tr('designer.move_right')) ?></button>
            <button type="button" data-nudge="0,1"><?= $h($tr('designer.down')) ?></button>
          </div>
          <button type="button" id="prop-delete" class="danger"><?= $h($tr('designer.delete')) ?></button>
        </div>
      </aside>
    </div>

    <section class="panel card designer-save">
      <form method="post" action="<?= $h($basePath) ?>/kartendesigner/speichern" id="layout-form">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
        <input type="hidden" name="design" value="<?= $h($designKey) ?>">
          <?php if ($qsoParam !== ''): ?><input type="hidden" name="qso_id" value="<?= $h($qsoParam) ?>"><?php endif; ?>
        <input type="hidden" name="layout" id="layout-json" value="">
        <button type="submit"><?= $h($tr('designer.save')) ?></button>
      </form>
      <?php if (!empty($layout_personal)): ?>
      <form method="post" action="<?= $h($basePath) ?>/kartendesigner/zuruecksetzen" onsubmit="return confirm(<?= $h(json_encode($tr('designer.reset_confirm'), JSON_UNESCAPED_UNICODE)) ?>)">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
        <input type="hidden" name="design" value="<?= $h($designKey) ?>">
        <button type="submit" class="secondary"><?= $h($tr('designer.reset')) ?></button>
      </form>
      <?php endif; ?>
      <a class="button secondary" href="<?= $h($basePath) ?>/kartendesign<?= $h($navStationQuery) ?>"><?= $h($tr('designer.back')) ?></a>
      <?php if ($previewUrl !== '' && !empty($has_layout)): ?>
      <a class="button secondary" id="designer-rendered" href="<?= $h($previewUrl) ?>"><?= $h($tr('designer.rendered')) ?></a>
      <?php endif; ?>
    </section>
    <?php if ($previewUrl !== '' && !empty($has_layout)): ?>
    <section class="panel card">
      <h2><?= $h($tr('designer.rendered_heading')) ?></h2>
      <p class="muted"><?= $h($tr('designer.rendered_help')) ?></p>
      <img class="preview card-a6<?= $isPortrait ? ' card-a6-portrait' : '' ?>" id="rendered-preview" src="<?= $h($previewUrl) ?>" alt="<?= $h($tr('designer.rendered_alt')) ?>">
    </section>
    <?php endif; ?>
    <script type="application/json" id="designer-config"><?= json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <script src="<?= $h($assetBase) ?>/static/kartendesigner.js<?= ($assetVersion ?? '') !== '' ? '?v=' . $h($assetVersion) : '' ?>"></script>
    <?php endif; ?>
    <?php qsl_page_help('designer'); ?>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
