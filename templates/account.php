<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
$user = isset($authUser) && $authUser instanceof \QslMail\AuthUser ? $authUser : null;
$minLength = (int) ($min_length ?? 8);
$mustChange = !empty($must_change);
$requireCurrent = !empty($require_current_password);
$tokenState = (string) ($token_state ?? 'none');
$contactEmail = (string) ($contact_email ?? '');
$notifyMode = (string) ($notify_mode ?? \QslMail\Store::NOTIFY_NONE);
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$langSwitchPath = '/konto';
$langSwitchQuery = $stationId > 0 ? ['station_id' => (string) $stationId] : [];
$scopeCodes = static fn(array $scopes): string => implode(', ', array_map(static fn(string $s): string => '<code>' . $h($s) . '</code>', $scopes));
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title><?= $h($tr('account.title')) ?></title>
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
          <p><?= $h($tr('account.subtitle')) ?></p>
        </div>
      </div>
<?php $navCurrent = 'account'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <div class="auth-page account-page">
      <?php if ($mustChange): ?><div class="banner error" role="alert"><?= $h($tr('account.must_change')) ?></div><?php endif; ?>
      <?php if (!empty($error)): ?><div class="banner error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
      <section class="panel card account-split">
        <div class="account-copy">
          <h2><?= $h($tr('account.heading')) ?> <?= qsl_help_tip('account_private') ?></h2>
          <p class="muted"><?= $h($tr('account.private')) ?></p>
        </div>
        <div class="account-fields">
<?php if ($user !== null): ?>
          <p><?= $h($tr('account.signed_in')) ?><strong class="username"><?= $h($user->username) ?></strong> · <?= $h(\QslMail\AuthUser::roleLabel($user->role)) ?></p>
<?php endif; ?>
        </div>
      </section>
<?php if (!$mustChange): ?>
      <section class="panel card account-split" id="konto-email">
        <div class="account-copy">
          <h2><?= $h($tr('account.email')) ?> <?= qsl_help_tip('account_email') ?></h2>
          <p class="muted" id="email-help"><?= $h($tr('account.email_help')) ?></p>
        </div>
        <div class="account-fields">
          <form class="auth-form" method="post" action="<?= $h($basePath) ?>/konto/email<?= $h($stationQuery) ?>">
            <?= $csrfField ?? '' ?>
            <label><?= $h($tr('account.email_label')) ?>
              <span class="auth-field">
                <?php $authIcon = 'envelope'; require __DIR__ . '/_auth_icon.php'; ?>
                <input type="email" name="email" class="text-input" value="<?= $h($contactEmail) ?>" maxlength="254" autocomplete="email" aria-describedby="email-help">
              </span>
            </label>
            <fieldset class="notify-choice">
              <legend><?= $h($tr('account.notify')) ?></legend>
              <label class="inline-select"><input type="radio" name="notify_mode" value="<?= $h(\QslMail\Store::NOTIFY_NONE) ?>"<?= $notifyMode === \QslMail\Store::NOTIFY_NONE ? ' checked' : '' ?>> <?= $h($tr('account.notify_none')) ?></label>
              <label class="inline-select"><input type="radio" name="notify_mode" value="<?= $h(\QslMail\Store::NOTIFY_IMMEDIATE) ?>"<?= $notifyMode === \QslMail\Store::NOTIFY_IMMEDIATE ? ' checked' : '' ?>> <?= $h($tr('account.notify_immediate')) ?></label>
              <label class="inline-select"><input type="radio" name="notify_mode" value="<?= $h(\QslMail\Store::NOTIFY_DAILY) ?>"<?= $notifyMode === \QslMail\Store::NOTIFY_DAILY ? ' checked' : '' ?>> <?= $h($tr('account.notify_daily')) ?></label>
            </fieldset>
            <div class="row actions">
              <button type="submit"><?= $h($tr('account.email_save')) ?></button>
            </div>
          </form>
        </div>
      </section>
      <section class="panel card account-split" id="eigenes-qth">
        <div class="account-copy">
          <h2><?= $h($tr('account.qth')) ?> <?= qsl_help_tip('account_qth') ?></h2>
          <p class="muted" id="qth-help"><?= $h($tr('account.qth_help')) ?></p>
        </div>
        <div class="account-fields">
