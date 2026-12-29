<?php
declare(strict_types=1);

use QslMail\Auth;
use QslMail\AuthUser;
use QslMail\Backup;
use QslMail\CardLayout;
use QslMail\I18n;
use QslMail\LocalUserDirectory;
use QslMail\Response;
use QslMail\ZipFile;

// --- Sicherung und Wiederherstellung ---

$bkEnv = new Harness(sampleQso());
$bkApp = $bkEnv->app;
$bkStore = $bkApp->store;
$bkStore->useAccount(1);
$bkApp->config->smtpPassword = 'smtp-geheim-4711';
$bkApp->config->wavelogToken = 'wl2_configgeheim4711';
file_put_contents($bkStore->dataDir . '/secret.key', "schluessel-geheim-4711\n");
file_put_contents($bkStore->dataDir . '/posteingang.log', "logzeile-4711\n");
$bkImg = pngBytes(300, 200);
$bkSend = $bkStore->createSend(42, 1, 'DL1ABC', 'a@example.org', 'qso', $bkImg, sampleQso());
$bkUpload = $bkStore->saveUpload($bkSend['token'], 'antwort.png', $bkImg);
$bkOwn = $bkStore->addDesign('own', 'Eigenes', $bkImg);
$bkShared = $bkStore->addDesign('blank', 'Gemeinsam', $bkImg);
$bkSharedFile = $bkStore->getDesign($bkShared)['file_name'];
$bkStore->saveLayout((string) $bkOwn, CardLayout::normalize(['elements' => []]));
$bkStore->saveLogo(1, (string) $bkOwn, $bkImg);
$bkStore->setSetting('bk_test', 'vorher');

$bkDownload = static function (Response $r): string {
    $bytes = $r->tempFile !== null ? (string) file_get_contents($r->tempFile) : '';
    if ($r->tempFile !== null) {
        unlink($r->tempFile);
    }
    return $bytes;
};
$bkUnpack = static function (string $zip): array {
    $file = uploadFile($zip)['tmp_name'];
    $out = [];
    $in = fopen($file, 'rb');
    foreach (ZipFile::entries($file) as $name => $entry) {
        $out[$name] = ZipFile::at($in, $entry['offset'], $entry['size']);
    }
    fclose($in);
    return $out;
};
/** Repacks entries; $change edits the manifest after the checksums were computed. */
$bkPack = static function (array $entries, ?callable $change = null): string {
    $manifest = json_decode($entries['manifest.json'], true);
    unset($entries['manifest.json']);
    $manifest['files'] = array_map(static fn(string $b): array => ['size' => strlen($b), 'sha256' => hash('sha256', $b)], $entries);
    if ($change !== null) {
        $change($manifest, $entries);
    }
    $entries['manifest.json'] = json_encode($manifest);
    $list = [];
    foreach ($entries as $name => $content) {
        $list[] = ['name' => $name, 'content' => $content];
    }
    return \QslMail\ZipBuilder::build($list);
};
$bkWithDb = static function (array $entries, string $sql) use ($bkPack): string {
    $file = uploadFile($entries['data/qslmail.db'])['tmp_name'];
    $db = new PDO('sqlite:' . $file);
    $db->exec($sql);
    $db = null;
    $entries['data/qslmail.db'] = (string) file_get_contents($file);
    return $bkPack($entries);
};
$bkStage = static fn(string $zip): Response => $bkApp->handle('POST', '/sicherung/pruefen', [], [], ['archive' => uploadFile($zip, 'sicherung.zip')]);
$bkId = static function (Response $r): string {
    parse_str((string) parse_url($r->headers['Location'] ?? '', PHP_URL_QUERY), $q);
    return (string) ($q['pruefung'] ?? '');
};
$bkRefused = static function (string $zip, string $code) use ($bkStage): bool {
    $r = $bkStage($zip);
    return $r->status === 422 && str_contains($r->body, htmlspecialchars(I18n::t('backup.error.' . $code), ENT_QUOTES));
};

$bkPage = $bkApp->handle('GET', '/sicherung');
$bkPageEn = $bkApp->handle('GET', '/sicherung', ['lang' => 'en']);
check($bkPage->status === 200 && str_contains($bkPage->body, 'Sicherung herunterladen') && str_contains($bkPage->body, 'config.toml')
    && str_contains($bkPage->body, 'data-help-page="backup"') && str_contains($bkApp->handle('GET', '/')->body, 'href="/sicherung')
    && str_contains($bkPageEn->body, 'Download backup') && str_contains($bkPageEn->body, 'config.toml and the credentials') && !preg_match('/\bbackup\.[a-z_]+/', $bkPageEn->body),
    'Ohne Anmeldung ist die Sicherungsseite auf Deutsch und Englisch erreichbar und nennt config.toml');

