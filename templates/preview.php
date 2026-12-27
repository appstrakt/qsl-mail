<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$isPortrait = !empty($design_portrait);
$cardClass = 'preview card-a6' . ($isPortrait ? ' card-a6-portrait' : '');
$formatLabel = $isPortrait ? 'DIN A6 Hochformat (105 × 148 mm)' : 'DIN A6 Querformat (148 × 105 mm)';
$cardUrl = $basePath . '/vorschau/' . (int) ($qso['id'] ?? 0) . '/karte?station_id=' . (int) ($station['id'] ?? 0);
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>QSL-Vorschau <?= $h($fields['to_radio'] ?? '') ?></title>
  <link rel="stylesheet" href="https://do4xy.de/Wavelog/assets/css/darkly_wide/bootstrap.min.css">
  <link rel="stylesheet" href="https://do4xy.de/Wavelog/assets/css/darkly_wide/overrides.css">
  <link rel="stylesheet" href="<?= $h($assetBase) ?>/static/app.css">
</head>
<body>
  <header>
    <div class="header-bar">
      <div class="header-brand">
        <a class="brand-logo-link" href="<?= $h($basePath) ?>/?station_id=<?= $h($station['id'] ?? 0) ?>">
          <img class="brand-logo" src="<?= $h($basePath) ?>/logo" alt="AppStrakt">
        </a>
        <div>
          <h1>QSL-Vorschau</h1>
          <p><?= $h($station['callsign'] ?? '') ?> &middot; <?= $h($fields['to_radio'] ?? '') ?></p>
        </div>
      </div>
    </div>
  </header>
  <main class="preview-page">
    <section class="panel">
      <h2>Karte für <?= $h($fields['to_radio'] ?? '') ?></h2>
      <?php if (($fields['first_name'] ?? '') !== '' || ($fields['last_name'] ?? '') !== ''): ?>
      <p class="muted">
        <?php if (($fields['first_name'] ?? '') !== ''): ?>Vorname: <?= $h($fields['first_name']) ?><?php endif; ?>
        <?php if (($fields['first_name'] ?? '') !== '' && ($fields['last_name'] ?? '') !== ''): ?> &middot; <?php endif; ?>
        <?php if (($fields['last_name'] ?? '') !== ''): ?>Nachname: <?= $h($fields['last_name']) ?><?php endif; ?>
      </p>
      <?php endif; ?>
      <p class="muted">
        <?= $h($formatLabel) ?> &middot; <?= $h($fields['date_utc'] ?? '') ?> <?= $h($fields['time_utc'] ?? '') ?> UTC
        <?php if (!empty($fields['band_mhz'])): ?> &middot; <?= $h($fields['band_mhz']) ?> MHz<?php endif; ?>
        <?php if (!empty($fields['mode'])): ?> &middot; <?= $h($fields['mode']) ?><?php endif; ?>
      </p>
      <img class="<?= $h($cardClass) ?>" src="<?= $h($cardUrl) ?>" alt="QSL-Kartenvorschau für <?= $h($fields['to_radio'] ?? '') ?>">
      <p class="row" style="margin-top:1rem">
        <a class="button" href="<?= $h($basePath) ?>/?station_id=<?= $h($station['id'] ?? 0) ?>">Zurück zur Übersicht</a>
        <a class="button secondary" href="<?= $h($cardUrl) ?>" download="qsl-<?= $h($fields['to_radio'] ?? 'karte') ?>.png">PNG herunterladen</a>
      </p>
    </section>
  </main>
</body>
</html>
