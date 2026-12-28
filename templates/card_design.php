<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stations = is_array($stations ?? null) ? $stations : [];
$station = is_array($station ?? null) ? $station : null;
$navStationQuery = !empty($station['id']) ? '?station_id=' . (int) $station['id'] : '';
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
          <p>Kartendesign je Stationsprofil ansehen und ersetzen</p>
        </div>
      </div>
<?php $navCurrent = 'design'; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>

    <?php if (!empty($stations)): ?>
    <section class="panel card">
      <form method="get" action="<?= $h($basePath) ?>/kartendesign" class="row">
        <label>Stationsprofil
          <select name="station_id" onchange="this.form.submit()">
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

    <?php if (!empty($station)): ?>
    <section class="panel card">
      <h2>Kartendesign <?= $h($station['callsign'] ?? '') ?></h2>
      <p class="muted">
        <?= match ($design_source ?? null) {
            'custom' => 'Eigenes Design für dieses Stationsprofil.',
            'bundled' => 'Vorgabe: DO4XY-Karte.',
            default => 'Vorgabe: Standardkarte mit Rufzeichen, QTH und Locator aus diesem Wavelog-Stationsprofil. Wavelog stellt über seine API kein Kartenbild bereit; ein eigenes Kartenmotiv hier hochladen.',
        } ?>
        Format: DIN A6 (148 × 105 mm quer bzw. 105 × 148 mm hoch). Kopfzeile und Locator kommen aus dem Wavelog-Stationsprofil.
      </p>
      <img class="preview design card-a6<?= !empty($design_portrait) ? ' card-a6-portrait' : '' ?>" src="<?= $h($basePath) ?>/design/<?= $h($station['id']) ?>" alt="Aktuelles Kartendesign">
      <form method="post" action="<?= $h($basePath) ?>/design" enctype="multipart/form-data" class="row" style="margin-top:0.8rem">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="station_id" value="<?= $h($station['id']) ?>">
        <input type="hidden" name="return_to" value="kartendesign">
        <label>Neues Design
          <input type="file" name="design" accept="image/png,image/jpeg,image/webp" required>
        </label>
        <button type="submit">Design ersetzen</button>
      </form>
    </section>
    <?php endif; ?>
    <?php else: ?>
    <section class="panel card">
      <h2>Kartendesign</h2>
      <p class="muted">Keine Stationsprofile aus Wavelog geladen.</p>
      <?php if (!empty($token_missing)): ?>
      <p>Stationsprofile und die Standardkarte je Station lädt qsl-mail mit dem eigenen Wavelog-API-Token. Erst unter <a href="<?= $h($basePath) ?>/konto">Konto</a> den Token hinterlegen, dann erscheinen hier die eigenen Stationen mit ihrer Karte.</p>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