$bkResp = $bkApp->handle('POST', '/sicherung/erstellen');
$bkZip = $bkDownload($bkResp);
$bkEntries = $bkUnpack($bkZip);
$bkManifest = json_decode($bkEntries['manifest.json'], true);
$bkOwnFile = 'data/designs/1/eigene/' . $bkStore->getDesign($bkOwn)['file_name'];
check(($bkResp->headers['Content-Type'] ?? '') === 'application/zip' && str_contains($bkResp->headers['Content-Disposition'], 'attachment; filename="qsl-mail-sicherung-')
    && $bkManifest['format'] === Backup::FORMAT && $bkManifest['version'] === Backup::VERSION
    && str_starts_with($bkEntries['data/qslmail.db'], 'SQLite format 3')
    && ($bkEntries['data/cards/' . $bkSend['card_name']] ?? '') === $bkImg
    && ($bkEntries['data/uploads/' . basename($bkUpload)] ?? '') === $bkImg
    && isset($bkEntries[$bkOwnFile], $bkEntries['data/logos/1/' . $bkOwn . '.png'], $bkEntries['shared-cards/' . $bkSharedFile]),
    'Sicherung enthält Datenbank, Karten, Gegenkarten, Designs und Logos');
check(!str_contains($bkZip, 'geheim-4711') && !str_contains($bkZip, 'configgeheim4711') && !str_contains($bkZip, 'logzeile-4711')
    && glob($bkStore->dataDir . '/' . Backup::WORK_DIR . '/*') === [],
    'Sicherung lässt Zugangsdaten der Konfiguration, Schlüssel und Logs aus');

$bkStore->setSetting('bk_test', 'nachher');
$bkStore->removeDesign($bkOwn);
$bkStore->removeDesign($bkShared);
$bkStore->deleteLogo(1, (string) $bkOwn);
unlink($bkUpload);
$bkLater = $bkStore->createSend(43, 1, 'DL2XYZ', 'b@example.org', 'qso', $bkImg, sampleQso());

check($bkRefused('kein zip', 'format') && $bkRefused(\QslMail\ZipBuilder::build([['name' => 'a.txt', 'content' => 'x']]), 'format'),
    'Fremde Dateien werden als Sicherung abgelehnt');
$bkDamaged = $bkZip;
$bkDamaged[2000] = $bkDamaged[2000] === 'x' ? 'y' : 'x';
check($bkRefused(substr($bkZip, 0, intdiv(strlen($bkZip), 2)), 'incomplete')
    && $bkRefused($bkDamaged, 'incomplete')
    && $bkRefused($bkPack($bkEntries, static function (array &$m, array &$e): void { unset($e['data/qslmail.db']); }), 'incomplete')
    && $bkRefused($bkPack($bkEntries, static function (array &$m): void { $m['files']['data/cards/fehlt.png'] = ['size' => 1, 'sha256' => 'x']; }), 'incomplete')
    && $bkRefused($bkPack($bkEntries, static function (array &$m): void { $m['files']['data/qslmail.db']['sha256'] = str_repeat('0', 64); }), 'incomplete')
    && $bkRefused($bkPack(['data/qslmail.db' => 'kaputt'] + $bkEntries), 'incomplete'),
    'Unvollständige und beschädigte Sicherungen werden abgelehnt');
check($bkRefused($bkPack($bkEntries, static function (array &$m): void { $m['version'] = Backup::VERSION + 1; }), 'newer')
    && $bkRefused($bkWithDb($bkEntries, 'ALTER TABLE sends ADD COLUMN zukunft TEXT'), 'newer')
    && $bkRefused($bkWithDb($bkEntries, 'CREATE TABLE zukunft (id INTEGER)'), 'newer'),
    'Sicherungen aus einem neueren Format werden abgelehnt');
check($bkRefused($bkPack($bkEntries + ['data/cards/../../boese.php' => 'x']), 'incomplete')
    && $bkRefused($bkPack($bkEntries + ['data/secret.key' => 'x']), 'incomplete')
    && $bkRefused($bkWithDb($bkEntries, "UPDATE sends SET upload_name = '../secret.key'"), 'incomplete')
    && $bkRefused($bkWithDb($bkEntries, 'CREATE TRIGGER t AFTER INSERT ON sends BEGIN DELETE FROM sends; END'), 'incomplete'),
    'Sicherungen mit fremden Pfaden oder Triggern werden abgelehnt');

