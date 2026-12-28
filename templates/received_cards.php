<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
$cards = is_array($cards ?? null) ? $cards : [];
$totalCardsCount = (int) ($total_cards_count ?? count($cards));
$openCount = (int) ($open_count ?? 0);
$hideUploaded = !empty($hide_wavelog_uploaded);
$hiddenUploadedCount = (int) ($hidden_uploaded_count ?? 0);
require __DIR__ . '/_help.php';
$currentPerPage = (int) ($per_page ?? 20);
$pageSizes = is_array($allowed_page_sizes ?? null) ? $allowed_page_sizes : [10, 20, 50, 100];
$curPage = (int) ($page ?? 1);
$curTotalPages = (int) ($total_pages ?? 1);
$curTotalItems = (int) ($total_items ?? count($cards));
$curPageStart = (int) ($page_start ?? ($curTotalItems > 0 ? 1 : 0));
$curPageEnd = (int) ($page_end ?? count($cards));
$pageUrl = static function (int $targetPage) use ($basePath, $stationId): string {
    $params = [];
    if ($stationId > 0) {
        $params['station_id'] = (string) $stationId;
    }
    $params['page'] = (string) $targetPage;
    return $basePath . '/erhaltene-karten?' . http_build_query($params);
};
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Erhaltene Karten · QSL-Mail</title>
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
          <p>Erhaltene QSL-Karten aus Bestätigungen herunterladen und abhaken</p>
        </div>
      </div>
