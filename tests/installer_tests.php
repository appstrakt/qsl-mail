<?php
declare(strict_types=1);

use QslMail\Application;
use QslMail\Auth;
use QslMail\Config;
use QslMail\HttpClient;
use QslMail\HttpResponse;
use QslMail\Installer;
use QslMail\Store;
use QslMail\WavelogImport;

$installHttp = new class implements HttpClient {
    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        if (str_contains($url, '/api/v2/token')) {
            return new HttpResponse(200, json_encode(['data' => ['user_id' => 7, 'owner' => 'DL1ABC', 'scopes' => ['qso:read']]]));
        }
        return new HttpResponse(0, '');
    }
};

$installRoot = tempDir();
$installConfig = $installRoot . '/config.toml';
$installData = $installRoot . '/data';
mkdir($installData, 0775, true);
if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
    session_start();
}
$_SESSION = [];

$installer = new Installer($installConfig, $installData, $installHttp);
$welcome = $installer->handle('GET', '/install', [], []);
check(
    !$installer->finished()
    && $welcome->status === 200
    && str_contains($welcome->body, 'This installer sets up QSL-Mail')
    && str_contains($welcome->body, 'lang=de')
    && Installer::MIN_PHP === '8.2.0',
    'Installer startet auf Englisch, bietet Deutsch an und verlangt die PHP-Mindestversion von Wavelog'
);
$german = $installer->handle('GET', '/install', ['lang' => 'de'], []);
check(str_contains($german->body, 'Dieser Installer richtet QSL-Mail'), 'Installer spricht Deutsch, wenn Deutsch gewählt wird');

$installer->handle('POST', '/install', ['lang' => 'en'], []);
$requirements = $installer->handle('GET', '/install', ['lang' => 'en'], []);
check(
    str_contains($requirements->body, 'Requirements')
    && str_contains($requirements->body, 'PHP 8.2.0')
    && str_contains($requirements->body, 'pdo_sqlite'),
    'Installer zeigt die Voraussetzungsprüfung einschließlich PHP 8.2'
);

$installer->handle('POST', '/install', ['lang' => 'en'], []);
$same = $installer->handle('GET', '/install', ['lang' => 'en'], []);
check(str_contains($same->body, 'same server') && str_contains($same->body, 'read-only'), 'Installer fragt nach demselben Server und erklärt den nur lesenden Zugriff');

$missing = $installer->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'yes', 'wavelog_path' => '../does-not-exist']);
$manual = $installer->handle('GET', '/install', ['lang' => 'en'], []);
check(
    str_contains($manual->body, 'cannot be read') && str_contains($manual->body, 'by hand'),
    'Unlesbarer Wavelog-Pfad führt zu Hinweis und Handeingabe'
);

$wl = $installRoot . '/Wavelog';
mkdir($wl . '/application/config', 0775, true);
file_put_contents($wl . '/application/config/config.php', "<?php\n\$config['base_url'] = 'https://log.example.org/';\n\$config['callbook'] = 'qrz';\n\$config['qrz_username'] = 'DL1ABC';\n\$config['qrz_password'] = 'secret';\n\$config['hamqth_username'] = '';\n\$config['hamqth_password'] = '';\n");
$relative = ltrim(substr($wl, strlen(QSLMAIL_ROOT)), '/');
// Fixture liegt außerhalb des App-Roots; absoluter realpath über relativen Weg vom App-Root.
$relativePath = '../' . basename(dirname($installRoot)) === '' ? $wl : $wl;
$imported = WavelogImport::read($wl, QSLMAIL_ROOT);
check(
    ($imported['values']['wavelog_url'] ?? '') === 'https://log.example.org'
    && ($imported['values']['qrz_username'] ?? '') === 'DL1ABC'
    && ($imported['readonly'] ?? false) === true,
    'Wavelog-Import liest base_url und QRZ aus config.php nur lesend'
);

$_SESSION['install_step'] = 'same';
$installer->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'yes', 'wavelog_path' => $wl]);
$wavelogForm = $installer->handle('GET', '/install', ['lang' => 'en'], []);
check(
    str_contains($wavelogForm->body, 'https://log.example.org')
    && str_contains($wavelogForm->body, 'only read')
    && str_contains($wavelogForm->body, 'name="wavelog_url"'),
    'Übernommene Wavelog-Adresse wird angezeigt und bleibt änderbar'
);

$installer->handle('POST', '/install', ['lang' => 'en'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => 'wl2_test']);
$usersForm = $installer->handle('GET', '/install', ['lang' => 'en'], []);
check(
    str_contains($usersForm->body, 'Should the users be taken over from Wavelog, or should local users be created?')
    && str_contains($usersForm->body, 'Take the users over from Wavelog')
    && str_contains($usersForm->body, 'Create local users')
    && str_contains($usersForm->body, 'password must be changed')
    && str_contains($usersForm->body, 'does not replace this question')
    && !str_contains($usersForm->body, 'Public HTTPS address'),
    'Installer fragt in einem eigenen Schritt nach Benutzerübernahme oder lokalen Benutzern'
);
$installer->handle('POST', '/install', ['lang' => 'en'], ['users_from' => 'local']);
$publicForm = $installer->handle('GET', '/install', ['lang' => 'en'], []);
check(str_contains($publicForm->body, 'Public HTTPS address') && str_contains($publicForm->body, 'Wavelog accounts'), 'Installer fragt öffentliche Adresse und beide Anmeldemodi ab');
$installer->handle('POST', '/install', ['lang' => 'en'], [
    'public_base_url' => 'https://qsl.example.org',
    'language' => 'en',
    'auth_mode' => 'local',
]);
$services = $installer->handle('GET', '/install', ['lang' => 'en'], []);
check(
    str_contains($services->body, 'Use QRZ')
    && str_contains($services->body, 'Use HamQTH')
    && str_contains($services->body, 'Configure SMTP')
    && str_contains($services->body, 'leave empty'),
    'QRZ, HamQTH und SMTP sind Fragen und dürfen leer bleiben'
);
$installer->handle('POST', '/install', ['lang' => 'en'], [
    'qrz_ask' => 'no',
    'ham_ask' => 'no',
    'smtp_ask' => 'no',
    'inbox_ask' => 'no',
]);
$adminForm = $installer->handle('GET', '/install', ['lang' => 'en'], []);
check(
    (str_contains($adminForm->body, 'must not stay admin') || str_contains($adminForm->body, 'password must be changed'))
    && str_contains($adminForm->body, 'start password is not asked')
    && !str_contains($adminForm->body, 'name="current_password"')
    && !str_contains($adminForm->body, 'Current password')
    && str_contains($adminForm->body, 'class="block"')
    && str_contains($adminForm->body, 'class="steps"'),
    'Installer verlangt nur ein neues Passwort und zeigt den Schritt im Rahmen'
);

$rejectAdmin = $installer->handle('POST', '/install', ['lang' => 'en'], [
    'new_username' => 'chef',
    'new_password' => 'admin',
    'new_password2' => 'admin',
]);
check(str_contains($rejectAdmin->body, 'must not stay admin'), 'Passwort admin wird bei der Installation abgelehnt');

$rejectShort = $installer->handle('POST', '/install', ['lang' => 'en'], [
    'new_username' => 'chef',
    'new_password' => 'kurz',
    'new_password2' => 'kurz',
]);
check(str_contains($rejectShort->body, 'too short'), 'Zu kurzes neues Passwort wird bei der Installation abgelehnt');