$bkStaged = $bkId($bkStage($bkZip));
$bkConfirm = $bkApp->handle('GET', '/sicherung', ['pruefung' => $bkStaged]);
$bkUnconfirmed = $bkApp->handle('POST', '/sicherung/wiederherstellen', [], ['pruefung' => $bkStaged]);
check($bkStaged !== '' && str_contains($bkConfirm->body, 'name="bestaetigt" value="1" required') && $bkUnconfirmed->status === 422
    && $bkStore->getSetting('bk_test') === 'nachher' && !is_file($bkUpload),
    'Ohne Bestätigung ersetzt die Wiederherstellung nichts');
$bkApp->handle('POST', '/sicherung/abbrechen', [], ['pruefung' => $bkStaged]);
check($bkApp->handle('POST', '/sicherung/wiederherstellen', [], ['pruefung' => $bkStaged, 'bestaetigt' => '1'])->status === 422
    && $bkStore->getSetting('bk_test') === 'nachher', 'Abgebrochene Wiederherstellung lässt sich nicht mehr ausführen');

$bkUp = str_repeat('ab', 16);
$bkHalf = intdiv(strlen($bkZip), 2);
$bkP1 = $bkApp->handle('POST', '/sicherung/teil', [], ['upload' => $bkUp, 'offset' => '0'], ['part' => uploadFile(substr($bkZip, 0, $bkHalf))]);
$bkWrong = $bkApp->handle('POST', '/sicherung/teil', [], ['upload' => $bkUp, 'offset' => '5'], ['part' => uploadFile('x')]);
$bkP2 = $bkApp->handle('POST', '/sicherung/teil', [], ['upload' => $bkUp, 'offset' => (string) $bkHalf], ['part' => uploadFile(substr($bkZip, $bkHalf))]);
$bkStaged = $bkId($bkApp->handle('POST', '/sicherung/pruefen', [], ['upload' => $bkUp]));
check($bkP1->status === 200 && $bkWrong->status === 422 && $bkP2->status === 200 && $bkStaged !== '', 'Sicherungen lassen sich in Teilen hochladen');

$bkLock = fopen($bkStore->dataDir . '/posteingang.lock', 'c');
flock($bkLock, LOCK_EX);
$bkBusy = $bkApp->handle('POST', '/sicherung/wiederherstellen', [], ['pruefung' => $bkStaged, 'bestaetigt' => '1']);
fclose($bkLock);
check($bkBusy->status === 422 && $bkStore->getSetting('bk_test') === 'nachher', 'Während eines Hintergrundlaufs wird nicht wiederhergestellt');

$bkDone = $bkApp->handle('POST', '/sicherung/wiederherstellen', [], ['pruefung' => $bkStaged, 'bestaetigt' => '1']);
check(str_contains($bkDone->headers['Location'] ?? '', 'meldung=wiederhergestellt')
    && $bkStore->getSetting('bk_test') === 'vorher' && $bkStore->getByToken($bkLater['token']) === null
    && !is_file($bkStore->cardDir . '/' . $bkLater['card_name'])
    && file_get_contents($bkUpload) === $bkImg && is_file($bkStore->logoPath(1, (string) $bkOwn))
    && $bkStore->visibleDesign($bkOwn) !== null && is_file($bkStore->designFilePath($bkStore->getDesign($bkOwn)))
    && is_file($bkStore->designFilePath($bkStore->getDesign($bkShared)))
    && file_get_contents($bkStore->dataDir . '/secret.key') === "schluessel-geheim-4711\n",
    'Bestätigte Wiederherstellung ersetzt Datenbank und Dateien');

$bkStaged = $bkId($bkStage($bkZip));
file_put_contents($bkStore->dataDir . '/' . Backup::WORK_DIR . '/' . $bkStaged . '/data/qslmail.db', str_repeat('kaputt', 1000));
$bkStore->setSetting('bk_test', 'bleibt');
$bkFailed = $bkApp->handle('POST', '/sicherung/wiederherstellen', [], ['pruefung' => $bkStaged, 'bestaetigt' => '1']);
check($bkFailed->status === 500 && $bkStore->getSetting('bk_test') === 'bleibt' && is_file($bkUpload),
    'Scheitert das Ersetzen, bleiben die bisherigen Daten erhalten');

