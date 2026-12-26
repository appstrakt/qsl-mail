<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$sources = ['qso' => 'QSO', 'qrz' => 'QRZ', 'hamqth' => 'HamQTH'];
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>QSL-Mail</title>
  <link rel="stylesheet" href="<?= $h($assetBase) ?>/static/app.css">
</head>
<body>
  <header>
    <h1>QSL-Mail</h1>
    <p>Papierkarten aus Wavelog per E-Mail versenden</p>
  </header>
  <main>
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>

    <?php if (!empty($stations)): ?>
    <section class="panel">
      <form method="get" action="<?= $h($basePath) ?>/" class="row">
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
    <section class="panel">
      <h2>Kartendesign <?= $h($station['callsign'] ?? '') ?></h2>
      <p class="muted">
        <?= !empty($design_custom) ? 'Eigenes Design für dieses Stationsprofil.' : 'Vorgabe: DO4XY-Karte.' ?>
        Format: DIN A6 (148 × 105 mm quer bzw. 105 × 148 mm hoch). Kopfzeile und Locator kommen aus dem Wavelog-Stationsprofil.
      </p>
      <img class="preview design card-a6<?= !empty($design_portrait) ? ' card-a6-portrait' : '' ?>" src="<?= $h($basePath) ?>/design/<?= $h($station['id']) ?>" alt="Aktuelles Kartendesign">
      <form method="post" action="<?= $h($basePath) ?>/design" enctype="multipart/form-data" class="row" style="margin-top:0.8rem">
        <input type="hidden" name="station_id" value="<?= $h($station['id']) ?>">
        <label>Neues Design
          <input type="file" name="design" accept="image/png,image/jpeg,image/webp" required>
        </label>
        <button type="submit">Design ersetzen</button>
      </form>
    </section>

    <section class="panel">
      <h2>Offene QSOs</h2>
      <p class="muted">Angezeigt werden Verbindungen, deren Papier-QSL noch nicht gesendet und nicht ignoriert ist.</p>
      <?php if (!empty($rows)): ?>
      <form method="post" action="<?= $h($basePath) ?>/senden">
        <input type="hidden" name="station_id" value="<?= $h($station['id']) ?>">
        <table>
          <thead>
            <tr>
              <th></th>
              <th>Rufzeichen</th>
              <th>Datum / Zeit UTC</th>
              <th>Band</th>
              <th>Mode</th>
              <th>RST</th>
              <th>E-Mail</th>
              <th>Bestätigung</th>
              <th>Upload</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $row): ?>
            <tr>
              <td>
                <?php if (!empty($row['email'])): ?>
                <input type="checkbox" name="qso_id[]" value="<?= $h($row['qso']['id']) ?>">
                <?php endif; ?>
              </td>
              <td><?= $h($row['qso']['call'] ?? '') ?></td>
              <td><?= $h($row['fields']['date_utc']) ?> <?= $h($row['fields']['time_utc']) ?></td>
              <td><?= $h($row['fields']['band_mhz']) ?></td>
              <td><?= $h($row['fields']['mode']) ?></td>
              <td><?= $h($row['fields']['rst']) ?></td>
              <td>
                <?php if (!empty($row['email'])): ?>
                  <?= $h($row['email']) ?>
                  <div class="muted">Quelle: <?= $h($sources[$row['email_source']] ?? $row['email_source']) ?></div>
                <?php elseif (!empty($row['email_pending'])): ?>
                  <span class="missing">Adresssuche offen</span>
                <?php else: ?>
                  <span class="missing">keine E-Mail</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if (!empty($row['send']['confirmed_at'])): ?>bestätigt
                <?php elseif (!empty($row['send'])): ?>offen
                <?php else: ?>—<?php endif; ?>
              </td>
              <td>
                <?php if (!empty($row['send']['uploaded_at'])): ?>
                  <a href="<?= $h($basePath) ?>/uploads/<?= $h($row['send']['token']) ?>">Karte ansehen</a>
                <?php elseif (!empty($row['send'])): ?>noch kein Upload
                <?php else: ?>—<?php endif; ?>
              </td>
              <td><a href="<?= $h($basePath) ?>/vorschau/<?= $h($row['qso']['id']) ?>?station_id=<?= $h($station['id']) ?>">Vorschau</a></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <p style="margin-top:1rem">
          <button type="submit">Ausgewählte Karten senden</button>
        </p>
      </form>
      <?php else: ?>
      <p>Für diese Station gibt es keine offenen QSL-Karten.</p>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>

    <footer class="note">
      Wavelog wird nur über API v2 gelesen. Nach dem Versand und nach der Bestätigung setzt die App den Papier-QSL-Status.
      QRZ-, HamQTH- und SMTP-Zugänge liegen in der lokalen Konfiguration dieser App.
    </footer>
  </main>
</body>
</html>