$installer->handle('POST', '/install', ['lang' => 'en'], [
    'new_username' => 'chef',
    'new_password' => 'neues-passwort',
    'new_password2' => 'neues-passwort',
]);
$finish = $installer->handle('GET', '/install', ['lang' => 'en'], []);
check(str_contains($finish->body, 'Write configuration'), 'Nach dem Passwortwechsel folgt die Zusammenfassung');
$done = $installer->handle('POST', '/install', ['lang' => 'en'], []);
$configText = is_file($installConfig) ? (string) file_get_contents($installConfig) : '';
$store = new Store($installData);
$user = $store->getUserByUsername('chef');
$designNames = array_map(static fn(array $design): string => (string) ($design['name'] ?? ''), $store->listDesigns());
check(
    $installer->finished()
    && str_contains($done->body, 'Installation finished')
    && str_contains($done->body, 'Sign in with the administrator name chef and the new password.')
    && str_contains($done->body, 'every 15 minutes')
    && str_contains($done->body, 'If mail reception is on')
    && str_contains($done->body, 'same user as the website')
    && str_contains($done->body, (realpath(QSLMAIL_ROOT) ?: QSLMAIL_ROOT) . '/bin/adressen.php')
    && str_contains($done->body, (realpath(QSLMAIL_ROOT) ?: QSLMAIL_ROOT) . '/bin/posteingang.php')
    && str_contains($done->body, (realpath(QSLMAIL_ROOT) ?: QSLMAIL_ROOT) . '/bin/hinweise.php')
    && str_contains($done->body, '*/15 * * * *')
    && str_contains($done->body, '*/10 * * * *')
    && str_contains($done->body, '15 7 * * *')
    && str_contains($configText, 'https://log.example.org')
    && str_contains($configText, 'mode = "local"')
    && str_contains($configText, 'idle_timeout_minutes = 10')
    && str_contains($configText, 'language = "en"')
    && is_file($installData . '/install.lock')
    && is_file($installData . '/secret.key')
    && $user !== null
    && password_verify('neues-passwort', (string) $user['password_hash'])
    && $store->getUserByUsername('admin') === null
    && !in_array('DO4XY-Karte (bisherige Vorgabe)', $designNames, true),
    'Installation schreibt Konfiguration, sperrt den Installer, benennt admin um und übernimmt die DO4XY-Karte nicht'
);
$locked = $installer->handle('GET', '/install', ['lang' => 'en'], []);
check($locked->status === 404 && str_contains($locked->body, 'already installed') && !str_contains($locked->body, 'Write configuration'), 'Nach der Installation ist der Installer ohne Dateisystemzugriff gesperrt');

$readme = (string) file_get_contents(QSLMAIL_ROOT . '/README.md');
$readmeDe = (string) @file_get_contents(QSLMAIL_ROOT . '/README.de.md');
check(is_dir(QSLMAIL_ROOT . '/tests') && is_dir(QSLMAIL_ROOT . '/docs') && stripos($readme, 'installer') !== false && str_contains($readme, '0.8')
    && str_contains($readmeDe, 'Installer') && str_contains($readmeDe, '0.8'), 'Beta-Paket 0.8 enthält Tests und docs, die README nennt den Installer');
$readmeTop = static fn(string $text): string => implode("\n", array_slice(explode("\n", $text), 0, 4));
check(str_contains($readme, '## Setup') && str_contains($readmeDe, '## Einrichtung')
    && str_contains($readmeTop($readme), '](README.de.md)') && str_contains($readmeTop($readmeDe), '](README.md)'), 'README ist englisch, README.de.md deutsch, beide oben verlinkt');
$readmeCmds = static function (string $text): array {
    preg_match_all('#php bin/[a-z]+\.php(?: (?:export|import|admin-anlegen|passwort-setzen|liste))?#', $text, $m);
    $cmds = array_values(array_unique($m[0]));
    sort($cmds);
    return $cmds;
};
check($readmeCmds($readme) === $readmeCmds($readmeDe) && count($readmeCmds($readme)) >= 10
    && preg_match_all('/^#{2,3} /m', $readme) === preg_match_all('/^#{2,3} /m', $readmeDe), 'Beide README-Fassungen nennen dieselben Befehle und Abschnitte');

$wlMin = $installRoot . '/Wavelog-min';
mkdir($wlMin . '/application/config', 0775, true);
mkdir($wlMin . '/install/includes/install_config', 0775, true);
file_put_contents($wlMin . '/application/config/config.php', "<?php\n\$config['base_url'] = 'https://log.example.org/';\n");
file_put_contents($wlMin . '/install/includes/install_config/install_config.php', "<?php\n\$min_php_version = '99.0.0';\n");
check(WavelogImport::localPhpMinimum($wlMin) === '99.0.0', 'Lokale Wavelog-Installation nennt ihre PHP-Mindestversion');
$_SESSION = [];
$strictConfig = $installRoot . '/strict-config.toml';
$strictData = $installRoot . '/strict-data';
mkdir($strictData, 0775, true);
$strict = new Installer($strictConfig, $strictData, $installHttp);
$strict->handle('POST', '/install', ['lang' => 'en'], []);
$strict->handle('POST', '/install', ['lang' => 'en'], []);
$strictFail = $strict->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'yes', 'wavelog_path' => $wlMin]);
check(
    str_contains($strictFail->body, '99.0.0') && str_contains($strictFail->body, 'Requirements'),
    'Höhere PHP-Mindestversion der lokalen Wavelog-Installation wird übernommen und geprüft'
);

$prefixRoot = $installRoot . '/Wavelog-prefix';
mkdir($prefixRoot . '/application/config', 0775, true);
file_put_contents($prefixRoot . '/application/config/config.php', "<?php\n\$config['base_url'] = 'https://log.example.org/';\n");
file_put_contents($prefixRoot . '/application/config/database.php', "<?php\n\$db['default'] = array(\n\t'hostname' => '127.0.0.1',\n\t'username' => 'fixture_reader',\n\t'password' => 'fixture-read-only',\n\t'database' => 'wavelog_fixture',\n\t'dbprefix' => '',\n\t'port' => '1',\n);\n");
$prefixImport = WavelogImport::read($prefixRoot, QSLMAIL_ROOT);
check(($prefixImport['values']['smtp_import_error'] ?? '') === 'smtp_db_connect', 'Leerer Wavelog-Tabellenpräfix gilt als gültig, eine unerreichbare Datenbank wird gemeldet');

$live = @new mysqli('127.0.0.1', 'fixture_reader', 'fixture-read-only', 'wavelog_fixture', 3307);
if (!$live->connect_errno) {
    $liveRoot = $installRoot . '/Wavelog-smtp';
    mkdir($liveRoot . '/application/config', 0775, true);
    file_put_contents($liveRoot . '/application/config/config.php', "<?php\n\$config['base_url'] = 'https://log.example.org/';\n");
    file_put_contents($liveRoot . '/application/config/database.php', "<?php\n\$db['default'] = array(\n\t'hostname' => '127.0.0.1',\n\t'username' => 'fixture_reader',\n\t'password' => 'fixture-read-only',\n\t'database' => 'wavelog_fixture',\n\t'dbprefix' => '',\n\t'port' => '3307',\n);\n");
    $markerBefore = $live->query("SELECT option_value FROM options WHERE option_name = 'fixtureMarker'")->fetch_assoc()['option_value'] ?? '';
    $smtpImport = WavelogImport::read($liveRoot, QSLMAIL_ROOT);
    $markerAfter = $live->query("SELECT option_value FROM options WHERE option_name = 'fixtureMarker'")->fetch_assoc()['option_value'] ?? '';
    $live->close();
    check(
        ($smtpImport['values']['smtp_host'] ?? '') === 'smtp.fixture.example'
        && ($smtpImport['values']['smtp_port'] ?? '') === '587'
        && ($smtpImport['values']['smtp_username'] ?? '') === 'mailer'
        && ($smtpImport['values']['smtp_from'] ?? '') === 'qsl@fixture.example'
        && ($smtpImport['values']['smtp_starttls'] ?? '') === '1'
        && ($smtpImport['readonly'] ?? false) === true
        && $markerBefore === 'unchanged'
        && $markerAfter === 'unchanged',
        'SMTP wird aus der Wavelog-Datenbank nur lesend übernommen'
    );
}

