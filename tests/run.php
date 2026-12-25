<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/FakeWavelog.php';

use QslMail\Application;
use QslMail\Cards;
use QslMail\Config;
use QslMail\EmailResolve;
use QslMail\HttpClient;
use QslMail\HttpResponse;
use QslMail\Mapping;
use QslMail\Selection;
use QslMail\SmtpMailer;
use QslMail\Tests\FakeWavelog;
use QslMail\WavelogClient;

$failures = 0;
$passed = 0;

function check(bool $ok, string $message): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "ok  {$message}\n";
        return;
    }
    $failures++;
    echo "FAIL  {$message}\n";
}

function sampleQso(): array
{
    return [
        'id' => 42,
        'station_id' => 1,
        'call' => 'DL1ABC',
        'qso_date' => '2026-06-01 14:05:00',
        'band' => '20m',
        'mode' => 'SSB',
        'submode' => 'USB',
        'freq' => '14200000',
        'rst_sent' => '59',
        'qsl_via' => 'DL9XYZ',
        'qsl_sent' => 'N',
        'qsl_rcvd' => 'N',
        'email' => '',
    ];
}

function pngBytes(): string
{
    $image = imagecreatetruecolor(32, 20);
    $color = imagecolorallocate($image, 20, 40, 120);
    imagefilledrectangle($image, 0, 0, 31, 19, $color);
    ob_start();
    imagepng($image);
    return (string) ob_get_clean();
}

function tempDir(): string
{
    $dir = sys_get_temp_dir() . '/qslmail-test-' . bin2hex(random_bytes(6));
    mkdir($dir, 0775, true);
    return $dir;
}

$station = [
    'callsign' => 'DO4XY',
    'city' => 'Kelkheim',
    'gridsquare' => 'JO40FE',
    'country' => 'FEDERAL REPUBLIC OF GERMANY',
];

check(Mapping::parseQsoDatetime('2026-06-01 14:05:00') === ['2026-06-01', '14:05'], 'Datum und Zeit aus qso_date');
check(Mapping::parseQsoDatetime('2026-06-01T09:30:00') === ['2026-06-01', '09:30'], 'ISO-Zeit aus qso_date');
check(Mapping::formatBandMhz('14200000', '20m') === '14.2', 'Band aus Frequenz in Hz');
check(Mapping::formatBandMhz('', '40m') === '7', 'Band aus Bandname');
check(Mapping::formatBandMhz(null, '70cm') === '432', 'Band aus 70cm');

$fields = Mapping::cardFields([
    'call' => 'dl1abc',
    'qsl_via' => 'DL9XYZ',
    'qso_date' => '2026-06-01 14:05:00',
    'band' => '20m',
    'freq' => '14200000',
    'mode' => 'SSB',
    'submode' => 'USB',
    'rst_sent' => '59',
    'qsl_rcvd' => 'N',
], $station);
check($fields['to_radio'] === 'DL1ABC', 'To Radio');
check($fields['via'] === 'DL9XYZ', 'Via');
check($fields['date_utc'] === '2026-06-01' && $fields['time_utc'] === '14:05', 'Date/Time UTC');
check($fields['band_mhz'] === '14.2' && $fields['mode'] === 'USB' && $fields['rst'] === '59', 'Band Mode RST');
check($fields['pse_qsl'] === true && $fields['tnx_qsl'] === false, 'PSE QSL ohne Empfang');
check($fields['station_callsign'] === 'DO4XY' && $fields['station_city'] === 'Kelkheim' && $fields['station_gridsquare'] === 'JO40FE', 'Stationskopf');

$tnx = Mapping::cardFields([
    'call' => 'DL1ABC',
    'qso_date' => '2026-06-01 14:05:00',
    'mode' => 'CW',
    'band' => '40m',
    'rst_sent' => '579',
    'qsl_rcvd' => 'Y',
], $station);
check($tnx['mode'] === 'CW' && $tnx['tnx_qsl'] === true && $tnx['pse_qsl'] === false && $tnx['band_mhz'] === '7', 'TNX QSL nach Empfang');

