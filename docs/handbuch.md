# Handbuch QSL-Mail

Dieses Handbuch beschreibt die Abläufe. Die Hilfe auf den Betreiberseiten, der Registrierung, der Vorschau und der Bestätigung erklärt die Bedienelemente genau dieser Seite. Die Anmeldeseite zeigt diese Hilfe nicht. Fragezeichen an einzelnen Feldern zeigen einen kurzen Hinweis.

Es enthält keine Zugangsdaten, Token oder Passwörter.

## Installation

Neue Installationen richtet der Installer im Browser ein. Er startet auf Englisch, Deutsch ist wählbar. Er prüft die PHP-Version von Wavelog, fragt ob Wavelog auf demselben Server liegt, und liest dessen Konfiguration und Mail-Einstellungen dann nur. In Wavelog wird nichts geschrieben. Ein eigener Schritt fragt, ob die Benutzer aus Wavelog übernommen oder lokale Benutzer angelegt werden. Bei der Übernahme wird nur gelesen. Die Benutzer stehen in einem Fenster mit fester Höhe und Bildlauf. Wavelog-Administratoren erscheinen rot; eine Tickbox entscheidet, ob sie in QSL-Mail Administrator werden. Im Datenbankmodus darf der lokale Administrator ohne Web-Token installieren. Bei lokalen Benutzern wird der Administrator angelegt oder umbenannt, und das Passwort muss geändert werden. Die Anmeldemodi `local` und `wavelog` bleiben eine getrennte Wahl. QRZ, HamQTH und SMTP sind Fragen und dürfen leer bleiben. Der Benutzername `admin` darf umbenannt werden, das Passwort muss geändert werden. Nach dem Abschluss ist der Installer gesperrt, solange `config.toml` vorhanden ist. Ein Update mit vorhandener `config.toml` öffnet den Installer nicht und lässt die Daten stehen.

## Einrichtung der Anmeldung

Der Anmeldemodus steht in der Konfiguration unter `[auth]` `mode`.

- `off`: Die Betreiberseiten sind ohne Anmeldung erreichbar. Der Abruf läuft mit dem in der Konfiguration hinterlegten Wavelog-Token.
- `local`: Eigene Benutzer melden sich mit Benutzername und Passwort an.
- `wavelog`: Der lokale Administrator meldet sich mit dem Passwort aus dem Installer an. Andere Benutzer nehmen ihren Wavelog-Benutzernamen und ihr Wavelog-Passwort. Das Wavelog-Passwort wird bei Wavelog geprüft und nicht gespeichert.

In den Modi `local` und `wavelog` sind die Betreiberseiten geschützt. Bestätigungslinks der Gegenstationen, das Kartenbild und hochgeladene Karten bleiben ohne Anmeldung erreichbar. Auch die Anfrageseite /request ist ohne Anmeldung erreichbar.

Eine Sitzung gilt höchstens 12 Stunden. Ohne Seiten- oder Formularanfrage endet sie nach der Inaktivitätsfrist. Die Dauer steht in der `config.toml` unter `[auth]` `idle_timeout_minutes`. Fehlt der Schlüssel, gelten 10 Minuten. Hintergrundaufrufe, die der Browser von selbst schickt, verlängern die Frist nicht. Mit „Angemeldet bleiben“ auf der Anmeldeseite gilt die Sitzung 30 Tage ab der Anmeldung, auch nach einem Neustart des Browsers und ohne Inaktivitätsfrist. Abmelden, eine Passwortänderung sowie Sperren oder Löschen des Kontos beenden sie vorher; nach einer eigenen Passwortänderung läuft im selben Browser eine neue, gewöhnliche Sitzung weiter. Änderungen direkt in Wavelog, etwa ein neues Wavelog-Passwort, erkennt qsl-mail erst bei der nächsten Anmeldung. Nach 5 Fehlversuchen für einen Namen oder 50 insgesamt innerhalb von 15 Minuten ist die Anmeldung vorübergehend gesperrt.