$failHttp = new class implements HttpClient {
    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        throw new RuntimeException('Connection refused');
    }
};
$_SESSION = [];
$failConfig = $installRoot . '/fail-config.toml';
$failData = $installRoot . '/fail-data';
mkdir($failData, 0775, true);
$failInstaller = new Installer($failConfig, $failData, $failHttp);
$failInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$failInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$failInstaller->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'no']);
$wavelogFail = $failInstaller->handle('POST', '/install', ['lang' => 'en'], ['wavelog_url' => 'https://127.0.0.1:1', 'wavelog_token' => 'wl2_missing']);
check(
    str_contains($wavelogFail->body, 'Wavelog 127.0.0.1:1')
    && str_contains($wavelogFail->body, 'connection was refused')
    && str_contains($wavelogFail->body, 'port 1')
    && !str_contains($wavelogFail->body, 'could not be resolved')
    && !str_contains($wavelogFail->body, 'DNS'),
    'Unerreichbares Wavelog nennt die abgelehnte Verbindung und den Port, nicht DNS'
);

$_SESSION = [];
$smtpFailInstaller = new Installer($installRoot . '/smtp-fail-config.toml', $failData, $installHttp);
$smtpFailInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$smtpFailInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$smtpFailInstaller->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'no']);
$smtpFailInstaller->handle('POST', '/install', ['lang' => 'en'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => 'wl2_test']);
$smtpFailInstaller->handle('POST', '/install', ['lang' => 'en'], ['users_from' => 'local']);
$authPage = $smtpFailInstaller->handle('GET', '/install', ['lang' => 'en'], []);
check(
    str_contains($authPage->body, 'Local users') && str_contains($authPage->body, 'Wavelog accounts')
    && str_contains($authPage->body, 'value="local"') && str_contains($authPage->body, 'value="wavelog"')
    && str_contains($authPage->body, 'This is not the question whether users are taken over from Wavelog'),
    'Anmeldemodus local und wavelog sind beide wählbar'
);
$smtpFailInstaller->handle('POST', '/install', ['lang' => 'en'], ['public_base_url' => 'https://qsl.example.org', 'language' => 'en', 'auth_mode' => 'wavelog']);
$smtpFail = $smtpFailInstaller->handle('POST', '/install', ['lang' => 'en'], [
    'qrz_ask' => 'no',
    'ham_ask' => 'no',
    'smtp_ask' => 'yes',
    'smtp_host' => '127.0.0.1',
    'smtp_port' => '1',
    'smtp_from' => 'qsl@example.org',
    'inbox_ask' => 'no',
]);
check(
    str_contains($smtpFail->body, 'SMTP 127.0.0.1:1')
    && str_contains($smtpFail->body, 'connection was refused')
    && str_contains($smtpFail->body, 'port 1')
    && str_contains($smtpFail->body, 'service is running')
    && !str_contains($smtpFail->body, 'could not be resolved')
    && !str_contains($smtpFail->body, 'DNS'),
    'Abgelehntes SMTP auf einer IP nennt Verbindung, Port und Dienst, nicht DNS'
);

$_SESSION['install_step'] = 'services';
$dnsFail = $smtpFailInstaller->handle('POST', '/install', ['lang' => 'en'], [
    'qrz_ask' => 'no',
    'ham_ask' => 'no',
    'smtp_ask' => 'yes',
    'smtp_host' => 'no-such-host.invalid',
    'smtp_port' => '25',
    'smtp_from' => 'qsl@example.org',
    'inbox_ask' => 'no',
]);
check(
    str_contains($dnsFail->body, 'no-such-host.invalid')
    && str_contains($dnsFail->body, 'could not be resolved')
    && str_contains($dnsFail->body, 'DNS'),
    'SMTP nennt DNS nur, wenn der Hostname wirklich nicht auflösbar ist'
);

$_SESSION['install_step'] = 'services';
$imapFail = $smtpFailInstaller->handle('POST', '/install', ['lang' => 'en'], [
    'qrz_ask' => 'no',
    'ham_ask' => 'no',
    'smtp_ask' => 'no',
    'inbox_ask' => 'yes',
    'inbox_reply' => 'qsl@example.org',
    'inbox_host' => '127.0.0.1',
    'inbox_port' => '1',
    'inbox_username' => 'qsl',
    'inbox_password' => 'secret',
]);
check(
    str_contains($imapFail->body, 'IMAP 127.0.0.1:1')
    && str_contains($imapFail->body, 'connection was refused')
    && !str_contains($imapFail->body, 'could not be resolved')
    && !str_contains($imapFail->body, 'DNS'),
    'Abgelehntes IMAP auf einer IP nennt die Verbindung, nicht DNS'
);

$bookHttp = new class implements HttpClient {
    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        if (str_contains($url, '/api/v2/token')) {
            return new HttpResponse(200, json_encode(['data' => ['user_id' => 7, 'owner' => 'DL1ABC', 'scopes' => ['qso:read']]]));
        }
        throw new RuntimeException('Could not resolve host: xmldata.qrz.com');
    }
};
$_SESSION = [];
$bookInstaller = new Installer($installRoot . '/book-config.toml', $failData, $bookHttp);
$bookInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$bookInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$bookInstaller->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'no']);
$bookInstaller->handle('POST', '/install', ['lang' => 'en'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => 'wl2_test']);
$bookInstaller->handle('POST', '/install', ['lang' => 'en'], ['users_from' => 'local']);
$bookInstaller->handle('POST', '/install', ['lang' => 'en'], ['public_base_url' => 'https://qsl.example.org', 'language' => 'en', 'auth_mode' => 'local']);
$qrzFail = $bookInstaller->handle('POST', '/install', ['lang' => 'en'], [
    'qrz_ask' => 'yes',
    'qrz_username' => 'DL1ABC',
    'qrz_password' => 'secret',
    'ham_ask' => 'no',
    'smtp_ask' => 'no',
    'inbox_ask' => 'no',
]);
check(
    str_contains($qrzFail->body, 'QRZ xmldata.qrz.com:443')
    && str_contains($qrzFail->body, 'could not be resolved')
    && str_contains($qrzFail->body, 'DNS'),
    'QRZ nennt DNS, wenn der Hostname nicht auflösbar ist'
);

$hamHttp = new class implements HttpClient {
    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        if (str_contains($url, '/api/v2/token')) {
            return new HttpResponse(200, json_encode(['data' => ['user_id' => 7, 'owner' => 'DL1ABC', 'scopes' => ['qso:read']]]));
        }
        throw new RuntimeException('Failed to connect to www.hamqth.com port 443: Could not connect to server');
    }
};
$_SESSION = [];
$hamInstaller = new Installer($installRoot . '/ham-config.toml', $failData, $hamHttp);
$hamInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$hamInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$hamInstaller->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'no']);
$hamInstaller->handle('POST', '/install', ['lang' => 'en'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => 'wl2_test']);
$hamInstaller->handle('POST', '/install', ['lang' => 'en'], ['users_from' => 'local']);
$hamInstaller->handle('POST', '/install', ['lang' => 'en'], ['public_base_url' => 'https://qsl.example.org', 'language' => 'en', 'auth_mode' => 'local']);
$hamFail = $hamInstaller->handle('POST', '/install', ['lang' => 'en'], [
    'qrz_ask' => 'no',
    'ham_ask' => 'yes',
    'hamqth_username' => 'dl1abc',
    'hamqth_password' => 'secret',
    'smtp_ask' => 'no',
    'inbox_ask' => 'no',
]);
check(
    str_contains($hamFail->body, 'HamQTH www.hamqth.com:443')
    && str_contains($hamFail->body, 'connection was refused')
    && str_contains($hamFail->body, 'port 443')
    && !str_contains($hamFail->body, 'could not be resolved')
    && !str_contains($hamFail->body, 'DNS'),
    'HamQTH nennt die fehlgeschlagene Verbindung und den Port, nicht DNS'
);

