<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
require __DIR__ . '/_i18n.php';
$langSwitchPath = '/cookies';
$langSwitchQuery = $stationId > 0 ? ['station_id' => (string) $stationId] : [];
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h($tr('cookies.title')) ?></title>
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
          <p><?= $h($tr('cookies.subtitle')) ?></p>
        </div>
      </div>
<?php require __DIR__ . '/_lang_switch.php'; ?>
    </div>
  </header>
  <main>
    <section class="panel card">
      <h2><?= $h($tr('cookies.heading')) ?></h2>
      <p><?= $h($tr('cookies.intro')) ?></p>
      <h3><?= $h($tr('cookies.necessary_heading')) ?></h3>
      <ul>
        <li><?= $h($tr('cookies.session')) ?></li>
        <li><?= $h($tr('cookies.csrf')) ?></li>
        <li><?= $h($tr('cookies.consent')) ?></li>
      </ul>
      <h3><?= $h($tr('cookies.optional_heading')) ?></h3>
      <ul>
        <li><?= $h($tr('cookies.language')) ?></li>
      </ul>
      <p class="muted"><?= $h($tr('cookies.none_other')) ?></p>
      <form method="post" action="<?= $h($basePath) ?>/cookies">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="weiter" value="/cookies">
        <div class="row actions">
          <button type="submit" name="wahl" value="notwendig" class="secondary"><?= $h($tr('cookies.necessary')) ?></button>
          <button type="submit" name="wahl" value="alle"><?= $h($tr('cookies.all')) ?></button>
        </div>
      </form>
    </section>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
