# Standardkarten

In diesen Ordner gehören die Standardkarten, die qsl-mail allen Benutzern anbietet. Dazu zählen mitgelieferte Karten und die Karten, die ein Administrator bereitstellt. Eine passende Bilddatei hier abzulegen reicht; ein Datenbankeintrag von Hand ist nicht nötig.

Erlaubt sind PNG, JPEG und WebP im Seitenverhältnis von DIN A6, quer oder hoch. Die Orientierung folgt dem Bild. Andere Dateien und diese Beschreibung liest die App nicht als Karte.

Nur ein Administrator legt hier Karten ab, benennt sie um oder entfernt sie. Normale Benutzer wählen die Karte und speichern nur ihr eigenes Layout. Eingedruckte Feldrahmen erzeugen kein automatisches Layout. `kartenlayouts.json` enthält das Vorgabelayout der genannten Dateien für alle fünf mitgelieferten Karten. Solange weder ein Benutzer noch ein Administrator ein eigenes Layout gespeichert hat, gilt dieses Vorgabelayout. Ohne Vorgabe und ohne gespeichertes Layout bleibt die bisherige Beschriftung. Die JSON-Datei selbst ist keine Karte. Ein Eintrag `"logo": "logos/<Datei>.png"` liefert das Logo zum Vorgabelayout mit. Die Ausgabe von `php bin/kartenlayouts.php export` lässt sich samt `logos/` direkt hierher kopieren.

Kann der Server diesen Ordner nicht beschreiben, bleiben neue Uploads unter `data/designs/blanko/`. Die Dateien in diesem Ordner liest die App trotzdem.
