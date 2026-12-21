# Arbeitsplan nach Arbeitspaket 13

**Stand 21.12.2026 · Modul 7.0 Build 2761 · `Symcon-9.1_MQTT5`**

Arbeitspaket 13 ist mit der [Praxisprüfung der RAW-Exporte](VERIFICATION.md#raw-export) abgeschlossen. Der separate Schreibtest für den Zemismart-Datenpunkt 13 aus Arbeitspaket 9 bleibt zurückgestellt.

## Nächste Arbeitspakete

**Zuerst die Spannungsumrechnung in Arbeitspaket 14 prüfen.** Selbst bei eindeutiger Einheit kann Build 2761 eine um den Faktor 1.000 falsche Spannung speichern. Zwei weitere lokale Befunde betreffen die zulässigen Skriptbefehle in Arbeitspaket 15. Die Pakete 16 und 17 bereiten mögliche Upstream-Änderungen vor. Paket 18 wird beim nächsten Versionswechsel fällig.

### Berichtslage am 21.12.2026

Ausgewertet wurden die Tagesberichte vom 19. und 20. Dezember bis **20.12., 07:57 Uhr MEZ**. Sie bezogen sich auf Build 2711 und 2746. Der ergänzende Direktabgleich der drei Kernprojekte am 21.12. bis 07:47 Uhr MEZ bezieht sich auf Build 2761 (`f9a2388`). Die damaligen Befunde zu MQTT-Namen, alten Gruppenfarben und negativen Überblendzeiten sind durch die Pakete 8 und 10 abgedeckt.

| Referenz | Befund |
|---|---|
| [Zigbee2MQTT 2.14.4](https://github.com/Koenkk/zigbee2mqtt/blob/2.14.4/package.json) | Stabile Version mit Herdsman 11.3.0 und Convertern 26.139.0. |
| [Zigbee2MQTT dev](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/package.json) | Unverändert bei `62eabeff` mit [Herdsman 11.4.2](https://github.com/Koenkk/zigbee-herdsman/releases/tag/v11.4.2) und [Convertern 26.144.0](https://github.com/Koenkk/zigbee-herdsman-converters/releases/tag/v26.144.0). |
| [Zigbee2MQTT 2.15.0](https://github.com/Koenkk/zigbee2mqtt/pull/33886) und [Converter 26.145.0](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14203) | Beide Release-PRs offen. Die folgenden Vorschläge sind keine Zusage für diese Versionen. |

### 14 · Spannungswerte und Einheiten · hohe Priorität

[Heiman, eWeLink und Tuya](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14215) sollen Batteriespannungen ergänzen. Das [Standard-Expose](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/lib/exposes.ts) verwendet dafür `voltage` in mV. [Shelly WS90](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14214) sieht dagegen `battery_voltage` in V vor. Die [Wertverarbeitung](../libs/ModulHelper/VariableValueProcessingHelper.php) teilt bei `voltage` bisher jeden Wert über 400 durch 1.000.

Lokale Probe mit synthetischen Exposes, dem [Testgerät](../tests/DeviceCompatibilityTest.php) und MQTT-Empfang bis zum gespeicherten Symcon-Wert. Die Grenzwerte belegen das Verhalten des Moduls. Ob ein bestimmtes Gerät sie tatsächlich sendet, ist offen.

| Eigenschaft | Empfang | Gespeichert mit Anzeige in V | Erwartet in V |
|---|---:|---:|---:|
| `voltage` | 3.000 mV | 3 | 3 |
| `voltage` | 400 mV | 400 | 0,4 |
| `voltage` | 401 mV | 0,401 | 0,401 |
| `voltage` | 400 V | 400 | 400 |
| `voltage` | 415 V | 0,415 | 415 |
| `battery_voltage` | 3,1 V | 3,1 | 3,1 |

| Schritt | Aufgabe und Abnahmekriterium |
|---|---|
| 14.1 | Datenfluss von der Definition über direkten und regulären Schreibweg bis zu Darstellung, Kachel und Archiv erfassen. Endpunkte, weitere Spannungsfelder und selbst angepasste Darstellungen einbeziehen. |
| 14.2 | Kompatibilitätsregeln festlegen. Eindeutige Einheit der passenden Eigenschaft hat Vorrang. Bei fehlender oder widersprüchlicher Einheit die Kompatibilität der bisherigen Umrechnung mit Bestandsgeräten prüfen. Keine pauschale Umdeutung alter Werte, keine Änderung der Variablen-ID oder Archivhistorie. |
| 14.3 | Dauerhafte Tests für die Tabelle, null Volt, fehlende Einheit, Teilmeldungen, unveränderte Wiederholungen, Retain, Neustart und Wechsel der Definition ergänzen. Vor einer Korrektur beide Fehlerrichtungen reproduzieren. |
| 14.4 | Nur belegte Umrechnungsfehler beheben. Jeder empfangene Wert wird höchstens einmal skaliert. Bei einer reinen Aktualisierung der Definition entstehen weder Messereignisse noch MQTT-Befehle. |
| 14.5 | Bestehende Geräte- und Kacheltests, Gesamtlauf und deutsch-englische Dokumentation prüfen. In der Praxis zunächst nur vorhandene Werte mit der zugehörigen Einheit vergleichen. |

### 15 · Skriptbefehle und geänderte Exposes · hohe Priorität

Zwei isolierte Versuche mit dem [MQTT-Testclient](../tests/DeviceCompatibilityTest.php) zeigen einen Unterschied zwischen Variablendarstellung und [Skriptbefehlen](../libs/ModulHelper/DeviceCommandHelper.php). Aufgezeichnet wurde jeweils die Veröffentlichung. Eine Ausführung am Gerät ist damit nicht belegt.

- **15.1** Bei [Tongou](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14216) wurde die Variante `TS011F_with_threshold` mit `_TZ3000_cayepv1a` nachgebildet. Für `backlight_mode` mit `STATE_GET` fehlte die Standardaktion wie erwartet. `WriteValueBoolean` sendete trotzdem `ON`. GET erhalten und das separat steuerbare `indicator_mode` sowie andere Varianten als Gegenproben verwenden.
- **15.2** Bei [Philips SML002](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14228) blieb die ID beim Wechsel von drei auf fünf Empfindlichkeitsstufen und zurück erhalten. Nach dem Rückwechsel verschwand `max` aus der Auswahl. `WriteValueString` sendete weiterhin `max`. Prüfen, wann das Gerät diesen Wert unterstützt und welche Skripte bewusst über die angezeigte Auswahl hinausgehen.
- **15.3** Vor einer Sperre die [bestehenden Kompatibilitätsregeln](../libs/DeviceCompatibility.php) für Standardaktionen, eigene Aktionen, Skripte, gemischte Aufträge und freie Topics vergleichen. Modell, Hersteller, Endpunkt und Aktualität der Definition berücksichtigen. Keine globale Sperre für unbekannte Converter. Zulässige Befehle genau einmal senden und nachweislich unzulässige Befehle bereits vor einer Transaktionsprobe abweisen.
- **15.4** Weitere Gegenproben mit [Atlantic](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14224) für `quiet_fan` einschließlich GET und Rückmeldung, [SONOFF MINI-ZBDIM](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14210) für die Verzögerung null und [Moes GM25TEQ](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14220) für `fault` und `calibration`. Keine Kalibrierung aus Statusmeldungen oder bei einer Aktualisierung auslösen.
- **15.5** Nach der fachlichen Entscheidung gezielt korrigieren, Rückwechsel und Neustart dauerhaft testen und die Grenzen der öffentlichen Befehle in beiden Sprachen nachführen.

### 16 · Ereignisse und Automationen · vor Converter-Übernahme

[EnOcean Green Power](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14226) soll verspätete Kopien desselben Funktelegramms länger erkennen. Der [IKEA-Vorschlag](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14222) ergänzt auch `action=motion` neben `occupancy` für E1525/E1745. Bei fehlenden oder unplausiblen Bewegungsmeldungen [Aqara E1](https://github.com/Koenkk/zigbee2mqtt/issues/34077) und [FP300](https://github.com/Koenkk/zigbee2mqtt/issues/34055) als getrennte Fehlerberichte beobachten.

Die [Ereignistests](../tests/ConverterCompatibilityCases.php) um zwei echte identische Betätigungen, eine upstream verworfene Kopie, gleichzeitige Aktion und Belegung sowie eine reine Zustandsmeldung erweitern. Empfang, Reihenfolge, „Aktualisiert“ und „Geändert“ getrennt nachweisen. Keine zeitbasierte Unterdrückung gleicher MQTT-Werte in Symcon und keine erfundene Freimeldung.

### 17 · Erneutes Geräteinterview und Endpunkte · vor Herdsman-Übernahme

[Herdsman #2007](https://github.com/Koenkk/zigbee-herdsman/pull/2007) würde bei `ignoreCache` Endpunkte neu aufbauen und Metadaten leeren. Zuerst klären, welche manuellen und OTA-Abläufe diesen Pfad nutzen. Erfolgreiches, abgebrochenes und verspätetes Interview mit unveränderten, fehlenden und neu zugeordneten Endpunkten nachstellen. [Geräteabruf](../Device/module.php), [Gruppeninformationen](../Group/module.php), Bindings und [Variablenwartung](../libs/Maintenance/StaleVariableCleanupHelper.php) gemeinsam prüfen.

Ein Zwischenstand darf keine Löschung oder automatische Neuzuordnung bewirken. Ein bestätigter Zielwechsel darf keinen Befehl an den früheren Empfänger leiten. [Reporting ohne Herstellercode](https://github.com/Koenkk/zigbee-herdsman/pull/1976) auf doppelte Einträge prüfen. Keine produktiven Interviews, OTA-Updates oder Änderungen an Bindings für diese Vorbereitung.

### 18 · Abnahme beim Versionswechsel · ereignisabhängig

1. Bei Veröffentlichung die Tags, tatsächlich eingebundenen Abhängigkeiten und endgültigen Änderungen prüfen. Den bereits übernommenen [Moes ZM9LT1](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13916) erst nach Einbindung in Zigbee2MQTT als verfügbar bewerten. Offene Punkte aus 10 und 11 zu Gruppen, Szenen, IMOU, Legrand, AVATTO und Tuya gegen die vorhandenen Tests abgleichen.
2. [Wiederverbindung und Transaktionen](VERIFICATION.md#wiederverbindung-und-versionswechsel) einschließlich Namensschutz, Retain und RAW-Export erneut prüfen. PHP- und JavaScript-Gesamtlauf, Stil, Syntax und Dokumentation abschließen. Für einen notwendigen Versionswechsel kann diese Prüfung vorgezogen werden.
3. Je Paket Befund, Korrektur und Prüfgrenze getrennt dokumentieren. Praxisprüfungen beginnen mit einer Versions- und Bestandsprüfung. Schreibtests bedürfen einer eigenen Festlegung von Ziel, Umfang und Rückstellung.

## Rückblick auf die Arbeitspakete 10 bis 13

Die folgenden Abschnitte halten den damaligen Prüfauftrag und das Ergebnis fest. Offene Upstream-Vorschläge werden in Paket 18 erneut bewertet.

## 10 · Gruppen, Szenen und gespeicherte Zustände · abgeschlossen

In `dev` berücksichtigen [überlappende Gruppen](https://github.com/Koenkk/zigbee2mqtt/pull/33989) und [Szenenabrufe](https://github.com/Koenkk/zigbee2mqtt/pull/34051) die Fähigkeiten ihrer Mitglieder genauer. Der [Converter](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14196) filtert beim Speichern nach den Clustern des Endpunkts.

**Ausgangsbefund.** In einer isolierten PHP-Probe behielt [MergeLastPayload](../libs/ModulHelper/PayloadProcessingHelper.php) bei einer reinen Helligkeitsmeldung `color`, `color_temp` und `color_mode`. Auch mit einem auf Helligkeit reduzierten Expose-Beispiel führte die [Variablenwartung](../libs/Maintenance/StaleVariableCleanupHelper.php) alle drei als durch die Payload belegt. Bei Teilmeldungen ist das erwünscht. Die Regressionstests bilden den Mitgliederwechsel bis zur Variablenwartung nach.

| Schritt | Aufgabe und erwartetes Ergebnis |
|---|---|
| 10.1 | Datenfluss von der [Extension](../libs/IPSymconExtension2.js) über [Group](../Group/module.php) bis zur Wartung aufnehmen. Für gemischte und überlappende Gruppen klären, wann Mitglieder, Endpunkte und Fähigkeiten vollständig und aktuell bekannt sind. |
| 10.2 | Kompatibilitätskonzept vorlegen. Teilmeldung, unvollständiger Bestand und bestätigter Wegfall der letzten passenden Fähigkeit getrennt behandeln. Variablen-IDs, Archive, eigene Aktionen sowie die Unterscheidung zwischen Aktualisierung und Änderung schützen. |
| 10.3 | Dauerhafte Tests mit RGB-, Farbtemperatur- und Dimmleuchten ergänzen. Letztes passendes Mitglied entfernen und wieder hinzufügen, Endpunkte wechseln, fehlende Mitglieder, verspätete Meldungen, Retain, Neustart und Wiederverbindung simulieren. |
| 10.4 | Nur nachgewiesene Fehler korrigieren. Erhaltene Teilwerte dürfen weder durch bloßes Fehlen gelöscht noch bei bestätigtem Wegfall ungeprüft als aktuelle Fähigkeit gewertet werden. Keine automatische Löschung, Ersatzwerte oder Schaltbefehle. |
| 10.5 | Speichern und wiederholten Abruf von Szenen mit direkten Gruppenbefehlen abwechseln. Keine Farbübernahme beim reinen Dimmer, keine ungewollte Änderung der gespeicherten Szene. Offene Folgearbeiten zu [unbekannten Mitgliedern](https://github.com/Koenkk/zigbee2mqtt/pull/34064), [Gruppencache](https://github.com/Koenkk/zigbee2mqtt/pull/34070) und [Szenenkopien](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14202) getrennt prüfen. |
| 10.6 | Gruppenoption `transition` im Formular und bei [SetGroupOptions](../Bridge/Helper/BridgeGroupSceneCommandHelper.php) prüfen. Die lokale Parserprobe akzeptierte `-1` und machte aus `1e-1` den Wert `0`. Der [offene Schemavorschlag](https://github.com/Koenkk/zigbee2mqtt/pull/34073) sieht mindestens null Sekunden vor. Null, Dezimalwerte, ungültige Eingaben und Vorrang eines expliziten Befehls testen. |
| 10.7 | Regression gegen stabile und Entwicklungsversion, Dokumentationsabgleich und zunächst lesende Praxisprüfung planen. Für aktive Szenen- oder Gruppenversuche zuvor Auswirkungen und Wiederherstellung klären. |

### 10.1 und 10.2 · Datenfluss und Kompatibilitätsregeln

Die Extension löst Gruppenmitglieder und Endpunkte auf und bündelt deren Exposes. Bisher liefert sie auch bei fehlenden Definitionen Teilmengen. Die Gruppeninstanz übernimmt die Antwort auf `getGroupInfo`. Unabhängig davon ergänzt jede MQTT-Teilmeldung den letzten Zustand. Die Wartung betrachtet sowohl Exposes als auch den gespeicherten Zustand. Eine fehlende Farbe allein belegt daher keinen Wegfall.

- Beide Extension-Varianten kennzeichnen vollständige Lichtfähigkeiten gesondert. Ein leerer bestätigter Bestand unterscheidet sich von einem fehlenden oder unauflösbaren Bestand. Unklare Endpunkte erlauben keinen negativen Schluss.
- Nur eine zur aktuellen Gruppe passende Antwort darf den Zustand einschränken. Bei einem Wechsel von Sitzung oder Ziel während der Abfrage verfällt die Antwort. Alte Extensions bleiben verwendbar. Nach externen Änderungen sind die Gruppeninformationen erneut abzurufen.
- Der Abgleich betrifft Helligkeit, Farbe, Farbtemperatur und Farbmodus. Normale Teilmeldungen ergänzen den Zustand wie bisher. Beibehaltene Eigenschaften behalten ihre Aktualisierungsereignisse. Beim Wegfall gibt es keine Ersatzmeldung und keine Löschung von Symcon-Objekten.
- Gruppen und Szenen bleiben voneinander getrennt. Nur empfangene Gruppenmeldungen ändern die Kanalwerte. Ein Szenenauftrag erzeugt keinen erfundenen Zustand. Eine explizite Überblendzeit hat Vorrang vor der Gruppenoption.
- Eine lokale Nachstellung mit simulierten Telegrammen prüft die Modulgrenzen. Ein echter Szenenabruf, Umbau einer Gruppe oder die Installation einer Extension erfordert eine gesonderte Festlegung der betroffenen Geräte und der Rückstellung.

### 10.3 bis 10.7 · Ergebnis und Praxisgrenze

Die [Abschlussprüfung](VERIFICATION.md) umfasst die Extension-Antworten, den Gruppenablauf bis zur Wartung, wiederholte Szenenabrufe, direkte Befehle und die Überblendzeit. Die Bestandsaufnahme im laufenden System war rein lesend. Der Nachweis für Mitgliederwechsel und Szenen beruht auf lokalen Tests. Für eine spätere Praxisprüfung nach dem Update sind Vergleich und Rückstellung im Prüfnachweis beschrieben. Die offenen Upstream-Vorschläge bei Übernahme erneut abgleichen.

## 11 · Weitere Geräte und Ereignisse · abgeschlossen

1. [Heiman S1-TL](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14177) und [Heatzy Micro Duo](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14108) auf Alarmzustände, Rücksetzung, Messwerte und Schreibrechte prüfen. Bei [IMOU](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14219) den Entwurf bei Übernahme mit den vorhandenen Migrationstests vergleichen.
2. [Third Reality](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14195) mit sechs zusätzlichen GET-Eigenschaften prüfen. Bei [Oz Smart Things](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14109) Kanalzuordnung und bei [Aqara](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14135) und [Lutron](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14151) wiederholte identische Tastendrücke und Drehereignisse absichern.
3. [Moes ZM9LT1](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13916) nach Einbindung des Converters auf Countdown und Schaltverhalten prüfen. Die offenen Legrand-Vorschläge [067646](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14208) und [067776A](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14168) auf Auswirkungen für Bewegungsereignisse beobachten.
4. Seit dem Bericht sind zwei weitere offene Vorschläge relevant. Bei [AVATTO TS0601_thermostat_14](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14223) vor Übernahme die neue Ventilaktion `state` und entfallende Aktionen `boost_heating` und `scale_protection` gegen bestehende Automationen prüfen. Bei [Tuya TO-Q-SA1](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14221) die Aktualität von Spannung, Strom und Leistung unabhängig vom Energiezähler bewerten. Aus den beiden Vorschlägen folgt derzeit keine Freigabe neuer Schreibaktionen.

### Ergebnis und Wiedervorlage

Der [Prüfnachweis](VERIFICATION.md) erfasst die zwölf Änderungen, die lokale Absicherung und die Praxisgrenzen. Die Gruppenprüfung nach dem Update von Arbeitspaket 10 ist erfolgt. Bei Übernahme der noch offenen Vorschläge für IMOU, Legrand, AVATTO und Tuya den endgültigen Converter gegen die gespeicherten Testfälle prüfen. Die Freigabe einer Ventilaktion und ein aktives Aufwecken des Zählers bleiben außerhalb dieses Pakets.

## 12 · Wiederverbindung und Versionswechsel · abgeschlossen

Die [geänderte Verzögerung nach Wiederverbindung](https://github.com/Koenkk/zigbee2mqtt/pull/34060) mit Watchdog, Verfügbarkeit, verspäteten Antworten und RAW-Netzwerkkarte abgleichen. Vor einem Versionswechsel die vorhandenen Tests aus Arbeitspaket 8 gegen den tatsächlich veröffentlichten Stand wiederholen. Keine doppelte Befehlsausführung, keine Bestätigung aus alten MQTT-Meldungen und keine unbegründete Wiederholung eines Scans.

### Ergebnis und Wiedervorlage

Der [Prüfnachweis](VERIFICATION.md#wiederverbindung-und-versionswechsel) vergleicht 2.14.4 und den geprüften Entwicklungsstand. Die schnelleren Lesezugriffe nach einer Gerätemeldung erfordern keine Anpassung der Symcon-Timer. Offene Anfragen, der Watchdog, der Verfügbarkeitsspeicher und RAW-Scans sind gegen Sitzungswechsel abgesichert. Vor der nächsten Umstellung den veröffentlichten Tag einschließlich der tatsächlich enthaltenen Änderungen erneut mit der MQTT-Testgruppe aus Arbeitspaket 8 prüfen.

## 13 · Große RAW-Netzwerkkarten · abgeschlossen

| Teilpaket | Ergebnis |
|---|---|
| 13.1–13.3 | Ausgabegrenze und Überschreiben zeitgleicher Exporte nachgewiesen. Bestehende Signaturen und JSON-Inhalte gesichert. |
| 13.4 | Direktausgabe mit größenabhängiger Formatierung. Bei Übergröße Hinweis und leerer String. |
| 13.5–13.6 | Gemeinsamer Stand für alle drei Dateien, eindeutige Namen und zusätzliche private JSON-Datei für lokale Skripte. |
| 13.7–13.8 | Temporäre Kopien pro Instanz, begrenzte Blockgröße, Prüfsumme, Sperre und automatische Bereinigung. |
| 13.9 | [Regression und Dokumentation](VERIFICATION.md#raw-export) einschließlich der Aufrufbeispiele in beiden Sprachen geprüft. |
| 13.10 | [Praxisprüfung](VERIFICATION.md#raw-export) für beide gespeicherten Karten bestanden. Direktausgabe, Dateisätze, private Kopien und 41 Blöcke geprüft. Testdateien entfernt, Freigabe und automatischen Ablauf bestätigt. |