$kindOf = new ReflectionMethod(Installer::class, 'failureKind');
check(
    $kindOf->invoke($hamInstaller, '127.0.0.1', 'Unable to connect to ssl://127.0.0.1:993 (Connection refused)') === 'fail_refused'
    && $kindOf->invoke($hamInstaller, '[::1]', 'Connection refused') === 'fail_refused'
    && $kindOf->invoke($hamInstaller, '127.0.0.1', 'Could not resolve host: 127.0.0.1') === 'fail_connect'
    && $kindOf->invoke($hamInstaller, 'mail.example.org', 'SSL certificate problem: unable to get local issuer certificate') === 'fail_tls'
    && $kindOf->invoke($hamInstaller, 'xmldata.qrz.com', 'Could not resolve host: xmldata.qrz.com') === 'fail_dns',
    'IP-Adressen gelten nicht als DNS-Fehler, und ssl:// im Transportnamen ist kein TLS-Fehler'
);

$greetServer = stream_socket_server('tcp://127.0.0.1:0', $greetErrno, $greetErrstr);
$greetName = $greetServer !== false ? stream_socket_get_name($greetServer, false) : '';
$greetPort = is_string($greetName) && str_contains($greetName, ':') ? (int) substr(strrchr($greetName, ':'), 1) : 0;
$greetProc = null;
if ($greetPort > 0) {
    fclose($greetServer);
    $greetProc = proc_open(
        [PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:' . $greetPort . '"); $c = $s ? stream_socket_accept($s, 8) : false; if ($c) { fwrite($c, "HELLO\r\n"); fclose($c); }'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $greetPipes
    );
    usleep(150000);
}
$_SESSION['install_step'] = 'services';
$greetFail = $smtpFailInstaller->handle('POST', '/install', ['lang' => 'en'], [
    'qrz_ask' => 'no',
    'ham_ask' => 'no',
    'smtp_ask' => 'yes',
    'smtp_host' => '127.0.0.1',
    'smtp_port' => (string) $greetPort,
    'smtp_from' => 'qsl@example.org',
    'inbox_ask' => 'no',
]);
if (is_resource($greetProc)) {
    proc_close($greetProc);
}
check(
    $greetPort > 0
    && str_contains($greetFail->body, 'SMTP 127.0.0.1:' . $greetPort)
    && str_contains($greetFail->body, 'did not send an SMTP greeting')
    && str_contains($greetFail->body, 'port ' . $greetPort)
    && !str_contains($greetFail->body, 'could not be resolved')
    && !str_contains($greetFail->body, 'DNS'),
    'SMTP ohne Begrüßung nennt den fehlenden SMTP-Dienst und den Port, nicht DNS'
);

$liveUsers = @new mysqli('127.0.0.1', 'fixture_reader', 'fixture-read-only', 'wavelog_fixture', 3307);
check($liveUsers->connect_errno === 0, 'Wavelog-Benutzerdatenbank für die Übernahme ist erreichbar');
if ($liveUsers->connect_errno === 0) {
    $beforeUsers = $liveUsers->query('SELECT user_name, user_callsign, user_type, user_password FROM users ORDER BY user_name')->fetch_all(MYSQLI_ASSOC);
    $takeRoot = dirname((string) realpath(QSLMAIL_ROOT)) . '/installer-wavelog-fixture';
    $takeConfig = $installRoot . '/take-config.toml';
    $takeData = $installRoot . '/take-data';
    mkdir($takeData, 0775, true);
    $_SESSION = [];
    $takeInstaller = new Installer($takeConfig, $takeData, $installHttp);
    $takeInstaller->handle('POST', '/install', ['lang' => 'en'], []);
    $takeInstaller->handle('POST', '/install', ['lang' => 'en'], []);
    $takeInstaller->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'yes', 'wavelog_path' => $takeRoot]);
    $takeInstaller->handle('POST', '/install', ['lang' => 'en'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => 'wl2_test']);
    $takeAsk = $takeInstaller->handle('GET', '/install', ['lang' => 'en'], []);
    $takeListed = $takeInstaller->handle('POST', '/install', ['lang' => 'en'], ['users_from' => 'wavelog']);
    $afterUsers = $liveUsers->query('SELECT user_name, user_callsign, user_type, user_password FROM users ORDER BY user_name')->fetch_all(MYSQLI_ASSOC);
    $liveUsers->close();
    check(
        str_contains($takeAsk->body, 'Should the users be taken over from Wavelog')
        && str_contains($takeListed->body, 'DL1ABC')
        && str_contains($takeListed->body, 'dl1abc')
        && str_contains($takeListed->body, 'DL2XYZ')
        && str_contains($takeListed->body, 'Administrator')
        && str_contains($takeListed->body, 'Operator')
        && str_contains($takeListed->body, 'only read')
        && !str_contains($takeListed->body, 'not-a-real-hash')
        && $beforeUsers === $afterUsers,
        'Übernahme aus Wavelog liest nur und zeigt die übernommenen Benutzer'
    );
    $takeInstaller->handle('POST', '/install', ['lang' => 'en'], ['users_from' => 'wavelog', 'users_accept' => '1']);
    $takeInstaller->handle('POST', '/install', ['lang' => 'en'], ['public_base_url' => 'https://qsl.example.org', 'language' => 'en', 'auth_mode' => 'local']);
    $takeInstaller->handle('POST', '/install', ['lang' => 'en'], ['qrz_ask' => 'no', 'ham_ask' => 'no', 'smtp_ask' => 'no', 'inbox_ask' => 'no']);
    $takeAdmin = $takeInstaller->handle('GET', '/install', ['lang' => 'en'], []);
    check(
        str_contains($takeAdmin->body, 'must not stay admin')
        && !str_contains($takeAdmin->body, 'name="current_password"')
        && str_contains($takeAdmin->body, 'DL1ABC')
        && str_contains($takeAdmin->body, 'DL2XYZ'),
        'Nach der Übernahme bleibt die Passwortänderung des Administrators Pflicht'
    );
    $takeInstaller->handle('POST', '/install', ['lang' => 'en'], [
        'new_username' => 'chef',
        'new_password' => 'neues-passwort',
        'new_password2' => 'neues-passwort',
    ]);
    $takeInstaller->handle('POST', '/install', ['lang' => 'en'], []);
    $takeStore = new Store($takeData);
    $importedAdmin = $takeStore->getUserByUsername('DL1ABC');
    $importedOperator = $takeStore->getUserByUsername('DL2XYZ');
    check(
        $takeInstaller->finished()
        && $takeStore->getUserByUsername('chef') !== null
        && $importedAdmin !== null
        && $importedAdmin['role'] === 'admin'
        && $importedAdmin['must_change_password'] === true
        && $importedOperator !== null
        && $importedOperator['role'] === 'operator'
        && $importedOperator['must_change_password'] === true
        && !password_verify('not-a-real-hash', (string) $importedAdmin['password_hash']),
        'Übernommene Wavelog-Benutzer werden ohne Wavelog-Passwort in QSL-Mail angelegt'
    );
    check(
        str_contains($takeListed->body, 'class="user-window"')
        && str_contains($takeListed->body, 'class="wavelog-admin">DL1ABC · dl1abc')
        && !str_contains($takeListed->body, 'class="wavelog-admin">DL2XYZ')
        && str_contains($takeListed->body, 'name="admin_keep[]" value="dl1abc" checked')
        && str_contains($takeListed->body, 'overflow:auto'),
        'Übernahmeliste steht im Bildlauffenster, Wavelog-Administratoren sind rot und zunächst angehakt'
    );

    $noTokenHttp = new class implements HttpClient {
        public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
        {
            throw new RuntimeException('Datenbankmodus darf keinen Wavelog-Token verlangen');
        }
    };
    $_SESSION = [];
    $keepConfig = $installRoot . '/keep-config.toml';
    $keepData = $installRoot . '/keep-data';
    mkdir($keepData, 0775, true);
    $keepInstaller = new Installer($keepConfig, $keepData, $noTokenHttp);
    $keepInstaller->handle('POST', '/install', ['lang' => 'en'], []);
    $keepInstaller->handle('POST', '/install', ['lang' => 'en'], []);
    $keepInstaller->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'yes', 'wavelog_path' => $takeRoot]);
    $keepUsers = $keepInstaller->handle('POST', '/install', ['lang' => 'en'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => '']);
    check(
        str_contains($keepUsers->body, 'Should the users be taken over from Wavelog')
        && !str_contains($keepUsers->body, 'Please correct the marked values'),
        'Datenbankmodus kommt ohne Token des lokalen Administrators zum Benutzerschritt'
    );
    $keepListed = $keepInstaller->handle('POST', '/install', ['lang' => 'en'], ['users_from' => 'wavelog']);
    $keepBack = $keepInstaller->handle('POST', '/install', ['lang' => 'en'], [
        'back' => '1',
        'users_from' => 'wavelog',
        'users_accept' => '1',
        'admin_keep_present' => '1',
    ]);
    $keepInstaller->handle('POST', '/install', ['lang' => 'en'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => '']);
    $keepAgain = $keepInstaller->handle('GET', '/install', ['lang' => 'en'], []);
    check(
        str_contains($keepListed->body, 'name="admin_keep[]" value="dl1abc" checked')
        && str_contains($keepBack->body, 'Wavelog address')
        && str_contains($keepAgain->body, 'name="admin_keep[]" value="dl1abc"')
        && !str_contains($keepAgain->body, 'name="admin_keep[]" value="dl1abc" checked'),
        'Abgewählte Administrator-Tickbox bleibt nach Zurück und erneutem Weiter leer'
    );
    $keepInstaller->handle('POST', '/install', ['lang' => 'en'], [
        'users_from' => 'wavelog',
        'users_accept' => '1',
        'admin_keep_present' => '1',
    ]);
    $keepInstaller->handle('POST', '/install', ['lang' => 'en'], ['public_base_url' => 'https://qsl.example.org', 'language' => 'en', 'auth_mode' => 'local']);
    $keepInstaller->handle('POST', '/install', ['lang' => 'en'], ['qrz_ask' => 'no', 'ham_ask' => 'no', 'smtp_ask' => 'no', 'inbox_ask' => 'no']);
    $keepAdminPage = $keepInstaller->handle('GET', '/install', ['lang' => 'en'], []);
    $keepInstaller->handle('POST', '/install', ['lang' => 'en'], [
        'new_username' => 'chef',
        'new_password' => 'neues-passwort',
        'new_password2' => 'neues-passwort',
    ]);
    $keepInstaller->handle('POST', '/install', ['lang' => 'en'], []);
    $keepStore = new Store($keepData);
    $demoted = $keepStore->getUserByUsername('DL1ABC');
    $keptOperator = $keepStore->getUserByUsername('DL2XYZ');
    $keepConfigText = is_file($keepConfig) ? (string) file_get_contents($keepConfig) : '';
    check(
        str_contains($keepAdminPage->body, 'DL1ABC · dl1abc · Operator')
        && $keepInstaller->finished()
        && $demoted !== null
        && $demoted['role'] === 'operator'
        && $keptOperator !== null
        && $keptOperator['role'] === 'operator'
        && str_contains($keepConfigText, 'wavelog_token = ""'),
        'Abgewählter Wavelog-Administrator wird normaler Benutzer, die Installation bleibt ohne Token zulässig'
    );

    foreach ([true, false] as $grantKeep) {
        $_SESSION = [];
        $grantName = $grantKeep ? 'grant' : 'nogrant';
        $grantData = $installRoot . '/' . $grantName . '-data';
        mkdir($grantData, 0775, true);
        $grantInstaller = new Installer($installRoot . '/' . $grantName . '-config.toml', $grantData, $noTokenHttp);
        $grantPost = static fn(array $fields) => $grantInstaller->handle('POST', '/install', ['lang' => 'en'], $fields);
        $grantPost([]);
        $grantPost([]);
        $grantPost(['same_server' => 'yes', 'wavelog_path' => $takeRoot]);
        $grantPost(['wavelog_url' => 'https://log.example.org', 'wavelog_token' => '']);
        $grantPost(['users_from' => 'wavelog']);
        $grantPost(['users_from' => 'wavelog', 'users_accept' => '1', 'admin_keep_present' => '1', 'admin_keep' => $grantKeep ? ['dl1abc'] : []]);
        // The fixture table has no user_id column.
        $grantUsers = json_decode((string) $_SESSION['install_draft']['imported_users'], true);
        foreach ($grantUsers as $grantIndex => $grantUser) {
            $grantUsers[$grantIndex]['user_id'] = $grantUser['username'] === 'dl1abc' ? 11 : 12;
        }
        $_SESSION['install_draft']['imported_users'] = json_encode($grantUsers);
        $grantPost(['public_base_url' => 'https://qsl.example.org', 'language' => 'en', 'auth_mode' => 'wavelog']);
        $grantPost(['qrz_ask' => 'no', 'ham_ask' => 'no', 'smtp_ask' => 'no', 'inbox_ask' => 'no']);
        $grantPage = $grantInstaller->handle('GET', '/install', ['lang' => 'en'], []);
        $grantPost(['new_username' => 'chef', 'new_password' => 'neues-passwort', 'new_password2' => 'neues-passwort']);
        $grantPost([]);
        check(
            $grantInstaller->finished()
            && str_contains($grantPage->body, 'with the role they get')
            && (new Store($grantData))->grantedWavelogAdmins() === ($grantKeep ? [11] : []),
            'Installer merkt sich die Adminwahl für den Modus wavelog (' . $grantName . ')'
        );
    }
}

