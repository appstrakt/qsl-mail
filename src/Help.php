<?php
declare(strict_types=1);

namespace QslMail;

/**
 * German page help, context tips and handbook. Texts describe only what the
 * templates and routes actually do. No tokens, passwords or other secrets.
 */
final class Help
{
    /** @return list<string> */
    public static function pageIds(): array
    {
        return [
            'overview',
            'received',
            'templates',
            'design',
            'designer',
            'protocol',
            'account',
            'users',
            'login',
            'preview',
            'confirm',
            'handbook',
        ];
    }

    /**
     * @return array{title: string, intro: string, items: list<string>, short: bool}
     */
    public static function page(string $id): array
    {
        $pages = self::pages();
        if (!isset($pages[$id])) {
            throw new \InvalidArgumentException('Unbekannte Hilfeseite.');
        }
        return $pages[$id];
    }

    public static function tip(string $id): string
    {
        $tips = self::tips();
        if (!isset($tips[$id])) {
            throw new \InvalidArgumentException('Unbekannter Hilfehinweis.');
        }
        return $tips[$id];
    }

    /**
     * @return list<array{id: string, title: string, paragraphs: list<string>}>
     */
    public static function handbook(): array
    {
        return [
            [
                'id' => 'anmeldung',
                'title' => 'Einrichtung der Anmeldung',
                'paragraphs' => [
                    'Der Anmeldemodus steht in der Konfiguration unter [auth] mode. Ohne Umstellung (off) sind die Betreiberseiten ohne Anmeldung erreichbar, und der Abruf läuft mit dem in der Konfiguration hinterlegten Wavelog-Token.',
                    'Mit local melden sich eigene Benutzer mit Benutzername und Passwort an. Mit wavelog melden sich Wavelog-Konten mit dem Rufzeichen an. In beiden Modi sind die Betreiberseiten geschützt. Bestätigungslinks der Gegenstationen, das Kartenbild und hochgeladene Karten bleiben ohne Anmeldung erreichbar.',
                    'Eine Sitzung gilt 12 Stunden. Nach 5 Fehlversuchen für einen Namen oder 50 insgesamt innerhalb von 15 Minuten ist die Anmeldung vorübergehend gesperrt.',
                ],
            ],
            [
                'id' => 'erster-admin',
                'title' => 'Erster Administrator',
                'paragraphs' => [
                    'Im Modus local legt man den ersten Administrator vor dem Einschalten auf dem Server an: php bin/benutzer.php admin-anlegen <name>. Das Passwort wird verdeckt abgefragt. Danach mode = "local" setzen.',
                    'Dieser erste Administrator übernimmt die bisherigen Daten und kann ohne eigenen Token mit dem Konfigurationstoken weiterarbeiten, bis unter Konto ein eigener Token hinterlegt ist. Weitere Benutzer legt ein Administrator unter Benutzer an.',
                    'Im Modus wavelog ist Administrator das Wavelog-Konto, dem der in der Konfiguration eingetragene Token gehört. Alle anderen angemeldeten Wavelog-Konten sind Betreiber. Konten werden in Wavelog verwaltet; die Seite Benutzer zeigt nur, wer sich angemeldet hat.',
                    'Ausgesperrt im Modus local: php bin/benutzer.php passwort-setzen <name> setzt ein neues Passwort und beendet die Sitzungen dieses Benutzers.',
                ],
            ],
            [
                'id' => 'token',
                'title' => 'Eigener Wavelog-Token und nötige Rechte',
                'paragraphs' => [
                    'Unter Konto hinterlegt jedes Konto seinen persönlichen Wavelog-API-v2-Token. qsl-mail prüft ihn bei Wavelog, speichert ihn verschlüsselt und zeigt ihn danach nicht mehr an, nur die letzten vier Zeichen.',
                    'Ohne die Rechte station:read, qso:read und qso:write wird der Token nicht gespeichert. Empfohlen sind zusätzlich lookup:read (Namenssuche über Wavelog) und confirmation:read (schnellere Ermittlung elektronischer Bestätigungen). Fehlen nur diese beiden, wird der Token trotzdem gespeichert und die Einschränkung genannt.',
                    'Im Modus wavelog muss der Token zum angemeldeten Wavelog-Konto gehören. Ohne Token zeigt qsl-mail dem Konto keine QSOs. Mit Verbindung prüfen lässt sich ein hinterlegter Token testen.',
                    'Im Modus wavelog dient der persönliche Token bei der ersten Anmeldung, bei vergessenem Passwort oder bei einer Sperre statt des Passworts. Danach legt man unter Konto ein eigenes Passwort fest.',
                ],
            ],
            [
                'id' => 'versand',
                'title' => 'Versand',
                'paragraphs' => [
                    'Auf der Übersicht das Stationsprofil wählen. Die Liste zeigt die QSOs dieser Station. Hinter dem Rufzeichen steht die Flagge des Herkunftslands, wenn Wavelog DXCC oder Land zum QSO liefert. Darüberfahren, Fokussieren oder Antippen zeigt den deutschen Landesnamen. Fehlt das Land, bleibt die Stelle leer. Die Übersicht zeigt eine Adresse aus dem QSO oder aus dem gespeicherten Ergebnis. Fehlt sie, holt der Hintergrundlauf sie bei QRZ und danach bei HamQTH. Solange die Adresse fehlt, steht „Adresse wird gesucht“ und das QSO lässt sich nicht zum Versand auswählen.',
                    'Den Hintergrundlauf startet php bin/adressen.php. Auf dem Server soll der Befehl etwa alle 15 Minuten laufen, zum Beispiel per crontab oder als geplante Aufgabe in Plesk. Ein zweiter Lauf startet nicht, solange der erste noch arbeitet. Von Hand geht derselbe Befehl. Jeder Lauf schreibt sein Ergebnis nach data/adressen.log.',
                    'Rufzeichen und Benutzername zeigen die 0 als durchgestrichene Null. Das gilt nur für die Anzeige. Gespeichert und gesucht wird die normale Ziffer 0. Datum, Frequenz und RST bleiben unverändert.',
                    'PSE QSL, TNX QSL und der Kommentar werden beim Ändern gespeichert und auf die Karte gedruckt. Die Vorschau zeigt die Karte des einzelnen QSOs.',
                    'Vor dem Senden genau ein Kartendesign wählen und die Bestätigung anhaken. Ohne beides wird nichts versendet. Die Wahl gilt für alle Karten dieses Laufs. Optional eine E-Mail-Vorlage wählen.',
                    'Nach erfolgreichem Versand setzt qsl-mail in Wavelog den Papier-QSL-Status. Bei nur PSE QSL ohne TNX QSL wird qsl_sent auf R gesetzt, sonst auf Y mit Versandweg E-Mail und dem heutigen Datum.',
                    'Der Filter „Als gesendet markierte Papier-QSLs ausblenden“ ist standardmäßig aus. Der Filter „Bereits elektronisch bestätigte QSOs ausblenden (LoTW, eQSL, Club Log, QRZ)“ ist standardmäßig an. Wer ihn noch nie umgestellt hat, sieht ihn an. Eine schon gespeicherte Einstellung bleibt erhalten.',
                ],
            ],
            [
                'id' => 'bestaetigung',
                'title' => 'Bestätigung',
                'paragraphs' => [
                    'Die E-Mail enthält einen Bestätigungslink. Die Gegenstation sieht dort die versendete Karte, kann den Empfang bestätigen und optional die eigene Karte als Bild hochladen. Die Seite lässt sich in mehreren Sprachen anzeigen.',
                    'Nach der Bestätigung setzt qsl-mail in Wavelog den Empfang der Papier-QSL. Hochgeladene Gegenkarten bleiben in qsl-mail, weil Wavelog dafür keine Schnittstelle hat. Den Stand zeigt die Übersicht in den Spalten Bestätigung und Upload.',
                ],
            ],
            [
                'id' => 'erhaltene-karten',
                'title' => 'Erhaltene Karten',
                'paragraphs' => [
                    'Unter Erhaltene Karten liegen die Bilder, die Gegenstationen hochgeladen haben. Man kann sie ansehen, einzeln oder gesammelt herunterladen und in Wavelog von Hand einfügen. qsl-mail lädt diese Bilder nicht selbst nach Wavelog.',
                    '„In Wavelog hochgeladen“ merkt den eigenen Arbeitsstand. Der Filter „Bereits in Wavelog hochgeladene Karten ausblenden“ ist standardmäßig an.',
                ],
            ],
            [
                'id' => 'designs',
                'title' => 'Designs und Blanko-Karten',
                'paragraphs' => [
                    'Kartendesign zeigt eigene Designs, Blanko-Karten und die Standardkarte der gewählten Station. Die Standardkarte entsteht aus dem eigenen Wavelog-Stationsprofil, sobald ein Token da ist.',
                    'Eigene Designs kann jedes Konto hochladen, umbenennen und entfernen. Sie sieht nur dieses Konto. Blanko-Karten stellt ein Administrator für alle bereit. Entfernen geht nur, solange kein laufender Versand die Karte nutzt.',
                    'Uploads sind PNG, JPEG oder WebP und müssen ungefähr DIN A6 sein, quer 148 × 105 mm oder hoch 105 × 148 mm. Sie werden auf 150 dpi skaliert.',
                ],
            ],
            [
                'id' => 'designer',
                'title' => 'Kartendesigner',
                'paragraphs' => [
                    'Auf der Kartendesign-Seite öffnet „Layout bearbeiten“ den Designer. Felder und freie Texte setzt man auf die Karte. Schrift, Größe, Farbe, Fett, Ausrichtung und Breite gelten für das gewählte Element.',
                    'Ein echtes QSO der Station dient als Vorschau. Speichern gilt für dieses Design. Bei einer Blanko-Karte speichert jedes Konto sein eigenes Layout; die Blanko-Datei bleibt unverändert. Ohne gespeichertes Layout bleibt die bisherige Beschriftung. „Bisherige Beschriftung wiederherstellen“ löscht das Layout.',
                ],
            ],
            [
                'id' => 'vorlagen',
                'title' => 'E-Mail-Vorlagen',
                'paragraphs' => [
                    'Unter E-Mail-Vorlagen legt man Name, Betreff und Text fest. Platzhalter wie {{rufzeichen}} oder {{bestaetigungslink}} werden beim Versand ersetzt. Die Karte hängt immer als PNG an. {{qsl_karte}} bettet sie zusätzlich in die Nachricht ein.',
                    'Eine Vorlage kann als Standard für neue Versandläufe gelten. Die letzte Vorlage lässt sich nicht löschen. Welche Vorlage ein Lauf nutzt, wählt man auf der Übersicht.',
                ],
            ],
            [
                'id' => 'protokoll',
                'title' => 'Protokoll',
                'paragraphs' => [
                    'Das Protokoll listet verschickte Karten, eingegangene Antworten und Bestätigungen in Wavelog, neueste zuerst, Zeiten in UTC. Man kann nach diesen Ereignissen filtern. Ein Versandeintrag nennt das verwendete Design und den Versandlauf.',
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{title: string, intro: string, items: list<string>, short: bool}>
     */
    private static function pages(): array
    {
        return [
            'overview' => [
                'title' => 'Übersicht',
                'short' => false,
                'intro' => 'Hier wählt man die Station, filtert die QSOs und verschickt die Papierkarten per E-Mail.',
                'items' => [
                    'Stationsprofil: wechselt die Station, deren QSOs und Standardkarte geladen werden.',
                    'Als gesendet markierte Papier-QSLs ausblenden: blendet Verbindungen aus, deren Papier-QSL in Wavelog als gesendet oder ignoriert steht. Standardmäßig aus. Die Wahl bleibt gespeichert.',
                    'Bereits elektronisch bestätigte QSOs ausblenden: blendet QSOs aus, die in Wavelog bei LoTW, eQSL, Club Log oder QRZ als bestätigt gelten. Standardmäßig an. Wer den Filter noch nie umgestellt hat, sieht ihn an. Eine schon gespeicherte Wahl bleibt erhalten.',
                    'Zeilen pro Seite: 10, 20, 50 oder 100. Die Zahl bleibt gespeichert.',
                    'Auswahlhäkchen: nur QSOs mit gefundener E-Mail lassen sich für den Versand ankreuzen. Die Übersicht zeigt die Adresse aus dem QSO oder aus dem gespeicherten Ergebnis. Fehlt sie, holt der Hintergrundlauf sie bei QRZ und danach bei HamQTH. Bis dahin steht „Adresse wird gesucht“.',
                    'Hintergrundlauf: php bin/adressen.php, auf dem Server etwa alle 15 Minuten. Ein zweiter Lauf startet nicht, solange der erste noch arbeitet. Ein Lauf lässt sich auch von Hand starten.',
                    'PSE QSL, TNX QSL und Kommentar: werden beim Ändern gespeichert und auf die Karte gedruckt.',
                    'Bestätigung und Upload: zeigen, ob die Gegenstation den Empfang bestätigt und eine eigene Karte hochgeladen hat.',
                    'Vorschau: öffnet die Karte dieses QSOs mit dem gerade gewählten Design.',
                    'Flagge hinter dem Rufzeichen: zeigt das Herkunftsland aus den QSO-Daten von Wavelog. Darüberfahren, Fokussieren oder Antippen nennt den deutschen Landesnamen. Fehlt das Land, erscheint keine Flagge.',
                    'Rufzeichen zeigen die 0 als durchgestrichene Null. Gespeichert und gesucht wird die normale Ziffer 0.',
                    'Kartendesign für diesen Versandlauf: genau ein Design wählen und die Bestätigung setzen. Ohne beides bleibt der Versand gesperrt. Das zuletzt genutzte Design ist vorausgewählt.',
                    'E-Mail-Vorlage: gilt für diesen Versandlauf. Vorlagen bearbeiten führt zur Vorlagenseite.',
                    'Ausgewählte Karten senden: verschickt die angekreuzten QSOs. Kartenfelder speichern sichert Häkchen und Kommentare, ohne zu senden.',
                ],
            ],
            'received' => [
                'title' => 'Erhaltene Karten',
                'short' => false,
                'intro' => 'Hier liegen die Kartenbilder, die Gegenstationen auf der Bestätigungsseite hochgeladen haben.',
                'items' => [
                    'Bereits in Wavelog hochgeladene Karten ausblenden: standardmäßig an. Die Wahl bleibt gespeichert.',
                    'Flagge hinter dem Rufzeichen: erscheint, wenn die gespeicherten QSO-Daten ein bekanntes Herkunftsland enthalten. Der deutsche Landesname steht beim Darüberfahren, Fokussieren oder Antippen.',
                    'Ansehen und Herunterladen: öffnet oder speichert das Bild, damit es von Hand in Wavelog eingefügt werden kann. qsl-mail überträgt die Datei nicht selbst nach Wavelog.',
                    'In Wavelog hochgeladen: merkt, dass diese Karte schon übernommen wurde. Die Änderung wird sofort gespeichert.',
                    'Ausgewählte herunterladen: lädt die angekreuzten Karten dieser Seite.',
                    'Als in Wavelog hochgeladen markieren: setzt das Häkchen für alle angekreuzten Karten.',
                ],
            ],
            'templates' => [
                'title' => 'E-Mail-Vorlagen',
                'short' => false,
                'intro' => 'Hier bearbeitet man die Texte, mit denen die QSL-Karten verschickt werden.',
                'items' => [
                    'Neue Vorlage: legt eine weitere Vorlage an. Die Liste links öffnet eine vorhandene.',
                    'Vorlagenname, Betreff und Text: der Name erscheint bei der Auswahl auf der Übersicht. Betreff und Text dürfen Platzhalter enthalten.',
                    'Verfügbare Variablen: ein Klick fügt den Platzhalter an der Cursorposition ein. Beim Versand wird er durch die Daten des QSOs ersetzt.',
                    'Die QSL-Karte wird immer als PNG angehängt. {{qsl_karte}} zeigt sie zusätzlich an dieser Stelle in der E-Mail.',
                    'Als Standard-Vorlage: diese Vorlage ist bei einem neuen Versandlauf vorausgewählt.',
                    'Vorlage speichern, Als neue Kopie speichern und Vorlage löschen: die letzte verbleibende Vorlage lässt sich nicht löschen.',
                    'Live-Vorschau: zeigt Betreff und Text mit Beispieldaten. Bestätigungsseite ansehen öffnet die Vorschau der Empfängerseite.',
                ],
            ],
            'design' => [
                'title' => 'Kartendesign',
                'short' => false,
                'intro' => 'Hier liegen die Karten, die vor einem Versand auf der Übersicht gewählt werden.',
                'items' => [
                    'Stationsprofil: bestimmt, welche Standardkarte und welches zuletzt genutzte Design angezeigt werden.',
                    'Eigene Designs: nur dieses Konto sieht sie. Jeder Upload kommt als weiteres Design dazu.',
                    'Blanko-Karten: stehen allen Benutzern zur Auswahl. Hochladen, Umbenennen und Entfernen kann nur ein Administrator. Entfernen geht nur, solange kein laufender Versand die Karte nutzt.',
                    'Standardkarte: entsteht aus Rufzeichen, Ort, Land und Locator des eigenen Wavelog-Stationsprofils, sobald ein Token hinterlegt ist.',
                    'Format: DIN A6, quer oder hoch. PNG, JPEG oder WebP, Seitenverhältnis ungefähr A6. Die Datei wird auf 150 dpi skaliert.',
                    'Layout bearbeiten: öffnet den Kartendesigner für dieses Design.',
                    'Umbenennen und Entfernen: bei eigenen Designs für das eigene Konto, bei Blanko-Karten für Administratoren. Bereits versendete Karten bleiben im Protokoll nachvollziehbar.',
                    'Ohne Stationsprofil: Stationen und die Standardkarte erscheinen erst, wenn unter Konto ein Wavelog-Token hinterlegt ist.',
                ],
            ],
            'designer' => [
                'title' => 'Kartendesigner',
                'short' => false,
                'intro' => 'Hier platziert man QSO-Daten, freie Texte und das eigene Rufzeichen auf einem Kartendesign.',
                'items' => [
                    'QSO für die Vorschau: füllt die Felder mit einem echten QSO der Station. Ohne QSO zeigt die Karte nur freie Texte.',
                    'Felder: antippen oder auf die Karte ziehen. Verfügbar sind Rufzeichen, Datum, UTC, Band, Modus, RST gesendet und empfangen, Name, QTH, Locator, eigenes Rufzeichen, QTH, Locator und Land sowie PSE QSL, TNX QSL und Kommentar.',
                    'PSE QSL und TNX QSL: gedruckt wird nur das gesetzte Häkchen aus der Übersicht. Ist das Häkchen aus, bleibt die Stelle leer. Ein leerer Kommentar bleibt leer.',
                    'Freier Text: bis zu 200 Zeichen, danach auf der Karte verschieben.',
                    'Eigenschaften: Schrift Sans, Serif oder Mono, Größe 6 bis 48 pt, Fett, Farbe, Ausrichtung links, Mitte oder rechts, Breite 5 bis 100 Prozent der Karte.',
                    'Verschieben: ziehen oder die Tasten Hoch, Links, Rechts und Runter. Element entfernen löscht nur das gewählte Element.',
                    'Layout speichern: gilt für dieses Design. Bei einer Blanko-Karte gilt es nur für dieses Konto; die Blanko-Datei bleibt unverändert.',
                    'Bisherige Beschriftung wiederherstellen: löscht das gespeicherte Layout. Ohne Layout wird die Karte wie bisher beschriftet.',
                    'Gerenderte Karte: erscheint, sobald ein Layout gespeichert ist und ein QSO gewählt wurde.',
                ],
            ],
            'protocol' => [
                'title' => 'Protokoll',
                'short' => false,
                'intro' => 'Hier steht der gespeicherte Verlauf von Versand, Antworten und Wavelog-Bestätigungen.',
                'items' => [
                    'Ereignis: alle Einträge oder nur Karte verschickt, Antwort eingegangen oder In Wavelog bestätigt.',
                    'Zeilen pro Seite: die Zahl bleibt für diese Seite gespeichert.',
                    'Die Liste zeigt die neuesten Einträge zuerst. Alle Zeiten sind UTC.',
                    'Details eines Versands nennen unter anderem das verwendete Design und den Versandlauf.',
                    'Flagge hinter dem Rufzeichen: erscheint, wenn zum QSO ein gespeichertes Herkunftsland vorliegt. Der deutsche Landesname steht beim Darüberfahren, Fokussieren oder Antippen.',
                    'Jeder Eintrag gehört zum eigenen Konto. Andere Konten sehen ihn nicht.',
                ],
            ],
            'account' => [
                'title' => 'Konto',
                'short' => false,
                'intro' => 'Hier sieht man das eigene Konto und hinterlegt den Wavelog-Token für den QSO-Abruf.',
                'items' => [
                    'Angemeldet als: zeigt Name und Rolle. QSOs, Karten, Designs, Vorlagen, Filter und Protokoll dieses Kontos sieht nur dieses Konto.',
                    'Im Benutzernamen und im Rufzeichen erscheint die 0 als durchgestrichene Null. Gespeichert bleibt die normale Ziffer 0.',
                    'Passwort ändern: nur wenn qsl-mail das Passwort dieses Kontos verwaltet. Neue Passwörter brauchen die angezeigte Mindestlänge.',
                    'Im Modus Wavelog genügen danach Rufzeichen und dieses Passwort. Bei vergessenem Passwort meldet man sich wieder mit dem Wavelog-Token an.',
                    'Wavelog-API-Token: nötig für QSOs, Stationsprofile und Wavelog-Updates dieses Kontos. Erforderlich sind station:read, qso:read und qso:write. Empfohlen sind lookup:read und confirmation:read.',
                    'Token prüfen und speichern: der Token wird bei Wavelog geprüft, verschlüsselt gespeichert und danach nicht mehr angezeigt.',
                    'Verbindung prüfen: testet den hinterlegten Token, ohne ihn zu ersetzen.',
                    'Status: hinterlegt, Token aus der Konfiguration, von Wavelog abgelehnt, nicht lesbar oder nicht hinterlegt. Ohne Token zeigt qsl-mail für dieses Konto keine QSOs.',
                ],
            ],
            'users' => [
                'title' => 'Benutzer',
                'short' => false,
                'intro' => 'Diese Seite ist nur für Administratoren. Was sie zeigt, hängt vom Anmeldemodus ab.',
                'items' => [
                    'Im Modus eigene Benutzer: Liste mit Rolle, Status und letzter Anmeldung.',
                    'Benutzername und Rufzeichen zeigen die 0 als durchgestrichene Null. Gespeichert und gesucht wird die normale Ziffer 0.',
                    'Rolle setzen: Administrator darf alles einschließlich Benutzerverwaltung und Blanko-Karten. Betreiber sieht alle Seiten außer der Benutzerverwaltung.',
                    'Deaktivieren sperrt die Anmeldung, ohne das Konto zu löschen. Aktivieren hebt die Sperre auf.',
                    'Passwort zurücksetzen: das Startpasswort persönlich weitergeben. Beim nächsten Anmelden muss ein eigenes Passwort festgelegt werden. Einen E-Mail-Versand für Passwörter gibt es nicht.',
                    'Löschen entfernt den Benutzer. Der letzte Administrator lässt sich nicht entfernen.',
                    'Benutzer anlegen: Benutzername, Rolle und Startpasswort. Das Startpasswort persönlich weitergeben.',
                    'Im Modus Wavelog: die Seite zeigt, wer sich angemeldet hat und ob ein Passwort festgelegt ist. Anlegen, Rollen und Zurücksetzen gibt es hier nicht.',
                    'Anmeldeprotokoll: die letzten 50 Ereignisse mit Zeitpunkt, Name und Grund. IP-Adressen, Passwörter und Token werden nicht gespeichert.',
                ],
            ],
            'login' => [
                'title' => 'Anmeldung',
                'short' => false,
                'intro' => 'Hier meldet man sich für den Betreiberbereich an, wenn die Anmeldung eingeschaltet ist.',
                'items' => [
                    'Eigene Benutzer: Benutzername und Passwort.',
                    'Wavelog-Konten: Rufzeichen des Wavelog-Kontos und das eigene qsl-mail-Passwort.',
                    'Erste Anmeldung, vergessenes Passwort oder Sperre im Modus Wavelog: statt des Passworts den persönlichen Wavelog-API-Token eingeben und danach unter Konto ein neues Passwort festlegen.',
                    'Noch kein Benutzer im Modus eigene Benutzer: den ersten Administrator auf dem Server anlegen, wie auf dieser Seite angegeben.',
                    'Nach mehreren Fehlversuchen ist die Anmeldung für eine Weile gesperrt.',
                    'Ist die Anmeldung ausgeschaltet, ist diese Seite nicht der Zugang. Die Betreiberseiten sind dann ohne Anmeldung erreichbar.',
                ],
            ],
            'preview' => [
                'title' => 'Vorschau',
                'short' => false,
                'intro' => 'Hier sieht man die QSL-Karte eines QSOs, bevor sie verschickt wird.',
                'items' => [
                    'Die Karte zeigt das Design, das in der Adresse steht, sonst das für die Vorschau gewählte Design, mit den Daten dieses QSOs.',
                    'Flagge hinter dem Rufzeichen: zeigt das Herkunftsland, wenn die QSO-Daten es enthalten. Der deutsche Landesname steht beim Darüberfahren, Fokussieren oder Antippen.',
                    'Format, Datum, Uhrzeit, Band und Mode stehen über der Karte, ebenso das Kartendesign, wenn eines gewählt ist.',
                    'PNG herunterladen speichert genau dieses Kartenbild.',
                    'Zurück zur Übersicht führt zur QSO-Liste derselben Station.',
                    'PSE QSL, TNX QSL und der Kommentar aus der Übersicht sind auf der Karte zu sehen, sobald sie gespeichert sind.',
                ],
            ],
            'confirm' => [
                'title' => 'Bestätigung',
                'short' => true,
                'intro' => 'Diese Seite gehört zum Link aus der QSL-E-Mail.',
                'items' => [
                    'Die Karte zeigt den Versand, so wie er verschickt wurde.',
                    'Empfang bestätigen meldet, dass die Karte angekommen ist.',
                    'Optional kann die eigene QSL-Karte als Bild hochgeladen werden.',
                    'Oben lässt sich die Sprache der Seite wechseln.',
                ],
            ],
            'handbook' => [
                'title' => 'Handbuch',
                'short' => false,
                'intro' => 'Das Handbuch fasst die Abläufe zusammen. Die Hilfe auf jeder Seite beschreibt die Bedienelemente dieser Seite.',
                'items' => [
                    'Die Abschnitte folgen der Einrichtung, dem Token, dem Versand, der Bestätigung und den übrigen Seiten.',
                    'Dieselben Abläufe stehen als Text im Repository unter docs/handbuch.md.',
                    'Fragezeichen an einzelnen Feldern zeigen einen kurzen Hinweis. Sie lassen sich mit der Tastatur öffnen und auf dem Handy antippen.',
                ],
            ],
        ];
    }

    /** @return array<string, string> */
    private static function tips(): array
    {
        return [
            'station' => 'Wählt das Wavelog-Stationsprofil, dessen QSOs und Standardkarte geladen werden.',
            'hide_paper_sent' => 'Blendet QSOs aus, deren Papier-QSL in Wavelog als gesendet oder ignoriert markiert ist. Standardmäßig aus. Die Wahl bleibt gespeichert.',
            'hide_electronic' => 'Blendet QSOs aus, die in Wavelog schon bei LoTW, eQSL, Club Log oder QRZ bestätigt sind. Standardmäßig an. Eine schon gespeicherte Wahl bleibt erhalten.',
            'per_page' => 'Wie viele Zeilen eine Seite zeigt: 10, 20, 50 oder 100. Die Zahl bleibt gespeichert.',
            'pse_tnx' => 'PSE QSL bittet um die Karte, TNX QSL dankt für eine erhaltene Karte. Beides wird auf die Karte gedruckt und beim Ändern gespeichert.',
            'comment' => 'Kurzer Text neben TNX QSL, höchstens 120 Zeichen. Er wird beim Verlassen des Feldes gespeichert.',
            'design' => 'Genau ein Design für alle Karten dieses Versandlaufs. Ohne Wahl wird nichts versendet.',
            'design_confirm' => 'Bestätigt das gewählte Design für diesen Lauf. Ohne dieses Häkchen bleibt der Versand gesperrt.',
            'mail_template' => 'Diese E-Mail-Vorlage gilt für den aktuellen Versandlauf.',
            'hide_uploaded' => 'Blendet Karten aus, die schon als in Wavelog hochgeladen markiert sind. Standardmäßig an.',
            'wavelog_uploaded' => 'Merkt, dass diese hochgeladene Karte schon von Hand in Wavelog übernommen wurde.',
            'template_default' => 'Diese Vorlage ist bei einem neuen Versandlauf auf der Übersicht vorausgewählt.',
            'template_vars' => 'Platzhalter werden beim Versand durch die Daten des QSOs ersetzt. Die Karte hängt immer als PNG an.',
            'design_upload' => 'PNG, JPEG oder WebP im Format DIN A6, quer oder hoch. Die Datei wird auf 150 dpi skaliert.',
            'blank_upload' => 'Blanko-Karten stehen allen Benutzern zur Auswahl. Nur Administratoren laden sie hoch.',
            'designer_qso' => 'Dieses QSO füllt die Felder in der Vorschau. Es ändert das gespeicherte Layout nicht.',
            'designer_font' => 'Sans, Serif oder Mono für das gewählte Element.',
            'designer_size' => 'Schriftgröße von 6 bis 48 Punkt.',
            'designer_color' => 'Farbe des gewählten Textes auf der Karte.',
            'designer_bold' => 'Setzt das gewählte Element fett.',
            'designer_align' => 'Richtet den Text links, mittig oder rechts in seiner Breite aus.',
            'designer_width' => 'Breite des Elements, 5 bis 100 Prozent der Karte. Längerer Text bricht darin um.',
            'designer_text' => 'Freier Text, höchstens 200 Zeichen, unabhängig von den QSO-Feldern.',
            'protocol_event' => 'Zeigt alle Einträge oder nur Versand, eingegangene Antworten oder Bestätigungen in Wavelog.',
            'token' => 'Persönlicher Wavelog-API-v2-Token dieses Kontos. Nötig sind station:read, qso:read und qso:write. Der Token wird nach dem Speichern nicht wieder angezeigt.',
            'role' => 'Administrator verwaltet Benutzer und Blanko-Karten. Betreiber nutzt die übrigen Seiten, ohne Benutzerverwaltung.',
            'login_secret' => 'Beim ersten Mal, bei vergessenem Passwort oder nach einer Sperre hier den persönlichen Wavelog-Token eintragen. Sonst das eigene qsl-mail-Passwort.',
        ];
    }
}
