<?php
declare(strict_types=1);

if (!isset($tr) || !is_callable($tr)) {
    $tr = static fn(string $key, mixed ...$args): string => \QslMail\I18n::t($key, ...$args);
}
$htmlLang = (string) ($htmlLang ?? \QslMail\I18n::htmlLang());
$uiLanguage = (string) ($uiLanguage ?? \QslMail\I18n::language());
$uiLanguages = is_array($uiLanguages ?? null) ? $uiLanguages : \QslMail\I18n::languages();