$_SESSION = [];
$needToken = new Installer($installRoot . '/need-token-config.toml', $installRoot . '/need-token-data', $installHttp);
mkdir($installRoot . '/need-token-data', 0775, true);
$needToken->handle('POST', '/install', ['lang' => 'en'], []);
$needToken->handle('POST', '/install', ['lang' => 'en'], []);
$needToken->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'no']);
$needTokenPage = $needToken->handle('POST', '/install', ['lang' => 'en'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => '']);
check(
    str_contains($needTokenPage->body, 'Wavelog address')
    && !str_contains($needTokenPage->body, 'Should the users be taken over from Wavelog'),
    'Ohne Datenbankmodus bleibt ein fehlender Wavelog-Token ein Fehler'
);

$updateRoot = tempDir();
$updateConfig = $updateRoot . '/config.toml';
$updateData = $updateRoot . '/data';
mkdir($updateData, 0775, true);
file_put_contents($updateConfig, "wavelog_url = \"https://log.example.org\"\n");
file_put_contents($updateData . '/keep.txt', "betriebsdaten\n");
$updateStore = new Store($updateData);
$updateStore->createUser('chef', password_hash('neues-passwort', PASSWORD_DEFAULT), \QslMail\AuthUser::ROLE_ADMIN, true);
unset($updateStore);
$configHash = hash_file('sha256', $updateConfig);
$dbHash = hash_file('sha256', $updateData . '/qslmail.db');
$keepHash = hash_file('sha256', $updateData . '/keep.txt');
$updateInstaller = new Installer($updateConfig, $updateData, $installHttp);
$lockedUpdate = $updateInstaller->handle('GET', '/install', ['lang' => 'en'], []);
$reopened = new Store($updateData);
$userStill = $reopened->getUserByUsername('chef');
check(
    $updateInstaller->finished()
    && $lockedUpdate->status === 404
    && hash_file('sha256', $updateConfig) === $configHash
    && is_file($updateData . '/qslmail.db')
    && filesize($updateData . '/qslmail.db') > 0
    && hash_file('sha256', $updateData . '/keep.txt') === $keepHash
    && $userStill !== null
    && is_file($updateConfig)
    && is_file($updateData . '/qslmail.db')
    && is_file($updateData . '/keep.txt'),
    'Update lässt vorhandene config.toml, Datenbank und Daten unverändert'
);