$png = Cards::render(QSLMAIL_ROOT . '/assets/do4xy-qsl-card.png', $fields);
check(str_starts_with($png, "\x89PNG") && strlen($png) > 1000, 'Karte wird als PNG gerendert');

check(Selection::needsQslCard(['qsl_sent' => null]), 'offen ohne Status');
check(Selection::needsQslCard(['qsl_sent' => 'N']), 'offen bei N');
check(Selection::needsQslCard(['qsl_sent' => 'R']), 'offen bei R');
check(Selection::needsQslCard(['qsl_sent' => 'Q']), 'offen bei Q');
check(!Selection::needsQslCard(['qsl_sent' => 'Y']), 'geschlossen bei Y');
check(!Selection::needsQslCard(['qsl_sent' => 'I']), 'geschlossen bei I');
$selected = Selection::selectOpenQsos([
    ['id' => 1, 'qsl_sent' => 'N'],
    ['id' => 2, 'qsl_sent' => 'Y'],
    ['id' => 3, 'qsl_sent' => 'I'],
    ['id' => 4, 'qsl_sent' => 'R'],
    ['id' => 5, 'qsl_sent' => 'Q'],
]);
check(array_column($selected, 'id') === [1, 4, 5], 'QSO-Auswahl filtert Y und I');

$calls = [];
[$email, $source] = EmailResolve::resolve(
    ['call' => 'DL1ABC', 'email' => 'stored@example.org'],
    function (string $call) use (&$calls) { $calls[] = ['qrz', $call]; return 'from-qrz@example.org'; },
    function (string $call) use (&$calls) { $calls[] = ['hamqth', $call]; return 'from-hamqth@example.org'; },
);
check($email === 'stored@example.org' && $source === 'qso' && $calls === [], 'QSO-E-Mail hat Vorrang');

$calls = [];
[$email, $source] = EmailResolve::resolve(
    ['call' => 'DL1ABC', 'email' => ''],
    function (string $call) use (&$calls) { $calls[] = ['qrz', $call]; return 'from-qrz@example.org'; },
    function (string $call) use (&$calls) { $calls[] = ['hamqth', $call]; return 'from-hamqth@example.org'; },
);
check($email === 'from-qrz@example.org' && $source === 'qrz' && $calls === [['qrz', 'DL1ABC']], 'QRZ vor HamQTH');

$calls = [];
[$email, $source] = EmailResolve::resolve(
    ['call' => 'DL1ABC'],
    function (string $call) use (&$calls) { $calls[] = ['qrz', $call]; return null; },
    function (string $call) use (&$calls) { $calls[] = ['hamqth', $call]; return 'from-hamqth@example.org'; },
);
check($email === 'from-hamqth@example.org' && $source === 'hamqth' && $calls === [['qrz', 'DL1ABC'], ['hamqth', 'DL1ABC']], 'HamQTH nach leerem QRZ');

[$email, $source] = EmailResolve::resolve(
    ['call' => 'DL1ABC', 'email' => 'not-an-email'],
    fn(string $call) => '',
    fn(string $call) => null,
);
check($email === null && $source === null, 'keine E-Mail wenn alle Quellen leer');

final class RecordingHttpClient implements HttpClient
{
    /** @var list<array{method:string,url:string,headers:array<string,string>}> */
    public array $calls = [];

    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers];
        if (str_contains($url, '/status')) {
            return new HttpResponse(200, '{"name":"Wavelog API","status":"ok"}');
        }
        return new HttpResponse(200, '{"data":[]}');
    }
}