Die Betreiberseiten gibt es auf Deutsch und Englisch. Die Auswahl steht im Menü oben rechts unter den Menüpunkten, bei Anmeldung unter Konto. Auf der Anmeldeseite und in der Vorschau steht sie oben auf der Seite. Dauerhaft gemerkt wird die Wahl nur, wenn das Sprach-Cookie erlaubt ist. Die Cookie-Wahl lässt sich über den Link Cookies in der Fußzeile ändern. Ohne eigene Wahl gilt die Sprache des Browsers, sonst die der Installation.

## Erster Administrator

Im Modus `local` legt man den ersten Administrator vor dem Einschalten auf dem Server an:

```bash
php bin/benutzer.php admin-anlegen <name>
```

Das Passwort wird verdeckt abgefragt. Danach `mode = "local"` setzen.

Dieser erste Administrator übernimmt die bisherigen Daten und kann ohne eigenen Token mit dem Konfigurationstoken weiterarbeiten, bis unter **Konto** ein eigener Token hinterlegt ist. Weitere Benutzer legt ein Administrator unter **Benutzer** an. Wird ein Benutzer dort gelöscht, verschwinden auch seine Karten, Designs, Vorlagen, Anfragen und Einstellungen endgültig.

Die öffentliche Registrierung ist standardmäßig aus. Ein Administrator schaltet sie unter **Benutzer** ein. Dann erscheint auf der Anmeldeseite der Button **Registrieren**. Im Modus `local` legt die Registrierung ein Betreiberkonto mit eigenem Passwort an. Im Modus `wavelog` führt sie zur Kontoanlage in Wavelog. Ist der Schalter aus, fehlt der Button und `/registrieren` leitet zur Anmeldung.

Im Modus `wavelog` weist ein falsches Passwort darauf hin, dass es in Wavelog geändert worden sein kann. Der lokale Administrator sieht diesen Hinweis nicht.

Im Modus `wavelog` bleibt der im Installer angelegte lokale Administrator Administrator und meldet sich mit seinem lokalen Passwort an. Außerdem ist das Wavelog-Konto Administrator, dem der in der Konfiguration eingetragene Token gehört. Alle anderen angemeldeten Wavelog-Konten sind Betreiber. Konten werden in Wavelog verwaltet. Die Seite **Benutzer** zeigt nur, wer sich angemeldet hat.

Unter **Konto** kann jedes Konto eine E-Mail-Adresse eintragen und ändern. Wer ein lokales Passwort hat und dort eine Adresse hinterlegt, kann auf der Anmeldeseite **Passwort vergessen** wählen. Der Link geht an diese Adresse und gilt eine Stunde. Ohne hinterlegte Adresse bleibt die Antwort gleich, damit nicht erkennbar ist, ob das Konto existiert. Im Modus `wavelog` bleibt die Wavelog-Anmeldung. Der lokale Administrator, der sich lokal anmeldet, ist einbezogen, wenn er eine Adresse hat. Passwörter stehen nicht in Mails, Logs oder Meldungen.

Administratoren setzen unter **Benutzer** weiter ein Startpasswort. Der Benutzer legt danach unter Konto ein eigenes Passwort fest.

Optional wählt man unter Konto Hinweise zu erhaltenen oder angefragten QSL-Karten: keine Mail, sofort, oder einmal pro Tag. Die Tagesmail verschickt `php bin/hinweise.php` einmal am Tag, als derselbe Benutzer wie die Website. Die Texte dieser Mails gestaltet ein Administrator im Menü unter **Benachrichtigung** im HTML-Editor, auf Deutsch und Englisch. Der Betreff bleibt einzeilig, jede Mail enthält zusätzlich eine Textfassung. `%s` steht in den Texten zu erhaltenen und angefragten Karten für die Rufzeichen und in der Fußzeile für den Link zu den erhaltenen Karten. Dort stehen dieselben Variablen wie in den E-Mail-Vorlagen, einschließlich `{{freq}}` und `{{logo}}`. Beim Versand werden die Variablen eingesetzt; das Logo erscheint mit 90 Pixeln. Ohne eigene Änderung gelten die bisherigen Texte.

