<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
$cards = is_array($cards ?? null) ? $cards : [];
$openCount = (int) ($open_count ?? 0);
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Erhaltene Karten · QSL-Mail</title>
  <link rel="stylesheet" href="<?= $h($assetBase) ?>/static/app.css">
</head>
<body>
  <header>
    <div class="header-bar">
      <div>
        <h1>QSL-Mail</h1>
        <p>Erhaltene QSL-Karten aus Bestätigungen herunterladen und abhaken</p>
      </div>
      <nav class="top-nav" aria-label="Hauptnavigation">
        <a href="<?= $h($basePath) ?>/<?= $h($stationQuery) ?>">Übersicht</a>
        <a href="<?= $h($basePath) ?>/erhaltene-karten<?= $h($stationQuery) ?>" class="active">Erhaltene Karten</a>
        <a href="<?= $h($basePath) ?>/vorlagen<?= $h($stationQuery) ?>">E-Mail-Vorlagen</a>
      </nav>
    </div>
  </header>
  <main>
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>

    <section class="panel">
      <h2>Erhaltene QSL-Karten</h2>
      <p class="muted">
        Hier erscheinen alle Kartenbilder, die Gegenstationen auf der Bestätigungsseite hochgeladen haben, zum Herunterladen und manuellen Einfügen in Wavelog.
      </p>
      <?php if ($cards !== []): ?>
      <p class="muted" id="received-summary">
        <?= count($cards) ?> erhaltene Karte(n) · <strong id="received-open-count"><?= $openCount ?></strong> noch nicht in Wavelog hochgeladen
      </p>
      <div class="table-wrap">
        <table id="received-cards-table">
          <thead>
            <tr>
              <th>Karte</th>
              <th>Rufzeichen</th>
              <th>Datum</th>
              <th>Download</th>
              <th>Wavelog</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($cards as $card): ?>
            <?php
              $token = (string) ($card['token'] ?? '');
              $isUploaded = !empty($card['wavelog_uploaded']);
              $firstName = (string) ($card['first_name'] ?? '');
              $lastName = (string) ($card['last_name'] ?? '');
              $viewUrl = $basePath . '/uploads/' . rawurlencode($token);
              $downloadUrl = $viewUrl . '?download=1';
              $downloadFilename = (string) ($card['download_filename'] ?? 'qsl.png');
            ?>
            <tr data-token="<?= $h($token) ?>" class="<?= $isUploaded ? 'is-uploaded' : '' ?>">
              <td>
                <?php if (!empty($card['file_exists'])): ?>
                <a href="<?= $h($viewUrl) ?>" target="_blank" rel="noopener">
                  <img class="received-thumb" src="<?= $h($viewUrl) ?>" alt="Erhaltene QSL-Karte von <?= $h($card['callsign'] ?? '') ?>">
                </a>
                <?php else: ?>
                <span class="missing">Datei fehlt</span>
                <?php endif; ?>
              </td>
              <td>
                <strong class="callsign"><?= $h($card['callsign'] ?? '') ?></strong>
                <?php if ($firstName !== '' || $lastName !== ''): ?>
                <div class="muted contact-name"><?= $h(trim($firstName . ' ' . $lastName)) ?></div>
                <?php endif; ?>
                <?php if (!empty($card['band_mhz']) || !empty($card['mode'])): ?>
                <div class="muted contact-name"><?= $h(trim(($card['band_mhz'] ?? '') . ' ' . ($card['mode'] ?? ''))) ?></div>
                <?php endif; ?>
              </td>
              <td class="nowrap">
                <?php if (!empty($card['qso_date'])): ?>
                <div>QSO: <?= $h($card['qso_date']) ?><?php if (!empty($card['qso_time'])): ?> <?= $h($card['qso_time']) ?> UTC<?php endif; ?></div>
                <?php endif; ?>
                <div class="muted">Erhalten: <?= $h($card['uploaded_date'] ?? '') ?></div>
              </td>
              <td>
                <?php if (!empty($card['file_exists'])): ?>
                <div class="received-actions">
                  <a class="button secondary" href="<?= $h($downloadUrl) ?>" download="<?= $h($downloadFilename) ?>">Herunterladen</a>
                  <a href="<?= $h($viewUrl) ?>" target="_blank" rel="noopener">Ansehen</a>
                </div>
                <?php else: ?>
                <span class="missing">nicht verfügbar</span>
                <?php endif; ?>
              </td>
              <td>
                <form method="post" action="<?= $h($basePath) ?>/erhaltene-karten/status" class="wavelog-upload-form">
                  <input type="hidden" name="token" value="<?= $h($token) ?>">
                  <?php if ($stationId > 0): ?>
                  <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
                  <?php endif; ?>
                  <label class="inline-check">
                    <input type="checkbox" class="wavelog-uploaded-checkbox" name="wavelog_uploaded" value="1"<?= $isUploaded ? ' checked' : '' ?>>
                    In Wavelog hochgeladen
                  </label>
                  <noscript><button type="submit" class="secondary">Speichern</button></noscript>
                  <div class="save-state muted" aria-live="polite"></div>
                </form>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <script>
      (() => {
        const table = document.getElementById('received-cards-table');
        if (!table) {
          return;
        }
        const openCountEl = document.getElementById('received-open-count');
        function updateSummary() {
          if (!openCountEl) {
            return;
          }
          const boxes = table.querySelectorAll('input[type="checkbox"].wavelog-uploaded-checkbox');
          let open = 0;
          boxes.forEach((box) => {
            if (!box.checked) {
              open++;
            }
          });
          openCountEl.textContent = String(open);
        }
        table.querySelectorAll('form.wavelog-upload-form').forEach((form) => {
          const box = form.querySelector('input[type="checkbox"].wavelog-uploaded-checkbox');
          const status = form.querySelector('.save-state');
          const row = form.closest('tr');
          if (!box) {
            return;
          }
          box.addEventListener('change', () => {
            if (!window.fetch) {
              form.submit();
              return;
            }
            const nextChecked = box.checked;
            const tokenInput = form.querySelector('input[name="token"]');
            const stationInput = form.querySelector('input[name="station_id"]');
            const body = new URLSearchParams();
            body.set('ajax', '1');
            body.set('token', tokenInput ? tokenInput.value : '');
            if (stationInput && stationInput.value) {
              body.set('station_id', stationInput.value);
            }
            if (nextChecked) {
              body.set('wavelog_uploaded', '1');
            }
            if (status) {
              status.textContent = 'Speichert…';
            }
            fetch(form.action, {
              method: 'POST',
              headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
              body: body.toString(),
            }).then((res) => {
              if (!res.ok) {
                throw new Error('HTTP ' + res.status);
              }
              if (row) {
                row.classList.toggle('is-uploaded', nextChecked);
              }
              updateSummary();
              if (status) {
                status.textContent = 'Gespeichert';
              }
            }).catch(() => {
              box.checked = !nextChecked;
              if (row) {
                row.classList.toggle('is-uploaded', box.checked);
              }
              updateSummary();
              if (status) {
                status.textContent = 'Speichern fehlgeschlagen';
              }
            });
          });
        });
      })();
      </script>
      <?php else: ?>
      <p class="muted">Bisher wurden bei Bestätigungen noch keine QSL-Karten hochgeladen.</p>
      <?php endif; ?>
    </section>
  </main>
</body>
</html>
