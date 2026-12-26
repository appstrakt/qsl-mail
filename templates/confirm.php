<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$previewMode = !empty($preview_mode);
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
$cardUrl = isset($card_url) && is_string($card_url) && $card_url !== ''
    ? $card_url
    : ($basePath . '/bestaetigen/' . ($record['token'] ?? '') . '/karte');
$formAction = isset($form_action) && is_string($form_action) && $form_action !== ''
    ? $form_action
    : ($basePath . '/bestaetigen/' . ($record['token'] ?? ''));
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $previewMode ? 'Vorschau · ' : '' ?>QSL-Empfang bestätigen</title>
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
      <?php if ($previewMode && !empty($sample_fields) && is_array($sample_fields)): ?>
      <p class="muted" style="margin-top:-0.4rem;font-size:0.9rem;">
        Beispiel-QSO: <?= $h($sample_fields['date_utc'] ?? '') ?> <?= $h($sample_fields['time_utc'] ?? '') ?> UTC
        · <?= $h($sample_fields['band_mhz'] ?? '') ?> MHz
        · <?= $h($sample_fields['mode'] ?? '') ?>
        · RST <?= $h($sample_fields['rst'] ?? '') ?>
      </p>
      <?php endif; ?>
      <img class="preview card-a6<?= !empty($card_portrait) ? ' card-a6-portrait' : '' ?>" src="<?= $h($cardUrl) ?>" alt="QSL-Karte">
      <?php if (!empty($record['confirmed_at'])): ?>
        <p>Der Empfang ist bestätigt.</p>
      <?php endif; ?>
      <?php if (!empty($record['uploaded_at'])): ?>
        <p>Eine Gegenkarte wurde hochgeladen.</p>
        <img class="preview" src="<?= $h($basePath) ?>/uploads/<?= $h($record['token']) ?>" alt="Hochgeladene QSL-Karte">
      <?php endif; ?>
      <form method="post" action="<?= $h($formAction) ?>" enctype="multipart/form-data">
        <label>Eigene QSL-Karte (optional)
          <input type="file" name="card" accept="image/png,image/jpeg,image/webp">
        </label>
        <p class="row actions" style="margin-top:1rem">
          <button type="submit">
            <?= !empty($record['confirmed_at']) ? 'Karte hochladen' : 'Empfang bestätigen' ?>
          </button>
          <?php if ($previewMode): ?>
          <a class="button secondary" href="<?= $h($basePath) ?>/vorlagen<?= $h($stationQuery) ?>">Zurück zu den E-Mail-Vorlagen</a>
          <?php endif; ?>
        </p>
      </form>
    </section>
    <?php endif; ?>
  </main>
</body>
</html>