Ausgesperrt im Modus `local`: `php bin/benutzer.php passwort-setzen <name>` setzt ein neues Passwort und beendet die Sitzungen dieses Benutzers.

Administratoren verwalten in beiden Modi die gemeinsamen Standardkarten, den E-Mail-Empfang und die Systemeinstellungen der QSL-Anfragen.

## Eigener Wavelog-Token und nötige Rechte

Unter **Konto** hinterlegt jedes Konto seinen persönlichen Wavelog-API-v2-Token. qsl-mail prüft ihn bei Wavelog, speichert ihn verschlüsselt und zeigt ihn danach nicht mehr an, nur die letzten vier Zeichen.

Ohne die Rechte `station:read`, `qso:read` und `qso:write` wird der Token nicht gespeichert. Empfohlen sind zusätzlich `lookup:read` (Namenssuche über Wavelog) und `confirmation:read` (schnellere Ermittlung elektronischer Bestätigungen). Fehlen nur diese beiden, wird der Token trotzdem gespeichert und die Einschränkung genannt.

Im Modus `wavelog` muss der Token zum angemeldeten Wavelog-Konto gehören. Ohne Token zeigt qsl-mail dem Konto keine QSOs. Mit **Verbindung prüfen** lässt sich ein hinterlegter Token testen.

Administratoren brauchen die QSO-Übertragung nicht zwingend. Fehlt der Token, nennt die Übersicht den Token und das Ausschalten der Synchronisation. Unter **Konto** schaltet **Sync deaktivieren** die Synchronisation für dieses Administratorkonto aus. **Sync aktivieren** schaltet sie wieder ein. Ist die Synchronisation aus, zeigt die Übersicht das QSL-Mail-Logo, „Synchronisation deaktiviert“ und die lokale Statistik für Tag, Monat, Jahr und Insgesamt. Normale Benutzer sehen weiter nur den Hinweis auf den Token.

Im Modus `wavelog` ist der persönliche Token für die Anmeldung nicht nötig. Man trägt ihn nach der Anmeldung unter **Konto** ein.

Unter **Konto** lässt sich außerdem für jede Stations-ID ein eigenes QTH eintragen. Vorrang hat das QTH aus dem Wavelog-Stationsprofil. Das eigene QTH gilt nur für diese Station und nur, wenn in Wavelog keines steht oder **QTH aus Wavelog ersetzen** angehakt ist. Es erscheint auf der Standardkarte der Station, in der Fußzeile von Karten ohne eigenes Layout, im Designerfeld „Eigenes QTH“ und im Platzhalter `{{station_city}}`. Freie Texte im Designer und bereits verschickte Karten bleiben unverändert. Erlaubt sind bis zu 80 Zeichen, ein leeres Feld stellt das QTH aus Wavelog wieder her.

Unter Konto steht der erklärende Text links, Eingaben und Buttons rechts. Auf schmalen Bildschirmen stehen die Spalten untereinander. Längere Erklärungen stehen an den Fragezeichen. Unter Konto lädt Karten exportieren die verschickten Karten, die eingegangenen Antworten und die Bilder aus offenen QSL-Anfragen als ZIP-Datei herunter. Konto löschen bleibt gesperrt, bis das Häkchen gesetzt ist. Danach fragt die Seite, ob die Karten exportiert wurden und ob wirklich gelöscht werden soll. Gemeinsame Standardkarten und die Daten in Wavelog bleiben erhalten. Der letzte lokale Administrator kann sein Konto nicht löschen.

## Versand