<?php if (!is_array($qth_stations ?? null)): ?>
          <p class="muted"><?= $h($tr('account.qth_unavailable')) ?></p>
<?php elseif ($qth_stations === []): ?>
          <p class="muted"><?= $h($tr('account.qth_no_stations')) ?></p>
<?php else: ?>
<?php foreach ($qth_stations as $qthRow): $qthId = (int) $qthRow['id']; ?>
          <form class="auth-form qth-station" id="qth-station-<?= $qthId ?>" method="post" action="<?= $h($basePath) ?>/konto/qth<?= $h($stationQuery) ?>">
            <?= $csrfField ?? '' ?>
            <input type="hidden" name="qth_station" value="<?= $qthId ?>">
            <div>
              <h3><span class="callsign"><?= $h($qthRow['callsign']) ?></span><?= $qthRow['name'] !== '' ? ' · ' . $h($qthRow['name']) : '' ?> <span class="muted">(<?= $h($tr('account.qth_station_id', $qthId)) ?>)</span></h3>
              <p class="qth-wavelog"><?= $h($tr('account.qth_wavelog')) ?> <?= $qthRow['wavelog'] !== '' ? '<strong>' . $h($qthRow['wavelog']) . '</strong>' : '<span class="muted">' . $h($tr('account.qth_wavelog_missing')) . '</span>' ?></p>
              <p class="qth-effective"><?= $h($tr('account.qth_effective')) ?> <?php if ($qthRow['effective'] !== ''): ?><strong><?= $h($qthRow['effective']) ?></strong> <span class="muted">(<?= $h($tr($qthRow['uses_own'] ? 'account.qth_from_own' : 'account.qth_from_wavelog')) ?>)</span><?php else: ?><span class="muted"><?= $h($tr('account.qth_none')) ?></span><?php endif; ?></p>
            </div>
            <label><?= $h($tr('account.qth_label')) ?>
              <span class="auth-field">
                <?php $authIcon = 'location'; require __DIR__ . '/_auth_icon.php'; ?>
                <input type="text" id="qth-<?= $qthId ?>" name="qth" class="text-input" value="<?= $h($qthRow['own']) ?>" maxlength="<?= \QslMail\Application::MAX_QTH_LENGTH ?>" placeholder="<?= $h($tr('account.qth_placeholder')) ?>" autocomplete="off" aria-describedby="qth-help">
              </span>
            </label>
            <label class="qth-replace"><input type="checkbox" name="qth_replace" value="1"<?= $qthRow['replace'] ? ' checked' : '' ?>> <?= $h($tr('account.qth_replace')) ?></label>
            <div class="row actions">
              <button type="submit"><?= $h($tr('account.qth_save')) ?></button>
            </div>
          </form>
<?php endforeach; ?>
<?php endif; ?>
        </div>
      </section>
<?php endif; ?>
<?php if (!empty($manages_passwords)): ?>
      <section class="panel card account-split">
        <div class="account-copy">
          <h2><?= $h($mustChange && !$requireCurrent ? $tr('account.set_password') : $tr('account.change_password')) ?> <?= qsl_help_tip(!empty($wavelog_user) ? 'account_wavelog_password' : 'account_password') ?></h2>
<?php if (!empty($wavelog_user)): ?>
          <p class="muted"><?= $h($tr('account.wavelog_password')) ?></p>
<?php endif; ?>
        </div>
        <div class="account-fields">
          <form class="auth-form" method="post" action="<?= $h($basePath) ?>/konto/passwort">
            <?= $csrfField ?? '' ?>
            <input type="text" name="username" value="<?= $h($user?->username ?? '') ?>" autocomplete="username" hidden>
<?php if ($requireCurrent): ?>
            <label><?= $h($tr('account.current')) ?>
              <span class="auth-field">
                <?php $authIcon = 'lock'; require __DIR__ . '/_auth_icon.php'; ?>
                <input type="password" name="current_password" class="text-input" autocomplete="current-password" maxlength="1024" required>
              </span>
            </label>
