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
require __DIR__ . '/_help.php';
$eventLabels = [
    'login' => 'Angemeldet',
    'login_failed' => 'Anmeldung fehlgeschlagen',
    'login_throttled' => 'Anmeldung gesperrt (zu viele Fehlversuche)',
    'logout' => 'Abgemeldet',
    'password_changed' => 'Eigenes Passwort geändert',
    'password_change_failed' => 'Passwortänderung abgelehnt',
    'user_created' => 'Benutzer angelegt',
    'user_role_changed' => 'Rolle geändert',
    'user_activated' => 'Benutzer aktiviert',
    'user_deactivated' => 'Benutzer deaktiviert',
    'user_password_reset' => 'Passwort zurückgesetzt',
    'user_deleted' => 'Benutzer gelöscht',
    'cli_admin_created' => 'Administrator per Kommandozeile angelegt',
    'cli_password_set' => 'Passwort per Kommandozeile gesetzt',
];
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>Benutzer · QSL-Mail</title>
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
          <p><?= $wavelogMode ? 'Anmeldungen über Wavelog' : 'Benutzer und Rollen verwalten' ?></p>
        </div>
      </div>
<?php $navCurrent = 'users'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <div class="auth-wide">
      <?php if (!empty($error)): ?><div class="banner error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
      <?php qsl_page_help('users'); ?>

<?php if ($wavelogMode): ?>
      <section class="panel card">
        <h2>Angemeldete Wavelog-Benutzer</h2>
        <p class="muted">Jeder Wavelog-Benutzer kann sich mit Rufzeichen anmelden: beim ersten Mal (und bei vergessenem Passwort) mit seinem persönlichen API-Token, danach mit einem eigenen Passwort. Administrator ist das Wavelog-Konto, dem der in qsl-mail eingetragene API-Token gehört, alle anderen sind Betreiber. Die Daten jedes Kontos sieht nur das Konto selbst.</p>
<?php if ($wavelogUsers === []): ?>
        <p class="muted">Noch niemand hat sich angemeldet.</p>
<?php else: ?>
        <div class="table-scroll">
          <table id="wavelog-users-table">
            <thead>
              <tr>
                <th>Rufzeichen</th>
                <th>Wavelog-ID</th>
                <th>Rolle</th>
                <th>Erste Anmeldung</th>
                <th>Letzte Anmeldung</th>
                <th>Anmeldungen</th>
                <th>Passwort</th>
              </tr>
            </thead>
            <tbody>
<?php foreach ($wavelogUsers as $wlUser): ?>
              <tr>
                <td class="nowrap"><strong class="callsign"><?= $h($wlUser['callsign']) ?></strong><?= $me !== null && $me->ref === (string) $wlUser['user_id'] ? ' <span class="muted">(eigenes Konto)</span>' : '' ?></td>
                <td class="nowrap"><?= $h($wlUser['user_id']) ?></td>
                <td class="nowrap"><?= $h(\QslMail\AuthUser::roleLabel($wlUser['role'])) ?></td>
                <td class="nowrap"><?= $h($wlUser['first_login_utc']) ?></td>
                <td class="nowrap"><?= $h($wlUser['last_login_utc']) ?></td>
                <td class="nowrap"><?= $h($wlUser['login_count']) ?></td>
                <td class="nowrap"><?= !empty($wlUser['has_password']) && empty($wlUser['must_set_password']) ? 'festgelegt' : 'noch offen' ?></td>
              </tr>
<?php endforeach; ?>
            </tbody>
          </table>
        </div>
<?php endif; ?>
      </section>
<?php else: ?>
      <section class="panel card">
        <h2>Benutzer</h2>
        <div class="table-scroll">
          <table id="users-table">
            <thead>
              <tr>
                <th>Benutzername</th>
                <th>Rolle <?= qsl_help_tip('role') ?></th>
                <th>Status</th>
                <th>Letzte Anmeldung</th>
                <th>Aktionen</th>
              </tr>
            </thead>
            <tbody>
<?php foreach ($users as $user): ?>
<?php $isSelf = $me !== null && (string) $user['id'] === $me->ref; ?>
              <tr>
                <td class="nowrap"><strong class="username"><?= $h($user['username']) ?></strong><?= $isSelf ? ' <span class="muted">(eigenes Konto)</span>' : '' ?></td>
                <td class="nowrap"><?= $h(\QslMail\AuthUser::roleLabel($user['role'])) ?></td>
                <td class="nowrap">
                  <?= $user['active'] ? 'Aktiv' : 'Deaktiviert' ?>
                  <?php if ($user['must_change_password']): ?><div class="muted">Muss Passwort ändern</div><?php endif; ?>
                </td>
                <td class="nowrap"><?= $h($user['last_login_utc'] !== '' ? $user['last_login_utc'] : '–') ?></td>
                <td>