Auf der **Übersicht** das Stationsprofil wählen. Die Liste zeigt die QSOs dieser Station. Hinter dem Rufzeichen steht die Flagge des Herkunftslands, wenn Wavelog DXCC oder Land zum QSO liefert. Darüberfahren, Fokussieren oder Antippen zeigt den deutschen Landesnamen. Fehlt das Land, bleibt die Stelle leer. Dieselbe Flagge steht bei **Erhaltene Karten**, im **Protokoll** und in der **Vorschau**, sobald die gespeicherten QSO-Daten das Land enthalten. Ein Klick auf das Rufzeichen auf Übersicht, Erhaltene Karten und QSL-Anfragen öffnet die vorhandenen QSO-Daten und die Daten des Inhabers. Die Übersicht zeigt eine Adresse aus dem QSO oder aus dem gespeicherten Ergebnis. Fehlt sie, holt der Hintergrundlauf sie bei QRZ und danach bei HamQTH. Solange die Adresse fehlt, steht „Adresse wird gesucht“ und das QSO lässt sich nicht zum Versand auswählen. Eine eingetragene oder korrigierte Adresse kann für weitere QSOs desselben Rufzeichens gelten. Danach lässt sich das Rufzeichen sperren. Eine gesperrte Adresse zeigt ein rotes geschlossenes Schloss. Der Adresslauf und neu geladene QSOs überschreiben diese Adresse nicht.

Den Hintergrundlauf startet `php bin/adressen.php`, im Installationsordner von qsl-mail. Auf do4xy.de soll der Befehl etwa alle 15 Minuten laufen, als geplante Aufgabe in Plesk oder in der crontab. Ein Lauf lässt sich auch von Hand starten. Läuft schon ein Lauf, beendet sich der zweite sofort. Jeder Lauf schreibt sein Ergebnis nach `data/adressen.log`, ohne Token oder Passwörter. QRZ und HamQTH bleiben die globalen Zugänge aus der Konfiguration. QSOs und gespeicherte Adressen bleiben je Konto getrennt.

Rufzeichen und Benutzername zeigen die 0 als durchgestrichene Null. Das gilt nur für die Anzeige auf Übersicht, Erhaltene Karten, Protokoll, Vorschau, Bestätigung, Konto, Benutzer und im Menü. Gespeichert und gesucht wird die normale Ziffer 0. Datum, Frequenz und RST bleiben unverändert.

PSE QSL, TNX QSL und der Kommentar werden beim Ändern gespeichert und auf die Karte gedruckt. Es kann nur PSE QSL oder TNX QSL gesetzt sein. Wer eines anhakt, entfernt das andere. Die **Vorschau** zeigt die Karte des einzelnen QSOs. Ohne eigene Wahl gilt TNX QSL, wenn Wavelog das QSO als empfangen führt, sonst PSE QSL. Waren früher beide gesetzt, bleibt TNX QSL.

Vor dem Senden genau ein Kartendesign wählen und die Bestätigung anhaken. Ohne beides wird nichts versendet. Die Wahl gilt für alle Karten dieses Laufs. Die E-Mail nimmt die Vorlage zum gesetzten Häkchen: PSE QSL oder TNX QSL.

Nach erfolgreichem Versand setzt qsl-mail in Wavelog den Papier-QSL-Status. Bei PSE QSL wird der Status auf angefordert gesetzt, sonst als per E-Mail gesendet mit dem heutigen Datum. Bei TNX QSL gilt das QSO danach als empfangen und ist lokal bestätigt.

Der Filter „Als gesendet markierte Papier-QSLs ausblenden“ ist standardmäßig aus. Der Filter „Elektronisch bestätigte QSOs ausblenden“ ist standardmäßig an. Wer ihn noch nie umgestellt hat, sieht ihn an. Eine schon gespeicherte Einstellung bleibt erhalten. Ausgeblendet werden QSOs, die in Wavelog bei LoTW, eQSL, Club Log oder QRZ als bestätigt gelten. Das Feld Rufzeichen zeigt QSOs, deren Rufzeichen den eingegebenen Teil enthält, ohne Beachtung der Großschreibung.

## Bestätigung

Die PSE-QSL-E-Mail enthält einen Bestätigungslink. Die Gegenstation sieht dort die versendete Karte, kann den Empfang bestätigen und optional die eigene Karte als Bild hochladen. Die Seite gibt es in 11 Sprachen, einschließlich der Dateiauswahl. Die TNX-QSL-E-Mail enthält keinen Bestätigungslink, keinen Upload-Link und keine Bitte, eine Karte zurückzuschicken.