<?php endif; ?>
            <label><?= $h($tr('account.new', $minLength)) ?>
              <span class="auth-field">
                <?php $authIcon = 'lock'; require __DIR__ . '/_auth_icon.php'; ?>
                <input type="password" name="new_password" class="text-input" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
              </span>
            </label>
            <label><?= $h($tr('account.repeat')) ?>
              <span class="auth-field">
                <?php $authIcon = 'lock'; require __DIR__ . '/_auth_icon.php'; ?>
                <input type="password" name="new_password_repeat" class="text-input" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
              </span>
            </label>
            <div class="row actions">
              <button type="submit"><?= $h($mustChange && !$requireCurrent ? $tr('account.set_password') : $tr('account.change_password')) ?></button>
            </div>
          </form>
        </div>
      </section>
<?php endif; ?>
<?php if (!$mustChange): ?>
      <section class="panel card account-split" id="wavelog-token">
        <div class="account-copy">
          <h2><?= $h($tr('account.token')) ?> <?= qsl_help_tip('token') ?></h2>
          <p class="muted"><?= $h($tr('account.token_help')) ?></p>
          <p class="muted"><?= sprintf($h($tr('account.token_scopes')), $scopeCodes(\QslMail\Application::REQUIRED_TOKEN_SCOPES), $scopeCodes(\QslMail\Application::OPTIONAL_TOKEN_SCOPES)) ?></p>
        </div>
        <div class="account-fields">
          <p class="token-status"><?= $h($tr('account.status')) ?>
<?php if ($tokenState === 'stored'): ?>
            <strong><?= $h($tr('account.stored')) ?></strong><?= $h($tr('account.stored_hint', (string) ($token_hint ?? ''), ($token_owner ?? '') !== '' ? $tr('account.owner', (string) $token_owner) : '', ($token_saved_utc ?? '') !== '' ? $tr('account.saved_at', (string) $token_saved_utc) : '')) ?>
<?php elseif ($tokenState === 'config'): ?>
            <strong><?= $h($tr('account.config')) ?></strong><?= $h($tr('account.config_help')) ?>
<?php elseif ($tokenState === 'invalid'): ?>
            <strong><?= $h($tr('account.invalid')) ?></strong><?= $h($tr('account.invalid_help')) ?>
<?php elseif ($tokenState === 'undecryptable'): ?>
            <strong><?= $h($tr('account.unreadable')) ?></strong><?= $h($tr('account.unreadable_help')) ?>
<?php else: ?>
            <strong><?= $h($tr('account.missing')) ?></strong><?= $h($tr('account.missing_help')) ?>
<?php endif; ?>
          </p>
          <form class="auth-form" method="post" action="<?= $h($basePath) ?>/konto/token">
            <?= $csrfField ?? '' ?>
            <label><?= $h(in_array($tokenState, ['stored', 'config'], true) ? $tr('account.replace_token') : $tr('account.save_token')) ?>
              <span class="auth-field">
                <?php $authIcon = 'key'; require __DIR__ . '/_auth_icon.php'; ?>
                <input type="password" name="wavelog_token" class="text-input" autocomplete="off" spellcheck="false" maxlength="210" placeholder="wl2_…" required>
              </span>
            </label>
            <div class="row actions">
              <button type="submit"><?= $h($tr('account.check_save')) ?></button>
            </div>
          </form>
<?php if (in_array($tokenState, ['stored', 'config'], true)): ?>
          <form method="post" action="<?= $h($basePath) ?>/konto/token/pruefen<?= $h($stationQuery) ?>">
            <?= $csrfField ?? '' ?>
            <div class="row actions">
              <button type="submit" class="secondary"><?= $h($tr('account.check')) ?></button>
            </div>
          </form>
<?php endif; ?>
<?php if (!empty($sync_toggle)): ?>
          <p class="muted"><?= $h(!empty($sync_disabled) ? $tr('account.sync_off_help') : $tr('account.sync_on_help')) ?> <?= qsl_help_tip(!empty($sync_disabled) ? 'account_sync_off' : 'account_sync_on') ?></p>
          <form method="post" action="<?= $h($basePath) ?>/konto/sync<?= $h($stationQuery) ?>">
            <?= $csrfField ?? '' ?>
            <input type="hidden" name="sync" value="<?= !empty($sync_disabled) ? 'an' : 'aus' ?>">
            <div class="row actions">
              <button type="submit" class="<?= !empty($sync_disabled) ? '' : 'secondary' ?>"><?= $h($tr(!empty($sync_disabled) ? 'account.sync_enable' : 'account.sync_disable')) ?></button>
            </div>
          </form>