<?php if ($isSelf): ?>
                  <a href="<?= $h($basePath) ?>/konto<?= $h($stationQuery) ?>">Eigenes Passwort im Konto ändern</a>
<?php else: ?>
                  <div class="user-actions">
                    <form method="post" action="<?= $h($basePath) ?>/benutzer/rolle">
                      <?= $csrfField ?? '' ?>
                      <input type="hidden" name="user_id" value="<?= $h($user['id']) ?>">
                      <select name="role" aria-label="Rolle von <?= $h($user['username']) ?>" title="Rolle">
<?php foreach (\QslMail\AuthUser::ROLES as $role): ?>
                        <option value="<?= $h($role) ?>"<?= $role === $user['role'] ? ' selected' : '' ?>><?= $h(\QslMail\AuthUser::roleLabel($role)) ?></option>
<?php endforeach; ?>
                      </select>
                      <button type="submit" class="secondary">Rolle setzen</button>
                    </form>
                    <form method="post" action="<?= $h($basePath) ?>/benutzer/status">
                      <?= $csrfField ?? '' ?>
                      <input type="hidden" name="user_id" value="<?= $h($user['id']) ?>">
                      <input type="hidden" name="active" value="<?= $user['active'] ? '0' : '1' ?>">
                      <button type="submit" class="secondary"><?= $user['active'] ? 'Deaktivieren' : 'Aktivieren' ?></button>
                    </form>
                    <form method="post" action="<?= $h($basePath) ?>/benutzer/passwort">
                      <?= $csrfField ?? '' ?>
                      <input type="hidden" name="user_id" value="<?= $h($user['id']) ?>">
                      <input type="password" name="password" class="text-input" placeholder="Neues Passwort" aria-label="Neues Passwort für <?= $h($user['username']) ?>" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
                      <input type="password" name="password_repeat" class="text-input" placeholder="Wiederholen" aria-label="Neues Passwort wiederholen" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
                      <button type="submit" class="secondary">Passwort zurücksetzen</button>
                    </form>
                    <form method="post" action="<?= $h($basePath) ?>/benutzer/loeschen" onsubmit="return confirm(<?= $h(json_encode('Benutzer ' . $user['username'] . ' wirklich löschen?', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>);">
                      <?= $csrfField ?? '' ?>
                      <input type="hidden" name="user_id" value="<?= $h($user['id']) ?>">
                      <button type="submit" class="danger">Löschen</button>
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
        <h2>Benutzer anlegen</h2>
        <p class="muted">Das Startpasswort persönlich weitergeben. Beim ersten Anmelden muss ein eigenes Passwort festgelegt werden.</p>
        <form method="post" action="<?= $h($basePath) ?>/benutzer/anlegen" class="user-form-grid">
          <?= $csrfField ?? '' ?>
          <label>Benutzername
            <input type="text" name="username" class="text-input username" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9._\-]{1,31}" required>
          </label>
          <label>Rolle <?= qsl_help_tip('role') ?>
            <select name="role">
              <option value="operator" selected>Betreiber</option>
              <option value="admin">Administrator</option>
            </select>
          </label>
          <label>Startpasswort (mindestens <?= $h($minLength) ?> Zeichen)
            <input type="password" name="password" class="text-input" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
          </label>
          <label>Startpasswort wiederholen
            <input type="password" name="password_repeat" class="text-input" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
          </label>
          <div class="row actions">
            <button type="submit">Benutzer anlegen</button>
          </div>
        </form>
      </section>
<?php endif; ?>

      <section class="panel card">
        <h2>Anmeldeprotokoll</h2>
        <p class="muted">Die letzten 50 Ereignisse. Es werden keine IP-Adressen, Passwörter oder Token gespeichert.</p>
<?php if ($authLog === []): ?>
        <p class="muted">Noch keine Einträge.</p>
<?php else: ?>
        <div class="table-scroll">
          <table id="auth-log-table">
            <thead>
              <tr>
                <th>Zeitpunkt (UTC)</th>
                <th>Ereignis</th>
                <th>Benutzer</th>
                <th>Details</th>
              </tr>
            </thead>
            <tbody>
<?php foreach ($authLog as $entry): ?>
              <tr>
                <td class="nowrap"><?= $h($entry['created_at_utc']) ?></td>
                <td class="nowrap"><?= $h($eventLabels[$entry['event']] ?? $entry['event']) ?></td>
                <td class="nowrap username"><?= $h($entry['username']) ?></td>
                <td><?= $h($entry['detail']) ?></td>
              </tr>
<?php endforeach; ?>
            </tbody>
          </table>
        </div>
<?php endif; ?>
      </section>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
