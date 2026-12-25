<?php
declare(strict_types=1);

namespace QslMail;

final class Config
{
    public function __construct(
        public string $wavelogUrl = '',
        public string $wavelogToken = '',
        public string $publicBaseUrl = 'http://127.0.0.1:8080',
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
    ) {
        if ($this->dataDir === '') {
            $this->dataDir = QSLMAIL_ROOT . '/data';
        }
        if ($this->defaultDesign === '') {
            $this->defaultDesign = QSLMAIL_ROOT . '/assets/do4xy-qsl-card.png';
        }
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

        return new self(
            wavelogUrl: rtrim(self::env('WAVELOG_URL', (string) ($data['wavelog_url'] ?? '')), '/'),
            wavelogToken: self::env('WAVELOG_TOKEN', (string) ($data['wavelog_token'] ?? '')),
            publicBaseUrl: rtrim(self::env('PUBLIC_BASE_URL', (string) ($data['public_base_url'] ?? 'http://127.0.0.1:8080')), '/'),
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
