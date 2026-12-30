<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
require __DIR__ . '/_i18n.php';
$langSwitchPath = '/passwort-vergessen';
$langSwitchQuery = [];
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title><?= $h($tr('forgot.title')) ?></title>
<?php require __DIR__ . '/_theme_head.php'; ?>
</head>
<body>
  <header class="navbar navbar-light bg-light qsl-header">
    <div class="header-bar">
      <div class="header-brand">
        <img class="brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="QSL-Mail">
        <div>
          <h1>QSL-Mail</h1>
          <p><?= $h($tr('forgot.subtitle')) ?></p>
        </div>
      </div>
<?php require __DIR__ . '/_lang_switch.php'; ?>
    </div>
  </header>
  <main>
    <div class="auth-page">
      <div class="auth-brand">
        <img class="brand-logo auth-brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="">
        <p class="auth-brand-name">QSL-Mail</p>
      </div>
      <?php if (!empty($error)): ?><div class="banner error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
      <section class="panel card">
        <h2><?= $h($tr('forgot.heading')) ?></h2>
        <p class="muted"><?= $h($tr('forgot.help')) ?></p>
        <form class="auth-form" method="post" action="<?= $h($basePath) ?>/passwort-vergessen">
          <input type="hidden" name="csrf_token" value="<?= $h($login_csrf ?? '') ?>">
          <label><?= $h($tr('login.username')) ?>
            <span class="auth-field">
              <?php $authIcon = 'user'; require __DIR__ . '/_auth_icon.php'; ?>
              <input type="text" name="username" class="text-input username" value="<?= $h($username ?? '') ?>" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="64" required autofocus>
            </span>
          </label>
          <div class="row actions">
            <button type="submit"><?= $h($tr('forgot.submit')) ?></button>
            <a class="button secondary" href="<?= $h($basePath) ?>/anmelden"><?= $h($tr('forgot.to_login')) ?></a>
          </div>
        </form>
      </section>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
