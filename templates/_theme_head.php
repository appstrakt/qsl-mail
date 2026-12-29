<?php
declare(strict_types=1);
$theme = is_array($wavelogTheme ?? null) ? $wavelogTheme : [];
$themeSheets = is_array($theme['stylesheets'] ?? null) ? $theme['stylesheets'] : [];
$themeFonts = is_array($theme['fonts'] ?? null) ? $theme['fonts'] : [];
foreach ($themeSheets as $sheetUrl):
?>
  <link rel="stylesheet" href="<?= $h($sheetUrl) ?>">
<?php endforeach; ?>
<?php if ($themeFonts !== []): ?>
  <style>
<?php foreach ($themeFonts as $font): ?>
  @font-face {
    font-family: <?= json_encode((string) ($font['family'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    src: url(<?= json_encode((string) ($font['url'] ?? ''), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>) format("woff2");
    font-weight: <?= (int) ($font['weight'] ?? 400) ?>;
    font-style: normal;
    font-display: swap;
  }
<?php endforeach; ?>
  </style>
<?php endif; ?>
  <link rel="stylesheet" href="<?= $h($assetBase) ?>/static/app.css<?= ($assetVersion ?? '') !== '' ? '?v=' . $h($assetVersion) : '' ?>">
  <link rel="icon" type="image/x-icon" href="<?= $h($basePath ?? '') ?>/favicon.ico<?= ($faviconVersion ?? '') !== '' ? '?v=' . $h($faviconVersion) : '' ?>">
