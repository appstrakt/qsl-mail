<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$stationId = (int) ($station_id ?? 0);
$stationQuery = $stationId > 0 ? '?station_id=' . $stationId : '';
$users = is_array($users ?? null) ? $users : [];
$authLog = is_array($auth_log ?? null) ? $auth_log : [];
$minLength = (int) ($min_length ?? 12);
$me = isset($authUser) && $authUser instanceof \QslMail\AuthUser ? $authUser : null;
$wavelogMode = ($auth_mode ?? '') === \QslMail\Auth::MODE_WAVELOG;
$wavelogUsers = is_array($wavelog_users ?? null) ? $wavelog_users : [];
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$langSwitchPath = '/benutzer';
$langSwitchQuery = $stationId > 0 ? ['station_id' => (string) $stationId] : [];
$eventLabel = static function (string $event) use ($tr): string {
    $key = 'event.' . $event;
    $label = $tr($key);
    return $label === $key ? $event : $label;
};
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title><?= $h($tr('users.title')) ?></title>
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
          <p><?= $h($wavelogMode ? $tr('users.subtitle_wavelog') : $tr('users.subtitle')) ?></p>
        </div>
      </div>
<?php $navCurrent = 'users'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <div class="auth-wide">
      <?php if (!empty($error)): ?><div class="banner error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>

<?php if ($wavelogMode): ?>
      <section class="panel card">
        <h2><?= $h($tr('users.wavelog_heading')) ?></h2>
        <p class="muted"><?= $h($tr('users.wavelog_help')) ?></p>
<?php if ($wavelogUsers === []): ?>
        <p class="muted"><?= $h($tr('users.nobody')) ?></p>
<?php else: ?>
        <div class="table-scroll">
          <table id="wavelog-users-table">
            <thead>
              <tr>
                <th><?= $h($tr('users.callsign')) ?></th>
                <th><?= $h($tr('users.wavelog_id')) ?></th>
                <th><?= $h($tr('users.role')) ?></th>
                <th><?= $h($tr('users.first_login')) ?></th>
                <th><?= $h($tr('users.last_login')) ?></th>
                <th><?= $h($tr('users.logins')) ?></th>
                <th><?= $h($tr('users.password')) ?></th>
              </tr>
            </thead>
            <tbody>
<?php foreach ($wavelogUsers as $wlUser): ?>
              <tr>
                <td class="nowrap"><strong class="callsign"><?= $h($wlUser['callsign']) ?></strong><?= $me !== null && $me->ref === (string) $wlUser['user_id'] ? ' <span class="muted">' . $h($tr('users.own')) . '</span>' : '' ?></td>
                <td class="nowrap"><?= $h($wlUser['user_id']) ?></td>
                <td class="nowrap"><?= $h(\QslMail\AuthUser::roleLabel($wlUser['role'])) ?></td>
                <td class="nowrap"><?= $h($wlUser['first_login_utc']) ?></td>
                <td class="nowrap"><?= $h($wlUser['last_login_utc']) ?></td>
                <td class="nowrap"><?= $h($wlUser['login_count']) ?></td>
                <td class="nowrap"><?= $h($tr('users.password_wavelog')) ?></td>
              </tr>
<?php endforeach; ?>
            </tbody>
          </table>
        </div>
<?php endif; ?>
      </section>
<?php else: ?>
      <section class="panel card">
        <h2><?= $h($tr('users.heading')) ?></h2>
        <div class="table-scroll">
          <table id="users-table">
            <thead>
              <tr>
                <th><?= $h($tr('users.username')) ?></th>
                <th><?= $h($tr('users.role')) ?> <?= qsl_help_tip('role') ?></th>
                <th><?= $h($tr('users.status')) ?></th>
                <th><?= $h($tr('users.last_login')) ?></th>
                <th><?= $h($tr('users.actions')) ?></th>
              </tr>
            </thead>
            <tbody>
<?php foreach ($users as $user): ?>
<?php $isSelf = $me !== null && (string) $user['id'] === $me->ref; ?>
              <tr>
                <td class="nowrap"><strong class="username"><?= $h($user['username']) ?></strong><?= $isSelf ? ' <span class="muted">' . $h($tr('users.own')) . '</span>' : '' ?></td>
                <td class="nowrap"><?= $h(\QslMail\AuthUser::roleLabel($user['role'])) ?></td>
                <td class="nowrap">
                  <?= $h($user['active'] ? $tr('users.active') : $tr('users.inactive')) ?>
                  <?php if ($user['must_change_password']): ?><div class="muted"><?= $h($tr('users.must_change')) ?></div><?php endif; ?>
                </td>
                <td class="nowrap"><?= $h($user['last_login_utc'] !== '' ? $user['last_login_utc'] : '–') ?></td>
                <td>
<?php if ($isSelf): ?>
                  <a href="<?= $h($basePath) ?>/konto<?= $h($stationQuery) ?>"><?= $h($tr('users.change_own')) ?></a>
<?php else: ?>
                  <div class="user-actions">
                    <form method="post" action="<?= $h($basePath) ?>/benutzer/rolle">
                      <?= $csrfField ?? '' ?>
                      <input type="hidden" name="user_id" value="<?= $h($user['id']) ?>">
                      <select name="role" aria-label="<?= $h($tr('users.role_of', (string) $user['username'])) ?>" title="<?= $h($tr('users.role')) ?>">
<?php foreach (\QslMail\AuthUser::ROLES as $role): ?>
                        <option value="<?= $h($role) ?>"<?= $role === $user['role'] ? ' selected' : '' ?>><?= $h(\QslMail\AuthUser::roleLabel($role)) ?></option>
