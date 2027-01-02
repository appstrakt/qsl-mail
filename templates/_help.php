<?php
declare(strict_types=1);

if (!function_exists('qsl_help_tip')) {
    function qsl_help_tip(string $id, ?string $custom = null): string
    {
        static $n = 0;
        $n++;
        $tipId = 'hilfe-hinweis-' . $n;
        $text = htmlspecialchars($custom ?? \QslMail\Help::tip($id), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $label = htmlspecialchars(\QslMail\I18n::t('help.tip'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<span class="help-tip">'
            . '<button type="button" class="help-tip-btn" aria-label="' . $label . '" aria-expanded="false" aria-controls="' . $tipId . '">?</button>'
            . '<span class="help-tip-text" id="' . $tipId . '" role="tooltip">' . $text . '</span>'
            . '</span>';
    }
}

if (!function_exists('qsl_callsign_open')) {
    function qsl_callsign_open(string $callsign, int $qsoId, int $stationId = 0, string $token = '', int $requestId = 0): string
    {
        $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $label = \QslMail\I18n::t('popup.open', $callsign);
        return '<button type="button" class="callsign-open" data-qso-id="' . $qsoId . '" data-station-id="' . $stationId . '"'
            . ($token !== '' ? ' data-token="' . $h($token) . '"' : '')
            . ($requestId > 0 ? ' data-request-id="' . $requestId . '"' : '')
            . ' aria-haspopup="dialog" aria-label="' . $h($label) . '">'
            . '<strong class="callsign">' . $h($callsign) . '</strong></button>';
    }
}

if (!function_exists('qsl_email_lock')) {
    function qsl_email_lock(bool $locked, int $qsoId, int $stationId = 0, string $token = '', int $requestId = 0, bool $hasEmail = true): string
    {
        if (!$hasEmail && !$locked) {
            return '';
        }
        $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $label = \QslMail\I18n::t($locked ? 'popup.unlock' : 'popup.lock');
        $icon = $locked
            ? '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4.5 7V5.2a3.5 3.5 0 0 1 7 0V7H13v7H3V7h1.5zm1.6 0h3.8V5.2a1.9 1.9 0 0 0-3.8 0V7z"/></svg>'
            : '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M11.5 7V5.2a3.5 3.5 0 0 0-6.7-1.4l1.5.6A1.9 1.9 0 0 1 9.9 5.2V7H13v7H3V7h8.5z"/></svg>';
        return '<button type="button" class="email-lock' . ($locked ? ' is-locked' : '') . '" data-qso-id="' . $qsoId . '" data-station-id="' . $stationId . '"'
            . ($token !== '' ? ' data-token="' . $h($token) . '"' : '')
            . ($requestId > 0 ? ' data-request-id="' . $requestId . '"' : '')
            . ' data-locked="' . ($locked ? '1' : '0') . '" aria-pressed="' . ($locked ? 'true' : 'false') . '" aria-label="' . $h($label) . '" title="' . $h($label) . '">'
            . $icon . '</button>';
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
