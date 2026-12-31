<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stations = is_array($stations ?? null) ? $stations : [];
$station = is_array($station ?? null) ? $station : null;
$designs = is_array($designs ?? null) ? $designs : [];
$preselected = isset($preselected_design) ? (string) $preselected_design : '';
$isAdmin = !empty($is_admin);
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$defaultKey = is_array($default_design ?? null) && !empty($default_design['available']) ? (string) $default_design['key'] : '';
$designGroups = [
    'own' => ['label' => $tr('overview.group_own'), 'items' => []],
    'shared' => ['label' => $tr('overview.group_blank'), 'items' => []],
];
$navStationQuery = !empty($station['id']) ? '?station_id=' . (int) $station['id'] : '';
$stationIdValue = !empty($station['id']) ? (int) $station['id'] : 0;
$kindLabels = [
    'own' => $tr('design.kind_own'),
    'blank' => $tr('design.kind_blank'),
    'standard' => $tr('design.kind_standard'),
];
$langSwitchPath = '/kartendesign';
$langSwitchQuery = $stationIdValue > 0 ? ['station_id' => (string) $stationIdValue] : [];
foreach ($designs as $design) {
    $designGroups[$design['kind'] === 'own' || !empty($design['copy']) ? 'own' : 'shared']['items'][] = $design;
}
$copyStation = $station ? trim((string) ($station['callsign'] ?? '') . ((string) ($station['name'] ?? '') !== '' ? ' · ' . $station['name'] : '')) : '';
$stationCalls = [];
foreach ($stations as $item) {
    $stationCalls[(int) $item['id']] = (string) ($item['callsign'] ?? '');
}
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h($tr('design.title')) ?></title>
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
          <p><?= $h($tr('design.subtitle')) ?></p>
        </div>
      </div>