$_SESSION = [];
$navRoot = tempDir();
$navConfig = $navRoot . '/config.toml';
$navData = $navRoot . '/data';
mkdir($navData, 0775, true);
$nav = new Installer($navConfig, $navData, $installHttp);
$navWelcome = $nav->handle('GET', '/install', ['lang' => 'en'], []);
check(
    str_contains($navWelcome->body, 'class="block"')
    && str_contains($navWelcome->body, 'class="steps"')
    && str_contains($navWelcome->body, 'Welcome'),
    'Willkommensschritt steht in einem Rahmen und in der Schrittnavigation'
);
$nav->handle('POST', '/install', ['lang' => 'en'], []);
$nav->handle('POST', '/install', ['lang' => 'en'], []);
$navSame = $nav->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'yes', 'wavelog_path' => '../kept-wavelog']);
$navBackSame = $nav->handle('POST', '/install', ['lang' => 'en'], [
    'back' => '1',
    'wavelog_url' => 'https://kept.example.org',
    'wavelog_token' => 'wl2_kept',
]);
check(
    str_contains($navBackSame->body, 'Wavelog on this server')
    && str_contains($navBackSame->body, 'name="same_server" value="yes" checked')
    && str_contains($navBackSame->body, '../kept-wavelog')
    && str_contains($navBackSame->body, 'step=wavelog'),
    'Zurück speichert die aktuelle Seite und stellt die Wahl desselben Servers wieder her'
);
$navAgain = $nav->handle('GET', '/install', ['lang' => 'en', 'step' => 'wavelog'], []);
check(
    str_contains($navAgain->body, 'https://kept.example.org')
    && str_contains($navAgain->body, 'wl2_kept'),
    'Navigation zu einem früheren Schritt behält Adresse und Token'
);
$nav->handle('POST', '/install', ['lang' => 'en'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => 'wl2_test']);
$nav->handle('POST', '/install', ['lang' => 'en'], ['users_from' => 'local']);
$nav->handle('POST', '/install', ['lang' => 'en'], [
    'public_base_url' => 'https://qsl.example.org',
    'language' => 'de',
    'auth_mode' => 'wavelog',
]);
$navServices = $nav->handle('GET', '/install', ['lang' => 'en'], []);
check(
    substr_count($navServices->body, 'class="block"') >= 4
    && str_contains($navServices->body, 'Use QRZ')
    && str_contains($navServices->body, 'Receive reply cards'),
    'Optionale Dienste stehen in einzelnen gerahmten Blöcken'
);
$navPublic = $nav->handle('GET', '/install', ['lang' => 'en', 'step' => 'public'], []);
check(
    str_contains($navPublic->body, 'https://qsl.example.org')
    && str_contains($navPublic->body, 'value="de" selected')
    && str_contains($navPublic->body, 'name="auth_mode" value="wavelog" checked'),
    'Zurück zur öffentlichen Adresse behält URL, Sprache und Anmeldemodus'
);
$nav->handle('GET', '/install', ['lang' => 'en', 'step' => 'services'], []);
$navFar = $nav->handle('GET', '/install', ['lang' => 'en', 'step' => 'finish'], []);
check(str_contains($navFar->body, '<h2>Optional services</h2>') && !str_contains($navFar->body, '<h2>Write configuration</h2>'), 'Ein noch nicht erreichter Schritt bleibt gesperrt');

$_SESSION = [];
$deRoot = tempDir();
$deConfig = $deRoot . '/config.toml';
$deData = $deRoot . '/data';
mkdir($deData, 0775, true);
$de = new Installer($deConfig, $deData, $installHttp);
$de->handle('GET', '/install', ['lang' => 'de'], []);
$de->handle('POST', '/install', ['lang' => 'de'], []);
$de->handle('POST', '/install', ['lang' => 'de'], []);
$de->handle('POST', '/install', ['lang' => 'de'], ['same_server' => 'no']);
$de->handle('POST', '/install', ['lang' => 'de'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => 'wl2_test']);
$de->handle('POST', '/install', ['lang' => 'de'], ['users_from' => 'local']);
$de->handle('POST', '/install', ['lang' => 'de'], ['public_base_url' => 'https://qsl.example.org', 'language' => 'de', 'auth_mode' => 'local']);
$de->handle('POST', '/install', ['lang' => 'de'], ['qrz_ask' => 'no', 'ham_ask' => 'no', 'smtp_ask' => 'no', 'inbox_ask' => 'no']);
$deAdmin = $de->handle('GET', '/install', ['lang' => 'de'], []);
check(
    str_contains($deAdmin->body, 'Startpasswort wird nicht abgefragt')
    && !str_contains($deAdmin->body, 'name="current_password"')
    && str_contains($deAdmin->body, 'Installationsschritte'),
    'Deutscher Installer fragt das Startpasswort nicht ab und zeigt die Schrittnavigation'
);
$de->handle('POST', '/install', ['lang' => 'de'], [
    'new_username' => 'chef',
    'new_password' => 'neues-passwort',
    'new_password2' => 'neues-passwort',
]);
$deDone = $de->handle('POST', '/install', ['lang' => 'de'], []);
check(
    str_contains($deDone->body, 'etwa alle 15 Minuten')
    && str_contains($deDone->body, 'Wenn der Mailempfang an ist')
    && str_contains($deDone->body, 'denselben Benutzer')
    && str_contains($deDone->body, (realpath(QSLMAIL_ROOT) ?: QSLMAIL_ROOT) . '/bin/adressen.php')
    && str_contains($deDone->body, (realpath(QSLMAIL_ROOT) ?: QSLMAIL_ROOT) . '/bin/posteingang.php')
    && str_contains($deDone->body, (realpath(QSLMAIL_ROOT) ?: QSLMAIL_ROOT) . '/bin/hinweise.php')
    && str_contains($deDone->body, '15 7 * * *')
    && str_contains($deDone->body, 'Bitte mit dem Administratornamen chef und dem neuen Passwort anmelden.'),
    'Deutsche Abschlussseite zeigt die Cron-Vorlage mit den konkreten Pfaden'
);

