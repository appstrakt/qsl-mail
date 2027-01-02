<?php
declare(strict_types=1);

namespace QslMail;

/** Teaser for the landing page on the login, confirmation and request pages. */
final class LandingTeaser
{
    public const SETTING_ENABLED = 'landing_teaser_enabled';
    public const SETTING_URL = 'landing_teaser_url';
    public const DEFAULT_URL = 'https://do4xy.de/qsl-mail-landingpage/';

    /** [title, text, call to action] for every language of ConfirmI18n. */
    public const TEXTS = [
        'de' => ['QSL-Karten direkt aus Wavelog', 'Gestalten, per E-Mail verschicken und Bestätigungen sammeln.', 'QSL-Mail entdecken'],
        'en' => ['QSL cards straight from Wavelog', 'Design them, send them by email and collect confirmations.', 'Discover QSL-Mail'],
        'es' => ['Tarjetas QSL directamente desde Wavelog', 'Diséñalas, envíalas por correo electrónico y recibe confirmaciones.', 'Descubrir QSL-Mail'],
        'fr' => ['Des cartes QSL directement depuis Wavelog', 'Créez-les, envoyez-les par e-mail et recueillez les confirmations.', 'Découvrir QSL-Mail'],
        'it' => ['Cartoline QSL direttamente da Wavelog', 'Creale, inviale via e-mail e raccogli le conferme.', 'Scopri QSL-Mail'],
        'pt' => ['Cartões QSL diretamente do Wavelog', 'Crie, envie por e-mail e receba confirmações.', 'Descobrir o QSL-Mail'],
        'ru' => ['QSL-карточки прямо из Wavelog', 'Оформляйте, отправляйте по электронной почте и получайте подтверждения.', 'Узнать о QSL-Mail'],
        'uk' => ['QSL-картки просто з Wavelog', 'Оформлюйте, надсилайте електронною поштою та отримуйте підтвердження.', 'Дізнатися про QSL-Mail'],
        'tr' => ['Doğrudan Wavelog\'dan QSL kartları', 'Tasarlayın, e-postayla gönderin ve onayları toplayın.', 'QSL-Mail\'i keşfedin'],
        'zh' => ['直接从 Wavelog 发送 QSL 卡片', '设计卡片、通过电子邮件发送并收集确认。', '了解 QSL-Mail'],
        'ja' => ['Wavelogから直接QSLカードを', 'デザインしてメールで送り、確認を受け取れます。', 'QSL-Mailを見る'],
    ];

    public static function enabled(Store $store): bool
    {
        return $store->getGlobalSetting(self::SETTING_ENABLED, '1') === '1';
    }

    public static function url(Store $store): string
    {
        $stored = (string) $store->getGlobalSetting(self::SETTING_URL, self::DEFAULT_URL);
        return self::validUrl($stored) ? $stored : self::DEFAULT_URL;
    }

    public static function validUrl(string $url): bool
    {
        if (strlen($url) > 500 || preg_match('#^https?://#i', $url) !== 1 || preg_match('/[\s\\\\\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && is_array($parts) && ($parts['host'] ?? '') !== ''
            && !isset($parts['user']) && !isset($parts['pass']);
    }

    /** German keeps the address; other languages get en.html beside a directory or index.html. */
    public static function target(string $url, string $lang): string
    {
        if ($lang === 'de' || preg_match('#^(https?://[^/?\#]+)([^?\#]*)(.*)$#i', $url, $m) !== 1) {
            return $url;
        }
        [, $origin, $path, $rest] = $m;
        if ($path === '' || str_ends_with($path, '/')) {
            $path = rtrim($path, '/') . '/en.html';
        } elseif (preg_match('#/index\.html?$#i', $path) === 1) {
            $path = (string) preg_replace('#index\.html?$#i', 'en.html', $path);
        } elseif (!str_contains(basename($path), '.')) {
            $path .= '/en.html';
        } else {
            return $url;
        }
        return $origin . $path . $rest;
    }

    /** @return array{url:string,title:string,text:string,cta:string}|null */
    public static function context(Store $store, string $lang): ?array
    {
        if (!self::enabled($store)) {
            return null;
        }
        [$title, $text, $cta] = self::TEXTS[$lang] ?? self::TEXTS['en'];
        return ['url' => self::target(self::url($store), $lang), 'title' => $title, 'text' => $text, 'cta' => $cta];
    }
}