$http = new RecordingHttpClient();
$client = new WavelogClient('https://wavelog.test', 'wl2_test', $http);
$client->listStations();
try {
    $client->ensureSupportedVersion([]);
} catch (QslMail\WavelogError) {
    // Der Statusabruf ist schon erfolgt; die leere Stationsliste darf danach scheitern.
}
$stationCall = null;
$statusCall = null;
foreach ($http->calls as $call) {
    if (str_contains($call['url'], '/station') && $stationCall === null) {
        $stationCall = $call;
    }
    if (str_contains($call['url'], '/status') && $statusCall === null) {
        $statusCall = $call;
    }
}
check(($stationCall['headers']['Authorization'] ?? '') === 'Bearer wl2_test', 'Wavelog-Aufruf sendet Authorization Bearer');
check(($stationCall['headers']['X-API-Key'] ?? '') === 'wl2_test', 'Wavelog-Aufruf sendet denselben Token als X-API-Key');
check($statusCall !== null && !isset($statusCall['headers']['Authorization']) && !isset($statusCall['headers']['X-API-Key']), 'Statusabruf bleibt ohne Token');

final class Harness
{
    public array $sent = [];
    public array $lookups = ['qrz' => [], 'hamqth' => []];
    public Application $app;
    public FakeWavelog $fake;

    public function __construct(array $qso, bool $supported = true, ?callable $qrz = null, ?callable $hamqth = null)
    {
        $config = new Config(
            wavelogUrl: 'https://wavelog.test',
            wavelogToken: 'wl2_test',
            publicBaseUrl: 'http://testserver',
            smtpHost: 'smtp.test',
            smtpFrom: 'qsl@example.org',
            dataDir: tempDir(),
            defaultDesign: QSLMAIL_ROOT . '/assets/do4xy-qsl-card.png',
        );
        $this->fake = new FakeWavelog(qsos: [$qso], supported: $supported);
        $qrz ??= function (string $call) {
            $this->lookups['qrz'][] = $call;
            return 'dl1abc@qrz.test';
        };
        $hamqth ??= function (string $call) {
            $this->lookups['hamqth'][] = $call;
            return 'dl1abc@hamqth.test';
        };
        $mailer = new SmtpMailer($config, function (array $message) {
            $this->sent[] = $message;
        });
        $this->app = new Application($config, $this->fake, $mailer, $qrz, $hamqth);
    }
}

$env = new Harness(sampleQso());
$app = $env->app;
$fake = $env->fake;
$sent = &$env->sent;
$lookups = &$env->lookups;
$page = $app->handle('GET', '/');
check($page->status === 200 && str_contains($page->body, 'DL1ABC'), 'Operator listet offenes QSO');
check(str_contains($page->body, 'dl1abc@qrz.test') && str_contains($page->body, 'QRZ'), 'Operator zeigt QRZ-E-Mail');
check($lookups['qrz'] === ['DL1ABC'] && $lookups['hamqth'] === [], 'HamQTH wird bei QRZ-Treffer nicht gefragt');
$indexPage = $app->handle('GET', '/index.php');
check($indexPage->status === 200 && str_contains($indexPage->body, 'DL1ABC'), 'index.php zeigt die Operator-Startseite');

$send = $app->handle('POST', '/senden', [], ['station_id' => '1', 'qso_id' => ['42']]);
check($send->status === 303 && $sent !== [], 'Versand legt Mail an');
check(($sent[0]['to'] ?? '') === 'dl1abc@qrz.test', 'Mail geht an gefundene Adresse');
check(str_contains($sent[0]['text'] ?? '', '/bestaetigen/'), 'Mail enthält Bestätigungslink');
preg_match('#/bestaetigen/([A-Za-z0-9_-]+)#', $sent[0]['text'], $tokenMatch);
$token = $tokenMatch[1] ?? '';
check($fake->patches[0][0] === 42 && $fake->patches[0][1]['qsl_sent'] === 'Y' && $fake->patches[0][1]['qsl_sent_via'] === 'E' && !empty($fake->patches[0][1]['qslsdate']), 'PATCH qsl_sent nach Versand');

