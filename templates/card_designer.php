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
require __DIR__ . '/_help.php';
$imageUrl = $design !== null
    ? $basePath . '/kartendesign/bild?design=' . rawurlencode($designKey) . ($stationId > 0 ? '&station_id=' . $stationId : '')
    : '';
$previewUrl = ($design !== null && $qso !== null)
    ? $basePath . '/kartendesigner/karte?design=' . rawurlencode($designKey) . '&station_id=' . $stationId . '&qso_id=' . (int) $qso['id']
    : '';
$config = [
    'layout' => $layout,
    'values' => $values,
    'fields' => $fields,
    'portrait' => $isPortrait,
    'cardWidth' => $isPortrait ? 620 : 874,
    'cardHeight' => $isPortrait ? 874 : 620,
    'dpi' => 150,
];
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Kartendesigner · QSL-Mail</title>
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
          <p>QSO-Daten, Texte und Rufzeichen auf der Karte platzieren</p>
        </div>
      </div>
<?php $navCurrent = 'design'; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main class="designer-page">
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
    <?php qsl_page_help('designer'); ?>

    <?php if ($design === null): ?>
    <section class="panel card">
      <p>Kein Kartendesign gewählt. <a href="<?= $h($basePath) ?>/kartendesign<?= $h($navStationQuery) ?>">Zurück zu den Kartendesigns</a>.</p>
    </section>
    <?php else: ?>
    <section class="panel card designer-toolbar">
      <form method="get" action="<?= $h($basePath) ?>/kartendesigner" class="row">
        <input type="hidden" name="design" value="<?= $h($designKey) ?>">
        <?php if ($stationId > 0): ?><input type="hidden" name="station_id" value="<?= $h($stationId) ?>"><?php endif; ?>
        <label>QSO für die Vorschau <?= qsl_help_tip('designer_qso') ?>
          <select name="qso_id" onchange="this.form.submit()">
            <?php if ($qsos === []): ?>
            <option value="">Kein QSO geladen</option>
            <?php endif; ?>
            <?php foreach ($qsos as $item): ?>
            <option value="<?= $h($item['id'] ?? '') ?>" <?= ($qso && (int) ($item['id'] ?? 0) === (int) $qso['id']) ? 'selected' : '' ?>>
              <?= $h(strtoupper((string) ($item['call'] ?? ''))) ?> · <?= $h($item['qso_date'] ?? '') ?>
            </option>
            <?php endforeach; ?>
          </select>
        </label>
        <noscript><button type="submit">QSO laden</button></noscript>
      </form>
      <p class="muted designer-meta">
        Design: <strong><?= $h($design['name']) ?></strong>
        · <?= $isPortrait ? 'DIN A6 hoch, 105 × 148 mm' : 'DIN A6 quer, 148 × 105 mm' ?>, 150 dpi
        <?php if ($qso !== null): ?>
        · Vorschau mit <span class="callsign"><?= $h(strtoupper((string) ($qso['call'] ?? ''))) ?></span>
        <?php else: ?>
        · Ohne QSO zeigt die Karte nur freie Texte, bis ein QSO geladen ist
        <?php endif; ?>
        <?php if (!empty($has_layout)): ?>
        · Eigenes Layout gespeichert
        <?php else: ?>
        · Noch kein Layout: die Karte wird wie bisher beschriftet
        <?php endif; ?>
      </p>
      <?php if (($design['kind'] ?? '') === 'blank'): ?>
      <p class="muted">Blanko-Karte: das Layout gilt nur für dieses Konto. Die Karte selbst bleibt unverändert und andere Benutzer sehen ihr eigenes Layout.</p>
      <?php endif; ?>
    </section>

    <div class="designer-editor">
      <aside class="panel card designer-palette">
        <h2>Felder</h2>
        <p class="muted">Feld antippen oder auf die Karte ziehen.</p>
        <div class="designer-fields">
          <?php foreach ($fields as $key => $label): ?>
          <button type="button" class="designer-field" draggable="true" data-field="<?= $h($key) ?>"><?= $h($label) ?></button>
          <?php endforeach; ?>
        </div>
        <label class="designer-custom">Freier Text <?= qsl_help_tip('designer_text') ?>
          <input type="text" id="custom-text" class="text-input" maxlength="200" placeholder="z. B. 73, vy 55">
        </label>
        <button type="button" id="add-text" class="secondary">Freien Text setzen</button>
      </aside>

      <section class="panel card designer-canvas-wrap">
        <h2>Karte</h2>
        <div id="designer-stage" class="designer-stage<?= $isPortrait ? ' is-portrait' : '' ?>" style="background-image:url('<?= $h($imageUrl) ?>')">
          <div id="designer-elements"></div>
        </div>
      </section>

      <aside class="panel card designer-props">
        <h2>Eigenschaften</h2>
        <p id="prop-empty" class="muted">Ein Element auf der Karte auswählen.</p>
        <div id="prop-panel" hidden>
          <p><strong id="prop-label"></strong></p>
          <label id="prop-text-row" hidden>Text
            <input type="text" id="prop-text" class="text-input" maxlength="200">
          </label>
          <label>Schrift <?= qsl_help_tip('designer_font') ?>
            <select id="prop-font">
              <?php foreach ($fonts as $fontKey => $fontLabel): ?>
              <option value="<?= $h($fontKey) ?>"><?= $h($fontLabel) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>Größe (pt) <?= qsl_help_tip('designer_size') ?>
            <input type="number" id="prop-size" min="6" max="48" step="1" value="12">
          </label>
          <label class="inline-check"><input type="checkbox" id="prop-bold"> Fett <?= qsl_help_tip('designer_bold') ?></label>
          <label>Farbe <?= qsl_help_tip('designer_color') ?>
            <input type="color" id="prop-color" value="#0c1c5c">
          </label>
          <fieldset class="designer-align">
            <legend>Ausrichtung <?= qsl_help_tip('designer_align') ?></legend>
            <label class="inline-check"><input type="radio" name="prop-align" value="left"> Links</label>
            <label class="inline-check"><input type="radio" name="prop-align" value="center"> Mitte</label>
            <label class="inline-check"><input type="radio" name="prop-align" value="right"> Rechts</label>
          </fieldset>
          <label>Breite (% der Karte) <?= qsl_help_tip('designer_width') ?>
            <input type="number" id="prop-width" min="5" max="100" step="1" value="28">
          </label>
          <div class="designer-nudge" role="group" aria-label="Element verschieben">
            <button type="button" data-nudge="0,-1">Hoch</button>
            <button type="button" data-nudge="-1,0">Links</button>
            <button type="button" data-nudge="1,0">Rechts</button>
            <button type="button" data-nudge="0,1">Runter</button>
          </div>
          <button type="button" id="prop-delete" class="danger">Element entfernen</button>
        </div>
      </aside>
    </div>

    <section class="panel card designer-save">
      <form method="post" action="<?= $h($basePath) ?>/kartendesigner/speichern" id="layout-form">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
        <input type="hidden" name="design" value="<?= $h($designKey) ?>">
        <input type="hidden" name="layout" id="layout-json" value="">
        <button type="submit">Layout speichern</button>
      </form>
      <?php if (!empty($has_layout)): ?>
      <form method="post" action="<?= $h($basePath) ?>/kartendesigner/zuruecksetzen" onsubmit="return confirm('Layout entfernen? Die Karte wird wieder wie bisher beschriftet.')">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
        <input type="hidden" name="design" value="<?= $h($designKey) ?>">
        <button type="submit" class="secondary">Bisherige Beschriftung wiederherstellen</button>
      </form>
      <?php endif; ?>
      <a class="button secondary" href="<?= $h($basePath) ?>/kartendesign<?= $h($navStationQuery) ?>">Zurück zu den Designs</a>
      <?php if ($previewUrl !== '' && !empty($has_layout)): ?>
      <a class="button secondary" href="<?= $h($previewUrl) ?>">Gerenderte Karte</a>
      <?php endif; ?>
    </section>
    <?php if ($previewUrl !== '' && !empty($has_layout)): ?>
    <section class="panel card">
      <h2>Gerenderte Vorschau</h2>
      <p class="muted">So wird die Karte mit dem gespeicherten Layout und dem gewählten QSO gezeichnet.</p>
      <img class="preview card-a6<?= $isPortrait ? ' card-a6-portrait' : '' ?>" id="rendered-preview" src="<?= $h($previewUrl) ?>" alt="Gerenderte QSL-Karte">
    </section>
    <?php endif; ?>
    <script type="application/json" id="designer-config"><?= json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <script src="<?= $h($assetBase) ?>/static/kartendesigner.js<?= ($assetVersion ?? '') !== '' ? '?v=' . $h($assetVersion) : '' ?>"></script>
    <?php endif; ?>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