<?php endforeach; ?>
                      </select>
                      <button type="submit" class="secondary"><?= $h($tr('users.set_role')) ?></button>
                    </form>
                    <form method="post" action="<?= $h($basePath) ?>/benutzer/status">
                      <?= $csrfField ?? '' ?>
                      <input type="hidden" name="user_id" value="<?= $h($user['id']) ?>">
                      <input type="hidden" name="active" value="<?= $user['active'] ? '0' : '1' ?>">
                      <button type="submit" class="secondary"><?= $h($user['active'] ? $tr('users.disable') : $tr('users.enable')) ?></button>
                    </form>
                    <form method="post" action="<?= $h($basePath) ?>/benutzer/passwort">
                      <?= $csrfField ?? '' ?>
                      <input type="hidden" name="user_id" value="<?= $h($user['id']) ?>">
                      <span class="auth-field">
                        <?php $authIcon = 'lock'; require __DIR__ . '/_auth_icon.php'; ?>
                        <input type="password" name="password" class="text-input" placeholder="<?= $h($tr('users.new_password')) ?>" aria-label="<?= $h($tr('users.new_password_for', (string) $user['username'])) ?>" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
                      </span>
                      <span class="auth-field">
                        <?php $authIcon = 'lock'; require __DIR__ . '/_auth_icon.php'; ?>
                        <input type="password" name="password_repeat" class="text-input" placeholder="<?= $h($tr('users.repeat')) ?>" aria-label="<?= $h($tr('users.repeat_for')) ?>" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
                      </span>
                      <button type="submit" class="secondary"><?= $h($tr('users.reset')) ?></button>
                    </form>
                    <form method="post" action="<?= $h($basePath) ?>/benutzer/loeschen" onsubmit="return confirm(<?= $h(json_encode($tr('users.delete_confirm', (string) $user['username']), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>);">
                      <?= $csrfField ?? '' ?>
                      <input type="hidden" name="user_id" value="<?= $h($user['id']) ?>">
                      <button type="submit" class="danger"><?= $h($tr('users.delete')) ?></button>
                    </form>
                  </div>
<?php endif; ?>
                </td>
              </tr>
<?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>

      <section class="panel card">
        <h2><?= $h($tr('users.create')) ?></h2>
        <p class="muted"><?= $h($tr('users.create_help')) ?></p>
        <form method="post" action="<?= $h($basePath) ?>/benutzer/anlegen" class="user-form-grid">
          <?= $csrfField ?? '' ?>
          <label><?= $h($tr('users.username')) ?>
            <span class="auth-field">
              <?php $authIcon = 'user'; require __DIR__ . '/_auth_icon.php'; ?>
              <input type="text" name="username" class="text-input username" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9._\-]{1,31}" required>
            </span>
          </label>
          <label><?= $h($tr('users.role')) ?> <?= qsl_help_tip('role') ?>
            <select name="role">
              <option value="operator" selected><?= $h($tr('role.operator')) ?></option>
              <option value="admin"><?= $h($tr('role.admin')) ?></option>
            </select>
          </label>
          <label><?= $h($tr('users.start_password', $minLength)) ?>
            <span class="auth-field">
              <?php $authIcon = 'lock'; require __DIR__ . '/_auth_icon.php'; ?>
              <input type="password" name="password" class="text-input" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
            </span>
          </label>
          <label><?= $h($tr('users.start_repeat')) ?>
            <span class="auth-field">
              <?php $authIcon = 'lock'; require __DIR__ . '/_auth_icon.php'; ?>
              <input type="password" name="password_repeat" class="text-input" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
            </span>
          </label>
          <div class="row actions">
            <button type="submit"><?= $h($tr('users.create')) ?></button>
          </div>
        </form>
      </section>
<?php endif; ?>

      <section class="panel card">
        <h2><?= $h($tr('users.log')) ?></h2>
        <p class="muted"><?= $h($tr('users.log_help')) ?></p>
<?php if ($authLog === []): ?>
        <p class="muted"><?= $h($tr('users.log_empty')) ?></p>
<?php else: ?>
        <div class="table-scroll">
          <table id="auth-log-table">
            <thead>
              <tr>
                <th><?= $h($tr('users.time')) ?></th>
                <th><?= $h($tr('users.event')) ?></th>
                <th><?= $h($tr('users.user')) ?></th>
                <th><?= $h($tr('users.details')) ?></th>
              </tr>
            </thead>
            <tbody>
<?php foreach ($authLog as $entry): ?>
              <tr>
                <td class="nowrap"><?= $h($entry['created_at_utc']) ?></td>
                <td class="nowrap"><?= $h($eventLabel((string) $entry['event'])) ?></td>
                <td class="nowrap username"><?= $h($entry['username']) ?></td>
                <td><?= $h($entry['detail']) ?></td>
              </tr>
<?php endforeach; ?>
            </tbody>
          </table>
        </div>
<?php endif; ?>
      </section>

      <section class="panel card" id="registrierung">
        <h2><?= $h($tr('users.registration')) ?> <?= qsl_help_tip($wavelogMode ? 'users_registration_wavelog' : 'users_registration') ?></h2>
        <p class="muted"><?= $h($tr($wavelogMode ? 'users.registration_help_wavelog' : 'users.registration_help')) ?></p>
        <form method="post" action="<?= $h($basePath) ?>/benutzer/registrierung<?= $h($stationQuery) ?>">
          <?= $csrfField ?? '' ?>
          <label class="inline-select"><input type="checkbox" name="erlaubt" value="1"<?= !empty($registration_enabled) ? ' checked' : '' ?>> <?= $h($tr('users.registration_allow')) ?></label>
          <div class="row actions">
            <button type="submit"><?= $h($tr('users.registration_save')) ?></button>
          </div>
        </form>
      </section>
      <?php qsl_page_help('users'); ?>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