<?php endif; ?>
        </div>
      </section>
<?php endif; ?>
<?php if (empty($manages_passwords)): ?>
      <section class="panel card account-split">
        <div class="account-copy">
          <p class="muted"><?= $h($tr('account.password_external')) ?> <?= qsl_help_tip('account_password_external') ?></p>
        </div>
        <div class="account-fields"></div>
      </section>
<?php endif; ?>
<?php if (!$mustChange): ?>
      <section class="panel card account-split" id="karten-export">
        <div class="account-copy">
          <h2><?= $h($tr('account.export')) ?> <?= qsl_help_tip('account_export') ?></h2>
          <p class="muted"><?= $h($tr('account.export_help')) ?></p>
        </div>
        <div class="account-fields">
<?php if (!empty($zip_available)): ?>
          <p><a class="button" href="<?= $h($basePath) ?>/konto/export"><?= $h($tr('account.export_download')) ?></a></p>
<?php else: ?>
          <p class="muted"><?= $h($tr('account.export_unavailable')) ?></p>
<?php endif; ?>
        </div>
      </section>
      <section class="panel card account-split" id="konto-loeschen">
        <div class="account-copy">
          <h2><?= $h($tr('account.delete')) ?> <?= qsl_help_tip('account_delete') ?></h2>
<?php if (!empty($last_admin)): ?>
          <p class="muted"><?= $h($tr('account.error.letzter-admin')) ?></p>
<?php else: ?>
          <p class="muted"><?= $h($tr('account.delete_help')) ?></p>
<?php endif; ?>
        </div>
        <div class="account-fields">
<?php if (empty($last_admin)): ?>
          <form method="post" action="<?= $h($basePath) ?>/konto/loeschen" id="konto-loeschen-form">
            <?= $csrfField ?? '' ?>
            <label class="inline-select"><input type="checkbox" name="bestaetigt" value="1" id="konto-loeschen-check" required> <?= $h($tr('account.delete_check')) ?></label>
            <noscript>
              <label class="inline-select"><input type="checkbox" name="karten_exportiert" value="1" required> <?= $h($tr('account.delete_export_check')) ?></label>
            </noscript>
            <div class="row actions">
              <button type="submit" class="danger" id="konto-loeschen-btn" disabled><?= $h($tr('account.delete')) ?></button>
            </div>
            <noscript>
              <style>#konto-loeschen-btn { display: none; }</style>
              <div class="row actions">
                <button type="submit" class="danger"><?= $h($tr('account.delete')) ?></button>
              </div>
            </noscript>
          </form>
<?php endif; ?>
        </div>
      </section>
<?php endif; ?>
      <?php qsl_page_help('account'); ?>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
<?php if (!$mustChange && empty($last_admin)): ?>
  <script>
    (function () {
      var form = document.getElementById('konto-loeschen-form');
      var box = document.getElementById('konto-loeschen-check');
      var btn = document.getElementById('konto-loeschen-btn');
      if (!form || !box || !btn) {
        return;
      }
      var exportAsk = <?= json_encode($tr('account.delete_export_ask'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      var deleteAsk = <?= json_encode($tr('account.delete_confirm'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      function syncDeleteButton() {
        btn.disabled = !box.checked;
      }
      box.addEventListener('change', syncDeleteButton);
      syncDeleteButton();
      form.addEventListener('submit', function (event) {
        if (!box.checked) {
          event.preventDefault();
          return;
        }
        if (!window.confirm(exportAsk) || !window.confirm(deleteAsk)) {
          event.preventDefault();
          return;
        }
        var exported = form.querySelector('input[name="karten_exportiert"]');
        if (!exported) {
          exported = document.createElement('input');
          exported.type = 'hidden';
          exported.name = 'karten_exportiert';
          form.appendChild(exported);
        }
        exported.value = '1';
      });
    })();
  </script>
<?php endif; ?>
</body>
</html>
