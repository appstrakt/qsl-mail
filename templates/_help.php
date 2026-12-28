<?php
declare(strict_types=1);

if (!function_exists('qsl_help_tip')) {
    function qsl_help_tip(string $id): string
    {
        static $n = 0;
        $n++;
        $tipId = 'hilfe-hinweis-' . $n;
        $text = htmlspecialchars(\QslMail\Help::tip($id), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<span class="help-tip">'
            . '<button type="button" class="help-tip-btn" aria-label="Hinweis" aria-expanded="false" aria-controls="' . $tipId . '">?</button>'
            . '<span class="help-tip-text" id="' . $tipId . '" role="tooltip">' . $text . '</span>'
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
        echo '<summary>Hilfe zu dieser Seite</summary>';
        echo '<div class="page-help-body">';
        echo '<p>' . $h($page['intro']) . '</p>';
        echo '<ul>';
        foreach ($page['items'] as $item) {
            echo '<li>' . $h($item) . '</li>';
        }
        echo '</ul>';
        if ($handbookLink && empty($page['short'])) {
            echo '<p class="page-help-more"><a href="' . $base . '/handbuch">Handbuch mit allen Abläufen</a></p>';
        }
        echo '</div></details>';
    }
}

$GLOBALS['qslHelpBase'] = (string) ($basePath ?? '');
