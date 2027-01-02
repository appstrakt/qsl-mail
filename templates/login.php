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
foreach (is_array($login_notice_flags ?? null) ? $login_notice_flags : [] as $noticeFlag) {
    $langSwitchQuery[(string) $noticeFlag] = '1';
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
      <div class="auth-brand">
        <img class="brand-logo auth-brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="">
        <p class="auth-brand-name">QSL-Mail</p>
      </div>
      <?php if (!empty($error)): ?><div class="banner error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <?php if (!empty($notice)): ?><div class="banner notice"><?= $h($notice) ?></div><?php endif; ?>
      <section class="panel card">
        <h2><?= $h($tr('login.heading')) ?></h2>
<?php if (empty($login_available)): ?>
        <p class="muted"><?= $h($tr('login.unavailable')) ?></p>
<?php else: ?>
<?php if (!empty($needs_first_admin)): ?>
        <p class="muted"><?= $h($tr('login.no_user')) ?><br><code>php bin/benutzer.php admin-anlegen &lt;name&gt;</code></p>
<?php endif; ?>
        <form class="auth-form" method="post" action="<?= $h($basePath) ?>/anmelden">
          <input type="hidden" name="csrf_token" value="<?= $h($login_csrf ?? '') ?>">
          <input type="hidden" name="weiter" value="<?= $h($weiter ?? '/') ?>">
          <label><?= $h($tr('login.username')) ?>
            <span class="auth-field">
              <?php /* Font Awesome Free 6.7.2 solid user, CC BY 4.0. */ ?>
              <svg class="auth-field-icon" viewBox="0 0 448 512" aria-hidden="true" focusable="false"><path d="M224 256A128 128 0 1 0 224 0a128 128 0 1 0 0 256zm-45.7 48C79.8 304 0 383.8 0 482.3C0 498.7 13.3 512 29.7 512l388.6 0c16.4 0 29.7-13.3 29.7-29.7C448 383.8 368.2 304 269.7 304l-91.4 0z"/></svg>
              <input type="text" name="username" class="text-input username" value="<?= $h($username ?? '') ?>" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="64" required autofocus>
            </span>
          </label>
          <label><?= $h($tr('login.password')) ?> <?= qsl_help_tip('login_secret') ?>
            <span class="auth-field">
              <?php /* Font Awesome Free 6.7.2 solid lock, CC BY 4.0. */ ?>
              <svg class="auth-field-icon" viewBox="0 0 448 512" aria-hidden="true" focusable="false"><path d="M144 144v48H304V144c0-44.2-35.8-80-80-80s-80 35.8-80 80zM80 192V144C80 64.5 144.5 0 224 0s144 64.5 144 144v48h16c35.3 0 64 28.7 64 64V448c0 35.3-28.7 64-64 64H64c-35.3 0-64-28.7-64-64V256c0-35.3 28.7-64 64-64H80z"/></svg>
              <input type="password" name="password" class="text-input" autocomplete="current-password" maxlength="1024" required>
            </span>
          </label>
          <div class="row actions login-actions">
            <button type="submit"><?= $h($tr('login.submit')) ?></button>
<?php if (!empty($registration_open)): ?>
            <a class="button secondary" href="<?= $h($basePath) ?>/registrieren"><?= $h($tr('login.register')) ?></a>
<?php endif; ?>
<?php $rememberHint = $tr('login.remember_hint', (int) ($remember_days ?? 30)); ?>
            <div class="login-remember">
              <label class="inline-check" title="<?= $h($rememberHint) ?>"><input type="checkbox" name="remember" value="1" aria-describedby="login-remember-hint"<?= !empty($remember) ? ' checked' : '' ?>> <?= $h($tr('login.remember')) ?></label>
              <span id="login-remember-hint" hidden><?= $h($rememberHint) ?></span>
              <?= qsl_help_tip('login_remember', $rememberHint) ?>
            </div>
          </div>
<?php if (!empty($forgot_password)): ?>
          <p class="login-forgot"><a href="<?= $h($basePath) ?>/passwort-vergessen"><?= $h($tr('login.forgot')) ?></a></p>
<?php endif; ?>
        </form>
<?php endif; ?>
      </section>
<?php require __DIR__ . '/_landing_teaser.php'; ?>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
