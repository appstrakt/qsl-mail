<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stations = is_array($stations ?? null) ? $stations : [];
$station = is_array($station ?? null) ? $station : null;
$designs = is_array($designs ?? null) ? $designs : [];
$preselected = isset($preselected_design) ? (string) $preselected_design : '';
$isAdmin = !empty($is_admin);
$navStationQuery = !empty($station['id']) ? '?station_id=' . (int) $station['id'] : '';
$stationIdValue = !empty($station['id']) ? (int) $station['id'] : 0;
require __DIR__ . '/_help.php';
$kindLabels = [
    'own' => 'Eigenes Design',
    'blank' => 'Blanko-Karte (für alle Benutzer)',
    'standard' => 'Standardkarte aus dem Wavelog-Stationsprofil',
];
$stationCalls = [];
foreach ($stations as $item) {
    $stationCalls[(int) $item['id']] = (string) ($item['callsign'] ?? '');
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Kartendesign · QSL-Mail</title>
<?php require __DIR__ . '/_theme_head.php'; ?>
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
          <p>Kartendesigns verwalten und vor dem Versand auswählen</p>
        </div>
      </div>
<?php $navCurrent = 'design'; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
    <?php qsl_page_help('design'); ?>

    <?php if (!empty($stations)): ?>
    <section class="panel card">
      <form method="get" action="<?= $h($basePath) ?>/kartendesign" class="row">
        <label>Stationsprofil <?= qsl_help_tip('station') ?>
          <select name="station_id" class="callsign-field" onchange="this.form.submit()">
            <?php foreach ($stations as $item): ?>
            <option value="<?= $h($item['id']) ?>" <?= ($station && (int) $item['id'] === (int) $station['id']) ? 'selected' : '' ?>>
              <?= $h($item['callsign'] ?? '') ?> · <?= $h($item['name'] ?? '') ?><?php if (!empty($item['city'])): ?> · <?= $h($item['city']) ?><?php endif; ?>
            </option>
            <?php endforeach; ?>
          </select>
        </label>
        <noscript><button type="submit">Station laden</button></noscript>
      </form>
    </section>
    <?php elseif (!empty($token_missing)): ?>
    <section class="panel card">
      <h2>Stationsprofile</h2>
      <p class="muted">Keine Stationsprofile aus Wavelog geladen.</p>
      <p>Stationsprofile und die Standardkarte je Station lädt qsl-mail mit dem eigenen Wavelog-API-Token. Erst unter <a href="<?= $h($basePath) ?>/konto">Konto</a> den Token hinterlegen, dann erscheinen hier die eigenen Stationen mit ihrer Karte.</p>
    </section>
    <?php endif; ?>

    <section class="panel card">
      <h2>Verfügbare Kartendesigns<?= $station ? ' für <span class="callsign">' . $h($station['callsign'] ?? '') . '</span>' : '' ?></h2>
      <p class="muted">
        Vor jedem Versandlauf wird auf der Übersicht genau eines dieser Designs gewählt und bestätigt; es gilt für alle Karten des Laufs.
        Format: DIN A6, 148 × 105 mm quer (105 × 148 mm hoch möglich). Uploads werden auf das A6-Seitenverhältnis geprüft und auf 150 dpi skaliert.
        Ohne eigenes Layout werden Rückseite und Textfelder wie bisher eingedruckt. Unter „Layout bearbeiten“ lassen sich QSO-Daten, freie Texte und das eigene Rufzeichen auf der Karte platzieren.
      </p>
      <?php if ($designs === []): ?>
      <p>Noch keine Kartendesigns verfügbar. Unten ein eigenes Design hochladen<?= $isAdmin ? ' oder eine Blanko-Karte für alle Benutzer bereitstellen' : '' ?>.</p>
      <?php else: ?>
      <div class="design-grid">
        <?php foreach ($designs as $design): ?>
        <?php
          $kind = (string) $design['kind'];
          $isPreselected = $preselected !== '' && $preselected === (string) $design['key'];
          $canManage = $kind === 'own' || ($kind === 'blank' && $isAdmin);
          $designStationCall = $design['station_id'] !== null && $kind === 'own' ? ($stationCalls[(int) $design['station_id']] ?? '') : '';
        ?>
        <article class="design-item design-<?= $h($kind) ?><?= $isPreselected ? ' is-preselected' : '' ?>" data-design-key="<?= $h($design['key']) ?>">
          <img class="preview design card-a6<?= !empty($design['portrait']) ? ' card-a6-portrait' : '' ?>" src="<?= $h($design['image_url']) ?>" alt="Kartendesign <?= $h($design['name']) ?>" loading="lazy">
          <div class="design-meta">
            <strong class="design-name"><?= $h($design['name']) ?></strong>
            <span class="design-kind"><?= $h($kindLabels[$kind] ?? $kind) ?></span>
            <?php if ($designStationCall !== ''): ?><span class="muted">bisher für <?= $h($designStationCall) ?></span><?php endif; ?>
            <?php if ($isPreselected): ?><span class="filter-badge">Zuletzt für <?= $h($station['callsign'] ?? 'diese Station') ?> genutzt</span><?php endif; ?>
            <a class="design-layout-link" href="<?= $h($basePath) ?>/kartendesigner?design=<?= $h(rawurlencode((string) $design['key'])) ?><?= $stationIdValue > 0 ? '&amp;station_id=' . $h($stationIdValue) : '' ?>">Layout bearbeiten</a>
          </div>
          <?php if ($canManage && $design['design_id'] !== null): ?>
          <div class="design-actions">
            <form method="post" action="<?= $h($basePath) ?>/kartendesign/umbenennen" class="design-rename">
              <?= $csrfField ?? '' ?>
              <input type="hidden" name="station_id" value="<?= $h($stationIdValue) ?>">
              <input type="hidden" name="design_id" value="<?= $h($design['design_id']) ?>">
              <input type="text" class="text-input" name="name" value="<?= $h($design['name']) ?>" maxlength="80" required aria-label="Neuer Name für <?= $h($design['name']) ?>">
              <button type="submit" class="secondary">Umbenennen</button>
            </form>
            <form method="post" action="<?= $h($basePath) ?>/kartendesign/entfernen" onsubmit="return confirm(<?= $h(json_encode('Kartendesign „' . $design['name'] . '“ entfernen? Bereits versendete Karten bleiben im Protokoll nachvollziehbar.', JSON_UNESCAPED_UNICODE)) ?>)">
              <?= $csrfField ?? '' ?>
              <input type="hidden" name="station_id" value="<?= $h($stationIdValue) ?>">
              <input type="hidden" name="design_id" value="<?= $h($design['design_id']) ?>">
              <button type="submit" class="danger">Entfernen</button>
            </form>
          </div>
          <?php endif; ?>
        </article>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </section>

    <section class="panel card">
      <h2>Eigenes Design hochladen</h2>
      <p class="muted">Eigene Designs sieht nur dieses Konto. Vorhandene Designs bleiben erhalten; jeder Upload kommt als weiteres Design dazu.</p>
      <form method="post" action="<?= $h($basePath) ?>/kartendesign/hochladen" enctype="multipart/form-data" class="row design-upload">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="scope" value="own">
        <input type="hidden" name="station_id" value="<?= $h($stationIdValue) ?>">
        <label>Name
          <input type="text" class="text-input" name="name" maxlength="80" placeholder="z. B. Sommer-Contest">
        </label>
        <label>Bilddatei (DIN A6) <?= qsl_help_tip('design_upload') ?>
          <input type="file" name="design" accept="image/png,image/jpeg,image/webp" required>
        </label>
        <button type="submit">Eigenes Design hochladen</button>
      </form>
    </section>

    <?php if ($isAdmin): ?>
    <section class="panel card">
      <h2>Blanko-Karte für alle Benutzer bereitstellen</h2>
      <p class="muted">Nur für Administratoren. Blanko-Karten stehen allen Benutzern zur Auswahl; Umbenennen und Entfernen geht oben an der jeweiligen Karte. Entfernen ist nur möglich, solange kein laufender Versand die Karte nutzt.</p>
      <form method="post" action="<?= $h($basePath) ?>/kartendesign/hochladen" enctype="multipart/form-data" class="row design-upload">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="scope" value="blank">
        <input type="hidden" name="station_id" value="<?= $h($stationIdValue) ?>">
        <label>Name
          <input type="text" class="text-input" name="name" maxlength="80" placeholder="z. B. Blanko Leuchtturm">
        </label>
        <label>Bilddatei (DIN A6) <?= qsl_help_tip('blank_upload') ?>
          <input type="file" name="design" accept="image/png,image/jpeg,image/webp" required>
        </label>
        <button type="submit">Blanko-Karte hochladen</button>
      </form>
    </section>
    <?php endif; ?>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
