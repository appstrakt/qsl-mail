<?php
declare(strict_types=1);
$switchPath = (string) ($langSwitchPath ?? '');
$switchQuery = is_array($langSwitchQuery ?? null) ? $langSwitchQuery : [];
if ($switchPath === '') {
    $switchPath = '/';
}
// Inside the navigation dropdown the switch must not nest another <nav>.
$switchInMenu = !empty($langSwitchInMenu);
$switchTag = $switchInMenu ? 'div' : 'nav';
?>
      <<?= $switchTag ?> class="lang-switch<?= $switchInMenu ? ' nav-lang' : '' ?>"<?= $switchInMenu ? ' role="group"' : '' ?> aria-label="<?= $h($tr('lang.label')) ?>">
<?php if ($switchInMenu): ?>
        <span class="nav-lang-label" aria-hidden="true"><?= $h($tr('lang.label')) ?></span>
<?php endif; ?>
<?php foreach ($uiLanguages as $code => $item): ?>
<?php
    $params = $switchQuery;
    $params['lang'] = $code;
    $href = $basePath . $switchPath . '?' . http_build_query($params);
?>
        <a href="<?= $h($href) ?>" lang="<?= $h($item['html_lang']) ?>" hreflang="<?= $h($item['html_lang']) ?>"<?= $code === $uiLanguage ? ' class="active" aria-current="true"' : '' ?>><?= $h($item['label']) ?></a>
<?php endforeach; ?>
      </<?= $switchTag ?>>
