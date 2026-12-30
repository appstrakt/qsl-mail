<?php
declare(strict_types=1);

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
check(str_contains($adminForm->body, 'must not stay admin') || str_contains($adminForm->body, 'password must be changed'), 'Installer verlangt die Änderung des Startpassworts');

$rejectAdmin = $installer->handle('POST', '/install', ['lang' => 'en'], [
    'current_password' => 'admin',
    'new_username' => 'chef',
    'new_password' => 'admin',
    'new_password2' => 'admin',
]);
check(str_contains($rejectAdmin->body, 'must not stay admin'), 'Passwort admin wird bei der Installation abgelehnt');

$installer->handle('POST', '/install', ['lang' => 'en'], [
    'current_password' => 'admin',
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
    && str_contains($configText, 'https://log.example.org')
    && str_contains($configText, 'mode = "local"')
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
check(is_dir(QSLMAIL_ROOT . '/tests') && is_dir(QSLMAIL_ROOT . '/docs') && str_contains($readme, 'Installer') && str_contains($readme, '0.8'), 'Beta-Paket 0.8 enthält Tests und docs, die README nennt den Installer');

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