Nach der Bestätigung setzt qsl-mail in Wavelog den Empfang der Papier-QSL. Ein TNX-QSL-Versand setzt denselben Empfang schon mit dem Versand. Hochgeladene Gegenkarten bleiben in qsl-mail. Den Stand zeigt die Übersicht in den Spalten Bestätigung und Upload, jeweils mit Datum. Im Rufzeichen-Fenster lässt sich der Status nur nach einer Extra-Bestätigung ändern, damit ein erneuter Versand oder Upload möglich wird. Eine später doch eingehende Karte öffnet ein mit TNX QSL abgeschlossenes QSO nicht wieder.

Das Bild muss PNG, JPEG oder WebP mit höchstens 8 MB sein. Es wird über „Datei auswählen“ gewählt oder in das Feld gezogen. Wer ohne Bild bestätigt, wird gefragt, ob stattdessen ein Foto hochgeladen werden soll, und kann mit „Ohne Karte bestätigen“ trotzdem abschließen.

## Gegenkarte per E-Mail-Antwort

Wenn ein Administrator den Empfang per E-Mail eingeschaltet hat, kann die Gegenstation ihre Karte auch als Antwort auf die QSL-Mail schicken, eingefügt oder angehängt. Erlaubt sind wie beim Upload PNG, JPEG und WebP bis 8 MB. Jede verschickte Mail enthält dann einen Hinweis darauf, ausgenommen die Dankesmail für QSL-Anfragen mit hochgeladenem Bild.

Ein Hintergrundlauf liest das Antwortpostfach regelmäßig. Er ordnet eine Antwort über die Kennung in der ursprünglichen Mail oder über den zitierten Bestätigungslink zu. Die Absenderadresse allein reicht dafür nicht, und mit gültiger Kennung darf sie abweichen.

Die gefundene Karte wird wie ein Upload gespeichert und das QSO in Wavelog bestätigt. Ist Wavelog gerade nicht erreichbar, holt ein späterer Lauf die Bestätigung nach. Enthält die Mail mehrere Bilder, wird das größte übernommen und das im Protokoll vermerkt. Die eigene Karte im Zitat, kleine Logos, automatische Antworten und Unzustellbarkeitsmeldungen werden ignoriert.

Eine schon vorhandene Gegenkarte wird per E-Mail nicht ersetzt. Mails mit einem anderen Bild, Antworten ohne Karte, nicht unterstützte Formate und unklare Zuordnungen verschiebt qsl-mail in einen Prüfordner im Postfach. Ist das Konto bekannt, steht der Grund im Protokoll unter „E-Mail zur Prüfung“. Verarbeitete Mails kommen in einen eigenen Ordner. Fehlende Ordner legt qsl-mail selbst an. Niemand bekommt eine automatische Antwort.

Administratoren schalten den Empfang auf der Seite E-Mail-Empfang ein und aus und sehen dort, wie voll das Postfach ist. Verarbeitete Mails werden standardmäßig 90 Tage nach der Verarbeitung gelöscht. Mails im Prüfordner bleiben erhalten, solange dafür keine eigene Frist eingestellt ist, und unverarbeitete Mails werden nie gelöscht. Kommt dieselbe Karte ein zweites Mal, wird sie ignoriert. Die Belegung zeigt Anzahl und Größe der Mails je Ordner und das Kontingent, wenn der Mailserver eines meldet. Die Fristen stehen in der Konfiguration.

Eingerichtet wird das im Abschnitt `[inbox]` der `config.toml`. Den Lauf startet `php bin/posteingang.php`, etwa alle 10 Minuten als geplante Aufgabe. Einzelheiten stehen in der README.

## Erhaltene Karten

Unter **Erhaltene Karten** liegen die Bilder, die Gegenstationen über die Bestätigungsseite, als E-Mail-Antwort oder mit einer QSL-Anfrage geschickt haben. Man kann sie ansehen, einzeln oder gesammelt herunterladen und in Wavelog von Hand einfügen. qsl-mail lädt diese Bilder nicht selbst nach Wavelog.

