<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$langSwitchPath = '/sicherung';
$langSwitchQuery = ($stationId > 0 ? ['station_id' => (string) $stationId] : []) + (!empty($staged) ? ['pruefung' => (string) $staged_id] : []);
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
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h($tr('backup.title')) ?></title>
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
          <p><?= $h($tr('backup.subtitle')) ?></p>
        </div>
      </div>
<?php $navCurrent = 'backup'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <div class="auth-wide">
      <?php if (!empty($notice)): ?><div class="banner notice" id="backup-notice" role="status"><?= $h($notice) ?></div><?php endif; ?>
      <?php if (!empty($error)): ?><div class="banner error" id="backup-error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <?php qsl_page_help('backup'); ?>

<?php if (!empty($staged)): ?>
      <section class="panel card" id="backup-confirm">
        <h2><?= $h($tr('backup.confirm_heading')) ?></h2>
        <p><?= $h($tr('backup.checked', gmdate('Y-m-d H:i', (int) $staged['created']) . ' UTC', (int) $staged['files'], $size((int) $staged['bytes']))) ?></p>
        <div class="table-wrap">
          <table id="backup-compare">
            <thead><tr><th><?= $h($tr('backup.data')) ?></th><th><?= $h($tr('backup.current')) ?></th><th><?= $h($tr('backup.in_backup')) ?></th></tr></thead>
            <tbody>
<?php foreach ($counts as $key => $count): ?>
              <tr><td><?= $h($tr('backup.count_' . $key)) ?></td><td><?= (int) $count ?></td><td><strong><?= (int) ($staged['counts'][$key] ?? 0) ?></strong></td></tr>
<?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="banner warning backup-warning"><span><?= $h($tr('backup.warning')) ?><?= !empty($with_login) ? ' ' . $h($tr('backup.warning_login')) : '' ?></span></div>
        <form method="post" action="<?= $h($urls['erstellen']) ?>" class="backup-form">
          <?= $csrfField ?? '' ?>
          <div><button type="submit" class="secondary"><?= $h($tr('backup.download_current')) ?></button></div>
        </form>
        <form method="post" action="<?= $h($urls['wiederherstellen']) ?>" class="backup-form" id="backup-restore-form">
          <?= $csrfField ?? '' ?>
          <input type="hidden" name="pruefung" value="<?= $h($staged_id) ?>">
          <label class="inline-check"><input type="checkbox" id="backup-confirm-check" name="bestaetigt" value="1" required> <?= $h($tr('backup.confirm_check')) ?></label>
          <div class="row">
            <button type="submit" class="danger" id="backup-restore"><?= $h($tr('backup.restore_now')) ?></button>
            <button type="submit" class="secondary" id="backup-cancel" formaction="<?= $h($urls['abbrechen']) ?>" formnovalidate><?= $h($tr('backup.cancel')) ?></button>
          </div>
        </form>
      </section>
<?php else: ?>
      <section class="panel card" id="backup-create">
        <h2><?= $h($tr('backup.create_heading')) ?></h2>
        <p><?= $h($tr('backup.create_intro')) ?></p>
        <ul class="backup-list">
          <li><?= $h($tr('backup.inc_db')) ?></li>
          <li><?= $h($tr('backup.inc_cards')) ?></li>
          <li><?= $h($tr('backup.inc_designs')) ?></li>
          <li><?= $h($tr('backup.inc_settings')) ?></li>
        </ul>
        <p class="muted" id="backup-excluded"><?= $h($tr('backup.excluded')) ?></p>
        <p class="muted"><?= $h($tr('backup.sensitive')) ?></p>
        <form method="post" action="<?= $h($urls['erstellen']) ?>" class="backup-form">
          <?= $csrfField ?? '' ?>
          <div><button type="submit" id="backup-download"><?= $h($tr('backup.download')) ?></button></div>
        </form>
      </section>

      <section class="panel card" id="backup-upload">
        <h2><?= $h($tr('backup.restore_heading')) ?></h2>
        <p><?= $h($tr('backup.restore_intro')) ?></p>
        <form method="post" action="<?= $h($urls['pruefen']) ?>" enctype="multipart/form-data" class="backup-form" id="backup-upload-form"
          data-part-url="<?= $h($urls['teil']) ?>" data-chunk="<?= (int) $chunk_bytes ?>" data-progress="<?= $h($tr('backup.progress')) ?>"
          data-checking="<?= $h($tr('backup.checking')) ?>" data-failed="<?= $h($tr('backup.error.upload')) ?>">
          <?= $csrfField ?? '' ?>
          <div class="file-field">
            <span class="file-field-label"><?= $h($tr('backup.file')) ?> <?= qsl_help_tip('backup_file') ?></span>
            <span class="file-pick">
              <input id="backup-file" class="file-pick-input" type="file" name="archive" accept=".zip,application/zip" required>
              <label class="button secondary file-pick-button" for="backup-file"><?= $h($tr('design.file_choose')) ?></label>
              <span class="file-pick-name" data-empty="<?= $h($tr('design.file_none')) ?>"><?= $h($tr('design.file_none')) ?></span>
            </span>
          </div>
          <div><button type="submit" id="backup-check"><?= $h($tr('backup.check')) ?></button></div>
          <p id="backup-progress" class="muted" role="status" hidden></p>
          <div id="backup-upload-error" class="banner error" role="alert" hidden></div>
        </form>
      </section>
<?php endif; ?>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
<?php if (empty($staged)): require __DIR__ . '/_file_pick_script.php'; ?>
  <script>
  (() => {
    const form = document.getElementById('backup-upload-form');
    const input = document.getElementById('backup-file');
    const button = document.getElementById('backup-check');
    const progress = document.getElementById('backup-progress');
    const error = document.getElementById('backup-upload-error');
    const chunk = Number(form.dataset.chunk);
    if (!window.fetch || !window.FormData || !window.crypto) {
      return;
    }
    window.addEventListener('pageshow', () => { button.disabled = false; progress.hidden = true; });
    // Large archives go up in pieces that fit the server's upload limit.
    form.addEventListener('submit', async (event) => {
      const file = input.files[0];
      if (!file || file.size <= chunk) {
        return;
      }
      event.preventDefault();
      error.hidden = true;
      button.disabled = true;
      progress.hidden = false;
      const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
      const csrf = form.querySelector('input[name="csrf_token"]');
      try {
        for (let offset = 0; offset < file.size; offset += chunk) {
          progress.textContent = form.dataset.progress.replace('%d%%', Math.floor(offset * 100 / file.size) + ' %');
          const body = new FormData();
          if (csrf) {
            body.append('csrf_token', csrf.value);
          }
          body.append('upload', id);
          body.append('offset', String(offset));
          body.append('part', file.slice(offset, offset + chunk), 'part');
          const response = await fetch(form.dataset.partUrl, { method: 'POST', body, credentials: 'same-origin' });
          if (!response.ok) {
            const data = await response.json().catch(() => ({}));
            throw new Error(data.error || form.dataset.failed);
          }
        }
      } catch (err) {
        error.textContent = err instanceof TypeError ? form.dataset.failed : err.message;
        error.hidden = false;
        progress.hidden = true;
        button.disabled = false;
        return;
      }
      progress.textContent = form.dataset.checking;
      const field = document.createElement('input');
      field.type = 'hidden';
      field.name = 'upload';
      field.value = id;
      form.appendChild(field);
      input.disabled = true;
      form.submit();
      input.disabled = false;
      field.remove();
    });
  })();
  </script>
<?php endif; ?>
</body>
</html>
