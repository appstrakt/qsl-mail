<?php
declare(strict_types=1);

// Admin-Layouts der Standardkarten von einer Installation auf eine andere übernehmen.
// Zuordnung über den Dateinamen in assets/karten/, nicht über die lokale Design-ID.
//   php bin/kartenlayouts.php export <verzeichnis>
//   php bin/kartenlayouts.php import <verzeichnis>
// Als derselbe Systembenutzer ausführen, unter dem PHP für die Website läuft,
// damit data/ lesbar bzw. schreibbar bleibt. Import erst, nachdem die Seite einmal geöffnet wurde.
// <verzeichnis> ist ein frei gewählter Ordner, zum Beispiel /tmp/qsl-kartenlayouts,
// nicht assets/karten/ und nicht data/.
// Für das Repo kartenlayouts.json und logos/ aus dem Export nach assets/karten/ kopieren.
// Exportiert werden nur die gemeinsamen Admin-Layouts und ihre Logos.
// Benutzerkopien, Konten und Token bleiben unberührt.

use QslMail\CardLayout;
use QslMail\Config;
use QslMail\Store;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

const USAGE = <<<TXT
Verwendung:
  php bin/kartenlayouts.php export <verzeichnis>  Admin-Layouts und Logos der Standardkarten schreiben
  php bin/kartenlayouts.php import <verzeichnis>  Diese Layouts auf dieser Installation einlesen

<verzeichnis> ist ein frei gewählter Ordner, zum Beispiel /tmp/qsl-kartenlayouts, nicht assets/karten/ und nicht data/.
Export legt den Ordner an, falls er fehlt. Ein vorhandener Ordner muss leer sein.
Export schreibt kartenlayouts.json und, falls vorhanden, die Logos unter logos/.
Für das Repo den Inhalt des Exports nach assets/karten/ kopieren.
Diesen Ordner auf die Zielinstallation kopieren. Import braucht den vorhandenen Ordner mit kartenlayouts.json.
Beide Befehle im Installationsordner von qsl-mail ausführen, als derselbe Systembenutzer wie die Website.
Import erst, nachdem die Seite einmal geöffnet wurde.
Zuordnung über den Dateinamen in assets/karten/. Eigene Layouts der Benutzer bleiben unverändert.

TXT;

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . "\n");
    exit($code);
}

$command = $argv[1] ?? '';
$target = $argv[2] ?? '';
$cardsOverride = '';
foreach (array_slice($argv, 3) as $arg) {
    if (str_starts_with($arg, '--karten=')) {
        $cardsOverride = substr($arg, strlen('--karten='));
        continue;
    }
    fwrite(STDERR, USAGE);
    exit(2);
}
if (!in_array($command, ['export', 'import'], true) || $target === '') {
    fwrite(STDERR, USAGE);
    exit(2);
}

$config = Config::load();
$cardsDir = $cardsOverride !== '' ? $cardsOverride : $config->cardsDir;
$store = new Store($config->dataDir, $cardsDir);
$store->syncSharedCards();

if ($command === 'export') {
    exportLayouts($store, $target);
    exit(0);
}
importLayouts($store, $target);
exit(0);

function exportLayouts(Store $store, string $directory): void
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
    $logoDir = $directory . '/logos';
    $cards = [];
    foreach ($store->listBlankCards() as $design) {
        $file = basename((string) $design['file_name']);
        $key = 'd:' . (string) $design['id'];
        $layout = $store->adoptSharedLayout($key);
        $logoPath = $store->logoPath(Store::GLOBAL_ACCOUNT_ID, $key);
        if ($layout === null) {
            $layout = CardLayout::bundledFor($file, $store->cardsDir);
            $logoPath = CardLayout::bundledLogoFor($file, $store->cardsDir) ?? $logoPath;
        }
        $hasLogo = is_file($logoPath);
        if ($layout === null && !$hasLogo) {
            continue;
        }
        $entry = ['file' => $file];
        if ($layout !== null) {
            $entry['layout'] = $layout;
        }
        if ($hasLogo) {
            if (!is_dir($logoDir) && !mkdir($logoDir, 0775, true) && !is_dir($logoDir)) {
                fail('Das Logo-Verzeichnis lässt sich nicht anlegen.');
            }
            $logoName = $file . '.png';
            if (!copy($logoPath, $logoDir . '/' . $logoName)) {
                fail('Das Logo zu ' . $file . ' lässt sich nicht kopieren.');
            }
            $entry['logo'] = 'logos/' . $logoName;
        }
        $cards[] = $entry;
    }
    $json = json_encode(['version' => 1, 'cards' => $cards], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    if (file_put_contents($directory . '/kartenlayouts.json', $json . "\n") === false) {
        fail('Die Layoutdatei lässt sich nicht schreiben.');
    }
    fwrite(STDOUT, count($cards) . " Admin-Layout" . (count($cards) === 1 ? '' : 's') . " der Standardkarten exportiert, zugeordnet über den Dateinamen.\n");
    fwrite(STDOUT, "Benutzerkopien, Konten und Token sind nicht enthalten.\n");
}

