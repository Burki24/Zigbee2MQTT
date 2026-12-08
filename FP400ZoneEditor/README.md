# Zigbee2MQTT FP400-Zoneneditor

[English](README.en.md)

Der Editor bearbeitet die bis zu acht Gerätezonen des Aqara FP400 grafisch auf einem Raster mit 16 × 20 Zellen à 50 cm. Er benötigt Symcon 9.1 und eine Zigbee2MQTT-Version mit nativen FP400-Zonen, beispielsweise 2.14.4.

## Einrichten

1. Lege eine Instanz **Zigbee2MQTT FP400-Zoneneditor** an und wähle deine vorhandene Zigbee2MQTT-Geräteinstanz für den FP400.
2. Wähle bei Bedarf einen Grundriss aus den Symcon-Medien aus. Unterstützt werden PNG und JPEG bis 4 MiB und 4096 Pixel je Seite.
3. Öffne die Instanz in der **Kachelvisualisierung** und wechsle ins Vollbild. Wähle **Zonen einlesen**, um die vom Sensor gemeldeten Zonen zu laden.

## Sensor positionieren

Wähle in der Kachel **Sensor positionieren** und wähle Wand- oder Deckenmontage. Die vom Gerät gemeldete Montageart, Wandposition und Montagehöhe erscheinen, sobald Zigbee2MQTT sie geliefert hat. Die Auswahl im Editor gilt für die Raumansicht. Änderungen an der Gerätekonfiguration nimmst du in der FP400-Geräteinstanz vor.

- **Mit Grundriss** legst du den Maßstab über zwei Punkte mit bekanntem Abstand fest. Bei einer vorhandenen Kalibrierung kannst du den Standort ändern und den Maßstab beibehalten.
- **Ohne Grundriss** zeichnest du auf einer maßstäblichen Raumskizze. Gib dafür die Breite und Tiefe des Raums in Metern ein.
- **Bei Wandmontage** markierst du den Sensor an der Wand und einen Punkt in Blickrichtung. **Bei Deckenmontage** markierst du den Punkt direkt unter dem Sensor und danach die Ausrichtung des Gehäuses in der Draufsicht.

Wenn du **Sensor positionieren** erneut öffnest, kannst du **FP400** und **Ausrichtung** einzeln ziehen. Alternativ wählst du unter **Punkt verschieben** eine Markierung und klickst ihre neue Position an. Die **Winkelhilfe** richtet die Blickrichtung in 45°- oder 90°-Schritten an den Bildachsen aus.

Mit **Sensorposition speichern** hinterlegst du Position und Ausrichtung in Symcon. In der **Raumansicht** liegen die Gerätezonen auf dem Grundriss oder der Raumskizze. Mit **Sensorraster** kannst du das vollständige native Raster anzeigen. Es zeigt die für Gerätezonen adressierbaren Zellen und dient nicht als Reichweitenmessung. Vorhandene Kalibrierungen werden weiterverwendet.

Beim Ändern der Raummaße skaliert das Raster in der Vorschau sofort. Die Zellen bleiben 50 cm groß. Die Raumansicht begrenzt Anzeige und Bearbeitung auf die Raumskizze beziehungsweise den Bildausschnitt des Grundrisses. Bereits gespeicherte Zonen kannst du im vollständigen Sensorraster prüfen.

## Zone bearbeiten

Wähle eine vorhandene Zone oder eine freie Nummer. Ziehe ein Rechteck oder markiere einzelne Zellen. Beginnt das Ziehen auf einer markierten Zelle, entfernt das Werkzeug Zellen. Mit den Pfeiltasten und der Eingabetaste kannst du Zellen einzeln umschalten.

Ein optionaler Zonenname wird nur in der Editor-Instanz gespeichert. **Auf Sensor übertragen** schreibt die Maske und den Aktivierungszustand. Beim Löschen fragt der Editor nach einer Bestätigung. Solange Zigbee2MQTT keinen passenden Zonenstand gemeldet hat, bleibt der Vorgang unbestätigt. Lies vor einem weiteren Schreibversuch die Zonen erneut ein.

Bei Ember-Koordinatoren kann die Zonenliste mit zwei oder mehr Zonen abgeschnitten werden. In diesem Fall kann der Editor den Gerätestand unter Umständen weder vollständig einlesen noch einen Schreibvorgang bestätigen. [Zigbee2MQTT-Konverter](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13890)
