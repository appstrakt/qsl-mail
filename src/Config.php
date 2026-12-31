<?php
declare(strict_types=1);

namespace QslMail;

final class Config
{
    public const DEFAULT_PUBLIC_BASE_URL = 'https://do4xy.de/qsl-mail';
    public const DEFAULT_MIN_PASSWORD_LENGTH = 8;
    public const MIN_PASSWORD_LENGTH_FLOOR = 6;
    public const MIN_PASSWORD_LENGTH_CEILING = 128;
    public const DEFAULT_IDLE_TIMEOUT_MINUTES = 10;
    public const IDLE_TIMEOUT_MINUTES_CEILING = 1440;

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
        public int $idleTimeoutMinutes = self::DEFAULT_IDLE_TIMEOUT_MINUTES,
        public string $secretKey = '',
        public string $language = 'de',
        public string $cardsDir = '',
        public bool $inboxEnabled = false,
        public string $inboxReplyAddr = '',
        public bool $inboxPlusAddressing = false,
        public string $inboxHost = '',
        public int $inboxPort = 993,
        public string $inboxSecurity = 'ssl',
        public string $inboxUsername = '',
        public string $inboxPassword = '',
        public string $inboxFolder = 'INBOX',
        public string $inboxProcessedFolder = 'QSL-Verarbeitet',
        public string $inboxReviewFolder = 'QSL-Pruefen',
        public int $inboxMaxMessageMb = 25,
        public int $inboxMaxPerRun = 50,
        public string $inboxSince = '',
        public int $inboxProcessedRetentionDays = 90,
        public int $inboxReviewRetentionDays = 0,
    ) {
        $this->inboxProcessedRetentionDays = max(0, min(3650, $this->inboxProcessedRetentionDays));
        $this->inboxReviewRetentionDays = max(0, min(3650, $this->inboxReviewRetentionDays));
        $this->inboxReplyAddr = trim($this->inboxReplyAddr);
        $this->inboxHost = trim($this->inboxHost);
        $this->inboxSecurity = strtolower(trim($this->inboxSecurity));
        $this->inboxFolder = trim($this->inboxFolder) ?: 'INBOX';
        $this->inboxProcessedFolder = trim($this->inboxProcessedFolder) ?: 'QSL-Verarbeitet';
        $this->inboxReviewFolder = trim($this->inboxReviewFolder) ?: 'QSL-Pruefen';
        $this->inboxMaxMessageMb = max(1, min(50, $this->inboxMaxMessageMb));
        $this->inboxMaxPerRun = max(1, min(500, $this->inboxMaxPerRun));
        $this->inboxSince = trim($this->inboxSince);
        $this->authMode = self::normalizeAuthMode($this->authMode);
        $this->minPasswordLength = self::normalizeMinPasswordLength($this->minPasswordLength);
        $this->idleTimeoutMinutes = self::normalizeIdleTimeoutMinutes($this->idleTimeoutMinutes);
        $this->publicBaseUrl = self::resolvePublicBaseUrl($this->publicBaseUrl);
        $this->language = self::normalizeLanguage($this->language);
        if ($this->dataDir === '') {
            $this->dataDir = QSLMAIL_ROOT . '/data';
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

    /** Missing, zero or negative values keep the default of 10 minutes. */
    public static function normalizeIdleTimeoutMinutes(int $minutes): int
    {
        if ($minutes < 1) {
            return self::DEFAULT_IDLE_TIMEOUT_MINUTES;
        }
        return min(self::IDLE_TIMEOUT_MINUTES_CEILING, $minutes);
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

    /** Only a complete, valid [inbox] section allows receiving; Application::inboxActive() adds the admin switch. */
    public function inboxConfigured(): bool
    {
        return $this->inboxProblem() === null;
    }

    /** First problem of the [inbox] settings, without any configured value. */
    public function inboxProblem(): ?string
    {
        if (filter_var($this->inboxReplyAddr, FILTER_VALIDATE_EMAIL) === false) {
            return '[inbox] reply_addr fehlt oder ist keine gültige E-Mail-Adresse';
        }
        if (preg_match('/^[A-Za-z0-9.-]+$/', $this->inboxHost) !== 1) {
            return '[inbox] imap_host fehlt oder ist ungültig';
        }
        if ($this->inboxPort < 1 || $this->inboxPort > 65535) {
            return '[inbox] imap_port ist ungültig';
        }
        $loopback = in_array(strtolower($this->inboxHost), ['127.0.0.1', 'localhost'], true);
        if (!in_array($this->inboxSecurity, ['ssl', 'starttls'], true) && !($this->inboxSecurity === 'none' && $loopback)) {
            return '[inbox] imap_security muss ssl oder starttls sein';
        }
        if ($this->inboxUsername === '' || $this->inboxPassword === '') {
            return '[inbox] imap_username und imap_password werden benötigt';
        }
        $folders = array_map('strtolower', [$this->inboxFolder, $this->inboxProcessedFolder, $this->inboxReviewFolder]);
        if (count(array_unique($folders)) !== 3 || preg_match('/[\x00-\x1f*%]/', implode('', $folders)) === 1) {
            return '[inbox] folder, processed_folder und review_folder müssen drei verschiedene, gültige Ordner sein';
        }
        if ($this->inboxSince !== '') {
            $since = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->inboxSince);
            if ($since === false || $since->format('Y-m-d') !== $this->inboxSince) {
                return '[inbox] since muss ein Datum JJJJ-MM-TT sein';
            }
        }
        return null;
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
        $inbox = is_array($data['inbox'] ?? null) ? $data['inbox'] : [];
        $inboxValue = static fn(string $key, string $default = ''): string => self::env('INBOX_' . strtoupper($key), (string) ($inbox[$key] ?? $default));
        $inboxSecurity = strtolower(trim($inboxValue('imap_security', 'ssl')));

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
            idleTimeoutMinutes: (int) self::env('QSLMAIL_IDLE_TIMEOUT_MINUTES', (string) ($auth['idle_timeout_minutes'] ?? self::DEFAULT_IDLE_TIMEOUT_MINUTES)),
            secretKey: self::env('QSLMAIL_SECRET_KEY', (string) ($auth['secret_key'] ?? '')),
            language: self::env('QSLMAIL_LANGUAGE', (string) ($data['language'] ?? 'de')),
            inboxEnabled: self::envBool('INBOX_ENABLED', (bool) ($inbox['enabled'] ?? false)),
            inboxReplyAddr: $inboxValue('reply_addr'),
            inboxPlusAddressing: self::envBool('INBOX_PLUS_ADDRESSING', (bool) ($inbox['plus_addressing'] ?? false)),
            inboxHost: $inboxValue('imap_host'),
            inboxPort: (int) $inboxValue('imap_port', $inboxSecurity === 'starttls' ? '143' : '993'),
            inboxSecurity: $inboxSecurity,
            inboxUsername: $inboxValue('imap_username'),
            inboxPassword: $inboxValue('imap_password'),
            inboxFolder: $inboxValue('folder', 'INBOX'),
            inboxProcessedFolder: $inboxValue('processed_folder', 'QSL-Verarbeitet'),
            inboxReviewFolder: $inboxValue('review_folder', 'QSL-Pruefen'),
            inboxMaxMessageMb: (int) $inboxValue('max_message_mb', '25'),
            inboxMaxPerRun: (int) $inboxValue('max_per_run', '50'),
            inboxSince: $inboxValue('since'),
            inboxProcessedRetentionDays: self::days($inboxValue('processed_retention_days', '90'), 90),
            inboxReviewRetentionDays: self::days($inboxValue('review_retention_days', '0'), 0),
        );
    }

    /** A mistyped retention must not delete anything. */
    private static function days(string $value, int $default): int
    {
        $value = trim($value);
        if ($value === '') {
            return $default;
        }
        return ctype_digit($value) ? (int) min((float) $value, 3650) : 0;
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
