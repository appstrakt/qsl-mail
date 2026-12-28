<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
require __DIR__ . '/_help.php';
$sections = \QslMail\Help::handbook();
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Handbuch · QSL-Mail</title>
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
          <p>Abläufe von der Anmeldung bis zum Protokoll</p>
        </div>
      </div>
<?php $navCurrent = 'handbook'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <?php qsl_page_help('handbook', false); ?>
    <section class="panel card handbook">
      <h2>Handbuch</h2>
      <p class="muted">Die Abläufe in der Reihenfolge, in der man sie braucht. Kurze Hinweise zu einzelnen Feldern stehen als Fragezeichen auf der jeweiligen Seite.</p>
      <nav class="handbook-toc" aria-label="Abschnitte">
        <ol>
          <?php foreach ($sections as $section): ?>
          <li><a href="#<?= $h($section['id']) ?>"><?= $h($section['title']) ?></a></li>
          <?php endforeach; ?>
        </ol>
      </nav>
      <?php foreach ($sections as $section): ?>
      <section class="handbook-section" id="<?= $h($section['id']) ?>">
        <h3><?= $h($section['title']) ?></h3>
        <?php foreach ($section['paragraphs'] as $paragraph): ?>
        <p><?= $h($paragraph) ?></p>
        <?php endforeach; ?>
      </section>
      <?php endforeach; ?>
    </section>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
