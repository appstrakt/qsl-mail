<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'QslMail\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $short = substr($class, strlen($prefix));
    $map = [
        'HttpResponse' => 'Http.php',
        'HttpClient' => 'Http.php',
        'CurlHttpClient' => 'Http.php',
        'WavelogError' => 'Wavelog.php',
        'WavelogApi' => 'Wavelog.php',
        'WavelogClient' => 'Wavelog.php',
        'QrzClient' => 'Callbook.php',
        'HamQthClient' => 'Callbook.php',
        'Mailer' => 'Mailer.php',
        'SmtpMailer' => 'Mailer.php',
        'ImapError' => 'ImapClient.php',
        'BackupError' => 'Backup.php',
    ];
    $path = __DIR__ . '/' . ($map[$short] ?? (str_replace('\\', '/', $short) . '.php'));
    if (is_file($path)) {
        require_once $path;
    }
});

const QSLMAIL_ROOT = __DIR__ . '/..';
