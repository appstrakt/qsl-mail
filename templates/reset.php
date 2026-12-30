<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$minLength = (int) ($min_length ?? 8);
require __DIR__ . '/_i18n.php';
$langSwitchPath = '/passwort-neu';
$langSwitchQuery = [];
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title><?= $h($tr('reset.title')) ?></title>
<?php require __DIR__ . '/_theme_head.php'; ?>
</head>
<body>
  <header class="navbar navbar-light bg-light qsl-header">
    <div class="header-bar">
      <div class="header-brand">
        <img class="brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="QSL-Mail">
        <div>
          <h1>QSL-Mail</h1>
          <p><?= $h($tr('reset.subtitle')) ?></p>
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
      <section class="panel card">
        <h2><?= $h($tr('reset.heading')) ?></h2>
<?php if (!empty($valid)): ?>
        <form class="auth-form" method="post" action="<?= $h($basePath) ?>/passwort-neu">
          <input type="hidden" name="csrf_token" value="<?= $h($login_csrf ?? '') ?>">
          <input type="hidden" name="token" value="<?= $h($reset_token ?? '') ?>">
          <label><?= $h($tr('account.new', $minLength)) ?>
            <span class="auth-field">
              <?php $authIcon = 'lock'; require __DIR__ . '/_auth_icon.php'; ?>
              <input type="password" name="password" class="text-input" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required autofocus>
            </span>
          </label>
          <label><?= $h($tr('account.repeat')) ?>
            <span class="auth-field">
              <?php $authIcon = 'lock'; require __DIR__ . '/_auth_icon.php'; ?>
              <input type="password" name="password_repeat" class="text-input" autocomplete="new-password" minlength="<?= $h($minLength) ?>" maxlength="1024" required>
            </span>
          </label>
          <div class="row actions">
            <button type="submit"><?= $h($tr('reset.submit')) ?></button>
          </div>
        </form>
<?php else: ?>
        <p><a class="button secondary" href="<?= $h($basePath) ?>/passwort-vergessen"><?= $h($tr('forgot.heading')) ?></a></p>
<?php endif; ?>
      </section>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
