<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>QSL-Empfang bestätigen</title>
  <link rel="stylesheet" href="<?= $h($assetBase) ?>/static/app.css">
</head>
<body>
  <header>
    <h1>QSL-Empfang bestätigen</h1>
    <p>Confirm QSL receipt</p>
  </header>
  <main class="confirm-card">
    <?php if (!empty($error)): ?><div class="banner error"><?= $h($error) ?></div><?php endif; ?>
    <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>

    <?php if (!empty($record)): ?>
    <section class="panel">
      <p>Karte für <strong><?= $h($record['callsign']) ?></strong>.</p>
      <img class="preview card-a6<?= !empty($card_portrait) ? ' card-a6-portrait' : '' ?>" src="<?= $h($basePath) ?>/bestaetigen/<?= $h($record['token']) ?>/karte" alt="QSL-Karte">
      <?php if (!empty($record['confirmed_at'])): ?>
        <p>Der Empfang ist bestätigt.</p>
      <?php endif; ?>
      <?php if (!empty($record['uploaded_at'])): ?>
        <p>Eine Gegenkarte wurde hochgeladen.</p>
        <img class="preview" src="<?= $h($basePath) ?>/uploads/<?= $h($record['token']) ?>" alt="Hochgeladene QSL-Karte">
      <?php endif; ?>
      <form method="post" action="<?= $h($basePath) ?>/bestaetigen/<?= $h($record['token']) ?>" enctype="multipart/form-data">
        <label>Eigene QSL-Karte (optional)
          <input type="file" name="card" accept="image/png,image/jpeg,image/webp">
        </label>
        <p style="margin-top:1rem">
          <button type="submit">
            <?= !empty($record['confirmed_at']) ? 'Karte hochladen' : 'Empfang bestätigen' ?>
          </button>
        </p>
      </form>
    </section>
    <?php endif; ?>
  </main>
</body>
</html>