$bkApp->crossSite = true;
$bkCross = $bkApp->handle('POST', '/sicherung/erstellen');
$bkApp->crossSite = false;
check($bkCross->status === 403 && $bkApp->handle('GET', '/sicherung/erstellen')->status === 404, 'Sicherung entsteht nur per POST von der eigenen Seite');

$bkMany = tempDir();
file_put_contents($bkMany . '/a', 'abc');
$bkList = [];
for ($i = 0; $i < 3; $i++) {
    $bkList['f' . $i] = $bkMany . '/a';
}
ZipFile::write($bkMany . '/many.zip', $bkList, null, null, 1);
check(str_contains((string) file_get_contents($bkMany . '/many.zip'), "PK\x06\x06") && ($bkUnpack((string) file_get_contents($bkMany . '/many.zip'))['f2'] ?? '') === 'abc', 'ZIP64-Angaben großer Archive werden gelesen');
unlink($bkMany . '/many.zip');

$bkApp->auth = new Auth($bkStore, Auth::MODE_LOCAL);
$bkStore->createUser('chefin', LocalUserDirectory::hashPassword('chefin-passwort-1'), AuthUser::ROLE_ADMIN, false);
$bkStore->createUser('helfer', LocalUserDirectory::hashPassword('helfer-passwort-1'), AuthUser::ROLE_OPERATOR, false);
$bkChef = [Auth::SESSION_COOKIE => loginAs($bkApp, 'chefin', 'chefin-passwort-1')[1]];
$bkHelfer = [Auth::SESSION_COOKIE => loginAs($bkApp, 'helfer', 'helfer-passwort-1')[1]];
$bkHelferHome = $bkApp->handle('GET', '/konto', [], [], [], null, $bkHelfer)->body;
$bkDenied = $bkApp->handle('GET', '/sicherung', [], [], [], null, $bkHelfer)->status === 403 && !str_contains($bkHelferHome, '/sicherung');
foreach (['erstellen', 'teil', 'pruefen', 'wiederherstellen', 'abbrechen'] as $bkAction) {
    $bkDenied = $bkDenied && $bkApp->handle('POST', '/sicherung/' . $bkAction, [], ['csrf_token' => csrfFrom($bkHelferHome)], [], null, $bkHelfer)->status === 403;
}
check($bkDenied && $bkApp->handle('GET', '/sicherung')->status === 303 && $bkApp->handle('POST', '/sicherung/erstellen', [], [], [], null, $bkChef)->status === 403,
    'Mit Anmeldung dürfen nur Administratoren sichern und wiederherstellen');

$bkCsrf = csrfFrom($bkApp->handle('GET', '/sicherung', [], [], [], null, $bkChef)->body);
$bkPost = static fn(string $a, array $p = [], array $f = []): Response => $bkApp->handle('POST', '/sicherung/' . $a, [], $p + ['csrf_token' => $bkCsrf], $f, null, $bkChef);
$bkNoAdmin = $bkPost('pruefen', [], ['archive' => uploadFile($bkZip)]);
$bkAdminZip = $bkDownload($bkPost('erstellen'));
$bkStaged = $bkId($bkPost('pruefen', [], ['archive' => uploadFile($bkAdminZip)]));
$bkOther = [Auth::SESSION_COOKIE => loginAs($bkApp, 'chefin', 'chefin-passwort-1')[1]];
$bkForeign = $bkApp->handle('GET', '/sicherung', ['pruefung' => $bkStaged], [], [], null, $bkOther);
$bkDone = $bkPost('wiederherstellen', ['pruefung' => $bkStaged, 'bestaetigt' => '1']);
check($bkNoAdmin->status === 422 && str_contains($bkNoAdmin->body, 'keinen aktiven Administrator') && $bkForeign->status === 410
    && str_starts_with($bkDone->headers['Location'] ?? '', '/anmelden?wiederhergestellt=1')
    && str_contains($bkApp->handle('GET', '/anmelden', ['wiederhergestellt' => '1'])->body, 'Bitte erneut anmelden')
    && $bkApp->handle('GET', '/konto', [], [], [], null, $bkHelfer)->status === 303
    && ($bkStore->listAuthLog(1)[0]['event'] ?? '') === 'backup_restored',
    'Wiederherstellung mit Anmeldung verlangt einen Administrator im Archiv und beendet alle Sitzungen');