$cookieFrom = static function (array $setCookies, string $name): string {
    foreach ($setCookies as $line) {
        if (preg_match('/^' . preg_quote($name, '/') . '=([^;]*)/', $line, $match) === 1) {
            return $match[1];
        }
    }
    return '';
};
$withInstallEnv = static function (string $config, string $data, callable $run) {
    $prevConfig = getenv('QSLMAIL_CONFIG');
    $prevData = getenv('QSLMAIL_DATA');
    putenv('QSLMAIL_CONFIG=' . $config);
    putenv('QSLMAIL_DATA=' . $data);
    try {
        return $run();
    } finally {
        if ($prevConfig === false) {
            putenv('QSLMAIL_CONFIG');
        } else {
            putenv('QSLMAIL_CONFIG=' . $prevConfig);
        }
        if ($prevData === false) {
            putenv('QSLMAIL_DATA');
        } else {
            putenv('QSLMAIL_DATA=' . $prevData);
        }
    }
};
$tryInstallLogin = static function (string $config, string $data, string $username, string $password) use ($cookieFrom, $withInstallEnv): array {
    return $withInstallEnv($config, $data, static function () use ($config, $data, $username, $password, $cookieFrom): array {
        $loaded = Config::load();
        $app = new Application($loaded, store: new Store($data));
        $page = $app->handle('GET', '/anmelden', ['lang' => 'en'], [], [], 'en', []);
        $csrf = $cookieFrom($page->cookies, Auth::LOGIN_CSRF_COOKIE);
        $login = $app->handle('POST', '/anmelden', [], [
            'csrf_token' => $csrf,
            'username' => $username,
            'password' => $password,
            'weiter' => '/',
        ], [], 'en', [Auth::LOGIN_CSRF_COOKIE => $csrf]);
        return [
            'mode' => $loaded->authMode,
            'status' => $login->status,
            'location' => (string) ($login->headers['Location'] ?? ''),
            'session' => $cookieFrom($login->cookies, Auth::SESSION_COOKIE) !== '',
            'wrong_local' => str_contains($login->body, 'Username or password is wrong.'),
            'wrong_wavelog' => str_contains($login->body, 'Username or password is wrong.'),
            'form_username' => str_contains($page->body, 'Username') && str_contains($page->body, 'name="username"') && !str_contains($page->body, 'id="seitenhilfe"'),
        ];
    });
};

$renamedLogin = $tryInstallLogin($installConfig, $installData, 'chef', 'neues-passwort');
$renamedAdmin = $tryInstallLogin($installConfig, $installData, 'admin', 'neues-passwort');
check(
    $renamedLogin['mode'] === 'local'
    && $renamedLogin['status'] === 303
    && $renamedLogin['session']
    && $renamedAdmin['status'] === 200
    && $renamedAdmin['wrong_local'],
    'Nach der Installation meldet der umbenannte Administrator mit dem neuen Passwort an, der alte Name admin nicht'
);

$_SESSION = [];
$loginRoot = tempDir();
$loginConfig = $loginRoot . '/config.toml';
$loginData = $loginRoot . '/data';
mkdir($loginData, 0775, true);
$loginInstaller = new Installer($loginConfig, $loginData, $installHttp);
$loginInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$loginInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$loginInstaller->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'no']);
$loginInstaller->handle('POST', '/install', ['lang' => 'en'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => 'wl2_test']);
$loginInstaller->handle('POST', '/install', ['lang' => 'en'], ['users_from' => 'local']);
$loginInstaller->handle('POST', '/install', ['lang' => 'en'], ['public_base_url' => 'https://qsl.example.org', 'language' => 'en', 'auth_mode' => 'local']);
$loginInstaller->handle('POST', '/install', ['lang' => 'en'], ['qrz_ask' => 'no', 'ham_ask' => 'no', 'smtp_ask' => 'no', 'inbox_ask' => 'no']);
$loginAdminForm = $loginInstaller->handle('GET', '/install', ['lang' => 'en'], []);
$loginInstaller->handle('POST', '/install', ['lang' => 'en'], [
    'new_username' => 'admin',
    'new_password' => 'neues-passwort',
    'new_password2' => 'neues-passwort',
]);
$loginDone = $loginInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$loginStore = new Store($loginData);
$keptAdmin = $loginStore->getUserByUsername('admin');
$keptLogin = $tryInstallLogin($loginConfig, $loginData, 'admin', 'neues-passwort');
$keptStart = $tryInstallLogin($loginConfig, $loginData, 'admin', 'admin');
check(
    str_contains($loginAdminForm->body, 'sign in afterwards with this administrator name')
    && str_contains($loginDone->body, 'Sign in with the administrator name admin and the new password.')
    && $keptAdmin !== null
    && password_verify('neues-passwort', (string) $keptAdmin['password_hash'])
    && !password_verify('admin', (string) $keptAdmin['password_hash'])
    && $keptAdmin['must_change_password'] === false
    && $keptLogin['mode'] === 'local'
    && $keptLogin['status'] === 303
    && $keptLogin['session']
    && $keptStart['wrong_local'],
    'Bleibt der Name admin, ist das neue Passwort gespeichert und die lokale Anmeldung gelingt'
);

$_SESSION = [];
$wlLoginRoot = tempDir();
$wlLoginConfig = $wlLoginRoot . '/config.toml';
$wlLoginData = $wlLoginRoot . '/data';
mkdir($wlLoginData, 0775, true);
$wlLoginInstaller = new Installer($wlLoginConfig, $wlLoginData, $installHttp);
$wlLoginInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$wlLoginInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$wlLoginInstaller->handle('POST', '/install', ['lang' => 'en'], ['same_server' => 'no']);
$wlLoginInstaller->handle('POST', '/install', ['lang' => 'en'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => 'wl2_test']);
$wlLoginInstaller->handle('POST', '/install', ['lang' => 'en'], ['users_from' => 'local']);
$wlLoginInstaller->handle('POST', '/install', ['lang' => 'en'], ['public_base_url' => 'https://qsl.example.org', 'language' => 'en', 'auth_mode' => 'wavelog']);
$wlLoginInstaller->handle('POST', '/install', ['lang' => 'en'], ['qrz_ask' => 'no', 'ham_ask' => 'no', 'smtp_ask' => 'no', 'inbox_ask' => 'no']);
$wlAdminForm = $wlLoginInstaller->handle('GET', '/install', ['lang' => 'en'], []);
$wlLoginInstaller->handle('POST', '/install', ['lang' => 'en'], [
    'new_username' => 'admin',
    'new_password' => 'neues-passwort',
    'new_password2' => 'neues-passwort',
]);
$wlDone = $wlLoginInstaller->handle('POST', '/install', ['lang' => 'en'], []);
$wlStore = new Store($wlLoginData);
$wlAdmin = $wlStore->getUserByUsername('admin');
$wlAttempt = $tryInstallLogin($wlLoginConfig, $wlLoginData, 'admin', 'neues-passwort');
check(
    str_contains($wlAdminForm->body, 'administrator signs in with this local name and password')
    && str_contains($wlDone->body, 'administrator signs in with the local name admin')
    && $wlAdmin !== null
    && password_verify('neues-passwort', (string) $wlAdmin['password_hash'])
    && $wlAttempt['mode'] === 'wavelog'
    && $wlAttempt['form_username']
    && $wlAttempt['status'] === 303
    && $wlAttempt['session']
    && !$wlAttempt['wrong_wavelog'],
    'Im Modus Wavelog ist das neue lokale Passwort gespeichert und die Anmeldung als admin gelingt damit'
);