function importLayouts(Store $store, string $directory): void
{
    $manifest = $directory . '/kartenlayouts.json';
    if (!is_file($manifest)) {
        fail('In dem Verzeichnis fehlt kartenlayouts.json.');
    }
    $raw = json_decode((string) file_get_contents($manifest), true);
    if (!is_array($raw) || !is_array($raw['cards'] ?? null)) {
        fail('kartenlayouts.json ist ungültig.');
    }
    if ($store->listBlankCards() === []) {
        fail('Keine Standardkarte ist registriert. Die Zielinstallation zuerst einmal starten.');
    }
    $imported = 0;
    $missing = [];
    foreach ($raw['cards'] as $entry) {
        if (!is_array($entry)) {
            fail('Ein Eintrag in kartenlayouts.json ist ungültig.');
        }
        $file = basename((string) ($entry['file'] ?? ''));
        if ($file === '' || $file !== (string) ($entry['file'] ?? '')) {
            fail('Ein Dateiname in kartenlayouts.json ist ungültig.');
        }
        $design = $store->blankCardByFile($file);
        if ($design === null) {
            $missing[] = $file;
            continue;
        }
        $key = 'd:' . (string) $design['id'];
        if (isset($entry['layout'])) {
            try {
                $layout = CardLayout::normalize($entry['layout']);
            } catch (\InvalidArgumentException $exc) {
                fail('Layout für ' . $file . ' ist ungültig: ' . $exc->getMessage());
            }
            if ((string) ($entry['logo'] ?? '') === '' && CardLayout::hasLogo($layout)
                && $store->adoptSharedLayout($key) === null && !is_file($store->logoPath(Store::GLOBAL_ACCOUNT_ID, $key))) {
                $bundledLogo = CardLayout::bundledLogoFor($file, $store->cardsDir);
                if ($bundledLogo !== null) {
                    $store->saveLogo(Store::GLOBAL_ACCOUNT_ID, $key, (string) file_get_contents($bundledLogo));
                }
            }
            $store->saveSharedLayout($key, $layout);
        }
        $logoRel = (string) ($entry['logo'] ?? '');
        if ($logoRel !== '') {
            $logoFile = $directory . '/' . $logoRel;
            $realDir = realpath($directory);
            $realLogo = realpath($logoFile);
            if ($realDir === false || $realLogo === false || !str_starts_with($realLogo, $realDir . DIRECTORY_SEPARATOR)) {
                fail('Das Logo zu ' . $file . ' fehlt oder liegt außerhalb des Exportverzeichnisses.');
            }
            $bytes = (string) file_get_contents($realLogo);
            if ($bytes === '') {
                fail('Das Logo zu ' . $file . ' ist leer.');
            }
            $store->saveLogo(Store::GLOBAL_ACCOUNT_ID, $key, $bytes);
        }
        $imported++;
    }
    fwrite(STDOUT, $imported . " Admin-Layout" . ($imported === 1 ? '' : 's') . " eingelesen, zugeordnet über den Dateinamen.\n");
    fwrite(STDOUT, "Eigene Layouts der Benutzer bleiben unverändert.\n");
    if ($missing !== []) {
        fail('Nicht registriert, deshalb übersprungen: ' . implode(', ', $missing) . '.');
    }
}
