<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/FakeWavelog.php';

use QslMail\Application;
use QslMail\Auth;
use QslMail\AuthUser;
use QslMail\CardLayout;
use QslMail\Cards;
use QslMail\Config;
use QslMail\CurlHttpClient;
use QslMail\EmailResolve;
use QslMail\HttpClient;
use QslMail\HttpResponse;
use QslMail\LocalUserDirectory;
use QslMail\Mapping;
use QslMail\Response;
use QslMail\Selection;
use QslMail\SmtpMailer;
use QslMail\Store;
use QslMail\Tests\FakeWavelog;
use QslMail\TokenVault;
use QslMail\WavelogClient;
use QslMail\WavelogTheme;
use QslMail\WavelogUserDirectory;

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

function pngBytes(int $width = 32, int $height = 20): string
{
    $image = imagecreatetruecolor($width, $height);
    $color = imagecolorallocate($image, 20, 40, 120);
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $color);
    ob_start();
    imagepng($image);
    return (string) ob_get_clean();
}

function checkA6Png(string $png, bool $landscape, string $label): void
{
    check(str_starts_with($png, "\x89PNG") && strlen($png) > 1000, $label . ' ist PNG');
    $img = @imagecreatefromstring($png);
    check($img !== false, $label . ' kann als Bild gelesen werden');
    if ($img === false) {
        return;
    }
    $w = imagesx($img);
    $h = imagesy($img);
    $expectedW = $landscape ? Cards::A6_LONG_PX : Cards::A6_SHORT_PX;
    $expectedH = $landscape ? Cards::A6_SHORT_PX : Cards::A6_LONG_PX;
    check($w === $expectedW && $h === $expectedH, $label . " hat DIN-A6-Pixelmaße ({$expectedW}x{$expectedH})");
    $res = imageresolution($img);
    $dpiX = is_array($res) ? (int) ($res[0] ?? 0) : 0;
    $dpiY = is_array($res) ? (int) ($res[1] ?? 0) : 0;
    check($dpiX === Cards::A6_DPI && $dpiY === Cards::A6_DPI, $label . ' hat ' . Cards::A6_DPI . ' DPI');
    if ($dpiX > 0 && $dpiY > 0) {
        $mmW = $w / $dpiX * 25.4;
        $mmH = $h / $dpiY * 25.4;
        $expectedMmW = $landscape ? (float) Cards::A6_LONG_MM : (float) Cards::A6_SHORT_MM;
        $expectedMmH = $landscape ? (float) Cards::A6_SHORT_MM : (float) Cards::A6_LONG_MM;
        check(
            abs($mmW - $expectedMmW) < 0.1 && abs($mmH - $expectedMmH) < 0.1,
            $label . " hat DIN-A6-Maße ({$expectedMmW}x{$expectedMmH} mm)"
        );
    }
}

function boxChangedPixels(string $basePng, string $renderedPng, array $box): int
{
    $a = imagecreatefromstring($basePng);
    $b = imagecreatefromstring($renderedPng);
    if ($a === false || $b === false) {
        return 0;
    }
    $sx = imagesx($b) / 1536;
    $sy = imagesy($b) / 1024;
    $x0 = (int) round($box[0] * $sx);
    $y0 = (int) round($box[1] * $sy);
    $x1 = (int) round($box[2] * $sx);
    $y1 = (int) round($box[3] * $sy);
    $changed = 0;
    for ($y = $y0; $y <= $y1; $y++) {
        for ($x = $x0; $x <= $x1; $x++) {
            if (imagecolorat($a, $x, $y) !== imagecolorat($b, $x, $y)) {
                $changed++;
            }
        }
    }
    return $changed;
}

function tempDir(): string
{
    $dir = sys_get_temp_dir() . '/qslmail-test-' . bin2hex(random_bytes(6));
    mkdir($dir, 0775, true);
    return $dir;
}

function testCardPath(): string
{
    static $path = null;
    if ($path === null) {
        $path = tempDir() . '/pruefkarte.png';
        file_put_contents($path, pngBytes(1536, 1024));
    }
    return $path;
}

/**
 * Send form as the overview submits it: exactly one design chosen and confirmed for the run.
 * Design 1 is the remaining bundled card the design library migration gives the legacy account.
 */
function withDesign(array $post, string $design = '1'): array
{
    return $post + ['design' => $design, 'design_confirmed' => '1'];
}

/** @return array{name:string,type:string,tmp_name:string,error:int,size:int} */
function uploadFile(string $bytes, string $name = 'karte.png'): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'qsl-upload');
    file_put_contents($tmp, $bytes);
    return ['name' => $name, 'type' => 'image/png', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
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
check($fields['band'] === '20m' && $fields['band_mhz'] === '14.2' && $fields['mode'] === 'USB' && $fields['rst'] === '59', 'Band Mode RST');
check(
    Mapping::bandOnCard('14.2') === '14.2'
    && Mapping::bandOnCard('14.2 MHz') === '14.2'
    && Mapping::bandOnCard('14.2MHz') === '14.2'
    && Mapping::bandOnCard('14.2 MHZ') === '14.2'
    && Mapping::bandOnCard('14.2 mhz') === '14.2'
    && Mapping::bandOnCard('14.2  mhz') === '14.2'
    && Mapping::bandOnCard('20m') === '20m'
    && Mapping::bandOnCard('') === ''
    && Mapping::cardBand('20m', '14200000') === '20m'
    && Mapping::cardBand('', '14200000') === '20m'
    && Mapping::cardBand('', '7.074') === '40m'
    && (CardLayout::values($fields)['band'] ?? null) === '20m'
    && (CardLayout::values($fields)['freq'] ?? null) === '14.2'
    && (CardLayout::values(['band_mhz' => '7.074 MHz'])['freq'] ?? null) === '7.074'
    && (CardLayout::values(['band_mhz' => '7.074 MHz'])['band'] ?? null) === '40m'
    && (CardLayout::values(['band' => '40m', 'band_mhz' => '7'])['band'] ?? null) === '40m'
    && (CardLayout::values(['band_mhz' => '40m'])['band'] ?? null) === '40m'
    && (CardLayout::values(['band_mhz' => '40m'])['freq'] ?? null) === '40m'
    && isset(CardLayout::FIELDS['band'], CardLayout::FIELDS['freq']),
    'Layoutfeld Band zeigt das Band, Frequenz lässt die Einheit MHz weg'
);
check($fields['pse_qsl'] === true && $fields['tnx_qsl'] === false, 'PSE QSL ohne Empfang');
check($fields['comment'] === '', 'Kommentar ist ohne Vorgabe leer');
$layoutValues = CardLayout::values($fields);
$layoutUnchecked = CardLayout::values(Mapping::cardFields(sampleQso(), $station, ['pse_qsl' => false, 'tnx_qsl' => true, 'comment' => '73 de DO4XY']));
check(
    ($layoutValues['pse_qsl'] ?? null) === CardLayout::MARK
    && ($layoutValues['tnx_qsl'] ?? null) === ''
    && ($layoutValues['comment'] ?? null) === ''
    && ($layoutUnchecked['pse_qsl'] ?? null) === ''
    && ($layoutUnchecked['tnx_qsl'] ?? null) === CardLayout::MARK
    && ($layoutUnchecked['comment'] ?? null) === '73 de DO4XY'
    && CardLayout::MARK === '×'
    && isset(CardLayout::FIELDS['pse_qsl'], CardLayout::FIELDS['tnx_qsl'], CardLayout::FIELDS['comment']),
    'Layoutfelder drucken PSE QSL und TNX QSL nur bei gesetztem Häkchen und den Kommentar nur wenn er nicht leer ist'
);
$legacyMarkLayout = CardLayout::normalize([
    'elements' => [
        ['id' => 'pse1', 'type' => 'field', 'field' => 'pse_qsl', 'x' => 0.10, 'y' => 0.20, 'w' => 0.28, 'font' => 'sans', 'size' => 14, 'bold' => true, 'color' => '#0c1c5c', 'align' => 'left'],
        ['id' => 'tnx1', 'type' => 'field', 'field' => 'tnx_qsl', 'x' => 0.40, 'y' => 0.20, 'w' => 0.28, 'font' => 'sans', 'size' => 14, 'bold' => true, 'color' => '#0c1c5c', 'align' => 'left'],
        ['id' => 'call1', 'type' => 'field', 'field' => 'call', 'x' => 0.08, 'y' => 0.12, 'w' => 0.40, 'font' => 'sans', 'size' => 18, 'bold' => true, 'color' => '#aa0000', 'align' => 'left'],
    ],
]);
$fittedMarkLayout = CardLayout::fitMarks($legacyMarkLayout, Cards::A6_LONG_PX);
$plainDesign = pngBytes(874, 620);
$markOn = Cards::renderBytes($plainDesign, $fields, $legacyMarkLayout);
$markOff = Cards::renderBytes($plainDesign, Mapping::cardFields(sampleQso(), $station, ['pse_qsl' => false, 'tnx_qsl' => false, 'comment' => '']), $legacyMarkLayout);
$markBase = Cards::toPng($plainDesign);
$markBox = static function (float $x, float $y, int $pad = 36): array {
    $left = (int) round($x * Cards::A6_LONG_PX);
    $top = (int) round($y * Cards::A6_SHORT_PX);
    return [$left, $top, $left + $pad, $top + $pad];
};
$changedIn = static function (string $base, string $rendered, array $box): int {
    $a = imagecreatefromstring($base);
    $b = imagecreatefromstring($rendered);
    $changed = 0;
    for ($y = $box[1]; $y <= $box[3]; $y++) {
        for ($x = $box[0]; $x <= $box[2]; $x++) {
            if (imagecolorat($a, $x, $y) !== imagecolorat($b, $x, $y)) {
                $changed++;
            }
        }
    }
    return $changed;
};
checkA6Png($markOn, true, 'Karte mit PSE-Kreuz');
check(
    ($fittedMarkLayout['elements'][0]['x'] ?? null) === 0.10
    && ($fittedMarkLayout['elements'][0]['y'] ?? null) === 0.20
    && ($fittedMarkLayout['elements'][0]['w'] ?? 1) < 0.05
    && ($fittedMarkLayout['elements'][1]['w'] ?? 1) < 0.05
    && ($fittedMarkLayout['elements'][2]['w'] ?? null) === 0.40
    && ($fittedMarkLayout['elements'][2]['x'] ?? null) === 0.08
    && $changedIn($markBase, $markOn, $markBox(0.10, 0.20)) > 8
    && $changedIn($markBase, $markOn, [140, 124, 210, 160]) === 0
    && $changedIn($markBase, $markOn, $markBox(0.40, 0.20)) === 0
    && $changedIn($markBase, $markOff, $markBox(0.10, 0.20)) === 0
    && $changedIn($markBase, $markOff, $markBox(0.40, 0.20)) === 0
    && !str_contains($markOn, 'PSE QSL')
    && !str_contains($markOn, 'TNX QSL'),
    'PSE QSL und TNX QSL zeichnen nur ein Kreuz in Zeichengröße; bestehende breite Felder behalten ihre Position'
);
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

$overridden = Mapping::cardFields(sampleQso(), $station, [
    'pse_qsl' => true,
    'tnx_qsl' => true,
    'comment' => "  Vielen Dank\tfür das\nQSO, 73!  ",
]);
check(
    $overridden['pse_qsl'] === false
    && $overridden['tnx_qsl'] === true
    && $overridden['comment'] === 'Vielen Dank für das QSO, 73!',
    'Kartenfelder behalten bei PSE und TNX nur TNX und übernehmen den normalisierten Kommentar'
);
$commentOnly = Mapping::cardFields(sampleQso(), $station, ['comment' => '73 de DO4XY']);
check(
    $commentOnly['pse_qsl'] === true
    && $commentOnly['tnx_qsl'] === false
    && $commentOnly['comment'] === '73 de DO4XY',
    'Teilvorgabe ohne Häkchen behält bestehende PSE/TNX-Standardwerte'
);

$bundledFont = QSLMAIL_ROOT . '/assets/fonts/DejaVuSans-Bold.ttf';
check(is_file($bundledFont), 'Freie TTF-Schrift liegt im Repo');
check(Cards::fontPath() === $bundledFont, 'Cards::fontPath() nutzt zuerst die gebündelte TTF-Schrift');
check(
    Cards::footerText($fields) === "Kelkheim  \u{00B7}  Germany  \u{00B7}  Locator: JO40FE",
    'Footer-Text verwendet sauberen UTF-8-Mittelpunkt'
);
$bitmapFooter = Cards::bitmapSafeText(Cards::footerText($fields));
check(
    str_contains($bitmapFooter, "\xB7") && !str_contains($bitmapFooter, "\xC2"),
    'Bitmap-Fallback kodiert Mittelpunkt ohne UTF-8-Mojibake (kein Â·)'
);

check(Cards::A6_DPI === 150 && Cards::A6_LONG_PX === 874 && Cards::A6_SHORT_PX === 620, 'DIN-A6-Konstanten sind 150 DPI (874x620)');

$withdrawnCard = QSLMAIL_ROOT . '/assets/do4xy-qsl-card.png';
check(!is_file($withdrawnCard), 'Die zurückgezogene Kartendatei assets/do4xy-qsl-card.png fehlt im Arbeitsbaum');
$designA6 = Cards::toPng((string) file_get_contents(testCardPath()));
checkA6Png($designA6, true, 'Prüfvorlage');

$png = Cards::render(testCardPath(), $fields);
checkA6Png($png, true, 'Gerenderte Prüfkarte');
foreach ([
    'To Radio' => [42, 872, 270, 918],
    'Via' => [294, 872, 436, 918],
    'Date UTC' => [460, 872, 794, 918],
    'Time UTC' => [818, 872, 1003, 918],
    'Band' => [1028, 872, 1170, 918],
    'Mode' => [1195, 872, 1332, 918],
    'RST' => [1356, 872, 1492, 918],
    'PSE QSL' => [48, 948, 73, 972],
] as $label => $box) {
    check(boxChangedPixels($designA6, $png, $box) > 10, "Feld {$label} wird sichtbar auf DIN A6 gerendert");
}
$tnxPng = Cards::render(testCardPath(), $tnx);
checkA6Png($tnxPng, true, 'Gerenderte TNX-Karte');
check(boxChangedPixels($designA6, $tnxPng, [205, 948, 230, 972]) > 10, 'Feld TNX QSL wird sichtbar auf DIN A6 gerendert');
check(boxChangedPixels($designA6, $png, [364, 947, 821, 977]) === 0, 'Leeres Kommentarfeld verändert die Vorlage nicht');
$bandWithUnit = $fields;
$bandWithUnit['band_mhz'] = '14.2 MHz';
$bandUnitPng = Cards::render(testCardPath(), $bandWithUnit);
$bandLayout = ['elements' => [[
    'id' => 'band1', 'type' => 'field', 'field' => 'band', 'x' => 0.55, 'y' => 0.40, 'w' => 0.30,
    'font' => 'sans', 'size' => 16, 'bold' => true, 'color' => '#0c1c5c', 'align' => 'left',
]]];
$freqLayout = ['elements' => [[
    'id' => 'freq1', 'type' => 'field', 'field' => 'freq', 'x' => 0.55, 'y' => 0.40, 'w' => 0.30,
    'font' => 'sans', 'size' => 16, 'bold' => true, 'color' => '#0c1c5c', 'align' => 'left',
]]];
$plainBand = pngBytes(874, 620);
$layoutBandPlain = Cards::renderBytes($plainBand, $fields, $bandLayout);
$layoutBandUnit = Cards::renderBytes($plainBand, $bandWithUnit, $bandLayout);
$layoutFreqPlain = Cards::renderBytes($plainBand, $fields, $freqLayout);
$layoutFreqUnit = Cards::renderBytes($plainBand, $bandWithUnit, $freqLayout);
$layoutBandBare = Cards::renderBytes($plainBand, ['band' => '40m', 'band_mhz' => '7', 'mode' => 'USB'], $bandLayout);
checkA6Png($layoutBandPlain, true, 'Karte mit Bandfeld');
checkA6Png($layoutFreqPlain, true, 'Karte mit Frequenzfeld ohne Einheit');
check(
    $bandUnitPng === $png
    && $layoutBandUnit === $layoutBandPlain
    && $layoutFreqUnit === $layoutFreqPlain
    && $layoutBandBare !== $layoutBandPlain
    && $layoutFreqPlain !== $layoutBandPlain
    && (CardLayout::values($fields)['band'] ?? null) === '20m'
    && (CardLayout::values($fields)['freq'] ?? null) === '14.2'
    && (CardLayout::values($fields)['mode'] ?? null) === 'USB',
    'Standardbeschriftung und Frequenzfeld lassen MHz weg; das Layoutfeld Band zeigt das Band'
);
$savedSans = CardLayout::normalize(['elements' => [[
    'id' => 'call1', 'type' => 'field', 'field' => 'call', 'x' => 0.08, 'y' => 0.12, 'w' => 0.40,
    'font' => 'sans', 'size' => 12, 'bold' => false, 'color' => '#0c1c5c', 'align' => 'left',
]]]);
$fallbackLayout = CardLayout::normalize(['elements' => [[
    'id' => 'call1', 'type' => 'field', 'field' => 'call', 'x' => 0.08, 'y' => 0.12, 'w' => 0.40,
    'color' => '#0c1c5c', 'align' => 'left',
]]]);
$defaultLayout = CardLayout::normalize(['elements' => [[
    'id' => 'call1', 'type' => 'field', 'field' => 'call', 'x' => 0.08, 'y' => 0.12, 'w' => 0.40,
    'font' => 'mono', 'size' => 9, 'bold' => false, 'color' => '#0c1c5c', 'align' => 'left',
]]]);
$plainDefault = pngBytes(874, 620);
$renderedSaved = Cards::renderBytes($plainDefault, $fields, $savedSans);
$renderedFallback = Cards::renderBytes($plainDefault, $fields, $fallbackLayout);
$renderedDefault = Cards::renderBytes($plainDefault, $fields, $defaultLayout);
$designerJs = (string) file_get_contents(QSLMAIL_ROOT . '/public/static/kartendesigner.js');
check(
    CardLayout::DEFAULT_FONT === 'mono'
    && CardLayout::DEFAULT_SIZE === 9
    && ($savedSans['elements'][0]['font'] ?? null) === 'sans'
    && ($savedSans['elements'][0]['size'] ?? null) === 12
    && ($fallbackLayout['elements'][0]['font'] ?? null) === 'mono'
    && ($fallbackLayout['elements'][0]['size'] ?? null) === 9
    && $renderedFallback === $renderedDefault
    && $renderedSaved !== $renderedDefault
    && str_contains($designerJs, "config.defaultFont")
    && str_contains($designerJs, 'font: defaultFont')
    && str_contains($designerJs, 'size: defaultSize')
    && str_contains($designerJs, ": 9"),
    'Neue und schriftlose Layoutfelder nutzen Mono und 9; gespeicherte Schrift und Größe bleiben'
);
// DejaVu Sans Mono advances 1233/2048 em per glyph; GD at 96 dpi draws 4/3 px per size unit.
$gdProbe = imagettfbbox(150, 0, (string) CardLayout::fontFile('mono', false), 'MMMMMMMMMM');
check(
    abs(($gdProbe[2] - 10 * 1233 / 2048 * 200) / (10 * 1233 / 2048 * 200)) < 0.02
    && str_contains($designerJs, 'return size * 96 / 72;')
    && str_contains($designerJs, 'roundPhp(size * 1.25)'),
    'Der Editor rechnet die Schrift wie GD mit 96 dpi (4/3 px je Einheit) und gleichem Zeilenabstand'
);

$bothAndComment = ['pse_qsl' => true] + $overridden;
$bothPng = Cards::render(testCardPath(), $bothAndComment);
checkA6Png($bothPng, true, 'Gerenderte Karte mit beiden Häkchen und Kommentar');
check(boxChangedPixels($designA6, $bothPng, [48, 948, 73, 972]) === 0, 'PSE QSL bleibt bei beiden Häkchen leer');
check(boxChangedPixels($designA6, $bothPng, [205, 948, 230, 972]) > 10, 'TNX QSL wird bei beiden Häkchen sichtbar gerendert');
check(boxChangedPixels($designA6, $bothPng, [364, 947, 821, 977]) > 10, 'Kommentarfeld rechts neben TNX QSL wird sichtbar auf DIN A6 gerendert');

$uncheckedFields = Mapping::cardFields(sampleQso(), $station, ['pse_qsl' => false, 'tnx_qsl' => false, 'comment' => '']);
$uncheckedPng = Cards::render(testCardPath(), $uncheckedFields);
check(
    boxChangedPixels($designA6, $uncheckedPng, [48, 948, 73, 972]) === 0
    && boxChangedPixels($designA6, $uncheckedPng, [205, 948, 230, 972]) === 0,
    'Abgewählte PSE- und TNX-Häkchen bleiben auf der Karte leer'
);

$portraitPath = tempnam(sys_get_temp_dir(), 'qsl-portrait');
file_put_contents($portraitPath, pngBytes(200, 300));
$portraitPng = Cards::render($portraitPath, $fields);
checkA6Png($portraitPng, false, 'Hochformat-Karte');
@unlink($portraitPath);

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

    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'timeout' => $timeout];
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
check(str_contains((string) file_get_contents(QSLMAIL_ROOT . '/src/Http.php'), 'CURLOPT_TIMEOUT'), 'HTTP-Client behält CURLOPT_TIMEOUT');
check(str_contains((string) file_get_contents(QSLMAIL_ROOT . '/src/Http.php'), '$timeout ?? 20.0'), 'Standard-Timeout bleibt 20 Sekunden');

final class EndlessQsoHttp implements HttpClient
{
    public int $qsoCalls = 0;
    public float $now = 0.0;
    public float $step = 0.0;

    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        $this->now += $this->step;
        if (str_contains($url, '/qso')) {
            $this->qsoCalls++;
            return new HttpResponse(200, json_encode([
                'data' => [['id' => $this->qsoCalls, 'call' => 'DL1ABC']],
                'meta' => ['has_more' => true],
            ], JSON_THROW_ON_ERROR));
        }
        return new HttpResponse(200, '{"data":[]}');
    }
}

$pageHttp = new EndlessQsoHttp();
$pageClient = new WavelogClient('https://wavelog.test', 'wl2_test', $pageHttp, 3, 30.0);
$pageRows = $pageClient->listQsos(1);
check(count($pageRows) === 3 && $pageHttp->qsoCalls >= 3 && $pageClient->qsoListTruncated(), 'QSO-Liste bricht am Seitenlimit ab');

$timeHttp = new EndlessQsoHttp();
$timeHttp->step = 4.0;
$timeClient = new WavelogClient(
    'https://wavelog.test',
    'wl2_test',
    $timeHttp,
    10,
    6.0,
    static function () use ($timeHttp): float {
        return $timeHttp->now;
    },
);
$timeRows = $timeClient->listQsos(1);
check($timeHttp->qsoCalls === 2 && $timeClient->qsoListTruncated() && count($timeRows) === 2, 'QSO-Liste bricht am Gesamt-Timeout ab');

final class ScriptedCallbookHttp implements HttpClient
{
    public int $calls = 0;
    /** @param callable(string):string $bodyFor */
    public function __construct(private $bodyFor)
    {
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        $this->calls++;
        return new HttpResponse(200, ($this->bodyFor)($url));
    }
}

$qrzHttp = new ScriptedCallbookHttp(static function (string $url): string {
    if (str_contains($url, 'username=')) {
        return '<QRZDatabase><Session><Key>abc</Key></Session></QRZDatabase>';
    }
    return '<QRZDatabase><Session><Error>Session Timeout</Error></Session></QRZDatabase>';
});
$qrz = new QslMail\QrzClient('user', 'secret', $qrzHttp);
$qrzAborted = false;
try {
    $qrz->lookupEmail('DL1ABC');
} catch (RuntimeException $exc) {
    $qrzAborted = str_contains($exc->getMessage(), 'abgebrochen');
}
check($qrzAborted && $qrzHttp->calls === 6, 'QRZ bricht Timeout-Wiederholungen nach wenigen Versuchen ab');

$hamHttp = new ScriptedCallbookHttp(static function (string $url): string {
    if (str_contains($url, 'u=')) {
        return '<hamqth><session><session_id>sess</session_id></session></hamqth>';
    }
    return '<hamqth><session><error>Session does not exist</error></session></hamqth>';
});
$ham = new QslMail\HamQthClient('user', 'secret', $hamHttp);
$hamAborted = false;
try {
    $ham->lookupEmail('DL1ABC');
} catch (RuntimeException $exc) {
    $hamAborted = str_contains($exc->getMessage(), 'abgebrochen');
}
check($hamAborted && $hamHttp->calls === 6, 'HamQTH bricht Session-Wiederholungen nach wenigen Versuchen ab');

final class Harness
{
    public array $sent = [];
    public array $lookups = ['qrz' => [], 'hamqth' => []];
    public Application $app;
    public FakeWavelog $fake;
    /** @var array<string, FakeWavelog> Wavelog as seen with a personal token stored for an account */
    public array $tokenFakes = [];

    public function __construct(array $qso, bool $supported = true, ?callable $qrz = null, ?callable $hamqth = null, int $minPasswordLength = 8)
    {
        $dataDir = tempDir();
        $config = new Config(
            wavelogUrl: 'https://wavelog.test',
            wavelogToken: 'wl2_test',
            publicBaseUrl: 'http://testserver',
            smtpHost: 'smtp.test',
            smtpFrom: 'qsl@example.org',
            dataDir: $dataDir,
            defaultDesign: testCardPath(),
            minPasswordLength: $minPasswordLength,
            cardsDir: $dataDir . '/karten',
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
        $store = new Store($config->dataDir, $config->cardsDir);
        $themeHttp = new class implements HttpClient {
            public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
            {
                return new HttpResponse(
                    200,
                    '<link rel="stylesheet" href="https://wavelog.test/assets/css/darkly_wide/bootstrap.min.css?v=1">'
                    . '<link rel="stylesheet" href="https://wavelog.test/assets/css/general.css?v=1">'
                    . '<link rel="stylesheet" href="https://wavelog.test/assets/css/darkly_wide/overrides.css?v=1">'
                );
            }
        };
        $themeResolver = new WavelogTheme($store, $config->wavelogUrl, $themeHttp);
        $this->app = new Application(
            $config, $this->fake, $mailer, $qrz, $hamqth, $store, 3.0, $themeResolver,
            fn(string $token): FakeWavelog => $this->tokenFakes[$token] ??= new FakeWavelog(),
        );
    }
}

$env = new Harness(sampleQso());
$app = $env->app;
$fake = $env->fake;
$sent = &$env->sent;
$lookups = &$env->lookups;
$page = $app->handle('GET', '/');
check($page->status === 200 && str_contains($page->body, 'DL1ABC'), 'Operator listet offenes QSO');
check($lookups['qrz'] === [] && $lookups['hamqth'] === [] && str_contains($page->body, 'Adresse wird gesucht'), 'Übersicht fragt QRZ und HamQTH nicht und zeigt die fehlende Adresse als offen');
$addressRun = $app->lookupMissingAddresses();
check($addressRun['found'] === 1 && $lookups['qrz'] === ['DL1ABC'] && $lookups['hamqth'] === [], 'Hintergrundlauf nimmt QRZ vor HamQTH');
$page = $app->handle('GET', '/');
check(str_contains($page->body, 'dl1abc@qrz.test') && str_contains($page->body, 'QRZ'), 'Operator zeigt die vom Hintergrundlauf gespeicherte QRZ-E-Mail');
check($lookups['qrz'] === ['DL1ABC'], 'Übersicht verwendet die gespeicherte Adresse ohne neue Suche');
$indexPage = $app->handle('GET', '/index.php');
check($indexPage->status === 200 && str_contains($indexPage->body, 'DL1ABC'), 'index.php zeigt die Operator-Startseite');

$appCss = (string) file_get_contents(QSLMAIL_ROOT . '/public/static/app.css');
check(str_contains($appCss, '148mm') && str_contains($appCss, '105mm'), 'CSS begrenzt Kartenanzeige auf DIN A6 (148mm / 105mm)');

$designResp = $app->handle('GET', '/design/1');
check($designResp->status === 200 && ($designResp->headers['Content-Type'] ?? '') === 'image/png', 'Design-Vorschau liefert PNG');
checkA6Png($designResp->body, true, 'Design-Vorschau');
check(
    !str_contains($page->body, 'Design ersetzen')
    && !str_contains($page->body, 'src="/design/1"')
    && str_contains($page->body, '<select name="design" id="send-design" required>'),
    'Übersicht zeigt statt des alten Kartendesign-Blocks nur die Design-Auswahl für den Versandlauf'
);
$designOverviewPage = $app->handle('GET', '/kartendesign', ['station_id' => '1']);
check(
    $designOverviewPage->status === 200
    && str_contains($designOverviewPage->body, 'card-a6')
    && !str_contains($designOverviewPage->body, 'card-a6-portrait'),
    'Kartendesign-Seite begrenzt Design-Vorschau auf DIN A6 quer'
);

$previewPageResp = $app->handle('GET', '/vorschau/42', ['station_id' => '1']);
check($previewPageResp->status === 200 && str_starts_with($previewPageResp->headers['Content-Type'] ?? '', 'text/html'), 'Vorschau-Link liefert HTML-Seite statt Roh-PNG');
check(
    str_contains($previewPageResp->body, 'card-a6')
    && str_contains($previewPageResp->body, '/vorschau/42/karte?station_id=1')
    && str_contains($previewPageResp->body, 'DL1ABC'),
    'Vorschauseite zeigt Karte im DIN-A6-Rahmen'
);

$previewResp = $app->handle('GET', '/vorschau/42/karte', ['station_id' => '1']);
check($previewResp->status === 200 && ($previewResp->headers['Content-Type'] ?? '') === 'image/png', 'Karten-Vorschau-Bild liefert PNG');
checkA6Png($previewResp->body, true, 'Karten-Vorschau-Bild');

$send = $app->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['42']]));
check($send->status === 303 && $sent !== [], 'Versand legt Mail an');
checkA6Png((string) ($sent[0]['attachment'] ?? ''), true, 'E-Mail-Anhang');
check(($sent[0]['to'] ?? '') === 'dl1abc@qrz.test', 'Mail geht an gefundene Adresse');
check(str_contains($sent[0]['text'] ?? '', '/bestaetigen/'), 'Mail enthält Bestätigungslink');
preg_match('#/bestaetigen/([A-Za-z0-9_-]+)#', $sent[0]['text'], $tokenMatch);
$token = $tokenMatch[1] ?? '';
check($fake->patches[0][0] === 42 && $fake->patches[0][1] === ['qsl_sent' => 'R'], 'PATCH setzt nur qsl_sent=R nach Versand bei gesetztem PSE QSL');

$confirm = $app->handle('GET', '/bestaetigen/' . $token);
check(
    $confirm->status === 200 && str_contains($confirm->body, 'Empfang bestätigen')
    && str_contains($confirm->body, 'class="auth-brand"')
    && str_contains($confirm->body, 'class="brand-logo auth-brand-logo" src="/app-logo"')
    && str_contains($confirm->body, 'class="auth-brand-name">QSL-Mail</p>')
    && strpos($confirm->body, 'class="auth-brand"') < strpos($confirm->body, 'class="panel card"'),
    'Bestätigungsseite'
);
check(str_contains($confirm->body, 'card-a6'), 'Bestätigungsseite begrenzt Karte auf DIN A6');
$confirmPickDe = $app->handle('GET', '/bestaetigen/' . $token, ['lang' => 'de'], [], [], 'en-US')->body;
$confirmPickEn = $app->handle('GET', '/bestaetigen/' . $token, ['lang' => 'en'], [], [], 'de-DE')->body;
$confirmPickFr = $app->handle('GET', '/bestaetigen/' . $token, ['lang' => 'fr'], [], [], 'de-DE')->body;
check(
    str_contains($confirmPickFr, 'This page belongs to the link in the QSL email.')
    && !str_contains($confirmPickFr, 'Diese Seite gehört zum Link')
    && str_contains($confirmPickDe, 'Diese Seite gehört zum Link'),
    'Hilfe auf fremdsprachigen Bestätigungsseiten erscheint auf Englisch'
);
check(
    str_contains($confirmPickDe, 'for="confirm-file">Datei auswählen</label>')
    && str_contains($confirmPickDe, '>Keine Datei ausgewählt</span>')
    && str_contains($confirmPickEn, 'for="confirm-file">Choose file</label>')
    && str_contains($confirmPickEn, '>No file selected</span>')
    && !str_contains($confirmPickEn, 'Datei auswählen')
    && !str_contains($confirmPickEn, 'Keine Datei ausgewählt')
    && str_contains($confirmPickEn, 'id="confirm-file" class="file-pick-input" type="file" name="card"')
    && str_contains($confirmPickEn, "addEventListener('change'"),
    'Dateiauswahl auf /bestaetigen folgt der Seitensprache, das Upload-Feld bleibt gleich'
);
$confirmPickAll = true;
foreach (array_keys(QslMail\ConfirmI18n::LANGUAGES) as $pickLang) {
    $pickMsg = QslMail\ConfirmI18n::messages($pickLang);
    $pickBody = $app->handle('GET', '/bestaetigen/' . $token, ['lang' => $pickLang])->body;
    if (($pickMsg['file_choose'] ?? '') === '' || ($pickMsg['file_none'] ?? '') === ''
        || !str_contains($pickBody, '>' . $pickMsg['file_choose'] . '</label>')
        || !str_contains($pickBody, '>' . $pickMsg['file_none'] . '</span>')) {
        $confirmPickAll = false;
    }
}
check($confirmPickAll, 'Dateiauswahl auf /bestaetigen ist in allen Bestätigungssprachen übersetzt');
$dropAll = true;
foreach (array_keys(QslMail\ConfirmI18n::LANGUAGES) as $dropLang) {
    $dropMsg = array_map(static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8'), QslMail\ConfirmI18n::messages($dropLang));
    $dropBody = $app->handle('GET', '/bestaetigen/' . $token, ['lang' => $dropLang])->body;
    foreach (['drop_hint', 'nocard_title', 'nocard_text', 'nocard_upload', 'nocard_confirm'] as $dropKey) {
        $dropAll = $dropAll && ($dropMsg[$dropKey] ?? '') !== '' && str_contains($dropBody, '>' . $dropMsg[$dropKey] . '<');
    }
    $dropAll = $dropAll
        && str_contains($dropBody, 'data-max-bytes="8388608"')
        && str_contains($dropBody, 'accept="image/png,image/jpeg,image/webp"')
        && str_contains($dropBody, 'data-err-size="' . $dropMsg['err_upload_too_large'] . '"')
        && str_contains($dropBody, 'data-err-format="' . $dropMsg['err_upload_format'] . '"')
        && str_contains($dropBody, 'data-err-image="' . $dropMsg['err_upload_invalid_image'] . '"');
}
$dropPreview = $app->handle('GET', '/bestaetigen/vorschau', ['station_id' => '1', 'lang' => 'en'])->body;
check(
    $dropAll && str_contains($dropPreview, 'id="confirm-drop"') && str_contains($dropPreview, 'Confirm without a card')
    && str_contains($dropPreview, "zone.addEventListener('drop'"),
    'Ablagefläche und Rückfrage ohne Karte gibt es in allen Bestätigungssprachen und in der Vorschau'
);
$noCardEnv = new Harness(sampleQso());
$noCardEnv->app->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['42']]));
preg_match('#/bestaetigen/([A-Za-z0-9_-]+)#', $noCardEnv->sent[0]['text'] ?? '', $noCardMatch);
$noCardDone = $noCardEnv->app->handle('POST', '/bestaetigen/' . ($noCardMatch[1] ?? ''), ['lang' => 'de'])->body;
check(
    str_contains($noCardDone, 'Empfang bestätigt. Vielen Dank.')
    && !str_contains($noCardDone, 'id="confirm-ask"')
    && str_contains($noCardDone, 'id="confirm-drop"'),
    'Bestätigen ohne Karte bleibt möglich, danach entfällt die Rückfrage'
);
$nativeFileInputs = [];
$fileInputCount = 0;
foreach (glob(QSLMAIL_ROOT . '/templates/*.php') ?: [] as $pickTemplate) {
    preg_match_all('/<input\b[^>]*\btype=["\']?file\b[^>]*>/i', (string) file_get_contents($pickTemplate), $pickInputs);
    foreach ($pickInputs[0] as $pickInput) {
        $fileInputCount++;
        if (!str_contains($pickInput, 'file-pick-input')) {
            $nativeFileInputs[] = basename($pickTemplate);
        }
    }
}
check($fileInputCount >= 4 && $nativeFileInputs === [], 'Alle Dateifelder der Anwendung nutzen die übersetzte Dateiauswahl');
$confirmCardResp = $app->handle('GET', '/bestaetigen/' . $token . '/karte');
check($confirmCardResp->status === 200 && ($confirmCardResp->headers['Content-Type'] ?? '') === 'image/png', 'Bestätigungskarte liefert PNG');
checkA6Png($confirmCardResp->body, true, 'Bestätigungskarte');

$portraitEnv = new Harness(sampleQso());
$portraitUpload = uploadFile(pngBytes(200, 300), 'hochformat.png');
$portraitSave = $portraitEnv->app->handle('POST', '/kartendesign/hochladen', [], ['station_id' => '1', 'scope' => 'own', 'name' => 'Hochformat'], [
    'design' => $portraitUpload,
]);
check($portraitSave->status === 303, 'Hochformat-Design wird gespeichert');
check(
    str_starts_with((string) ($portraitSave->headers['Location'] ?? ''), '/kartendesign?station_id=1&notice='),
    'Design-Upload springt standardmäßig auf /kartendesign zurück'
);
$portraitDesignPage = $portraitEnv->app->handle('GET', '/kartendesign', ['station_id' => '1']);
check(
    str_contains($portraitDesignPage->body, 'card-a6-portrait')
    && str_contains($portraitDesignPage->body, 'src="/kartendesign/bild?design=2&amp;station_id=1"'),
    'Kartendesign-Seite markiert Hochformat-Design'
);
$portraitDesignResp = $portraitEnv->app->handle('GET', '/kartendesign/bild', ['design' => '2', 'station_id' => '1']);
checkA6Png($portraitDesignResp->body, false, 'Gespeichertes Hochformat-Design');
$portraitPreviewPage = $portraitEnv->app->handle('GET', '/vorschau/42', ['station_id' => '1', 'design' => '2']);
check(
    $portraitPreviewPage->status === 200 && str_contains($portraitPreviewPage->body, 'card-a6-portrait')
    && str_contains($portraitPreviewPage->body, 'Kartendesign: <strong>Hochformat</strong>'),
    'Hochformat-Vorschauseite nutzt Hochformat-A6-Klasse und nennt das gewählte Design'
);
$portraitPreviewResp = $portraitEnv->app->handle('GET', '/vorschau/42/karte', ['station_id' => '1', 'design' => '2']);
checkA6Png($portraitPreviewResp->body, false, 'Hochformat-Vorschau-Bild');
@unlink($portraitUpload['tmp_name']);
$confirmViaIndex = $app->handle('GET', '/index.php/bestaetigen/' . $token);
check($confirmViaIndex->status === 200 && str_contains($confirmViaIndex->body, 'Empfang bestätigen'), 'Bestätigungsseite über index.php');
$publicHtaccess = (string) file_get_contents(QSLMAIL_ROOT . '/public/.htaccess');
check(str_contains($publicHtaccess, 'RewriteRule ^ index.php'), 'Apache schreibt unbekannte Pfade auf index.php um');
check(str_contains($publicHtaccess, 'REQUEST_FILENAME} -f'), 'Apache liefert vorhandene Dateien direkt aus');
$rootHtaccess = (string) file_get_contents(QSLMAIL_ROOT . '/.htaccess');
check(str_contains($rootHtaccess, 'config.toml') && str_contains($rootHtaccess, 'Require all denied'), 'Repo-Root sperrt config.toml');
check(str_contains($rootHtaccess, 'bin|src|data|templates|tests|assets'), 'Repo-Root sperrt private Verzeichnisse inklusive bin/');
check(
    is_file(QSLMAIL_ROOT . '/src/.htaccess') && is_file(QSLMAIL_ROOT . '/data/.htaccess') && is_file(QSLMAIL_ROOT . '/bin/.htaccess'),
    'Private Verzeichnisse haben eine Sperrregel'
);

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
check(str_contains($subPage->body, 'href="/qsl-mail/public/static/app.css?v=' . Application::assetVersion() . '"'), 'CSS nutzt den Unterpfad');
check(str_contains($subPage->body, 'src="/qsl-mail/public/app-logo"') && str_contains($subPage->body, 'src="/qsl-mail/public/logo"'), 'Header-Logo und Footer-Logo nutzen den Unterpfad');
check(str_contains($subPage->body, 'action="/qsl-mail/public/"'), 'Stationswahl nutzt den Unterpfad');
$subDesignPage = $sub->app->handle('GET', Application::stripBase('/qsl-mail/public/kartendesign', '/qsl-mail/public'));
check(
    $subDesignPage->status === 200
    && str_contains($subDesignPage->body, 'src="/qsl-mail/public/kartendesign/bild?design=1&amp;station_id=1"')
    && str_contains($subDesignPage->body, 'action="/qsl-mail/public/kartendesign/hochladen"')
    && str_contains($subDesignPage->body, 'src="/qsl-mail/public/app-logo"'),
    'Kartendesign-Seite nutzt den Unterpfad'
);
check(str_contains($subPage->body, 'href="/qsl-mail/public/vorschau/'), 'Vorschau nutzt den Unterpfad');
check(str_contains($subPage->body, 'formaction="/qsl-mail/public/kartenfelder"'), 'Speichern der Kartenfelder nutzt den Unterpfad');
$subSaveFields = $sub->app->handle('POST', '/kartenfelder', [], [
    'station_id' => '1',
    'card_present' => ['42' => '1'],
    'pse_qsl' => ['42' => '1'],
    'comment' => ['42' => '73!'],
]);
check(str_starts_with($subSaveFields->headers['Location'] ?? '', '/qsl-mail/public/?'), 'Kartenfelder-Weiterleitung bleibt im Unterpfad');
$subPreview = $sub->app->handle('GET', Application::stripBase('/qsl-mail/public/vorschau/42', '/qsl-mail/public'), ['station_id' => '1']);
check(
    $subPreview->status === 200
    && str_contains($subPreview->body, 'src="/qsl-mail/public/vorschau/42/karte?station_id=1&amp;design=1"')
    && str_contains($subPreview->body, 'href="/qsl-mail/public/?station_id=1"'),
    'Vorschauseite im Unterordner nutzt den Unterpfad'
);
$subSend = $sub->app->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['42']]));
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
check(str_contains($page->body, 'Adresse wird gesucht'), 'fehlende Adresse wird vor dem Hintergrundlauf als offen angezeigt');
$noMail->app->lookupMissingAddresses();
$page = $noMail->app->handle('GET', '/');
check(str_contains($page->body, 'keine E-Mail'), 'fehlende E-Mail wird angezeigt');
$skip = $noMail->app->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['42']]));
check(str_contains($skip->headers['Location'] ?? '', 'ohne'), 'ohne E-Mail wird nicht gesendet');
check($noMail->sent === [] && $noMail->fake->patches === [], 'kein SMTP und kein PATCH ohne E-Mail');

$oldEnv = new Harness(sampleQso(), false);
$old = $oldEnv->app->handle('GET', '/');
check($old->status === 200 && str_contains($old->body, '3.2.6'), 'alte Wavelog-Version zeigt klaren Fehler');

$budgetConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'http://testserver',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: tempDir(),
    defaultDesign: testCardPath(),
);
$budgetLookups = 0;
$budgetApp = new Application(
    $budgetConfig,
    new FakeWavelog(qsos: [sampleQso()]),
    new SmtpMailer($budgetConfig, static function (array $message): void {
    }),
    static function (string $call) use (&$budgetLookups): string {
        $budgetLookups++;
        return 'late@example.org';
    },
    null,
    null,
    0.0,
);
$budgetStarted = microtime(true);
$budgetPage = $budgetApp->handle('GET', '/');
$budgetElapsed = microtime(true) - $budgetStarted;
check($budgetPage->status === 200 && str_contains($budgetPage->body, 'DL1ABC'), 'Startseite liefert HTML trotz offener Adresssuche');
check($budgetLookups === 0 && str_contains($budgetPage->body, 'Adresse wird gesucht'), 'Startseite wartet nicht auf die Adresssuche');
check(str_contains($budgetPage->body, 'Hintergrundlauf'), 'Startseite weist auf den Hintergrundlauf hin');
check($budgetElapsed < 2.0, 'Startseite antwortet innerhalb weniger Sekunden');

$failApp = new Application(
    $budgetConfig,
    new FakeWavelog(qsos: [sampleQso()]),
    new SmtpMailer($budgetConfig, static function (array $message): void {
    }),
    static function (string $call): ?string {
        throw new RuntimeException('QRZ nicht erreichbar');
    },
    static function (string $call): ?string {
        return null;
    },
);
$failPage = $failApp->handle('GET', '/');
check($failPage->status === 200 && str_contains($failPage->body, 'Adresse wird gesucht') && !str_contains($failPage->body, 'Adresssuche ist fehlgeschlagen'), 'Startseite sucht die Adresse nicht selbst');
$failRun = $failApp->lookupMissingAddresses();
check($failRun['failed'] === 1 && $failApp->store->callbookLookup(42) === null, 'fehlgeschlagene Adresssuche wird nicht gespeichert');
$failAgain = 0;
$failRetry = new Application(
    $budgetConfig,
    new FakeWavelog(qsos: [sampleQso()]),
    new SmtpMailer($budgetConfig, static function (array $message): void {
    }),
    static function (string $call) use (&$failAgain): ?string {
        $failAgain++;
        throw new RuntimeException('QRZ nicht erreichbar');
    },
    static function (string $call): ?string {
        return null;
    },
    $failApp->store,
);
$failRetry->lookupMissingAddresses();
check($failAgain === 1 && $failRetry->store->callbookLookup(42) === null, 'fehlgeschlagene Adresssuche wird beim nächsten Lauf erneut versucht');

$cacheCalls = [];
$cacheConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'http://testserver',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: tempDir(),
    defaultDesign: testCardPath(),
);
$firstQso = sampleQso();
$secondQso = sampleQso();
$secondQso['id'] = 43;
$secondQso['call'] = 'DL2XYZ';
$cacheFake = new FakeWavelog(qsos: [$firstQso, $secondQso]);
$cacheApp = new Application(
    $cacheConfig,
    $cacheFake,
    new SmtpMailer($cacheConfig, static function (array $message): void {
    }),
    static function (string $call) use (&$cacheCalls): string {
        $cacheCalls[] = $call;
        usleep(900000);
        return strtolower($call) . '@example.org';
    },
    null,
    null,
    1.0,
);
$firstLoad = $cacheApp->handle('GET', '/');
check($cacheCalls === [], 'Übersicht sucht keine Adresse bei QRZ');
check(!str_contains($firstLoad->body, 'dl1abc@example.org') && str_contains($firstLoad->body, 'Adresse wird gesucht'), 'fehlende Adresse bleibt auf der Übersicht offen');
$firstRun = $cacheApp->lookupMissingAddresses(1.0);
check($cacheCalls === ['DL1ABC'] && $firstRun['incomplete'] === true, 'erster Hintergrundlauf nimmt nur das erste QSO innerhalb des Zeitbudgets');
$stored = $cacheApp->store->callbookLookup(42);
check(($stored['email'] ?? '') === 'dl1abc@example.org' && ($stored['email_source'] ?? '') === 'qrz', 'gefundene E-Mail wird je QSO gespeichert');
check(!array_key_exists('token', $stored ?? []), 'gespeicherte Adresse enthält kein Token');
$secondLoad = $cacheApp->handle('GET', '/');
check($cacheCalls === ['DL1ABC'] && str_contains($secondLoad->body, 'dl1abc@example.org') && str_contains($secondLoad->body, 'Adresse wird gesucht'), 'gespeicherte Adresse erscheint, die offene Suche bleibt sichtbar');
$secondRun = $cacheApp->lookupMissingAddresses(5.0);
check($cacheCalls === ['DL1ABC', 'DL2XYZ'] && $secondRun['found'] === 1, 'nächster Lauf setzt die Suche beim offenen QSO fort');
$thirdLoad = $cacheApp->handle('GET', '/');
check(str_contains($thirdLoad->body, 'dl1abc@example.org') && str_contains($thirdLoad->body, 'dl2xyz@example.org'), 'gespeicherte Adressen werden angezeigt');
check(!str_contains($thirdLoad->body, '<span class="missing">Adresse wird gesucht</span>'), 'nach dem Lauf bleibt keine offene Adresssuche');
$thirdCalls = $cacheCalls;
$cacheApp->lookupMissingAddresses();
$cacheApp->handle('GET', '/');
check($cacheCalls === $thirdCalls, 'gespeicherte Adressen werden ohne neue Suche verwendet');

$optDataDir = tempDir();
$optConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'http://testserver',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $optDataDir,
    defaultDesign: testCardPath(),
);
$optQsoPse = sampleQso();
$optQsoPse['id'] = 101;
$optQsoPse['call'] = 'DL1PSE';
$optQsoPse['qsl_rcvd'] = 'N';
$optQsoTnx = sampleQso();
$optQsoTnx['id'] = 102;
$optQsoTnx['call'] = 'DL2TNX';
$optQsoTnx['qsl_rcvd'] = 'Y';
$optSent = [];
$optFake = new FakeWavelog(qsos: [$optQsoPse, $optQsoTnx]);
$optApp = new Application(
    $optConfig,
    $optFake,
    new SmtpMailer($optConfig, static function (array $message) use (&$optSent): void {
        $optSent[] = $message;
    }),
    static fn(string $call): string => strtolower($call) . '@example.org',
);
$optInitial = $optApp->handle('GET', '/');
check(
    str_contains($optInitial->body, 'name="pse_qsl[101]" value="1" checked')
    && str_contains($optInitial->body, 'name="tnx_qsl[101]" value="1">')
    && str_contains($optInitial->body, 'name="pse_qsl[102]" value="1">')
    && str_contains($optInitial->body, 'name="tnx_qsl[102]" value="1" checked'),
    'Übersicht zeigt bestehende Standard-Häkchen für PSE QSL und TNX QSL'
);

$optSavedResp = $optApp->handle('POST', '/kartenfelder', [], [
    'station_id' => '1',
    'card_present' => ['101' => '1', '102' => '1'],
    'pse_qsl' => ['101' => '1'],
    'tnx_qsl' => ['101' => '1'],
    'comment' => ['101' => 'Vielen Dank für das QSO, 73!', '102' => 'Mni tnx'],
]);
check($optSavedResp->status === 303 && str_contains($optSavedResp->headers['Location'] ?? '', 'Kartenfelder'), 'Kartenfelder lassen sich über /kartenfelder speichern');

$optAjaxResp = $optApp->handle('POST', '/kartenfelder', [], [
    'station_id' => '1',
    'ajax' => '1',
    'card_present' => ['102' => '1'],
    'tnx_qsl' => ['102' => '1'],
    'comment' => ['102' => 'Mni tnx, 73!'],
]);
check(
    $optAjaxResp->status === 200
    && str_starts_with($optAjaxResp->headers['Content-Type'] ?? '', 'application/json')
    && str_contains($optAjaxResp->body, '"ok":true'),
    'Kartenfelder-AJAX-Speicherung liefert JSON'
);

$optReloadedApp = new Application(
    $optConfig,
    $optFake,
    new SmtpMailer($optConfig, static function (array $message) use (&$optSent): void {
        $optSent[] = $message;
    }),
    static fn(string $call): string => strtolower($call) . '@example.org',
);
$optReloadedPage = $optReloadedApp->handle('GET', '/');
check(
    str_contains($optReloadedPage->body, 'name="pse_qsl[101]" value="1">')
    && str_contains($optReloadedPage->body, 'name="tnx_qsl[101]" value="1" checked')
    && str_contains($optReloadedPage->body, 'name="comment[101]" value="Vielen Dank für das QSO, 73!"')
    && str_contains($optReloadedPage->body, 'name="pse_qsl[102]" value="1">')
    && str_contains($optReloadedPage->body, 'name="tnx_qsl[102]" value="1" checked')
    && str_contains($optReloadedPage->body, 'name="comment[102]" value="Mni tnx, 73!"'),
    'Gespeicherte Häkchen und Kommentare bleiben beim erneuten Laden erhalten'
);

$optPreviewResp = $optReloadedApp->handle('GET', '/vorschau/101/karte', ['station_id' => '1']);
check(
    $optPreviewResp->status === 200
    && ($optPreviewResp->headers['Cache-Control'] ?? '') === 'no-store'
    && boxChangedPixels($designA6, $optPreviewResp->body, [48, 948, 73, 972]) === 0
    && boxChangedPixels($designA6, $optPreviewResp->body, [205, 948, 230, 972]) > 10
    && boxChangedPixels($designA6, $optPreviewResp->body, [364, 947, 821, 977]) > 10,
    'Vorschaukarte rendert gespeicherte Häkchen und Kommentar'
);

$optSendResp = $optReloadedApp->handle('POST', '/senden', [], withDesign([
    'station_id' => '1',
    'qso_id' => ['101'],
    'card_present' => ['101' => '1'],
    'tnx_qsl' => ['101' => '1'],
    'comment' => ['101' => 'Direkt beim Versand geändert'],
]));
check($optSendResp->status === 303 && count($optSent) === 1, 'Versand mit geänderten Kartenfeldern sendet E-Mail');
check(
    count($optFake->patches) === 2
    && $optFake->patches[0][0] === 101
    && ($optFake->patches[0][1]['qsl_sent'] ?? '') === 'Y'
    && ($optFake->patches[0][1]['qsl_sent_via'] ?? '') === 'E'
    && !empty($optFake->patches[0][1]['qslsdate'])
    && ($optFake->patches[1][0] ?? 0) === 101
    && ($optFake->patches[1][1]['qsl_rcvd'] ?? '') === 'Y'
    && ($optFake->patches[1][1]['qsl_rcvd_via'] ?? '') === 'E'
    && !empty($optFake->patches[1][1]['qslrdate']),
    'Versand mit gesetztem TNX QSL patcht Wavelog als versendet und als empfangen'
);
$optAttachment = (string) ($optSent[0]['attachment'] ?? '');
checkA6Png($optAttachment, true, 'E-Mail-Anhang mit geänderten Kartenfeldern');
check(
    boxChangedPixels($designA6, $optAttachment, [48, 948, 73, 972]) === 0
    && boxChangedPixels($designA6, $optAttachment, [205, 948, 230, 972]) > 10
    && boxChangedPixels($designA6, $optAttachment, [364, 947, 821, 977]) > 10,
    'E-Mail-Anhang zeigt gesetztes TNX-Häkchen, abgewähltes PSE-Häkchen und Kommentar'
);
$optStored = $optReloadedApp->store->cardOptions(101);
check(
    $optStored !== null
    && $optStored['pse_qsl'] === false
    && $optStored['tnx_qsl'] === true
    && $optStored['comment'] === 'Direkt beim Versand geändert',
    'Beim Versand übergebene Kartenfelder bleiben lokal gespeichert'
);
$optSentRow = $optReloadedApp->store->latestByQso(101);
$optConfirmCard = $optReloadedApp->handle('GET', '/bestaetigen/' . (string) ($optSentRow['token'] ?? '') . '/karte');
$optConfirmPage = $optReloadedApp->handle('GET', '/bestaetigen/' . (string) ($optSentRow['token'] ?? ''));
$optOverviewAfterTnx = $optReloadedApp->handle('GET', '/', ['station_id' => '1']);
check(
    !str_contains((string) ($optSent[0]['text'] ?? ''), '/bestaetigen/')
    && !str_contains(strtolower((string) ($optSent[0]['text'] ?? '')), 'upload')
    && !str_contains(strtolower((string) ($optSent[0]['html'] ?? '')), 'upload')
    && $optConfirmCard->status === 200 && $optConfirmCard->body === $optAttachment
    && !empty($optSentRow['confirmed_at'])
    && ($optSentRow['status'] ?? '') === Store::STATUS_CONFIRMED
    && !empty($optSentRow['tnx_qsl'])
    && ($optFake->qsos[101]['qsl_rcvd'] ?? '') === 'Y',
    'TNX-Versand enthält keinen Bestätigungslink und schließt das QSO lokal und in Wavelog ab'
);
check(
    $optConfirmPage->status === 200
    && str_contains($optConfirmPage->body, 'Der Austausch ist abgeschlossen.')
    && !str_contains($optConfirmPage->body, 'Empfang bestätigen')
    && !str_contains($optConfirmPage->body, 'id="confirm-form"')
    && !str_contains($optConfirmPage->body, 'Eigene QSL-Karte'),
    'TNX-Bestätigungsseite zeigt die Karte ohne Bestätigung und ohne Upload'
);
check(
    str_contains($optOverviewAfterTnx->body, 'DL1PSE')
    && str_contains($optOverviewAfterTnx->body, 'bestätigt')
    && !preg_match('/DL1PSE[\s\S]{0,2500}noch kein Upload/', $optOverviewAfterTnx->body),
    'Übersicht zeigt das TNX-QSO nach dem Versand als bestätigt und ohne erwarteten Upload'
);
$optLaterUpload = $optReloadedApp->handle('POST', '/bestaetigen/' . (string) ($optSentRow['token'] ?? ''), [], [], [
    'card' => uploadFile(pngBytes(), 'spaeter.png'),
]);
$optAfterLater = $optReloadedApp->store->latestByQso(101);
$optConfirmPatches = array_values(array_filter($optFake->patches, static fn(array $patch): bool => isset($patch[1]['qsl_rcvd'])));
check(
    $optLaterUpload->status === 200
    && !empty($optAfterLater['confirmed_at'])
    && ($optAfterLater['status'] ?? '') === Store::STATUS_CONFIRMED
    && !empty($optAfterLater['uploaded_at'])
    && count($optConfirmPatches) === 1
    && !str_contains($optLaterUpload->body, 'id="confirm-form"'),
    'Späterer Upload zu einem TNX-QSO öffnet den Abschluss nicht und verlangt keine zweite Bestätigung'
);

check(
    Selection::normalizeConfirmationType('LoTW') === 'lotw'
    && Selection::normalizeConfirmationType('eQSL') === 'eqsl'
    && Selection::normalizeConfirmationType('Clublog') === 'clublog'
    && Selection::normalizeConfirmationType('QRZ.com') === 'qrz'
    && Selection::normalizeConfirmationType('QSL Card') === null,
    'Elektronische Bestätigungstypen erkennen LoTW, eQSL, Clublog und QRZ.com, aber keine Papier-QSL'
);
$filteredSelection = Selection::excludeElectronicallyConfirmed(
    [
        ['id' => 1, 'call' => 'DL1OPEN', 'qsl_rcvd' => 'N'],
        ['id' => 2, 'call' => 'DL2LOTW', 'qsl_rcvd' => 'N'],
        ['id' => 3, 'call' => 'DL3EQSL', 'eqsl_qsl_rcvd' => 'Y'],
        ['id' => 4, 'call' => 'DL4CLUB', 'clublog_qso_download_status' => 'Y'],
        ['id' => 5, 'call' => 'DL5QRZ', 'qrzcom_qso_download_status' => 'Y'],
        ['id' => 6, 'call' => 'DL6PAPER', 'qsl_rcvd' => 'Y'],
    ],
    [2 => ['lotw']],
);
check(
    array_column($filteredSelection, 'id') === [1, 6],
    'Selection blendet LoTW, eQSL, Club Log und QRZ aus und behält offene sowie Papier-QSL'
);

final class ConfirmationHttp implements HttpClient
{
    /** @var list<string> */
    public array $urls = [];

    public function __construct(private bool $forbidConfirmation = false)
    {
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        $this->urls[] = $url;
        if (str_contains($url, '/confirmation')) {
            if ($this->forbidConfirmation) {
                return new HttpResponse(403, '{"error":{"code":"insufficient_scope","message":"Missing confirmation:read"}}');
            }
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $page = (string) ($query['page'] ?? '');
            if ($page === '1') {
                return new HttpResponse(200, json_encode([
                    'data' => [
                        ['qso_id' => 201, 'type' => 'LoTW'],
                        ['qso_id' => 202, 'type' => 'eQSL'],
                        ['qso_id' => 206, 'type' => 'QSL Card'],
                    ],
                    'meta' => ['has_more' => true],
                ], JSON_THROW_ON_ERROR));
            }
            if ($page === '2') {
                return new HttpResponse(200, json_encode([
                    'data' => [
                        ['qso_id' => 203, 'type' => 'Clublog'],
                        ['qso_id' => 204, 'type' => 'QRZ.com'],
                    ],
                    'meta' => ['has_more' => false],
                ], JSON_THROW_ON_ERROR));
            }
            return new HttpResponse(400, '{"error":{"code":"invalid_page","message":"Unexpected page"}}');
        }
        if (str_contains($url, '/qso') && str_contains($url, 'qsl_filter=')) {
            return new HttpResponse(200, json_encode([
                'data' => [
                    ['id' => 201, 'call' => 'DL2LOTW'],
                    ['id' => 204, 'call' => 'DL5QRZ'],
                ],
                'meta' => ['has_more' => false],
            ], JSON_THROW_ON_ERROR));
        }
        return new HttpResponse(200, '{"data":[]}');
    }
}

$confHttp = new ConfirmationHttp(false);
$confClient = new WavelogClient('https://wavelog.test', 'wl2_test', $confHttp);
$confMap = $confClient->listElectronicConfirmations(1, Selection::ELECTRONIC_CONFIRMATION_TYPES, '2026-06-01', '2026-06-05');
$confPages = array_map(static function (string $url): string {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    return (string) ($query['page'] ?? '');
}, $confHttp->urls);
check(
    $confPages === ['1', '2']
    && !$confClient->confirmationListTruncated()
    && ($confMap[201] ?? []) === ['lotw']
    && ($confMap[202] ?? []) === ['eqsl']
    && ($confMap[203] ?? []) === ['clublog']
    && ($confMap[204] ?? []) === ['qrz']
    && !isset($confMap[206])
    && str_contains($confHttp->urls[0] ?? '', '/confirmation?')
    && str_contains($confHttp->urls[0] ?? '', 'type=lotw%2Ceqsl%2Cclublog%2Cqrz')
    && str_contains($confHttp->urls[0] ?? '', 'qso_since=2026-06-01')
    && str_contains($confHttp->urls[0] ?? '', 'qso_until=2026-06-05'),
    'WavelogClient liest elektronische Bestätigungen über /api/v2/confirmation'
);

$fallbackHttp = new ConfirmationHttp(true);
$fallbackClient = new WavelogClient('https://wavelog.test', 'wl2_test', $fallbackHttp);
$fallbackMap = $fallbackClient->listElectronicConfirmations(1, Selection::ELECTRONIC_CONFIRMATION_TYPES, '2026-06-01', '2026-06-05');
check(
    isset($fallbackMap[201], $fallbackMap[204])
    && str_contains($fallbackHttp->urls[1] ?? '', '/qso?')
    && str_contains($fallbackHttp->urls[1] ?? '', 'qsl_filter=lotw%2Ceqsl%2Cclublog%2Cqrz'),
    'WavelogClient fällt bei 403 auf /api/v2/qso?qsl_filter=lotw,eqsl,clublog,qrz zurück'
);

$filterDataDir = tempDir();
$filterConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'http://testserver',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $filterDataDir,
    defaultDesign: testCardPath(),
);
$makeFilterQso = static function (int $id, string $call, string $qslRcvd = 'N'): array {
    $qso = sampleQso();
    $qso['id'] = $id;
    $qso['call'] = $call;
    $qso['qsl_rcvd'] = $qslRcvd;
    $qso['email'] = strtolower($call) . '@example.org';
    return $qso;
};
$filterQsos = [
    $makeFilterQso(201, 'DL1OPEN'),
    $makeFilterQso(202, 'DL2LOTW'),
    $makeFilterQso(203, 'DL3EQSL'),
    $makeFilterQso(204, 'DL4CLUB'),
    $makeFilterQso(205, 'DL5QRZ'),
    $makeFilterQso(206, 'DL6PAPER', 'Y'),
];
$filterFake = new FakeWavelog(
    qsos: $filterQsos,
    confirmations: [
        202 => ['LoTW'],
        203 => ['eQSL'],
        204 => ['Clublog'],
        205 => ['QRZ.com'],
        206 => ['QSL Card'],
    ],
);
$filterApp = new Application(
    $filterConfig,
    $filterFake,
    new SmtpMailer($filterConfig, static function (array $message): void {
    }),
);
$filterOffPage = $filterApp->handle('GET', '/');
check(
    str_contains($filterOffPage->body, 'DL1OPEN')
    && str_contains($filterOffPage->body, 'DL6PAPER')
    && !str_contains($filterOffPage->body, 'DL2LOTW')
    && !str_contains($filterOffPage->body, 'DL3EQSL')
    && !str_contains($filterOffPage->body, 'DL4CLUB')
    && !str_contains($filterOffPage->body, 'DL5QRZ')
    && str_contains($filterOffPage->body, 'name="hide_electronic" value="1" checked')
    && str_contains($filterOffPage->body, '4 elektronisch bestätigt')
    && !str_contains($filterOffPage->body, '4 elektronisch bestätigt ausgeblendet')
    && $filterFake->confirmationCalls > 0,
    'Ohne gespeicherte Wahl blendet die Übersicht elektronisch bestätigte QSOs standardmäßig aus'
);

$filterApp->store->saveCardOptions(202, true, true, 'Bleibt gespeichert');
$filterOnPage = $filterApp->handle('GET', '/', ['station_id' => '1', 'filter_submitted' => '1', 'hide_electronic' => '1']);
check(
    str_contains($filterOnPage->body, 'DL1OPEN')
    && str_contains($filterOnPage->body, 'DL6PAPER')
    && !str_contains($filterOnPage->body, 'DL2LOTW')
    && !str_contains($filterOnPage->body, 'DL3EQSL')
    && !str_contains($filterOnPage->body, 'DL4CLUB')
    && !str_contains($filterOnPage->body, 'DL5QRZ')
    && str_contains($filterOnPage->body, 'name="hide_electronic" value="1" checked')
    && str_contains($filterOnPage->body, '4 elektronisch bestätigt')
    && !str_contains($filterOnPage->body, '4 elektronisch bestätigt ausgeblendet')
    && $filterFake->patches === []
    && count($filterFake->qsos) === 6,
    'Filter blendet LoTW, eQSL, Club Log und QRZ aus ohne QSOs zu löschen oder Status zu ändern'
);

$filterSaveFields = $filterApp->handle('POST', '/kartenfelder', [], [
    'station_id' => '1',
    'card_present' => ['201' => '1'],
    'pse_qsl' => ['201' => '1'],
    'tnx_qsl' => ['201' => '1'],
    'comment' => ['201' => 'Trotz Filter gespeichert'],
]);
check($filterSaveFields->status === 303, 'Kartenfelder lassen sich bei aktivem Filter speichern');

$filterReloadedApp = new Application(
    $filterConfig,
    $filterFake,
    new SmtpMailer($filterConfig, static function (array $message): void {
    }),
);
$filterReloadedPage = $filterReloadedApp->handle('GET', '/');
check(
    str_contains($filterReloadedPage->body, 'name="hide_electronic" value="1" checked')
    && str_contains($filterReloadedPage->body, 'DL1OPEN')
    && !str_contains($filterReloadedPage->body, 'DL2LOTW')
    && str_contains($filterReloadedPage->body, 'name="pse_qsl[201]" value="1">')
    && str_contains($filterReloadedPage->body, 'name="tnx_qsl[201]" value="1" checked')
    && str_contains($filterReloadedPage->body, 'name="comment[201]" value="Trotz Filter gespeichert"'),
    'Filtereinstellung sowie PSE/TNX-Häkchen und Kommentar bleiben beim Neuladen erhalten'
);

$filterDisablePage = $filterReloadedApp->handle('GET', '/', ['station_id' => '1', 'filter_submitted' => '1']);
check(
    str_contains($filterDisablePage->body, 'DL2LOTW')
    && str_contains($filterDisablePage->body, 'name="comment[202]" value="Bleibt gespeichert"')
    && str_contains($filterDisablePage->body, 'name="hide_electronic" value="1" onchange='),
    'Abschalten des Filters blendet alle QSOs mitsamt gespeicherter Kartenfelder wieder ein'
);

$filterSavedOffApp = new Application(
    $filterConfig,
    $filterFake,
    new SmtpMailer($filterConfig, static function (array $message): void {
    }),
);
$filterSavedOffPage = $filterSavedOffApp->handle('GET', '/');
check(
    str_contains($filterSavedOffPage->body, 'DL2LOTW')
    && str_contains($filterSavedOffPage->body, 'DL5QRZ')
    && str_contains($filterSavedOffPage->body, 'name="hide_electronic" value="1" onchange=')
    && !str_contains($filterSavedOffPage->body, 'name="hide_electronic" value="1" checked'),
    'Eine schon gespeicherte Abschaltung des Elektronikfilters bleibt beim Neuladen erhalten'
);

$allConfirmedFake = new FakeWavelog(
    qsos: [$makeFilterQso(301, 'DL9ONLY')],
    confirmations: [301 => ['LoTW']],
);
$allConfirmedApp = new Application(
    new Config(
        wavelogUrl: 'https://wavelog.test',
        wavelogToken: 'wl2_test',
        publicBaseUrl: 'http://testserver',
        smtpHost: 'smtp.test',
        smtpFrom: 'qsl@example.org',
        dataDir: tempDir(),
        defaultDesign: testCardPath(),
    ),
    $allConfirmedFake,
    new SmtpMailer($filterConfig, static function (array $message): void {
    }),
);
$allHiddenPage = $allConfirmedApp->handle('GET', '/', ['station_id' => '1', 'filter_submitted' => '1', 'hide_electronic' => '1']);
check(
    str_contains($allHiddenPage->body, 'Alle offenen QSOs dieser Station sind durch den Filter ausgeblendet (1 bereits elektronisch bestätigt).'),
    'Hinweis erscheint wenn alle offenen QSOs durch den Filter ausgeblendet sind'
);

$searchDataDir = tempDir();
$searchConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'http://testserver',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $searchDataDir,
    defaultDesign: testCardPath(),
);
$searchQsos = [];
foreach ([
    [401, 'DL1AAA'],
    [402, 'DL1BBB'],
    [403, 'DL1CCC'],
    [404, 'OE2XYZ'],
    [405, 'DL9LOTW'],
] as [$searchId, $searchCall]) {
    $searchQsos[] = $makeFilterQso($searchId, $searchCall);
}
$searchFake = new FakeWavelog(
    qsos: $searchQsos,
    confirmations: [405 => ['LoTW']],
);
$searchApp = new Application(
    $searchConfig,
    $searchFake,
    new SmtpMailer($searchConfig, static function (array $message): void {
    }),
);
$searchHome = $searchApp->handle('GET', '/');
check(
    str_contains($searchHome->body, 'Elektronisch bestätigte QSOs ausblenden')
    && !str_contains($searchHome->body, 'Elektronisch bestätigte QSOs ausblenden (LoTW, eQSL, Club Log, QRZ)')
    && !str_contains($searchHome->body, 'Bereits elektronisch bestätigte QSOs ausblenden')
    && str_contains($searchHome->body, 'LoTW, eQSL, Club Log oder QRZ')
    && str_contains($searchHome->body, 'name="callsign"')
    && str_contains($searchHome->body, 'maxlength="8"')
    && str_contains($searchHome->body, 'class="auth-field-icon"')
    && str_contains($searchHome->body, 'aria-label="Rufzeichen"')
    && !preg_match('/class="filter-search">\s*Rufzeichen/', $searchHome->body)
    && preg_match('/name="hide_electronic"[^>]*>.*?elektronisch bestätigt.*?name="per_page".*?name="callsign"/s', $searchHome->body) === 1
    && str_contains($searchHome->body, '1 elektronisch bestätigt')
    && !str_contains($searchHome->body, '1 elektronisch bestätigt ausgeblendet')
    && str_contains($searchHome->body, 'DL1AAA')
    && !str_contains($searchHome->body, 'DL9LOTW'),
    'Übersicht kürzt den Elektronikfilter, zeigt die Zählung und setzt die Rufzeichensuche ans Zeilenende'
);
$searchEn = $searchApp->handle('GET', '/', ['lang' => 'en']);
check(
    str_contains($searchEn->body, 'Hide electronically confirmed QSOs')
    && !str_contains($searchEn->body, 'Hide electronically confirmed QSOs (LoTW, eQSL, Club Log, QRZ)')
    && !str_contains($searchEn->body, 'Hide QSOs already confirmed electronically')
    && str_contains($searchEn->body, 'LoTW, eQSL, Club Log, or QRZ')
    && str_contains($searchEn->body, 'aria-label="Callsign"')
    && str_contains($searchEn->body, '1 electronically confirmed')
    && !str_contains($searchEn->body, '1 electronically confirmed hidden'),
    'Englische Übersicht kürzt den Elektronikfilter und beschriftet die Rufzeichensuche'
);

$searchPartial = $searchApp->handle('GET', '/', ['station_id' => '1', 'callsign' => 'dl1']);
check(
    str_contains($searchPartial->body, 'DL1AAA')
    && str_contains($searchPartial->body, 'DL1BBB')
    && str_contains($searchPartial->body, 'DL1CCC')
    && !str_contains($searchPartial->body, 'OE2XYZ')
    && !str_contains($searchPartial->body, 'DL9LOTW')
    && str_contains($searchPartial->body, 'value="dl1"'),
    'Rufzeichensuche findet Teiltreffer ohne Beachtung der Großschreibung und behält den Elektronikfilter'
);

$searchMissing = $searchApp->handle('GET', '/', ['station_id' => '1', 'callsign' => 'XX9NONE']);
check(
    str_contains($searchMissing->body, 'Kein QSO passt zum Rufzeichen „XX9NONE“.')
    && !str_contains($searchMissing->body, 'DL1AAA')
    && !str_contains($searchMissing->body, 'OE2XYZ'),
    'Fehlendes Rufzeichen zeigt einen Hinweis und keine fremden QSOs'
);

$searchPaged = $searchApp->handle('GET', '/', ['station_id' => '1', 'callsign' => 'DL1', 'per_page' => '10', 'page' => '1']);
$searchPagedSmall = $searchApp->handle('GET', '/', ['station_id' => '1', 'per_page' => '10']);
check(
    str_contains($searchPaged->body, 'Zeile 1–3 von 3 (Seite 1 von 1)')
    && str_contains($searchPaged->body, 'value="DL1"')
    && str_contains($searchPagedSmall->body, 'DL1AAA')
    && !str_contains($searchPagedSmall->body, 'OE2XYZ')
    && str_contains($searchPagedSmall->body, '<option value="10" selected>10</option>'),
    'Rufzeichensuche bleibt mit der Seitenlänge erhalten und zählt nur Treffer'
);

$searchWithHiddenOff = $searchApp->handle('GET', '/', ['station_id' => '1', 'filter_submitted' => '1', 'callsign' => 'dl9']);
check(
    str_contains($searchWithHiddenOff->body, 'DL9LOTW')
    && !str_contains($searchWithHiddenOff->body, 'DL1AAA')
    && str_contains($searchWithHiddenOff->body, 'name="hide_electronic" value="1" onchange='),
    'Ohne Elektronikfilter findet die Suche auch elektronisch bestätigte Rufzeichen'
);

$searchReloadApp = new Application(
    $searchConfig,
    $searchFake,
    new SmtpMailer($searchConfig, static function (array $message): void {
    }),
);
$searchReload = $searchReloadApp->handle('GET', '/');
check(
    str_contains($searchReload->body, 'value="dl9"')
    && str_contains($searchReload->body, 'DL9LOTW')
    && !str_contains($searchReload->body, 'DL1AAA'),
    'Gespeicherte Rufzeichensuche bleibt beim Neuladen erhalten'
);

$searchCleared = $searchReloadApp->handle('GET', '/', ['station_id' => '1', 'callsign' => '']);
check(
    str_contains($searchCleared->body, 'DL1AAA')
    && str_contains($searchCleared->body, 'OE2XYZ')
    && str_contains($searchCleared->body, 'DL9LOTW')
    && str_contains($searchCleared->body, 'name="callsign" value=""'),
    'Leeres Suchfeld zeigt wieder alle QSOs der aktuellen Filter'
);

$searchLong = $searchReloadApp->handle('GET', '/', ['station_id' => '1', 'callsign' => 'DL1AAABCX']);
check(
    str_contains($searchLong->body, 'value="DL1AAABC"')
    && !str_contains($searchLong->body, 'value="DL1AAABCX"')
    && str_contains($searchLong->body, 'maxlength="8"'),
    'Rufzeichensuche nimmt höchstens 8 Zeichen und schneidet längere Eingaben ab'
);

$combinedNameQso = sampleQso();
$combinedNameQso['name'] = 'Max Mustermann';
$combinedFields = Mapping::cardFields($combinedNameQso, $station);
check(
    $combinedFields['first_name'] === ''
    && $combinedFields['last_name'] === ''
    && $combinedFields['full_name'] === 'Max Mustermann',
    'Zusammengesetzter Wavelog-Name (COL_NAME) wird nicht in Vor- und Nachname aufgeteilt'
);
$separateFields = Mapping::cardFields($combinedNameQso, $station, null, ['first_name' => 'Thomas', 'last_name' => 'Sachs']);
check(
    $separateFields['first_name'] === 'Thomas'
    && $separateFields['last_name'] === 'Sachs',
    'Getrennte Vor- und Nachnamen werden separat in den Kartenfeldern geführt'
);

final class LookupHttp implements HttpClient
{
    /** @var list<string> */
    public array $urls = [];

    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        $this->urls[] = $url;
        if (str_contains($url, 'callsign=DL1SEP')) {
            return new HttpResponse(200, json_encode([
                'data' => [
                    'callsign' => 'DL1SEP',
                    'name' => 'Thomas Sachs',
                    'callbook' => [
                        'source' => 'QRZ',
                        'fname' => 'Thomas',
                        'name_last' => 'Sachs',
                        'name' => 'Thomas Sachs',
                    ],
                ],
            ], JSON_THROW_ON_ERROR));
        }
        if (str_contains($url, 'callsign=DL2COMB')) {
            return new HttpResponse(200, json_encode([
                'data' => [
                    'callsign' => 'DL2COMB',
                    'name' => 'Erika Musterfrau',
                    'callbook' => [
                        'source' => 'HamQTH',
                        'name' => 'Erika Musterfrau',
                    ],
                ],
            ], JSON_THROW_ON_ERROR));
        }
        return new HttpResponse(403, '{"error":{"code":"insufficient_scope","message":"Missing lookup:read"}}');
    }
}

$lookupHttp = new LookupHttp();
$lookupClient = new WavelogClient('https://wavelog.test', 'wl2_test', $lookupHttp);
$sepLookup = $lookupClient->lookupCallsignNames('DL1SEP');
check(
    ($sepLookup['first_name'] ?? '') === 'Thomas'
    && ($sepLookup['last_name'] ?? '') === 'Sachs'
    && str_contains($lookupHttp->urls[0] ?? '', '/lookup?')
    && str_contains($lookupHttp->urls[0] ?? '', 'callsign=DL1SEP')
    && str_contains($lookupHttp->urls[0] ?? '', 'detail=full')
    && str_contains($lookupHttp->urls[0] ?? '', 'callbook=true'),
    'WavelogClient liest Vor- und Nachname aus lookup callbook.fname und callbook.name_last'
);
$combLookup = $lookupClient->lookupCallsignNames('DL2COMB');
check(
    $combLookup !== null && $combLookup['first_name'] === '' && $combLookup['last_name'] === '',
    'WavelogClient teilt einen gemeinsamen callbook.name nicht in Vor- und Nachname auf'
);
check($lookupClient->lookupCallsignNames('DL3NOPE') === null, 'WavelogClient behandelt fehlenden lookup:read-Scope fehlertolerant');

$qrzContactHttp = new ScriptedCallbookHttp(static function (string $url): string {
    if (str_contains($url, 'username=')) {
        return '<QRZDatabase><Session><Key>k123</Key></Session></QRZDatabase>';
    }
    return '<QRZDatabase><Meta><name>Ignorieren</name></Meta><Callsign><call>DL1SEP</call><fname>Thomas</fname><name>Sachs</name><email>thomas@example.org</email></Callsign></QRZDatabase>';
});
$qrzContactClient = new QslMail\QrzClient('user', 'secret', $qrzContactHttp);
$qrzContact = $qrzContactClient->lookupContact('DL1SEP');
check(
    ($qrzContact['first_name'] ?? '') === 'Thomas'
    && ($qrzContact['last_name'] ?? '') === 'Sachs'
    && ($qrzContact['email'] ?? '') === 'thomas@example.org',
    'QrzClient liest fname, name (Nachname) und email gezielt aus dem Callsign-Element'
);

$nameDataDir = tempDir();
$nameConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'http://testserver',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $nameDataDir,
    defaultDesign: testCardPath(),
);
$qsoSep = sampleQso();
$qsoSep['id'] = 401;
$qsoSep['call'] = 'DL1SEP';
$qsoSep['name'] = 'Thomas Sachs';
$qsoSep['email'] = 'dl1sep@example.org';
$qsoComb = sampleQso();
$qsoComb['id'] = 402;
$qsoComb['call'] = 'DL2COMB';
$qsoComb['name'] = 'Erika Musterfrau';
$qsoComb['email'] = 'dl2comb@example.org';
$nameSent = [];
$nameFake = new FakeWavelog(
    qsos: [$qsoSep, $qsoComb],
    callsignLookups: [
        'DL1SEP' => ['first_name' => 'Thomas', 'last_name' => 'Sachs'],
        'DL2COMB' => ['first_name' => '', 'last_name' => ''],
    ],
);
$nameApp = new Application(
    $nameConfig,
    $nameFake,
    new SmtpMailer($nameConfig, static function (array $message) use (&$nameSent): void {
        $nameSent[] = $message;
    }),
);
$namePage = $nameApp->handle('GET', '/');
check(
    !str_contains($namePage->body, '<th>Vorname</th>')
    && !str_contains($namePage->body, '<th>Nachname</th>')
    && str_contains($namePage->body, '<strong class="callsign">DL1SEP</strong>')
    && str_contains($namePage->body, '<strong class="callsign">DL2COMB</strong>')
    && str_contains($namePage->body, '<span class="first-name">Thomas</span>')
    && str_contains($namePage->body, '<span class="last-name">Sachs</span>')
    && str_contains($namePage->body, 'Erika Musterfrau')
    && !str_contains($namePage->body, '<span class="first-name">Erika</span>')
    && !str_contains($namePage->body, '<span class="last-name">Musterfrau</span>'),
    'Übersicht zeigt Rufzeichen fett und Namen immer darunter ohne gemeinsame Namen aufzuteilen'
);

$lookupsAfterFirstLoad = $nameFake->lookupCalls;
$nameReloaded = new Application(
    $nameConfig,
    $nameFake,
    new SmtpMailer($nameConfig, static function (array $message) use (&$nameSent): void {
        $nameSent[] = $message;
    }),
);
$nameReloaded->handle('GET', '/');
check($nameFake->lookupCalls === $lookupsAfterFirstLoad, 'Getrennte Vor- und Nachnamen bleiben lokal gespeichert ohne erneuten Lookup');

$namePreview = $nameReloaded->handle('GET', '/vorschau/401', ['station_id' => '1']);
check(
    $namePreview->status === 200
    && str_contains($namePreview->body, 'Vorname: Thomas')
    && str_contains($namePreview->body, 'Nachname: Sachs'),
    'Vorschauseite zeigt Vor- und Nachname getrennt'
);

$nameSend = $nameReloaded->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['401', '402']]));
check($nameSend->status === 303 && count($nameSent) === 2, 'Versand mit Vor- und Nachnamen sendet beide Mails');
check(
    ($nameSent[0]['first_name'] ?? '') === 'Thomas'
    && ($nameSent[0]['last_name'] ?? '') === 'Sachs'
    && str_contains((string) ($nameSent[0]['text'] ?? ''), 'Dear DL1SEP,'),
    'E-Mail übernimmt Vor- und Nachname und begrüßt mit dem Rufzeichen'
);
check(
    ($nameSent[1]['first_name'] ?? '') === ''
    && ($nameSent[1]['last_name'] ?? '') === ''
    && str_contains((string) ($nameSent[1]['text'] ?? ''), 'Dear DL2COMB,'),
    'E-Mail ohne getrennte Namensfelder bleibt bei der Rufzeichen-Anrede'
);
$sendRecordSep = $nameReloaded->store->latestByQso(401);
$sendRecordComb = $nameReloaded->store->latestByQso(402);
check(
    ($sendRecordSep['first_name'] ?? '') === 'Thomas'
    && ($sendRecordSep['last_name'] ?? '') === 'Sachs'
    && ($sendRecordComb['first_name'] ?? '') === ''
    && ($sendRecordComb['last_name'] ?? '') === '',
    'Versand-Speicher hält Vor- und Nachname in getrennten Spalten'
);

$tplVars = QslMail\MailTemplates::variablesFromFields([
    'to_radio' => 'DL1SEP',
    'first_name' => 'Thomas',
    'last_name' => 'Sachs',
    'full_name' => 'Thomas Sachs',
    'via' => 'DIRECT',
    'date_utc' => '2026-12-26',
    'time_utc' => '14:15',
    'band' => '40m',
    'band_mhz' => '7.074',
    'mode' => 'SSB',
    'rst' => '59',
    'pse_qsl' => true,
    'tnx_qsl' => false,
    'comment' => 'Danke <script>alert(1)</script>!',
    'station_callsign' => 'DO4XY',
    'station_city' => 'Kelkheim',
    'station_gridsquare' => 'JO40FD',
    'station_country' => 'Germany',
], 'http://testserver/bestaetigen/tok-123');
$tplRendered = QslMail\MailTemplates::render(
    [
        'subject' => 'QSL {{station}} <> {{rufzeichen}} ({{freq}} MHz {{mode}})',
        'body' => "Hallo {{vorname}} {{nachname}} ({{rufzeichen}}),\n"
            . "QSO am {{datum}} um {{zeit}} UTC auf {{band}} {{freq}} MHz in {{mode}}, RST {{rst}}, Via {{via}}.\n"
            . "Status: {{pse_tnx}} ({{pse_qsl}}/{{tnx_qsl}}) · {{kommentar}}\n"
            . "Von {{station}} aus {{station_ort}} ({{station_locator}}, {{station_land}}).\n"
            . "{{qsl_karte}}\n"
            . "Link: {{bestaetigungslink}}\n",
    ],
    $tplVars,
    'qsl-DO4XY-DL1SEP.png',
);
check(
    $tplRendered['subject'] === 'QSL DO4XY <> DL1SEP (7.074 MHz SSB)'
    && str_contains($tplRendered['text'], 'Hallo Thomas Sachs (DL1SEP),')
    && str_contains($tplRendered['text'], '2026-12-26 um 14:15 UTC auf 40m 7.074 MHz in SSB, RST 59, Via DIRECT.')
    && ($tplVars['{{band}}'] ?? '') === '40m'
    && ($tplVars['{{freq}}'] ?? '') === '7.074'
    && str_contains($tplRendered['text'], 'Status: PSE QSL (PSE QSL/)')
    && str_contains($tplRendered['text'], 'Von DO4XY aus Kelkheim (JO40FD, Germany).')
    && str_contains($tplRendered['text'], '[QSL-Karte im Anhang: qsl-DO4XY-DL1SEP.png]')
    && $tplRendered['uses_inline_card'] === true
    && str_contains((string) $tplRendered['html'], 'src="cid:qsl-card@qsl-mail"')
    && !str_contains((string) $tplRendered['html'], '<script>'),
    'MailTemplates ersetzt alle Wavelog-Variablen und bettet die QSL-Karte sicher per CID ein'
);

$freqMigrateDir = sys_get_temp_dir() . '/qsl-freq-migrate-' . bin2hex(random_bytes(4));
$freqMigrateStore = new QslMail\Store($freqMigrateDir);
$freqMigrateDb = new PDO('sqlite:' . $freqMigrateDir . '/qslmail.db');
$freqMigrateDb->exec("UPDATE mail_templates SET body = replace(replace(body, '{{freq}} MHz', '{{band}} MHz'), '{{freq}}', '{{band}}')");
$freqMigrateDb->exec("DELETE FROM settings WHERE account_id = 0 AND key = 'mail_freq_placeholder'");
$freqMigrateDb = null;
$freqMigrateAgain = new QslMail\Store($freqMigrateDir);
$freqMigrateBody = $freqMigrateAgain->adminMailTemplate('pse')['body'];
check(
    str_contains($freqMigrateBody, '{{freq}} MHz')
    && !str_contains($freqMigrateBody, '{{band}} MHz')
    && (QslMail\MailTemplates::variablesFromFields(['band' => '20m', 'band_mhz' => '14.2 MHz'], '')['{{freq}}'] ?? '') === '14.2'
    && (QslMail\MailTemplates::variablesFromFields(['band' => '20m', 'band_mhz' => '14.2'], '')['{{band}}'] ?? '') === '20m',
    'Gespeicherte Vorlagen mit {{band}} MHz behalten die Frequenz über {{freq}}, Band bleibt das Band'
);

$mimeTestMailer = new SmtpMailer($nameConfig);
$mimeWithInline = $mimeTestMailer->mime(SmtpMailer::build(
    'qsl@example.org',
    'dl1sep@example.org',
    'DO4XY',
    'DL1SEP',
    'http://testserver/bestaetigen/tok-123',
    'PNGDATA',
    'Thomas',
    'Sachs',
    ['id' => 2, 'name' => 'Mit Karte', 'subject' => 'QSL Grüße {{rufzeichen}}', 'body' => "Hallo {{vorname}},\n{{qsl_karte}}\n{{bestaetigungslink}}"],
    ['to_radio' => 'DL1SEP', 'station_callsign' => 'DO4XY', 'first_name' => 'Thomas', 'last_name' => 'Sachs'],
    'qsl-DO4XY-DL1SEP.png',
));
check(
    str_contains($mimeWithInline, 'multipart/alternative')
    && str_contains($mimeWithInline, 'multipart/related')
    && str_contains($mimeWithInline, 'Content-ID: <qsl-card@qsl-mail>')
    && str_contains($mimeWithInline, 'Content-Disposition: inline; filename="qsl-DO4XY-DL1SEP.png"')
    && str_contains($mimeWithInline, 'Content-Disposition: attachment; filename="qsl-DO4XY-DL1SEP.png"')
    && str_contains($mimeWithInline, 'Subject: =?UTF-8?B?'),
    'SmtpMailer erzeugt MIME mit eingebetteter QSL-Karte, Anhang und UTF-8-Betreff'
);

$tplDataDir = tempDir();
$tplConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'http://testserver',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $tplDataDir,
    defaultDesign: testCardPath(),
);
$tplQso = sampleQso();
$tplQso['id'] = 501;
$tplQso['call'] = 'DL1SEP';
$tplQso['email'] = 'dl1sep@example.org';
$tplSent = [];
$tplFake = new FakeWavelog(
    qsos: [$tplQso],
    callsignLookups: ['DL1SEP' => ['first_name' => 'Thomas', 'last_name' => 'Sachs']],
);
$tplApp = new Application(
    $tplConfig,
    $tplFake,
    new SmtpMailer($tplConfig, static function (array $message) use (&$tplSent): void {
        $tplSent[] = $message;
    }),
);
$adminTemplates = $tplApp->store->listAdminMailTemplates();
check(
    count($adminTemplates) === 2
    && $adminTemplates[0]['kind'] === 'pse'
    && $adminTemplates[1]['kind'] === 'tnx'
    && $tplApp->store->listMailTemplates() === [],
    'Admin-Vorgaben für PSE QSL und TNX QSL werden angelegt, ohne eine Kontovorlage zu erzeugen'
);
check($tplApp->store->adminMailTemplate('pse')['name'] === 'Standard (EN)', 'PSE-Vorgabe kommt aus der ersetzten mailtexte.json');

$editorPage = $tplApp->handle('GET', '/vorlagen', ['station_id' => '1']);
check(
    $editorPage->status === 200
    && str_contains($editorPage->body, 'E-Mail-Vorlagen')
    && str_contains($editorPage->body, '{{first_name}}')
    && str_contains($editorPage->body, '{{freq}}')
    && str_contains($editorPage->body, 'Frequenz')
    && str_contains($editorPage->body, '7.074 MHz')
    && str_contains($editorPage->body, '{{qsl_card}}')
    && str_contains($editorPage->body, '{{comment}}')
    && str_contains($editorPage->body, '{{logo}}')
    && str_contains($editorPage->body, 'contenteditable="true"')
    && str_contains($editorPage->body, '/vorlagen/export')
    && !str_contains($editorPage->body, 'data-token="{{anrede}}"')
    && !str_contains($editorPage->body, 'data-token="{{rufzeichen}}"'),
    'Vorlagen-Editor-Seite zeigt englische Variablen, HTML-Editor, Logo und Export'
);

$createTplResp = $tplApp->handle('POST', '/vorlagen/speichern', [], [
    'station_id' => '1',
    'name' => 'Persönlich mit Karte',
    'subject' => 'Danke {{vorname}} · QSL {{station}} <> {{rufzeichen}}',
    'body' => "Lieber {{vorname}} {{nachname}},\n"
        . "danke für das {{mode}}-QSO auf {{freq}} MHz (RST {{rst}}, {{pse_tnx}})!\n"
        . "{{kommentar}}\n{{qsl_karte}}\n{{bestaetigungslink}}\n",
    'kind' => 'pse',
    'is_default' => '1',
]);
check($createTplResp->status === 303, 'Neue alternative E-Mail-Vorlage wird gespeichert');
$allTemplates = $tplApp->store->listMailTemplates();
check(count($allTemplates) === 1, 'Eigene PSE-Vorlage ist zusätzlich zur Admin-Vorgabe gespeichert');
$customTpl = null;
foreach ($allTemplates as $item) {
    if ($item['name'] === 'Persönlich mit Karte') {
        $customTpl = $item;
    }
}
check($customTpl !== null, 'Neu angelegte Vorlage ist im Speicher auffindbar');

$overviewWithTemplates = $tplApp->handle('GET', '/', ['station_id' => '1']);
check(
    str_contains($overviewWithTemplates->body, 'PSE QSL: Persönlich mit Karte')
    && str_contains($overviewWithTemplates->body, 'TNX QSL:')
    && str_contains($overviewWithTemplates->body, '<strong class="callsign">DL1SEP</strong>'),
    'Übersicht nennt die PSE- und TNX-Vorlage vor dem Versandlauf bei unveränderter Tabelle'
);

$tplApp->handle('POST', '/kartenfelder', [], [
    'station_id' => '1',
    'card_present' => ['501' => '1'],
    'pse_qsl' => ['501' => '1'],
    'comment' => ['501' => 'vy 73 aus dem Taunus'],
]);
$sendWithCustom = $tplApp->handle('POST', '/senden', [], withDesign([
    'station_id' => '1',
    'pse_qsl' => ['501' => '1'],
    'qso_id' => ['501'],
]));
check($sendWithCustom->status === 303 && count($tplSent) === 1, 'Versand mit ausgewählter alternativer Vorlage klappt');
check(
    ($tplSent[0]['subject'] ?? '') === 'Danke Thomas · QSL DO4XY <> DL1SEP'
    && str_contains((string) ($tplSent[0]['text'] ?? ''), 'Lieber Thomas Sachs,')
    && str_contains((string) ($tplSent[0]['text'] ?? ''), 'vy 73 aus dem Taunus')
    && str_starts_with((string) ($tplSent[0]['attachment_name'] ?? ''), 'qsl-DO4XY-DL1SEP-')
    && str_contains((string) ($tplSent[0]['text'] ?? ''), '[QSL-Karte im Anhang: ' . ($tplSent[0]['attachment_name'] ?? '') . ']')
    && str_contains((string) ($tplSent[0]['html'] ?? ''), 'cid:qsl-card@qsl-mail')
    && (int) ($tplApp->store->latestByQso(501)['template_id'] ?? 0) === (int) $customTpl['id'],
    'Versand ersetzt Variablen aus der gewählten Vorlage, bettet Karte ein und speichert template_id'
);

$editTplResp = $tplApp->handle('POST', '/vorlagen/speichern', [], [
    'station_id' => '1',
    'id' => (string) $customTpl['id'],
    'name' => 'Persönlich bearbeitet',
    'subject' => 'QSL {{station}} <> {{rufzeichen}}',
    'body' => "Hallo {{anrede}},\n{{bestaetigungslink}}\n",
    'kind' => 'pse',
    'is_default' => '1',
]);
check($editTplResp->status === 303 && $tplApp->store->sendMailTemplate('pse')['name'] === 'Persönlich bearbeitet', 'Eigene PSE-Vorlage lässt sich bearbeiten und für den Versand setzen');

$delTplResp = $tplApp->handle('POST', '/vorlagen/loeschen', [], [
    'station_id' => '1',
    'id' => (string) $customTpl['id'],
]);
check(
    $delTplResp->status === 303
    && $tplApp->store->listMailTemplates() === []
    && $tplApp->store->sendMailTemplate('pse')['name'] === 'Standard (EN)',
    'Löschen der eigenen PSE-Vorlage lässt wieder die Admin-Vorgabe gelten'
);

check(
    Config::resolvePublicBaseUrl('http://85.214.235.16:8080') === 'https://do4xy.de/qsl-mail'
    && Config::resolvePublicBaseUrl('https://85.214.235.16/qsl-mail') === 'https://do4xy.de/qsl-mail'
    && Config::resolvePublicBaseUrl('https://[2001:db8::1]/qsl-mail') === 'https://do4xy.de/qsl-mail'
    && Config::resolvePublicBaseUrl('http://do4xy.de/qsl-mail') === 'https://do4xy.de/qsl-mail'
    && Config::resolvePublicBaseUrl('https://do4xy.de:8080/qsl-mail') === 'https://do4xy.de/qsl-mail'
    && Config::resolvePublicBaseUrl('http://127.0.0.1:8080') === 'https://do4xy.de/qsl-mail'
    && Config::resolvePublicBaseUrl('https://localhost/qsl-mail') === 'https://do4xy.de/qsl-mail'
    && Config::resolvePublicBaseUrl('https://do4xy.de/qsl-mail/') === 'https://do4xy.de/qsl-mail'
    && Config::resolvePublicBaseUrl('https://qsl.example.org/app/') === 'https://qsl.example.org/app',
    'Config::resolvePublicBaseUrl erzwingt HTTPS-Domainnamen ohne IP-Adresse und ohne Port 8080'
);

$badBaseDir = tempDir();
$badBaseConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'http://85.214.235.16:8080',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $badBaseDir,
    defaultDesign: testCardPath(),
);
$badBaseSent = [];
$badBaseApp = new Application(
    $badBaseConfig,
    new FakeWavelog(qsos: [$tplQso]),
    new SmtpMailer($badBaseConfig, static function (array $message) use (&$badBaseSent): void {
        $badBaseSent[] = $message;
    }),
);
$badBasePreview = $badBaseApp->handle('GET', '/vorlagen', ['station_id' => '1']);
check(
    str_contains($badBasePreview->body, 'https://do4xy.de/qsl-mail/bestaetigen/vorschau')
    && str_contains($badBasePreview->body, 'Bestätigungsseite ansehen')
    && !str_contains($badBasePreview->body, '85.214.235.16')
    && !str_contains($badBasePreview->body, ':8080'),
    'Vorlagen-Vorschau zeigt HTTPS-Domain-Vorschaulink statt IP oder Port 8080'
);
$badBaseApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['501']]));
check(
    count($badBaseSent) === 1
    && str_contains((string) ($badBaseSent[0]['text'] ?? ''), 'https://do4xy.de/qsl-mail/bestaetigen/')
    && !str_contains((string) ($badBaseSent[0]['text'] ?? ''), '85.214.235.16')
    && !str_contains((string) ($badBaseSent[0]['text'] ?? ''), ':8080'),
    'Echte Versand-Mails verwenden HTTPS-Domain-Bestätigungslink statt IP oder Port 8080'
);

$confirmPrevDir = tempDir();
$confirmPrevConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'https://do4xy.de/qsl-mail/',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $confirmPrevDir,
    defaultDesign: testCardPath(),
);
$confirmPrevFake = new FakeWavelog(qsos: [$tplQso]);
$confirmPrevApp = new Application($confirmPrevConfig, $confirmPrevFake);
$confirmPrevResp = $confirmPrevApp->handle('GET', '/bestaetigen/vorschau', ['station_id' => '1']);
check(
    $confirmPrevResp->status === 200
    && str_contains($confirmPrevResp->body, 'Karte für <strong class="callsign">DL1SEP</strong>')
    && str_contains($confirmPrevResp->body, '/bestaetigen/vorschau/karte')
    && str_contains($confirmPrevResp->body, 'Empfang bestätigen')
    && str_contains($confirmPrevResp->body, 'nur lesend')
    && !str_contains($confirmPrevResp->body, 'Dieser Bestätigungslink ist ungültig.'),
    'GET /bestaetigen/vorschau rendert Bestätigungsseite mit Beispieldaten vor der Token-Route'
);
$confirmPrevCard = $confirmPrevApp->handle('GET', '/bestaetigen/vorschau/karte', ['station_id' => '1']);
check(
    $confirmPrevCard->status === 200
    && ($confirmPrevCard->headers['Content-Type'] ?? '') === 'image/png'
    && str_starts_with($confirmPrevCard->body, "\x89PNG"),
    'GET /bestaetigen/vorschau/karte liefert die gerenderte Beispiel-QSL-Karte als PNG'
);
$tmpUploadFile = $confirmPrevDir . '/dummy-upload.png';
file_put_contents($tmpUploadFile, $confirmPrevCard->body);
$confirmPrevPost = $confirmPrevApp->handle('POST', '/bestaetigen/vorschau', ['station_id' => '1'], [], [
    'card' => [
        'name' => 'reply.png',
        'type' => 'image/png',
        'tmp_name' => $tmpUploadFile,
        'error' => UPLOAD_ERR_OK,
    ],
]);
check(
    $confirmPrevPost->status === 200
    && str_contains($confirmPrevPost->body, 'Es wurden keine Daten gespeichert')
    && $confirmPrevFake->patches === []
    && $confirmPrevApp->store->getByToken('vorschau') === null
    && glob($confirmPrevApp->store->uploadDir . '/*') === []
    && glob($confirmPrevApp->store->cardDir . '/*') === [],
    'POST /bestaetigen/vorschau speichert nichts, lädt nichts hoch und ruft kein Wavelog-patchQso auf'
);

$customHttpsConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'https://qsl.do4xy.de/karten/',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: tempDir(),
    defaultDesign: testCardPath(),
);
$customHttpsApp = new Application($customHttpsConfig, new FakeWavelog(qsos: [$tplQso]));
check(
    $customHttpsApp->confirmUrl('vorschau') === 'https://qsl.do4xy.de/karten/bestaetigen/vorschau',
    'Gültige konfigurierte HTTPS-Domain-Basis-URL wird für Bestätigungslinks übernommen'
);

check(
    count(QslMail\ConfirmI18n::LANGUAGES) === 11
    && QslMail\ConfirmI18n::resolve(null, 'ja-JP,ja;q=0.9,en;q=0.8') === 'ja'
    && QslMail\ConfirmI18n::resolve(null, 'ko-KR,zh-CN;q=0.9,en;q=0.5') === 'zh'
    && QslMail\ConfirmI18n::resolve(null, 'zh-Hans-CN,zh;q=0.9') === 'zh'
    && QslMail\ConfirmI18n::resolve(null, 'pt-BR;q=0.8,fr-FR;q=0.9') === 'fr'
    && QslMail\ConfirmI18n::resolve(null, 'pt-BR,pt;q=0.9') === 'pt'
    && QslMail\ConfirmI18n::resolve(null, 'uk-UA,uk;q=0.9,en;q=0.5') === 'uk'
    && QslMail\ConfirmI18n::resolve(null, 'tr-TR,tr;q=0.9,de;q=0.5') === 'tr'
    && QslMail\ConfirmI18n::resolve(null, 'ukr;q=0.9') === 'uk'
    && QslMail\ConfirmI18n::resolve(null, 'tur;q=0.9') === 'tr'
    && QslMail\ConfirmI18n::resolve(null, 'ru-RU;q=0,es-ES;q=0.7') === 'es'
    && QslMail\ConfirmI18n::resolve(null, 'sv-SE,fi;q=0.8') === 'de'
    && QslMail\ConfirmI18n::resolve('it', 'ja-JP,ja;q=0.9') === 'it'
    && QslMail\ConfirmI18n::resolve('tr-TR', 'uk-UA') === 'tr',
    'ConfirmI18n wählt Query-Sprache vor Accept-Language (inkl. uk/tr und Varianten) mit Fallback Deutsch'
);
$deKeys = array_keys(QslMail\ConfirmI18n::messages('de'));
$allLangsComplete = true;
foreach (QslMail\ConfirmI18n::LANGUAGES as $code => $meta) {
    if ($meta['dir'] !== 'ltr' || array_keys(QslMail\ConfirmI18n::messages($code)) !== $deKeys) {
        $allLangsComplete = false;
    }
}
check($allLangsComplete, 'Alle elf Bestätigungssprachen sind vollständig übersetzt und LTR');

$i18nInvalidRu = $confirmPrevApp->handle('GET', '/bestaetigen/unbekannt-token', [], [], [], 'ru-RU,ru;q=0.9,en;q=0.5');
check(
    str_contains($i18nInvalidRu->body, '<html lang="ru" dir="ltr">')
    && str_contains($i18nInvalidRu->body, 'Эта ссылка подтверждения недействительна.')
    && str_contains($i18nInvalidRu->body, '?lang=uk')
    && str_contains($i18nInvalidRu->body, '?lang=tr')
    && str_contains($i18nInvalidRu->body, '?lang=zh')
    && str_contains($i18nInvalidRu->body, '?lang=ja')
    && str_contains($i18nInvalidRu->body, 'navigator.languages')
    && ($i18nInvalidRu->headers['Vary'] ?? '') === 'Accept-Language',
    'Ungültiger Bestätigungslink nutzt Accept-Language, setzt Vary und aktiviert Browser-Sprachabgleich'
);

$i18nPrevUk = $confirmPrevApp->handle('GET', '/bestaetigen/vorschau', ['station_id' => '1'], [], [], 'uk-UA,uk;q=0.9,en;q=0.5');
check(
    str_contains($i18nPrevUk->body, '<html lang="uk" dir="ltr">')
    && str_contains($i18nPrevUk->body, 'Підтвердити отримання QSL')
    && str_contains($i18nPrevUk->body, 'Картка для <strong class="callsign">DL1SEP</strong>.')
    && str_contains($i18nPrevUk->body, 'navigator.languages'),
    'Bestätigungs-Vorschau erkennt Ukrainisch aus Accept-Language'
);

$i18nPrevTr = $confirmPrevApp->handle('GET', '/bestaetigen/vorschau', ['station_id' => '1', 'lang' => 'tr'], [], [], 'uk-UA,uk;q=0.9');
check(
    str_contains($i18nPrevTr->body, '<html lang="tr" dir="ltr">')
    && str_contains($i18nPrevTr->body, 'QSL alımını onayla')
    && str_contains($i18nPrevTr->body, '<strong class="callsign">DL1SEP</strong> için kart.')
    && !str_contains($i18nPrevTr->body, 'navigator.languages'),
    'Manuelle Wahl ?lang=tr hat Vorrang und wird nicht durch Browser-Erkennung überschrieben'
);

$i18nPrevJa = $confirmPrevApp->handle('GET', '/bestaetigen/vorschau', ['station_id' => '1', 'lang' => 'ja'], [], [], 'de-DE,de;q=0.9');
check(
    str_contains($i18nPrevJa->body, '<html lang="ja" dir="ltr">')
    && str_contains($i18nPrevJa->body, 'QSLカードの受領確認')
    && str_contains($i18nPrevJa->body, '受領を確認する')
    && str_contains($i18nPrevJa->body, 'name="lang" value="ja"'),
    'Bestätigungs-Vorschau respektiert lang-Query auf Japanisch'
);

$i18nPrevPostZh = $confirmPrevApp->handle('POST', '/bestaetigen/vorschau', ['station_id' => '1', 'lang' => 'zh'], ['lang' => 'zh'], [], 'en-US');
check(
    str_contains($i18nPrevPostZh->body, '<html lang="zh-Hans" dir="ltr">')
    && str_contains($i18nPrevPostZh->body, '预览模式：未保存任何数据')
    && $confirmPrevFake->patches === []
    && $confirmPrevApp->store->getByToken('vorschau') === null,
    'POST auf Bestätigungs-Vorschau behält vereinfachtes Chinesisch und speichert nichts'
);

$i18nSendDir = tempDir();
$i18nSendConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'https://do4xy.de/qsl-mail/',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $i18nSendDir,
    defaultDesign: testCardPath(),
);
$i18nSent = [];
$i18nSendApp = new Application(
    $i18nSendConfig,
    new FakeWavelog(qsos: [$tplQso]),
    new SmtpMailer($i18nSendConfig, static function (array $message) use (&$i18nSent): void {
        $i18nSent[] = $message;
    }),
);
$i18nSendApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['501']]));
preg_match('#/bestaetigen/([A-Za-z0-9_-]+)#', (string) ($i18nSent[0]['text'] ?? ''), $i18nTokMatch);
$i18nToken = $i18nTokMatch[1] ?? '';
$i18nRealGet = $i18nSendApp->handle('GET', '/bestaetigen/' . $i18nToken, ['lang' => 'zh'], [], [], 'en-US');
check(
    str_contains($i18nRealGet->body, '<html lang="zh-Hans" dir="ltr">')
    && str_contains($i18nRealGet->body, '确认收到 QSL 卡片')
    && str_contains($i18nRealGet->body, '发给 <strong class="callsign">DL1SEP</strong> 的卡片。')
    && str_contains($i18nRealGet->body, 'action="/bestaetigen/' . $i18nToken . '?lang=zh"'),
    'Echte Bestätigungsseite zeigt Mandarin und behält lang-Query im Formular'
);
$i18nRealPost = $i18nSendApp->handle('POST', '/bestaetigen/' . $i18nToken, ['lang' => 'ja'], ['lang' => 'ja'], [], 'de-DE');
check(
    str_contains($i18nRealPost->body, '<html lang="ja" dir="ltr">')
    && str_contains($i18nRealPost->body, '受領を確認しました。ありがとうございます。')
    && str_contains($i18nRealPost->body, '受領は確認済みです。')
    && str_contains($i18nRealPost->body, 'カードをアップロード'),
    'POST auf echter Bestätigungsseite bleibt in gewählter Sprache und zeigt bestätigten Zustand'
);

$failSendDir = tempDir();
$failSendConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'https://do4xy.de/qsl-mail/',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $failSendDir,
    defaultDesign: testCardPath(),
);
$failQso = sampleQso();
$failQso['id'] = 601;
$failQso['call'] = 'DL9FAIL';
$failQso['email'] = 'dl9fail@example.org';
$failFake = new FakeWavelog(qsos: [$failQso]);
$shouldFailMail = true;
$retrySent = [];
$failApp = new Application(
    $failSendConfig,
    $failFake,
    new SmtpMailer($failSendConfig, static function (array $message) use (&$shouldFailMail, &$retrySent): void {
        if ($shouldFailMail) {
            throw new \RuntimeException('SMTP 535 Authentication failed');
        }
        $retrySent[] = $message;
    }),
);

$failedSendResp = $failApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['601']]));
$failedRecord = $failApp->store->latestByQso(601);
check(
    $failedSendResp->status === 303
    && str_contains((string) ($failedSendResp->headers['Location'] ?? ''), 'error=')
    && $failFake->patches === []
    && ($failedRecord['status'] ?? '') === Store::STATUS_FAILED
    && ($failedRecord['error_message'] ?? '') === 'SMTP 535 Authentication failed',
    'Fehlgeschlagener Mailversand markiert sends-Datensatz als failed mit Fehlermeldung statt sent'
);

$failedOverview = $failApp->handle('GET', '/', ['station_id' => '1']);
check(
    str_contains($failedOverview->body, '<span class="missing">Fehler</span>')
    && str_contains($failedOverview->body, 'SMTP 535 Authentication failed')
    && !str_contains($failedOverview->body, 'noch kein Upload')
    && str_contains($failedOverview->body, 'value="601"'),
    'Übersicht zeigt Versandfehler statt Bestätigung offen und lässt erneuten Versand zu'
);

$failedConfirmPage = $failApp->handle('GET', '/bestaetigen/' . (string) ($failedRecord['token'] ?? ''));
check(
    str_contains($failedConfirmPage->body, 'Dieser Bestätigungslink ist ungültig.'),
    'Token eines fehlgeschlagenen Versands wird nicht als gültiger Bestätigungslink akzeptiert'
);

$shouldFailMail = false;
$retryResp = $failApp->handle('POST', '/senden', [], withDesign([
    'station_id' => '1',
    'qso_id' => ['601'],
    'card_present' => ['601' => '1'],
    'tnx_qsl' => ['601' => '1'],
]));
$sentRecord = $failApp->store->latestByQso(601);
check(
    $retryResp->status === 303
    && count($retrySent) === 1
    && count($failFake->patches) === 2
    && ($sentRecord['status'] ?? '') === Store::STATUS_CONFIRMED
    && ($sentRecord['error_message'] ?? '') === '',
    'Erneuter TNX-Versand eines fehlgeschlagenen QSOs schließt das QSO und patcht Wavelog'
);
check(
    ($failFake->qsos[601]['qsl_sent'] ?? '') === 'Y'
    && ($failFake->qsos[601]['qsl_rcvd'] ?? '') === 'Y',
    'Nach erfolgreichem TNX-Versand stehen qsl_sent und qsl_rcvd in Wavelog auf Y'
);
$sentOverview = $failApp->handle('GET', '/', ['station_id' => '1']);
check(
    str_contains($sentOverview->body, 'DL9FAIL')
    && str_contains($sentOverview->body, 'bestätigt')
    && !str_contains($sentOverview->body, 'noch kein Upload')
    && !str_contains($sentOverview->body, '<span class="missing">Fehler</span>'),
    'Nach erfolgreichem TNX-Versand bleibt das QSO sichtbar und zeigt die Bestätigung als abgeschlossen'
);
$failApp->handle('POST', '/bestaetigen/' . (string) ($sentRecord['token'] ?? ''));
check(
    ($failApp->store->latestByQso(601)['status'] ?? '') === Store::STATUS_CONFIRMED
    && count(array_filter($failFake->patches, static fn(array $patch): bool => isset($patch[1]['qsl_rcvd']))) === 1,
    'Eine spätere Bestätigung öffnet den TNX-Abschluss nicht und setzt den Empfang nicht erneut'
);

$paperFilterDir = tempDir();
$paperFilterConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'https://do4xy.de/qsl-mail/',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $paperFilterDir,
    defaultDesign: testCardPath(),
);
$makePaperQso = static function (int $id, string $call, string $qslSent): array {
    $qso = sampleQso();
    $qso['id'] = $id;
    $qso['call'] = $call;
    $qso['qsl_sent'] = $qslSent;
    $qso['email'] = strtolower($call) . '@example.org';
    return $qso;
};
$paperFake = new FakeWavelog(
    qsos: [
        $makePaperQso(701, 'DL1NEW', 'N'),
        $makePaperQso(702, 'DL2SENT', 'Y'),
        $makePaperQso(703, 'DL3IGN', 'I'),
    ],
);
$paperApp = new Application(
    $paperFilterConfig,
    $paperFake,
    new SmtpMailer($paperFilterConfig, static function (array $message): void {
    }),
);

$paperDefaultPage = $paperApp->handle('GET', '/');
check(
    str_contains($paperDefaultPage->body, 'DL1NEW')
    && str_contains($paperDefaultPage->body, 'DL2SENT')
    && str_contains($paperDefaultPage->body, 'DL3IGN')
    && str_contains($paperDefaultPage->body, 'name="hide_paper_sent" value="1" onchange=')
    && !str_contains($paperDefaultPage->body, 'name="hide_paper_sent" value="1" checked'),
    'Standardmäßig bleiben als gesendet oder ignoriert markierte Papier-QSLs in der Übersicht sichtbar'
);

$paperApp->store->setSetting('hide_electronic_confirmed', '1');
$paperExistingSettingsApp = new Application(
    $paperFilterConfig,
    $paperFake,
    new SmtpMailer($paperFilterConfig, static function (array $message): void {
    }),
);
$paperExistingSettingsPage = $paperExistingSettingsApp->handle('GET', '/');
check(
    str_contains($paperExistingSettingsPage->body, 'name="hide_electronic" value="1" checked')
    && !str_contains($paperExistingSettingsPage->body, 'name="hide_paper_sent" value="1" checked')
    && str_contains($paperExistingSettingsPage->body, 'DL2SENT')
    && str_contains($paperExistingSettingsPage->body, 'DL3IGN'),
    'Bestehende gespeicherte Filtereinstellung aktiviert das Ausblenden gesendeter Papier-QSLs nicht unbemerkt'
);

$paperFilterOn = $paperExistingSettingsApp->handle('GET', '/', ['station_id' => '1', 'filter_submitted' => '1', 'hide_paper_sent' => '1']);
check(
    str_contains($paperFilterOn->body, 'DL1NEW')
    && !str_contains($paperFilterOn->body, 'DL2SENT')
    && !str_contains($paperFilterOn->body, 'DL3IGN')
    && str_contains($paperFilterOn->body, 'name="hide_paper_sent" value="1" checked')
    && str_contains($paperFilterOn->body, '2 als gesendet markiert ausgeblendet'),
    'Optionaler Papier-QSL-Filter blendet QSOs mit qsl_sent Y und I aus'
);

$paperReloadedApp = new Application(
    $paperFilterConfig,
    $paperFake,
    new SmtpMailer($paperFilterConfig, static function (array $message): void {
    }),
);
$paperReloadedPage = $paperReloadedApp->handle('GET', '/');
check(
    str_contains($paperReloadedPage->body, 'name="hide_paper_sent" value="1" checked')
    && str_contains($paperReloadedPage->body, 'DL1NEW')
    && !str_contains($paperReloadedPage->body, 'DL2SENT')
    && !str_contains($paperReloadedPage->body, 'DL3IGN'),
    'Auswahl für den Papier-QSL-Filter bleibt beim Neuladen gespeichert'
);

$paperFilterOff = $paperReloadedApp->handle('GET', '/', ['station_id' => '1', 'filter_submitted' => '1']);
check(
    str_contains($paperFilterOff->body, 'DL1NEW')
    && str_contains($paperFilterOff->body, 'DL2SENT')
    && str_contains($paperFilterOff->body, 'DL3IGN')
    && !str_contains($paperFilterOff->body, 'name="hide_paper_sent" value="1" checked'),
    'Abschalten des Papier-QSL-Filters zeigt gesendete QSOs wieder an'
);

$paperReloadedOffApp = new Application(
    $paperFilterConfig,
    $paperFake,
    new SmtpMailer($paperFilterConfig, static function (array $message): void {
    }),
);
$paperReloadedOffPage = $paperReloadedOffApp->handle('GET', '/');
check(
    str_contains($paperReloadedOffPage->body, 'DL2SENT')
    && !str_contains($paperReloadedOffPage->body, 'name="hide_paper_sent" value="1" checked'),
    'Abgeschalteter Papier-QSL-Filter bleibt beim Neuladen aus'
);

$onlySentApp = new Application(
    new Config(
        wavelogUrl: 'https://wavelog.test',
        wavelogToken: 'wl2_test',
        publicBaseUrl: 'https://do4xy.de/qsl-mail/',
        smtpHost: 'smtp.test',
        smtpFrom: 'qsl@example.org',
        dataDir: tempDir(),
        defaultDesign: testCardPath(),
    ),
    new FakeWavelog(qsos: [$makePaperQso(710, 'DL9SENT', 'Y')]),
    new SmtpMailer($paperFilterConfig, static function (array $message): void {
    }),
);
$onlySentHiddenPage = $onlySentApp->handle('GET', '/', ['station_id' => '1', 'filter_submitted' => '1', 'hide_paper_sent' => '1']);
check(
    str_contains($onlySentHiddenPage->body, 'Alle QSOs dieser Station sind durch den Filter ausgeblendet (1 als gesendet markiert).'),
    'Hinweis erscheint wenn alle QSOs durch den Papier-QSL-Filter ausgeblendet sind'
);

check(
    str_contains($paperDefaultPage->body, '<button type="submit" id="send-selected-button" disabled>Ausgewählte Karten senden (0)</button>')
    && str_contains($paperDefaultPage->body, 'input[type="checkbox"][name="qso_id[]"]:checked')
    && str_contains($paperDefaultPage->body, 'Ausgewählte Karten senden (0)')
    && str_contains($paperDefaultPage->body, ".replace('%d', String(count))")
    && str_contains($paperDefaultPage->body, 'sendButton.disabled = count === 0')
    && str_contains($appCss, 'button:disabled'),
    'Senden-Button zeigt ausgewählte Kartenanzahl, startet bei (0) deaktiviert und aktualisiert sich dynamisch'
);

$patchMatrixDir = tempDir();
$patchMatrixConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'https://do4xy.de/qsl-mail/',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $patchMatrixDir,
    defaultDesign: testCardPath(),
);
$makeMatrixQso = static function (int $id, string $call): array {
    $qso = sampleQso();
    $qso['id'] = $id;
    $qso['call'] = $call;
    $qso['email'] = strtolower($call) . '@example.org';
    return $qso;
};
$patchMatrixFake = new FakeWavelog(
    qsos: [
        $makeMatrixQso(801, 'DL1PSE'),
        $makeMatrixQso(802, 'DL2TNX'),
        $makeMatrixQso(803, 'DL3BOTH'),
        $makeMatrixQso(804, 'DL4NONE'),
    ],
);
$patchMatrixApp = new Application(
    $patchMatrixConfig,
    $patchMatrixFake,
    new SmtpMailer($patchMatrixConfig, static function (array $message): void {
    }),
);
$patchMatrixResp = $patchMatrixApp->handle('POST', '/senden', [], withDesign([
    'station_id' => '1',
    'qso_id' => ['801', '802', '803', '804'],
    'card_present' => ['801' => '1', '802' => '1', '803' => '1', '804' => '1'],
    'pse_qsl' => ['801' => '1', '803' => '1'],
    'tnx_qsl' => ['802' => '1', '803' => '1'],
]));
check($patchMatrixResp->status === 303 && count($patchMatrixFake->patches) === 6, 'Alle vier PSE/TNX-Kombinationen senden und patchen Wavelog');
$patchesById = [];
foreach ($patchMatrixFake->patches as [$patchedId, $patchedFields]) {
    $patchesById[$patchedId] = array_merge($patchesById[$patchedId] ?? [], $patchedFields);
}
check(
    ($patchesById[801] ?? null) === ['qsl_sent' => 'R'],
    'Nur PSE QSL aktiv setzt ausschließlich qsl_sent=R in Wavelog'
);
check(
    ($patchesById[802]['qsl_sent'] ?? '') === 'Y'
    && ($patchesById[802]['qsl_sent_via'] ?? '') === 'E'
    && !empty($patchesById[802]['qslsdate'])
    && ($patchesById[802]['qsl_rcvd'] ?? '') === 'Y'
    && ($patchesById[802]['qsl_rcvd_via'] ?? '') === 'E'
    && !empty($patchesById[802]['qslrdate']),
    'Nur TNX QSL aktiv setzt den Versand und schließt den Empfang in Wavelog ab'
);
check(
    ($patchesById[803]['qsl_sent'] ?? '') === 'Y'
    && ($patchesById[803]['qsl_sent_via'] ?? '') === 'E'
    && !empty($patchesById[803]['qslsdate'])
    && ($patchesById[803]['qsl_rcvd'] ?? '') === 'Y',
    'Sind PSE QSL und TNX QSL beide aktiv, hat TNX QSL Vorrang und schließt das QSO ab'
);
check(
    ($patchesById[804] ?? null) === [
        'qsl_sent' => 'Y',
        'qsl_sent_via' => 'E',
        'qslsdate' => $patchesById[804]['qslsdate'] ?? '',
    ]
    && !empty($patchesById[804]['qslsdate']),
    'Sind weder PSE QSL noch TNX QSL aktiv, bleibt der bisherige Versandstatus (qsl_sent=Y) erhalten'
);

$recvDir = tempDir();
$recvConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'https://do4xy.de/qsl-mail/',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $recvDir,
    defaultDesign: testCardPath(),
);
$recvQso1 = sampleQso();
$recvQso1['id'] = 901;
$recvQso1['call'] = 'DL1CARD';
$recvQso1['qso_date'] = '2026-06-16 17:06:00';
$recvQso1['email'] = 'dl1card@example.org';
$recvQso2 = sampleQso();
$recvQso2['id'] = 902;
$recvQso2['call'] = 'DL2CARD';
$recvQso2['qso_date'] = '2026-06-17 09:15:00';
$recvQso2['email'] = 'dl2card@example.org';
$recvQso3 = sampleQso();
$recvQso3['id'] = 903;
$recvQso3['call'] = 'DL3NOIMG';
$recvQso3['email'] = 'dl3noimg@example.org';
$recvFake = new FakeWavelog(qsos: [$recvQso1, $recvQso2, $recvQso3]);
$recvApp = new Application(
    $recvConfig,
    $recvFake,
    new SmtpMailer($recvConfig, static function (array $message): void {
    }),
);

$recvNavOperator = $recvApp->handle('GET', '/', ['station_id' => '1']);
$recvNavTemplates = $recvApp->handle('GET', '/vorlagen', ['station_id' => '1']);
check(
    str_contains($recvNavOperator->body, 'href="/erhaltene-karten?station_id=1"')
    && str_contains($recvNavOperator->body, 'Erhaltene Karten')
    && str_contains($recvNavTemplates->body, 'href="/erhaltene-karten?station_id=1"'),
    'Kopfzeilen-Navigation auf Übersicht und Vorlagen verlinkt auf /erhaltene-karten'
);

$recvEmpty = $recvApp->handle('GET', '/erhaltene-karten', ['station_id' => '1']);
check(
    $recvEmpty->status === 200
    && str_contains($recvEmpty->body, 'noch keine QSL-Karten hochgeladen'),
    'Ansicht /erhaltene-karten zeigt Leerhinweis ohne hochgeladene Karten'
);

$recvApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['901', '902', '903']]));
$recvToken1 = (string) ($recvApp->store->latestByQso(901)['token'] ?? '');
$recvToken2 = (string) ($recvApp->store->latestByQso(902)['token'] ?? '');
$recvToken3 = (string) ($recvApp->store->latestByQso(903)['token'] ?? '');

$recvFile1 = tempnam(sys_get_temp_dir(), 'qsl-recv-1');
$recvFile2 = tempnam(sys_get_temp_dir(), 'qsl-recv-2');
file_put_contents($recvFile1, pngBytes(120, 80));
file_put_contents($recvFile2, pngBytes(120, 80));

$recvApp->handle('POST', '/bestaetigen/' . $recvToken1, [], [], [
    'card' => [
        'name' => 'dl1card.png',
        'type' => 'image/png',
        'tmp_name' => $recvFile1,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($recvFile1),
    ],
]);
$recvApp->handle('POST', '/bestaetigen/' . $recvToken2, [], [], [
    'card' => [
        'name' => 'dl2card.png',
        'type' => 'image/png',
        'tmp_name' => $recvFile2,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($recvFile2),
    ],
]);
$recvApp->handle('POST', '/bestaetigen/' . $recvToken3);
@unlink($recvFile1);
@unlink($recvFile2);

$recvPage = $recvApp->handle('GET', '/erhaltene-karten', ['station_id' => '1']);
check(
    $recvPage->status === 200
    && str_contains($recvPage->body, 'DL1CARD')
    && str_contains($recvPage->body, '2026-06-16')
    && str_contains($recvPage->body, 'DL2CARD')
    && str_contains($recvPage->body, '2026-06-17')
    && !str_contains($recvPage->body, 'DL3NOIMG')
    && str_contains($recvPage->body, '/uploads/' . $recvToken1 . '?download=1')
    && str_contains($recvPage->body, 'download="qsl-DL1CARD-2026-06-16.png"')
    && str_contains($recvPage->body, 'In Wavelog hochgeladen')
    && str_contains($recvPage->body, '<strong id="received-open-count">2</strong>'),
    'Ansicht /erhaltene-karten listet hochgeladene Karten mit Rufzeichen, Datum, Download-Link und Wavelog-Kontrollbox'
);

$recvDownload = $recvApp->handle('GET', '/uploads/' . $recvToken1, ['download' => '1']);
check(
    $recvDownload->status === 200
    && ($recvDownload->headers['Content-Type'] ?? '') === 'image/png'
    && ($recvDownload->headers['Content-Disposition'] ?? '') === 'attachment; filename="qsl-DL1CARD-2026-06-16.png"',
    'Download-Link liefert erhaltenes Kartenbild als Dateianhang mit Rufzeichen und Datum'
);
$recvInline = $recvApp->handle('GET', '/uploads/' . $recvToken1);
check(
    $recvInline->status === 200
    && !isset($recvInline->headers['Content-Disposition']),
    'Inline-Ansicht /uploads/{token} bleibt ohne Download-Header abrufbar'
);

$recvAjaxOn = $recvApp->handle('POST', '/erhaltene-karten/status', [], [
    'token' => $recvToken1,
    'wavelog_uploaded' => '1',
    'ajax' => '1',
]);
check(
    $recvAjaxOn->status === 200
    && str_contains($recvAjaxOn->body, '"ok":true')
    && str_contains($recvAjaxOn->body, '"wavelog_uploaded":true'),
    'AJAX-Toggle speichert Status In Wavelog hochgeladen als JSON'
);

$recvReloadedApp = new Application(
    $recvConfig,
    $recvFake,
    new SmtpMailer($recvConfig, static function (array $message): void {
    }),
);
$recvReloadedPage = $recvReloadedApp->handle('GET', '/erhaltene-karten', ['station_id' => '1']);
$recvStored1 = $recvReloadedApp->store->getByToken($recvToken1);
check(
    !empty($recvStored1['wavelog_uploaded_at'])
    && str_contains($recvReloadedPage->body, 'name="hide_wavelog_uploaded" value="1" checked')
    && str_contains($recvReloadedPage->body, '1 bereits in Wavelog hochgeladen ausgeblendet')
    && !str_contains($recvReloadedPage->body, 'DL1CARD')
    && str_contains($recvReloadedPage->body, 'DL2CARD')
    && str_contains($recvReloadedPage->body, '<strong id="received-open-count">1</strong>'),
    'Status In Wavelog hochgeladen bleibt in SQLite erhalten und hochgeladene Karten sind standardmäßig ausgeblendet'
);

$recvFilterOffPage = $recvReloadedApp->handle('GET', '/erhaltene-karten', ['station_id' => '1', 'filter_submitted' => '1']);
check(
    str_contains($recvFilterOffPage->body, 'DL1CARD')
    && str_contains($recvFilterOffPage->body, 'DL2CARD')
    && str_contains($recvFilterOffPage->body, 'data-token="' . $recvToken1 . '"')
    && str_contains($recvFilterOffPage->body, 'checked')
    && !str_contains($recvFilterOffPage->body, 'name="hide_wavelog_uploaded" value="1" checked'),
    'Abschalten des Filters auf /erhaltene-karten zeigt bereits hochgeladene Karten wieder an'
);

$recvFilterOffReloaded = new Application(
    $recvConfig,
    $recvFake,
    new SmtpMailer($recvConfig, static function (array $message): void {
    }),
);
$recvFilterOffReloadedPage = $recvFilterOffReloaded->handle('GET', '/erhaltene-karten', ['station_id' => '1']);
check(
    str_contains($recvFilterOffReloadedPage->body, 'DL1CARD')
    && !str_contains($recvFilterOffReloadedPage->body, 'name="hide_wavelog_uploaded" value="1" checked'),
    'Abgeschalteter Filter hide_wavelog_uploaded bleibt nach Neuladen gespeichert'
);

$recvFilterBackOn = $recvFilterOffReloaded->handle('GET', '/erhaltene-karten', [
    'station_id' => '1',
    'filter_submitted' => '1',
    'hide_wavelog_uploaded' => '1',
]);
check(
    !str_contains($recvFilterBackOn->body, 'DL1CARD')
    && str_contains($recvFilterBackOn->body, 'name="hide_wavelog_uploaded" value="1" checked'),
    'Wiedereinschalten von hide_wavelog_uploaded blendet hochgeladene Karten erneut aus'
);

$recvFormOff = $recvReloadedApp->handle('POST', '/erhaltene-karten/status', [], [
    'token' => $recvToken1,
    'station_id' => '1',
]);
$recvStored1Off = $recvReloadedApp->store->getByToken($recvToken1);
check(
    $recvFormOff->status === 303
    && str_contains((string) ($recvFormOff->headers['Location'] ?? ''), '/erhaltene-karten?')
    && empty($recvStored1Off['wavelog_uploaded_at']),
    'Abhaken über Formular-POST setzt wavelog_uploaded_at zurück und leitet auf /erhaltene-karten um'
);

$recvAjaxMissing = $recvReloadedApp->handle('POST', '/erhaltene-karten/status', [], [
    'token' => 'unbekannt',
    'wavelog_uploaded' => '1',
    'ajax' => '1',
]);
check(
    $recvAjaxMissing->status === 404
    && str_contains($recvAjaxMissing->body, '"ok":false'),
    'Unbekannter Token liefert 404 beim Speichern des Wavelog-Upload-Status'
);

// Sammel-Download (ZIP inkl. eindeutiger Dateinamen) und Sammel-Markierung auf /erhaltene-karten
$recvDupRecord = $recvReloadedApp->store->createSend(
    904,
    1,
    'DL1CARD',
    'dl1card@example.org',
    'qso',
    pngBytes(120, 80),
    $recvQso1,
    status: Store::STATUS_CONFIRMED,
);
$recvDupToken = (string) ($recvDupRecord['token'] ?? '');
$recvReloadedApp->store->saveUpload($recvDupToken, 'dl1card-2.png', pngBytes(100, 70));

$bulkZipResp = $recvReloadedApp->handle('POST', '/erhaltene-karten/aktion', [], [
    'station_id' => '1',
    'action' => 'download',
    'token' => [$recvToken1, $recvToken2, $recvDupToken],
]);
check(
    $bulkZipResp->status === 200
    && ($bulkZipResp->headers['Content-Type'] ?? '') === 'application/zip'
    && str_contains((string) ($bulkZipResp->headers['Content-Disposition'] ?? ''), 'attachment; filename="qsl-erhaltene-karten-')
    && str_starts_with($bulkZipResp->body, "PK\x03\x04")
    && str_contains($bulkZipResp->body, "PK\x05\x06")
    && str_contains($bulkZipResp->body, 'qsl-DL1CARD-2026-06-16.png')
    && str_contains($bulkZipResp->body, 'qsl-DL2CARD-2026-06-17.png')
    && str_contains($bulkZipResp->body, 'qsl-DL1CARD-2026-06-16-2.png'),
    'Sammel-Download auf /erhaltene-karten liefert gültiges ZIP mit eindeutigen qsl-RUFZEICHEN-DATUM-Dateinamen'
);

$bulkEmptyResp = $recvReloadedApp->handle('POST', '/erhaltene-karten/aktion', [], [
    'station_id' => '1',
    'action' => 'download',
]);
check(
    $bulkEmptyResp->status === 303
    && str_contains((string) ($bulkEmptyResp->headers['Location'] ?? ''), 'error='),
    'Sammelaktion ohne Auswahl leitet mit Fehlermeldung zurück'
);

$bulkMarkResp = $recvReloadedApp->handle('POST', '/erhaltene-karten/aktion', [], [
    'station_id' => '1',
    'action' => 'mark_uploaded',
    'token' => [$recvToken1, $recvToken2, $recvDupToken],
]);
check(
    $bulkMarkResp->status === 303
    && str_contains((string) ($bulkMarkResp->headers['Location'] ?? ''), 'notice=')
    && !empty($recvReloadedApp->store->getByToken($recvToken1)['wavelog_uploaded_at'])
    && !empty($recvReloadedApp->store->getByToken($recvToken2)['wavelog_uploaded_at'])
    && !empty($recvReloadedApp->store->getByToken($recvDupToken)['wavelog_uploaded_at']),
    'Sammel-Markierung setzt wavelog_uploaded_at für alle ausgewählten Karten in SQLite'
);

$allUploadedHidden = $recvReloadedApp->handle('GET', '/erhaltene-karten', ['station_id' => '1']);
check(
    str_contains($allUploadedHidden->body, 'Alle erhaltenen QSL-Karten sind bereits als in Wavelog hochgeladen markiert')
    && str_contains($allUploadedHidden->body, '3 bereits in Wavelog hochgeladen ausgeblendet'),
    'Hinweis erscheint wenn alle erhaltenen Karten durch den Wavelog-Filter ausgeblendet sind'
);

// Pagination & gespeicherte Seitengröße je Ansicht (Übersicht und /erhaltene-karten)
$pageDir = tempDir();
$pageConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'https://do4xy.de/qsl-mail/',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $pageDir,
    defaultDesign: testCardPath(),
    cardsDir: $pageDir . '/karten',
);
$manyQsos = [];
for ($i = 1; $i <= 25; $i++) {
    $q = sampleQso();
    $q['id'] = 1000 + $i;
    $q['call'] = sprintf('DL%02dPG', $i);
    $q['email'] = sprintf('dl%02dpg@example.org', $i);
    $manyQsos[] = $q;
}
$pageFake = new FakeWavelog(qsos: $manyQsos);
$pageApp = new Application(
    $pageConfig,
    $pageFake,
    new SmtpMailer($pageConfig, static function (array $message): void {
    }),
);

$opPage1 = $pageApp->handle('GET', '/', ['station_id' => '1']);
check(
    str_contains($opPage1->body, 'Zeile 1–20 von 25 (Seite 1 von 2)')
    && str_contains($opPage1->body, 'DL01PG')
    && str_contains($opPage1->body, 'DL20PG')
    && !str_contains($opPage1->body, 'DL21PG')
    && str_contains($opPage1->body, 'Nächste 20 →'),
    'Übersicht zeigt standardmäßig 20 Zeilen mit Blättern-Link zur nächsten Seite'
);

$opPage2 = $pageApp->handle('GET', '/', ['station_id' => '1', 'page' => '2']);
check(
    str_contains($opPage2->body, 'Zeile 21–25 von 25 (Seite 2 von 2)')
    && !str_contains($opPage2->body, 'DL20PG')
    && str_contains($opPage2->body, 'DL21PG')
    && str_contains($opPage2->body, 'DL25PG')
    && str_contains($opPage2->body, '← Vorherige 20'),
    'Übersicht blättert sauber auf Seite 2 und zurück'
);

$opSize10 = $pageApp->handle('GET', '/', ['station_id' => '1', 'per_page' => '10']);
check(
    str_contains($opSize10->body, 'Zeile 1–10 von 25 (Seite 1 von 3)')
    && str_contains($opSize10->body, 'DL10PG')
    && !str_contains($opSize10->body, 'DL11PG')
    && str_contains($opSize10->body, 'Nächste 10 →'),
    'Übersicht übernimmt Seitengröße 10'
);

$pageReloadedApp = new Application(
    $pageConfig,
    $pageFake,
    new SmtpMailer($pageConfig, static function (array $message): void {
    }),
);
$opSize10Reloaded = $pageReloadedApp->handle('GET', '/', ['station_id' => '1']);
check(
    str_contains($opSize10Reloaded->body, 'Zeile 1–10 von 25 (Seite 1 von 3)')
    && str_contains($opSize10Reloaded->body, '<option value="10" selected>10</option>'),
    'Gewählte Seitengröße der Übersicht bleibt gespeichert (operator_per_page)'
);

$opClampedBeyondEnd = $pageReloadedApp->handle('GET', '/', ['station_id' => '1', 'page' => '99']);
check(
    str_contains($opClampedBeyondEnd->body, 'Zeile 21–25 von 25 (Seite 3 von 3)')
    && str_contains($opClampedBeyondEnd->body, 'DL25PG'),
    'Seitennummer jenseits des Endes wird auf letzte gültige Seite begrenzt (Übersicht)'
);

$opClampedOnResize = $pageReloadedApp->handle('GET', '/', ['station_id' => '1', 'per_page' => '50', 'page' => '3']);
check(
    str_contains($opClampedOnResize->body, 'Zeile 1–25 von 25 (Seite 1 von 1)')
    && str_contains($opClampedOnResize->body, 'DL01PG')
    && str_contains($opClampedOnResize->body, 'DL25PG'),
    'Größere Seitengröße klemmt eine zu hohe Seitennummer ohne leere Seite zurück'
);

// 23 erhaltene Karten für unabhängige Pagination auf /erhaltene-karten
$recvPng = pngBytes(80, 60);
$pagedRecvTokens = [];
for ($i = 1; $i <= 23; $i++) {
    $q = $manyQsos[$i - 1];
    $rec = $pageReloadedApp->store->createSend(
        (int) $q['id'],
        1,
        sprintf('DL%02dRC', $i),
        'rc@example.org',
        'qso',
        $recvPng,
        $q,
        status: Store::STATUS_CONFIRMED,
    );
    $tok = (string) $rec['token'];
    $pageReloadedApp->store->saveUpload($tok, sprintf('card-%02d.png', $i), $recvPng);
    $pagedRecvTokens[] = $tok;
}

$rcPage1 = $pageReloadedApp->handle('GET', '/erhaltene-karten', ['station_id' => '1']);
check(
    str_contains($rcPage1->body, 'Zeile 1–20 von 23 (Seite 1 von 2)')
    && str_contains($rcPage1->body, '<option value="20" selected>20</option>')
    && str_contains($rcPage1->body, 'Nächste 20 →'),
    'Ansicht /erhaltene-karten startet unabhängig von der Übersicht mit Standard-Seitengröße 20'
);

$rcSize10 = $pageReloadedApp->handle('GET', '/erhaltene-karten', ['station_id' => '1', 'per_page' => '10']);
check(
    str_contains($rcSize10->body, 'Zeile 1–10 von 23 (Seite 1 von 3)')
    && str_contains($rcSize10->body, 'Nächste 10 →'),
    'Ansicht /erhaltene-karten unterstützt Seitengröße 10'
);

$rcBeyondEnd = $pageReloadedApp->handle('GET', '/erhaltene-karten', ['station_id' => '1', 'page' => '99']);
check(
    str_contains($rcBeyondEnd->body, 'Zeile 21–23 von 23 (Seite 3 von 3)')
    && str_contains($rcBeyondEnd->body, '← Vorherige 10'),
    'Seitennummer jenseits des Endes wird auf /erhaltene-karten auf letzte gültige Seite begrenzt'
);

// 5 Karten markieren -> nur noch 18 offen, Seite 3 muss auf Seite 2 geklemmt werden
$pageReloadedApp->handle('POST', '/erhaltene-karten/aktion', [], [
    'station_id' => '1',
    'action' => 'mark_uploaded',
    'page' => '3',
    'token' => array_slice($pagedRecvTokens, 0, 5),
]);
$rcAfterFilterClamp = $pageReloadedApp->handle('GET', '/erhaltene-karten', ['station_id' => '1', 'page' => '3']);
check(
    str_contains($rcAfterFilterClamp->body, 'Zeile 11–18 von 18 (Seite 2 von 2)')
    && str_contains($rcAfterFilterClamp->body, '5 bereits in Wavelog hochgeladen ausgeblendet'),
    'Nach Filterung auf /erhaltene-karten landet eine zu hohe Seite auf der letzten gefüllten Seite statt leer'
);

$opStill50 = $pageReloadedApp->handle('GET', '/', ['station_id' => '1']);
check(
    str_contains($opStill50->body, '<option value="50" selected>50</option>'),
    'Seitengröße von /erhaltene-karten überschreibt nicht die Seitengröße der Übersicht'
);

// Kartendesign-Menüpunkt und eigene Seite /kartendesign
$designPage = $pageReloadedApp->handle('GET', '/kartendesign', ['station_id' => '1']);
$templatesNavPage = $pageReloadedApp->handle('GET', '/vorlagen', ['station_id' => '1']);
check(
    $designPage->status === 200
    && str_contains($designPage->body, '<a class="dropdown-item active" href="/kartendesign?station_id=1" aria-current="page">')
    && str_contains($designPage->body, 'src="/kartendesign/bild?design=1&amp;station_id=1"')
    && str_contains($designPage->body, 'action="/kartendesign/hochladen"')
    && str_contains($opStill50->body, '<a class="dropdown-item" href="/kartendesign?station_id=1">')
    && str_contains($rcAfterFilterClamp->body, '<a class="dropdown-item" href="/kartendesign?station_id=1">')
    && str_contains($templatesNavPage->body, '<a class="dropdown-item" href="/kartendesign?station_id=1">'),
    'Eigene Kartendesign-Seite /kartendesign funktioniert und ist in allen Kopfzeilen verlinkt'
);

$extractTopNav = static function (string $html): array {
    if (!preg_match('/<nav class="top-nav"[^>]*>(.*?)<\/nav>/s', $html, $navMatch)) {
        return [];
    }
    preg_match_all('/<a\b(?![^>]*\bhreflang=)[^>]*>(.*?)<\/a>/s', $navMatch[1], $linkMatches);
    return array_map(static fn(string $label): string => trim(strip_tags($label)), $linkMatches[1] ?? []);
};
$expectedNavOrder = ['Übersicht', 'Erhaltene Karten', 'QSL-Anfragen', 'E-Mail-Vorlagen', 'Kartendesign', 'Protokoll', 'Handbuch', 'Benachrichtigung', 'Sicherung'];
$protocolNavPage = $pageReloadedApp->handle('GET', '/protokoll', ['station_id' => '1']);
check(
    $protocolNavPage->status === 200
    && str_contains($protocolNavPage->body, '<a class="dropdown-item active" href="/protokoll?station_id=1" aria-current="page">')
    && $extractTopNav($opStill50->body) === $expectedNavOrder
    && $extractTopNav($rcAfterFilterClamp->body) === $expectedNavOrder
    && $extractTopNav($templatesNavPage->body) === $expectedNavOrder
    && $extractTopNav($designPage->body) === $expectedNavOrder
    && $extractTopNav($protocolNavPage->body) === $expectedNavOrder,
    'Top-Navigation zeigt auf den Betreiberseiten die Reihenfolge Übersicht, Erhaltene Karten, QSL-Anfragen, E-Mail-Vorlagen, Kartendesign, Protokoll, Handbuch, Benachrichtigung, Sicherung'
);

$navDropdownState = static function (string $html): ?array {
    if (!preg_match('/<nav class="top-nav"[^>]*>(.*?)<\/nav>/s', $html, $navMatch)) {
        return null;
    }
    $nav = $navMatch[1];
    if (
        substr_count($html, '<nav class="top-nav"') !== 1
        || !preg_match('/^\s*<ul class="navbar-nav">\s*<li class="nav-item">\s*<details class="dropdown" data-nav-menu>\s*<summary class="nav-link dropdown-toggle">(.*?)<\/summary>\s*<ul class="dropdown-menu[^"]*\bheader-dropdown\b[^"]*">(.*?)<\/ul>\s*<\/details>/s', $nav, $menuMatch)
        || str_contains($menuMatch[1], '<a')
        || !preg_match('/<span class="nav-menu-current">(.*?)<\/span>/s', $menuMatch[1], $currentMatch)
    ) {
        return null;
    }
    preg_match_all('/<li><a class="dropdown-item( active)?" href="([^"]*)"([^>]*)>(.*?)<\/a><\/li>/s', $menuMatch[2], $links, PREG_SET_ORDER);
    $active = [];
    $hrefs = [];
    foreach ($links as $link) {
        $hrefs[] = html_entity_decode($link[2], ENT_QUOTES, 'UTF-8');
        if ($link[1] === ' active' && str_contains($link[3], 'aria-current="page"')) {
            $active[] = trim(strip_tags($link[4]));
        }
    }
    return [
        'current' => trim($currentMatch[1]),
        'active' => $active,
        'hrefs' => $hrefs,
        'dividers' => substr_count($menuMatch[2], '<li><hr class="dropdown-divider"></li>'),
        'aria_current' => substr_count($menuMatch[2], 'aria-current="page"'),
    ];
};
$navPagesByLabel = [
    'Übersicht' => $opStill50,
    'Erhaltene Karten' => $rcAfterFilterClamp,
    'E-Mail-Vorlagen' => $templatesNavPage,
    'Kartendesign' => $designPage,
    'Protokoll' => $protocolNavPage,
];
$expectedNavHrefs = [
    '/?station_id=1',
    '/erhaltene-karten?station_id=1',
    '/anfragen?station_id=1',
    '/vorlagen?station_id=1',
    '/kartendesign?station_id=1',
    '/protokoll?station_id=1',
    '/handbuch?station_id=1',
    '/benachrichtigung?station_id=1',
    '/sicherung?station_id=1',
];
$navDropdownOk = true;
foreach ($navPagesByLabel as $navLabel => $navPage) {
    $state = $navDropdownState($navPage->body);
    if (
        $state === null
        || $state['current'] !== $navLabel
        || $state['active'] !== [$navLabel]
        || $state['hrefs'] !== $expectedNavHrefs
        || $state['dividers'] !== 8
        || $state['aria_current'] !== 1
        || !str_contains($navPage->body, "querySelectorAll('details[data-nav-menu]')")
    ) {
        $navDropdownOk = false;
    }
}
check(
    $navDropdownOk,
    'Hauptnavigation ist auf den Betreiberseiten ein Wavelog-Navbar-Dropdown, dessen Schalter die aktuelle Seite zeigt und genau diese markiert'
);
$cssRule = static function (string $css, string $selector): string {
    return preg_match('/(?:^|\n)' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/', $css, $ruleMatch) ? $ruleMatch[1] : '';
};
$navMenuCss = $cssRule($appCss, '.top-nav .dropdown-menu');
$navIconCss = $cssRule($appCss, '.nav-icon');
check(
    str_contains($navMenuCss, 'position: absolute;')
    && str_contains($navMenuCss, 'top: 100%;')
    && str_contains($navMenuCss, 'z-index: 2000;')
    && str_contains($cssRule($appCss, '.top-nav .dropdown'), 'position: relative;')
    && str_contains($cssRule($appCss, 'header.qsl-header'), 'position: relative;')
    && str_contains($cssRule($appCss, 'header.qsl-header'), 'z-index: 2100;')
    && str_contains($cssRule($appCss, 'main'), 'z-index: 0;'),
    'Geöffnetes Navigations-Dropdown schwebt absolut positioniert über dem Inhalt und vergrößert die Kopfzeile nicht'
);
check(
    str_contains($navIconCss, 'width: 0.78rem;')
    && str_contains($navIconCss, 'height: 0.78rem;')
    && substr_count($opStill50->body, '<svg class="nav-icon" width="12" height="12" viewBox="0 0 16 16"') === 9,
    'Menü-Icons sind wie im Wavelog-Header etwa 12,5 px groß, auch ohne Stylesheet höchstens 12 px'
);
check(
    str_contains($cssRule($appCss, '.top-nav'), 'font-size: 0.96rem;')
    && str_contains($navMenuCss, '--bs-dropdown-font-size: 0.96rem;')
    && str_contains($navMenuCss, 'font-size: var(--bs-dropdown-font-size, 1rem);')
    && str_contains($cssRule($appCss, 'body'), 'font-size: 0.96rem;'),
    'Navigations-Dropdown nutzt die Schriftgröße der übrigen qsl-mail-Seite'
);
$assetVersion = Application::assetVersion();
check(
    preg_match('/^[0-9a-f]{12}$/', $assetVersion) === 1
    && $assetVersion === substr(hash('sha256', $appCss), 0, 12)
    && str_contains($opStill50->body, 'href="/static/app.css?v=' . $assetVersion . '"')
    && str_contains($confirm->body, 'href="/static/app.css?v=' . $assetVersion . '"'),
    'app.css wird mit Inhalts-Hash verlinkt, damit Browser nach einem Deploy keine veraltete Fassung nutzen'
);
check(
    !str_contains($previewPageResp->body, 'class="top-nav"')
    && !str_contains($previewPageResp->body, 'data-nav-menu')
    && !str_contains($confirm->body, 'class="top-nav"')
    && !str_contains($confirm->body, 'data-nav-menu'),
    'Bestätigungsseite und Vorschau zeigen kein Hauptnavigations-Dropdown'
);

$designUploadFirst = uploadFile(pngBytes(200, 300), 'neu-hoch.png');
$designSaveFromPage = $pageReloadedApp->handle('POST', '/kartendesign/hochladen', [], [
    'station_id' => '1',
    'scope' => 'own',
    'name' => '',
], ['design' => $designUploadFirst]);
$designUploadSecond = uploadFile(pngBytes(296, 210), 'zweites.png');
$designSaveSecond = $pageReloadedApp->handle('POST', '/kartendesign/hochladen', [], [
    'station_id' => '1',
    'scope' => 'own',
    'name' => '  Zweites   Design ',
], ['design' => $designUploadSecond]);
$designUploadSquare = uploadFile(pngBytes(300, 300), 'quadrat.png');
$designSaveSquare = $pageReloadedApp->handle('POST', '/kartendesign/hochladen', [], ['station_id' => '1', 'scope' => 'own', 'name' => 'Quadrat'], [
    'design' => $designUploadSquare,
]);
$designSaveNoImage = $pageReloadedApp->handle('POST', '/kartendesign/hochladen', [], ['station_id' => '1', 'scope' => 'own', 'name' => 'Text'], [
    'design' => uploadFile('kein Bild', 'text.png'),
]);
$designPageAfter = $pageReloadedApp->handle('GET', '/kartendesign', ['station_id' => '1']);
$designNamesAfter = array_column($pageReloadedApp->store->listDesigns(), 'name');
check(
    $designSaveFromPage->status === 303
    && str_starts_with((string) ($designSaveFromPage->headers['Location'] ?? ''), '/kartendesign?station_id=1&notice=')
    && str_contains($designPageAfter->body, 'card-a6-portrait')
    && $designNamesAfter === ['Bisherige Vorgabe-Karte', 'neu-hoch', 'Zweites Design']
    && str_contains($designPageAfter->body, '<strong class="design-name">neu-hoch</strong>')
    && str_contains($designPageAfter->body, '<strong class="design-name">Zweites Design</strong>')
    && str_contains($designPageAfter->body, '<strong class="design-name">Bisherige Vorgabe-Karte</strong>')
    && str_contains($designPageAfter->body, '<strong class="design-name">Standardkarte DO4XY</strong>'),
    'Weitere Uploads kommen als eigene Designs dazu; vorhandene Designs und die Standardkarte bleiben auf /kartendesign sichtbar'
);
check(
    str_contains(urldecode((string) ($designSaveSquare->headers['Location'] ?? '')), 'Seitenverhältnis 1.00:1, DIN A6 (148 × 105 mm) braucht etwa 1.41:1')
    && str_contains(urldecode((string) ($designSaveNoImage->headers['Location'] ?? '')), 'error=Kartendesign nicht gespeichert')
    && !in_array('Quadrat', $designNamesAfter, true) && !in_array('Text', $designNamesAfter, true),
    'Uploads werden auf DIN A6 geprüft: falsches Seitenverhältnis oder kein Bild wird abgelehnt'
);
$designSecondId = (int) (array_values(array_filter($pageReloadedApp->store->listDesigns(), static fn(array $d): bool => $d['name'] === 'Zweites Design'))[0]['id'] ?? 0);
$designSecondImage = $pageReloadedApp->handle('GET', '/kartendesign/bild', ['design' => (string) $designSecondId]);
checkA6Png($designSecondImage->body, true, 'Hochgeladenes Querformat-Design (296 × 210 px) skaliert auf A6');
foreach ([$designUploadFirst, $designUploadSecond, $designUploadSquare] as $designUploadTmp) {
    @unlink($designUploadTmp['tmp_name']);
}

// Firmenlogo im Header aller Seiten und Auslieferung unter /qsl-mail/
$logoResp = $app->handle('GET', '/logo');
$logoInfo = @getimagesizefromstring($logoResp->body);
check(
    $logoResp->status === 200
    && ($logoResp->headers['Content-Type'] ?? '') === 'image/png'
    && str_starts_with($logoResp->body, "\x89PNG\r\n\x1a\n")
    && is_array($logoInfo)
    && ($logoInfo[0] ?? 0) > 0
    && ($logoInfo[1] ?? 0) > 0,
    'Route /logo liefert assets/Appstrakt-Logo-trans.png als gültiges PNG'
);

$logoTag = '<img class="brand-logo" src="/app-logo" alt="QSL-Mail">';
$confirmErrorPage = $app->handle('GET', '/bestaetigen/ungueltig-xyz');
$confirmPreviewPageLogo = $app->handle('GET', '/bestaetigen/vorschau');
$brokenLogoEnv = new Harness(sampleQso(), supported: false);
$operatorErrorPage = $brokenLogoEnv->app->handle('GET', '/');
$designErrorPage = $brokenLogoEnv->app->handle('GET', '/kartendesign');

check(
    str_contains($operatorErrorPage->body, 'banner error')
    && str_contains($designErrorPage->body, 'banner error')
    && str_contains($confirmErrorPage->body, 'banner error')
    && str_contains($page->body, $logoTag)
    && str_contains($designOverviewPage->body, $logoTag)
    && str_contains($rcAfterFilterClamp->body, $logoTag)
    && str_contains($templatesNavPage->body, $logoTag)
    && str_contains($previewPageResp->body, $logoTag)
    && str_contains($confirm->body, $logoTag)
    && str_contains($confirmPreviewPageLogo->body, $logoTag)
    && str_contains($confirmErrorPage->body, $logoTag)
    && str_contains($operatorErrorPage->body, $logoTag)
    && str_contains($designErrorPage->body, $logoTag),
    'Alle Seiten (inkl. Bestätigungsseite, Vorschau und Fehlermeldungen) zeigen das QSL-Mail-Logo im Header'
);

$subRoot = new Harness(sampleQso());
$subRoot->app->basePath = '/qsl-mail';
$subRoot->app->assetBase = '/qsl-mail/public';
$subRootLogo = $subRoot->app->handle('GET', Application::stripBase('/qsl-mail/logo', '/qsl-mail'));
$subRootOverview = $subRoot->app->handle('GET', Application::stripBase('/qsl-mail/', '/qsl-mail'));
$subRootDesign = $subRoot->app->handle('GET', Application::stripBase('/qsl-mail/kartendesign', '/qsl-mail'));
$subRootPreview = $subRoot->app->handle('GET', Application::stripBase('/qsl-mail/vorschau/42', '/qsl-mail'), ['station_id' => '1']);
$subRootConfirmErr = $subRoot->app->handle('GET', Application::stripBase('/qsl-mail/bestaetigen/ungueltig', '/qsl-mail'));
$subRootLogoTag = '<img class="brand-logo" src="/qsl-mail/app-logo" alt="QSL-Mail">';
check(
    $subRootLogo->status === 200
    && ($subRootLogo->headers['Content-Type'] ?? '') === 'image/png'
    && str_contains($subRootOverview->body, $subRootLogoTag)
    && str_contains($subRootDesign->body, $subRootLogoTag)
    && str_contains($subRootPreview->body, $subRootLogoTag)
    && str_contains($subRootConfirmErr->body, $subRootLogoTag),
    'Logo-Route und Header-Pfade funktionieren unter dem Unterverzeichnis /qsl-mail/'
);

$appLogoResp = $app->handle('GET', '/app-logo');
$appLogoInfo = @getimagesizefromstring($appLogoResp->body);
$sourceLogoInfo = @getimagesize(QSLMAIL_ROOT . '/assets/QSL-Mail.png');
$subRootAppLogo = $subRoot->app->handle('GET', Application::stripBase('/qsl-mail/app-logo', '/qsl-mail'));
check(
    $appLogoResp->status === 200 && ($appLogoResp->headers['Content-Type'] ?? '') === 'image/png'
    && $appLogoResp->body === file_get_contents(QSLMAIL_ROOT . '/assets/QSL-Mail.png')
    && is_array($appLogoInfo) && is_array($sourceLogoInfo) && $appLogoInfo[0] === $appLogoInfo[1]
    && $subRootAppLogo->status === 200 && $subRootAppLogo->body === $appLogoResp->body
    && $logoResp->body === file_get_contents(QSLMAIL_ROOT . '/assets/Appstrakt-Logo-trans.png'),
    'Route /app-logo liefert assets/QSL-Mail.png (auch unter /qsl-mail/); /logo liefert weiter das AppStrakt-Logo'
);

$faviconResp = $app->handle('GET', '/favicon.ico');
$subFavicon = $subRoot->app->handle('GET', Application::stripBase('/qsl-mail/favicon.ico', '/qsl-mail'));
$faviconQuery = '/favicon.ico?v=' . Application::faviconVersion();
$faviconTag = '<link rel="icon" type="image/x-icon" href="' . $faviconQuery . '">';
$faviconPages = [$page, $designOverviewPage, $rcAfterFilterClamp, $templatesNavPage, $previewPageResp, $confirm, $confirmPreviewPageLogo, $confirmErrorPage, $operatorErrorPage, $designErrorPage];
$faviconTemplates = array_filter(glob(QSLMAIL_ROOT . '/templates/*.php') ?: [], static fn(string $f): bool => str_contains((string) file_get_contents($f), '<head>'));
check(
    $faviconResp->status === 200 && ($faviconResp->headers['Content-Type'] ?? '') === 'image/x-icon'
    && str_starts_with($faviconResp->body, "\x00\x00\x01\x00")
    && $faviconResp->body === file_get_contents(QSLMAIL_ROOT . '/assets/favicon.ico')
    && Application::faviconVersion() !== ''
    && $subFavicon->status === 200 && $subFavicon->body === $faviconResp->body
    && str_contains($subRootOverview->body, 'href="/qsl-mail' . $faviconQuery . '"')
    && array_filter($faviconPages, static fn($p): bool => !str_contains($p->body, $faviconTag)) === []
    && $faviconTemplates !== []
    && array_filter($faviconTemplates, static fn(string $f): bool => !str_contains((string) file_get_contents($f), '_theme_head.php')) === [],
    'Route /favicon.ico liefert das Favicon (auch unter /qsl-mail/) und alle Seiten verlinken es'
);

$footerLogoTag = '<img class="footer-logo" src="/logo" alt="AppStrakt">';
$footerPages = [$page, $designOverviewPage, $rcAfterFilterClamp, $templatesNavPage, $previewPageResp, $confirm, $confirmPreviewPageLogo, $confirmErrorPage, $operatorErrorPage, $designErrorPage];
$footerOk = true;
foreach ($footerPages as $footerPage) {
    $footerAt = strpos($footerPage->body, '<footer class="qsl-footer navbar-light bg-light">');
    $footerOk = $footerOk && $footerAt !== false && $footerAt > strpos($footerPage->body, '</main>')
        && str_contains($footerPage->body, $footerLogoTag) && str_contains($footerPage->body, '© 2026 Appstrakt')
        && substr_count($footerPage->body, 'alt="AppStrakt"') === 1;
}
check(
    $footerOk && str_contains($subRootOverview->body, '<img class="footer-logo" src="/qsl-mail/logo" alt="AppStrakt">')
    && str_contains($subRootConfirmErr->body, '<img class="footer-logo" src="/qsl-mail/logo" alt="AppStrakt">'),
    'Footer mit AppStrakt-Logo und „© 2026 Appstrakt“ unter dem Inhalt aller Seiten, AppStrakt-Logo nicht mehr im Header'
);

$logoAlphaStats = static function (string $png): array {
    $img = imagecreatefromstring($png);
    $w = imagesx($img);
    $h = imagesy($img);
    $alphaAt = static fn(int $x, int $y): int => (imagecolorat($img, $x, $y) >> 24) & 127;
    $stats = [
        'corners' => [$alphaAt(0, 0), $alphaAt($w - 1, 0), $alphaAt(0, $h - 1), $alphaAt($w - 1, $h - 1)],
        'transparent' => 0, 'opaque' => 0, 'lightVisible' => 0,
    ];
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorat($img, $x, $y);
            $alpha = ($c >> 24) & 127;
            $stats['transparent'] += $alpha === 127 ? 1 : 0;
            $stats['opaque'] += $alpha === 0 ? 1 : 0;
            if ($alpha < 127 && min(($c >> 16) & 255, ($c >> 8) & 255, $c & 255) > 200) {
                $stats['lightVisible']++;
            }
        }
    }
    $stats['pixels'] = $w * $h;
    return $stats;
};
$appLogoAlpha = $logoAlphaStats($appLogoResp->body);
$footerLogoAlpha = $logoAlphaStats($logoResp->body);
check(
    $appLogoInfo[0] === 256 && $appLogoAlpha['corners'] === [127, 127, 127, 127]
    && $appLogoAlpha['transparent'] > $appLogoAlpha['pixels'] / 2 && $appLogoAlpha['opaque'] > 0
    && $appLogoAlpha['lightVisible'] === 0
    && $footerLogoAlpha['corners'] === [127, 127, 127, 127]
    && $footerLogoAlpha['transparent'] > $footerLogoAlpha['pixels'] / 2 && $footerLogoAlpha['opaque'] > 0
    && $footerLogoAlpha['lightVisible'] === 0,
    'Beide Logos haben transparenten Hintergrund ohne weißen Saum (QSL-Mail 256 px, AppStrakt)'
);

$surfaceOk = true;
foreach ($footerPages as $footerPage) {
    $scriptAt = strpos($footerPage->body, "el.setAttribute('data-qsl-surface'");
    $surfaceOk = $surfaceOk && $scriptAt !== false
        && $scriptAt > strpos($footerPage->body, '<footer class="qsl-footer navbar-light bg-light">')
        && str_contains($footerPage->body, "['header.qsl-header', 'footer.qsl-footer']");
}
$appCss = (string) file_get_contents(QSLMAIL_ROOT . '/public/static/app.css');
check(
    $surfaceOk
    && preg_match('/\.brand-logo \{[^}]*background-color: #f8f9fa;[^}]*border-radius: 10px;/', $appCss) === 1
    && preg_match('/\.footer-logo-chip \{[^}]*background-color: #f8f9fa;[^}]*border-radius: 8px;/', $appCss) === 1
    && preg_match('/\[data-qsl-surface="light"\] \.brand-logo \{[^}]*background-color: transparent;/', $appCss) === 1
    && preg_match('/\[data-qsl-surface="light"\] \.footer-logo-chip \{[^}]*background-color: transparent;/', $appCss) === 1
    && preg_match('/\.auth-brand-logo \{[^}]*height: 168px;[^}]*max-width: min\(360px, 100%\);[^}]*background-color: transparent;[^}]*border-radius: 0;/', $appCss) === 1
    && preg_match('/\.auth-brand-name \{[^}]*font-size: 1\.75rem;/', $appCss) === 1
    && preg_match('/@media \(max-width: 600px\) \{[^}]*\.auth-brand-logo \{ height: 128px; max-width: min\(280px, 100%\); \}[^}]*\.auth-brand-name \{ font-size: 1\.45rem; \}/s', $appCss) === 1,
    'Logos stehen auf dunklen Theme-Flächen auf hellem Feld, auf hellen Flächen frei; das Logo über Anmeldung und Bestätigung ist größer und ohne Feld'
);

$subRootNavPages = [
    'Übersicht' => '/qsl-mail/',
    'Erhaltene Karten' => '/qsl-mail/erhaltene-karten',
    'QSL-Anfragen' => '/qsl-mail/anfragen',
    'E-Mail-Vorlagen' => '/qsl-mail/vorlagen',
    'Kartendesign' => '/qsl-mail/kartendesign',
    'Protokoll' => '/qsl-mail/protokoll',
    'Handbuch' => '/qsl-mail/handbuch',
    'Benachrichtigung' => '/qsl-mail/benachrichtigung',
    'Sicherung' => '/qsl-mail/sicherung',
];
$subRootExpectedHrefs = array_map(static fn(string $path): string => $path . '?station_id=1', array_values($subRootNavPages));
$subRootNavOk = true;
foreach ($subRootNavPages as $navLabel => $navPath) {
    $navResp = $subRoot->app->handle('GET', Application::stripBase($navPath, '/qsl-mail'), ['station_id' => '1']);
    $state = $navDropdownState($navResp->body);
    if (
        $navResp->status !== 200
        || $state === null
        || $state['current'] !== $navLabel
        || $state['active'] !== [$navLabel]
        || $state['hrefs'] !== $subRootExpectedHrefs
    ) {
        $subRootNavOk = false;
    }
}
$subRootOverviewNav = $navDropdownState($subRootOverview->body);
check(
    $subRootNavOk
    && $subRootOverviewNav !== null
    && preg_match('#^/qsl-mail/(\?station_id=\d+)?$#', $subRootOverviewNav['hrefs'][0] ?? '') === 1
    && preg_match('#^/qsl-mail/protokoll(\?station_id=\d+)?$#', $subRootOverviewNav['hrefs'][5] ?? '') === 1,
    'Dropdown-Links der Hauptnavigation zeigen unter /qsl-mail/ auf die Unterpfade'
);

// Dynamische Wavelog-Theme-Ermittlung, Cache, Theme-Wechsel und Offline-Fallback
check(
    WavelogTheme::normalizeBaseUrl('https://do4xy.de/Wavelog/index.php/user/login') === 'https://do4xy.de/Wavelog'
    && WavelogTheme::normalizeBaseUrl('https://do4xy.de/Wavelog/api/') === 'https://do4xy.de/Wavelog'
    && WavelogTheme::normalizeBaseUrl('') === WavelogTheme::DEFAULT_WAVELOG_URL,
    'WavelogTheme::normalizeBaseUrl bereinigt Wavelog-Basis-URLs'
);
$iconTheme = (new WavelogTheme(new Store(tempDir()), 'https://wavelog.test', new class implements HttpClient {
    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        return new HttpResponse(200, '<link rel="stylesheet" href="https://wavelog.test/assets/css/cosmo_wide/bootstrap.min.css">');
    }
}))->resolve();
check(
    ($iconTheme['stylesheets'][0] ?? '') === 'https://wavelog.test/assets/css/cosmo_wide/bootstrap.min.css'
    && !isset($iconTheme['header_icon_url']),
    'WavelogTheme liefert weiter nur die Theme-Stylesheets, ohne Header-Logo-URL'
);

$themeClockNow = 1000;
$themeClock = static function () use (&$themeClockNow): int {
    return $themeClockNow;
};
$dynamicThemeHttp = new class implements HttpClient {
    public string $activeTheme = 'darkly_wide';
    public bool $includeGeneral = true;
    public bool $offline = false;
    public int $calls = 0;

    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        $this->calls++;
        if ($this->offline) {
            throw new \RuntimeException('Wavelog nicht erreichbar');
        }
        $html = '<link rel="stylesheet" href="https://do4xy.de/Wavelog/assets/css/' . $this->activeTheme . '/bootstrap.min.css?v=42">';
        if ($this->includeGeneral) {
            $html .= '<link rel="stylesheet" href="https://do4xy.de/Wavelog/assets/css/general.css?v=42">';
        }
        $html .= '<link rel="stylesheet" href="https://do4xy.de/Wavelog/assets/css/' . $this->activeTheme . '/overrides.css?v=42">';
        return new HttpResponse(200, $html);
    }
};

$themeConfig = new Config(
    wavelogUrl: 'https://do4xy.de/Wavelog',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'https://do4xy.de/qsl-mail',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: tempDir(),
    defaultDesign: testCardPath(),
);
$themeStore = new Store($themeConfig->dataDir);
$themeResolver = new WavelogTheme($themeStore, $themeConfig->wavelogUrl, $dynamicThemeHttp, 60, 15, $themeClock);
$themeFakeWavelog = new FakeWavelog(qsos: [sampleQso()]);
$themeApp = new Application($themeConfig, $themeFakeWavelog, new SmtpMailer($themeConfig, static function (array $m): void {}), static fn(): string => 'dl1abc@qrz.test', null, $themeStore, 3.0, $themeResolver);
$themeApp->basePath = '/qsl-mail';
$themeApp->assetBase = '/qsl-mail/public';

// 1. Erstes Rendering erkennt darkly_wide und cached für 60s
$tOp = $themeApp->handle('GET', '/');
$tDesign = $themeApp->handle('GET', '/kartendesign', ['station_id' => '1']);
$tRecv = $themeApp->handle('GET', '/erhaltene-karten', ['station_id' => '1']);
$tTpl = $themeApp->handle('GET', '/vorlagen', ['station_id' => '1']);
$tProto = $themeApp->handle('GET', '/protokoll', ['station_id' => '1']);
$tPrev = $themeApp->handle('GET', '/vorschau/42', ['station_id' => '1']);
$tConf = $themeApp->handle('GET', '/bestaetigen/vorschau');
$tConfErr = $themeApp->handle('GET', '/bestaetigen/ungueltig-theme');
$expectedBs1 = 'https://do4xy.de/Wavelog/assets/css/darkly_wide/bootstrap.min.css';
$expectedOv1 = 'https://do4xy.de/Wavelog/assets/css/darkly_wide/overrides.css';
$allDynamicBodies = [$tOp->body, $tDesign->body, $tRecv->body, $tTpl->body, $tProto->body, $tPrev->body, $tConf->body, $tConfErr->body];
$allMatchedTheme1 = true;
foreach ($allDynamicBodies as $htmlBody) {
    if (
        !str_contains($htmlBody, $expectedBs1)
        || !str_contains($htmlBody, $expectedOv1)
        || !str_contains($htmlBody, 'JetBrainsMono-Regular.woff2')
    ) {
        $allMatchedTheme1 = false;
        break;
    }
}
check(
    $allMatchedTheme1 && $dynamicThemeHttp->calls === 1,
    'Alle 6 Seiten (inkl. Bestätigungsseite, Vorschau und Fehler) übernehmen das dynamisch ermittelte Theme und nutzen den kurzen Cache'
);

// 2. Theme-Wechsel in Wavelog nach Ablauf der 60s-Cache-TTL (ohne Deploy)
$dynamicThemeHttp->activeTheme = 'cosmo_wide';
$dynamicThemeHttp->includeGeneral = false;
$themeClockNow += 61;
$tAfterSwitch = $themeApp->handle('GET', '/');
$tConfirmAfterSwitch = $themeApp->handle('GET', '/bestaetigen/vorschau');
check(
    $dynamicThemeHttp->calls === 2
    && str_contains($tAfterSwitch->body, 'https://do4xy.de/Wavelog/assets/css/cosmo_wide/bootstrap.min.css')
    && str_contains($tAfterSwitch->body, 'https://do4xy.de/Wavelog/assets/css/cosmo_wide/overrides.css')
    && !str_contains($tAfterSwitch->body, 'darkly_wide')
    && !str_contains($tAfterSwitch->body, 'JetBrainsMono-Regular.woff2')
    && str_contains($tConfirmAfterSwitch->body, 'https://do4xy.de/Wavelog/assets/css/cosmo_wide/bootstrap.min.css'),
    'Theme-Wechsel in Wavelog wird nach Ablauf des kurzen Caches ohne Deploy übernommen und bindet nur aktiv genutzte Fonts ein'
);

// 3. Offline-Fallback bei nicht erreichbarem Wavelog + Erholung nach 15s Fehler-TTL
$dynamicThemeHttp->offline = true;
$themeClockNow += 61;
$tOffline = $themeApp->handle('GET', '/');
$tOfflineConfirm = $themeApp->handle('GET', '/bestaetigen/ungueltig-offline');
check(
    $tOffline->status === 200
    && $tOfflineConfirm->status === 200
    && !str_contains($tOffline->body, '/assets/css/')
    && str_contains($tOffline->body, 'href="/qsl-mail/public/static/app.css?v=' . Application::assetVersion() . '"')
    && str_contains($tOfflineConfirm->body, 'href="/qsl-mail/public/static/app.css?v=' . Application::assetVersion() . '"'),
    'Offline-Fallback liefert lesbare Seiten mit lokalem app.css ohne hängende Theme-Links'
);

$dynamicThemeHttp->offline = false;
$dynamicThemeHttp->activeTheme = 'superhero_wide';
$dynamicThemeHttp->includeGeneral = true;
$themeClockNow += 16;
$tRecovered = $themeApp->handle('GET', '/');
check(
    str_contains($tRecovered->body, 'https://do4xy.de/Wavelog/assets/css/superhero_wide/bootstrap.min.css')
    && str_contains($tRecovered->body, 'https://do4xy.de/Wavelog/assets/css/superhero_wide/overrides.css')
    && str_contains($tRecovered->body, 'JetBrainsMono-Regular.woff2'),
    'Nach Erreichbarkeit von Wavelog wird das aktive Theme nach kurzer Fehler-TTL wieder übernommen'
);

// Protokollierung: Versand, Antwort, Wavelog-Bestätigung, Fehlerfälle, Migration & /protokoll
$migDir = tempDir();
$legacyPdo = new \PDO('sqlite:' . $migDir . '/qslmail.db');
$legacyPdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$legacyPdo->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at TEXT NOT NULL)');
$legacyPdo->exec("INSERT INTO settings (key, value, updated_at) VALUES ('legacy_key', 'keep', '2026-01-01T00:00:00+00:00')");
$legacyPdo = null;
$migratedStore = new Store($migDir);
$migratedStore->logEvent(Store::EVENT_CARD_SENT, 101, 1, 'DL1MIG', '2026-01-01 10:00 UTC · 14 MHz · SSB', 'QSL-Karte per E-Mail verschickt');
check(
    $migratedStore->getSetting('legacy_key') === 'keep'
    && count($migratedStore->listEventLogs()) === 1,
    'Bestehende SQLite-Datenbank wird automatisch um event_log migriert ohne Altbestand zu verlieren'
);

$logQso1 = sampleQso();
$logQso1['id'] = 701;
$logQso1['call'] = 'DL7LOG';
$logQso1['email'] = 'secret-mail-701@example.org';
$logQso2 = sampleQso();
$logQso2['id'] = 702;
$logQso2['call'] = 'DK2FAIL';
$logQso2['email'] = 'secret-mail-702@example.org';
$logConfig = new Config(
    wavelogUrl: 'http://wavelog.test',
    wavelogToken: 'wl2_supersecret_token_xyz',
    publicBaseUrl: 'https://do4xy.de/qsl-mail',
    smtpHost: 'smtp.test',
    smtpPassword: 'smtp_secret_password_xyz',
    smtpFrom: 'qsl@example.org',
    dataDir: tempDir(),
    defaultDesign: testCardPath(),
);
$logFake = new FakeWavelog(qsos: [$logQso1, $logQso2]);
$logFailNextMail = true;
$logSentMessages = [];
$logApp = new Application(
    $logConfig,
    $logFake,
    new SmtpMailer($logConfig, static function (array $message) use (&$logFailNextMail, &$logSentMessages): void {
        if ($logFailNextMail) {
            throw new \RuntimeException('SMTP-Verbindung abgelehnt');
        }
        $logSentMessages[] = $message;
    }),
);

// 1. Fehlgeschlagener Versand darf nicht als verschickt protokolliert werden
$logApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['702']]));
check(
    $logApp->store->listEventLogs() === [],
    'Fehlgeschlagener Versand erzeugt keinen card_sent-Protokolleintrag'
);

// 2. Erfolgreicher Versand protokolliert card_sent ohne Token/Link/E-Mail/Secrets
$logFailNextMail = false;
$logApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['701']]));
$logRecord1 = $logApp->store->latestByQso(701);
$logToken1 = (string) ($logRecord1['token'] ?? '');
$eventsAfterSend = $logApp->store->listEventLogs();
check(
    count($eventsAfterSend) === 1
    && $eventsAfterSend[0]['event_type'] === Store::EVENT_CARD_SENT
    && $eventsAfterSend[0]['qso_id'] === 701
    && $eventsAfterSend[0]['callsign'] === 'DL7LOG'
    && $eventsAfterSend[0]['created_at'] !== ''
    && !str_contains(json_encode($eventsAfterSend), $logToken1)
    && !str_contains(json_encode($eventsAfterSend), '/bestaetigen/')
    && !str_contains(json_encode($eventsAfterSend), 'secret-mail-701@example.org')
    && !str_contains(json_encode($eventsAfterSend), 'wl2_supersecret_token_xyz')
    && !str_contains(json_encode($eventsAfterSend), 'smtp_secret_password_xyz'),
    'Erfolgreicher Versand wird mit UTC-Zeitpunkt, Rufzeichen und QSO-Bezug ohne Secrets/Tokens protokolliert'
);

// 3. Ungültiger Upload darf weder Antwort noch Wavelog-Bestätigung protokollieren
$badLogUpload = tempnam(sys_get_temp_dir(), 'qsl-log-bad');
file_put_contents($badLogUpload, 'kein-bild-inhalt');
$logApp->handle('POST', '/bestaetigen/' . $logToken1, [], [], [
    'card' => [
        'name' => 'kaputt.txt',
        'type' => 'text/plain',
        'tmp_name' => $badLogUpload,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($badLogUpload),
    ],
]);
@unlink($badLogUpload);
check(
    count($logApp->store->listEventLogs()) === 1,
    'Ungültiger Upload erzeugt keinen Protokolleintrag für Antwort oder Wavelog-Bestätigung'
);

// 4. Fehlgeschlagener Wavelog-PATCH darf nicht als in Wavelog bestätigt gelten
$logFake->failNextPatchError = 'Wavelog 502 Bad Gateway';
$logApp->handle('POST', '/bestaetigen/' . $logToken1);
$eventsAfterFailedPatch = $logApp->store->listEventLogs();
check(
    count($eventsAfterFailedPatch) === 2
    && $eventsAfterFailedPatch[0]['event_type'] === Store::EVENT_REPLY_RECEIVED
    && $eventsAfterFailedPatch[1]['event_type'] === Store::EVENT_CARD_SENT
    && $logApp->store->listEventLogs(Store::EVENT_WAVELOG_CONFIRMED) === [],
    'Fehlgeschlagener Wavelog-PATCH protokolliert kein wavelog_confirmed, hält aber die eingegangene Antwort fest'
);

// 5. Erfolgreiche Bestätigung mit Karten-Upload + erfolgreichem Wavelog-PATCH (qsl_rcvd=Y)
$goodLogUpload = tempnam(sys_get_temp_dir(), 'qsl-log-good');
file_put_contents($goodLogUpload, pngBytes(120, 80));
$logApp->handle('POST', '/bestaetigen/' . $logToken1, [], [], [
    'card' => [
        'name' => 'dl7log-card.png',
        'type' => 'image/png',
        'tmp_name' => $goodLogUpload,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($goodLogUpload),
    ],
]);
@unlink($goodLogUpload);
$eventsAfterConfirm = $logApp->store->listEventLogs();
check(
    count($eventsAfterConfirm) === 4
    && $eventsAfterConfirm[0]['event_type'] === Store::EVENT_WAVELOG_CONFIRMED
    && $eventsAfterConfirm[1]['event_type'] === Store::EVENT_REPLY_RECEIVED
    && $eventsAfterConfirm[2]['event_type'] === Store::EVENT_REPLY_RECEIVED
    && $eventsAfterConfirm[3]['event_type'] === Store::EVENT_CARD_SENT
    && $eventsAfterConfirm[0]['id'] > $eventsAfterConfirm[1]['id']
    && $eventsAfterConfirm[1]['id'] > $eventsAfterConfirm[3]['id'],
    'Erfolgreicher Wavelog-PATCH protokolliert wavelog_confirmed und liefert neueste Einträge zuerst'
);

// 6. Zweiter leerer Klick auf bereits bestätigter Karte erzeugt keine Duplikate
$logApp->handle('POST', '/bestaetigen/' . $logToken1);
check(
    count($logApp->store->listEventLogs()) === 4,
    'Wiederholtes Absenden ohne neuen Upload auf bereits bestätigter Karte erzeugt keine doppelten Protokolleinträge'
);

// 7. Protokollseite /protokoll zeigt UTC-Zeiten, neueste zuerst, Filter und keine Secrets/Tokens
$protoPage = $logApp->handle('GET', '/protokoll', ['station_id' => '1']);
$posWavelog = strpos($protoPage->body, 'In Wavelog bestätigt</span>');
$posReply = strpos($protoPage->body, 'Antwort eingegangen</span>');
$posSent = strpos($protoPage->body, 'Karte verschickt</span>');
$protoFiltered = $logApp->handle('GET', '/protokoll', ['station_id' => '1', 'event' => Store::EVENT_WAVELOG_CONFIRMED]);
check(
    $protoPage->status === 200
    && str_contains($protoPage->body, 'Zeitpunkt (UTC)')
    && (bool) preg_match('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC/', $protoPage->body)
    && $posWavelog !== false && $posReply !== false && $posSent !== false
    && $posWavelog < $posReply && $posReply < $posSent
    && str_contains($protoPage->body, 'DL7LOG')
    && str_contains($protoPage->body, 'QSO #701')
    && str_contains($protoPage->body, '<img class="brand-logo" src="/app-logo" alt="QSL-Mail">')
    && !str_contains($protoPage->body, $logToken1)
    && !str_contains($protoPage->body, '/bestaetigen/')
    && !str_contains($protoPage->body, 'secret-mail-701@example.org')
    && !str_contains($protoPage->body, 'wl2_supersecret_token_xyz')
    && !str_contains($protoPage->body, 'smtp_secret_password_xyz')
    && $protoFiltered->status === 200
    && str_contains($protoFiltered->body, 'In Wavelog bestätigt</span>')
    && !str_contains($protoFiltered->body, 'Karte verschickt</span>'),
    'Protokollseite /protokoll zeigt neueste Einträge zuerst in UTC, unterstützt Filterung und gibt keine Tokens/Secrets aus'
);

// 8. Die Protokollseite liest nur die angezeigte Seite, das QSO kommt aus derselben Abfrage
for ($pageLog = 1; $pageLog <= 25; $pageLog++) {
    $qsoId = 800 + $pageLog;
    $logApp->store->createSend($qsoId, 1, 'DL' . $pageLog . 'PG', 'page@example.org', null, 'x', ['id' => $qsoId, 'call' => 'DL' . $pageLog . 'PG', 'dxcc' => '230', 'country' => 'FEDERAL REPUBLIC OF GERMANY'], '', '', null, Store::STATUS_SENT, '', null, null, '');
    $logApp->store->logEvent(Store::EVENT_CARD_SENT, $qsoId, 1, 'DL' . $pageLog . 'PG', 'Seite ' . $pageLog, 'Seite', sprintf('2026-02-%02dT10:00:00+00:00', $pageLog));
}
$allLog = $logApp->store->listEventLogs();
$pageTwo = $logApp->handle('GET', '/protokoll', ['station_id' => '1', 'per_page' => '10', 'page' => '2']);
$pageFiltered = $logApp->handle('GET', '/protokoll', ['station_id' => '1', 'event' => Store::EVENT_CARD_SENT, 'per_page' => '10', 'page' => '3']);
$pageTooFar = $logApp->handle('GET', '/protokoll', ['station_id' => '1', 'per_page' => '10', 'page' => '99']);
$storePage = $logApp->store->listEventLogPage(null, 10, 10);
$sentOnly = array_values(array_filter($allLog, static fn(array $row): bool => $row['event_type'] === Store::EVENT_CARD_SENT));
$pageTwoIds = array_map(static fn(array $row): int => (int) $row['qso_id'], array_slice($allLog, 10, 10));
$pageOneIds = array_map(static fn(array $row): int => (int) $row['qso_id'], array_slice($allLog, 0, 10));
$filterPageIds = array_map(static fn(array $row): int => (int) $row['qso_id'], array_slice($sentOnly, 20, 10));
$lastPageIds = array_map(static fn(array $row): int => (int) $row['qso_id'], array_slice($allLog, -9));
$showsOnly = static function (string $body, array $wanted, array $hidden): bool {
    foreach ($wanted as $qsoId) {
        if (!str_contains($body, 'QSO #' . $qsoId)) {
            return false;
        }
    }
    foreach ($hidden as $qsoId) {
        if (str_contains($body, 'QSO #' . $qsoId)) {
            return false;
        }
    }
    return true;
};
check(
    count($allLog) === 29
    && $pageTwo->status === 200
    && substr_count($pageTwo->body, 'class="nowrap log-time"') === 10
    && $showsOnly($pageTwo->body, $pageTwoIds, array_values(array_diff($pageOneIds, $pageTwoIds)))
    && str_contains($pageTwo->body, 'Zeile 11–20 von 29 (Seite 2 von 3)')
    && str_contains($pageTwo->body, 'class="origin-flag"')
    && count($storePage) === 10
    && array_map(static fn(array $row): int => $row['qso_id'], $storePage) === $pageTwoIds
    && ($storePage[0]['qso']['id'] ?? 0) === $pageTwoIds[0]
    && $pageFiltered->status === 200
    && substr_count($pageFiltered->body, 'Karte verschickt</span>') === count($filterPageIds)
    && !str_contains($pageFiltered->body, 'Antwort eingegangen</span>')
    && $showsOnly($pageFiltered->body, $filterPageIds, [])
    && $pageTooFar->status === 200
    && substr_count($pageTooFar->body, 'class="nowrap log-time"') === 9
    && $showsOnly($pageTooFar->body, $lastPageIds, [701]),
    'Protokollseite lädt nur die angezeigte Seite samt QSO, Filter und Blättern bleiben gleich'
);

// ---------------------------------------------------------------------------
// Anmeldung und Benutzerverwaltung (Modus local)
// ---------------------------------------------------------------------------

function setCookieHeader(Response $response, string $name): ?string
{
    foreach ($response->cookies as $cookie) {
        if (str_starts_with($cookie, $name . '=')) {
            return $cookie;
        }
    }
    return null;
}

function setCookieValue(Response $response, string $name): ?string
{
    $header = setCookieHeader($response, $name);
    return $header === null ? null : substr(explode(';', $header, 2)[0], strlen($name) + 1);
}

function csrfFrom(string $html): string
{
    preg_match('/name="csrf_token" value="([^"]*)"/', $html, $match);
    return html_entity_decode($match[1] ?? '', ENT_QUOTES, 'UTF-8');
}

/** @return array{0:Response,1:?string} Login response and the new session cookie value. */
function loginAs(Application $app, string $username, string $password, string $weiter = '/', bool $remember = false): array
{
    $form = $app->handle('GET', '/anmelden', ['weiter' => $weiter]);
    $loginCsrf = (string) setCookieValue($form, Auth::LOGIN_CSRF_COOKIE);
    $response = $app->handle(
        'POST',
        '/anmelden',
        [],
        ['csrf_token' => $loginCsrf, 'username' => $username, 'password' => $password, 'weiter' => $weiter] + ($remember ? ['remember' => '1'] : []),
        [],
        null,
        [Auth::LOGIN_CSRF_COOKIE => $loginCsrf],
    );
    return [$response, setCookieValue($response, Auth::SESSION_COOKIE)];
}

check(
    Config::normalizeAuthMode('') === Auth::MODE_OFF
    && Config::normalizeAuthMode(' LOCAL ') === Auth::MODE_LOCAL
    && Config::normalizeAuthMode('wavelog') === Auth::MODE_WAVELOG
    && Config::normalizeAuthMode('an') === Auth::MODE_LOCAL,
    'Auth-Modus: leer bedeutet off, unbekannte Werte schalten den Schutz ein (local)'
);
check(
    (new Config())->authMode === Auth::MODE_OFF && $app->auth === null
    && $page->status === 200 && !str_contains($page->body, '/abmelden')
    && !str_contains($page->body, 'class="header-user"') && !str_contains($page->body, 'fa-user'),
    'Standard ist auth mode off: Betreiberseiten bleiben ohne Anmeldung erreichbar, ohne Abmelden-Eintrag und ohne Rufzeichen im Header'
);
$exampleToml = (string) file_get_contents(QSLMAIL_ROOT . '/config.example.toml');
check(
    str_contains($exampleToml, '[auth]') && str_contains($exampleToml, 'mode = "off"') && str_contains($exampleToml, 'QSLMAIL_AUTH_MODE'),
    'config.example.toml dokumentiert [auth] mode mit Standard off'
);
$cfgAuthApp = new Application(new Config(dataDir: tempDir(), authMode: 'local'));
check(
    $cfgAuthApp->auth instanceof Auth && $cfgAuthApp->auth->mode === Auth::MODE_LOCAL
    && $cfgAuthApp->handle('GET', '/')->status === 303,
    'Config mit authMode local schaltet den Zugriffsschutz in der Anwendung ein'
);

$authEnv = new Harness(sampleQso());
$authApp = $authEnv->app;
$authApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['42']]));
preg_match('#/bestaetigen/([A-Za-z0-9_-]+)#', (string) ($authEnv->sent[0]['text'] ?? ''), $authTokenMatch);
$authToken = $authTokenMatch[1] ?? '';
$authNow = 1_800_000_000;
$authApp->auth = new Auth($authApp->store, Auth::MODE_LOCAL, static function () use (&$authNow): int {
    return $authNow;
});
$sentBefore = count($authEnv->sent);

$protectedGets = [
    '/', '/index.php', '/erhaltene-karten', '/vorlagen', '/vorlagen/export', '/kartendesign', '/kartendesigner', '/protokoll', '/handbuch', '/design/1', '/kartendesign/bild',
    '/vorschau/42', '/vorschau/42/karte', '/bestaetigen/vorschau', '/bestaetigen/vorschau/karte',
    '/benutzer', '/konto', '/hinweistexte', '/benachrichtigung', '/gibt-es-nicht',
];
$unprotected = [];
foreach ($protectedGets as $protectedPath) {
    $resp = $authApp->handle('GET', $protectedPath);
    if ($resp->status !== 303 || !str_starts_with($resp->headers['Location'] ?? '', '/anmelden')) {
        $unprotected[] = $protectedPath;
    }
}
check($unprotected === [], 'Ohne Anmeldung leiten alle Betreiberseiten inklusive /bestaetigen/vorschau zur Anmeldung um' . ($unprotected !== [] ? ': ' . implode(', ', $unprotected) : ''));
$redirectWithQuery = $authApp->handle('GET', '/protokoll', ['station_id' => '1']);
check(
    ($redirectWithQuery->headers['Location'] ?? '') === '/anmelden?weiter=' . rawurlencode('/protokoll?station_id=1')
    && ($redirectWithQuery->headers['Cache-Control'] ?? '') === 'no-store',
    'Umleitung merkt sich die angefragte Seite und ist nicht cachebar'
);

$protectedPosts = [
    '/senden', '/kartenfelder', '/kartendesign/hochladen', '/kartendesign/umbenennen', '/kartendesign/entfernen',
    '/kartendesign/kopie-loeschen', '/kartendesign/vorgabe',
    '/kartendesigner/speichern', '/kartendesigner/zuruecksetzen', '/kartendesigner/logo',
    '/vorlagen/speichern', '/vorlagen/loeschen', '/vorlagen/dank', '/vorlagen/import', '/erhaltene-karten/aktion',
    '/erhaltene-karten/status', '/bestaetigen/vorschau', '/abmelden', '/benutzer/anlegen', '/konto/passwort', '/konto/qth',
    '/anfragen/automatik', '/anfragen/system', '/anfragen/teaser', '/anfragen/senden', '/anfragen/ablehnen', '/hinweistexte', '/benachrichtigung',
];
$openPosts = [];
foreach ($protectedPosts as $protectedPath) {
    $resp = $authApp->handle('POST', $protectedPath, [], ['station_id' => '1', 'qso_id' => ['42'], 'username' => 'eve', 'role' => 'admin']);
    if ($resp->status !== 403) {
        $openPosts[] = $protectedPath;
    }
}
check(
    $openPosts === [] && count($authEnv->sent) === $sentBefore && $authApp->store->countUsers() === 0,
    'Ohne Anmeldung lehnen alle Betreiber-POSTs mit 403 ab und ändern nichts' . ($openPosts !== [] ? ': ' . implode(', ', $openPosts) : '')
);

$pubConfirm = $authApp->handle('GET', '/bestaetigen/' . $authToken);
$pubCard = $authApp->handle('GET', '/bestaetigen/' . $authToken . '/karte');
$pubLogo = $authApp->handle('GET', '/logo');
$pubAppLogo = $authApp->handle('GET', '/app-logo');
$pubCss = $authApp->handle('GET', '/static/app.css');
$pubFavicon = $authApp->handle('GET', '/favicon.ico');
$pubUploadPath = tempnam(sys_get_temp_dir(), 'qsl');
file_put_contents($pubUploadPath, pngBytes());
$pubConfirmPost = $authApp->handle('POST', '/bestaetigen/' . $authToken, [], [], [
    'card' => ['name' => 'karte.png', 'type' => 'image/png', 'tmp_name' => $pubUploadPath, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pubUploadPath)],
]);
$pubUpload = $authApp->handle('GET', '/uploads/' . $authToken);
check(
    $authToken !== ''
    && $pubConfirm->status === 200 && str_contains($pubConfirm->body, 'Empfang bestätigen')
    && $pubCard->status === 200 && ($pubCard->headers['Content-Type'] ?? '') === 'image/png'
    && $pubLogo->status === 200 && $pubAppLogo->status === 200 && $pubCss->status === 200
    && $pubFavicon->status === 200 && str_contains($pubConfirm->body, $faviconTag)
    && $pubConfirmPost->status === 200 && str_contains($pubConfirmPost->body, 'Empfang bestätigt')
    && $pubUpload->status === 200 && ($pubUpload->headers['Content-Type'] ?? '') === 'image/png',
    'Öffentlich ohne Anmeldung: Bestätigungsseite mit Token (GET und POST), Kartenbild, Upload, Logo und Stylesheet'
);
check(
    $pubConfirm->cookies === [] && $pubConfirmPost->cookies === [] && !str_contains($pubConfirm->body, 'csrf_token')
    && !str_contains($pubConfirm->body, '/abmelden') && !isset($pubConfirm->headers['Cache-Control']),
    'Öffentliche Seiten setzen keine Cookies und zeigen keine Betreiberelemente'
);
@unlink($pubUploadPath);

$loginPage = $authApp->handle('GET', '/anmelden');
$loginCsrfHeader = (string) setCookieHeader($loginPage, Auth::LOGIN_CSRF_COOKIE);
check(
    $loginPage->status === 200 && str_contains($loginPage->body, 'Anmelden')
    && str_contains($loginPage->body, 'bootstrap.min.css') && str_contains($loginPage->body, 'php bin/benutzer.php admin-anlegen')
    && csrfFrom($loginPage->body) === setCookieValue($loginPage, Auth::LOGIN_CSRF_COOKIE)
    && str_contains($loginCsrfHeader, 'HttpOnly') && str_contains($loginCsrfHeader, 'Secure') && str_contains($loginCsrfHeader, 'SameSite=Lax')
    && !str_contains($loginPage->body, '>Registrieren<')
    && !str_contains($loginPage->body, 'id="seitenhilfe"')
    && !str_contains($loginPage->body, 'Hilfe zu dieser Seite')
    && str_contains($loginPage->body, 'class="auth-brand"')
    && str_contains($loginPage->body, 'class="brand-logo auth-brand-logo" src="/app-logo"')
    && str_contains($loginPage->body, 'class="auth-brand-name">QSL-Mail</p>')
    && strpos($loginPage->body, 'class="auth-brand"') < strpos($loginPage->body, 'class="panel card"')
    && str_contains($loginPage->body, 'Benutzername')
    && str_contains($loginPage->body, 'Passwort')
    && substr_count($loginPage->body, 'class="auth-field-icon"') === 2
    && str_contains($loginPage->body, 'name="username"')
    && str_contains($loginPage->body, 'name="password"')
    && str_contains($loginPage->body, 'class="help-tip"')
    && str_contains($loginPage->body, 'Der API-Token ist für die Anmeldung nicht nötig'),
    'Anmeldeseite zeigt Logo und Namen über der Karte, beschriftete Felder mit Icons, ohne Seitenhilfe'
);
$forgotIconPage = $authApp->handle('GET', '/passwort-vergessen');
check(
    $forgotIconPage->status === 200
    && str_contains($forgotIconPage->body, 'Benutzername')
    && substr_count($forgotIconPage->body, 'class="auth-field-icon"') === 1
    && str_contains($forgotIconPage->body, 'name="username"'),
    'Passwort vergessen behält die Beschriftung und zeigt das Personen-Icon im Feld'
);

$adminId = $authApp->store->createUser('Admin', LocalUserDirectory::hashPassword('admin-passwort-123'), AuthUser::ROLE_ADMIN, false);
[$noCsrfLogin] = [$authApp->handle('POST', '/anmelden', [], ['username' => 'Admin', 'password' => 'admin-passwort-123'])];
$wrongCsrfLogin = $authApp->handle(
    'POST', '/anmelden', [], ['csrf_token' => 'falsch', 'username' => 'Admin', 'password' => 'admin-passwort-123'], [], null,
    [Auth::LOGIN_CSRF_COOKIE => 'richtig-aber-anders'],
);
check(
    $noCsrfLogin->status === 403 && $wrongCsrfLogin->status === 403
    && setCookieValue($noCsrfLogin, Auth::SESSION_COOKIE) === null && setCookieValue($wrongCsrfLogin, Auth::SESSION_COOKIE) === null,
    'Anmeldung ohne oder mit falschem CSRF-Token wird mit 403 abgelehnt'
);

[$badLogin, $badCookie] = loginAs($authApp, 'Admin', 'falsches-passwort');
[$unknownLogin] = loginAs($authApp, 'niemand', 'falsches-passwort');
check(
    $badLogin->status === 200 && $badCookie === null
    && str_contains($badLogin->body, 'Benutzername oder Passwort ist falsch.')
    && str_contains($unknownLogin->body, 'Benutzername oder Passwort ist falsch.'),
    'Falsches Passwort und unbekannter Benutzer liefern dieselbe Fehlermeldung ohne Sitzung'
);

[$adminLogin, $adminCookie] = loginAs($authApp, 'admin', 'admin-passwort-123', '/protokoll?station_id=1');
$sessionHeader = (string) setCookieHeader($adminLogin, Auth::SESSION_COOKIE);
check(
    $adminLogin->status === 303 && ($adminLogin->headers['Location'] ?? '') === '/protokoll?station_id=1'
    && is_string($adminCookie) && strlen($adminCookie) === 43,
    'Anmeldung (Benutzername ohne Groß-/Kleinschreibung) leitet zur gemerkten Seite weiter'
);
check(
    str_contains($sessionHeader, 'Path=/;') && str_contains($sessionHeader, 'HttpOnly') && str_contains($sessionHeader, 'Secure')
    && str_contains($sessionHeader, 'SameSite=Lax') && str_contains($sessionHeader, 'Max-Age=43200'),
    'Sitzungs-Cookie ist HttpOnly, Secure, SameSite=Lax und gilt 12 Stunden'
);
$sessionRow = $authApp->store->findSession(hash('sha256', (string) $adminCookie), $authNow);
check(
    $sessionRow !== null && $sessionRow['expires_at'] === $authNow + 43200
    && $authApp->store->findSession((string) $adminCookie, $authNow) === null,
    'Sitzung liegt in SQLite nur als Hash des Cookie-Werts, Ablauf nach 12 Stunden'
);
$adminCookies = [Auth::SESSION_COOKIE => $adminCookie];
$evilRedirect = loginAs($authApp, 'Admin', 'admin-passwort-123', '//evil.example/');
check(
    ($evilRedirect[0]->headers['Location'] ?? '') === '/'
    && Application::safeReturnPath('https://evil.example') === '/'
    && Application::safeReturnPath('/\\evil.example') === '/'
    && Application::safeReturnPath('/vorlagen?id=2') === '/vorlagen?id=2',
    'Weiterleitung nach der Anmeldung nur auf interne Pfade'
);

$adminHome = $authApp->handle('GET', '/', [], [], [], null, $adminCookies);
$adminCsrf = csrfFrom($adminHome->body);
check(
    $adminHome->status === 200 && str_contains($adminHome->body, 'DL1ABC')
    && str_contains($adminHome->body, 'Abmelden (<span class="username">Admin</span>)') && str_contains($adminHome->body, '/benutzer')
    && str_contains($adminHome->body, '/konto') && $adminCsrf === ($sessionRow['csrf_token'] ?? null)
    && ($adminHome->headers['Cache-Control'] ?? '') === 'no-store' && ($adminHome->headers['X-Frame-Options'] ?? '') === 'DENY',
    'Angemeldet: Übersicht mit Abmelden, Benutzer und Konto im Menü, nicht cachebar'
);
$headerUser = static function (string $html): string {
    return preg_match('/<p class="header-user"[^>]*>.*?<\/p>/s', $html, $match) === 1 ? $match[0] : '';
};
$adminHeader = $headerUser($adminHome->body);
$adminHandbook = $authApp->handle('GET', '/handbuch', [], [], [], null, $adminCookies);
$adminAccount = $authApp->handle('GET', '/konto', [], [], [], null, $adminCookies);
check(
    str_contains($adminHeader, 'class="header-user-icon fa-user"')
    && str_contains($adminHeader, 'viewBox="0 0 448 512"')
    && !str_contains($adminHome->body, 'wavelog_icon_only_')
    && str_contains($adminHeader, '<span class="callsign">Admin</span>')
    && !str_contains($adminHeader, 'DO4XY')
    && str_contains($adminHandbook->body, $adminHeader)
    && str_contains($adminAccount->body, $adminHeader)
    && !str_contains($loginPage->body, 'class="header-user"')
    && !str_contains($pubConfirm->body, 'class="header-user"'),
    'Angemeldet zeigt der Header das Font-Awesome-Icon fa-user und den Anmeldenamen, nicht die gewählte Stations-ID'
);

$formPages = [
    '/' => ['/senden'],
    '/erhaltene-karten' => ['/erhaltene-karten/aktion'],
    '/vorlagen' => ['/vorlagen/speichern', '/vorlagen/dank', '/vorlagen/import'],
    '/kartendesign' => ['/kartendesign/hochladen', '/kartendesign/umbenennen', '/kartendesign/entfernen', '/kartendesign/vorgabe'],
    '/bestaetigen/vorschau' => ['/bestaetigen/vorschau'],
    '/benutzer' => ['/benutzer/anlegen'],
    '/konto' => ['/konto/passwort'],
    '/benachrichtigung' => ['/benachrichtigung'],
];
$formsWithoutCsrf = [];
foreach ($formPages as $formPage => $actions) {
    $html = $authApp->handle('GET', $formPage, ['station_id' => '1'], [], [], null, $adminCookies)->body;
    preg_match_all('#<form\b[^>]*method="post"[^>]*>(.*?)</form>#si', $html, $forms, PREG_SET_ORDER);
    foreach ($forms as $form) {
        if (!str_contains($form[1], 'name="csrf_token" value="' . $adminCsrf . '"')) {
            $formsWithoutCsrf[] = $formPage;
        }
    }
    foreach ($actions as $action) {
        if (preg_match('#action="' . preg_quote($action, '#') . '["?]#', $html) !== 1) {
            $formsWithoutCsrf[] = $formPage . ' (Formular ' . $action . ' fehlt)';
        }
    }
}
$operatorTpl = (string) file_get_contents(QSLMAIL_ROOT . '/templates/operator.php');
$receivedTpl = (string) file_get_contents(QSLMAIL_ROOT . '/templates/received_cards.php');
check(
    $formsWithoutCsrf === []
    && substr_count($operatorTpl, "body.set('csrf_token'") === 1 && substr_count($receivedTpl, "body.set('csrf_token'") === 1,
    'Alle POST-Formulare der Betreiberseiten und beide Autosave-Requests senden das CSRF-Token' . ($formsWithoutCsrf !== [] ? ': ' . implode(', ', array_unique($formsWithoutCsrf)) : '')
);

$noCsrfSend = $authApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['42']]), [], null, $adminCookies);
$wrongCsrfSend = $authApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['42'], 'csrf_token' => 'x']), [], null, $adminCookies);
$wrongCsrfLogout = $authApp->handle('POST', '/abmelden', [], ['csrf_token' => 'x'], [], null, $adminCookies);
check(
    $noCsrfSend->status === 403 && $wrongCsrfSend->status === 403 && str_contains($wrongCsrfSend->body, 'Sicherheitstoken')
    && $wrongCsrfLogout->status === 403 && count($authEnv->sent) === $sentBefore
    && $authApp->store->findSession(hash('sha256', (string) $adminCookie), $authNow) !== null,
    'Betreiber-POST und Abmelden ohne gültiges CSRF-Token werden mit 403 abgelehnt'
);
$csrfSave = $authApp->handle('POST', '/kartenfelder', [], [
    'csrf_token' => $adminCsrf, 'station_id' => '1', 'ajax' => '1', 'card_present' => ['42' => '1'], 'comment' => ['42' => 'Mit Token'],
], [], null, $adminCookies);
check($csrfSave->status === 200, 'Betreiber-POST mit gültigem CSRF-Token wird ausgeführt');

$createOp = $authApp->handle('POST', '/benutzer/anlegen', [], [
    'csrf_token' => $adminCsrf, 'username' => 'op1', 'role' => 'operator', 'password' => 'start-passwort-1', 'password_repeat' => 'start-passwort-1',
], [], null, $adminCookies);
$createDup = $authApp->handle('POST', '/benutzer/anlegen', [], [
    'csrf_token' => $adminCsrf, 'username' => 'OP1', 'role' => 'operator', 'password' => 'start-passwort-1', 'password_repeat' => 'start-passwort-1',
], [], null, $adminCookies);
$createShort = $authApp->handle('POST', '/benutzer/anlegen', [], [
    'csrf_token' => $adminCsrf, 'username' => 'op2', 'role' => 'operator', 'password' => 'kurz', 'password_repeat' => 'kurz',
], [], null, $adminCookies);
$createBadName = $authApp->handle('POST', '/benutzer/anlegen', [], [
    'csrf_token' => $adminCsrf, 'username' => '<script>', 'role' => 'operator', 'password' => 'start-passwort-1', 'password_repeat' => 'start-passwort-1',
], [], null, $adminCookies);
$op = $authApp->store->getUserByUsername('op1');
check(
    ($createOp->headers['Location'] ?? '') === '/benutzer?hinweis=angelegt'
    && ($createDup->headers['Location'] ?? '') === '/benutzer?fehler=vergeben'
    && ($createShort->headers['Location'] ?? '') === '/benutzer?fehler=passwortregel'
    && ($createBadName->headers['Location'] ?? '') === '/benutzer?fehler=benutzername'
    && $op !== null && $op['role'] === 'operator' && $op['must_change_password'] === true
    && str_starts_with($op['password_hash'], '$') && !str_contains($op['password_hash'], 'start-passwort-1')
    && $authApp->store->countUsers() === 2,
    'Admin legt Betreiber mit gehashtem Startpasswort an; Duplikate, kurze Passwörter und ungültige Namen werden abgelehnt'
);

[$opLogin, $opCookie] = loginAs($authApp, 'op1', 'start-passwort-1', '/protokoll');
$opCookies = [Auth::SESSION_COOKIE => $opCookie];
$opForced = $authApp->handle('GET', '/protokoll', [], [], [], null, $opCookies);
$opForcedPost = $authApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['42']]), [], null, $opCookies);
$opAccount = $authApp->handle('GET', '/konto', [], [], [], null, $opCookies);
$opCsrf = csrfFrom($opAccount->body);
check(
    ($opLogin->headers['Location'] ?? '') === '/konto'
    && ($opForced->headers['Location'] ?? '') === '/konto' && $opForcedPost->status === 403
    && $opAccount->status === 200 && str_contains($opAccount->body, 'eigenes Passwort festlegen'),
    'Neuer Benutzer muss vor allen anderen Seiten ein eigenes Passwort festlegen'
);
$opWrongCurrent = $authApp->handle('POST', '/konto/passwort', [], [
    'csrf_token' => $opCsrf, 'current_password' => 'falsch-falsch-1', 'new_password' => 'eigenes-passwort-1', 'new_password_repeat' => 'eigenes-passwort-1',
], [], null, $opCookies);
$opMismatch = $authApp->handle('POST', '/konto/passwort', [], [
    'csrf_token' => $opCsrf, 'current_password' => 'start-passwort-1', 'new_password' => 'eigenes-passwort-1', 'new_password_repeat' => 'eigenes-passwort-2',
], [], null, $opCookies);
$opChange = $authApp->handle('POST', '/konto/passwort', [], [
    'csrf_token' => $opCsrf, 'current_password' => 'start-passwort-1', 'new_password' => 'eigenes-passwort-1', 'new_password_repeat' => 'eigenes-passwort-1',
], [], null, $opCookies);
$opAfter = $authApp->handle('GET', '/protokoll', [], [], [], null, $opCookies);
$opUsers = $authApp->handle('GET', '/benutzer', [], [], [], null, $opCookies);
$opUsersPost = $authApp->handle('POST', '/benutzer/anlegen', [], [
    'csrf_token' => $opCsrf, 'username' => 'op9', 'role' => 'admin', 'password' => 'start-passwort-9', 'password_repeat' => 'start-passwort-9',
], [], null, $opCookies);
check(
    ($opWrongCurrent->headers['Location'] ?? '') === '/konto?fehler=aktuelles-passwort'
    && ($opMismatch->headers['Location'] ?? '') === '/konto?fehler=wiederholung'
    && ($opChange->headers['Location'] ?? '') === '/konto?hinweis=passwort-geaendert'
    && $opAfter->status === 200 && !str_contains($opAfter->body, 'href="/benutzer')
    && $authApp->store->getUserByUsername('op1')['must_change_password'] === false,
    'Eigenes Passwort ändern prüft das aktuelle Passwort und die Wiederholung, danach sind die Seiten frei'
);
check(
    $opUsers->status === 403 && $opUsersPost->status === 403 && $authApp->store->getUserByUsername('op9') === null,
    'Betreiber bekommt für /benutzer und Benutzeraktionen 403'
);

$selfDemote = $authApp->handle('POST', '/benutzer/rolle', [], ['csrf_token' => $adminCsrf, 'user_id' => (string) $adminId, 'role' => 'operator'], [], null, $adminCookies);
$selfDelete = $authApp->handle('POST', '/benutzer/loeschen', [], ['csrf_token' => $adminCsrf, 'user_id' => (string) $adminId], [], null, $adminCookies);
$selfDeactivate = $authApp->handle('POST', '/benutzer/status', [], ['csrf_token' => $adminCsrf, 'user_id' => (string) $adminId, 'active' => '0'], [], null, $adminCookies);
check(
    ($selfDemote->headers['Location'] ?? '') === '/benutzer?fehler=selbst' && ($selfDelete->headers['Location'] ?? '') === '/benutzer?fehler=selbst'
    && ($selfDeactivate->headers['Location'] ?? '') === '/benutzer?fehler=selbst'
    && $authApp->store->countActiveAdmins() === 1,
    'Admin kann sich nicht selbst herabstufen, deaktivieren oder löschen; der letzte Admin bleibt'
);

$opId = (string) $op['id'];
$reset = $authApp->handle('POST', '/benutzer/passwort', [], [
    'csrf_token' => $adminCsrf, 'user_id' => $opId, 'password' => 'reset-passwort-1', 'password_repeat' => 'reset-passwort-1',
], [], null, $adminCookies);
$opAfterReset = $authApp->handle('GET', '/protokoll', [], [], [], null, $opCookies);
[$opResetLogin] = loginAs($authApp, 'op1', 'reset-passwort-1');
check(
    ($reset->headers['Location'] ?? '') === '/benutzer?hinweis=passwort'
    && $opAfterReset->status === 303 && str_starts_with($opAfterReset->headers['Location'] ?? '', '/anmelden')
    && ($opResetLogin->headers['Location'] ?? '') === '/konto',
    'Passwort-Reset durch den Admin beendet die Sitzungen des Benutzers und verlangt ein neues eigenes Passwort'
);

$promote = $authApp->handle('POST', '/benutzer/rolle', [], ['csrf_token' => $adminCsrf, 'user_id' => $opId, 'role' => 'admin'], [], null, $adminCookies);
$demote = $authApp->handle('POST', '/benutzer/rolle', [], ['csrf_token' => $adminCsrf, 'user_id' => $opId, 'role' => 'operator'], [], null, $adminCookies);
$badRole = $authApp->handle('POST', '/benutzer/rolle', [], ['csrf_token' => $adminCsrf, 'user_id' => $opId, 'role' => 'root'], [], null, $adminCookies);
check(
    ($promote->headers['Location'] ?? '') === '/benutzer?hinweis=rolle' && ($demote->headers['Location'] ?? '') === '/benutzer?hinweis=rolle'
    && ($badRole->headers['Location'] ?? '') === '/benutzer?fehler=rolle'
    && $authApp->store->getUserByUsername('op1')['role'] === 'operator',
    'Admin ändert Rollen; unbekannte Rollen werden abgelehnt'
);

[, $opCookie2] = loginAs($authApp, 'op1', 'reset-passwort-1');
$deactivate = $authApp->handle('POST', '/benutzer/status', [], ['csrf_token' => $adminCsrf, 'user_id' => $opId, 'active' => '0'], [], null, $adminCookies);
$deactivatedSession = $authApp->handle('GET', '/konto', [], [], [], null, [Auth::SESSION_COOKIE => $opCookie2]);
[$deactivatedLogin, $deactivatedCookie] = loginAs($authApp, 'op1', 'reset-passwort-1');
$reactivate = $authApp->handle('POST', '/benutzer/status', [], ['csrf_token' => $adminCsrf, 'user_id' => $opId, 'active' => '1'], [], null, $adminCookies);
check(
    ($deactivate->headers['Location'] ?? '') === '/benutzer?hinweis=deaktiviert'
    && $deactivatedSession->status === 303 && $deactivatedCookie === null
    && str_contains($deactivatedLogin->body, 'Benutzername oder Passwort ist falsch.')
    && ($reactivate->headers['Location'] ?? '') === '/benutzer?hinweis=aktiviert',
    'Deaktivierte Benutzer verlieren ihre Sitzung und können sich nicht anmelden'
);

$usersPage = $authApp->handle('GET', '/benutzer', [], [], [], null, $adminCookies);
check(
    $usersPage->status === 200 && str_contains($usersPage->body, 'op1') && str_contains($usersPage->body, 'Betreiber')
    && str_contains($usersPage->body, 'Anmeldeprotokoll') && str_contains($usersPage->body, 'Anmeldung fehlgeschlagen')
    && str_contains($usersPage->body, 'Passwort zurückgesetzt')
    && !str_contains($usersPage->body, 'admin-passwort-123') && !str_contains($usersPage->body, 'reset-passwort-1')
    && !str_contains($usersPage->body, '$argon2') && !str_contains($usersPage->body, '$2y$'),
    'Benutzerseite listet Benutzer und Anmeldeprotokoll ohne Passwörter oder Hashes'
);
$loginAfterAdmin = $authApp->handle('GET', '/anmelden');
$registerClosed = $authApp->handle('GET', '/registrieren');
$registerClosedPost = $authApp->handle('POST', '/registrieren', [], ['username' => 'neu1', 'password' => 'eigenes-passwort', 'password_repeat' => 'eigenes-passwort']);
check(
    $loginAfterAdmin->status === 200
    && !str_contains($loginAfterAdmin->body, '>Registrieren<')
    && !str_contains($loginAfterAdmin->body, 'id="seitenhilfe"')
    && !str_contains($loginAfterAdmin->body, 'Der Administrator meldet sich mit dem lokalen Namen')
    && $registerClosed->status === 303 && str_starts_with((string) ($registerClosed->headers['Location'] ?? ''), '/anmelden')
    && $registerClosedPost->status === 303
    && $authApp->store->getUserByUsername('neu1') === null
    && str_contains($usersPage->body, 'id="registrierung"')
    && str_contains($usersPage->body, 'Registrierung auf der Anmeldeseite anbieten')
    && !str_contains($usersPage->body, 'checked'),
    'Ohne Freigabe fehlt der Registrieren-Button, /registrieren bleibt zu, Vorgabe ist aus'
);
$enableReg = $authApp->handle('POST', '/benutzer/registrierung', [], [
    'csrf_token' => csrfFrom($usersPage->body), 'erlaubt' => '1',
], [], null, $adminCookies);
$loginRegOpen = $authApp->handle('GET', '/anmelden');
$registerForm = $authApp->handle('GET', '/registrieren');
check(str_contains($registerForm->body, 'data-help-page="register"'), 'Registrierungsseite hat eine eigene Hilfe');
$registerCsrf = (string) setCookieValue($registerForm, Auth::LOGIN_CSRF_COOKIE);
$registerOk = $authApp->handle('POST', '/registrieren', [], [
    'csrf_token' => $registerCsrf, 'username' => 'neu1', 'password' => 'eigenes-passwort', 'password_repeat' => 'eigenes-passwort',
], [], null, [Auth::LOGIN_CSRF_COOKIE => $registerCsrf]);
$newUser = $authApp->store->getUserByUsername('neu1');
[$newLogin, $newCookie] = loginAs($authApp, 'neu1', 'eigenes-passwort');
check(
    ($enableReg->headers['Location'] ?? '') === '/benutzer?hinweis=registrierung'
    && str_contains($loginRegOpen->body, '>Registrieren<')
    && $registerForm->status === 200 && str_contains($registerForm->body, 'Registrieren')
    && strpos($registerForm->body, 'id="seitenhilfe"') > strpos($registerForm->body, 'auth-form')
    && $registerOk->status === 303 && ($registerOk->headers['Location'] ?? '') === '/anmelden?registriert=1'
    && $newUser !== null && $newUser['role'] === AuthUser::ROLE_OPERATOR && $newUser['must_change_password'] === false
    && $newLogin->status === 303 && is_string($newCookie)
    && !str_contains((string) json_encode($authApp->store->listAuthLog(20)), 'eigenes-passwort'),
    'Eingeschaltete Registrierung legt ein Betreiberkonto mit dem bestehenden Benutzerweg an'
);
$usersAfterReg = $authApp->handle('GET', '/benutzer', [], [], [], null, $adminCookies);
$disableReg = $authApp->handle('POST', '/benutzer/registrierung', [], [
    'csrf_token' => csrfFrom($usersAfterReg->body),
], [], null, $adminCookies);
$loginRegOff = $authApp->handle('GET', '/anmelden');
$registerOffAgain = $authApp->handle('GET', '/registrieren');
check(
    ($disableReg->headers['Location'] ?? '') === '/benutzer?hinweis=registrierung'
    && !str_contains($loginRegOff->body, '>Registrieren<')
    && $registerOffAgain->status === 303 && str_starts_with((string) ($registerOffAgain->headers['Location'] ?? ''), '/anmelden'),
    'Ausgeschaltete Registrierung nimmt Button und direkten Zugang wieder weg'
);
$authLogDump = json_encode($authApp->store->listAuthLog(1000));
$authLogColumns = array_column(
    (new PDO('sqlite:' . $authApp->store->dataDir . '/qslmail.db'))->query('PRAGMA table_info(auth_log)')->fetchAll(PDO::FETCH_ASSOC),
    'name',
);
check(
    !str_contains((string) $authLogDump, 'passwort-1') && !str_contains((string) $authLogDump, 'falsches-passwort')
    && !str_contains((string) $authLogDump, (string) $adminCookie)
    && $authLogColumns === ['id', 'event', 'username', 'detail', 'created_at'],
    'Anmeldeprotokoll speichert keine Passwörter, Cookies oder IP-Adressen'
);

$deleteOp = $authApp->handle('POST', '/benutzer/loeschen', [], ['csrf_token' => $adminCsrf, 'user_id' => $opId], [], null, $adminCookies);
check(
    ($deleteOp->headers['Location'] ?? '') === '/benutzer?hinweis=geloescht' && $authApp->store->getUserByUsername('op1') === null,
    'Admin löscht Benutzer'
);

$throttleApp = (new Harness(sampleQso()))->app;
$throttleNow = 1_800_000_000;
$throttleApp->auth = new Auth($throttleApp->store, Auth::MODE_LOCAL, static function () use (&$throttleNow): int {
    return $throttleNow;
});
$throttleApp->store->createUser('dk0abc', LocalUserDirectory::hashPassword('richtiges-passwort'), AuthUser::ROLE_ADMIN, false);
for ($i = 0; $i < 5; $i++) {
    loginAs($throttleApp, 'dk0abc', 'falsch-' . $i);
}
[$throttled, $throttledCookie] = loginAs($throttleApp, 'dk0abc', 'richtiges-passwort');
$throttleNow += 15 * 60 + 1;
[$afterWindow, $afterWindowCookie] = loginAs($throttleApp, 'dk0abc', 'richtiges-passwort');
check(
    $throttled->status === 429 && $throttledCookie === null && str_contains($throttled->body, 'Zu viele Fehlversuche')
    && $afterWindow->status === 303 && $afterWindowCookie !== null,
    'Nach 5 Fehlversuchen ist die Anmeldung 15 Minuten gesperrt, auch mit richtigem Passwort'
);
for ($i = 0; $i < 50; $i++) {
    $throttleApp->auth->recordFailure('spray-' . $i);
}
[$globalThrottled] = loginAs($throttleApp, 'dk0abc', 'richtiges-passwort');
check($globalThrottled->status === 429, 'Nach 50 Fehlversuchen insgesamt wird die Anmeldung für alle Namen gedrosselt');

$throttleNow += 15 * 60 + 1;
[, $expiryCookie] = loginAs($throttleApp, 'dk0abc', 'richtiges-passwort');
$expiryCookies = [Auth::SESSION_COOKIE => $expiryCookie];
$beforeExpiry = $throttleApp->handle('GET', '/konto', [], [], [], null, $expiryCookies);
$throttleNow += 12 * 3600;
$afterExpiry = $throttleApp->handle('GET', '/konto', [], [], [], null, $expiryCookies);
check(
    $beforeExpiry->status === 200 && $afterExpiry->status === 303 && str_starts_with($afterExpiry->headers['Location'] ?? '', '/anmelden'),
    'Sitzung läuft nach 12 Stunden ab'
);

[, $logoutCookie] = loginAs($throttleApp, 'dk0abc', 'richtiges-passwort');
$logoutCookies = [Auth::SESSION_COOKIE => $logoutCookie];
$logoutCsrf = csrfFrom($throttleApp->handle('GET', '/konto', [], [], [], null, $logoutCookies)->body);
$logout = $throttleApp->handle('POST', '/abmelden', [], ['csrf_token' => $logoutCsrf], [], null, $logoutCookies);
$afterLogout = $throttleApp->handle('GET', '/konto', [], [], [], null, $logoutCookies);
$logoutHeader = (string) setCookieHeader($logout, Auth::SESSION_COOKIE);
check(
    $logout->status === 303 && ($logout->headers['Location'] ?? '') === '/anmelden?abgemeldet=1'
    && str_contains($logoutHeader, 'Max-Age=0') && $afterLogout->status === 303
    && str_contains($throttleApp->handle('GET', '/anmelden', ['abgemeldet' => '1'])->body, 'Erfolgreich abgemeldet.'),
    'Abmelden per POST mit CSRF beendet die Sitzung serverseitig und löscht das Cookie'
);

$idleNow = 1_800_000_000;
$idleApp = (new Harness(sampleQso()))->app;
$idleApp->auth = new Auth($idleApp->store, Auth::MODE_LOCAL, static function () use (&$idleNow): int {
    return $idleNow;
}, null, Config::DEFAULT_MIN_PASSWORD_LENGTH, null, 10);
$idleApp->store->createUser('dk0idle', LocalUserDirectory::hashPassword('richtiges-passwort'), AuthUser::ROLE_ADMIN, false);
[, $idleCookie] = loginAs($idleApp, 'dk0idle', 'richtiges-passwort');
$idleCookies = [Auth::SESSION_COOKIE => $idleCookie];
$idleNow += 9 * 60;
$idleActive = $idleApp->handle('GET', '/konto', [], [], [], null, $idleCookies);
$idleAfterActivity = $idleApp->store->findSession(hash('sha256', (string) $idleCookie), $idleNow);
$idleNow += 9 * 60;
$idleStillActive = $idleApp->handle('GET', '/konto', [], [], [], null, $idleCookies);
$idleNow += 10 * 60;
$idleExpired = $idleApp->handle('GET', '/konto', [], [], [], null, $idleCookies);
$idleLogin = $idleApp->handle('GET', '/anmelden', ['inaktiv' => '1']);
$idleLoginEn = $idleApp->handle('GET', '/anmelden', ['inaktiv' => '1'], [], [], 'en');
[, $idleCookieAgain] = loginAs($idleApp, 'dk0idle', 'richtiges-passwort');
$idleRelogin = $idleApp->handle('GET', '/konto', [], [], [], null, [Auth::SESSION_COOKIE => $idleCookieAgain]);
check(
    $idleActive->status === 200 && ($idleAfterActivity['last_activity_at'] ?? 0) === 1_800_000_000 + 9 * 60
    && $idleStillActive->status === 200
    && $idleExpired->status === 303 && str_starts_with((string) ($idleExpired->headers['Location'] ?? ''), '/anmelden?inaktiv=1')
    && str_contains((string) setCookieHeader($idleExpired, Auth::SESSION_COOKIE), 'Max-Age=0')
    && $idleApp->store->findSession(hash('sha256', (string) $idleCookie), $idleNow) === null
    && str_contains($idleLogin->body, 'Sie wurden wegen Inaktivität abgemeldet.')
    && str_contains($idleLogin->body, 'inaktiv=1')
    && str_contains($idleLoginEn->body, 'You were signed out because of inactivity.')
    && str_contains($idleLoginEn->body, 'inaktiv=1')
    && $idleRelogin->status === 200,
    'Aktivität verlängert die Inaktivitätsfrist; danach ist die Sitzung serverseitig ungültig und die Anmeldung zeigt den Hinweis'
);

[, $idleBgCookie] = loginAs($idleApp, 'dk0idle', 'richtiges-passwort');
$idleBgCookies = [Auth::SESSION_COOKIE => $idleBgCookie];
$idleBgStart = $idleNow;
$idleNow += 9 * 60;
$idlePrefetch = $idleApp->handle('GET', '/konto', [], [], [], null, $idleBgCookies, ['Sec-Purpose' => 'prefetch', 'Sec-Fetch-Dest' => 'document']);
$idleImage = $idleApp->handle('GET', '/konto', [], [], [], null, $idleBgCookies, ['Sec-Fetch-Dest' => 'image']);
$idleBgRow = $idleApp->store->findSession(hash('sha256', (string) $idleBgCookie), $idleNow);
$idleNow = $idleBgStart + 10 * 60;
$idleBgExpired = $idleApp->handle('GET', '/konto', [], [], [], null, $idleBgCookies);
check(
    $idlePrefetch->status === 200 && $idleImage->status === 200
    && ($idleBgRow['last_activity_at'] ?? 0) === $idleBgStart
    && $idleBgExpired->status === 303 && str_contains((string) ($idleBgExpired->headers['Location'] ?? ''), 'inaktiv=1'),
    'Prefetch und Bildabruf verlängern die Inaktivitätsfrist nicht'
);

[, $idlePostCookie] = loginAs($idleApp, 'dk0idle', 'richtiges-passwort');
$idlePostCookies = [Auth::SESSION_COOKIE => $idlePostCookie];
$idlePostCsrf = csrfFrom($idleApp->handle('GET', '/konto', [], [], [], null, $idlePostCookies)->body);
$idleNow += 10 * 60;
$idlePostExpired = $idleApp->handle('POST', '/konto/email', [], ['csrf_token' => $idlePostCsrf, 'email' => ''], [], null, $idlePostCookies);
check(
    $idlePostExpired->status === 303 && str_starts_with((string) ($idlePostExpired->headers['Location'] ?? ''), '/anmelden?inaktiv=1')
    && $idleApp->store->findSession(hash('sha256', (string) $idlePostCookie), $idleNow) === null,
    'Nach der Inaktivitätsfrist führt auch eine Formularanfrage zur Anmeldung'
);

$keepNow = 1_800_000_000;
$keepApp = (new Harness(sampleQso()))->app;
$keepAuth = static function () use ($keepApp, &$keepNow): Auth {
    return new Auth($keepApp->store, Auth::MODE_LOCAL, static function () use (&$keepNow): int {
        return $keepNow;
    }, null, Config::DEFAULT_MIN_PASSWORD_LENGTH, null, 10);
};
$keepApp->auth = $keepAuth();
$keepHash = LocalUserDirectory::hashPassword('richtiges-passwort');
$keepApp->store->createUser('keepadmin', $keepHash, AuthUser::ROLE_ADMIN, false);
$keepOpId = $keepApp->store->createUser('keepop', $keepHash, AuthUser::ROLE_OPERATOR, false);
$keepLogin = static fn(string $name, string $pw = 'richtiges-passwort'): array => loginAs($keepApp, $name, $pw, '/', true);
$keepGet = static fn(?string $c): Response => $keepApp->handle('GET', '/konto', [], [], [], null, [Auth::SESSION_COOKIE => (string) $c]);
$keepPost = static fn(?string $c, string $path, array $data = []): Response => $keepApp->handle('POST', $path, [], $data + ['csrf_token' => csrfFrom($keepGet($c)->body)], [], null, [Auth::SESSION_COOKIE => (string) $c]);
$keepRow = static fn(?string $c): ?array => $keepApp->store->findSession(hash('sha256', (string) $c), $keepNow);
$keepForm = $keepApp->handle('GET', '/anmelden')->body;
$keepFormEn = $keepApp->handle('GET', '/anmelden', [], [], [], 'en')->body;
[$keepFailed] = $keepLogin('keepadmin', 'falsch-falsch');
[$keepResp, $keepCookie] = $keepLogin('keepadmin');
$keepHeader = (string) setCookieHeader($keepResp, Auth::SESSION_COOKIE);
[, $keepPlain] = loginAs($keepApp, 'keepadmin', 'richtiges-passwort');
$keepNow += 11 * 60;
$keepPlainGone = $keepGet($keepPlain)->status === 303;
$keepNow += 2 * 86400;
loginAs($keepApp, 'keepadmin', 'richtiges-passwort');
$keepApp->auth = $keepAuth();
check(
    str_contains($keepForm, 'Angemeldet bleiben') && preg_match('/name="remember"[^>]*checked/', $keepForm) === 0
    && str_contains($keepFormEn, 'Stay signed in') && str_contains($keepForm, '30 Tage')
    && preg_match('/name="remember"[^>]*checked/', $keepFailed->body) === 1
    && str_contains($keepHeader, 'Max-Age=2592000; HttpOnly; Secure; SameSite=Lax')
    && ($keepRow($keepCookie)['remember'] ?? false) === true
    && $keepApp->store->findSession((string) $keepCookie, $keepNow) === null
    && $keepPlainGone && $keepGet($keepCookie)->status === 200,
    'Angemeldet bleiben ist standardmäßig aus, übersteht Inaktivität, Aufräumen und 12 Stunden und liegt nur als Hash vor'
);
$keepNow = 1_800_000_000 + 30 * 86400 - 1;
$keepLast = $keepGet($keepCookie)->status;
$keepNow += 1;
check($keepLast === 200 && $keepGet($keepCookie)->status === 303, 'Angemeldet bleiben endet 30 Tage nach der Anmeldung');

[, $keepAdmin] = $keepLogin('keepadmin');
[, $keepA] = $keepLogin('keepop');
[, $keepB] = $keepLogin('keepop');
$keepPost($keepA, '/abmelden');
$keepOutOk = $keepRow($keepA) === null && $keepRow($keepB) !== null;
[, $keepC] = $keepLogin('keepop');
$keepChange = $keepPost($keepB, '/konto/passwort', ['current_password' => 'richtiges-passwort', 'new_password' => 'neues-passwort-1', 'new_password_repeat' => 'neues-passwort-1']);
$keepNew = setCookieValue($keepChange, Auth::SESSION_COOKIE);
$keepChangeOk = $keepRow($keepB) === null && $keepRow($keepC) === null
    && ($keepRow($keepNew)['remember'] ?? true) === false && $keepGet($keepNew)->status === 200;
[, $keepD] = $keepLogin('keepop', 'neues-passwort-1');
$keepPost($keepAdmin, '/benutzer/passwort', ['user_id' => (string) $keepOpId, 'password' => 'neues-passwort-2', 'password_repeat' => 'neues-passwort-2']);
$keepAdminResetOk = $keepD !== null && $keepRow($keepD) === null;
[, $keepE] = $keepLogin('keepop', 'neues-passwort-2');
$keepResetToken = Auth::randomToken();
$keepApp->store->replacePasswordReset($keepOpId, Auth::hashToken($keepResetToken), $keepNow, $keepNow + 600);
$keepResetCsrf = (string) setCookieValue($keepApp->handle('GET', '/passwort-neu', ['token' => $keepResetToken]), Auth::LOGIN_CSRF_COOKIE);
$keepApp->handle('POST', '/passwort-neu', [], ['csrf_token' => $keepResetCsrf, 'token' => $keepResetToken, 'password' => 'neues-passwort-3', 'password_repeat' => 'neues-passwort-3'], [], null, [Auth::LOGIN_CSRF_COOKIE => $keepResetCsrf]);
$keepResetOk = $keepE !== null && $keepRow($keepE) === null;
check($keepOutOk && $keepChangeOk && $keepAdminResetOk && $keepResetOk, 'Abmelden und jede Passwortänderung beenden Angemeldet bleiben');

[, $keepF] = $keepLogin('keepop', 'neues-passwort-3');
$keepPost($keepAdmin, '/benutzer/status', ['user_id' => (string) $keepOpId, 'active' => '0']);
$keepPost($keepAdmin, '/benutzer/status', ['user_id' => (string) $keepOpId, 'active' => '1']);
$keepBlockOk = $keepF !== null && $keepRow($keepF) === null;
[, $keepG] = $keepLogin('keepop', 'neues-passwort-3');
$keepPost($keepAdmin, '/benutzer/loeschen', ['user_id' => (string) $keepOpId]);
$keepDeleteOk = $keepG !== null && $keepRow($keepG) === null;
$keepApp->store->createUser('keepop2', $keepHash, AuthUser::ROLE_OPERATOR, false);
[, $keepH] = $keepLogin('keepop2');
[, $keepI] = $keepLogin('keepop2');
$keepPost($keepH, '/konto/loeschen', ['bestaetigt' => '1', 'karten_exportiert' => '1']);
check($keepBlockOk && $keepDeleteOk && $keepRow($keepH) === null && $keepRow($keepI) === null, 'Sperren und Löschen des Kontos beenden Angemeldet bleiben');

$idleTomlDir = tempDir();
file_put_contents($idleTomlDir . '/config.toml', "[auth]\nmode = \"local\"\nidle_timeout_minutes = 3\n");
$idleTomlNone = tempDir();
file_put_contents($idleTomlNone . '/config.toml', "[auth]\nmode = \"local\"\n");
$idleTomlZero = tempDir();
file_put_contents($idleTomlZero . '/config.toml', "[auth]\nidle_timeout_minutes = 0\n");
$loadIdle = static function (string $path): int {
    $previous = getenv('QSLMAIL_CONFIG');
    putenv('QSLMAIL_CONFIG=' . $path);
    try {
        return Config::load()->idleTimeoutMinutes;
    } finally {
        putenv($previous === false ? 'QSLMAIL_CONFIG' : 'QSLMAIL_CONFIG=' . $previous);
    }
};
check(
    $loadIdle($idleTomlDir . '/config.toml') === 3
    && $loadIdle($idleTomlNone . '/config.toml') === 10
    && $loadIdle($idleTomlZero . '/config.toml') === 10
    && Config::normalizeIdleTimeoutMinutes(2000) === 1440
    && str_contains((string) file_get_contents(QSLMAIL_ROOT . '/config.example.toml'), 'idle_timeout_minutes = 10'),
    'idle_timeout_minutes wird aus config.toml gelesen; fehlt der Schlüssel, gelten 10 Minuten'
);

$subAuthApp = (new Harness(sampleQso()))->app;
$subAuthApp->basePath = '/qsl-mail';
$subAuthApp->auth = new Auth($subAuthApp->store, Auth::MODE_LOCAL);
$subAuthApp->store->createUser('dk0sub', LocalUserDirectory::hashPassword('richtiges-passwort'), AuthUser::ROLE_OPERATOR, false);
$subRedirect = $subAuthApp->handle('GET', '/vorlagen');
$subLoginForm = $subAuthApp->handle('GET', '/anmelden');
[$subLogin] = loginAs($subAuthApp, 'dk0sub', 'richtiges-passwort', '/vorlagen');
check(
    ($subRedirect->headers['Location'] ?? '') === '/qsl-mail/anmelden?weiter=' . rawurlencode('/vorlagen')
    && str_contains($subLoginForm->body, 'action="/qsl-mail/anmelden"')
    && str_contains((string) setCookieHeader($subLogin, Auth::SESSION_COOKIE), 'Path=/qsl-mail;')
    && ($subLogin->headers['Location'] ?? '') === '/qsl-mail/vorlagen',
    'Unter /qsl-mail gelten Umleitungen und Cookie-Pfad nur für den Basispfad'
);

$noDirectoryApp = (new Harness(sampleQso()))->app;
$noDirectoryApp->auth = new Auth($noDirectoryApp->store, Auth::MODE_WAVELOG);
$noDirectoryApp->store->createUser('dk0wl', LocalUserDirectory::hashPassword('richtiges-passwort'), AuthUser::ROLE_ADMIN, false);
[$noDirectoryLogin, $noDirectoryCookie] = loginAs($noDirectoryApp, 'dk0wl', 'richtiges-passwort');
check(
    $noDirectoryApp->handle('GET', '/')->status === 303 && $noDirectoryLogin->status === 503 && $noDirectoryCookie === null,
    'Ohne Benutzerverzeichnis bleibt die Anmeldung gesperrt und lokale Konten gelten im Modus wavelog nicht'
);

// ---------------------------------------------------------------------------
// Anmeldung im Modus wavelog: lokaler Administrator und Wavelog-Benutzername
// ---------------------------------------------------------------------------

$tokenHttp = new class implements HttpClient {
    /** @var list<array{method:string,url:string,headers:array<string,string>}> */
    public array $calls = [];
    public int $status = 200;
    public string $body = '{"data":{"id":7,"name":"qsl-mail","owner":"DL1ABC","user_id":12,"scopes":["station:read"],"expires_at":null},"meta":{}}';

    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers];
        return new HttpResponse($this->status, $this->body);
    }
};
$userToken = 'wl2_' . bin2hex(random_bytes(20));
$tokenClient = new WavelogClient('https://wavelog.test', 'wl2_app_token_fuer_tests', $tokenHttp);
$tokenResult = $tokenClient->tokenInfo($userToken, 5.0);
$tokenCall = $tokenHttp->calls[0] ?? [];
check(
    $tokenResult === ['owner' => 'DL1ABC', 'user_id' => 12, 'scopes' => ['station:read']]
    && ($tokenCall['method'] ?? '') === 'GET' && ($tokenCall['url'] ?? '') === 'https://wavelog.test/index.php/api/v2/token'
    && ($tokenCall['headers']['Authorization'] ?? '') === 'Bearer ' . $userToken
    && ($tokenCall['headers']['X-API-Key'] ?? '') === $userToken
    && !str_contains(json_encode($tokenCall), 'wl2_app_token_fuer_tests'),
    'tokenInfo fragt GET /api/v2/token mit dem Token des Besuchers als Bearer und X-API-Key ab (kein App-Token) und liefert die Scopes'
);
$tokenHttp->status = 401;
$tokenHttp->body = '{"error":{"code":"invalid_token","message":"Invalid or revoked API token"}}';
$tokenRejected = null;
try {
    $tokenClient->tokenInfo($userToken);
} catch (QslMail\WavelogError $exc) {
    $tokenRejected = $exc;
}
check(
    $tokenRejected !== null && $tokenRejected->statusCode === 401 && !str_contains($tokenRejected->getMessage(), $userToken),
    'Abgelehnter Token wirft WavelogError mit Status 401, ohne den Token in der Meldung'
);

$loginRoot = tempDir();
$loginRouter = $loginRoot . '/router.php';
file_put_contents($loginRouter, <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = preg_replace('#^/index\.php#', '', $path) ?: '/';
if ($path === '/user/login' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    header('Content-Type: text/html');
    echo '<form><input name="user_name"><input name="user_password" type="password"></form>';
    return;
}
if ($path === '/user/login' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $ok = ($_POST['user_name'] ?? '') === 'dl1abc' && ($_POST['user_password'] ?? '') === 'wavelog-op-geheim';
    header('Location: ' . ($ok ? '/index.php/dashboard' : '/index.php/user/login'), true, 302);
    return;
}
if ($path === '/dashboard') {
    header('Content-Type: text/html');
    echo "<script>var userName = 'dl1abc';</script><a href=\"/index.php/user/edit/12\">Account</a><span class=\"callsign\">DL1ABC</span>";
    return;
}
http_response_code(404);
PHP);
$loginPort = 18000 + random_int(0, 1000);
$loginProc = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $loginPort, $loginRouter],
    [1 => ['file', $loginRoot . '/out', 'w'], 2 => ['file', $loginRoot . '/err', 'w']],
    $loginPipes,
);
$loginReady = false;
for ($i = 0; $i < 40; $i++) {
    $probe = @file_get_contents('http://127.0.0.1:' . $loginPort . '/index.php/user/login');
    if (is_string($probe) && str_contains($probe, 'user_password')) {
        $loginReady = true;
        break;
    }
    usleep(50000);
}
$loginClient = new WavelogClient('http://127.0.0.1:' . $loginPort, '');
$loginOk = $loginReady ? $loginClient->verifyLogin('dl1abc', 'wavelog-op-geheim', 3.0) : null;
$loginBad = $loginReady ? $loginClient->verifyLogin('dl1abc', 'falsch', 3.0) : ['user_id' => 0];
if (is_resource($loginProc)) {
    proc_terminate($loginProc);
    proc_close($loginProc);
}
check(
    $loginOk === ['user_id' => 12, 'callsign' => 'DL1ABC', 'username' => 'dl1abc'] && $loginBad === null,
    'WavelogClient prüft Benutzername und Passwort an der Wavelog-Anmeldung und liest danach Benutzer-ID und Rufzeichen'
);

$wlEnv = new Harness(sampleQso());
$wlApp = $wlEnv->app;
$wlFake = $wlEnv->fake;
$wlNow = 1_800_000_000;
$wlApp->auth = new Auth($wlApp->store, Auth::MODE_WAVELOG, static function () use (&$wlNow): int {
    return $wlNow;
}, new WavelogUserDirectory($wlApp->store, $wlFake), Config::DEFAULT_MIN_PASSWORD_LENGTH, new LocalUserDirectory($wlApp->store));
$opToken = 'wl2_' . bin2hex(random_bytes(20));
$adminToken = 'wl2_' . bin2hex(random_bytes(20));
$opPassword = 'wavelog-op-geheim';
$wlFake->tokenOwners = [
    $opToken => ['owner' => 'dl1abc', 'user_id' => 12, 'scopes' => ['station:read', 'qso:read', 'qso:write', 'lookup:read', 'confirmation:read']],
    $adminToken => ['owner' => 'DO4XY', 'user_id' => 1, 'scopes' => ['station:read', 'qso:read', 'qso:write', 'lookup:read', 'confirmation:read']],
];
$wlFake->appTokenOwner = ['owner' => 'DO4XY', 'user_id' => 1];
$wlFake->logins = [
    'dl1abc' => ['password' => $opPassword, 'user_id' => 12, 'callsign' => 'DL1ABC'],
    'do4xy' => ['password' => 'wavelog-admin-geheim', 'user_id' => 1, 'callsign' => 'DO4XY'],
];
$wlApp->store->createUser('admin', LocalUserDirectory::hashPassword('lokales-admin-pw'), AuthUser::ROLE_ADMIN, false);

$cfgWavelogApp = new Application(new Config(dataDir: tempDir(), authMode: 'wavelog'), $wlFake);
check(
    $cfgWavelogApp->auth instanceof Auth && $cfgWavelogApp->auth->directory() instanceof WavelogUserDirectory
    && $cfgWavelogApp->auth->localDirectory() instanceof LocalUserDirectory
    && $cfgWavelogApp->handle('GET', '/')->status === 303,
    'Config mit authMode wavelog nutzt das Wavelog-Benutzerverzeichnis und lässt den lokalen Administrator zu'
);

$wlLoginPage = $wlApp->handle('GET', '/anmelden');
check(
    $wlLoginPage->status === 200 && str_contains($wlLoginPage->body, 'Benutzername')
    && str_contains($wlLoginPage->body, 'Passwort')
    && str_contains($wlLoginPage->body, 'name="username"')
    && str_contains($wlLoginPage->body, 'name="password"')
    && !str_contains($wlLoginPage->body, 'Passwort oder Wavelog-API-Token')
    && !str_contains($wlLoginPage->body, 'name="wavelog_token"')
    && !str_contains($wlLoginPage->body, 'bin/benutzer.php')
    && !str_contains($wlLoginPage->body, 'Der Administrator meldet sich mit dem lokalen Namen und dem Passwort aus dem Installer an.')
    && !str_contains($wlLoginPage->body, 'Den persönlichen Wavelog-API-v2-Token')
    && !str_contains($wlLoginPage->body, 'id="seitenhilfe"')
    && str_contains($wlLoginPage->body, 'class="auth-brand-name">QSL-Mail</p>'),
    'Anmeldeseite im Modus wavelog fragt Benutzername und Passwort; der Token kommt erst nach der Anmeldung'
);

/** Saves the personal token after sign-in. */
function wlSaveToken(Application $app, array $cookies, string $token): Response
{
    $csrf = csrfFrom($app->handle('GET', '/konto', [], [], [], null, $cookies)->body);
    return $app->handle('POST', '/konto/token', [], ['csrf_token' => $csrf, 'wavelog_token' => $token], [], null, $cookies);
}

[$wlAdminLogin, $wlAdminCookie] = loginAs($wlApp, 'admin', 'lokales-admin-pw', '/');
$wlAdminCookies = [Auth::SESSION_COOKIE => $wlAdminCookie];
$wlAdminHome = $wlApp->handle('GET', '/benutzer', [], [], [], null, $wlAdminCookies);
check(
    $wlAdminLogin->status === 303 && ($wlAdminLogin->headers['Location'] ?? '') === '/' && $wlAdminCookie !== null
    && $wlAdminHome->status === 200
    && $wlApp->store->accountIdForIdentity('local', (string) $wlApp->store->getUserByUsername('admin')['id']) === Store::LEGACY_ACCOUNT_ID
    && loginAs($wlApp, 'admin', 'falsches-lokales')[1] === null
    && str_contains(loginAs($wlApp, 'admin', 'falsches-lokales')[0]->body, 'Benutzername oder Passwort ist falsch.')
    && !str_contains(loginAs($wlApp, 'admin', 'falsches-lokales')[0]->body, 'Falls das Passwort in Wavelog geändert wurde'),
    'Im Modus wavelog meldet sich der Administrator mit dem lokalen Passwort an und übernimmt die bisherigen Daten'
);

$loginCallsBefore = $wlFake->loginCalls;
[$wlOpLogin, $wlOpCookie] = loginAs($wlApp, 'dl1abc', $opPassword, '/protokoll');
$wlOpCookies = [Auth::SESSION_COOKIE => $wlOpCookie];
$wlOpUser = $wlApp->store->getWavelogUser(12);
$wlOpAccountId = $wlApp->store->accountIdForIdentity('wavelog', '12');
$wlOpAccountBefore = $wlOpAccountId !== null ? $wlApp->store->getAccount($wlOpAccountId) : null;
$wlOpHome = $wlApp->handle('GET', '/', [], [], [], null, $wlOpCookies);
$wlOpAccountPage = $wlApp->handle('GET', '/konto', [], [], [], null, $wlOpCookies);
check(
    $wlOpLogin->status === 303 && ($wlOpLogin->headers['Location'] ?? '') === '/protokoll' && is_string($wlOpCookie)
    && str_contains((string) setCookieHeader($wlOpLogin, Auth::SESSION_COOKIE), 'HttpOnly; Secure; SameSite=Lax')
    && $wlOpUser !== null && $wlOpUser['callsign'] === 'DL1ABC' && $wlOpUser['role'] === AuthUser::ROLE_OPERATOR
    && $wlOpUser['must_set_password'] === false && $wlOpUser['has_password'] === false
    && $wlFake->loginCalls === $loginCallsBefore + 1
    && $wlOpAccountId !== null && $wlOpAccountId !== Store::LEGACY_ACCOUNT_ID
    && $wlOpAccountBefore !== null && $wlOpAccountBefore['has_token'] === false
    && $wlOpHome->status === 200 && str_contains($wlOpHome->body, 'Abmelden (<span class="username">DL1ABC</span>)')
    && $wlOpAccountPage->status === 200 && str_contains($wlOpAccountPage->body, 'name="wavelog_token"')
    && !str_contains($wlOpAccountPage->body, 'name="current_password"'),
    'Wavelog-Benutzer meldet sich mit Benutzername und Wavelog-Passwort an, ohne Token und ohne eigenes qsl-mail-Passwort'
);

$wlOpSaved = wlSaveToken($wlApp, $wlOpCookies, $opToken);
$wlOpAccountRow = $wlApp->store->getAccount((int) $wlOpAccountId);
check(
    ($wlOpSaved->headers['Location'] ?? '') === '/konto?hinweis=token-gespeichert'
    && $wlOpAccountRow !== null && $wlOpAccountRow['has_token'] && $wlOpAccountRow['token_user_id'] === 12
    && $wlOpAccountRow['token_hint'] === substr($opToken, -4),
    'Nach der Anmeldung lässt sich der persönliche Wavelog-Token unter Konto hinterlegen'
);

$wlPwWrong = loginAs($wlApp, 'dl1abc', 'falsches-passwort');
$wlFake->loginFailure = 0;
$wlDown = loginAs($wlApp, 'dl1abc', $opPassword);
$wlFake->loginFailure = null;
check(
    $wlPwWrong[0]->status === 200 && $wlPwWrong[1] === null
    && str_contains($wlPwWrong[0]->body, 'Benutzername oder Passwort ist falsch.')
    && str_contains($wlPwWrong[0]->body, 'Falls das Passwort in Wavelog geändert wurde')
    && !str_contains($wlPwWrong[0]->body, 'falsches-passwort')
    && $wlDown[0]->status === 200 && $wlDown[1] === null
    && str_contains($wlDown[0]->body, 'Benutzername oder Passwort ist falsch.')
    && !str_contains($wlDown[0]->body, 'Falls das Passwort in Wavelog geändert wurde'),
    'Falsches Wavelog-Passwort nennt den möglichen Wechsel in Wavelog, ein Ausfall nicht, niemand wird eingelassen'
);

[$wlOwnerLogin, $wlOwnerCookie] = loginAs($wlApp, 'do4xy', 'wavelog-admin-geheim');
$wlUsersPage = $wlApp->handle('GET', '/benutzer', [], [], [], null, [Auth::SESSION_COOKIE => $wlOwnerCookie]);
$wlOwnerCsrf = csrfFrom($wlUsersPage->body);
$wlCreate = $wlApp->handle('POST', '/benutzer/anlegen', [], [
    'csrf_token' => $wlOwnerCsrf, 'username' => 'neu', 'role' => 'admin', 'password' => 'start-passwort-1', 'password_repeat' => 'start-passwort-1',
], [], null, [Auth::SESSION_COOKIE => $wlOwnerCookie]);
check(
    $wlOwnerLogin->status === 303 && $wlApp->store->getWavelogUser(1)['role'] === AuthUser::ROLE_ADMIN
    && $wlUsersPage->status === 200 && str_contains($wlUsersPage->body, 'Angemeldete Wavelog-Benutzer')
    && str_contains($wlUsersPage->body, 'DL1ABC') && str_contains($wlUsersPage->body, 'DO4XY')
    && !str_contains($wlUsersPage->body, '/benutzer/anlegen')
    && ($wlCreate->headers['Location'] ?? '') === '/benutzer?fehler=nicht-verfuegbar'
    && $wlApp->store->accountIdForIdentity('wavelog', '1') !== Store::LEGACY_ACCOUNT_ID,
    'Besitzer des qsl-mail-Tokens wird Administrator; die bisherigen Daten bleiben beim zuerst angemeldeten lokalen Administrator'
);

$wlNoAppToken = new Harness(sampleQso());
$wlNoAppToken->fake->logins = ['do4xy' => ['password' => 'wavelog-admin-geheim', 'user_id' => 1, 'callsign' => 'DO4XY']];
$wlNoAppToken->app->auth = new Auth($wlNoAppToken->app->store, Auth::MODE_WAVELOG, null, new WavelogUserDirectory($wlNoAppToken->app->store, $wlNoAppToken->fake, false));
[, $wlNoAppCookie] = loginAs($wlNoAppToken->app, 'do4xy', 'wavelog-admin-geheim');
check(
    $wlNoAppCookie !== null && $wlNoAppToken->app->store->getWavelogUser(1)['role'] === AuthUser::ROLE_OPERATOR
    && $wlNoAppToken->app->store->accountIdForIdentity('wavelog', '1') !== Store::LEGACY_ACCOUNT_ID,
    'Ohne App-Token ist ein Wavelog-Konto Betreiber und übernimmt die bisherigen Daten nicht'
);

$grantEnv = new Harness(sampleQso());
$grantEnv->fake->logins = [
    'do4xy' => ['password' => 'wavelog-geheim-1', 'user_id' => 1, 'callsign' => 'DO4XY'],
    'dl5adm' => ['password' => 'wavelog-geheim-5', 'user_id' => 5, 'callsign' => 'DL5ADM'],
    'dl6usr' => ['password' => 'wavelog-geheim-6', 'user_id' => 6, 'callsign' => 'DL6USR'],
];
$grantStore = $grantEnv->app->store;
$grantStore->createUser('DL6USR', \QslMail\LocalUserDirectory::hashPassword('zufall-passwort-6'), AuthUser::ROLE_ADMIN, true);
$grantStore->setGrantedWavelogAdmins([5]);
$grantEnv->app->auth = new Auth($grantStore, Auth::MODE_WAVELOG, null, new WavelogUserDirectory($grantStore, $grantEnv->fake));
loginAs($grantEnv->app, 'dl5adm', 'wavelog-geheim-5');
loginAs($grantEnv->app, 'dl6usr', 'wavelog-geheim-6');
loginAs($grantEnv->app, 'do4xy', 'wavelog-geheim-1');
$grantRole = $grantStore->getWavelogUser(5)['role'] ?? '';
$grantStore->deleteWavelogUser(5);
check(
    $grantRole === AuthUser::ROLE_ADMIN
    && ($grantStore->getWavelogUser(6)['role'] ?? '') === AuthUser::ROLE_OPERATOR
    && $grantStore->accountIdForIdentity('wavelog', '5') !== Store::LEGACY_ACCOUNT_ID
    && $grantStore->accountIdForIdentity('wavelog', '1') === Store::LEGACY_ACCOUNT_ID
    && $grantStore->grantedWavelogAdmins() === [],
    'Im Installer gewählte Adminrolle wirkt im Modus wavelog; gleichnamige lokale Admins vergeben keine Rechte'
);

$wlTokenInName = loginAs($wlApp, $opToken, $opToken);
$wlLogBody = $wlApp->handle('GET', '/benutzer', [], [], [], null, $wlAdminCookies)->body;
$wlDbBytes = (string) file_get_contents($wlApp->store->dataDir . '/qslmail.db');
foreach (glob($wlApp->store->dataDir . '/qslmail.db*') ?: [] as $dbPart) {
    $wlDbBytes .= (string) file_get_contents($dbPart);
}
check(
    !str_contains($wlDbBytes, $opPassword) && !str_contains($wlDbBytes, 'wavelog-admin-geheim')
    && !str_contains($wlDbBytes, $opToken) && !str_contains($wlLogBody, $opToken)
    && !str_contains($wlTokenInName[0]->body, $opToken) && !str_contains((string) json_encode($wlApp->store->listAuthLog(1000)), $opToken)
    && str_contains($wlLogBody, '(Token im Namensfeld)'),
    'Wavelog-Passwort und Token landen nicht im Klartext in der Datenbank, im Protokoll oder auf Seiten'
);

$throttleWl = new Harness(sampleQso());
$throttleWlNow = 1_800_000_000;
$throttleWl->app->auth = new Auth($throttleWl->app->store, Auth::MODE_WAVELOG, static function () use (&$throttleWlNow): int {
    return $throttleWlNow;
}, new WavelogUserDirectory($throttleWl->app->store, $throttleWl->fake));
$throttleWl->fake->logins = ['dl1abc' => ['password' => $opPassword, 'user_id' => 12, 'callsign' => 'DL1ABC']];
for ($i = 0; $i < 5; $i++) {
    loginAs($throttleWl->app, 'dl1abc', 'falsch-' . $i);
}
$throttledCalls = $throttleWl->fake->loginCalls;
[$wlThrottled, $wlThrottledCookie] = loginAs($throttleWl->app, 'dl1abc', $opPassword);
$callsDuringThrottle = $throttleWl->fake->loginCalls - $throttledCalls;
$throttleWlNow += 15 * 60 + 1;
[, $wlAfterWindowCookie] = loginAs($throttleWl->app, 'dl1abc', $opPassword);
check(
    $wlThrottled->status === 429 && $wlThrottledCookie === null && $callsDuringThrottle === 0
    && $wlAfterWindowCookie !== null,
    'Drosselung gilt auch im Modus wavelog und fragt Wavelog während der Sperre nicht ab'
);
$wlExpiryCookies = [Auth::SESSION_COOKIE => $wlAfterWindowCookie];
$wlLogoutCsrf = csrfFrom($throttleWl->app->handle('GET', '/konto', [], [], [], null, $wlExpiryCookies)->body);
$wlBadLogout = $throttleWl->app->handle('POST', '/abmelden', [], ['csrf_token' => 'falsch'], [], null, $wlExpiryCookies);
$wlLogout = $throttleWl->app->handle('POST', '/abmelden', [], ['csrf_token' => $wlLogoutCsrf], [], null, $wlExpiryCookies);
$wlAfterLogout = $throttleWl->app->handle('GET', '/konto', [], [], [], null, $wlExpiryCookies);
[, $wlExpiringCookie] = loginAs($throttleWl->app, 'dl1abc', $opPassword);
$throttleWlNow += 12 * 3600 + 1;
$wlExpired = $throttleWl->app->handle('GET', '/konto', [], [], [], null, [Auth::SESSION_COOKIE => $wlExpiringCookie]);
check(
    $wlBadLogout->status === 403 && ($wlLogout->headers['Location'] ?? '') === '/anmelden?abgemeldet=1'
    && $wlAfterLogout->status === 303 && $wlExpired->status === 303,
    'Im Modus wavelog gelten CSRF beim Abmelden und die Sitzungsdauer von 12 Stunden wie bei der lokalen Anmeldung'
);
[, $wlKeep] = loginAs($throttleWl->app, 'dl1abc', $opPassword, '/', true);
$throttleWlNow += 3 * 86400;
$wlKeepOk = $throttleWl->app->handle('GET', '/konto', [], [], [], null, [Auth::SESSION_COOKIE => (string) $wlKeep])->status === 200;
$throttleWl->app->handle('POST', '/konto/loeschen', [], ['csrf_token' => csrfFrom($throttleWl->app->handle('GET', '/konto', [], [], [], null, [Auth::SESSION_COOKIE => (string) $wlKeep])->body), 'bestaetigt' => '1', 'karten_exportiert' => '1'], [], null, [Auth::SESSION_COOKIE => (string) $wlKeep]);
check($wlKeepOk && $throttleWl->app->store->findSession(hash('sha256', (string) $wlKeep), $throttleWlNow) === null, 'Angemeldet bleiben gilt auch im Modus wavelog und endet mit dem Löschen des Kontos');

$wlLocalSession = new Harness(sampleQso());
$wlLocalSession->app->auth = new Auth($wlLocalSession->app->store, Auth::MODE_LOCAL);
$wlLocalSession->app->store->createUser('dk0abc', LocalUserDirectory::hashPassword('richtiges-passwort'), AuthUser::ROLE_ADMIN, false);
[, $localCookie] = loginAs($wlLocalSession->app, 'dk0abc', 'richtiges-passwort');
$wlLocalSession->fake->logins = ['dl1abc' => ['password' => $opPassword, 'user_id' => 12, 'callsign' => 'DL1ABC']];
$wlLocalSession->app->auth = new Auth(
    $wlLocalSession->app->store,
    Auth::MODE_WAVELOG,
    null,
    new WavelogUserDirectory($wlLocalSession->app->store, $wlLocalSession->fake),
    Config::DEFAULT_MIN_PASSWORD_LENGTH,
    new LocalUserDirectory($wlLocalSession->app->store),
);
[, $wlKeptCookie] = loginAs($wlLocalSession->app, 'dl1abc', $opPassword);
$wlLocalSession->app->auth = new Auth($wlLocalSession->app->store, Auth::MODE_LOCAL);
check(
    $wlLocalSession->app->handle('GET', '/', [], [], [], null, [Auth::SESSION_COOKIE => $localCookie])->status === 200
    && $wlLocalSession->app->handle('GET', '/', [], [], [], null, [Auth::SESSION_COOKIE => $wlKeptCookie])->status === 303,
    'Im Modus wavelog bleibt die lokale Administratorsitzung gültig; nach dem Umschalten auf local gilt die Wavelog-Sitzung nicht mehr'
);

$cliData = tempDir();
$cliRun = static function (array $args, string $stdin) use ($cliData): array {
    $process = proc_open(
        array_merge([PHP_BINARY, QSLMAIL_ROOT . '/bin/benutzer.php'], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['QSLMAIL_CONFIG' => '/nonexistent/config.toml', 'QSLMAIL_DATA' => $cliData, 'PATH' => (string) getenv('PATH')],
    );
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $out];
};
[$cliCreateCode, $cliCreateOut] = $cliRun(['admin-anlegen', 'chef'], "cli-passwort-123\ncli-passwort-123\n");
[$cliDupCode] = $cliRun(['admin-anlegen', 'chef'], "cli-passwort-123\ncli-passwort-123\n");
[$cliMismatchCode] = $cliRun(['admin-anlegen', 'zweiter'], "cli-passwort-123\nanderes-passwort\n");
[$cliShortCode] = $cliRun(['admin-anlegen', 'dritter'], "kurz\nkurz\n");
[$cliUsageCode] = $cliRun([], '');
[$cliListCode, $cliListOut] = $cliRun(['liste'], '');
$cliStore = new Store($cliData);
$cliUser = $cliStore->getUserByUsername('chef');
check(
    $cliCreateCode === 0 && str_contains($cliCreateOut, 'Administrator chef angelegt') && !str_contains($cliCreateOut, 'cli-passwort-123')
    && $cliUser !== null && $cliUser['role'] === AuthUser::ROLE_ADMIN && $cliUser['must_change_password'] === false
    && password_verify('cli-passwort-123', $cliUser['password_hash'])
    && $cliDupCode !== 0 && $cliMismatchCode !== 0 && $cliShortCode !== 0 && $cliUsageCode === 2
    && $cliStore->countUsers() === 1
    && $cliListCode === 0 && str_contains($cliListOut, 'chef') && str_contains($cliListOut, 'Administrator'),
    'CLI legt den ersten Administrator an, prüft Wiederholung und Länge und gibt das Passwort nicht aus'
);
$cliApp = (new Harness(sampleQso()))->app;
$cliApp->auth = new Auth($cliStore, Auth::MODE_LOCAL);
$cliApp->store = $cliStore;
[$cliLogin, $cliCookie] = loginAs($cliApp, 'chef', 'cli-passwort-123');
[$cliResetCode, $cliResetOut] = $cliRun(['passwort-setzen', 'chef'], "neues-cli-passwort\nneues-cli-passwort\n");
$cliAfterReset = $cliApp->handle('GET', '/konto', [], [], [], null, [Auth::SESSION_COOKIE => $cliCookie]);
check(
    $cliLogin->status === 303 && $cliCookie !== null
    && $cliResetCode === 0 && str_contains($cliResetOut, 'Sitzungen beendet') && $cliAfterReset->status === 303
    && loginAs($cliApp, 'chef', 'neues-cli-passwort')[1] !== null,
    'Per CLI angelegter Admin kann sich anmelden; passwort-setzen beendet alle seine Sitzungen'
);

// ---------------------------------------------------------------------------
// Benutzertrennung: jedes Konto sieht nur seine Daten und nutzt seinen eigenen Wavelog-Token
// ---------------------------------------------------------------------------

$vaultKey = 'test-schluessel-' . bin2hex(random_bytes(8));
$vaultSecret = 'wl2_' . bin2hex(random_bytes(20));
$sodiumVault = new TokenVault($vaultKey);
$opensslVault = new TokenVault($vaultKey, false);
$sodiumCipher = $sodiumVault->encrypt($vaultSecret);
$opensslCipher = $opensslVault->encrypt($vaultSecret);
$vaultDir = tempDir();
$fileVault = TokenVault::forDataDir($vaultDir);
$fileCipher = $fileVault->encrypt($vaultSecret);
check(
    str_starts_with($sodiumCipher, 's1:') && str_starts_with($opensslCipher, 'g1:')
    && !str_contains($sodiumCipher, $vaultSecret) && !str_contains($opensslCipher, $vaultSecret)
    && $sodiumVault->decrypt($sodiumCipher) === $vaultSecret && $sodiumVault->decrypt($opensslCipher) === $vaultSecret
    && $opensslVault->decrypt($opensslCipher) === $vaultSecret
    && (new TokenVault('anderer-schluessel'))->decrypt($sodiumCipher) === null
    && $sodiumVault->decrypt('s1:kaputt') === null
    && is_file($vaultDir . '/secret.key') && (fileperms($vaultDir . '/secret.key') & 0077) === 0
    && TokenVault::forDataDir($vaultDir)->decrypt($fileCipher) === $vaultSecret
    && TokenVault::hint($vaultSecret) === substr($vaultSecret, -4),
    'Token-Tresor verschlüsselt mit sodium oder AES-256-GCM, Schlüssel aus data/secret.key (nur für den Eigentümer lesbar) oder der Konfiguration'
);

$sepEnv = new Harness(sampleQso());
$sepApp = $sepEnv->app;
$sepStore = $sepApp->store;
$sepApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['42']]));
preg_match('#/bestaetigen/([A-Za-z0-9_-]+)#', $sepEnv->sent[0]['text'] ?? '', $sepLegacyMatch);
$sepLegacyToken = $sepLegacyMatch[1] ?? '';
$sepApp->handle('GET', '/', ['station_id' => '1', 'hide_paper_sent' => '1']);

$thomasToken = 'wl2_' . bin2hex(random_bytes(20));
$bobToken = 'wl2_' . bin2hex(random_bytes(20));
$sepEnv->fake->tokenOwners = [
    $thomasToken => ['owner' => 'DO4XY', 'user_id' => 1],
    $bobToken => ['owner' => 'DL2BOB', 'user_id' => 2],
];
$bobQso = sampleQso();
$bobQso['id'] = 77;
$bobQso['call'] = 'OE1XYZ';
$bobQso['station_callsign'] = 'DL2BOB';
$sepEnv->tokenFakes[$bobToken] = new FakeWavelog(
    stations: [[
        'id' => 1, 'name' => 'DL2BOB Portabel', 'callsign' => 'DL2BOB', 'city' => 'Wien', 'gridsquare' => 'JN88EF',
        'country' => 'AUSTRIA', 'active' => true, 'qrz_upload' => 'disabled',
    ]],
    qsos: [$bobQso],
);
$sepEnv->tokenFakes[$bobToken]->appTokenOwner = ['owner' => 'DL2BOB', 'user_id' => 2];
$bobFake = $sepEnv->tokenFakes[$bobToken];

$sepApp->auth = new Auth($sepStore, Auth::MODE_LOCAL);
$sepStore->createUser('thomas', LocalUserDirectory::hashPassword('thomas-passwort-1'), AuthUser::ROLE_ADMIN, false);
$sepStore->createUser('bob', LocalUserDirectory::hashPassword('bob-passwort-12'), AuthUser::ROLE_OPERATOR, false);
[, $thomasCookie] = loginAs($sepApp, 'thomas', 'thomas-passwort-1');
[, $bobCookie] = loginAs($sepApp, 'bob', 'bob-passwort-12');
$thomasCookies = [Auth::SESSION_COOKIE => $thomasCookie];
$bobCookies = [Auth::SESSION_COOKIE => $bobCookie];
$thomasAccount = $sepStore->accountIdForIdentity('local', (string) $sepStore->getUserByUsername('thomas')['id']);
$bobAccount = $sepStore->accountIdForIdentity('local', (string) $sepStore->getUserByUsername('bob')['id']);

$thomasHome = $sepApp->handle('GET', '/', ['station_id' => '1'], [], [], null, $thomasCookies);
$bobHomeNoToken = $sepApp->handle('GET', '/', ['station_id' => '1'], [], [], null, $bobCookies);
$bobAccountNoToken = $sepApp->handle('GET', '/konto', [], [], [], null, $bobCookies);
$thomasAccountPage = $sepApp->handle('GET', '/konto', [], [], [], null, $thomasCookies);
check(
    $thomasAccount === Store::LEGACY_ACCOUNT_ID && $bobAccount !== null && $bobAccount !== Store::LEGACY_ACCOUNT_ID
    && $thomasHome->status === 200 && str_contains($thomasHome->body, 'DL1ABC')
    && str_contains($thomasAccountPage->body, 'Token aus config.toml')
    && $bobHomeNoToken->status === 200 && !str_contains($bobHomeNoToken->body, 'DL1ABC')
    && str_contains($bobHomeNoToken->body, 'noch kein Wavelog-API-Token hinterlegt')
    && str_contains($bobAccountNoToken->body, 'nicht hinterlegt') && str_contains($bobAccountNoToken->body, 'action="/konto/token"'),
    'Erster lokaler Benutzer übernimmt die bisherigen Daten samt Token aus config.toml; ein neuer Benutzer sieht ohne eigenen Token keine fremden QSOs'
);

$bobCsrf = csrfFrom($bobAccountNoToken->body);
$bobWrongFormat = $sepApp->handle('POST', '/konto/token', [], ['csrf_token' => $bobCsrf, 'wavelog_token' => 'kein-token'], [], null, $bobCookies);
$bobUnknown = $sepApp->handle('POST', '/konto/token', [], ['csrf_token' => $bobCsrf, 'wavelog_token' => 'wl2_' . bin2hex(random_bytes(20))], [], null, $bobCookies);
$bobSave = $sepApp->handle('POST', '/konto/token', [], ['csrf_token' => $bobCsrf, 'wavelog_token' => $bobToken], [], null, $bobCookies);
$bobAccountWithToken = $sepApp->handle('GET', '/konto', ['hinweis' => 'token-gespeichert'], [], [], null, $bobCookies);
$bobCheck = $sepApp->handle('POST', '/konto/token/pruefen', [], ['csrf_token' => $bobCsrf], [], null, $bobCookies);
$bobHome = $sepApp->handle('GET', '/', ['station_id' => '1'], [], [], null, $bobCookies);
$thomasHomeAfter = $sepApp->handle('GET', '/', ['station_id' => '1'], [], [], null, $thomasCookies);
$bobAccountRow = $sepStore->getAccount((int) $bobAccount);
check(
    ($bobWrongFormat->headers['Location'] ?? '') === '/konto?fehler=token-format'
    && $bobUnknown->status === 200 && str_contains($bobUnknown->body, 'Der Token wurde nicht gespeichert: Wavelog kennt den Token nicht oder er wurde widerrufen.')
    && ($bobSave->headers['Location'] ?? '') === '/konto?hinweis=token-gespeichert'
    && str_contains($bobAccountWithToken->body, 'hinterlegt') && str_contains($bobAccountWithToken->body, '…' . substr($bobToken, -4))
    && str_contains($bobAccountWithToken->body, 'Verbindung prüfen') && !str_contains($bobAccountWithToken->body, $bobToken)
    && str_contains($bobCheck->body, 'Verbindung in Ordnung: Wavelog-Konto DL2BOB, 1 Stationsprofil(e).') && !str_contains($bobCheck->body, $bobToken)
    && $bobAccountRow !== null && $bobAccountRow['token_owner'] === 'DL2BOB' && str_starts_with((string) $bobAccountRow['token_enc'], 's1:')
    && $bobHome->status === 200 && str_contains($bobHome->body, 'OE1XYZ') && !str_contains($bobHome->body, 'DL1ABC')
    && str_contains($thomasHomeAfter->body, 'DL1ABC') && !str_contains($thomasHomeAfter->body, 'OE1XYZ'),
    'Eigener Token unter /konto: Format und Wavelog-Prüfung, nur die letzten Zeichen sichtbar, Verbindungstest; QSOs kommen danach aus dem eigenen Wavelog-Konto'
);

$bobSentBefore = count($sepEnv->sent);
$bobSend = $sepApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['77'], 'csrf_token' => $bobCsrf], 'station'), [], null, $bobCookies);
preg_match('#/bestaetigen/([A-Za-z0-9_-]+)#', $sepEnv->sent[$bobSentBefore]['text'] ?? '', $bobTokenMatch);
$bobSendToken = $bobTokenMatch[1] ?? '';
$bobTplSave = $sepApp->handle('POST', '/vorlagen/speichern', [], [
    'csrf_token' => $bobCsrf, 'station_id' => '1', 'name' => 'Bobs Vorlage', 'subject' => 'QSL von Bob', 'body' => 'Hallo {{rufzeichen}}',
], [], null, $bobCookies);
$bobDesign = $sepApp->handle('POST', '/kartendesign/hochladen', [], ['station_id' => '1', 'csrf_token' => $bobCsrf, 'scope' => 'own', 'name' => 'Bobs Karte'], [
    'design' => uploadFile(pngBytes(300, 200), 'bob.png'),
], null, $bobCookies);
$thomasDesignPageSep = $sepApp->handle('GET', '/kartendesign', ['station_id' => '1'], [], [], null, $thomasCookies);
$sepApp->handle('GET', '/', ['station_id' => '1', 'filter_submitted' => '1'], [], [], null, $bobCookies);

$thomasProtocol = $sepApp->handle('GET', '/protokoll', [], [], [], null, $thomasCookies);
$bobProtocol = $sepApp->handle('GET', '/protokoll', [], [], [], null, $bobCookies);
$thomasTemplates = $sepApp->handle('GET', '/vorlagen', ['station_id' => '1'], [], [], null, $thomasCookies);
$bobTemplates = $sepApp->handle('GET', '/vorlagen', ['station_id' => '1'], [], [], null, $bobCookies);
$thomasDesign = $sepApp->handle('GET', '/design/1', [], [], [], null, $thomasCookies);
$bobDesignImage = $sepApp->handle('GET', '/design/1', [], [], [], null, $bobCookies);
$thomasPreviewOfBob = $sepApp->handle('GET', '/vorschau/77', ['station_id' => '1'], [], [], null, $thomasCookies);
$thomasReceived = $sepApp->handle('GET', '/erhaltene-karten', [], [], [], null, $thomasCookies);
$thomasUsers = $sepApp->handle('GET', '/benutzer', [], [], [], null, $thomasCookies);
$sepStore->useAccount(Store::LEGACY_ACCOUNT_ID);
$thomasFilter = $sepStore->getSetting('hide_paper_sent');
$thomasTemplateNames = array_column($sepStore->listMailTemplates(), 'name');
$sepStore->useAccount((int) $bobAccount);
$bobFilter = $sepStore->getSetting('hide_paper_sent');
$bobTemplateNames = array_column($sepStore->listMailTemplates(), 'name');
$bobSendRow = $sepStore->getOwnByToken($bobSendToken);
$bobSeesLegacy = $sepStore->getOwnByToken($sepLegacyToken);
check(
    $bobSend->status === 303 && $bobSendToken !== '' && $bobSendRow !== null && (int) $bobSendRow['account_id'] === $bobAccount
    && $bobSeesLegacy === null
    && $bobFake->patches !== [] && $bobFake->patches[0][0] === 77 && $sepEnv->fake->patches[0][0] === 42 && count($sepEnv->fake->patches) === 1
    && str_contains($bobProtocol->body, 'OE1XYZ') && !str_contains($bobProtocol->body, 'DL1ABC')
    && str_contains($thomasProtocol->body, 'DL1ABC') && !str_contains($thomasProtocol->body, 'OE1XYZ'),
    'Versand und Protokoll gehören dem Konto: Wavelog-Update mit dem eigenen Token, fremde Versände bleiben unsichtbar, auch für den Administrator'
);
check(
    ($bobTplSave->status === 303) && in_array('Bobs Vorlage', $bobTemplateNames, true) && !in_array('Bobs Vorlage', $thomasTemplateNames, true)
    && str_contains($bobTemplates->body, 'Bobs Vorlage') && !str_contains($thomasTemplates->body, 'Bobs Vorlage')
    && $bobDesign->status === 303 && count(glob($sepStore->dataDir . '/designs/' . $bobAccount . '/eigene/*.png') ?: []) === 1
    && (glob($sepStore->dataDir . '/designs/1/eigene/*.png') ?: []) !== [] && !str_contains($thomasDesignPageSep->body, 'Bobs Karte')
    && $thomasDesign->body !== $bobDesignImage->body
    && $thomasFilter === '1' && $bobFilter === '0'
    && !str_contains($thomasPreviewOfBob->body, 'OE1XYZ'),
    'E-Mail-Vorlagen, Kartendesigns und Filtereinstellungen sind je Konto getrennt'
);
check(
    $thomasReceived->status === 200 && !str_contains($thomasReceived->body, 'OE1XYZ')
    && $thomasUsers->status === 200 && !str_contains($thomasUsers->body, 'OE1XYZ') && !str_contains($thomasUsers->body, $bobToken),
    'Auch der Administrator sieht über die normalen Seiten keine Karten oder Daten anderer Konten'
);

$bobConfirmPage = $sepApp->handle('GET', '/bestaetigen/' . $bobSendToken);
$bobConfirmCard = $sepApp->handle('GET', '/bestaetigen/' . $bobSendToken . '/karte');
$bobConfirmUpload = tempnam(sys_get_temp_dir(), 'qsl-bob-reply');
file_put_contents($bobConfirmUpload, pngBytes());
$bobPatchesBefore = count($bobFake->patches);
$legacyPatchesBefore = count($sepEnv->fake->patches);
$bobConfirm = $sepApp->handle('POST', '/bestaetigen/' . $bobSendToken, [], [], [
    'card' => ['name' => 'antwort.png', 'type' => 'image/png', 'tmp_name' => $bobConfirmUpload, 'error' => UPLOAD_ERR_OK, 'size' => filesize($bobConfirmUpload)],
]);
$legacyConfirm = $sepApp->handle('POST', '/bestaetigen/' . $sepLegacyToken, [], [], []);
$bobLastPatch = $bobFake->patches[array_key_last($bobFake->patches)] ?? [0, []];
$bobReceivedPage = $sepApp->handle('GET', '/erhaltene-karten', [], [], [], null, $bobCookies);
$thomasReceivedAfter = $sepApp->handle('GET', '/erhaltene-karten', [], [], [], null, $thomasCookies);
$bobProtocolAfter = $sepApp->handle('GET', '/protokoll', [], [], [], null, $bobCookies);
$thomasProtocolAfter = $sepApp->handle('GET', '/protokoll', [], [], [], null, $thomasCookies);
check(
    $bobConfirmPage->status === 200 && str_contains($bobConfirmPage->body, 'OE1XYZ')
    && $bobConfirmCard->status === 200
    && $bobConfirm->status === 200 && str_contains($bobConfirm->body, 'Empfang bestätigt')
    && count($bobFake->patches) === $bobPatchesBefore + 1 && $bobLastPatch[0] === 77 && ($bobLastPatch[1]['qsl_rcvd'] ?? '') === 'Y'
    && $legacyConfirm->status === 200 && count($sepEnv->fake->patches) === $legacyPatchesBefore + 1
    && str_contains($bobReceivedPage->body, 'OE1XYZ') && !str_contains($thomasReceivedAfter->body, 'OE1XYZ')
    && substr_count($bobProtocolAfter->body, 'OE1XYZ') >= 2 && !str_contains($thomasProtocolAfter->body, 'OE1XYZ'),
    'Bestätigungslink funktioniert ohne Anmeldung, trifft das Konto des QSO-Eigentümers und bestätigt mit dessen Token in Wavelog'
);

$revokedFake = new FakeWavelog();
$revokedFake->stationFailure = 401;
$sepEnv->tokenFakes[$bobToken] = $revokedFake;
$bobRevokedHome = $sepApp->handle('GET', '/', ['station_id' => '1'], [], [], null, $bobCookies);
$bobInvalidAfterRevoke = $sepStore->getAccount((int) $bobAccount)['token_invalid'];
$revokedCallsAfterFirst = $revokedFake->stationCalls;
$bobRevokedAgain = $sepApp->handle('GET', '/', ['station_id' => '1'], [], [], null, $bobCookies);
$bobRevokedAccount = $sepApp->handle('GET', '/konto', [], [], [], null, $bobCookies);
$thomasDuringBobRevoked = $sepApp->handle('GET', '/', ['station_id' => '1'], [], [], null, $thomasCookies);
$sepEnv->tokenFakes[$bobToken] = $bobFake;
$bobResave = $sepApp->handle('POST', '/konto/token', [], ['csrf_token' => $bobCsrf, 'wavelog_token' => $bobToken], [], null, $bobCookies);
$bobHomeRestored = $sepApp->handle('GET', '/', ['station_id' => '1'], [], [], null, $bobCookies);
check(
    $revokedCallsAfterFirst >= 1 && $bobInvalidAfterRevoke === true
    && str_contains($bobRevokedHome->body, 'Wavelog hat den hinterlegten API-Token abgelehnt')
    && str_contains($bobRevokedAgain->body, 'Bitte unter „Konto“ einen neuen Token hinterlegen') && $revokedFake->stationCalls === $revokedCallsAfterFirst
    && str_contains($bobRevokedAccount->body, 'von Wavelog abgelehnt')
    && str_contains($thomasDuringBobRevoked->body, 'DL1ABC')
    && ($bobResave->headers['Location'] ?? '') === '/konto?hinweis=token-gespeichert'
    && $sepStore->getAccount((int) $bobAccount)['token_invalid'] === false
    && str_contains($bobHomeRestored->body, 'OE1XYZ'),
    'Widerruft Wavelog den Token (401), verlangt qsl-mail einen neuen Token und fragt Wavelog bis dahin nicht mehr ab; andere Konten laufen weiter'
);

$sepDbBytes = '';
foreach (glob($sepStore->dataDir . '/qslmail.db*') ?: [] as $dbPart) {
    $sepDbBytes .= (string) file_get_contents($dbPart);
}
$sepPages = $bobAccountWithToken->body . $bobCheck->body . $bobHome->body . $bobProtocolAfter->body . $thomasUsers->body
    . $bobRevokedAccount->body . implode('', $bobSave->headers) . json_encode($sepStore->listAuthLog(1000));
check(
    !str_contains($sepDbBytes, $bobToken) && !str_contains($sepDbBytes, $thomasToken)
    && !str_contains($sepPages, $bobToken) && str_contains(json_encode($sepStore->listAuthLog(1000)), 'token_saved'),
    'Der eigene Token liegt nur verschlüsselt in der Datenbank und erscheint weder auf Seiten noch im Anmeldeprotokoll'
);

$minEnv = new Harness(sampleQso(), true, null, null, 14);
$minApp = $minEnv->app;
$minApp->auth = new Auth($minApp->store, Auth::MODE_LOCAL, null, null, $minEnv->app->config->minPasswordLength);
$minApp->store->createUser('chef', LocalUserDirectory::hashPassword('altes-pw-9'), AuthUser::ROLE_ADMIN, false);
[$minOldLogin, $minCookie] = loginAs($minApp, 'chef', 'altes-pw-9');
$minCookies = [Auth::SESSION_COOKIE => $minCookie];
$minUsersPage = $minApp->handle('GET', '/benutzer', [], [], [], null, $minCookies);
$minCsrf = csrfFrom($minUsersPage->body);
$minCreateShort = $minApp->handle('POST', '/benutzer/anlegen', [], [
    'csrf_token' => $minCsrf, 'username' => 'kurz', 'role' => 'operator', 'password' => 'dreizehn-zch', 'password_repeat' => 'dreizehn-zch',
], [], null, $minCookies);
$minCreateOk = $minApp->handle('POST', '/benutzer/anlegen', [], [
    'csrf_token' => $minCsrf, 'username' => 'lang', 'role' => 'operator', 'password' => 'vierzehn-zeich', 'password_repeat' => 'vierzehn-zeich',
], [], null, $minCookies);
$minResetShort = $minApp->handle('POST', '/benutzer/passwort', [], [
    'csrf_token' => $minCsrf, 'user_id' => (string) $minApp->store->getUserByUsername('lang')['id'], 'password' => 'zu-kurz-123', 'password_repeat' => 'zu-kurz-123',
], [], null, $minCookies);
$minChangeShort = $minApp->handle('POST', '/konto/passwort', [], [
    'csrf_token' => $minCsrf, 'current_password' => 'altes-pw-9', 'new_password' => 'neu-kurz-123', 'new_password_repeat' => 'neu-kurz-123',
], [], null, $minCookies);
$minChangeError = $minApp->handle('GET', '/konto', ['fehler' => 'passwortregel'], [], [], null, $minCookies);
$minChangeOk = $minApp->handle('POST', '/konto/passwort', [], [
    'csrf_token' => $minCsrf, 'current_password' => 'altes-pw-9', 'new_password' => 'ein-langes-passwort', 'new_password_repeat' => 'ein-langes-passwort',
], [], null, $minCookies);
check(
    $minApp->config->minPasswordLength === 14 && $minOldLogin->status === 303 && $minCookie !== null
    && str_contains($minUsersPage->body, 'mindestens 14 Zeichen')
    && ($minCreateShort->headers['Location'] ?? '') === '/benutzer?fehler=passwortregel' && $minApp->store->getUserByUsername('kurz') === null
    && ($minCreateOk->headers['Location'] ?? '') !== '/benutzer?fehler=passwortregel' && $minApp->store->getUserByUsername('lang') !== null
    && ($minResetShort->headers['Location'] ?? '') === '/benutzer?fehler=passwortregel'
    && ($minChangeShort->headers['Location'] ?? '') === '/konto?fehler=passwortregel'
    && str_contains($minChangeError->body, 'mindestens 14 Zeichen')
    && ($minChangeOk->headers['Location'] ?? '') === '/konto?hinweis=passwort-geaendert',
    'Mindestlänge aus [auth] min_password_length gilt für Anlegen, Ändern und Zurücksetzen; vorhandene kürzere Passwörter bleiben gültig'
);
$minTomlDir = tempDir();
file_put_contents($minTomlDir . '/config.toml', "[auth]\nmode = \"local\"\nmin_password_length = 10\n");
$minTomlLow = tempDir();
file_put_contents($minTomlLow . '/config.toml', "[auth]\nmin_password_length = 3\n");
$minTomlNone = tempDir();
file_put_contents($minTomlNone . '/config.toml', "[auth]\nmode = \"local\"\n");
$loadMinLength = static function (string $path): int {
    $previous = getenv('QSLMAIL_CONFIG');
    putenv('QSLMAIL_CONFIG=' . $path);
    try {
        return Config::load()->minPasswordLength;
    } finally {
        putenv($previous === false ? 'QSLMAIL_CONFIG' : 'QSLMAIL_CONFIG=' . $previous);
    }
};
check(
    $loadMinLength($minTomlDir . '/config.toml') === 10
    && $loadMinLength($minTomlLow . '/config.toml') === 6
    && $loadMinLength($minTomlNone . '/config.toml') === 8
    && str_contains((string) file_get_contents(QSLMAIL_ROOT . '/config.example.toml'), 'min_password_length = 8'),
    'min_password_length wird aus config.toml gelesen (Standard 8, mindestens 6) und ist in config.example.toml dokumentiert'
);

$offEnv = new Harness(sampleQso());
$offEnv->app->store->saveAccountToken(Store::LEGACY_ACCOUNT_ID, TokenVault::forDataDir($offEnv->app->store->dataDir)->encrypt($bobToken), substr($bobToken, -4), 'DL2BOB', 2);
$offEnv->tokenFakes[$bobToken] = new FakeWavelog(qsos: [$bobQso]);
$offHome = $offEnv->app->handle('GET', '/', ['station_id' => '1']);
check(
    $offEnv->app->auth === null && str_contains($offHome->body, 'DL1ABC') && !str_contains($offHome->body, 'OE1XYZ'),
    'Modus off arbeitet wie bisher mit dem Token aus config.toml'
);

$migDir = tempDir();
$migPdo = new PDO('sqlite:' . $migDir . '/qslmail.db');
$migPdo->exec("CREATE TABLE sends (id INTEGER PRIMARY KEY, token TEXT UNIQUE NOT NULL, qso_id INTEGER NOT NULL, station_id INTEGER NOT NULL,
    callsign TEXT NOT NULL, first_name TEXT NOT NULL DEFAULT '', last_name TEXT NOT NULL DEFAULT '', email TEXT NOT NULL, email_source TEXT,
    sent_at TEXT NOT NULL, confirmed_at TEXT, uploaded_at TEXT, upload_name TEXT, card_name TEXT, qso_json TEXT NOT NULL, template_id INTEGER,
    status TEXT NOT NULL DEFAULT 'sent', error_message TEXT NOT NULL DEFAULT '', wavelog_uploaded_at TEXT)");
$migPdo->exec("CREATE TABLE callbook_lookups (qso_id INTEGER PRIMARY KEY, callsign TEXT NOT NULL, email TEXT, email_source TEXT, looked_up_at TEXT NOT NULL)");
$migPdo->exec("CREATE TABLE contact_names (qso_id INTEGER PRIMARY KEY, callsign TEXT NOT NULL, first_name TEXT NOT NULL DEFAULT '', last_name TEXT NOT NULL DEFAULT '', source TEXT, looked_up_at TEXT NOT NULL)");
$migPdo->exec("CREATE TABLE card_options (qso_id INTEGER PRIMARY KEY, pse_qsl INTEGER, tnx_qsl INTEGER, comment TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL)");
$migPdo->exec("CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at TEXT NOT NULL)");
$migPdo->exec("CREATE TABLE mail_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, subject TEXT NOT NULL, body TEXT NOT NULL, is_default INTEGER NOT NULL DEFAULT 0, updated_at TEXT NOT NULL)");
$migPdo->exec("CREATE TABLE event_log (id INTEGER PRIMARY KEY AUTOINCREMENT, event_type TEXT NOT NULL, qso_id INTEGER NOT NULL, station_id INTEGER NOT NULL DEFAULT 0,
    callsign TEXT NOT NULL, qso_summary TEXT NOT NULL DEFAULT '', detail TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL)");
$migPdo->exec("INSERT INTO sends (token, qso_id, station_id, callsign, email, sent_at, qso_json) VALUES ('alt-token-1', 42, 1, 'DL1ABC', 'a@b.test', '2026-01-01T00:00:00+00:00', '{}')");
$migPdo->exec("INSERT INTO callbook_lookups VALUES (42, 'DL1ABC', 'a@b.test', 'qrz', '2026-01-01')");
$migPdo->exec("INSERT INTO contact_names VALUES (42, 'DL1ABC', 'Anna', 'Alt', 'qrz', '2026-01-01')");
$migPdo->exec("INSERT INTO card_options VALUES (42, 1, 0, 'alter Kommentar', '2026-01-01')");
$migPdo->exec("INSERT INTO settings VALUES ('hide_paper_sent', '1', '2026-01-01'), ('" . WavelogTheme::CACHE_KEY . "', '{}', '2026-01-01')");
$migPdo->exec("INSERT INTO mail_templates (name, subject, body, is_default, updated_at) VALUES ('Alte Vorlage', 'Betreff', 'Text', 1, '2026-01-01')");
$migPdo->exec("INSERT INTO event_log (event_type, qso_id, station_id, callsign, created_at) VALUES ('card_sent', 42, 1, 'DL1ABC', '2026-01-01')");
$migPdo = null;
mkdir($migDir . '/designs', 0775, true);
file_put_contents($migDir . '/designs/1.png', pngBytes(300, 200));
$migStore = new Store($migDir);
$migBackups = glob($migDir . '/' . Store::MIGRATION_BACKUP_PREFIX . '*.db') ?: [];
$migCounts = $migStore->countAccountData(Store::LEGACY_ACCOUNT_ID);
$migBackupPdo = $migBackups !== [] ? new PDO('sqlite:' . $migBackups[0]) : null;
$migBackupSends = $migBackupPdo?->query('SELECT COUNT(*) FROM sends')->fetchColumn();
$migSecondStore = new Store($migDir);
check(
    count($migBackups) === 1 && (int) $migBackupSends === 1
    && $migCounts['sends'] === 1 && $migCounts['callbook_lookups'] === 1 && $migCounts['contact_names'] === 1
    && $migCounts['card_options'] === 1 && $migCounts['settings'] === 1 && $migCounts['mail_templates'] === 1 && $migCounts['event_log'] === 1
    && $migStore->getByToken('alt-token-1')['account_id'] == Store::LEGACY_ACCOUNT_ID
    && $migStore->contactNames(42)['first_name'] === 'Anna' && $migStore->cardOptions(42)['comment'] === 'alter Kommentar'
    && $migStore->getSetting('hide_paper_sent') === '1' && $migStore->getGlobalSetting(WavelogTheme::CACHE_KEY) === '{}'
    && array_column($migStore->listMailTemplates(), 'name') === ['Alte Vorlage']
    && is_file($migDir . '/designs/1/1.png') && !is_file($migDir . '/designs/1.png')
    && count(glob($migDir . '/' . Store::MIGRATION_BACKUP_PREFIX . '*.db') ?: []) === 1
    && $migSecondStore->countAccountData(Store::LEGACY_ACCOUNT_ID) === $migCounts,
    'Umstellung einer Datenbank aus dem Einzelbetrieb: Sicherungskopie, alle Daten und Designs gehören dem bisherigen Konto, nur einmal ausgeführt'
);
$migStore->migrateDesignLibrary($withdrawnCard);
$migSecondStore->migrateDesignLibrary($withdrawnCard);
$migLegacyDesigns = $migStore->listDesigns();
$migStationDesign = $migLegacyDesigns[0] ?? [];
check(
    array_column($migLegacyDesigns, 'name') === ['Bisheriges Design Stationsprofil 1']
    && array_column($migLegacyDesigns, 'scope') === [Store::DESIGN_OWN]
    && ($migStationDesign['station_id'] ?? null) === 1
    && file_get_contents($migStore->designFilePath($migStationDesign)) === file_get_contents($migDir . '/designs/1/1.png')
    && is_file($migDir . '/designs/1/1.png')
    && $migStore->getSetting(Store::designChoiceSetting(1)) === (string) $migStationDesign['id']
    && $migStore->getSetting(Store::SETTING_DESIGN_DEFAULT) === null
    && $migStore->getGlobalSetting(Store::DESIGN_LIBRARY_FLAG) !== null
    && !in_array('DO4XY-Karte (bisherige Vorgabe)', array_column($migLegacyDesigns, 'name'), true),
    'Design-Migration: bisheriges Stationsdesign wird eigenes Design und bleibt für die Station vorausgewählt, fehlende zurückgezogene Karte bricht nicht ab, alte Datei bleibt, nur einmal ausgeführt'
);
$migStore->useAccount(5);
check(
    $migStore->getByToken('alt-token-1') !== null && $migStore->getOwnByToken('alt-token-1') === null
    && $migStore->contactNames(42) === null && $migStore->cardOptions(42) === null && $migStore->getSetting('hide_paper_sent') === null
    && $migStore->listDesigns() === [] && $migStore->visibleDesign((int) $migStationDesign['id']) === null
    && array_column($migStore->listMailTemplates(), 'name') !== ['Alte Vorlage']
    && $migStore->listEventLogs() === [],
    'Ein anderes Konto sieht nach der Umstellung nichts aus dem bisherigen Betrieb'
);

$migMultiDir = tempDir();
mkdir($migMultiDir . '/designs/1', 0775, true);
mkdir($migMultiDir . '/designs/7/standard', 0775, true);
file_put_contents($migMultiDir . '/designs/1/11.png', pngBytes(296, 210));
file_put_contents($migMultiDir . '/designs/7/16.png', pngBytes(210, 296));
file_put_contents($migMultiDir . '/designs/7/standard/16-abc.png', pngBytes(296, 210));
$migMultiStore = new Store($migMultiDir);
$migMultiStore->migrateDesignLibrary($withdrawnCard);
$migMultiStore->useAccount(7);
$migMultiSeven = $migMultiStore->listDesigns();
$migMultiSevenDefault = $migMultiStore->getSetting(Store::SETTING_DESIGN_DEFAULT);
$migMultiSevenChoice = $migMultiStore->getSetting(Store::designChoiceSetting(16));
$migMultiStore->useAccount(Store::LEGACY_ACCOUNT_ID);
$migMultiLegacy = $migMultiStore->listDesigns();
check(
    array_column($migMultiSeven, 'name') === ['Bisheriges Design Stationsprofil 16']
    && ($migMultiSeven[0]['station_id'] ?? null) === 16
    && file_get_contents($migMultiStore->designFilePath($migMultiSeven[0])) === file_get_contents($migMultiDir . '/designs/7/16.png')
    && $migMultiSevenChoice === (string) ($migMultiSeven[0]['id'] ?? '') && $migMultiSevenDefault === null
    && is_file($migMultiDir . '/designs/7/16.png')
    && array_column($migMultiLegacy, 'name') === ['Bisheriges Design Stationsprofil 11']
    && $migMultiStore->visibleDesign((int) ($migMultiSeven[0]['id'] ?? 0)) === null,
    'Design-Migration im Mehrbenutzerbetrieb: jedes Konto behält sein Stationsdesign als eigenes Design, generierte Standardkarten und die zurückgezogene Karte werden nicht übernommen'
);

$migKeepDir = tempDir();
$migKeepStore = new Store($migKeepDir);
$migKeepStore->migrateDesignLibrary(testCardPath());
$migKeepNames = array_column($migKeepStore->listDesigns(), 'name');
check(
    $migKeepNames === ['Bisherige Vorgabe-Karte']
    && $migKeepStore->getSetting(Store::SETTING_DESIGN_DEFAULT) === (string) ($migKeepStore->listDesigns()[0]['id'] ?? ''),
    'Eine noch vorhandene andere Vorgabedatei wird weiter als eigenes Design übernommen'
);

// ---------------------------------------------------------------------------
// Eigener Token hinter Plesk/Apache: Authorization kommt bei Wavelog nicht an
// ---------------------------------------------------------------------------

/** Wavelog 3.2.7 API v2 behind an Apache that drops the Authorization header (Plesk with PHP-FPM). */
final class PleskWavelogHttp implements HttpClient
{
    /** @var array<string, array{owner:string,user_id:int,scopes:list<string>}> */
    public array $tokens = [];
    public bool $dropAuthorization = true;
    public bool $dropApiKey = false;
    public ?array $failure = null;
    public int $requests = 0;

    public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
    {
        $this->requests++;
        $path = (string) parse_url($url, PHP_URL_PATH);
        $resource = preg_replace('#^.*/api/v2/#', '', $path);
        if ($resource === 'status') {
            return new HttpResponse(200, '{"data":{"name":"Wavelog API","status":"ok"}}');
        }
        if ($this->failure !== null) {
            return new HttpResponse($this->failure[0], json_encode(['error' => ['code' => $this->failure[1], 'message' => 'x']]));
        }
        $key = null;
        if (!$this->dropAuthorization && preg_match('/^Bearer\s+(\S+)$/i', (string) ($headers['Authorization'] ?? ''), $m)) {
            $key = $m[1];
        } elseif (!$this->dropApiKey && isset($headers['X-API-Key'])) {
            $key = trim((string) $headers['X-API-Key']);
        }
        if ($key === null) {
            return new HttpResponse(401, '{"error":{"code":"unauthorized","message":"Missing API token"}}');
        }
        $info = $this->tokens[$key] ?? null;
        if ($info === null) {
            return new HttpResponse(401, '{"error":{"code":"invalid_token","message":"Invalid or revoked API token"}}');
        }
        if ($resource === 'token') {
            return new HttpResponse(200, json_encode(['data' => ['id' => 3, 'name' => 'qsl', 'owner' => $info['owner'], 'user_id' => $info['user_id'], 'scopes' => $info['scopes'], 'expires_at' => null]]));
        }
        $scope = (str_starts_with($resource, 'station') ? 'station' : 'qso') . ':' . ($method === 'GET' ? 'read' : 'write');
        if (!in_array($scope, $info['scopes'], true)) {
            return new HttpResponse(403, json_encode(['error' => ['code' => 'insufficient_scope', 'message' => 'Token is missing the required scope: ' . $scope, 'details' => ['required_scope' => $scope]]]));
        }
        $notFound = new HttpResponse(404, '{"error":{"code":"not_found","message":"Not found"}}');
        if (str_starts_with($resource, 'station')) {
            $station = [
                'id' => 10 + $info['user_id'], 'name' => $info['owner'] . ' Heimat', 'callsign' => $info['owner'],
                'city' => $info['city'] ?? 'Ort', 'gridsquare' => $info['grid'] ?? 'JO40',
                'country' => 'GERMANY', 'active' => true, 'qrz_upload' => 'disabled',
            ];
            if (preg_match('#^station/(\d+)$#', $resource, $m)) {
                return (int) $m[1] === $station['id'] ? new HttpResponse(200, json_encode(['data' => $station])) : $notFound;
            }
            return new HttpResponse(200, json_encode(['data' => [$station]]));
        }
        $qsos = $this->qsos[$info['user_id']] ?? [];
        if (preg_match('#^qso/(\d+)$#', $resource, $m)) {
            foreach ($qsos as $qso) {
                if ((int) $qso['id'] === (int) $m[1]) {
                    return new HttpResponse(200, json_encode(['data' => array_merge($qso, $method === 'PATCH' ? (array) json_decode((string) $body, true) : [])]));
                }
            }
            return $notFound;
        }
        return new HttpResponse(200, json_encode(['data' => $qsos, 'meta' => ['has_more' => false]]));
    }

    /** @var array<int, list<array<string, mixed>>> QSOs per Wavelog user id */
    public array $qsos = [];
}

/** Hash of the picture area above the QSO field panel, which card rendering leaves untouched. */
function cardArtHash(string $png): string
{
    $image = @imagecreatefromstring($png);
    if ($image === false) {
        return 'kein-bild';
    }
    $w = imagesx($image);
    $h = (int) floor(imagesy($image) * 0.75);
    $pixels = '';
    for ($y = 0; $y < $h; $y += 3) {
        for ($x = 0; $x < $w; $x += 3) {
            $pixels .= pack('N', imagecolorat($image, $x, $y));
        }
    }
    return $w . 'x' . imagesy($image) . ':' . hash('sha256', $pixels);
}

$fullScopes = ['station:read', 'qso:read', 'qso:write', 'lookup:read', 'confirmation:read'];
$pleskAppToken = 'wl2_' . bin2hex(random_bytes(20));
$pleskNewToken = 'wl2_' . bin2hex(random_bytes(20));
$pleskHttp = new PleskWavelogHttp();
$pleskHttp->tokens = [
    $pleskAppToken => ['owner' => 'DO4XY', 'user_id' => 1, 'scopes' => $fullScopes],
    $pleskNewToken => ['owner' => 'DL5NEU', 'user_id' => 5, 'scopes' => $fullScopes],
];
$pleskData = tempDir();
$pleskConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: $pleskAppToken,
    publicBaseUrl: 'http://testserver',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $pleskData,
    defaultDesign: testCardPath(),
    authMode: 'local',
);
$pleskStore = new Store($pleskData);
$pleskApp = new Application(
    $pleskConfig,
    new WavelogClient($pleskConfig->wavelogUrl, $pleskAppToken, $pleskHttp),
    new SmtpMailer($pleskConfig, static function (array $m): void {}),
    static fn(): ?string => null,
    static fn(): ?string => null,
    $pleskStore,
    1.0,
    new WavelogTheme($pleskStore, $pleskConfig->wavelogUrl, new class implements HttpClient {
        public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
        {
            return new HttpResponse(200, '');
        }
    }),
    static fn(string $token): WavelogClient => new WavelogClient('https://wavelog.test', $token, $pleskHttp),
);
$pleskApp->auth = new Auth($pleskStore, Auth::MODE_LOCAL);
$pleskStore->createUser('thomas', LocalUserDirectory::hashPassword('thomas-passwort'), AuthUser::ROLE_ADMIN, false);
$pleskStore->createUser('neu', LocalUserDirectory::hashPassword('neu-passwort-1'), AuthUser::ROLE_OPERATOR, false);
[, $pleskThomasCookie] = loginAs($pleskApp, 'thomas', 'thomas-passwort');
[, $pleskNewCookie] = loginAs($pleskApp, 'neu', 'neu-passwort-1');
$pleskNewCookies = [Auth::SESSION_COOKIE => $pleskNewCookie];
$pleskThomasHome = $pleskApp->handle('GET', '/', [], [], [], null, [Auth::SESSION_COOKIE => $pleskThomasCookie]);
$pleskCsrf = csrfFrom($pleskApp->handle('GET', '/konto', [], [], [], null, $pleskNewCookies)->body);
$saveToken = static fn(string $token): Response => $pleskApp->handle('POST', '/konto/token', [], ['csrf_token' => $pleskCsrf, 'wavelog_token' => $token], [], null, $pleskNewCookies);
$pleskSave = $saveToken($pleskNewToken);
$pleskNewHome = $pleskApp->handle('GET', '/', [], [], [], null, $pleskNewCookies);
$pleskCheck = $pleskApp->handle('POST', '/konto/token/pruefen', [], ['csrf_token' => $pleskCsrf], [], null, $pleskNewCookies);
check(
    $pleskThomasHome->status === 200 && str_contains($pleskThomasHome->body, 'DO4XY Heimat')
    && ($pleskSave->headers['Location'] ?? '') === '/konto?hinweis=token-gespeichert'
    && str_contains($pleskNewHome->body, 'DL5NEU Heimat') && !str_contains($pleskNewHome->body, 'DO4XY Heimat')
    && str_contains($pleskCheck->body, 'Verbindung in Ordnung: Wavelog-Konto DL5NEU, 1 Stationsprofil(e).'),
    'Wavelog hinter Plesk ohne Authorization-Header: der Token eines neuen Benutzers wird über X-API-Key geprüft, gespeichert und genutzt'
);

$pleskHttp->dropApiKey = true;
$pleskHeadersLost = $saveToken($pleskNewToken);
$pleskHttp->dropApiKey = false;
$pleskUnknown = $saveToken('wl2_' . bin2hex(random_bytes(20)));
$pleskHttp->failure = [401, 'token_expired'];
$pleskExpired = $saveToken($pleskNewToken);
$pleskHttp->failure = [403, 'club_access_revoked'];
$pleskClub = $saveToken($pleskNewToken);
$pleskHttp->failure = [429, 'rate_limited'];
$pleskThrottled = $saveToken($pleskNewToken);
$pleskHttp->failure = [503, 'unavailable'];
$pleskDown = $saveToken($pleskNewToken);
$pleskHttp->failure = null;
$pleskReason = static fn(Response $r, string $reason): bool => $r->status === 200
    && str_contains($r->body, 'Der Token wurde nicht gespeichert: ' . $reason);
check(
    $pleskReason($pleskHeadersLost, 'Wavelog hat keinen Token erhalten (Header Authorization und X-API-Key fehlen auf dem Weg zu Wavelog)')
    && $pleskReason($pleskUnknown, 'Wavelog kennt den Token nicht oder er wurde widerrufen')
    && $pleskReason($pleskExpired, 'Der Token ist in Wavelog abgelaufen')
    && $pleskReason($pleskClub, 'Token von Wavelog gesperrt (Club-Mitgliedschaft beendet)')
    && $pleskReason($pleskThrottled, 'Wavelog drosselt Anfragen von qsl-mail')
    && $pleskReason($pleskDown, 'Wavelog meldet einen Serverfehler (HTTP 503)'),
    'Konto-Seite nennt den echten Grund: kein Token angekommen, unbekannt/widerrufen, abgelaufen, Club gesperrt, gedrosselt, Serverfehler'
);

$pleskReadOnly = 'wl2_' . bin2hex(random_bytes(20));
$pleskNoLookup = 'wl2_' . bin2hex(random_bytes(20));
$pleskHttp->tokens[$pleskReadOnly] = ['owner' => 'DL5NEU', 'user_id' => 5, 'scopes' => ['station:read', 'qso:read']];
$pleskHttp->tokens[$pleskNoLookup] = ['owner' => 'DL5NEU', 'user_id' => 5, 'scopes' => ['station:read', 'qso:read', 'qso:write']];
$pleskStoredBefore = $pleskStore->getAccount((int) $pleskStore->accountIdForIdentity('local', (string) $pleskStore->getUserByUsername('neu')['id']));
$pleskReadOnlySave = $saveToken($pleskReadOnly);
$pleskStoredAfter = $pleskStore->getAccount((int) $pleskStore->accountIdForIdentity('local', (string) $pleskStore->getUserByUsername('neu')['id']));
$pleskNoLookupSave = $saveToken($pleskNoLookup);
$pleskNoLookupPage = $pleskApp->handle('GET', '/konto', ['hinweis' => 'token-gespeichert', 'ohne' => 'lookup:read,confirmation:read,erfunden:read'], [], [], null, $pleskNewCookies);
check(
    $pleskReason($pleskReadOnlySave, 'Dem Token fehlen Rechte, ohne die qsl-mail nicht arbeiten kann: qso:write.')
    && $pleskStoredAfter['token_hint'] === $pleskStoredBefore['token_hint']
    && ($pleskNoLookupSave->headers['Location'] ?? '') === '/konto?hinweis=token-gespeichert&ohne=' . rawurlencode('lookup:read,confirmation:read')
    && str_contains($pleskNoLookupPage->body, 'ohne lookup:read keine Namenssuche über Wavelog')
    && str_contains($pleskNoLookupPage->body, 'ohne confirmation:read') && !str_contains($pleskNoLookupPage->body, 'erfunden'),
    'Fehlen dem Token Pflichtrechte, wird er mit Namen der Rechte abgelehnt und der bisherige bleibt; fehlende optionale Rechte werden nur erklärt'
);

$pleskHttp->tokens[$pleskNoLookup]['scopes'] = ['qso:read', 'qso:write'];
$pleskScopeHome = $pleskApp->handle('GET', '/', [], [], [], null, $pleskNewCookies);
$pleskScopeAccount = $pleskStore->getAccount((int) $pleskStore->accountIdForIdentity('local', (string) $pleskStore->getUserByUsername('neu')['id']));
$pleskHttp->dropApiKey = true;
$pleskLostHome = $pleskApp->handle('GET', '/', [], [], [], null, $pleskNewCookies);
$pleskLostAccount = $pleskStore->getAccount((int) $pleskStore->accountIdForIdentity('local', (string) $pleskStore->getUserByUsername('neu')['id']));
$pleskHttp->dropApiKey = false;
check(
    str_contains($pleskScopeHome->body, 'Dem Wavelog-API-Token fehlt das Recht station:read.') && $pleskScopeAccount['token_invalid'] === false
    && $pleskLostAccount['token_invalid'] === false,
    'Fehlendes Recht beim Abruf wird verständlich gemeldet; ein unterwegs verlorener Header markiert den gespeicherten Token nicht als widerrufen'
);

$pleskWlEnv = new Harness(sampleQso());
$pleskWlEnv->fake->tokenOwners = [
    $pleskNewToken => ['owner' => 'DL5NEU', 'user_id' => 5, 'scopes' => $fullScopes],
    $pleskAppToken => ['owner' => 'DO4XY', 'user_id' => 1, 'scopes' => $fullScopes],
];
$pleskWlEnv->fake->logins = ['dl5neu' => ['password' => 'neu-passwort-1', 'user_id' => 5, 'callsign' => 'DL5NEU']];
$pleskWlEnv->app->auth = new Auth($pleskWlEnv->app->store, Auth::MODE_WAVELOG, null, new WavelogUserDirectory($pleskWlEnv->app->store, $pleskWlEnv->fake));
[, $pleskWlCookie] = loginAs($pleskWlEnv->app, 'dl5neu', 'neu-passwort-1');
$pleskWlCookies = [Auth::SESSION_COOKIE => $pleskWlCookie];
$pleskWlCsrf = csrfFrom($pleskWlEnv->app->handle('GET', '/konto', [], [], [], null, $pleskWlCookies)->body);
$pleskWlForeign = $pleskWlEnv->app->handle('POST', '/konto/token', [], ['csrf_token' => $pleskWlCsrf, 'wavelog_token' => $pleskAppToken], [], null, $pleskWlCookies);
$pleskWlEnv->fake->tokenFailure = 401;
$pleskWlEnv->fake->tokenFailureCode = 'unauthorized';
$pleskWlLostLogin = wlSaveToken($pleskWlEnv->app, $pleskWlCookies, $pleskNewToken);
$pleskWlEnv->fake->tokenFailure = null;
$pleskWlEnv->fake->tokenFailureCode = null;
$pleskLogs = json_encode($pleskStore->listAuthLog(200)) . json_encode($pleskWlEnv->app->store->listAuthLog(200));
check(
    $pleskReason($pleskWlForeign, 'Der Token ist nicht korrekt.')
    && !str_contains($pleskWlForeign->body, 'DO4XY')
    && !str_contains($pleskWlForeign->body, 'angemeldet ist')
    && !str_contains($pleskWlForeign->body, 'gehört zum Wavelog-Konto')
    && $pleskWlLostLogin->status === 200
    && str_contains($pleskLogs, 'Wavelog hat keinen Token erhalten') && str_contains($pleskLogs, 'Der Token ist in Wavelog abgelaufen')
    && str_contains($pleskLogs, 'qso:write') && str_contains($pleskLogs, 'Der Token ist nicht korrekt')
    && !str_contains($pleskLogs, 'Der Token geh\u00f6rt zum Wavelog-Konto')
    && !str_contains($pleskLogs, $pleskNewToken) && !str_contains($pleskLogs, $pleskAppToken) && !str_contains($pleskLogs, $pleskReadOnly),
    'Modus wavelog: fremder Token gilt als nicht korrekt, ohne fremdes oder angemeldetes Rufzeichen; Anmeldeprotokoll hält den Grund fest, nie den Token'
);

check(
    CurlHttpClient::mayFollowRedirect('http://do4xy.de/Wavelog/index.php/api/v2/token', 'https://do4xy.de/Wavelog/index.php/api/v2/token')
    && CurlHttpClient::mayFollowRedirect('https://do4xy.de/a', 'https://DO4XY.de/b')
    && !CurlHttpClient::mayFollowRedirect('https://do4xy.de/a', 'http://do4xy.de/a')
    && !CurlHttpClient::mayFollowRedirect('https://do4xy.de/a', 'https://evil.example/a')
    && !CurlHttpClient::mayFollowRedirect('https://do4xy.de/a', 'https://do4xy.de:8443/a')
    && !CurlHttpClient::mayFollowRedirect('https://do4xy.de/a', '/relativ'),
    'Weiterleitungen mit Token nur auf demselben Host (http zu https erlaubt, nie zurück, kein anderer Port)'
);

$redirectDir = tempDir();
file_put_contents($redirectDir . '/router.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$port = $_SERVER['SERVER_PORT'];
if ($path === '/gleich') { header('Location: http://127.0.0.1:' . $port . '/echo', true, 302); exit; }
if ($path === '/fremd') { header('Location: http://localhost:' . $port . '/echo', true, 302); exit; }
header('Content-Type: application/json');
echo json_encode(['host' => $_SERVER['HTTP_HOST'], 'key' => $_SERVER['HTTP_X_API_KEY'] ?? null, 'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? null]);
PHP);
$redirectPort = 0;
$redirectServer = null;
for ($try = 0; $try < 5 && $redirectServer === null; $try++) {
    $redirectPort = random_int(20000, 60000);
    $candidate = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $redirectPort, $redirectDir . '/router.php'],
        [1 => ['file', $redirectDir . '/server-out.log', 'w'], 2 => ['file', $redirectDir . '/server-err.log', 'w']],
        $redirectPipes
    );
    for ($wait = 0; $wait < 40; $wait++) {
        $probe = @fsockopen('127.0.0.1', $redirectPort, $errno, $errstr, 0.1);
        if ($probe !== false) {
            fclose($probe);
            $redirectServer = $candidate;
            break;
        }
        usleep(50_000);
    }
    if ($redirectServer === null && is_resource($candidate)) {
        proc_terminate($candidate);
    }
}
$curlSecret = 'wl2_' . bin2hex(random_bytes(20));
$curl = new CurlHttpClient();
$sameHost = $redirectServer !== null ? $curl->request('GET', 'http://127.0.0.1:' . $redirectPort . '/gleich', ['X-API-Key' => $curlSecret, 'Authorization' => 'Bearer ' . $curlSecret]) : null;
$otherHost = $redirectServer !== null ? $curl->request('GET', 'http://127.0.0.1:' . $redirectPort . '/fremd', ['X-API-Key' => $curlSecret]) : null;
$otherHostAnonymous = $redirectServer !== null ? $curl->request('GET', 'http://127.0.0.1:' . $redirectPort . '/fremd') : null;
if ($redirectServer !== null) {
    proc_terminate($redirectServer);
    proc_close($redirectServer);
}
$sameHostData = json_decode((string) $sameHost?->body, true);
$anonymousData = json_decode((string) $otherHostAnonymous?->body, true);
check(
    $redirectServer !== null && $sameHost?->status === 200 && ($sameHostData['key'] ?? null) === $curlSecret && ($sameHostData['auth'] ?? null) === 'Bearer ' . $curlSecret
    && $otherHost?->status === 302 && !str_contains((string) $otherHost->body, $curlSecret)
    && $otherHostAnonymous?->status === 200 && ($anonymousData['host'] ?? '') === 'localhost:' . $redirectPort,
    'curl folgt Weiterleitungen mit Token auf demselben Host samt Headern, gibt sie an andere Hosts nicht weiter; Anfragen ohne Token folgen wie bisher'
);

// ---------------------------------------------------------------------------
// Kartendesign neuer Benutzer: Standardkarte der eigenen Station statt DO4XY-Karte
// ---------------------------------------------------------------------------

$cardHttp = new PleskWavelogHttp();
$cardAppToken = 'wl2_' . bin2hex(random_bytes(20));
$cardNeuToken = 'wl2_' . bin2hex(random_bytes(20));
$cardZweiToken = 'wl2_' . bin2hex(random_bytes(20));
$cardHttp->tokens = [
    $cardAppToken => ['owner' => 'DO4XY', 'user_id' => 1, 'scopes' => $fullScopes, 'city' => 'Kelkheim', 'grid' => 'JO40FE'],
    $cardNeuToken => ['owner' => 'DL5NEU', 'user_id' => 5, 'scopes' => $fullScopes, 'city' => 'Hamburg', 'grid' => 'JO53AN'],
    $cardZweiToken => ['owner' => 'DL6ZWO', 'user_id' => 6, 'scopes' => $fullScopes, 'city' => 'München', 'grid' => 'JN58TD'],
];
$cardQso = static fn(int $id, int $stationId, string $call): array => [
    'id' => $id, 'station_id' => $stationId, 'call' => $call, 'qso_date' => '2026-12-20 14:05:00', 'band' => '20m',
    'mode' => 'SSB', 'freq' => '14200000', 'rst_sent' => '59', 'qsl_sent' => 'N', 'qsl_rcvd' => 'N',
    'email' => strtolower($call) . '@example.org',
];
$cardHttp->qsos = [5 => [$cardQso(501, 15, 'OE1XYZ')], 6 => [$cardQso(601, 16, 'SP5ABC')]];
$cardData = tempDir();
$cardMails = [];
$cardConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: $cardAppToken,
    publicBaseUrl: 'http://testserver',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $cardData,
    defaultDesign: $withdrawnCard,
    authMode: 'local',
    cardsDir: $cardData . '/karten',
);
$cardStore = new Store($cardData, $cardData . '/karten');
$cardApp = new Application(
    $cardConfig,
    new WavelogClient($cardConfig->wavelogUrl, $cardAppToken, $cardHttp),
    new SmtpMailer($cardConfig, static function (array $m) use (&$cardMails): void {
        $cardMails[] = $m;
    }),
    static fn(): ?string => null,
    static fn(): ?string => null,
    $cardStore,
    1.0,
    new WavelogTheme($cardStore, $cardConfig->wavelogUrl, new class implements HttpClient {
        public function request(string $method, string $url, array $headers = [], ?string $body = null, ?float $timeout = null): HttpResponse
        {
            return new HttpResponse(200, '');
        }
    }),
    static fn(string $token): WavelogClient => new WavelogClient('https://wavelog.test', $token, $cardHttp),
);
$cardApp->auth = new Auth($cardStore, Auth::MODE_LOCAL);
$cardStore->createUser('thomas', LocalUserDirectory::hashPassword('thomas-passwort'), AuthUser::ROLE_ADMIN, false);
$cardStore->createUser('neu', LocalUserDirectory::hashPassword('neu-passwort-1'), AuthUser::ROLE_OPERATOR, false);
$cardStore->createUser('zwei', LocalUserDirectory::hashPassword('zwei-passwort-1'), AuthUser::ROLE_OPERATOR, false);
$cardCookies = [];
foreach (['thomas' => 'thomas-passwort', 'neu' => 'neu-passwort-1', 'zwei' => 'zwei-passwort-1'] as $cardUser => $cardPassword) {
    [, $cookie] = loginAs($cardApp, $cardUser, $cardPassword);
    $cardCookies[$cardUser] = [Auth::SESSION_COOKIE => $cookie];
}
$cardGet = static fn(string $user, string $path, array $query = []): Response => $cardApp->handle('GET', $path, $query, [], [], null, $cardCookies[$user]);
$cardAccountId = static fn(string $user): int => (int) $cardStore->accountIdForIdentity('local', (string) $cardStore->getUserByUsername($user)['id']);

$cardNeuBeforeToken = $cardGet('neu', '/kartendesign');
foreach (['neu' => $cardNeuToken, 'zwei' => $cardZweiToken] as $cardUser => $cardToken) {
    $csrf = csrfFrom($cardGet($cardUser, '/konto')->body);
    $cardApp->handle('POST', '/konto/token', [], ['csrf_token' => $csrf, 'wavelog_token' => $cardToken], [], null, $cardCookies[$cardUser]);
}
$cardNeuPage = $cardGet('neu', '/kartendesign');
$cardZweiPage = $cardGet('zwei', '/kartendesign');
$cardThomasPage = $cardGet('thomas', '/kartendesign');
$cardNeuDesign = $cardGet('neu', '/design/15');
$cardZweiDesign = $cardGet('zwei', '/design/16');
$cardThomasDesign = $cardGet('thomas', '/design/11');
$cardNeuForeign = $cardGet('neu', '/design/16');
$cardExpected = static fn(string $call, string $city, string $grid): string => Cards::stationDefault([
    'callsign' => $call, 'name' => $call . ' Heimat', 'city' => $city, 'gridsquare' => $grid, 'country' => 'GERMANY',
]);
$cardNeuExpected = $cardExpected('DL5NEU', 'Hamburg', 'JO53AN');
$cardZweiExpected = $cardExpected('DL6ZWO', 'München', 'JN58TD');
$cardFixture = Cards::toPng((string) file_get_contents(testCardPath()));
$cardNeuFiles = glob($cardData . '/designs/' . $cardAccountId('neu') . '/standard/15-*.png') ?: [];
$cardZweiFiles = glob($cardData . '/designs/' . $cardAccountId('zwei') . '/standard/16-*.png') ?: [];
check(
    str_contains($cardNeuBeforeToken->body, 'noch kein Wavelog-API-Token hinterlegt')
    && str_contains($cardNeuBeforeToken->body, 'Erst unter <a href="/konto">Konto</a> den Token hinterlegen')
    && !str_contains($cardNeuBeforeToken->body, 'DO4XY'),
    'Kartendesign ohne eigenen Token sagt, dass Stationen und Standardkarte erst nach dem Token unter Konto kommen'
);
check(
    $cardNeuDesign->status === 200 && $cardNeuDesign->body === $cardNeuExpected
    && $cardZweiDesign->status === 200 && $cardZweiDesign->body === $cardZweiExpected
    && $cardNeuExpected !== $cardZweiExpected
    && cardArtHash($cardNeuDesign->body) !== cardArtHash($cardFixture) && cardArtHash($cardZweiDesign->body) !== cardArtHash($cardFixture)
    && Cards::a6Dimensions(874, 620) === [(int) imagesx(imagecreatefromstring($cardNeuDesign->body)), (int) imagesy(imagecreatefromstring($cardNeuDesign->body))]
    && count($cardNeuFiles) === 1 && count($cardZweiFiles) === 1
    && $cardThomasDesign->status === 200 && $cardThomasDesign->body !== $cardFixture,
    'Zwei neue Benutzer bekommen je die Standardkarte ihrer eigenen Wavelog-Station (eigener Ordner data/designs/<konto>/), die zurückgezogene Karte wird nicht verteilt'
);
check(
    str_contains($cardNeuPage->body, 'Verfügbare Kartendesigns für <span class="callsign">DL5NEU</span>')
    && str_contains($cardNeuPage->body, '<strong class="design-name">Standardkarte DL5NEU</strong>')
    && str_contains($cardNeuPage->body, 'Standardkarte aus dem Wavelog-Stationsprofil')
    && !str_contains($cardNeuPage->body, 'DO4XY-Karte') && !str_contains($cardNeuPage->body, 'DL6ZWO')
    && str_contains($cardZweiPage->body, 'Verfügbare Kartendesigns für <span class="callsign">DL6ZWO</span>') && !str_contains($cardZweiPage->body, 'DL5NEU')
    && !str_contains($cardThomasPage->body, 'DO4XY-Karte')
    && str_contains($cardThomasPage->body, 'Standardkarte'),
    'Kartendesign-Seite nennt je Benutzer die eigene Station und woher die Vorgabe kommt'
);
check(
    $cardNeuForeign->status === 200 && $cardNeuForeign->body !== $cardZweiExpected && $cardNeuForeign->body !== $cardNeuExpected
    && cardArtHash($cardNeuForeign->body) !== cardArtHash($cardFixture),
    'Fremde Station-ID liefert weder die Karte des anderen Benutzers noch eine zurückgezogene Vorgabekarte'
);

$cardSendCsrf = csrfFrom($cardGet('neu', '/', ['station_id' => '15'])->body);
$cardApp->handle('POST', '/senden', [], withDesign(['csrf_token' => $cardSendCsrf, 'station_id' => '15', 'qso_id' => ['501']], 'station'), [], null, $cardCookies['neu']);
$cardSendCsrf = csrfFrom($cardGet('zwei', '/', ['station_id' => '16'])->body);
$cardApp->handle('POST', '/senden', [], withDesign(['csrf_token' => $cardSendCsrf, 'station_id' => '16', 'qso_id' => ['601']], 'station'), [], null, $cardCookies['zwei']);
$cardMailTo = static function (string $to) use (&$cardMails): ?array {
    foreach ($cardMails as $mail) {
        if (str_contains(json_encode($mail['to'] ?? ''), $to)) {
            return $mail;
        }
    }
    return null;
};
$cardNeuMail = $cardMailTo('oe1xyz@example.org');
$cardZweiMail = $cardMailTo('sp5abc@example.org');
check(
    $cardNeuMail !== null && cardArtHash((string) $cardNeuMail['attachment']) === cardArtHash($cardNeuExpected)
    && $cardZweiMail !== null && cardArtHash((string) $cardZweiMail['attachment']) === cardArtHash($cardZweiExpected)
    && str_starts_with((string) ($cardNeuMail['attachment_name'] ?? ''), 'qsl-DL5NEU-OE1XYZ-'),
    'Versendete Karten neuer Benutzer zeigen die Standardkarte der eigenen Station'
);

$cardHttp->tokens[$cardNeuToken]['city'] = 'Lübeck';
$cardNeuMoved = $cardGet('neu', '/design/15');
$cardNeuFilesAfter = glob($cardData . '/designs/' . $cardAccountId('neu') . '/standard/15-*.png') ?: [];
check(
    $cardNeuMoved->body === $cardExpected('DL5NEU', 'Lübeck', 'JO53AN') && count($cardNeuFilesAfter) === 1 && $cardNeuFilesAfter !== $cardNeuFiles,
    'Ändert sich das Stationsprofil in Wavelog, erzeugt qsl-mail die Standardkarte neu und räumt die alte weg'
);

// ---------------------------------------------------------------------------
// Mehrere Kartendesigns: Admin-Blankokarten für alle, eigene Designs je Konto, Wahl je Versandlauf
// ---------------------------------------------------------------------------
$artPng = static function (int $r, int $g, int $b, int $w = 592, int $h = 420): string {
    $image = imagecreatetruecolor($w, $h);
    imagefilledrectangle($image, 0, 0, $w - 1, $h - 1, imagecolorallocate($image, $r, $g, $b));
    imagefilledellipse($image, (int) ($w * 0.3), (int) ($h * 0.3), (int) ($w * 0.3), (int) ($h * 0.3), imagecolorallocate($image, 255 - $r, 255 - $g, 255 - $b));
    ob_start();
    imagepng($image);
    return (string) ob_get_clean();
};
$cardPost = static fn(string $user, string $path, array $post, array $files = []): Response => $cardApp->handle(
    'POST', $path, [], $post + ['csrf_token' => csrfFrom($cardGet($user, '/kartendesign')->body)], $files, null, $cardCookies[$user]
);
$designIdByName = static function (string $name) use ($cardStore): ?int {
    foreach ([Store::DESIGN_BLANK, Store::DESIGN_OWN] as $scope) {
        $stmt = (new PDO('sqlite:' . $cardStore->dataDir . '/qslmail.db'))->prepare('SELECT id FROM card_designs WHERE name = ? AND scope = ?');
        $stmt->execute([$name, $scope]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }
    }
    return null;
};
$blankArt = $artPng(30, 110, 60);
$ownArt = $artPng(150, 40, 40);
$adminBlankUpload = $cardPost('thomas', '/kartendesign/hochladen', ['scope' => 'blank', 'name' => 'Blanko Leuchtturm', 'station_id' => '11'], ['design' => uploadFile($blankArt, 'leuchtturm.png')]);
$operatorBlankUpload = $cardPost('neu', '/kartendesign/hochladen', ['scope' => 'blank', 'name' => 'Darf nicht', 'station_id' => '15'], ['design' => uploadFile($blankArt, 'x.png')]);
$neuOwnUpload = $cardPost('neu', '/kartendesign/hochladen', ['scope' => 'own', 'name' => 'Neu privat', 'station_id' => '15'], ['design' => uploadFile($ownArt, 'privat.png')]);
$blankId = (int) $designIdByName('Blanko Leuchtturm');
$neuOwnId = (int) $designIdByName('Neu privat');
$blankExpectedArt = cardArtHash(Cards::toPng($blankArt));
$neuDesignPage = $cardGet('neu', '/kartendesign', ['station_id' => '15']);
$zweiDesignPage = $cardGet('zwei', '/kartendesign', ['station_id' => '16']);
$zweiHome = $cardGet('zwei', '/', ['station_id' => '16']);
$zweiBlankImage = $cardGet('zwei', '/kartendesign/bild', ['design' => (string) $blankId, 'station_id' => '16']);
$zweiForeignImage = $cardGet('zwei', '/kartendesign/bild', ['design' => (string) $neuOwnId, 'station_id' => '16']);
$neuOwnImage = $cardGet('neu', '/kartendesign/bild', ['design' => (string) $neuOwnId, 'station_id' => '15']);
$blankStored = $cardStore->getDesign($blankId);
check(
    is_array($blankStored)
    && str_starts_with($cardStore->designFilePath($blankStored), $cardData . '/karten/')
    && is_file($cardStore->designFilePath($blankStored)),
    'Admin-Upload einer Standardkarte landet im gemeinsamen Kartenordner'
);
check(
    $adminBlankUpload->status === 303 && $blankId > 0 && str_contains(urldecode((string) ($adminBlankUpload->headers['Location'] ?? '')), 'steht jetzt allen Benutzern zur Verfügung')
    && str_contains($neuDesignPage->body, '<strong class="design-name">Blanko Leuchtturm</strong>')
    && str_contains($zweiDesignPage->body, '<strong class="design-name">Blanko Leuchtturm</strong>')
    && str_contains($zweiDesignPage->body, 'Standardkarte (vom Administrator bereitgestellt)')
    && str_contains($zweiHome->body, '<optgroup label="Standardkarten">')
    && str_contains($zweiHome->body, '<option value="' . $blankId . '" data-image-url="/kartendesign/bild?design=' . $blankId . '&amp;station_id=16" data-name="Blanko Leuchtturm">Blanko Leuchtturm</option>')
    && $zweiBlankImage->status === 200 && cardArtHash($zweiBlankImage->body) === $blankExpectedArt
    && !str_contains($zweiDesignPage->body, 'action="/kartendesign/umbenennen"')
    && !str_contains($zweiDesignPage->body, 'Standardkarte für alle Benutzer bereitstellen'),
    'Admin-Upload einer Blanko-Karte ist für alle Benutzer sichtbar und wählbar; Betreiber dürfen sie nicht verwalten'
);
check(
    $operatorBlankUpload->status === 403 && $designIdByName('Darf nicht') === null,
    'Betreiber können keine Blanko-Karten für alle hochladen (403)'
);
check(
    $neuOwnUpload->status === 303 && $neuOwnId > 0
    && str_contains($neuDesignPage->body, '<strong class="design-name">Neu privat</strong>')
    && $neuOwnImage->status === 200 && cardArtHash($neuOwnImage->body) === cardArtHash(Cards::toPng($ownArt))
    && !str_contains($zweiDesignPage->body, 'Neu privat') && !str_contains($zweiHome->body, 'Neu privat')
    && $zweiForeignImage->status === 404
    && !str_contains($cardGet('thomas', '/kartendesign', ['station_id' => '11'])->body, 'Neu privat'),
    'Eigene Designs sind für andere Benutzer unsichtbar, auch für den Administrator; das Bild liefert für Fremde 404'
);

$zweiCsrf = csrfFrom($zweiHome->body);
$cardMailsBefore = count($cardMails);
$zweiSendForeign = $cardApp->handle('POST', '/senden', [], withDesign(['csrf_token' => $zweiCsrf, 'station_id' => '16', 'qso_id' => ['601']], (string) $neuOwnId), [], null, $cardCookies['zwei']);
$zweiRenameForeign = $cardPost('zwei', '/kartendesign/umbenennen', ['design_id' => (string) $neuOwnId, 'name' => 'Gekapert', 'station_id' => '16']);
$zweiRemoveForeign = $cardPost('zwei', '/kartendesign/entfernen', ['design_id' => (string) $neuOwnId, 'station_id' => '16']);
$zweiRemoveBlank = $cardPost('zwei', '/kartendesign/entfernen', ['design_id' => (string) $blankId, 'station_id' => '16']);
check(
    str_contains(urldecode((string) ($zweiSendForeign->headers['Location'] ?? '')), 'error=Das gewählte Kartendesign ist nicht verfügbar')
    && count($cardMails) === $cardMailsBefore
    && str_contains(urldecode((string) ($zweiRenameForeign->headers['Location'] ?? '')), 'Kartendesign nicht gefunden')
    && str_contains(urldecode((string) ($zweiRemoveForeign->headers['Location'] ?? '')), 'Kartendesign nicht gefunden')
    && $zweiRemoveBlank->status === 403
    && $designIdByName('Neu privat') === $neuOwnId && $designIdByName('Gekapert') === null
    && $cardStore->getDesign($blankId)['removed_at'] === null,
    'Fremde eigene Designs lassen sich weder versenden noch umbenennen oder entfernen; Blanko-Karten entfernt nur ein Admin'
);

$neuHome = $cardGet('neu', '/', ['station_id' => '15']);
$neuCsrf = csrfFrom($neuHome->body);
$cardMailsBefore = count($cardMails);
$noDesignSend = $cardApp->handle('POST', '/senden', [], ['csrf_token' => $neuCsrf, 'station_id' => '15', 'qso_id' => ['501']], [], null, $cardCookies['neu']);
$emptyDesignSend = $cardApp->handle('POST', '/senden', [], ['csrf_token' => $neuCsrf, 'station_id' => '15', 'qso_id' => ['501'], 'design' => '', 'design_confirmed' => '1'], [], null, $cardCookies['neu']);
$twoDesignSend = $cardApp->handle('POST', '/senden', [], ['csrf_token' => $neuCsrf, 'station_id' => '15', 'qso_id' => ['501'], 'design' => [(string) $blankId, (string) $neuOwnId], 'design_confirmed' => '1'], [], null, $cardCookies['neu']);
$unconfirmedSend = $cardApp->handle('POST', '/senden', [], ['csrf_token' => $neuCsrf, 'station_id' => '15', 'qso_id' => ['501'], 'design' => (string) $blankId], [], null, $cardCookies['neu']);
check(
    str_contains(urldecode((string) ($noDesignSend->headers['Location'] ?? '')), 'error=Kein Kartendesign gewählt')
    && str_contains(urldecode((string) ($emptyDesignSend->headers['Location'] ?? '')), 'error=Kein Kartendesign gewählt')
    && str_contains(urldecode((string) ($twoDesignSend->headers['Location'] ?? '')), 'error=Kein Kartendesign gewählt')
    && str_contains(urldecode((string) ($unconfirmedSend->headers['Location'] ?? '')), 'error=Das Kartendesign für diesen Versandlauf wurde nicht bestätigt')
    && count($cardMails) === $cardMailsBefore
    && str_contains($neuHome->body, '<option value="" selected>— Design wählen —</option>') === false
    && str_contains($neuHome->body, '<input type="checkbox" name="design_confirmed" value="1" id="send-design-confirmed" required>'),
    'Versand ohne gewähltes (oder mit mehreren) Design oder ohne Bestätigung wird abgelehnt, es geht keine Mail raus'
);

$neuPreviewPage = $cardGet('neu', '/vorschau/501', ['station_id' => '15', 'design' => (string) $blankId]);
$neuPreviewCard = $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $blankId]);
$neuPreviewForeign = $cardGet('zwei', '/vorschau/601/karte', ['station_id' => '16', 'design' => (string) $neuOwnId]);
check(
    $neuPreviewPage->status === 200 && str_contains($neuPreviewPage->body, 'Kartendesign: <strong>Blanko Leuchtturm</strong>')
    && str_contains($neuPreviewPage->body, 'src="/vorschau/501/karte?station_id=15&amp;design=' . $blankId . '"')
    && cardArtHash($neuPreviewCard->body) === $blankExpectedArt
    && $neuPreviewForeign->status === 404,
    'Vorschau vor dem Versand zeigt das gewählte Design; fremde Designs gibt es auch in der Vorschau nicht'
);

$cardMailsBefore = count($cardMails);
$blankSend = $cardApp->handle('POST', '/senden', [], withDesign(['csrf_token' => $neuCsrf, 'station_id' => '15', 'qso_id' => ['501']], (string) $blankId), [], null, $cardCookies['neu']);
$blankMail = $cardMails[$cardMailsBefore] ?? [];
preg_match('#/bestaetigen/([A-Za-z0-9_-]+)#', (string) ($blankMail['text'] ?? ''), $blankTokenMatch);
$blankToken = $blankTokenMatch[1] ?? '';
$blankRecord = $cardStore->getByToken($blankToken) ?? [];
$blankRun = $cardStore->getRun((int) ($blankRecord['run_id'] ?? 0));
$neuProtocol = $cardGet('neu', '/protokoll');
$neuHomeAfter = $cardGet('neu', '/', ['station_id' => '15']);
check(
    str_contains(urldecode((string) ($blankSend->headers['Location'] ?? '')), '1 Karte(n) gesendet mit Design „Blanko Leuchtturm“')
    && count($cardMails) === $cardMailsBefore + 1
    && cardArtHash((string) ($blankMail['attachment'] ?? '')) === $blankExpectedArt
    && (int) ($blankRecord['design_id'] ?? 0) === $blankId && ($blankRecord['design_name'] ?? '') === 'Blanko Leuchtturm'
    && $blankRun !== null && (int) $blankRun['design_id'] === $blankId && $blankRun['finished_at'] !== null
    && str_contains($neuProtocol->body, 'Design: Blanko Leuchtturm · Versandlauf ' . (int) $blankRun['id']),
    'Versand nutzt das gewählte Design für den ganzen Lauf und vermerkt es im Protokoll'
);
check(
    str_contains($neuHomeAfter->body, '<option value="' . $blankId . '" data-image-url="/kartendesign/bild?design=' . $blankId . '&amp;station_id=15" data-name="Blanko Leuchtturm" selected>')
    && str_contains($neuHomeAfter->body, 'Vorausgewählt ist das zuletzt genutzte Design. Ohne Bestätigung wird nichts versendet.')
    && str_contains($neuHomeAfter->body, '<input type="checkbox" name="design_confirmed" value="1" id="send-design-confirmed" required>')
    && str_contains($neuHomeAfter->body, 'href="/vorschau/501?station_id=15&amp;design=' . $blankId . '"'),
    'Die zuletzt genutzte Wahl ist vorausgewählt, die Bestätigung bleibt aber leer und muss gesetzt werden'
);

$confirmCardBefore = $cardApp->handle('GET', '/bestaetigen/' . $blankToken . '/karte');
$runId = $cardStore->startRun(15, $blankId, 'Blanko Leuchtturm');
$removeDuringRun = $cardPost('thomas', '/kartendesign/entfernen', ['design_id' => (string) $blankId, 'station_id' => '11']);
$stillVisibleDuringRun = $cardStore->getDesign($blankId)['removed_at'] === null;
$cardStore->finishRun($runId);
$renameBlank = $cardPost('thomas', '/kartendesign/umbenennen', ['design_id' => (string) $blankId, 'name' => 'Blanko Leuchtturm 2026', 'station_id' => '11']);
$neuSeesRename = str_contains($cardGet('neu', '/kartendesign', ['station_id' => '15'])->body, '<strong class="design-name">Blanko Leuchtturm 2026</strong>');
$removeAfterRun = $cardPost('thomas', '/kartendesign/entfernen', ['design_id' => (string) $blankId, 'station_id' => '11']);
$confirmCardAfter = $cardApp->handle('GET', '/bestaetigen/' . $blankToken . '/karte');
$confirmPageAfter = $cardApp->handle('GET', '/bestaetigen/' . $blankToken);
$neuProtocolAfter = $cardGet('neu', '/protokoll');
$neuHomeAfterRemoval = $cardGet('neu', '/', ['station_id' => '15']);
$neuRemovedImage = $cardGet('neu', '/kartendesign/bild', ['design' => (string) $blankId, 'station_id' => '15']);
$neuSendRemoved = $cardApp->handle('POST', '/senden', [], withDesign(['csrf_token' => $neuCsrf, 'station_id' => '15', 'qso_id' => ['501']], (string) $blankId), [], null, $cardCookies['neu']);
check(
    str_contains(urldecode((string) ($removeDuringRun->headers['Location'] ?? '')), 'wird gerade von einem laufenden Versand verwendet')
    && $stillVisibleDuringRun
    && $renameBlank->status === 303 && $neuSeesRename
    && str_contains(urldecode((string) ($removeAfterRun->headers['Location'] ?? '')), 'entfernt. Bereits versendete Karten')
    && $cardStore->getDesign($blankId)['removed_at'] !== null
    && $neuRemovedImage->status === 404 && !str_contains($neuHomeAfterRemoval->body, 'Blanko Leuchtturm')
    && str_contains($neuHomeAfterRemoval->body, '<option value="" selected>— Design wählen —</option>')
    && str_contains(urldecode((string) ($neuSendRemoved->headers['Location'] ?? '')), 'error=Das gewählte Kartendesign ist nicht verfügbar'),
    'Admin benennt Blanko-Karten um und entfernt sie erst, wenn kein laufender Versand sie braucht; danach ist sie nicht mehr wählbar'
);
check(
    $confirmCardBefore->status === 200 && $confirmCardAfter->status === 200
    && $confirmCardAfter->body === $confirmCardBefore->body && $confirmCardAfter->body === ($blankMail['attachment'] ?? null)
    && cardArtHash($confirmCardAfter->body) === $blankExpectedArt
    && $confirmPageAfter->status === 200
    && str_contains($neuProtocolAfter->body, 'Design: Blanko Leuchtturm · Versandlauf')
    && ($cardStore->getByToken($blankToken)['design_name'] ?? '') === 'Blanko Leuchtturm',
    'Bestätigungslink zeigt die Karte mit dem Design ihres Versands, auch nach Umbenennen und Entfernen der Vorlage; das Protokoll bleibt nachvollziehbar'
);

$cardMailsBefore = count($cardMails);
$ownSend = $cardApp->handle('POST', '/senden', [], withDesign(['csrf_token' => $neuCsrf, 'station_id' => '15', 'qso_id' => ['501']], (string) $neuOwnId), [], null, $cardCookies['neu']);
$ownMail = $cardMails[$cardMailsBefore] ?? [];
check(
    str_contains(urldecode((string) ($ownSend->headers['Location'] ?? '')), 'gesendet mit Design „Neu privat“')
    && cardArtHash((string) ($ownMail['attachment'] ?? '')) === cardArtHash(Cards::toPng($ownArt))
    && cardArtHash((string) ($ownMail['attachment'] ?? '')) !== $blankExpectedArt
    && cardArtHash($cardApp->handle('GET', '/bestaetigen/' . $blankToken . '/karte')->body) === $blankExpectedArt,
    'Ein späterer Lauf mit eigenem Design ändert die Karte früherer Bestätigungslinks nicht'
);

$layoutJson = static fn(array $elements): string => json_encode(['elements' => $elements], JSON_UNESCAPED_UNICODE);
$callLayout = $layoutJson([[
    'id' => 'call1', 'type' => 'field', 'field' => 'call', 'x' => 0.08, 'y' => 0.12, 'w' => 0.4,
    'font' => 'sans', 'size' => 18, 'bold' => true, 'color' => '#aa0000', 'align' => 'left',
]]);
$textLayout = $layoutJson([
    [
        'id' => 'call1', 'type' => 'field', 'field' => 'call', 'x' => 0.08, 'y' => 0.12, 'w' => 0.4,
        'font' => 'serif', 'size' => 16, 'bold' => false, 'color' => '#003366', 'align' => 'center',
    ],
    [
        'id' => 'txt1', 'type' => 'text', 'text' => '73 de DL5NEU', 'x' => 0.1, 'y' => 0.7, 'w' => 0.5,
        'font' => 'mono', 'size' => 12, 'bold' => true, 'color' => '#0c1c5c', 'align' => 'right',
    ],
    [
        'id' => 'mycall', 'type' => 'field', 'field' => 'my_call', 'x' => 0.55, 'y' => 0.08, 'w' => 0.35,
        'font' => 'sans', 'size' => 14, 'bold' => true, 'color' => '#0c1c5c', 'align' => 'right',
    ],
]);
$neuDesigner = $cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']);
$neuPreviewBefore = $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $neuOwnId]);
check(
    $neuDesigner->status === 200
    && str_contains($neuDesigner->body, 'data-field="call"') && str_contains($neuDesigner->body, 'data-field="rst_rcvd"')
    && str_contains($neuDesigner->body, 'data-field="band"') && str_contains($neuDesigner->body, 'data-field="freq"')
    && str_contains($neuDesigner->body, 'data-field="my_call"') && str_contains($neuDesigner->body, 'data-field="qth"')
    && str_contains($neuDesigner->body, 'data-field="pse_qsl"') && str_contains($neuDesigner->body, 'data-field="tnx_qsl"')
    && str_contains($neuDesigner->body, 'data-field="comment"')
    && str_contains($neuDesigner->body, 'OE1XYZ')
    && str_contains($neuDesigner->body, 'Noch kein Layout')
    && str_contains($neuDesigner->body, 'name="csrf_token"')
    && str_contains($neuDesigner->body, '/static/kartendesigner.js')
    && str_contains($neuDesigner->body, '"defaultFont":"mono"')
    && str_contains($neuDesigner->body, '"defaultSize":9')
    && str_contains($neuDesigner->body, 'id="prop-size" min="6" max="48" step="1" value="9"')
    && str_contains($neuDesigner->body, 'id="designer-logo-file"')
    && str_contains($neuDesigner->body, 'Datei auswählen')
    && str_contains($neuDesigner->body, 'Keine Datei ausgewählt')
    && str_contains($appCss, '.designer-save {')
    && str_contains($appCss, 'flex-direction: row;')
    && str_contains($appCss, 'grid-template-columns: repeat(2, minmax(0, 1fr));')
    && str_contains($cardGet('neu', '/kartendesign', ['station_id' => '15'])->body, '/kartendesigner?design=' . $neuOwnId)
    && $neuPreviewBefore->status === 200 && str_starts_with($neuPreviewBefore->body, "\x89PNG"),
    'Kartendesigner zeigt die Felder und ein echtes QSO; ohne Layout bleibt die Vorschau die bisherige Karte'
);
$zweiForeignDesigner = $cardGet('zwei', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '16']);
$zweiForeignSave = $cardApp->handle('POST', '/kartendesigner/speichern', [], [
    'csrf_token' => csrfFrom($cardGet('zwei', '/kartendesign', ['station_id' => '16'])->body),
    'station_id' => '16', 'design' => (string) $neuOwnId, 'layout' => $callLayout,
], [], null, $cardCookies['zwei']);
check(
    $zweiForeignDesigner->status === 404
    && str_contains(urldecode((string) ($zweiForeignSave->headers['Location'] ?? '')), 'Kartendesign nicht gefunden'),
    'Fremdes eigenes Design lässt sich im Kartendesigner weder öffnen noch mit einem Layout versehen'
);
$neuSave = $cardApp->handle('POST', '/kartendesigner/speichern', [], [
    'csrf_token' => csrfFrom($neuDesigner->body), 'station_id' => '15', 'design' => (string) $neuOwnId, 'layout' => $textLayout,
], [], null, $cardCookies['neu']);
$neuPreviewAfter = $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $neuOwnId]);
$neuDesignerAfter = $cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']);
$neuRendered = $cardGet('neu', '/kartendesigner/karte', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']);
$badLayout = $cardApp->handle('POST', '/kartendesigner/speichern', [], [
    'csrf_token' => csrfFrom($neuDesignerAfter->body), 'station_id' => '15', 'design' => (string) $neuOwnId,
    'layout' => $layoutJson([['type' => 'field', 'field' => 'call', 'x' => 2, 'y' => 0.1, 'w' => 0.3, 'font' => 'sans', 'size' => 12, 'color' => '#000000', 'align' => 'left']]),
], [], null, $cardCookies['neu']);
check(
    str_contains(urldecode((string) ($neuSave->headers['Location'] ?? '')), 'Layout für „Neu privat“ gespeichert')
    && $neuPreviewAfter->status === 200 && $neuPreviewAfter->body !== $neuPreviewBefore->body
    && $neuRendered->status === 200 && $neuRendered->body === $neuPreviewAfter->body
    && str_contains($neuDesignerAfter->body, 'Eigenes Layout gespeichert')
    && str_contains($neuDesignerAfter->body, '73 de DL5NEU')
    && str_contains(urldecode((string) ($badLayout->headers['Location'] ?? '')), 'Position x muss auf der Karte liegen')
    && $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $neuOwnId])->body === $neuPreviewAfter->body,
    'Gespeichertes Layout wird in Vorschau und Designer gerendert; ein ungültiges Layout ändert nichts'
);
$cardMailsBefore = count($cardMails);
$layoutSend = $cardApp->handle('POST', '/senden', [], withDesign(['csrf_token' => csrfFrom($cardGet('neu', '/', ['station_id' => '15'])->body), 'station_id' => '15', 'qso_id' => ['501']], (string) $neuOwnId), [], null, $cardCookies['neu']);
$layoutMail = $cardMails[$cardMailsBefore] ?? [];
check(
    str_contains(urldecode((string) ($layoutSend->headers['Location'] ?? '')), 'gesendet mit Design „Neu privat“')
    && ($layoutMail['attachment'] ?? '') === $neuPreviewAfter->body
    && ($layoutMail['attachment'] ?? '') !== $neuPreviewBefore->body,
    'Versand zeichnet das gespeicherte Layout auf die Karte'
);

$qslLayout = $layoutJson([
    ['id' => 'pse1', 'type' => 'field', 'field' => 'pse_qsl', 'x' => 0.08, 'y' => 0.62, 'w' => 0.28, 'font' => 'sans', 'size' => 14, 'bold' => true, 'color' => '#0c1c5c', 'align' => 'left'],
    ['id' => 'tnx1', 'type' => 'field', 'field' => 'tnx_qsl', 'x' => 0.40, 'y' => 0.62, 'w' => 0.28, 'font' => 'sans', 'size' => 14, 'bold' => true, 'color' => '#0c1c5c', 'align' => 'left'],
    ['id' => 'cmt1', 'type' => 'field', 'field' => 'comment', 'x' => 0.08, 'y' => 0.74, 'w' => 0.7, 'font' => 'serif', 'size' => 12, 'bold' => false, 'color' => '#003366', 'align' => 'left'],
]);
$cardApp->handle('POST', '/kartenfelder', [], [
    'csrf_token' => csrfFrom($cardGet('neu', '/', ['station_id' => '15'])->body),
    'station_id' => '15',
    'card_present' => ['501' => '1'],
    'pse_qsl' => ['501' => '1'],
    'tnx_qsl' => ['501' => '1'],
    'comment' => ['501' => 'vy 73 aus Hamburg'],
], [], null, $cardCookies['neu']);
$qslDesigner = $cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']);
$qslSave = $cardApp->handle('POST', '/kartendesigner/speichern', [], [
    'csrf_token' => csrfFrom($qslDesigner->body), 'station_id' => '15', 'design' => (string) $neuOwnId, 'layout' => $qslLayout,
], [], null, $cardCookies['neu']);
$qslCardOn = $cardGet('neu', '/kartendesigner/karte', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']);
$cardApp->handle('POST', '/kartenfelder', [], [
    'csrf_token' => csrfFrom($cardGet('neu', '/', ['station_id' => '15'])->body),
    'station_id' => '15',
    'card_present' => ['501' => '1'],
    'comment' => ['501' => ''],
], [], null, $cardCookies['neu']);
$qslCardOff = $cardGet('neu', '/kartendesigner/karte', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']);
$qslDesignerOff = $cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']);
check(
    str_contains($qslDesigner->body, '"pse_qsl":""')
    && str_contains($qslDesigner->body, '"tnx_qsl":"×"')
    && str_contains($qslDesigner->body, 'nur ein Kreuz')
    && str_contains($qslDesigner->body, '"comment":"vy 73 aus Hamburg"')
    && preg_match('/"field":"pse_qsl"[^}]*"w":(0\.0\d+)/', $qslDesignerOff->body, $savedPse) === 1
    && (float) $savedPse[1] < 0.05
    && str_contains($qslDesignerOff->body, '"pse_qsl":""')
    && str_contains($qslDesignerOff->body, '"tnx_qsl":""')
    && str_contains($qslDesignerOff->body, '"comment":""')
    && str_contains(urldecode((string) ($qslSave->headers['Location'] ?? '')), 'Layout für „Neu privat“ gespeichert')
    && $qslCardOn->status === 200 && str_starts_with($qslCardOn->body, "\x89PNG")
    && $qslCardOff->status === 200 && $qslCardOff->body !== $qslCardOn->body
    && !str_contains($qslDesignerOff->body, 'vy 73 aus Hamburg')
    && $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $neuOwnId])->body === $qslCardOff->body,
    'Designer und gerenderte Karte zeigen PSE QSL, TNX QSL und Kommentar nur mit den Werten aus der Übersicht'
);
$oldLayoutAgain = $cardApp->handle('POST', '/kartendesigner/speichern', [], [
    'csrf_token' => csrfFrom($cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15'])->body),
    'station_id' => '15', 'design' => (string) $neuOwnId, 'layout' => $textLayout,
], [], null, $cardCookies['neu']);
check(
    str_contains(urldecode((string) ($oldLayoutAgain->headers['Location'] ?? '')), 'Layout für „Neu privat“ gespeichert')
    && $cardGet('neu', '/kartendesigner/karte', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501'])->body === $neuPreviewAfter->body,
    'Ein Layout ohne PSE QSL, TNX QSL und Kommentar bleibt unverändert'
);
$cardApp->handle('POST', '/kartenfelder', [], [
    'csrf_token' => csrfFrom($cardGet('neu', '/', ['station_id' => '15'])->body),
    'station_id' => '15',
    'card_present' => ['501' => '1'],
    'pse_qsl' => ['501' => '1'],
    'comment' => ['501' => ''],
], [], null, $cardCookies['neu']);

$blankArt2 = $artPng(20, 80, 140);
$blankUpload2 = $cardPost('thomas', '/kartendesign/hochladen', ['scope' => 'blank', 'name' => 'Blanko Designer', 'station_id' => '11'], ['design' => uploadFile($blankArt2, 'designer.png')]);
$blankDesignerId = (int) $designIdByName('Blanko Designer');
$blankFile = $cardStore->designFilePath($cardStore->getDesign($blankDesignerId) ?? ['scope' => 'blank', 'account_id' => 0, 'file_name' => '']);
$blankHashBefore = is_file($blankFile) ? hash_file('sha256', $blankFile) : '';
$zweiBlankDesigner = $cardGet('zwei', '/kartendesigner', ['design' => (string) $blankDesignerId, 'station_id' => '16']);
$zweiBlankSave = $cardApp->handle('POST', '/kartendesigner/speichern', [], [
    'csrf_token' => csrfFrom($zweiBlankDesigner->body), 'station_id' => '16', 'design' => (string) $blankDesignerId, 'layout' => $callLayout,
], [], null, $cardCookies['zwei']);
$neuBlankPreview = $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $blankDesignerId]);
$zweiBlankPreview = $cardGet('zwei', '/vorschau/601/karte', ['station_id' => '16', 'design' => (string) $blankDesignerId]);
$plainBlank = $cardGet('neu', '/kartendesign/bild', ['design' => (string) $blankDesignerId, 'station_id' => '15']);
check(
    $blankUpload2->status === 303 && $blankDesignerId > 0
    && str_contains($zweiBlankDesigner->body, 'Sobald Sie das Layout ändern, entsteht eine eigene Kopie')
    && str_contains(urldecode((string) ($zweiBlankSave->headers['Location'] ?? '')), 'Die Standardkarte selbst bleibt unverändert')
    && $zweiBlankPreview->status === 200 && $neuBlankPreview->status === 200
    && $zweiBlankPreview->body !== $neuBlankPreview->body
    && $blankHashBefore !== '' && hash_file('sha256', $blankFile) === $blankHashBefore
    && $plainBlank->status === 200,
    'Layout einer Blanko-Karte gilt nur für das Konto, das es speichert; die Blanko-Datei bleibt unverändert'
);
$sharedArt = $artPng(20, 40, 90);
$sharedUpload = $cardPost('thomas', '/kartendesign/hochladen', ['scope' => 'blank', 'name' => 'Blanko Gemeinsam', 'station_id' => '11'], ['design' => uploadFile($sharedArt, 'gemeinsam.png')]);
$sharedId = (int) $designIdByName('Blanko Gemeinsam');
$neuSharedBefore = $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $sharedId]);
$zweiSharedBefore = $cardGet('zwei', '/vorschau/601/karte', ['station_id' => '16', 'design' => (string) $sharedId]);
$adminSharedSave = $cardApp->handle('POST', '/kartendesigner/speichern', [], [
    'csrf_token' => csrfFrom($cardGet('thomas', '/kartendesigner', ['design' => (string) $sharedId, 'station_id' => '11'])->body),
    'station_id' => '11', 'design' => (string) $sharedId, 'layout' => $callLayout,
], [], null, $cardCookies['thomas']);
$neuSharedAfter = $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $sharedId]);
$zweiSharedAfter = $cardGet('zwei', '/vorschau/601/karte', ['station_id' => '16', 'design' => (string) $sharedId]);
$neuSharedDesigner = $cardGet('neu', '/kartendesigner', ['design' => (string) $sharedId, 'station_id' => '15', 'qso_id' => '501']);
$ownSharedLayout = $layoutJson([[
    'id' => 'own1', 'type' => 'field', 'field' => 'call', 'x' => 0.2, 'y' => 0.4, 'w' => 0.3,
    'font' => 'sans', 'size' => 12, 'bold' => false, 'color' => '#003300', 'align' => 'left',
]]);
$neuSharedSave = $cardApp->handle('POST', '/kartendesigner/speichern', [], [
    'csrf_token' => csrfFrom($neuSharedDesigner->body), 'station_id' => '15', 'design' => (string) $sharedId, 'layout' => $ownSharedLayout,
], [], null, $cardCookies['neu']);
$neuSharedOwn = $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $sharedId]);
$changedShared = $layoutJson([[
    'id' => 'call2', 'type' => 'field', 'field' => 'call', 'x' => 0.5, 'y' => 0.2, 'w' => 0.3,
    'font' => 'sans', 'size' => 16, 'bold' => true, 'color' => '#0000aa', 'align' => 'left',
]]);
$cardApp->handle('POST', '/kartendesigner/speichern', [], [
    'csrf_token' => csrfFrom($cardGet('thomas', '/kartendesigner', ['design' => (string) $sharedId, 'station_id' => '11'])->body),
    'station_id' => '11', 'design' => (string) $sharedId, 'layout' => $changedShared,
], [], null, $cardCookies['thomas']);
$neuSharedStill = $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $sharedId]);
$zweiSharedAfterAdmin = $cardGet('zwei', '/vorschau/601/karte', ['station_id' => '16', 'design' => (string) $sharedId]);
$sharedFile = $cardStore->designFilePath($cardStore->getDesign($sharedId) ?? ['scope' => 'blank', 'account_id' => 0, 'file_name' => '']);
$sharedBytes = is_file($sharedFile) ? (string) file_get_contents($sharedFile) : '';
$sharedRemove = $cardPost('thomas', '/kartendesign/entfernen', ['design_id' => (string) $sharedId, 'station_id' => '11']);
$neuAccountId = $cardAccountId('neu');
$copyDb = new PDO('sqlite:' . $cardStore->dataDir . '/qslmail.db');
$copyStmt = $copyDb->prepare(
    "SELECT id FROM card_designs WHERE name = 'Blanko Gemeinsam' AND scope = 'own' AND account_id = ? AND removed_at IS NULL"
);
$copyStmt->execute([$neuAccountId]);
$neuCopyId = (int) $copyStmt->fetchColumn();
$copyStmt = null;
$copyDb = null;
$previousAccount = $cardStore->accountId();
$cardStore->useAccount($neuAccountId);
$neuCopy = $neuCopyId > 0 ? $cardStore->getDesign($neuCopyId) : null;
$neuCopyLayout = $cardStore->getLayout('d:' . $neuCopyId);
$neuCopyFile = $neuCopy !== null ? $cardStore->designFilePath($neuCopy) : '';
$cardStore->useAccount($previousAccount);
$neuCopyPreview = $neuCopyId > 0 ? $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $neuCopyId]) : new Response(0, '');
$zweiSharedGone = $cardGet('zwei', '/kartendesign/bild', ['design' => (string) $sharedId, 'station_id' => '16']);
check(
    $sharedUpload->status === 303 && $sharedId > 0
    && str_contains(urldecode((string) ($adminSharedSave->headers['Location'] ?? '')), 'Es gilt für Benutzer ohne eigenes Layout dieser Karte')
    && $neuSharedBefore->status === 200 && $neuSharedAfter->status === 200
    && $neuSharedAfter->body !== $neuSharedBefore->body
    && $zweiSharedAfter->status === 200 && $zweiSharedAfter->body !== $zweiSharedBefore->body
    && str_contains($neuSharedDesigner->body, 'Felder der Standardkarte')
    && str_contains($neuSharedDesigner->body, 'Sobald Sie das Layout ändern, entsteht eine eigene Kopie')
    && str_contains(urldecode((string) ($neuSharedSave->headers['Location'] ?? '')), 'Eigenes Layout für „Blanko Gemeinsam“ gespeichert')
    && $neuSharedOwn->body !== $neuSharedAfter->body
    && $neuSharedStill->body === $neuSharedOwn->body
    && $zweiSharedAfterAdmin->status === 200 && $zweiSharedAfterAdmin->body !== $zweiSharedAfter->body
    && $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $neuOwnId])->body === $cardGet('neu', '/kartendesigner/karte', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501'])->body
    && $sharedRemove->status === 303
    && $neuCopyId > 0 && $neuCopy !== null && $neuCopy['removed_at'] === null
    && $neuCopyLayout !== null && ($neuCopyLayout['elements'][0]['id'] ?? '') === 'own1'
    && $sharedBytes !== '' && is_file($neuCopyFile) && hash_file('sha256', $neuCopyFile) === hash('sha256', $sharedBytes)
    && !is_file($sharedFile)
    && $neuCopyPreview->status === 200 && $neuCopyPreview->body === $neuSharedOwn->body
    && $zweiSharedGone->status === 404,
    'Admin-Felder einer Standardkarte gelten ohne eigenes Layout; eine Benutzerkopie bleibt bei späterer Änderung und beim Löschen erhalten'
);

$neuReset = $cardApp->handle('POST', '/kartendesigner/zuruecksetzen', [], [
    'csrf_token' => csrfFrom($cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15'])->body),
    'station_id' => '15', 'design' => (string) $neuOwnId,
], [], null, $cardCookies['neu']);
check(
    str_contains(urldecode((string) ($neuReset->headers['Location'] ?? '')), 'Es gilt das nächste vorhandene Layout oder die bisherige Beschriftung')
    && $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $neuOwnId])->body === $neuPreviewBefore->body,
    'Layout zurücksetzen stellt die bisherige Kartenbeschriftung wieder her'
);

$logoPng = $artPng(220, 24, 24, 90, 48);
$logoImage = imagecreatefromstring($logoPng);
ob_start();
imagejpeg($logoImage, null, 90);
$logoJpeg = (string) ob_get_clean();
ob_start();
imagewebp($logoImage, null, 90);
$logoWebp = (string) ob_get_clean();
$logoGif = "GIF89a\x01\x00\x01\x00\x00\x00\x00;";
$logoBefore = $cardGet('neu', '/kartendesigner/karte', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']);
$logoDesigner = $cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']);
$logoUpload = $cardApp->handle('POST', '/kartendesigner/logo', [], [
    'csrf_token' => csrfFrom($logoDesigner->body), 'station_id' => '15', 'design' => (string) $neuOwnId,
], ['logo' => uploadFile($logoPng, 'logo.png')], null, $cardCookies['neu']);
$logoAfter = $cardGet('neu', '/kartendesigner/karte', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']);
$logoPreview = $cardGet('neu', '/vorschau/501/karte', ['station_id' => '15', 'design' => (string) $neuOwnId]);
$logoDesignerAfter = $cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']);
$logoImageResponse = $cardGet('neu', '/kartendesigner/logo', ['design' => (string) $neuOwnId, 'station_id' => '15']);
$zweiLogo = $cardGet('zwei', '/kartendesigner/logo', ['design' => (string) $neuOwnId, 'station_id' => '16']);
$movedLogo = $layoutJson([
    ['id' => 'logo1', 'type' => 'logo', 'x' => 0.12, 'y' => 0.55, 'w' => 0.28],
    ['id' => 'call1', 'type' => 'field', 'field' => 'call', 'x' => 0.08, 'y' => 0.12, 'w' => 0.4, 'font' => 'sans', 'size' => 18, 'bold' => true, 'color' => '#aa0000', 'align' => 'left'],
]);
$logoMove = $cardApp->handle('POST', '/kartendesigner/speichern', [], [
    'csrf_token' => csrfFrom($logoDesignerAfter->body), 'station_id' => '15', 'design' => (string) $neuOwnId, 'layout' => $movedLogo,
], [], null, $cardCookies['neu']);
$logoMovedCard = $cardGet('neu', '/kartendesigner/karte', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']);
$jpegUpload = $cardApp->handle('POST', '/kartendesigner/logo', [], [
    'csrf_token' => csrfFrom($cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15'])->body),
    'station_id' => '15', 'design' => (string) $neuOwnId,
], ['logo' => ['name' => 'logo.jpg', 'type' => 'image/jpeg', 'tmp_name' => uploadFile($logoJpeg, 'logo.jpg')['tmp_name'], 'error' => UPLOAD_ERR_OK, 'size' => strlen($logoJpeg)]], null, $cardCookies['neu']);
$webpUpload = $cardApp->handle('POST', '/kartendesigner/logo', [], [
    'csrf_token' => csrfFrom($cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15'])->body),
    'station_id' => '15', 'design' => (string) $neuOwnId,
], ['logo' => ['name' => 'logo.webp', 'type' => 'image/webp', 'tmp_name' => uploadFile($logoWebp, 'logo.webp')['tmp_name'], 'error' => UPLOAD_ERR_OK, 'size' => strlen($logoWebp)]], null, $cardCookies['neu']);
$gifUpload = $cardApp->handle('POST', '/kartendesigner/logo', [], [
    'csrf_token' => csrfFrom($cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15'])->body),
    'station_id' => '15', 'design' => (string) $neuOwnId,
], ['logo' => ['name' => 'logo.gif', 'type' => 'image/gif', 'tmp_name' => uploadFile($logoGif, 'logo.gif')['tmp_name'], 'error' => UPLOAD_ERR_OK, 'size' => strlen($logoGif)]], null, $cardCookies['neu']);
$bigLogo = str_repeat('A', 2 * 1024 * 1024 + 1);
$bigUpload = $cardApp->handle('POST', '/kartendesigner/logo', [], [
    'csrf_token' => csrfFrom($cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15'])->body),
    'station_id' => '15', 'design' => (string) $neuOwnId,
], ['logo' => uploadFile($bigLogo, 'logo.png')], null, $cardCookies['neu']);
$logoEnglish = $cardApp->handle('GET', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501'], [], [], 'en', $cardCookies['neu']);
check(
    str_contains($logoDesigner->body, 'Logo auf die Karte setzen')
    && str_contains($logoDesigner->body, 'höchstens 2 MB')
    && str_contains(urldecode((string) ($logoUpload->headers['Location'] ?? '')), 'Logo gespeichert')
    && $logoBefore->status === 200 && $logoAfter->status === 200 && $logoAfter->body !== $logoBefore->body
    && $logoPreview->body === $logoAfter->body
    && str_contains($logoDesignerAfter->body, '"type":"logo"')
    && str_contains($logoDesignerAfter->body, 'logoUrl')
    && $logoImageResponse->status === 200 && str_starts_with($logoImageResponse->body, "\x89PNG")
    && $zweiLogo->status === 404
    && str_contains(urldecode((string) ($logoMove->headers['Location'] ?? '')), 'Layout für „Neu privat“ gespeichert')
    && $logoMovedCard->body !== $logoAfter->body
    && str_contains(urldecode((string) ($jpegUpload->headers['Location'] ?? '')), 'Logo gespeichert')
    && str_contains(urldecode((string) ($webpUpload->headers['Location'] ?? '')), 'Logo gespeichert')
    && str_contains(urldecode((string) ($gifUpload->headers['Location'] ?? '')), 'PNG, JPEG oder WebP')
    && str_contains(urldecode((string) ($bigUpload->headers['Location'] ?? '')), 'höchstens 2 MB')
    && str_contains($logoEnglish->body, 'Place logo on the card')
    && str_contains($logoEnglish->body, 'at most 2 MB'),
    'Logo lässt sich hochladen, verschieben und in der Größe ändern; Vorschau und fremdes Konto bleiben getrennt'
);

// Left half transparent, right half opaque green; placed at 437,310 with 200 × 100 px.
$alphaLogo = imagecreatetruecolor(100, 50);
imagealphablending($alphaLogo, false);
imagesavealpha($alphaLogo, true);
imagefilledrectangle($alphaLogo, 0, 0, 99, 49, imagecolorallocatealpha($alphaLogo, 0, 0, 0, 127));
imagefilledrectangle($alphaLogo, 50, 0, 99, 49, imagecolorallocatealpha($alphaLogo, 0, 200, 0, 0));
ob_start();
imagepng($alphaLogo);
$alphaLogoPng = (string) ob_get_clean();
$alphaPost = ['station_id' => '15', 'design' => (string) $neuOwnId];
$alphaQuery = $alphaPost + ['qso_id' => '501'];
$cardPost('neu', '/kartendesigner/logo', $alphaPost, ['logo' => uploadFile($alphaLogoPng, 'alpha.png')]);
$cardPost('neu', '/kartendesigner/speichern', $alphaPost + ['layout' => $layoutJson([
    ['id' => 'logo1', 'type' => 'logo', 'x' => 0.5, 'y' => 0.5, 'w' => 0.2288],
    ['id' => 'pse1', 'type' => 'field', 'field' => 'pse_qsl', 'x' => 0.05, 'y' => 0.05, 'w' => 0.03, 'size' => 12],
])]);
$alphaDesigner = $cardGet('neu', '/kartendesigner', $alphaQuery);
$alphaMailsBefore = count($cardMails);
$cardPost('neu', '/senden', withDesign(['station_id' => '15', 'qso_id' => ['501']], (string) $neuOwnId));
$alphaCards = [
    'Designer' => $cardGet('neu', '/kartendesigner/karte', $alphaQuery)->body,
    'Vorschau' => $cardGet('neu', '/vorschau/501/karte', $alphaPost)->body,
    'Versand' => (string) ($cardMails[$alphaMailsBefore]['attachment'] ?? ''),
];
$alphaMissing = [];
foreach ($alphaCards as $alphaName => $alphaCard) {
    $alphaImage = $alphaCard !== '' ? @imagecreatefromstring($alphaCard) : false;
    $isGreen = static fn(int $x, int $y): bool => $alphaImage !== false && (imagecolorat($alphaImage, $x, $y) & 0xFFFFFF) === 0x00C800;
    $isBackground = static fn(int $x, int $y): bool => $alphaImage !== false && (imagecolorat($alphaImage, $x, $y) & 0xFFFFFF) === 0x962828;
    if (!$isGreen(541, 314) || !$isGreen(632, 405) || !$isBackground(480, 360)
        || !$isBackground(530, 360) || !$isBackground(642, 360) || !$isBackground(590, 305) || !$isBackground(590, 415)) {
        $alphaMissing[] = $alphaName;
    }
}
check(
    $alphaMissing === [] && str_contains($alphaDesigner->body, '"type":"logo"') && !str_contains($alphaDesigner->body, 'logoPath'),
    'Transparentes Logo erscheint in Designer-Karte, Vorschau und Versand an der gespeicherten Stelle'
    . ($alphaMissing !== [] ? ' (fehlt: ' . implode(', ', $alphaMissing) . ')' : '')
);

$brandPages = [
    $cardApp->handle('GET', '/anmelden'),
    $cardGet('thomas', '/konto'),
    $cardGet('thomas', '/benutzer'),
    $cardGet('thomas', '/protokoll'),
    $cardGet('thomas', '/bestaetigen/vorschau'),
];
$brandOk = true;
foreach ($brandPages as $brandPage) {
    $brandOk = $brandOk && $brandPage->status === 200
        && str_contains($brandPage->body, '<img class="brand-logo" src="/app-logo" alt="QSL-Mail">')
        && str_contains($brandPage->body, '<img class="footer-logo" src="/logo" alt="AppStrakt">')
        && str_contains($brandPage->body, '© 2026 Appstrakt');
}
check($brandOk, 'Anmeldung, Konto, Benutzer, Protokoll und Bestätigungsvorschau zeigen QSL-Mail-Logo im Header und AppStrakt im Footer');

$helpPages = [
    'Übersicht' => $cardGet('neu', '/', ['station_id' => '15']),
    'Erhaltene Karten' => $cardGet('neu', '/erhaltene-karten', ['station_id' => '15']),
    'E-Mail-Vorlagen' => $cardGet('neu', '/vorlagen', ['station_id' => '15']),
    'Kartendesign' => $cardGet('neu', '/kartendesign', ['station_id' => '15']),
    'Kartendesigner' => $cardGet('neu', '/kartendesigner', ['design' => (string) $neuOwnId, 'station_id' => '15', 'qso_id' => '501']),
    'Protokoll' => $cardGet('neu', '/protokoll', ['station_id' => '15']),
    'Konto' => $cardGet('neu', '/konto'),
    'Benutzer' => $cardGet('thomas', '/benutzer'),
    'E-Mail-Empfang' => $cardGet('thomas', '/posteingang'),
    'Benachrichtigung' => $cardGet('thomas', '/benachrichtigung'),
    'Sicherung' => $cardGet('thomas', '/sicherung'),
    'Vorschau' => $cardGet('neu', '/vorschau/501', ['station_id' => '15']),
    'Bestätigung' => $cardApp->handle('GET', '/bestaetigen/' . $blankToken),
    'Handbuch' => $cardGet('neu', '/handbuch', ['station_id' => '15']),
];
$helpMissing = [];
foreach ($helpPages as $helpLabel => $helpPage) {
    if (
        $helpPage->status !== 200
        || !str_contains($helpPage->body, 'Hilfe zu dieser Seite')
        || !str_contains($helpPage->body, 'class="page-help')
        || !str_contains($helpPage->body, 'data-help-page=')
        || strpos($helpPage->body, 'id="seitenhilfe"') === false
        || strpos($helpPage->body, '<main') === false
        || strpos($helpPage->body, 'id="seitenhilfe"') < max((int) strpos($helpPage->body, '<h2'), (int) strpos($helpPage->body, '<section'))
        || strpos($helpPage->body, 'id="seitenhilfe"') > strrpos($helpPage->body, '</main>')
    ) {
        $helpMissing[] = $helpLabel;
    }
}
check($helpMissing === [], 'Jede geprüfte Seite außer der Anmeldung hat eine Hilfe zu genau dieser Seite' . ($helpMissing !== [] ? ': ' . implode(', ', $helpMissing) : ''));

$helpOverview = $helpPages['Übersicht']->body;
$helpCardDesign = $helpPages['Kartendesign']->body;
check(
    preg_match('/<span class="station-select">\s*<select name="station_id"[^>]*>.*?<\/select>\s*<span class="help-tip">/s', $helpOverview) === 1
    && preg_match('/<span class="station-select">\s*<select name="station_id"[^>]*>.*?<\/select>\s*<span class="help-tip">/s', $helpCardDesign) === 1
    && !preg_match('/Stationsprofil\s*<span class="help-tip">/', $helpOverview)
    && !preg_match('/Stationsprofil\s*<span class="help-tip">/', $helpCardDesign)
    && str_contains($cssRule((string) file_get_contents(QSLMAIL_ROOT . '/public/static/app.css'), '.station-select'), 'display: flex;')
    && str_contains($cssRule((string) file_get_contents(QSLMAIL_ROOT . '/public/static/app.css'), 'header.qsl-header'), 'z-index: 2100;'),
    'Fragezeichen der Stationsprofil-Hilfe steht direkt neben dem Selektor'
);
check(
    str_contains($helpOverview, 'class="help-tip"')
    && str_contains($helpOverview, 'aria-expanded="false"')
    && str_contains($helpOverview, 'role="tooltip"')
    && str_contains($helpOverview, 'Als gesendet markierte Papier-QSLs ausblenden')
    && str_contains($helpPages['Kartendesigner']->body, 'designer_width') === false
    && str_contains($helpPages['Kartendesigner']->body, 'Breite (% der Karte)')
    && str_contains($helpPages['Konto']->body, 'station:read')
    && str_contains($helpPages['Konto']->body, 'lookup:read')
    && str_contains($helpPages['Konto']->body, 'Für Passwort-Reset und optionale QSL-Hinweise.')
    && str_contains($helpPages['Konto']->body, 'Vorrang hat das QTH aus Wavelog, je Stations-ID.')
    && str_contains($helpPages['Konto']->body, 'Ja, dieses Konto und seine Daten wirklich löschen')
    && str_contains($helpPages['Konto']->body, 'id="konto-loeschen-btn"')
    && str_contains($helpPages['Konto']->body, 'disabled')
    && str_contains($helpPages['Konto']->body, 'Wurden die Karten dieses Kontos exportiert?')
    && str_contains($helpPages['Konto']->body, 'Die Adresse gilt für dieses Konto.')
    && str_contains($helpPages['Benutzer']->body, 'Rolle')
    && str_contains($helpPages['Bestätigung']->body, 'Diese Seite gehört zum Link aus der QSL-E-Mail.')
    && !str_contains($helpPages['Bestätigung']->body, 'Handbuch mit allen Abläufen')
    && !str_contains($helpPages['Bestätigung']->body, 'Benutzerverwaltung'),
    'Kontexthilfe ist an den Bedienelementen erreichbar, die Bestätigungsseite erklärt nur den Empfängerweg'
);

$handbookPage = $helpPages['Handbuch'];
$handbookMd = (string) file_get_contents(QSLMAIL_ROOT . '/docs/handbuch.md');
$handbookNeedles = [
    'Einrichtung der Anmeldung',
    'Erster Administrator',
    'Eigener Wavelog-Token und nötige Rechte',
    'Versand',
    'Bestätigung',
    'Gegenkarte per E-Mail-Antwort',
    'Erhaltene Karten',
    'Designs und Standardkarten',
    'Kartendesigner',
    'E-Mail-Vorlagen',
    'Protokoll',
];
$handbookOk = $handbookPage->status === 200
    && str_contains($handbookPage->body, 'href="/handbuch?station_id=15"')
    && str_contains($cardGet('neu', '/', ['station_id' => '15'])->body, 'href="/handbuch?station_id=15"')
    && str_contains($handbookPage->body, 'nur ein Kreuz')
    && str_contains($handbookMd, 'nur ein Kreuz');
foreach ($handbookNeedles as $needle) {
    $handbookOk = $handbookOk && str_contains($handbookPage->body, $needle) && str_contains($handbookMd, $needle);
}
$handbookOk = $handbookOk
    && str_contains($handbookMd, 'standardmäßig aus')
    && str_contains($handbookMd, 'standardmäßig an')
    && str_contains($handbookMd, 'Wer ihn noch nie umgestellt hat, sieht ihn an')
    && str_contains($handbookPage->body, 'Wer ihn noch nie umgestellt hat, sieht ihn an')
    && str_contains($helpOverview, 'Standardmäßig an')
    && !preg_match('/wl2_[A-Za-z0-9]{8,}/', $handbookMd . $handbookPage->body . $helpOverview);
check($handbookOk, 'Handbuch ist im Menü erreichbar und beschreibt die Abläufe ohne Token oder Passwörter');

$flagless = $app->handle('GET', '/');
check(
    $flagless->status === 200
    && str_contains($flagless->body, '<strong class="callsign">DL1ABC</strong>')
    && !str_contains($flagless->body, 'class="origin-flag"')
    && !str_contains($flagless->body, '/static/flags/'),
    'Ohne Land im QSO zeigt die Übersicht keine Flagge'
);

$known = sampleQso();
$known['id'] = 77;
$known['call'] = 'DL7FLG';
$known['dxcc_id'] = 230;
$known['country'] = 'FEDERAL REPUBLIC OF GERMANY';
$knownEnv = new Harness($known);
$knownPage = $knownEnv->app->handle('GET', '/');
check(
    $knownPage->status === 200
    && str_contains($knownPage->body, '<strong class="callsign">DL7FLG</strong>')
    && str_contains($knownPage->body, 'class="origin-flag"')
    && str_contains($knownPage->body, '/static/flags/de.svg')
    && str_contains($knownPage->body, 'Deutschland')
    && str_contains($knownPage->body, 'aria-label="Deutschland"'),
    'Bekanntes Land zeigt Flagge und deutschen Landesnamen'
);

$byName = sampleQso();
$byName['id'] = 78;
$byName['call'] = 'OE1FLG';
$byName['country'] = 'AUSTRIA';
$nameEnv = new Harness($byName);
$nameFlagPage = $nameEnv->app->handle('GET', '/');
check(
    str_contains($nameFlagPage->body, '/static/flags/at.svg')
    && str_contains($nameFlagPage->body, 'Österreich'),
    'Landesname ohne DXCC-Nummer zeigt die passende Flagge'
);

$unknown = sampleQso();
$unknown['id'] = 79;
$unknown['call'] = 'XX1UNK';
$unknown['country'] = 'NOT A REAL DXCC ENTITY';
$unknown['dxcc_id'] = 9999;
$unknownEnv = new Harness($unknown);
$unknownPage = $unknownEnv->app->handle('GET', '/');
check(
    $unknownPage->status === 200
    && str_contains($unknownPage->body, 'XX1UNK')
    && !str_contains($unknownPage->body, 'class="origin-flag"'),
    'Unbekanntes Land zeigt keine Flagge und keinen Fehler'
);

$flagFile = $app->handle('GET', '/static/flags/de.svg');
check(
    $flagFile->status === 200
    && ($flagFile->headers['Content-Type'] ?? '') === 'image/svg+xml'
    && str_contains($flagFile->body, '<svg'),
    'Flagge wird lokal als SVG ausgeliefert'
);
check(is_file(QSLMAIL_ROOT . '/public/static/flags/LICENSE.txt'), 'Flaggenlizenz liegt im Repository');
check(
    str_contains((string) file_get_contents(QSLMAIL_ROOT . '/README.md'), 'MIT')
    && str_contains($handbookMd, 'Flagge des Herkunftslands')
    && str_contains($helpOverview, 'Flagge hinter dem Rufzeichen'),
    'Hilfe, Handbuch und README nennen die Flagge'
);

$helpCss = (string) file_get_contents(QSLMAIL_ROOT . '/public/static/app.css');
check(
    preg_match('/\.page-help \{[^}]*background: var\(--bs-body-bg, #222222\);[^}]*color: var\(--bs-body-color, #ffffff\);/', $helpCss) === 1
    && preg_match('/\.help-tip-text \{[^}]*background: var\(--bs-body-bg, #222222\);[^}]*color: var\(--bs-body-color, #ffffff\);/', $helpCss) === 1
    && preg_match('/\.help-tip-btn:hover,\s*\.help-tip-btn:focus-visible \{[^}]*color: var\(--bs-body-color, #ffffff\);/', $helpCss) === 1
    && preg_match('/\.page-help a,[\s\S]*?color: var\(--bs-body-color, #ffffff\);/', $helpCss) === 1
    && !preg_match('/\.page-help \{[^}]*background: var\(--qsl-surface\);/', $helpCss)
    && !preg_match('/\.help-tip-text \{[^}]*background: var\(--qsl-surface\);/', $helpCss)
    && preg_match('/\.origin-flag-name \{[^}]*background: var\(--bs-body-bg, #222222\);[^}]*color: var\(--bs-body-color, #ffffff\);/', $helpCss) === 1
    && !preg_match('/\.origin-flag-name \{[^}]*background: var\(--qsl-surface\);/', $helpCss),
    'Seitenhilfe, Kontexthilfe und Flaggenname nutzen Hintergrund und Textfarbe des aktiven Themes'
);

$slashCss = (string) file_get_contents(QSLMAIL_ROOT . '/public/static/app.css');
$slashFont = $app->handle('GET', '/static/fonts/JetBrainsMono-Bold.ttf');
$slashOverview = $app->handle('GET', '/');
check(
    str_contains($slashCss, 'font-family: "QSL Callsign"')
    && str_contains($slashCss, 'fonts/JetBrainsMono-Regular.ttf')
    && str_contains($slashCss, 'fonts/JetBrainsMono-Bold.ttf')
    && str_contains($slashCss, 'font-variant-numeric: slashed-zero')
    && !str_contains($slashCss, 'https://')
    && $slashFont->status === 200
    && ($slashFont->headers['Content-Type'] ?? '') === 'font/ttf'
    && str_starts_with($slashFont->body, "\x00\x01\x00\x00")
    && str_contains($slashOverview->body, '<strong class="callsign">DL1ABC</strong>')
    && str_contains($slashOverview->body, 'class="callsign-field"')
    && str_contains($helpOverview, 'durchgestrichene Null')
    && str_contains($handbookMd, 'durchgestrichene Null')
    && str_contains($handbookPage->body, 'durchgestrichene Null')
    && is_file(QSLMAIL_ROOT . '/assets/fonts/LICENSE-JetBrainsMono.txt'),
    'Rufzeichen nutzen eine lokale Schrift mit durchgestrichener Null, die gespeicherte Schreibweise bleibt gleich'
);

$cronData = tempDir();
$cronRun = static function (array $args) use ($cronData): array {
    $process = proc_open(
        array_merge([PHP_BINARY, QSLMAIL_ROOT . '/bin/adressen.php'], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['QSLMAIL_CONFIG' => '/nonexistent/config.toml', 'QSLMAIL_DATA' => $cronData, 'PATH' => (string) getenv('PATH')],
    );
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $out];
};
[$cronUsageCode] = $cronRun(['--falsch']);
[$cronCode, $cronOut] = $cronRun([]);
$cronLog = is_file($cronData . '/adressen.log') ? (string) file_get_contents($cronData . '/adressen.log') : '';
$cronLock = fopen($cronData . '/adressen.lock', 'c');
flock($cronLock, LOCK_EX);
[$cronBusyCode, $cronBusyOut] = $cronRun([]);
flock($cronLock, LOCK_UN);
fclose($cronLock);
$helpOverviewCron = \QslMail\Help::page('overview');
$helpCronText = $helpOverviewCron['intro'] . implode(' ', $helpOverviewCron['items']);
check(
    $cronUsageCode === 2
    && $cronCode === 0
    && str_contains($cronOut, 'Konten')
    && str_contains($cronLog, 'Konten')
    && !str_contains($cronLog, 'wl2_')
    && $cronBusyCode === 0
    && str_contains($cronBusyOut, 'läuft bereits')
    && str_contains($helpCronText, 'php bin/adressen.php')
    && str_contains($helpCronText, '15 Minuten')
    && str_contains($handbookMd, 'php bin/adressen.php')
    && str_contains($handbookPage->body, 'php bin/adressen.php')
    && str_contains((string) file_get_contents(QSLMAIL_ROOT . '/README.md'), 'php bin/adressen.php'),
    'Adresslauf lässt sich starten, sperrt einen zweiten Lauf und ist in Hilfe und Handbuch beschrieben'
);

$openBasedirSources = (string) file_get_contents(QSLMAIL_ROOT . '/tests/run.php')
    . (string) file_get_contents(QSLMAIL_ROOT . '/bin/adressen.php')
    . (string) file_get_contents(QSLMAIL_ROOT . '/bin/benutzer.php');
$nullDevice = '/' . 'dev/null';
check(
    !str_contains($openBasedirSources, $nullDevice),
    'Tests und Hilfsprogramme öffnen kein Nullgerät außerhalb von Vhost und /tmp'
);

$langDir = tempDir();
$langToml = $langDir . '/config.toml';
file_put_contents($langToml, "wavelog_url = \"https://wavelog.test\"\nwavelog_token = \"wl2_test\"\n");
$previousConfig = getenv('QSLMAIL_CONFIG');
$previousLanguage = getenv('QSLMAIL_LANGUAGE');
putenv('QSLMAIL_CONFIG=' . $langToml);
putenv('QSLMAIL_LANGUAGE');
$missingLanguage = Config::load();
check($missingLanguage->language === 'de', 'Fehlender Sprachschlüssel in der Konfiguration bleibt Deutsch');
check((new Config())->defaultDesign === '' && !is_file(QSLMAIL_ROOT . '/assets/do4xy-qsl-card.png'), 'Ohne Vorgabedatei bleibt defaultDesign leer und zeigt nicht auf die zurückgezogene Karte');
if ($previousConfig === false) {
    putenv('QSLMAIL_CONFIG');
} else {
    putenv('QSLMAIL_CONFIG=' . $previousConfig);
}
if ($previousLanguage === false) {
    putenv('QSLMAIL_LANGUAGE');
} else {
    putenv('QSLMAIL_LANGUAGE=' . $previousLanguage);
}

$langMake = static function (string $language, string $authMode = Auth::MODE_OFF) use ($langDir): Application {
    $config = new Config(
        wavelogUrl: 'https://wavelog.test',
        wavelogToken: 'wl2_test',
        publicBaseUrl: 'https://qsl.example.org',
        smtpHost: 'smtp.test',
        smtpFrom: 'qsl@example.org',
        dataDir: $langDir . '/' . $language . '-' . $authMode . '-' . bin2hex(random_bytes(3)),
        defaultDesign: testCardPath(),
        authMode: $authMode,
        language: $language,
    );
    mkdir($config->dataDir, 0775, true);
    return new Application($config, new FakeWavelog(qsos: [sampleQso()]));
};

$langDe = $langMake('de');
$langDeLogin = $langMake('de', Auth::MODE_LOCAL)->handle('GET', '/anmelden');
$langDeOverview = $langDe->handle('GET', '/', ['station_id' => '1']);
$langDeHandbook = $langDe->handle('GET', '/handbuch');
check(
    $langDeLogin->status === 200 && str_contains($langDeLogin->body, 'lang="de"') && str_contains($langDeLogin->body, 'Anmelden')
    && str_contains($langDeOverview->body, 'QSO-Übersicht')
    && str_contains($langDeHandbook->body, 'Handbuch'),
    'Installationssprache Deutsch ohne Browsersprache'
);

$browserDeLogin = $langMake('en', Auth::MODE_LOCAL)->handle('GET', '/anmelden', [], [], [], 'de-DE,de;q=0.9');
$langBrowserDe = $langMake('en');
$browserDeOverview = $langBrowserDe->handle('GET', '/', ['station_id' => '1'], [], [], 'de');
$browserDeHandbook = $langBrowserDe->handle('GET', '/handbuch', [], [], [], 'de-AT');
$browserDeDesigner = $langBrowserDe->handle('GET', '/kartendesigner', ['station_id' => '1'], [], [], 'de');
check(
    str_contains($browserDeLogin->body, 'lang="de"') && str_contains($browserDeLogin->body, '>Anmelden<')
    && str_contains($browserDeOverview->body, 'QSO-Übersicht')
    && str_contains($browserDeHandbook->body, 'Handbuch')
    && str_contains($browserDeDesigner->body, 'Kartendesigner')
    && !str_contains($browserDeLogin->body, '>Sign in<'),
    'Browser Deutsch zeigt die Betreiberseiten auf Deutsch'
);

$browserEnLogin = $langMake('de', Auth::MODE_LOCAL)->handle('GET', '/anmelden', [], [], [], 'en-US,en;q=0.8');
$langBrowserEn = $langMake('de');
$browserEnOverview = $langBrowserEn->handle('GET', '/', ['station_id' => '1'], [], [], 'en');
$browserEnHandbook = $langBrowserEn->handle('GET', '/handbuch', [], [], [], 'en-GB');
$browserEnDesigner = $langBrowserEn->handle('GET', '/kartendesigner', ['station_id' => '1'], [], [], 'en');
check(
    str_contains($browserEnLogin->body, 'lang="en"') && str_contains($browserEnLogin->body, '>Sign in<')
    && str_contains($browserEnOverview->body, 'QSO overview')
    && str_contains($browserEnHandbook->body, 'Manual')
    && !str_contains($browserEnHandbook->body, 'Handbook')
    && str_contains($browserEnDesigner->body, 'Card designer')
    && !str_contains($browserEnLogin->body, '>Anmelden<')
    && str_contains($browserEnOverview->body, 'DL1ABC'),
    'Browser Englisch zeigt die Betreiberseiten auf Englisch und lässt das Rufzeichen unverändert'
);

$unknownLogin = $langMake('en', Auth::MODE_LOCAL)->handle('GET', '/anmelden', [], [], [], 'fr-FR,fr;q=0.9');
$unknownOverview = $langMake('en')->handle('GET', '/', ['station_id' => '1'], [], [], 'ja');
$unknownFallbackDe = $langMake('de')->handle('GET', '/handbuch', [], [], [], 'nl-NL');
check(
    str_contains($unknownLogin->body, 'lang="en"') && str_contains($unknownLogin->body, '>Sign in<')
    && str_contains($unknownOverview->body, 'QSO overview')
    && str_contains($unknownFallbackDe->body, 'lang="de"') && str_contains($unknownFallbackDe->body, 'Handbuch'),
    'Unbekannte Browsersprache fällt auf die Installationssprache zurück'
);

$langConfirm = $langMake('en');
$confirmPartner = $langConfirm->handle(
    'GET',
    '/bestaetigen/vorschau',
    ['station_id' => '1', 'lang' => 'en'],
    [],
    [],
    'de',
    [\QslMail\I18n::COOKIE => 'en'],
);
check(
    $confirmPartner->status === 200
    && str_contains($confirmPartner->body, 'Confirm receipt')
    && str_contains($confirmPartner->body, 'lang="en"')
    && setCookieHeader($confirmPartner, \QslMail\I18n::COOKIE) === null,
    'Bestätigungsseite folgt der Partnersprache und nicht der Betreiberwahl'
);
$confirmGermanPartner = $langConfirm->handle('GET', '/bestaetigen/vorschau', ['station_id' => '1'], [], [], 'de', [\QslMail\I18n::COOKIE => 'en']);
check(
    str_contains($confirmGermanPartner->body, 'Empfang bestätigen')
    && str_contains($confirmGermanPartner->body, 'lang="de"'),
    'Bestätigungsseite bleibt bei deutscher Partnersprache, auch wenn die Installation Englisch ist'
);

$folderPng = static function (int $w, int $h, int $r, int $g, int $b): string {
    $image = imagecreatetruecolor($w, $h);
    imagefilledrectangle($image, 0, 0, $w - 1, $h - 1, imagecolorallocate($image, $r, $g, $b));
    ob_start();
    imagepng($image);
    return (string) ob_get_clean();
};
$folderData = tempDir();
$folderCards = $folderData . '/karten';
mkdir($folderCards, 0775, true);
file_put_contents($folderCards . '/Leuchtturm.png', $folderPng(592, 420, 20, 90, 40));
file_put_contents($folderCards . '/Hoch.png', $folderPng(420, 592, 40, 20, 90));
file_put_contents($folderCards . '/quadrat.png', $folderPng(400, 400, 10, 10, 10));
file_put_contents($folderCards . '/notiz.txt', 'keine Karte');
$folderStore = new Store($folderData, $folderCards);
$folderStore->syncSharedCards();
$folderNames = array_column($folderStore->listDesigns(), 'name');
$folderPortrait = null;
$folderLand = null;
foreach ($folderStore->listDesigns() as $design) {
    if ($design['name'] === 'Hoch') {
        $folderPortrait = $design;
    }
    if ($design['name'] === 'Leuchtturm') {
        $folderLand = $design;
    }
}
check(
    is_file(QSLMAIL_ROOT . '/assets/karten/README.md')
    && in_array('Leuchtturm', $folderNames, true)
    && in_array('Hoch', $folderNames, true)
    && !in_array('quadrat', $folderNames, true)
    && !in_array('notiz', $folderNames, true)
    && is_array($folderLand) && !Cards::isPortrait($folderStore->designFilePath($folderLand))
    && is_array($folderPortrait) && Cards::isPortrait($folderStore->designFilePath($folderPortrait))
    && ($folderLand['scope'] ?? '') === Store::DESIGN_BLANK
    && ($folderLand['origin'] ?? '') === Store::DESIGN_ORIGIN_FOLDER,
    'Eine passende Bilddatei im Kartenordner erscheint ohne eigenen Datenbankeintrag; unpassende Dateien nicht'
);

$legacyData = tempDir();
$legacyCards = $legacyData . '/karten';
$legacyStore = new Store($legacyData, $legacyCards);
$legacyPng = Cards::normalizeDesignUpload($folderPng(592, 420, 80, 30, 30));
$legacyId = $legacyStore->addDesign(Store::DESIGN_BLANK, 'Alte Blanko', $legacyPng);
$legacyDesign = $legacyStore->getDesign($legacyId);
$legacyPath = $legacyStore->designFilePath($legacyDesign ?? []);
$legacyMoved = $legacyCards . '/' . basename($legacyPath);
if (is_file($legacyPath) && !is_dir($legacyData . '/designs/blanko')) {
    mkdir($legacyData . '/designs/blanko', 0775, true);
}
if (is_file($legacyPath)) {
    rename($legacyPath, $legacyData . '/designs/blanko/' . basename($legacyPath));
}
$legacyStore->syncSharedCards();
$legacyAgain = $legacyStore->getDesign($legacyId);
check(
    is_array($legacyAgain)
    && is_file($legacyData . '/designs/blanko/' . basename($legacyPath))
    && is_file($legacyMoved)
    && $legacyStore->designFilePath($legacyAgain) === $legacyMoved
    && hash_file('sha256', $legacyMoved) === hash_file('sha256', $legacyData . '/designs/blanko/' . basename($legacyPath)),
    'Bisherige Blanko-Karte wird in den gemeinsamen Ordner übernommen und bleibt erhalten'
);

$withdrawnData = tempDir();
$withdrawnCards = $withdrawnData . '/karten';
mkdir($withdrawnCards, 0775, true);
mkdir($withdrawnData . '/designs/blanko', 0775, true);
file_put_contents($withdrawnCards . '/do4xy-qsl-card.png', pngBytes(592, 420));
file_put_contents($withdrawnCards . '/Moon.png', (string) file_get_contents(QSLMAIL_ROOT . '/assets/karten/Moon.png'));
file_put_contents($withdrawnCards . '/Leuchtturm.png', $folderPng(592, 420, 20, 80, 40));
file_put_contents($withdrawnData . '/designs/blanko/do4xy-qsl-card.png', pngBytes(592, 420));
$withdrawnStore = new Store($withdrawnData, $withdrawnCards);
$withdrawnStore->migrateDesignLibrary($withdrawnCard);
$withdrawnStore->syncSharedCards();
$withdrawnNames = array_column($withdrawnStore->listDesigns(), 'name');
$withdrawnApp = new Application(new Config(
    dataDir: $withdrawnData,
    defaultDesign: $withdrawnCard,
    cardsDir: $withdrawnCards,
));
check(
    !in_array('do4xy-qsl-card', $withdrawnNames, true)
    && !in_array('DO4XY-Karte (bisherige Vorgabe)', $withdrawnNames, true)
    && in_array('Moon', $withdrawnNames, true)
    && in_array('Leuchtturm', $withdrawnNames, true)
    && is_file($withdrawnCards . '/do4xy-qsl-card.png')
    && is_file($withdrawnData . '/designs/blanko/do4xy-qsl-card.png')
    && is_file($withdrawnCards . '/Moon.png')
    && $withdrawnApp->handle('GET', '/kartendesign')->status === 200,
    'Fehlende oder liegengebliebene do4xy-qsl-card.png wird weder migriert noch synchronisiert; andere Karten bleiben und der Start bricht nicht ab'
);

$lockedData = tempDir();
$lockedCards = $lockedData . '/karten';
mkdir($lockedCards, 0775, true);
file_put_contents($lockedCards . '/Mitgeliefert.png', $folderPng(592, 420, 15, 60, 110));
chmod($lockedCards, 0555);
$lockedStore = new Store($lockedData, $lockedCards);
$lockedStore->syncSharedCards();
$lockedUploadId = $lockedStore->addDesign(Store::DESIGN_BLANK, 'Nur Daten', Cards::normalizeDesignUpload($folderPng(592, 420, 90, 90, 20)));
$lockedUpload = $lockedStore->getDesign($lockedUploadId);
$lockedNames = array_column($lockedStore->listDesigns(), 'name');
chmod($lockedCards, 0755);
check(
    in_array('Mitgeliefert', $lockedNames, true)
    && is_array($lockedUpload)
    && str_contains($lockedStore->designFilePath($lockedUpload), '/designs/blanko/')
    && is_file($lockedStore->designFilePath($lockedUpload)),
    'Ist der Kartenordner nicht beschreibbar, bleiben neue Uploads unter data und mitgelieferte Dateien lesbar'
);

$designHeading = static function (string $html): string {
    if (!preg_match_all('/<h2>(.*?)<\/h2>/s', $html, $matches)) {
        return '';
    }
    foreach ($matches[1] as $inner) {
        $text = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (str_contains($text, 'Kartendesigns') || str_contains($text, 'card designs')) {
            return $text;
        }
    }
    return '';
};
$headingDir = tempDir();
$headingMake = static function (string $language, bool $withStation) use ($headingDir): Application {
    $dataDir = $headingDir . '/' . $language . '-' . ($withStation ? 'station' : 'ohne') . '-' . bin2hex(random_bytes(3));
    mkdir($dataDir, 0775, true);
    $config = new Config(
        wavelogUrl: $withStation ? 'https://wavelog.test' : '',
        wavelogToken: $withStation ? 'wl2_test' : '',
        publicBaseUrl: 'https://qsl.example.org',
        dataDir: $dataDir,
        defaultDesign: testCardPath(),
        language: $language,
        cardsDir: $dataDir . '/karten',
    );
    return $withStation
        ? new Application($config, new FakeWavelog(qsos: [sampleQso()]))
        : new Application($config);
};
$headingDeStation = $headingMake('de', true)->handle('GET', '/kartendesign', ['station_id' => '1']);
$headingEnStation = $headingMake('en', true)->handle('GET', '/kartendesign', ['station_id' => '1']);
$headingDePlain = $headingMake('de', false)->handle('GET', '/kartendesign');
$headingEnPlain = $headingMake('en', false)->handle('GET', '/kartendesign');
$headingDeText = $designHeading($headingDeStation->body);
$headingEnText = $designHeading($headingEnStation->body);
$headingDePlainText = $designHeading($headingDePlain->body);
$headingEnPlainText = $designHeading($headingEnPlain->body);
check(
    $headingDeStation->status === 200
    && $headingDeText === 'Verfügbare Kartendesigns für DO4XY'
    && substr_count($headingDeText, 'Verfügbare Kartendesigns') === 1
    && !str_contains($headingDeStation->body, 'Verfügbare KartendesignsVerfügbare Kartendesigns')
    && $headingEnStation->status === 200
    && $headingEnText === 'Available card designs for DO4XY'
    && substr_count($headingEnText, 'Available card designs') === 1
    && !str_contains($headingEnStation->body, 'Available card designsAvailable card designs')
    && $headingDePlain->status === 200
    && $headingDePlainText === 'Verfügbare Kartendesigns'
    && !str_contains($headingDePlainText, ' für ')
    && $headingEnPlain->status === 200
    && $headingEnPlainText === 'Available card designs'
    && !str_contains($headingEnPlainText, ' for '),
    'Kartendesign-Überschrift steht nur einmal, mit Stationsnamen und ohne'
);

$filePickDe = $headingMake('de', true)->handle('GET', '/kartendesign', ['station_id' => '1']);
$filePickEn = $headingMake('en', true)->handle('GET', '/kartendesign', ['station_id' => '1']);
check(
    $filePickDe->status === 200
    && substr_count($filePickDe->body, '>Datei auswählen</label>') === 2
    && substr_count($filePickDe->body, '>Keine Datei ausgewählt</span>') === 2
    && str_contains($filePickDe->body, 'id="design-file-own"')
    && str_contains($filePickDe->body, 'id="design-file-blank"')
    && str_contains($filePickDe->body, 'name="design"')
    && str_contains($filePickDe->body, 'action="/kartendesign/hochladen"')
    && !str_contains($filePickDe->body, 'Keine ausgewählt')
    && $filePickEn->status === 200
    && substr_count($filePickEn->body, '>Choose file</label>') === 2
    && substr_count($filePickEn->body, '>No file selected</span>') === 2
    && !str_contains($filePickEn->body, 'Datei auswählen')
    && !str_contains($filePickEn->body, 'Keine Datei ausgewählt')
    && !str_contains($filePickEn->body, 'Keine ausgewählt')
    && str_contains($filePickEn->body, 'name="design"')
    && str_contains($filePickEn->body, 'enctype="multipart/form-data"'),
    'Datei-Schaltflächen auf /kartendesign folgen der Seitensprache, der Upload bleibt gleich'
);

$manualEn = $langMake('en');
$manualEnPage = $manualEn->handle('GET', '/handbuch', ['station_id' => '1']);
$manualEnOverview = $manualEn->handle('GET', '/', ['station_id' => '1']);
$manualDe = $langMake('de');
$manualDePage = $manualDe->handle('GET', '/handbuch', ['station_id' => '1']);
check(
    $manualEnPage->status === 200
    && str_contains($manualEnPage->body, '<title>Manual · QSL-Mail</title>')
    && str_contains($manualEnPage->body, '<h2>Manual</h2>')
    && str_contains($manualEnPage->body, 'Manual</a>')
    && str_contains($manualEnPage->body, 'The manual summarises the procedures.')
    && str_contains($manualEnPage->body, 'href="/handbuch')
    && !str_contains($manualEnPage->body, 'Handbook')
    && !str_contains($manualEnPage->body, 'handbook summarises')
    && $manualEnOverview->status === 200
    && str_contains($manualEnOverview->body, 'Manual with all procedures')
    && !str_contains($manualEnOverview->body, 'Handbook')
    && $manualDePage->status === 200
    && str_contains($manualDePage->body, '<title>Handbuch · QSL-Mail</title>')
    && str_contains($manualDePage->body, '<h2>Handbuch</h2>')
    && str_contains($manualDePage->body, 'Handbuch</a>')
    && !str_contains($manualDePage->body, 'Manual'),
    'Englische Oberfläche nennt das Handbuch Manual, die deutsche bleibt Handbuch'
);

// Je nach libpng-Version fehlt die Meldung zum bekannten Profil, und extern gelinktes GD schreibt nach stderr
// statt über den PHP-Fehlerhandler. Deshalb läuft das Laden in einem eigenen Prozess, und eine zweite Datei
// mit falscher iCCP-Prüfsumme löst in jeder Version eine Warnung aus, wenn das Profil bei GD ankommt.
$iccFixture = QSLMAIL_ROOT . '/tests/fixtures/srgb-profil-bekannt-fehlerhaft.png';
$iccBytes = (string) file_get_contents($iccFixture);
$iccStart = (int) strpos($iccBytes, 'iCCP') - 4;
$iccLength = unpack('N', substr($iccBytes, $iccStart, 4))[1];
$iccPlain = substr($iccBytes, 0, $iccStart) . substr($iccBytes, $iccStart + $iccLength + 12);
$iccBroken = $iccBytes;
$iccBroken[$iccStart + 8 + $iccLength] = chr(ord($iccBroken[$iccStart + 8 + $iccLength]) ^ 0xFF);
$iccDir = tempDir();
file_put_contents($iccDir . '/pruefsumme.png', $iccBroken);
file_put_contents($iccDir . '/laden.php', '<?php
require $argv[1];
foreach (array_slice($argv, 2) as $path) {
    $bytes = (string) file_get_contents($path);
    echo md5(QslMail\Cards::toPng($bytes)), " ", md5(QslMail\Cards::normalizeDesignUpload($bytes)), " ", md5(QslMail\Cards::renderBytes($bytes, [])), "\n";
}
');
$iccProcess = proc_open(
    [
        PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'error_reporting=-1',
        $iccDir . '/laden.php', QSLMAIL_ROOT . '/src/bootstrap.php', $iccFixture, $iccDir . '/pruefsumme.png',
    ],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $iccPipes,
);
fclose($iccPipes[0]);
$iccOut = (string) stream_get_contents($iccPipes[1]);
$iccErr = (string) stream_get_contents($iccPipes[2]);
$iccExit = proc_close($iccProcess);
$iccExpected = md5(Cards::toPng($iccPlain)) . ' ' . md5(Cards::normalizeDesignUpload($iccPlain)) . ' ' . md5(Cards::renderBytes($iccPlain, [])) . "\n";
check(
    str_starts_with(substr($iccBytes, $iccStart + 8), "sRGB IEC61966-2.1\0")
    && $iccExit === 0
    && $iccErr === '',
    'PNG mit fehlerhaftem sRGB-Profil lädt ohne libpng- oder PHP-Warnung'
);
check(
    $iccOut === str_repeat($iccExpected, 2) && Cards::a6Dimensions(296, 210) === array_slice((array) getimagesizefromstring(Cards::toPng($iccBytes)), 0, 2),
    'Karte mit fehlerhaftem sRGB-Profil bleibt lesbar und sieht gleich aus wie ohne Profil'
);

$a6WithProfile = Cards::toPng($iccPlain);
$a6WithProfile = substr($a6WithProfile, 0, 33) . substr($iccBytes, $iccStart, $iccLength + 12) . substr($a6WithProfile, 33);
$iccCut = substr($iccBytes, 0, $iccStart + 100);
check(
    Cards::toPng($a6WithProfile) === Cards::toPng($iccPlain)
    && Cards::withoutColorProfile($iccBytes) === $iccPlain
    && Cards::withoutColorProfile($iccPlain) === $iccPlain
    && Cards::withoutColorProfile($iccCut) === $iccCut
    && Cards::withoutColorProfile('kein PNG') === 'kein PNG',
    'Farbprofil wird auch bei passendem A6-Maß entfernt, beschädigte und andere Dateien bleiben unverändert'
);

$exportQso = sampleQso();
$exportQso['email'] = 'partner@example.org';
$exportEnv = new Harness($exportQso);
$exportApp = $exportEnv->app;
$exportApp->auth = new Auth($exportApp->store, Auth::MODE_LOCAL);
$exportApp->store->createUser('anna', LocalUserDirectory::hashPassword('anna-passwort-1'), AuthUser::ROLE_ADMIN, false);
$exportApp->store->createUser('bert', LocalUserDirectory::hashPassword('bert-passwort-1'), AuthUser::ROLE_OPERATOR, false);
[, $annaCookie] = loginAs($exportApp, 'anna', 'anna-passwort-1');
[, $bertCookie] = loginAs($exportApp, 'bert', 'bert-passwort-1');
$annaCookies = [Auth::SESSION_COOKIE => $annaCookie];
$bertCookies = [Auth::SESSION_COOKIE => $bertCookie];
$annaPage = $exportApp->handle('GET', '/konto', [], [], [], null, $annaCookies);
$annaCsrf = csrfFrom($annaPage->body);
$bertPage = $exportApp->handle('GET', '/konto', ['lang' => 'en'], [], [], null, $bertCookies);
$bertCsrf = csrfFrom($bertPage->body);
$exportApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['42'], 'csrf_token' => $annaCsrf]), [], null, $annaCookies);
preg_match('#/bestaetigen/([A-Za-z0-9_-]+)#', (string) ($exportEnv->sent[0]['text'] ?? ''), $annaSendMatch);
$annaSendToken = $annaSendMatch[1] ?? '';
$annaReply = tempnam(sys_get_temp_dir(), 'qsl-anna-reply');
file_put_contents($annaReply, pngBytes(40, 30));
$exportApp->handle('POST', '/bestaetigen/' . $annaSendToken, [], [], [
    'card' => ['name' => 'antwort.png', 'type' => 'image/png', 'tmp_name' => $annaReply, 'error' => UPLOAD_ERR_OK, 'size' => filesize($annaReply)],
]);
@unlink($annaReply);
$bertUserId = (string) $exportApp->store->getUserByUsername('bert')['id'];
$bertAccount = (int) $exportApp->store->accountIdForIdentity('local', $bertUserId);
$exportApp->store->useAccount($bertAccount);
$bertSend = $exportApp->store->createSend(77, 1, 'OE1XYZ', 'bert@example.org', null, pngBytes(20, 20), sampleQso());
$annaSend = $exportApp->store->getByToken($annaSendToken);
$exportZip = $exportApp->handle('GET', '/konto/export', [], [], [], null, $annaCookies);
$bertZip = $exportApp->handle('GET', '/konto/export', [], [], [], null, $bertCookies);
$zipPath = tempnam(sys_get_temp_dir(), 'qsl-zip-');
file_put_contents($zipPath, $exportZip->body);
$zip = new ZipArchive();
$zip->open($zipPath);
$zipNames = [];
for ($zi = 0; $zi < $zip->numFiles; $zi++) {
    $zipNames[] = (string) $zip->getNameIndex($zi);
}
$zipCard = (string) $zip->getFromName($zipNames[0] ?? '');
$zip->close();
@unlink($zipPath);
$bertZipPath = tempnam(sys_get_temp_dir(), 'qsl-zip-b');
file_put_contents($bertZipPath, $bertZip->body);
$bertArchive = new ZipArchive();
$bertArchive->open($bertZipPath);
$bertNames = [];
for ($zi = 0; $zi < $bertArchive->numFiles; $zi++) {
    $bertNames[] = (string) $bertArchive->getNameIndex($zi);
}
$bertArchive->close();
@unlink($bertZipPath);
check(
    class_exists(ZipArchive::class)
    && $annaPage->status === 200
    && str_contains($annaPage->body, 'Karten exportieren')
    && str_contains($annaPage->body, 'href="/konto/export"')
    && str_contains($bertPage->body, 'Export cards')
    && $exportZip->status === 200
    && ($exportZip->headers['Content-Type'] ?? '') === 'application/zip'
    && str_contains((string) ($exportZip->headers['Content-Disposition'] ?? ''), 'qsl-mail-karten.zip')
    && count($zipNames) === 2
    && str_starts_with($zipNames[0], 'karten/')
    && str_starts_with($zipNames[1], 'antworten/')
    && str_contains($zipNames[0], 'DL1ABC')
    && $zipCard === $exportApp->store->cardBytes((string) ($annaSend['card_name'] ?? ''))
    && !str_contains(implode("\n", $zipNames), 'OE1XYZ')
    && $bertZip->status === 200
    && count($bertNames) === 1
    && str_contains($bertNames[0], 'OE1XYZ')
    && !str_contains(implode("\n", $bertNames), 'DL1ABC')
    && !str_contains($exportZip->body, (string) ($bertSend['token'] ?? 'missing')),
    'Konto-Export enthält nur die eigenen Karten und Antworten als ZIP, auf Deutsch und Englisch'
);

$twinQso = sampleQso();
$twinQso['email'] = 'partner@example.org';
$twinEnv = new Harness($twinQso);
$twinEnv->fake->qsos[43] = ['id' => 43, 'band' => '40m'] + $twinQso;
$twinApp = $twinEnv->app;
$twinApp->auth = new Auth($twinApp->store, Auth::MODE_LOCAL);
$twinApp->store->createUser('anna', LocalUserDirectory::hashPassword('anna-passwort-1'), AuthUser::ROLE_ADMIN, false);
[, $twinCookie] = loginAs($twinApp, 'anna', 'anna-passwort-1');
$twinCookies = [Auth::SESSION_COOKIE => $twinCookie];
$twinCsrf = csrfFrom($twinApp->handle('GET', '/konto', [], [], [], null, $twinCookies)->body);
$twinSend = static fn(array $ids) => $twinApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => $ids, 'csrf_token' => $twinCsrf]), [], null, $twinCookies);
$twinExport = static function () use ($twinApp, $twinCookies): array {
    $path = tempnam(sys_get_temp_dir(), 'qsl-zip-twin');
    file_put_contents($path, $twinApp->handle('GET', '/konto/export', [], [], [], null, $twinCookies)->body);
    $archive = new ZipArchive();
    $entries = [];
    if ($archive->open($path) === true) {
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $entries[(string) $archive->getNameIndex($i)] = (string) $archive->getFromIndex($i);
        }
        $archive->close();
    }
    @unlink($path);
    return $entries;
};
$twinSend(['42', '43']);
$twinRows = [$twinApp->store->latestByQso(42) ?? [], $twinApp->store->latestByQso(43) ?? []];
$twinNames = array_map(static fn(array $row): string => (string) ($row['card_name'] ?? ''), $twinRows);
$twinZip = $twinExport();
$twinOk = count($twinEnv->sent) === 2 && $twinNames[0] !== $twinNames[1] && count($twinZip) === 2;
foreach ($twinRows as $i => $row) {
    $mail = $twinEnv->sent[$i] ?? [];
    $file = $twinApp->store->cardDir . '/' . $twinNames[$i];
    $twinOk = $twinOk
        && preg_match('/^qsl-DO4XY-DL1ABC-\d{4}-\d{2}-\d{2}-[0-9a-f]{16}\.png$/', $twinNames[$i]) === 1
        && !str_contains($twinNames[$i], (string) ($row['token'] ?? 'missing'))
        && ($mail['to'] ?? '') === 'partner@example.org'
        && ($mail['attachment_name'] ?? '') === $twinNames[$i]
        && str_contains($mimeTestMailer->mime($mail), 'filename="' . $twinNames[$i] . '"')
        && is_file($file) && file_get_contents($file) === ($mail['attachment'] ?? null)
        && ($twinZip['karten/' . $twinNames[$i]] ?? null) === ($mail['attachment'] ?? false);
}
check($twinOk, 'Zwei Karten am selben Tag an denselben Empfänger haben je einen eindeutigen Namen auf dem Server, im Anhang und im Export');

$twinWorkingMailer = $twinApp->mailer;
$twinFailedNames = [];
$twinApp->mailer = new SmtpMailer(new Config(), static function (array $message) use (&$twinFailedNames): void {
    $twinFailedNames[] = (string) $message['attachment_name'];
    throw new RuntimeException('SMTP nicht erreichbar');
});
$twinSend(['42']);
$twinSend(['42']);
$twinApp->mailer = $twinWorkingMailer;
$twinFailedRow = $twinApp->store->latestByQso(42) ?? [];
$twinAllNames = array_merge($twinNames, $twinFailedNames);
$twinZip = $twinExport();
check(
    count($twinFailedNames) === 2 && count(array_unique($twinAllNames)) === 4
    && ($twinFailedRow['status'] ?? '') === Store::STATUS_FAILED
    && ($twinFailedRow['card_name'] ?? '') === $twinFailedNames[1]
    && count(glob($twinApp->store->cardDir . '/*.png') ?: []) === 4
    && array_keys($twinZip) === array_map(static fn(string $name): string => 'karten/' . $name, $twinAllNames),
    'Auch fehlgeschlagene Versuche an denselben Empfänger bekommen eindeutige Kartennamen'
);

$twinDb = new PDO('sqlite:' . $twinApp->store->dataDir . '/qslmail.db');
foreach ($twinRows as $i => $row) {
    $legacyName = $row['token'] . '.png';
    rename($twinApp->store->cardDir . '/' . $twinNames[$i], $twinApp->store->cardDir . '/' . $legacyName);
    $twinDb->prepare('UPDATE sends SET card_name = ? WHERE id = ?')->execute([$legacyName, $row['id']]);
}
$twinDb = null;
$twinLegacyZip = $twinExport();
$twinLegacyNames = array_slice(array_keys($twinLegacyZip), 0, 2);
$twinLegacyOk = count($twinLegacyZip) === 4 && $twinLegacyZip === $twinExport();
foreach ($twinRows as $i => $row) {
    $legacyEntry = $twinLegacyNames[$i] ?? '';
    $legacyCard = $twinApp->handle('GET', '/bestaetigen/' . $row['token'] . '/karte');
    $twinLegacyOk = $twinLegacyOk
        && preg_match('#^karten/qsl-DL1ABC-\d{4}-\d{2}-\d{2}-[0-9a-f]{16}\.png$#', $legacyEntry) === 1
        && ($twinLegacyZip[$legacyEntry] ?? null) === ($twinEnv->sent[$i]['attachment'] ?? false)
        && $legacyCard->status === 200 && $legacyCard->body === ($twinEnv->sent[$i]['attachment'] ?? null)
        && str_contains($twinApp->handle('GET', '/bestaetigen/' . $row['token'])->body, '/bestaetigen/' . $row['token'] . '/karte');
}
check($twinLegacyOk, 'Früher gespeicherte Karten bleiben über ihren Bestätigungslink erreichbar und haben eindeutige Exportnamen');

$exportApp->store->useAccount($bertAccount);
$exportApp->store->saveLayout('1', ['elements' => []]);
$exportApp->store->setSetting('hide_paper_sent', '1');
$bertCardFile = $exportApp->store->cardDir . '/' . (string) $bertSend['card_name'];
$annaCardFile = $exportApp->store->cardDir . '/' . (string) ($annaSend['card_name'] ?? '');
$noConfirm = $exportApp->handle('POST', '/konto/loeschen', [], ['csrf_token' => $bertCsrf], [], null, $bertCookies);
$noExportAck = $exportApp->handle('POST', '/konto/loeschen', [], ['csrf_token' => $bertCsrf, 'bestaetigt' => '1'], [], null, $bertCookies);
$bertStillThere = $exportApp->store->getUserByUsername('bert') !== null;
$lastAdmin = $exportApp->handle('POST', '/konto/loeschen', [], ['csrf_token' => $annaCsrf, 'bestaetigt' => '1', 'karten_exportiert' => '1'], [], null, $annaCookies);
$adminDelete = $exportApp->handle('POST', '/benutzer/loeschen', [], [
    'csrf_token' => $annaCsrf,
    'user_id' => $bertUserId,
], [], null, $annaCookies);
$bertGone = $exportApp->handle('GET', '/konto', [], [], [], null, $bertCookies);
$exportApp->store->createUser('carl', LocalUserDirectory::hashPassword('carl-passwort-1'), AuthUser::ROLE_ADMIN, false);
[, $carlCookie] = loginAs($exportApp, 'carl', 'carl-passwort-1');
$carlCookies = [Auth::SESSION_COOKIE => $carlCookie];
$carlPage = $exportApp->handle('GET', '/konto', [], [], [], null, $carlCookies);
$selfDelete = $exportApp->handle('POST', '/konto/loeschen', [], ['csrf_token' => csrfFrom($carlPage->body), 'bestaetigt' => '1', 'karten_exportiert' => '1'], [], null, $carlCookies);
$carlGone = $exportApp->handle('GET', '/konto', [], [], [], null, $carlCookies);
check(
    ($noConfirm->headers['Location'] ?? '') === '/konto?fehler=loeschen-bestaetigen'
    && ($noExportAck->headers['Location'] ?? '') === '/konto?fehler=loeschen-export'
    && $bertStillThere
    && ($lastAdmin->headers['Location'] ?? '') === '/konto?fehler=letzter-admin'
    && str_contains($annaPage->body, 'Der letzte Administrator kann das eigene Konto nicht löschen')
    && $exportApp->store->getUserByUsername('anna') !== null
    && ($adminDelete->headers['Location'] ?? '') === '/benutzer?hinweis=geloescht'
    && $exportApp->store->getUserByUsername('bert') === null
    && $exportApp->store->accountIdForIdentity('local', $bertUserId) === null
    && !is_file($bertCardFile)
    && is_file($annaCardFile)
    && $bertGone->status === 303
    && ($selfDelete->headers['Location'] ?? '') === '/anmelden?abgemeldet=1'
    && $exportApp->store->getUserByUsername('carl') === null
    && $carlGone->status === 303
    && $exportApp->store->countActiveAdmins() === 1,
    'Konto löschen entfernt eigene Dateien erst nach Häkchen und Exportbestätigung; der letzte Administrator bleibt, ein weiterer Admin kann sich löschen'
);

$cookieApp = (new Harness(sampleQso()))->app;
$cookieFirst = $cookieApp->handle('GET', '/');
$cookieLang = $cookieApp->handle('GET', '/', ['lang' => 'en']);
$cookieAllow = $cookieApp->handle('POST', '/cookies', [], ['wahl' => 'alle', 'weiter' => '/']);
$cookieAfter = $cookieApp->handle('GET', '/', ['lang' => 'en'], [], [], null, [\QslMail\I18n::CONSENT_COOKIE => 'alle']);
$cookieNecessary = $cookieApp->handle('POST', '/cookies', [], ['wahl' => 'notwendig', 'weiter' => '/']);
$cookieInfo = $cookieApp->handle('GET', '/cookies');
$cookieInfoEn = $cookieApp->handle('GET', '/cookies', ['lang' => 'en'], [], [], null, [\QslMail\I18n::CONSENT_COOKIE => 'alle']);
$cookieLoginApp = (new Harness(sampleQso()))->app;
$cookieLoginApp->auth = new Auth($cookieLoginApp->store, Auth::MODE_LOCAL);
$cookieLogin = $cookieLoginApp->handle('GET', '/anmelden');
check(
    $cookieFirst->status === 200
    && str_contains($cookieFirst->body, 'Cookies auf dieser Seite')
    && str_contains($cookieFirst->body, 'qslmail_session')
    && str_contains($cookieFirst->body, 'qslmail_login_csrf')
    && str_contains($cookieFirst->body, 'href="/cookies"')
    && setCookieHeader($cookieFirst, \QslMail\I18n::COOKIE) === null
    && $cookieLang->status === 200
    && str_contains($cookieLang->body, 'Cookies on this site')
    && setCookieHeader($cookieLang, \QslMail\I18n::COOKIE) === null
    && ($cookieAllow->headers['Location'] ?? '') === '/'
    && str_contains((string) setCookieHeader($cookieAllow, \QslMail\I18n::CONSENT_COOKIE), 'qslmail_consent=alle')
    && str_contains((string) setCookieHeader($cookieAllow, \QslMail\I18n::COOKIE), 'qslmail_lang=de')
    && setCookieHeader($cookieAfter, \QslMail\I18n::COOKIE) !== null
    && str_contains((string) setCookieHeader($cookieNecessary, \QslMail\I18n::COOKIE), 'Max-Age=0')
    && $cookieInfo->status === 200
    && str_contains($cookieInfo->body, 'qslmail_session')
    && str_contains($cookieInfo->body, 'qslmail_login_csrf')
    && str_contains($cookieInfo->body, 'qslmail_lang')
    && str_contains($cookieInfoEn->body, 'Necessary cookies only')
    && $cookieLogin->status === 200
    && str_contains($cookieLogin->body, 'Cookies auf dieser Seite')
    && setCookieHeader($cookieLogin, Auth::LOGIN_CSRF_COOKIE) !== null
    && setCookieHeader($cookieLogin, \QslMail\I18n::COOKIE) === null,
    'Cookie-Hinweis erscheint beim ersten Besuch, Sprach-Cookie erst nach Zustimmung, Anmelde-Cookie ohne Frage'
);

$layoutCli = static function (array $args, string $dataDir, string $cardsDir): array {
    $process = proc_open(
        array_merge([PHP_BINARY, QSLMAIL_ROOT . '/bin/kartenlayouts.php'], $args, ['--karten=' . $cardsDir]),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['QSLMAIL_CONFIG' => '/nonexistent/config.toml', 'QSLMAIL_DATA' => $dataDir, 'PATH' => (string) getenv('PATH')],
    );
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $out];
};
$layoutCard = static function (int $r, int $g, int $b): string {
    $image = imagecreatetruecolor(592, 420);
    imagefilledrectangle($image, 0, 0, 591, 419, imagecolorallocate($image, $r, $g, $b));
    ob_start();
    imagepng($image);
    return (string) ob_get_clean();
};
$sourceData = tempDir();
$sourceCards = $sourceData . '/karten';
mkdir($sourceCards, 0775, true);
file_put_contents($sourceCards . '/Stars.png', $layoutCard(20, 30, 80));
$sourceStore = new Store($sourceData, $sourceCards);
$sourceStore->syncSharedCards();
$sourceCard = $sourceStore->blankCardByFile('Stars.png');
$sourceKey = 'd:' . (string) $sourceCard['id'];
$adminLayout = CardLayout::normalize(['elements' => [[
    'id' => 'admin1', 'type' => 'field', 'field' => 'call', 'x' => 0.1, 'y' => 0.2, 'w' => 0.3,
    'font' => 'mono', 'size' => 9, 'bold' => false, 'color' => '#0c1c5c', 'align' => 'left',
]]]);
$sourceStore->saveSharedLayout($sourceKey, $adminLayout);
$sourceStore->saveLogo(Store::GLOBAL_ACCOUNT_ID, $sourceKey, $layoutCard(200, 20, 20));
$sourceUser = $sourceStore->createUser('layoutuser', LocalUserDirectory::hashPassword('layout-passwort'), AuthUser::ROLE_OPERATOR, false);
$sourceAccount = $sourceStore->createAccount('layoutuser');
$sourceStore->linkIdentity('local', (string) $sourceUser, $sourceAccount);
$sourceStore->useAccount($sourceAccount);
$sourceStore->saveLayout($sourceKey, CardLayout::normalize(['elements' => [[
    'id' => 'usergeheim', 'type' => 'text', 'text' => 'nur-benutzerkopie', 'x' => 0.1, 'y' => 0.1, 'w' => 0.3,
    'font' => 'mono', 'size' => 9, 'bold' => false, 'color' => '#0c1c5c', 'align' => 'left',
]]]));
$exportDir = $sourceData . '/export';
[$exportCode, $exportOut] = $layoutCli(['export', $exportDir], $sourceData, $sourceCards);
$exportJson = (string) file_get_contents($exportDir . '/kartenlayouts.json');
$exportAgain = $layoutCli(['export', $exportDir], $sourceData, $sourceCards);

$targetData = tempDir();
$targetCards = $targetData . '/karten';
mkdir($targetCards, 0775, true);
file_put_contents($targetCards . '/Andere.png', $layoutCard(10, 80, 10));
file_put_contents($targetCards . '/Stars.png', $layoutCard(20, 30, 80));
$targetStore = new Store($targetData, $targetCards);
$targetStore->syncSharedCards();
$targetCard = $targetStore->blankCardByFile('Stars.png');
$targetKey = 'd:' . (string) $targetCard['id'];
$targetUser = $targetStore->createUser('zieluser', LocalUserDirectory::hashPassword('ziel-passwort-1'), AuthUser::ROLE_OPERATOR, false);
$targetAccount = $targetStore->createAccount('zieluser');
$targetStore->linkIdentity('local', (string) $targetUser, $targetAccount);
$targetStore->useAccount($targetAccount);
$targetOwn = CardLayout::normalize(['elements' => [[
    'id' => 'zielkopie', 'type' => 'text', 'text' => 'eigene-kopie', 'x' => 0.2, 'y' => 0.2, 'w' => 0.3,
    'font' => 'mono', 'size' => 9, 'bold' => false, 'color' => '#0c1c5c', 'align' => 'left',
]]]);
$targetStore->saveLayout($targetKey, $targetOwn);
[$importCode, $importOut] = $layoutCli(['import', $exportDir], $targetData, $targetCards);
$targetStore->useAccount(Store::GLOBAL_ACCOUNT_ID);
$importedLayout = $targetStore->getSharedLayout($targetKey);
$targetStore->useAccount($targetAccount);
$keptCopy = $targetStore->getLayout($targetKey);
$importedLogo = $targetStore->logoPath(Store::GLOBAL_ACCOUNT_ID, $targetKey);
$emptyData = tempDir();
$emptyCards = $emptyData . '/karten';
mkdir($emptyCards, 0775, true);
[$emptyCode, $emptyOut] = $layoutCli(['import', $exportDir], $emptyData, $emptyCards);
[$usageCode, $usageOut] = $layoutCli([], $sourceData, $sourceCards);
check(
    $exportCode === 0
    && str_contains($exportOut, 'über den Dateinamen')
    && str_contains($exportOut, 'Benutzerkopien, Konten und Token')
    && str_contains($exportJson, '"file": "Stars.png"')
    && str_contains($exportJson, '"admin1"')
    && !str_contains($exportJson, 'nur-benutzerkopie')
    && !str_contains($exportJson, 'usergeheim')
    && !str_contains($exportJson, $sourceKey)
    && is_file($exportDir . '/logos/Stars.png.png')
    && $exportAgain[0] !== 0
    && $sourceCard['id'] !== $targetCard['id']
    && $importCode === 0
    && str_contains($importOut, 'Eigene Layouts der Benutzer bleiben unverändert')
    && $importedLayout !== null && ($importedLayout['elements'][0]['id'] ?? '') === 'admin1'
    && $keptCopy !== null && ($keptCopy['elements'][0]['id'] ?? '') === 'zielkopie'
    && is_file($importedLogo)
    && $emptyCode !== 0 && str_contains($emptyOut, 'zuerst einmal starten')
    && $usageCode === 2
    && str_contains($usageOut, '/tmp/qsl-kartenlayouts')
    && str_contains($usageOut, 'nicht assets/karten/ und nicht data/')
    && str_contains($usageOut, 'Ein vorhandener Ordner muss leer sein')
    && str_contains($usageOut, 'kartenlayouts.json')
    && str_contains($usageOut, 'Import braucht den vorhandenen Ordner')
    && str_contains($usageOut, 'nachdem die Seite einmal geöffnet wurde')
    && str_contains((string) file_get_contents(QSLMAIL_ROOT . '/docs/handbuch.md'), 'php bin/kartenlayouts.php export')
    && str_contains((string) file_get_contents(QSLMAIL_ROOT . '/README.md'), 'php bin/kartenlayouts.php import'),
    'Admin-Layouts der Standardkarten lassen sich über den Dateinamen exportieren und einlesen, ohne Benutzerkopien'
);

$shipDir = $cardData . '/karten';
@mkdir($shipDir, 0775, true);
file_put_contents($shipDir . '/Logokarte.png', $layoutCard(20, 30, 80));
$shipLayout = CardLayout::normalize(['elements' => [$adminLayout['elements'][0], ['id' => 'shiplogo', 'type' => 'logo', 'x' => 0.5, 'y' => 0.5, 'w' => 0.2]]]);
$shipSrc = tempDir();
$shipSrcCards = $shipSrc . '/karten';
mkdir($shipSrcCards);
file_put_contents($shipSrcCards . '/Logokarte.png', $layoutCard(20, 30, 80));
$shipSrcStore = new Store($shipSrc, $shipSrcCards);
$shipSrcStore->syncSharedCards();
$shipSrcKey = 'd:' . $shipSrcStore->blankCardByFile('Logokarte.png')['id'];
$shipSrcStore->saveSharedLayout($shipSrcKey, $shipLayout);
$shipSrcStore->saveLogo(Store::GLOBAL_ACCOUNT_ID, $shipSrcKey, $logoPng);
$layoutCli(['export', $shipSrc . '/out'], $shipSrc, $shipSrcCards);
@mkdir($shipDir . '/logos');
copy($shipSrc . '/out/kartenlayouts.json', $shipDir . '/kartenlayouts.json');
copy($shipSrc . '/out/logos/Logokarte.png.png', $shipDir . '/logos/Logokarte.png.png');
$cardStore->syncSharedCards();
$shipId = (string) $cardStore->blankCardByFile('Logokarte.png')['id'];
$shipKey = 'd:' . $shipId;
$shipQ = ['design' => $shipId, 'station_id' => '15'];
$shipPost = static fn(string $user, string $path, array $data, array $files = []): Response => $cardApp->handle('POST', $path, [], $data + ['csrf_token' => csrfFrom($cardGet($user, '/konto')->body), 'design' => $shipId, 'station_id' => '15', 'hintergrund' => '1'], $files, null, $cardCookies[$user]);
$shipPage = $cardGet('neu', '/kartendesigner', $shipQ + ['lang' => 'de'])->body;
$shipPageEn = $cardGet('neu', '/kartendesigner', $shipQ + ['lang' => 'en'])->body;
check(
    str_contains($shipPage, '>Datum (UTC)<') && str_contains($shipPage, '>Time (UTC)<')
    && str_contains($shipPageEn, '>Date (UTC)<') && str_contains($shipPageEn, '>Time (UTC)<'),
    'Karteneditor nennt Datum und Uhrzeit mit UTC'
);
$shipWith = $cardGet('neu', '/kartendesigner/karte', $shipQ + ['qso_id' => '501']);
rename($shipDir . '/logos/Logokarte.png.png', $shipSrc . '/held.png');
$shipWithout = $cardGet('neu', '/kartendesigner/karte', $shipQ + ['qso_id' => '501']);
rename($shipSrc . '/held.png', $shipDir . '/logos/Logokarte.png.png');
$shipAgain = tempDir();
$layoutCli(['export', $shipAgain . '/out'], $shipAgain, $shipDir);
check(
    str_contains(stripslashes($shipPage), '/kartendesigner/logo?design=')
    && $cardGet('neu', '/kartendesigner/logo', $shipQ)->body === $logoPng
    && $shipWith->status === 200 && $shipWith->body !== $shipWithout->body
    && $cardStore->blankCardByFile('Logokarte.png.png') === null
    && is_file($shipAgain . '/out/logos/Logokarte.png.png'),
    'Ein in den Kartenordner kopierter Export liefert Layout und Logo mit und lässt sich erneut exportieren'
);
$shipFail = $shipPost('neu', '/kartendesigner/speichern', ['layout' => '{"elements":[]}']);
$shipFailBody = json_decode($shipFail->body, true);
$shipSave = $shipPost('neu', '/kartendesigner/speichern', ['layout' => CardLayout::encode($shipLayout)]);
$shipCopy = $cardStore->logoPath($cardAccountId('neu'), Store::stationLayoutKey($shipKey, 15));
check(
    $shipFail->status === 400 && ($shipFailBody['ok'] ?? true) === false && ($shipFailBody['error'] ?? '') !== ''
    && (json_decode($shipSave->body, true)['ok'] ?? false) === true
    && is_file($shipCopy) && file_get_contents($shipCopy) === $logoPng,
    'Speichern im Hintergrund meldet Fehler als JSON und übernimmt das mitgelieferte Logo in die eigene Kopie'
);
$cardStore->saveSharedLayout($shipKey, $shipLayout);
$shipTwo = ['design' => $shipId, 'station_id' => '16'];
$shipNoFallback = $cardGet('zwei', '/kartendesigner/logo', $shipTwo)->status === 404;
$cardStore->clearSharedLayout($shipKey);
$shipAdmin = $shipPost('thomas', '/kartendesigner/speichern', ['station_id' => '11', 'layout' => CardLayout::encode($shipLayout)]);
$shipAdminLogo = $cardStore->logoPath(Store::GLOBAL_ACCOUNT_ID, $shipKey);
$shipAdminKept = is_file($shipAdminLogo) && file_get_contents($shipAdminLogo) === $logoPng;
$shipPost('thomas', '/kartendesigner/zuruecksetzen', ['station_id' => '11']);
$shipBack = $cardGet('zwei', '/kartendesigner/logo', $shipTwo)->body === $logoPng;
$shipBad = $shipPost('zwei', '/kartendesigner/logo', ['station_id' => '16'], ['logo' => uploadFile($logoGif, 'x.png')]);
$shipEmpty = $shipPost('zwei', '/kartendesigner/logo', ['station_id' => '16', 'leer' => '1'], ['logo' => uploadFile($logoPng, 'l.png')]);
$cardStore->useAccount($cardAccountId('zwei'));
$shipEmptyLayout = $cardStore->getLayout(Store::stationLayoutKey($shipKey, 16));
check(
    $shipNoFallback && $shipAdmin->status === 200 && $shipAdminKept && $shipBack
    && $shipBad->status === 400 && $shipEmpty->status === 200 && count($shipEmptyLayout['elements'] ?? []) === 1,
    'Gespeicherte Admin-Layouts behalten Vorrang vor dem mitgelieferten Logo, Zurücksetzen holt es zurück'
);
$shipSurfaces = static function () use ($cardGet, $cardPost, $shipQ, $shipId, &$cardMails): bool {
    $before = count($cardMails);
    $cardPost('neu', '/senden', withDesign(['station_id' => '15', 'qso_id' => ['501']], $shipId));
    $cards = [
        $cardGet('neu', '/kartendesigner/karte', $shipQ + ['qso_id' => '501'])->body,
        $cardGet('neu', '/vorschau/501/karte', $shipQ)->body,
        (string) ($cardMails[$before]['attachment'] ?? ''),
    ];
    foreach ($cards as $card) {
        $image = $card !== '' ? @imagecreatefromstring($card) : false;
        // The red logo sits at the centre of the blue card.
        if ($image === false || ((imagecolorat($image, (int) (imagesx($image) * 0.6), (int) (imagesy($image) * 0.55)) >> 16) & 0xFF) < 150) {
            return false;
        }
    }
    $page = $cardGet('neu', '/kartendesigner', $shipQ)->body;
    return str_contains($page, '"type":"logo"') && str_contains(stripslashes($page), '/kartendesigner/logo?design=');
};
$shipPost('neu', '/kartendesigner/zuruecksetzen', []);
$shipInherited = $shipSurfaces();
$shipMoved = $shipLayout;
$shipMoved['elements'][0]['x'] = 0.3;
$shipPost('neu', '/kartendesigner/speichern', ['layout' => CardLayout::encode($shipMoved)]);
$shipAdapted = $shipSurfaces();
$shipPost('neu', '/kartendesigner/speichern', ['layout' => CardLayout::encode($adminLayout)]);
$cardStore->useAccount($cardAccountId('neu'));
$shipOwnKey = Store::stationLayoutKey($shipKey, 15);
$shipRemoved = !str_contains($cardGet('neu', '/kartendesigner', $shipQ)->body, '"type":"logo"');
// A copy saved before the standard card had a logo.
$cardStore->deleteLogo($cardAccountId('neu'), $shipOwnKey);
$shipLegacy = $shipSurfaces();
$cardStore->useAccount($cardAccountId('neu'));
$shipLegacyLayout = $cardStore->getLayout($shipOwnKey);
$cardStore->saveSharedLayout($shipKey, $shipLayout);
$cardStore->saveLogo(Store::GLOBAL_ACCOUNT_ID, $shipKey, $logoPng);
$shipPost('neu', '/kartendesigner/zuruecksetzen', []);
$shipFromAdmin = $shipSurfaces();
$shipPost('neu', '/kartendesigner/speichern', ['layout' => CardLayout::encode($shipMoved)]);
$shipFromAdminCopy = $shipSurfaces();
$cardStore->clearSharedLayout($shipKey);
$cardStore->deleteLogo(Store::GLOBAL_ACCOUNT_ID, $shipKey);
check(
    $shipInherited && $shipAdapted && $shipRemoved && $shipLegacy && $shipFromAdmin && $shipFromAdminCopy
    && count($shipLegacyLayout['elements'] ?? []) === 2 && ($shipLegacyLayout['elements'][0]['id'] ?? '') === 'admin1',
    'Normale Benutzer bekommen das Logo der Standardkarte in Editor, Vorschau und Versand, auch in angepassten und älteren Kopien'
);
$dummyValues = CardLayout::values(...CardLayout::sample(['callsign' => '', 'city' => '']));
$dummyTnxValues = CardLayout::values(...CardLayout::sample(null, true));
$dummyQ = ['design' => $shipId, 'station_id' => '11'];
$dummyPage = $cardGet('thomas', '/kartendesigner', $dummyQ)->body;
preg_match('#<option value="(\d+)"#', $dummyPage, $dummyReal);
$dummyRealPage = $cardGet('thomas', '/kartendesigner', $dummyQ + ['qso_id' => $dummyReal[1] ?? '0'])->body;
$dummyCard = $cardGet('thomas', '/kartendesigner/karte', $dummyQ + ['qso_id' => 'beispiel']);
$dummySaved = $shipPost('thomas', '/kartendesigner/speichern', ['station_id' => '11', 'qso_id' => 'beispiel', 'layout' => CardLayout::encode($shipLayout)]);
$dummyUserPage = $cardGet('neu', '/kartendesigner', $shipQ + ['qso_id' => 'beispiel'])->body;
$dummyMails = count($cardMails);
$cardPost('thomas', '/senden', withDesign(['station_id' => '11', 'qso_id' => ['beispiel']], $shipId));
check(
    array_keys($dummyValues) === array_keys(CardLayout::FIELDS)
    && array_keys($dummyValues, '', true) === ['tnx_qsl'] && array_keys($dummyTnxValues, '', true) === ['pse_qsl']
    && str_contains($dummyPage, '"sample":true') && str_contains($designerJs, "classList.add('is-unset')")
    && str_contains($dummyPage, 'Beispieldaten (PSE QSL)') && str_contains($dummyPage, 'Beispieldaten (TNX QSL)')
    && str_contains($cardGet('thomas', '/kartendesigner', $dummyQ + ['qso_id' => 'beispiel-tnx'])->body, '<option value="beispiel-tnx" selected>')
    && $cardGet('thomas', '/kartendesigner/karte', $dummyQ + ['qso_id' => 'beispiel-tnx'])->status === 200
    && str_contains($dummyPage, '<option value="beispiel" selected>') && str_contains($dummyPage, '"call":"DL1SEP"')
    && str_contains($dummyPage, 'qso_id=beispiel')
    && (!isset($dummyReal[1]) || (!str_contains($dummyRealPage, '<option value="beispiel" selected>') && !str_contains($dummyRealPage, '"call":"DL1SEP"')))
    && $dummyCard->status === 200 && str_starts_with($dummyCard->body, "\x89PNG")
    && str_contains((string) (json_decode($dummySaved->body, true)['location'] ?? ''), 'qso_id=beispiel')
    && !str_contains((string) CardLayout::encode($cardStore->getSharedLayout($shipKey)), 'DL1SEP')
    && !str_contains($dummyUserPage, 'value="beispiel"') && !str_contains($dummyUserPage, '"call":"DL1SEP"')
    && $cardGet('neu', '/kartendesigner/karte', $shipQ + ['qso_id' => 'beispiel'])->status === 404
    && count($cardMails) === $dummyMails,
    'Beispieldaten füllen im Karteneditor des Administrators alle Felder und bleiben auf die Vorschau beschränkt'
);
$cardStore->clearSharedLayout($shipKey);
$cardStore->deleteLogo(Store::GLOBAL_ACCOUNT_ID, $shipKey);
$shipEvil = tempDir();
file_put_contents($shipEvil . '/x.png', $logoPng);
file_put_contents($shipEvil . '/kartenlayouts.json', json_encode(['cards' => [['file' => 'E.png', 'layout' => $shipLayout, 'logo' => 'logos/../x.png']]]));
check(CardLayout::bundledLogoFor('E.png', $shipEvil) === null, 'Mitgelieferte Logos kommen nur aus dem Ordner logos/');

// --- Gegenkarten per E-Mail-Antwort ---
$imapDir = tempDir();
$imapState = static fn(): array => json_decode((string) file_get_contents($imapDir . '/state.json'), true);
$imapSet = static function (callable $change) use ($imapDir, $imapState): void {
    $state = $imapState();
    $change($state);
    file_put_contents($imapDir . '/state.json', json_encode($state));
};
file_put_contents($imapDir . '/state.json', json_encode([
    'user' => 'inbox@example.org', 'pass' => 'ge"heim\\1', 'caps' => 'MOVE AUTH=PLAIN',
    'folders' => ['INBOX' => []], 'next' => 100, 'log' => [], 'fail_move' => false,
]));
$imapProc = proc_open([PHP_BINARY, __DIR__ . '/fake_imap_server.php', $imapDir], [1 => ['file', $imapDir . '/out', 'w'], 2 => ['file', $imapDir . '/err', 'w']], $imapPipes);
register_shutdown_function(static function () use ($imapProc): void {
    if (is_resource($imapProc)) {
        proc_terminate($imapProc);
    }
});
for ($i = 0; $i < 200 && !is_file($imapDir . '/port'); $i++) {
    usleep(10000);
}
$imapPort = (int) file_get_contents($imapDir . '/port');
$deliver = static function (string $name, string $raw, ?int $size = null) use ($imapDir, $imapSet): void {
    file_put_contents($imapDir . '/' . $name, $raw);
    $imapSet(static function (array &$s) use ($name, $size): void {
        $s['folders']['INBOX'][++$s['next']] = ['file' => $name] + ($size !== null ? ['size' => $size] : []);
    });
};
$folderHas = static fn(string $folder): array => array_values(array_column($imapState()['folders'][$folder] ?? [], 'file'));

$crlf = static fn(string $s): string => str_replace("\n", "\r\n", str_replace("\r\n", "\n", $s));
$mimePart = static fn(string $headers, string $body): string => $crlf($headers) . "\r\n\r\n" . $body;
$mimeMulti = static function (string $sub, array $parts): string {
    $b = 'b' . bin2hex(random_bytes(6));
    return "Content-Type: multipart/{$sub}; boundary=\"{$b}\"\r\n\r\nThis is a multi-part message.\r\n--" . $b . "\r\n" . implode("\r\n--{$b}\r\n", $parts) . "\r\n--{$b}--\r\n";
};
$mimeText = static fn(string $t): string => $mimePart("Content-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: quoted-printable", quoted_printable_encode($crlf($t)));
$mimeHtml = static fn(string $t): string => $mimePart("Content-Type: text/html; charset=UTF-8\nContent-Transfer-Encoding: base64", chunk_split(base64_encode($t)));
$mimeFile = static fn(string $type, string $name, string $data, string $cid = ''): string => $mimePart(
    "Content-Type: {$type}; name=\"{$name}\"\nContent-Transfer-Encoding: base64\n"
    . ($cid !== '' ? "Content-ID: <{$cid}>\nContent-Disposition: inline; filename=\"{$name}\"" : "Content-Disposition: attachment;\n filename=\"{$name}\""),
    chunk_split(base64_encode($data)),
);
$replyMail = static function (string $content, array $extra = [], string $from = 'Anna <partner@example.org>', string $to = 'inbox@example.org') use ($crlf): string {
    $head = "Return-Path: <partner@example.org>\nFrom: {$from}\nTo: {$to}\nSubject: Re: QSL DO4XY <> DL1ABC\nDate: Tue, 29 Dec 2026 10:00:00 +0100\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@mail.example.net>\nMIME-Version: 1.0\n";
    foreach ($extra as $k => $v) {
        $head .= "{$k}: {$v}\n";
    }
    return $crlf($head) . $content;
};
$photo = static function (int $w, int $h, int $seed, string $fmt = 'jpg'): string {
    $img = imagecreatetruecolor($w, $h);
    imagefilledrectangle($img, 0, 0, $w, $h, imagecolorallocate($img, ($seed * 70) % 256, 200 - ($seed * 30) % 200, ($seed * 110) % 256));
    imagefilledellipse($img, intdiv($w, 2), intdiv($h, 2), intdiv($w, 2), intdiv($h, 2), imagecolorallocate($img, 250, 250, 40));
    ob_start();
    $fmt === 'jpg' ? imagejpeg($img, null, 85) : ($fmt === 'webp' ? imagewebp($img) : imagepng($img));
    return (string) ob_get_clean();
};

$inQso = ['email' => 'partner@example.org'] + sampleQso();
$inEnv = new Harness($inQso);
for ($i = 43; $i <= 60; $i++) {
    $inEnv->fake->qsos[$i] = ['id' => $i] + $inQso;
}
$inApp = $inEnv->app;
$inStore = $inApp->store;
$inSend = static function (int $id) use ($inApp, $inEnv, $inStore): array {
    $inApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => [(string) $id]]));
    return [$inEnv->sent[count($inEnv->sent) - 1], $inStore->latestByQso($id)];
};
$inLog = static fn(int $id): string => implode(' | ', array_map(
    static fn(array $e): string => QslMail\InboxMail::translateDetail($e['detail']),
    array_filter($inStore->listEventLogs(), static fn(array $e): bool => $e['qso_id'] === $id),
));
$inUpload = static function (int $id) use ($inStore): string {
    $name = (string) ($inStore->latestByQso($id)['upload_name'] ?? '');
    return $name === '' ? '' : (string) file_get_contents($inStore->uploadPath($name));
};

[$oldMail, $oldRow] = $inSend(42);
$oldMime = $mimeTestMailer->mime($oldMail);
check(
    !(new Config())->inboxConfigured() && !isset($oldMail['message_id'], $oldMail['reply_to']) && $oldRow['reply_key'] === null
    && !str_contains($oldMime, 'Reply-To') && !str_contains($oldMime, 'Message-ID') && !str_contains($oldMail['text'], 'Antwort auf diese E-Mail'),
    'Ohne aktiven Posteingang bleibt der Versand unverändert'
);

$inCfg = $inApp->config;
$inCfg->inboxEnabled = true;
check(!$inApp->inboxActive(), 'Unvollständiger Abschnitt [inbox] schaltet die Funktion nicht ein');
$inCfg->inboxReplyAddr = 'inbox@example.org';
$inCfg->inboxHost = '127.0.0.1';
$inCfg->inboxPort = $imapPort;
$inCfg->inboxSecurity = 'none';
$inCfg->inboxUsername = 'inbox@example.org';
$inCfg->inboxPassword = 'ge"heim\\1';
$remoteCfg = clone $inCfg;
$remoteCfg->inboxHost = 'imap.example.org';
check($inApp->inboxActive() && !$remoteCfg->inboxConfigured(), 'Unverschlüsseltes IMAP ist nur für lokale Server erlaubt');

$inStore->saveMailTemplate(0, 'Eigene', 'QSL {{rufzeichen}}', "Moin {{rufzeichen}}\n{{qsl_karte}}\n{{bestaetigungslink}}", true);
$inMails = [];
$inRows = [];
for ($i = 43; $i <= 56; $i++) {
    [$inMails[$i], $inRows[$i]] = $inSend($i);
}
$irt = static fn(int $id): array => ['In-Reply-To' => '<' . $inMails[$id]['message_id'] . '>', 'References' => "<other@example.net>\n <" . $inMails[$id]['message_id'] . '>'];
$inMime = $mimeTestMailer->mime($inMails[43]);
check(
    preg_match('/^qsl\.[0-9a-f]{32}@example\.org$/', $inMails[43]['message_id']) === 1
    && $inMails[43]['message_id'] !== $inMails[44]['message_id']
    && str_contains($inMime, 'Message-ID: <' . $inMails[43]['message_id'] . ">\r\n")
    && str_contains($inMime, "Reply-To: inbox@example.org\r\n")
    && !str_contains($inMails[43]['text'], 'Antwort auf diese E-Mail')
    && !str_contains($inMails[43]['text'], 'replying to this e-mail')
    && !str_contains((string) $inMails[43]['html'], 'Antwort auf diese E-Mail')
    && !str_contains((string) $inMails[43]['html'], 'replying to this e-mail')
    && !str_contains($inApp->handle('GET', '/vorlagen')->body, 'Antwort auf diese E-Mail')
    && !str_contains($inApp->handle('GET', '/vorlagen')->body, 'replying to this e-mail'),
    'Aktiver Posteingang ergänzt Message-ID und Reply-To, hängt aber keinen Antwortsatz an gespeicherte Vorlagen'
);

$card1 = $photo(800, 560, 1);
$card2 = $photo(700, 500, 2, 'png');
$card3 = $photo(600, 420, 3, 'webp');
$small = $photo(400, 300, 4);
$logo = $photo(120, 80, 5, 'png');
$ownSmall = imagescale(imagecreatefromstring($inMails[44]['attachment']), 600);
ob_start();
imagejpeg($ownSmall, null, 70);
$ownRecompressed = (string) ob_get_clean();

// Attached card from a different sender, with signature logo and S/MIME signature.
$deliver('attached', $replyMail($mimeMulti('mixed', [
    $mimeMulti('related', [$mimeMulti('alternative', [$mimeText('Danke, Grüße!'), $mimeHtml('<p>Danke</p><img src="cid:logo1">')]), $mimeFile('image/png', 'logo.png', $logo, 'logo1')]),
    $mimeFile('application/octet-stream', '=?UTF-8?B?' . base64_encode('Kärte') . '?=', $card1),
    $mimeFile('application/pkcs7-signature', 'smime.p7s', 'signature'),
]), $irt(43), 'anna.private@example.net'));
// Inline card next to the quoted own card, once original and once recompressed.
$deliver('inline', $replyMail($mimeMulti('alternative', [$mimeText('Hier meine Karte'), $mimeMulti('related', [
    $mimeHtml('<img src="cid:ii_1"><blockquote><img src="cid:ii_2"></blockquote>'),
    $mimeFile('image/jpeg', 'image001.jpg', $ownRecompressed, 'ii_2'),
    $mimeFile('image/png', 'image.png', $inMails[44]['attachment'], 'qsl-card@qsl-mail'),
    $mimeFile('image/png', 'image.png', $card2, 'ii_1'),
])]), $irt(44)));
$deliver('several', $replyMail($mimeMulti('mixed', [$mimeText('Zwei Bilder'), $mimeFile('image/jpeg', 'a.jpg', $small), $mimeFile('image/webp', 'b.webp', $card3)]), ['References' => '<' . $inMails[45]['message_id'] . '> <x@example.net>']));
$deliver('legacy', $replyMail($mimeMulti('mixed', [$mimeHtml('<blockquote><a href="' . $inApp->confirmUrl($oldRow['token']) . '">Link</a></blockquote>'), $mimeFile('image/jpeg', 'k.jpg', $card1)]), ['In-Reply-To' => '<server-generated@example.net>']));
$deliver('nocard', $replyMail($mimeMulti('mixed', [$mimeText('Danke!'), $mimeFile('image/png', $inMails[46]['attachment_name'], $inMails[46]['attachment'])]), $irt(46)));
$deliver('pdf', $replyMail($mimeMulti('mixed', [$mimeText('PDF'), $mimeFile('application/pdf', 'karte.pdf', '%PDF-1.4 test')]), $irt(47)));
$deliver('senderonly', $replyMail($mimeMulti('mixed', [$mimeText('Karte'), $mimeFile('image/jpeg', 'k.jpg', $card1)])));
$deliver('ambiguous', $replyMail($mimeMulti('mixed', [$mimeText($inApp->confirmUrl($inRows[48]['token']) . "\n" . $inApp->confirmUrl($inRows[49]['token'])), $mimeFile('image/jpeg', 'k.jpg', $card1)])));
$deliver('ooo', $replyMail($mimeText('Ich bin im Urlaub.'), $irt(50) + ['Auto-Submitted' => 'auto-replied']));
$deliver('bounce', $replyMail($mimeMulti('report', [$mimeText('Undeliverable'), $mimePart('Content-Type: message/delivery-status', "Action: failed\r\n")]), $irt(50), 'Mail Delivery System <MAILER-DAEMON@example.net>'));
$deliver('huge', $replyMail($mimeText('riesig'), $irt(51)), 30 * 1024 * 1024);
$deliver('exists', $replyMail($mimeMulti('mixed', [$mimeText('Noch eine'), $mimeFile('image/png', 'neu.png', $card2)]), $irt(43)));

$inStats = $inApp->processInbox();
QslMail\I18n::use('de');
$inStore->useAccount(Store::LEGACY_ACCOUNT_ID);
$row43 = $inStore->latestByQso(43);
check(
    $inUpload(43) === $card1 && str_ends_with((string) $row43['upload_name'], '.jpg') && $row43['status'] === Store::STATUS_CONFIRMED
    && ($inEnv->fake->qsos[43]['qsl_rcvd'] ?? '') === 'Y' && str_contains($inLog(43), 'Gegenkarte per E-Mail-Antwort erhalten'),
    'Angehängte Karte wird über In-Reply-To zugeordnet, auch von anderem Absender, und bestätigt das QSO'
);
check($inUpload(44) === $card2 && !str_contains($inLog(44), 'Bilder in der Mail'), 'Eingefügte Karte wird übernommen, die zurückzitierte eigene Karte auch neu komprimiert ignoriert');
check($inUpload(45) === $card3 && str_contains($inLog(45), '2 Bilder in der Mail, das größte wurde übernommen'), 'Bei mehreren Bildern zählt das größte und das Protokoll vermerkt es');
check($inUpload(42) === $card1, 'Antwort auf eine ältere Mail wird über den zitierten Bestätigungslink zugeordnet');
check(
    str_contains($inLog(46), 'keine Gegenkarte') && str_contains($inLog(47), 'Dateiformat pdf') && str_contains($inLog(48), 'mehrere verschickte Karten')
    && str_contains($inLog(51), 'größer als 25 MB') && str_contains($inLog(43), 'schon eine Gegenkarte')
    && $inUpload(46) === '' && $inUpload(48) === '' && !str_contains($inLog(50), 'E-Mail nicht übernommen') && $inUpload(50) === '',
    'Mails ohne Karte, mit falschem Format, mehrdeutig, zu groß oder doppelt werden protokolliert und nicht übernommen'
);
check(
    $folderHas('INBOX') === []
    && $folderHas('QSL-Verarbeitet') === ['attached', 'inline', 'several', 'legacy', 'ooo', 'bounce']
    && $folderHas('QSL-Pruefen') === ['nocard', 'pdf', 'senderonly', 'ambiguous', 'huge', 'exists']
    && $inStats['accepted'] === 4 && $inStats['review'] === 6 && $inStats['ignored'] === 2 && count($inEnv->sent) === 15,
    'Verarbeitete und zu prüfende Mails landen in getrennten Ordnern, ohne automatische Antwort'
);
$inProtoDe = $inApp->handle('GET', '/protokoll', ['event' => 'mail_review'])->body;
$inProtoEn = $inApp->handle('GET', '/protokoll', ['event' => 'mail_review', 'lang' => 'en'])->body;
QslMail\I18n::use('de');
check(
    str_contains($inProtoDe, 'E-Mail zur Prüfung (5)') && str_contains($inProtoDe, 'keine Gegenkarte gefunden')
    && str_contains($inProtoEn, 'E-mail for review (5)') && str_contains($inProtoEn, 'no return card found') && !str_contains($inProtoEn, '[[inbox]]'),
    'Protokoll zeigt Prüffälle auf Deutsch und Englisch'
);

$inEnv->fake->failNextPatchError = 'Wavelog down';
$imapSet(static function (array &$s): void { $s['fail_move'] = true; });
$deliver('retry', $replyMail($mimeMulti('mixed', [$mimeFile('image/jpeg', 'k.jpg', $card1)]), $irt(52)));
$moveFailed = false;
try {
    $inApp->processInbox();
} catch (QslMail\ImapError) {
    $moveFailed = true;
}
$inStore->useAccount(Store::LEGACY_ACCOUNT_ID);
$waiting = $inUpload(52) === $card1 && empty($inStore->latestByQso(52)['confirmed_at']);
$imapSet(static function (array &$s): void { $s['fail_move'] = false; $s['caps'] = 'UIDPLUS'; });
$inStats = $inApp->processInbox();
$inStore->useAccount(Store::LEGACY_ACCOUNT_ID);
check(
    $moveFailed && $waiting && $inStats['repeated'] === 1 && $inStats['confirmed'] === 1
    && !empty($inStore->latestByQso(52)['confirmed_at']) && substr_count($inLog(52), 'per E-Mail-Antwort') === 1
    && in_array('retry', $folderHas('QSL-Verarbeitet'), true),
    'Bestätigung wird später nachgeholt und eine erneut gelesene Mail nicht doppelt verarbeitet'
);

$inCfg->inboxPlusAddressing = true;
[$plusMail, $plusRow] = $inSend(57);
$deliver('plus', $replyMail($mimeMulti('mixed', [$mimeFile('image/jpeg', 'k.jpg', $card1)]), [], 'x@example.net', strtoupper($plusMail['reply_to'])));
$inApp->processInbox();
$inStore->useAccount(Store::LEGACY_ACCOUNT_ID);
check($plusMail['reply_to'] === 'inbox+' . $plusRow['reply_key'] . '@example.org' && $inUpload(57) === $card1, 'Plus-Adresse ordnet die Antwort zu');

$inCfg->inboxPassword = 'falsch-geheim';
$loginError = '';
try {
    $inApp->processInbox();
} catch (QslMail\ImapError $exc) {
    $loginError = $exc->getMessage();
}
$inCfg->inboxPassword = 'ge"heim\\1';
check($loginError !== '' && !str_contains($loginError, 'geheim'), 'Fehlgeschlagene IMAP-Anmeldung verrät keine Zugangsdaten');

$otherAccount = $inStore->createAccount('Zweiter');
$inStore->saveAccountToken($otherAccount, TokenVault::forDataDir($inStore->dataDir)->encrypt('wl2_other_token'), 'oken', 'DL2BOB', 2);
$inEnv->tokenFakes['wl2_other_token'] = new FakeWavelog(qsos: [['id' => 90] + $inQso]);
$inStore->useAccount($otherAccount);
$otherRow = $inStore->createSend(90, 1, 'DL1ABC', 'partner@example.org', null, $oldMail['attachment'], ['id' => 90] + $inQso);
$otherKey = $inStore->assignReplyKey($otherRow['token']);
$deliver('other', $replyMail($mimeMulti('mixed', [$mimeFile('image/jpeg', 'k.jpg', $card1)]), ['In-Reply-To' => "<qsl.{$otherKey}@example.org>"]));
$inApp->processInbox();
$inDb = new PDO('sqlite:' . $inStore->dataDir . '/qslmail.db');
$countOther = static fn(): int => (int) $inDb->query("SELECT COUNT(*) FROM inbox_messages WHERE account_id = {$otherAccount}")->fetchColumn();
$otherOk = ($inEnv->tokenFakes['wl2_other_token']->qsos[90]['qsl_rcvd'] ?? '') === 'Y' && $countOther() === 1;
$inStore->purgeAccount($otherAccount);
check($otherOk && $countOther() === 0, 'Bestätigung nutzt den Token des Kontos und das Löschen des Kontos entfernt die Posteingangsdaten');
$inDb = null;

$deep = $mimeText('x');
for ($i = 0; $i < 15; $i++) {
    $deep = $mimeMulti('mixed', [$deep]);
}
$rfc2231 = QslMail\MimeMessage::parse($replyMail($mimeMulti('mixed', [$mimePart("Content-Type: image/jpeg\nContent-Disposition: attachment; filename*0*=utf-8''K%C3%A4; filename*1=\"rte.jpg\"", 'abc')])));
$broken = QslMail\MimeMessage::parse("Content-Type: multipart/mixed; boundary=zz\n\n--zz\nContent-Type: image/png\nContent-Transfer-Encoding: base64\n\n!!!QUJD");
check(
    ($rfc2231->parts[0]['name'] ?? '') === 'Kärte.jpg' && QslMail\MimeMessage::parse($replyMail($deep))->truncated
    && count($broken->parts) === 1 && QslMail\MimeMessage::parse('')->parts === []
    && QslMail\ImapClient::encodeFolder('Prüfen&Co') === 'Pr&APw-fen&-Co',
    'MIME-Parser verarbeitet kodierte Dateinamen, abgeschnittene und zu tief verschachtelte Mails'
);

$inCli = static function (array $env) use ($inStore): array {
    $p = proc_open([PHP_BINARY, QSLMAIL_ROOT . '/bin/posteingang.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
        $env + ['QSLMAIL_CONFIG' => '/nonexistent/config.toml', 'QSLMAIL_DATA' => $inStore->dataDir, 'PATH' => (string) getenv('PATH')]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($p), $out];
};
$inCliEnv = ['INBOX_ENABLED' => '1', 'INBOX_REPLY_ADDR' => 'inbox@example.org', 'INBOX_IMAP_HOST' => '127.0.0.1', 'INBOX_IMAP_PORT' => (string) $imapPort,
    'INBOX_IMAP_SECURITY' => 'none', 'INBOX_IMAP_USERNAME' => 'inbox@example.org', 'INBOX_IMAP_PASSWORD' => 'ge"heim\\1'];
[$offCode, $offOut] = $inCli([]);
[$badCode] = $inCli(['INBOX_ENABLED' => '1']);
$heldLock = fopen($inStore->dataDir . '/posteingang.lock', 'c');
flock($heldLock, LOCK_EX);
[$lockCode, $lockOut] = $inCli($inCliEnv);
flock($heldLock, LOCK_UN);
fclose($heldLock);
$deliver('cli', $replyMail($mimeMulti('mixed', [$mimeFile('image/jpeg', 'k.jpg', $card1)]), $irt(53)));
[$runCode, $runOut] = $inCli($inCliEnv);
$inCliLog = (string) file_get_contents($inStore->dataDir . '/posteingang.log');
check(
    $offCode === 0 && str_contains($offOut, 'ausgeschaltet') && $badCode === 1 && $lockCode === 0 && str_contains($lockOut, 'läuft bereits')
    && $runCode === 0 && str_contains($runOut, 'übernommen 1') && str_contains($runOut, 'Bestätigung offen 1') && !str_contains($inCliLog, 'heim'),
    'bin/posteingang.php liest die Umgebung, beachtet die Sperre und protokolliert ohne Zugangsdaten'
);
// Duplicate replies.
$inApp->processInbox();
$inStore->useAccount(Store::LEGACY_ACCOUNT_ID);
$patchesBefore = count($inEnv->fake->patches);
$logBefore = count($inStore->listEventLogs());
$deliver('copy', (string) file_get_contents($imapDir . '/inline'));
$deliver('resend', $replyMail($mimeMulti('mixed', [$mimeText('Nochmal'), $mimeFile('image/png', 'again.png', $card2)]), $irt(44)));
$inStats = $inApp->processInbox();
$inStore->useAccount(Store::LEGACY_ACCOUNT_ID);
check(
    $inStats['repeated'] === 1 && $inStats['ignored'] === 1 && $inUpload(44) === $card2
    && count($inEnv->fake->patches) === $patchesBefore && count($inStore->listEventLogs()) === $logBefore
    && array_slice($folderHas('QSL-Verarbeitet'), -2) === ['copy', 'resend'],
    'Eine doppelt empfangene Antwort wird ignoriert, ohne erneute Bestätigung und ohne Überschreiben'
);
$inEnv->fake->failNextPatchError = 'Wavelog down';
$deliver('first55', $replyMail($mimeMulti('mixed', [$mimeFile('image/jpeg', 'k.jpg', $card1)]), $irt(55)));
$deliver('second55', $replyMail($mimeMulti('mixed', [$mimeFile('image/jpeg', 'k.jpg', $card1)]), $irt(55)));
$inStats = $inApp->processInbox();
$inStats2 = $inApp->processInbox();
$confirms55 = array_filter($inEnv->fake->patches, static fn(array $p): bool => $p[0] === 55 && isset($p[1]['qsl_rcvd']));
check($inStats['pending'] === 1 && $inStats['ignored'] === 1 && $inStats2['confirmed'] === 1 && count($confirms55) === 1, 'Auch ein Duplikat während einer offenen Bestätigung führt zu genau einer Bestätigung');

// Admin switch and usage.
$imapSet(static function (array &$s): void { $s['caps'] = 'MOVE UIDPLUS QUOTA'; $s['quota'] = '2048 8192'; });
$inApp->auth = new Auth($inStore, Auth::MODE_LOCAL);
$inStore->createUser('chefin', LocalUserDirectory::hashPassword('chefin-passwort-1'), AuthUser::ROLE_ADMIN, false);
$inStore->createUser('helfer', LocalUserDirectory::hashPassword('helfer-passwort-1'), AuthUser::ROLE_OPERATOR, false);
[, $chefCookie] = loginAs($inApp, 'chefin', 'chefin-passwort-1');
[, $helferCookie] = loginAs($inApp, 'helfer', 'helfer-passwort-1');
$chef = [Auth::SESSION_COOKIE => $chefCookie];
$helfer = [Auth::SESSION_COOKIE => $helferCookie];
$chefPage = $inApp->handle('GET', '/posteingang', [], [], [], null, $chef);
$chefCsrf = csrfFrom($chefPage->body);
$helferHome = $inApp->handle('GET', '/konto', [], [], [], null, $helfer);
$helferGet = $inApp->handle('GET', '/posteingang', [], [], [], null, $helfer);
$helferPost = $inApp->handle('POST', '/posteingang', [], ['enabled' => '0', 'csrf_token' => csrfFrom($helferHome->body)], [], null, $helfer);
check(
    $chefPage->status === 200 && str_contains($chefPage->body, '2,0 MB von 8,0 MB belegt (25 %)') && preg_match('/3\d,\d MB/', $chefPage->body) === 1
    && str_contains($chefPage->body, 'Wird nach 90 Tagen gelöscht') && !str_contains($chefPage->body, 'heim')
    && $helferGet->status === 403 && $helferPost->status === 403 && !str_contains($helferHome->body, '/posteingang') && $inApp->inboxActive(),
    'Nur Administratoren sehen die Empfangsseite mit Postfachbelegung und dürfen schalten'
);
$offResp = $inApp->handle('POST', '/posteingang', [], ['enabled' => '0', 'csrf_token' => $chefCsrf], [], null, $chef);
$deliver('paused', $replyMail($mimeText('wartet')));
[$pausedCode, $pausedOut] = $inCli($inCliEnv);
$pausedPreview = $inApp->handle('GET', '/vorlagen', [], [], [], null, $chef)->body;
check(
    $offResp->status === 303 && !$inApp->inboxActive() && $pausedCode === 0 && str_contains($pausedOut, 'ausgeschaltet')
    && $folderHas('INBOX') === ['paused'] && !str_contains($pausedPreview, 'replying to this e-mail'),
    'Ausgeschalteter Admin-Schalter stoppt den Hintergrundlauf'
);
$inCfg->inboxEnabled = false;
$inApp->handle('POST', '/posteingang', [], ['enabled' => '1', 'csrf_token' => $chefCsrf], [], null, $chef);
[$resumedCode, $resumedOut] = $inCli(['INBOX_ENABLED' => '0'] + $inCliEnv);
check($inApp->inboxActive() && $resumedCode === 0 && str_contains($resumedOut, 'zur Prüfung 1') && $folderHas('INBOX') === [], 'Eingeschalteter Admin-Schalter gilt vor [inbox] enabled');
$imapSet(static function (array &$s): void { $s['caps'] = 'MOVE UIDPLUS'; });
$noQuota = $inApp->handle('GET', '/posteingang', ['lang' => 'en'], [], [], null, $chef)->body;
$inCfg->inboxPassword = 'falsch';
$brokenPage = $inApp->handle('GET', '/posteingang', ['lang' => 'de'], [], [], null, $chef);
$inCfg->inboxPassword = 'ge"heim\\1';
check(
    str_contains($noQuota, 'reports no storage quota') && preg_match('/3\d\.\d MB/', $noQuota) === 1 && str_contains($noQuota, 'Turn receipt off')
    && $brokenPage->status === 200 && str_contains($brokenPage->body, 'ließ sich gerade nicht abfragen') && str_contains($brokenPage->body, 'inbox-toggle'),
    'Ohne Kontingent zeigt die Seite gemessene Werte, bei Verbindungsfehler bleibt der Schalter nutzbar'
);

// Retention.
$day = 86400;
$t0 = time();
$processedCount = count($folderHas('QSL-Verarbeitet'));
$reviewCount = count($folderHas('QSL-Pruefen'));
$early = $inApp->processInbox(120, $t0 + 89 * $day);
$inCfg->inboxMaxPerRun = 1;
$deliver('left1', $replyMail($mimeText('eins')));
$deliver('left2', $replyMail($mimeText('zwei')));
$late = $inApp->processInbox(120, $t0 + 91 * $day);
check(
    $early['deleted'] === 0 && $late['deleted'] === $processedCount && $folderHas('QSL-Verarbeitet') === []
    && $folderHas('INBOX') === ['left2'] && count($folderHas('QSL-Pruefen')) === $reviewCount + 1
    && str_contains($late['cleanup'][0] ?? '', "{$processedCount} Mails aus QSL-Verarbeitet gelöscht"),
    'Alte verarbeitete Mails werden gelöscht und protokolliert, Eingang und Prüfordner bleiben unberührt'
);
$inCfg->inboxReviewRetentionDays = 30;
$inCfg->inboxProcessedRetentionDays = 0;
$first = $inApp->processInbox(120, $t0 + 200 * $day);
$imapSet(static function (array &$s): void { $s['caps'] = 'MOVE'; });
$noUidplus = $inApp->processInbox(120, $t0 + 231 * $day);
$imapSet(static function (array &$s): void { $s['caps'] = 'MOVE UIDPLUS'; });
$second = $inApp->processInbox(120, $t0 + 231 * $day);
check(
    $first['deleted'] === 0 && $noUidplus['deleted'] === 0 && str_contains($noUidplus['cleanup'][0] ?? '', 'UIDPLUS')
    && $second['deleted'] === $reviewCount + 2 && $folderHas('QSL-Pruefen') === [],
    'Der Prüfordner wird nur mit eigener Frist geleert'
);
$guard = new QslMail\ImapClient($inCfg);
$guard->connect();
$guard->select('INBOX');
$guarded = false;
try {
    $guard->delete([1]);
} catch (QslMail\ImapError) {
    $guarded = true;
}
$guard->close();
$inDb = new PDO('sqlite:' . $inStore->dataDir . '/qslmail.db');
$deliver('old', $replyMail($mimeText('alt'), ['Auto-Submitted' => 'auto-replied']));
$inCli($inCliEnv);
$inDb->exec('UPDATE inbox_retention SET seen_at = seen_at - ' . (100 * $day));
$inDb = null;
[, $cleanOut] = $inCli($inCliEnv);
check(
    $guarded && str_contains($cleanOut, 'alte Mails gelöscht 1')
    && str_contains((string) file_get_contents($inStore->dataDir . '/posteingang.log'), '1 Mails aus QSL-Verarbeitet gelöscht (älter als 90 Tage)'),
    'Löschen im Eingangsordner ist gesperrt und Löschungen stehen in posteingang.log'
);
$exampleCfg = QslMail\Toml::parse((string) file_get_contents(QSLMAIL_ROOT . '/config.example.toml'))['inbox'];
check($exampleCfg['processed_retention_days'] === 90 && $exampleCfg['review_retention_days'] === 0, 'Beispielkonfiguration nennt die Standardfristen');

// Target folders on servers with a personal namespace.
$nsReset = static function (array $extra) use ($imapSet): void {
    $imapSet(static function (array &$s) use ($extra): void {
        $s = $extra + ['caps' => 'MOVE UIDPLUS NAMESPACE', 'prefix' => 'INBOX.', 'delim' => '.', 'folders' => ['INBOX' => []], 'log' => []] + $s;
    });
};
$inCfg->inboxReviewRetentionDays = 0;
$inCfg->inboxProcessedRetentionDays = 90;
$nsReset([]);
$deliver('ns1', $replyMail($mimeText('weg'), ['Auto-Submitted' => 'auto-replied']));
$inApp->processInbox(120, $t0);
$nsMoved = $folderHas('INBOX.QSL-Verarbeitet') === ['ns1'] && isset($imapState()['folders']['INBOX.QSL-Pruefen']);
$nsPage = $inApp->handle('GET', '/posteingang', [], [], [], null, $chef)->body;
$nsClean = $inApp->processInbox(120, $t0 + 91 * $day);
$creates = array_filter($imapState()['log'], static fn(string $c): bool => str_starts_with($c, 'CREATE'));
check(
    $nsMoved && str_contains($nsPage, 'INBOX.QSL-Verarbeitet') && $nsClean['deleted'] === 1 && count($creates) === 2,
    'Zielordner entstehen im Namensraum INBOX. und werden danach wiederverwendet'
);

$nsEnsure = static function (string $folder) use ($inCfg): string {
    $client = new QslMail\ImapClient($inCfg);
    $client->connect();
    try {
        $client->ensureFolder($folder);
        return $client->actualFolder($folder);
    } catch (QslMail\ImapError $exc) {
        return $exc->getMessage();
    } finally {
        $client->close();
    }
};
$nsReset([]);
$nested = $nsEnsure('INBOX/QSL geprüft');
$nsReset(['caps' => 'MOVE UIDPLUS']);
$oldServer = $nsEnsure('QSL-Verarbeitet');
$again = $nsEnsure('QSL-Verarbeitet');
$nsReset(['caps' => 'MOVE', 'prefix' => '', 'delim' => '/', 'hide_list' => true, 'folders' => ['INBOX' => [], 'QSL fertig' => []]]);
$hidden = $nsEnsure('QSL fertig');
$hiddenCreates = array_filter($imapState()['log'], static fn(string $c): bool => str_starts_with($c, 'CREATE'));
$nsReset(['hide_list' => false]);
check(
    $nested === 'INBOX.QSL geprüft' && $oldServer === 'INBOX.QSL-Verarbeitet' && $again === $oldServer
    && $hidden === 'QSL fertig' && $hiddenCreates === [],
    'Trennzeichen, Umlaute, Leerzeichen und vor LIST verborgene vorhandene Ordner werden berücksichtigt'
);
$nsReset(['deny_create' => true]);
$denied = $nsEnsure('QSL-Verarbeitet');
check(
    str_contains($denied, '"INBOX.QSL-Verarbeitet"') && str_contains($denied, 'NO [NOPERM] Permission denied') && !str_contains($denied, 'inbox@example.org'),
    'Scheitert das Anlegen, nennt der Fehler Ordner und Serverantwort ohne Zugangsdaten'
);

proc_terminate($imapProc);
proc_close($imapProc);

// --- Eigenes QTH im Konto ---
$qthEnv = new Harness(sampleQso());
$qthApp = $qthEnv->app;
$qthApp->auth = new Auth($qthApp->store, Auth::MODE_WAVELOG, null, new WavelogUserDirectory($qthApp->store, $qthEnv->fake));
$qthLogin = static function (string $call, int $id) use ($qthEnv, $qthApp): array {
    $token = 'wl2_' . bin2hex(random_bytes(20));
    $qthEnv->fake->tokenOwners[$token] = ['owner' => $call, 'user_id' => $id, 'scopes' => ['station:read', 'qso:read', 'qso:write', 'lookup:read', 'confirmation:read']];
    $qthEnv->fake->logins[strtolower($call)] = ['password' => 'qth-passwort-123', 'user_id' => $id, 'callsign' => $call];
    $qthEnv->tokenFakes[$token] = new FakeWavelog(qsos: [sampleQso()]);
    [, $cookie] = loginAs($qthApp, $call, 'qth-passwort-123');
    $cookies = [Auth::SESSION_COOKIE => $cookie];
    wlSaveToken($qthApp, $cookies, $token);
    return [$cookies, $qthEnv->tokenFakes[$token], (int) $qthApp->store->accountIdForIdentity('wavelog', (string) $id)];
};
[$qthA, $qthFakeA, $qthIdA] = $qthLogin('DL1QTH', 71);
[$qthB] = $qthLogin('DL2QTH', 72);
$qthFakeA->stations[] = ['id' => 2, 'name' => 'Portabel', 'city' => '', 'active' => false] + $qthFakeA->stations[0];
$qthFakeA->qsos[43] = ['id' => 43, 'station_id' => 2] + sampleQso();
$qthApp->store->useAccount($qthIdA);
$qthApp->store->setSetting('own_qth', 'Altbestand');
$qthGet = static fn(string $path, array $query = [], ?array $who = null): Response => $qthApp->handle('GET', $path, $query, [], [], null, $who ?? $qthA);
$qthCsrf = csrfFrom($qthGet('/konto')->body);
$qthSave = static fn(mixed $value, bool $replace = true, int $station = 1): Response => $qthApp->handle('POST', '/konto/qth', [], ['csrf_token' => $qthCsrf, 'qth_station' => (string) $station, 'qth' => $value] + ($replace ? ['qth_replace' => '1'] : []), [], null, $qthA);
$qthStored = static function (int $station = 1) use ($qthApp, $qthIdA): string {
    $qthApp->store->useAccount($qthIdA);
    return $qthApp->store->stationQths()[$station]['qth'] ?? '';
};
$qthQ = ['station_id' => '1'];
$qthCardQ = $qthQ + ['design' => 'station'];
$qthDesignerValue = static function (int $station = 1) use ($qthGet): string {
    preg_match('#id="designer-config">(.*?)</script>#s', $qthGet('/kartendesigner', ['station_id' => (string) $station, 'design' => 'station'])->body, $m);
    return (string) (json_decode($m[1] ?? '{}', true)['values']['my_qth'] ?? '');
};
$qthRow = static function (int $station) use ($qthGet): string {
    preg_match('#id="qth-station-' . $station . '".*?</form>#s', $qthGet('/konto')->body, $m);
    return trim((string) preg_replace('/\s+/', ' ', strip_tags($m[0] ?? '')));
};
$qthBefore = $qthGet('/vorschau/42/karte', $qthCardQ)->body;
$qthConfirmBefore = $qthGet('/bestaetigen/vorschau/karte', $qthQ)->body;
check($qthDesignerValue() === 'Kelkheim' && $qthDesignerValue(2) === '', 'Ohne eigenes QTH gilt der Wert aus Wavelog, ein alter kontoweiter Eintrag zählt nicht');

$qthSave('Hofheim am Taunus', false);
check(
    $qthStored() === 'Hofheim am Taunus' && $qthDesignerValue() === 'Kelkheim'
    && str_contains($qthRow(1), 'Verwendet wird: Kelkheim (aus Wavelog)')
    && $qthGet('/vorschau/42/karte', $qthCardQ)->body === $qthBefore
    && $qthApp->store->getSetting('own_qth') === null,
    'Ohne ausdrückliches Ersetzen hat das QTH aus Wavelog Vorrang'
);

$qthNoCsrf = $qthApp->handle('POST', '/konto/qth', [], ['qth_station' => '1', 'qth' => 'Fremd'], [], null, $qthA);
$qthUnknown = $qthSave('Fremd', true, 99);
$qthSaved = $qthSave("  Hof\x07heim\tam\r\n Taunus\u{202E} ");
$qthPage = $qthGet('/konto', ['hinweis' => 'qth-gespeichert', 'lang' => 'de'])->body;
$qthPageEn = $qthGet('/konto', ['lang' => 'en'])->body;
$qthGet('/konto', ['lang' => 'de']);
check(
    $qthNoCsrf->status === 403 && $qthUnknown->status === 400 && $qthStored(99) === ''
    && ($qthSaved->headers['Location'] ?? '') === '/konto?hinweis=qth-gespeichert'
    && $qthStored() === 'Hofheim am Taunus'
    && str_contains($qthPage, 'value="Hofheim am Taunus"') && str_contains($qthPage, 'Das QTH für diese Station wurde gespeichert.')
    && str_contains($qthPage, 'Eigenes QTH') && str_contains($qthPage, 'Für jede Stations-ID')
    && str_contains($qthPage, 'Vorrang hat das QTH aus Wavelog, je Stations-ID.')
    && str_contains($qthPageEn, 'Own QTH') && str_contains($qthPageEn, 'for each station ID')
    && str_contains($qthRow(1), 'QTH in Wavelog: Kelkheim') && str_contains($qthRow(1), 'Verwendet wird: Hofheim am Taunus (eigenes QTH)')
    && !str_contains($qthGet('/konto', [], $qthB)->body, 'Hofheim'),
    'Eigenes QTH wird bereinigt je Station gespeichert und neben dem Wavelog-Wert angezeigt'
);
$qthLong = $qthSave(str_repeat('ü', 81));
$qthKept = $qthStored();
$qthMax = $qthSave(str_repeat('ü', 80));
$qthSave('Hofheim am Taunus');
check(
    $qthLong->status === 400 && str_contains($qthLong->body, 'höchstens 80 Zeichen lang') && $qthKept === 'Hofheim am Taunus'
    && $qthMax->status === 303,
    'Ein zu langes QTH wird abgelehnt, 80 Zeichen sind erlaubt'
);

$qthUntouched = $qthDesignerValue(2);
$qthSave('Feldberg', false, 2);
$qthOverview = $qthGet('/', $qthQ)->body;
check(
    $qthUntouched === ''
    && $qthDesignerValue(1) === 'Hofheim am Taunus' && $qthDesignerValue(2) === 'Feldberg'
    && str_contains($qthOverview, 'DO4XY Kelkheim · Hofheim am Taunus') && str_contains($qthOverview, 'Portabel · Feldberg')
    && str_contains($qthRow(2), 'QTH in Wavelog: nicht hinterlegt') && str_contains($qthRow(2), 'Verwendet wird: Feldberg (eigenes QTH)'),
    'Zwei Stations-IDs haben verschiedene QTHs, ein fehlendes Wavelog-QTH wird ergänzt'
);

$qthAfter = $qthGet('/vorschau/42/karte', $qthCardQ)->body;
$qthDesignerAfter = $qthGet('/kartendesigner/karte', $qthCardQ + ['qso_id' => '42'])->body;
$qthConfirmAfter = $qthGet('/bestaetigen/vorschau/karte', $qthQ)->body;
$qthFakeA->stations[0]['city'] = 'Hofheim am Taunus';
$qthSave('');
$qthExpected = $qthGet('/vorschau/42/karte', $qthCardQ)->body;
$qthDesignerExpected = $qthGet('/kartendesigner/karte', $qthCardQ + ['qso_id' => '42'])->body;
$qthConfirmExpected = $qthGet('/bestaetigen/vorschau/karte', $qthQ)->body;
$qthFakeA->stations[0]['city'] = 'Kelkheim';
$qthSave('Hofheim am Taunus');
check(
    str_contains($qthGet('/kartendesign', $qthQ)->body, '· Hofheim am Taunus')
    && str_contains($qthGet('/vorlagen', $qthQ)->body, 'Hofheim am Taunus')
    && $qthAfter !== $qthBefore && $qthAfter === $qthExpected
    && $qthDesignerAfter === $qthDesignerExpected
    && $qthConfirmAfter !== $qthConfirmBefore && $qthConfirmAfter === $qthConfirmExpected
    && !str_contains($qthGet('/', $qthQ, $qthB)->body, 'Hofheim'),
    'Eigenes QTH gilt in Designer, E-Mail-Vorlagen und Kartenvorschauen dieser Station'
);

$qthApp->store->useAccount($qthIdA);
$qthFixed = QslMail\CardLayout::normalize(['elements' => [['id' => 't1', 'type' => 'text', 'text' => 'Fester Ort', 'x' => 0.1, 'y' => 0.2, 'w' => 0.5, 'size' => 12]]]);
$qthApp->store->saveLayout('station:1', $qthFixed);
$qthApp->store->saveMailTemplate(null, 'QTH', 'QTH', 'Aus {{station_ort}} {{bestaetigungslink}}', true, 'pse');
$qthApp->handle('POST', '/senden', [], withDesign(['csrf_token' => $qthCsrf, 'station_id' => '1', 'qso_id' => ['42']], 'station'), [], null, $qthA);
$qthApp->handle('POST', '/senden', [], withDesign(['csrf_token' => $qthCsrf, 'station_id' => '2', 'qso_id' => ['43']], 'station'), [], null, $qthA);
$qthApp->store->useAccount($qthIdA);
check(
    str_contains($qthEnv->sent[0]['text'] ?? '', 'Aus Hofheim am Taunus')
    && str_contains($qthEnv->sent[1]['text'] ?? '', 'Aus Feldberg')
    && ($qthApp->store->getLayout('station:1')['elements'][0]['text'] ?? '') === 'Fester Ort',
    'Verschickte Mails nutzen das QTH ihrer Station, freier Text im Layout bleibt unverändert'
);

$qthCleared = $qthSave('   ');
$qthFakeA->stations[1]['city'] = 'Königstein';
check(
    ($qthCleared->headers['Location'] ?? '') === '/konto?hinweis=qth-entfernt'
    && $qthStored() === '' && str_contains($qthGet('/', $qthQ)->body, '· Kelkheim')
    && $qthStored(2) === 'Feldberg' && str_contains($qthRow(2), 'Verwendet wird: Königstein (aus Wavelog)'),
    'Ein leeres eigenes QTH oder ein später in Wavelog ergänztes QTH führt zurück zum Wavelog-Wert'
);
$qthFakeA->stationFailure = 500;
check(str_contains($qthGet('/konto')->body, 'konnten nicht aus Wavelog geladen werden'), 'Kontoseite bleibt erreichbar, wenn Wavelog keine Stationen liefert');
$qthFakeA->stationFailure = null;

// --- Sprachauswahl im Menü ---
$langInMenu = static fn(string $html): bool => substr_count($html, 'class="lang-switch') === 1
    && preg_match('#<details class="dropdown" data-nav-menu>.*<li class="nav-lang-item">\s*<div class="lang-switch nav-lang".*</details>#s', $html) === 1;
$langInHeader = static fn(string $html): bool => substr_count($html, 'class="lang-switch') === 1
    && str_contains($html, '<nav class="lang-switch"') && !str_contains($html, 'data-nav-menu');
$langMenuOk = true;
foreach (['/', '/erhaltene-karten', '/vorlagen', '/kartendesign', '/kartendesigner', '/protokoll', '/handbuch', '/konto', '/benutzer'] as $langPath) {
    $langMenuOk = $langMenuOk && $langInMenu($qthGet($langPath, $qthQ)->body);
}
$langMenuHtml = $qthGet('/protokoll', $qthQ + ['lang' => 'en'])->body;
$qthGet('/konto', ['lang' => 'de']);
check(
    $langMenuOk
    && preg_match('#href="/konto\?station_id=1">.*?</li>\s*<li class="nav-lang-item">.*nav-logout-form#s', $langMenuHtml) === 1
    && str_contains($langMenuHtml, 'href="/protokoll?station_id=1&amp;lang=en" lang="en" hreflang="en" class="active" aria-current="true"')
    && str_contains($langMenuHtml, '<span class="nav-lang-label" aria-hidden="true">Language</span>')
    && $langInMenu((new Harness(sampleQso()))->app->handle('GET', '/', $qthQ)->body),
    'Sprachauswahl steht einmal im Menü unter Konto, auch im Betrieb ohne Anmeldung'
);
check(
    $langInHeader($qthApp->handle('GET', '/anmelden')->body)
    && $langInHeader($qthApp->handle('POST', '/konto/qth')->body)
    && $langInHeader($qthGet('/cookies')->body)
    && $langInHeader($qthGet('/vorschau/42', $qthQ)->body),
    'Ohne Anmeldung und auf Seiten ohne Menü bleibt die Sprachauswahl in der Kopfzeile'
);

// --- Eigene Kopien geänderter Standardkarten und Voreinstellung ---
$dcEnv = new Harness(sampleQso());
$dcApp = $dcEnv->app;
$dcStore = $dcApp->store;
$dcApp->auth = new Auth($dcStore, Auth::MODE_WAVELOG, null, new WavelogUserDirectory($dcStore, $dcEnv->fake));
$dcUsers = [];
foreach (['admin' => ['DO4XY', 1], 'user' => ['DL2USR', 82], 'other' => ['DL3USR', 83]] as $dcName => [$dcCall, $dcRef]) {
    $dcToken = 'wl2_' . bin2hex(random_bytes(20));
    $dcEnv->fake->tokenOwners[$dcToken] = ['owner' => $dcCall, 'user_id' => $dcRef, 'scopes' => ['station:read', 'qso:read', 'qso:write', 'lookup:read', 'confirmation:read']];
    $dcEnv->fake->logins[strtolower($dcCall)] = ['password' => 'karten-passwort-123', 'user_id' => $dcRef, 'callsign' => $dcCall];
    $dcFake = $dcEnv->tokenFakes[$dcToken] = new FakeWavelog(qsos: [sampleQso()]);
    $dcFake->stations[] = ['id' => 2, 'name' => 'Portabel', 'active' => false] + $dcFake->stations[0];
    $dcFake->qsos[43] = ['id' => 43, 'station_id' => 2] + sampleQso();
    [, $dcCookie] = loginAs($dcApp, $dcCall, 'karten-passwort-123');
    $dcCookies = [Auth::SESSION_COOKIE => $dcCookie];
    wlSaveToken($dcApp, $dcCookies, $dcToken);
    $dcUsers[$dcName] = [
        'cookies' => $dcCookies,
        'id' => (int) $dcStore->accountIdForIdentity('wavelog', (string) $dcRef),
        'csrf' => csrfFrom($dcApp->handle('GET', '/konto', [], [], [], null, $dcCookies)->body),
    ];
}
$dcGet = static fn(string $path, array $query = [], string $who = 'user'): Response => $dcApp->handle('GET', $path, $query, [], [], null, $dcUsers[$who]['cookies']);
$dcPost = static fn(string $path, array $post, string $who = 'user', array $files = []): string => urldecode((string) ($dcApp->handle('POST', $path, [], $post + ['csrf_token' => $dcUsers[$who]['csrf'], 'station_id' => '1'], $files, null, $dcUsers[$who]['cookies'])->headers['Location'] ?? ''));
$dcAs = static function (string $who = 'user') use ($dcStore, $dcUsers): Store {
    $dcStore->useAccount($dcUsers[$who]['id']);
    return $dcStore;
};
$dcLayout = static fn(string $text, float $y = 0.2): array => ['elements' => [['id' => 't1', 'type' => 'text', 'text' => $text, 'x' => 0.1, 'y' => $y, 'w' => 0.6, 'size' => 20, 'color' => '#ff0000']]];
$dcSave = static fn(string $design, string $text, string $station = '1', string $who = 'user'): string => $dcPost('/kartendesigner/speichern', ['design' => $design, 'station_id' => $station, 'layout' => json_encode($dcLayout($text))], $who);
$dcGroup = static function (string $html, string $group): string {
    preg_match('#id="design-group-' . $group . '">(.*?)(?=<h3 class="design-group-title"|</section>)#s', $html, $m);
    return $m[1] ?? '';
};
$dcSelected = static function (string $html): string {
    preg_match('#<option value="([^"]*)" data-image-url="[^"]*" data-name="[^"]*" selected>#', $html, $m);
    return $m[1] ?? '';
};
$dcPage = static fn(string $station = '1', string $who = 'user'): string => $dcGet('/kartendesign', ['station_id' => $station], $who)->body;
$dcHome = static fn(string $station = '1', string $who = 'user'): string => $dcGet('/', ['station_id' => $station], $who)->body;
$dcPreview = static fn(string $design, string $station = '1'): string => $dcGet('/vorschau/' . ($station === '1' ? '42' : '43') . '/karte', ['station_id' => $station, 'design' => $design])->body;
$dcImage = imagecreatetruecolor(592, 420);
imagefilledrectangle($dcImage, 0, 0, 591, 419, imagecolorallocate($dcImage, 230, 240, 250));
ob_start();
imagepng($dcImage);
$dcPng = (string) ob_get_clean();
$dcBlank = (string) $dcStore->addDesign(Store::DESIGN_BLANK, 'Leuchtturm', $dcPng);
$dcKey = 'd:' . $dcBlank;
$dcSave($dcBlank, 'Admin', '1', 'admin');
$dcOriginal = $dcPreview($dcBlank);
$dcOriginal2 = $dcPreview($dcBlank, '2');
$dcBefore = $dcPage();

$dcSave($dcBlank, 'Meine Kopie');
$dcAfter = $dcPage();
$dcOwnGroup = $dcGroup($dcAfter, 'own');
$dcQ = ['design' => $dcBlank, 'station_id' => '1'];
$dcCopyImage = $dcGet('/kartendesign/bild', $dcQ + ['kopie' => '1']);
$dcRawImage = $dcGet('/kartendesign/bild', $dcQ);
check(
    !str_contains($dcBefore, 'design-copy') && !str_contains($dcPage('1', 'admin'), 'design-copy')
    && str_contains($dcOwnGroup, 'data-design-key="' . $dcBlank . '"')
    && str_contains($dcOwnGroup, 'Geänderte Standardkarte')
    && str_contains($dcOwnGroup, 'Eigene Kopie der Standardkarte „Leuchtturm“ mit geändertem Layout')
    && preg_match('#Gilt für Station DO4XY · [^<]+ \(ID 1\)#', $dcOwnGroup) === 1
    && !str_contains($dcGroup($dcAfter, 'shared'), 'data-design-key="' . $dcBlank . '"')
    && str_contains($dcGroup($dcPage('2'), 'shared'), 'data-design-key="' . $dcBlank . '"')
    && !str_contains($dcPage('1', 'other'), 'design-copy'),
    'Geänderte Standardkarte steht als markierte Kopie mit Station unter den eigenen Designs'
);
check(
    $dcCopyImage->status === 200 && $dcCopyImage->body !== $dcRawImage->body
    && $dcGet('/kartendesign/bild', $dcQ + ['kopie' => '1'], 'other')->body === $dcRawImage->body
    && $dcPreview($dcBlank) !== $dcOriginal && $dcPreview($dcBlank, '2') === $dcOriginal2
    && preg_match('#<optgroup label="Eigene Designs">\s*<option value="' . $dcBlank . '"[^>]*>Leuchtturm \(geänderte Kopie\)</option>#', $dcHome()) === 1,
    'Die Kopie gilt nur für ihre Station und steht auch in der Versandauswahl bei den eigenen Designs'
);
$dcEn = $dcGet('/kartendesign', ['station_id' => '1', 'lang' => 'en'])->body;
$dcGet('/kartendesign', ['lang' => 'de']);
check(
    str_contains($dcEn, 'Changed standard card') && str_contains($dcEn, 'Applies to station DO4XY')
    && str_contains($dcEn, 'Delete copy') && str_contains($dcEn, 'Set as default'),
    'Kopien und Voreinstellung sind auch auf Englisch beschriftet'
);

$dcSave($dcBlank, 'Zweite Kopie', '2');
$dcPost('/kartendesigner/logo', ['design' => $dcBlank], 'user', ['logo' => uploadFile($dcPng, 'logo.png')]);
$dcLogo = $dcStore->logoPath($dcUsers['user']['id'], $dcKey . '@1');
$dcHadLogo = is_file($dcLogo) && $dcGet('/kartendesigner/logo', $dcQ)->status === 200 && $dcGet('/kartendesigner/logo', ['design' => $dcBlank, 'station_id' => '2'])->status === 404;
$dcForeignDelete = $dcPost('/kartendesign/kopie-loeschen', ['design' => $dcBlank], 'other');
$dcAdminDelete = $dcPost('/kartendesign/kopie-loeschen', ['design' => $dcBlank], 'admin');
$dcDeleted = $dcPost('/kartendesign/kopie-loeschen', ['design' => $dcBlank]);
$dcShared = $dcStore->getSharedLayout($dcKey);
check(
    $dcHadLogo && !is_file($dcLogo)
    && str_contains($dcForeignDelete, 'error=') && str_contains($dcAdminDelete, 'error=')
    && str_contains($dcDeleted, 'Eigene Kopie von „Leuchtturm“ gelöscht')
    && $dcAs()->getLayout($dcKey . '@1') === null
    && ($dcAs()->getLayout($dcKey . '@2')['elements'][0]['text'] ?? '') === 'Zweite Kopie'
    && ($dcShared['elements'][0]['text'] ?? '') === 'Admin'
    && $dcStore->getDesign((int) $dcBlank)['removed_at'] === null
    && $dcPreview($dcBlank) === $dcOriginal
    && str_contains($dcGroup($dcPage(), 'shared'), 'data-design-key="' . $dcBlank . '"'),
    'Kopie löschen stellt die Standardkarte nur für diese Station wieder her; die Admin-Karte bleibt'
);

$dcStationOriginal = $dcPreview('station');
$dcSave('station', 'Station geändert');
$dcStationCopy = str_contains($dcGroup($dcPage(), 'own'), 'data-design-key="station"');
$dcPost('/kartendesign/kopie-loeschen', ['design' => 'station']);
check(
    $dcStationCopy && $dcAs()->getLayout('station:1') === null && $dcPreview('station') === $dcStationOriginal,
    'Auch die geänderte Stationskarte erscheint als löschbare Kopie'
);

$dcAs()->clearLayout($dcKey . '@2');
$dcAs()->saveLayout($dcKey, QslMail\CardLayout::normalize($dcLayout('Altbestand')));
$dcAs()->saveLogo($dcUsers['user']['id'], $dcKey, $dcPng);
$dcLegacyBoth = str_contains($dcPage(), 'design-copy') && str_contains($dcPage('2'), 'design-copy');
$dcPost('/kartendesign/kopie-loeschen', ['design' => $dcBlank]);
check(
    $dcLegacyBoth && $dcAs()->getLayout($dcKey) === null && $dcAs()->getLayout($dcKey . '@1') === null
    && ($dcAs()->getLayout($dcKey . '@2')['elements'][0]['text'] ?? '') === 'Altbestand'
    && is_file($dcStore->logoPath($dcUsers['user']['id'], $dcKey . '@2'))
    && $dcPreview($dcBlank) === $dcOriginal,
    'Eine ältere kontoweite Kopie bleibt beim Löschen für eine Station den anderen Stationen erhalten'
);

$dcOwn = (string) $dcAs()->addDesign(Store::DESIGN_OWN, 'Privatkarte', $dcPng);
$dcAs()->setSetting(Store::designChoiceSetting(1), 'station');
$dcNoDefault = $dcHome();
$dcForeignDefault = $dcPost('/kartendesign/vorgabe', ['design' => $dcOwn], 'other');
$dcNoStation = $dcPost('/kartendesign/vorgabe', ['design' => $dcOwn, 'station_id' => '0']);
$dcSet = $dcPost('/kartendesign/vorgabe', ['design' => $dcOwn]);
$dcWithDefault = $dcHome();
check(
    $dcSelected($dcNoDefault) === 'station' && str_contains($dcNoDefault, 'Vorausgewählt ist das zuletzt genutzte Design')
    && str_contains($dcForeignDefault, 'error=') && str_contains($dcNoStation, 'error=')
    && $dcAs('other')->defaultDesign(1) === null && $dcAs()->defaultDesign(2) === null
    && str_contains($dcSet, '„Privatkarte“ ist jetzt die Voreinstellung')
    && $dcAs()->defaultDesign(1) === ['key' => $dcOwn, 'name' => 'Privatkarte', 'available' => true]
    && $dcSelected($dcWithDefault) === $dcOwn
    && str_contains($dcWithDefault, 'Vorausgewählt ist die für diese Station festgelegte Voreinstellung')
    && str_contains($dcWithDefault, 'id="send-design-confirmed" required>')
    && str_contains($dcPage(), 'Voreinstellung für den Versand') && str_contains($dcPage(), 'Voreinstellung aufheben'),
    'Die gewählte Voreinstellung wird beim Versand vorausgewählt; ohne sie gilt das bisherige Verhalten'
);
$dcPost('/senden', withDesign(['qso_id' => ['42']], 'station'));
check(
    count($dcEnv->sent) === 1 && $dcSelected($dcHome()) === $dcOwn
    && $dcGet('/design/1')->body === $dcGet('/kartendesign/bild', ['design' => $dcOwn, 'station_id' => '1'])->body,
    'Die Voreinstellung bleibt auch nach einem Versand mit einer anderen Karte bestehen'
);
$dcPost('/kartendesign/entfernen', ['design_id' => $dcOwn]);
$dcGoneHome = $dcHome();
$dcGonePage = $dcPage();
$dcGone = $dcAs()->defaultDesign(1);
$dcDismissed = $dcPost('/kartendesign/vorgabe', ['design' => '', 'zurueck' => 'uebersicht']);
check(
    str_starts_with($dcDismissed, '/?station_id=1&notice=') &&
    $dcGone === ['key' => $dcOwn, 'name' => 'Privatkarte', 'available' => false]
    && $dcSelected($dcGoneHome) === 'station'
    && str_contains($dcGoneHome, 'Die voreingestellte Karte „Privatkarte“ wurde gelöscht')
    && str_contains($dcGonePage, 'id="default-design-missing"')
    && $dcAs()->defaultDesign(1) === null && !str_contains($dcHome(), 'default-design-missing'),
    'Nach dem Löschen der voreingestellten Karte gilt wieder das bisherige Verhalten mit Hinweis'
);

$dcSave($dcBlank, 'Vorgabe-Kopie');
$dcPost('/kartendesign/vorgabe', ['design' => $dcBlank]);
$dcPost('/kartendesign/kopie-loeschen', ['design' => $dcBlank]);
check(
    ($dcAs()->defaultDesign(1)['available'] ?? null) === false && $dcSelected($dcHome()) === 'station'
    && str_contains($dcHome(), '„Leuchtturm“ wurde gelöscht'),
    'Wird die als Voreinstellung gewählte Kopie gelöscht, greift ebenfalls der Rückfall'
);

$dcPost('/kartendesign/vorgabe', ['design' => $dcBlank, 'station_id' => '2']);
$dcPost('/kartendesign/vorgabe', ['design' => $dcBlank]);
$dcPost('/kartendesign/entfernen', ['design_id' => $dcBlank], 'admin');
$dcMoved = $dcAs()->defaultDesign(2);
check(
    $dcMoved !== null && $dcMoved['available'] && $dcMoved['key'] !== $dcBlank
    && ($dcAs()->getLayout('d:' . $dcMoved['key'])['elements'][0]['text'] ?? '') === 'Altbestand'
    && is_file($dcStore->logoPath($dcUsers['user']['id'], 'd:' . $dcMoved['key']))
    && $dcSelected($dcHome('2')) === $dcMoved['key']
    && ($dcAs()->defaultDesign(1)['available'] ?? null) === false,
    'Entfernt ein Admin die Standardkarte, folgt die Voreinstellung der erhaltenen Kopie dieser Station'
);

// --- QSL-Anfragen über /request ---
$rqEnv = new Harness(sampleQso());
$rqApp = $rqEnv->app;
$rqStore = $rqApp->store;
$rqApp->auth = new Auth($rqStore, Auth::MODE_WAVELOG, null, new WavelogUserDirectory($rqStore, $rqEnv->fake));
$rqUsers = [];
foreach (['admin' => ['DO4XY', 1, 'DO4XY'], 'user' => ['DL5NEU', 91, 'DL5NEU']] as $rqName => [$rqCall, $rqRef]) {
    $rqTok = 'wl2_' . bin2hex(random_bytes(20));
    $rqEnv->fake->tokenOwners[$rqTok] = ['owner' => $rqCall, 'user_id' => $rqRef, 'scopes' => ['station:read', 'qso:read', 'qso:write', 'lookup:read', 'confirmation:read']];
    $rqEnv->fake->logins[strtolower($rqCall)] = ['password' => 'anfrage-passwort-1', 'user_id' => $rqRef, 'callsign' => $rqCall];
    $rqFake = $rqEnv->tokenFakes[$rqTok] = new FakeWavelog(qsos: [sampleQso()]);
    $rqFake->stations[0]['callsign'] = $rqCall;
    $rqFake->stations[] = ['id' => 2, 'callsign' => 'DL0CLB', 'active' => false] + $rqFake->stations[0];
    if ($rqName === 'admin') {
        array_pop($rqFake->stations);
    }
    foreach ([43 => [1, '2026-06-02 23:55:00'], 44 => [1, '2026-06-05 10:00:00'], 45 => [2, '2026-06-06 10:00:00'], 46 => [1, '2026-06-07 10:00:00'], 47 => [1, '2026-06-08 10:00:00']] as $rqId => [$rqSt, $rqAt]) {
        $rqFake->qsos[$rqId] = ['id' => $rqId, 'station_id' => $rqSt, 'qso_date' => $rqAt] + sampleQso();
    }
    [, $rqCookie] = loginAs($rqApp, $rqCall, 'anfrage-passwort-1');
    $rqCookies = [Auth::SESSION_COOKIE => $rqCookie];
    wlSaveToken($rqApp, $rqCookies, $rqTok);
    $rqUsers[$rqName] = ['c' => $rqCookies, 'fake' => $rqFake, 'id' => (int) $rqStore->accountIdForIdentity('wavelog', (string) $rqRef),
        'csrf' => csrfFrom($rqApp->handle('GET', '/anfragen', [], [], [], null, $rqCookies)->body)];
}
$rqIp = 0;
$rqForm = ['call' => 'dl1abc', 'target' => 'DL5NEU', 'date' => '2026-06-01', 'time' => '14:15', 'freq' => '14,21', 'mode' => 'ssb', 'rst' => '57', 'email' => 'gast@example.org'];
$rqAsk = static function (array $over = [], ?string $ip = null) use ($rqApp, $rqForm, &$rqIp): Response {
    $rqApp->clientIp = $ip ?? '192.0.2.' . ++$rqIp;
    return $rqApp->handle('POST', '/request', ['lang' => 'de'], $over + $rqForm);
};
$rqPath = static fn(Response $r): string => (string) parse_url($r->headers['Location'] ?? '', PHP_URL_PATH);
$rqGet = static fn(string $path, string $lang = 'de'): Response => $rqApp->handle('GET', $path, ['lang' => $lang]);
$rqSend = static fn(string $path, ?string $img = null): Response => $rqApp->handle('POST', $path, ['lang' => 'de'], [], $img === null ? [] : ['card' => uploadFile($img, 'meine.png')]);
$rqOp = static fn(string $who, string $path): Response => $rqApp->handle('GET', $path, [], [], [], null, $rqUsers[$who]['c']);
$rqAct = static fn(string $who, string $action, array $post = []): Response => $rqApp->handle('POST', '/anfragen/' . $action, [], $post + ['csrf_token' => $rqUsers[$who]['csrf']], [], null, $rqUsers[$who]['c']);
$rqAs = static function (string $who = 'user') use ($rqStore, $rqUsers): Store { $rqStore->useAccount($rqUsers[$who]['id']); return $rqStore; };
$rqDb = new PDO('sqlite:' . $rqStore->dataDir . '/qslmail.db');
$rqReset = static fn() => $rqDb->exec('DELETE FROM request_limits');
$rqU = $rqUsers['user']['fake'];

$rqLangOk = true;
$rqKeys = array_keys(QslMail\RequestI18n::messages('en'));
foreach (array_keys(QslMail\ConfirmI18n::LANGUAGES) as $rqL) {
    $rqM = QslMail\RequestI18n::messages($rqL);
    $rqBody = $rqGet('/request', $rqL)->body;
    $rqLangOk = $rqLangOk && array_keys($rqM) === $rqKeys && ($rqL === 'en' || $rqM['intro'] !== QslMail\RequestI18n::messages('en')['intro'])
        && str_contains($rqBody, htmlspecialchars($rqM['check'], ENT_QUOTES)) && substr_count($rqBody, 'hreflang=') === count(QslMail\ConfirmI18n::LANGUAGES)
        && str_contains($rqM['sent'], '%s') && str_contains($rqM['queued'], '%s') && str_contains($rqM['invalid'], '%s');
}
check($rqLangOk && str_contains($rqApp->handle('GET', '/request', [], [], [], 'fr-FR')->body, 'Vérifier le QSO'), '/request ist ohne Anmeldung in allen Sprachen von /bestaetigen erreichbar');
check(
    !str_contains($rqGet('/request')->body, 'class="header-user"') && !str_contains($rqGet('/request')->body, 'fa-user')
    && str_contains($rqGet('/request')->body, 'class="auth-brand"')
    && str_contains($rqGet('/request')->body, 'class="brand-logo auth-brand-logo" src="/app-logo"')
    && str_contains($rqGet('/request')->body, 'class="auth-brand-name">QSL-Mail</p>')
    && strpos($rqGet('/request')->body, 'class="auth-brand"') < strpos($rqGet('/request')->body, 'id="request-form"'),
    'Öffentliche Anfrageseite zeigt weder fa-user noch Rufzeichen im Header, Logo und Name stehen über dem Formular'
);

$rqCallsBefore = $rqU->stationCalls;
$rqIncomplete = true;
foreach (array_keys($rqForm) as $rqField) {
    $rqR = $rqAsk([$rqField => '']);
    $rqIncomplete = $rqIncomplete && $rqR->status === 422 && str_contains($rqR->body, 'Bitte füllen Sie alle Felder aus.');
}
check($rqIncomplete && $rqAsk(['email' => 'a@b.c,d@e.f'])->status === 422 && $rqAsk(['date' => '2026-02-30'])->status === 422
    && $rqAsk(['freq' => '9.0'])->status === 422 && $rqAsk(['call' => ['x']])->status === 422
    && $rqU->stationCalls === $rqCallsBefore && $rqU->searchCalls === 0, 'Unvollständige oder ungültige Anfragen fragen Wavelog nicht ab');

$rqMissTime = $rqAsk(['time' => '14:21']);
$rqMissUser = $rqAsk(['target' => 'DL9NIX']);
$rqMissBand = $rqAsk(['freq' => '7.1']);
$rqMissMode = $rqAsk(['mode' => 'CW']);
$rqMissCall = $rqAsk(['call' => 'DL1ABD']);
$rqErr = static fn(Response $r): string => preg_match('#id="request-miss">(.*?)</div>#', $r->body, $m) ? $m[1] : '';
check($rqErr($rqMissTime) !== '' && $rqErr($rqMissTime) === $rqErr($rqMissUser) && $rqErr($rqMissBand) !== '' && $rqErr($rqMissMode) !== '' && $rqErr($rqMissCall) !== ''
    && $rqEnv->sent === [], 'Abweichungen bei Zeit, Nutzer, Band, Betriebsart oder Rufzeichen ergeben dieselbe Meldung ohne Mail');
$rqReset();

[$rqIn] = QslMail\QslRequest::validate($rqForm);
$rqD = static fn(array $q, int $tol = 15): ?int => QslMail\QslRequest::distance($rqIn, $q + sampleQso(), $tol);
check($rqD([]) === 600 && $rqD(['qso_date' => '2026-06-01 14:00:30']) === 900 && $rqD(['qso_date' => '2026-06-01 13:59:00']) === null
    && $rqD([], 5) === null && $rqD(['freq' => '', 'band' => '20m']) === 600 && $rqD(['freq' => '', 'band' => '', 'mode' => '', 'submode' => '']) === 600
    && $rqD(['band' => '', 'freq' => '7100000']) === null && $rqD(['mode' => 'MFSK', 'submode' => 'FT4']) === null
    && QslMail\QslRequest::parseFrequency('14200')['band'] === '20m' && QslMail\QslRequest::parseFrequency('40m')['band'] === '40m'
    && QslMail\QslRequest::parseFrequency('1296')['band'] === '23cm' && QslMail\QslRequest::modeGroup('FT8') === QslMail\QslRequest::modeGroup('MFSK'),
    'Abgleich nutzt Zeittoleranz, Band und Betriebsartgruppe; fehlende Logfelder und RST zählen nicht');

$rqHttp = new RecordingHttpClient();
(new WavelogClient('https://wavelog.test', 'wl2_test', $rqHttp))->findQsos(3, 'DL1ABC', '2026-06-01', '2026-06-02');
$rqUrl = urldecode((string) end($rqHttp->calls)['url']);
check(str_contains($rqUrl, 'station_id=3') && str_contains($rqUrl, 'callsign=DL1ABC') && str_contains($rqUrl, 'qso_since=2026-06-01') && str_contains($rqUrl, 'qso_until=2026-06-02'), 'Wavelog wird gezielt nach Rufzeichen und Zeitraum gefragt');

$rqImg = pngBytes(592, 420);
$rqDesign = $rqAs()->addDesign(Store::DESIGN_OWN, 'Vorgabe Neu', $rqImg);
$rqAs()->setDefaultDesign(1, (string) $rqDesign, 'Vorgabe Neu');
$rqAs()->setSetting(Store::designChoiceSetting(1), 'station');
$rqHit = $rqAsk();
$rqTicket = $rqPath($rqHit);
$rqSecond = $rqPath($rqAsk(['email' => 'zweiter@example.org']));
$rqHitPage = $rqGet($rqTicket)->body;
check($rqHit->status === 303 && str_contains($rqHitPage, 'QSL-Karte per E-Mail anfordern') && str_contains($rqHitPage, 'id="confirm-drop"')
    && str_contains($rqHitPage, 'href="' . $rqTicket . '?lang=ja"') && !str_contains($rqHitPage, '14:05') && $rqEnv->sent === []
    && str_contains($rqGet($rqTicket, 'en')->body, 'Request QSL card by email'), 'Treffer zeigt Anfrageknopf und Upload, versendet aber noch nichts');

$rqBad = $rqSend($rqTicket, 'kein bild');
check($rqBad->status === 422 && str_contains($rqBad->body, 'kein gültiges Bild') && $rqEnv->sent === [], 'Ungültiger Upload wird nach den bestehenden Bildregeln abgelehnt');
$rqUpload = pngBytes(300, 200);
$rqDone = $rqSend($rqTicket, $rqUpload);
$rqRec = $rqAs()->latestByQso(42) ?? [];
check($rqDone->status === 303 && count($rqEnv->sent) === 1 && str_contains(json_encode($rqEnv->sent[0]['to']), 'gast@example.org')
    && (int) ($rqRec['design_id'] ?? 0) === $rqDesign && file_get_contents($rqStore->uploadPath((string) ($rqRec['upload_name'] ?? ''))) === $rqUpload
    && ($rqU->qsos[42]['qsl_rcvd'] ?? '') === 'Y' && ($rqU->qsos[42]['qsl_sent'] ?? '') === 'Y' && $rqUsers['admin']['fake']->patches === []
    && str_contains($rqGet($rqTicket)->body, 'wurde an gast@example.org gesendet') && str_contains($rqOp('user', '/erhaltene-karten')->body, 'DL1ABC'),
    'Automatik sendet die Voreinstellung des Nutzers und ordnet die Gegenkarte dem QSO zu');
$rqSend($rqTicket);
check(str_contains($rqSend($rqSecond)->body, 'bereits eine Anfrage') && str_contains($rqAsk()->body, 'bereits eine Anfrage') && count($rqEnv->sent) === 1, 'Je QSO wird nur eine Anfrage angenommen');

$rqAct('user', 'automatik');
$rqT2 = $rqPath($rqAsk(['date' => '2026-06-03', 'time' => '00:05']));
$rqSend($rqT2, $rqUpload);
$rqOpen = $rqAs()->qslRequests(true);
$rqOpenId = (string) ($rqOpen[0]['id'] ?? 0);
$rqList = $rqOp('user', '/anfragen')->body;
check(count($rqEnv->sent) === 1 && count($rqOpen) === 1 && $rqOpen[0]['qso_id'] === 43 && str_contains($rqGet($rqT2)->body, 'weitergeleitet')
    && str_contains($rqOp('user', '/')->body, 'id="pending-requests"') && str_contains($rqList, 'Freigeben und senden') && str_contains($rqList, 'RST 57')
    && !str_contains($rqList, 'id="requests-admin"') && $rqOp('user', "/anfragen/{$rqOpenId}/karte")->body === $rqUpload
    && $rqAs()->getSetting('request_auto') === '0' && $rqAs('admin')->getSetting('request_auto') === null,
    'Ohne Automatik wartet die Anfrage sichtbar beim Nutzer, auch über Mitternacht gefunden');
check($rqOp('admin', "/anfragen/{$rqOpenId}/karte")->status === 404 && str_contains($rqAct('admin', 'senden', ['id' => $rqOpenId, 'design' => 'station'])->headers['Location'], 'gone')
    && $rqApp->handle('GET', '/anfragen')->status === 303 && count($rqEnv->sent) === 1, 'Fremde Konten sehen und bearbeiten die Anfrage nicht');
$rqAct('user', 'senden', ['id' => $rqOpenId, 'design' => 'station']);
$rqAct('user', 'senden', ['id' => $rqOpenId, 'design' => 'station']);
check(count($rqEnv->sent) === 2 && !empty($rqAs()->latestByQso(43)['upload_name']) && $rqAs()->countPendingQslRequests() === 0 && (glob($rqStore->uploadDir . '/anfrage-*') ?: []) === [], 'Freigabe sendet einmal und übernimmt die Gegenkarte');
$rqReset();
$rqSend($rqPath($rqAsk(['target' => 'DL0CLB', 'date' => '2026-06-06', 'time' => '10:00'])));
$rqRej = $rqAs()->qslRequests(true)[0] ?? ['id' => 0, 'station_id' => 0];
$rqAct('user', 'ablehnen', ['id' => (string) $rqRej['id']]);
check($rqRej['station_id'] === 2 && ($rqAs()->qslRequest($rqRej['id'])['status'] ?? '') === 'rejected' && count($rqEnv->sent) === 2, 'Abweichendes Stationsrufzeichen wird gefunden und Ablehnen sendet nichts');

$rqAct('user', 'automatik', ['enabled' => '1']);
$rqAs()->createSend(44, 1, 'DL1ABC', 'alt@example.org', 'qso', $rqImg, sampleQso());
$rqSend($rqPath($rqAsk(['date' => '2026-06-05', 'time' => '10:00'])));
check(count($rqEnv->sent) === 2 && ($rqAs()->qslRequests(true)[0]['reason'] ?? '') === 'already', 'Bereits versendete QSOs gehen auch mit Automatik in die Freigabe');
$rqMailer = $rqApp->mailer;
$rqApp->mailer = new SmtpMailer($rqApp->config, static function (array $m): void { throw new RuntimeException('smtp down'); });
$rqT4 = $rqPath($rqAsk(['date' => '2026-06-07', 'time' => '10:00']));
$rqSend($rqT4);
$rqApp->mailer = $rqMailer;
check(($rqStore->qslRequestByToken(basename($rqT4))['reason'] ?? '') === 'failed' && str_contains($rqGet($rqT4)->body, 'weitergeleitet'), 'Fehlgeschlagener automatischer Versand landet in der Freigabe');

$rqT5 = $rqPath($rqAsk(['date' => '2026-06-08', 'time' => '10:00']));
$rqDb->exec("UPDATE qsl_requests SET created_at = 0 WHERE qso_id = 47");
$rqU->stationFailure = 500;
$rqDown = $rqAsk(['date' => '2026-06-08', 'time' => '10:00']);
$rqU->stationFailure = null;
check($rqSend($rqT5)->status === 404 && $rqGet('/request/unbekannt')->status === 404 && $rqDown->status === 503 && !str_contains($rqDown->body, 'token'), 'Abgelaufene Treffer und Wavelog-Fehler werden sauber abgefangen');

$rqReset();
$rqLimited = 0;
for ($i = 0; $i < 11; $i++) {
    $rqLimited = $rqAsk(['call' => 'DL' . $i . 'ZZ'], '2001:db8::' . ($i + 1))->status;
}
$rqPair = 0;
for ($i = 0; $i < 11; $i++) {
    $rqPair = $rqAsk(['time' => '03:00'])->status;
}
check($rqLimited === 429 && $rqPair === 429 && !str_contains(json_encode($rqDb->query('SELECT bucket FROM request_limits')->fetchAll()), 'DL5NEU'), 'Prüfungen sind je IP und je Rufzeichenpaar begrenzt');
$rqReset();

$rqT6 = $rqPath($rqAsk(['date' => '2026-06-08', 'time' => '10:00']));
check($rqAct('user', 'system', ['tolerance' => '5'])->status === 403 && $rqApp->requestsEnabled() && $rqApp->requestTolerance() === 15
    && str_contains($rqAct('admin', 'system', ['enabled' => '1', 'tolerance' => '500'])->headers['Location'], 'bad_tolerance'), 'Nur Administratoren ändern Systemschalter und Toleranz');
$rqAct('admin', 'system', ['enabled' => '1', 'tolerance' => '30']);
check($rqApp->requestTolerance() === 30 && $rqAsk(['date' => '2026-06-08', 'time' => '10:25'])->status === 303, 'Die eingestellte Zeittoleranz gilt beim Abgleich');
$rqAct('admin', 'system', ['tolerance' => '30']);
check(str_contains($rqGet('/request')->body, 'derzeit nicht möglich') && !str_contains($rqGet('/request')->body, 'request-form')
    && $rqAsk()->status === 403 && $rqSend($rqT6)->status === 403 && count($rqEnv->sent) === 2
    && str_contains($rqOp('user', '/anfragen')->body, 'für das ganze System ausgeschaltet'), 'Abgeschaltete Funktion sperrt /request für alle');

$ltPages = static fn(string $l): array => [$rqGet('/anmelden', $l)->body, $rqGet('/bestaetigen/unbekannt', $l)->body, $rqGet('/request', $l)->body];
$ltHas = static function (string $l, string $needle) use ($ltPages): array { return array_map(static fn(string $b): bool => str_contains($b, $needle), $ltPages($l)); };
$ltYes = [true, true, true];
$ltNo = [false, false, false];
$ltDe = 'href="https://do4xy.de/qsl-mail-landingpage/"';
$ltEn = 'href="https://do4xy.de/qsl-mail-landingpage/en.html"';
check($ltHas('de', $ltDe) === $ltYes && $ltHas('de', 'QSL-Mail entdecken') === $ltYes && $ltHas('en', $ltEn) === $ltYes && $ltHas('en', 'Discover QSL-Mail') === $ltYes, 'Landingpage-Hinweis ist auf allen drei Seiten an und folgt der Sprache');
$ltLangOk = true;
foreach (array_keys(QslMail\ConfirmI18n::LANGUAGES) as $ltLang) {
    $ltCta = htmlspecialchars(QslMail\LandingTeaser::TEXTS[$ltLang][2] ?? 'fehlt', ENT_QUOTES);
    $ltLangOk = $ltLangOk && array_slice($ltHas($ltLang, $ltCta), 1) === [true, true] && array_slice($ltHas($ltLang, $ltLang === 'de' ? $ltDe : $ltEn), 1) === [true, true];
}
check($ltLangOk, 'Landingpage-Hinweis gibt es in allen Sprachen der öffentlichen Seiten');
check($rqAct('user', 'teaser', ['url' => ''])->status === 403 && !str_contains($rqOp('user', '/anfragen')->body, 'landing-teaser-admin') && str_contains($rqOp('admin', '/anfragen')->body, 'landing-teaser-admin') && $ltHas('de', $ltDe) === $ltYes, 'Nur Administratoren stellen den Landingpage-Hinweis ein');
$rqAct('admin', 'teaser', ['url' => 'https://example.org/info/?a=1']);
check($ltHas('de', 'landing-teaser-link') === $ltNo, 'Ein Schalter blendet den Landingpage-Hinweis auf allen drei Seiten aus');
$rqAct('admin', 'teaser', ['enabled' => '1', 'url' => 'https://example.org/info/?a=1']);
check($ltHas('de', 'href="https://example.org/info/?a=1"') === $ltYes && $ltHas('en', 'href="https://example.org/info/en.html?a=1"') === $ltYes, 'Die geänderte Ziel-URL gilt auf allen drei Seiten');
$ltBad = true;
foreach (['javascript:alert(1)', 'ftp://example.org/', 'https://user@example.org/', '/relativ'] as $ltUrl) {
    $ltBad = $ltBad && str_contains($rqAct('admin', 'teaser', ['url' => $ltUrl])->headers['Location'] ?? '', 'bad_teaser_url');
}
check($ltBad && $ltHas('de', 'https://example.org/info/') === $ltYes
    && QslMail\LandingTeaser::target('https://example.org', 'fr') === 'https://example.org/en.html'
    && QslMail\LandingTeaser::target('https://example.org/x/index.html', 'en') === 'https://example.org/x/en.html'
    && QslMail\LandingTeaser::target('https://example.org/about.html', 'en') === 'https://example.org/about.html', 'Ungültige Ziel-URLs werden abgelehnt');
$rqAct('admin', 'teaser', ['enabled' => '1', 'url' => '']);
check($ltHas('de', $ltDe) === $ltYes, 'Leere Ziel-URL stellt die Vorgabe wieder her');

$ltImg = $rqApp->handle('GET', '/static/teaser-karten.webp');
check($ltHas('de', 'src="/static/teaser-karten.webp"') === $ltYes && $ltImg->status === 200 && ($ltImg->headers['Content-Type'] ?? '') === 'image/webp'
    && (getimagesizefromstring($ltImg->body)['mime'] ?? '') === 'image/webp', 'Die Kartengrafik des Landingpage-Hinweises ist ohne Anmeldung abrufbar');
preg_match('#/\* Fixed colours on purpose.*?(?=\.landing-teaser-url \{)#s', (string) file_get_contents(QSLMAIL_ROOT . '/public/static/app.css'), $ltCss);
$ltCss = $ltCss[0] ?? '';
$ltLum = static function (string $hex): float {
    $c = array_map(static fn(string $p): float => ($v = hexdec($p) / 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, str_split($hex, 2));
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$ltRatio = static fn(string $a, string $b): float => (max($ltLum($a), $ltLum($b)) + 0.05) / (min($ltLum($a), $ltLum($b)) + 0.05);
preg_match('/\.landing-teaser-link:active \{[^}]*?color: #(\w{6});\s*background-color: #(\w{6});\s*background-image: ([^;]+);/', $ltCss, $ltBox);
preg_match('/\.landing-teaser-text \{ color: #(\w{6});/', $ltCss, $ltText);
preg_match('/\.landing-teaser-cta \{[^}]*?color: #(\w{6});\s*background-color: #(\w{6});/', $ltCss, $ltBtn);
preg_match('/:focus-visible \.landing-teaser-cta \{ color: #(\w{6}); background-color: #(\w{6});/', $ltCss, $ltHover);
preg_match_all('/#(\w{6})/', $ltBox[3] ?? '', $ltStops);
$ltMin = 21.0;
foreach (array_merge([$ltBox[2] ?? '000000'], $ltStops[1]) as $ltBg) {
    $ltMin = min($ltMin, $ltRatio($ltBox[1] ?? '000000', $ltBg), $ltRatio($ltText[1] ?? '000000', $ltBg));
}
$ltMin = min($ltMin, $ltRatio($ltBtn[1] ?? '000000', $ltBtn[2] ?? '000000'), $ltRatio($ltHover[1] ?? '000000', $ltHover[2] ?? '000000'));
check($ltMin >= 4.5 && $ltStops[1] !== [] && !str_contains($ltCss, 'var(--qsl-') && str_contains($ltCss, 'a.landing-teaser-link:visited'), 'Landingpage-Hinweis hat in jedem Theme mindestens 4,5:1 Kontrast');

$rqSolo = new Harness(sampleQso());
check(str_contains($confirm->body, 'class="landing-teaser-link"'), 'Gültige Bestätigungsseite zeigt den Landingpage-Hinweis');
$rqSoloHit = $rqPath($rqSolo->app->handle('POST', '/request', [], ['target' => 'DO4XY'] + $rqForm));
$rqSolo->app->handle('POST', $rqSoloHit);
check(count($rqSolo->sent) === 1, 'QSL-Anfragen funktionieren auch im Betrieb ohne Anmeldung');
$rqStore->purgeAccount($rqUsers['user']['id']);
check((int) $rqDb->query('SELECT COUNT(*) FROM qsl_requests')->fetchColumn() === 0, 'Beim Löschen des Kontos verschwinden seine Anfragen');
$rqDb = null;

// --- PSE QSL und TNX QSL schließen sich aus; Dankesmail für Anfragen mit Upload ---
$txEnv = new Harness(sampleQso());
$txApp = $txEnv->app;
$txStore = $txApp->store;
foreach ([43, 44, 45] as $txId) {
    $txEnv->fake->qsos[$txId] = ['id' => $txId, 'qso_date' => '2026-06-0' . ($txId - 40) . ' 14:05:00'] + sampleQso();
}
$txCfg = $txApp->config;
$txCfg->inboxEnabled = true;
$txCfg->inboxReplyAddr = 'inbox@example.org';
$txCfg->inboxHost = '127.0.0.1';
$txCfg->inboxPort = 1;
$txCfg->inboxSecurity = 'none';
$txCfg->inboxUsername = 'inbox@example.org';
$txCfg->inboxPassword = 'x';
$txBase = Cards::toPng((string) file_get_contents(testCardPath()));
$txMarks = static fn(string $png): array => [boxChangedPixels($txBase, $png, [48, 948, 73, 972]) > 10, boxChangedPixels($txBase, $png, [205, 948, 230, 972]) > 10];
$txTicks = static function (int $id) use ($txStore): array { $o = $txStore->cardOptions($id) ?? []; return [$o['pse_qsl'] ?? null, $o['tnx_qsl'] ?? null]; };

$txApp->handle('POST', '/kartenfelder', [], ['ajax' => '1', 'card_present' => ['45' => '1'], 'pse_qsl' => ['45' => '1'], 'tnx_qsl' => ['45' => '1']]);
$txBoth = $txTicks(45);
$txApp->handle('POST', '/kartenfelder', [], ['pse_qsl' => ['45' => '1']]);
$txOnlyPse = $txTicks(45);
$txApp->handle('POST', '/kartenfelder', [], ['tnx_qsl' => ['45' => '1']]);
check($txBoth === [false, true] && $txOnlyPse === [true, false] && $txTicks(45) === [false, true], 'Speichern lässt nur eines der Häkchen PSE QSL und TNX QSL zu');
$txDb = new PDO('sqlite:' . $txStore->dataDir . '/qslmail.db');
$txDb->exec('UPDATE card_options SET pse_qsl = 1, tnx_qsl = 1 WHERE qso_id = 45');
$txDb = null;
$txPage = $txApp->handle('GET', '/')->body;
$txRaw = ['pse_qsl' => true, 'tnx_qsl' => true] + \QslMail\MailTemplates::sampleFields();
check(str_contains($txPage, 'name="pse_qsl[45]" value="1">') && str_contains($txPage, 'name="tnx_qsl[45]" value="1" checked')
    && str_contains($txPage, 'other.checked = false')
    && $txMarks(Cards::renderBytes($txBase, $txRaw)) === [false, true]
    && CardLayout::values($txRaw)['pse_qsl'] === '' && \QslMail\MailTemplates::variablesFromFields($txRaw, '')['{{pse_tnx}}'] === 'TNX QSL'
    && Mapping::cardFields(['qsl_rcvd' => 'Y'] + sampleQso(), [], ['pse_qsl' => true])['tnx_qsl'] === false,
    'Früher doppelt gespeicherte Häkchen ergeben überall nur TNX QSL');
$txApp->handle('POST', '/senden', [], withDesign(['station_id' => '1', 'qso_id' => ['45'], 'card_present' => ['45' => '1'], 'pse_qsl' => ['45' => '1'], 'tnx_qsl' => ['45' => '1']]));
check(count($txEnv->sent) === 1 && $txMarks($txEnv->sent[0]['attachment']) === [false, true] && $txTicks(45) === [false, true]
    && !str_contains($txEnv->sent[0]['text'], '/bestaetigen/')
    && !str_contains($txEnv->sent[0]['text'], 'upload')
    && !str_contains(strtolower($txEnv->sent[0]['text']), 'confirm receipt'),
    'Manueller Versand mit beiden Häkchen sendet nur TNX QSL ohne Bestätigung und ohne Upload');

$txAsk = static function (string $date, ?string $img) use ($txApp, $rqForm): void {
    $hit = $txApp->handle('POST', '/request', [], ['target' => 'DO4XY', 'date' => $date, 'time' => '14:05'] + $rqForm);
    $txApp->handle('POST', (string) parse_url($hit->headers['Location'] ?? '', PHP_URL_PATH), [], [], $img === null ? [] : ['card' => uploadFile($img, 'foto.png')]);
};
$txIsThanks = static fn(array $m): bool => str_contains($m['text'] ?? '', 'thank you for the QSO') && str_contains($m['text'] ?? '', 'no further reply is needed')
    && !str_contains($m['text'], '/bestaetigen/') && !str_contains($m['text'], 'EIGENE VORLAGE') && !str_contains($m['text'], 'Antwort auf diese E-Mail') && !str_contains($m['text'], 'replying to this e-mail') && !isset($m['reply_to']);
$txStore->saveMailTemplate(null, 'Eigene', 'Eigen', 'EIGENE VORLAGE {{bestaetigungslink}}', true, 'pse');
$txStore->saveCardOptions(42, true, false, 'Gruß');
$txStore->saveCardOptions(43, true, false, '');
$txAsk('2026-06-01', pngBytes(300, 200));
$txAuto = $txEnv->sent[1] ?? [];
check($txApp->inboxActive() && $txIsThanks($txAuto) && $txMarks($txAuto['attachment']) === [false, true]
    && $txTicks(42) === [false, true] && $txStore->cardOptions(42)['comment'] === 'Gruß', 'Automatische Antwort auf Anfrage mit Upload nutzt TNX QSL und den Dankestext');
$txApp->handle('POST', '/anfragen/automatik');
$txAsk('2026-06-03', pngBytes(300, 200));
$txAsk('2026-06-04', null);
$txList = $txApp->handle('GET', '/anfragen')->body;
check(substr_count($txList, 'request-tnx-hint') === 1 && str_contains($txApp->handle('GET', '/anfragen', ['lang' => 'en'])->body, 'will be sent with TNX QSL'), 'Freigabeseite weist bei Upload auf TNX QSL hin');
foreach ($txStore->qslRequests(true) as $txReq) {
    $txApp->handle('POST', '/anfragen/senden', [], ['id' => (string) $txReq['id'], 'design' => '1']);
}
$txByDay = [];
foreach (array_slice($txEnv->sent, 2) as $txMail) {
    $txByDay[$txIsThanks($txMail) ? 'thanks' : 'usual'] = $txMail;
}
check(isset($txByDay['thanks'], $txByDay['usual']) && str_contains($txByDay['thanks']['text'], '2026-06-03') && $txMarks($txByDay['thanks']['attachment']) === [false, true]
    && str_contains($txByDay['usual']['text'], 'EIGENE VORLAGE') && !str_contains($txByDay['usual']['text'], 'Antwort auf diese E-Mail') && !str_contains($txByDay['usual']['text'], 'replying to this e-mail') && $txMarks($txByDay['usual']['attachment']) === [true, false],
    'Freigabe mit Upload nutzt TNX QSL und Dankestext, ohne Upload bleibt die übliche Vorlage');
check(str_contains(\QslMail\MailTemplates::thanksTemplate(['body' => '{{qsl_karte}}'])['body'], '{{qsl_card}}')
    && str_contains($txApp->handle('GET', '/vorlagen')->body, 'QSL-Anfragen mit hochgeladener Karte')
    && str_contains($txApp->handle('GET', '/vorlagen', ['lang' => 'en'])->body, 'QSL requests with an uploaded card')
    && str_contains($txApp->handle('GET', '/vorlagen')->body, 'thanks-body-editor'), 'Vorlagenseite zeigt den bearbeitbaren Dankestext');

$syncOffData = tempDir();
$syncOffConfig = new Config(
    wavelogUrl: '',
    wavelogToken: '',
    publicBaseUrl: 'http://testserver',
    dataDir: $syncOffData,
    defaultDesign: testCardPath(),
    authMode: 'local',
    cardsDir: $syncOffData . '/karten',
);
$syncOffStore = new Store($syncOffConfig->dataDir, $syncOffConfig->cardsDir);
$syncOffApp = new Application(
    $syncOffConfig,
    null,
    new SmtpMailer($syncOffConfig, static function (array $message): void {
    }),
    static fn(): ?string => null,
    static fn(): ?string => null,
    $syncOffStore,
);
$syncOffStore->createUser('chef', LocalUserDirectory::hashPassword('chef-passwort-1'), AuthUser::ROLE_ADMIN, false);
$syncOffStore->createUser('funk', LocalUserDirectory::hashPassword('funk-passwort-1'), AuthUser::ROLE_OPERATOR, false);
[, $syncChefCookie] = loginAs($syncOffApp, 'chef', 'chef-passwort-1');
[, $syncFunkCookie] = loginAs($syncOffApp, 'funk', 'funk-passwort-1');
$syncChefCookies = [Auth::SESSION_COOKIE => (string) $syncChefCookie];
$syncFunkCookies = [Auth::SESSION_COOKIE => (string) $syncFunkCookie];
$syncChefHome = $syncOffApp->handle('GET', '/', [], [], [], null, $syncChefCookies);
$syncFunkHome = $syncOffApp->handle('GET', '/', [], [], [], null, $syncFunkCookies);
$syncChefAccount = $syncOffApp->handle('GET', '/konto', [], [], [], null, $syncChefCookies);
$syncFunkAccount = $syncOffApp->handle('GET', '/konto', [], [], [], null, $syncFunkCookies);
$syncChefCsrf = csrfFrom($syncChefAccount->body);
$syncFunkCsrf = csrfFrom($syncFunkAccount->body);
check(
    $syncChefHome->status === 200
    && str_contains($syncChefHome->body, 'Für dieses Konto ist noch kein Wavelog-API-Token hinterlegt. Bitte unter „Konto“ den persönlichen Token eintragen oder Synchronisation ausschalten.')
    && !str_contains($syncChefHome->body, 'class="sync-off-logo"')
    && $syncFunkHome->status === 200
    && str_contains($syncFunkHome->body, 'Für dieses Konto ist noch kein Wavelog-API-Token hinterlegt. Bitte unter „Konto“ den persönlichen Token eintragen.')
    && !str_contains($syncFunkHome->body, 'oder Synchronisation ausschalten')
    && str_contains($syncChefAccount->body, '>Sync deaktivieren</button>')
    && str_contains($syncChefAccount->body, 'action="/konto/sync"')
    && !str_contains($syncFunkAccount->body, '>Sync deaktivieren</button>')
    && !str_contains($syncChefHome->body, 'wl2_'),
    'Ohne Token sieht der Administrator den Hinweis mit Synchronisation ausschalten; normale Benutzer behalten den bisherigen Hinweis'
);
$syncFunkToggle = $syncOffApp->handle('POST', '/konto/sync', [], ['csrf_token' => $syncFunkCsrf, 'sync' => 'aus'], [], null, $syncFunkCookies);
$syncChefOff = $syncOffApp->handle('POST', '/konto/sync', [], ['csrf_token' => $syncChefCsrf, 'sync' => 'aus'], [], null, $syncChefCookies);
$syncChefAccountOff = $syncOffApp->handle('GET', '/konto', ['hinweis' => 'sync-aus'], [], [], null, $syncChefCookies);
$syncFunkAccountId = (int) $syncOffStore->accountIdForIdentity('local', (string) $syncOffStore->getUserByUsername('funk')['id']);
$syncOffStore->useAccount($syncFunkAccountId);
$syncSend = $syncOffStore->createSend(91, 1, 'DL9AAA', 'dl9aaa@example.org', 'qso', pngBytes(), sampleQso());
$syncOffStore->saveUpload((string) $syncSend['token'], 'karte.png', pngBytes(40, 30));
$syncTicket = $syncOffStore->createQslRequest(1, sampleQso() + ['id' => 92], ['email' => 'dl9bbb@example.org']);
$syncReq = $syncOffStore->qslRequestByToken($syncTicket);
if (is_array($syncReq)) {
    $syncOffStore->moveQslRequest((int) $syncReq['id'], QslMail\QslRequest::STATUS_MATCHED, QslMail\QslRequest::STATUS_PENDING, ['submitted_at' => time()]);
}
$syncChefStats = $syncOffApp->handle('GET', '/', ['zeitraum' => 'gesamt'], [], [], null, $syncChefCookies);
$syncChefDay = $syncOffApp->handle('GET', '/', ['zeitraum' => 'tag'], [], [], null, $syncChefCookies);
$syncChefMonth = $syncOffApp->handle('GET', '/', ['zeitraum' => 'monat'], [], [], null, $syncChefCookies);
$syncChefYear = $syncOffApp->handle('GET', '/', ['zeitraum' => 'jahr'], [], [], null, $syncChefCookies);
$syncStored = $syncOffStore->adminOverviewStats();
check(
    $syncFunkToggle->status === 403
    && ($syncChefOff->headers['Location'] ?? '') === '/konto?hinweis=sync-aus'
    && str_contains($syncChefAccountOff->body, '>Sync aktivieren</button>')
    && !str_contains($syncChefAccountOff->body, '>Sync deaktivieren</button>')
    && str_contains($syncChefAccountOff->body, 'Die Synchronisation für dieses Administratorkonto ist ausgeschaltet.')
    && $syncChefStats->status === 200
    && str_contains($syncChefStats->body, 'class="sync-off-logo"')
    && str_contains($syncChefStats->body, 'src="/app-logo"')
    && str_contains($syncChefStats->body, 'Synchronisation deaktiviert')
    && str_contains($syncChefStats->body, 'id="admin-statistik"')
    && str_contains($syncChefStats->body, 'Benutzer')
    && str_contains($syncChefStats->body, 'QSLs verschickt')
    && str_contains($syncChefStats->body, 'QSLs erhalten')
    && str_contains($syncChefStats->body, 'Requests')
    && str_contains($syncChefStats->body, 'Top User')
    && str_contains($syncChefStats->body, 'zeitraum=tag')
    && str_contains($syncChefStats->body, 'zeitraum=monat')
    && str_contains($syncChefStats->body, 'zeitraum=jahr')
    && str_contains($syncChefStats->body, 'zeitraum=gesamt')
    && str_contains($syncChefStats->body, 'class="page-help"')
    && !str_contains($syncChefStats->body, 'id="qso-form"')
    && !str_contains($syncChefStats->body, 'noch kein Wavelog-API-Token')
    && !str_contains($syncChefStats->body, 'wl2_')
    && str_contains($syncChefDay->body, 'stats-periods')
    && str_contains($syncChefDay->body, 'class="active"')
    && $syncStored['gesamt']['users'] === 2
    && $syncStored['gesamt']['sent'] === 1
    && $syncStored['gesamt']['received'] === 1
    && $syncStored['gesamt']['requests'] === 1
    && $syncStored['tag']['requests'] === 1
    && $syncStored['monat']['requests'] === 1
    && $syncStored['jahr']['requests'] === 1
    && $syncStored['tag']['users'] === 2
    && $syncStored['tag']['sent'] === 1
    && $syncStored['tag']['received'] === 1
    && ($syncStored['gesamt']['top_user']['name'] ?? '') === 'funk'
    && str_contains($syncChefStats->body, '>2<')
    && str_contains($syncChefStats->body, 'funk')
    && str_contains($syncChefDay->body, '<h3>Requests</h3>')
    && str_contains($syncChefDay->body, '<p class="stats-value">1</p>')
    && str_contains($syncChefMonth->body, 'Monat')
    && str_contains($syncChefYear->body, 'Jahr'),
    'Sync deaktivieren zeigt Logo, Hinweis und lokale Statistik; normale Benutzer dürfen den Schalter nicht nutzen'
);
$syncChefDesignOff = $syncOffApp->handle('GET', '/kartendesign', [], [], [], null, $syncChefCookies);
$syncChefDesignerOff = $syncOffApp->handle('GET', '/kartendesigner', [], [], [], null, $syncChefCookies);
$syncChefPreviewOff = $syncOffApp->handle('GET', '/vorschau/42', ['station_id' => '1'], [], [], null, $syncChefCookies);
$syncFunkDesign = $syncOffApp->handle('GET', '/kartendesign', [], [], [], null, $syncFunkCookies);
check(
    $syncChefDesignOff->status === 200
    && !str_contains($syncChefDesignOff->body, 'noch kein Wavelog-API-Token')
    && !str_contains($syncChefDesignOff->body, 'oder Synchronisation ausschalten')
    && !str_contains($syncChefDesignOff->body, 'Erst unter <a href="/konto">Konto</a> den Token hinterlegen')
    && $syncChefDesignerOff->status === 200
    && !str_contains($syncChefDesignerOff->body, 'noch kein Wavelog-API-Token')
    && $syncChefPreviewOff->status === 200
    && !str_contains($syncChefPreviewOff->body, 'noch kein Wavelog-API-Token')
    && str_contains($syncChefPreviewOff->body, 'Synchronisation deaktiviert')
    && $syncFunkDesign->status === 200
    && str_contains($syncFunkDesign->body, 'noch kein Wavelog-API-Token hinterlegt'),
    'Bei ausgeschalteter Synchronisation fehlt der Token-Hinweis auf Kartendesign und weiteren Seiten; ohne Sync-Schalter bleibt er'
);
$syncChefOn = $syncOffApp->handle('POST', '/konto/sync', [], ['csrf_token' => $syncChefCsrf, 'sync' => 'an'], [], null, $syncChefCookies);
$syncChefHomeOn = $syncOffApp->handle('GET', '/', [], [], [], null, $syncChefCookies);
$syncChefDesignOn = $syncOffApp->handle('GET', '/kartendesign', [], [], [], null, $syncChefCookies);
check(
    ($syncChefOn->headers['Location'] ?? '') === '/konto?hinweis=sync-an'
    && str_contains($syncChefHomeOn->body, 'oder Synchronisation ausschalten')
    && !str_contains($syncChefHomeOn->body, 'class="sync-off-logo"')
    && !str_contains($syncChefHomeOn->body, 'id="admin-statistik"')
    && str_contains($syncChefDesignOn->body, 'Für dieses Konto ist noch kein Wavelog-API-Token hinterlegt. Bitte unter „Konto“ den persönlichen Token eintragen oder Synchronisation ausschalten.')
    && str_contains($syncChefDesignOn->body, 'Erst unter <a href="/konto">Konto</a> den Token hinterlegen'),
    'Sync aktivieren holt ohne Token wieder den Administrationshinweis statt der Statistik'
);

$syncOn = new Harness(sampleQso());
$syncOn->app->auth = new Auth($syncOn->app->store, Auth::MODE_LOCAL);
$syncOn->app->store->createUser('chef', LocalUserDirectory::hashPassword('chef-passwort-1'), AuthUser::ROLE_ADMIN, false);
[, $syncOnCookie] = loginAs($syncOn->app, 'chef', 'chef-passwort-1');
$syncOnCookies = [Auth::SESSION_COOKIE => (string) $syncOnCookie];
$syncOnHome = $syncOn->app->handle('GET', '/', ['station_id' => '1'], [], [], null, $syncOnCookies);
$syncOnCsrf = csrfFrom($syncOn->app->handle('GET', '/konto', [], [], [], null, $syncOnCookies)->body);
$syncOn->app->handle('POST', '/konto/sync', [], ['csrf_token' => $syncOnCsrf, 'sync' => 'aus'], [], null, $syncOnCookies);
$syncOnOff = $syncOn->app->handle('GET', '/', ['station_id' => '1'], [], [], null, $syncOnCookies);
$syncOn->app->handle('POST', '/konto/sync', [], ['csrf_token' => $syncOnCsrf, 'sync' => 'an'], [], null, $syncOnCookies);
$syncOnBack = $syncOn->app->handle('GET', '/', ['station_id' => '1'], [], [], null, $syncOnCookies);
check(
    str_contains($syncOnHome->body, 'DL1ABC') && str_contains($syncOnHome->body, 'id="qso-form"')
    && str_contains($syncOnOff->body, 'class="sync-off-text">Synchronisation deaktiviert') && !str_contains($syncOnOff->body, 'DL1ABC')
    && str_contains($syncOnBack->body, 'DL1ABC') && str_contains($syncOnBack->body, 'id="qso-form"')
    && !str_contains($syncOnBack->body, 'class="sync-off-logo"')
    && !str_contains($syncOnOff->body, 'wl2_test'),
    'Mit nutzbarem Token stellt Sync aktivieren die QSO-Tabelle wieder her'
);

$mailAppEnv = new Harness(sampleQso());
$mailApp = $mailAppEnv->app;
$mailApp->auth = new Auth($mailApp->store, Auth::MODE_LOCAL);
$mailAdminId = $mailApp->store->createUser('mailchef', LocalUserDirectory::hashPassword('mail-admin-pw1'), AuthUser::ROLE_ADMIN, false);
$mailOpId = $mailApp->store->createUser('mailop', LocalUserDirectory::hashPassword('mail-op-pass1'), AuthUser::ROLE_OPERATOR, false);
$mailLoginPage = $mailApp->handle('GET', '/anmelden');
check(
    str_contains($mailLoginPage->body, 'Passwort vergessen')
    && str_contains($mailLoginPage->body, '/passwort-vergessen'),
    'Im lokalen Anmeldemodus zeigt die Anmeldeseite Passwort vergessen'
);
[, $mailAdminCookie] = loginAs($mailApp, 'mailchef', 'mail-admin-pw1');
$mailAdminCookies = [Auth::SESSION_COOKIE => (string) $mailAdminCookie];
$mailAccount = $mailApp->handle('GET', '/konto', [], [], [], null, $mailAdminCookies);
$mailUsers = $mailApp->handle('GET', '/benutzer', [], [], [], null, $mailAdminCookies);
check(
    str_contains($mailAccount->body, 'E-Mail-Adresse')
    && str_contains($mailAccount->body, 'Wavelog-API-Token')
    && substr_count($mailAccount->body, 'class="auth-field-icon"') >= 5
    && str_contains($mailAccount->body, 'name="email"')
    && str_contains($mailAccount->body, 'name="wavelog_token"')
    && str_contains($mailUsers->body, 'Benutzername')
    && str_contains($mailUsers->body, 'Startpasswort')
    && substr_count($mailUsers->body, 'class="auth-field-icon"') >= 3,
    'Konto und Benutzerverwaltung zeigen Feldicons bei E-Mail, Passwort, Token und Benutzername'
);
$mailCsrf = csrfFrom($mailAccount->body);
check(
    $mailAccount->status === 200
    && str_contains($mailAccount->body, 'account-page')
    && str_contains($mailAccount->body, 'account-split')
    && str_contains($mailAccount->body, 'name="email"')
    && str_contains($mailAccount->body, 'Keine Mail')
    && str_contains($mailAccount->body, 'Sofort')
    && str_contains($mailAccount->body, 'Einmal pro Tag')
    && str_contains($mailAccount->body, 'id="konto-email"')
    && str_contains($mailAccount->body, 'account-split')
    && str_contains($mailAccount->body, 'class="help-tip"')
    && str_contains($mailAccount->body, 'Für Passwort-Reset und optionale QSL-Hinweise.')
    && str_contains($mailAccount->body, 'Die Adresse gilt für dieses Konto.'),
    'Konto zeigt E-Mail und Hinweiswahl im zweispaltigen Abschnitt'
);
$mailSave = $mailApp->handle('POST', '/konto/email', [], [
    'csrf_token' => $mailCsrf, 'email' => 'chef@example.org', 'notify_mode' => Store::NOTIFY_NONE,
], [], null, $mailAdminCookies);
$mailSaved = $mailApp->handle('GET', '/konto', [], [], [], null, $mailAdminCookies);
check(
    ($mailSave->headers['Location'] ?? '') === '/konto?hinweis=email-gespeichert'
    && str_contains($mailSaved->body, 'value="chef@example.org"')
    && $mailApp->store->accountContact()['email'] === 'chef@example.org',
    'E-Mail-Adresse lässt sich unter Konto speichern'
);
$mailBad = $mailApp->handle('POST', '/konto/email', [], [
    'csrf_token' => $mailCsrf, 'email' => 'keine-adresse', 'notify_mode' => Store::NOTIFY_NONE,
], [], null, $mailAdminCookies);
check(($mailBad->headers['Location'] ?? '') === '/konto?fehler=email', 'Ungültige E-Mail-Adresse wird abgelehnt');

[, $mailOpCookie] = loginAs($mailApp, 'mailop', 'mail-op-pass1');
$mailOpCookies = [Auth::SESSION_COOKIE => (string) $mailOpCookie];
$mailOpCsrf = csrfFrom($mailApp->handle('GET', '/konto', [], [], [], null, $mailOpCookies)->body);
$mailApp->handle('POST', '/konto/email', [], [
    'csrf_token' => $mailOpCsrf, 'email' => 'op@example.org', 'notify_mode' => Store::NOTIFY_IMMEDIATE,
], [], null, $mailOpCookies);
$mailUsers = $mailApp->handle('GET', '/benutzer', [], [], [], null, $mailAdminCookies);
$mailAdminCsrf = csrfFrom($mailUsers->body);
check(str_contains($mailUsers->body, 'Passwort zurücksetzen'), 'Benutzerverwaltung behält das Zurücksetzen durch den Administrator');
$mailAdminReset = $mailApp->handle('POST', '/benutzer/passwort', [], [
    'csrf_token' => $mailAdminCsrf, 'user_id' => $mailOpId, 'password' => 'admin-reset-pw1', 'password_repeat' => 'admin-reset-pw1',
], [], null, $mailAdminCookies);
[$mailOpAfterAdmin] = loginAs($mailApp, 'mailop', 'admin-reset-pw1');
check(
    ($mailAdminReset->headers['Location'] ?? '') === '/benutzer?hinweis=passwort'
    && ($mailOpAfterAdmin->headers['Location'] ?? '') === '/konto'
    && !str_contains(json_encode($mailApp->store->listAuthLog(20)), 'admin-reset-pw1'),
    'Admin-Reset setzt weiter ein Startpasswort, ohne das Passwort ins Protokoll zu schreiben'
);

$mailApp->handle('POST', '/abmelden', [], ['csrf_token' => $mailAdminCsrf], [], null, $mailAdminCookies);
$forgotForm = $mailApp->handle('GET', '/passwort-vergessen');
$forgotCsrf = (string) setCookieValue($forgotForm, Auth::LOGIN_CSRF_COOKIE);
$sentBeforeForgot = count($mailAppEnv->sent);
$forgotUnknown = $mailApp->handle('POST', '/passwort-vergessen', [], [
    'csrf_token' => $forgotCsrf, 'username' => 'niemand-da',
], [], null, [Auth::LOGIN_CSRF_COOKIE => $forgotCsrf]);
$forgotNoMailUser = $mailApp->store->createUser('ohnepost', LocalUserDirectory::hashPassword('ohne-post-pw1'), AuthUser::ROLE_OPERATOR, false);
$forgotNoMail = $mailApp->handle('POST', '/passwort-vergessen', [], [
    'csrf_token' => $forgotCsrf, 'username' => 'ohnepost',
], [], null, [Auth::LOGIN_CSRF_COOKIE => $forgotCsrf]);
check(
    $forgotForm->status === 200
    && str_contains($forgotUnknown->body, 'Wenn zu diesem Benutzernamen eine E-Mail-Adresse hinterlegt ist')
    && str_contains($forgotNoMail->body, 'Wenn zu diesem Benutzernamen eine E-Mail-Adresse hinterlegt ist')
    && !str_contains($forgotUnknown->body, 'niemand-da gibt es')
    && count($mailAppEnv->sent) === $sentBeforeForgot
    && $forgotNoMailUser > 0,
    'Ohne Konto oder ohne hinterlegte Adresse bleibt die Antwort gleich und es geht keine Mail'
);
$forgotKnown = $mailApp->handle('POST', '/passwort-vergessen', [], [
    'csrf_token' => $forgotCsrf, 'username' => 'mailchef',
], [], null, [Auth::LOGIN_CSRF_COOKIE => $forgotCsrf]);
$resetMail = $mailAppEnv->sent[count($mailAppEnv->sent) - 1] ?? [];
preg_match('/passwort-neu\\?token=([A-Za-z0-9_-]{43})/', (string) ($resetMail['text'] ?? ''), $resetMatch);
$resetToken = $resetMatch[1] ?? '';
check(
    str_contains($forgotKnown->body, 'Wenn zu diesem Benutzernamen eine E-Mail-Adresse hinterlegt ist')
    && ($resetMail['to'] ?? '') === 'chef@example.org'
    && $resetToken !== ''
    && str_contains((string) ($resetMail['text'] ?? ''), $resetToken)
    && !str_contains((string) ($resetMail['text'] ?? ''), 'mail-admin-pw1')
    && !str_contains(json_encode($mailApp->store->listAuthLog(10)), 'mail-admin-pw1'),
    'Mit hinterlegter Adresse geht ein zeitlich begrenzter Link, ohne Passwort in der Mail'
);
$resetPage = $mailApp->handle('GET', '/passwort-neu', ['token' => $resetToken]);
$resetCsrf = (string) setCookieValue($resetPage, Auth::LOGIN_CSRF_COOKIE);
$resetSave = $mailApp->handle('POST', '/passwort-neu', [], [
    'csrf_token' => $resetCsrf, 'token' => $resetToken, 'password' => 'neues-mail-pw1', 'password_repeat' => 'neues-mail-pw1',
], [], null, [Auth::LOGIN_CSRF_COOKIE => $resetCsrf]);
[$mailChefNew] = loginAs($mailApp, 'mailchef', 'neues-mail-pw1');
$resetAgain = $mailApp->handle('GET', '/passwort-neu', ['token' => $resetToken]);
check(
    $resetPage->status === 200 && str_contains($resetPage->body, 'Neues Passwort festlegen')
    && ($resetSave->headers['Location'] ?? '') === '/anmelden?zurueckgesetzt=1'
    && ($mailChefNew->headers['Location'] ?? '') === '/'
    && $resetAgain->status === 400
    && !str_contains(json_encode($mailApp->store->listAuthLog(10)), 'neues-mail-pw1'),
    'Der Link setzt ein neues Passwort, gilt nur einmal und schreibt kein Passwort ins Protokoll'
);

$mailNoticeEnv = new Harness(sampleQso());
$mailNotice = $mailNoticeEnv->app;
$mailNotice->auth = new Auth($mailNotice->store, Auth::MODE_LOCAL);
$mailNotice->store->createUser('hinweis', LocalUserDirectory::hashPassword('hinweis-pw-1'), AuthUser::ROLE_ADMIN, false);
[, $hinweisCookie] = loginAs($mailNotice, 'hinweis', 'hinweis-pw-1');
$hinweisCookies = [Auth::SESSION_COOKIE => (string) $hinweisCookie];
$hinweisCsrf = csrfFrom($mailNotice->handle('GET', '/konto', [], [], [], null, $hinweisCookies)->body);
$mailNotice->handle('POST', '/konto/email', [], [
    'csrf_token' => $hinweisCsrf, 'email' => 'hinweis@example.org', 'notify_mode' => Store::NOTIFY_IMMEDIATE,
], [], null, $hinweisCookies);
$beforeImmediate = count($mailNoticeEnv->sent);
$mailNotice->notifyAccount($mailNotice->store->accountId(), Store::NOTICE_RECEIVED, 'DL1ABC');
$immediateMail = $mailNoticeEnv->sent[count($mailNoticeEnv->sent) - 1] ?? [];
$mailNotice->handle('POST', '/konto/email', [], [
    'csrf_token' => $hinweisCsrf, 'email' => 'hinweis@example.org', 'notify_mode' => Store::NOTIFY_NONE,
], [], null, $hinweisCookies);
$mailNotice->notifyAccount($mailNotice->store->accountId(), Store::NOTICE_REQUESTED, 'DL2XYZ');
$afterNone = count($mailNoticeEnv->sent);
$mailNotice->handle('POST', '/konto/email', [], [
    'csrf_token' => $hinweisCsrf, 'email' => 'hinweis@example.org', 'notify_mode' => Store::NOTIFY_DAILY,
], [], null, $hinweisCookies);
$mailNotice->notifyAccount($mailNotice->store->accountId(), Store::NOTICE_RECEIVED, 'DL3AAA');
$mailNotice->notifyAccount($mailNotice->store->accountId(), Store::NOTICE_REQUESTED, 'DL4BBB');
$afterDailyQueue = count($mailNoticeEnv->sent);
$dailyStats = $mailNotice->sendDailyNotices('2026-12-30');
$dailyMail = $mailNoticeEnv->sent[count($mailNoticeEnv->sent) - 1] ?? [];
$dailyAgain = $mailNotice->sendDailyNotices('2026-12-30');
check(
    count($mailNoticeEnv->sent) === $beforeImmediate + 2
    && ($immediateMail['to'] ?? '') === 'hinweis@example.org'
    && str_contains((string) ($immediateMail['text'] ?? ''), 'DL1ABC')
    && $afterNone === $beforeImmediate + 1
    && $afterDailyQueue === $afterNone
    && $dailyStats['sent'] === 1
    && str_contains((string) ($dailyMail['text'] ?? ''), 'DL3AAA')
    && str_contains((string) ($dailyMail['text'] ?? ''), 'DL4BBB')
    && $dailyAgain['sent'] === 0
    && !str_contains((string) ($dailyMail['text'] ?? ''), 'hinweis-pw-1'),
    'Hinweise gehen bei Sofort sofort, bei Keine Mail gar nicht und bei täglich gesammelt einmal am Tag'
);

$noticePage = $mailNotice->handle('GET', '/benachrichtigung', [], [], [], null, $hinweisCookies);
$noticeCsrf = csrfFrom($noticePage->body);
$noticeAccount = $mailNotice->handle('GET', '/konto', [], [], [], null, $hinweisCookies);
$mailNotice->store->createUser('hinweisop', LocalUserDirectory::hashPassword('hinweis-op-1'), AuthUser::ROLE_OPERATOR, false);
[, $hinweisOpCookie] = loginAs($mailNotice, 'hinweisop', 'hinweis-op-1');
$hinweisOpCookies = [Auth::SESSION_COOKIE => (string) $hinweisOpCookie];
$opNoticeGet = $mailNotice->handle('GET', '/benachrichtigung', [], [], [], null, $hinweisOpCookies);
$opNoticePost = $mailNotice->handle('POST', '/benachrichtigung', [], [
    'csrf_token' => csrfFrom($mailNotice->handle('GET', '/', [], [], [], null, $hinweisOpCookies)->body),
    'de_mail_subject' => 'Fremd',
], [], null, $hinweisOpCookies);
$badNotice = $mailNotice->handle('POST', '/benachrichtigung', [], [
    'csrf_token' => $noticeCsrf,
    'de_mail_subject' => 'Hinweis ohne Platzhalter',
    'de_mail_received' => 'Karte ohne Rufzeichen',
    'de_mail_requested' => 'Neue QSL-Karte angefragt: %s',
    'de_mail_footer' => 'Die Karten liegen unter %s. Die Hinweiswahl lässt sich unter Konto ändern.',
    'en_mail_subject' => 'New QSL card · QSL-Mail',
    'en_mail_received' => 'New QSL card received: %s',
    'en_mail_requested' => 'New QSL card requested: %s',
    'en_mail_footer' => 'The cards are at %s. You can change the notice choice under Account.',
], [], null, $hinweisCookies);
$saveNotice = $mailNotice->handle('POST', '/benachrichtigung', [], [
    'csrf_token' => $noticeCsrf,
    'de_mail_subject' => 'QSL-Hinweis geändert',
    'de_mail_received' => 'Geänderte Karte erhalten: %s',
    'de_mail_requested' => 'Geänderte Karte angefragt: %s',
    'de_mail_footer' => 'Geänderte Fußzeile: %s',
    'en_mail_subject' => 'Changed QSL notice',
    'en_mail_received' => 'Changed card received: %s',
    'en_mail_requested' => 'Changed card requested: %s',
    'en_mail_footer' => 'Changed footer: %s',
], [], null, $hinweisCookies);
$noticePageSaved = $mailNotice->handle('GET', '/benachrichtigung', ['gespeichert' => '1'], [], [], null, $hinweisCookies);
$mailNotice->handle('POST', '/konto/email', [], [
    'csrf_token' => $hinweisCsrf, 'email' => 'hinweis@example.org', 'notify_mode' => Store::NOTIFY_IMMEDIATE,
], [], null, $hinweisCookies);
$beforeCustom = count($mailNoticeEnv->sent);
$mailNotice->notifyAccount($mailNotice->store->accountId(), Store::NOTICE_RECEIVED, 'DL9ZZZ');
$customMail = $mailNoticeEnv->sent[count($mailNoticeEnv->sent) - 1] ?? [];
\QslMail\I18n::use('en');
$mailNotice->notifyAccount($mailNotice->store->accountId(), Store::NOTICE_REQUESTED, 'DL8YYY');
$customMailEn = $mailNoticeEnv->sent[count($mailNoticeEnv->sent) - 1] ?? [];
\QslMail\I18n::use('de');
$resetNotice = $mailNotice->handle('POST', '/benachrichtigung', [], [
    'csrf_token' => csrfFrom($noticePageSaved->body),
    'de_mail_subject' => 'Neue QSL-Karte · QSL-Mail',
    'de_mail_received' => 'Neue QSL-Karte erhalten: %s',
    'de_mail_requested' => 'Neue QSL-Karte angefragt: %s',
    'de_mail_footer' => 'Die Karten liegen unter %s. Die Hinweiswahl lässt sich unter Konto ändern.',
    'en_mail_subject' => '',
    'en_mail_received' => '',
    'en_mail_requested' => '',
    'en_mail_footer' => '',
], [], null, $hinweisCookies);
$mailNotice->notifyAccount($mailNotice->store->accountId(), Store::NOTICE_RECEIVED, 'DL7XXX');
$defaultMail = $mailNoticeEnv->sent[count($mailNoticeEnv->sent) - 1] ?? [];
check(
    $noticePage->status === 200
    && str_contains($noticePage->body, 'name="de_mail_subject"')
    && str_contains($noticePage->body, 'name="en_mail_footer"')
    && str_contains($noticePage->body, 'Neue QSL-Karte · QSL-Mail')
    && str_contains($noticePage->body, 'New QSL card · QSL-Mail')
    && str_contains($noticePage->body, 'auth-field-icon')
    && str_contains($noticePage->body, 'Hilfe zu dieser Seite')
    && str_contains($noticePage->body, '/benachrichtigung')
    && !str_contains($noticeAccount->body, 'name="de_mail_subject"')
    && str_contains($noticeAccount->body, 'Hinweise zu QSL-Karten')
    && $opNoticeGet->status === 403
    && $opNoticePost->status === 403
    && !str_contains($mailNotice->handle('GET', '/', [], [], [], null, $hinweisOpCookies)->body, '/benachrichtigung')
    && $badNotice->status === 400
    && str_contains($badNotice->body, 'genau ein %s')
    && ($saveNotice->headers['Location'] ?? '') === '/benachrichtigung?gespeichert=1'
    && str_contains($noticePageSaved->body, 'QSL-Hinweis geändert')
    && str_contains($noticePageSaved->body, 'Die Benachrichtigung wurde gespeichert.')
    && count($mailNoticeEnv->sent) === $beforeCustom + 3
    && ($customMail['subject'] ?? '') === 'QSL-Hinweis geändert'
    && str_contains((string) ($customMail['text'] ?? ''), 'Geänderte Karte erhalten: DL9ZZZ')
    && str_contains((string) ($customMail['text'] ?? ''), 'Geänderte Fußzeile:')
    && ($customMailEn['subject'] ?? '') === 'Changed QSL notice'
    && str_contains((string) ($customMailEn['text'] ?? ''), 'Changed card requested: DL8YYY')
    && ($resetNotice->headers['Location'] ?? '') === '/benachrichtigung?gespeichert=1'
    && ($defaultMail['subject'] ?? '') === 'Neue QSL-Karte · QSL-Mail'
    && str_contains((string) ($defaultMail['text'] ?? ''), 'Neue QSL-Karte erhalten: DL7XXX')
    && str_contains((string) ($defaultMail['html'] ?? ''), '<p>Neue QSL-Karte erhalten: DL7XXX</p>')
    && $mailNotice->store->getGlobalSetting('notice_text_de_mail_subject') === null,
    'Administrator speichert Benachrichtigung für Deutsch und Englisch, der Versand nimmt sie, Betreiber dürfen nicht ändern'
);
$noticeVarPage = $mailNotice->handle('GET', '/benachrichtigung', [], [], [], null, $hinweisCookies);
$noticeVarTokens = [];
foreach (\QslMail\MailTemplates::variableDefinitions() as $noticeVar) {
    $noticeVarTokens[] = (string) $noticeVar['token'];
}
$noticeVarMissing = [];
foreach ($noticeVarTokens as $noticeVarToken) {
    if (!str_contains($noticeVarPage->body, 'data-token="' . $noticeVarToken . '"')) {
        $noticeVarMissing[] = $noticeVarToken;
    }
}
$saveVarNotice = $mailNotice->handle('POST', '/benachrichtigung', [], [
    'csrf_token' => csrfFrom($noticeVarPage->body),
    'de_mail_subject' => 'Hinweis {{callsign}}',
    'de_mail_received' => 'Karte erhalten: %s auf {{freq}} {{logo}}',
    'de_mail_requested' => 'Neue QSL-Karte angefragt: %s',
    'de_mail_footer' => 'Die Karten liegen unter %s. Die Hinweiswahl lässt sich unter Konto ändern.',
    'en_mail_subject' => 'New QSL card · QSL-Mail',
    'en_mail_received' => 'New QSL card received: %s',
    'en_mail_requested' => 'New QSL card requested: %s',
    'en_mail_footer' => 'The cards are at %s. You can change the notice choice under Account.',
], [], null, $hinweisCookies);
$mailNotice->notifyAccount($mailNotice->store->accountId(), Store::NOTICE_RECEIVED, 'DL1ABC');
$varNoticeMail = $mailNoticeEnv->sent[count($mailNoticeEnv->sent) - 1] ?? [];
$varNoticeMime = (new SmtpMailer(new Config(smtpHost: 'smtp.test', smtpFrom: 'qsl@example.org')))->mime($varNoticeMail);
$resetVarNotice = $mailNotice->handle('POST', '/benachrichtigung', [], [
    'csrf_token' => csrfFrom($mailNotice->handle('GET', '/benachrichtigung', [], [], [], null, $hinweisCookies)->body),
    'de_mail_subject' => 'Neue QSL-Karte · QSL-Mail',
    'de_mail_received' => 'Neue QSL-Karte erhalten: %s',
    'de_mail_requested' => 'Neue QSL-Karte angefragt: %s',
    'de_mail_footer' => 'Die Karten liegen unter %s. Die Hinweiswahl lässt sich unter Konto ändern.',
    'en_mail_subject' => '',
    'en_mail_received' => '',
    'en_mail_requested' => '',
    'en_mail_footer' => '',
], [], null, $hinweisCookies);
check(
    $noticeVarMissing === []
    && in_array('{{freq}}', $noticeVarTokens, true)
    && in_array('{{logo}}', $noticeVarTokens, true)
    && str_contains($noticeVarPage->body, 'data-token="{{freq}}"')
    && str_contains($noticeVarPage->body, 'data-token="{{logo}}"')
    && ($saveVarNotice->headers['Location'] ?? '') === '/benachrichtigung?gespeichert=1'
    && ($varNoticeMail['subject'] ?? '') === 'Hinweis DL1ABC'
    && str_contains((string) ($varNoticeMail['text'] ?? ''), 'Karte erhalten: DL1ABC auf 14.2')
    && !str_contains((string) ($varNoticeMail['text'] ?? ''), '{{freq}}')
    && !str_contains((string) ($varNoticeMail['text'] ?? ''), '{{logo}}')
    && str_contains((string) ($varNoticeMail['html'] ?? ''), 'width="90"')
    && str_contains((string) ($varNoticeMail['html'] ?? ''), 'cid:qsl-logo@qsl-mail')
    && str_contains((string) ($varNoticeMail['html'] ?? ''), '14.2')
    && !empty($varNoticeMail['uses_logo'])
    && str_contains($varNoticeMime, 'Content-ID: <qsl-logo@qsl-mail>')
    && str_contains($varNoticeMime, 'image/png')
    && str_contains($varNoticeMime, 'width="90"')
    && ($resetVarNotice->headers['Location'] ?? '') === '/benachrichtigung?gespeichert=1',
    'Die Benachrichtigung bietet dieselben Variablen wie die Vorlagen, der Versand setzt Frequenz und Logo mit 90 Pixeln ein'
);
$noticeOldPath = $mailNotice->handle('GET', '/hinweistexte', ['station_id' => '1'], [], [], null, $hinweisCookies);
$noticeAccountId = $mailNotice->store->accountId();
$mailNotice->store->setGlobalSetting('notice_text_de_mail_received', "Alter Text 100%% & mehr: %s\nZeile zwei");
$noticeLegacyPage = $mailNotice->handle('GET', '/benachrichtigung', [], [], [], null, $hinweisCookies);
$mailNotice->notifyAccount($noticeAccountId, Store::NOTICE_RECEIVED, 'DL1ABC');
$noticeLegacyMail = end($mailNoticeEnv->sent);
$noticePost = static fn(array $values) => $mailNotice->handle('POST', '/benachrichtigung', [], $values + ['csrf_token' => $noticeCsrf], [], null, $hinweisCookies);
$noticeTooLong = $noticePost(['de_mail_received' => '<p>%s ' . str_repeat('a', 5000) . '</p>']);
$noticeTwice = $noticePost(['de_mail_received' => '<p>%s <b>%s</b></p>']);
$noticeHtmlSave = $noticePost([
    'de_mail_subject' => "Neu\n{{callsign}}",
    'de_mail_received' => '<p onclick="x()"><strong>Erhalten:</strong> %s {{freq}} {{logo}}</p><script>alert(1)</script><ul><li>100% sicher</li></ul>',
    'de_mail_requested' => '<p><em>Angefragt:</em> %s</p>',
    'de_mail_footer' => '<p>Karten: %s <a href="https://example.org/a%20b">Info</a> <a href="javascript:alert(1)">weg</a></p>',
    'en_mail_received' => '<p>New QSL card received: %s</p>',
]);
$noticeStored = (string) $mailNotice->store->getGlobalSetting('notice_text_de_mail_received');
$noticeStoredFooter = (string) $mailNotice->store->getGlobalSetting('notice_text_de_mail_footer');
$noticeHtmlPage = $mailNotice->handle('GET', '/benachrichtigung', [], [], [], null, $hinweisCookies);
$mailNotice->notifyAccount($noticeAccountId, Store::NOTICE_RECEIVED, 'DL1ABC');
$noticeHtmlMail = end($mailNoticeEnv->sent);
$noticeHtmlMime = (new SmtpMailer(new Config(smtpHost: 'smtp.test', smtpFrom: 'qsl@example.org')))->mime($noticeHtmlMail);
$mailNotice->store->saveAccountContact('hinweis@example.org', Store::NOTIFY_DAILY, $noticeAccountId);
$mailNotice->notifyAccount($noticeAccountId, Store::NOTICE_RECEIVED, 'DL1ABC');
$mailNotice->notifyAccount($noticeAccountId, Store::NOTICE_RECEIVED, 'DL3AAA');
$mailNotice->notifyAccount($noticeAccountId, Store::NOTICE_REQUESTED, 'DL1ABC');
$noticeDaily = $mailNotice->sendDailyNotices('2027-01-02');
$noticeDailyMail = end($mailNoticeEnv->sent);
$noticePost([]);
check(
    ($noticeOldPath->headers['Location'] ?? '') === '/benachrichtigung?station_id=1'
    && str_contains($noticeLegacyPage->body, '<title>Benachrichtigung · QSL-Mail</title>')
    && !str_contains($noticeLegacyPage->body, 'Hinweistexte')
    && substr_count($noticeLegacyPage->body, 'contenteditable="true"') === 6
    && str_contains($noticeLegacyPage->body, '/static/mail-editor.js')
    && str_contains($noticeLegacyPage->body, '<p>Alter Text 100% &amp; mehr: %s<br>')
    && str_contains((string) $noticeLegacyMail['text'], "Alter Text 100% & mehr: DL1ABC\nZeile zwei"),
    'Benachrichtigung ersetzt Hinweistexte, der alte Pfad leitet weiter und gespeicherte Texte bleiben erhalten'
);
check(
    $noticeTooLong->status === 400 && $noticeTwice->status === 400
    && ($noticeHtmlSave->headers['Location'] ?? '') === '/benachrichtigung?gespeichert=1'
    && str_contains($noticeStored, '<strong>Erhalten:</strong> %s')
    && !str_contains($noticeStored, 'script') && !str_contains($noticeStored, 'onclick') && !str_contains($noticeStoredFooter, 'javascript')
    && $mailNotice->store->getGlobalSetting('notice_text_en_mail_received') === null
    && str_contains($noticeHtmlPage->body, '<strong>Erhalten:</strong> DL1SEP')
    && ($noticeHtmlMail['subject'] ?? '') === 'Neu DL1ABC'
    && str_contains((string) $noticeHtmlMail['html'], '<strong>Erhalten:</strong> DL1ABC 14.2 <img')
    && str_contains((string) $noticeHtmlMail['html'], '/erhaltene-karten">')
    && str_contains((string) $noticeHtmlMail['text'], "Erhalten: DL1ABC 14.2\n100% sicher")
    && str_contains((string) $noticeHtmlMail['text'], 'Info (https://example.org/a%20b)')
    && str_contains($noticeHtmlMime, 'text/plain') && str_contains($noticeHtmlMime, 'text/html')
    && $noticeDaily['sent'] === 1
    && str_contains((string) $noticeDailyMail['html'], '<strong>Erhalten:</strong> DL1ABC, DL3AAA')
    && str_contains((string) $noticeDailyMail['html'], '<em>Angefragt:</em> DL1ABC')
    && str_contains((string) $noticeDailyMail['text'], 'Erhalten: DL1ABC, DL3AAA')
    && !str_contains((string) $noticeDailyMail['html'], '%s'),
    'HTML-Benachrichtigungen werden bereinigt gespeichert und mit %s, Variablen, Logo und Textalternative versendet, auch täglich'
);

$wlForgot = $wlApp->handle('GET', '/anmelden');
check(str_contains($wlForgot->body, 'Passwort vergessen'), 'Im Datenbankmodus bleibt Passwort vergessen für den lokalen Administrator erreichbar');
[, $wlAdminCookie] = loginAs($wlApp, 'admin', 'lokales-admin-pw');
$wlAdminCookies = [Auth::SESSION_COOKIE => (string) $wlAdminCookie];
$wlAdminCsrf = csrfFrom($wlApp->handle('GET', '/konto', [], [], [], null, $wlAdminCookies)->body);
$wlApp->handle('POST', '/konto/email', [], [
    'csrf_token' => $wlAdminCsrf, 'email' => 'lokaladmin@example.org', 'notify_mode' => Store::NOTIFY_NONE,
], [], null, $wlAdminCookies);
$wlApp->handle('POST', '/abmelden', [], ['csrf_token' => $wlAdminCsrf], [], null, $wlAdminCookies);
$wlForgotForm = $wlApp->handle('GET', '/passwort-vergessen');
$wlForgotCsrf = (string) setCookieValue($wlForgotForm, Auth::LOGIN_CSRF_COOKIE);
$wlSentBefore = count($wlEnv->sent ?? []);
$wlForgotAdmin = $wlApp->handle('POST', '/passwort-vergessen', [], [
    'csrf_token' => $wlForgotCsrf, 'username' => 'admin',
], [], null, [Auth::LOGIN_CSRF_COOKIE => $wlForgotCsrf]);
$wlForgotOther = $wlApp->handle('POST', '/passwort-vergessen', [], [
    'csrf_token' => $wlForgotCsrf, 'username' => 'do4xy',
], [], null, [Auth::LOGIN_CSRF_COOKIE => $wlForgotCsrf]);
check(
    str_contains($wlForgotAdmin->body, 'Wenn zu diesem Benutzernamen eine E-Mail-Adresse hinterlegt ist')
    && str_contains($wlForgotOther->body, 'Wenn zu diesem Benutzernamen eine E-Mail-Adresse hinterlegt ist'),
    'Im Datenbankmodus bleibt die Antwort zum Zurücksetzen gleich, auch für Wavelog-Namen'
);

$noteData = tempDir();
$noteRun = static function (array $args) use ($noteData): array {
    $pipes = [];
    $proc = proc_open(
        array_merge([PHP_BINARY, QSLMAIL_ROOT . '/bin/hinweise.php'], $args),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['QSLMAIL_CONFIG' => '/nonexistent/config.toml', 'QSLMAIL_DATA' => $noteData, 'PATH' => (string) getenv('PATH')],
    );
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out];
};
[$noteUsage] = $noteRun(['--falsch']);
[$noteCode, $noteOut] = $noteRun([]);
$noteLog = is_file($noteData . '/hinweise.log') ? (string) file_get_contents($noteData . '/hinweise.log') : '';
check(
    $noteUsage === 2
    && $noteCode === 0
    && str_contains($noteOut, 'gesendet')
    && str_contains($noteLog, 'gesendet')
    && !str_contains($noteLog, 'passwort')
    && str_contains((string) file_get_contents(QSLMAIL_ROOT . '/README.md'), 'php bin/hinweise.php')
    && str_contains((string) file_get_contents(QSLMAIL_ROOT . '/docs/handbuch.md'), 'php bin/hinweise.php'),
    'bin/hinweise.php läuft ohne Zugangsdaten im Log und ist in README und Handbuch genannt'
);
$plainMime = (new SmtpMailer(new Config(smtpHost: 'smtp.test', smtpFrom: 'qsl@example.org')))->mime(
    SmtpMailer::plain('qsl@example.org', 'ziel@example.org', 'Hinweis', "Zeile eins\nZeile zwei")
);
check(
    str_contains($plainMime, 'Content-Type: text/plain; charset=UTF-8')
    && !str_contains($plainMime, 'image/png')
    && str_contains($plainMime, 'Zeile eins'),
    'Systemmails gehen ohne Kartenanhang über denselben SMTP-Aufbau'
);

$bundledMoon = CardLayout::bundledFor('Moon.png');
$bundledSpace = CardLayout::bundledFor('Space.png');
$bundledVintage = CardLayout::bundledFor('Vintage-Shack.png');
$bundledMissing = CardLayout::bundledFor('Leuchtturm.png');
$moonPlain = Cards::render(QSLMAIL_ROOT . '/assets/karten/Moon.png', \QslMail\MailTemplates::sampleFields());
$moonLaid = Cards::render(QSLMAIL_ROOT . '/assets/karten/Moon.png', \QslMail\MailTemplates::sampleFields(), $bundledMoon);
$moonInfo = getimagesize(QSLMAIL_ROOT . '/assets/karten/Moon.png');
$defaultData = tempDir();
$defaultCards = $defaultData . '/karten';
mkdir($defaultCards, 0775, true);
copy(QSLMAIL_ROOT . '/assets/karten/Moon.png', $defaultCards . '/Moon.png');
copy(QSLMAIL_ROOT . '/assets/karten/kartenlayouts.json', $defaultCards . '/kartenlayouts.json');
$defaultConfig = new Config(
    dataDir: $defaultData,
    defaultDesign: testCardPath(),
    cardsDir: $defaultCards,
);
$defaultStore = new Store($defaultData, $defaultCards);
$defaultApp = new Application($defaultConfig, null, null, null, null, $defaultStore);
$defaultStore->syncSharedCards();
$defaultCard = $defaultStore->blankCardByFile('Moon.png');
$defaultKey = 'd:' . (string) ($defaultCard['id'] ?? 0);
$defaultPage = $defaultApp->handle('GET', '/kartendesigner', ['design' => (string) ($defaultCard['id'] ?? 0)]);
$defaultStore->useAccount(Store::LEGACY_ACCOUNT_ID);
$ownMoon = CardLayout::normalize(['elements' => [[
    'id' => 'eigenmond', 'type' => 'text', 'text' => 'eigenes-mondlayout', 'x' => 0.1, 'y' => 0.1, 'w' => 0.4,
    'font' => 'mono', 'size' => 9, 'bold' => false, 'color' => '#0c1c5c', 'align' => 'left',
]]]);
$defaultStore->saveLayout($defaultKey, $ownMoon);
$ownPage = $defaultApp->handle('GET', '/kartendesigner', ['design' => (string) ($defaultCard['id'] ?? 0)]);
$defaultStore->clearLayout($defaultKey);
$adminMoon = CardLayout::normalize(['elements' => [[
    'id' => 'adminmond', 'type' => 'text', 'text' => 'admin-mondlayout', 'x' => 0.2, 'y' => 0.2, 'w' => 0.4,
    'font' => 'mono', 'size' => 9, 'bold' => false, 'color' => '#0c1c5c', 'align' => 'left',
]]]);
$defaultStore->saveSharedLayout($defaultKey, $adminMoon);
$adminPage = $defaultApp->handle('GET', '/kartendesigner', ['design' => (string) ($defaultCard['id'] ?? 0)]);
check(
    is_array($bundledMoon) && count($bundledMoon['elements']) === 11
    && is_array($bundledSpace) && count($bundledSpace['elements']) === 11
    && is_array($bundledVintage) && count($bundledVintage['elements']) === 11
    && $bundledMissing === null
    && ($bundledMoon['elements'][0]['field'] ?? '') === 'call'
    && ($bundledSpace['elements'][0]['field'] ?? '') === 'call'
    && ($bundledVintage['elements'][0]['field'] ?? '') === 'call'
    && $moonLaid !== $moonPlain
    && is_array($moonInfo) && (int) $moonInfo[0] > (int) $moonInfo[1]
    && str_contains($defaultPage->body, 'Felder der Standardkarte')
    && str_contains($defaultPage->body, '"field":"call"')
    && !str_contains($defaultPage->body, 'Noch kein Layout')
    && str_contains($ownPage->body, 'eigenes-mondlayout')
    && !str_contains($ownPage->body, '"id":"evdtstl1i"')
    && str_contains($adminPage->body, 'admin-mondlayout')
    && !str_contains($adminPage->body, '"id":"evdtstl1i"')
    && str_contains((string) file_get_contents(QSLMAIL_ROOT . '/assets/karten/README.md'), 'kartenlayouts.json')
    && str_contains((string) file_get_contents(QSLMAIL_ROOT . '/docs/handbuch.md'), 'kartenlayouts.json'),
    'Moon, Space und Vintage-Shack nutzen das Vorgabelayout, eigene und gespeicherte Admin-Layouts bleiben'
);
$shippedMissing = [];
foreach (['Moon.png', 'Space.png', 'Vintage-Shack.png', 'Cornwall-Marconi-Station.png', 'Satellite-over-Europe.png'] as $shippedFile) {
    $shippedLayout = CardLayout::bundledFor($shippedFile);
    $shippedLogo = CardLayout::bundledLogoFor($shippedFile);
    $shippedCard = QSLMAIL_ROOT . '/assets/karten/' . $shippedFile;
    $shippedFields = \QslMail\MailTemplates::sampleFields();
    $shippedNames = array_column($shippedLayout['elements'] ?? [], 'field');
    if ($shippedLayout === null || $shippedLogo === null || !CardLayout::hasLogo($shippedLayout)
        || in_array('rst_rcvd', $shippedNames, true) || !in_array('rst_sent', $shippedNames, true) || !in_array('band', $shippedNames, true)
        || count(array_keys($shippedNames, 'tnx_qsl', true)) !== 1
        || Cards::render($shippedCard, $shippedFields, $shippedLayout + ['logoPath' => $shippedLogo]) === Cards::render($shippedCard, $shippedFields, $shippedLayout)) {
        $shippedMissing[] = $shippedFile;
    }
}
check($shippedMissing === [], 'Alle fünf mitgelieferten Karten werden mit Logo, gesendetem RST, Band und einem TNX-Kreuz gerendert');

$mailHtmlSafe = QslMail\MailHtml::sanitize('<p>Hallo <strong>Welt</strong></p><script>alert(1)</script><img src="https://evil.example/x.png" onerror="alert(1)"><a href="javascript:alert(1)">x</a><a href="https://do4xy.de/qsl-mail">ok</a>');
$mailHtmlLogo = QslMail\MailHtml::sanitize('<p><img src="%7B%7Blogo%7D%7D" alt="QSL-Mail"></p>');
$legacyRendered = QslMail\MailTemplates::render(
    ['subject' => 'QSL {{rufzeichen}}', 'body' => "Hallo {{anrede}},\n{{bestaetigungslink}}\n"],
    QslMail\MailTemplates::variablesFromFields(QslMail\MailTemplates::sampleFields(), 'https://do4xy.de/qsl-mail/bestaetigen/tok'),
    'qsl.png',
);
$logoRendered = QslMail\MailTemplates::render(
    ['subject' => 'QSL {{callsign}}', 'body' => '<p>{{logo}}</p><p>Hallo {{callsign}},</p><script>alert(1)</script>'],
    QslMail\MailTemplates::variablesFromFields(QslMail\MailTemplates::sampleFields(), ''),
    'qsl.png',
);
$logoMime = (new SmtpMailer($tplConfig))->mime(SmtpMailer::build(
    'qsl@example.org',
    'dl1sep@example.org',
    'DO4XY',
    'DL1SEP',
    '',
    'PNGDATA',
    'Thomas',
    'Sachs',
    ['id' => 3, 'name' => 'Logo', 'subject' => 'QSL {{callsign}}', 'body' => '<p>{{logo}}</p><p>{{qsl_card}}</p>'],
    ['to_radio' => 'DL1SEP', 'station_callsign' => 'DO4XY'],
    'qsl-DO4XY-DL1SEP.png',
));
$thanksSave = $tplApp->handle('POST', '/vorlagen/dank', [], [
    'station_id' => '1',
    'thanks_name' => 'Eigener Dank',
    'thanks_subject' => 'Danke {{callsign}}',
    'thanks_body' => '<p>Eigener Dankestext für {{callsign}}</p><script>alert(1)</script>',
]);
$thanksStored = $tplApp->store->thanksMail();
$exportResp = $tplApp->handle('GET', '/vorlagen/export');
$exportPayload = json_decode($exportResp->body, true);
$importJson = json_encode([
    'version' => 1,
    'default' => ['name' => 'Importiert', 'subject' => 'Import {{callsign}}', 'body' => '<p>Import {{callsign}}</p>'],
    'thanks' => ['name' => 'Import-Dank', 'subject' => 'Dank {{callsign}}', 'body' => '<p>Importierter Dank {{callsign}}</p>'],
], JSON_UNESCAPED_UNICODE);
$importResp = $tplApp->handle('POST', '/vorlagen/import', [], ['station_id' => '1'], ['mailtexte' => uploadFile((string) $importJson, 'mailtexte.json')]);
$importedDefault = $tplApp->store->defaultMailTemplate();
$mailTextDir = tempDir();
$mailTextCli = static function (array $args, string $dataDir): array {
    $process = proc_open(
        array_merge([PHP_BINARY, QSLMAIL_ROOT . '/bin/mailtexte.php'], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['QSLMAIL_CONFIG' => '/nonexistent/config.toml', 'QSLMAIL_DATA' => $dataDir, 'PATH' => (string) getenv('PATH')],
    );
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $out];
};
$cliSource = tempDir();
$cliSourceStore = new Store($cliSource);
$cliSourceStore->saveAdminMailTemplate('pse', 'CLI Standard', 'CLI {{callsign}}', '<p>CLI {{logo}}</p>');
$cliSourceStore->saveAdminThanksMail('CLI Dank', 'CLI Dank {{callsign}}', '<p>CLI Dankestext</p>');
$cliExportDir = $cliSource . '/export';
[$cliExportCode, $cliExportOut] = $mailTextCli(['export', $cliExportDir], $cliSource);
$cliTarget = tempDir();
$cliTargetStore = new Store($cliTarget);
$cliTargetStore->listAdminMailTemplates();
[$cliImportCode, $cliImportOut] = $mailTextCli(['import', $cliExportDir], $cliTarget);
$cliTargetStore = new Store($cliTarget);
check(
    str_contains($mailHtmlSafe, '<strong>Welt</strong>') && !str_contains($mailHtmlSafe, '<script>') && !str_contains($mailHtmlSafe, 'evil.example') && !str_contains($mailHtmlSafe, 'javascript:') && str_contains($mailHtmlSafe, 'https://do4xy.de/qsl-mail')
    && str_contains($mailHtmlLogo, '{{logo}}') && !str_contains($mailHtmlLogo, '%7B%7Blogo%7D%7D')
    && str_contains($legacyRendered['text'], 'Hallo Thomas (DL1SEP),') && str_contains($legacyRendered['text'], 'https://do4xy.de/qsl-mail/bestaetigen/tok')
    && $logoRendered['uses_logo'] === true && str_contains((string) $logoRendered['html'], 'cid:qsl-logo@qsl-mail') && !str_contains((string) $logoRendered['html'], '<script>')
    && str_contains((string) $logoRendered['html'], 'width="90" height="90"') && str_contains((string) $logoRendered['html'], 'width:90px;height:90px')
    && !str_contains((string) $logoRendered['html'], 'max-width:180px')
    && str_contains($logoMime, 'Content-ID: <qsl-logo@qsl-mail>') && str_contains($logoMime, 'Content-ID: <qsl-card@qsl-mail>') && str_contains($logoMime, 'multipart/related')
    && $thanksSave->status === 303 && $thanksStored['name'] === 'Eigener Dank' && str_contains($thanksStored['body'], 'Eigener Dankestext') && !str_contains($thanksStored['body'], '<script>')
    && $exportResp->status === 200 && str_contains((string) ($exportResp->headers['Content-Disposition'] ?? ''), 'mailtexte.json') && is_array($exportPayload) && isset($exportPayload['default'], $exportPayload['tnx'], $exportPayload['thanks'])
    && $importResp->status === 303 && $importedDefault['name'] === 'Importiert' && str_contains($importedDefault['body'], 'Import {{callsign}}') && $tplApp->store->adminThanksMail()['name'] === 'Import-Dank'
    && $cliExportCode === 0 && str_contains($cliExportOut, 'Admin-Vorgaben und Dankestext exportiert') && is_file($cliExportDir . '/mailtexte.json') && $cliImportCode === 0 && $cliTargetStore->adminMailTemplate('pse')['name'] === 'CLI Standard' && $cliTargetStore->adminThanksMail()['name'] === 'CLI Dank'
    && is_file(QSLMAIL_ROOT . '/assets/mailtexte.json') && str_contains((string) file_get_contents(QSLMAIL_ROOT . '/docs/handbuch.md'), 'php bin/mailtexte.php export') && str_contains((string) file_get_contents(QSLMAIL_ROOT . '/README.md'), 'php bin/mailtexte.php import'),
    'HTML-Mail bleibt gefiltert, Logo geht per CID mit, alte Platzhalter gelten, Dankestext sowie Export und Import der Standardtexte funktionieren'
);

$roleDir = tempDir();
$roleConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'https://qsl.example.org',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: $roleDir,
    defaultDesign: testCardPath(),
    authMode: 'local',
);
$roleSent = [];
$rolePseQso = sampleQso();
$rolePseQso['email'] = 'dl1abc@example.org';
$roleTnxQso = sampleQso();
$roleTnxQso['id'] = 43;
$roleTnxQso['call'] = 'DL2TNX';
$roleTnxQso['email'] = 'dl2tnx@example.org';
$roleApp = new Application(
    $roleConfig,
    new FakeWavelog(qsos: [$rolePseQso, $roleTnxQso]),
    new SmtpMailer($roleConfig, static function (array $message) use (&$roleSent): void {
        $roleSent[] = $message;
    }),
);
$roleApp->store->createUser('chef', LocalUserDirectory::hashPassword('chef-passwort-1'), AuthUser::ROLE_ADMIN, false);
$roleApp->store->createUser('anna', LocalUserDirectory::hashPassword('anna-passwort-1'), AuthUser::ROLE_OPERATOR, false);
$roleApp->store->createUser('ben', LocalUserDirectory::hashPassword('ben-passwort-12'), AuthUser::ROLE_OPERATOR, false);
[, $chefCookie] = loginAs($roleApp, 'chef', 'chef-passwort-1', '/vorlagen');
[, $annaCookie] = loginAs($roleApp, 'anna', 'anna-passwort-1', '/vorlagen');
[, $benCookie] = loginAs($roleApp, 'ben', 'ben-passwort-12', '/vorlagen');
$chefCookies = [Auth::SESSION_COOKIE => (string) $chefCookie];
$annaCookies = [Auth::SESSION_COOKIE => (string) $annaCookie];
$benCookies = [Auth::SESSION_COOKIE => (string) $benCookie];
$chefPage = $roleApp->handle('GET', '/vorlagen', ['vorgabe' => 'pse'], [], [], null, $chefCookies);
$annaPage = $roleApp->handle('GET', '/vorlagen', ['vorgabe' => 'pse'], [], [], null, $annaCookies);
$annaTnx = $roleApp->handle('GET', '/vorlagen', ['vorgabe' => 'tnx'], [], [], null, $annaCookies);
$chefCsrf = csrfFrom($chefPage->body);
$annaCsrf = csrfFrom($annaPage->body);
$chefSave = $roleApp->handle('POST', '/vorlagen/speichern', [], [
    'csrf_token' => $chefCsrf, 'vorgabe' => 'pse', 'name' => 'Admin PSE', 'subject' => 'PSE {{callsign}}',
    'body' => '<p>ADMIN PSE {{callsign}} {{confirm_link}}</p>',
], [], null, $chefCookies);
$chefTnxSave = $roleApp->handle('POST', '/vorlagen/speichern', [], [
    'csrf_token' => $chefCsrf, 'vorgabe' => 'tnx', 'name' => 'Admin TNX', 'subject' => 'TNX {{callsign}}',
    'body' => '<p>ADMIN TNX {{callsign}}</p>',
], [], null, $chefCookies);
$annaBlocked = $roleApp->handle('POST', '/vorlagen/speichern', [], [
    'csrf_token' => $annaCsrf, 'vorgabe' => 'pse', 'name' => 'Anna hack', 'subject' => 'Hack',
    'body' => '<p>HACK</p>',
], [], null, $annaCookies);
$annaCopy = $roleApp->handle('POST', '/vorlagen/speichern', [], [
    'csrf_token' => $annaCsrf, 'vorgabe' => 'pse', 'save_as_new' => '1', 'kind' => 'pse', 'is_default' => '1',
    'name' => 'Annas PSE', 'subject' => 'Anna {{callsign}}', 'body' => '<p>ANNA PSE {{confirm_link}}</p>',
], [], null, $annaCookies);
$annaPage = $roleApp->handle('GET', '/vorlagen', ['vorgabe' => 'pse'], [], [], null, $annaCookies);
$annaTnx = $roleApp->handle('GET', '/vorlagen', ['vorgabe' => 'tnx'], [], [], null, $annaCookies);
$annaOwn = $roleApp->handle('GET', '/vorlagen', [], [], [], null, $annaCookies);
$benOwn = $roleApp->handle('GET', '/vorlagen', [], [], [], null, $benCookies);
$annaExport = $roleApp->handle('GET', '/vorlagen/export', [], [], [], null, $annaCookies);
$roleApp->store->useAccount((int) $roleApp->store->accountIdForIdentity('local', (string) $roleApp->store->getUserByUsername('anna')['id']));
$annaPse = $roleApp->store->sendMailTemplate('pse');
$chefHome = $roleApp->handle('GET', '/', ['station_id' => '1'], [], [], null, $chefCookies);
$chefSendCsrf = csrfFrom($chefHome->body);
$roleApp->handle('POST', '/senden', [], withDesign([
    'csrf_token' => $chefSendCsrf, 'station_id' => '1', 'qso_id' => ['42'], 'pse_qsl' => ['42' => '1'],
]), [], null, $chefCookies);
$chefPseMail = $roleSent[0] ?? [];
$roleApp->handle('POST', '/senden', [], withDesign([
    'csrf_token' => $chefSendCsrf, 'station_id' => '1', 'qso_id' => ['43'], 'tnx_qsl' => ['43' => '1'],
]), [], null, $chefCookies);
$chefTnxMail = $roleSent[1] ?? [];
check(
    $chefPage->status === 200 && str_contains($chefPage->body, 'Vorgabe bearbeiten')
    && str_contains($chefPage->body, 'Vorlage speichern')
    && $chefSave->status === 303 && $chefTnxSave->status === 303
    && $roleApp->store->adminMailTemplate('pse')['name'] === 'Admin PSE'
    && $roleApp->store->adminMailTemplate('tnx')['name'] === 'Admin TNX',
    'Administrator bearbeitet die Vorgaben für PSE QSL und TNX QSL'
);
check(
    $annaPage->status === 200 && $annaTnx->status === 200
    && str_contains($annaPage->body, 'Admin PSE')
    && str_contains($annaTnx->body, 'Admin TNX')
    && str_contains($annaPage->body, 'readonly')
    && !str_contains($annaPage->body, '>Vorlage speichern<')
    && $annaBlocked->status === 303
    && str_contains((string) ($annaBlocked->headers['Location'] ?? ''), 'error=')
    && $roleApp->store->adminMailTemplate('pse')['name'] === 'Admin PSE'
    && $annaExport->status === 403,
    'Normales Konto sieht die Admin-Vorgaben und kann sie nicht speichern'
);
check(
    $annaCopy->status === 303
    && $annaPse['name'] === 'Annas PSE'
    && str_contains($annaOwn->body, 'Annas PSE')
    && !str_contains($benOwn->body, 'Annas PSE')
    && count($roleSent) === 2
    && str_contains((string) ($chefPseMail['text'] ?? ''), 'ADMIN PSE')
    && str_contains((string) ($chefPseMail['text'] ?? ''), '/bestaetigen/')
    && str_contains((string) ($chefTnxMail['text'] ?? ''), 'ADMIN TNX')
    && !str_contains((string) ($chefTnxMail['text'] ?? ''), '/bestaetigen/')
    && !str_contains((string) ($chefTnxMail['text'] ?? ''), 'confirm receipt'),
    'Eigene Kopie bleibt beim Konto; PSE-Versand bestätigt, TNX-Versand ohne Bestätigung'
);

$roleApp->handle('POST', '/vorlagen/speichern', [], [
    'csrf_token' => $annaCsrf, 'id' => (string) $annaPse['id'], 'kind' => 'pse',
    'name' => 'Annas PSE', 'subject' => 'Anna {{callsign}}', 'body' => '<p>ANNA PSE {{confirm_link}}</p>',
], [], null, $annaCookies);
$annaAccount = (int) $roleApp->store->accountIdForIdentity('local', (string) $roleApp->store->getUserByUsername('anna')['id']);
$roleApp->store->useAccount($annaAccount);
$annaUnticked = $roleApp->store->sendMailTemplate('pse');
$roleApp->handle('POST', '/vorlagen/speichern', [], [
    'csrf_token' => $annaCsrf, 'vorgabe' => 'tnx', 'save_as_new' => '1', 'kind' => 'tnx',
    'name' => 'Annas TNX', 'subject' => 'TNX {{callsign}}', 'body' => '<p>ANNA TNX</p>',
], [], null, $annaCookies);
$roleApp->store->useAccount($annaAccount);
check(
    $annaUnticked['name'] === 'Admin PSE' && $roleApp->store->sendMailTemplate('tnx')['name'] === 'Annas TNX',
    'Ohne Häkchen gilt die Admin-Vorgabe; eine Kopie der Vorgabe wird angehakt'
);

$tickDir = tempDir();
$tickStore = new Store($tickDir);
$tickA = $tickStore->createAccount('a');
$tickB = $tickStore->createAccount('b');
$tickStore->useAccount($tickA);
$tickStore->saveMailTemplate(null, 'A alt', 'S', 'Text', false, 'pse');
$tickStore->saveMailTemplate(null, 'A neu', 'S', 'Text', false, 'pse');
$tickFresh = $tickStore->sendMailTemplate('pse')['name'];
$tickStore->useAccount($tickB);
$tickStore->saveMailTemplate(null, 'B angehakt', 'S', 'Text', true, 'pse');
$tickStore->saveMailTemplate(null, 'B neuer', 'S', 'Text', false, 'pse');
$tickStore->deleteGlobalSetting('mail_template_ticked_only');
$tickStore = new Store($tickDir);
$tickStore->useAccount($tickA);
$tickMigrated = $tickStore->sendMailTemplate('pse');
$tickStore->useAccount($tickB);
$tickKept = $tickStore->sendMailTemplate('pse')['name'];
$tickStore->useAccount($tickA);
$tickStore->saveMailTemplate($tickMigrated['id'], 'A neu', 'S', 'Text', false, 'pse');
$tickStore = new Store($tickDir);
$tickStore->useAccount($tickA);
check(
    $tickFresh === $tickStore->adminMailTemplate('pse')['name']
    && $tickMigrated['name'] === 'A neu' && $tickKept === 'B angehakt'
    && $tickStore->sendMailTemplate('pse')['name'] === $tickFresh,
    'Migration hakt die bisher verwendete eigene Vorlage einmalig an'
);

$popupQsoA = sampleQso();
$popupQsoA['id'] = 1201;
$popupQsoA['call'] = 'DL1POP';
$popupQsoA['name'] = 'Anna Beispiel';
$popupQsoA['qth'] = 'Kiel';
$popupQsoA['gridsquare'] = 'JO54BH';
$popupQsoA['country'] = 'GERMANY';
$popupQsoA['email'] = 'alt@example.org';
$popupQsoA['rst_rcvd'] = '57';
$popupQsoB = $popupQsoA;
$popupQsoB['id'] = 1202;
$popupQsoB['qso_date'] = '2026-06-02 15:10:00';
$popupQsoC = sampleQso();
$popupQsoC['id'] = 1203;
$popupQsoC['call'] = 'DL2ONE';
$popupQsoC['email'] = 'one@example.org';
$popupQsoC['name'] = 'Bernd';
$popupLookups = [];
$popupConfig = new Config(
    wavelogUrl: 'https://wavelog.test',
    wavelogToken: 'wl2_test',
    publicBaseUrl: 'http://testserver',
    smtpHost: 'smtp.test',
    smtpFrom: 'qsl@example.org',
    dataDir: tempDir(),
    defaultDesign: testCardPath(),
);
$popupFake = new FakeWavelog(qsos: [$popupQsoA, $popupQsoB, $popupQsoC]);
$popupApp = new Application(
    $popupConfig,
    $popupFake,
    new SmtpMailer($popupConfig, static function (array $message): void {
    }),
    static function (string $call) use (&$popupLookups): string {
        $popupLookups[] = $call;
        return 'qrz-' . strtolower($call) . '@example.org';
    },
);
$popupHome = $popupApp->handle('GET', '/');
check(
    $popupHome->status === 200
    && str_contains($popupHome->body, 'class="callsign-open"')
    && str_contains($popupHome->body, '<strong class="callsign">DL1POP</strong>')
    && str_contains($popupHome->body, 'id="callsign-popup"')
    && str_contains($popupHome->body, 'popup_status') === false
    && str_contains($popupHome->body, 'Bestätigung und Upload stehen mit Datum')
    && str_contains($popupHome->body, 'callsign-popup-section')
    && str_contains($popupHome->body, 'callsign-popup-save')
    && str_contains($popupHome->body, 'disabled'),
    'Übersicht macht das Rufzeichen klickbar und enthält das Popup'
);
$popupInfo = json_decode($popupApp->handle('GET', '/qso-info', ['qso_id' => '1201', 'station_id' => '1'])->body, true);
check(
    is_array($popupInfo) && !empty($popupInfo['ok'])
    && ($popupInfo['callsign'] ?? '') === 'DL1POP'
    && ($popupInfo['email'] ?? '') === 'alt@example.org'
    && str_contains(json_encode($popupInfo['owner']), 'Anna Beispiel')
    && str_contains(json_encode($popupInfo['fields']), '57')
    && str_contains(json_encode($popupInfo['fields']), 'RST empfangen')
    && !str_contains(json_encode($popupInfo['fields']), 'QSL gesendet')
    && str_contains(json_encode($popupInfo['fields_after_rst'] ?? []), 'QSL gesendet')
    && ($popupInfo['matches'] ?? 0) === 2,
    'Popup liefert QSO-Daten, Inhaber und die Trefferzahl'
);
$popupSend = $popupApp->store->createSend(1203, 1, 'DL2ONE', 'one@example.org', 'qso', pngBytes(), $popupQsoC);
$popupApp->store->markSent((string) $popupSend['token']);
$popupApp->store->markConfirmed((string) $popupSend['token']);
$popupApp->store->saveUpload((string) $popupSend['token'], 'karte.png', pngBytes());
$popupStatusInfo = json_decode($popupApp->handle('GET', '/qso-info', ['qso_id' => '1203', 'station_id' => '1'])->body, true);
check(
    ($popupStatusInfo['confirm']['state'] ?? '') === 'confirmed'
    && ($popupStatusInfo['confirm']['date'] ?? '') !== ''
    && ($popupStatusInfo['upload']['state'] ?? '') === 'present'
    && ($popupStatusInfo['upload']['date'] ?? '') !== '',
    'Popup zeigt Bestätigung und Upload mit Datum'
);
$popupAbort = $popupApp->handle('POST', '/qso-info/status', [], ['qso_id' => '1203', 'station_id' => '1', 'aktion' => 'confirm_open']);
check(
    $popupAbort->status === 409
    && ($popupApp->store->latestByQso(1203)['confirmed_at'] ?? '') !== '',
    'Statusänderung ohne Extra-Bestätigung bleibt ohne Wirkung'
);
$popupOpen = json_decode($popupApp->handle('POST', '/qso-info/status', [], [
    'qso_id' => '1203', 'station_id' => '1', 'aktion' => 'confirm_open', 'bestaetigt' => '1',
])->body, true);
check(
    ($popupOpen['confirm']['state'] ?? '') === 'open'
    && empty($popupApp->store->latestByQso(1203)['confirmed_at'])
    && ($popupFake->qsos[1203]['qsl_rcvd'] ?? '') === 'N',
    'Bestätigte Statusänderung öffnet die Bestätigung wieder'
);
$popupUploadClear = json_decode($popupApp->handle('POST', '/qso-info/status', [], [
    'qso_id' => '1203', 'station_id' => '1', 'aktion' => 'upload_clear', 'bestaetigt' => '1',
])->body, true);
check(
    ($popupUploadClear['upload']['state'] ?? '') !== 'present'
    && empty($popupApp->store->latestByQso(1203)['uploaded_at']),
    'Zurückgesetzter Upload erlaubt einen neuen Upload'
);
$popupAsk = json_decode($popupApp->handle('POST', '/qso-info/email', [], [
    'qso_id' => '1201', 'station_id' => '1', 'email' => 'neu@example.org',
])->body, true);
check(
    !empty($popupAsk['ask_all']) && (int) ($popupAsk['matches'] ?? 0) === 2
    && ($popupApp->store->callbookLookup(1201)['email'] ?? '') !== 'neu@example.org',
    'Adressänderung bei mehreren QSOs fragt zuerst nach allen Treffern'
);
$popupOne = json_decode($popupApp->handle('POST', '/qso-info/email', [], [
    'qso_id' => '1203', 'station_id' => '1', 'email' => 'solo@example.org',
])->body, true);
check(
    !empty($popupOne['ok']) && ($popupOne['email'] ?? '') === 'solo@example.org'
    && ($popupApp->store->callbookLookup(1203)['email_source'] ?? '') === 'manual'
    && !empty($popupOne['offer_lock']),
    'Einzelnes QSO übernimmt die neue Adresse und bietet die Sperre an'
);
$popupAll = json_decode($popupApp->handle('POST', '/qso-info/email', [], [
    'qso_id' => '1201', 'station_id' => '1', 'email' => 'alle@example.org', 'apply_all' => '1',
])->body, true);
check(
    !empty($popupAll['ok'])
    && ($popupApp->store->callbookLookup(1201)['email'] ?? '') === 'alle@example.org'
    && ($popupApp->store->callbookLookup(1202)['email'] ?? '') === 'alle@example.org',
    'Adressänderung für alle Treffer gilt für jedes QSO des Rufzeichens'
);
$popupLock = json_decode($popupApp->handle('POST', '/qso-info/sperre', [], [
    'qso_id' => '1201', 'station_id' => '1', 'locked' => '1', 'email' => 'alle@example.org',
])->body, true);
$popupLockedPage = $popupApp->handle('GET', '/');
check(
    !empty($popupLock['locked'])
    && $popupApp->store->isCallsignLocked('DL1POP')
    && str_contains($popupLockedPage->body, 'email-lock is-locked')
    && str_contains($popupLockedPage->body, 'alle@example.org'),
    'Gesperrte Adresse zeigt das rote geschlossene Schloss'
);
$popupFake->qsos[1201]['email'] = 'wavelog-neu@example.org';
$popupFake->qsos[1204] = $popupQsoA;
$popupFake->qsos[1204]['id'] = 1204;
$popupFake->qsos[1204]['email'] = 'frisch@example.org';
$popupFake->qsos[1204]['qso_date'] = '2026-06-03 16:00:00';
$popupLookups = [];
$popupRun = $popupApp->lookupMissingAddresses();
$popupAfter = $popupApp->handle('GET', '/');
$popupNewInfo = json_decode($popupApp->handle('GET', '/qso-info', ['qso_id' => '1204', 'station_id' => '1'])->body, true);
check(
    !in_array('DL1POP', $popupLookups, true)
    && str_contains($popupAfter->body, 'alle@example.org')
    && !str_contains($popupAfter->body, 'wavelog-neu@example.org')
    && ($popupNewInfo['email'] ?? '') === 'alle@example.org'
    && !empty($popupNewInfo['locked']),
    'Adresslauf und neu geladenes QSO überschreiben die gesperrte Adresse nicht'
);
$popupUnlock = json_decode($popupApp->handle('POST', '/qso-info/sperre', [], [
    'qso_id' => '1201', 'station_id' => '1', 'locked' => '0',
])->body, true);
check(empty($popupUnlock['locked']) && !$popupApp->store->isCallsignLocked('DL1POP'), 'Dasselbe Schloss entsperrt die Adresse wieder');
$popupResetSend = json_decode($popupApp->handle('POST', '/qso-info/status', [], [
    'qso_id' => '1203', 'station_id' => '1', 'aktion' => 'send_reset', 'bestaetigt' => '1',
])->body, true);
check(
    ($popupResetSend['send']['state'] ?? '') === 'none'
    && $popupApp->store->latestByQso(1203) === null
    && ($popupFake->qsos[1203]['qsl_sent'] ?? '') === 'N',
    'Zurückgesetzter Versand macht einen erneuten Versand möglich'
);
$popupRecv = $popupApp->handle('GET', '/erhaltene-karten', ['hide_wavelog_uploaded' => '0', 'filter_submitted' => '1']);
$popupReq = $popupApp->handle('GET', '/anfragen');
check(
    $popupRecv->status === 200 && str_contains($popupRecv->body, 'id="callsign-popup"')
    && $popupReq->status === 200 && str_contains($popupReq->body, 'id="callsign-popup"'),
    'Erhaltene Karten und QSL-Anfragen enthalten dasselbe Rufzeichen-Popup'
);
$popupCss = (string) file_get_contents(QSLMAIL_ROOT . '/public/static/app.css');
check(
    preg_match('/\.callsign-popup-dialog \{[^}]*background: var\(--bs-body-bg, #222222\);[^}]*color: var\(--bs-body-color, #ffffff\);/', $popupCss) === 1
    && preg_match('/\.callsign-popup-head \{[^}]*background: var\(--bs-body-bg, #222222\);/', $popupCss) === 1
    && !preg_match('/\.callsign-popup-dialog \{[^}]*background: var\(--qsl-surface\);/', $popupCss)
    && !preg_match('/\.callsign-popup-head \{[^}]*background: var\(--qsl-surface\);/', $popupCss)
    && str_contains($popupCss, '--qsl-callsign-link: #6cb6ff')
    && str_contains($popupCss, 'html[data-qsl-page="light"]')
    && str_contains($popupCss, '--qsl-callsign-link: #1558b0')
    && preg_match('/\.callsign-open \.callsign \{[^}]*color: var\(--qsl-callsign-link\);[^}]*text-decoration: underline;/', $popupCss) === 1
    && str_contains($popupHome->body, "document.documentElement.setAttribute('data-qsl-page'")
    && str_contains($popupRecv->body, "document.documentElement.setAttribute('data-qsl-page'")
    && str_contains($popupReq->body, "document.documentElement.setAttribute('data-qsl-page'"),
    'Popup nutzt die Body-Farben des Themes, klickbare Rufzeichen sind blau und unterstrichen'
);
$popupJs = (string) file_get_contents(QSLMAIL_ROOT . '/public/static/callsign-popup.js');
check(
    preg_match('/\.callsign-popup-dialog h3 \{[^}]*font-size: 1\.15rem;[^}]*font-weight: 700;/', $popupCss) === 1
    && preg_match('/\.callsign-popup-sections \{[^}]*grid-template-columns: 1fr 1fr;/', $popupCss) === 1
    && preg_match('/\.callsign-popup-section \{[^}]*border: 1px solid var\(--qsl-border-strong\);/', $popupCss) === 1
    && preg_match('/@media \(max-width: 720px\) \{[^}]*\.callsign-popup-sections \{ grid-template-columns: 1fr; \}/', $popupCss) === 1
    && str_contains($popupCss, '.callsign-popup-save:disabled')
    && str_contains($popupHome->body, 'callsign-popup-qsl')
    && str_contains($popupJs, 'savedEmail')
    && str_contains($popupJs, 'saveBtn.disabled = emailInput.value.trim() === savedEmail.trim()')
    && str_contains($popupJs, 'fields_after_rst'),
    'Popup trennt Abschnitte, bleibt zweispaltig und speichert die Adresse erst nach einer Änderung'
);
$popupFieldQso = $popupQsoA;
$popupFieldQso['id'] = 1205;
$popupFieldQso['call'] = 'DL3QSL';
$popupFieldQso['cqz'] = '14';
$popupFieldQso['ituz'] = '28';
$popupFieldQso['my_gridsquare'] = 'JO40FE';
$popupFieldQso['tx_pwr'] = '100';
$popupFieldQso['operator'] = 'DO4XY';
$popupFieldQso['freq_rx'] = '14200000';
$popupFieldQso['station_callsign'] = 'DO4XY';
$popupFieldQso['qsl_rcvd_via'] = 'E';
$popupFieldQso['qslrdate'] = '2026-12-31';
$popupFieldQso['band_rx'] = '20m';
$popupFake->qsos[1205] = $popupFieldQso;
$popupFieldInfo = json_decode($popupApp->handle('GET', '/qso-info', ['qso_id' => '1205', 'station_id' => '1'])->body, true);
$popupFieldLabels = [];
foreach (($popupFieldInfo['fields_after_rst'] ?? []) as $popupFieldRow) {
    $popupFieldLabels[(string) ($popupFieldRow['label'] ?? '')] = (string) ($popupFieldRow['value'] ?? '');
}
$popupFieldDe = (require QSLMAIL_ROOT . '/lang/de.php')['messages'];
$popupFieldEn = (require QSLMAIL_ROOT . '/lang/en.php')['messages'];
$popupFieldNamed = [
    'cqz' => 'CQ-Zone',
    'ituz' => 'ITU-Zone',
    'my_gridsquare' => 'Grid',
    'tx_pwr' => 'TX-Power',
    'operator' => 'Operator',
    'freq_rx' => 'Empfangsfrequenz',
    'station_callsign' => 'Station',
];
$popupFieldNamedOk = true;
foreach ($popupFieldNamed as $popupFieldKey => $popupFieldLabel) {
    if (($popupFieldDe['popup.qsl.' . $popupFieldKey] ?? '') !== $popupFieldLabel
        || isset($popupFieldLabels[$popupFieldKey])
        || ($popupFieldLabels[$popupFieldLabel] ?? '') === '') {
        $popupFieldNamedOk = false;
    }
}
$popupFieldPlain = ['qsl_rcvd_via', 'qslrdate', 'band_rx', 'qsl_sent_via', 'qslsdate', 'comment', 'notes'];
$popupFieldPlainOk = true;
foreach ($popupFieldPlain as $popupFieldKey) {
    if (($popupFieldDe['popup.qsl.' . $popupFieldKey] ?? '') !== $popupFieldKey
        || ($popupFieldEn['popup.qsl.' . $popupFieldKey] ?? '') !== $popupFieldKey) {
        $popupFieldPlainOk = false;
    }
}
check(
    $popupFieldNamedOk
    && $popupFieldPlainOk
    && ($popupFieldLabels['qsl_rcvd_via'] ?? '') === 'E'
    && ($popupFieldLabels['qslrdate'] ?? '') === '2026-12-31'
    && ($popupFieldLabels['band_rx'] ?? '') === '20m'
    && ($popupFieldEn['popup.qsl.freq_rx'] ?? '') === 'Receive frequency'
    && ($popupFieldEn['popup.qsl.cqz'] ?? '') === 'CQ zone'
    && ($popupFieldEn['popup.qsl.station_callsign'] ?? '') === 'Station',
    'QSL-Abschnitt zeigt Feldbezeichnungen statt der bisher fehlenden Rohschlüssel'
);
QslMail\I18n::use('en');
$popupFieldInfoEn = json_decode($popupApp->handle('GET', '/qso-info', ['qso_id' => '1205', 'station_id' => '1', 'lang' => 'en'])->body, true);
$popupFieldLabelsEn = [];
foreach (($popupFieldInfoEn['fields_after_rst'] ?? []) as $popupFieldRow) {
    $popupFieldLabelsEn[(string) ($popupFieldRow['label'] ?? '')] = (string) ($popupFieldRow['value'] ?? '');
}
QslMail\I18n::use('de');
check(
    ($popupFieldLabelsEn['Receive frequency'] ?? '') === '14200000'
    && ($popupFieldLabelsEn['CQ zone'] ?? '') === '14'
    && ($popupFieldLabelsEn['Station'] ?? '') === 'DO4XY'
    && !isset($popupFieldLabelsEn['freq_rx'])
    && !isset($popupFieldLabelsEn['cqz'])
    && ($popupFieldLabelsEn['qsl_rcvd_via'] ?? '') === 'E',
    'Englisches Popup übersetzt die benannten QSL-Felder und lässt die übrigen Feldnamen stehen'
);

$popupAuthNow = 1_800_100_000;
$popupAuthEnv = new Harness(sampleQso());
$popupAuthApp = $popupAuthEnv->app;
$popupAuthApp->auth = new Auth($popupAuthApp->store, Auth::MODE_LOCAL, static function () use (&$popupAuthNow): int {
    return $popupAuthNow;
}, null, Config::DEFAULT_MIN_PASSWORD_LENGTH, null, 10);
$popupAuthApp->store->createUser('dk0mail', LocalUserDirectory::hashPassword('richtiges-passwort'), AuthUser::ROLE_ADMIN, false);
[, $popupAuthCookie] = loginAs($popupAuthApp, 'dk0mail', 'richtiges-passwort');
$popupAuthCookies = [Auth::SESSION_COOKIE => $popupAuthCookie];
$popupAuthHome = $popupAuthApp->handle('GET', '/', [], [], [], null, $popupAuthCookies);
preg_match('/id="callsign-popup"[^>]*data-csrf="([^"]*)"/', $popupAuthHome->body, $popupAuthCsrfMatch);
$popupAuthCsrf = (string) ($popupAuthCsrfMatch[1] ?? '');
$popupAuthSession = $popupAuthApp->store->findSession(hash('sha256', (string) $popupAuthCookie), $popupAuthNow);
$popupGuestInfo = $popupAuthApp->handle('GET', '/qso-info', ['qso_id' => '42', 'station_id' => '1']);
$popupGuestEmail = $popupAuthApp->handle('POST', '/qso-info/email', [], ['qso_id' => '42', 'station_id' => '1', 'email' => 'neu@example.org']);
$popupBadCsrf = $popupAuthApp->handle('POST', '/qso-info/email', [], [
    'qso_id' => '42', 'station_id' => '1', 'email' => 'neu@example.org', 'csrf_token' => 'falsch',
], [], null, $popupAuthCookies);
$popupAuthSave = json_decode($popupAuthApp->handle('POST', '/qso-info/email', [], [
    'qso_id' => '42', 'station_id' => '1', 'email' => 'neu@example.org', 'csrf_token' => $popupAuthCsrf,
], [], null, $popupAuthCookies)->body, true);
$popupAuthNow += 10 * 60;
$popupIdleEmail = $popupAuthApp->handle('POST', '/qso-info/email', [], [
    'qso_id' => '42', 'station_id' => '1', 'email' => 'spaeter@example.org', 'csrf_token' => $popupAuthCsrf,
], [], null, $popupAuthCookies);
$popupGuestInfoJson = json_decode($popupGuestInfo->body, true);
$popupGuestEmailJson = json_decode($popupGuestEmail->body, true);
$popupBadCsrfJson = json_decode($popupBadCsrf->body, true);
$popupIdleEmailJson = json_decode($popupIdleEmail->body, true);
$popupJsSafe = (string) file_get_contents(QSLMAIL_ROOT . '/public/static/callsign-popup.js');
check(
    str_contains($popupAuthHome->body, 'type="email"')
    && str_contains($popupAuthHome->body, 'name="email"')
    && !preg_match('/<input[^>]*name="email"[^>]*pattern=/', $popupAuthHome->body)
    && $popupAuthCsrf !== ''
    && $popupAuthCsrf === (string) ($popupAuthSession['csrf_token'] ?? '')
    && $popupGuestInfo->status === 401
    && ($popupGuestInfo->headers['Content-Type'] ?? '') === 'application/json; charset=UTF-8'
    && ($popupGuestInfoJson['ok'] ?? true) === false
    && str_contains((string) ($popupGuestInfoJson['error'] ?? ''), 'Anmeldung')
    && $popupGuestEmail->status === 401
    && ($popupGuestEmailJson['ok'] ?? true) === false
    && $popupBadCsrf->status === 403
    && ($popupBadCsrf->headers['Content-Type'] ?? '') === 'application/json; charset=UTF-8'
    && !str_contains($popupBadCsrf->body, '<html')
    && str_contains((string) ($popupBadCsrfJson['error'] ?? ''), 'Sicherheitstoken')
    && !empty($popupAuthSave['ok'])
    && ($popupAuthSave['email'] ?? '') === 'neu@example.org'
    && $popupIdleEmail->status === 401
    && ($popupIdleEmail->headers['Content-Type'] ?? '') === 'application/json; charset=UTF-8'
    && ($popupIdleEmailJson['ok'] ?? true) === false
    && str_contains((string) ($popupIdleEmailJson['error'] ?? ''), 'Anmeldung')
    && str_contains((string) setCookieHeader($popupIdleEmail, Auth::SESSION_COOKIE), 'Max-Age=0')
    && str_contains($popupJsSafe, 'JSON.parse')
    && !str_contains($popupJsSafe, 'res.json()'),
    'Popup-Adresse bleibt ohne pattern; Anmeldefehler kommen als JSON, und eine gültige Änderung wird gespeichert'
);

require __DIR__ . '/installer_tests.php';
require __DIR__ . '/backup_tests.php';

echo "\n{$passed} bestanden, {$failures} fehlgeschlagen\n";
exit($failures === 0 ? 0 : 1);
