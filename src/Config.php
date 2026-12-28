<?php
declare(strict_types=1);

namespace QslMail;

final class Config
{
    public const DEFAULT_PUBLIC_BASE_URL = 'https://do4xy.de/qsl-mail';
    public const DEFAULT_MIN_PASSWORD_LENGTH = 8;
    public const MIN_PASSWORD_LENGTH_FLOOR = 6;
    public const MIN_PASSWORD_LENGTH_CEILING = 128;

    public function __construct(
        public string $wavelogUrl = '',
        public string $wavelogToken = '',
        public string $publicBaseUrl = self::DEFAULT_PUBLIC_BASE_URL,
        public string $qrzUsername = '',
        public string $qrzPassword = '',
        public string $hamqthUsername = '',
        public string $hamqthPassword = '',
        public string $smtpHost = '',
        public int $smtpPort = 587,
        public string $smtpUsername = '',
        public string $smtpPassword = '',
        public string $smtpFrom = '',
        public bool $smtpStarttls = true,
        public bool $smtpSsl = false,
        public string $dataDir = '',
        public string $defaultDesign = '',
        public string $authMode = Auth::MODE_OFF,
        public int $minPasswordLength = self::DEFAULT_MIN_PASSWORD_LENGTH,
        public string $secretKey = '',
        public string $language = 'de',
        public string $cardsDir = '',
    ) {
        $this->authMode = self::normalizeAuthMode($this->authMode);
        $this->minPasswordLength = self::normalizeMinPasswordLength($this->minPasswordLength);
        $this->publicBaseUrl = self::resolvePublicBaseUrl($this->publicBaseUrl);
        $this->language = self::normalizeLanguage($this->language);
        if ($this->dataDir === '') {
            $this->dataDir = QSLMAIL_ROOT . '/data';
        }
        if ($this->defaultDesign === '') {
            $this->defaultDesign = QSLMAIL_ROOT . '/assets/do4xy-qsl-card.png';
        }
        if ($this->cardsDir === '') {
            $this->cardsDir = QSLMAIL_ROOT . '/assets/karten';
        }
    }

    public function resolvedPublicBaseUrl(): string
    {
        return self::resolvePublicBaseUrl($this->publicBaseUrl);
    }

