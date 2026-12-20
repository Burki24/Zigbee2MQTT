# Arbeitsplan nach Arbeitspaket 9

**Entwurf vom 20.12.2026 · Modul 7.0 Build 2755 · `Symcon-9.1_MQTT5`**

Die [Abschlussnachweise](VERIFICATION.md) decken die Empfänger- und Transaktionsprüfung aus Arbeitspaket 8 sowie die Gerätemigrationen und die Zemismart-Kacheln aus Arbeitspaket 9 ab. Der Schreibtest für Datenpunkt 13 bleibt zurückgestellt. Er ist keine Voraussetzung für die folgenden Arbeiten.

## Grundlage

Der Änderungsbericht vom 19. Dezember prüfte Build 2711, der Lauf vom 20. Dezember bis 07:57 Uhr MEZ Build 2746. Beim erneuten Abgleich blieb [Zigbee2MQTT dev](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/package.json) bei Herdsman 11.4.2 und Convertern 26.144.0. [2.14.4](https://github.com/Koenkk/zigbee2mqtt/releases/tag/2.14.4) ist die stabile Referenz. Die Vorschläge für [2.15.0](https://github.com/Koenkk/zigbee2mqtt/pull/33886) und [Converter 26.145.0](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14203) sind noch offen.

## 10 · Gruppen, Szenen und gespeicherte Zustände · hohe Priorität

In `dev` berücksichtigen [überlappende Gruppen](https://github.com/Koenkk/zigbee2mqtt/pull/33989) und [Szenenabrufe](https://github.com/Koenkk/zigbee2mqtt/pull/34051) die Fähigkeiten ihrer Mitglieder genauer. Der [Converter](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14196) filtert beim Speichern nach den Clustern des Endpunkts.

**Lokaler Befund.** In einer isolierten PHP-Probe behielt [MergeLastPayload](../libs/ModulHelper/PayloadProcessingHelper.php) bei einer reinen Helligkeitsmeldung `color`, `color_temp` und `color_mode`. Auch mit einem auf Helligkeit reduzierten Expose-Beispiel führte die [Variablenwartung](../libs/Maintenance/StaleVariableCleanupHelper.php) alle drei als durch die Payload belegt. Bei Teilmeldungen ist das erwünscht. Ob nach einem realen Mitgliederwechsel veraltete Werte wirksam bleiben, muss der vollständige Ablauf zeigen.

| Schritt | Aufgabe und erwartetes Ergebnis |
|---|---|
| 10.1 | Datenfluss von der [Extension](../libs/IPSymconExtension2.js) über [Group](../Group/module.php) bis zur Wartung aufnehmen. Für gemischte und überlappende Gruppen klären, wann Mitglieder, Endpunkte und Fähigkeiten vollständig und aktuell bekannt sind. |
| 10.2 | Kompatibilitätskonzept vorlegen. Teilmeldung, unvollständiger Bestand und bestätigter Wegfall der letzten passenden Fähigkeit getrennt behandeln. Variablen-IDs, Archive, eigene Aktionen sowie die Unterscheidung zwischen Aktualisierung und Änderung schützen. |
| 10.3 | Dauerhafte Tests mit RGB-, Farbtemperatur- und Dimmleuchten ergänzen. Letztes passendes Mitglied entfernen und wieder hinzufügen, Endpunkte wechseln, fehlende Mitglieder, verspätete Meldungen, Retain, Neustart und Wiederverbindung simulieren. |
| 10.4 | Nur nachgewiesene Fehler korrigieren. Erhaltene Teilwerte dürfen weder durch bloßes Fehlen gelöscht noch bei bestätigtem Wegfall ungeprüft als aktuelle Fähigkeit gewertet werden. Keine automatische Löschung, Ersatzwerte oder Schaltbefehle. |
| 10.5 | Speichern und wiederholten Abruf von Szenen mit direkten Gruppenbefehlen abwechseln. Keine Farbübernahme beim reinen Dimmer, keine ungewollte Änderung der gespeicherten Szene. Offene Folgearbeiten zu [unbekannten Mitgliedern](https://github.com/Koenkk/zigbee2mqtt/pull/34064), [Gruppencache](https://github.com/Koenkk/zigbee2mqtt/pull/34070) und [Szenenkopien](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14202) getrennt prüfen. |
| 10.6 | Gruppenoption `transition` im Formular und bei [SetGroupOptions](../Bridge/Helper/BridgeGroupSceneCommandHelper.php) prüfen. Die lokale Parserprobe akzeptierte `-1` und machte aus `1e-1` den Wert `0`. Der [offene Schemavorschlag](https://github.com/Koenkk/zigbee2mqtt/pull/34073) sieht mindestens null Sekunden vor. Null, Dezimalwerte, ungültige Eingaben und Vorrang eines expliziten Befehls testen. |
| 10.7 | Regression gegen stabile und Entwicklungsversion, Dokumentationsabgleich und zunächst lesende Praxisprüfung planen. Für aktive Szenen- oder Gruppenversuche zuvor Auswirkungen und Wiederherstellung klären. |

## 11 · Weitere Geräte und Ereignisse · mittlere Priorität

1. [Heiman S1-TL](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14177) und [Heatzy Micro Duo](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14108) auf Alarmzustände, Rücksetzung, Messwerte und Schreibrechte prüfen. Bei [IMOU](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14219) den Entwurf bei Übernahme mit den vorhandenen Migrationstests vergleichen.
2. [Third Reality](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14195) mit sechs zusätzlichen GET-Eigenschaften prüfen. Bei [Oz Smart Things](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14109) Kanalzuordnung und bei [Aqara](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14135) und [Lutron](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14151) wiederholte identische Tastendrücke und Drehereignisse absichern.
3. [Moes ZM9LT1](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13916) nach Einbindung des Converters auf Countdown und Schaltverhalten prüfen. Die offenen Legrand-Vorschläge [067646](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14208) und [067776A](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14168) auf Auswirkungen für Bewegungsereignisse beobachten.
4. Seit dem Bericht sind zwei weitere offene Vorschläge relevant. Bei [AVATTO TS0601_thermostat_14](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14223) vor Übernahme die neue Ventilaktion `state` und entfallende Aktionen `boost_heating` und `scale_protection` gegen bestehende Automationen prüfen. Bei [Tuya TO-Q-SA1](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14221) die Aktualität von Spannung, Strom und Leistung unabhängig vom Energiezähler bewerten. Aus den beiden Vorschlägen folgt derzeit keine Freigabe neuer Schreibaktionen.

## 12 · Wiederverbindung und Versionswechsel · gezielte Regression

Die [geänderte Verzögerung nach Wiederverbindung](https://github.com/Koenkk/zigbee2mqtt/pull/34060) mit Watchdog, Verfügbarkeit, verspäteten Antworten und RAW-Netzwerkkarte abgleichen. Vor einem Versionswechsel die vorhandenen Tests aus Arbeitspaket 8 gegen den tatsächlich veröffentlichten Stand wiederholen. Keine doppelte Befehlsausführung, keine Bestätigung aus alten MQTT-Meldungen und keine unbegründete Wiederholung eines Scans.
