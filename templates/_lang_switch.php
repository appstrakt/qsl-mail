<?php
declare(strict_types=1);
$switchPath = (string) ($langSwitchPath ?? '');
$switchQuery = is_array($langSwitchQuery ?? null) ? $langSwitchQuery : [];
if ($switchPath === '') {
    $switchPath = '/';
}
?>
      <nav class="lang-switch" aria-label="<?= $h($tr('lang.label')) ?>">
<?php foreach ($uiLanguages as $code => $item): ?>
<?php
    $params = $switchQuery;
    $params['lang'] = $code;
    $href = $basePath . $switchPath . '?' . http_build_query($params);
?>
        <a href="<?= $h($href) ?>" lang="<?= $h($item['html_lang']) ?>" hreflang="<?= $h($item['html_lang']) ?>"<?= $code === $uiLanguage ? ' class="active" aria-current="true"' : '' ?>><?= $h($item['label']) ?></a>
<?php endforeach; ?>
      </nav>
