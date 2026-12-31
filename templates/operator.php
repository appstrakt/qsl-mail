<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$navStationQuery = !empty($station['id']) ? '?station_id=' . (int) $station['id'] : '';
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$sources = ['qso' => 'QSO', 'qrz' => 'QRZ', 'hamqth' => 'HamQTH', 'manual' => $tr('popup.source_manual'), 'lock' => $tr('popup.source_lock')];
$langSwitchPath = '/';
$langSwitchQuery = !empty($station['id']) ? ['station_id' => (string) (int) $station['id']] : [];
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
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
          <p><?= $h($tr('overview.subtitle')) ?></p>
        </div>
      </div>
<?php $navCurrent = 'overview'; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
    <?php if (!empty($pending_requests)): ?><div class="banner notice" id="pending-requests"><a href="<?= $h($basePath) ?>/anfragen<?= $h($navStationQuery) ?>"><?= $h($tr('requests.banner', (int) $pending_requests)) ?></a></div><?php endif; ?>
<?php $defaultDismissToOverview = true; require __DIR__ . '/_default_design_missing.php'; ?>

    <?php if (!empty($sync_disabled)): ?>
    <section class="panel card sync-off-panel">
      <img class="sync-off-logo" src="<?= $h($basePath) ?>/app-logo" alt="QSL-Mail">
      <p class="sync-off-text"><?= $h($tr('overview.sync_off')) ?></p>
    </section>
    <?php
      $stats = is_array($stats ?? null) ? $stats : [];
      $period = in_array((string) ($stats_period ?? ''), \QslMail\Store::STATS_PERIODS, true) ? (string) $stats_period : 'gesamt';
      $current = is_array($stats[$period] ?? null) ? $stats[$period] : ['users' => 0, 'sent' => 0, 'received' => 0, 'requests' => 0, 'top_user' => null];
      $periodLabels = [
          'tag' => $tr('overview.stats_day'),
          'monat' => $tr('overview.stats_month'),
          'jahr' => $tr('overview.stats_year'),
          'gesamt' => $tr('overview.stats_all'),
      ];
      $metrics = [
          'users' => $tr('overview.stats_users'),
          'sent' => $tr('overview.stats_sent'),
          'received' => $tr('overview.stats_received'),
          'requests' => $tr('overview.stats_requests'),
      ];
      $metricMax = 1;
      foreach ($metrics as $metricKey => $_metricLabel) {
          $metricMax = max($metricMax, (int) ($current[$metricKey] ?? 0));
      }
      $periodMax = 1;
      foreach (\QslMail\Store::STATS_PERIODS as $periodKey) {
          $row = is_array($stats[$periodKey] ?? null) ? $stats[$periodKey] : [];
          foreach (array_keys($metrics) as $metricKey) {
              $periodMax = max($periodMax, (int) ($row[$metricKey] ?? 0));
          }
      }
      $top = is_array($current['top_user'] ?? null) ? $current['top_user'] : null;
    ?>
    <section class="panel card admin-stats" id="admin-statistik">
      <h2><?= $h($tr('overview.stats_heading')) ?></h2>
      <p class="muted"><?= $h($tr('overview.stats_help')) ?></p>
      <nav class="stats-periods" aria-label="<?= $h($tr('overview.stats_period')) ?>">
        <?php foreach ($periodLabels as $periodKey => $periodLabel): ?>
        <a class="<?= $periodKey === $period ? 'active' : '' ?>" href="<?= $h($basePath) ?>/?zeitraum=<?= $h($periodKey) ?>"><?= $h($periodLabel) ?></a>
        <?php endforeach; ?>
      </nav>
      <div class="stats-grid">
        <?php foreach ($metrics as $metricKey => $metricLabel): $value = (int) ($current[$metricKey] ?? 0); ?>
        <article class="stats-card">
          <h3><?= $h($metricLabel) ?></h3>
          <p class="stats-value"><?= $value ?></p>
          <div class="stats-bar" role="img" aria-label="<?= $h($metricLabel . ': ' . $value) ?>">
            <span style="width: <?= $metricMax > 0 ? (int) round(100 * $value / $metricMax) : 0 ?>%"></span>
          </div>
        </article>
        <?php endforeach; ?>
        <article class="stats-card stats-top">
          <h3><?= $h($tr('overview.stats_top')) ?></h3>
          <?php if ($top !== null): ?>
          <p class="stats-value"><span class="username"><?= $h($top['name']) ?></span></p>
          <p class="muted"><?= $h($tr('overview.stats_top_count', (int) $top['count'])) ?></p>
          <?php else: ?>
          <p class="stats-value muted"><?= $h($tr('overview.stats_top_none')) ?></p>
          <?php endif; ?>
        </article>
      </div>
      <div class="stats-chart" aria-hidden="false">
        <h3><?= $h($tr('overview.stats_chart')) ?></h3>
        <?php foreach ($metrics as $metricKey => $metricLabel): ?>
        <div class="stats-chart-row">
          <span class="stats-chart-label"><?= $h($metricLabel) ?></span>
          <div class="stats-chart-bars">
            <?php foreach ($periodLabels as $periodKey => $periodLabel): $bar = (int) (($stats[$periodKey][$metricKey] ?? 0)); ?>
            <div class="stats-chart-item<?= $periodKey === $period ? ' is-current' : '' ?>">
              <span class="stats-chart-bar"><span style="height: <?= $bar > 0 && $periodMax > 0 ? max(4, (int) round(100 * $bar / $periodMax)) : 0 ?>%"></span></span>
              <span class="stats-chart-num"><?= $bar ?></span>
              <span class="stats-chart-period"><?= $h($periodLabel) ?></span>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </section>
    <?php elseif (!empty($stations)): ?>
    <section class="panel card">
      <form method="get" action="<?= $h($basePath) ?>/" class="row">
        <label><?= $h($tr('overview.station')) ?>
          <span class="station-select">
            <select name="station_id" class="callsign-field" onchange="this.form.submit()">
              <?php foreach ($stations as $item): ?>
              <option value="<?= $h($item['id']) ?>" <?= ($station && (int) $item['id'] === (int) $station['id']) ? 'selected' : '' ?>>
                <?= $h($item['callsign'] ?? '') ?> · <?= $h($item['name'] ?? '') ?><?php if (!empty($item['city'])): ?> · <?= $h($item['city']) ?><?php endif; ?>
              </option>
              <?php endforeach; ?>
            </select>
            <?= qsl_help_tip('station') ?>
          </span>
        </label>
        <noscript><button type="submit"><?= $h($tr('overview.load_station')) ?></button></noscript>
      </form>
    </section>

    <?php if (!empty($station)): ?>
    <section class="panel card">
      <h2><?= $h($tr('overview.heading')) ?></h2>
      <p class="muted">
        <?= $h(!empty($hide_paper_sent) ? $tr('overview.hide_sent_on') : $tr('overview.hide_sent_off')) ?>
      </p>
      <form method="get" action="<?= $h($basePath) ?>/" class="filter-bar overview-filters">
        <input type="hidden" name="station_id" value="<?= $h($station['id']) ?>">
        <input type="hidden" name="filter_submitted" value="1">
        <div class="filter-group">
          <label class="inline-check filter-toggle">
            <input type="checkbox" name="hide_paper_sent" value="1"<?= !empty($hide_paper_sent) ? ' checked' : '' ?> onchange="this.form.submit()">
            <?= $h($tr('overview.hide_paper')) ?> <?= qsl_help_tip('hide_paper_sent') ?>
          </label>
          <?php if (!empty($hide_paper_sent)): ?>
            <span class="filter-badge">
              <?= $h($tr('overview.hidden_paper', (int) ($hidden_paper_sent_count ?? 0))) ?>
            </span>
          <?php endif; ?>
        </div>
        <div class="filter-group">
          <label class="inline-check filter-toggle">
            <input type="checkbox" name="hide_electronic" value="1"<?= !empty($hide_electronic) ? ' checked' : '' ?> onchange="this.form.submit()">
            <?= $h($tr('overview.hide_electronic')) ?> <?= qsl_help_tip('hide_electronic') ?>
          </label>
          <?php if (!empty($hide_electronic)): ?>
            <span class="filter-badge">
              <?= $h($tr('overview.hidden_electronic', (int) ($hidden_electronic_count ?? 0))) ?>
            </span>
          <?php endif; ?>
        </div>
        <?php
          $currentPerPage = (int) ($per_page ?? 20);
          $pageSizes = is_array($allowed_page_sizes ?? null) ? $allowed_page_sizes : [10, 20, 50, 100];
        ?>
        <label class="inline-select">
          <?= $h($tr('overview.per_page')) ?> <?= qsl_help_tip('per_page') ?>
          <select name="per_page" onchange="this.form.submit()">
            <?php foreach ($pageSizes as $size): ?>
            <option value="<?= (int) $size ?>"<?= $currentPerPage === (int) $size ? ' selected' : '' ?>><?= (int) $size ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <noscript><button type="submit" class="secondary"><?= $h($tr('overview.apply_filter')) ?></button></noscript>
        <?php $currentCallsignSearch = (string) ($callsign_search ?? ''); ?>
        <label class="filter-search">
          <span class="auth-field">
            <?php $authIcon = 'search'; require __DIR__ . '/_auth_icon.php'; ?>
            <input type="search" class="callsign-field" name="callsign" value="<?= $h($currentCallsignSearch) ?>" maxlength="8" autocomplete="off" spellcheck="false" aria-label="<?= $h($tr('overview.callsign_search')) ?>" placeholder="<?= $h($tr('overview.callsign_search_placeholder')) ?>" onchange="this.form.submit()">
          </span>
          <?= qsl_help_tip('callsign_search') ?>
        </label>
      </form>
      <script>
      (() => {
        const bar = document.querySelector('.overview-filters');
        const search = bar && bar.querySelector('.filter-search');
        const first = bar && bar.querySelector('.filter-group');
        if (!bar || !search || !first) {
          return;
        }
        const sync = () => {
          bar.classList.toggle('search-wrapped', search.offsetTop > first.offsetTop + 8);
        };
        sync();
        window.addEventListener('resize', sync);
      })();
      </script>
      <?php if (!empty($rows)): ?>
      <form method="post" action="<?= $h($basePath) ?>/senden" id="qso-form" data-save-url="<?= $h($basePath) ?>/kartenfelder">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="station_id" value="<?= $h($station['id']) ?>">
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th></th>
                <th><?= $h($tr('overview.col_call')) ?></th>
                <th><?= $h($tr('overview.col_datetime')) ?></th>
                <th><?= $h($tr('overview.col_band')) ?></th>
                <th><?= $h($tr('overview.col_mode')) ?></th>
                <th><?= $h($tr('overview.col_rst')) ?></th>
                <th><?= $h($tr('overview.col_pse')) ?> <?= qsl_help_tip('pse_tnx') ?></th>
                <th><?= $h($tr('overview.col_comment')) ?> <?= qsl_help_tip('comment') ?></th>
                <th><?= $h($tr('overview.col_email')) ?></th>
                <th><?= $h($tr('overview.col_confirm')) ?></th>
                <th><?= $h($tr('overview.col_upload')) ?></th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($rows as $row): ?>
              <?php $qsoId = (int) ($row['qso']['id'] ?? 0); ?>
              <tr data-qso-id="<?= $h($qsoId) ?>">
                <td>
                  <?php if (!empty($row['email'])): ?>
                  <input type="checkbox" name="qso_id[]" value="<?= $h($qsoId) ?>" aria-label="<?= $h($tr('overview.select_qso', (string) ($row['qso']['call'] ?? ''))) ?>">
                  <?php endif; ?>
                </td>
                <?php
                $firstName = (string) ($row['fields']['first_name'] ?? '');
                $lastName = (string) ($row['fields']['last_name'] ?? '');
                $fullName = (string) ($row['fields']['full_name'] ?? '');
                ?>
                <td>
                  <span class="callsign-line"><?= qsl_callsign_open((string) ($row['qso']['call'] ?? ''), $qsoId, (int) $station['id']) ?><?= qsl_origin_flag($row['qso'] ?? [], $assetBase) ?></span>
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
                      <?= $h($tr('overview.pse')) ?>
                    </label>
                    <label class="inline-check">
                      <input type="checkbox" class="card-option-input" name="tnx_qsl[<?= $h($qsoId) ?>]" value="1"<?= !empty($row['fields']['tnx_qsl']) ? ' checked' : '' ?>>
                      <?= $h($tr('overview.tnx')) ?>
                    </label>
                  </div>
                </td>
                <td>
                  <input type="text" class="card-comment card-option-input" name="comment[<?= $h($qsoId) ?>]" value="<?= $h($row['fields']['comment'] ?? '') ?>" placeholder="<?= $h($tr('overview.comment_placeholder')) ?>" maxlength="120" aria-label="<?= $h($tr('overview.comment_for', (string) ($row['qso']['call'] ?? ''))) ?>">
                  <div class="save-state muted" aria-live="polite"></div>
                </td>
                <td>
                  <?php if (!empty($row['email'])): ?>
                    <span class="email-lock-line"><?= $h($row['email']) ?><?= qsl_email_lock(!empty($row['email_locked']), $qsoId, (int) $station['id']) ?></span>
                    <div class="muted"><?= $h($tr('overview.source', (string) ($sources[$row['email_source']] ?? $row['email_source']))) ?></div>
                  <?php elseif (!empty($row['email_pending'])): ?>
                    <span class="missing"><?= $h($tr('overview.email_pending')) ?></span>
                  <?php else: ?>
                    <span class="missing"><?= $h($tr('overview.no_email')) ?></span>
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
                $sendTnx = $send !== null && !empty($send['tnx_qsl']);
                ?>
                <td>
                  <?php if ($sendConfirmed): ?><?= $h($tr('overview.confirmed')) ?>
                    <?php if (!empty($send['confirmed_at'])): ?><div class="muted"><?= $h(substr((string) $send['confirmed_at'], 0, 10)) ?></div><?php endif; ?>
                  <?php elseif ($sendOpen): ?><?= $h($tr('overview.open')) ?>
                    <?php if (!empty($send['sent_at'])): ?><div class="muted"><?= $h(substr((string) $send['sent_at'], 0, 10)) ?></div><?php endif; ?>
                  <?php elseif ($sendFailed): ?>
                    <span class="missing"><?= $h($tr('overview.failed')) ?></span>
                    <?php if (!empty($send['error_message'])): ?>
                    <div class="muted send-error"><?= $h($send['error_message']) ?></div>
                    <?php endif; ?>
                  <?php else: ?>—<?php endif; ?>
                </td>
                <td>
                  <?php if (!empty($send['uploaded_at']) && !$sendFailed): ?>
                    <a href="<?= $h($basePath) ?>/uploads/<?= $h($send['token']) ?>"><?= $h($tr('overview.view_card')) ?></a>
                    <div class="muted"><?= $h(substr((string) $send['uploaded_at'], 0, 10)) ?></div>
                  <?php elseif ($sendTnx && ($sendOpen || $sendConfirmed)): ?>—
                  <?php elseif ($sendOpen || $sendConfirmed): ?><?= $h($tr('overview.no_upload')) ?>
                  <?php else: ?>—<?php endif; ?>
                </td>
                <td><a class="preview-link" href="<?= $h($basePath) ?>/vorschau/<?= $h($qsoId) ?>?station_id=<?= $h($station['id']) ?><?= isset($preselected_design) && $preselected_design !== null ? '&amp;design=' . $h(rawurlencode((string) $preselected_design)) : '' ?>" data-base-href="<?= $h($basePath) ?>/vorschau/<?= $h($qsoId) ?>?station_id=<?= $h($station['id']) ?>"><?= $h($tr('overview.preview')) ?></a></td>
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
          $pageQuery = ['station_id' => (int) $station['id']];
          if ($currentCallsignSearch !== '') {
              $pageQuery['callsign'] = $currentCallsignSearch;
          }
          $prevPageUrl = $basePath . '/?' . http_build_query($pageQuery + ['page' => max(1, $curPage - 1)]);
          $nextPageUrl = $basePath . '/?' . http_build_query($pageQuery + ['page' => min($curTotalPages, $curPage + 1)]);
        ?>
        <nav class="pagination-bar" aria-label="<?= $h($tr('overview.pagination')) ?>">
          <span class="muted">
            <?= $h($tr('overview.page_range', $curPageStart, $curPageEnd, $curTotalItems, $curPage, $curTotalPages)) ?>
          </span>
          <?php if ($curTotalPages > 1): ?>
          <div class="pagination-actions">
            <?php if ($curPage > 1): ?>
            <a class="button secondary" href="<?= $h($prevPageUrl) ?>"><?= $h($tr('overview.prev', $currentPerPage)) ?></a>
            <?php else: ?>
            <span class="button secondary is-disabled" aria-disabled="true"><?= $h($tr('overview.prev', $currentPerPage)) ?></span>
            <?php endif; ?>
            <?php if ($curPage < $curTotalPages): ?>
            <a class="button secondary" href="<?= $h($nextPageUrl) ?>"><?= $h($tr('overview.next', $currentPerPage)) ?></a>
            <?php else: ?>
            <span class="button secondary is-disabled" aria-disabled="true"><?= $h($tr('overview.next', $currentPerPage)) ?></span>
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
          $designGroups = ['own' => $tr('overview.group_own'), 'blank' => $tr('overview.group_blank'), 'standard' => $tr('overview.group_standard')];
        ?>
        <fieldset class="design-choice" id="send-design-choice">
          <legend><?= $h($tr('overview.design_legend')) ?> <?= qsl_help_tip('design') ?></legend>
          <div class="design-choice-body">
            <img class="preview design-thumb card-a6" id="send-design-thumb" src="<?= $h($preselectedChoice['image_url'] ?? '') ?>" alt="<?= $h($tr('overview.design_alt')) ?>"<?= $preselectedChoice === null ? ' hidden' : '' ?>>
            <div class="design-choice-fields">
              <label class="template-select-label"><?= $h($tr('overview.design')) ?>
                <select name="design" id="send-design" required>
                  <option value=""<?= $preselectedChoice === null ? ' selected' : '' ?>><?= $h($tr('overview.design_choose')) ?></option>
                  <?php foreach ($designGroups as $groupKind => $groupLabel): ?>
                  <?php $groupItems = array_filter($designChoices, static fn(array $choice): bool => (!empty($choice['copy']) ? 'own' : $choice['kind']) === $groupKind); ?>
                  <?php if ($groupItems !== []): ?>
                  <optgroup label="<?= $h($groupLabel) ?>">
                    <?php foreach ($groupItems as $choice): ?>
                    <option value="<?= $h($choice['key']) ?>" data-image-url="<?= $h($choice['image_url']) ?>" data-name="<?= $h($choice['name']) ?>"<?= $preselectedChoice !== null && $choice['key'] === $preselectedChoice['key'] ? ' selected' : '' ?>><?= $h(!empty($choice['copy']) ? $tr('design.copy_option', (string) $choice['name']) : $choice['name']) ?></option>
                    <?php endforeach; ?>
                  </optgroup>
                  <?php endif; ?>
                  <?php endforeach; ?>
                </select>
              </label>
              <label class="inline-check design-confirm">
                <input type="checkbox" name="design_confirmed" value="1" id="send-design-confirmed" required>
                <span id="send-design-confirm-text"><?= $h($preselectedChoice !== null
                    ? $tr('overview.design_use', (string) $preselectedChoice['name'])
                    : $tr('overview.design_need')) ?></span>
                <?= qsl_help_tip('design_confirm') ?>
              </label>
              <p class="muted design-choice-hint"><?= $h($preselectedChoice !== null ? $tr(!empty($default_design['available']) ? 'overview.design_default' : 'overview.design_preselected') : $tr('overview.design_required')) ?>
                <a href="<?= $h($basePath) ?>/kartendesign?station_id=<?= $h($station['id']) ?>"><?= $h($tr('overview.manage_designs')) ?></a></p>
            </div>
          </div>
        </fieldset>
        <div class="send-bar">
          <?php $pseTemplate = is_array($pse_template ?? null) ? $pse_template : null; ?>
          <?php $tnxTemplate = is_array($tnx_template ?? null) ? $tnx_template : null; ?>
          <?php if ($pseTemplate !== null && $tnxTemplate !== null): ?>
          <p class="template-select-label"><?= $h($tr('overview.template')) ?> <?= qsl_help_tip('mail_template') ?></p>
          <p class="template-select-label template-send-names">
            <span><?= $h($tr('overview.template_pse', (string) $pseTemplate['name'])) ?></span>
            <span><?= $h($tr('overview.template_tnx', (string) $tnxTemplate['name'])) ?></span>
          </p>
          <?php endif; ?>
          <div class="row actions">
            <button type="submit" id="send-selected-button" disabled><?= $h($tr('overview.send', 0)) ?></button>
            <button type="submit" class="secondary" formaction="<?= $h($basePath) ?>/kartenfelder" formnovalidate><?= $h($tr('overview.save_fields')) ?></button>
            <a class="button secondary" href="<?= $h($basePath) ?>/vorlagen<?= !empty($station['id']) ? '?station_id=' . $h($station['id']) : '' ?>"><?= $h($tr('overview.edit_templates')) ?></a>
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
          sendButton.textContent = <?= json_encode($tr('overview.send'), JSON_UNESCAPED_UNICODE) ?>.replace('%d', String(count));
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
              ? <?= json_encode($tr('overview.design_use', '%s'), JSON_UNESCAPED_UNICODE) ?>.replace('%s', option.dataset.name || option.textContent.trim())
              : <?= json_encode($tr('overview.design_need'), JSON_UNESCAPED_UNICODE) ?>;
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
            status.textContent = <?= json_encode($tr('overview.saving'), JSON_UNESCAPED_UNICODE) ?>;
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
              status.textContent = <?= json_encode($tr('overview.saved'), JSON_UNESCAPED_UNICODE) ?>;
            }
          }).catch(() => {
            if (status) {
              status.textContent = <?= json_encode($tr('overview.save_failed'), JSON_UNESCAPED_UNICODE) ?>;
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
              if (box.checked) {
                row.querySelectorAll('input[type="checkbox"].card-option-input').forEach((other) => {
                  if (other !== box) {
                    other.checked = false;
                  }
                });
              }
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
      <?php if (!empty($callsign_search_miss)): ?>
      <p><?= $h($tr('overview.empty_callsign', (string) ($callsign_search ?? ''))) ?></p>
      <?php elseif (!empty($hide_paper_sent) && !empty($hidden_paper_sent_count) && !empty($hide_electronic) && !empty($hidden_electronic_count)): ?>
      <p><?= $h($tr('overview.empty_both', (int) $hidden_paper_sent_count, (int) $hidden_electronic_count)) ?></p>
      <?php elseif (!empty($hide_paper_sent) && !empty($hidden_paper_sent_count)): ?>
      <p><?= $h($tr('overview.empty_paper', (int) $hidden_paper_sent_count)) ?></p>
      <?php elseif (!empty($hide_electronic) && !empty($hidden_electronic_count)): ?>
      <p><?= $h($tr('overview.empty_electronic', (int) $hidden_electronic_count)) ?></p>
      <?php else: ?>
      <p><?= $h($tr('overview.empty')) ?></p>
      <?php endif; ?>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>

    <footer class="note">
      <?= $h($tr('overview.footer')) ?>
    </footer>
    <?php qsl_page_help('overview'); ?>
  </main>
<?php require __DIR__ . '/_callsign_popup.php'; ?>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
