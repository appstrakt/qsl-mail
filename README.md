# QSL-Mail

Begleit-App in PHP, die offene Papierkarten aus Wavelog als gestaltete QSL per E-Mail verschickt. Der Empfänger kann den Empfang bestätigen und die eigene Karte hochladen.

Wavelog wird nur über **API v2** angesprochen. Stationen, Logbücher und die Wavelog-Konfiguration werden nicht geschrieben. Nach erfolgreichem Versand setzt die App `qsl_sent=Y`, `qsl_sent_via=E` und `qslsdate` auf das heutige Datum. Nach der Bestätigung setzt sie `qsl_rcvd=Y`, `qsl_rcvd_via=E` und `qslrdate`. Hochgeladene Gegenkarten bleiben in dieser App, weil Wavelog dafür keine API hat.

Es wird **Wavelog 3.2.6 oder neuer** benötigt. Die App braucht PHP 8.1 oder neuer mit den Erweiterungen `curl`, `gd`, `pdo_sqlite`, `mbstring` und `fileinfo`.

## Einrichtung

```bash
cp config.example.toml config.toml
```

`config.toml` lokal ausfüllen. Die Datei gehört nicht ins Repository. Alternativ dieselben Werte als Umgebungsvariablen setzen:

| Zweck | TOML | Umgebung |
| --- | --- | --- |
| Wavelog-Basis-URL | `wavelog_url` | `WAVELOG_URL` |
| API-v2-Token | `wavelog_token` | `WAVELOG_TOKEN` |
| Öffentliche HTTPS-Adresse für Bestätigungslinks | `public_base_url` | `PUBLIC_BASE_URL` |
| QRZ-Benutzer und Passwort | `[qrz]` | `QRZ_USERNAME`, `QRZ_PASSWORD` |
| HamQTH-Benutzer und Passwort | `[hamqth]` | `HAMQTH_USERNAME`, `HAMQTH_PASSWORD` |
| SMTP | `[smtp]` | `SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_FROM` |
| Anmeldung (`off`, `local`, `wavelog`) | `[auth]` `mode` | `QSLMAIL_AUTH_MODE` |

QRZ- und HamQTH-Zugänge sowie SMTP liegen in der Konfiguration **dieser App**. Sie werden nicht aus Wavelog gelesen.

`public_base_url` ist die öffentliche HTTPS-Adresse, unter der die App wirklich erreichbar ist, inklusive Unterordner und ohne abschließenden Schrägstrich. Liegt die App neben Wavelog unter `https://do4xy.de/qsl-mail/public/`, ist das `https://do4xy.de/qsl-mail/public`. Bestätigungslinks in den E-Mails verwenden genau diese Adresse.

## Installation neben Wavelog

Die App läuft auf Apache2 unter Plesk und kann parallel zu Wavelog liegen. Der Document-Root muss nicht auf `public/` zeigen. Die App erkennt selbst, ob sie über das Repo-Root, über `public/` oder über einen Unterordner wie `/qsl-mail/public` aufgerufen wird.

1. Das Repository in einen Ordner neben oder unterhalb der Wavelog-Installation legen, zum Beispiel `qsl-mail/`.
2. `config.toml` im Repo-Root anlegen und `data/` für den PHP-Benutzer von Plesk beschreibbar machen.
3. Die Domain per HTTPS ausliefern.
4. `public_base_url` auf die öffentliche Adresse setzen, die zur gewählten Startseite gehört.
5. Apache muss `.htaccess` auswerten (`AllowOverride`). Die Regeln sperren `config.toml`, `bin/`, `src/`, `data/`, `templates/`, `tests/` und `assets/`, auch wenn das Document-Root oberhalb von `public/` liegt. Vorhandene Dateien in `public/` werden direkt ausgeliefert, alle anderen App-Pfade gehen an `index.php`.

Startseite, jeweils mit und ohne `index.php`:

| Ablage | Startseite |
| --- | --- |
| Document-Root ist `public/` | `https://…/` oder `https://…/index.php` |
| Document-Root ist das Repo | `https://…/` oder `https://…/index.php`, außerdem `https://…/public/` |
| App liegt unter `/qsl-mail` | `https://…/qsl-mail/` oder `https://…/qsl-mail/index.php`, außerdem `https://…/qsl-mail/public/` und `https://…/qsl-mail/public/index.php` |

Danach Station wählen, offene QSOs prüfen und Karten senden. Das Kartendesign gilt pro Wavelog-Stationsprofil und kann in der Oberfläche ersetzt werden. Die erste Vorlage ist die DO4XY-Karte.

`config.toml` bleibt im Repository-Root und wird nicht nach `public/` kopiert.

## Anmeldung

Ohne Einstellung (`[auth] mode = "off"`) sind die Betreiberseiten wie bisher ohne Anmeldung erreichbar. Mit `mode = "local"` oder `mode = "wavelog"` sind alle Seiten geschützt, außer den Seiten für QSL-Empfänger: Bestätigungsseite mit Token, Kartenbild, hochgeladene Karte, Logo und Stylesheet. Die Vorschau der Bestätigungsseite gehört zum Betreiberbereich.

