<?php
declare(strict_types=1);

namespace QslMail;

final class WavelogTheme
{
    public const DEFAULT_WAVELOG_URL = 'https://do4xy.de/Wavelog';
    public const CACHE_KEY = 'wavelog_theme_cache';
    public const DEFAULT_TTL_SECONDS = 60;
    public const FAILURE_TTL_SECONDS = 15;
    public const REQUEST_TIMEOUT_SECONDS = 2.5;

    /** @var callable():int|null */
    private $clock;
    private HttpClient $http;
    private string $baseUrl;

    public function __construct(
        private Store $store,
        string $wavelogUrl = '',
        ?HttpClient $http = null,
        private int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        private int $failureTtlSeconds = self::FAILURE_TTL_SECONDS,
        ?callable $clock = null,
    ) {
        $this->baseUrl = self::normalizeBaseUrl($wavelogUrl);
        $this->http = $http ?? new CurlHttpClient();
        $this->clock = $clock;
    }

    public static function normalizeBaseUrl(string $wavelogUrl): string
    {
        $url = trim($wavelogUrl);
        if ($url === '') {
            return self::DEFAULT_WAVELOG_URL;
        }
        $url = rtrim($url, '/');
        $cleaned = preg_replace('#/(?:index\.php(?:/.*)?|api(?:/.*)?)$#i', '', $url);
        $cleaned = is_string($cleaned) ? rtrim($cleaned, '/') : $url;
        return $cleaned !== '' ? $cleaned : self::DEFAULT_WAVELOG_URL;
    }

    /**
     * @return array{name:string,has_overrides:bool,uses_general_css:bool}|null
     */
    public static function parseHtml(string $html): ?array
    {
        if (preg_match('#/assets/css/([A-Za-z0-9_-]{1,64})/bootstrap\.min\.css(?:\?[^"\'\s>]*)?#i', $html, $match) !== 1) {
            return null;
        }
        $theme = $match[1];
        $escaped = preg_quote($theme, '#');
        $hasOverrides = preg_match('#/assets/css/' . $escaped . '/overrides\.css(?:\?[^"\'\s>]*)?#i', $html) === 1;
        $usesGeneralCss = preg_match('#/assets/css/general\.css(?:\?[^"\'\s>]*)?#i', $html) === 1;
        return [
            'name' => $theme,
            'has_overrides' => $hasOverrides,
            'uses_general_css' => $usesGeneralCss,
        ];
    }

    /**
     * @return array{name:?string,online:bool,stylesheets:list<string>,fonts:list<array{family:string,url:string,weight:int}>,wavelog_base_url:string,header_icon_url:string}
     */
    public function resolve(): array
    {
        $now = $this->now();
        $cached = $this->readCache();
        if ($cached !== null && ($cached['base_url'] ?? '') === $this->baseUrl) {
            $fetchedAt = (int) ($cached['fetched_at'] ?? 0);
            $online = !empty($cached['online']);
            $ttl = $online ? $this->ttlSeconds : $this->failureTtlSeconds;
            if ($ttl > 0 && ($now - $fetchedAt) < $ttl) {
                return $this->buildPayload(
                    is_string($cached['theme'] ?? null) ? $cached['theme'] : null,
                    $online,
                    !empty($cached['has_overrides']),
                    !empty($cached['uses_general_css']),
                );
            }
        }

        $detected = $this->fetchFromWavelog();
        if ($detected !== null) {
            $this->writeCache([
                'base_url' => $this->baseUrl,
                'theme' => $detected['name'],
                'has_overrides' => $detected['has_overrides'],
                'uses_general_css' => $detected['uses_general_css'],
                'online' => true,
                'fetched_at' => $now,
            ]);
            return $this->buildPayload(
                $detected['name'],
                true,
                $detected['has_overrides'],
                $detected['uses_general_css'],
            );
        }

        $this->writeCache([
            'base_url' => $this->baseUrl,
            'theme' => null,
            'has_overrides' => false,
            'uses_general_css' => false,
            'online' => false,
            'fetched_at' => $now,
        ]);
        return $this->buildPayload(null, false, false, false);
    }

    /**
     * @return array{name:string,has_overrides:bool,uses_general_css:bool}|null
     */
    private function fetchFromWavelog(): ?array
    {
        $urls = [
            $this->baseUrl . '/index.php/user/login',
            $this->baseUrl . '/',
        ];
        foreach ($urls as $url) {
            try {
                $resp = $this->http->request(
                    'GET',
                    $url,
                    ['Accept' => 'text/html,application/xhtml+xml'],
                    null,
                    self::REQUEST_TIMEOUT_SECONDS,
                );
            } catch (\Throwable) {
                continue;
            }
            if ($resp->status < 200 || $resp->status >= 300) {
                continue;
            }
            $parsed = self::parseHtml($resp->body);
            if ($parsed !== null) {
                return $parsed;
            }
        }
        return null;
    }

    /**
     * @return array{name:?string,online:bool,stylesheets:list<string>,fonts:list<array{family:string,url:string,weight:int}>,wavelog_base_url:string,header_icon_url:string}
     */
    private function buildPayload(?string $theme, bool $online, bool $hasOverrides, bool $usesGeneralCss): array
    {
        if (!$online || $theme === null || $theme === '') {
            return [
                'name' => null,
                'online' => false,
                'stylesheets' => [],
                'fonts' => [],
                'wavelog_base_url' => $this->baseUrl,
                'header_icon_url' => '',
            ];
        }

        $themePath = $this->baseUrl . '/assets/css/' . rawurlencode($theme);
        $stylesheets = [$themePath . '/bootstrap.min.css'];
        if ($hasOverrides) {
            $stylesheets[] = $themePath . '/overrides.css';
        }

        $fonts = [];
        if ($usesGeneralCss) {
            $fonts[] = [
                'family' => 'JetBrains Mono',
                'url' => $this->baseUrl . '/assets/fonts/JetBrainsMono/JetBrainsMono-Regular.woff2',
                'weight' => 400,
            ];
            $fonts[] = [
                'family' => 'JetBrains Mono',
                'url' => $this->baseUrl . '/assets/fonts/JetBrainsMono/JetBrainsMono-Bold.woff2',
                'weight' => 700,
            ];
        }

        return [
            'name' => $theme,
            'online' => true,
            'stylesheets' => $stylesheets,
            'fonts' => $fonts,
            'wavelog_base_url' => $this->baseUrl,
            // Wavelog header logo for this theme: assets/logo/wavelog_icon_only_<theme>.png
            'header_icon_url' => $this->baseUrl . '/assets/logo/wavelog_icon_only_' . rawurlencode($theme) . '.png',
        ];
    }

    /** @return array<string, mixed>|null */
    private function readCache(): ?array
    {
        $raw = $this->store->getGlobalSetting(self::CACHE_KEY);
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $entry */
    private function writeCache(array $entry): void
    {
        $encoded = json_encode($entry, JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            $this->store->setGlobalSetting(self::CACHE_KEY, $encoded);
        }
    }

    private function now(): int
    {
        if ($this->clock !== null) {
            return (int) ($this->clock)();
        }
        return time();
    }
}