„In Wavelog hochgeladen“ merkt den eigenen Arbeitsstand. Der Filter „Bereits in Wavelog hochgeladene Karten ausblenden“ ist standardmäßig an.

## Designs und Standardkarten

**Kartendesign** zeigt eigene Designs, die Standardkarten aus `assets/karten/` und die Standardkarte der gewählten Station. Die Stationskarte entsteht aus dem eigenen Wavelog-Stationsprofil, sobald ein Token da ist.

Eigene Designs kann jedes Konto hochladen, umbenennen und entfernen. Sie sieht nur dieses Konto. Standardkarten stellt ein Administrator für alle bereit, auch indem er eine passende Bilddatei in `assets/karten/` ablegt. Entfernen geht nur, solange kein laufender Versand die Karte nutzt. Normale Benutzer wählen die Karte und speichern nur ihr eigenes Layout.

Uploads und Dateien in `assets/karten/` sind PNG, JPEG oder WebP und müssen ungefähr DIN A6 sein, quer 148 × 105 mm oder hoch 105 × 148 mm. Die Orientierung folgt dem Bild. Sie werden auf 150 dpi skaliert. Eingedruckte Feldrahmen erzeugen kein automatisches Layout.

Ändert ein Benutzer das Layout einer Standardkarte, erscheint die eigene Kopie für diese Station unter **Eigene Designs**. **Kopie löschen** stellt die unveränderte Standardkarte wieder her. Mit **Als Voreinstellung festlegen** lässt sich je Station eine Karte für den Versand festlegen; sie wird auch für automatische Antworten auf QSL-Anfragen verwendet. Ohne Voreinstellung oder nach dem Löschen der gewählten Karte ist das zuletzt genutzte Design vorausgewählt.

## Kartendesigner

Auf der Kartendesign-Seite öffnet **Layout bearbeiten** den Designer. Felder und freie Texte setzt man auf die Karte. **Band** zeigt das Band, etwa 20m. **Frequenz** zeigt die Frequenz in MHz. Schrift, Größe, Farbe, Fett, Ausrichtung und Breite gelten für das gewählte Element. Zu den Feldern gehören PSE QSL, TNX QSL und der Kommentar aus der Übersicht. PSE QSL und TNX QSL drucken nur ein Kreuz, wenn das jeweilige Häkchen gesetzt ist. Das Feld ist ein Zeichen breit und hoch, passend zur Schriftgröße. Schon platzierte Felder übernehmen Kreuz und Zeichengröße, ohne neu gesetzt zu werden. Ist das Häkchen aus, bleibt die Stelle leer. Ein leerer Kommentar bleibt leer. Ein schon gespeichertes Layout ohne diese Felder bleibt unverändert, bis man sie platziert. Außerdem lässt sich ein Logo als PNG, JPEG oder WebP mit höchstens 2 MB auf die Karte setzen, verschieben und in der Breite ändern. Vorher und vor einem Wechsel von QSO oder Sprache werden ungespeicherte Änderungen am Layout gespeichert. **Datum (UTC)** und **Time (UTC)** zeigen Datum und Uhrzeit des QSO in UTC.

Ein echtes QSO der Station dient als Vorschau. Administratoren können stattdessen Beispieldaten wählen, die alle Felder füllen, wahlweise mit dem Kreuz bei PSE QSL oder bei TNX QSL. Sie dienen nur der Vorschau und gelangen weder in den Versand noch nach Wavelog. Speichern gilt für dieses Design. Bei einer gemeinsamen Standardkarte speichert ein Administrator das Layout für alle Benutzer ohne eigenes Layout. Andere Benutzer speichern je Station eine eigene Kopie. Die Kartendatei bleibt unverändert. „Bisherige Beschriftung wiederherstellen“ löscht das Layout. Bei einer eigenen Kopie gilt dann wieder das Layout des Administrators, ohne jedes Layout die bisherige Beschriftung.