    public static function resolvePublicBaseUrl(string $configured): string
    {
        $candidate = trim($configured);
        if ($candidate === '') {
            return self::DEFAULT_PUBLIC_BASE_URL;
        }
        $parts = parse_url($candidate);
        if (!is_array($parts)) {
            return self::DEFAULT_PUBLIC_BASE_URL;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            return self::DEFAULT_PUBLIC_BASE_URL;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return self::DEFAULT_PUBLIC_BASE_URL;
        }
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($host === '' || !self::isPublicDomainHost($host)) {
            return self::DEFAULT_PUBLIC_BASE_URL;
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        if ($port === 8080 || ($port !== null && ($port < 1 || $port > 65535))) {
            return self::DEFAULT_PUBLIC_BASE_URL;
        }
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        $portPart = ($port !== null && $port !== 443) ? ':' . $port : '';
        return 'https://' . $host . $portPart . $path;
    }

    private static function isPublicDomainHost(string $host): bool
    {
        $bare = trim($host, '[]');
        if ($bare === '' || filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        if ($bare === 'localhost' || str_ends_with($bare, '.localhost') || str_ends_with($bare, '.local')) {
            return false;
        }
        if (!str_contains($bare, '.')) {
            return false;
        }
        $labels = explode('.', $bare);
        foreach ($labels as $label) {
            if ($label === '' || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label) !== 1) {
                return false;
            }
        }
        $tld = $labels[count($labels) - 1];
        return preg_match('/^[a-z]{2,}$/', $tld) === 1;
    }

    /** Unknown values fall back to "local" so a typo never opens the operator pages. */
    public static function normalizeAuthMode(string $mode): string
    {
        $mode = strtolower(trim($mode));
        if ($mode === '') {
            return Auth::MODE_OFF;
        }
        return in_array($mode, [Auth::MODE_OFF, Auth::MODE_LOCAL, Auth::MODE_WAVELOG], true) ? $mode : Auth::MODE_LOCAL;
    }

    public static function normalizeMinPasswordLength(int $length): int
    {
        return max(self::MIN_PASSWORD_LENGTH_FLOOR, min(self::MIN_PASSWORD_LENGTH_CEILING, $length));
    }

    /** Missing or unknown values stay German, matching installations without the key. */
    public static function normalizeLanguage(string $language): string
    {
        $language = strtolower(trim($language));
        return preg_match('/^[a-z]{2}$/', $language) === 1 ? $language : 'de';
    }

    public function wavelogConfigured(): bool
    {
        return $this->wavelogUrl !== '' && $this->wavelogToken !== '';
    }

    public function qrzConfigured(): bool
    {
        return $this->qrzUsername !== '' && $this->qrzPassword !== '';
    }

    public function hamqthConfigured(): bool
    {
        return $this->hamqthUsername !== '' && $this->hamqthPassword !== '';
    }

    public function smtpConfigured(): bool
    {
        return $this->smtpHost !== '' && $this->smtpFrom !== '';
    }

    public static function load(): self
    {
        $data = [];
        $path = getenv('QSLMAIL_CONFIG') ?: (QSLMAIL_ROOT . '/config.toml');
        if (is_string($path) && is_file($path)) {
            $data = Toml::parse((string) file_get_contents($path));
        }
        $qrz = is_array($data['qrz'] ?? null) ? $data['qrz'] : [];
        $hamqth = is_array($data['hamqth'] ?? null) ? $data['hamqth'] : [];
        $smtp = is_array($data['smtp'] ?? null) ? $data['smtp'] : [];
        $auth = is_array($data['auth'] ?? null) ? $data['auth'] : [];

        return new self(
            wavelogUrl: rtrim(self::env('WAVELOG_URL', (string) ($data['wavelog_url'] ?? '')), '/'),
            wavelogToken: self::env('WAVELOG_TOKEN', (string) ($data['wavelog_token'] ?? '')),
            publicBaseUrl: self::resolvePublicBaseUrl(self::env('PUBLIC_BASE_URL', (string) ($data['public_base_url'] ?? self::DEFAULT_PUBLIC_BASE_URL))),
            qrzUsername: self::env('QRZ_USERNAME', (string) ($qrz['username'] ?? '')),
            qrzPassword: self::env('QRZ_PASSWORD', (string) ($qrz['password'] ?? '')),
            hamqthUsername: self::env('HAMQTH_USERNAME', (string) ($hamqth['username'] ?? '')),
            hamqthPassword: self::env('HAMQTH_PASSWORD', (string) ($hamqth['password'] ?? '')),
            smtpHost: self::env('SMTP_HOST', (string) ($smtp['host'] ?? '')),
            smtpPort: (int) self::env('SMTP_PORT', (string) ($smtp['port'] ?? 587)),
            smtpUsername: self::env('SMTP_USERNAME', (string) ($smtp['username'] ?? '')),
            smtpPassword: self::env('SMTP_PASSWORD', (string) ($smtp['password'] ?? '')),
            smtpFrom: self::env('SMTP_FROM', (string) ($smtp['from_addr'] ?? '')),
            smtpStarttls: self::envBool('SMTP_STARTTLS', (bool) ($smtp['starttls'] ?? true)),
            smtpSsl: self::envBool('SMTP_SSL', (bool) ($smtp['use_ssl'] ?? false)),
            dataDir: self::env('QSLMAIL_DATA', (string) ($data['data_dir'] ?? (QSLMAIL_ROOT . '/data'))),
            authMode: self::env('QSLMAIL_AUTH_MODE', (string) ($auth['mode'] ?? Auth::MODE_OFF)),
            minPasswordLength: (int) self::env('QSLMAIL_MIN_PASSWORD_LENGTH', (string) ($auth['min_password_length'] ?? self::DEFAULT_MIN_PASSWORD_LENGTH)),
            secretKey: self::env('QSLMAIL_SECRET_KEY', (string) ($auth['secret_key'] ?? '')),
            language: self::env('QSLMAIL_LANGUAGE', (string) ($data['language'] ?? 'de')),
        );
    }

    private static function env(string $name, string $default): string
    {
        $value = getenv($name);
        return $value === false ? $default : $value;
    }

    private static function envBool(string $name, bool $default): bool
    {
        $value = getenv($name);
        if ($value === false) {
            return $default;
        }
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}
