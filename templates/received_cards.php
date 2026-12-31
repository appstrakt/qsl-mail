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
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$currentPerPage = (int) ($per_page ?? 20);
$pageSizes = is_array($allowed_page_sizes ?? null) ? $allowed_page_sizes : [10, 20, 50, 100];
$curPage = (int) ($page ?? 1);
$curTotalPages = (int) ($total_pages ?? 1);
$curTotalItems = (int) ($total_items ?? count($cards));
$curPageStart = (int) ($page_start ?? ($curTotalItems > 0 ? 1 : 0));
$curPageEnd = (int) ($page_end ?? count($cards));
$langSwitchPath = '/erhaltene-karten';
$langSwitchQuery = $stationId > 0 ? ['station_id' => (string) $stationId] : [];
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
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h($tr('received.title')) ?></title>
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
          <p><?= $h($tr('received.subtitle')) ?></p>
        </div>
      </div>
<?php $navCurrent = 'received'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>

    <section class="panel card">
      <h2><?= $h($tr('received.heading')) ?></h2>
      <p class="muted">
        <?= $h($tr('received.intro')) ?>
      </p>
      <form method="get" action="<?= $h($basePath) ?>/erhaltene-karten" class="filter-bar">
        <?php if ($stationId > 0): ?>
        <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
        <?php endif; ?>
        <input type="hidden" name="filter_submitted" value="1">
        <label class="inline-check filter-toggle">
          <input type="checkbox" name="hide_wavelog_uploaded" value="1"<?= $hideUploaded ? ' checked' : '' ?> onchange="this.form.submit()">
          <?= $h($tr('received.hide')) ?> <?= qsl_help_tip('hide_uploaded') ?>
        </label>
        <label class="inline-select">
          <?= $h($tr('overview.per_page')) ?> <?= qsl_help_tip('per_page') ?>
          <select name="per_page" onchange="this.form.submit()">
            <?php foreach ($pageSizes as $size): ?>
            <option value="<?= (int) $size ?>"<?= $currentPerPage === (int) $size ? ' selected' : '' ?>><?= (int) $size ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <noscript><button type="submit" class="secondary"><?= $h($tr('overview.apply_filter')) ?></button></noscript>
        <?php if ($hideUploaded): ?>
          <span class="filter-badge">
            <?= $h($tr('received.hidden', $hiddenUploadedCount)) ?>
          </span>
        <?php endif; ?>
      </form>

      <?php if ($totalCardsCount > 0): ?>
      <p class="muted" id="received-summary">
        <?= $h($tr('received.summary', $totalCardsCount)) ?><strong id="received-open-count"><?= $openCount ?></strong><?= $h($tr('received.open')) ?>
      </p>
      <?php endif; ?>

      <?php if ($cards !== []): ?>
      <form method="post" action="<?= $h($basePath) ?>/erhaltene-karten/aktion" id="received-cards-form" data-status-url="<?= $h($basePath) ?>/erhaltene-karten/status" data-saving="<?= $h($tr('overview.saving')) ?>" data-saved="<?= $h($tr('overview.saved')) ?>" data-save-failed="<?= $h($tr('overview.save_failed')) ?>" data-bulk-download="<?= $h($tr('received.bulk_download')) ?>" data-bulk-mark="<?= $h($tr('received.bulk_mark')) ?>">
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
                  <input type="checkbox" id="received-select-all" aria-label="<?= $h($tr('received.select_all')) ?>">
                </th>
                <th><?= $h($tr('received.col_card')) ?></th>
                <th><?= $h($tr('users.callsign')) ?></th>
                <th><?= $h($tr('received.col_date')) ?></th>
                <th><?= $h($tr('received.col_download')) ?></th>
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
                  <input type="checkbox" class="received-select-checkbox" name="token[]" value="<?= $h($token) ?>" aria-label="<?= $h($tr('received.select', (string) ($card['callsign'] ?? ''))) ?>">
                </td>
                <td>
                  <?php if (!empty($card['file_exists'])): ?>
                  <a href="<?= $h($viewUrl) ?>" target="_blank" rel="noopener">
                    <img class="received-thumb" src="<?= $h($viewUrl) ?>" alt="<?= $h($tr('received.alt', (string) ($card['callsign'] ?? ''))) ?>">
                  </a>
                  <?php else: ?>
                  <span class="missing"><?= $h($tr('received.missing_file')) ?></span>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="callsign-line"><?= qsl_callsign_open((string) ($card['callsign'] ?? ''), (int) ($card['qso_id'] ?? 0), (int) ($card['station_id'] ?? $stationId), (string) $token) ?><?= qsl_origin_flag($card['qso'] ?? [], $assetBase) ?></span>
                  <?php if (!empty($card['email'])): ?>
                  <div class="email-lock-line muted"><?= $h($card['email']) ?><?= qsl_email_lock(!empty($card['email_locked']), (int) ($card['qso_id'] ?? 0), (int) ($card['station_id'] ?? $stationId), (string) $token) ?></div>
                  <?php endif; ?>
                  <?php if ($firstName !== '' || $lastName !== ''): ?>
                  <div class="muted contact-name"><?= $h(trim($firstName . ' ' . $lastName)) ?></div>
                  <?php endif; ?>
                  <?php if (!empty($card['band_mhz']) || !empty($card['mode'])): ?>
                  <div class="muted contact-name"><?= $h(trim(($card['band_mhz'] ?? '') . ' ' . ($card['mode'] ?? ''))) ?></div>
                  <?php endif; ?>
                </td>
                <td class="nowrap">
                  <?php if (!empty($card['qso_date'])): ?>
                  <div><?= $h($tr('received.qso')) ?><?= $h($card['qso_date']) ?><?php if (!empty($card['qso_time'])): ?> <?= $h($card['qso_time']) ?> UTC<?php endif; ?></div>
                  <?php endif; ?>
                  <div class="muted"><?= $h($tr('received.got', (string) ($card['uploaded_date'] ?? ''))) ?></div>
                </td>
                <td>
                  <?php if (!empty($card['file_exists'])): ?>
                  <div class="received-actions">
                    <a class="button secondary" href="<?= $h($downloadUrl) ?>" download="<?= $h($downloadFilename) ?>"><?= $h($tr('received.download')) ?></a>
                    <a href="<?= $h($viewUrl) ?>" target="_blank" rel="noopener"><?= $h($tr('received.view')) ?></a>
                  </div>
                  <?php else: ?>
                  <span class="missing"><?= $h($tr('received.unavailable')) ?></span>
                  <?php endif; ?>
                </td>
                <td>
                  <label class="inline-check">
                    <input type="checkbox" class="wavelog-uploaded-checkbox" data-token="<?= $h($token) ?>" name="wavelog_uploaded_single[<?= $h($token) ?>]" value="1"<?= $isUploaded ? ' checked' : '' ?>>
                    <?= $h($tr('received.uploaded')) ?> <?= qsl_help_tip('wavelog_uploaded') ?>
                  </label>
                  <div class="save-state muted" aria-live="polite"></div>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <nav class="pagination-bar" aria-label="<?= $h($tr('overview.pagination')) ?>">
          <span class="muted">
            <?= $h($tr('overview.page_range', $curPageStart, $curPageEnd, $curTotalItems, $curPage, $curTotalPages)) ?>
          </span>
          <?php if ($curTotalPages > 1): ?>
          <div class="pagination-actions">
            <?php if ($curPage > 1): ?>
            <a class="button secondary" href="<?= $h($pageUrl($curPage - 1)) ?>"><?= $h($tr('overview.prev', $currentPerPage)) ?></a>
            <?php else: ?>
            <span class="button secondary is-disabled" aria-disabled="true"><?= $h($tr('overview.prev', $currentPerPage)) ?></span>
            <?php endif; ?>
            <?php if ($curPage < $curTotalPages): ?>
            <a class="button secondary" href="<?= $h($pageUrl($curPage + 1)) ?>"><?= $h($tr('overview.next', $currentPerPage)) ?></a>
            <?php else: ?>
            <span class="button secondary is-disabled" aria-disabled="true"><?= $h($tr('overview.next', $currentPerPage)) ?></span>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </nav>
        <div class="send-bar">
          <div class="row actions">
            <button type="submit" name="action" value="download" id="bulk-download-button" disabled><?= $h($tr('received.bulk_download', 0)) ?></button>
            <button type="submit" name="action" value="mark_uploaded" id="bulk-mark-uploaded-button" class="secondary" disabled><?= $h($tr('received.bulk_mark', 0)) ?></button>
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
        const savingText = form.dataset.saving || '';
        const savedText = form.dataset.saved || '';
        const saveFailedText = form.dataset.saveFailed || '';
        const bulkDownload = form.dataset.bulkDownload || '';
        const bulkMark = form.dataset.bulkMark || '';
        const stationInput = form.querySelector('input[name="station_id"]');
        const selectAll = document.getElementById('received-select-all');
        const downloadBtn = document.getElementById('bulk-download-button');
        const markBtn = document.getElementById('bulk-mark-uploaded-button');
        const openCountEl = document.getElementById('received-open-count');
        let openCount = openCountEl ? parseInt(openCountEl.textContent || '0', 10) : 0;
        if (Number.isNaN(openCount)) {
          openCount = 0;
        }

        function fillCount(pattern, count) {
          return pattern.replace('%d', String(count));
        }

        function updateBulkButtons() {
          const boxes = Array.from(form.querySelectorAll('input[type="checkbox"].received-select-checkbox'));
          const checkedCount = boxes.filter((b) => b.checked).length;
          if (downloadBtn) {
            downloadBtn.textContent = fillCount(bulkDownload, checkedCount);
            downloadBtn.disabled = checkedCount === 0;
          }
          if (markBtn) {
            markBtn.textContent = fillCount(bulkMark, checkedCount);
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
              status.textContent = savingText;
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
                status.textContent = savedText;
              }
            }).catch(() => {
              box.checked = !nextChecked;
              if (row) {
                row.classList.toggle('is-uploaded', box.checked);
              }
              if (status) {
                status.textContent = saveFailedText;
              }
            });
          });
        });
      })();
      </script>
      <?php elseif ($hideUploaded && $hiddenUploadedCount > 0): ?>
      <p class="muted"><?= $h($tr('received.all_hidden', $hiddenUploadedCount)) ?></p>
      <?php else: ?>
      <p class="muted"><?= $h($tr('received.none')) ?></p>
      <?php endif; ?>
    </section>
    <?php qsl_page_help('received'); ?>
  </main>
<?php require __DIR__ . '/_callsign_popup.php'; ?>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