Alle fünf mitgelieferten Karten bringen ein Vorgabelayout mit Logo in `assets/karten/kartenlayouts.json` mit. Es gilt, solange weder ein Benutzer noch ein Administrator ein eigenes Layout gespeichert hat. Ein eigenes Layout bleibt unverändert. Die Admin-Layouts der Standardkarten liegen sonst in der Datenbank. Von einer laufenden Installation schreibt `php bin/kartenlayouts.php export <verzeichnis>` nur diese gemeinsamen Layouts und ihre Logos, zugeordnet über den Dateinamen in `assets/karten/`. Auf einer Zielinstallation, die schon einmal gestartet wurde, liest `php bin/kartenlayouts.php import <verzeichnis>` sie ein und ordnet sie der neuen Design-ID zu. Eigene Layouts der Benutzer, Konten und Token bleiben unberührt. Für das Repo `kartenlayouts.json` und den Ordner `logos/` aus dem Export nach `assets/karten/` kopieren. Die App lädt Layout und Logo dann als Vorgabe, ohne Import. Gespeicherte Layouts behalten Vorrang und ihr eigenes Logo. Persönliche Kopien der Benutzer übernehmen das Logo der Standardkarte. Ältere Kopien ohne Logo bekommen es einmalig dazu; entfernt ein Benutzer es danach, bleibt es entfernt.

## E-Mail-Vorlagen

Unter **E-Mail-Vorlagen** legt der Administrator zwei Vorgaben fest: PSE QSL und TNX QSL. Andere Konten sehen diese Texte und können sie nicht ändern. Die Vorgaben dienen dazu, sofort zu senden, oder als Basis für eigene Texte. Eigene Texte speichert jedes Konto unter seinem Account. Sie sind nur für dieses Konto sichtbar und editierbar. Eine eigene PSE- oder TNX-Vorlage gilt beim Versand dieses Kontos statt der Vorgabe. Bisherige eigene Vorlagen der Konten bleiben erhalten. Die früher lokal gespeicherte Standardvorlage überschreibt die neue Admin-Vorgabe nicht.

Der Text lässt sich im Editor formatieren. Platzhalter wie `{{callsign}}` oder `{{confirm_link}}` werden beim Versand ersetzt. `{{band}}` zeigt das Band, etwa 20m. `{{freq}}` zeigt die Frequenz in MHz, etwa 14.2. Alte deutsche Platzhalter in gespeicherten Vorlagen bleiben beim Versand gültig. Die angezeigten Variablennamen folgen der Seitensprache. Die Variable `anrede` entfällt. Die Karte hängt immer als PNG an. `{{qsl_card}}` bettet sie zusätzlich in die Nachricht ein. `{{logo}}` setzt das QSL-Mail-Logo; das Bild geht als eingebettete Datei mit, damit Mailprogramme es anzeigen.

Beim Versand muss die Vorlage zum gewählten PSE QSL oder TNX QSL passen. PSE QSL und TNX QSL schließen sich weiter aus. PSE QSL nutzt die PSE-Vorlage mit Bestätigungslink. TNX QSL nutzt die TNX-Vorlage ohne Bestätigung und ohne Upload-Aufforderung.

Für QSL-Anfragen mit hochgeladenem Bild gilt anstelle der Vorlagen der Dankestext auf derselben Seite. Er lässt sich bearbeiten. Ohne eigenen Dankestext gilt die Vorgabe des Administrators.

**Standardtexte exportieren** lädt `mailtexte.json` mit den Admin-Vorgaben für PSE QSL, TNX QSL und dem Dankestext herunter. **Standardtexte importieren** liest dieselbe Datei ein. Beides kann nur der Administrator. Von einer laufenden Installation schreibt `php bin/mailtexte.php export <verzeichnis>` diese Texte. Auf einer Zielinstallation, die schon einmal gestartet wurde, liest `php bin/mailtexte.php import <verzeichnis>` sie ein. Die mitgelieferte Vorgabe liegt in `assets/mailtexte.json`. Eigene Vorlagen der Konten, Konten und Token bleiben unberührt.

## Protokoll