Für beide Modi gilt:

- Eine Sitzung gilt 12 Stunden. Nach 5 Fehlversuchen für einen Namen (oder 50 insgesamt) innerhalb von 15 Minuten wird die Anmeldung vorübergehend gesperrt.
- Das Anmeldeprotokoll unter **Benutzer** speichert Ereignis, Name, Grund und Zeit, keine IP-Adressen, Passwörter oder Token.
- Das Sitzungs-Cookie ist `Secure`. Lokal mit dem PHP-Built-in-Server funktioniert die Anmeldung daher nur über `http://localhost`.
- Beim Umschalten des Modus gelten bestehende Sitzungen des anderen Modus nicht mehr.

### Eigene Benutzer (`mode = "local"`)

Vor dem Einschalten den ersten Administrator per SSH auf dem Server anlegen. Das Passwort wird verdeckt abgefragt:

```bash
cd /pfad/zu/qsl-mail
php bin/benutzer.php admin-anlegen <name>
```

Den Befehl als derselbe Systembenutzer ausführen, unter dem PHP für die Domain läuft (unter Plesk der Systembenutzer des Abonnements), damit `data/qslmail.db` für die Website schreibbar bleibt. Danach in `config.toml` unter `[auth]` `mode = "local"` setzen.

- Weitere Benutzer legt ein Administrator unter **Benutzer** an. Rollen: **Administrator** (alles, inklusive Benutzerverwaltung) und **Betreiber** (alle Seiten außer Benutzerverwaltung).
- Neue Benutzer und zurückgesetzte Passwörter müssen beim nächsten Anmelden ein eigenes Passwort festlegen. Es gibt keinen E-Mail-Versand für Passwörter.
- Eigenes Passwort ändern: **Konto** im Menü. Passwörter haben mindestens 12 Zeichen.
- Ausgesperrt: `php bin/benutzer.php passwort-setzen <name>` setzt ein neues Passwort und beendet alle Sitzungen dieses Benutzers. `php bin/benutzer.php liste` zeigt alle Benutzer.

### Wavelog-Konten (`mode = "wavelog"`)

Jeder Benutzer der Wavelog-Instanz aus `wavelog_url` kann sich anmelden, mit dem **Rufzeichen seines Wavelog-Kontos** und einem **persönlichen API-v2-Token** (`wl2_…`). Es braucht weder MySQL-Zugang noch ein weiteres Secret; nur in `config.toml` unter `[auth]` `mode = "wavelog"` setzen.

- Den Token legt jeder Benutzer in Wavelog selbst an. Für die Anmeldung reicht ein Token mit einem einzigen Lese-Recht (zum Beispiel `station:read`); qsl-mail prüft ihn nur über `GET /api/v2/token`.
- qsl-mail schickt den Token bei der Anmeldung einmal an Wavelog und verwirft ihn danach. Er wird nicht gespeichert, nicht protokolliert und nicht in die Sitzung geschrieben.
- Wavelog liefert zum Token nur das Rufzeichen und die Benutzer-ID des Kontos, nicht den Benutzernamen. Angemeldet wird deshalb mit dem Rufzeichen; es muss zum Token passen (Groß- und Kleinschreibung egal).
- Rollen: Wavelog gibt über die API nicht preis, wer Wavelog-Administrator ist. **Administrator** in qsl-mail ist deshalb das Wavelog-Konto, dem der in qsl-mail eingetragene `wavelog_token` gehört; alle anderen sind **Betreiber**.
- Club-Token: Wie in der Wavelog-API meldet ein Club-Token die Clubstation an (Rufzeichen der Clubstation), nicht das Mitglied. Ist die Mitgliedschaft in Wavelog beendet, lehnt Wavelog den Token ab und niemand wird eingelassen.
- Ist Wavelog nicht erreichbar, lehnt qsl-mail jede Anmeldung mit derselben Meldung ab wie bei falschen Angaben. Laufende Sitzungen bleiben bis zum Ablauf gültig; ein in Wavelog widerrufener Token beendet eine laufende Sitzung nicht.
- **Benutzer** zeigt in diesem Modus nur, wer sich angemeldet hat. Anlegen, Rollen und Passwort-Reset gibt es hier nicht; Konten werden in Wavelog verwaltet. Lokale Benutzer aus `mode = "local"` bleiben in der Datenbank, gelten aber nicht.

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

`lookup:read` und `confirmation:read` gehören zum vorgesehenen Token. Die Empfängeradresse holt die App zuerst aus dem QSO-Feld `email`, sonst bei QRZ und danach bei HamQTH.

## Tests

```bash
php tests/run.php
```

Die Tests mocken Wavelog, QRZ und SMTP und rufen keine echten externen Dienste auf.
