<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$langSwitchPath = '/posteingang';
$langSwitchQuery = $stationId > 0 ? ['station_id' => (string) $stationId] : [];
$size = static function (int $bytes) use ($htmlLang): string {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $value = (float) $bytes;
    $unit = 0;
    while ($value >= 1024 && $unit < 4) {
        $value /= 1024;
        $unit++;
    }
    $text = number_format($value, $unit === 0 ? 0 : 1, $htmlLang === 'de' ? ',' : '.', $htmlLang === 'de' ? '.' : ',');
    return $text . ' ' . $units[$unit];
};
$keep = static fn(string $role, int $days): string => $days > 0 ? $tr('inbox.keep_days', $days) : $tr('inbox.keep_forever');
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h($tr('inbox.title')) ?></title>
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
          <p><?= $h($tr('inbox.subtitle')) ?></p>
        </div>
      </div>
<?php require __DIR__ . '/_lang_switch.php'; ?>
<?php $navCurrent = 'inbox'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <div class="auth-wide">
      <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
      <?php qsl_page_help('inbox'); ?>

      <section class="panel card" id="inbox-switch">
        <h2><?= $h($tr('inbox.heading')) ?></h2>
        <p class="muted"><?= $h($tr('inbox.intro')) ?></p>
<?php if (empty($configured)): ?>
        <p id="inbox-state"><?= $h($tr('inbox.unconfigured')) ?></p>
<?php else: ?>
        <p id="inbox-state">
          <span class="log-badge <?= $active ? 'log-badge-wavelog' : 'log-badge-sent' ?>"><?= $h($tr($active ? 'inbox.on' : 'inbox.off')) ?></span>
          <?= $h($tr('inbox.reply_addr', $reply_addr)) ?>
        </p>
        <p class="muted"><?= $h($tr('inbox.off_hint')) ?></p>
        <form method="post" action="<?= $h($basePath) ?>/posteingang">
          <?= $csrfField ?? '' ?>
          <input type="hidden" name="enabled" value="<?= $active ? '0' : '1' ?>">
          <input type="hidden" name="station_id" value="<?= $stationId ?>">
          <button type="submit" id="inbox-toggle"<?= $active ? ' class="secondary"' : '' ?>><?= $h($tr($active ? 'inbox.turn_off' : 'inbox.turn_on')) ?></button>
        </form>
<?php endif; ?>
      </section>

<?php if (!empty($configured)): ?>
      <section class="panel card" id="inbox-usage">
        <h2><?= $h($tr('inbox.usage')) ?></h2>
<?php if (!empty($usage_failed)): ?>
        <div class="banner error" role="alert"><?= $h($tr('inbox.usage_failed')) ?></div>
<?php else: ?>
<?php if ($usage['quota'] !== null): $percent = (int) round($usage['quota']['used'] * 100 / $usage['quota']['limit']); ?>
        <p id="inbox-quota"><?= $h($tr('inbox.quota', $size($usage['quota']['used']), $size($usage['quota']['limit']), $percent)) ?></p>
        <progress max="100" value="<?= min(100, $percent) ?>" style="width:100%" aria-labelledby="inbox-quota"></progress>
<?php else: ?>
        <p id="inbox-quota" class="muted"><?= $h($tr('inbox.no_quota')) ?></p>
<?php endif; ?>
<?php endif; ?>
        <div class="table-wrap">
          <table id="inbox-folders">
            <thead>
              <tr>
                <th><?= $h($tr('inbox.folder')) ?></th>
<?php if ($usage !== null): ?>
                <th><?= $h($tr('inbox.messages')) ?></th>
                <th><?= $h($tr('inbox.size')) ?></th>
<?php endif; ?>
                <th><?= $h($tr('inbox.retention')) ?></th>
              </tr>
            </thead>
            <tbody>
<?php foreach ($folders as $role => [$folderName, $days]): ?>
              <tr>
                <td><strong><?= $h($folderName) ?></strong><div class="muted"><?= $h($tr('inbox.role_' . $role)) ?></div></td>
<?php if ($usage !== null): $measured = array_column($usage['folders'], 'usage', 'role')[$role] ?? null; ?>
<?php if ($measured === null): ?>
                <td colspan="2" class="muted"><?= $h($tr('inbox.folder_missing')) ?></td>
<?php else: ?>
                <td class="nowrap"><?= (int) $measured['count'] ?></td>
                <td class="nowrap"><?= $h($size($measured['bytes'])) ?></td>
<?php endif; ?>
<?php endif; ?>
                <td><?= $h($keep($role, $days)) ?></td>
              </tr>
<?php endforeach; ?>
<?php if ($usage !== null): ?>
              <tr>
                <td><strong><?= $h($tr('inbox.total')) ?></strong></td>
                <td class="nowrap"><strong><?= (int) $usage['count'] ?></strong></td>
                <td class="nowrap"><strong><?= $h($size($usage['bytes'])) ?></strong></td>
                <td></td>
              </tr>
<?php endif; ?>
            </tbody>
          </table>
        </div>
        <p class="muted"><?= $h($tr('inbox.retention_hint')) ?></p>
        <p><a class="button secondary" href="<?= $h($basePath) ?>/posteingang<?= $h($stationQuery) ?>"><?= $h($tr('inbox.refresh')) ?></a></p>
      </section>
<?php endif; ?>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