$_SESSION = [];
$recvRoot = tempDir();
$recvConfig = $recvRoot . '/config.toml';
$recvData = $recvRoot . '/data';
mkdir($recvData, 0775, true);
$recv = new Installer($recvConfig, $recvData, $installHttp);
$recv->handle('POST', '/install', ['lang' => 'de'], []);
$recv->handle('POST', '/install', ['lang' => 'de'], []);
$recv->handle('POST', '/install', ['lang' => 'de'], ['same_server' => 'no']);
$recv->handle('POST', '/install', ['lang' => 'de'], ['wavelog_url' => 'https://log.example.org', 'wavelog_token' => 'wl2_test']);
$recv->handle('POST', '/install', ['lang' => 'de'], ['users_from' => 'local']);
$recv->handle('POST', '/install', ['lang' => 'de'], ['public_base_url' => 'https://qsl.example.org', 'language' => 'de', 'auth_mode' => 'local']);
$recvForm = $recv->handle('GET', '/install', ['lang' => 'de'], []);
check(
    str_contains($recvForm->body, 'Gegenkarten per E-Mail empfangen?')
    && str_contains($recvForm->body, 'name="inbox_security" value="ssl"')
    && str_contains($recvForm->body, 'name="smtp_security" value="starttls"')
    && str_contains($recvForm->body, 'name="inbox_folder"')
    && str_contains($recvForm->body, 'name="inbox_processed_retention_days"')
    && str_contains($recvForm->body, 'name="inbox_since"')
    && str_contains($recvForm->body, 'name="inbox_max_message_mb"')
    && str_contains($recvForm->body, 'name="check_qrz"')
    && str_contains($recvForm->body, 'name="check_hamqth"')
    && str_contains($recvForm->body, 'name="check_smtp"')
    && str_contains($recvForm->body, 'name="check_imap"')
    && str_contains($recvForm->body, 'value="993"')
    && str_contains($recvForm->body, 'value="587"'),
    'Empfangsseite fragt Verschlüsselung, Ordner, Aufbewahrung, Datum, Größe und die Prüfbuttons ab'
);
$recvStarttls = $recv->handle('POST', '/install', ['lang' => 'de'], [
    'back' => '1',
    'qrz_ask' => 'no',
    'ham_ask' => 'no',
    'smtp_ask' => 'yes',
    'smtp_security' => 'ssl',
    'smtp_port' => '587',
    'inbox_ask' => 'yes',
    'inbox_security' => 'starttls',
    'inbox_port' => '993',
    'inbox_folder' => 'Posteingang',
    'inbox_processed_folder' => 'Fertig',
    'inbox_review_folder' => 'Pruefen',
    'inbox_max_message_mb' => '12',
    'inbox_since' => '2026-01-15',
    'inbox_processed_retention_days' => '30',
    'inbox_review_retention_days' => '7',
]);
$recvAgain = $recv->handle('GET', '/install', ['lang' => 'de', 'step' => 'services'], []);
check(
    str_contains($recvAgain->body, 'name="smtp_security" value="ssl" checked')
    && str_contains($recvAgain->body, 'name="smtp_port" value="465"')
    && str_contains($recvAgain->body, 'name="inbox_security" value="starttls" checked')
    && str_contains($recvAgain->body, 'name="inbox_port" value="143"')
    && str_contains($recvAgain->body, 'Posteingang')
    && str_contains($recvAgain->body, 'value="12"')
    && str_contains($recvAgain->body, 'value="2026-01-15"')
    && str_contains($recvAgain->body, 'value="30"')
    && str_contains($recvAgain->body, 'value="7"')
    && str_contains($recvStarttls->body, 'Öffentliche Adresse'),
    'Verschlüsselungswechsel setzt den Standardport, eigene Empfangswerte bleiben nach Zurück erhalten'
);
$recvCustom = $recv->handle('POST', '/install', ['lang' => 'de'], [
    'qrz_ask' => 'no',
    'ham_ask' => 'no',
    'smtp_ask' => 'no',
    'smtp_security' => 'starttls',
    'smtp_port' => '2525',
    'inbox_ask' => 'yes',
    'inbox_security' => 'ssl',
    'inbox_port' => '1993',
    'inbox_reply' => 'qsl@example.org',
    'inbox_host' => '127.0.0.1',
    'inbox_username' => 'qsl',
    'inbox_password' => 'falsches-passwort',
    'inbox_folder' => 'INBOX',
    'inbox_processed_folder' => 'QSL-Verarbeitet',
    'inbox_review_folder' => 'QSL-Pruefen',
    'check_imap' => '1',
]);
check(
    str_contains($recvCustom->body, 'name="inbox_port" value="1993"')
    && str_contains($recvCustom->body, 'name="smtp_port" value="2525"')
    && (str_contains($recvCustom->body, 'IMAP 127.0.0.1:1993') || str_contains($recvCustom->body, 'IMAP-Server'))
    && preg_match('/<p class="error">([^<]*)<\\/p>/', $recvCustom->body, $recvImapError) === 1
    && !str_contains($recvImapError[1], 'falsches-passwort')
    && !str_contains($recvCustom->body, 'Write configuration')
    && !is_file($recvConfig),
    'Ein geänderter Port bleibt stehen, die IMAP-Prüfung scheitert ohne Passwort in der Antwort und ohne Installation'
);
$recvQrz = $recv->handle('POST', '/install', ['lang' => 'de'], [
    'qrz_ask' => 'yes',
    'qrz_username' => 'DL1ABC',
    'qrz_password' => 'qrz-geheim',
    'ham_ask' => 'no',
    'smtp_ask' => 'no',
    'inbox_ask' => 'no',
    'check_qrz' => '1',
]);
$recvHam = $recv->handle('POST', '/install', ['lang' => 'de'], [
    'qrz_ask' => 'no',
    'ham_ask' => 'yes',
    'hamqth_username' => 'dl1abc',
    'hamqth_password' => 'ham-geheim',
    'smtp_ask' => 'no',
    'inbox_ask' => 'no',
    'check_hamqth' => '1',
]);
$recvSmtp = $recv->handle('POST', '/install', ['lang' => 'de'], [
    'qrz_ask' => 'no',
    'ham_ask' => 'no',
    'smtp_ask' => 'yes',
    'smtp_host' => '127.0.0.1',
    'smtp_port' => '1',
    'smtp_from' => 'qsl@example.org',
    'smtp_username' => 'mailer',
    'smtp_password' => 'smtp-geheim',
    'smtp_security' => 'starttls',
    'inbox_ask' => 'no',
    'check_smtp' => '1',
]);
check(
    str_contains($recvQrz->body, 'QRZ')
    && preg_match('/<p class="error">([^<]*)<\\/p>/', $recvQrz->body, $recvQrzError) === 1
    && !str_contains($recvQrzError[1], 'qrz-geheim')
    && str_contains($recvHam->body, 'HamQTH')
    && preg_match('/<p class="error">([^<]*)<\\/p>/', $recvHam->body, $recvHamError) === 1
    && !str_contains($recvHamError[1], 'ham-geheim')
    && str_contains($recvSmtp->body, 'SMTP 127.0.0.1:1')
    && preg_match('/<p class="error">([^<]*)<\\/p>/', $recvSmtp->body, $recvSmtpError) === 1
    && !str_contains($recvSmtpError[1], 'smtp-geheim')
    && str_contains($recvQrz->body, 'Optionale Dienste')
    && !is_file($recvConfig),
    'Prüfbuttons für QRZ, HamQTH und SMTP bleiben auf der Diensteseite und geben keine Passwörter aus'
);
$recvBlocked = $recv->handle('POST', '/install', ['lang' => 'de'], [
    'qrz_ask' => 'no',
    'ham_ask' => 'no',
    'smtp_ask' => 'no',
    'inbox_ask' => 'yes',
    'inbox_security' => 'ssl',
    'inbox_reply' => 'qsl@example.org',
    'inbox_host' => '127.0.0.1',
    'inbox_port' => '1',
    'inbox_username' => 'qsl',
    'inbox_password' => 'imap-geheim',
    'inbox_folder' => 'INBOX',
    'inbox_processed_folder' => 'Fertig',
    'inbox_review_folder' => 'Pruefen',
    'inbox_max_message_mb' => '12',
    'inbox_max_per_run' => '20',
    'inbox_since' => '2026-01-15',
    'inbox_processed_retention_days' => '30',
    'inbox_review_retention_days' => '7',
    'inbox_plus' => '1',
]);
check(
    str_contains($recvBlocked->body, 'IMAP 127.0.0.1:1')
    && preg_match('/<p class="error">([^<]*)<\\/p>/', $recvBlocked->body, $recvBlockedError) === 1
    && !str_contains($recvBlockedError[1], 'imap-geheim')
    && !is_file($recvConfig),
    'Weiter prüft den eingeschalteten Empfang weiter und schreibt die Installation nach einem Fehlschlag nicht'
);
