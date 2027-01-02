# QSL-Mail

[English](README.md) | **Deutsch**

Begleit-App in PHP, die QSL-Karten für QSOs aus Wavelog gestaltet und per E-Mail verschickt. Der Empfänger kann den Empfang bestätigen und die eigene Karte hochladen. Optional geht das auch als Antwort auf die E-Mail. Über die öffentliche Seite `/request` können andere Funkamateure selbst eine Karte anfordern.

Wavelog wird nur über **API v2** angesprochen. Stationen, Logbücher und die Wavelog-Konfiguration werden nicht geschrieben. Nach erfolgreichem Versand setzt die App bei PSE QSL nur `qsl_sent=R`, sonst `qsl_sent=Y`, `qsl_sent_via=E` und `qslsdate` auf das heutige Datum. Bei TNX QSL gilt das QSO danach als endgültig bestätigt: lokal und in Wavelog mit `qsl_rcvd=Y`, `qsl_rcvd_via=E` und `qslrdate`. Nach der Bestätigung eines PSE-Versands setzt sie dieselben Empfangsfelder. Von Hand lässt sich der Status im [Rufzeichen-Fenster](#rufzeichen-fenster) ändern. Hochgeladene Gegenkarten bleiben in dieser App, weil Wavelog dafür keine API hat.

Es wird **Wavelog 3.2.6 oder neuer** benötigt. Die PHP-Mindestversion ist die von Wavelog, derzeit PHP 8.2 laut dessen Installer. Verlangt die lokale Wavelog-Installation eine höhere Version, gilt diese. Der Installer verlangt die Erweiterungen `curl`, `gd`, `pdo_sqlite`, `mbstring`, `fileinfo`, `openssl` und `zip`. Gespeicherte Wavelog-Token werden mit `sodium` oder ersatzweise `openssl` verschlüsselt. `mysqli` ist optional und nötig, damit der Installer Mail-Einstellungen und Benutzer aus einer lokalen Wavelog-Datenbank lesen kann.

Das Beta-Paket 0.8 enthält `tests/` und `docs/`.

## Einrichtung

Eine Schritt-für-Schritt-Anleitung auf Englisch steht in [`docs/installation-en.md`](docs/installation-en.md).

Neue Installationen öffnen den Installer im Browser (`/install/`). Er startet auf Englisch, Deutsch ist wählbar. Er prüft die Voraussetzungen, übernimmt auf demselben Server Werte aus Wavelog nur lesend, schreibt `config.toml` und sperrt sich danach. Eine bestehende `config.toml` bleibt beim Update erhalten.

- Liegt Wavelog auf demselben Server, darf der API-Token im Installer leer bleiben. Sonst ist er Pflicht. Andere Benutzer tragen ihren Token nach der Anmeldung ein.
- Ein eigener Schritt fragt, ob die Benutzer aus Wavelog übernommen oder lokale Benutzer angelegt werden. Die Übernahme braucht Wavelog auf demselben Server und eine lesbare Datenbank. Wavelog-Administratoren (`user_type` 99) erscheinen rot; ein Häkchen entscheidet, ob sie in QSL-Mail Administrator werden.
- Übernommene Benutzer werden als lokale Konten mit zufälligem Passwort angelegt. Wavelog-Passwörter werden nicht kopiert. Im Modus `local` setzt ein Administrator ihnen unter **Benutzer** ein Startpasswort. Im Modus `wavelog` melden sie sich mit ihrem Wavelog-Zugang an; die im Installer gewählte Adminrolle gilt auch dort. Sie ist an die Wavelog-Benutzer-ID gebunden (`settings`, Schlüssel `wavelog_admin_ids`) und entfällt, wenn das Konto gelöscht wird. Der Besitzer von `wavelog_token` bleibt in jedem Fall Administrator. Bestehende Installationen bekommen nachträglich keine Rechte.
- Der Anmeldemodus `local` oder `wavelog` ist eine getrennte Wahl.
- Der Startadministrator `admin` darf umbenannt werden und bekommt ein neues Passwort mit mindestens 8 Zeichen, das nicht `admin` sein darf. Das Startpasswort wird nicht abgefragt.
- Über die Schritte lässt sich eine frühere Seite korrigieren, eingegebene Werte bleiben stehen.

Nach der Installation `php bin/adressen.php` etwa alle 15 Minuten einplanen, `php bin/posteingang.php` etwa alle 10 Minuten, wenn der Mailempfang an ist, und `php bin/hinweise.php` einmal am Tag. Als denselben Benutzer ausführen, unter dem die Website läuft. Der Installer zeigt dafür eine Copy-Paste-Vorlage mit den Pfaden dieser Installation.

### Manuelle Einrichtung

Ohne Installer die Vorlage kopieren und ausfüllen:

```bash
cp config.example.toml config.toml
```
 `config.toml` bleibt im Repository-Root, wird nicht nach `public/` kopiert und gehört nicht ins Repository. Alternativ dieselben Werte als Umgebungsvariablen setzen:

| Zweck | TOML | Umgebung |
| --- | --- | --- |
| Wavelog-Basis-URL | `wavelog_url` | `WAVELOG_URL` |
| API-v2-Token | `wavelog_token` | `WAVELOG_TOKEN` |
| Öffentliche HTTPS-Adresse für Bestätigungslinks | `public_base_url` | `PUBLIC_BASE_URL` |
| Sprache der Betreiberseiten (`de` oder `en`, Standard `de`) | `language` | `QSLMAIL_LANGUAGE` |
| QRZ-Benutzer und Passwort | `[qrz]` | `QRZ_USERNAME`, `QRZ_PASSWORD` |
| HamQTH-Benutzer und Passwort | `[hamqth]` | `HAMQTH_USERNAME`, `HAMQTH_PASSWORD` |
| SMTP | `[smtp]` | `SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_FROM`, `SMTP_STARTTLS`, `SMTP_SSL` |
| Gegenkarten per E-Mail-Antwort (optional) | `[inbox]` | `INBOX_ENABLED`, `INBOX_REPLY_ADDR`, `INBOX_IMAP_HOST`, `INBOX_IMAP_USERNAME`, `INBOX_IMAP_PASSWORD` usw. |
| Anmeldung (`off`, `local`, `wavelog`; Standard `off`) | `[auth]` `mode` | `QSLMAIL_AUTH_MODE` |
| Mindestlänge neuer Passwörter (6 bis 128, Standard 8) | `[auth]` `min_password_length` | `QSLMAIL_MIN_PASSWORD_LENGTH` |
| Abmeldung nach Inaktivität in Minuten (1 bis 1440, Standard 10) | `[auth]` `idle_timeout_minutes` | `QSLMAIL_IDLE_TIMEOUT_MINUTES` |
| Datenverzeichnis (Standard `data/`) | `data_dir` | `QSLMAIL_DATA` |
| Schlüssel für gespeicherte Wavelog-Token (optional) | `[auth]` `secret_key` | `QSLMAIL_SECRET_KEY` |

QRZ- und HamQTH-Zugänge sowie SMTP liegen danach in der Konfiguration **dieser App**. Der Installer darf sie auf demselben Server aus Wavelog nur lesen und als änderbare Vorgabe zeigen. Der laufende Betrieb liest sie nicht erneut aus Wavelog. QRZ, HamQTH und SMTP dürfen leer bleiben.

`public_base_url` ist die öffentliche HTTPS-Adresse, unter der die App wirklich erreichbar ist, inklusive Unterordner und ohne abschließenden Schrägstrich. Liegt die App neben Wavelog unter `https://example.org/qsl-mail/public/`, ist das `https://example.org/qsl-mail/public`. Bestätigungslinks, Links zum Zurücksetzen des Passworts, Links in Benachrichtigungen und die unter **QSL-Anfragen** angezeigte Adresse von `/request` bauen darauf auf. Ist der Wert keine öffentliche HTTPS-Adresse, verwendet qsl-mail `https://do4xy.de/qsl-mail`.

## Installation neben Wavelog

Die App läuft auf Apache2 unter Plesk und kann parallel zu Wavelog liegen. Der Document-Root muss nicht auf `public/` zeigen. Die App erkennt selbst, ob sie über das Repo-Root, über `public/` oder über einen Unterordner wie `/qsl-mail/public` aufgerufen wird.

1. Das Repository in einen Ordner neben oder unterhalb der Wavelog-Installation legen, zum Beispiel `qsl-mail/`.
2. `data/` und für den Installer auch das Repo-Root für den PHP-Benutzer von Plesk beschreibbar machen.
3. Die Domain per HTTPS ausliefern.
4. Den Installer öffnen oder `config.toml` von Hand anlegen und `public_base_url` auf die Adresse der gewählten Startseite setzen.
5. Apache muss `.htaccess` auswerten (`AllowOverride`). Die Regeln sperren `config.toml`, `bin/`, `src/`, `data/`, `templates/`, `tests/` und `assets/`, auch wenn das Document-Root oberhalb von `public/` liegt. Vorhandene Dateien in `public/` werden direkt ausgeliefert, alle anderen App-Pfade gehen an `index.php`.

Startseite, jeweils mit und ohne `index.php`:

| Ablage | Startseite |
| --- | --- |
| Document-Root ist `public/` | `https://…/` oder `https://…/index.php` |
| Document-Root ist das Repo | `https://…/` oder `https://…/index.php`, außerdem `https://…/public/` |
| App liegt unter `/qsl-mail` | `https://…/qsl-mail/` oder `https://…/qsl-mail/index.php`, außerdem `https://…/qsl-mail/public/` und `https://…/qsl-mail/public/index.php` |

Danach anmelden, unter **Konto** den eigenen Token hinterlegen, Station wählen, QSOs prüfen, ein Kartendesign für den Versandlauf wählen und bestätigen, Karten senden. Die Oberfläche übernimmt das Theme der Wavelog-Installation. Ein Kartenbild aus Wavelog übernimmt qsl-mail nicht, weil die Wavelog-API v2 keines bereitstellt; eigene Motive unter **Kartendesign** hochladen.

## Sprache und Cookies

Die Betreiberseiten gibt es auf Deutsch und Englisch. Die Sprachauswahl steht im Menü oben rechts unter den Menüpunkten, mit Anmeldung also unter **Konto**. Auf der Anmeldeseite, in der Vorschau, auf der Cookie-Seite und bei verweigertem Zugriff steht sie oben auf der Seite. Es gilt in dieser Reihenfolge `?lang=`, das Cookie `qslmail_lang`, die Browsersprache und zuletzt `language` aus der Konfiguration.

Das Sprach-Cookie wird nur mit Zustimmung gesetzt. Die Wahl lässt sich über **Cookies** in der Fußzeile ändern. Die öffentlichen Seiten `/bestaetigen` und `/request` haben eine eigene Auswahl mit 11 Sprachen.

## Übersicht und Versand

Die **Übersicht** zeigt die QSOs des gewählten Stationsprofils.

- **Filter:** „Als gesendet markierte Papier-QSLs ausblenden“ (Standard aus), „Elektronisch bestätigte QSOs ausblenden“ für LoTW, eQSL, Club Log und QRZ (Standard an) und eine Suche nach einem Teil des Rufzeichens. Filter und Zeilen pro Seite bleiben gespeichert.
- **PSE QSL und TNX QSL:** Höchstens eines der beiden Häkchen ist gesetzt, beide dürfen leer sein. Ohne eigene Wahl gilt TNX QSL, wenn das QSO in Wavelog als empfangen gilt, sonst PSE QSL. In der Übersicht entfernt das eine das andere. Kommen trotzdem beide an oder sind beide aus früherer Zeit gespeichert, gilt TNX QSL. Häkchen und Kommentar werden beim Ändern gespeichert.
- **Vorlage:** TNX QSL nutzt die TNX-Vorlage. PSE QSL und der Versand ohne Häkchen nutzen die PSE-Vorlage mit Bestätigungslink. Die Übersicht zeigt die verwendeten Vorlagen an.
- **Design:** Vor jedem Lauf genau ein Design wählen und bestätigen, siehe [Kartendesigns](#kartendesigns).

### Rufzeichen-Fenster

Ein Klick auf das Rufzeichen auf Übersicht, **Erhaltene Karten** und **QSL-Anfragen** öffnet die vorhandenen QSO-Daten, die Daten des Inhabers, den Status mit Datum und die E-Mail-Adresse.

Nach einer Extra-Bestätigung ändert das Fenster den Status lokal und in Wavelog:

- **Bestätigung setzen** bestätigt das QSO.
- **Bestätigung öffnen** nimmt die Bestätigung zurück (`qsl_rcvd=N`).
- **Upload zurücksetzen** entfernt die Gegenkarte aus der Zuordnung und öffnet auch die Bestätigung.
- **Versand zurücksetzen** verwirft den Versand, macht seinen Bestätigungslink ungültig und setzt `qsl_sent` und `qsl_rcvd` in Wavelog auf `N`.

Eine eingetragene oder korrigierte Adresse hat Vorrang vor der Adresse im QSO und kann für weitere QSOs desselben Rufzeichens gelten. Danach lässt sich das Rufzeichen gegen QRZ, HamQTH und spätere Quellen sperren. Die Sperre erscheint als rotes geschlossenes Schloss; ein Klick darauf hebt sie auf.

## Bestätigungsseite

Über den Link aus der PSE-QSL-E-Mail (`/bestaetigen/<token>`) sieht die Gegenstation die versendete Karte und bestätigt den Empfang. Optional lädt sie ihre eigene Karte als PNG, JPEG oder WebP bis 8 MB hoch. Eine TNX-QSL-E-Mail enthält diesen Link nicht; mit dem Versand ist das QSO abgeschlossen.

- Die Dateiauswahl (**Datei auswählen**, **Keine Datei ausgewählt**) ist in alle 11 Sprachen der Seite übersetzt.
- Das Bild lässt sich auch per Drag-and-drop in das Feld ziehen. Format und Größe werden dabei sofort geprüft.
- Wer zum ersten Mal ohne Bild bestätigt, wird gefragt, ob stattdessen ein Foto hochgeladen werden soll. **Ohne Karte bestätigen** schließt trotzdem ab.

### Ablauf vom QSO bis zur Gegenkarte

```mermaid
flowchart TD
    Q(["QSO in Wavelog"])

    Q --> O["Overview loads QSOs and filters them"]
    O --> A["Email address from QSO, QRZ or HamQTH"]
    A --> M["Manual send with PSE or TNX"]
    M --> S["PSE: card by email with confirmation link"]
    M --> TNX["TNX: card by email, QSO closed, no upload"]
    S --> W1["Wavelog: qsl_sent = R for PSE, else Y"]
    TNX --> W1T["Wavelog: qsl_sent = Y and qsl_rcvd = Y"]
    W1T --> E

    W1 --> C["/bestaetigen"]
    W1 --> E["Reply by email, if inbox is on"]
    C -->|"with card"| U
    C -->|"without card, after the question"| W2
    E -->|"matched and valid card"| U
    E -->|"unclear or no valid card"| P["Review folder"]

    Q --> R["/request matches the QSO"]
    R -->|"no match"| N["Same message either way"]
    R -->|"match"| F{"Automatic mode on and no send yet?"}
    F -->|"yes"| D{"Card uploaded?"}
    F -->|"no, or send failed"| G["Approval under /anfragen"]
    G -->|"approved"| D
    G -->|"rejected"| X["Uploaded card is deleted"]
    D -->|"no, PSE"| S
    D -->|"no, TNX"| TNX
    D -->|"yes"| T["Thank-you mail with TNX QSL, qsl_sent = Y, QSO closed"]
    T --> U

    U[("Card stored in data/uploads/ and linked to the send")]
    U --> W2["Wavelog: qsl_rcvd = Y, qsl_rcvd_via = E, date"]
    U --> V["Shown under /erhaltene-karten and in the overview"]
```

Nach einer Bestätigung ohne Karte lässt sich eine Gegenkarte später nachreichen. Alle Gegenkarten liegen unter **Erhaltene Karten** und lassen sich dort einzeln oder gesammelt herunterladen. Schlägt die Aktualisierung in Wavelog fehl, bleibt die Karte gespeichert: Bei E-Mail-Antworten versucht es der nächste Lauf erneut, bei `/request` mit Karte gibt es keinen automatischen Neuversuch.

## Kartendesigns

- **Kartendesign** zeigt alle Designs, die das Konto nutzen kann: eigene Designs, die Standardkarten aus `assets/karten/` und die Stationskarte der gewählten Station (Rufzeichen, QTH, Land und Locator aus dem eigenen Wavelog-Stationsprofil; sie entsteht, sobald der eigene Token unter **Konto** hinterlegt ist, und wird neu erzeugt, wenn sich das Profil in Wavelog ändert).
- **Eigene Designs:** Jedes Konto kann beliebig viele hochladen, umbenennen und entfernen. Sie sieht nur dieses Konto, auch Administratoren nicht.
- **Standardkarten im Ordner `assets/karten/`:** Mitgelieferte Karten und die Karten, die ein Administrator bereitstellt, liegen in diesem Repo-Ordner. Eine passende Bilddatei dort abzulegen reicht. Nur Administratoren legen solche Karten ab, benennen sie um oder entfernen sie; sie stehen allen Benutzern zur Auswahl. Entfernen geht nur, solange kein laufender Versand die Karte nutzt. Normale Benutzer wählen die Karte und speichern nur ihr eigenes Layout. Für alle fünf mitgelieferten Karten gilt das Vorgabelayout samt Logo aus `assets/karten/kartenlayouts.json`, solange weder Benutzer noch Administrator ein eigenes Layout gespeichert haben. Kann der Server den Ordner nicht beschreiben, bleiben neue Uploads unter `data/designs/blanko/`; die Dateien in `assets/karten/` liest die App trotzdem. Bisherige Blanko-Karten aus `data/designs/blanko/` übernimmt qsl-mail beim Start in `assets/karten/`, wenn der Ordner beschreibbar ist. Die alten Dateien bleiben liegen.
- **Admin-Layouts übernehmen:** `php bin/kartenlayouts.php export <verzeichnis>` schreibt die gemeinsamen Layouts und Logos der Standardkarten, zugeordnet über den Dateinamen. `php bin/kartenlayouts.php import <verzeichnis>` liest sie auf einer Installation ein, die schon einmal gestartet wurde. Benutzerkopien, Konten und Token sind nicht enthalten. Für das Repo `kartenlayouts.json` und den Ordner `logos/` aus dem Export nach `assets/karten/` kopieren. Die App lädt Layout und Logo dann als Vorgabe, ohne Import. Gespeicherte Layouts behalten Vorrang und ihr eigenes Logo. Persönliche Kopien der Benutzer übernehmen das Logo der Standardkarte. Ältere Kopien ohne Logo bekommen es einmalig dazu; entfernt ein Benutzer es danach, bleibt es entfernt.
- **Format:** DIN A6, 148 × 105 mm quer (105 × 148 mm hoch geht auch). Uploads und Dateien in `assets/karten/` (PNG, JPEG, WebP) müssen ungefähr dieses Seitenverhältnis haben (±12 %) und werden auf 874 × 620 Pixel (150 dpi) skaliert. Die Orientierung folgt dem Bild. Felder werden nach dem Layout eingedruckt, ohne Layout nach der bisherigen festen Beschriftung. Eingedruckte Feldrahmen erzeugen kein automatisches Layout.
- **Versand:** Vor jedem manuellen Versandlauf auf der Übersicht genau ein Design wählen und bestätigen. Ohne Wahl und Bestätigung wird nichts versendet. Die Wahl gilt für alle Karten des Laufs und steht im **Protokoll** („Design: … · Versandlauf …“). Vorausgewählt ist die Voreinstellung der Station, sonst das zuletzt für die Station genutzte Design; die Bestätigung muss trotzdem gesetzt werden. Die **Vorschau** zeigt das gewählte Design.
- **Geänderte Standardkarten:** Speichert ein Benutzer ohne Adminrechte ein eigenes Layout für eine Standardkarte, entsteht eine Kopie für die gewählte Station (Schlüssel `d:<id>@<station>` in `card_layouts`; für die Stationskarte `station:<id>`, dort auch bei Administratoren). Sie steht auf der Kartendesign-Seite unter **Eigene Designs**, ist als geänderte Standardkarte markiert und nennt die Station. **Kopie löschen** entfernt nur dieses Layout samt Logo; danach gilt für die Station wieder die unveränderte Standardkarte. Ältere, kontoweit gespeicherte Kopien gelten weiter für alle Stationen und werden bei der ersten Änderung oder Löschung auf die einzelnen Stationen verteilt.
- **Voreinstellung (Defaultkarte):** **Als Voreinstellung festlegen** wählt je Konto und Station eine Karte, die beim Versand immer vorausgewählt wird. **Voreinstellung aufheben** nimmt die Wahl zurück. Ohne Voreinstellung bleibt es beim zuletzt genutzten Design. Wird die gewählte Karte oder Kopie gelöscht, greift wieder dieses bisherige Verhalten und ein Hinweis erscheint auf Übersicht und Kartendesign. Gespeichert wird die Wahl in `settings` unter `default_design_station_<id>`. Der automatische Versand für QSL-Anfragen liest sie über `Store::defaultDesign($stationId)`.
- **Dateinamen gesendeter Karten:** Jede Karte bekommt einen eigenen Namen nach dem Muster `qsl-DO4XY-DL1ABC-2026-12-29-3f9a1c0b7d2e4a61.png` (eigene Station, Gegenstation, Datum des Versands in UTC, zufällige Kennung). Derselbe Name gilt für die Datei in `data/cards/`, den E-Mail-Anhang und den Konto-Export. Früher gespeicherte Karten behalten ihren Dateinamen auf dem Server und erscheinen im Export unter einem gleichbleibenden Namen nach demselben Muster, ohne eigene Station.
- **Bestätigungslinks** zeigen die Karte, wie sie versendet wurde. Spätere Umbenennungen oder entfernte Designs ändern daran nichts.
- **Kartendesigner:** auf der Kartendesign-Seite **Layout bearbeiten**. Felder (Rufzeichen, Datum (UTC), Time (UTC), Band, Frequenz, Modus, RST gesendet und empfangen, Name, QTH, Locator, eigenes Rufzeichen, Stationsdaten, PSE QSL, TNX QSL und Kommentar) und freie Texte auf die Karte ziehen oder antippen. PSE QSL und TNX QSL drucken nur ein Kreuz, wenn das Häkchen auf der Übersicht gesetzt ist. Schrift, Größe, Farbe, Fett, Ausrichtung und Breite einstellen, mit einem echten QSO der Station prüfen und speichern. Administratoren können stattdessen **Beispieldaten** mit PSE QSL oder TNX QSL wählen. Neue Felder starten mit Mono und 9 pt. Zusätzlich lässt sich ein Logo (PNG, JPEG oder WebP, höchstens 2 MB und 2000 Pixel je Seite) einsetzen, verschieben und in der Breite ändern. Vor dem Hochladen eines Logos und vor einem Wechsel von QSO oder Sprache werden ungespeicherte Änderungen gespeichert.
- **Geltung des Layouts:** Das Layout gilt für dieses Design. Bei einer gemeinsamen Standardkarte speichert ein Administrator das Layout für alle, die kein eigenes haben; andere Benutzer speichern je Station eine eigene Kopie. Die Kartendatei bleibt unverändert. **Bisherige Beschriftung wiederherstellen** löscht das gespeicherte Layout. Danach gilt das nächste vorhandene Layout: das des Administrators, dann das mitgelieferte Vorgabelayout, sonst die bisherige feste Beschriftung.

### Umstellung auf mehrere Designs

Läuft beim ersten Aufruf nach dem Update automatisch und nur einmal (Merker `design_library_migrated_at`):

1. Jedes bisherige Stationsdesign `data/designs/<konto>/<station>.png` wird ein eigenes Design dieses Kontos namens „Bisheriges Design Stationsprofil <station>“ und ist für diese Station vorausgewählt.
2. Liegt noch eine Vorgabedatei unter `default_design` und ist das nicht die zurückgezogene Datei `assets/do4xy-qsl-card.png`, bekommt das bisherige Konto (Konto 1) diese Karte als eigenes Design „Bisherige Vorgabe-Karte“; sie ist für Stationen ohne eigenes Design vorausgewählt. Fehlt die Datei, läuft die Umstellung weiter. Die zurückgezogene Karte wird nicht übernommen.
3. Generierte Standardkarten werden nicht übernommen, sie bleiben als Auswahl „Standardkarte <Rufzeichen>“.
4. Die alten Dateien bleiben liegen. Neue eigene Designs liegen in `data/designs/<konto>/eigene/`. Standardkarten, auch die vom Administrator bereitgestellten, liegen in `assets/karten/`. Zurück auf die alte Version geht ohne weitere Schritte; die neuen Tabellen `card_designs` und `send_runs` und die neuen Spalten in `sends` ignoriert sie. Nach dem Update hochgeladene Designs kennt sie nicht.

## E-Mail-Vorlagen

Unter **E-Mail-Vorlagen** (`/vorlagen`) legt der Administrator die Vorgaben für PSE QSL und TNX QSL fest. Andere Konten sehen die Vorgaben, können sie nicht ändern und speichern eigene Texte nur für das eigene Konto. Beim Versand gilt die angehakte eigene Vorlage dieser Art (`is_default`). Ist keine angehakt, gilt die Admin-Vorgabe. Eine Kopie einer Vorgabe wird automatisch angehakt. Beim Update wird die bisher verwendete eigene Vorlage einmalig angehakt, falls sie es noch nicht war. Auf derselben Seite steht der Dankestext für QSL-Anfragen mit Upload.

- Der HTML-Editor formatiert den Text. Platzhalter wie `{{callsign}}`, `{{band}}`, `{{freq}}` und `{{confirm_link}}` werden beim Versand ersetzt. Ältere deutsche Platzhalter bleiben gültig.
- Die Karte hängt immer als PNG an. `{{qsl_card}}` bettet sie zusätzlich ein, `{{logo}}` setzt das QSL-Mail-Logo.
- **Export und Import:** `php bin/mailtexte.php export <verzeichnis>` schreibt die Admin-Vorgaben und den Dankestext nach `mailtexte.json`. `php bin/mailtexte.php import <verzeichnis>` liest sie auf einer Installation ein, die schon einmal gestartet wurde. Dieselbe Datei exportiert und importiert der Administrator auf der Seite **E-Mail-Vorlagen**. Die mitgelieferte Vorgabe liegt in `assets/mailtexte.json`. Eigene Vorlagen der Konten, Konten und Token sind nicht enthalten.

## Anmeldung

Ohne Einstellung (`[auth] mode = "off"`) sind die Betreiberseiten wie bisher ohne Anmeldung erreichbar. Mit `mode = "local"` oder `mode = "wavelog"` sind alle Seiten geschützt, außer den öffentlichen Seiten: Anmeldeseite, Seiten zum Zurücksetzen des Passworts, eingeschaltete Registrierung, Anfrageseite `/request`, Cookie-Seite `/cookies`, Bestätigungsseite mit Token, Kartenbild, hochgeladene Karte, die Logos (`/app-logo` für QSL-Mail im Header, `/logo` für AppStrakt im Footer), das Favicon (`/favicon.ico`), Stylesheet, Skripte für Editor und Rufzeichen-Fenster, die Grafik des Landingpage-Hinweises, Flaggen und Schriften. Die Vorschau der Bestätigungsseite gehört zum Betreiberbereich.

Für beide Modi gilt:

- Eine Sitzung gilt höchstens 12 Stunden. Ohne Seiten- oder Formularanfrage endet sie nach `idle_timeout_minutes` (Vorgabe 10). Mit „Angemeldet bleiben“ auf der Anmeldeseite gilt die Sitzung 30 Tage ab der Anmeldung, auch nach einem Neustart des Browsers und ohne Inaktivitätsfrist. Abmelden, eine Passwortänderung sowie Sperren oder Löschen des Kontos beenden sie vorher; nach einer eigenen Passwortänderung läuft im selben Browser eine neue, gewöhnliche Sitzung weiter. Änderungen direkt in Wavelog, etwa ein neues Wavelog-Passwort, erkennt qsl-mail erst bei der nächsten Anmeldung. Nach 5 Fehlversuchen für einen Namen (oder 50 insgesamt) innerhalb von 15 Minuten wird die Anmeldung vorübergehend gesperrt.
- Das Anmeldeprotokoll unter **Benutzer** speichert Ereignis, Name, Grund und Zeit, keine IP-Adressen, Passwörter oder Token.
- Das Sitzungs-Cookie ist `Secure`. Lokal mit dem PHP-Built-in-Server funktioniert die Anmeldung daher nur über `http://localhost`.
- Beim Umschalten auf `local` gelten bestehende Wavelog-Sitzungen nicht mehr. Im Modus `wavelog` bleibt die Sitzung des lokalen Administrators gültig.

### Eigene Benutzer (`mode = "local"`)

Der Installer legt den ersten Administrator an. Bei manueller Einrichtung ihn vor dem Einschalten per SSH auf dem Server anlegen: Das Passwort wird verdeckt abgefragt:

```bash
cd /pfad/zu/qsl-mail
php bin/benutzer.php admin-anlegen <name>
```

Den Befehl als derselbe Systembenutzer ausführen, unter dem PHP für die Domain läuft (unter Plesk der Systembenutzer des Abonnements), damit `data/qslmail.db` für die Website schreibbar bleibt. Danach in `config.toml` unter `[auth]` `mode = "local"` setzen.

- Weitere Benutzer legt ein Administrator unter **Benutzer** an. Rollen: **Administrator** (alles, inklusive Benutzerverwaltung, Standardkarten, Vorgaben der E-Mail-Vorlagen, E-Mail-Empfang, Benachrichtigungstexte, Sicherung und Systemeinstellungen unter **QSL-Anfragen**) und **Betreiber** (die übrigen Seiten). Dort lassen sich Benutzer auch deaktivieren, ihr Passwort zurücksetzen und löschen.
- Die öffentliche Registrierung ist standardmäßig aus. Unter **Benutzer** kann ein Administrator sie einschalten. Dann zeigt die Anmeldeseite **Registrieren**. Im Modus `local` entsteht ein Betreiberkonto, im Modus `wavelog` führt der Weg zur Kontoanlage in Wavelog. Ausgeschaltet fehlt der Button, und `/registrieren` leitet zur Anmeldung.
- Neue Benutzer und zurückgesetzte Passwörter müssen beim nächsten Anmelden ein eigenes Passwort festlegen.
- Unter **Konto** trägt jedes Konto eine E-Mail-Adresse ein. Auf der Anmeldeseite steht **Passwort vergessen**. Der Link geht an die hinterlegte Adresse und gilt eine Stunde. Ohne Adresse bleibt die Antwort gleich. Im Modus `wavelog` gilt das nur für lokale Konten wie den lokalen Administrator; Wavelog-Passwörter werden in Wavelog verwaltet.
- **Benachrichtigungen** zu erhaltenen oder angefragten QSL-Karten wählt jedes Konto unter **Konto**: keine Mail (Standard), sofort oder einmal pro Tag. Die Tagesmail verschickt `php bin/hinweise.php`, das Ergebnis steht in `data/hinweise.log`:

  ```bash
  15 7 * * * php /pfad/zu/qsl-mail/bin/hinweise.php
  ```

- Die Texte dieser Mails gestaltet ein Administrator im Menü unter **Benachrichtigung** (`/benachrichtigung`, bisher `/hinweistexte`) im HTML-Editor, auf Deutsch und Englisch. `%s` steht für die Rufzeichen und in der Fußzeile für den Link zu den erhaltenen Karten. Variablen aus den E-Mail-Vorlagen wie `{{freq}}` und `{{logo}}` sind erlaubt; QSO-Angaben werden nur bei genau einem Rufzeichen gefüllt, `{{confirm_link}}` und `{{qsl_card}}` bleiben leer, `{{logo}}` im Betreff ebenfalls. Ohne eigene Änderung gelten die bisherigen Texte.
- Eigenes Passwort ändern: **Konto** im Menü. Neue Passwörter brauchen mindestens `min_password_length` Zeichen (Standard 8).
- Jeder Benutzer hinterlegt unter **Konto** seinen eigenen Wavelog-API-Token (siehe [Getrennte Konten](#getrennte-konten)). Der erste Administrator übernimmt die bisherigen Daten und arbeitet ohne eigenen Token mit `wavelog_token` aus `config.toml` weiter.
- Ausgesperrt: `php bin/benutzer.php passwort-setzen <name>` setzt ein neues Passwort und beendet alle Sitzungen dieses Benutzers. `php bin/benutzer.php liste` zeigt alle Benutzer.

### Wavelog-Konten (`mode = "wavelog"`)

Im Modus `wavelog` meldet sich der lokale Administrator mit dem Namen und dem Passwort an, die der Installer gesetzt hat. Jeder andere Benutzer der Wavelog-Instanz aus `wavelog_url` meldet sich mit seinem **Wavelog-Benutzernamen und Wavelog-Passwort** an. qsl-mail prüft diese Angaben bei der Wavelog-Anmeldung und speichert das Wavelog-Passwort nicht. Bei falschem Passwort erscheint der Hinweis, dass das Passwort in Wavelog geändert worden sein kann. Der lokale Administrator sieht diesen Hinweis nicht. Es braucht keinen MySQL-Zugang; nur in `config.toml` unter `[auth]` `mode = "wavelog"` setzen.

- **Nach der Anmeldung:** Den persönlichen API-v2-Token (`wl2_…`, Scopes siehe [Wavelog-Token](#wavelog-token)) trägt man unter **Konto** ein. Er ist keine Voraussetzung der Anmeldung. qsl-mail prüft ihn über `GET /api/v2/token` und speichert ihn verschlüsselt für dieses Konto.
- **Token widerrufen:** Lehnt Wavelog den gespeicherten Token ab, ruft qsl-mail für dieses Konto nichts mehr ab und verlangt unter **Konto** einen neuen Token.
- Rollen: Der lokale Administrator bleibt Administrator. Außerdem ist das Wavelog-Konto **Administrator**, dem der in qsl-mail eingetragene `wavelog_token` gehört; alle anderen Wavelog-Konten sind **Betreiber**, außer denen, die der Installer als Administrator übernommen hat. Lässt sich der Besitzer nicht ermitteln, etwa ohne Token, behält ein bekanntes Konto seine bisherige Rolle. Der erste Administrator aus Installer-Konto und Token-Besitzer, der sich anmeldet, übernimmt die bisherigen Daten, sofern sie noch niemandem gehören.
- Ist Wavelog bei der Anmeldung nicht erreichbar, lehnt qsl-mail sie mit derselben Meldung ab wie bei falschen Angaben. Laufende Sitzungen bleiben bis zum Ablauf gültig.
- **Benutzer** zeigt in diesem Modus, wer sich angemeldet hat. Anlegen, Rollen und Passwort-Reset für Wavelog-Konten gibt es hier nicht; diese Konten werden in Wavelog verwaltet. Das Passwort des lokalen Administrators ändert er unter **Konto**.

## Getrennte Konten

Mit Anmeldung (`local` oder `wavelog`) hat jeder Benutzer ein eigenes Konto. Es sieht und bearbeitet nur seine eigenen QSOs, gesendeten Karten, erhaltenen Gegenkarten, QSL-Anfragen, Kartendesigns, eigenen E-Mail-Vorlagen, Kartenfelder, Filter und Seiteneinstellungen, das Protokoll und die Zahlen dazu. Das gilt auch für Administratoren; sie verwalten zusätzlich die Benutzer, die Standardkarten für alle (siehe [Kartendesigns](#kartendesigns)), die Vorgaben der [E-Mail-Vorlagen](#e-mail-vorlagen), den [E-Mail-Empfang](#gegenkarten-per-e-mail-antwort), die Benachrichtigungstexte, die [Sicherung](#sicherung-und-wiederherstellung) und die Systemeinstellungen der [QSL-Anfragen](#qsl-anfragen-über-request).

- **Eigenes QTH:** Vorrang hat das QTH aus dem jeweiligen Wavelog-Stationsprofil. Unter **Konto** lässt sich für jede Stations-ID ein eigenes QTH mit bis zu 80 Zeichen eintragen. Es gilt nur für diese Station und nur, wenn in Wavelog kein QTH steht oder **QTH aus Wavelog ersetzen** angehakt ist. Verwendet wird es auf der Stationskarte, in der Fußzeile von Karten ohne eigenes Layout, im Designerfeld „Eigenes QTH“, im Platzhalter `{{station_city}}` und in der Stationsauswahl. Freie Texte im Designer, ein fest im Kartenbild enthaltener Ort und bereits verschickte Karten bleiben unverändert. Ein leeres Feld stellt das QTH aus Wavelog wieder her. In Wavelog wird nichts geändert.
- **Eigener Wavelog-Token:** unter **Konto** hinterlegen, ersetzen und mit **Verbindung prüfen** testen. qsl-mail prüft den Token vor dem Speichern bei Wavelog (im Modus `wavelog` muss er zum angemeldeten Wavelog-Konto gehören). QSO-Abruf, Stationsprofile und Wavelog-Updates des Kontos laufen nur mit diesem Token. Ohne Token zeigt qsl-mail dem Konto keine QSOs.
- **Administrator ohne QSO-Übertragung:** Fehlt der Token, nennt die Übersicht für Administratoren den Token und das Ausschalten der Synchronisation. Unter **Konto** schaltet **Sync deaktivieren** die Synchronisation für dieses Administratorkonto aus; **Sync aktivieren** schaltet sie wieder ein. Bei ausgeschalteter Synchronisation zeigt die Übersicht das QSL-Mail-Logo, den Text „Synchronisation deaktiviert“ und eine Statistik aus den lokalen Daten: Benutzer, QSLs verschickt, QSLs erhalten, Requests und Top User, jeweils für Tag, Monat, Jahr und Insgesamt. Normale Benutzer behalten den bisherigen Hinweis und brauchen weiter ihren Token.
- Der Token wird nie wieder angezeigt, nur seine letzten vier Zeichen. Er liegt verschlüsselt in `data/qslmail.db` (libsodium secretbox, sonst AES-256-GCM) und wird nicht protokolliert.
- **Schlüssel:** `[auth] secret_key` bzw. `QSLMAIL_SECRET_KEY`, sonst legt qsl-mail beim ersten Speichern `data/secret.key` an (nur für den PHP-Benutzer lesbar). Die Datei zusammen mit der Datenbank sichern. Geht der Schlüssel verloren oder ändert er sich, müssen alle Konten ihren Token neu hinterlegen; sonst geht nichts verloren.
- **Bestätigungslinks** für Gegenstationen funktionieren weiter ohne Anmeldung. qsl-mail findet die Karte über den Link, ordnet sie dem Konto zu, das sie verschickt hat, und bestätigt mit dessen Token in Wavelog.
- **Bisherige Daten:** Alles aus dem Betrieb ohne Konten gehört dem ersten Konto, wer sich zuerst anmeldet: der erste angelegte lokale Benutzer oder im Modus `wavelog` der Besitzer von `wavelog_token`. Dieses Konto arbeitet ohne eigenen Token mit `wavelog_token` aus `config.toml` weiter.
- **Modus `off`** arbeitet unverändert mit `wavelog_token` aus `config.toml` und den bisherigen Daten.
- **Export:** **Karten exportieren** unter **Konto** lädt eine ZIP-Datei mit den verschickten Karten (`karten/`), den eingegangenen Antworten (`antworten/`) und den Bildern aus offenen QSL-Anfragen (`anfragen/`) dieses Kontos herunter. Dafür ist die PHP-Erweiterung `zip` nötig.
- **Löschen:** Wird ein lokaler Benutzer unter **Benutzer** gelöscht oder löscht jemand unter **Konto** sein eigenes Konto, entfernt qsl-mail endgültig alle Daten und Dateien dieses Kontos: verschickte und erhaltene Karten, eigene Designs, Layouts, Logos, Vorlagen, QSL-Anfragen, Protokoll, Einstellungen und den gespeicherten Token. Die Sitzungen enden, und die Bestätigungslinks des Kontos gelten nicht mehr. Gemeinsame Standardkarten, Einträge im Anmeldeprotokoll, Mails im Antwortpostfach und die Daten in Wavelog bleiben erhalten. Der letzte aktive lokale Administrator lässt sich nicht löschen.

### Umstellung einer bestehenden Installation

Die Umstellung läuft beim ersten Aufruf nach dem Update automatisch und nur einmal:

1. qsl-mail schreibt eine Sicherungskopie `data/qslmail.vor-benutzertrennung-<Datum>-<Zeit>.db`.
2. Alle vorhandenen Versände, Protokolleinträge, Vorlagen, Kartenfelder, Callbook-Ergebnisse, Namen und Einstellungen bekommen das Konto „Bisheriger Betrieb“. Der Wavelog-Theme-Cache bleibt gemeinsam.
3. Kartendesigns wandern von `data/designs/<station>.png` nach `data/designs/1/<station>.png`.
4. Bei der nächsten Anmeldung übernimmt der erste lokale Administrator (im Modus `wavelog` auch der Besitzer von `wavelog_token`, falls die Daten noch niemandem gehören) dieses Konto. Alle anderen Benutzer bekommen ein leeres Konto und hinterlegen unter **Konto** ihren eigenen Token.

Vor dem Update `data/` sichern. Zurück auf die alte Version: Sicherungskopie wieder als `data/qslmail.db` einsetzen und die Designs aus `data/designs/1/` zurück nach `data/designs/` legen.

## Optional: PHP-Built-in-Server

Der PHP-Built-in-Server ist nur ein optionaler Hinweis für lokale Versuche. Er ist nicht der Betriebsweg unter Plesk.

```bash
php -S 127.0.0.1:8080 -t public public/router.php
```

## Wavelog-Token

Ein API-v2-Token (`wl2_…`) mit diesen Scopes anlegen:

- `qso:read`
- `qso:write`
- `station:read`
- `lookup:read`
- `confirmation:read`

`lookup:read` dient der Namenssuche über Wavelog, `confirmation:read` der schnelleren Ermittlung elektronischer Bestätigungen.

Dieselben Scopes braucht jeder persönliche Token, den ein Konto unter **Konto** hinterlegt. Ohne `station:read`, `qso:read` oder `qso:write` speichert **Konto** den Token nicht und nennt das fehlende Recht; fehlen nur `lookup:read` oder `confirmation:read`, wird er gespeichert und die Einschränkung erklärt.

qsl-mail schickt jeden Token als `Authorization: Bearer …` und zusätzlich als `X-API-Key`, weil Apache unter Plesk den Header `Authorization` oft nicht an PHP weiterreicht. Leitet `wavelog_url` weiter (etwa von `http://` auf `https://`), folgt qsl-mail mit Token nur auf demselben Host; sonst `wavelog_url` auf die endgültige Adresse setzen. Lehnt Wavelog einen Token ab, stehen der Grund auf **Konto** und im Anmeldeprotokoll unter **Benutzer**, nie der Token selbst.

## Flaggen

Hinter dem Rufzeichen zeigen Übersicht, **Erhaltene Karten**, **Protokoll** und **Vorschau** die Flagge des Herkunftslands. Das Land kommt aus den QSO-Daten von Wavelog (DXCC oder Landesname). Die JSON-Liste von API v2 enthält diese Felder derzeit nicht; qsl-mail liest sie deshalb aus dem ADIF-Export derselben QSO-Liste. Fehlt das Land oder gibt es keine Flagge, bleibt die Stelle leer.

Die Flaggen liegen lokal unter `public/static/flags/`. Es gibt keine Abrufe bei einem fremden Dienst. Die SVG-Dateien stammen aus [flag-icons](https://github.com/lipis/flag-icons) und stehen unter der MIT-Lizenz, siehe `public/static/flags/LICENSE.txt`.

## Hintergrundlauf für Adressen

Zuerst gilt eine gesperrte oder von Hand eingetragene Adresse, dann das QSO-Feld `email`, dann das gespeicherte Ergebnis. Fehlt die Adresse, holt `php bin/adressen.php` sie bei QRZ und danach bei HamQTH und speichert sie je Konto. Während der Suche steht auf der Übersicht „Adresse wird gesucht“, ohne Treffer oder ohne eingerichtetes Callbook „keine E-Mail“. Ohne Adresse lässt sich das QSO nicht zum Versand auswählen.

`php bin/adressen.php` etwa alle 15 Minuten einplanen, als geplante Aufgabe in Plesk oder in der crontab. Als denselben Benutzer ausführen, unter dem die Website läuft. Zum Beispiel:

```bash
*/15 * * * * php /pfad/zu/qsl-mail/bin/adressen.php
```

Von Hand geht derselbe Befehl. Ein zweiter Lauf startet nicht, solange der erste die Sperre `data/adressen.lock` hält. Das Zeitbudget ist 60 Sekunden, änderbar mit `--budget=90`. Das Ergebnis steht in `data/adressen.log`, ohne Token oder Passwörter.

## Gegenkarten per E-Mail-Antwort

Die Funktion ist standardmäßig aus. Solange sie aus oder unvollständig eingerichtet ist, bleibt der Versand unverändert. Die PHP-Erweiterung `imap` wird nicht gebraucht, `openssl` für TLS schon.

Administratoren schalten den Empfang auf der Seite **E-Mail-Empfang** (`/posteingang`) ein und aus. `[inbox] enabled` ist nur der Anfangswert; nach der ersten Benutzung gilt der Schalter, auch für `bin/posteingang.php`. Dieselbe Seite zeigt die Belegung des Postfachs: das Kontingent, wenn der Server eines meldet, und immer Anzahl und Größe der Mails in den drei Ordnern. Im Anmeldemodus `off` erscheint der Menüpunkt erst mit eingetragenem `imap_host`.

1. Ein eigenes Postfach für Antworten anlegen, zum Beispiel `qsl-antwort@example.org`, und IMAP-Zugang dafür erlauben. Unterstützt wird die Anmeldung mit Benutzername und Passwort, kein OAuth.
2. In `config.toml` den Abschnitt `[inbox]` ausfüllen (alle Schlüssel stehen in `config.example.toml`) und `enabled = true` setzen. Jeder Schlüssel geht auch als Umgebungsvariable `INBOX_<SCHLÜSSEL>`. Fehlende Zielordner legt qsl-mail selbst an. Verlangt der Server Ordner unterhalb von `INBOX`, wird daraus automatisch etwa `INBOX.QSL-Verarbeitet`, und ein `/` im Namen wird durch das Trennzeichen des Servers ersetzt. Vorhandene Ordner werden weiterverwendet. Lehnt der Server das Anlegen ab, nennt die Fehlermeldung den Ordner und die Antwort des Servers.
3. `plus_addressing = true` nur setzen, wenn der Mailserver `name+kennung@example.org` zustellt. Sonst gehen Antworten verloren.
4. Wenn der Mailempfang an ist, `php bin/posteingang.php` einmal von Hand starten und danach als geplante Aufgabe einrichten. Als denselben Benutzer ausführen, unter dem die Website läuft:

```bash
*/10 * * * * php /pfad/zu/qsl-mail/bin/posteingang.php
```

Ab dann trägt jede verschickte QSL-Mail eine zufällige `Message-ID` und `Reply-To`, auch bei TNX QSL. Ausgenommen ist die Dankesmail für QSL-Anfragen mit Upload. Einen Hinweis auf die Antwortmöglichkeit hängt qsl-mail nicht an; wer ihn möchte, schreibt ihn in die Vorlage.

Gelesen wird `folder` (Standard `INBOX`). Danach wandern Mails nach `processed_folder` (Standard `QSL-Verarbeitet`) oder `review_folder` (Standard `QSL-Pruefen`).

- **Zuordnung:** Plus-Adresse und `In-Reply-To`, dann `References`, dann ein zitierter Bestätigungslink. Über den Link werden auch Antworten auf ältere Mails erkannt, wenn sie in diesem Postfach ankommen. Die Absenderadresse spielt keine Rolle.
- **Übernahme:** Das Bild wird wie ein Upload gespeichert und das QSO in Wavelog bestätigt. Schlägt das fehl, versucht es jeder weitere Lauf erneut. Bei mehreren Bildern zählt das mit den meisten Pixeln. Ignoriert werden die eigene Karte (auch verkleinert oder neu komprimiert), Bilder unter 300 × 200 Pixeln, Signaturen, Visitenkarten und Termine. Automatische Antworten, Bounces und ein erneut geschicktes identisches Bild wandern ohne Änderung in `processed_folder`.
- **Prüfung:** Unklare oder fehlende Zuordnung, Mails ohne Karte, abgelehnte Formate, zu große Dateien und Mails mit einem anderen Bild zu einer schon vorhandenen Gegenkarte kommen in `review_folder`. Ist das Konto bekannt, gibt es einen Protokolleintrag „E-Mail zur Prüfung“.
- **Grenzen:** `max_message_mb` (Standard 25), `max_per_run` (Standard 50), Bilder bis 8 MB und 40 Megapixel. Mit `since = "JJJJ-MM-TT"` bleiben ältere Mails unberührt, was in einem schon benutzten Postfach sinnvoll ist.
- **Verschlüsselung:** Für entfernte Server ist TLS Pflicht. `imap_security = "ssl"` verschlüsselt ab dem Verbindungsaufbau (IMAPS, üblicher Port 993) und wird empfohlen. `"starttls"` beginnt unverschlüsselt und wechselt vor der Anmeldung auf TLS (üblicher Port 143); bietet der Server das nicht an, bricht qsl-mail ab. Steht `imap_port` in der Datei, muss der Wert dazu passen. Zertifikat und Servername werden immer geprüft, abschalten lässt sich das nicht. `imap_host` muss der Name aus dem Zertifikat sein.
- **Aufbewahrung:** `processed_retention_days` (Standard 90) löscht verarbeitete Mails nach dieser Zahl von Tagen endgültig. `review_retention_days` (Standard 0) gilt getrennt für den Prüfordner. `0` bedeutet nie, ein ungültiger Wert ebenfalls. Die Frist beginnt, wenn der Lauf die Mail im Zielordner erfasst. Unverarbeitete Mails im Eingangsordner werden nie gelöscht. Gelöscht wird nur bei eingeschaltetem Empfang und nur mit `UIDPLUS`; jede Löschrunde steht in `data/posteingang.log`.
- **Doppelte Antworten:** Eine bytegleiche Mail wird nur in denselben Ordner verschoben. Eine neue Mail mit demselben Bild wird ignoriert, eine mit einem anderen Bild kommt in den Prüfordner. Die vorhandene Karte bleibt in jedem Fall erhalten.
- **Betrieb:** Mails werden nie beantwortet. Der Server muss `MOVE` oder `UIDPLUS` können. Bereits verarbeitete Mails merkt sich die Datenbank. Die Sperre liegt in `data/posteingang.lock`, das Ergebnis ohne Zugangsdaten und Mailinhalte in `data/posteingang.log`. Wird ein Konto gelöscht, verschwinden seine Einträge aus der Datenbank; die Mails im Postfach bleiben.

## QSL-Anfragen über /request

Unter `/request` können andere Funkamateure ohne Anmeldung eine QSL-Karte anfordern. Die Seite gibt es in denselben 11 Sprachen wie die Bestätigungsseite.

1. Der Anfragende gibt beide Rufzeichen, Datum und Uhrzeit in UTC, Frequenz (MHz, kHz oder Band), Betriebsart, RST und seine E-Mail-Adresse ein. Alle Felder sind Pflicht.
2. Verglichen werden die Rufzeichen, die Zeit innerhalb der Toleranz, das Band und die Gruppe der Betriebsart (Sprechfunk, CW, digital). Fehlt Band oder Betriebsart im Log, entfällt dieser Vergleich. Der RST-Wert wird nicht verglichen, weil Richtung und Schreibweise oft abweichen.
3. Bei einem Treffer kann der Anfragende die Karte anfordern und optional ein eigenes Bild hochladen. Dafür gelten dieselben Regeln wie auf der Bestätigungsseite.

- **Automatischer Versand:** Die Voreinstellung der Station geht sofort an die angegebene Adresse. Ohne Voreinstellung gilt das zuletzt genutzte Design, sonst die Stationskarte. Eine hochgeladene Gegenkarte wird dem QSO zugeordnet und in Wavelog bestätigt. Die E-Mail-Adresse wird vor dem Versand nicht überprüft. Jedes Konto kann die Automatik unter **QSL-Anfragen** (`/anfragen`) abschalten.
- **Freigabe:** Ohne Automatik, nach einem fehlgeschlagenen Versand und wenn qsl-mail für das QSO schon eine Karte verschickt hat, wartet die Anfrage. Die Übersicht meldet offene Anfragen. Unter **QSL-Anfragen** stehen Logdaten, Eingaben und das hochgeladene Bild. **Freigeben und senden** verschickt das gewählte Design, **Ablehnen** verwirft die Anfrage samt Bild. Je QSO ist nur eine Anfrage möglich.
- **Systemeinstellungen:** Administratoren schalten auf derselben Seite die Funktion für alle ein oder aus und stellen die Zeittoleranz von 0 bis 120 Minuten ein (Standard 15).
- **Hinweis auf die Landingpage:** Unter dem Inhalt der Anmelde-, Bestätigungs- und Anfrageseite lädt ein Hinweis zum Besuch der Landingpage ein. Deutsche Seiten öffnen die eingestellte Adresse (Vorgabe `https://do4xy.de/qsl-mail-landingpage/`), alle anderen `en.html` daneben, sofern die Adresse auf ein Verzeichnis oder `index.html` zeigt. Administratoren schalten den Hinweis unter **QSL-Anfragen** für alle drei Seiten gemeinsam ab und ändern dort die Ziel-URL. Standard ist an.
- **Anfragen mit Upload:** Automatischer Versand und Freigabe setzen TNX QSL, entfernen PSE QSL und verwenden den Dankestext. Ohne eigenen Dankestext gilt die Vorgabe des Administrators. Er ersetzt auch eigene Vorlagen und enthält keinen Bestätigungslink. Bettet die übliche Vorlage die Karte mit `{{qsl_card}}` ein, übernimmt die Dankesmail das. Die Seite **E-Mail-Vorlagen** lässt den Text bearbeiten. Anfragen ohne Upload folgen dem Häkchen des QSOs und nutzen die passende PSE- oder TNX-Vorlage des Kontos oder die Admin-Vorgabe.
- **Nutzer finden:** Gesucht wird in den Stationsprofilen aktiver Nutzer mit diesem Rufzeichen. Passt nur das Rufzeichen des Kontos, werden alle seine Stationen durchsucht. Die Rufzeichen der Stationen merkt sich qsl-mail beim Öffnen der Übersicht und frischt sie bei Anfragen höchstens täglich auf.
- **Schutz:** Geprüft wird erst mit allen Feldern. Unbekannte Nutzer und fehlende QSOs ergeben dieselbe Meldung. Ein Treffer gilt 30 Minuten. Grenzen für Prüfungen: 10 pro Stunde und IP (IPv6 je /64), 10 pro Tag und Rufzeichenpaar, 60 pro Stunde und Station, 500 pro Stunde insgesamt. Absenden: 5 pro Tag und E-Mail-Adresse, 50 pro Tag und Konto. Die IP kommt aus `REMOTE_ADDR`; hinter einem Reverse Proxy muss der Webserver dort die echte Adresse eintragen.
- Beide Schalter sind anfangs eingeschaltet. Schalter und Toleranz liegen in `settings` (`requests_enabled`, `request_tolerance`, `request_auto`).

## Sicherung und Wiederherstellung

Administratoren finden die Seite **Sicherung** (`/sicherung`) im Menü. Im Anmeldemodus `off` gilt jeder als Administrator, die Seite ist dann ohne Anmeldung erreichbar.

**Sicherung herunterladen** erzeugt ein unkomprimiertes ZIP-Archiv mit den Daten aller Konten:

- `data/qslmail.db`, eine konsistente Kopie der Datenbank mit Versandverlauf, Protokoll, QSL-Anfragen, Vorlagen, Layouts, Benutzern und Einstellungen
- `data/cards/`, `data/uploads/`, `data/designs/` und `data/logos/`
- `shared-cards/` mit den aktiven Standardkarten aus dem gemeinsamen Kartenordner
- `manifest.json` mit Formatversion und SHA-256-Prüfsumme jeder Datei

Nicht enthalten sind `config.toml` samt Zugangsdaten, `data/secret.key`, die Log- und Sperrdateien der Hintergrundläufe, alte Migrationskopien sowie laufende Sitzungen. Zugangsdaten sind nur dabei, wenn sie schon in der Datenbank liegen (Passwort-Hashes, verschlüsselte Wavelog-Token). Gilt am Ziel ein anderer Schlüssel, müssen die Benutzer ihren Wavelog-Token neu eintragen. Das Archiv enthält E-Mail-Adressen und gültige Bestätigungslinks.

**Sicherung wiederherstellen** läuft in zwei Schritten. **Archiv prüfen** lädt das Archiv hoch, bei Bedarf in Teilen, sodass `upload_max_filesize` und `post_max_size` nicht erhöht werden müssen. Abgelehnt werden unvollständige, beschädigte und neu gepackte Archive, Archive mit neuerer Formatversion oder unbekannten Tabellen und Spalten sowie im Modus `local` Sicherungen ohne aktiven Administrator. Danach vergleicht die Seite den aktuellen Stand mit der Sicherung. Erst mit dem Häkchen und **Daten jetzt ersetzen** werden die Daten überschrieben.

- Das geprüfte Archiv liegt in `data/sicherung-tmp/` und gilt eine Stunde. Abgelaufene Reste löscht der nächste Aufruf der Seite. Im Datenverzeichnis sollte etwa das Doppelte der Archivgröße frei sein.
- Während ein Hintergrundlauf aktiv ist, wird nicht wiederhergestellt. Schlägt das Ersetzen fehl, bleiben die bisherigen Daten erhalten.
- Übernommen werden nur Datensätze, das Schema legt die installierte Version an. Danach sind alle Sitzungen beendet.
- Fehlende Standardkarten werden wieder ergänzt. Vorhandene Dateien im gemeinsamen Kartenordner bleiben unverändert.

## Hilfe

Auf jeder Betreiberseite, der Registrierung, der Vorschau und der Bestätigungsseite gibt es auf Deutsch und Englisch **Hilfe zu dieser Seite**. Auf Bestätigungsseiten in anderen Sprachen erscheint sie auf Englisch. Anmeldeseite und `/request` zeigen diese Hilfe nicht. Fragezeichen an einzelnen Feldern zeigen einen kurzen Hinweis. Das **Handbuch** steht im Menü unter `/handbuch`, auf Deutsch und Englisch. Eine ausführlichere deutsche Fassung liegt in [`docs/handbuch.md`](docs/handbuch.md).

## Tests

```bash
php tests/run.php
```

Die Tests mocken Wavelog, QRZ und SMTP, nutzen einen lokalen simulierten IMAP-Server und rufen keine echten externen Dienste auf.

## Lizenz

QSL-Mail steht unter der GNU General Public License Version 3 (GPL-3.0). Der vollständige Lizenztext liegt in [`LICENSE`](LICENSE).

Mitgelieferte Flaggen und Schriften behalten ihre eigenen Lizenzen. Die Flaggen stehen unter der MIT-Lizenz, siehe `public/static/flags/LICENSE.txt`. Die Schriften stehen unter den Lizenzen in `assets/fonts/`.
