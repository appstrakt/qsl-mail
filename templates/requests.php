<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$langSwitchPath = '/anfragen';
$langSwitchQuery = $stationId > 0 ? ['station_id' => (string) $stationId] : [];
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h($tr('requests.title')) ?></title>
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
          <p><?= $h($tr('requests.subtitle')) ?></p>
        </div>
      </div>
<?php $navCurrent = 'requests'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <div class="auth-wide">
      <?php if (!empty($error)): ?><div class="banner error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
      <?php $hidden = ($csrfField ?? '') . '<input type="hidden" name="station_id" value="' . $stationId . '">'; ?>

      <section class="panel card" id="requests-pending">
        <h2><?= $h($tr('requests.pending', count($pending))) ?></h2>
        <?php if ($pending === []): ?><p class="muted"><?= $h($tr('requests.none')) ?></p><?php endif; ?>
        <?php foreach ($pending as $item): $in = $item['input']; ?>
        <article class="request-item" id="request-<?= (int) $item['id'] ?>">
          <h3><?= qsl_callsign_open((string) $in['call'], (int) ($item['qso_id'] ?? 0), (int) ($item['station_id'] ?? $stationId), '', (int) $item['id']) ?> → <span class="callsign"><?= $h($in['target']) ?></span></h3>
          <p class="muted"><?= $h($tr('requests.reason_' . (in_array($item['reason'], ['already', 'failed'], true) ? $item['reason'] : 'manual'))) ?></p>
          <dl class="request-summary">
            <div><dt><?= $h($tr('requests.logged')) ?></dt><dd><?= $h($item['summary']) ?></dd></div>
            <div><dt><?= $h($tr('requests.entered')) ?></dt><dd><?= $h($in['date'] . ' ' . $in['time'] . ' UTC · ' . $in['freq'] . ' · ' . $in['mode'] . ' · RST ' . $in['rst']) ?></dd></div>
            <div><dt><?= $h($tr('requests.email')) ?></dt><dd class="email-lock-line"><?= $h($in['email']) ?><?= qsl_email_lock(!empty($item['email_locked']), (int) ($item['qso_id'] ?? 0), (int) ($item['station_id'] ?? $stationId), '', (int) $item['id'], ($in['email'] ?? '') !== '') ?></dd></div>
            <div><dt><?= $h($tr('requests.received')) ?></dt><dd><?= $h(gmdate('Y-m-d H:i', $item['submitted_at'])) ?> UTC</dd></div>
          </dl>
          <?php if ($item['upload_name'] !== ''): $src = $basePath . '/anfragen/' . (int) $item['id'] . '/karte'; ?>
          <a href="<?= $h($src) ?>" target="_blank" rel="noopener"><img class="preview request-upload" src="<?= $h($src) ?>" alt="<?= $h($tr('requests.upload_alt', $in['call'])) ?>"></a>
          <p class="muted request-tnx-hint"><?= $h($tr('requests.tnx_hint')) ?></p>
          <?php else: ?>
          <p class="muted"><?= $h($tr('requests.no_upload')) ?></p>
          <?php endif; ?>
          <div class="row request-actions">
            <form method="post" action="<?= $h($basePath) ?>/anfragen/senden" class="row">
              <?= $hidden ?><input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
              <label><?= $h($tr('overview.design')) ?>
                <select name="design" required>
                  <?php foreach ($item['designs']['choices'] as $choice): ?>
                  <option value="<?= $h($choice['key']) ?>"<?= (string) $choice['key'] === $item['designs']['key'] ? ' selected' : '' ?>><?= $h(!empty($choice['copy']) ? $tr('design.copy_option', (string) $choice['name']) : $choice['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <button type="submit"><?= $h($tr('requests.send')) ?></button>
            </form>
            <form method="post" action="<?= $h($basePath) ?>/anfragen/ablehnen" onsubmit="return confirm(<?= $h(json_encode($tr('requests.reject_confirm'), JSON_UNESCAPED_UNICODE)) ?>)">
              <?= $hidden ?><input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
              <button type="submit" class="danger"><?= $h($tr('requests.reject')) ?></button>
            </form>
          </div>
        </article>
        <?php endforeach; ?>
      </section>

      <section class="panel card" id="requests-auto">
        <h2><?= $h($tr('requests.auto')) ?></h2>
        <?php if (empty($enabled)): ?><div class="banner warning"><?= $h($tr('requests.system_off')) ?></div><?php endif; ?>
        <p><?= $h($tr('requests.public')) ?> <a href="<?= $h($basePath) ?>/request"><?= $h($public_url) ?></a></p>
        <p class="muted"><?= $h($tr('requests.auto_help')) ?> <a href="<?= $h($basePath) ?>/kartendesign<?= $h($stationQuery) ?>"><?= $h($tr('nav.design')) ?></a></p>
        <form method="post" action="<?= $h($basePath) ?>/anfragen/automatik" class="request-settings">
          <?= $hidden ?>
          <label class="inline-check"><input type="checkbox" name="enabled" value="1"<?= !empty($auto) ? ' checked' : '' ?>> <?= $h($tr('requests.auto_label')) ?></label>
          <div><button type="submit"><?= $h($tr('requests.save')) ?></button></div>
        </form>
      </section>

      <?php if (!empty($is_admin)): ?>
      <section class="panel card" id="requests-admin">
        <h2><?= $h($tr('requests.admin')) ?></h2>
        <p class="muted"><?= $h($tr('requests.admin_help')) ?></p>
        <form method="post" action="<?= $h($basePath) ?>/anfragen/system" class="request-settings">
          <?= $hidden ?>
          <label class="inline-check"><input type="checkbox" name="enabled" value="1"<?= !empty($enabled) ? ' checked' : '' ?>> <?= $h($tr('requests.admin_label')) ?></label>
          <label><?= $h($tr('requests.tolerance')) ?>
            <input type="number" class="text-input" name="tolerance" min="0" max="<?= \QslMail\QslRequest::MAX_TOLERANCE ?>" step="1" value="<?= (int) $tolerance ?>" required>
          </label>
          <div><button type="submit"><?= $h($tr('requests.save')) ?></button></div>
        </form>
      </section>
      <section class="panel card" id="landing-teaser-admin">
        <h2><?= $h($tr('teaser.admin')) ?></h2>
        <p class="muted"><?= $h($tr('teaser.help')) ?></p>
        <form method="post" action="<?= $h($basePath) ?>/anfragen/teaser" class="request-settings">
          <?= $hidden ?>
          <label class="inline-check"><input type="checkbox" name="enabled" value="1"<?= !empty($teaser_enabled) ? ' checked' : '' ?>> <?= $h($tr('teaser.label')) ?></label>
          <label class="landing-teaser-url"><?= $h($tr('teaser.url')) ?>
            <input type="url" class="text-input" name="url" maxlength="500" value="<?= $h($teaser_url ?? '') ?>" placeholder="<?= $h(\QslMail\LandingTeaser::DEFAULT_URL) ?>" aria-describedby="landing-teaser-url-help">
          </label>
          <p class="muted" id="landing-teaser-url-help"><?= $h($tr('teaser.url_help')) ?></p>
          <div><button type="submit"><?= $h($tr('requests.save')) ?></button></div>
        </form>
      </section>
      <?php endif; ?>

      <?php if ($done !== []): ?>
      <section class="panel card" id="requests-done">
        <h2><?= $h($tr('requests.done')) ?></h2>
        <div class="table-wrap"><table>
          <thead><tr><th><?= $h($tr('requests.call')) ?></th><th>QSO</th><th><?= $h($tr('requests.email')) ?></th><th><?= $h($tr('requests.status')) ?></th></tr></thead>
          <tbody>
          <?php foreach ($done as $item): ?>
          <tr><td><?= qsl_callsign_open((string) $item['input']['call'], (int) ($item['qso_id'] ?? 0), (int) ($item['station_id'] ?? $stationId), (string) ($item['send_token'] ?? ''), (int) $item['id']) ?></td><td><?= $h($item['summary']) ?></td><td class="email-lock-line"><?= $h($item['input']['email']) ?><?= qsl_email_lock(!empty($item['email_locked']), (int) ($item['qso_id'] ?? 0), (int) ($item['station_id'] ?? $stationId), (string) ($item['send_token'] ?? ''), (int) $item['id'], ($item['input']['email'] ?? '') !== '') ?></td><td><?= $h($tr('requests.status_' . $item['status'])) ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      </section>
      <?php endif; ?>
      <?php qsl_page_help('requests'); ?>
    </div>
  </main>
<?php require __DIR__ . '/_callsign_popup.php'; ?>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
