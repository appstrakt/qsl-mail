<?php
declare(strict_types=1);

if (!function_exists('qsl_help_tip')) {
    function qsl_help_tip(string $id): string
    {
        static $n = 0;
        $n++;
        $tipId = 'hilfe-hinweis-' . $n;
        $text = htmlspecialchars(\QslMail\Help::tip($id), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $label = htmlspecialchars(\QslMail\I18n::t('help.tip'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<span class="help-tip">'
            . '<button type="button" class="help-tip-btn" aria-label="' . $label . '" aria-expanded="false" aria-controls="' . $tipId . '">?</button>'
            . '<span class="help-tip-text" id="' . $tipId . '" role="tooltip">' . $text . '</span>'
            . '</span>';
    }
}

if (!function_exists('qsl_origin_flag')) {
    /** Flagge hinter dem Rufzeichen. Ohne bekanntes Land bleibt die Stelle leer. */
    function qsl_origin_flag(mixed $qso, string $assetBase): string
    {
        if (!is_array($qso)) {
            return '';
        }
        $origin = \QslMail\OriginCountry::fromQso($qso);
        if ($origin === null) {
            return '';
        }
        static $n = 0;
        $n++;
        $tipId = 'herkunftsland-' . $n;
        $name = htmlspecialchars($origin['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $src = htmlspecialchars(rtrim($assetBase, '/') . '/static/flags/' . $origin['flag'] . '.svg', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<span class="origin-flag">'
            . '<button type="button" class="origin-flag-btn" aria-label="' . $name . '" aria-expanded="false" aria-controls="' . $tipId . '">'
            . '<img src="' . $src . '" alt="" width="20" height="15">'
            . '<span class="visually-hidden">' . $name . '</span>'
            . '</button>'
            . '<span class="origin-flag-name" id="' . $tipId . '" role="tooltip">' . $name . '</span>'
            . '</span>';
    }
}

if (!function_exists('qsl_page_help')) {
    function qsl_page_help(string $id, bool $handbookLink = true): void
    {
        $page = \QslMail\Help::page($id);
        $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $base = htmlspecialchars((string) ($GLOBALS['qslHelpBase'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        echo '<details class="page-help' . (!empty($page['short']) ? ' page-help-short' : '') . '" id="seitenhilfe" data-help-page="' . $h($id) . '">';
        echo '<summary>' . $h(\QslMail\I18n::t('help.page')) . '</summary>';
        echo '<div class="page-help-body">';
        echo '<p>' . $h($page['intro']) . '</p>';
        echo '<ul>';
        foreach ($page['items'] as $item) {
            echo '<li>' . $h($item) . '</li>';
        }
        echo '</ul>';
        if ($handbookLink && empty($page['short'])) {
            echo '<p class="page-help-more"><a href="' . $base . '/handbuch">' . $h(\QslMail\I18n::t('help.handbook')) . '</a></p>';
        }
        echo '</div></details>';
    }
}

$GLOBALS['qslHelpBase'] = (string) ($basePath ?? '');
