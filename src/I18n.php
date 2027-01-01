<?php
declare(strict_types=1);

namespace QslMail;

/**
 * Operator-page language. A new language is a file lang/<code>.php with the same keys.
 * The confirmation page for the QSO partner keeps ConfirmI18n and does not use this choice.
 */
final class I18n
{
    public const COOKIE = 'qslmail_lang';
    public const CONSENT_COOKIE = 'qslmail_consent';
    public const CONSENT_ALL = 'alle';
    public const CONSENT_NECESSARY = 'notwendig';
    public const FALLBACK = 'de';

    private static string $language = self::FALLBACK;
    private static string $installation = self::FALLBACK;
    /** @var array<string, array<string, mixed>> */
    private static array $catalogs = [];

    public static function boot(string $installation): void
    {
        self::$installation = self::normalize($installation) ?? self::FALLBACK;
        self::$language = self::$installation;
    }

    public static function installation(): string
    {
        return self::$installation;
    }

    public static function language(): string
    {
        return self::$language;
    }

    public static function htmlLang(): string
    {
        $meta = self::catalog(self::$language);
        return (string) ($meta['html_lang'] ?? self::$language);
    }

    /** @return array<string, array{label:string,html_lang:string}> */
    public static function languages(): array
    {
        $out = [];
        foreach (self::codes() as $code) {
            $catalog = self::catalog($code);
            $out[$code] = [
                'label' => (string) ($catalog['label'] ?? $code),
                'html_lang' => (string) ($catalog['html_lang'] ?? $code),
            ];
        }
        return $out;
    }

    public static function has(string $code): bool
    {
        return self::normalize($code) !== null;
    }

    public static function use(string $code): void
    {
        self::$language = self::normalize($code) ?? self::$installation;
    }

    /**
     * Own choice (query or cookie), otherwise the browser language, otherwise the installation language.
     *
     * @return array{0:string,1:bool} language and whether the visitor chose it explicitly
     */
    public static function resolve(?string $requested, ?string $cookie, ?string $acceptLanguage): array
    {
        $chosen = self::normalize($requested) ?? self::normalize($cookie);
        if ($chosen !== null) {
            return [$chosen, self::normalize($requested) !== null];
        }
        $browser = self::fromAcceptLanguage($acceptLanguage);
        if ($browser !== null) {
            return [$browser, false];
        }
        return [self::$installation, false];
    }

    public static function t(string $key, mixed ...$args): string
    {
        return self::format(self::text(self::$language, $key), $args);
    }

    /** Catalog text for one language, without inserting placeholders. */
    public static function text(string $language, string $key): string
    {
        $text = self::lookup($language, $key);
        if ($text === null && $language !== self::FALLBACK) {
            $text = self::lookup(self::FALLBACK, $key);
        }
        return $text ?? $key;
    }

    /** @param list<mixed> $args */
    private static function format(string $text, array $args): string
    {
        if ($args === []) {
            return $text;
        }
        return sprintf($text, ...$args);
    }

    /** @return array<string, mixed> */
    public static function section(string $name): array
    {
        $catalog = self::catalog(self::$language);
        $section = $catalog[$name] ?? null;
        if (!is_array($section) && self::$language !== self::FALLBACK) {
            $fallback = self::catalog(self::FALLBACK);
            $section = $fallback[$name] ?? null;
        }
        return is_array($section) ? $section : [];
    }

    public static function country(int $dxcc, string $fallback): string
    {
        $countries = self::section('countries');
        $name = $countries[$dxcc] ?? $countries[(string) $dxcc] ?? null;
        return is_string($name) && $name !== '' ? $name : $fallback;
    }

    public static function cookieHeader(string $code, string $path): string
    {
        return self::COOKIE . '=' . rawurlencode($code)
            . '; Path=' . ($path !== '' ? $path : '/')
            . '; Max-Age=31536000; SameSite=Lax';
    }

    public static function consentHeader(string $choice, string $path): string
    {
        return self::CONSENT_COOKIE . '=' . rawurlencode($choice)
            . '; Path=' . ($path !== '' ? $path : '/')
            . '; Max-Age=31536000; SameSite=Lax';
    }

    public static function forgetLanguageHeader(string $path): string
    {
        return self::COOKIE . '=; Path=' . ($path !== '' ? $path : '/')
            . '; Max-Age=0; SameSite=Lax';
    }

    public static function consentChoice(?string $cookie): ?string
    {
        return in_array($cookie, [self::CONSENT_ALL, self::CONSENT_NECESSARY], true) ? $cookie : null;
    }

    /** @return list<string> */
    private static function codes(): array
    {
        $codes = [];
        foreach (glob(QSLMAIL_ROOT . '/lang/*.php') ?: [] as $file) {
            $code = basename($file, '.php');
            if (preg_match('/^[a-z]{2}$/', $code) === 1) {
                $codes[] = $code;
            }
        }
        sort($codes);
        if (in_array(self::FALLBACK, $codes, true)) {
            $codes = array_values(array_unique(array_merge([self::FALLBACK], $codes)));
        }
        return $codes;
    }

    private static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = strtolower(str_replace('_', '-', trim($raw)));
        if ($clean === '') {
            return null;
        }
        $primary = explode('-', $clean, 2)[0];
        return in_array($primary, self::codes(), true) ? $primary : null;
    }

    private static function fromAcceptLanguage(?string $header): ?string
    {
        if ($header === null || trim($header) === '') {
            return null;
        }
        $ranked = [];
        foreach (explode(',', $header) as $part) {
            $bits = explode(';', trim($part));
            $tag = strtolower(trim($bits[0]));
            if ($tag === '' || $tag === '*') {
                continue;
            }
            $q = 1.0;
            foreach (array_slice($bits, 1) as $param) {
                if (preg_match('/^\s*q\s*=\s*([0-9.]+)\s*$/', $param, $match) === 1) {
                    $q = (float) $match[1];
                }
            }
            if ($q <= 0) {
                continue;
            }
            $ranked[] = [$q, $tag];
        }
        usort($ranked, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($ranked as [, $tag]) {
            $code = self::normalize($tag);
            if ($code !== null) {
                return $code;
            }
        }
        return null;
    }

    private static function lookup(string $language, string $key): ?string
    {
        $messages = self::catalog($language)['messages'] ?? null;
        if (!is_array($messages) || !isset($messages[$key]) || !is_string($messages[$key])) {
            return null;
        }
        return $messages[$key];
    }

    /** @return array<string, mixed> */
    private static function catalog(string $code): array
    {
        if (isset(self::$catalogs[$code])) {
            return self::$catalogs[$code];
        }
        $path = QSLMAIL_ROOT . '/lang/' . $code . '.php';
        $data = is_file($path) ? require $path : [];
        self::$catalogs[$code] = is_array($data) ? $data : [];
        return self::$catalogs[$code];
    }
}