$confirm = $app->handle('GET', '/bestaetigen/' . $token);
check($confirm->status === 200 && str_contains($confirm->body, 'Empfang bestätigen'), 'Bestätigungsseite');
$confirmViaIndex = $app->handle('GET', '/index.php/bestaetigen/' . $token);
check($confirmViaIndex->status === 200 && str_contains($confirmViaIndex->body, 'Empfang bestätigen'), 'Bestätigungsseite über index.php');
$publicHtaccess = (string) file_get_contents(QSLMAIL_ROOT . '/public/.htaccess');
check(str_contains($publicHtaccess, 'RewriteRule ^ index.php'), 'Apache schreibt unbekannte Pfade auf index.php um');
check(str_contains($publicHtaccess, 'REQUEST_FILENAME} -f'), 'Apache liefert vorhandene Dateien direkt aus');
$rootHtaccess = (string) file_get_contents(QSLMAIL_ROOT . '/.htaccess');
check(str_contains($rootHtaccess, 'config.toml') && str_contains($rootHtaccess, 'Require all denied'), 'Repo-Root sperrt config.toml');
check(str_contains($rootHtaccess, 'src|data|templates|tests|assets'), 'Repo-Root sperrt private Verzeichnisse');
check(is_file(QSLMAIL_ROOT . '/src/.htaccess') && is_file(QSLMAIL_ROOT . '/data/.htaccess'), 'Private Verzeichnisse haben eine Sperrregel');

[$routeBase, $assetBase] = Application::detectBases('/index.php', QSLMAIL_ROOT . '/public', QSLMAIL_ROOT);
check($routeBase === '' && $assetBase === '', 'Document-Root public/ hat keinen Unterpfad');
check(Application::stripBase('/index.php', $routeBase) === '/', 'index.php unter public/ ist die Startseite');

[$routeBase, $assetBase] = Application::detectBases('/public/index.php', QSLMAIL_ROOT, QSLMAIL_ROOT);
check($routeBase === '/public' && $assetBase === '/public', 'Document-Root Repo erkennt public/');
check(Application::stripBase('/public/index.php', $routeBase) === '/', 'public/index.php im Repo ist die Startseite');
[$routeBase, $assetBase] = Application::detectBases('/index.php', QSLMAIL_ROOT, QSLMAIL_ROOT);
check($routeBase === '' && $assetBase === '/public', 'Repo-Root nutzt public/ für statische Dateien');
check(Application::stripBase('/bestaetigen/abc', $routeBase) === '/bestaetigen/abc', 'Bestätigungspfad am Repo-Root bleibt erhalten');

$appRoot = (string) realpath(QSLMAIL_ROOT);
$siteRoot = dirname($appRoot);
$folder = basename($appRoot);
[$routeBase, $assetBase] = Application::detectBases('/' . $folder . '/public/index.php', $siteRoot, QSLMAIL_ROOT);
check($routeBase === '/' . $folder . '/public' && $assetBase === '/' . $folder . '/public', 'Unterordner wird für public/ erkannt');
check(Application::stripBase('/' . $folder . '/public/index.php', $routeBase) === '/', 'Unterpfad index.php ist die Startseite');
check(Application::stripBase('/' . $folder . '/public/bestaetigen/abc', $routeBase) === '/bestaetigen/abc', 'Bestätigung im Unterordner wird erkannt');
check(Application::stripBase('/' . $folder . '/public/uploads/abc', $routeBase) === '/uploads/abc', 'Upload im Unterordner wird erkannt');
[$routeBase, $assetBase] = Application::detectBases('/' . $folder . '/', $siteRoot, QSLMAIL_ROOT);
check($routeBase === '/' . $folder && $assetBase === '/' . $folder . '/public', 'Unterordner erkennt die Repo-Startseite');

