<?php
declare(strict_types=1);

// Benutzerverwaltung auf dem Server, z. B. für den ersten Administrator:
//   php bin/benutzer.php admin-anlegen <name>
//   php bin/benutzer.php passwort-setzen <name>
//   php bin/benutzer.php liste
// Als derselbe Systembenutzer ausführen, unter dem PHP für die Website läuft,
// damit die SQLite-Datei schreibbar bleibt.

use QslMail\Auth;
use QslMail\AuthUser;
use QslMail\Config;
use QslMail\LocalUserDirectory;
use QslMail\Store;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

const USAGE = <<<TXT
Verwendung:
  php bin/benutzer.php admin-anlegen <name>    Administrator anlegen
  php bin/benutzer.php passwort-setzen <name>  Passwort neu setzen und alle Sitzungen beenden
  php bin/benutzer.php liste                   Benutzer auflisten

TXT;

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . "\n");
    exit($code);
}

function readSecret(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $interactive = function_exists('stream_isatty') && stream_isatty(STDIN);
    if ($interactive) {
        shell_exec('stty -echo 2>/dev/null');
        register_shutdown_function(static fn() => shell_exec('stty echo 2>/dev/null'));
    }
    $line = fgets(STDIN);
    if ($interactive) {
        shell_exec('stty echo 2>/dev/null');
        fwrite(STDOUT, "\n");
    }
    if ($line === false) {
        fail('Keine Eingabe erhalten.');
    }
    return rtrim($line, "\r\n");
}

function readNewPassword(int $minLength): string
{
    $password = readSecret('Neues Passwort (mindestens ' . $minLength . ' Zeichen): ');
    $problem = LocalUserDirectory::passwordProblem($password, $minLength);
    if ($problem !== null) {
        fail($problem);
    }
    if (!hash_equals($password, readSecret('Passwort wiederholen: '))) {
        fail('Die beiden Passwörter stimmen nicht überein.');
    }
    return $password;
}

$command = $argv[1] ?? '';
$username = trim($argv[2] ?? '');
if (!in_array($command, ['admin-anlegen', 'passwort-setzen', 'liste'], true)) {
    fwrite(STDERR, USAGE);
    exit(2);
}
if ($command !== 'liste' && $username === '') {
    fwrite(STDERR, USAGE);
    exit(2);
}

$config = Config::load();
$store = new Store($config->dataDir);
$now = time();

if ($command === 'liste') {
    $users = $store->listUsers();
    if ($users === []) {
        fwrite(STDOUT, "Noch keine Benutzer.\n");
    }
    foreach ($users as $user) {
        fwrite(STDOUT, sprintf(
            "%-32s %-14s %s\n",
            $user['username'],
            AuthUser::roleLabel($user['role']),
            $user['active'] ? 'aktiv' : 'deaktiviert',
        ));
    }
    exit(0);
}

if ($command === 'admin-anlegen') {
    $problem = LocalUserDirectory::usernameProblem($username);
    if ($problem !== null) {
        fail($problem);
    }
    if ($store->getUserByUsername($username) !== null) {
        fail('Den Benutzer ' . $username . ' gibt es schon. Passwort neu setzen mit: php bin/benutzer.php passwort-setzen ' . $username);
    }
    $password = readNewPassword($config->minPasswordLength);
    $store->createUser($username, LocalUserDirectory::hashPassword($password), AuthUser::ROLE_ADMIN, false);
    $store->logAuthEvent('cli_admin_created', $username, '', $now);
    fwrite(STDOUT, 'Administrator ' . $username . " angelegt.\n");
} else {
    $user = $store->getUserByUsername($username);
    if ($user === null) {
        fail('Den Benutzer ' . $username . ' gibt es nicht.');
    }
    $password = readNewPassword($config->minPasswordLength);
    $store->updateUserPassword($user['id'], LocalUserDirectory::hashPassword($password), false);
    $store->deleteSessionsForUser(LocalUserDirectory::SOURCE, (string) $user['id']);
    $store->logAuthEvent('cli_password_set', $user['username'], '', $now);
    fwrite(STDOUT, 'Passwort für ' . $user['username'] . " gesetzt, alle Sitzungen beendet.\n");
}

if ($config->authMode === Auth::MODE_OFF) {
    fwrite(STDOUT, "Hinweis: Die Anmeldung ist noch ausgeschaltet. Zum Einschalten in config.toml unter [auth] mode = \"local\" setzen.\n");
}
exit(0);
