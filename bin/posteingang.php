<?php
declare(strict_types=1);

// Gegenkarten aus Antworten auf QSL-Mails im Hintergrund übernehmen:
//   php bin/posteingang.php
//   php bin/posteingang.php --budget=120
// Als derselbe Systembenutzer ausführen, unter dem PHP für die Website läuft.
// Ein zweiter Lauf startet nicht, solange die Sperre data/posteingang.lock gehalten wird.

use QslMail\Application;
use QslMail\Config;
use QslMail\ImapError;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

$budget = 120.0;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--budget=(\d+(?:\.\d+)?)$/', $arg, $match) === 1 && (float) $match[1] >= 1.0) {
        $budget = (float) $match[1];
        continue;
    }
    fwrite(STDERR, "Verwendung: php bin/posteingang.php [--budget=120]\n");
    exit(2);
}

$config = Config::load();
$switchedOn = $config->inboxEnabled;
if (is_file($config->dataDir . '/qslmail.db')) {
    $stored = (new QslMail\Store($config->dataDir, $config->cardsDir))->getGlobalSetting(Application::SETTING_INBOX_ENABLED);
    if ($stored !== null) {
        $switchedOn = $stored === '1';
    }
}
if (!$switchedOn) {
    fwrite(STDOUT, "Der Posteingang ist ausgeschaltet (Admin-Seite /posteingang oder [inbox] enabled).\n");
    exit(0);
}
$problem = $config->inboxProblem();
if ($problem !== null) {
    fwrite(STDERR, $problem . ".\n");
    exit(1);
}

$memory = trim((string) ini_get('memory_limit'));
if ($memory !== '-1' && preg_match('/^(\d+)([KMG]?)$/i', $memory, $m) === 1) {
    $mb = (int) $m[1] * match (strtoupper($m[2])) { 'G' => 1024, 'M' => 1, 'K' => 1 / 1024, default => 1 / 1048576 };
    if ($mb < 512) {
        ini_set('memory_limit', '512M');
    }
}

$dataDir = $config->dataDir;
if (!is_dir($dataDir) && !mkdir($dataDir, 0775, true) && !is_dir($dataDir)) {
    fwrite(STDERR, "data/ lässt sich nicht anlegen.\n");
    exit(1);
}
$log = static function (string $text) use ($dataDir): void {
    file_put_contents($dataDir . '/posteingang.log', gmdate('c') . ' ' . $text . "\n", FILE_APPEND | LOCK_EX);
};

$lock = fopen($dataDir . '/posteingang.lock', 'c');
if ($lock === false) {
    fwrite(STDERR, "data/posteingang.lock lässt sich nicht öffnen.\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    $log('Lauf übersprungen, ein anderer Lauf hält die Sperre.');
    fwrite(STDOUT, "Ein Posteingangslauf läuft bereits.\n");
    exit(0);
}

$started = microtime(true);
$code = 0;
try {
    $stats = (new Application($config))->processInbox($budget);
    $summary = sprintf(
        'übernommen %d, zur Prüfung %d, ignoriert %d, schon bekannt %d, in Wavelog bestätigt %d, Bestätigung offen %d, alte Mails gelöscht %d, %s, %.1f s',
        $stats['accepted'],
        $stats['review'],
        $stats['ignored'],
        $stats['repeated'],
        $stats['confirmed'],
        $stats['pending'],
        $stats['deleted'],
        $stats['incomplete'] ? 'Rest folgt im nächsten Lauf' : 'vollständig',
        microtime(true) - $started,
    );
    foreach ($stats['cleanup'] as $line) {
        $log($line);
        fwrite(STDOUT, $line . "\n");
    }
    $log($summary);
    fwrite(STDOUT, $summary . "\n");
} catch (Throwable $exc) {
    $reason = $exc instanceof ImapError ? $exc->getMessage() : get_class($exc);
    $log('Lauf fehlgeschlagen: ' . $reason);
    fwrite(STDERR, 'Der Posteingangslauf ist fehlgeschlagen: ' . $reason . "\n");
    $code = 1;
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
exit($code);