$sub = new Harness(sampleQso());
$sub->app->basePath = '/qsl-mail/public';
$sub->app->assetBase = '/qsl-mail/public';
$subPage = $sub->app->handle('GET', Application::stripBase('/qsl-mail/public/index.php', '/qsl-mail/public'));
check($subPage->status === 200 && str_contains($subPage->body, 'DL1ABC'), 'Startseite im Unterordner wird ausgeliefert');
check(str_contains($subPage->body, 'href="/qsl-mail/public/static/app.css"'), 'CSS nutzt den Unterpfad');
check(str_contains($subPage->body, 'action="/qsl-mail/public/"'), 'Stationswahl nutzt den Unterpfad');
check(str_contains($subPage->body, 'src="/qsl-mail/public/design/'), 'Design nutzt den Unterpfad');
check(str_contains($subPage->body, 'href="/qsl-mail/public/vorschau/'), 'Vorschau nutzt den Unterpfad');
$subSend = $sub->app->handle('POST', '/senden', [], ['station_id' => '1', 'qso_id' => ['42']]);
check(str_starts_with($subSend->headers['Location'] ?? '', '/qsl-mail/public/?'), 'Weiterleitung bleibt im Unterpfad');
check(str_contains($sub->sent[0]['text'] ?? '', '/bestaetigen/'), 'Bestätigungslink bleibt über public_base_url');

$uploadPath = tempnam(sys_get_temp_dir(), 'qsl');
file_put_contents($uploadPath, pngBytes());
$done = $app->handle('POST', '/bestaetigen/' . $token, [], [], [
    'card' => [
        'name' => 'ihre-karte.png',
        'type' => 'image/png',
        'tmp_name' => $uploadPath,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($uploadPath),
    ],
]);
check($done->status === 200 && str_contains($done->body, 'Empfang bestätigt'), 'Bestätigung wird gespeichert');
$last = $fake->patches[array_key_last($fake->patches)][1];
check(($last['qsl_rcvd'] ?? '') === 'Y' && ($last['qsl_rcvd_via'] ?? '') === 'E' && !empty($last['qslrdate']), 'PATCH qsl_rcvd nach Bestätigung');
$record = $app->store->getByToken($token);
check(!empty($record['confirmed_at']) && !empty($record['uploaded_at']), 'Bestätigung und Upload gespeichert');
check(str_contains($done->body, '/uploads/' . $token), 'Bestätigungsseite verweist auf die Gegenkarte');
$preview = $app->handle('GET', '/uploads/' . $token);
$uploaded = (string) file_get_contents($uploadPath);
check($preview->status === 200, 'Gegenkarten-Vorschau ist erreichbar');
check(($preview->headers['Content-Type'] ?? '') === 'image/png', 'Gegenkarten-Vorschau ist ein PNG');
check($preview->body === $uploaded, 'Gegenkarten-Vorschau zeigt das hochgeladene Bild');
check(str_starts_with($preview->body, "\x89PNG"), 'Gegenkarten-Vorschau enthält PNG-Daten');

$noMailQso = sampleQso();
$noMailQso['email'] = '';
$noMail = new Harness($noMailQso, true, fn(string $call) => null, fn(string $call) => null);
$page = $noMail->app->handle('GET', '/');
check(str_contains($page->body, 'keine E-Mail'), 'fehlende E-Mail wird angezeigt');
$skip = $noMail->app->handle('POST', '/senden', [], ['station_id' => '1', 'qso_id' => ['42']]);
check(str_contains($skip->headers['Location'] ?? '', 'ohne'), 'ohne E-Mail wird nicht gesendet');
check($noMail->sent === [] && $noMail->fake->patches === [], 'kein SMTP und kein PATCH ohne E-Mail');

$oldEnv = new Harness(sampleQso(), false);
$old = $oldEnv->app->handle('GET', '/');
check($old->status === 200 && str_contains($old->body, '3.2.6'), 'alte Wavelog-Version zeigt klaren Fehler');

echo "\n{$passed} bestanden, {$failures} fehlgeschlagen\n";
exit($failures === 0 ? 0 : 1);
