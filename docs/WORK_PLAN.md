# Arbeitsplan für die Arbeitspakete 18 und 19

**Stand 23.12.2026 · `Symcon-9.1_MQTT5` · Modul 7.0 · Praxisstand Build 2826 · Extension 6.19**

**18.1 bis 18.9 sind abgeschlossen.** Der [Praxisnachweis für Build 2826](VERIFICATION.md#praxisabschluss-188b-und-189) bestätigt den Listenempfang und die Spannungsumstellung. Auch die [FP400-Sicherungsprüfung](VERIFICATION.md#198--sicherungen-mit-und-ohne-bereichsmasken) ist abgeschlossen. Offen bleibt die Abnahme der nächsten stabilen Zigbee2MQTT-Version in 18.10.

**Leitlinie für die weitere Abnahme.** Hersteller, Modell und Firmware begründen keine eigenen Zugriffsregeln. Neue Fälle mit unterschiedlichen Gerätekennungen und identischen Exposes gegentesten. Bei einem geänderten Expose die betroffene Eigenschaft, Zustandsmeldungen, Verweise und [bestehende Automationen](../tests/DeviceCompatibility.md) prüfen. Converterfehler in Zigbee2MQTT klären. Der Zoneneditor des Aqara FP400 bleibt die einzige gerätespezifische Erweiterung. Die folgenden Rückblicke dokumentieren den jeweiligen damaligen Prüfstand.

## Nächste Schritte

| Schritt | Auftrag | Wann ist der Schritt erledigt? |
|---|---|---|
| 18.5 · Auswirkungen | [Entwicklungsvergleich](#berichte-und-versionsstand) abgeschlossen. Allgemeine Datenformate, Gruppen und Ereignisse mit den bisherigen Tests abgeglichen. | [Ergebnisse und Grenzen](VERIFICATION.md#185--ergebnis-des-entwicklungsvergleichs) sind dokumentiert. Zur nächsten stabilen Version erneut abgleichen. |
| 18.6a–e · Bestand und Listen | Geräteaktualisierungen, ID-Schutz und Empfang vollständiger Listen lokal geprüft. | Abgeschlossen. Die bestehende Hauptvariable kann bei jeder gültigen Meldung ein Aktualisierungsereignis auslösen. |
| 18.7a–c · Gesamtprüfung | Regression, Versionswechsel, Rückwechsel, MQTT-Caches und beide Sprachfassungen geprüft. | Für 2.14.4 und den geprüften Entwicklungsstand lokal abgeschlossen. |
| 18.8a · Bridges | Modul, Extension, Gerätebestand und Namensprüfung auf beiden Bridges geprüft. | Auf Build 2824 abgeschlossen. |
| 18.8b · Geräte und Listen | Geräteabrufe auf Build 2824 und reguläre FP400-Listenmeldungen auf Build 2826 geprüft. | Abgeschlossen. JSON, Positionswerte, Anzahl und Status stimmten überein. |
| 18.9 · Altvariablen | Zwei ausgediente Felder ausgeblendet und die bisherige Ganzzahlvariable erhalten. | Abgeschlossen. Die neue Variable speichert mV-Meldungen in Volt mit Nachkommastellen. Die alte ID blieb unverändert. |
| 18.10 · Stabile Version | Bei Veröffentlichung Paket- und Lockdateien mit `207afb2e` vergleichen. Anschließend die betroffenen Befehlswege, Automationen und den Rückwechsel prüfen. | Offen bis zum stabilen Tag. Neue Auswirkungen und Prüfgrenzen in der [Verifikation](VERIFICATION.md) festhalten. |

### Prioritäten bis zur stabilen Version

Die Berichte vom 22. und 23.12.2026 begründen derzeit keine Änderung am Modul. Die folgenden Prüfschritte gehören zu 18.10. Offene Vorschläge erst bei einer bestätigten Auswirkung oder nach Übernahme in die tatsächlich verwendete Converter-Version prüfen.

| Anlass | Was prüfen? | Konsequenz |
|---|---|---|
| [Sber #13960](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13960) | Bei SBDV-00199 und SBDV-00200 klären, ob die Geräte die Codes 5 und 6 liefern. Dann `on_switch_1` und `off_switch_2` mit den deklarierten Aktionen vergleichen. SBDV-00302 als Gegenprobe nutzen. | Bei bestätigter Lücke das Expose im Converter korrigieren lassen. Die allgemeine Prüfung der Enum-Werte beibehalten. |
| [Green Power #14237](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14237) | Falls das Zeitfenster von 600 auf 10 Sekunden zurückgeht, verspätete Kopien von echten wiederholten Tastendrücken unterscheiden. | Zwei tatsächlich zugestellte gleiche Tastendrücke müssen zweimal „Aktualisiert“ auslösen können. Keine zusätzliche Zeitsperre in Symcon. |
| Develco [Bewegung #14240](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14240) und [Sirene #13413](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13413) | Bei betroffenen Installationen Auslöser auf `movement` und `vibration` sowie Verweise auf die bisherige Rauchmeldung prüfen. | Keine automatische Umleitung. Das vorgeschlagene `warning_active` wird aus Befehlen abgeleitet und bestätigt den tatsächlichen Sirenenzustand nicht unabhängig. |
| [IKEA L2207 #14243](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14243) | Wenn das Expose 200 statt 250 Mired als Untergrenze meldet, bei Bedarf den Bereich bis 5.000 K per Einzelabruf prüfen. | Eigene Darstellungen schützen. Kein allgemeiner Sammelabruf erforderlich. |

**Vor dem Versionswechsel** bei vorhandenen Geräten Verweise auf entfallene Legrand-Aktionen, die bisherigen AVATTO-Heizoptionen und LiXee `MOTDETAT` bzw. `mot_d_etat` prüfen. Den gemeinsamen Gruppen- und Szenenweg einschließlich `transition` mit den [Gruppentests](../tests/GroupTest.php) abgleichen. Nur reproduzierbare Lücken der gemeinsamen Verarbeitung erfordern einen Entwicklungsauftrag.

## 19 · Bereichsmasken des FP400

**Umsetzung, Kachelprüfung und Sicherungsvergleich abgeschlossen.** Beginn mit Build 2780. Die [Bedienung](../FP400ZoneEditor/README.md#bereichsmasken-bearbeiten) und der [Prüfstand mit Build 2794](VERIFICATION.md#praxisprüfung-der-beiden-übersichten) sind dokumentiert.

| Teilpaket | Stand |
|---|---|
| 19.1 | Drei zusätzliche Masken, Rasterrichtung, Rand als ausgeschlossene Fläche und leere Masken mit Converter 26.144.0 abgeglichen. |
| 19.2 und 19.3 | Auswahl, Bearbeitung, Legende und Überlagerung in der Raumansicht und im Sensorraster umgesetzt. |
| 19.4 | Erweiterte Direktabfrage mit Extension 6.19, Vorprüfung, einzelner Schreibbefehl und direkte Nachprüfung umgesetzt. |
| 19.5 und 19.6 | Freiwillige Sicherung im Format 2, Vergleich und selektive Wiederherstellung einschließlich Bestätigung beim Leeren umgesetzt. Format 1 bleibt Standard. |
| 19.7 | Lokale Regression und zweisprachige Dokumentation abgeschlossen. |
| 19.8 | Gemeinsame Direktantwort ab Build 2782 mit Extension 6.19 bestätigt. Auf Build 2794 beide Übersichten in Raumansicht und Sensorraster mit ein- und ausgeblendeten Störquellen geprüft. |

**19.8 abgeschlossen.** Eine neue Sicherung im Format 2 stimmte beim zweiten Direktabruf in allen Zonen und drei Masken überein. Zwei Sicherungen im Format 1 boten nur Zonen an. Die [Prüfung](VERIFICATION.md#198--sicherungen-mit-und-ohne-bereichsmasken) umfasste keinen schreibenden Wiederherstellungstest am Sensor.

## 18 · Versionsabnahme

**18.1 bis 18.4 sind abgeschlossen.** Der [Praxisnachweis](VERIFICATION.md#praxisprüfung-der-cache-korrekturen) ergänzt die lokalen Prüfungen um die Cache-Abrufe an beiden Bridges. Die Geräte- und Automationsfälle aus 18.2 bis 18.4 wurden lokal geprüft.

## Berichte und Versionsstand

Der Tagesbericht vom 22.12. erfasst die drei unten verlinkten Entwicklungsänderungen. Der Folgebericht bis 23.12.2026, 07:55 Uhr MEZ, meldet für neun Repositories keine neuen Übernahmen oder Veröffentlichungen. Er prüfte noch Build 2824. Der [Abgleich mit Build 2826](VERIFICATION.md#berichtsabgleich-auf-build-2826) berücksichtigt den seither ergänzten Listenempfang. Zigbee2MQTT `dev` blieb auf [`207afb2e`](https://github.com/Koenkk/zigbee2mqtt/commit/207afb2e78730bb7b12a9c126b76974f9f80bcb2). Auch [Herdsman 11.4.3](https://github.com/Koenkk/zigbee-herdsman/pull/2008) ist noch ein Vorschlag.

Die Tagesberichte vom 20. und 21.12. erfassten noch `62eabeff`. Der jüngste dieser beiden Berichte berücksichtigt neun Repositories bis zum 21.12. um 08:03 Uhr MEZ und bezieht sich auf Build 2766. Sein Hinweis zum Endpunkt-Cache ist mit [der Korrektur](https://github.com/Burki24/Zigbee2MQTT/commit/87c3bad6ff6ac6ef2659dc7fd57e3f9e4c9c1d27) und der Praxisprüfung auf [Build 2778](https://github.com/Burki24/Zigbee2MQTT/commit/2b4dc83375656853af184529e417a79d9a403e31) bearbeitet.

Der ergänzende [Abgleich seit dem Morgenbericht vom 21.12.](https://github.com/Koenkk/zigbee2mqtt/compare/62eabeff0240671ca6f56c4b0786bc71dad178d4...207afb2e78730bb7b12a9c126b76974f9f80bcb2) ergibt drei Änderungen. Auf die Gruppenänderungen [#34064](https://github.com/Koenkk/zigbee2mqtt/pull/34064) und [#34073](https://github.com/Koenkk/zigbee2mqtt/pull/34073) folgte die Einbindung von [Converter 26.145.0](https://github.com/Koenkk/zigbee-herdsman-converters/releases/tag/v26.145.0) durch [#34085](https://github.com/Koenkk/zigbee2mqtt/pull/34085). Damit ist das erste Startkriterium erfüllt. Die Versionsbezeichnung `2.14.4-dev` allein unterscheidet die beiden Stände nicht.

| Zigbee2MQTT | Paketdatei und aufgelöste Versionen | Herdsman | Converter |
|---|---|---|---|
| [Stabil 2.14.4](https://github.com/Koenkk/zigbee2mqtt/releases/tag/2.14.4) | [Paket](https://github.com/Koenkk/zigbee2mqtt/blob/2.14.4/package.json) · [Lockdatei](https://github.com/Koenkk/zigbee2mqtt/blob/2.14.4/pnpm-lock.yaml) | 11.3.0 | 26.139.0 |
| Bisheriges `dev` · `62eabeff` | [Paket](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/package.json) · [Lockdatei](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/pnpm-lock.yaml) | 11.4.2 | 26.144.0 |
| Neues `dev` · `207afb2e` | [Paket](https://github.com/Koenkk/zigbee2mqtt/blob/207afb2e78730bb7b12a9c126b76974f9f80bcb2/package.json) · [Lockdatei](https://github.com/Koenkk/zigbee2mqtt/blob/207afb2e78730bb7b12a9c126b76974f9f80bcb2/pnpm-lock.yaml) | 11.4.2 | 26.145.0 |

**18.10 · Stabile Abnahme noch offen.** [2.15.0](https://github.com/Koenkk/zigbee2mqtt/pull/33886) ist ein Release-Vorschlag. Bei Veröffentlichung der nächsten stabilen Version die endgültigen Paket- und Lockdateien erneut prüfen. Die Versionsmeldungen der beiden Bridges sind in 18.8 dokumentiert. Sie belegen keinen konkreten Git-Commit.

### Prüffälle für den Entwicklungsvergleich

**Entscheidungsregel.** Zuerst prüfen, ob sich die Änderung an der Schnittstelle zu Symcon auswirkt. Bei einem neuen Modell, einer zusätzlichen Messgröße oder weiteren Auswahlwerten genügt die vorhandene Verarbeitung, wenn sie den Wert, seine Bedeutung, die Darstellung und die zulässigen Aktionen korrekt übernimmt. In diesem Fall ist weder ein Modellzweig noch ein eigener Test pro Gerät vorgesehen. Die [lokale Gegenprobe mit einem unbekannten Modell](VERIFICATION.md#185--allgemeine-verarbeitung-von-exposes) zeigt auch den Unterschied zwischen Einzel- und Sammelaktualisierung.

| Befund | Konsequenz für 18.5 und 18.6 |
|---|---|
| Das Expose beschreibt Eigenschaft, Typ, Einheit, Wertebereich, Schrittweite, Auswahl, Endpunkt und Zugriff ausreichend. | Über die gemeinsame Verarbeitung abdecken. Beispiele sind [Ausfallzähler](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14213), [LED-Schalter](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14050) und [Zusatzlaufzeit in halben Sekunden](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14185). Die Schrittweite lässt sich direkt übernehmen. Die Kopplung der Zusatzlaufzeit an die Freigabe wurde in 18.6a getrennt geprüft. |
| Nur der Converter ändert sein internes Verhalten. | Änderungen an Geräteerkennung, Funkabfragen oder Wiederholungsfiltern nicht in Symcon nachbauen. Bei [TO-Q-SA1](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14221) und [Green Power](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14226) genügt der Abgleich der tatsächlich gelieferten Messungen bzw. Ereignisse. |
| Bestehende Automationen könnten ihre Bedeutung oder ihr Ziel ändern. | Dieselbe ID vor und nach dem Wechsel prüfen. Beispiele sind ein neuer Ventilbefehl anstelle bisheriger Heizoptionen bei [AVATTO](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14223), entfallene [Legrand-Aktionen](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14208) oder mehrdeutige Kanalnamen. Bestehende Schutzregeln prüfen. Fehlende Ereignisse weder erfinden noch auf andere Befehle umleiten. |
| Die Beschreibung reicht für die Verarbeitung nicht aus. | Beispielsweise bei TRV-Wochenplänen prüfen, ob einzelne Tage, Listen oder zusammenhängende Textblöcke gelesen und verlustfrei zurückgeschrieben werden können. Auch abweichende Einheiten, `null` als Löschsignal oder mehrteilige Befehle können eine besondere Behandlung erfordern. |

**Vorrang für eine gemeinsame Lösung.** Bei einem Verdacht den Fall mit neutralem Modell und denselben Exposes und Payloads wiederholen. Tritt der Fehler dort ebenfalls auf, zuerst die gemeinsame Verarbeitung prüfen. Eine gerätespezifische Ausnahme braucht ein reproduzierbares Fehlverhalten, das sich weder aus den Exposes noch aus einer allgemeinen Formatregel zuverlässig lösen lässt. Die Ausnahme auf die belegte Variante begrenzen und mit einem unveränderten Standardfall gegenprüfen. Vorhandene Schutzregeln für Bestandsinstallationen bleiben erhalten.

**Unabhängig von Geräte-Exposes** sind die Gruppen- und Szenenabläufe. Bei [unbekannten Mitgliedern](https://github.com/Koenkk/zigbee2mqtt/pull/34064), [Überblendzeiten](https://github.com/Koenkk/zigbee2mqtt/pull/34073) und [Szenenkopien](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14202) die gemeinsamen Befehls- und Cache-Wege prüfen.

**Weiter beobachten.** Der [Gruppencache #34070](https://github.com/Koenkk/zigbee2mqtt/pull/34070), [IKEA #14222](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14222), [IMOU #14219](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14219), [MINI-ZBDIM #14210](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14210) und [Atlantic #14224](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14224) sind noch offen. Beim [TS0601_switch_8](https://github.com/Koenkk/zigbee2mqtt/issues/34071) die gemeldeten zusätzlichen Kanalnamen bei Sammelbefehlen getrennt von YIJA untersuchen.

### Beobachtung ohne eigenen Entwicklungsauftrag

| Wiedervorlage | Prüfanlass und erwartetes Verhalten |
|---|---|
| 18.6 · Messwerte | [Aqara H2 EU, zusätzlich SP-P06E](https://github.com/Koenkk/zigbee2mqtt/issues/33521#issuecomment-7913809952) meldet laut Nutzerbericht fehlende Werte für Energie und Strom. Bei einer Converter-Änderung fehlende Felder, explizites `null`, echte Nullwerte und neue Messungen getrennt prüfen. Einheit, Skalierung und Zeitstempel abgleichen. |
| 18.6 · Reporting | Beim [Third Reality 3RSPE01044BZ](https://github.com/Koenkk/zigbee2mqtt/issues/31332#issuecomment-7913380822) wird weiterhin von unregelmäßiger Übermittlung berichtet. Konfigurierte Intervalle und tatsächlich empfangene Meldungen getrennt beurteilen. Keine automatische Neukonfiguration. |
| 18.6 · Schaltkanäle | Für [TS0601_switch_12](https://github.com/Koenkk/zigbee2mqtt/issues/34081) wird eine Impulsdauer gewünscht. Erst bei einem entsprechenden Expose Kanalzuordnung, Zeiteinheit und Schreibrechte gegen die [Mehrkanaltests](../tests/ChannelCompatibilityTest.php) prüfen. |
| 18.7 · Gruppenbefehle | Bei [`NWK_NO_ROUTE`](https://github.com/Koenkk/zigbee2mqtt/issues/32885#issuecomment-7912371176) MQTT-Versand, Funkfehler und gemeldeten Zustand auseinanderhalten. Keine erfundene Bestätigung und keine automatische Wiederholung eines Schaltbefehls. |

Diese Meldungen werden erst dann zu Prüffällen, wenn eine konkrete Auswirkung auf eine Variable, eine Aktion oder einen gemeinsamen Befehlsweg erkennbar ist.

## 18.1 bis 18.4 · Prüfauftrag und Ergebnis

Die folgenden Punkte dokumentieren den ursprünglichen Prüfauftrag vor der Übernahme von Converter 26.145.0. Der [aktuelle Versionsstand](#berichte-und-versionsstand) steht oben. Die [Ergebnisse](#abschluss-der-teilpakete-181-bis-184) und der [Prüfnachweis](VERIFICATION.md#vorprüfung-für-arbeitspaket-18) zeigen, welche Fälle lokal und welche im Betrieb geprüft wurden.

### 18.1 · Endpunkte und veraltete Cache-Daten · hohe Priorität

Der Bericht nennt einen möglichen Rückfall auf alte Endpunkte nach [Herdsman #2007](https://github.com/Koenkk/zigbee-herdsman/pull/2007). Seit Paket 17 vergleicht [Device](../Device/module.php) die Endpunkt-IDs mit dem bestätigten Bestand. Bei `SUCCESSFUL` übernimmt es auch leere Bindings und Reportings direkt. Der [separate Cache-Abruf](../libs/Configuration/DeviceFormHelper.php) konnte vor der Korrektur bei identischen IDs die neueren Details durch ältere Daten ersetzen. Die IDs allein belegen das Alter der Clusterlisten nicht.

1. [Bestehende Tests](../tests/DeviceCompatibilityTest.php) um zwei Fälle ergänzen. Ein Endpunkt entfällt vollständig oder dieselbe ID verliert einen Cluster, ein Binding oder ein Reporting. Alten und neuen Bridge-Stand in beiden Reihenfolgen mit Einzelabruf, Sammelabruf und späterer Cache-Aktualisierung kombinieren.
2. Fehlenden Interviewstatus älterer Extensions, unvollständiges Interview, Retain und Neustart separat prüfen. [Herdsman #1976](https://github.com/Koenkk/zigbee-herdsman/pull/1976) mit fehlendem, leerem und abweichendem Herstellercode vergleichen.
3. Bestehende Automationen müssen ihre IDs behalten. Kein veralteter Empfänger darf durch eine verspätete Meldung wieder freigegeben werden. Vor einer Korrektur den konkreten Datenweg und die Reihenfolge reproduzieren.

### 18.2 · Rollläden und Licht · hohe Priorität

- **SONOFF MINI-ZBRBS.** Der [Fehlerbericht zu invert_cover](https://github.com/Koenkk/zigbee2mqtt/issues/33281) beschreibt widersprüchliche Position und Fahrtrichtung. Rohmeldungen zu `position`, `moving` und `state` bei beiden Optionen mit der Symcon-Anzeige vergleichen. Den [damaligen Converter-Vorschlag](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14185) für `motor_reversal` und `manual_calibration_compensation_time` getrennt prüfen. Der damalige Entwurf erlaubt 0 bis 120 Sekunden in 0,5-Sekunden-Schritten. Keine doppelte Richtungsumkehr oder automatische Umleitung der bisherigen Aktion `calibration`.
- **Skydance WZ5_dim_2 / TS0505B.** [Neue Meldung #34080](https://github.com/Koenkk/zigbee2mqtt/issues/34080) nach der [Änderung der Farbdimmung](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13962). Für Ein, Aus und Helligkeit die tatsächlich gesendete Überblendzeit bei Gerät, Gruppe und Szene vergleichen. Firmware und Gerätevariante festhalten. Der Fehler wurde auch bei direktem MQTT-Versand gemeldet. Keine pauschale Sonderbehandlung für TS0505B.
- **SONOFF MINI-ZBDIM.** [Einschaltverzögerung](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14210) mit 0 und 0,5 Sekunden getrennt von [Dimmzeit und Firmwareverhalten](https://github.com/Koenkk/zigbee2mqtt/issues/33106#issuecomment-7905019972) behandeln. Der bisherige Praxisnachweis gilt für 0,5 Sekunden.

### 18.3 · Ereignisse und Mehrkanalgeräte

- [EnOcean #14226](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14226) und [Legrand ZLGP17/ZLGP18](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14226#issuecomment-7908635062) getrennt prüfen. Für Legrand wurde eine zweite Kopie nach rund 200 Sekunden gemeldet. Zwei echte gleiche Tastendrücke müssen weiterhin zwei Aktualisierungen auslösen. Keine allgemeine Zeitsperre in Symcon.
- [IKEA #14222](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14222) unterscheidet Tastenereignisse für Home Assistant. Die tatsächlich an Symcon gelieferten MQTT-Aktionen mit den Tests aus Paket 16 vergleichen. Keine zusätzliche Auslösung aus Beschreibungsdaten.
- [YIJA-M8-Pro #14160](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14160) sieht vier logische Kanäle auf Endpunkt 1 vor. Schalt-, Vorhang- und Dimmerfelder je Kanal sowie Szenen- und Gruppenaktionen isoliert prüfen. Ein Befehl für einen Kanal darf keinen anderen Kanal erreichen.

### 18.4 · Bestehende Automationen und Variablenwartung

- [AVATTO #14223](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14223) mit alten IDs für `boost_heating` und `scale_protection` prüfen. Die [Zugriffsprüfung](../tests/ConverterCompatibilityCases.php) erlaubt `state` nur mit SET-Recht. Nach Neustart und Rückwechsel bleiben entfallene Befehle auch für Skripte gesperrt.
- Bei [Tuya TO-Q-SA1 #14221](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14221) Energie und Momentanwerte getrennt beurteilen. Aktualisierungszeit, wiederholte MQTT-Werte und neue Messungen unterscheiden. Kein aktives Aufwecken des Zählers.
- Die ältere Spannungsvariable aus Paket 14 sowie `indicator_mode` beim MINI-ZB1GP und `calibration` beim MINI-ZBRBS aus [Paket 15](VERIFICATION.md#skriptbefehle-und-geänderte-exposes) zur Nutzungsprüfung vormerken. Keine automatische Löschung, Umleitung oder Änderung eigener Aktionen. Dynamische Skriptaufrufe bleiben bei der Referenzsuche möglicherweise unerkannt.

### Abschluss der Teilpakete 18.1 bis 18.4

- **18.1** Die Bridge schützt den laufenden Interviewstand vor erneut zugestellten gespeicherten Listen. Der Geräteabruf merkt sich den damaligen Cache-Eintrag als Prüfsumme. Der spätere Cache-Abruf übernimmt keine veralteten Details aus diesem Eintrag. Einzelheiten und Grenzen stehen im [Prüfnachweis](VERIFICATION.md#vorprüfung-für-arbeitspaket-18). Beim FP400 und SP 240 blieben Endpunkte, Bindings und Reporting nach erneuter Zustellung beider gespeicherten Listen unverändert. Die Auswirkung widersprüchlicher Altbestände wurde lokal geprüft.
- **18.2 und 18.3** Die geprüften Meldungen und Befehle wurden korrekt zugeordnet. Zusätzliche Tests sichern Überblendzeiten, Rollladenwerte, Tastendrücke und die zwölf YIJA-Kanalvariablen ab. Keine gerätespezifische Korrektur erforderlich.
- **18.4** Schreibschutz, Zeitstempel und Referenzen blieben in den lokalen Tests erhalten. Zur späteren Nutzungsprüfung vorgemerkte Variablen bleiben unverändert. Die Praxisprüfung der Cache-Korrekturen ergab keine geänderten Variablenzuordnungen.

## 18.5 bis 18.8 · Abnahmekriterien

| Schritt | Auslöser und Ergebnis |
|---|---|
| 18.5 · Versionsvergleich | Die [Änderungen des Converters](https://github.com/Koenkk/zigbee-herdsman-converters/compare/v26.144.0...v26.145.0) und von Zigbee2MQTT auf Änderungen am MQTT-Verhalten und an den bisherigen Variablen und Aktionen eingrenzen. Zur nächsten stabilen Version erneut abgleichen. |
| 18.6 · Geräte und Gruppen | Nur offene Auswirkungen aus 18.5 vertiefen. Bestehende IDs, Archivdaten, Benutzeraktionen und die getrennten Ereignisse „Aktualisiert“ und „Geändert“ erhalten. |
| 18.7 · Gesamtprüfung | [MQTT und Wiederverbindung](VERIFICATION.md#wiederverbindung-und-versionswechsel) für 2.14.4 und den geprüften Entwicklungsstand vergleichen. Den neuen stabilen Tag in 18.10 abgleichen. Namenskollisionen, Empfänger nach Umbenennung, Transaktionen, Teilfehler, Zeitüberschreitungen, verspätete Antworten, Retain, Watchdog, RAW-Scan und [Export](VERIFICATION.md#raw-export) prüfen. PHP- und JavaScript-Gesamtlauf, Stil, Syntax, JSON und beide Sprachfassungen abschließen. |
| 18.8 · Praxis und Abschluss | Nach dem Update zuerst Modulversion, beide Bridges, Extension und Gerätebestand lesen. Vorher und nachher Endpunkte, Reporting, Variablen und Aktionen vergleichen. Fehlende Hardware als Prüfgrenze festhalten. Produktive Schreibtests nur mit festgelegtem Ziel, Umfang, Freigabe und Rückstellung. |

**Ergebnisse 18.6a bis 18.6e**

- **18.6a.** Für eine vorgegebene Freigabe und Zusatzlaufzeit beide Werte gemeinsam senden. Keine automatische Ergänzung.
- **18.6b.** Verweise und Ereignisse bei geänderten oder entfallenen Eigenschaften geprüft. Keine automatische Umleitung.
- **18.6c.** Die [Aktualisierungstests](../tests/DeviceUpdateCases.php) sichern Einzelabruf, Sammelabruf, Neustart, Rückwechsel, eigene Darstellungen und Aktionen ab.
- **18.6d.** Die drei Altvariablen bleiben erhalten. Die Ganzzahl-Spannung verliert Nachkommastellen. Die manuelle Umstellung nach der Verwendungsprüfung ist unter 18.9 dokumentiert.
- **18.6e.** Der [Listenempfang](../Device/README.md#49-variablenverwaltung) nutzt die gültige MQTT-Liste einschließlich verschachtelter Objekte. Retain, Teilmeldungen und fehlende Positionen ersetzen den letzten gültigen JSON-Text nicht.
- **Abgrenzung.** Für Standardfelder, eindeutige Endpunkte, Messintervalle und reine [Gerätezuordnungen](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13916) ist aus diesem Vergleich keine weitere Einzelprüfung erforderlich. Die nachfolgenden Beobachtungen bleiben unabhängig davon vorgemerkt.

**Beobachtung ohne aktuellen Änderungsauftrag.** Der [Hinweis zum MINI-ZB2GS-L](https://github.com/Koenkk/zigbee2mqtt/issues/33361) zu häufigen Meldungen wurde am 22.12. geschlossen. Bei [SNZB-02D](https://github.com/Koenkk/zigbee2mqtt/issues/33885) und [ZBMINIL2](https://github.com/Koenkk/zigbee-OTA/issues/1397) betreffen die Meldungen Anlernen bzw. OTA. Der [Develco-Fall](https://github.com/Koenkk/zigbee2mqtt/issues/33255#issuecomment-7890352239) wurde nach erfolgreicher Prüfung auf 2.14.4 geschlossen. Daraus folgen derzeit weder automatische Firmwareupdates noch neue Filter im Modul. Der separate Zemismart-Schreibtest aus Paket 9 bleibt zurückgestellt.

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
4. Seit dem Bericht sind zwei weitere offene Vorschläge relevant. Bei [AVATTO TS0601_thermostat_14](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14223) vor Übernahme die neue Ventilaktion `state` und entfallende Aktionen `boost_heating` und `scale_protection` gegen bestehende Automationen prüfen. Bei [Tuya TO-Q-SA1](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14221) die Aktualität von Spannung, Strom und Leistung unabhängig vom Energiezähler bewerten. Zum damaligen Prüfzeitpunkt war die Ventilaktion noch gesperrt.

### Ergebnis und Wiedervorlage

Der [Prüfnachweis](VERIFICATION.md) erfasst die zwölf Änderungen, die lokale Absicherung und die Praxisgrenzen. Die Gruppenprüfung nach dem Update von Arbeitspaket 10 ist erfolgt. Die damalige Wiedervorlage betraf IMOU, Legrand, AVATTO und Tuya. Der Folgeauftrag zu AVATTO nach Veröffentlichung von Converter 26.145.0 gibt die Ventilaktion gemäß Expose frei. Ein aktives Aufwecken des Zählers bleibt außerhalb dieses Pakets.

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