<?php $navCurrent = 'received'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
    <?php qsl_page_help('received'); ?>

    <section class="panel card">
      <h2>Erhaltene QSL-Karten</h2>
      <p class="muted">
        Hier erscheinen alle Kartenbilder, die Gegenstationen auf der Bestätigungsseite hochgeladen haben, zum Herunterladen und manuellen Einfügen in Wavelog.
      </p>
      <form method="get" action="<?= $h($basePath) ?>/erhaltene-karten" class="filter-bar">
        <?php if ($stationId > 0): ?>
        <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
        <?php endif; ?>
        <input type="hidden" name="filter_submitted" value="1">
        <label class="inline-check filter-toggle">
          <input type="checkbox" name="hide_wavelog_uploaded" value="1"<?= $hideUploaded ? ' checked' : '' ?> onchange="this.form.submit()">
          Bereits in Wavelog hochgeladene Karten ausblenden <?= qsl_help_tip('hide_uploaded') ?>
        </label>
        <label class="inline-select">
          Zeilen pro Seite <?= qsl_help_tip('per_page') ?>
          <select name="per_page" onchange="this.form.submit()">
            <?php foreach ($pageSizes as $size): ?>
            <option value="<?= (int) $size ?>"<?= $currentPerPage === (int) $size ? ' selected' : '' ?>><?= (int) $size ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <noscript><button type="submit" class="secondary">Filter anwenden</button></noscript>
        <?php if ($hideUploaded): ?>
          <span class="filter-badge">
            <?= $hiddenUploadedCount ?> bereits in Wavelog hochgeladen ausgeblendet
          </span>
        <?php endif; ?>
      </form>

      <?php if ($totalCardsCount > 0): ?>
      <p class="muted" id="received-summary">
        <?= $totalCardsCount ?> erhaltene Karte(n) gesamt · <strong id="received-open-count"><?= $openCount ?></strong> noch nicht in Wavelog hochgeladen
      </p>
      <?php endif; ?>

      <?php if ($cards !== []): ?>
      <form method="post" action="<?= $h($basePath) ?>/erhaltene-karten/aktion" id="received-cards-form" data-status-url="<?= $h($basePath) ?>/erhaltene-karten/status">
        <?= $csrfField ?? '' ?>
        <?php if ($stationId > 0): ?>
        <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
        <?php endif; ?>
        <input type="hidden" name="page" value="<?= $curPage ?>">
        <div class="table-wrap">
          <table id="received-cards-table">
            <thead>
              <tr>
                <th>
                  <input type="checkbox" id="received-select-all" aria-label="Alle Karten auf dieser Seite auswählen">
                </th>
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
                  <input type="checkbox" class="received-select-checkbox" name="token[]" value="<?= $h($token) ?>" aria-label="<?= $h($card['callsign'] ?? '') ?> auswählen">
                </td>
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
                  <span class="callsign-line"><strong class="callsign"><?= $h($card['callsign'] ?? '') ?></strong><?= qsl_origin_flag($card['qso'] ?? [], $assetBase) ?></span>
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
                  <label class="inline-check">
                    <input type="checkbox" class="wavelog-uploaded-checkbox" data-token="<?= $h($token) ?>" name="wavelog_uploaded_single[<?= $h($token) ?>]" value="1"<?= $isUploaded ? ' checked' : '' ?>>
                    In Wavelog hochgeladen <?= qsl_help_tip('wavelog_uploaded') ?>
                  </label>
                  <div class="save-state muted" aria-live="polite"></div>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <nav class="pagination-bar" aria-label="Seitennavigation">
          <span class="muted">
            Zeile <?= $curPageStart ?>–<?= $curPageEnd ?> von <?= $curTotalItems ?> (Seite <?= $curPage ?> von <?= $curTotalPages ?>)
          </span>
          <?php if ($curTotalPages > 1): ?>
          <div class="pagination-actions">
            <?php if ($curPage > 1): ?>
            <a class="button secondary" href="<?= $h($pageUrl($curPage - 1)) ?>">← Vorherige <?= $currentPerPage ?></a>
            <?php else: ?>
            <span class="button secondary is-disabled" aria-disabled="true">← Vorherige <?= $currentPerPage ?></span>
            <?php endif; ?>
            <?php if ($curPage < $curTotalPages): ?>
            <a class="button secondary" href="<?= $h($pageUrl($curPage + 1)) ?>">Nächste <?= $currentPerPage ?> →</a>
            <?php else: ?>
            <span class="button secondary is-disabled" aria-disabled="true">Nächste <?= $currentPerPage ?> →</span>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </nav>
        <div class="send-bar">
          <div class="row actions">
            <button type="submit" name="action" value="download" id="bulk-download-button" disabled>Ausgewählte herunterladen (0)</button>
            <button type="submit" name="action" value="mark_uploaded" id="bulk-mark-uploaded-button" class="secondary" disabled>Als in Wavelog hochgeladen markieren (0)</button>
          </div>
        </div>
      </form>
      <script>
      (() => {
        const form = document.getElementById('received-cards-form');
        const table = document.getElementById('received-cards-table');
        if (!form || !table) {
          return;
        }
        const statusUrl = form.dataset.statusUrl || '/erhaltene-karten/status';
        const stationInput = form.querySelector('input[name="station_id"]');
        const selectAll = document.getElementById('received-select-all');
        const downloadBtn = document.getElementById('bulk-download-button');
        const markBtn = document.getElementById('bulk-mark-uploaded-button');
        const openCountEl = document.getElementById('received-open-count');
        let openCount = openCountEl ? parseInt(openCountEl.textContent || '0', 10) : 0;
        if (Number.isNaN(openCount)) {
          openCount = 0;
        }

        function updateBulkButtons() {
          const boxes = Array.from(form.querySelectorAll('input[type="checkbox"].received-select-checkbox'));
          const checkedCount = boxes.filter((b) => b.checked).length;
          if (downloadBtn) {
            downloadBtn.textContent = 'Ausgewählte herunterladen (' + checkedCount + ')';
            downloadBtn.disabled = checkedCount === 0;
          }
          if (markBtn) {
            markBtn.textContent = 'Als in Wavelog hochgeladen markieren (' + checkedCount + ')';
            markBtn.disabled = checkedCount === 0;
          }
          if (selectAll) {
            selectAll.checked = boxes.length > 0 && checkedCount === boxes.length;
            selectAll.indeterminate = checkedCount > 0 && checkedCount < boxes.length;
          }
        }

        if (selectAll) {
          selectAll.addEventListener('change', () => {
            const targetState = selectAll.checked;
            form.querySelectorAll('input[type="checkbox"].received-select-checkbox').forEach((box) => {
              box.checked = targetState;
            });
            updateBulkButtons();
          });
        }

        form.addEventListener('change', (event) => {
          const target = event.target;
          if (target && target.matches && target.matches('input[type="checkbox"].received-select-checkbox')) {
            updateBulkButtons();
          }
        });
        form.addEventListener('reset', () => {
          setTimeout(updateBulkButtons, 0);
        });
        window.addEventListener('pageshow', updateBulkButtons);
        updateBulkButtons();

        table.querySelectorAll('input[type="checkbox"].wavelog-uploaded-checkbox').forEach((box) => {
          const row = box.closest('tr');
          const cell = box.closest('td');
          const status = cell ? cell.querySelector('.save-state') : null;
          box.addEventListener('change', () => {
            if (!window.fetch) {
              return;
            }
            const nextChecked = box.checked;
            const token = box.dataset.token || '';
            const body = new URLSearchParams();
            const csrf = form.querySelector('input[name="csrf_token"]');
            if (csrf) {
              body.set('csrf_token', csrf.value);
            }
            body.set('ajax', '1');
            body.set('token', token);
            if (stationInput && stationInput.value) {
              body.set('station_id', stationInput.value);
            }
            if (nextChecked) {
              body.set('wavelog_uploaded', '1');
            }
            if (status) {
              status.textContent = 'Speichert…';
            }
            fetch(statusUrl, {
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
              openCount = Math.max(0, openCount + (nextChecked ? -1 : 1));
              if (openCountEl) {
                openCountEl.textContent = String(openCount);
              }
              if (status) {
                status.textContent = 'Gespeichert';
              }
            }).catch(() => {
              box.checked = !nextChecked;
              if (row) {
                row.classList.toggle('is-uploaded', box.checked);
              }
              if (status) {
                status.textContent = 'Speichern fehlgeschlagen';
              }
            });
          });
        });
      })();
      </script>
      <?php elseif ($hideUploaded && $hiddenUploadedCount > 0): ?>
      <p class="muted">Alle erhaltenen QSL-Karten sind bereits als in Wavelog hochgeladen markiert und durch den Filter ausgeblendet (<?= $hiddenUploadedCount ?> ausgeblendet).</p>
      <?php else: ?>
      <p class="muted">Bisher wurden bei Bestätigungen noch keine QSL-Karten hochgeladen.</p>
      <?php endif; ?>
    </section>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
