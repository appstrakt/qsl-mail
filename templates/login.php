<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
require __DIR__ . '/_help.php';
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>Anmelden · QSL-Mail</title>
<?php require __DIR__ . '/_theme_head.php'; ?>
</head>
<body>
  <header class="navbar navbar-light bg-light qsl-header">
    <div class="header-bar">
      <div class="header-brand">
        <img class="brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="QSL-Mail">
        <div>
          <h1>QSL-Mail</h1>
          <p>Anmeldung für den Betreiberbereich</p>
        </div>
      </div>
    </div>
  </header>
  <main>
    <div class="auth-page">
      <?php if (!empty($error)): ?><div class="banner error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
      <?php qsl_page_help('login', false); ?>
      <section class="panel card">
        <h2>Anmelden</h2>
<?php if (empty($login_available)): ?>
        <p class="muted">Die Anmeldung ist in diesem Modus nicht verfügbar. Bitte in <code>config.toml</code> unter <code>[auth]</code> den Modus <code>local</code> oder <code>wavelog</code> verwenden.</p>
<?php else: ?>
<?php if (!empty($needs_first_admin)): ?>
        <p class="muted">Es gibt noch keinen Benutzer. Den ersten Administrator auf dem Server anlegen:<br><code>php bin/benutzer.php admin-anlegen &lt;name&gt;</code></p>
<?php endif; ?>
<?php $wavelogLogin = ($auth_mode ?? '') === \QslMail\Auth::MODE_WAVELOG; ?>
<?php if ($wavelogLogin): ?>
        <p class="muted">Anmeldung mit dem Rufzeichen des Wavelog-Kontos und dem eigenen qsl-mail-Passwort.</p>
        <p class="muted">Erste Anmeldung, Passwort vergessen oder gesperrt: statt des Passworts den persönlichen Wavelog-API-v2-Token (<code>wl2_…</code>) eingeben und danach ein neues Passwort festlegen. qsl-mail prüft den Token bei Wavelog und speichert ihn verschlüsselt für den QSO-Abruf dieses Kontos.</p>
<?php endif; ?>
        <form class="auth-form" method="post" action="<?= $h($basePath) ?>/anmelden">
          <input type="hidden" name="csrf_token" value="<?= $h($login_csrf ?? '') ?>">
          <input type="hidden" name="weiter" value="<?= $h($weiter ?? '/') ?>">
          <label><?= $wavelogLogin ? 'Rufzeichen (Wavelog-Konto)' : 'Benutzername' ?>
            <input type="text" name="username" class="text-input username" value="<?= $h($username ?? '') ?>" autocomplete="username" autocapitalize="<?= $wavelogLogin ? 'characters' : 'none' ?>" spellcheck="false" maxlength="64" required autofocus>
          </label>
          <label><?= $wavelogLogin ? 'Passwort oder Wavelog-API-Token' : 'Passwort' ?><?php if ($wavelogLogin): ?> <?= qsl_help_tip('login_secret') ?><?php endif; ?>
            <input type="password" name="password" class="text-input" autocomplete="current-password" maxlength="1024"<?= $wavelogLogin ? ' placeholder="Passwort oder wl2_…"' : '' ?> required>
          </label>
          <div class="row actions">
            <button type="submit">Anmelden</button>
          </div>
        </form>
<?php endif; ?>
      </section>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
