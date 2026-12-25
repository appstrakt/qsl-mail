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
| Öffentliche Basis-URL für Bestätigungslinks | `public_base_url` | `PUBLIC_BASE_URL` |
| QRZ-Benutzer und Passwort | `[qrz]` | `QRZ_USERNAME`, `QRZ_PASSWORD` |
| HamQTH-Benutzer und Passwort | `[hamqth]` | `HAMQTH_USERNAME`, `HAMQTH_PASSWORD` |
| SMTP | `[smtp]` | `SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_FROM` |

QRZ- und HamQTH-Zugänge sowie SMTP liegen in der Konfiguration **dieser App**. Sie werden nicht aus Wavelog gelesen.

Start:

```bash
php -S 127.0.0.1:8080 -t public public/router.php
```

Danach `http://127.0.0.1:8080` öffnen. Station wählen, offene QSOs prüfen und Karten senden. Das Kartendesign gilt pro Wavelog-Stationsprofil und kann in der Oberfläche ersetzt werden. Die erste Vorlage ist die DO4XY-Karte.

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
