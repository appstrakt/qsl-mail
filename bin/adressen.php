<?php
declare(strict_types=1);

// Fehlende E-Mail-Adressen der QSO-Partner im Hintergrund laden:
//   php bin/adressen.php
//   php bin/adressen.php --budget=60
// Als derselbe Systembenutzer ausführen, unter dem PHP für die Website läuft,
// damit data/ schreibbar bleibt. Ein zweiter Lauf startet nicht, solange die
// Sperre data/adressen.lock gehalten wird.

use QslMail\Application;
use QslMail\Config;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

$budget = 60.0;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--budget=(\d+(?:\.\d+)?)$/', $arg, $match) === 1) {
        $budget = (float) $match[1];
        continue;
    }
    fwrite(STDERR, "Verwendung: php bin/adressen.php [--budget=60]\n");
    exit(2);
}
if ($budget < 1.0) {
    fwrite(STDERR, "Das Zeitbudget muss mindestens 1 Sekunde sein.\n");
    exit(2);
}

$config = Config::load();
$dataDir = $config->dataDir;
if (!is_dir($dataDir) && !mkdir($dataDir, 0775, true) && !is_dir($dataDir)) {
    fwrite(STDERR, "data/ lässt sich nicht anlegen.\n");
    exit(1);
}

$lockPath = $dataDir . '/adressen.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    $line = gmdate('c') . " Lauf übersprungen, ein anderer Lauf hält die Sperre.\n";
    file_put_contents($dataDir . '/adressen.log', $line, FILE_APPEND | LOCK_EX);
    fwrite(STDOUT, "Ein Adresslauf läuft bereits.\n");
    exit(0);
}

$started = microtime(true);
try {
    $app = new Application($config);
    $stats = $app->lookupMissingAddresses($budget);
    $elapsed = round(microtime(true) - $started, 1);
    $summary = sprintf(
        'Konten %d, geprüft %d, gefunden %d, ohne Adresse %d, fehlgeschlagen %d, übersprungen %d, %s, %.1f s',
        $stats['accounts'],
        $stats['checked'],
        $stats['found'],
        $stats['missing'],
        $stats['failed'],
        $stats['skipped'],
        $stats['incomplete'] ? 'Zeitbudget erreicht' : 'vollständig',
        $elapsed,
    );
    $line = gmdate('c') . ' ' . $summary . "\n";
    file_put_contents($dataDir . '/adressen.log', $line, FILE_APPEND | LOCK_EX);
    fwrite(STDOUT, $summary . "\n");
    exit($stats['failed'] > 0 && $stats['found'] === 0 && $stats['checked'] === 0 ? 1 : 0);
} catch (Throwable $exc) {
    $line = gmdate('c') . " Lauf fehlgeschlagen.\n";
    file_put_contents($dataDir . '/adressen.log', $line, FILE_APPEND | LOCK_EX);
    fwrite(STDERR, "Der Adresslauf ist fehlgeschlagen.\n");
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
