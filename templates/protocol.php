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
$currentPerPage = (int) ($per_page ?? 20);
$pageSizes = is_array($allowed_page_sizes ?? null) ? $allowed_page_sizes : [10, 20, 50, 100];
$curPage = (int) ($page ?? 1);
$curTotalPages = (int) ($total_pages ?? 1);
$curTotalItems = (int) ($total_items ?? count($entries));
$curPageStart = (int) ($page_start ?? ($curTotalItems > 0 ? 1 : 0));
$curPageEnd = (int) ($page_end ?? count($entries));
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
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Protokoll · QSL-Mail</title>
<?php require __DIR__ . '/_theme_head.php'; ?>
</head>
<body>
  <header class="navbar navbar-light bg-light qsl-header">
    <div class="header-bar">
      <div class="header-brand">
        <a class="brand-logo-link" href="<?= $h($basePath) ?>/<?= $h($stationQuery) ?>">
          <img class="brand-logo" src="<?= $h($basePath) ?>/logo" alt="AppStrakt">
        </a>
        <div>
          <h1>QSL-Mail</h1>
          <p>Protokoll über Versand, Antworten und Wavelog-Bestätigungen</p>
        </div>
      </div>
      <nav class="top-nav" aria-label="Hauptnavigation">
        <a href="<?= $h($basePath) ?>/<?= $h($stationQuery) ?>">Übersicht</a>
        <a href="<?= $h($basePath) ?>/erhaltene-karten<?= $h($stationQuery) ?>">Erhaltene Karten</a>
        <a href="<?= $h($basePath) ?>/vorlagen<?= $h($stationQuery) ?>">E-Mail-Vorlagen</a>
        <a href="<?= $h($basePath) ?>/kartendesign<?= $h($stationQuery) ?>">Kartendesign</a>
        <a href="<?= $h($basePath) ?>/protokoll<?= $h($stationQuery) ?>" class="active">Protokoll</a>
      </nav>
    </div>
  </header>
  <main>
    <section class="panel card">
      <h2>Protokoll</h2>
      <p class="muted">
        Dauerhaft gespeicherter Verlauf aller verschickten QSL-Karten, eingegangenen Antworten und bestätigten Wavelog-Updates (neueste Einträge zuerst, alle Zeiten in UTC).
      </p>
      <form method="get" action="<?= $h($basePath) ?>/protokoll" class="filter-bar">
        <?php if ($stationId > 0): ?>
        <input type="hidden" name="station_id" value="<?= $h($stationId) ?>">
        <?php endif; ?>
        <label class="inline-select log-filter-select">
          Ereignis
          <select name="event" onchange="this.form.submit()">
            <option value=""<?= $eventFilter === '' ? ' selected' : '' ?>>Alle Ereignisse (<?= (int) ($counts['total'] ?? 0) ?>)</option>
            <option value="<?= $h(\QslMail\Store::EVENT_CARD_SENT) ?>"<?= $eventFilter === \QslMail\Store::EVENT_CARD_SENT ? ' selected' : '' ?>>Karte verschickt (<?= (int) ($counts[\QslMail\Store::EVENT_CARD_SENT] ?? 0) ?>)</option>
            <option value="<?= $h(\QslMail\Store::EVENT_REPLY_RECEIVED) ?>"<?= $eventFilter === \QslMail\Store::EVENT_REPLY_RECEIVED ? ' selected' : '' ?>>Antwort eingegangen (<?= (int) ($counts[\QslMail\Store::EVENT_REPLY_RECEIVED] ?? 0) ?>)</option>
            <option value="<?= $h(\QslMail\Store::EVENT_WAVELOG_CONFIRMED) ?>"<?= $eventFilter === \QslMail\Store::EVENT_WAVELOG_CONFIRMED ? ' selected' : '' ?>>In Wavelog bestätigt (<?= (int) ($counts[\QslMail\Store::EVENT_WAVELOG_CONFIRMED] ?? 0) ?>)</option>
          </select>
        </label>
        <label class="inline-select">
          Zeilen pro Seite
          <select name="per_page" onchange="this.form.submit()">
            <?php foreach ($pageSizes as $size): ?>
            <option value="<?= (int) $size ?>"<?= $currentPerPage === (int) $size ? ' selected' : '' ?>><?= (int) $size ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <noscript><button type="submit" class="secondary">Filter anwenden</button></noscript>
      </form>

      <?php if ((int) ($counts['total'] ?? 0) > 0): ?>
      <p class="muted log-summary">
        <?= (int) ($counts['total'] ?? 0) ?> Einträge gesamt ·
        <?= (int) ($counts[\QslMail\Store::EVENT_CARD_SENT] ?? 0) ?> verschickt ·
        <?= (int) ($counts[\QslMail\Store::EVENT_REPLY_RECEIVED] ?? 0) ?> Antworten ·
        <?= (int) ($counts[\QslMail\Store::EVENT_WAVELOG_CONFIRMED] ?? 0) ?> in Wavelog bestätigt
      </p>
      <?php endif; ?>

      <?php if ($entries !== []): ?>
      <div class="table-wrap">
        <table id="protocol-table">
          <thead>
            <tr>
              <th>Zeitpunkt (UTC)</th>
              <th>Ereignis</th>
              <th>Rufzeichen</th>
              <th>QSO</th>
              <th>Details</th>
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
                <strong class="callsign"><?= $h($entry['callsign'] ?? '') ?></strong>
              </td>
              <td>
                <div class="nowrap">QSO #<?= (int) ($entry['qso_id'] ?? 0) ?></div>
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
      <?php elseif ($eventFilter !== ''): ?>
      <p class="muted">Für das gewählte Ereignis liegen noch keine Protokolleinträge vor.</p>
      <?php else: ?>
      <p class="muted">Es wurden noch keine Protokolleinträge aufgezeichnet.</p>
      <?php endif; ?>
    </section>
  </main>
</body>
</html>
