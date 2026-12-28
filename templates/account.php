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
require __DIR__ . '/_help.php';
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>Konto · QSL-Mail</title>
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
          <p>Eigenes Konto</p>
        </div>
      </div>
<?php $navCurrent = 'account'; $navStationQuery = $stationQuery; require __DIR__ . '/_operator_nav.php'; ?>
    </div>
  </header>
  <main>
    <div class="auth-page">
      <?php if ($mustChange): ?><div class="banner error" role="alert">Bitte jetzt ein eigenes Passwort festlegen. Erst danach sind die übrigen Seiten erreichbar.</div><?php endif; ?>
      <?php if (!empty($error)): ?><div class="banner error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
      <?php qsl_page_help('account'); ?>
      <section class="panel card">
        <h2>Konto</h2>
<?php if ($user !== null): ?>
        <p>Angemeldet als <strong class="username"><?= $h($user->username) ?></strong> · <?= $h(\QslMail\AuthUser::roleLabel($user->role)) ?></p>
<?php endif; ?>
        <p class="muted">QSOs, gesendete und erhaltene Karten, Kartendesigns, E-Mail-Vorlagen, Filter und Protokoll dieses Kontos sieht nur dieses Konto.</p>
      </section>
<?php if (!empty($manages_passwords)): ?>
      <section class="panel card">
        <h2><?= $mustChange && !$requireCurrent ? 'Passwort festlegen' : 'Passwort ändern' ?></h2>
<?php if (!empty($wavelog_user)): ?>
        <p class="muted">Künftig genügen Rufzeichen und dieses Passwort. Bei vergessenem Passwort oder Sperre wieder mit dem Wavelog-API-Token anmelden und hier ein neues Passwort festlegen.</p>
<?php endif; ?>
        <form class="auth-form" method="post" action="<?= $h($basePath) ?>/konto/passwort">
          <?= $csrfField ?? '' ?>
          <input type="text" name="username" value="<?= $h($user?->username ?? '') ?>" autocomplete="username" hidden>
<?php if ($requireCurrent): ?>
          <label>Aktuelles Passwort
            <input type="password" name="current_password" class="text-input" autocomplete="current-password" maxlength="1024" required>
          </label>
<?php endif; ?>
          <label>Neues Passwort (mindestens <?= $h($minLength) ?> Zeichen)
            <input type="password" name="new_password" class="text-input" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
          </label>
          <label>Neues Passwort wiederholen
            <input type="password" name="new_password_repeat" class="text-input" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
          </label>
          <div class="row actions">
            <button type="submit"><?= $mustChange && !$requireCurrent ? 'Passwort festlegen' : 'Passwort ändern' ?></button>
          </div>
        </form>
      </section>
<?php endif; ?>
<?php if (!$mustChange): ?>
      <section class="panel card" id="wavelog-token">
        <h2>Wavelog-API-Token</h2>
        <p class="muted">QSO-Abruf, Stationsprofile und Wavelog-Updates dieses Kontos laufen mit diesem persönlichen Token. qsl-mail speichert ihn verschlüsselt und zeigt ihn nie wieder an.</p>
        <p class="muted">In Wavelog unter „API-Schlüssel“ einen API-v2-Token mit den Rechten <?= implode(', ', array_map(static fn(string $s): string => '<code>' . $h($s) . '</code>', \QslMail\Application::REQUIRED_TOKEN_SCOPES)) ?> anlegen, empfohlen zusätzlich <?= implode(', ', array_map(static fn(string $s): string => '<code>' . $h($s) . '</code>', \QslMail\Application::OPTIONAL_TOKEN_SCOPES)) ?>.</p>
        <p class="token-status">Status:
<?php if ($tokenState === 'stored'): ?>
          <strong>hinterlegt</strong> (endet auf <code>…<?= $h($token_hint ?? '') ?></code><?= ($token_owner ?? '') !== '' ? ', Wavelog-Konto ' . $h($token_owner) : '' ?><?= ($token_saved_utc ?? '') !== '' ? ', gespeichert ' . $h($token_saved_utc) : '' ?>)
<?php elseif ($tokenState === 'config'): ?>
          <strong>Token aus config.toml</strong> (bisheriger Betrieb). Ein eigener Token ersetzt ihn für dieses Konto.
<?php elseif ($tokenState === 'invalid'): ?>
          <strong>von Wavelog abgelehnt</strong> (widerrufen oder abgelaufen). Bitte einen neuen Token hinterlegen; bis dahin ruft qsl-mail nichts ab.
<?php elseif ($tokenState === 'undecryptable'): ?>
          <strong>nicht lesbar</strong> (Schlüssel geändert). Bitte den Token neu hinterlegen.
<?php else: ?>
          <strong>nicht hinterlegt</strong>. Ohne Token zeigt qsl-mail für dieses Konto keine QSOs.
<?php endif; ?>
        </p>
        <form class="auth-form" method="post" action="<?= $h($basePath) ?>/konto/token">
          <?= $csrfField ?? '' ?>
          <label><?= in_array($tokenState, ['stored', 'config'], true) ? 'Neuen Token hinterlegen' : 'Token hinterlegen' ?> <?= qsl_help_tip('token') ?>
            <input type="password" name="wavelog_token" class="text-input" autocomplete="off" spellcheck="false" maxlength="210" placeholder="wl2_…" required>
          </label>
          <div class="row actions">
            <button type="submit">Token prüfen und speichern</button>
          </div>
        </form>
<?php if (in_array($tokenState, ['stored', 'config'], true)): ?>
        <form method="post" action="<?= $h($basePath) ?>/konto/token/pruefen<?= $h($stationQuery) ?>">
          <?= $csrfField ?? '' ?>
          <div class="row actions">
            <button type="submit" class="secondary">Verbindung prüfen</button>
          </div>
        </form>
<?php endif; ?>
      </section>
<?php endif; ?>
<?php if (empty($manages_passwords)): ?>
      <section class="panel card">
        <p class="muted">Das Passwort dieses Kontos wird nicht in qsl-mail verwaltet.</p>
      </section>
<?php endif; ?>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
