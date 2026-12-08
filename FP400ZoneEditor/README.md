# Zigbee2MQTT FP400-Zoneneditor

[English](README.en.md)

Der Editor bearbeitet die bis zu acht Gerätezonen des Aqara FP400 grafisch auf einem Raster mit 16 × 20 Zellen à 50 cm. Er benötigt Symcon 9.1 und eine Zigbee2MQTT-Version mit nativen FP400-Zonen, beispielsweise 2.14.4.

## Einrichten

1. Lege eine Instanz **Zigbee2MQTT FP400-Zoneneditor** an und wähle deine vorhandene Zigbee2MQTT-Geräteinstanz für den FP400.
2. Wähle bei Bedarf einen Grundriss aus den Symcon-Medien aus. Unterstützt werden PNG und JPEG bis 4 MiB und 4096 Pixel je Seite.
3. Öffne die Instanz in der **Kachelvisualisierung** und wechsle ins Vollbild. Wähle **Zonen einlesen**, um die vom Sensor gemeldeten Zonen zu laden.

## Grundriss kalibrieren

Wähle **Grundriss kalibrieren**. Markiere auf dem Bild zwei Punkte mit bekanntem Abstand, dann den Standort des Sensors und einen Punkt gerade vor dem Sensor. Gib den Abstand zwischen den ersten beiden Punkten in Metern ein und speichere die Kalibrierung. Symcon speichert die Ausrichtung für die Kombination aus Gerät und Medienobjekt. Kalibriere den Grundriss nach einer Änderung des Bilds oder der Sensorposition erneut.

## Zone bearbeiten

Wähle eine vorhandene Zone oder eine freie Nummer. Ziehe ein Rechteck oder markiere einzelne Zellen. Beginnt das Ziehen auf einer markierten Zelle, entfernt das Werkzeug Zellen. Mit den Pfeiltasten und der Eingabetaste kannst du Zellen einzeln umschalten.

Ein optionaler Zonenname wird nur in der Editor-Instanz gespeichert. **Auf Sensor übertragen** schreibt die Maske und den Aktivierungszustand. Beim Löschen fragt der Editor nach einer Bestätigung. Solange Zigbee2MQTT keinen passenden Zonenstand gemeldet hat, bleibt der Vorgang unbestätigt. Lies vor einem weiteren Schreibversuch die Zonen erneut ein.

Bei Ember-Koordinatoren kann die Zonenliste mit zwei oder mehr Zonen abgeschnitten werden. In diesem Fall kann der Editor den Gerätestand unter Umständen weder vollständig einlesen noch einen Schreibvorgang bestätigen. [Zigbee2MQTT-Konverter](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13890)
