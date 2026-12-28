<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$langSwitchPath = '/anmelden';
$langSwitchQuery = [];
if (!empty($weiter) && $weiter !== '/') {
    $langSwitchQuery['weiter'] = (string) $weiter;
}
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title><?= $h($tr('login.title')) ?></title>
<?php require __DIR__ . '/_theme_head.php'; ?>
</head>
<body>
  <header class="navbar navbar-light bg-light qsl-header">
    <div class="header-bar">
      <div class="header-brand">
        <img class="brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="QSL-Mail">
        <div>
          <h1>QSL-Mail</h1>
          <p><?= $h($tr('login.subtitle')) ?></p>
        </div>
      </div>
<?php require __DIR__ . '/_lang_switch.php'; ?>
    </div>
  </header>
  <main>
    <div class="auth-page">
      <?php if (!empty($error)): ?><div class="banner error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
      <?php qsl_page_help('login', false); ?>
      <section class="panel card">
        <h2><?= $h($tr('login.heading')) ?></h2>
<?php if (empty($login_available)): ?>
        <p class="muted"><?= $h($tr('login.unavailable')) ?></p>
<?php else: ?>
<?php if (!empty($needs_first_admin)): ?>
        <p class="muted"><?= $h($tr('login.no_user')) ?><br><code>php bin/benutzer.php admin-anlegen &lt;name&gt;</code></p>
<?php endif; ?>
<?php $wavelogLogin = ($auth_mode ?? '') === \QslMail\Auth::MODE_WAVELOG; ?>
<?php if ($wavelogLogin): ?>
        <p class="muted"><?= $h($tr('login.wavelog_intro')) ?></p>
        <p class="muted"><?= $h($tr('login.wavelog_token')) ?></p>
<?php endif; ?>
        <form class="auth-form" method="post" action="<?= $h($basePath) ?>/anmelden">
          <input type="hidden" name="csrf_token" value="<?= $h($login_csrf ?? '') ?>">
          <input type="hidden" name="weiter" value="<?= $h($weiter ?? '/') ?>">
          <label><?= $h($wavelogLogin ? $tr('login.callsign') : $tr('login.username')) ?>
            <input type="text" name="username" class="text-input username" value="<?= $h($username ?? '') ?>" autocomplete="username" autocapitalize="<?= $wavelogLogin ? 'characters' : 'none' ?>" spellcheck="false" maxlength="64" required autofocus>
          </label>
          <label><?= $h($wavelogLogin ? $tr('login.secret') : $tr('login.password')) ?><?php if ($wavelogLogin): ?> <?= qsl_help_tip('login_secret') ?><?php endif; ?>
            <input type="password" name="password" class="text-input" autocomplete="current-password" maxlength="1024"<?= $wavelogLogin ? ' placeholder="' . $h($tr('login.secret_placeholder')) . '"' : '' ?> required>
          </label>
          <div class="row actions">
            <button type="submit"><?= $h($tr('login.submit')) ?></button>
          </div>
        </form>
<?php endif; ?>
      </section>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
