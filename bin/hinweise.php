<?php
declare(strict_types=1);

// Tägliche Hinweise zu erhaltenen und angefragten QSL-Karten:
//   php bin/hinweise.php
// Als derselbe Systembenutzer ausführen, unter dem PHP für die Website läuft.
// Ein zweiter Lauf startet nicht, solange die Sperre data/hinweise.lock gehalten wird.

use QslMail\Application;
use QslMail\Config;
use QslMail\I18n;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

if (($argv[1] ?? '') !== '') {
    fwrite(STDERR, "Verwendung: php bin/hinweise.php\n");
    exit(2);
}

$config = Config::load();
I18n::boot($config->language);
$dataDir = $config->dataDir;
if (!is_dir($dataDir) && !mkdir($dataDir, 0775, true) && !is_dir($dataDir)) {
    fwrite(STDERR, "data/ lässt sich nicht anlegen.\n");
    exit(1);
}

$log = static function (string $text) use ($dataDir): void {
    file_put_contents($dataDir . '/hinweise.log', gmdate('c') . ' ' . $text . "\n", FILE_APPEND | LOCK_EX);
};

$lock = fopen($dataDir . '/hinweise.lock', 'c');
if ($lock === false) {
    fwrite(STDERR, "data/hinweise.lock lässt sich nicht öffnen.\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    $log('Lauf übersprungen, ein anderer Lauf hält die Sperre.');
    fwrite(STDOUT, "Ein Hinweislauf läuft bereits.\n");
    exit(0);
}

$started = microtime(true);
$code = 0;
try {
    $stats = (new Application($config))->sendDailyNotices();
    $summary = sprintf(
        'gesendet %d, übersprungen %d, fehlgeschlagen %d, %.1f s',
        $stats['sent'],
        $stats['skipped'],
        $stats['failed'],
        microtime(true) - $started,
    );
    $log($summary);
    fwrite(STDOUT, $summary . "\n");
    $code = $stats['failed'] > 0 ? 1 : 0;
} catch (Throwable) {
    $log('Lauf fehlgeschlagen.');
    fwrite(STDERR, "Der Hinweislauf ist fehlgeschlagen.\n");
    $code = 1;
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
exit($code);
