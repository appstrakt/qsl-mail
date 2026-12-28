<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$sources = ['qso' => 'QSO', 'qrz' => 'QRZ', 'hamqth' => 'HamQTH'];
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$navStationQuery = !empty($station['id']) ? '?station_id=' . (int) $station['id'] : '';
require __DIR__ . '/_help.php';
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>QSL-Mail</title>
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
          <p>Papierkarten aus Wavelog per E-Mail versenden</p>
        </div>
      </div>
<?php $navCurrent = 'overview'; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
    <?php qsl_page_help('overview'); ?>

    <?php if (!empty($stations)): ?>
    <section class="panel card">
      <form method="get" action="<?= $h($basePath) ?>/" class="row">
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

    <?php if (!empty($station)): ?>
    <section class="panel card">
      <h2>QSO-Übersicht</h2>
      <p class="muted">
        <?= !empty($hide_paper_sent)
            ? 'Ausgeblendet werden Verbindungen, deren Papier-QSL in Wavelog als gesendet oder ignoriert markiert ist.'
            : 'Angezeigt werden auch Verbindungen, die in Wavelog als gesendete Papier-QSL markiert sind (inkl. per E-Mail versendeter Karten).' ?>
      </p>
      <form method="get" action="<?= $h($basePath) ?>/" class="filter-bar">
        <input type="hidden" name="station_id" value="<?= $h($station['id']) ?>">
        <input type="hidden" name="filter_submitted" value="1">
        <label class="inline-check filter-toggle">
          <input type="checkbox" name="hide_paper_sent" value="1"<?= !empty($hide_paper_sent) ? ' checked' : '' ?> onchange="this.form.submit()">
          Als gesendet markierte Papier-QSLs ausblenden <?= qsl_help_tip('hide_paper_sent') ?>
        </label>
        <label class="inline-check filter-toggle">
          <input type="checkbox" name="hide_electronic" value="1"<?= !empty($hide_electronic) ? ' checked' : '' ?> onchange="this.form.submit()">
          Bereits elektronisch bestätigte QSOs ausblenden (LoTW, eQSL, Club Log, QRZ) <?= qsl_help_tip('hide_electronic') ?>
        </label>
        <?php
          $currentPerPage = (int) ($per_page ?? 20);
          $pageSizes = is_array($allowed_page_sizes ?? null) ? $allowed_page_sizes : [10, 20, 50, 100];
        ?>
        <label class="inline-select">
          Zeilen pro Seite <?= qsl_help_tip('per_page') ?>
          <select name="per_page" onchange="this.form.submit()">
            <?php foreach ($pageSizes as $size): ?>
            <option value="<?= (int) $size ?>"<?= $currentPerPage === (int) $size ? ' selected' : '' ?>><?= (int) $size ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <noscript><button type="submit" class="secondary">Filter anwenden</button></noscript>
        <?php if (!empty($hide_paper_sent)): ?>
          <span class="filter-badge">
            <?= (int) ($hidden_paper_sent_count ?? 0) ?> als gesendet markiert ausgeblendet
          </span>
        <?php endif; ?>
        <?php if (!empty($hide_electronic)): ?>
          <span class="filter-badge">
            <?= (int) ($hidden_electronic_count ?? 0) ?> elektronisch bestätigt ausgeblendet
          </span>
        <?php endif; ?>
      </form>
      <?php if (!empty($rows)): ?>
      <form method="post" action="<?= $h($basePath) ?>/senden" id="qso-form" data-save-url="<?= $h($basePath) ?>/kartenfelder">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="station_id" value="<?= $h($station['id']) ?>">
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th></th>
                <th>Rufzeichen</th>
                <th>Datum / Zeit UTC</th>
                <th>Band</th>
                <th>Mode</th>
                <th>RST</th>
                <th>PSE / TNX QSL <?= qsl_help_tip('pse_tnx') ?></th>
                <th>Kommentar <?= qsl_help_tip('comment') ?></th>
                <th>E-Mail</th>
                <th>Bestätigung</th>
                <th>Upload</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($rows as $row): ?>
              <?php $qsoId = (int) ($row['qso']['id'] ?? 0); ?>
              <tr data-qso-id="<?= $h($qsoId) ?>">
                <td>
                  <?php if (!empty($row['email'])): ?>
                  <input type="checkbox" name="qso_id[]" value="<?= $h($qsoId) ?>" aria-label="<?= $h($row['qso']['call'] ?? '') ?> zum Versand auswählen">
                  <?php endif; ?>
                </td>
                <?php
                $firstName = (string) ($row['fields']['first_name'] ?? '');
                $lastName = (string) ($row['fields']['last_name'] ?? '');
                $fullName = (string) ($row['fields']['full_name'] ?? '');
                ?>
                <td>
                  <span class="callsign-line"><strong class="callsign"><?= $h($row['qso']['call'] ?? '') ?></strong><?= qsl_origin_flag($row['qso'] ?? [], $assetBase) ?></span>
                  <?php if ($firstName !== '' || $lastName !== ''): ?>
                  <div class="muted contact-name">
                    <?php if ($firstName !== ''): ?><span class="first-name"><?= $h($firstName) ?></span><?php endif; ?>
                    <?php if ($firstName !== '' && $lastName !== ''): ?> <?php endif; ?>
                    <?php if ($lastName !== ''): ?><span class="last-name"><?= $h($lastName) ?></span><?php endif; ?>
                  </div>
                  <?php elseif ($fullName !== ''): ?>
                  <div class="muted contact-name"><?= $h($fullName) ?></div>
                  <?php endif; ?>
                </td>
                <td class="nowrap"><?= $h($row['fields']['date_utc']) ?> <?= $h($row['fields']['time_utc']) ?></td>
                <td><?= $h($row['fields']['band_mhz']) ?></td>
                <td><?= $h($row['fields']['mode']) ?></td>
                <td><?= $h($row['fields']['rst']) ?></td>
                <td>
                  <input type="hidden" name="card_present[<?= $h($qsoId) ?>]" value="1">
                  <div class="card-checks">
                    <label class="inline-check">
                      <input type="checkbox" class="card-option-input" name="pse_qsl[<?= $h($qsoId) ?>]" value="1"<?= !empty($row['fields']['pse_qsl']) ? ' checked' : '' ?>>
                      PSE QSL
                    </label>
                    <label class="inline-check">
                      <input type="checkbox" class="card-option-input" name="tnx_qsl[<?= $h($qsoId) ?>]" value="1"<?= !empty($row['fields']['tnx_qsl']) ? ' checked' : '' ?>>
                      TNX QSL
                    </label>
                  </div>
                </td>
                <td>
                  <input type="text" class="card-comment card-option-input" name="comment[<?= $h($qsoId) ?>]" value="<?= $h($row['fields']['comment'] ?? '') ?>" placeholder="Kommentar neben TNX QSL" maxlength="120" aria-label="Kommentar für <?= $h($row['qso']['call'] ?? '') ?>">
                  <div class="save-state muted" aria-live="polite"></div>
                </td>
                <td>
                  <?php if (!empty($row['email'])): ?>
                    <?= $h($row['email']) ?>
                    <div class="muted">Quelle: <?= $h($sources[$row['email_source']] ?? $row['email_source']) ?></div>
                  <?php elseif (!empty($row['email_pending'])): ?>
                    <span class="missing">Adresse wird gesucht</span>
                  <?php else: ?>
                    <span class="missing">keine E-Mail</span>
                  <?php endif; ?>
                </td>
                <?php
                $send = is_array($row['send'] ?? null) ? $row['send'] : null;
                $sendStatus = $send !== null
                    ? (string) ($send['status'] ?? (!empty($send['confirmed_at']) ? \QslMail\Store::STATUS_CONFIRMED : \QslMail\Store::STATUS_SENT))
                    : '';
                $sendFailed = $send !== null && ($sendStatus === \QslMail\Store::STATUS_FAILED || $sendStatus === \QslMail\Store::STATUS_PENDING);
                $sendConfirmed = $send !== null && !$sendFailed && (!empty($send['confirmed_at']) || $sendStatus === \QslMail\Store::STATUS_CONFIRMED);
                $sendOpen = $send !== null && !$sendFailed && !$sendConfirmed;
                ?>
                <td>
                  <?php if ($sendConfirmed): ?>bestätigt
                  <?php elseif ($sendOpen): ?>offen
                  <?php elseif ($sendFailed): ?>
                    <span class="missing">Fehler</span>
                    <?php if (!empty($send['error_message'])): ?>
                    <div class="muted send-error"><?= $h($send['error_message']) ?></div>
                    <?php endif; ?>
                  <?php else: ?>—<?php endif; ?>
                </td>
                <td>
                  <?php if (!empty($send['uploaded_at']) && !$sendFailed): ?>
                    <a href="<?= $h($basePath) ?>/uploads/<?= $h($send['token']) ?>">Karte ansehen</a>
                  <?php elseif ($sendOpen || $sendConfirmed): ?>noch kein Upload
                  <?php else: ?>—<?php endif; ?>
                </td>
                <td><a class="preview-link" href="<?= $h($basePath) ?>/vorschau/<?= $h($qsoId) ?>?station_id=<?= $h($station['id']) ?><?= isset($preselected_design) && $preselected_design !== null ? '&amp;design=' . $h(rawurlencode((string) $preselected_design)) : '' ?>" data-base-href="<?= $h($basePath) ?>/vorschau/<?= $h($qsoId) ?>?station_id=<?= $h($station['id']) ?>">Vorschau</a></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php
          $curPage = (int) ($page ?? 1);
          $curTotalPages = (int) ($total_pages ?? 1);
          $curTotalItems = (int) ($total_items ?? count($rows));
          $curPageStart = (int) ($page_start ?? ($curTotalItems > 0 ? 1 : 0));
          $curPageEnd = (int) ($page_end ?? count($rows));
          $prevPageUrl = $basePath . '/?' . http_build_query(['station_id' => (int) $station['id'], 'page' => max(1, $curPage - 1)]);
          $nextPageUrl = $basePath . '/?' . http_build_query(['station_id' => (int) $station['id'], 'page' => min($curTotalPages, $curPage + 1)]);
        ?>
        <nav class="pagination-bar" aria-label="Seitennavigation">
          <span class="muted">
            Zeile <?= $curPageStart ?>–<?= $curPageEnd ?> von <?= $curTotalItems ?> (Seite <?= $curPage ?> von <?= $curTotalPages ?>)
          </span>
          <?php if ($curTotalPages > 1): ?>
          <div class="pagination-actions">
            <?php if ($curPage > 1): ?>
            <a class="button secondary" href="<?= $h($prevPageUrl) ?>">← Vorherige <?= $currentPerPage ?></a>
            <?php else: ?>
            <span class="button secondary is-disabled" aria-disabled="true">← Vorherige <?= $currentPerPage ?></span>
            <?php endif; ?>
            <?php if ($curPage < $curTotalPages): ?>
            <a class="button secondary" href="<?= $h($nextPageUrl) ?>">Nächste <?= $currentPerPage ?> →</a>
            <?php else: ?>
            <span class="button secondary is-disabled" aria-disabled="true">Nächste <?= $currentPerPage ?> →</span>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </nav>
        <?php
          $designChoices = is_array($design_choices ?? null) ? $design_choices : [];
          $preselectedDesign = isset($preselected_design) ? (string) $preselected_design : '';
          $preselectedChoice = null;
          foreach ($designChoices as $choice) {
              if ((string) $choice['key'] === $preselectedDesign) {
                  $preselectedChoice = $choice;
              }
          }
          $designGroups = ['own' => 'Eigene Designs', 'blank' => 'Blanko-Karten', 'standard' => 'Standard'];
        ?>
        <fieldset class="design-choice" id="send-design-choice">
          <legend>Kartendesign für diesen Versandlauf <?= qsl_help_tip('design') ?></legend>
          <div class="design-choice-body">
            <img class="preview design-thumb card-a6" id="send-design-thumb" src="<?= $h($preselectedChoice['image_url'] ?? '') ?>" alt="Gewähltes Kartendesign"<?= $preselectedChoice === null ? ' hidden' : '' ?>>
            <div class="design-choice-fields">
              <label class="template-select-label">Design
                <select name="design" id="send-design" required>
                  <option value=""<?= $preselectedChoice === null ? ' selected' : '' ?>>— Design wählen —</option>
                  <?php foreach ($designGroups as $groupKind => $groupLabel): ?>
                  <?php $groupItems = array_filter($designChoices, static fn(array $choice): bool => $choice['kind'] === $groupKind); ?>
                  <?php if ($groupItems !== []): ?>
                  <optgroup label="<?= $h($groupLabel) ?>">
                    <?php foreach ($groupItems as $choice): ?>
                    <option value="<?= $h($choice['key']) ?>" data-image-url="<?= $h($choice['image_url']) ?>" data-name="<?= $h($choice['name']) ?>"<?= $preselectedChoice !== null && $choice['key'] === $preselectedChoice['key'] ? ' selected' : '' ?>><?= $h($choice['name']) ?></option>
                    <?php endforeach; ?>
                  </optgroup>
                  <?php endif; ?>
                  <?php endforeach; ?>
                </select>
              </label>
              <label class="inline-check design-confirm">
                <input type="checkbox" name="design_confirmed" value="1" id="send-design-confirmed" required>
                <span id="send-design-confirm-text"><?= $preselectedChoice !== null
                    ? 'Design „' . $h($preselectedChoice['name']) . '“ für alle Karten dieses Versands verwenden'
                    : 'Erst ein Design wählen, dann für alle Karten dieses Versands bestätigen' ?></span>
                <?= qsl_help_tip('design_confirm') ?>
              </label>
              <p class="muted design-choice-hint"><?= $preselectedChoice !== null
                  ? 'Vorausgewählt ist das zuletzt genutzte Design. Ohne Bestätigung wird nichts versendet.'
                  : 'Ohne gewähltes und bestätigtes Design wird nichts versendet.' ?>
                <a href="<?= $h($basePath) ?>/kartendesign?station_id=<?= $h($station['id']) ?>">Designs verwalten</a></p>
            </div>
          </div>
        </fieldset>
        <div class="send-bar">
          <?php $mailTemplates = is_array($mail_templates ?? null) ? $mail_templates : []; ?>
          <?php $selectedTemplateId = (int) ($selected_template_id ?? 0); ?>
          <?php if ($mailTemplates !== []): ?>
          <label class="template-select-label">E-Mail-Vorlage für diesen Versand <?= qsl_help_tip('mail_template') ?>
            <select name="template_id" id="send-template-id">
              <?php foreach ($mailTemplates as $tpl): ?>
              <option value="<?= $h($tpl['id']) ?>"<?= (int) $tpl['id'] === $selectedTemplateId ? ' selected' : '' ?>>
                <?= $h($tpl['name']) ?><?= !empty($tpl['is_default']) ? ' (Standard)' : '' ?>
              </option>
              <?php endforeach; ?>
            </select>
          </label>
          <?php endif; ?>
          <div class="row actions">
            <button type="submit" id="send-selected-button" disabled>Ausgewählte Karten senden (0)</button>
            <button type="submit" class="secondary" formaction="<?= $h($basePath) ?>/kartenfelder" formnovalidate>Kartenfelder speichern</button>
            <a class="button secondary" href="<?= $h($basePath) ?>/vorlagen<?= !empty($station['id']) ? '?station_id=' . $h($station['id']) : '' ?>">Vorlagen bearbeiten</a>
          </div>
        </div>
      </form>
      <script>
      (() => {
        const form = document.getElementById('qso-form');
        if (!form) {
          return;
        }
        const sendButton = document.getElementById('send-selected-button');
        const designSelect = document.getElementById('send-design');
        const designConfirmed = document.getElementById('send-design-confirmed');
        const designThumb = document.getElementById('send-design-thumb');
        const designConfirmText = document.getElementById('send-design-confirm-text');
        function chosenDesign() {
          return designSelect && designSelect.value !== '' ? designSelect.options[designSelect.selectedIndex] : null;
        }
        function updateSendButton() {
          if (!sendButton) {
            return;
          }
          const count = form.querySelectorAll('input[type="checkbox"][name="qso_id[]"]:checked').length;
          const designReady = chosenDesign() !== null && designConfirmed && designConfirmed.checked;
          sendButton.textContent = 'Ausgewählte Karten senden (' + count + ')';
          sendButton.disabled = count === 0 || !designReady;
        }
        function updateDesign() {
          const option = chosenDesign();
          if (designConfirmed) {
            designConfirmed.checked = false;
          }
          if (designThumb) {
            designThumb.hidden = option === null;
            if (option !== null) {
              designThumb.src = option.dataset.imageUrl || '';
            }
          }
          if (designConfirmText) {
            designConfirmText.textContent = option !== null
              ? 'Design „' + (option.dataset.name || option.textContent.trim()) + '“ für alle Karten dieses Versands verwenden'
              : 'Erst ein Design wählen, dann für alle Karten dieses Versands bestätigen';
          }
          form.querySelectorAll('a.preview-link[data-base-href]').forEach((link) => {
            link.href = link.dataset.baseHref + (option !== null ? '&design=' + encodeURIComponent(option.value) : '');
          });
          updateSendButton();
        }
        if (designSelect) {
          designSelect.addEventListener('change', updateDesign);
        }
        form.addEventListener('change', (event) => {
          const target = event.target;
          if (target && target.matches && target.matches('input[type="checkbox"][name="qso_id[]"], #send-design-confirmed')) {
            updateSendButton();
          }
        });
        form.addEventListener('reset', () => {
          setTimeout(updateSendButton, 0);
        });
        window.addEventListener('pageshow', updateSendButton);
        updateSendButton();

        if (!window.fetch) {
          return;
        }
        const saveUrl = form.dataset.saveUrl || '/kartenfelder';
        const stationInput = form.querySelector('input[name="station_id"]');
        const stationId = stationInput ? stationInput.value : '';
        const timers = new Map();
        const inFlight = new Map();
        const dirty = new Set();

        function saveRow(row) {
          const qsoId = row.dataset.qsoId;
          if (!qsoId) {
            return Promise.resolve();
          }
          const existingTimer = timers.get(qsoId);
          if (existingTimer) {
            clearTimeout(existingTimer);
            timers.delete(qsoId);
          }
          dirty.delete(qsoId);
          const pse = row.querySelector('input[name="pse_qsl[' + qsoId + ']"]');
          const tnx = row.querySelector('input[name="tnx_qsl[' + qsoId + ']"]');
          const comment = row.querySelector('input[name="comment[' + qsoId + ']"]');
          const status = row.querySelector('.save-state');

          const body = new URLSearchParams();
          const csrf = form.querySelector('input[name="csrf_token"]');
          if (csrf) {
            body.set('csrf_token', csrf.value);
          }
          body.set('station_id', stationId);
          body.set('ajax', '1');
          body.set('card_present[' + qsoId + ']', '1');
          if (pse && pse.checked) {
            body.set('pse_qsl[' + qsoId + ']', '1');
          }
          if (tnx && tnx.checked) {
            body.set('tnx_qsl[' + qsoId + ']', '1');
          }
          body.set('comment[' + qsoId + ']', comment ? comment.value : '');

          if (status) {
            status.textContent = 'Speichert…';
          }
          const req = fetch(saveUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString(),
          }).then((res) => {
            if (!res.ok) {
              throw new Error('HTTP ' + res.status);
            }
            if (status) {
              status.textContent = 'Gespeichert';
            }
          }).catch(() => {
            if (status) {
              status.textContent = 'Speichern fehlgeschlagen';
            }
          }).finally(() => {
            if (inFlight.get(qsoId) === req) {
              inFlight.delete(qsoId);
            }
          });
          inFlight.set(qsoId, req);
          return req;
        }

        form.querySelectorAll('tr[data-qso-id]').forEach((row) => {
          const qsoId = row.dataset.qsoId;
          row.querySelectorAll('input[type="checkbox"].card-option-input').forEach((box) => {
            box.addEventListener('change', () => {
              saveRow(row);
            });
          });
          const comment = row.querySelector('.card-comment');
          if (comment) {
            comment.addEventListener('input', () => {
              dirty.add(qsoId);
              const prev = timers.get(qsoId);
              if (prev) {
                clearTimeout(prev);
              }
              timers.set(qsoId, setTimeout(() => {
                saveRow(row);
              }, 450));
            });
            comment.addEventListener('blur', () => {
              if (dirty.has(qsoId)) {
                saveRow(row);
              }
            });
            comment.addEventListener('keydown', (event) => {
              if (event.key === 'Enter') {
                event.preventDefault();
                saveRow(row);
              }
            });
          }
          const preview = row.querySelector('.preview-link');
          if (preview) {
            preview.addEventListener('click', (event) => {
              if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) {
                return;
              }
              const pending = dirty.has(qsoId) ? saveRow(row) : inFlight.get(qsoId);
              if (pending) {
                event.preventDefault();
                pending.finally(() => {
                  window.location.href = preview.href;
                });
              }
            });
          }
        });
      })();
      </script>
      <?php else: ?>
      <?php if (!empty($hide_paper_sent) && !empty($hidden_paper_sent_count) && !empty($hide_electronic) && !empty($hidden_electronic_count)): ?>
      <p>Alle QSOs dieser Station sind durch die Filter ausgeblendet (<?= (int) $hidden_paper_sent_count ?> als gesendet markiert, <?= (int) $hidden_electronic_count ?> bereits elektronisch bestätigt).</p>
      <?php elseif (!empty($hide_paper_sent) && !empty($hidden_paper_sent_count)): ?>
      <p>Alle QSOs dieser Station sind durch den Filter ausgeblendet (<?= (int) $hidden_paper_sent_count ?> als gesendet markiert).</p>
      <?php elseif (!empty($hide_electronic) && !empty($hidden_electronic_count)): ?>
      <p>Alle offenen QSOs dieser Station sind durch den Filter ausgeblendet (<?= (int) $hidden_electronic_count ?> bereits elektronisch bestätigt).</p>
      <?php else: ?>
      <p>Für diese Station gibt es keine QSOs.</p>
      <?php endif; ?>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>

    <footer class="note">
      Wavelog wird nur über API v2 gelesen. Nach dem Versand und nach der Bestätigung setzt die App den Papier-QSL-Status.
      QRZ-, HamQTH- und SMTP-Zugänge liegen in der lokalen Konfiguration dieser App.
    </footer>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
