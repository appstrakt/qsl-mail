<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$minLength = (int) ($min_length ?? 8);
$wavelogRegister = !empty($wavelog_register);
require __DIR__ . '/_i18n.php';
require __DIR__ . '/_help.php';
$langSwitchPath = '/registrieren';
$langSwitchQuery = [];
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title><?= $h($tr('register.title')) ?></title>
<?php require __DIR__ . '/_theme_head.php'; ?>
</head>
<body>
  <header class="navbar navbar-light bg-light qsl-header">
    <div class="header-bar">
      <div class="header-brand">
        <img class="brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="QSL-Mail">
        <div>
          <h1>QSL-Mail</h1>
          <p><?= $h($tr('register.subtitle')) ?></p>
        </div>
      </div>
<?php require __DIR__ . '/_lang_switch.php'; ?>
    </div>
  </header>
  <main>
    <div class="auth-page">
      <?php if (!empty($error)): ?><div class="banner error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <section class="panel card">
        <h2><?= $h($tr('register.heading')) ?> <?= qsl_help_tip($wavelogRegister ? 'register_wavelog' : 'register_local') ?></h2>
<?php if ($wavelogRegister): ?>
        <p class="muted"><?= $h($tr('register.wavelog')) ?></p>
<?php if (!empty($wavelog_url)): ?>
        <p class="row actions"><a class="button" href="<?= $h($wavelog_url) ?>"><?= $h($tr('register.wavelog_open')) ?></a></p>
<?php endif; ?>
<?php else: ?>
        <form class="auth-form" method="post" action="<?= $h($basePath) ?>/registrieren">
          <input type="hidden" name="csrf_token" value="<?= $h($login_csrf ?? '') ?>">
          <label><?= $h($tr('login.username')) ?>
            <span class="auth-field">
              <?php $authIcon = 'user'; require __DIR__ . '/_auth_icon.php'; ?>
              <input type="text" name="username" class="text-input username" value="<?= $h($username ?? '') ?>" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="32" required autofocus>
            </span>
          </label>
          <label><?= $h($tr('register.password', $minLength)) ?>
            <span class="auth-field">
              <?php $authIcon = 'lock'; require __DIR__ . '/_auth_icon.php'; ?>
              <input type="password" name="password" class="text-input" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
            </span>
          </label>
          <label><?= $h($tr('register.password_repeat')) ?>
            <span class="auth-field">
              <?php $authIcon = 'lock'; require __DIR__ . '/_auth_icon.php'; ?>
              <input type="password" name="password_repeat" class="text-input" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
            </span>
          </label>
          <div class="row actions">
            <button type="submit"><?= $h($tr('login.register')) ?></button>
          </div>
        </form>
<?php endif; ?>
        <p class="row actions"><a class="button secondary" href="<?= $h($basePath) ?>/anmelden"><?= $h($tr('register.to_login')) ?></a></p>
      </section>
      <?php qsl_page_help('register', false); ?>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
