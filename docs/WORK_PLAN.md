# Arbeitsplan für die Arbeitspakete 18 und 19

## 19 · Bereichsmasken des FP400

**Vorgezogen am 21.12.2026 auf Basis von Build 2780.** Die [Bedienung](../FP400ZoneEditor/README.md#bereichsmasken-bearbeiten) und der [Prüfstand](VERIFICATION.md#arbeitspaket-19--bereichsmasken-des-fp400) sind dokumentiert.

| Teilpaket | Stand |
|---|---|
| 19.1 | Drei zusätzliche Masken, Rasterrichtung, Rand als ausgeschlossene Fläche und leere Masken mit Converter 26.144.0 abgeglichen. |
| 19.2 und 19.3 | Auswahl, Bearbeitung, Legende und Überlagerung in der Raumansicht und im Sensorraster umgesetzt. |
| 19.4 | Erweiterte Direktabfrage mit Extension 6.19, Vorprüfung, einzelner Schreibbefehl und direkte Nachprüfung umgesetzt. |
| 19.5 und 19.6 | Freiwillige Sicherung im Format 2, Vergleich und selektive Wiederherstellung einschließlich Bestätigung beim Leeren umgesetzt. Format 1 bleibt Standard. |
| 19.7 | Lokale Regression und zweisprachige Dokumentation abgeschlossen. |
| 19.8 | Bestandsprüfung und drei reguläre Leseabfragen am Sensor mit Build 2778 und Extension 6.18 durchgeführt. Abnahme der neuen Funktionen nach Installation ausstehend. |

Nach dem Update Modulstand und Extension 6.19 auf der zuständigen Bridge prüfen. Im Editor alle drei Masken direkt lesen, mit dem gemeldeten Stand abgleichen und die neue Sicherung sowie den Vergleich prüfen. Eine vorhandene Sicherung im Format 1 darf keine Masken zum Zurückspielen anbieten. Vor produktiven Schreibtests Ausgangsstand sichern und Ziel, Umfang und Rückstellung abstimmen.

## 18 · Versionsabnahme

**Stand 21.12.2026 · 15:14 Uhr MEZ · `Symcon-9.1_MQTT5` · Modul 7.0 Build 2778 · Extension 6.18**

**18.1 bis 18.4 sind abgeschlossen. 18.5 wartet auf einen Versionswechsel.** Der [Praxisnachweis](VERIFICATION.md#praxisprüfung-der-cache-korrekturen) ergänzt die lokalen Prüfungen um die Cache-Abrufe an beiden Bridges. Die Geräte- und Automationsfälle aus 18.2 bis 18.4 wurden lokal geprüft.

**Startkriterien für 18.5**

1. Sobald Zigbee2MQTT im Entwicklungszweig eine andere Herdsman- oder Converter-Version einbindet, den Commit festhalten und die betroffenen Änderungen gegen den unten genannten Stand vergleichen.
2. Sobald ein neuer stabiler Zigbee2MQTT-Tag vorliegt, den vollständigen Versionsvergleich am Tag durchführen. Das gilt auch, wenn vorher kein Entwicklungsvergleich erforderlich war.
3. Bis dahin die Tagesberichte weiter auswerten. Ein offener Release-PR oder eine separat veröffentlichte Bibliothek ohne Einbindung in Zigbee2MQTT genügt für den Start noch nicht.

## Berichte und Versionsstand

Der jüngste Tagesbericht vom 21.12. erfasst neun Repositories bis 08:03 Uhr MEZ und bezieht sich auf Build 2766. Sein Hinweis zum Endpunkt-Cache ist mit [der Korrektur](https://github.com/Burki24/Zigbee2MQTT/commit/87c3bad6ff6ac6ef2659dc7fd57e3f9e4c9c1d27) und der Praxisprüfung auf [Build 2778](https://github.com/Burki24/Zigbee2MQTT/commit/2b4dc83375656853af184529e417a79d9a403e31) bearbeitet. Der ergänzende Direktabgleich am Nachmittag ergab keinen neuen Release und keine geänderte Einbindung. Die Paketdateien und die aufgelösten Versionen stimmen sowohl für [Stable](https://github.com/Koenkk/zigbee2mqtt/blob/2.14.4/pnpm-lock.yaml) als auch für [dev](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/pnpm-lock.yaml) überein.

| Referenz | Tatsächlicher Stand | Bedeutung |
|---|---|---|
| [Zigbee2MQTT 2.14.4](https://github.com/Koenkk/zigbee2mqtt/blob/2.14.4/package.json) | Herdsman 11.3.0 und Converter 26.139.0 | Stabile Vergleichsbasis für bestehende Installationen. |
| [Zigbee2MQTT dev `62eabeff`](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/package.json) | [Herdsman 11.4.2](https://github.com/Koenkk/zigbee-herdsman/releases/tag/v11.4.2) und [Converter 26.144.0](https://github.com/Koenkk/zigbee-herdsman-converters/releases/tag/v26.144.0) | Vergleich mit dem zuletzt geprüften Betrieb auf 2.14.4-dev. |
| [Zigbee2MQTT 2.15.0](https://github.com/Koenkk/zigbee2mqtt/pull/33886) und [Converter 26.145.0](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14203) | Beide Release-PRs offen | Die Aufnahme einzelner Vorschläge ist offen. Maßgeblich sind Tag, Paketdatei und aufgelöste Abhängigkeiten. |

### Zusätzliche Hinweise seit dem Abgleich um 13:43 Uhr

| Wiedervorlage | Prüfanlass und erwartetes Verhalten |
|---|---|
| 18.6 · Messwerte | [Aqara H2 EU, zusätzlich SP-P06E](https://github.com/Koenkk/zigbee2mqtt/issues/33521#issuecomment-7913809952) meldet laut Nutzerbericht fehlende Werte für Energie und Strom. Bei einer Converter-Änderung fehlende Felder, explizites `null`, echte Nullwerte und neue Messungen getrennt prüfen. Einheit, Skalierung und Zeitstempel abgleichen. |
| 18.6 · Reporting | Beim [Third Reality 3RSPE01044BZ](https://github.com/Koenkk/zigbee2mqtt/issues/31332#issuecomment-7913380822) wird weiterhin von unregelmäßiger Übermittlung berichtet. Konfigurierte Intervalle und tatsächlich empfangene Meldungen getrennt beurteilen. Keine automatische Neukonfiguration. |
| 18.6 · Schaltkanäle | Für [TS0601_switch_12](https://github.com/Koenkk/zigbee2mqtt/issues/34081) wird eine Impulsdauer gewünscht. Erst bei einem entsprechenden Expose Kanalzuordnung, Zeiteinheit und Schreibrechte gegen die [Mehrkanaltests](../tests/ChannelCompatibilityTest.php) prüfen. |
| 18.7 · Gruppenbefehle | Bei [`NWK_NO_ROUTE`](https://github.com/Koenkk/zigbee2mqtt/issues/32885#issuecomment-7912371176) MQTT-Versand, Funkfehler und gemeldeten Zustand auseinanderhalten. Keine erfundene Bestätigung und keine automatische Wiederholung eines Schaltbefehls. |

Diese Meldungen liefern Prüffälle für den nächsten Versionsvergleich. Ein neuer Fehler im Symcon-Modul ist daraus bisher nicht belegt.

## 18.1 bis 18.4 · Prüfauftrag und Ergebnis

Die folgenden Punkte dokumentieren den ursprünglichen Prüfauftrag. Die [Ergebnisse](#abschluss-der-teilpakete-181-bis-184) und der [Prüfnachweis](VERIFICATION.md#vorprüfung-für-arbeitspaket-18) zeigen, welche Fälle lokal und welche im Betrieb geprüft wurden.

### 18.1 · Endpunkte und veraltete Cache-Daten · hohe Priorität

Der Bericht nennt einen möglichen Rückfall auf alte Endpunkte nach [Herdsman #2007](https://github.com/Koenkk/zigbee-herdsman/pull/2007). Seit Paket 17 vergleicht [Device](../Device/module.php) die Endpunkt-IDs mit dem bestätigten Bestand. Bei `SUCCESSFUL` übernimmt es auch leere Bindings und Reportings direkt. Der [separate Cache-Abruf](../libs/Configuration/DeviceFormHelper.php) konnte vor der Korrektur bei identischen IDs die neueren Details durch ältere Daten ersetzen. Die IDs allein belegen das Alter der Clusterlisten nicht.

1. [Bestehende Tests](../tests/DeviceCompatibilityTest.php) um zwei Fälle ergänzen. Ein Endpunkt entfällt vollständig oder dieselbe ID verliert einen Cluster, ein Binding oder ein Reporting. Alten und neuen Bridge-Stand in beiden Reihenfolgen mit Einzelabruf, Sammelabruf und späterer Cache-Aktualisierung kombinieren.
2. Fehlenden Interviewstatus älterer Extensions, unvollständiges Interview, Retain und Neustart separat prüfen. [Herdsman #1976](https://github.com/Koenkk/zigbee-herdsman/pull/1976) mit fehlendem, leerem und abweichendem Herstellercode vergleichen.
3. Bestehende Automationen müssen ihre IDs behalten. Kein veralteter Empfänger darf durch eine verspätete Meldung wieder freigegeben werden. Vor einer Korrektur den konkreten Datenweg und die Reihenfolge reproduzieren.

### 18.2 · Rollläden und Licht · hohe Priorität

- **SONOFF MINI-ZBRBS.** Der [Fehlerbericht zu invert_cover](https://github.com/Koenkk/zigbee2mqtt/issues/33281) beschreibt widersprüchliche Position und Fahrtrichtung. Rohmeldungen zu `position`, `moving` und `state` bei beiden Optionen mit der Symcon-Anzeige vergleichen. Den [offenen Converter-Vorschlag](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14185) für `motor_reversal` und `manual_calibration_compensation_time` getrennt prüfen. Der Entwurf erlaubt 0 bis 120 Sekunden in 0,5-Sekunden-Schritten. Keine doppelte Richtungsumkehr oder automatische Umleitung der bisherigen Aktion `calibration`.
- **Skydance WZ5_dim_2 / TS0505B.** [Neue Meldung #34080](https://github.com/Koenkk/zigbee2mqtt/issues/34080) nach der [Änderung der Farbdimmung](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13962). Für Ein, Aus und Helligkeit die tatsächlich gesendete Überblendzeit bei Gerät, Gruppe und Szene vergleichen. Firmware und Gerätevariante festhalten. Der Fehler wurde auch bei direktem MQTT-Versand gemeldet. Keine pauschale Sonderbehandlung für TS0505B.
- **SONOFF MINI-ZBDIM.** [Einschaltverzögerung](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14210) mit 0 und 0,5 Sekunden getrennt von [Dimmzeit und Firmwareverhalten](https://github.com/Koenkk/zigbee2mqtt/issues/33106#issuecomment-7905019972) behandeln. Der bisherige Praxisnachweis gilt für 0,5 Sekunden.

### 18.3 · Ereignisse und Mehrkanalgeräte

- [EnOcean #14226](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14226) und [Legrand ZLGP17/ZLGP18](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14226#issuecomment-7908635062) getrennt prüfen. Für Legrand wurde eine zweite Kopie nach rund 200 Sekunden gemeldet. Zwei echte gleiche Tastendrücke müssen weiterhin zwei Aktualisierungen auslösen. Keine allgemeine Zeitsperre in Symcon.
- [IKEA #14222](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14222) unterscheidet Tastenereignisse für Home Assistant. Die tatsächlich an Symcon gelieferten MQTT-Aktionen mit den Tests aus Paket 16 vergleichen. Keine zusätzliche Auslösung aus Beschreibungsdaten.
- [YIJA-M8-Pro #14160](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14160) sieht vier logische Kanäle auf Endpunkt 1 vor. Schalt-, Vorhang- und Dimmerfelder je Kanal sowie Szenen- und Gruppenaktionen isoliert prüfen. Ein Befehl für einen Kanal darf keinen anderen Kanal erreichen.

### 18.4 · Bestehende Automationen und Variablenwartung

- [AVATTO #14223](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14223) mit alten IDs für `boost_heating` und `scale_protection` prüfen. [Vorhandener Schreibschutz](../tests/ConverterCompatibilityCases.php) für den Ventilbefehl `state` muss auch nach Neustart, Rückwechsel und bei Skriptaufrufen greifen.
- Bei [Tuya TO-Q-SA1 #14221](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14221) Energie und Momentanwerte getrennt beurteilen. Aktualisierungszeit, wiederholte MQTT-Werte und neue Messungen unterscheiden. Kein aktives Aufwecken des Zählers.
- Die ältere Spannungsvariable aus Paket 14 sowie `indicator_mode` beim MINI-ZB1GP und `calibration` beim MINI-ZBRBS aus [Paket 15](VERIFICATION.md#skriptbefehle-und-geänderte-exposes) zur Nutzungsprüfung vormerken. Keine automatische Löschung, Umleitung oder Änderung eigener Aktionen. Dynamische Skriptaufrufe bleiben bei der Referenzsuche möglicherweise unerkannt.

### Abschluss der Teilpakete 18.1 bis 18.4

- **18.1** Die Bridge schützt den laufenden Interviewstand vor erneut zugestellten gespeicherten Listen. Der Geräteabruf merkt sich den damaligen Cache-Eintrag als Prüfsumme. Der spätere Cache-Abruf übernimmt keine veralteten Details aus diesem Eintrag. Einzelheiten und Grenzen stehen im [Prüfnachweis](VERIFICATION.md#vorprüfung-für-arbeitspaket-18). Beim FP400 und SP 240 blieben Endpunkte, Bindings und Reporting nach erneuter Zustellung beider gespeicherten Listen unverändert. Die Auswirkung widersprüchlicher Altbestände wurde lokal geprüft.
- **18.2 und 18.3** Die geprüften Meldungen und Befehle wurden korrekt zugeordnet. Zusätzliche Tests sichern Überblendzeiten, Rollladenwerte, Tastendrücke und die zwölf YIJA-Kanalvariablen ab. Keine gerätespezifische Korrektur erforderlich.
- **18.4** Schreibschutz, Zeitstempel und Referenzen blieben in den lokalen Tests erhalten. Zur späteren Nutzungsprüfung vorgemerkte Variablen bleiben unverändert. Die Praxisprüfung der Cache-Korrekturen ergab keine geänderten Variablenzuordnungen.

## 18.5 bis 18.8 · Bei Versionswechsel abnehmen

| Schritt | Auslöser und Ergebnis |
|---|---|
| 18.5 · Versionsvergleich | Beim ersten der oben genannten Auslöser Commit oder Tag, Paketdatei und Lockdatei sichern. Pro Änderung die tatsächlich enthaltenen Modelle, Exposes, Befehle und Testlücken festhalten. Beim stabilen Tag den endgültigen Umfang bestätigen. |
| 18.6 · Geräte und Gruppen | Die tatsächlich ausgelieferten Definitionen mit den Fallgruppen unten und den Ergebnissen aus 18.1 bis 18.4 vergleichen. Fehler zuerst reproduzieren und durch dauerhafte Tests belegen. Bestehende IDs, Archivdaten, Benutzeraktionen und die getrennten Ereignisse „Aktualisiert“ und „Geändert“ erhalten. |
| 18.7 · Gesamtprüfung | [MQTT und Wiederverbindung](VERIFICATION.md#wiederverbindung-und-versionswechsel) für 2.14.4, den geprüften Entwicklungsstand und den neuen Tag vergleichen. Namenskollisionen, Empfänger nach Umbenennung, Transaktionen, Teilfehler, Zeitüberschreitungen, verspätete Antworten, Retain, Watchdog, RAW-Scan und [Export](VERIFICATION.md#raw-export) prüfen. PHP- und JavaScript-Gesamtlauf, Stil, Syntax, JSON und beide Sprachfassungen abschließen. |
| 18.8 · Praxis und Abschluss | Nach dem Update zuerst Modulversion, beide Bridges, Extension und Gerätebestand lesen. Vorher und nachher Endpunkte, Reporting, Variablen und Aktionen vergleichen. Fehlende Hardware als Prüfgrenze festhalten. Produktive Schreibtests nur mit festgelegtem Ziel, Umfang, Freigabe und Rückstellung. |

**Wiedervorlagen für 18.6**

- **Gruppen und Szenen aus Paket 10.** [Unbekannte Mitglieder](https://github.com/Koenkk/zigbee2mqtt/pull/34064), [Gruppencache](https://github.com/Koenkk/zigbee2mqtt/pull/34070), [Überblendzeit](https://github.com/Koenkk/zigbee2mqtt/pull/34073) und [Szenenkopien](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14202). Teilmeldungen und bestätigten Wegfall der letzten passenden Fähigkeit unterscheiden.
- **Geräte aus den Paketen 11 und 14 bis 17.** [Moes ZM9LT1](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13916) ist im Converter-Projekt übernommen. Countdown und Schalten erst nach Einbindung in Zigbee2MQTT abnehmen. IMOU, Legrand, Spannungen und die vier bisher fehlenden Modelle Tongou, Philips, Atlantic und Moes aus Paket 15 gegen die endgültigen Exposes prüfen. Für Interviews, Reporting und Ereignisse die vorhandenen Regressionstests wiederholen.

**Beobachtung ohne aktuellen Änderungsauftrag.** Beim [MINI-ZB2GS-L](https://github.com/Koenkk/zigbee2mqtt/issues/33361#issuecomment-7908188079) gibt es einen Firmwarehinweis zu häufigen Meldungen. Bei [SNZB-02D](https://github.com/Koenkk/zigbee2mqtt/issues/33885) und [ZBMINIL2](https://github.com/Koenkk/zigbee-OTA/issues/1397) betreffen die Meldungen Anlernen bzw. OTA. Der [Develco-Fall](https://github.com/Koenkk/zigbee2mqtt/issues/33255#issuecomment-7890352239) wurde nach erfolgreicher Prüfung auf 2.14.4 geschlossen. Daraus folgen derzeit weder automatische Firmwareupdates noch neue Filter im Modul. Der separate Zemismart-Schreibtest aus Paket 9 bleibt zurückgestellt.

## Rückblick auf die Arbeitspakete 10 bis 17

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

## 14 · Spannungswerte und Einheiten · abgeschlossen

[Heiman, eWeLink und Tuya](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14215) sollen Batteriespannungen ergänzen. Das [Standard-Expose](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/lib/exposes.ts) verwendet dafür `voltage` in mV. [Shelly WS90](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14214) sieht dagegen `battery_voltage` in V vor. Die [Wertverarbeitung](../libs/ModulHelper/VariableValueProcessingHelper.php) teilte bis Build 2763 bei `voltage` jeden Wert über 400 durch 1.000.

| Teilpaket | Ergebnis |
|---|---|
| 14.1 | Eingangsweg, Rohdaten, gespeicherte Messwerte und Archivanzeige verglichen. Die feste Grenze verfälschte 400 mV und 415 V. Die Schalterkachel beschriftete Kanalwerte in mV mit V. |
| 14.2 | Die aktuelle eindeutige Einheit der jeweiligen Eigenschaft entscheidet. Bei fehlender oder widersprüchlicher Einheit bleibt das bisherige Verhalten erhalten. |
| 14.3 | [14 Regressionstests](../tests/ConverterCompatibilityCases.php) decken Messwerte, Grenzfälle, Ereignisse, Wechsel der Definition, Archiv und Kacheldaten ab. |
| 14.4 | `voltage` wird in Volt gespeichert. Kanalwerte behalten ihre Einheit auch in der Schalterkachel und im Verlauf. Bestehende Werte werden nicht neu geschrieben. |
| 14.5 | [Gesamtlauf, Dokumentation und Praxisprüfung](VERIFICATION.md#spannungswerte-und-einheiten) abgeschlossen. Auf Build 2764 stimmten alle 35 vergleichbaren Spannungen. Die alte Ganzzahlvariable ohne Einheit bleibt für die Variablenwartung vorgemerkt. |

## 15 · Skriptbefehle und geänderte Exposes · abgeschlossen

| Teilpaket | Ergebnis |
|---|---|
| 15.1 | Die separate [Tongou-Diagnose](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14216) bleibt abfragbar und schreibgeschützt. `indicator_mode` und schreibbare Varianten bleiben bedienbar. |
| 15.2 | [Philips SML002](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14228) behält beim Wechsel von drei auf fünf Stufen und zurück die Variablen-ID. Skripte können weiterhin alle fünf vom Converter unterstützten Stufen senden. |
| 15.3 | [Gemeinsame Prüfung](../libs/DeviceCompatibility.php) für Aktionen, Skripte, gemischte Aufträge und freie Befehle mit bekanntem Empfänger. Unbekannte Converter bleiben frei. |
| 15.4 | [Atlantic](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14224) mit und ohne GET, [SONOFF](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14210) mit null Sekunden und [Moes](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14220) mit getrennter Fehlermeldung und Kalibrierung geprüft. |
| 15.5 | [13 Regressionstests](../tests/ConverterCommandCases.php), beide Anleitungen und [Gesamtlauf](VERIFICATION.md#skriptbefehle-und-geänderte-exposes) abgeschlossen. Endgültige Converter-Definitionen bei der Versionsabnahme in Paket 18 vergleichen. |
| Praxis | Auf Build 2766 wurden der MINI-ZBDIM mit 0,5 Sekunden und 42 weitere Standardaktionen geprüft. Null Sekunden und die vier fehlenden Zielmodelle bleiben in Paket 18 zu prüfen, sobald die Voraussetzungen vorliegen. |

**Für die Variablenwartung vorgemerkt.** Die ältere Ganzzahlvariable aus Paket 14 und die weiterhin aktiven Standardaktionen von `indicator_mode` beim MINI-ZB1GP sowie `calibration` beim MINI-ZBRBS getrennt auf Nutzung prüfen. Keine automatische Löschung oder Umleitung auf andere Eigenschaften.

## 16 · Ereignisse und Automationen · abgeschlossen

- [EnOcean Green Power](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14226) mit und ohne verspätete Kopie geprüft. Echte gleiche Tastendrücke bleiben einzeln auswertbar. Kein Zeitfilter in Symcon.
- [IKEA E1525/E1745](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14222) mit beiden Feldreihenfolgen, identischer Wiederholung und Teilmeldungen geprüft. „Aktualisiert“ und „Geändert“ getrennt nachgewiesen. Die Reihenfolge der Schreibvorgänge bleibt erhalten.
- [Aqara E1](https://github.com/Koenkk/zigbee2mqtt/issues/34077) und [FP300](https://github.com/Koenkk/zigbee2mqtt/issues/34055) getrennt beobachten. Keine künstliche Freimeldung und keine Gleichsetzung von PIR und Präsenz.
- [Acht Regressionstests](../tests/ConverterCompatibilityCases.php), beide Anleitungen und [Gesamtlauf](VERIFICATION.md#tastendrücke-und-bewegungsmeldungen) abgeschlossen. Die beiden Converter-Vorschläge sind noch offen. Keine Änderung der Modul- oder Extension-Logik.

## 17 · Erneutes Geräteinterview und Endpunkte · Entwicklung und Prüfungen abgeschlossen

- Manuelles Interview und erneute Abfrage nach erfolgreichem OTA-Update gegen Zigbee2MQTT und Herdsman 11.4.2 geprüft. Die Vorschläge [#2007](https://github.com/Koenkk/zigbee-herdsman/pull/2007) und [#1976](https://github.com/Koenkk/zigbee-herdsman/pull/1976) sind beim Abgleich offen.
- Modul 7.0 Build 2770 und Extension 6.17 für 2.x schützen Geräte- und Gruppendaten vor unvollständigen Antworten. Explizite numerische Endpunkte werden gegen den bestätigten Bestand geprüft. Identische Reporting-Einträge erscheinen je Endpunkt einmal.
- [Regressionstests und Prüfgrenzen](VERIFICATION.md#geräteinterviews-und-endpunkte) dokumentiert. Keine produktiven Interviews, OTA-Updates oder Binding-Änderungen. In Paket 18 die tatsächlich ausgelieferten Interviewzustände, Endpunktlisten und Herstellercodes prüfen.
- **17.1 bis 17.3** Die ergänzende Praxisprüfung mit 6.17 zeigte fehlende Attributnamen. Extension 6.18 erhält gemeinsame Objektreferenzen und reduziert den Umfang der Cluster- und Binding-Daten. Identische Zeilen ohne zuordenbares Attribut bleiben in der Anzeige getrennt.
- **17.4 und 17.5** [Regressionstests](../tests/DeviceCompatibility.md#reporting-attribute), [Messung der Antwortgröße](VERIFICATION.md#reporting-attribute-und-antwortgröße), Gesamtlauf und beide Sprachfassungen abgeschlossen. Die Extension 6.12 für 1.x bleibt unverändert.
- **17.6** Bei sieben Geräten die regulären Antworten mit den Reporting-Zeilen, Endpunkten und Bindings verglichen. Wirkleistung und Spannung erscheinen getrennt.
- **17.7** Alte Karte privat gesichert. Ein Schnellscan bestätigte die Zuordnung zum zweiten Netz. Sieben Nachbartabellen blieben unvollständig.
- **17.8** Beide Gerätebestände erneut empfangen und die Endpunkte aller Gruppenmitglieder geprüft. Ein unbekanntes Gerät mit fehlgeschlagenem Interview bleibt gesperrt.
- **17.9** [Gerätebilder und Modellzuordnung](VERIFICATION.md#abschluss-von-arbeitspaket-17) mit Build 2774 und Extension 6.18 am SBTR-001AEU geprüft. Nach einmaliger Aktualisierung lieferte das Formular das WebP-Bild und den passenden Dokumentationslink. Reporting und Variablenzuordnung blieben unverändert.
