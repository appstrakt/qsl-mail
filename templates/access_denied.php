<?php
declare(strict_types=1);
$h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$basePath = (string) ($basePath ?? '');
$assetBase = (string) ($assetBase ?? '');
$signedIn = isset($authUser) && $authUser instanceof \QslMail\AuthUser;
require __DIR__ . '/_i18n.php';
$langSwitchPath = '/';
$langSwitchQuery = [];
?>
<!DOCTYPE html>
<html lang="<?= $h($htmlLang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title><?= $h($tr('error.denied_title')) ?></title>
<?php require __DIR__ . '/_theme_head.php'; ?>
</head>
<body>
  <header class="navbar navbar-light bg-light qsl-header">
    <div class="header-bar">
      <div class="header-brand">
        <a class="brand-logo-link" href="<?= $h($basePath) ?>/">
          <img class="brand-logo" src="<?= $h($basePath) ?>/app-logo" alt="QSL-Mail">
        </a>
        <div>
          <h1>QSL-Mail</h1>
          <p><?= $h($tr('error.denied')) ?></p>
        </div>
      </div>
<?php if (!$signedIn): ?>
<?php require __DIR__ . '/_lang_switch.php'; ?>
<?php else: ?>
<?php $navCurrent = ''; $navStationQuery = ''; require __DIR__ . '/_operator_nav.php'; ?>
<?php endif; ?>
    </div>
  </header>
  <main>
    <div class="auth-page">
      <div class="banner error" role="alert"><?= $h($message ?? $tr('error.denied')) ?></div>
      <div class="row actions">
<?php if ($signedIn): ?>
        <a class="button secondary" href="<?= $h($basePath) ?>/"><?= $h($tr('error.to_overview')) ?></a>
<?php else: ?>
        <a class="button" href="<?= $h($basePath) ?>/anmelden"><?= $h($tr('error.to_login')) ?></a>
<?php endif; ?>
      </div>
    </div>
  </main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
