<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
$eventFilter = (string) ($event_filter ?? '');
$entries = is_array($entries ?? null) ? $entries : [];
$counts = is_array($counts ?? null) ? $counts : [
    'total' => 0,
    \QslMail\Store::EVENT_CARD_SENT => 0,
    \QslMail\Store::EVENT_REPLY_RECEIVED => 0,
    \QslMail\Store::EVENT_WAVELOG_CONFIRMED => 0,
];
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$currentPerPage = (int) ($per_page ?? 20);
$pageSizes = is_array($allowed_page_sizes ?? null) ? $allowed_page_sizes : [10, 20, 50, 100];
$curPage = (int) ($page ?? 1);
$curTotalPages = (int) ($total_pages ?? 1);
$curTotalItems = (int) ($total_items ?? count($entries));
$curPageStart = (int) ($page_start ?? ($curTotalItems > 0 ? 1 : 0));
$curPageEnd = (int) ($page_end ?? count($entries));
$langSwitchPath = '/protokoll';
$langSwitchQuery = [];
if ($stationId > 0) {
    $langSwitchQuery['station_id'] = (string) $stationId;
}
if ($eventFilter !== '') {
    $langSwitchQuery['event'] = $eventFilter;
}
$pageUrl = static function (int $targetPage) use ($basePath, $stationId, $eventFilter): string {
    $params = [];
    if ($stationId > 0) {
        $params['station_id'] = (string) $stationId;
    }
    if ($eventFilter !== '') {
        $params['event'] = $eventFilter;
    }
    $params['page'] = (string) $targetPage;
    return $basePath . '/protokoll?' . http_build_query($params);
};
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h($tr('protocol.title')) ?></title>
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
          <p><?= $h($tr('protocol.subtitle')) ?></p>
        </div>
      </div>
<?php require __DIR__ . '/_lang_switch.php'; ?>
<?php $navCurrent = 'protocol'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <?php qsl_page_help('protocol'); ?>
    <section class="panel card">
      <h2><?= $h($tr('protocol.heading')) ?></h2>
      <p class="muted">
        <?= $h($tr('protocol.intro')) ?>
      </p>
      <form method="get" action="<?= $h($basePath) ?>/protokoll" class="filter-bar">
        <?php if ($stationId > 0): ?>
        <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
        <?php endif; ?>
        <label class="inline-select log-filter-select">
          <?= $h($tr('protocol.event')) ?> <?= qsl_help_tip('protocol_event') ?>
          <select name="event" onchange="this.form.submit()">
            <option value=""<?= $eventFilter === '' ? ' selected' : '' ?>><?= $h($tr('protocol.all', (int) ($counts['total'] ?? 0))) ?></option>
            <option value="<?= $h(\QslMail\Store::EVENT_CARD_SENT) ?>"<?= $eventFilter === \QslMail\Store::EVENT_CARD_SENT ? ' selected' : '' ?>><?= $h($tr('protocol.sent', (int) ($counts[\QslMail\Store::EVENT_CARD_SENT] ?? 0))) ?></option>
            <option value="<?= $h(\QslMail\Store::EVENT_REPLY_RECEIVED) ?>"<?= $eventFilter === \QslMail\Store::EVENT_REPLY_RECEIVED ? ' selected' : '' ?>><?= $h($tr('protocol.reply', (int) ($counts[\QslMail\Store::EVENT_REPLY_RECEIVED] ?? 0))) ?></option>
            <option value="<?= $h(\QslMail\Store::EVENT_WAVELOG_CONFIRMED) ?>"<?= $eventFilter === \QslMail\Store::EVENT_WAVELOG_CONFIRMED ? ' selected' : '' ?>><?= $h($tr('protocol.wavelog', (int) ($counts[\QslMail\Store::EVENT_WAVELOG_CONFIRMED] ?? 0))) ?></option>
<?php if (!empty($show_mail_review)): ?>
            <option value="<?= $h(\QslMail\Store::EVENT_MAIL_REVIEW) ?>"<?= $eventFilter === \QslMail\Store::EVENT_MAIL_REVIEW ? ' selected' : '' ?>><?= $h($tr('protocol.mail_review', (int) ($counts[\QslMail\Store::EVENT_MAIL_REVIEW] ?? 0))) ?></option>
<?php endif; ?>
          </select>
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
      </form>

      <?php if ((int) ($counts['total'] ?? 0) > 0): ?>
      <p class="muted log-summary">
        <?= $h($tr('protocol.summary', (int) ($counts['total'] ?? 0), (int) ($counts[\QslMail\Store::EVENT_CARD_SENT] ?? 0), (int) ($counts[\QslMail\Store::EVENT_REPLY_RECEIVED] ?? 0), (int) ($counts[\QslMail\Store::EVENT_WAVELOG_CONFIRMED] ?? 0))) ?>
      </p>
      <?php endif; ?>

      <?php if ($entries !== []): ?>
      <div class="table-wrap">
        <table id="protocol-table">
          <thead>
            <tr>
              <th><?= $h($tr('protocol.time')) ?></th>
              <th><?= $h($tr('protocol.event')) ?></th>
              <th><?= $h($tr('protocol.call')) ?></th>
              <th><?= $h($tr('protocol.qso')) ?></th>
              <th><?= $h($tr('protocol.details')) ?></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($entries as $entry): ?>
            <tr>
              <td class="nowrap log-time"><?= $h($entry['created_at_utc'] ?? '') ?></td>
              <td class="nowrap">
                <span class="log-badge <?= $h($entry['badge_class'] ?? '') ?>"><?= $h($entry['event_label'] ?? '') ?></span>
              </td>
              <td class="nowrap">
                <span class="callsign-line"><strong class="callsign"><?= $h($entry['callsign'] ?? '') ?></strong><?= qsl_origin_flag($entry['qso'] ?? [], $assetBase) ?></span>
              </td>
              <td>
                <div class="nowrap"><?= $h($tr('protocol.qso')) ?> #<?= (int) ($entry['qso_id'] ?? 0) ?></div>
                <?php if (!empty($entry['qso_summary'])): ?>
                <div class="muted contact-name"><?= $h($entry['qso_summary']) ?></div>
                <?php endif; ?>
              </td>
              <td><?= $h($entry['detail'] ?? '') ?></td>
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
      <?php elseif ($eventFilter !== ''): ?>
      <p class="muted"><?= $h($tr('protocol.empty_filter')) ?></p>
      <?php else: ?>
      <p class="muted"><?= $h($tr('protocol.empty')) ?></p>
      <?php endif; ?>
    </section>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