<?php $navCurrent = 'design'; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
<?php require __DIR__ . '/_default_design_missing.php'; ?>

    <?php if (!empty($stations)): ?>
    <section class="panel card">
      <form method="get" action="<?= $h($basePath) ?>/kartendesign" class="row">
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
    <?php elseif (!empty($token_missing)): ?>
    <section class="panel card">
      <h2><?= $h($tr('design.stations')) ?></h2>
      <p class="muted"><?= $h($tr('design.no_stations')) ?></p>
      <p><?= $h($tr('design.token_before')) ?> <a href="<?= $h($basePath) ?>/konto"><?= $h($tr('nav.account')) ?></a> <?= $h($tr('design.token_after')) ?></p>
    </section>
    <?php endif; ?>

    <section class="panel card">
      <h2><?= $station ? $h($tr('design.available_for')) . '<span class="callsign">' . $h($station['callsign'] ?? '') . '</span>' : $h($tr('design.available')) ?></h2>
      <p class="muted"><?= $h($tr('design.intro')) ?></p>
      <?php if ($stationIdValue > 0 && $designs !== []): ?><p class="muted"><?= $h($tr($defaultKey !== '' ? 'design.default_intro_set' : 'design.default_intro')) ?></p><?php endif; ?>
      <?php if ($designs === []): ?>
      <p><?= $h($tr('design.none')) ?><?= $isAdmin ? $h($tr('design.none_admin')) : '' ?>.</p>
      <?php else: ?>
      <?php foreach ($designGroups as $groupKey => $group): ?>
      <?php if ($group['items'] === []) { continue; } ?>
      <h3 class="design-group-title"><?= $h($group['label']) ?></h3>
      <div class="design-grid" id="design-group-<?= $groupKey ?>">
        <?php foreach ($group['items'] as $design): ?>
        <?php
          $kind = (string) $design['kind'];
          $isCopy = !empty($design['copy']);
          $isDefault = $defaultKey !== '' && $defaultKey === (string) $design['key'];
          $isPreselected = $preselected !== '' && $preselected === (string) $design['key'];
          $canManage = $kind === 'own' || ($kind === 'blank' && $isAdmin);
          $designStationCall = $design['station_id'] !== null && $kind === 'own' ? ($stationCalls[(int) $design['station_id']] ?? '') : '';
        ?>
        <article class="design-item design-<?= $h($kind) ?><?= $isCopy ? ' design-copy' : '' ?><?= $isPreselected ? ' is-preselected' : '' ?>" data-design-key="<?= $h($design['key']) ?>">
          <img class="preview design card-a6<?= !empty($design['portrait']) ? ' card-a6-portrait' : '' ?>" src="<?= $h($design['image_url']) ?>" alt="<?= $h($tr('design.alt', (string) $design['name'])) ?>" loading="lazy">
          <div class="design-meta">
            <strong class="design-name"><?= $h($design['name']) ?></strong>
            <?php if ($isCopy): ?>
            <span class="filter-badge copy-badge"><?= $h($tr('design.copy_badge')) ?></span>
            <span class="design-kind"><?= $h($tr('design.copy_of', (string) $design['name'])) ?></span>
            <span class="copy-station"><?= $h($copyStation !== '' ? $tr('design.copy_station', $copyStation, $stationIdValue) : $tr('design.copy_all_stations')) ?></span>
            <?php else: ?>
            <span class="design-kind"><?= $h($kindLabels[$kind] ?? $kind) ?></span>
            <?php endif; ?>
            <?php if ($designStationCall !== ''): ?><span class="muted"><?= $h($tr('design.used_for', $designStationCall)) ?></span><?php endif; ?>
            <?php if ($isDefault): ?><span class="filter-badge default-badge"><?= $h($tr('design.default_badge')) ?></span><?php elseif ($isPreselected): ?><span class="filter-badge"><?= $h($tr('design.last_used', (string) ($station['callsign'] ?? $tr('design.this_station')))) ?></span><?php endif; ?>
            <a class="design-layout-link" href="<?= $h($basePath) ?>/kartendesigner?design=<?= $h(rawurlencode((string) $design['key'])) ?><?= $stationIdValue > 0 ? '&amp;station_id=' . $h($stationIdValue) : '' ?>"><?= $h($tr('design.edit_layout')) ?></a>
          </div>
          <?php $canManage = $canManage && $design['design_id'] !== null; ?>
          <?php if ($canManage || $isCopy || $stationIdValue > 0): ?>
          <div class="design-actions">
          <?php if ($stationIdValue > 0): ?>
            <form method="post" action="<?= $h($basePath) ?>/kartendesign/vorgabe" class="design-default">
              <?= $csrfField ?? '' ?>
              <input type="hidden" name="station_id" value="<?= $h($stationIdValue) ?>">
              <input type="hidden" name="design" value="<?= $isDefault ? '' : $h($design['key']) ?>">
              <button type="submit" class="secondary"><?= $h($tr($isDefault ? 'design.default_clear' : 'design.default_set')) ?></button>
            </form>
          <?php endif; ?>
          <?php if ($isCopy): ?>
            <form method="post" action="<?= $h($basePath) ?>/kartendesign/kopie-loeschen" class="design-copy-delete" onsubmit="return confirm(<?= $h(json_encode($tr('design.copy_delete_confirm', (string) $design['name']), JSON_UNESCAPED_UNICODE)) ?>)">
              <?= $csrfField ?? '' ?>
              <input type="hidden" name="station_id" value="<?= $h($stationIdValue) ?>">
              <input type="hidden" name="design" value="<?= $h($design['key']) ?>">
              <button type="submit" class="danger"><?= $h($tr('design.copy_delete')) ?></button>
            </form>
          <?php endif; ?>
          <?php if ($canManage): ?>
            <form method="post" action="<?= $h($basePath) ?>/kartendesign/umbenennen" class="design-rename">
              <?= $csrfField ?? '' ?>
              <input type="hidden" name="station_id" value="<?= $h($stationIdValue) ?>">
              <input type="hidden" name="design_id" value="<?= $h($design['design_id']) ?>">
              <input type="text" class="text-input" name="name" value="<?= $h($design['name']) ?>" maxlength="80" required aria-label="<?= $h($tr('design.rename_label', (string) $design['name'])) ?>">
              <button type="submit" class="secondary"><?= $h($tr('design.rename')) ?></button>
            </form>
            <form method="post" action="<?= $h($basePath) ?>/kartendesign/entfernen" onsubmit="return confirm(<?= $h(json_encode($tr('design.remove_confirm', (string) $design['name']), JSON_UNESCAPED_UNICODE)) ?>)">
              <?= $csrfField ?? '' ?>
              <input type="hidden" name="station_id" value="<?= $h($stationIdValue) ?>">
              <input type="hidden" name="design_id" value="<?= $h($design['design_id']) ?>">
              <button type="submit" class="danger"><?= $h($tr('design.remove')) ?></button>
            </form>
          <?php endif; ?>
          </div>
          <?php endif; ?>
        </article>
        <?php endforeach; ?>
      </div>
      <?php endforeach; ?>
      <?php endif; ?>
    </section>

    <section class="panel card">
      <h2><?= $h($tr('design.upload_own')) ?></h2>
      <p class="muted"><?= $h($tr('design.upload_own_help')) ?></p>
      <form method="post" action="<?= $h($basePath) ?>/kartendesign/hochladen" enctype="multipart/form-data" class="row design-upload">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="scope" value="own">
        <input type="hidden" name="station_id" value="<?= $h($stationIdValue) ?>">
        <label><?= $h($tr('design.name')) ?>
          <input type="text" class="text-input" name="name" maxlength="80" placeholder="<?= $h($tr('design.name_placeholder')) ?>">
        </label>
        <div class="file-field">
          <span class="file-field-label"><?= $h($tr('design.file')) ?> <?= qsl_help_tip('design_upload') ?></span>
          <span class="file-pick">
            <input id="design-file-own" class="file-pick-input" type="file" name="design" accept="image/png,image/jpeg,image/webp" required>
            <label class="button secondary file-pick-button" for="design-file-own"><?= $h($tr('design.file_choose')) ?></label>
            <span class="file-pick-name" data-empty="<?= $h($tr('design.file_none')) ?>"><?= $h($tr('design.file_none')) ?></span>
          </span>
        </div>
        <button type="submit"><?= $h($tr('design.upload_own')) ?></button>
      </form>
    </section>

    <?php if ($isAdmin): ?>
    <section class="panel card">
      <h2><?= $h($tr('design.blank_heading')) ?></h2>
      <p class="muted"><?= $h($tr('design.blank_help')) ?></p>
      <form method="post" action="<?= $h($basePath) ?>/kartendesign/hochladen" enctype="multipart/form-data" class="row design-upload">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="scope" value="blank">
        <input type="hidden" name="station_id" value="<?= $h($stationIdValue) ?>">
        <label><?= $h($tr('design.name')) ?>
          <input type="text" class="text-input" name="name" maxlength="80" placeholder="<?= $h($tr('design.blank_placeholder')) ?>">
        </label>
        <div class="file-field">
          <span class="file-field-label"><?= $h($tr('design.file')) ?> <?= qsl_help_tip('blank_upload') ?></span>
          <span class="file-pick">
            <input id="design-file-blank" class="file-pick-input" type="file" name="design" accept="image/png,image/jpeg,image/webp" required>
            <label class="button secondary file-pick-button" for="design-file-blank"><?= $h($tr('design.file_choose')) ?></label>
            <span class="file-pick-name" data-empty="<?= $h($tr('design.file_none')) ?>"><?= $h($tr('design.file_none')) ?></span>
          </span>
        </div>
        <button type="submit"><?= $h($tr('design.blank_upload')) ?></button>
      </form>
    </section>
    <?php endif; ?>
    <?php qsl_page_help('design'); ?>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
<?php require __DIR__ . '/_file_pick_script.php'; ?>
</body>
</html>