Das **Protokoll** listet verschickte Karten, eingegangene Antworten und Bestätigungen in Wavelog, neueste zuerst, Zeiten in UTC. Man kann nach diesen Ereignissen filtern. Ein Versandeintrag nennt das verwendete Design und den Versandlauf. Bei E-Mail-Empfang kommen E-Mails zur Prüfung dazu. Einträge aus QSL-Anfragen sind als solche vermerkt.

## QSL-Anfragen

Unter /request können andere Funkamateure ohne Anmeldung eine QSL-Karte anfordern. Sie geben beide Rufzeichen, Datum und Uhrzeit in UTC, Frequenz, Betriebsart, RST und ihre E-Mail-Adresse an. Alle Felder sind Pflicht, und die Seite gibt es in denselben 11 Sprachen wie die Bestätigungsseite. Passt ein QSO, kann der Anfragende innerhalb von 30 Minuten die Karte anfordern und optional ein eigenes Bild hochladen.

Verglichen werden die Rufzeichen, die Zeit innerhalb der Toleranz, das Band und die Gruppe der Betriebsart (Sprechfunk, CW, digital). Der RST-Wert wird nicht verglichen, weil Richtung und Schreibweise oft abweichen.

Bei automatischem Versand geht die Voreinstellung der Station sofort hinaus, und eine hochgeladene Gegenkarte wird dem QSO zugeordnet. Ohne Voreinstellung gilt das zuletzt genutzte Design, sonst die Stationskarte. Je QSO ist eine Anfrage möglich. Wurde für das QSO schon eine Karte verschickt, wartet die Anfrage auf Freigabe. Wurde mit der Anfrage eine Karte oder ein Foto hochgeladen, trägt die gesendete Karte TNX QSL. Die E-Mail nutzt dann den Dankestext ohne Bitte um Bestätigung oder Antwort. Auch nach einem fehlgeschlagenen Versand wartet sie auf Freigabe. Die E-Mail-Adresse wird nicht überprüft.

Jedes Konto kann den automatischen Versand unter QSL-Anfragen abschalten. Offene Anfragen werden auf der Übersicht gemeldet und unter QSL-Anfragen freigegeben oder abgelehnt. Administratoren schalten auf derselben Seite die Funktion für alle ein oder aus und stellen die Zeittoleranz ein. Die Funktion ist anfangs eingeschaltet. Die Toleranz reicht von 0 bis 120 Minuten, Vorgabe sind 15. Beim Ablehnen wird das hochgeladene Bild gelöscht.

Auf derselben Seite schalten Administratoren den Hinweis auf die Landingpage ab, der unter dem Inhalt der Anmelde-, Bestätigungs- und Anfrageseite steht, und ändern seine Ziel-URL. Der Hinweis ist anfangs eingeschaltet.

## Sicherung und Wiederherstellung

Administratoren finden im Menü die Seite Sicherung. Sie lädt ein ZIP-Archiv mit den Daten aller Konten herunter: Datenbank, versendete Karten, Gegenkarten, Kartendesigns, Layouts, Logos und die in qsl-mail gespeicherten Einstellungen. Ohne Anmeldung ist die Seite für alle erreichbar, die qsl-mail öffnen können.

Die Konfigurationsdatei auf dem Server und ihre Zugangsdaten gehören nicht dazu. Zugangsdaten sind nur enthalten, wenn sie bereits in der Datenbank liegen. Der Schlüssel für gespeicherte Wavelog-Token bleibt auf dem Server. Das Archiv enthält E-Mail-Adressen und gültige Bestätigungslinks und sollte geschützt aufbewahrt werden.

Zum Wiederherstellen wird das Archiv hochgeladen und geprüft. Unvollständige oder beschädigte Archive und Archive aus einer neueren Version lehnt qsl-mail ab. Danach zeigt eine Seite den aktuellen Stand neben dem der Sicherung. Erst mit gesetztem Häkchen und Daten jetzt ersetzen werden die Daten überschrieben. Alle Benutzer müssen sich danach neu anmelden.
