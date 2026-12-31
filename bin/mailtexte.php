<?php
declare(strict_types=1);

// Standard-E-Mail-Texte von einer Installation auf eine andere übernehmen.
//   php bin/mailtexte.php export <verzeichnis>
//   php bin/mailtexte.php import <verzeichnis>
// Als derselbe Systembenutzer ausführen, unter dem PHP für die Website läuft.
// Export schreibt mailtexte.json mit den Admin-Vorgaben für PSE QSL und TNX QSL sowie dem Dankestext.
// Konten, Token und eigene Vorlagen der Konten sind nicht enthalten.

use QslMail\Config;
use QslMail\Store;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

const USAGE = <<<TXT
Verwendung:
  php bin/mailtexte.php export <verzeichnis>  Admin-Vorgaben und Dankestext schreiben
  php bin/mailtexte.php import <verzeichnis>  Diese Texte auf dieser Installation einlesen

<verzeichnis> ist ein frei gewählter Ordner, zum Beispiel /tmp/qsl-mailtexte, nicht assets/ und nicht data/.
Export legt den Ordner an, falls er fehlt. Ein vorhandener Ordner muss leer sein.
Export schreibt mailtexte.json mit PSE QSL, TNX QSL und dem Dankestext.
Diesen Ordner auf die Zielinstallation kopieren. Import braucht den vorhandenen Ordner mit mailtexte.json.
Beide Befehle im Installationsordner von qsl-mail ausführen, als derselbe Systembenutzer wie die Website.
Import erst, nachdem die Seite einmal geöffnet wurde.
Eigene Vorlagen der Konten, Konten und Token bleiben unberührt.

TXT;

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . "\n");
    exit($code);
}

$command = $argv[1] ?? '';
$target = $argv[2] ?? '';
if (!in_array($command, ['export', 'import'], true) || $target === '' || ($argv[3] ?? '') !== '') {
    fwrite(STDERR, USAGE);
    exit(2);
}

$config = Config::load();
$store = new Store($config->dataDir, $config->cardsDir);

if ($command === 'export') {
    exportMailTexts($store, $target);
    exit(0);
}
importMailTexts($store, $target);
exit(0);

function exportMailTexts(Store $store, string $directory): void
{
    if (is_file($directory)) {
        fail('Das Ziel ist eine Datei. Bitte ein Verzeichnis angeben.');
    }
    if (is_dir($directory) && (scandir($directory) ?: []) !== ['.', '..']) {
        fail('Das Zielverzeichnis ist nicht leer.');
    }
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        fail('Das Exportverzeichnis lässt sich nicht anlegen.');
    }
    $payload = $store->exportStandardMailTexts();
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($directory . '/mailtexte.json', $json . "\n") === false) {
        fail('Die Textdatei lässt sich nicht schreiben.');
    }
    fwrite(STDOUT, "Admin-Vorgaben und Dankestext exportiert.\n");
    fwrite(STDOUT, "Eigene Vorlagen der Konten, Konten und Token sind nicht enthalten.\n");
}

function importMailTexts(Store $store, string $directory): void
{
    $manifest = $directory . '/mailtexte.json';
    if (!is_file($manifest)) {
        fail('In dem Verzeichnis fehlt mailtexte.json.');
    }
    $raw = json_decode((string) file_get_contents($manifest), true);
    if (!is_array($raw)) {
        fail('mailtexte.json ist ungültig.');
    }
    $store->listAdminMailTemplates();
    try {
        $store->importStandardMailTexts($raw);
    } catch (\InvalidArgumentException $exc) {
        fail($exc->getMessage());
    }
    fwrite(STDOUT, "Admin-Vorgaben und Dankestext eingelesen.\n");
    fwrite(STDOUT, "Eigene Vorlagen der Konten bleiben unverändert.\n");
}
