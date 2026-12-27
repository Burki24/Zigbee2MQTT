# Dokumentations- und Migrationsnachweis / Verification

Stand **27.12.2026**. Diese Datei dokumentiert Prüfungen und deren Grenzen.

**Aktueller Geltungsbereich.** Die [Regeln für Exposes und Bestandsvariablen](../tests/DeviceCompatibility.md) ersetzen ältere Modellprüfungen. Beschreibungen zu Firmwaregrenzen, zusätzlichen Enum-Werten, Kanalbeschränkungen, abgeleiteten Alarmen und modellgebundenen Listen gelten nur für die dort genannten früheren Stände. Hinweise zum Umstieg stehen in der [Gerätedokumentation](../Device/README.md#nach-einem-geräte--oder-converter-update).

**Current scope.** Earlier checks describe the builds tested at the time. The [migration guide](../Device/README.en.md#after-a-device-or-converter-update) explains how access, existing actions and contact reports now follow the device definition.

## 27.12.2026 · Einschaltverzögerung und Hive-Boost

Die [Gerätetests](../tests/DeviceUpdateCases.php) verwenden synthetische Definitionen und MQTT-Meldungen. Einzelabruf und Sammelabruf laufen mit dem lokalen Testclient.

- **SONOFF MINI-ZBDIM** – Der [Converter 26.147.0](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.147.0/src/devices/sonoff.ts#L13294-L13312) meldet den Rohwert 0 als `null`. Die frühere Annahme eines auf 0 abgesenkten Minimums trifft auf diese Version nicht zu. Geprüft werden unter anderem die Reihenfolge der Schreibvorgänge, unveränderte Zeitstempel bei ungültigen Werten, fehlende Felder, alte Definitionen, Eingabegrenzen und die Wiederherstellung des Status. Ein [separater Test](../tests/ConverterCommandCases.php) deckt weiterhin Definitionen ab, die 0 ausdrücklich zulassen.
- **Hive SLR1b und SLR2b** – [Zigbee2MQTT #34118](https://github.com/Koenkk/zigbee2mqtt/pull/34118) betrifft die Home-Assistant-Vorlage. Beim simulierten Wechsel von `off` über `emergency_heating` nach `auto` bleibt der letzte zugelassene Heizmodus während des Boosts stehen. Der Test dokumentiert diese Einschränkung. Er prüft auch die Ablehnung des nicht angebotenen Heizbefehls und die getrennte Verarbeitung von `system_mode_water`.

Vor einer Hive-Moduszuordnung die tatsächlichen Exposes aus `bridge/devices` und anonymisierte MQTT-Meldungen vor, während und nach einem nativen Boost vergleichen. Heizungs- und Warmwasserendpunkt trennen und jeweils Modus, `running_state`, `temperature_setpoint_hold` und die zugehörige Dauer berücksichtigen, soweit gemeldet.

## 27.12.2026 · Zusammengesetzte Befehle und Helligkeit

Die [Regressionstests](../tests/CompositeCommandCases.php) verwenden den lokalen Testclient und synthetische Definitionen auf Basis von Build 2842. Der Testclient zeichnet die erzeugten MQTT-Nachrichten im Speicher auf. Kein Versand an Geräte und keine Prüfung in einer laufenden Symcon-Instanz.

- Die [ausgelieferte ZB-ZL01-Definition](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.139.0/src/devices/easyiot.ts#L1674-L1698) enthält einen SET-Befehl ohne Parameter. Ein ausdrücklich leeres Objekt bleibt beim Versand erhalten. Ein fehlendes Feldschema, eine leere Liste und eine unbestätigte Löschung werden abgewiesen.
- Für [temporäre Zugänge](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14274) und [Tastenfelder](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14283) prüfen die Tests vollständige Aufträge, Formulardaten, maskierte Debugausgaben, Transaktionsreihenfolge und eine geänderte Definition während der Probe. Die Regeln gelten je Befehlsformat. Die Zahl der Teilfelder allein sagt nichts über Pflichtfelder aus.
- Die [eigenständige Displayhelligkeit](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14284) durchläuft alle Stufen von 0 bis 8. Weitere Fälle prüfen halbe Schritte, entzogenen Schreibzugriff, eigene Aktionen, den Wechsel zur Lichtfunktion und die erneute Anwendung nach einem Neustart.
- 14 gezielte Tests mit 310 Assertions. Gesamtlauf unter PHP 8.5.10 und PHPUnit 10.5.63 mit 1.403 Tests und 18.127 Assertions sowie 124 JavaScript-Tests bestanden. Die genannten drei PRs waren im Prüfstand offen.

## Arbeitspaket 19 · Bereichsmasken des FP400

**Stand 21.12.2026.** Die Umsetzung begann auf Modul 7.0 Build 2780. Die [Praxisprüfung der beiden Übersichten](#praxisprüfung-der-beiden-übersichten) ist mit Build 2794 und Extension 6.19 für Zigbee2MQTT 2.x abgeschlossen. Die Extension 6.12 für 1.x bleibt unverändert. Der [Arbeitsplan](WORK_PLAN.md) führt die verbleibende Praxisprüfung der Sicherungen getrennt.

### 19.1 bis 19.4 · Masken und Schreibschutz

Der [Converter 26.144.0](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/lib/lumi.ts#L2968-L3025) ordnet drei unterschiedliche Attribute des Clusters `aqaraFp400Config` dem Endpunkt 1 zu. Jede Maske umfasst 20 Zeilen mit je 16 Zellen. Die erste Zeile liegt am Sensor. Das höchstwertige Bit steht in der Übertragung zuerst. Raster und Koordinatenumrechnung entsprechen den nummerierten Gerätezonen.

| MQTT-Feld | Attribut | Wirkung gesetzter Bits |
|---|---|---|
| `entry_exit_mask_hex` | `entryExitRegion` | Schnellere Erfassung beim Betreten und Verlassen |
| `interference_mask_hex` | `interferenceRegion` | Bewegung ignorieren |
| `edge_mask_hex` | `monitoringRegion` | Aus der Erkennung ausschließen |

Die [Extension](../libs/IPSymconExtension2.js) fragt bei `areas: true` die drei Attribute einzeln nach der Zonenliste ab und ergänzt wie der Converter fehlende Endbytes eines übermittelten Bytepuffers mit Nullen. Fehlende Attribute, falsche Typen und mehr als 40 Bytes verhindern die erweiterte Antwort. Jede Maske hat nach der Umwandlung genau 80 Hex-Zeichen. Eine vollständig leere Maske ist zulässig. Der bisherige Direktabruf ohne Zusatzfeld bleibt bei einer einzelnen Zonenabfrage.

Die [Geräteinstanz](../Device/Helper/FP400ZoneDevice.php) prüft Gerätezuordnung, Exposes, Transaktion und vollständige Daten. Der Editor vergleicht vor jeder manuellen Übertragung den neu gelesenen Stand aller drei Masken mit dem Entwurf. Nach dem einzelnen Schreibbefehl prüft er beim nächsten Timerlauf über die Extension die erwartete Änderung, die übrigen Masken und die Zonenliste. Ein Empfang auf dem gewöhnlichen Statustopic bestätigt keinen Maskenauftrag. Die Abfragen erfolgen nacheinander. Eine gleichzeitige externe Änderung während des Schreibens kann die Nachprüfung erkennen, aber nicht verhindern. Es gibt keinen automatischen zweiten Schreibversuch.

### 19.5 bis 19.7 · Sicherung, Vergleich und lokale Regression

- Format 1 bleibt Standard. Der Editor importiert und vergleicht alte Dateien ohne Maskenanforderung. Eine Auswahl für eine Bereichsmaske in einem Auftrag zu Format 1 wird abgewiesen. Frühere Modulstände unterstützen nur Format 1.
- Format 2 enthält zusätzlich genau die drei Masken. Die Reihenfolge der Felder an der Instanzgrenze wird für die interne Revision vereinheitlicht. Die Dateiprüfsumme umfasst alle Masken. Ein Fehler erzeugt keine Teilsicherung. Bei älteren Extensions bleibt eine übereinstimmende, bereits bestätigte Zonenliste gültig.
- [PHP-Tests](../tests/FP400AreaBackupCases.php) prüfen unter anderem gemischte Aufträge, das Leeren nach Bestätigung, Änderungen an abgewählten Masken, fehlerhafte Importe und mehrere aufeinanderfolgende Übertragungen. [Weitere Tests](../tests/FP400ZoneEditorTest.php) sichern abweichende Exposes, Retain, verspätete Antworten, Konfigurationswechsel und Timeouts ab.
- Die [Editorprüfungen](../tests/FP400ZoneEditorTest.cjs) verwenden synthetische Daten. Lokale Chromium-Prüfungen in Deutsch und Englisch umfassten Breiten von 320 bis 1366 Pixeln, Scrollen mit Mausrad, Tastaturbedienung, Raum- und Sensoransicht, Überlagerung, Vorschau, Vergleich und Bestätigung beim Leeren. Die Sammelauswahl im Vergleich betrifft nur nummerierte Zonen.
- Gesamtlauf mit 1.289 PHP-Tests und 15.891 Assertions sowie 104 JavaScript-Tests bestanden. PHP- und JavaScript-Syntax, PHP CS Fixer mit der StylePHP-Konfiguration und JSON-Prüfung bestanden.

### 19.8 · Praxisprüfung vor dem Update

Symcon 10.0, Modul 7.0 Build 2778 und Extension 6.18 auf beiden aktiven Bridges. Die Zuordnung zwischen Editor, Gerät und Bridge wurde geprüft. Alle drei Masken lagen bereits als Textvariablen vor. Pro Maske wurde genau eine reguläre `/get`-Abfrage gesendet. Die Werte blieben bei jeweils 80 Nullen. Auch andere Masken erhielten denselben Aktualisierungszeitpunkt. Der Zeitstempel allein belegt daher keine Einzelantwort des Sensors.

Mit Build 2778 gab es weder Sensoränderungen noch eine Installation. Die erweiterte Direktabfrage und die Kachel wurden nach dem Update geprüft. Die automatisierten Schreib- und Wiederherstellungstests für Masken verwendeten einen simulierten Sensor.

### 19.8 · Ergänzende Prüfung nach dem Update

Mit Modul 7.0 Build 2782 und Extension 6.19 auf der zugeordneten Bridge enthielt die zuletzt abgeschlossene direkte Antwort sowohl die Gerätezonen als auch alle drei Bereichsmasken. Die Revisionen stimmten mit den angezeigten Daten überein. Die gemeldeten Zellzahlen und die Überlagerung waren in der bereitgestellten Editoransicht nachvollziehbar. Die Prüfung dieses Ergebnisses löste keinen Schreibbefehl aus. Der spätere Sicherungsvergleich ist unter 19.8 dokumentiert.

### Gesamtansicht für Gerätezonen und Bereiche

Die [Übersicht](../FP400ZoneEditor/README.md#zonen-und-bereiche-gemeinsam-anzeigen) setzt eine gemeinsame Direktantwort mit passenden Revisionen voraus. Eine abweichende Zonenmeldung sperrt die kombinierte Anzeige bis zur erneuten Abfrage. Lokale Regression mit 1.290 PHP-Tests und 106 JavaScript-Tests bestanden. Im lokalen Chromium-Test mit synthetischen Daten wurden acht Gerätezonen und drei Masken bei 320, 740, 1050 und 1820 Pixeln Fensterbreite geprüft. Die Ebenenauswahl per Leertaste und der Wechsel zwischen gedrehter Raumansicht und Sensorraster lösten keine Aufträge aus. Mausradtests erreichten auf kleinen Geräten das Seitenende, bei begrenzter Höhe das Ende der Ebenenliste und jeweils wieder den Anfang.

**Erweiterung um Softwarezonen**. Die Übersicht übernimmt separat gelesene Rechtecke aus Zigbee2MQTT. Die Regression prüft die Umrechnung auf gedrehten Achsen, anteilige Randzellen, reine Kantenberührung, wechselnde Listenpositionen sowie fehlende, leere und fehlerhafte Listen. Im lokalen Chromium-Test mit acht Gerätezonen, zwei Softwarezonen und drei Masken blieben bei allen vier Fensterbreiten die Ebenen per Tastatur und Mausrad erreichbar. Nur die ausdrückliche Softwareabfrage löste den zugehörigen Leseauftrag aus. Nach einem simulierten Lesefehler blieben die Gerätezonen und Masken sichtbar. Eine erneute erfolgreiche Abfrage blendete die Rechtecke wieder ein. 1.290 PHP-Tests und 110 JavaScript-Tests bestanden.

**Kachelprüfung und Menüführung**. Die statische Vorschau von Modul 7.0 Build 2784 mit Extension 6.19 zeigte die zuvor gemeinsam eingelesenen Gerätezonen und Masken. Die Ebenenauswahl, der Wechsel zwischen Raumansicht und Sensorraster sowie das Scrollen funktionierten. Die ausgelieferte Kachel enthielt noch keine Softwareebenen oder Schraffuren. Es gab keine neue Geräteabfrage und keinen Test des Live-Transports.

Lokal trennt **Ansichten** die Bearbeitung von der Übersicht. In der Testkachel mit synthetischen Daten wurden der Wechsel aus der Software- und Maskenbearbeitung, die Schraffur beim Umschalten einer Softwarezone und die Bedienung bei 320 und 980 Pixeln Breite geprüft. Regressionstests sichern die Auswahl des vorherigen Zonentyps, die Sperre bei Entwürfen und laufenden Abfragen sowie die getrennten Leseaufträge ab.

**Softwarezonen + Bereiche**. Die separate Ansicht verwendet die bestätigten Masken und lässt Gerätezonen bei Legende, Beschriftung und Schraffur aus. Regressionstests prüfen die getrennten Abrufe, eine fehlende Gerätezonenliste und die weiterhin erforderliche gemeinsame Direktantwort in der Gesamtansicht. Die lokale Testkachel mit zwei Softwarezonen und drei Masken wurde bei 320 und 980 Pixeln Breite auf Menüführung, Ebenenauswahl, Bedienung per Tastatur und Mausrad sowie den Wechsel zum Sensorraster und zurück zur Konfigurationsansicht geprüft.

**Schraffuren für Störquellen und Randbereiche**. Beide Übersichten wurden mit synthetischen Zonen und Masken geprüft. Die Tests unterscheiden die Farben und Richtungen der Schraffuren, prüfen die Schnittfläche innerhalb einzelner Rasterzellen und das Ausblenden von Zonen und Masken. In der Konfigurationsansicht bleiben die bisherigen Symbole erhalten. Die lokale Browserprüfung umfasste Raumansicht, Sensorraster, Kreuzmuster, Legende, Tastatur und Mausrad bei 320, 980 und 1150 Pixeln Fensterbreite.

**Automatische Zonenbeschriftung**. Die Regressionstests prüfen die Position der gesamten Beschriftung einschließlich Kontur in beiden Übersichten. Abgedeckt sind ein- und ausgeblendete Störquellen, kleine und überlappende Zonen, Aussparungen im Geräteraster sowie gedrehte und angeschnittene Grundrisse. Die lokale Browserprüfung mit synthetischen Zonen umfasste Raumansicht und Sensorraster, den Ebenenwechsel sowie die Erreichbarkeit der Legende bei 320 und 1060 Pixeln Fensterbreite. Beim abschließenden lokalen Lauf vor dem Update bestanden alle 1.290 PHP-Tests mit 15.898 Assertions und alle 123 JavaScript-Tests. Die Stil-, Syntax-, JSON- und Dokumentationsprüfungen waren erfolgreich.

### Praxisprüfung der beiden Übersichten

**19.8 · Abschluss der Anzeigeprüfung am 21.12.2026.** Auf dem Produktivsystem wurden [Build 2794](https://github.com/Burki24/Zigbee2MQTT/commit/3fc2e79775d63fb4f1353c375656936de5aecc9b) und Extension 6.19 auf der über MQTT-Client und Basistopic zugeordneten Bridge bestätigt. Der installierte Editor las einmal die Gerätezonen mit allen drei Masken und separat einmal die Softwarezonen aus Zigbee2MQTT ein. Die gemeinsame Direktantwort stimmte mit den Revisionen für Zonen und Masken überein. Beide Ergebnisse blieben eingelesen. Es war kein Auftrag mehr offen.

| Prüfung in der statischen Vorschau der installierten Kachel | Ergebnis |
|---|---|
| **Zonen + Bereiche** | Die Nummer der Gerätezone blieb gut lesbar. Die Beschriftung der Softwarezone wich der orange schraffierten Schnittfläche aus. Beide Nummern blieben innerhalb der jeweiligen Zone. |
| **Softwarezonen + Bereiche** | Die Gerätezone entfiel in Grafik und Legende. Bei ausgeblendeten Störquellen stand die Beschriftung mittig im Rechteck. Nach dem Einblenden blieb die Schraffur frei. |
| Raumansicht und Sensorraster | In beiden Übersichten wurden alle Kombinationen mit sichtbaren und ausgeblendeten Störquellen geprüft. Schrift und weiße Kontur blieben vollständig im Rechteck. Der vormals überstehende Schriftzug trat nicht mehr auf. |
| Bedienung und Diagnose | In der Gesamtansicht erreichte das Mausrad das Ende und wieder den Anfang der Ebenenliste. In der separaten Ansicht war die Liste vollständig sichtbar. Keine Warnungen oder Fehler in der Browserkonsole. |

**Prüfgrenzen.** Die beiden Leseaufträge liefen über das installierte Modul. Die statische Vorschau belegt Darstellung und lokale Bedienung, keine laufenden Live-Aktualisierungen. Die Anzeigeprüfung änderte weder Sensorzonen noch Masken oder Automationen. Die Prüfung mit mehreren überlappenden Softwarezonen und gekreuzten Schraffuren erfolgte lokal mit synthetischen Daten.

### 19.8 · Sicherungen mit und ohne Bereichsmasken

Mit Build 2824 und Extension 6.19 erzeugte der installierte Editor eine Sicherung im Format 2. Die Datei blieb gespeichert. Die Prüfung nach erneutem Einlesen bestätigte die Prüfsumme und Gerätezuordnung. Eine zweite, unabhängige Direktabfrage ergab keine Unterschiede bei Zonenmaske, Aktivierung, Namen, Montage, Ein- und Ausgängen, Störquellen oder ausgeschlossenem Rand.

Zwei vorhandene gültige Sicherungen im Format 1 wurden mit derselben frischen Antwort durch den installierten Vergleichscode geprüft. Beide lieferten ausschließlich Zonenzeilen. Für diese Gegenprobe wurde die Auswahl zur Wiederherstellung nur im Arbeitsspeicher aufgefangen. Der Vergleich im Editor blieb unverändert. Softwarezonen gehören zu keinem der beiden Formate. Kein Schreibbefehl an den Sensor. Die reale Wiederherstellung von Masken war nicht Gegenstand der Prüfung.

## Vorprüfung für Arbeitspaket 18

**Teilpakete 18.1 bis 18.4 · 21.12.2026 · Basis 7.0 Build 2776**. Der [Arbeitsplan](WORK_PLAN.md) unterscheidet den installierbaren Entwicklungsstand von offenen Upstream-Vorschlägen. Die folgenden Tests verwenden lokale Symcon- und MQTT-Testinstanzen mit synthetischen Definitionen. Die [ergänzende Praxisprüfung auf Build 2778](#praxisprüfung-der-cache-korrekturen) ist separat dokumentiert.

### 18.1 · Welche Endpunktdaten Vorrang haben

Bei einer erfolgreichen Extension-Antwort mit unveränderter Endpunktnummer konnten gelöschte Cluster, Bindings und Reportings beim nächsten Klick auf **Endpoint-Daten aktualisieren** wieder erscheinen. Zusätzlich konnte ein nachträglich zugestellter MQTT-Bestand mit Retain-Flag einen entfernten Endpunkt oder ein gesperrtes Gerät wieder für Befehle freigeben. Alle neun ursprünglichen Fälle in [DeviceUpdateCases](../tests/DeviceUpdateCases.php) schlugen vor der Korrektur fehl. Weitere Fehlernachweise betreffen die Reihenfolge der Objektfelder und die erste gespeicherte Liste nach einer bereits bestätigten Extension-Antwort.

| Prüfablauf | Erwartetes und beobachtetes Verhalten |
|---|---|
| Endpunkt entfällt, Extension oder Bridge zuerst | Einzel- und Sammelabruf lehnen widersprüchliche ID-Listen ab. Bei Übereinstimmung gilt die neue Liste. Ein späterer Retain-Versand innerhalb derselben Verbindung gibt den entfernten Endpunkt nicht wieder frei. |
| ID bleibt gleich, Details entfallen | Nach erfolgreicher Extension-Antwort bleibt der neue Stand auch nach einem Neustart der Geräteinstanz erhalten. Eine andere Reihenfolge von JSON-Objektfeldern zählt nicht als Änderung. |
| Erste gespeicherte Geräteliste nach der Extension-Antwort | Die Bridge kann sich initialisieren. Der manuelle Cache-Abruf überschreibt die bestätigten Details nicht. Eine geänderte Live-Liste kann anschließend übernommen werden. |
| Unvollständiges Interview oder fehlender Status | Laufende und fehlgeschlagene Interviews bleiben gesperrt. Ältere Definitionen ohne Interviewstatus nutzen weiterhin die bisherige Ergänzung aus dem Cache. |
| Reporting und [Herstellercodes](../tests/DevicesTest.php) | Fehlende und auf `null` gesetzte Codes in beiden Schreibweisen werden bei sonst gleichen Zeilen zusammengefasst. Null als Zahl, abweichende Codes, Intervalle und Endpunkte bleiben getrennt. Die Rohdaten bleiben erhalten. |

**Speicherung.** Das neue Geräteattribut `EndpointCacheBaseline` startet leer. Es enthält nach erfolgreichem Abruf den Zuordnungskontext und eine Prüfsumme des zu diesem Zeitpunkt vorliegenden Bridge-Eintrags. Eine geänderte, passende Live-Liste löst die Sperre beim Cache-Abruf. Ein später neu angelegtes identisches Binding kann so wieder erscheinen. Es gibt keine zweite persistente Kopie der Endpunktlisten und keinen zusätzlichen MQTT-Auftrag. Für vorhandene Geräte wird der Vergleichsstand beim nächsten erfolgreichen Geräteabruf aufgebaut.

**Grenze der Reihenfolge.** Der [Verbindungstest](../tests/MQTTReconnectTest.php) prüft den Vorrang einer Live-Liste mit Interviewdaten, ein ausdrückliches `[]` und die Initialisierung nach Wiederverbindung. In der Bridge ist dieser Vorrang an die aktuelle Verbindung und das Basistopic gebunden. Die Herkunft gespeicherter Listen ist im Snapshot optional an `devices.retained` erkennbar. Ohne Versionszähler des Absenders kann das Modul zwei unterschiedliche reguläre Listen nur in Empfangsreihenfolge auswerten. Ein Wechsel der Verbindung belegt für sich keine Aktualität.

### 18.2 · Rollläden und Licht

- **MINI-ZBRBS.** Die Symcon-Variablen übernehmen gemeldete Position, Bewegung und Zustand bei beiden Werten von `invert_cover`. Die Befehle OPEN, CLOSE und STOP bleiben unverändert. Der Entwurf für `motor_reversal` und die Zusatzlaufzeit wurde mit 0, 0,5, 119,5 und 120 Sekunden geprüft. Keine zweite Invertierung im Modul. Die tatsächliche Motordrehrichtung bleibt eine Hardwarefrage.
- **WZ5_dim_2 / TS0505B.** Der [Gerätebericht](https://github.com/Koenkk/zigbee2mqtt/issues/34080) betrifft die Variante `_TZB210_3zfp8mki` im RGB+CCW-Modus. Eine Gerätefirmware ist dort nicht ausgewiesen. Für Ein, Aus und Helligkeit bleiben 0, 0,5 und 3 Sekunden in Geräte- und [Gruppenbefehlen](../tests/GroupTest.php) erhalten. Der [Szenentest](../tests/BridgeTest.php) prüft die Zeit beim Anlegen und die reine Szenen-ID beim Abruf. Der Test endet beim gesendeten Auftrag. Über das reale Dimmverhalten entscheidet auch der Converter.
- **MINI-ZBDIM.** Die Testdefinition mit erweitertem Wertebereich nimmt 0 und 0,5 Sekunden als Einschaltverzögerung an. `dimmer_transition_time` bleibt unabhängig. Die reale Verfügbarkeit von null Sekunden bleibt für 18.6 vorgemerkt.

### 18.3 · Tasten und Kanäle

[Neue Fälle](../tests/DeviceUpdateCases.php) und [bestehende Ereignistests](../tests/ConverterCompatibilityCases.php) prüfen Legrand, EnOcean und IKEA. Jede zugestellte Aktion aktualisiert die Variable genau einmal. Eine identische Wiederholung lässt den Änderungszeitpunkt unverändert. Der Test simuliert den Zeitabstand über die Variablenzeitpunkte. Eine verspätete Funkkopie lässt sich allein am MQTT-Aktionswert nicht von einer weiteren Betätigung unterscheiden. Es gibt keinen Zeitfilter. Beschreibungsdaten und eine Aktualisierung der Definition lösen keine zusätzlichen Tastenaktionen aus.

Beim YIJA-M8-Pro teilen vier logische Kanäle den Endpunkt 1. Zwölf Variablen für Schalter, Vorhänge und Dimmer erhielten unterschiedliche IDs. Jede getestete Aktion sendete ausschließlich die zugehörige Eigenschaft. Szenen- und Gruppentasten erzeugten einzelne Ereignisse ohne Schaltbefehl.

### 18.4 · Bestehende Automationen

Im damaligen Test blieb der inzwischen abgelöste pauschale AVATTO-Schreibschutz nach Neustart und Rückwechsel wirksam. Die eigene Aktion der alten Boost-Variable blieb zugeordnet. Beim TO-Q-SA1 veränderte eine reine Energiemeldung keinen Aktualisierungszeitpunkt der drei Momentanwerte. Erneut übermittelte identische Messwerte aktualisierten die Zeitpunkte ohne Wertänderung.

Die Wartungstests erhalten eine referenzierte Ganzzahlvariable für Spannung und die bisherigen Variablen für `indicator_mode` und `calibration` einschließlich eigener Aktionen. Die produktive Nutzung dieser Altvariablen bleibt vor einer individuellen Bereinigung zu klären. Der lokale Test enthält keine Aussage über dynamische Verweise in Benutzerskripten.

### Lokale Abschlussprüfung

25 neue Testfälle und ein erweiterter Reporting-Test. Der gezielte Lauf bestand mit 127 Tests und 1.848 Assertions. Im Gesamtlauf bestanden 1.273 PHP-Tests mit 15.624 Assertions und 90 JavaScript-Tests. Die Strukturprüfung ist im PHP-Lauf enthalten. PHP CS Fixer, Syntax, JSON und Dokumentationsprüfung bestanden. Es gab keine Änderung an der Extension oder an Kacheln. Die Darstellung im Client und das physische Geräteverhalten lagen außerhalb des lokalen Prüfumfangs.

### Praxisprüfung der Cache-Korrekturen

**21.12.2026 · 15:07 bis 15:11 Uhr MEZ**. Beide Bridges waren online. Geprüft wurden Symcon 10.0, Modul 7.0 Build 2778, Extension 6.18 auf beiden Bridges, Zigbee2MQTT 2.14.4-dev, Herdsman 11.4.2 und Converter 26.144.0. Die Prüfsummen der zehn geprüften Dateien stimmten mit dem [Entwicklungsstand](https://github.com/Burki24/Zigbee2MQTT/commit/2b4dc83375656853af184529e417a79d9a403e31) überein.

Je Gerät wurde einmal **Geräteinformationen aktualisieren** über die Extension und zweimal **Endpoint-Daten aktualisieren** aus dem lokalen Bridge-Cache ausgeführt. Zwischen den Cache-Abrufen wurde je MQTT-Client das genaue Topic `bridge/devices` unter dem zugehörigen Basistopic zusätzlich abonniert und wieder abgemeldet. Beide An- und Abmeldungen wurden bestätigt. Die Sammelabonnements und die Client-Konfigurationen blieben unverändert.

| Netz | Gerät | Endpunkte | Clusterzuordnungen | Bindings | Reporting-Zeilen roh / Anzeige |
|---|---|---:|---:|---:|---:|
| 1 | FP400 | 10 | 46 | 8 | 5 / 5 |
| 2 | SP 240 | 2 | 13 | 3 | 10 / 6 |

Die Empfangszeiten der Bestände wechselten auf 15:09:56 und 15:09:57 Uhr. Beide Snapshots wiesen die erneute Zustellung mit `devices.retained = true` aus. Die Inhalte der Rohdaten und der kompakten Gerätelisten blieben gleich. Die Formularlisten für Endpunkte, Bindings und Reporting stimmten vor und nach jedem Schritt überein. Alle 59 Clusterzuordnungen passten nach dem Abgleich von Namen und IDs. Beim SP 240 fasste die Anzeige vier identische Wiederholungen zusammen. Wirkleistung und Spannung blieben getrennt.

Von 174 gespeicherten Interviewzuständen waren 173 erfolgreich (95 von 95 und 78 von 79). Der bekannte Eintrag mit fehlgeschlagenem Interview hatte weiterhin keine zugeordnete Instanz, Gruppenmitgliedschaft oder bestätigten Endpunkte. Alle 19 Mitgliedschaften der neun Gruppen waren gültig. Die 166 Geräte- und neun Gruppeninstanzen blieben aktiv. Bei 2.745 Variablen blieben IDs, Idents, Typen, Modulaktionen und eigene Aktionen unverändert. Die beteiligten Modulinstanzen meldeten während der Abrufe keine Warnungen oder Fehler.

**Aussagegrenze.** Die Prüfung belegt die Stabilität bei inhaltsgleicher erneuter Zustellung anhand der Bridge-Bestände und Formularwerte. Das interne Vergleichsattribut wurde nicht direkt ausgelesen. Der Datenverkehrszähler blieb deaktiviert. Widersprüchliche Altstände, Vorrang einer Live-Liste und Neustarts wurden ausschließlich lokal geprüft. Es gab keine neuen Geräteinterviews, Schaltbefehle oder Änderungen an Bindings und Zonen.

**Abschluss.** 18.1 bis 18.4 sind für den geprüften Stand abgeschlossen. Für 18.5 bis 18.8 gelten die [Abnahmekriterien im Arbeitsplan](WORK_PLAN.md#185-bis-188--abnahmekriterien).

### 18.5 · Allgemeine Verarbeitung von Exposes

**Erste lokale Prüfung am 22.12.2026 · Build 2794.** Die [Registrierung](../libs/ModulHelper/ExposeVariableRegistrationHelper.php) wertet einzelne Merkmale und gruppierte Funktionen aus. Sie verwendet unter anderem Typ, Einheit, Schrittweite, Auswahlwerte und das Schreibrecht. Der [Variablenkatalog](../libs/Configuration/VariableCatalogHelper.php) berücksichtigt Filter und die Entscheidung, eine Variable zu deaktivieren oder zu löschen. Das Vorhandensein eines Exposes erzwingt daher keine Neuanlage. Empfangene Werte durchlaufen zusätzlich die [Payload-Verarbeitung](../libs/ModulHelper/PayloadProcessingHelper.php). Beispielsweise wird ein gewöhnliches `null` übersprungen. Nur bei entsprechender fachlicher Bedeutung ist eine abweichende Auswertung erforderlich.

**Gegenprobe ohne bekanntes Gerätemodell.** Zwei einmalige lokale Proben nutzten die Testumgebung aus [DeviceCompatibilityTest](../tests/DeviceCompatibilityTest.php) mit synthetischen Exposes nach dem Muster von [Converter 26.145.0](https://github.com/Koenkk/zigbee-herdsman-converters/releases/tag/v26.145.0). Die erste Probe verwendete die Einzelaktualisierung, die zweite zusätzlich den Sammelweg der Bridge und einen neutralen Namen für die Auswahlvariable.

- Sieben ergänzte Eigenschaften wurden angelegt. Eine bereits vorhandene Messvariable behielt ID und Wert. `power_outage_count`, `battery_voltage` in V und `voltage` in mV blieben ohne Schreibaktion. 3,12 V blieben 3,12 V und 3.020 mV ergaben 3,02 V.
- `motion_led` und `motor_reversal` übernahmen die deklarierten Schaltwerte. Die Zusatzlaufzeit verarbeitete 0,5 Sekunden und übermittelte 119,5 Sekunden an den simulierten MQTT-Client. Der Wechsel zwischen Lese- und Schreibrechten bei der Einzelaktualisierung erhielt die Variablen-ID.
- Beim Wechsel von drei auf fünf Auswahlwerte blieb die vorhandene Darstellung nach **Instanzen aktualisieren** bei drei Einträgen. Der [Sammelabruf](../Device/module.php) schützt bereits vorhandene Variablen über die [Registrierungsfunktionen](../libs/ModulHelper/VariableRuntimeHelper.php). **Geräteinformationen aktualisieren** am Gerät übernahm alle fünf Einträge mit unveränderter ID. Eine separate Probe mit der passenden [Philips-SML002-Definition](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14228) bestätigte das Verhalten für `motion_sensitivity` mit acht Assertions.

**Ergebnis und Grenze.** Die beiden herstellerneutralen Abschlussproben bestanden mit 58 bzw. 61 Assertions. Außerdem bestanden 226 Kompatibilitätstests und 21 ausgewählte [Gerätetests](../tests/DevicesTest.php). Für diese Beispiele ist keine neue Modellspezialisierung erforderlich. Die Proben belegen das Verhalten des Moduls mit nachgebildeten Daten. Der vollständige Versionsvergleich, reale Funkmeldungen und eine Prüfung am Produktivsystem waren nicht Teil dieser Gegenprobe.

### 18.5 · Ergebnis des Entwicklungsvergleichs

**22.12.2026 · Modul 7.0 Build 2794 · Extension 6.19 für Zigbee2MQTT 2.x.** Der [Vergleich in Zigbee2MQTT](https://github.com/Koenkk/zigbee2mqtt/compare/62eabeff0240671ca6f56c4b0786bc71dad178d4...207afb2e78730bb7b12a9c126b76974f9f80bcb2) umfasst drei Commits in sechs Dateien. Die [Paketdatei](https://github.com/Koenkk/zigbee2mqtt/blob/207afb2e78730bb7b12a9c126b76974f9f80bcb2/package.json) und [Lockdatei](https://github.com/Koenkk/zigbee2mqtt/blob/207afb2e78730bb7b12a9c126b76974f9f80bcb2/pnpm-lock.yaml) bestätigen den Wechsel von Converter 26.144.0 auf 26.145.0 bei unverändertem Herdsman 11.4.2. Der [Converter-Vergleich](https://github.com/Koenkk/zigbee-herdsman-converters/compare/5102e1c4e52e985577973072b90102a693824cf3...ceb3f3a64175e08df0bda517618f9085130ad45b) umfasst 29 Commits in 35 Dateien einschließlich Tests und Release-Metadaten. Für ausgewählte Fälle wurden zusätzlich die veröffentlichten npm-Pakete beider Versionen anhand ihrer Paketprüfsummen geprüft und die ausgelieferten Definitionen gelesen.

**Durch die allgemeine Verarbeitung abgedeckt**

| Änderung | Befund für Symcon |
|---|---|
| Neue Gerätezuordnungen und Standardmerkmale | Die [neuen Definitionen](https://github.com/Koenkk/zigbee-herdsman-converters/releases/tag/v26.145.0) nutzen u. a. Messwerte, Zähler, Text, Schalter und Aufzählungen. Für auslesbare oder schreibbare Standardfelder genügen Typ, Einheit, Zugriff und Endpunkt. Aus einer Gerätezuordnung allein folgt keine neue Modulaktion. Die Bildübertragung der ZBee-Displays ist kein reguläres Expose der geprüften Definition. |
| Wertebereiche und Auswahllisten | Die Obergrenze für den DEVI-Sollwert stieg von 30 auf 35 °C bei 0,5 °C Schrittweite. Wie bei der erweiterten Philips-Auswahl blieb die bestehende Darstellung beim Sammelabruf erhalten. Nach der Einzelaktualisierung zeigte dieselbe Variable die neue Obergrenze und übermittelte 34,5 °C korrekt. |
| Meldungen und Befehle | Die [Arteco-Umsetzung](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.145.0/src/devices/tuya.ts#L28507-L28530) trennt Alarme und Grenzwert bereits im Converter. Der Test mit Teilmeldungen ließ die jeweils andere Variable unverändert. Benannte Schalt- und Rollladenkanäle, Text mit Randabständen und reine Befehle wie `swap_sides` funktionierten über die [gemeinsamen Aktionen](../libs/ModulHelper/DeviceActionHelper.php). |
| Verarbeitung im Converter | Die Abfrage von Momentanwerten, die Berechnung von Tarifzählern, das Wiederherstellen der Lichtfarbe und das Erkennen wiederholter Funktelegramme erfolgen vor der MQTT-Ausgabe. Symcon übernimmt die gelieferten Werte. Kein eigener Abfragetimer, keine zweite Summierung und keine zeitliche Sperre für gleiche Tastendrücke. |
| Gruppen und Szenen | Zigbee2MQTT [überspringt unbekannte Mitglieder](https://github.com/Koenkk/zigbee2mqtt/pull/34064) bei optimistischen Meldungen. Das [Schema für die Überblendzeit](https://github.com/Koenkk/zigbee2mqtt/pull/34073) erlaubt nichtnegative Sekunden. Der Converter liefert [eine Kopie des Szenenzustands](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14202). Die [Gruppentests](../tests/GroupTest.php) und [Bridge-Tests](../tests/BridgeTest.php) decken unvollständige Mitgliederdaten, 0, Bruchteile, negative Werte und Szenenabrufe ab. Die drei Commits ändern keine MQTT-Topics, Transaktionsformate oder Extension-Schnittstellen. |

**Auswirkungen auf bestehende Automationen**

- **LiXee ZLinky.** Der Converter bildet das Attribut `motDEtat` in beiden Versionen auf den MQTT-Schlüssel `mot_d_etat` ab. In der [alten Definition](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/devices/lixee.ts#L1585-L1591) hieß die Eigenschaft `MOTDETAT`. Die [neue Definition](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.145.0/src/devices/lixee.ts#L1589-L1595) korrigiert die Eigenschaft bei unverändertem Expose-Namen. Im Test blieb die referenzierte alte Variable geschützt. Die neue Variable erhielt die Meldungen. Eine bereits vorhandene Variable mit dem passenden MQTT-Schlüssel behielt ihre ID. Bestehende Referenzen wechseln nicht automatisch. Zusätzlich können tarifabhängige Exposes entfallen und sich Summen bei getrennt gemeldeten Tarifständen ändern.
- **Ventil und Rollladenereignisse.** Beim [AVATTO-Thermostat](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14223) entfallen `boost_heating` und `scale_protection`. Das neue `state` schaltet das Ventil. Seit der Freigabe für Converter 26.145.0 prüft [DeviceCompatibility](../libs/DeviceCompatibility.php) den Schreibzugriff und die Schaltwerte anhand des aktuellen binären Exposes. [Legrand 067646](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14208) liefert die Aktionen `moving` und `stopped` nicht mehr. [067776A](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14168) berücksichtigt die Endlage. Alte Auslöser auf ihre fachliche Bedeutung prüfen. Keine automatische Umleitung oder Nachbildung von Ereignissen.
- **Gemeinsamer Schreibwert.** Beim [MINI-ZBRBS](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.145.0/src/devices/sonoff.ts#L5855-L5905) bilden Freigabe und Zusatzlaufzeit einen gemeinsamen Gerätewert. Fehlt bei einem Zeitbefehl die Freigabe, verwendet der Converter seinen letzten Status. Ohne bekannten Status ergibt sich „aus“. Einschalten ohne Zeit verwendet einen positiven gespeicherten Wert oder 10 Sekunden. Ausschalten ohne Zeit ergibt 0 Sekunden. Die [bisherige Modulprüfung](../tests/DeviceUpdateCases.php) bestätigt einzelne MQTT-Befehle. Die gemeinsame Wirkung bei fehlendem oder veraltetem Status ist die gezielte Frage für 18.6.

**Nachweis und Grenzen.** Acht einmalige lokale Prüfungen mit 79 Assertions verwendeten nachgebildete Exposes und Nachrichten im [Kompatibilitätstest](../tests/DeviceCompatibilityTest.php). Sie prüften den Eigenschaftswechsel mit und ohne vorhandene Zielvariable, Text, reine Befehle, Teilmeldungen, Sollwertgrenzen und zwei Arten benannter Endpunkte. Alle 1.290 regulären PHP-Tests mit 15.898 Assertions und alle 123 JavaScript-Tests bestanden. Es gab keine Funkbefehle, produktiven Änderungen oder Prüfung einer laufenden Zigbee2MQTT-Installation. Die Tests belegen das Verhalten des Moduls bis zum simulierten MQTT-Client. Für diesen Entwicklungsvergleich ist keine neue Modellausnahme belegt. Die [Abnahme der nächsten stabilen Version](WORK_PLAN.md#185-bis-188--abnahmekriterien) bleibt offen.

### 18.6 · Geräteaktualisierungen und Automationen

**22.12.2026 · Entwicklungsbasis 7.0 Build 2797.** Die Änderungen betreffen die allgemeine Geräteverarbeitung. Der lesende Bestandsvergleich lief mit einer früheren Installation ohne diese Änderungen.

**18.6a · Zusammengehörige Befehle.** Beim MINI-ZBRBS schreiben [Converter 26.145.0](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.145.0/src/devices/sonoff.ts#L5854-L5905) und [Zigbee2MQTT](https://github.com/Koenkk/zigbee2mqtt/blob/207afb2e78730bb7b12a9c126b76974f9f80bcb2/lib/extension/publish.ts#L160-L308) Freigabe und Zusatzlaufzeit zusammen. Für einen festen Zustand beide Werte in einem Auftrag senden, sofern das Gerät beide Felder anbietet. Ein einzelner Zeitwert übernimmt die gespeicherte Freigabe, ohne bekannten Zustand bleibt sie aus. Einschalten allein verwendet eine positive gespeicherte Zeit oder 10 Sekunden. Ausschalten allein setzt die Zeit auf 0.

- Isolierte Simulation mit Ausschnitten beider Upstream-Versionen und nachgebildetem Endpunkt. 220 gültige Fälle mit fünf Cachezuständen und beiden Einstellungen für optimistische Meldungen. Bei expliziten Paaren ergaben beide Reihenfolgen genau einen passenden Schreibaufruf. Sechs ungültige Kombinationen blieben ohne Schreibaufruf. Keine Aussage über die Gerätefirmware.
- Lokale Gegenprobe mit 66 einzelnen oder kombinierten Modulbefehlen. Die [dauerhaften Tests](../tests/DeviceUpdateCases.php) prüfen die Übergabe an MQTT einschließlich 0, halber Sekunden und Obergrenze. Das Modul ergänzt keinen zweiten Wert aus eigenen Altbeständen und sendet keinen Folgebefehl.

**18.6b · Bestand.** Ein geänderter Eigenschaftsname lässt Verweise auf der alten Variable. Eine vorhandene Zielvariable behält ihre eigene ID. Der Test mit `MOTDETAT` und `mot_d_etat` prüft beide Abrufwege, Neustart, Wartung und den Zeitpunkt der nächsten echten Meldung. Die [Ereignis- und Kompatibilitätstests](../tests/ConverterCompatibilityCases.php) sichern die entfallenen Legrand-Aktionen und den zugriffsabhängigen AVATTO-Ventilbefehl ab. Eine entfallene Aktion wird weder nachgebildet noch auf einen anderen Befehl umgeleitet.

**18.6c · Einzel- und Sammelaktualisierung.** Sechs fehlgeschlagene Testfälle belegten vor der Korrektur drei Risiken auf beiden Abrufwegen. Bei einem Wechsel von Text auf Schalter oder von ganzen auf gebrochene Schritte konnte [Symcon die Variable ersetzen](https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/module/registervariableboolean/). Der Sammelabruf konnte Werte abschneiden und beim späteren Anwenden die ID verlieren. Bei entzogenem Schreibrecht konnte eine alte Modulaktion weiterhin senden.

- [Registrierung und Schreibschutz](../libs/ModulHelper/VariableRuntimeHelper.php) merken Konflikte im Geräteattribut `VariableUpdateGuards` nach Ident und ID. Es startet leer. Bei abweichendem Typ bleibt der letzte Wert mit seinen Zeitstempeln erhalten. Eine Warnung nennt die Variable. Andere Felder derselben Meldung bleiben nutzbar. Die Erkennen-Migration hat weiterhin ihren eigenen Ablauf.
- Bei reinem Rechteverlust läuft der Empfang weiter. Die bisherige Standardaktion und der zugehörige Variablenbefehl werden gesperrt. Eigene Aktionen bleiben eingetragen. Beim Rückwechsel kann der Sammelabruf eine zuvor ausgesetzte Modulaktion derselben ID wiederherstellen. Er erteilt keine erstmalige Freigabe. Die modellabhängigen Schutzregeln gelten weiterhin. Freie MQTT-Befehle und die Rückgabeverträge der Skriptfunktionen bleiben unverändert.
- Bei unverändertem Typ behält der Sammelabruf die Darstellung. Der Einzelabruf kann Modulvorgaben wie Grenzen und Auswahlwerte aktualisieren. Eigene Darstellungen, Namen, Aktionen und Archivdaten wurden mit synthetischen Beispielen geprüft. Bei einem Downgrade auf ältere Modulversionen fehlt die neue Sperre. Vor einem solchen Wechsel Typkonflikte und Automationen klären.

**18.6d · Lesende Bestandsprüfung.** Die drei bisherigen Variablen ließen sich zuordnen. Zwei ältere Schalt- bzw. Kalibrierfelder haben eigene Darstellungen und fehlen in den aktuellen Definitionen und gespeicherten Meldungen. Die aktuellen Funktionen sind separat vorhanden. Die ältere ganzzahlige Spannungsvariable empfing damals noch Werte. Ohne eindeutige Einheit nutzt das Modul die bisherige Umrechnung. Ein Ganzzahlfeld verliert dabei Nachkommastellen. Der synthetische Test prüft auch den späteren Eingang einer Gleitkommadefinition. Eine Umstellung erfordert eine bewusste Entscheidung über ID und Verweise.

Die Symcon-Verwendungssuche, auslesbare Instanzreferenzen, Links, Variablenereignisse, Skripttreffer und die Archivprüfung ergaben keine direkte Nutzung. Zwei Instanzschnittstellen waren nicht verfügbar. Dynamisch ermittelte IDs und externe Aufrufe bleiben möglich. Keine Löschfreigabe. Keine Geräteaktualisierung, MQTT-Befehle oder Änderungen am Produktivsystem.

**Prüfergebnis.** 36 gezielte Aktualisierungstests mit 704 Assertions. Gesamtlauf mit 1.304 PHP-Tests und 16.255 Assertions sowie 123 JavaScript-Tests bestanden. Für den PHP-Gesamtlauf war ein höheres Speicherlimit im Prüfprozess erforderlich. Der spätere Praxisabgleich steht unter 18.8.

### Praxisprüfung des Bridge-Berichts und des Übersetzungsexports

Am 22.12.2026 bestätigte der Anwender den Praxistest der Sammelaktualisierung und stellte den JSON-Download bereit. Die Datei ließ sich als Übersetzungsvorlage unter `translations.de` einlesen. Sie enthielt genau einen leeren Eintrag für `Level Config Dim To Warm`. Im [deutschen Katalog](../libs/locale_z2m.json) steht dafür seit Commit `405a3aa` bereits „Warmdimmen“.

Eine lokale Gegenprobe mit Build 2802 und einer nachgebildeten Gerätebeschreibung legte `level_config__dim_to_warm` als „Warmdimmen“ an. Beim ersten und beim wiederholten Sammelabruf erschien jeweils nur ein absichtlich fehlender Kontrollschlüssel. Die drei [Berichtstests](../tests/BridgeTest.php) und drei [Übersetzungstests](../tests/DevicesTest.php) bestanden. Die Ursache der abweichenden Meldung im exportierten Bericht bleibt offen. Der zum Zeitpunkt des Abrufs installierte Sprachkatalog wurde nicht geprüft.

### Nachträgliche Übersetzung bestehender Variablennamen

Nach [Symcon-Store-Regel 11](https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/store/einreichen/) entscheidet der Benutzer nach der Anlage über den Objektnamen. Die Bridge trennt die fehlenden Katalogschlüssel von vorhandenen Übersetzungen für noch englisch benannte Variablen. Der Sammelabruf erzeugt ausschließlich Vorschläge. Erst die Bestätigung des konkreten Namenswechsels löst [IPS_SetName](https://www.symcon.de/de/service/dokumentation/befehlsreferenz/objektverwaltung/ips-setname/) aus.

Der [Regressionstest](../tests/BridgeTest.php) übernahm „Level Config Dim To Warm“ als „Warmdimmen“ bei unveränderter ID, Ident, Wert und Variableneinstellungen. Der alte Name erzeugte bei vorhandenem Katalogeintrag keinen JSON-Export. Eigene Namen, ein belegter Zielname, eine zwischenzeitliche Umbenennung, ein anderes Basistopic sowie wiederholte oder überholte Bestätigungen wurden geprüft. 1.307 PHP-Tests mit 16.322 Assertions und 123 JavaScript-Tests bestanden lokal. Der neue Bestätigungsdialog wurde noch nicht in der produktiven Konsole geprüft.

### Eigenständige Namensprüfung der Bridge

Die [lokale Prüfung](../Bridge/Helper/BridgeVariableNameHelper.php) wertet bestehende Variablen auch ohne aktive MQTT-Verbindung aus. Der Abgleich verwendet dieselbe [Namensbildung](../libs/Localization/VariableNameCatalog.php) wie die Expose-Registrierung. Exakte Treffer, ältere Schreibweisen und fehlende Schlüssel erscheinen getrennt. Nur für die ersten beiden Listen kann eine bestätigte Umbenennung angefordert werden.

Die [Regressionstests](../tests/BridgeTest.php) prüften getrennte MQTT-Gateways und Basistopics, Gruppen, individuelle Namen, ältere Schreibweisen, zusammengesetzte Felder, eine Auswahl mit 160 nummerierten Einträgen, den bisherigen Einzelweg und getrennte JSON-Exporte. Veraltete Bestätigungen, geänderte Gerätezuordnungen und belegte Namen wurden abgefangen. Ein eigener Test deckt die Änderung der Großschreibung von „Cli“ zu „CLI“ ab.

Lokal bestanden 9 gezielte Tests mit 296 Assertions und der Gesamtlauf mit 1.312 PHP-Tests, 16.530 Assertions und 123 JavaScript-Tests. Die Formularskripte zur Auswahl wurden zusätzlich mit synthetischen Listen ausgeführt. Die spätere Prüfung der Namenssuche steht unter 18.8. Sie umfasste keine Bestätigung von Umbenennungen.

### 18.6e bis 18.9 · Abschlussprüfung

**18.6e · Listenempfang.** Der erste neue [Regressionstest](../tests/DynamicListTest.php) lieferte trotz gültiger Liste eine leere Hauptvariable. Jetzt stammen die Einträge aus dem dekodierten aktuellen Telegramm. Das erhält auch leere Objekte in verschachtelten Daten. Nach den Positionen folgen die vollständigen Listen, dann je Liste die geänderte Anzahl und der Meldungsstatus. Identische gültige Meldungen aktualisieren den JSON-Text erneut. Ein lokaler Statusversuch wiederholt diese Ereignisse nicht.

- Fehlende, unvollständige, ungültige und als Retain zugestellte Listen behalten den letzten gültigen Text. Eine zulässige leere Liste schreibt `[]`. Eine fehlende oder typfremde Hauptvariable verhindert die Auswertung der Positionen nicht.
- Fehler beim Schreiben einer Position oder der Hauptvariable verhindern den Abschluss der betroffenen Liste. Eine unabhängige Liste kann weiterhin abschließen. Getestet wurden auch Pufferverlust, überlappende Meldungen, Topicwechsel, eigene Aktionen und Neustart.
- Die [Befehlstests](../tests/ConverterCommandCases.php) trennen Empfang und Versand. Empfangene Nur-Lese-Felder dürfen nicht ungeprüft zurückgesendet werden. Native FP400-Zonen bleiben beim Zoneneditor.

**18.7a · Gesamtregression.** PHP 8.5.10 und PHPUnit 10.5.63 mit 512 MiB für den Prüfprozess. 1.360 Tests mit 17.372 Assertions bestanden. Darin enthalten sind 14 Struktur- und Modulprüfungen. Alle 124 JavaScript-Tests bestanden. PHP- und JavaScript-Syntax, JSON-Validierung und StylePHP einschließlich der zwei separat geprüften Payload-Helper waren fehlerfrei. Kein eigenständiges npm-, pnpm- oder Yarn-Projekt im Branch.

**18.7b · Versionswechsel und Cache.** 573 gezielte Tests mit 5.143 Assertions aus dem Gesamtlauf. Der [Versionsvergleich](WORK_PLAN.md#berichte-und-versionsstand) wurde am 23.12. anhand von Paket- und Lockdateien bestätigt. Der [Wiederverbindungstest](../tests/MQTTReconnectTest.php) simuliert 2.14.4, 2.14.4-dev und Rückwechsel. Er umfasst abgebrochene Proben, verspätete Antworten, wieder zugestellte Bestände und Retain. Der [Gruppentest](../tests/MQTTCommandRoutingTest.php) trennt erfolgreichen MQTT-Versand, die Fehlermeldung `NWK_NO_ROUTE` und das spätere Zustandstelegramm. Ein Auftrag, keine Wiederholung, keine vorzeitige Änderung. Weitere Schwerpunkte waren Empfänger, Transaktionen, Teilfehler, Watchdog, RAW-Scan und Export. Kein Wechsel der produktiven Zigbee2MQTT-Version und kein ausgelöster Netzausfall.

**18.7c · Dokumentation.** [Deutsch](../Device/README.md#49-variablenverwaltung) und [Englisch](../Device/README.en.md) erläutern die neue Aktualisierung, mögliche Rückkopplungen, Archivierung und Schreibrechte. Beide Changelogs, die [Regressionstabelle](../tests/DeviceCompatibility.md) und der [Arbeitsplan](WORK_PLAN.md) wurden abgeglichen.

**18.8a und 18.8b · Vorprüfung auf Build 2824.** Symcon 10.0, Modul 7.0 Build 2824, beide Bridges aktiv mit Extension 6.19, Zigbee2MQTT 2.14.4-dev, Herdsman 11.4.2 und Converter 26.145.0. Je ein regulärer Geräteabruf für FP400 und SP 240. Der Vorher-Nachher-Vergleich der gespeicherten Endpunkte und Reporting-Einträge, des Bridge-Caches, der Exposes sowie von IDs, Idents, Namen, Typen, Aktionen und eigenen Darstellungen ergab keine Abweichung. Der vorhandene Meldungsstatus der Zielliste blieb auf `reported`. Beide Namensprüfungen erzeugten neue Berichte ohne Fehler oder fehlende Schlüssel. Die 18 zuvor ergänzten Schlüssel waren bereits auf Build 2818 geprüft. Es gab keine Umbenennung und keinen Schaltbefehl. Die neue JSON-Aktualisierung aus 18.6e ist in 2824 noch nicht enthalten.

Die Bestandsprüfung beider Bridges fand für die generische Listenverarbeitung eine passende Textvariable für `targets`. Keine direkte Verwendung, kein Variablenereignis, keine eigene Aktion und keine Archivierung gefunden. Dynamische Zugriffe bleiben möglich. Die Prüfung nach dem Update ist unten dokumentiert. Die Auswertung speichert keine Positionsdaten im Projekt.

**18.9 · Einmalige Bestandskorrektur.** Verwendungssuche, Archivprüfung und Suche nach direkten Skriptverweisen ergaben keine Treffer. Dynamische und externe Zugriffe sind damit nicht ausgeschlossen. Zwei in Definition und gespeicherten Meldungen entfallene Felder wurden ausschließlich ausgeblendet. Werte, IDs, eigene Darstellungen und Aktionen blieben erhalten. Einblenden macht diese Änderung rückgängig.

Die neue Spannungsdefinition liefert mV. Die bisherige Ganzzahlvariable war wegen des Typkonflikts bereits vor der Umstellung gesperrt. Sie behielt ID, Wert und Zeitstempel unter `voltage_legacy_integer`. Die normale Variablenauswahl legte `voltage` als schreibgeschützte Gleitkommavariable mit Einheit V an. ID-Verweise folgen weiterhin der alten Variable. Ident-basierte Zugriffe finden die neue. Keine Datenübernahme aus dem Cache, keine Löschung und keine automatische Migration anderer Installationen. Der [lokale Test](../tests/DeviceUpdateCases.php) bestätigte nach Neustart 2,875 V für 2.875 mV.

### Praxisabschluss 18.8b und 18.9

**23.12.2026 · Symcon 10.0 · Modul 7.0 Build 2826.** Vor und nach der Beobachtung waren beide Bridges aktiv. Beide meldeten die geladene und aktuelle Extension 6.19, Zigbee2MQTT 2.14.4-dev, Herdsman 11.4.2 und Converter 26.145.0. Der abschließende Durchlauf war rein lesend. Er verwendete reguläre MQTT-Meldungen und die Symcon-Ereignisverfolgung. Keine künstlichen Telegramme oder Gerätebefehle.

**18.8b · Listenempfang abgeschlossen.** Nach dem [Update des Listenempfangs](../Device/Helper/DynamicListHelper.php) entsprach das JSON der schreibgeschützten FP400-Hauptvariable `targets` dem empfangenen Array. Bei den Stichproben mit einem und zwei Zielen stimmten die Positionsfelder, die Arraylänge, `targets_count` und der Status `reported` überein.

In einer Stichprobe von 25 Meldungen wurden die Positionsfelder jeweils vor dem JSON-Text und dieser vor dem Meldungsstatus geschrieben. Auch identische Listen erzeugten Aktualisierungen. Bei unveränderter Anzahl entfiel der Schreibzugriff auf den Zähler. Eine zusätzliche Beobachtung mit geänderter Listenlänge bestätigte die Reihenfolge Positionen → Hauptvariable → Anzahl → Status. Die Zuordnung erfolgte über die gemeinsame auslösende Meldung in der Ereignisverfolgung. Zeitstempel allein könnten mehrere Schreibvorgänge derselben Sekunde nicht unterscheiden.

**18.9 · Spannungsumstellung abgeschlossen.** Die neue Gleitkommavariable erhielt bereits vor dem Modulupdate eine reguläre Messung. Nach dem Update bestätigte ein neues Telegramm am THS317-ET die Umrechnung von 2.800 mV in 2,8 V. Rohwert und Speicherung wurden für denselben Empfang geprüft. Der unveränderte Messwert aktualisierte die Variable erneut. Sie blieb schreibgeschützt. ID, Wert und Aktualisierungszeit der alten Ganzzahlvariable blieben erhalten. Beide zuvor ausgeblendeten Felder waren weiterhin ausgeblendet. Keine weiteren Bestandsänderungen erforderlich.

### Berichtsabgleich auf Build 2826

Die Berichte vom 22. und 23.12. wurden mit dem [Arbeitsplan](WORK_PLAN.md#prioritäten-bis-zur-stabilen-version) und den Änderungen zwischen Build 2824 und 2826 abgeglichen. Der neue JSON-Empfang betrifft Listen. Die Filterung von Aktionswerten in [CompatibleReport](../Device/Helper/DeviceCompatibilityState.php) und [ValidValue](../libs/DeviceCompatibility.php) blieb gleich.

Eine lokale Gegenprobe mit zwei synthetischen Auswahlfeldern bestätigte die Grenze des [Sber-Vorschlags](https://github.com/Koenkk/zigbee-herdsman-converters/pull/13960). Beide akzeptierten `both` und `hold_release_switch_2`. Nur das um `on_switch_1` und `off_switch_2` erweiterte Feld akzeptierte auch diese beiden Werte. Das belegt die Auswertung der Exposes. Ob ältere Schalter die fraglichen Codes senden, bleibt offen.

30 gezielte PHP-Regressionstests mit 364 Assertions bestanden auf Build 2826. Geprüft wurden unter anderem Listen, Spannungsumstellung, wiederholte Tastenereignisse, Eigenschaftswechsel, Heizaktionen, Farbtemperatur und Gruppenbefehle. Die vollständige Regression ist unter 18.7a dokumentiert. Der Berichtsabgleich umfasste keinen erneuten Live-Test und keine Installation offener Converter-Vorschläge.

## Abschluss von Arbeitspaket 17

**Teilpakete 17.6 bis 17.9 · 21.12.2026**. Beide Bridges waren online. Geprüft wurden Symcon 10.0, Modul 7.0 Build 2772, Extension 6.18, Zigbee2MQTT 2.14.4-dev, Herdsman 11.4.2 und Converter 26.144.0. Die Nachprüfung für 17.9 erfolgte mit Build 2774 und unveränderter Extension 6.18.

### 17.6 · Geräteantworten

Bei sieben regulären Aktualisierungen enthielten die Antworten 19 Endpunkte, 22 Bindings und 39 Reporting-Einträge mit Attributnamen. Nach Zusammenfassung identischer Einträge erschienen 35 Zeilen. Beim betroffenen SP 240 umfasste die Antwort 7.024 Byte. Aus zehn Einträgen entstanden sechs unterschiedliche Zeilen. Wirkleistung und Spannung blieben getrennt. Beim FP400 stimmten zehn Endpunkte, acht Bindings und fünf Reporting-Zeilen überein.

### 17.7 · Zuordnung der Netzwerkkarte

Die historische zweite Karte vom 4. Juli enthielt den Koordinator des ersten Netzes und kein Basistopic. Die Ursache ließ sich daraus nicht rekonstruieren. Nach Abgleich von Gateway und Basistopic wurde die alte Karte als private RAW-Datei gesichert und ihre SHA-256-Prüfsumme vor und nach dem Scan bestätigt.

Ein Schnellscan ohne Routen dauerte 321 Sekunden. Die neue Karte enthält den zweiten Koordinator, alle 73 für die Karte relevanten Geräte dieses Netzes und 557 Verbindungen. Die sechs weiteren Geräte sind [Green-Power-Geräte](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/lib/extension/networkMap.ts#L222). Alle 37 Bindings zum Koordinator des zweiten Netzes passten. Die 96 Zuordnungen im ersten Netz blieben unverändert. Bei sechs Routern und einem unbekannten Gerät scheiterte die Abfrage der Nachbartabelle (`lqi`). Die Karte kann daher Verbindungen auslassen. Daraus lässt sich kein Geräteausfall ableiten.

### 17.8 · Endpunktprüfung

Beide MQTT-Clients abonnierten einmal kurz das jeweilige genaue Topic `bridge/devices`. Nach erneuter Zustellung des gespeicherten Bestands wurden beide Zusatzabos entfernt. Die bisherigen Sammelabos blieben erhalten. Ein neu zugestellter Bestand belegt den zuletzt gemeldeten Interviewstatus. Es wurde kein Interview gestartet.

| Bestand | Erfolgreiche Interviews | Bestätigte Endpunkte | Zugeordnete Geräteinstanzen |
|---|---:|---:|---:|
| Erstes Netz | 95 von 95 | 165 | 91 |
| Zweites Netz | 78 von 79 | 116 | 75 |

Alle 19 Mitgliedschaften der neun zugeordneten Gruppen passten. Das unbekannte Gerät mit `FAILED` hatte weder eine zugeordnete Instanz noch eine Gruppenmitgliedschaft. Der rohe Endpunkt blieb unbestätigt. Der lokale Test mit der anonymisierten Verteilung der Endpunktlisten prüfte die Nummern 1 bis 255 je Gerät. Von 44.370 Kombinationen wurden genau 281 zugelassen und 44.089 abgelehnt. Bei `FAILED` blieben auch Anfragen ohne Endpunkt und mit Alias gesperrt. Es gab keine produktiven Testbefehle an diese Empfänger.

### 17.9 · Fehlendes Gerätebild

Der Abruf für SBTR-001AEU lieferte HTTP 200 und 25.216 Byte WebP mit 512 × 512 Pixeln unter einer PNG-Adresse. Ein regulärer Abruf mit Build 2772 ließ Bild und Dokumentationslink leer. Alle zehn Reporting-Zeilen blieben erhalten. Bei der abschließenden Bestandsprüfung waren die IDs, Idents, Typen und Aktionen von 2.745 Variablen sowie der Status aller 175 Geräte- und Gruppeninstanzen unverändert.

Die Korrektur speichert die Modellkennung unabhängig vom Bilddownload. Das Formular verwendet den zum Bildinhalt passenden Medientyp. Der Abruf des Originalbilds gelang lokal. Die [Formular- und Cachetests](../tests/DeviceCompatibilityTest.php) prüfen fehlende Bilder, erneuten Abruf, Wiederverwendung des Cache, stabile Variablen-ID und unvollständige Definitionen. Die [Formatprüfungen](../tests/DevicesTest.php) decken PNG, WebP, ungültige Header, Längen und Abmessungen ab.

**Lokaler Gesamtlauf** mit PHP 8.5.10 und 512 MiB Speichergrenze bestanden. 1.248 PHP-Tests mit 15.211 Assertions und 90 JavaScript-Tests waren erfolgreich. PHP CS Fixer meldete bei 102 Dateien keinen Änderungsbedarf. PHP-Syntax und JSON waren fehlerfrei.

**Nachprüfung mit Build 2774 am 21.12.2026.** Beide Bridges meldeten Extension 6.18 als geladen und aktuell. Direkt nach dem Modulupdate fehlten Bild und Link weiterhin. Nach einmaligem **Geräteinformationen aktualisieren** am SBTR-001AEU lieferte das erneut abgerufene Symcon-Formular den passenden, sichtbar geschalteten Dokumentationslink und das Bild als `image/webp`. Die SHA-256-Prüfsummen von Formularbild, Modellcache und lokal dekodierbarer Originaldatei stimmten überein. Ein zweiter Formularabruf bestätigte das Ergebnis. Die Darstellung auf einem konkreten Client wurde nicht visuell geprüft.

Alle zehn benannten Reporting-Zeilen blieben inhaltlich identisch. Bei den 25 Variablen des Geräts blieben IDs, Idents, Typen und Standard- sowie Benutzeraktionen erhalten. Der Instanzstatus blieb aktiv. Die fünf gezielten Bildtests bestanden mit 40 Assertions auch auf dem ausgelieferten Stand.

## Reporting-Attribute und Antwortgröße

**Teilpakete 17.1 bis 17.5 · 21.12.2026 · Modul 7.0 Build 2772 · Extension 6.18 für Zigbee2MQTT 2.x**

### Praxisbefund vor der Korrektur

Mit Build 2770 und Extension 6.17 auf beiden Bridges stimmten Gerätezuordnungen und Gruppenmitglieder mit den bekannten Endpunkten überein. Die gespeicherten Listen enthielten noch keinen Interviewstatus. Geräte- und Gruppenabfragen bestätigten den neuen Antwortaufbau. Bei SP 240 fehlten im regulären Geräteabruf die Attributnamen. Die Anzeige fasste Wirkleistung und Spannung bei gleichen Intervallen und Änderungsschwellen zusammen. Die Vergleichsgeräte mit Endpunktdaten aus dem Bridge-Cache zeigten beide Messgrößen. Die gesonderten Antwortfilter lieferten für diese Modelle keine auswertbare Nachricht. Die ursprüngliche Nachrichtengröße wurde dabei nicht gemessen.

### Ursache und Korrektur

[Herdsman 11.4.2](https://github.com/Koenkk/zigbee-herdsman/blob/v11.4.2/src/controller/model/endpoint.ts#L136) verwendet in einer Reporting-Zeile ein [Attribut aus der Clusterdefinition](https://github.com/Koenkk/zigbee-herdsman/blob/v11.4.2/src/zspec/zcl/utils.ts#L103). Die frühere Kopierfunktion besuchte das Objekt bereits in der Attributtabelle und übersprang die zweite Referenz. Die [Extension](../libs/IPSymconExtension2.js) erkennt Zyklen jetzt entlang des aktuellen Pfads. Sie lässt die Attribut- und Befehlstabellen in der Clusterbeschreibung weg und überträgt für bekannte Binding-Ziele die Angaben zur Identifikation. Die einzelnen Reporting-Attribute bleiben erhalten. Dies gilt für Einzelabruf und vollständige Geräteliste.

Die [Formularlogik](../libs/Configuration/DeviceFormHelper.php) behandelt alte Zeilen ohne zuordenbaren Cluster oder Attribut getrennt. Sie rekonstruiert keine Namen aus Intervallen, Schwellwerten oder der Zeilenreihenfolge. Gespeicherte Daten werden beim Anzeigen nicht umgeschrieben. Nach Aktualisierung der 2.x-Extension am betroffenen Gerät die Geräteinformationen neu abrufen. Die 1.x-Extension bleibt bei 6.12.

### Größenvergleich und Regression

Lokaler Vergleich mit den veröffentlichten Clusterdefinitionen aus `zigbee-herdsman@11.4.2`, einem synthetischen Router mit zwei Endpunkten, drei Bindings und zehn Reporting-Zeilen. Vier Paare aus `onOff`, `activePower`, `rmsCurrent` und `rmsVoltage` sowie zweimal `currentSummDelivered` mit verschiedenen Änderungsschwellen. Gemessen wurde die UTF-8-Länge der serialisierten Antwort auf `getDeviceInfo`. Dieselbe Antwort ging anschließend an die PHP-Formularlogik.

| Messwert | 6.17 / Build 2770 | 6.18 / Build 2772 |
|---|---:|---:|
| Gesamte Antwort in Byte | 164.225 | 2.955 |
| Reporting-Liste in Byte | 125.596 | 2.106 |
| Binding-Liste in Byte | 38.098 | 318 |
| Rohzeilen mit Attribut | 0 von 10 | 10 von 10 |
| Zeilen im Formular | 5 ohne Namen | 6 mit Namen |

Die alte Vergleichsantwort überschritt die Grenze von 65.535 Byte des lokalen MQTT-Beobachters. Das ist eine mögliche Ursache für die ausgebliebenen Beobachtungen. Die Grenze gilt für diesen Beobachter. Andere Geräte, vollständige Listen und umfangreiche Exposes können weiterhin größere Nachrichten erzeugen.

Die [dauerhaften Regressionstests](../tests/DeviceCompatibility.md#reporting-attribute) prüfen unter anderem Einzel- und Listenabruf, echte Zyklen, mehrfach genutzte Referenzen, Endpunktübersicht und Zeilenauswahl. Lokal bestanden 1.246 PHP-Tests mit 15.190 Assertions und 90 JavaScript-Tests. Der PHP-Lauf benötigte 130 MB bei 512 MB Prozesslimit. Keine Installation oder produktive Übernahme mit 6.18 im Rahmen von 17.1 bis 17.5. Die [anschließende Praxisprüfung](#abschluss-von-arbeitspaket-17) bestätigt die getrennte Anzeige am SP 240.


## Geräteinterviews und Endpunkte

**Arbeitspaket 17 · 21.12.2026 · Modul 7.0 Build 2770 · Extension 6.17 für Zigbee2MQTT 2.x**

### Auslöser und Grenzen des Upstream-Abgleichs

Der [manuelle Interviewauftrag](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/lib/extension/bridge.ts#L614) ruft [`reInterview()`](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/lib/model/device.ts#L76) mit `zh.interview(true)` auf. Ein erfolgreiches [OTA-Update](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/lib/extension/otaUpdate.ts#L517) plant denselben Aufruf fünf Sekunden später ein. Das gilt auch für ein tatsächlich ausgeführtes geplantes Update. Die Verfügbarkeitsprüfung, das bloße Vormerken, ein Durchlauf ohne neue Firmware und die separate Gerätekonfiguration lösen diesen Pfad nicht aus. Beim [regulären Beitritt](https://github.com/Koenkk/zigbee-herdsman/blob/v11.4.2/src/controller/controller.ts#L895) erfolgt der Aufruf ohne dieses Argument.

Der geprüfte Entwicklungsstand verwendet Herdsman 11.4.2. [Vorschlag #2007](https://github.com/Koenkk/zigbee-herdsman/pull/2007) würde nach erfolgreicher Abfrage der aktiven Endpunkte auch bei gleichen IDs neue Endpunktobjekte erzeugen und Gerätemetadaten leeren. Spätere Schritte können noch scheitern. Leere Listen in einem Zwischenstand belegen daher keine Löschung am Gerät. [Vorschlag #1976](https://github.com/Koenkk/zigbee-herdsman/pull/1976) behandelt fehlenden Herstellercode und `null` bei der Reporting-Konfiguration gleich. Beide Änderungen waren beim Abgleich offen.

### Nachgestellte Fälle

| Fall | Geprüftes Verhalten |
|---|---|
| Laufendes, ausstehendes oder fehlgeschlagenes Interview | Die Extension gibt bei der Detailabfrage keine vorläufigen Exposes frei. Das Modul erhält die bisherige Definition und Endpunkte. Die Variablenwartung leitet aus dem Zwischenstand keinen Wegfall ab. |
| Verspätete Geräteantwort | Formular und Sammelaktualisierung teilen eine Anfragekennung. In beiden Reihenfolgen verwirft der ältere Abruf sein Ergebnis. Der bisherige Status `address_mismatch` bleibt beim Adresskonflikt im Sammelabruf erhalten. |
| Gleiche oder geänderte Endpunkt-ID | Bei widersprüchlichen Listen bleibt der vorherige Stand erhalten. Nach Übereinstimmung übernimmt das Modul die neuen Daten. Bei erfolgreichem Interview werden leere Bindings und Reportings aus der Extension nicht aus dem alten Cache aufgefüllt. |
| Gruppe mit unvollständigem Mitglied oder veraltetem Endpunkt | Die bisherigen Szenen und Lichtfunktionen bleiben erhalten. Die Gruppe ordnet das Mitglied keinem Ersatzendpunkt zu. |
| Wechsel von Endpunkt 1 auf 2 | Der Testtransport empfängt keine Anforderung für die alte ID über Gerät, IEEE-Adresse, freies Topic, Bindings, Reporting oder Hinzufügen zur Gruppe. Die neue ID und der symbolische Name bleiben verwendbar. |
| Mehrfache Reporting-Einträge | Anzeige und Anzahl fassen gleiche Zeilen je Endpunkt zusammen. Ein fehlender Herstellercode und `null` sind gleichwertig. Abweichende Intervalle und Codes einschließlich 0 bleiben unterscheidbar. Die gespeicherten Rohdaten bleiben erhalten. |

**Nachweis.** [Gezielte Regressionstests](../tests/DeviceCompatibility.md#geräteinterviews-und-endpunkte) mit simulierten Antworten. Der Gesamtlauf mit PHP 8.5.10 und PHPUnit 10.5.63 bestand mit 1.244 Tests und 15.182 Assertions. Der erste Lauf erreichte das lokale Speicherlimit von 128 MB. Die Wiederholung mit `php -d memory_limit=512M` benötigte 130 MB. Alle 87 JavaScript-Tests bestanden.

**Prüfgrenze.** Bei älteren Quellen ohne Interviewstatus bleibt der bisherige Zugriff möglich. Der Schutz vor entfallenen IDs setzt einen bestätigten Gerätebestand voraus. Symbolische Aliase sind daraus nicht vollständig rekonstruierbar. Auch [`bridge/devices`](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/lib/extension/bridge.ts#L845) liefert nicht alle Herstellercodes. Die Tests bestätigen weder die physische Belegung noch den Zustand im Funkgerät. Keine produktiven Interviews, OTA-Updates, Binding-Änderungen oder Installationen. Die Extension 6.12 für 1.x blieb unverändert.


## Tastendrücke und Bewegungsmeldungen

**Arbeitspaket 16 · 21.12.2026 · Modul 7.0 Build 2768**

Der [Entwicklungszweig von Zigbee2MQTT](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/package.json) verwendet beim Abgleich Converter 26.144.0. Beide unten geprüften Vorschläge sind noch offen. Die vorhandene [Verarbeitung](../libs/ModulHelper/PayloadProcessingHelper.php) schreibt die Felder der aktuellen Nachricht in den hier geprüften Fällen in Empfangsreihenfolge. Der zusammengeführte Zustand dient nicht als Quelle neuer Tastendrücke. Keine Änderung des Laufzeitcodes oder der Extension.

### EnOcean Green Power

Der [Vorschlag #14226](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14226) berücksichtigt bei [drei EnOcean-Convertern](https://github.com/Koenkk/zigbee-herdsman-converters/blob/7c7399adbbcae866d5c59a3e1aec448a0cdc86e5/src/devices/enocean.ts) den Funkzähler pro Gerät und Befehl für bis zu 600 Sekunden. Die [Vergleichsfunktion](https://github.com/Koenkk/zigbee-herdsman-converters/blob/7c7399adbbcae866d5c59a3e1aec448a0cdc86e5/src/lib/utils.ts#L110) wurde mit einer simulierten Uhr isoliert ausgeführt. Die Kopie von Zähler 41 nach 137 Sekunden passierte das bisherige Zehn-Sekunden-Fenster und wurde mit dem längeren Fenster verworfen. Ein neuer Zähler 42 mit demselben Befehl passierte beide. Bei exakt 600 Sekunden wurde 41 wieder angenommen. Die Funktion merkt sich höchstens fünf Zähler pro Schlüssel. Nach fünf neueren Zählern passierte die alte Kopie auch vor Ablauf der Zeit.

Die PHP-Tests spielen die daraus abgeleiteten MQTT-Folgen für PTM 215Z ein. Von zwei Tastendrücken und einer verspäteten Kopie erreichten je nach Converter-Verhalten zwei oder drei Aktionen die Testinstanz. Sie schrieb jede veröffentlichte Aktion genau einmal. Eine folgende reine `linkquality`-Meldung wiederholte keine gespeicherte Aktion. Ein Zeitfilter auf den Text `press_1` würde auch echte Wiederholungen verlieren.

### IKEA E1525/E1745

Der [Vorschlag #14222](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14222) ergänzt in [tradfriOccupancy](https://github.com/Koenkk/zigbee-herdsman-converters/blob/4cef94216316a3c186d124f84fbe5b2feef5a4fd/src/lib/ikea.ts#L541) die Aktion `motion`. Im isolierten Lauf mit simuliertem Timer und Speicher ergaben die Transaktionsnummern 1, 1, 2 zwei Bewegungsmeldungen. Die Timerfunktion veröffentlichte anschließend nur `occupancy=false`. Mit `occupancy_timeout=0` wurde kein Timer angelegt.

| Empfang in Symcon | Beobachtung im Test |
|---|---|
| Aktualisierte Definition | Die Belegungsvariable behielt ihre ID. Die neue Aktion erhielt keinen Schreibzugriff und kein künstliches Ereignis. |
| `action` vor `occupancy` bei zuvor freiem Raum | Unmittelbar nach dem Schreiben von `motion` stand die Belegung noch auf frei. Anschließend wurde sie wahr. |
| Umgekehrte Reihenfolge | Beim Schreiben der Aktion war die Belegung bereits wahr. |
| Gleiche Meldung erneut | Beide Variablen wurden erneut aktualisiert. Der Änderungszeitpunkt blieb jeweils gleich. |
| Nur Belegung oder nur Aktion | Nur das empfangene Feld wurde geschrieben. Eine Freimeldung ließ den letzten Aktionstext und seine Zeitfelder unverändert. |

Die Reihenfolge gilt für die Schreibvorgänge im Modul. Wann ein produktives Ereignisskript eingeplant wird, ist damit nicht festgelegt. Eine Automation für jeden Bewegungsimpuls sollte auf die Aktualisierung von `action` mit dem Wert `motion` reagieren. Für Zustandswechsel genügt die Änderung von `occupancy`. Beide Auslöser für denselben Vorgang können eine Doppelreaktion erzeugen.

### Zwei getrennte Aqara-Meldungen

- [E1 RTCGQ15LM, #34077](https://github.com/Koenkk/zigbee2mqtt/issues/34077) beschreibt ausbleibende Belegungsmeldungen. Im Test blieben die Zeitfelder von `occupancy` bei zunächst ausschließlich gemeldeter Helligkeit und Batterie auf null. Nach bestätigter Belegung lösten weitere Teilmeldungen einschließlich einer gespeicherten Batteriemeldung keine Freigabe aus.
- [FP300 PS-S04D, #34055](https://github.com/Koenkk/zigbee2mqtt/issues/34055) beschreibt PIR-Meldungen im zeitlichen Zusammenhang mit einer Attributabfrage. Das Modul verarbeitete `pir_detection=true` bei `presence=false` unabhängig. Ein reines PIR-Update erneuerte die Präsenz nicht. Das Ende der PIR-Erkennung löschte eine inzwischen gemeldete Präsenz nicht. Der vermutete Zusammenhang mit der Geräteabfrage wurde nicht an Hardware untersucht.

**Nachweis und Grenzen.** [Acht neue Fälle](../tests/ConverterCompatibilityCases.php) mit 103 Assertions bestanden. Gesamtlauf unter PHP 8.5.10 mit 1.235 Tests und 15.070 Assertions sowie 85 JavaScript-Tests erfolgreich. PHP-Syntax, Stil, JSON und Dokumentationsprüfung bestanden. Die Converter-Ausschnitte wurden separat mit synthetischen Eingaben geprüft. Die dauerhaften Regressionstests beginnen am MQTT-Eingang. Keine Funk-, Broker- oder Produktivprüfung. Abgleich der endgültigen Definitionen in Paket 18.

## Skriptbefehle und geänderte Exposes

**Arbeitspaket 15 · 21.12.2026 · Modul 7.0 Build 2766**

Sechs der ersten neun Fälle scheiterten mit dem Modulcode von Build 2764. Unter anderem veröffentlichte ein Skript trotz fehlender Standardaktion einen Schreibauftrag für die Tongou-Diagnose. Eine gespeicherte MQTT-Meldung konnte Schreibzugriff vortäuschen. Die [Testfälle](../tests/ConverterCommandCases.php) bilden die offenen Converter-Vorschläge aus dem [Arbeitsplan](WORK_PLAN.md) mit synthetischen Gerätebeschreibungen nach.

| Gerät | Entscheidung und Nachweis |
|---|---|
| Tongou `TS011F_with_threshold` | Bei `_TZ3000_cayepv1a` kennzeichnet ein separates `backlight_mode` die Diagnose. Ohne Herstellerangabe dient beim Modulupdate die gespeicherte binäre Definition mit STATE_GET als Erkennungsmerkmal. GET bleibt möglich. Nach Wegfall bleibt der frühere Schreibalias gesperrt, damit er nicht versehentlich die LED umstellt. Vor der ersten getrennten Definition bleibt der Alias verfügbar. `indicator_mode` und schreibbare Varianten sind Gegenproben. |
| Philips SML002 | Das [Zigbee2MQTT-Modell](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/devices/philips.ts#L3150) heißt `9290019758`. Die Auswahl wechselt von drei auf fünf Stufen und zurück. Der [Converter 26.144.0](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/lib/philips.ts) kennt bereits `low`, `medium`, `high`, `very_high` und `max`. Die [Wertsuche](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/lib/utils.ts) unterstützt auch Großschreibung. Skripte behalten deshalb alle fünf Werte. `turbo` und die Zahl 4 werden abgewiesen. Die Standardzuordnung führt über Endpunkt 2, `ep2` oder `default`. Endpunkt 1 wird abgewiesen. |
| Atlantic GW003-AS-IN-TE-FC | `quiet_fan` verarbeitet boolesche Rückmeldungen einschließlich Wiederholungen. GET folgt dem Zugriffsbit auch beim Rückwechsel. |
| SONOFF MINI-ZBDIM | Das Minimum von `delayed_power_on_time` wechselt von 0,5 auf 0 Sekunden. Die vorhandene Umsetzung erhält die ID und verarbeitet null beim Empfang und Senden. |
| Moes GM25TEQ-TYZ-2/25 | `fault` bleibt eine reine Meldung. Nur eine passende Definition erlaubt `calibration` mit ON/OFF. Vertauschte Werte werden bei der Aktualisierung abgewiesen. Weder Empfang noch Aktualisierung senden eine Kalibrierung. Entfällt die Eigenschaft während der Probe, bleibt es bei der Probe und dem Ergebnis `unavailable`. |

Die [Befehlsprüfung](../libs/DeviceCompatibility.php) prüft den zugeordneten Empfänger auch bei `CommandExt` aus einer anderen Instanz über Namen und IEEE-Adresse. Eine Ablehnung vor der Transaktionsprobe verhindert sämtliche Veröffentlichungen des Auftrags. Eine gültige Anfrage im Test erzeugte genau eine Probe und einen Schreibauftrag. Eigene Aktionen bleiben zugeordnet. Die bisherigen Rückgabewerte der [Skriptfunktionen](../libs/ModulHelper/DeviceCommandHelper.php) bleiben erhalten. Im Repository fand sich kein konkretes Anwenderskript für die zusätzlichen Philips-Stufen.

**Lokaler Prüfumfang.** Alle 13 gezielten Fälle mit 164 Assertions bestanden. Der vollständige Lauf unter PHP 8.5.10 bestand mit 1.227 Tests und 14.967 Assertions. Alle 85 JavaScript-Tests, Stil, PHP-Syntax, JSON und Dokumentationsprüfung bestanden. Der Testclient belegt den Versand durch das Modul. Die Wirkung auf konkrete Firmware und außerhalb des Moduls versendete MQTT-Befehle bleiben offen. Die endgültigen Definitionen werden in Arbeitspaket 18 erneut abgeglichen.

### Ergänzende Praxisprüfung mit Build 2766

Auf Symcon 10.0 waren Modul 7.0 Build 2766 (`247e876`) und auf beiden Bridges Extension 6.16, Zigbee2MQTT 2.14.4-dev, Herdsman 11.4.2 und Converter 26.144.0 aktiv. Alle elf verglichenen Dateien stimmten mit dem Entwicklungsbranch überein. Alle 166 Geräteinstanzen waren aktiv und jeweils eindeutig einem der 174 Netzwerkeinträge zugeordnet. Ein weiterer Eintrag hatte keine auswertbare Modellkennung.

- Unter den erkannten Modellen war nur der SONOFF MINI-ZBDIM direkt betroffen. Für `delayed_power_on_time` stimmten Rohwert und Float-Variable mit 0,5 Sekunden überein. Die Definition reichte von 0,5 bis 3.599,5 Sekunden in Schritten von 0,5. Bei wiederholten Meldungen stieg der Aktualisierungszeitpunkt, der Änderungszeitpunkt blieb gleich. Die Standardaktion war vorhanden. Es gab keine eigene Aktion, direkte Ereigniszuordnung oder von der Referenzsuche erkannte Verwendung.
- Bei 28 weiteren Geräten stimmten alle 42 Standardaktionen mit dem Schreibrecht überein. Geprüft wurden 13-mal `backlight_mode`, 21-mal `indicator_mode` und achtmal `calibration`.
- Zwei ältere Variablen außerhalb der Zielmodelle hatten noch eine Standardaktion, obwohl die Eigenschaft in den gespeicherten Exposes und Nutzdaten fehlte. Das betrifft `indicator_mode` beim MINI-ZB1GP und `calibration` beim MINI-ZBRBS. Die aktuellen Eigenschaften `network_indicator` bzw. `motor_travel_calibration_action` und `motor_travel_calibration_status` waren angelegt. Die letzten Aktualisierungen der Altvariablen lagen vor dem Update. Die Referenzsuche ergab keine Treffer. Dynamische Skriptzugriffe sind damit nicht ausgeschlossen.

Die Prüfung blieb lesend. Im geprüften Protokoll gab es keine einschlägigen Warnungen oder Fehler. Keine Schaltung, Kalibrierung, MQTT-Anfrage oder Bereinigung. Null Sekunden und die vier fehlenden Zielmodelle bleiben für die Versionsabnahme offen.

## Spannungswerte und Einheiten

**Arbeitspaket 14 · 21.12.2026 · Modul 7.0 Build 2764**

Ausgangsstand `e441d75` mit Build 2763. Die [Wertverarbeitung](../libs/ModulHelper/VariableValueProcessingHelper.php) leitete die Einheit allein aus der Zahl ab. Sieben der ersten 13 Testfälle scheiterten vor der Korrektur. Ein weiterer Test prüft den Wechsel der Definition innerhalb der MQTT-Verarbeitung.

| Eigenschaft und Rohwert | Vorher | Jetzt |
|---|---:|---:|
| `voltage` mit 400 mV | 400 V | 0,4 V |
| `voltage` mit 401 mV | 0,401 V | 0,401 V |
| `voltage` mit 415 V | 0,415 V | 415 V |
| `voltage` mit 3.000 ohne Einheit | 3 V | 3 V |
| `voltage_1` mit 3.000 mV in der Schalterkachel | 3.000 V | 3.000 mV |

**Datenfluss.** Die gespeicherten MQTT-Rohdaten bleiben unverändert. Für `voltage` gilt die aktuelle numerische Definition der passenden Eigenschaft. Mehrere gleichlautende Angaben sind zulässig. Fehlt eine eindeutige Einheit in mV oder V, werden weiterhin nur Werte über 400 mit 0,001 multipliziert. Diese Annahme kann bei fehlenden Metadaten falsch sein. Die bisherige Multiplikation bleibt für identische Gleitkommawerte erhalten.

Kanalwerte, `battery_voltage` und Ventilspannungen durchlaufen die reguläre Verarbeitung in ihrer eigenen Einheit. Die [Schalterkachel](../libs/Visualization/TileHelpers/MeteredSwitchTileHelper.php) verwendet für Kanalwert und Archivdiagramm dieselbe Einheit. Das Diagramm verwendet die aktuelle Definition. Bei einem früheren Einheitenwechsel kann es historische Abschnitte nicht eigenständig umrechnen.

**Lokaler Nachweis.** Die [14 Fälle](../tests/ConverterCompatibilityCases.php) bestanden mit 156 Assertions. Sie prüfen auch null Volt, identische Wiederholungen, Retain, Teilmeldungen, fehlende und widersprüchliche Einheiten, verschachtelte Eigenschaften, neue oder entfernte Exposes, erneutes Anwenden mit leeren Puffern und beide Schreibwege. Die Aktualisierung der Definition allein schreibt keinen Messwert und sendet keinen MQTT-Befehl. Die Tests bestätigen ID, eigene Darstellung, Archivierung, einen unveränderten historischen Messpunkt und die Daten der Kachel einschließlich Verlauf.

Der vollständige Lauf unter PHP 8.5.10 bestand mit 1.214 Tests und 14.803 Assertions. Alle 85 JavaScript-Tests, der projektweite Stiltest, PHP-Syntax, JSON und Dokumentationsprüfung bestanden. Eine zusätzliche Stilprüfung aller geänderten PHP-Dateien außerhalb der üblichen Dateiauswahl meldete ausschließlich die schon auf dem Ausgangsstand vorhandene Methodensortierung in `VariablePresentationHelper.php`.

### Ergänzende Praxisprüfung mit Build 2764

Beim ersten Bestandsvergleich mit Build 2761 stimmten 46 von 46 vergleichbaren Werten. Nach dem Update waren Symcon 10.0, Modul 7.0 Build 2764 und auf beiden aktiven Bridges Extension 6.16, Zigbee2MQTT 2.14.4-dev, Herdsman 11.4.2 und Converter 26.144.0 bestätigt.

- Von 94 Spannungsvariablen ließen sich 35 mit gespeicherten MQTT-Rohwerten und eindeutigen Einheiten vergleichen. Neun Batteriespannungen von 2.400 bis 2.900 mV ergaben 2,4 bis 2,9 V. Alle 26 Angaben in Volt blieben unverändert. Alle 35 Anzeigen verwendeten V.
- Während der knapp drei Minuten erhielten 34 Variablen neue Meldungen. Bei 13 änderte sich der Messwert, bei 21 nur der Aktualisierungszeitpunkt. Eine eigene Darstellung blieb nutzbar. Bei der archivierten Spannung stimmte der letzte Archivwert mit dem aktuellen Messwert überein. Im Beobachtungszeitraum änderte sich dieser Wert nicht.
- Bei 23 Variablen fehlte ein gespeicherter Rohwert, bei 36 eine passende Spannungsdefinition. Darunter war eine alte Ganzzahlvariable ohne Einheit und ohne aktuellen Rohwert. Ihre Bedeutung bleibt ungeklärt. Bei der nächsten Variablenwartung Zuordnung und Automationen prüfen. Keine automatische Löschung oder Typänderung.
- Die Prüfung war rein lesend. Keine Geräteabfragen, Installationen oder Schreibtests. Im verfügbaren Protokoll gab es keine einschlägigen Warnungen oder Fehler. Die Grenzfälle 400 mV und 415 V sowie Kanalwerte in mV sind weiterhin nur lokal belegt.

## RAW-Export

**Arbeitspaket 13 · 13.1 bis 13.10 abgeschlossen · 21.12.2026 · Modul 7.0 Build 2761**

Ausgangsstand `b3a1f4a`. Beim ergänzenden Test zu Arbeitspaket 12 meldete der RAW-Aufruf für beide gespeicherten Karten das Symcon-Ausgabelimit von 1.048.576 Byte. Die Formulardaten und der DOT-Export blieben lesbar. Eine synthetische Karte mit 2.000 Verbindungen ergab formatiert 1.118.415 Byte und kompakt 478.674 Byte. Bei 6.000 Verbindungen benötigte auch die kompakte Darstellung noch 1.405.474 Byte. Bei zwei Exporten innerhalb derselben Sekunde überschrieb die zweite Instanz das erste Dateipaket.

### Entscheidungen

- Die [Direktausgabe](../NetworkMap/NetworkMapExport.php) erhält das JSON-Format. Vor dem Dekodieren auf den Fehlerwert `''` prüfen. Ohne gespeicherten Stand bleibt die Rückgabe `[]`. Die Obergrenze richtet sich nach [ScriptOutputBufferLimit](https://www.symcon.de/de/llms/developer/special-switches.md). Wenn verfügbar, wird [Current](https://www.symcon.de/de/service/dokumentation/entwicklerbereich/interne-befehlsreferenz/spezialschalter/ips-getoptionex/) verwendet. Sonst gilt höchstens der Standardwert von 1 MiB oder der kleinere gespeicherte Wert. Reserve 4 KiB, bei kleinen Limits höchstens ein Achtel. Bereits erzeugte Skriptausgaben und externe Transportgrenzen sind separat zu berücksichtigen.
- Das bestehende Dateipaket behält den bisherigen Speicherort und Verzeichnisrückgabewert. Zeitstempel plus Zufallsanteil verhindern die beobachtete Kollision. Jeder Aufruf liest die Topologie einmal. Alle Dateien werden zunächst vollständig geschrieben und dann einzeln umbenannt. JSON wird zuletzt sichtbar. Ein Prozessabbruch zwischen den Umbenennungen kann unvollständige Dateisätze hinterlassen.
- Die private Einzeldatei und die [Blockübertragung](../NetworkMap/NetworkMapTransfer.php) benötigen keine Änderung des Symcon-Limits. Der vorhandene gemeinsame JSON-Listenhelfer teilt Listen zwischen Elementen auf. Hier müssen auch einzelne große Felder und die exakten Bytes des Dokuments übertragbar sein. Der Client dekodiert jeden Base64-Block separat und vergleicht Länge sowie SHA-256 der zusammengesetzten Daten. Die Sperre gilt pro Instanz und nur während eines Aufrufs. Abgelaufene Kennungen werden beim Zugriff und durch einen Minutentimer bereinigt. Der Neustart verwirft den flüchtigen Index. Die nächste Initialisierung bereinigt verwaiste Kopien.
- Die Dateiausgabe umgeht die Grenze für die Rückgabe an ein Skript. Sie benötigt weiterhin Platz für die gelesene Topologie, die jeweilige Darstellung und die Dateien. Die Entpackgrenze von 64 MiB im [Speicherhelfer](../libs/DataCompressionHelper.php) bleibt unverändert. Die vollständige JSON-Datei wird beim Start im Speicher erzeugt. Einzelne Leseaufrufe holen nur den angeforderten Bereich.

### Prüfnachweis

Die [16 neuen Fälle](../tests/NetworkMapExportTest.php) prüfen die unveränderte kleine Ausgabe, die Bytegrenze, alternative Exporte, zeitgleiche Instanzen, Änderungen während des Schreibens, Lesereihenfolge, Sperre, Abbruch, Datenverlust, unzulässige Zugriffe, Ressourcenbegrenzung und Bereinigung. Die drei großen Testdatenmengen laufen in separaten PHP-Prozessen, um sie vom Speicherbedarf des kumulierten Testlaufs zu trennen. Die identischen Aufrufbeispiele der beiden Anleitungen wurden mit den generierten Skriptfunktionen im lokalen Testsystem geprüft. 622 Byte in einem Block und 3.100.122 Byte in 48 Blöcken ergaben jeweils den ursprünglichen Inhalt. Die Freigabe wurde anschließend kontrolliert.

Eine zusätzliche Parallelprüfung mit zwei zeitgleich laufenden PHP-Prozessen erzeugte bei identischem Zeitstempel im selben Verzeichnis je zwölf Dateisätze. Alle 72 Dateien waren vorhanden. Alle JSON-Dateien enthielten die vollständigen Testdaten und passten zu den zugehörigen DOT- und PlantUML-Dateien.

Der vollständige lokale Lauf unter PHP 8.5.10 bestand mit 1.200 Tests und 14.647 Assertions bei unverändertem Speicherlimit von 128 MiB. Alle 85 JavaScript-Tests, StylePHP, PHP-Syntax, JSON- und Dokumentationsprüfung bestanden.

### 13.10 · Praxisprüfung für beide gespeicherten Karten

Vor dem Export waren Symcon 10.0, Modul 7.0 Build 2761 und Extension 6.16 auf beiden Bridges bestätigt. Beide nutzten Zigbee2MQTT 2.14.4-dev mit Herdsman 11.4.2 und Convertern 26.144.0. Das wirksame Ausgabelimit blieb bei 1.048.576 Byte. `Z2M_ExportNetworkMapRaw()` lieferte beide Karten vollständig als kompaktes JSON.

| Karte | Knoten | Verbindungen | Direkt in Byte | Formatiert in Byte | Blöcke zu höchstens 65.536 Byte |
|---|---:|---:|---:|---:|---:|
| A | 98 | 1.909 | 707.809 | 1.298.727 | 20 |
| B | 102 | 1.990 | 739.169 | 1.355.217 | 21 |

- Beide Dateipakete entstanden in derselben Sekunde unter unterschiedlichen Namen. Die JSON-Datei je Paket und die private RAW-Datei stimmten bytegleich mit der erneut formatierten Direktausgabe überein. DOT und PlantUML entsprachen den jeweiligen Einzelabrufen.
- Alle 41 Blöcke wurden über MCP übertragen und einzeln dekodiert. Länge, SHA-256 und rekonstruierter JSON-Inhalt stimmten je Karte. Der erste Block war wiederholt identisch. Die jeweils andere Instanz erhielt `not_found`, die Indizes `-1` und `chunks` ergaben `invalid_index`.
- Pro Karte wurde eine Übertragung ausdrücklich beendet und eine zweite bis zum Ablauf nach 300 Sekunden belassen. Vor einem weiteren Leseversuch bestätigten Dateibestand und inaktive Timer die automatische Bereinigung. Nach Freigabe und Ablauf war kein Zugriff mehr möglich.
- Alle acht regulären Testdateien und vier temporären Kopien wurden entfernt. Die sechs vorhandenen Exportdateien und beide gespeicherten Karten blieben unverändert. Beide MQTT-Sitzungen blieben stabil. Es gab keine neuen Scans, Schaltbefehle, Konfigurationsänderungen oder relevanten Protokollfehler.

**Prüfgrenze.** In beiden älteren Topologien fehlte das optionale Feld `base_topic`. Der erste Zugriff darauf erzeugte einen Hinweis im temporären Prüfskript. Die aktuelle Zuordnung wurde über Gateway und konfiguriertes Basistopic geprüft. Die historische Herkunft lässt sich daraus allein nicht belegen. Eine auch kompakt übergroße Karte wurde nur lokal simuliert. Für die beiden geprüften Karten ist keine weitere Anpassung erforderlich.

## Wiederverbindung und Versionswechsel

**Arbeitspaket 12 · 20.12.2026 · Modul 7.0 Build 2760**

Ausgangsstand `277e089`. [Änderung 34060](https://github.com/Koenkk/zigbee2mqtt/pull/34060) verkürzt die Pause zwischen den Lesezugriffen nach der Wiederanmeldung eines Zigbee-Geräts. Die [Hilfsfunktion](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/lib/util/utils.ts) erwartet Sekunden. Die Änderung betrifft weder den MQTT-Verbindungsaufbau noch die Zeitvorgaben für Symcon-Anfragen.

### Abgleich der Leseroutine

Die jeweilige Originalfunktion `retrieveState` lief isoliert mit simulierter Uhr, zusammengefassten Anmeldungen und einem Test-Converter. Die Zeitpunkte beziehen sich auf die letzte Anmeldung bei sofortiger Rückkehr der Leseaufrufe. In realen Geräten kommt deren Laufzeit hinzu.

| Zigbee2MQTT | Pause | Zustand | Helligkeit | Farbe oder Farbtemperatur |
|---|---:|---:|---:|---:|
| [2.14.4](https://github.com/Koenkk/zigbee2mqtt/blob/2.14.4/lib/extension/availability.ts) | 500 s | 2 s | 502 s | 1.002 s |
| [2.14.4-dev, 62eabeff](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/lib/extension/availability.ts) | 250 ms | 2 s | 2,25 s | 2,5 s |

In beiden Ständen genügte bei bekanntem Zustand `OFF` die erste Abfrage. Bei `ON` folgte nach einem simulierten Lesefehler der Helligkeit weiterhin die gemeinsame Abfrage für Farbe und Farbtemperatur. Die Modulprüfung spielt die Meldungen ohne reale Wartezeit ein. Aus dem zeitlichen Abstand allein lässt sich keine Befehlsbestätigung ableiten.

### Fehlernachweise und Kompatibilität

| Bereich | Ergebnis |
|---|---|
| Geräte und Automationen | Die Folge offline, online, online aktualisiert den Gerätestatus dreimal. Die Zustandsmeldung aktualisiert die bestehende Variable. Ein offener Schaltbefehl erhält weiterhin sein eigenes Ergebnis. Auf beiden Befehlswegen wurde `TOGGLE` genau einmal veröffentlicht. |
| Verfügbarkeit | Während einer Unterbrechung eingetroffene Meldungen konnten nach der Rückkehr noch als aktuell erscheinen. Die Bridge verwirft sie bei inaktivem MQTT-Client oder gemeldetem Bridge-Ausfall. Nach Wiederverbindung bleiben gültige Verfügbarkeitsmeldungen mit Retain-Flag zulässig. |
| Bridge und Extension | Vor der Korrektur bestätigten verspätete Antworten mit und ohne ID noch offene Anfragen nach einem Bridge-Neustart. Die Zuordnung prüft jetzt die Sitzung. Die bestehende Sperrfrist für Antworten ohne ID bleibt bei gleichem Client, Basistopic und Antworttopic über einen Verbindungswechsel hinweg wirksam. |
| Watchdog | Eine alte positive Antwort konnte nach einer kurzen Unterbrechung oder einem Versionswechsel den letzten Kontakt aktualisieren. Erst eine passende neue Antwort bestätigt den Kontakt. Ein gespeichertes `online` unterbricht die offene Prüfung nicht. Alarmhistorie und Verzögerung bleiben erhalten. |
| RAW-Netzwerkkarte | Eine alte Antwort mit passender ID konnte nach der Wiederverbindung die Topologie ersetzen. Der Scan prüft jetzt auch die flüchtige Sitzung. Die fortlaufende ID bleibt über einen Reset hinweg eindeutig. Auch bei bereits bestätigter MQTT-Veröffentlichung bleibt die letzte Karte erhalten. Ein neuer Scan erfordert einen manuellen Start. Die separate Bridge-Variable für eingehende Netzwerkkarten bleibt eine passive Anzeige. |

**Lokale Abschlussprüfung.** 22 zusätzliche Fälle in [MQTTReconnectTest](../tests/MQTTReconnectTest.php) und [MQTTConcurrencyTest](../tests/MQTTConcurrencyTest.php). Der vollständige Lauf einschließlich Arbeitspaket 8 bestand mit 1.184 PHP-Tests und 14.478 Assertions. Alle 85 JavaScript-Tests, StylePHP, PHP-Syntax, JSON und Dokumentationsprüfung bestanden.

**Prüfgrenze und Wiedervorlage.** Die isolierte Leseroutine und die Modulprüfungen mit MQTT-Testclient ersetzen keinen Test des vollständigen Zigbee2MQTT-Dienstes mit Funkgeräten. Es gab keine produktive Unterbrechung und keinen realen Scan. Vor dem nächsten Versionswechsel den veröffentlichten Tag, die tatsächlich enthaltenen Converter und den Befehlsparser abgleichen. Die PHP-Tests mit dem Filter `MQTT|BridgeTest|NetworkMapTest|AvailabilityTest` und anschließend die vollständige Suite erneut ausführen.

## Weitere Geräte und Ereignisse

**Arbeitspaket 11 · 20.12.2026 · Modul 7.0 Build 2759**

Ausgangsstand `e542f7c`. Der Vergleich umfasst [Converter 26.144.0](https://github.com/Koenkk/zigbee-herdsman-converters/releases/tag/v26.144.0), die übernommenen Änderungen und separat die offenen Vorschläge des [Arbeitsplans](WORK_PLAN.md). [21 neue Regressionstests](../tests/ConverterCompatibilityCases.php) verwenden synthetische Expose-Ausschnitte und MQTT-Nachrichten. Sie prüfen den Modulablauf einschließlich der Befehle am Testclient. Sie simulieren weder die Funkstrecke noch die physische Gerätefunktion.

| Bereich | Ergebnis |
|---|---|
| Heiman S1-TL | Vor der Korrektur verdeckte ein negatives Rauchbit den Voralarm. Die Sicherheitskachel wertet `prealarm`, `alarmed` und `critical_alarm` getrennt aus. Eine unbekannte Stufe warnt. Ein noch aktiver Rauchalarm bleibt beim Rücksetzen der Stufe sichtbar. |
| Heatzy Micro Duo | Der Skriptweg konnte trotz fehlender Standardaktion eine Schutzschwelle senden. Die Befehlsprüfung sperrt die geschützten Mess- und Alarmfelder auch in gemischten Aufträgen vor der MQTT-Veröffentlichung. Ein erneuter Alarm bleibt ein eigenes Ereignis. Abkühlung setzt `last_alarm` nicht zurück. |
| IMOU ZD1-EN und ZD2-EN | Der offene Vorschlag entspricht dem getesteten Kontaktmodell. [Migrationsfälle](../tests/ImouCompatibilityCases.php) prüfen die alte Alarmrichtung, unabhängige Alarme und den Rückwechsel. Keine zweite Invertierung. |
| Third Reality 3RSP02028BZ | Mit neuen Exposes gelangen die sechs Messgrößen in GET. Der Energie-Reset fällt aus GET heraus. Vorhandene Variablen bleiben erhalten. |
| Oz Smart Things | Die sechs NoMeter-Varianten adressieren die Relais mit `state_lN`. LED-Farbe und Helligkeit je Kanal sowie die Hintergrundbeleuchtung werden getrennt gesendet. Die Kodierung von DP 107 bleibt beim Converter. |
| Aqara KD-R01D und Lutron Z3-1BRL | Identische Tastendrücke und Drehereignisse werden mehrfach übernommen. Der Lutron-Helligkeitswert verwendet den direkten Schreibweg. Die Gestenauswertung und die Antwort auf die Zigbee-Leseanforderung bleiben beim Converter. |
| Moes ZM9LT1 | Die Kennung ist im Entwicklungszweig ergänzt und fehlt in [26.144.0](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/devices/tuya.ts). Der getestete Vertrag des TS0011-Schaltmoduls trennt `countdown` und `state`. Kein lokales Umschalten bei null Sekunden. |
| Legrand 067646 und 067776A | Offene Vorschläge simuliert. Die verkürzte Aktionsliste erzeugt keine Ersatzmeldung. Bei der Rollladensteuerung ändert ein Positionswert allein den Bewegungsstatus nicht. Ein gemeldetes `stopped` mit `moving=false` beendet ihn. |
| AVATTO TS0601_thermostat_14 | Die Simulation prüft `state` mit und ohne SET-Recht, erneute Anlage, Neustart und Rückwechsel. Entfallene Modulaktionen bleiben gesperrt. IDs, letzte Werte und eigene Aktionen bleiben erhalten. Die Einzelaktualisierung kann eine bisher fehlende Modulaktion hinzufügen. Die Sammelaktualisierung kann eine zuvor entzogene Modulaktion wiederherstellen. [Zugriffswechsel](../tests/DeviceUpdateCases.php) und [Befehle](../tests/ConverterCompatibilityCases.php) mit `--filter Avatto` prüfen. Kein Live-Test am Ventil. |
| Tuya TO-Q-SA1 | Eine reine Energiemeldung schreibt keinen der drei Momentanwerte. Enthält eine MQTT-Meldung erneut identische Messwerte, werden sie wie bisher aktualisiert. Der Symcon-Zeitpunkt belegt dann den Empfang, keine neue physische Messung. Kein Modul-Timer und kein Schreiben auf DP 109. |

**Lokale Abschlussprüfung.** 1.162 PHP-Tests mit 14.278 Assertions, 85 JavaScript-Tests, PHP-Syntax, StylePHP, JSON und Dokumentationsprüfung bestanden. Die Testdaten enthalten keine privaten Gerätezuordnungen.

**English.** Synthetic tests cover alarm levels, read-only telemetry, repeated action events, individual switch channels, countdowns and changes to thermostat controls. The five open converter proposals were evaluated separately. No live device commands were used for this package.

## Lichtgruppen, Szenen und Überblendzeiten

**Schreibschutz · 25.12.2026 · Ausgangsstand `dd8d35c`.** Nach dem [Abgleich des Gruppencaches in Zigbee2MQTT dev](https://github.com/Koenkk/zigbee2mqtt/commit/d261bc11ab2543bd6e2a3b3ea9a898e9f56b036e) wurde der Schreibweg separat geprüft. Die [Gruppentests](../tests/GroupTest.php) wechseln von Farblicht zu Dimmer und Schalter und zurück. Sie prüfen Standardaktion, eigene Aktion, Variablen-ID, letzte Werte, erneutes ApplyChanges, fehlendes SET-Recht, Teilantworten und XY/HS ohne Farbmodus. Der lokale Testclient erfasst direkte Befehle über Gruppenname und ID sowie eine unabhängige Zielgruppe. Keine Prüfung an einem realen Broker, Gerät oder Symcon-Kernel.

**Arbeitspaket 10 · 20.12.2026 · Modul 7.0 Build 2758**
Ausgangsstand `d50b353`. [Plan und Kompatibilitätsregeln](WORK_PLAN.md). Die Tests bilden Meldungen von [2.14.4](https://github.com/Koenkk/zigbee2mqtt/blob/2.14.4/package.json) und [2.14.4-dev](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/package.json) lokal nach. Beide Versionen wurden anhand ihrer Implementierung verglichen. Es liefen keine zwei vollständigen Zigbee2MQTT-Installationen im Test.

| Teilpaket | Nachweis und Grenze |
|---|---|
| 10.1–10.2 | [Extension-Tests](../tests/ExtensionsTest.cjs) für 6.16 (2.x) und 6.12 (1.x). Die Summe der Fähigkeiten berücksichtigt benannte Endpunkte und beide Farbmodelle, auch wenn sie dieselbe Eigenschaft verwenden. Fehlende Definitionen, unklare Endpunkte und fehlende Mitgliederlisten sind kein Nachweis einer leeren Gruppe. |
| 10.3–10.4 | [Gruppentests](../tests/GroupTest.php) prüfen Teilmeldungen, leere Listen, falsche Gruppen, widersprüchliche Endpunkte, konkurrierende Abfragen, erneutes ApplyChanges und FM_CONNECT. Die letzte passende Lampe entfällt und kehrt zurück. Die Wartung schützt die ursprüngliche Variable auch bei einer älteren Auswahl. Der Wert bleibt bis zur neuen Meldung erhalten. Ein Retain hebt die Filterung nicht auf. Ein vollständiger Neustart der Hardware war nicht Bestandteil der Simulation. |
| 10.5 | Speichern, direkte Helligkeitsbefehle und wiederholte Abrufe verwenden getrennte Testgruppen mit einem gemeinsamen Mitglied. Eine zweite Gruppe behält ihre Farbe. Gespeicherte Szenenmetadaten und Gruppenoptionen bleiben beim Abruf unverändert. Drei gleichlautende Helligkeitswerte führen zu drei Aktualisierungen. Damit ist der Modulablauf geprüft, der Szenenspeicher einer echten Lampe bleibt ungeprüft. |
| 10.6 | Formular und [Bridge-Tests](../tests/BridgeTest.php) prüfen null Sekunden, Dezimalkomma im Formular, Exponentialschreibweise und unzulässige Eingaben. Der Einzelbefehl überträgt eine explizite Null unverändert. Die API erwartet eine JSON-Zahl oder `null` zum [Entfernen der Option](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/lib/util/settings.ts). |
| 10.7 | Deutsche und englische Benutzeranleitungen sowie Änderungslisten abgeglichen. Der lesende Bestandsvergleich mit Extension 6.15 ergab bei den erfassten Lichtgruppen keine zusätzlichen Helligkeits-, Farb- oder Farbtemperaturwerte außerhalb der Exposes. Die verfügbaren Bestände belegen weder Gruppen mit gemeinsamem Endpunkt noch einen realen Szenenabruf. Keine Installation, Veröffentlichung oder Änderung an Geräten. |

**Upstream-Beobachtung.** Bei [unbekannten Mitgliedern](https://github.com/Koenkk/zigbee2mqtt/pull/34064) bleibt die Vollständigkeit entscheidend. Ein geänderter [Gruppencache](https://github.com/Koenkk/zigbee2mqtt/pull/34070) kann die eingehenden Werte ändern. [Szenenkopien](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14202) betreffen den Converter. Keine dieser vorgeschlagenen Änderungen wird für die Modulkorrektur vorausgesetzt.

**Praxisprüfung nach dem Update.** Build 2758 und Extension 6.16 wurden vorab bestätigt. Nach jeweils einem freigegebenen Abruf für die noch ausstehenden Gruppen meldeten alle Instanzen vollständige Lichtfähigkeiten. Vorhandene Variablen behielten ihre IDs, Werte und Aktionen. Zusätzliche Exposes führten zu neuen Variablen. Keine überzähligen Lichtwerte im geprüften Gruppenspeicher. Keine Schaltbefehle oder Änderungen an Szenen und Mitgliedschaften.

**Optionaler aktiver Versuch.** Für einen aktiven Versuch nur eindeutig zugeordnete Testleuchten verwenden. Zuvor alle betroffenen Gruppen, Automationen und Ausgangswerte erfassen und einen freien Szenenplatz bestätigen. Bei Fremdschaltungen oder unklaren Antworten stoppen und den Istzustand neu prüfen. Nur eigene Teständerungen zurücknehmen, die Testszene entfernen und abschließend die ursprünglichen Einstellungen und Mitgliedschaften vergleichen.

**English.** Local tests cover complete and partial group definitions, changes in endpoint support, retained reports, repeated scene recalls, direct commands and transition validation. The read-only inventory used the previous extension. New firmware or extension deployment and physical scene tests were outside this check.

## Gerätekompatibilität und bestehende Automationen

**Arbeitspaket 9 · Entwicklung und lokale Abschlussprüfung · 20.12.2026**
Modul 7.0 ab `ecab565` (Build 2748), Branch `Symcon-9.1_MQTT5`. Der Ausgangsstand enthielt bereits die Testfälle und den gemeinsamen Migrationscode. Die gebündelten Extensions 6.15 für Zigbee2MQTT 2.x und 6.11 für 1.x übermitteln die Firmware in den Gerätedetails. Keine Installation oder Änderung an einem laufenden System.

### Ergebnis und Nachweise

- 9.1–9.6 untersuchten die sechs Gerätefamilien und legten den [Migrations- und Ereignisvertrag](../Device/README.md#nach-einem-geräte--oder-converter-update) fest. 9.7–9.8 belegten die Fehler und führten die gemeinsame Prüfung ein. Die aktuelle [Testdokumentation](../tests/DeviceCompatibility.md) beschreibt die daraus abgeleiteten allgemeinen Prüfungen.
- 9.9a–b prüfen die Entscheidung im Formular für Yale und Sunricher gegen Gerätezuordnung, Variablen-ID und Definitionsstand. Weder Bestätigung noch Neustart erzeugen eine Schaltung oder ein Ersatzereignis. Ältere Yale-Endpunktvariablen bleiben erhalten. Die Freigabe erfasst den typisierten Weg. Ein gültiger expliziter MQTT-Auftrag kann weiterhin schalten.
- 9.9c–e schützen entfallene Zeitpläne, prüfen die Firmware und erhalten getrennte Kanalzuordnungen. Der [Mehrkanalfehler](https://github.com/Koenkk/zigbee2mqtt/issues/34071) ist im geprüften Stand weiterhin relevant. Die generische TOGGLE-Angabe allein reicht für diese Geräte nicht aus.
- 9.9f aktiviert die IMOU-Spiegelung nur bei nachgewiesenem Definitionswechsel. [Der Vorschlag für IMOU](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14219) war beim Abgleich noch ein Entwurf. Es wurde kein produktiver Converter-Wechsel vorausgesetzt.
- 9.10 verglich [Converter 26.144.0](https://github.com/Koenkk/zigbee-herdsman-converters/releases/tag/v26.144.0) und [Zigbee2MQTT dev](https://github.com/Koenkk/zigbee2mqtt/blob/62eabeff0240671ca6f56c4b0786bc71dad178d4/package.json#L60-L61). Die Tests simulieren MQTT, Endpunkte und Gerätedaten ohne Funkhardware. 1.125 PHP-Tests mit 13.623 Assertions und 76 JavaScript-Tests bestanden. Alle 53 anfänglichen Fehlerfälle sind enthalten. Die Strukturprüfung läuft über [LibraryTest](../tests/LibraryTest.php). Es gibt kein eigenes Node-Paket mit Lockfile und damit keinen projektspezifischen Abhängigkeitsaudit.
- Chromium 158, lokale Sicherheitskachel im iframe, synthetische Zustände für Schloss und Kontakt, jeweils 15 Detailzeilen. Bei 256 × 240, 380 × 360 und 640 × 480 Pixeln kamen jeweils acht echte Radereignisse an. Die Detailliste scrollte von 0 bis 396, 354 beziehungsweise 234 Pixel und zurück. Beide Grenzen hielten. Die langen Warntexte blieben innerhalb der Hauptansicht. Die native Konsole, ein echter Symcon-Kernel und die Reihenfolge paralleler produktiver Skripte wurden damit nicht geprüft.

### 9.11a–f · Zemismart ZMS-206EU-3 · 20.12.2026

- **9.11a.** In [Converter 26.144.0](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/devices/zemismart.ts#L770-L855) verwenden L1–L3 die Datenpunkte 1–3 und `state` den separaten Datenpunkt 13. Der [Tuya-Empfang](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/lib/tuya.ts#L4234-L4257) verarbeitet die gelieferten Datenpunkte einzeln. Der [Schreibweg](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/lib/tuya.ts#L3507-L3550) kann den Sollwert optimistisch zurückgeben. Eine MQTT-Meldung belegt daher weder die Stellung aller Relais noch eine frische Meldung vom Gerät. Der Datenpunkt-Converter hat keinen eigenen Leseweg für `state`.
- **9.11b–e.** Auf Build 2750 erzeugte die alte Kachel aus gespeichertem `ON` einen `OFF`-Auftrag. Ohne Archivwahl brach das Skript beim Zugriff auf `null` ab. In kurzen Ansichten waren die letzten Kanäle unerreichbar. Die [neuen Regressionstests](../tests/DeviceCompatibility.md#kriterien-für-neue-fälle) sichern explizite Gesamtbefehle und die bisherige Ereignissemantik ab. Die Kachel sperrt alte Gesamt-Umschaltaufrufe und bietet bei fehlender Berechtigung oder eigener Aktion keine aktive Gesamttaste. Direkte Automationen behalten ihre bisherigen Wege und Variablen.
- **9.11f.** Lesender Vergleich mit Symcon 10.0, Modul 7.0 Build 2750, Extension 6.15 und Zigbee2MQTT 2.14.4-dev. Bei drei Geräten aktualisierten sich alle neun Kanalzeitstempel, während die Gesamtwerte mehrere Monate alt blieben. In beiden untersuchten Meldungsspeichern fehlte `state`. Weder Einzel- noch Gesamtbefehle wurden an Geräte geschickt. Ob und wann die Firmware Datenpunkt 13 zurückmeldet und welche Relais sie dabei schaltet, bleibt ohne Schreibtest offen.
- **Lokale Abnahme.** 1.130 PHP-Tests mit 13.670 Assertions und 82 JavaScript-Tests bestanden. Im isolierten Browser erreichte das Mausrad bei 292 × 164 Pixeln beide Enden der vier Zeilen (0–72–0 Pixel) und des Verlaufs (0–152–0 Pixel). Zwölf Kanäle bei 292 × 192 Pixeln ergaben 0–380–0 Pixel. Bei 292 × 264 und 380 × 360 Pixeln waren alle vier Zeilen gleichzeitig erreichbar. Explizite Befehle und Kanalaktionen wurden lokal abgefangen. Die korrigierte Kachel wurde hier weder auf dem Produktivsystem installiert noch in der nativen Konsole geprüft.
- **Bild- und Bedienprüfung.** Die statische Vorschau der drei installierten Kacheln bestätigte die abgeschnittenen Kanalzeilen auf Build 2750. Eine Kachel reservierte Platz für die Messwertnavigation. Im lokalen Nachbau kürzte dies zunächst die Beschriftung der Gesamtbefehle. Nach Anpassung passten alle Beschriftungen in die verfügbare Breite. Zwei isolierte Frames mit Messwertnavigation bei 192 × 164 und 292 × 164 Pixeln empfingen jeweils zwei Mausradereignisse. Die Listen scrollten unabhängig 0–94–0 und 0–72–0 Pixel. Aktualisierungen alle 1,5 Sekunden erhielten die Position. Der Browser protokollierte einen `MutationObserver`-Fehler auch bei zwei leeren Frames ohne Modulskript.

### 9.11g–i · Kachel und Automationen des ZMS-206EU-3 · 20.12.2026

**9.11g · Installierter Stand.** Symcon 10.0, Modul 7.0 Build 2753, Extension 6.15, Zigbee2MQTT 2.14.4-dev und Converter 26.144.0. In der statischen Vorschau der drei nativen Kacheln stimmten alle neun Kanalzustände mit Symcon überein. Jede Kachel zeigte zwei getrennte Gesamttasten ohne Zustandsvorauswahl. Bei 292 × 292 und 380 × 360 Pixeln waren alle Zeilen gleichzeitig sichtbar. Bei 292 × 192 und 192 × 192 Pixeln erreichte die Liste beide Enden und kehrte zum Anfang zurück (72 bzw. 93 Pixel Scrollweg). In der kleinsten Ansicht fehlten anfangs sechs Pixel der L1-Taste. Die statische Vorschau prüft keine laufende Übertragung von Zustandsänderungen.

**9.11h.1–2b · Lesender Befund an einem Schalter.** Die Suche nach direkten Variablenverweisen und Auslösern allein erfasste vier aktive Ereignisse mit den Kanälen als Aktionsziel nicht. Die Ereignisse unter den Zielvariablen wurden deshalb zusätzlich geprüft.

| Kanal | Beobachtung | Grenze |
|---|---|---|
| L1 | Zwei Ereignisse folgen einer externen Leuchte. Die Vergleichsgeräte zeigten abweichende Zustände. | Keine erhaltene Ausführungsspur für diesen Pfad. |
| L2 | Keine zugehörige Ereignisaktion gefunden. | Daraus lässt sich kein freier Relaisausgang ableiten. |
| L3 | 24 beobachtete Wechsel verliefen vom Dimmer über ein Ereignis zu L3, je zwölf pro Richtung. | Die Leistungsmessung gehört zum Dimmer. Ein elektrischer Rückweg bleibt möglich. |

Im untersuchten Bridge-Bestand waren für das Ziel keine direkten Bindungen oder Gruppenzuordnungen erkennbar. Zehn Vergleiche über mehr als zwei Meldeintervalle umfassten drei neue Gerätemeldungen. Die Kanalzustände und Ausführungszeitpunkte blieben stabil. Der historische Gesamtwert fehlte in beiden Meldungsspeichern. Weder diese Beobachtungen noch die Relaisparameter oder die verfügbaren Unterlagen belegen die physische Anschlussart der drei Ausgänge.

**9.11h.6 · Entscheidung.** Der lesende Teil ist abgeschlossen. 9.11h.3–5 bleiben auf Wunsch zurückgestellt. Es gab keinen Schreibversuch und keinen Rückstellbedarf. Wirkung und Rückmeldung von Datenpunkt 13 am realen Gerät sind offen. Vor einer Wiederaufnahme alle drei Anschlüsse und mögliche Rückwirkungen klären, Automationen und Zuordnung erneut prüfen und die Ausgangszustände frisch erfassen. Bei Fremdbedienung, Zeitüberschreitung oder Widersprüchen abbrechen. Nur eindeutig testbedingte Kanaländerungen zurückführen. Weder alte Vergleichswerte noch der gespeicherte Gesamtwert sind Rückstellziele.

**9.11i · Lokale Korrektur.** Bei höchstens 280 Pixeln Breite und 200 Pixeln Höhe beginnt die Schalterliste 14 Pixel weiter oben. Tastenmaße, Befehle und Ereignisverarbeitung bleiben gleich. Im Browser mit synthetischen Daten und 192 × 164 Pixeln Nutzfläche wechselte der untere Rand von L1 von sieben Pixeln außerhalb auf sieben Pixel innerhalb der Liste. Mit und ohne Messwertnavigation blieb die Position nach sieben Aktualisierungen erhalten. Beide Listen scrollten per Mausrad von 0 bis 80 Pixel und zurück.

| Nutzfläche | Prüfung mit synthetischen Daten |
|---|---|
| 240 × 164 | L1 vollständig sichtbar, Scrollweg 58 Pixel ohne und 84 Pixel mit Messwertnavigation, jeweils zurück zum Anfang. |
| 292 × 164 | Beide Listen von 0 bis 72 Pixel und zurück. |
| 380 × 332 | Gesamtbefehle und drei Kanäle gleichzeitig sichtbar. |
| 292 × 192 | Zwölf Einzelkanäle, Scrollweg 380 Pixel und zurück. |

Der bereits bei leeren Frames beobachtete `MutationObserver`-Fehler trat erneut auf. Beim Laden, Aktualisieren und Scrollen löste die Kachel keine Aktion aus.

**9.11i · Nachprüfung auf dem Produktivsystem mit Build 2755.** Der Symcon-Kernel und die installierte `library.json` meldeten Modul 7.0 Build 2755. Die Modulverwaltung bestätigte [Commit `2f0d5b9d`](https://github.com/Burki24/Zigbee2MQTT/commit/2f0d5b9dd370e6c6562c4508d41130903389a6d3) auf `Symcon-9.1_MQTT5`. Die installierte Kachelvorlage stimmte mit diesem Stand überein. Symcon 10.0, Zigbee2MQTT 2.14.4-dev und Converter 26.144.0 blieben unverändert. Die zugehörige Bridge meldete Extension 6.15 als geladen und aktuell.

Die statische MCP-Vorschau der drei nativen Schalterkacheln zeigte in jedem Format alle neun Kanalzustände korrekt. Die Werte und Änderungszeitpunkte blieben unmittelbar vor und nach dem Erzeugen der jeweiligen Vorschau gleich. Die beiden Gesamttasten hatten keine Zustandsvorauswahl. Alle Beschriftungen waren nach dem Laden lesbar, auch neben der Messwertnavigation.

| Kachelgröße mit Kopfzeile | Ergebnis bei allen drei Schaltern |
|---|---|
| 192 × 192 Pixel | Bei 192 × 164 Pixeln Nutzfläche wuchs die Listenhöhe von 96 auf 110 Pixel. Die L1-Taste war vollständig sichtbar und hatte unten acht Pixel Platz. Das Mausrad erreichte L3 und den Listenanfang (0 → 79 → 0 Pixel). |
| 292 × 192 Pixel | Beide Gesamttasten und L1 vollständig sichtbar. Scrollweg 0 → 72 → 0 Pixel. |
| 292 × 292 Pixel, dunkle Ansicht | Gesamtbefehle und alle drei Kanäle gleichzeitig sichtbar. |
| 380 × 360 Pixel | Gesamtbefehle und alle drei Kanäle gleichzeitig sichtbar. |

Der Anschnitt aus Build 2753 ist behoben. Die gemeinsame Vorschau protokollierte erneut einen `MutationObserver.observe`-Fehler. Bei der direkten HTML-Einzelansicht mit Messwertnavigation trat er nicht auf. Die Ursache bleibt offen. Darstellung und Scrollen funktionierten. Die statische Vorschau belegt den Anfangszustand. Live-Pushs und die physische Schaltwirkung wurden nicht geprüft. Es gab keine Schaltbefehle oder Konfigurationsänderungen.

### 9.12 · Abschluss von Arbeitspaket 9 · 20.12.2026

Arbeitspaket 9 ist einschließlich der lesenden Kachelprüfung auf Build 2755 im vereinbarten Umfang abgeschlossen. Der Schreibtest 9.11h.3–5 bleibt zurückgestellt. Bei der lokalen Abschlussprüfung bestanden alle 1.130 PHP-Tests mit 13.670 Assertions und 83 JavaScript-Tests. Die PHP-Suite enthält 149 Kompatibilitätsfälle einschließlich der 53 ursprünglichen Fehlerfälle und der fünf Zemismart-Fälle. Die 14 Strukturtests sind ebenfalls enthalten. Der PHP-Stilcheck fand in 95 Dateien keine Abweichung. JSON-Prüfung und Dokumentationsabgleich bestanden. Für die übrigen Gerätefamilien gelten die simulierten Nachweise. Ein Yale-Schloss stand für eine Hardwareprüfung nicht zur Verfügung.

### Vorgehen bei einer späteren ergänzenden Praxisprüfung

1. Nach separater Zuordnung und Freigabe des Zielsystems zunächst ausschließlich Modulstand, Extension und vorhandene passende Zigbee2MQTT-Instanzen lesen. Kein Installieren, Reload, MQTT-Auftrag oder Ändern einer Schutzfunktion. Ohne passendes Yale-Gerät entfällt der Hardwaretest. Schlösser außerhalb von Zigbee2MQTT bleiben ausgeschlossen.
2. Pro vorhandenem Modell Definition, Endpunkte, aktuelle und historische IDs, Benutzeraktionen und bekannte Ereignisverknüpfungen abgleichen. Keine Codes oder privaten Nutzlasten protokollieren. Bei ungeklärter Zuordnung abbrechen. Fehlende Modelle als ausschließlich simuliert kennzeichnen.
3. Ohne Auslösen einer Aktion regulär eingehende Meldungen, Aktualisierung und Änderung getrennt beobachten. In der nativen Konsole Status, Warnungen und Detailansicht einschließlich Scrollgrenzen prüfen. Keine Bestätigung der Freigabe oder Richtungswahl. Bei Abweichungen die betroffenen Automationen vor jeder Umstellung einzeln prüfen.
4. Eine spätere aktive Probe benötigt eine eigene Freigabe pro Gerät und Wirkung. Vor einem Rückwechsel Skripte und Zuordnungen sichern, nach dem Wechsel die aktuelle Definition prüfen und erst dann betroffene Automationen wieder zulassen.

**English summary.** All 149 compatibility cases passed, including the original 53 failures and five Zemismart cases. See the [migration guide](../Device/README.en.md) for action approvals, event semantics and rollback. On build 2755 the static preview matched all nine channel values across three switches in four sizes. At 192 × 192 pixels the L1 button now clears the bottom edge by eight pixels. Scrolling reached L3 and returned to the top. The shared preview logged a MutationObserver error that did not recur in the direct single-tile view. Live push updates were outside this check. The physical wiring remains unknown. The deferred data point 13 write test leaves relay behaviour and device feedback unverified.

## MQTT-Befehle und Empfängerzuordnung

**Arbeitspaket 8 abgeschlossen · Work package 8 completed** · 20.12.2026

### Abschlussbewertung

Die Teilpakete 8.1 bis 8.8 sind abgeschlossen. Die Namensprüfung, die Empfängerzuordnung, die Behandlung von Teilfehlern und Zeitüberschreitungen sowie die Verarbeitung überlappender Zustandsmeldungen sind durch Regressionstests abgesichert. Aus der Praxisprüfung ist kein Korrekturauftrag offen.

Der Praxisnachweis bezieht sich auf Build 2742. Bis einschließlich Build 2744 (`959d9a3`) änderten sich nur dieser Nachweis und die Versionsmetadaten. Die unten aufgeführten Messgrenzen bleiben bestehen. Die gezielte Prüfung eines unterbrochenen Netzwerkscans bei einem Adapterausfall gehört zu Arbeitspaket 11.

### Geprüfter Stand

Symcon 10.0, Modul 7.0 Build 2742 (`45cbfa2` auf `Symcon-9.1_MQTT5`). Der installierte Git-Stand und alle 72 verglichenen Dateien stimmten mit dem lokalen Stand überein. Beide Bridges meldeten Zigbee2MQTT 2.14.4-dev, Herdsman 11.4.2, Converter 26.144.0 und die geladene, aktuelle Symcon Extension 6.14.

### Beobachtungen in der Produktion

- **8.8a · Bestand.** In beiden MQTT-5-Netzen war je eine Bridge zuständig. Für alle konfigurierten Geräte und Gruppen stimmten die Topics und die gebundenen IEEE-Adressen bzw. Gruppen-IDs mit den gespeicherten Listen überein. Es gab keine mehrdeutigen Empfänger oder abweichenden Schreibweisen desselben Basistopics. Die Listen wurden nicht aktiv neu angefordert.
- **8.8b · Automationen.** Beim FP400 folgte `targets_report_status` in 25 gemeinsam ausgewerteten Verarbeitungsvorgängen jeweils auf `last_seen` und `linkquality`. Bei gleichbleibendem `reported` rückte `VariableUpdated` vor, `VariableChanged` blieb gleich. Die Zuordnung benutzerdefinierter Variablenaktionen war vor und nach der Prüfung identisch.
- **8.8c · Lesen.** Ein `Z2M_HealthCheck` ergab `true`. Zwei `Z2M_RequestGet` für `state` im Abstand von rund vier Sekunden lieferten jeweils `ok`. Beide Zustandsmeldungen aktualisierten dieselbe Variable bei unverändertem Wert.
- **8.8d · Schalten.** Vor beiden Schreibaufrufen wurden Sitzung, Empfänger und Zustand erneut geprüft. Die Testleuchte war anfangs aus. Einmal `ON` und einmal `OFF` über `Z2M_RequestSet` ergaben jeweils `ok`. Die Symcon-Protokolle belegten getrennt davon die Wertwechsel Aus → Ein → Aus über dieselbe Geräteinstanz. Der Ausgangszustand wurde wiederhergestellt.
- **8.8e · Laufzeitgrenzen.** Beide Sitzungen blieben stabil und ohne Freigabe für ältere Befehlswege. Im Beobachtungszeitraum wurde kein Wechsel der Verfügbarkeit festgestellt. Die vier Geräteaufrufe lagen innerhalb der 60-sekündigen Gültigkeit der Transaktionsprobe. Die Zahl der MQTT-Veröffentlichungen und die Wiederverwendung des Probe-Ergebnisses wurden produktiv nicht unabhängig gemessen.

### Lokale Absicherung und Dokumentationsabgleich

Die lokale Regression auf diesem Stand umfasste 981 erfolgreiche PHP-Tests mit 10.833 Assertions. [Empfängerwechsel](../tests/MQTTCommandRoutingTest.php), [Wiederverbindungen und Cache](../tests/MQTTReconnectTest.php), [konkurrierende Anfragen](../tests/MQTTConcurrencyTest.php), [Antwortzuordnung](../tests/MQTTTransactionResponseTest.php) und [gespeicherte RAW-Scan-Antworten](../tests/NetworkMapTest.php) wurden lokal geprüft. In der Produktion wurden keine Fehler, parallelen Schreibzugriffe oder Verbindungsabbrüche erzwungen und kein Netzwerkscan gestartet.

Die Beschreibungen der [Bridge](../Bridge/README.md#mqtt-bestätigungen-und-zeitlimits), der [Geräteanfragen](../Device/README.md#bestätigte-gerätebefehle) und der [Netzwerkkarte](../NetworkMap/README.md#skriptfunktionen) stimmen mit den geprüften Abläufen überein. Ein bestätigter Geräteauftrag und die Zustandsmeldung bleiben getrennte Nachweise. Bei älteren Bridge- oder Extension-Antworten ohne ID bleibt nach Ablauf der Schutzfrist eine Verwechslung mit einer späteren Anfrage möglich.

### Work package 8 in English

Work package 8 is complete. The production check left no outstanding fixes. Changes through build 2744 were limited to verification notes and version metadata. Testing an interrupted network scan during an adapter outage is part of work package 11.

The production check covered two MQTT 5 networks running build 2742 and extension 6.14. Configured recipients matched the cached inventories. Repeated reports updated timestamps without changing values or custom action assignments. One Bridge health check succeeded. Two [device reads](../Device/README.en.md#confirmed-device-commands) and two explicit writes returned `ok`. Separate state reports confirmed that the test light returned to its original off state.

No reconnect or availability change was observed. Probe reuse and publication counts were not measured independently in production. Forced failures, concurrent requests, reconnects and retained [RAW scan replies](../NetworkMap/README.en.md#php-functions) were tested locally. The [Bridge reply matching rules](../Bridge/README.en.md#mqtt-confirmations-and-timeouts) document the remaining ambiguity of late replies without an ID.

## Dynamische MQTT-Listen

**Arbeitspaket 7 abgeschlossen · Work package 7 completed** · 19.12.2026 · Symcon 10.0 · Zigbee2MQTT-Modul 7.0 · Symcon Extension 6.14

### Umfang und Kompatibilität

Der aus 6.10g übernommene Auftrag ist mit Variante E+ abgeschlossen. Die [Listendefinitionen](../Device/Helper/DynamicListDefinition.php) prüfen Gerätemodell und Expose gemeinsam. Sie erfassen Tuya-Fehler (`faults`), amina-S-Alarme (`alarms`), Radarziele von Aqara FP400 (`targets`) und Inovelli (`mmwave_targets`), den Aqara-Fütterungsplan (`schedule`), Hue-Farbverläufe (`gradient`) und HALO+-Wetterwarnungen (`weather_alerts_interest`).

Pro Liste lassen sich `<pfad>_report_status` und `<pfad>_count` einzeln als schreibgeschützte Variablen anlegen. Der Status beschreibt die MQTT-Meldung. Die direkte Bestätigung der nativen FP400-Zonen über `native_zones_valid` bleibt getrennt. Bei Umsortierungen folgen bestehende Variablen weiterhin der Listenposition. Die Wartung schützt entfallene und unbestätigte Felder auch bei älteren Suchergebnissen.

### Lokale Regression und Fehlerfälle

Die [Regressionstests](../tests/DynamicListTest.php) prüfen verkürzte und leere Listen, Umsortierungen, fehlende Unterfelder, den Schutz von Archiven und Referenzen sowie das Verhalten nach Verlust der flüchtigen Puffer. Im Vergleich mit und ohne optionale Statusvariablen blieben die bisherigen Schreibvorgänge bei 23 Meldungen über alle sieben Listen gleich.

| Fehlerfall aus 7.6 | Geprüfte Korrektur aus 7.6.1 |
|---|---|
| Überlappende Meldungen vermischten Positionswerte. | Die Instanz verarbeitet die Listen nacheinander. Im lokalen Belastungstest kamen 101 Abschlüsse in der erwarteten Reihenfolge an. |
| Ein Topicwechsel konnte ein veraltetes `reported` hinterlassen. | Die Prüfung vor dem Schreiben verhindert den veralteten Abschluss. Meldungen aus dem vorherigen Kontext verfallen. |
| Ein ausgefallener Wiederholungsmerker oder Timer verhinderte die Korrektur. | Das Modul prüft beide Schreibzugriffe und holt die Aktualisierung bei Bedarf beim nächsten Kontextabgleich nach. Positionswerte werden dabei nicht erneut geschrieben. |
| Nach einem Schreibfehler bei `alarm_active` konnte die amina S eine Entwarnung anzeigen. | Der Status wechselt auf `unknown`. Die bisherige Anzahl bleibt bis zur nächsten auswertbaren Meldung erhalten. |

Elf zusätzliche Testfälle sichern die Korrekturen ab. Im Abschlusslauf bestanden 627 PHP-Tests mit 8.587 Assertions und 74 JavaScript-Tests. Der gezielte Lauf in zufälliger Reihenfolge umfasste 118 Tests mit 1.980 Assertions. PHP CS Fixer, JSON- und Dokumentationsprüfung bestanden.

### Praxisprüfung am FP400

**Build 2709 · `69ee390`.** Die zwölf verglichenen Moduldateien stimmten mit dem Entwicklungsstand überein. Beide Bridges meldeten Extension 6.14 als geladen und aktuell. Die für den FP400 zuständige Bridge meldete Zigbee2MQTT 2.14.4-dev, Herdsman 11.4.1 und Converter 26.143.0. Nach dem Anlegen der beiden Statusvariablen blieben IDs, Typen und Aktionen der bisherigen Variablen unverändert. Die Geräteoption `tracking` wurde anschließend separat aktiviert und blieb eingeschaltet.

| Beobachtung | `targets_report_status` | `targets_count` |
|---|---|---|
| Vor der ersten Zielliste lösten andere Meldungen keinen Listenabschluss aus. | `unknown` | 0 als Anfangswert |
| Der Bewegungstest lieferte ein Ziel. | `reported` | 1 |
| Bei gleichbleibender Anzahl rückte „Aktualisiert“ am Status vor. „Geändert“ blieb gleich. | `reported` | 1, ohne erneuten Schreibzugriff |
| Nach dem Verlassen traf eine leere Liste ein. Die vier Positionsvariablen blieben erhalten. | `reported` | 0, vor dem Status geschrieben |

In 25 aufeinanderfolgenden Symcon-Protokolleinträgen für den Meldungsstatus gingen jeweils alle vier Positionsschreibvorgänge voraus. Damit ist **Bei Aktualisierung** am Status auch für wiederholte Meldungen belegt. Ein später gestartetes Skript kann bereits die nächste Meldung sehen.

**Prüfgrenzen.** Nur die FP400-Zielliste wurde an echter Hardware geprüft. Die übrigen sechs Listen, konkurrierende Aufrufe, der simulierte Neustart und erzwungene Fehler wurden lokal getestet. Die Produktion wurde weder neu gestartet noch für Fehlerfälle manipuliert. Personenzählung und native Zonen blieben unverändert. Die [Geräteanleitung](../Device/README.md) erläutert die Tracking-Voraussetzung und den Unterschied zwischen Anfangswert und leerer Liste. Bis Build 2711 (`2812755`) änderten sich gegenüber dem Praxisstand nur die beiden Geräteanleitungen und die Versionsmetadaten.

### Work package 7 in English

Variant E+ covers seven MQTT lists. Each offers an optional read-only report status and count. Existing variables retain their positional meaning and maintenance protects missing fields. Direct FP400 zone confirmation remains separate. Eleven additional regression cases cover overlapping reports, context changes, retry setup failures and failed amina S alarm writes. All 627 PHP tests (8,587 assertions) and 74 JavaScript tests passed.

On build 2709, the FP400 started with `unknown` and an initial count of zero. With tracking enabled, movement produced `reported` and one target. In 25 successive updates, all four position fields preceded the status. The unchanged count was not rewritten. An empty list then updated the count to zero before the status. The position variables retained their last values. Tracking remains enabled. See the [device guide](../Device/README.en.md).

Only FP400 targets were tested on hardware. The other six lists, concurrent reports, restart behavior and injected failures were tested locally. Changes through build 2711 were limited to the device guides and version metadata.

## Aqara FP400

**Arbeitspaket 6 abgeschlossen · Work package 6 completed** · 18.12.2026 · Symcon 10.0 · Zigbee2MQTT-Modul 7.0 · Symcon Extension 6.14

### Sicherung und Wiederherstellung am Sensor

**Leseverfahren (6.1).** In drei Durchläufen mit wechselnder Reihenfolge lieferten MQTT `/get` und der Direktabruf über die Extension dieselben Zonen. Gewöhnliche MQTT-Meldungen können Werte aus dem Cache enthalten. Für Sicherung, Vergleich und Abschlussprüfung zählt deshalb nur die zum jeweiligen Auftrag gehörende Direktantwort.

**Build 2683 · 17.12.2026.** Beim Übergang zwischen den Instanzen erhielt der Editor die Felder jeder Zone in der Reihenfolge `enabled`, `mask_hex`, `zone_id`. Die Geräteinstanz hatte die Revision mit `zone_id`, `mask_hex`, `enabled` berechnet. Deshalb lehnte die Sicherungsvorschau gültige Direktantworten mit `invalid_zones` ab. Auch der strikte Arrayvergleich beim Wiederherstellen setzte dieselbe Feldreihenfolge voraus.

Ein flüchtiges Prüfskript ordnete die Felder einmalig ohne Wertänderungen um und übernahm Dialogmeldungen und Timerprüfung. Rücklesen, Prüfsummenprüfung, Export, Importvorschau und Direktvergleich gelangen. Der Sensor blieb unverändert.

**Build 2685 · 17.12.2026.** Der Editor vereinheitlicht die Feldreihenfolge vor der Revisionsprüfung. Sicherung und Vergleich gelangen ohne temporäre Feldkorrektur. In der nativen Kachel funktionierten Mausradbedienung in beide Richtungen, Sicherungsauswahl, Live-Rückmeldungen und grafischer Maskenvergleich. Identische Zonen blieben für die Wiederherstellung gesperrt. Die vollständige visuelle Kontrolle der Kachel war eingeschränkt.

Nach geprüfter Sicherung und gesonderter Freigabe fanden die Schreibtests am FP400 statt.

| Teilpaket | Beobachtung am Gerät |
|---|---|
| 6.8 | Nach vorübergehender Deaktivierung stellte der Editor den gesicherten Aktivierungszustand wieder her. Ein unabhängiger Direktvergleich bestätigte die ursprüngliche Zonenrevision. |
| 6.9a–b | Nach Prüfung des Ausgangszustands wurden zwei deaktivierte Testzonen angelegt. Die native Kachel erstellte eine temporäre Sicherung. Der Direktvergleich bestätigte alle Zonen. |
| 6.9c | Der Vergleich erkannte eine verschobene Zelle trotz gleicher Zellanzahl. Die wiederhergestellte Maske stimmte bitgenau mit der Sicherung überein. |
| 6.9d | Die Auswahl fehlender Zonen erfasste nur die entfernte Testzone. Nummer, Maske und deaktivierter Zustand stimmten nach der Wiederherstellung überein. |
| 6.9e | Bei der gemeinsamen Wiederherstellung zeigte die Kachel den Fortschritt von 0 bis 2 an. Erst nach MQTT-Rückmeldung und direkter Prüfung der gesamten Liste für die erste Zone begann die zweite Übertragung. |
| 6.9f | Beide Testzonen und die temporäre Sicherung wurden entfernt. Der abschließende Direktvergleich bestätigte den Ausgangszustand. Es blieb kein Zonenauftrag offen. |

### Listenstatus und Abschlussprüfung

**Build 2695 · 18.12.2026 · `a5e7039`.** Nach dem Entfernen der Testzonen behielten sechs positionsbezogene MQTT-Variablen ihre letzten Werte. Die Wartungslogik stufte anhand der ausgelesenen Listenstruktur lokal zwölf Felder als aktuell und sechs als entfallen und geschützt ein. Die bisherigen Variablen behielten ihre IDs. Die optionalen Statusvariablen verwenden die feste Zonennummer unabhängig von der Listenposition.

In Symcon wurden alle zehn schreibgeschützten Statusvariablen angelegt und beibehalten. Zwei Direktabfragen bestätigten denselben Zonenstand. Bei der ersten schrieb Symcon die acht Zonenstatus, dann `native_zones_count` und zuletzt `native_zones_valid`. Bei der zweiten rückte unter diesen zehn Variablen nur „Aktualisiert“ von `native_zones_valid` um 13 Sekunden vor. „Geändert“ blieb gleich. Damit können Automationen auch eine unveränderte Bestätigung über **Bei Aktualisierung** erkennen.

**Lokale Regression.** 568 PHP-Tests mit 7.825 Assertions und 74 JavaScript-Tests bestanden. PHP CS Fixer prüfte 76 Dateien ohne Änderungsbedarf. JSON- und Dokumentationsprüfung bestanden. Die [FP400-Regressionstests](../tests/FP400ZoneEditorTest.php) prüfen unter anderem die Feldreihenfolge beim Instanzübergang, abweichende Zonendaten, Zeitüberschreitungen, konkurrierende Aufträge und fehlgeschlagene Statusaktualisierungen. Ein lokaler Chromium-Test mit simuliertem Sensor prüfte auch die Bedienung bei verlorener Abschlussmeldung.

**Prüfgrenzen.** Die Schreibtests liefen mit Build 2685. Mit Build 2695 wurden die Statusvariablen am Sensor geprüft und die Schreibabläufe lokal getestet. Ein Neustart während der Übertragung, ein physischer Funkabbruch, Sensortausch, geänderte lokale Zonennamen und Speicherfehler wurden im Produktivsystem nicht nachgestellt.

### English summary

**Read methods (6.1).** MQTT `/get` and direct reads returned the same zones in three trials with alternating request order. Ordinary MQTT reports can contain cached values. Backups, comparisons and final checks therefore require a direct extension reply matching the request.

**Device tests, 17 December 2026.** Symcon reordered fields between instances. Build 2683 rejected valid direct replies until a temporary script restored the field order. The script verified backup, checksum, export, import preview and comparison without writing to the sensor. Build 2685 normalized the fields in the editor. Backup and comparison succeeded without the workaround. The native tile supported scrolling in both directions, backup selection, live feedback and visual mask comparison. Full visual inspection was limited.

After backup verification and separate approval, the editor restored an enabled state, a changed mask with the same cell count, a missing zone and two zones in sequence. The native tile created the temporary backup and showed progress for both zones. The editor waited for the MQTT report and verified the full list directly before sending the second zone. Both test zones and the temporary backup were removed. An independent direct read confirmed the original state with no pending command.

**Final checks, 18 December 2026.** On build 2695, existing variable IDs and the last values at removed positions were preserved. A local maintenance check using the observed list structure classified twelve fields as current and protected six fields at removed positions. All ten optional read-only variables were created and retained. The first direct read updated eight flags by zone ID, then the count and finally `native_zones_valid`. On the second identical read, only the validity variable’s update time advanced by 13 seconds. Its change time stayed the same.

All 568 PHP tests (7,825 assertions) and 74 JavaScript tests passed, along with style checks on 76 files, JSON and documentation checks. Local tests covered field ordering, altered data, timeouts, concurrent commands, failed status updates and lost completion messages. Sensor writes were tested on build 2685 and simulated on build 2695. The production tests did not include a restart during transfer, physical radio loss, sensor replacement, changes to local zone names or storage failures.

## Upgrade von Symcon 9.0 und dev_V6 auf Symcon 9.1 und Modul 6.1

Am 28.11.2026 wurden die offiziellen Symcon-Images `symcon/symcon:9.0-806-amd64` und `symcon/symcon:9.1-813-amd64` mit einem gemeinsamen Datenverzeichnis nacheinander in einer isolierten WSL2-Umgebung ausgeführt. JSON-RPC und der interne MQTT-Server waren ausschließlich im lokalen Testnetz erreichbar. Als Testdaten dienten eine Bridge, eine Geräteinstanz, eine Gruppe und eine Netzwerkkarte am selben MQTT-Server. Ein vollständiges Backup des Testdatenverzeichnisses entstand nach dem regulären Stopp von Symcon 9.0.

| Schritt | Stand | Ergebnis |
| --- | --- | --- |
| Ausgangszustand | Symcon 9.0 (`10f3497`), `dev_V6` (`f2ac71d`), Modul 6.00 Build 2479 | Sechs Instanzen inklusive MQTT-Server und Server Socket waren aktiv. Gerät und Gruppe verarbeiteten MQTT-Werte. |
| Kernel-Upgrade | Symcon 9.1 (`26bde7c`), weiterhin `dev_V6` | Instanz-IDs, Datenflussverbindungen und Einstellungen der Zigbee2MQTT-Instanzen blieben erhalten. |
| Zweigwechsel im Module Control | Symcon 9.1, `Symcon-9.1` (`6564f40`), Modul 6.1 Build 2518 | Dieselbe Bibliothek wurde aktualisiert. Bei beiden Schritten blieben die beiden Helligkeitsvariablen mit IDs, Werten und Darstellungen, beide Linkziele, das benutzerdefinierte Profil und die Skriptzuordnung erhalten. |

- Nach dem Zweigwechsel aktualisierten neue MQTT-Nachrichten die vorhandenen Geräte- und Gruppenvariablen. Die benutzerdefinierte Aktion schrieb unter beiden Kernel-Versionen den erwarteten Wert in eine separate Testvariable. Die Konfigurationsformulare von Bridge, Gerät, Gruppe und Netzwerkkarte lieferten gültige Daten mit den erwarteten Bedienelementen für 6.1.
- Die Bridge meldete 6.09 als veraltet. Die manuelle Aktion übertrug den mitgelieferten Code 6.11 bytegenau per MQTT und erkannte die simulierte Rückmeldung. Ein eingespeister Pfad zum Koordinator erschien mit deutschem Zeitstempel in den Gerätedetails.
- Der eingebaute MQTT-Server ersetzte bereits beim Kernel-Upgrade die Eigenschaft `RetainedMessageExpiration` (Standardwert 604800 Sekunden) durch `RetainedMessageLimit` (Standardwert 10000). Die Prüfung verwendete diese Standardwerte.

Die Prüfung erfolgte per API mit echten Symcon-Kerneln und simuliertem Zigbee2MQTT. Ein Hardwaretest mit Z-Stack und ein Upgrade mit Produktionsdaten stehen aus. Die Pfadanzeige mit Ember wurde zuvor auf einer echten Installation bestätigt.

## MQTT-Transaktionskorrektur vom 16.11.2026

**Aktueller Prüfstand:** `7312166` (6.00, Build 2477) plus die noch nicht veröffentlichten Arbeitsbaumänderungen dieser Korrektur. Der nachfolgend dokumentierte CI-Fehler betrifft auch den unveränderten Transaktionscode dieses Commits. Frühere grüne Testläufe und Freigabeempfehlungen haben diesen seltenen Fehler nicht ausgeschlossen und sind insoweit überholt. Die lokale Korrektur ist geprüft; vor einer weiteren Store-Einreichung muss sie in einem neuen Commit enthalten sein und dessen CI erfolgreich laufen.

**Fehlernachweis:** [GitHub Run Tests 43774569119](https://github.com/Burki24/Zigbee2MQTT/actions/runs/43774569119), Commit `bab1383`: 366 PHP-Tests unter PHP 8.2.35 / PHPUnit 10.1.1, ein Fehler in `MQTTHelperTest::testExpiredResponseCannotCompleteReplacementRequest`. Die 36 Extension-Tests waren erfolgreich. Ursache ist die zufällige Wiederverwendung einer bereits abgelaufenen ID aus dem Bereich 1–10.000. Eine verspätete Antwort kann dann die neue Anfrage abschließen. Mit `mt_srand(6113)` zieht der alte Algorithmus zweimal die ID 371. Der deterministische Regressionstest scheitert gegen den alten Code sowohl unter PHP 8.5 als auch unter PHP 8.2 / PHPUnit 10.1.1 mit „Failed asserting that true is false“.

**Korrektur und Kompatibilität:** Der Generator verwendet nun fortlaufende Integer-IDs mit einem persistenten Höchststand im Attribut `TransactionIdHighWaterMark`. Dieses wird in `Create()` von Bridge, Configurator und ModulBase (Device/Group) registriert. Die Vergabe findet unter dem bisherigen Transaktions-Lock statt und speichert den Höchststand, bevor eine ID ausgegeben oder der Transaktionspuffer geschrieben wird. Ablauf, Abschluss, Pufferleeren und `ApplyChanges` setzen diesen nicht zurück. Die aktuelle Mikrosekundenzeit dient als Startwert oberhalb der alten IDs; bei gleicher oder rückläufiger Uhr sowie vorhandenen größeren IDs wird weitergezählt. Oberhalb von `Number.MAX_SAFE_INTEGER` (9.007.199.254.740.991) wird kontrolliert abgebrochen, niemals umgebrochen. Ein fehlgeschlagener Attributschreibzugriff gibt keine ID aus; auch ein nachfolgender Pufferfehler gibt keine reservierte ID wieder frei.

Die Wire-Daten bleiben numerische JSON-IDs; beide mitgelieferten Extension-Varianten geben die neuen großen IDs einschließlich des maximal sicheren JavaScript-Integers exakt zurück. Bestehende offene Anfragen mit kleinen IDs und Antworten mit numerischer String-ID bleiben unterstützt. Es werden keine Variablen oder Benutzerkonfigurationen verändert; Versionsmetadaten und Extension-Version bleiben unverändert.

**Frische Prüfergebnisse nach der letzten Codeänderung:**

| Prüfung | Ergebnis |
| --- | --- |
| Deterministischer Regressionstest gegen alten Code | Erwartet fehlgeschlagen, gleicher ID-Kollisionsfehler, unter PHP 8.5 und PHP 8.2.35 / PHPUnit 10.1.1 |
| Gesamte PHP-Suite, PHP 8.5.10 / PHPUnit 10.5.63 | 371 Tests, 4.888 Assertions, Exit 0 |
| Gesamte PHP-Suite, PHP 8.2.35 / PHPUnit 10.1.1 | 371 Tests, 4.888 Assertions, Exit 0 |
| `node --test tests/ExtensionsTest.cjs` | 38 Tests, Exit 0 |
| PHP-Syntax | 75 eigene PHP-Dateien ohne Fehler |
| PHP-CS-Fixer im Prüfmodus | 52 Dateien, keine Korrekturen erforderlich, Exit 0 |

Zusätzlich wurden die lokale Dokumentationsprüfung, JSON-Formatprüfung und `git diff --check` ausgeführt. Die PHP-Suiten liefen in isolierten temporären Bibliothekskopien einschließlich der vorhandenen Submodule. Für den PHP-8.2-Lauf wurde ausschließlich ein temporäres portables PHP 8.2.35 von windows.php.net (Archiv-SHA-256 gegen die offizielle Metadatendatei geprüft) und PHPUnit 10.1.1 von phar.phpunit.de verwendet; keine Systeminstallation, PATH- oder Projekt-Abhängigkeitsänderung.

Die Tests decken feste ID-Kollision, Timeout, Abschluss, Pufferleeren, simulierte Neuerstellung mit erhaltenen Attributen, rückläufige Uhr durch einen zukünftigen Zählerstand, bestehende Altanfragen, numerische String-IDs, offene größere IDs, Bereichsende, Attribut-/Pufferschreibfehler und Lock-Freigabe ab. Ein zusätzlicher Modulintegrationstest prüft Registrierung und Erhalt des Zählers bei `ApplyChanges` in allen vier synchronen MQTT-Modultypen mit den Symcon-Stubs.

**Grenzen:** Kein Deployment, echter Kernel-Neustart oder End-to-End-Test gegen einen laufenden Zigbee2MQTT-Broker für diese Korrektur. Die vorhandenen Stubs überschreiben Attribute beim erneuten direkten `Create()`-Aufruf; dieser Vorgang ist deshalb kein Neustartnachweis. Die Beständigkeit des Zählers nach Neuerstellung wird im isolierten Attributspeicher simuliert, während die reale Persistenz dem Symcon-Attributvertrag folgt. Die Netzwerkkarte verwendet eigene asynchrone Scan-IDs und wurde nicht auf diesen Generator umgestellt; ihre bestehenden Tests bleiben erfolgreich. Antworten **ohne** Transaktions-ID verwenden weiterhin den bestehenden eindeutigen Topic-Fallback und sind durch diese ID-Korrektur nicht zusätzlich unterscheidbar. Der bereits fehlgeschlagene GitHub-Lauf wird nicht durch lokale Tests grün; eine CI-Prüfung des späteren Fix-Commits steht aus. Keine Veröffentlichung, Store-Änderung, Commit oder Push ausgeführt.

### English verification update

The failed GitHub run exposed an actual ID-reuse defect, not a harmless flaky assertion. A fixed Mersenne Twister seed reproduces the collision (371 twice) deterministically against the former allocator on PHP 8.5 and PHP 8.2.35 / PHPUnit 10.1.1. IDs now increase monotonically, with a persisted per-instance high-water mark written under the transaction lock before issuance. Existing low-ID requests remain usable. IDs stay within JavaScript's exact integer range; both bundled extensions pass numeric precision tests. Failure to persist the counter aborts allocation; buffer clearing, completion and configuration changes do not reset it.

Fresh final results: **371 PHP tests / 4,888 assertions on each of PHP 8.5.10 / PHPUnit 10.5.63 and PHP 8.2.35 / PHPUnit 10.1.1**, **38 JavaScript tests**, syntax checks for 75 PHP files and PHP-CS-Fixer for 52 files passed. Lifecycle coverage uses stubs and simulated retained attributes, not a real kernel restart. Network Map's independent asynchronous IDs and ID-less topic fallback are outside this allocator fix. Earlier release-readiness statements do not certify the affected old commit; a new fix commit and successful CI are required before further submission. No deployment or publication was performed.

## Vergleichsbasis und Changelog

- Letzte veröffentlichte öffentliche Beta im Store: **5.43**, Release-ID `18221`, Commit `ce8aba0de27c8e9a6ffbaa91759009fb34d11806` im Repository `Nall-chan/Zigbee2MQTT`.
- Geprüfter Quellstand dieser Bibliothek: Commit `49d2336` sowie die darauf aufbauenden Dokumentationsänderungen im Arbeitsbaum. Versionsmetadaten wurden nicht geändert.
- Im Git-Vergleich seit dieser Beta wurden **459 Nicht-Merge-Commits ohne automatische Metadaten-Commits** betrachtet. Dazu gehören auch Dokumentations-, Formatierungs-, Screenshot-, Test- und Refactoring-Commits. Die Commit-Zeitstempel allein sind kein geeigneter Filter für den abgezweigten 6.0-Entwicklungszweig.
- Der bisherige zentrale Changelog enthielt hauptsächlich die jüngeren Korrekturen. Die älteren 6.0-Neuerungen standen nur in der Haupt-README und fehlten dort zuletzt um neue Änderungen seit August. Der aktuelle [Changelog](../CHANGELOG.md) und sein [englisches Gegenstück](../CHANGELOG.en.md) fassen nun den benutzersichtbaren Unterschied gegenüber Beta 5.43 zusammen.
- Abgedeckte Bereiche: Symcon-9-/Strict-Migration, native Darstellungen, tatsächlich mitgelieferte Kacheln, Katalog/Wartung, Optionen, Binding/Reporting, Gerätemanagement, Gruppen/Szenen, Netzwerkkarte, Diagnose, Backup/Install-Codes/Touchlink, Anlernen/Netzwerksicherheit, OTA, Actions, MQTT-/Cache-/Update-Stabilität, Farb-/Zahlen-/Einheitenverträge, Datenschutz, Übersetzungen und Erweiterung 6.09.
- Zwischenzeitlich eingeführte und wieder entfernte Funktionen werden nicht als aktuelle Neuerungen angeboten: insbesondere separate RGB-/Tunable-White-HTML-Kacheln, globale Profil-Diagnose und das externe veraltete Variablen-Löschskript. Die bisherigen chronologischen Notizen bleiben unter [Historie](CHANGELOG_HISTORY.md) erhalten und sind ausdrücklich als Zwischenstände gekennzeichnet.

Reproduzierbarer Git-Vergleich:

```text
git log --reverse --no-merges --format="%h %s" ce8aba0de27c8e9a6ffbaa91759009fb34d11806..49d2336
git diff --stat ce8aba0de27c8e9a6ffbaa91759009fb34d11806..49d2336
```

Metadaten-, Merge- und reine Test-/Formatierungsänderungen benötigen keinen eigenen Benutzer-Changelog-Punkt. Sachlich zusammengehörige Änderungen und spätere Korrekturen werden nach dem aktuellen Ergebnis beschrieben, nicht als einzelne Commit-Liste angekündigt.

## Echter Test der Erkennen-Migration

Auf dem **Testsystem mit Symcon 9.1**, Revision `rust-2b3c9295995acc6734252298bbea89f3dfe0e161`, war die korrigierte Migration bereits installiert. Es war kein erneutes Ausrollen oder Bibliotheks-Reload erforderlich. Das Produktivsystem blieb unverändert.

Zwei temporäre Geräteinstanzen ohne MQTT-Parent wurden angelegt. Die echte installierte Registrierungs-/Migrationsmethode wurde mit kontrollierten Daten auf echten Symcon-Objekten aufgerufen. Für die Altvariable wurden Modul-Standardaktion, Name, Icon, Beschreibung, Position, Wert, Referenz und Benutzeraktion eingerichtet; ein Fall verwendete ein Benutzerprofil, der andere eine Benutzerdarstellung. Der erste Fall war sichtbar, der zweite ausgeblendet.

Beide Fälle bestanden jeweils **22 Prüfungen**:

- neue String-Variable mit anderer ID, dem Ident `identify` und passender Modulaktion;
- alte Bool-Variable mit unverändertem Wert und unveränderter Link-Referenz;
- unveränderte Benutzeraktion, Profile und Darstellungen;
- unveränderte Sichtbarkeit, Name, Icon, Beschreibung, Position und Aktivierung;
- nur die alte Modul-Standardaktion deaktiviert;
- Benutzeraktion über `RequestAction` tatsächlich ausführbar: Sie schrieb einen unabhängigen temporären Marker, keinen Gerätebefehl;
- erneute Migration mit identischer neuer ID und Erhalt nachträglicher Benutzeränderungen an Name, Sichtbarkeit und Benutzeraktion.

Die Migration selbst führte keinen Identify-/MQTT-Befehl aus. Alle temporären Instanzen, Variablen, Links, Skripte und die Testkategorie wurden entfernt. Die abschließende Suche nach Testobjekten war leer; die Suche nach fehlerhaften Zigbee2MQTT-Instanzen ergab keine Treffer.

Maschinenlesbares Endergebnis: [identify-migration-2026-11-15.json](verification/identify-migration-2026-11-15.json).

**Grenzen:** Dies ist ein echter Kernel-/Migrationstest, aber kein vollständiges Backup-basiertes Upgrade sämtlicher 5.x-Instanzen, kein Test aller sechs Modultypen mit Funkhardware und kein zusätzlicher Symcon-9.0-Lauf. Der neue Identify-Befehl wurde nicht an ein echtes Gerät gesendet. Bereits in älteren Testing-Versionen entfernte Benutzeranpassungen können ohne Originaldaten nicht automatisch wiederhergestellt werden.

## Dokumentationsprüfung

Die Hauptanleitung, alle sechs Modul-READMEs, Actions und Simulator wurden gegen Code, Formulare, öffentliche API-Namen und aktuelle Verträge geprüft. Englische Gegenstücke decken denselben aktuellen Bedienumfang ab; deutsche Screenshots bleiben auch in englischen Anleitungen verwendbar.

Korrigiert wurden insbesondere veraltete 5.x-Verweise und Markenbezeichnungen, fehlende Migrationshinweise, die nicht mehr vorhandenen eigenen Lichtkacheln, asynchrone GET-Semantik, Rückgabewerte der Schreib- und Exportfunktionen, Debugexport als Data-URI, aktuelle Extension-Funktionen, manuelle Installation und Broker-/Instanztrennung. Die Beta-Store-Texte bleiben lokale Vorlagen; der englische Dokumentationslink zeigt nun auf `README.en.md`.

Abschließende Ergebnisse: **366 PHP-Tests mit 4.844 Assertions**, **36 JavaScript-Tests**, Dokumentationsprüfung mit **24 Markdown-Dateien, 377 lokalen Links und zehn Sprachpaaren** bestanden. JSON-Formatprüfung, PHP-CS-Fixer (51 Dateien, keine Änderungen erforderlich) und `git diff --check` ebenfalls ohne Fehler.

Prüfbefehle:

```text
python tests/check_documentation.py
php .style/json-check.php
node --test tests/ExtensionsTest.cjs
phpunit --configuration tests/phpunit.xml tests
php-cs-fixer check --config=.style/.php-cs-fixer.php --allow-risky=yes --using-cache=no --sequential
git diff --check
```

`check_documentation.py` prüft vorhandene lokale Ziele, Markdown-Anker, zehn Sprachpaare und die DE-/EN-Abdeckung öffentlicher `Z2M_*`-Aufrufe. Es prüft keine externen HTTP-Ziele und ersetzt keine sprachliche oder visuelle Prüfung.

Die PHP-Suite benötigt einen sauberen Bibliotheksbaum mit vorhandenen Stub-Submodulen. Ein zusätzliches lokales `state`-Verzeichnis ohne `module.json` wird vom vorhandenen Stub-Loader als Modul behandelt und erzeugt Testumgebungsfehler. Deshalb wurde die Suite in einer temporären Kopie der versionierten Dateien einschließlich der vorhandenen Submodule ausgeführt. Es wurde weder die Testinfrastruktur noch das private lokale Verzeichnis dafür verändert.

Externe Submodule `.style` und `tests/stubs` wurden gelesen, aber nicht redaktionell verändert. Ausführliche Laufzeit-/Testanleitungen stehen hier statt in Benutzer-READMEs.

## Community-Nachweise und abschließende Bewertung

Ergänzt am **15.11.2026** für Kandidat `d94f05c77319ccdc9f29c2376a1e7d5f904b10a7` (6.00, Build 2473). Der vollständige öffentlich zugängliche [Testing-Thread](https://community.symcon.de/t/modul-zigbee2mqtt-v6-0-testing/144007) wurde gelesen: 211 abrufbare Beiträge bis Beitragsnummer 212; Nummer 196 war im öffentlichen Beitragsstrom nicht enthalten. Forum-Bildanhänge und verlinkte Debug-Dateien wurden für diese Bewertung nicht zusätzlich ausgewertet.

| Quelle | Praktischer Nachweis |
| --- | --- |
| [HarmonyFan, Beitrag 58](https://community.symcon.de/t/144007/58) | Unauffälliger Umstieg auf V6 und Betrieb ohne veränderte Bewegungsmelder-Reaktionszeit. |
| [brdiver677, Beitrag 133](https://community.symcon.de/t/144007/133) und [154](https://community.symcon.de/t/144007/154) | Wochen-/monatelanger Testing-Betrieb; später bestätigte Korrektur der Extension-Installation. |
| [doctee, Beitrag 155](https://community.symcon.de/t/144007/155) | Sauberes Update auf 6.00 Build 2413; zwei Bridges, fünf RGB-Einzelgeräte und eine Gruppe aus drei LEDs: Farben, Dimmen, Farbtemperatur und Alexa erfolgreich. |
| [doctee, Beitrag 164](https://community.symcon.de/t/144007/164) und [172](https://community.symcon.de/t/144007/172) | Explizit Symcon 9.1; nach Darstellungskorrektur fehlerfreier Betrieb bestätigt. |
| [hagi01, Beitrag 201](https://community.symcon.de/t/144007/201), [204–207](https://community.symcon.de/t/144007/204) | Explizit Symcon 9.0 und Modul 6.0, Geräteerstellung über den Konfigurator. WebFront-Darstellungsproblem reproduziert; Neuladen als Abhilfe dokumentiert. Dies ist kein pauschaler Fehlerfreiheitsnachweis. |
| [Hein09, Beiträge 189–190](https://community.symcon.de/t/144007/189) | Nach korrigierter Extension positive Rückmeldung zum zuvor gestörten Verbindungsbetrieb. |
| [Burki24, Beitrag 157](https://community.symcon.de/t/144007/157) und direkte Bestätigung im Prüfauftrag | Produktiver Betrieb mit zwei MQTT-Servern, zwei Bridges und zwei Konfiguratoren; Upgrade und anschließender Betrieb vom Betreiber bestätigt. |

Damit wird die frühere pauschale Einstufung „praktischer Upgrade-/Betriebsnachweis für Symcon 9.0/9.1 fehlt“ zurückgenommen. Die Community-Erfahrungen betreffen verschiedene Entwicklungsstände und ersetzen keinen identischen vollständigen Upgrade-Test des aktuellen Commits. Zusammen mit den Regressionstests und dem gezielten Live-Migrationstest reichen sie als Praxisnachweise für eine öffentliche Beta aus.

**Bewertung: keine bestätigten technischen Beta-Blocker; fachliche Empfehlung zur Beta bleibt bestehen.** Aktuelle reale Nachweise für alle sechs Neuanlagen ohne Voraussetzungen sowie sämtliche Discovery-/Konfigurator-Konstellationen sind weiterhin Abdeckungslücken, keine bestätigten Fehler. Die im Thread behandelten früheren Fehler werden anhand nachfolgender Korrekturen und Rückmeldungen bewertet; eine bloße Update-Ankündigung ist kein eigener erfolgreicher Laufzeittest.

Am Kandidaten wurden erneut 366 PHP-Tests / 4.844 Assertions unter PHP 8.5.10, 36 JavaScript-Tests, Syntax für 74 PHP-Dateien sowie Dokumentations-, JSON- und PHP-CS-Fixer-Prüfungen erfolgreich ausgeführt. GitHub Tests und Style sind für den direkten Vorgänger `ffbbc36` erfolgreich; `d94f05c` ändert danach ausschließlich `library.json`.

Im Store wurde ausschließlich der **Testing-Entwurf 21425** vorbereitet: Status `uploaded`, Paketierung `done`, Git-Commit `d94f05c77319ccdc9f29c2376a1e7d5f904b10a7`, deutsche und englische Hinweise mit Erkennen-Warnung, aktuelle Dokumentationslinks sowie Kategorien 1 und 5. Die veröffentlichte Testing 21085 bleibt unverändert; Stable- und Beta-Datensätze wurden vor und nach der Vorbereitung verglichen und sind unverändert. Ein Beta-Entwurf wird weder angelegt noch bearbeitet. Der Store-Kandidat ist der bereits verfügbare Commit `d94f05c`; dieser lokale Nachtrag wird erst nach einem späteren Commit/Push Bestandteil eines Store-Pakets. Keine Einreichung, Veröffentlichung oder Versionsänderung erfolgt durch diesen Nachtrag.

## Ergänzende Laufzeitprüfung: Neuanlage, Discovery und Trennung

Am **15.11.2026** auf dem Testsystem unter Symcon 9.1 (Revision wie oben) durchgeführt. Installiert war 6.00 Build 2473; der lokale Stand `d1e6207` ist Build 2475. Alle sechs Modul-Einstiegsdateien und `libs/ModulBase.php` stimmen nach Normalisierung der Zeilenenden per SHA-256 überein. Kein Deployment oder Reload war nötig.

- **Alle sechs Modultypen:** frisch ohne Parent, Topics, Zugangsdaten, Geräte oder Extension angelegt, `IPS_ApplyChanges` ausgeführt und das echte Konfigurationsformular geladen. Alle Formulare waren gültig und enthielten Elemente/Aktionen. Bridge, Configurator, Device, Group und Network Map blieben korrekt inaktiv (104); Discovery war aktiv (102). Keine Warnungen oder Exceptions.
- **Discovery ohne eigene Konfiguration:** echten Scan über `RequestAction('RefreshDiscoveryCache', true)` ausgeführt. Ein gültiger Cache mit zwei gefundenen MQTT-Anschlüssen wurde gespeichert und anschließend ein gültiges Formular geladen. Vorhandene Konfigurationen und Verbindungen der kontrollierten Instanzen blieben unverändert.
- **Konfigurator-Trennung:** echte temporäre, nicht mit einem Broker verbundene MQTT-Clients A/B und identische Basistopics verwendet. Installierte Zuordnungsmethoden wurden auf echten Kernel-Objekten per Reflection aufgerufen. Eigene Geräte, Gruppen und Bridges wurden erkannt; Instanzen am fremden Anschluss ausgeschlossen. Abweichendes Basistopic wurde ausgeschlossen. Geräte ohne physischen Gegenpart blieben anhand ihrer Instanz/IEEE sichtbar; Gruppen wurden zusätzlich nach GroupId korrekt getrennt.
- **Discovery-Zuordnung:** bei identischem Basistopic wurde je Anschluss der richtige Konfigurator ausgewählt; falsches Topic lieferte keinen Treffer. Unverbundene Konfiguratoren wurden bei dieser Anschlusszuordnung nicht versehentlich gewählt.
- **Ergebnis:** sechs erfolgreiche Neuanlagen und **18 erfolgreiche Zuordnungs-/Discovery-Prüfungen**; keine ununterdrückten Warnungen. Alle temporären Objekte entfernt; abschließende Suche nach `Codex Runtime` ohne Treffer. Keine Gerätebefehle, keine Änderungen an Produktivsystem oder Store.

Maschinenlesbare Ergebnisse: [runtime-readiness-2026-11-15.json](verification/runtime-readiness-2026-11-15.json).

**Grenzen:** Formulare wurden über die Kernel-API geprüft, ohne visuelle Browserprüfung. Die Trennung wurde mit den echten Auswahlmethoden und Kernel-Verbindungen geprüft, aber ohne vollständigen MQTT-Antwortdialog zur Befüllung sämtlicher Konfiguratorzeilen. Physische Geräteausfälle, ein tatsächlich ausgeführter Broker-Umzug und Symcon 9.0 wurden in diesem Lauf nicht getestet. Die entsprechenden zuvor pauschal offenen Punkte sind für Neuanlage und Discovery-Scan geschlossen; für die Trennung liegt nun ein Kernel-Integrationstest vor, kein vollständiger End-to-End-Nachweis aller Brokerkonstellationen. Ein früher Fixture-Lauf zeichnete auch eine absichtlich mit `@` unterdrückte fehlende Bridge-Eigenschaft auf; der finale Handler beachtet PHP `error_reporting`, ohne ununterdrückte Warnungen.

## English summary

The documentation and consolidated German/English changelogs were checked against the last public beta **5.43** (release `18221`, commit `ce8aba0de27c8e9a6ffbaa91759009fb34d11806`). The comparison includes 459 non-merge commits excluding automatic metadata updates. User-visible changes are grouped by their current behavior; superseded intermediate implementations are retained only as labelled historical notes.

The installed identify migration passed **22 checks in each of two real Symcon 9.1 cases**: custom legacy profile and custom native presentation, visible/hidden old variables, preserved IDs/values/references/user settings, disabled old module default action, working custom action and idempotent repetition. Tests used temporary instances without an MQTT parent and executed the real installed migration on real kernel objects. A custom action wrote only a separate test marker. All test objects were removed; production was unchanged.

Final local checks passed: **366 PHP tests / 4,844 assertions**, **36 JavaScript tests**, documentation checks covering **24 Markdown files / 377 local links / 10 language pairs**, JSON formatting, PHP-CS-Fixer (51 files, no changes required) and `git diff --check`.

The complete publicly available testing thread was reviewed (211 posts through post number 212). Community reports linked above and the maintainer's direct confirmation establish practical upgrade and operating experience, including explicit Symcon 9.0 and 9.1 reports, multiple bridges, lighting/group operations and positive feedback after extension fixes. The previous blanket finding of missing upgrade/operating evidence is withdrawn. Reports concern different development revisions and do not establish a complete identical upgrade test of the current commit. Together with regression tests and the focused live migration test, they support the beta recommendation with no confirmed technical blockers. Fresh real-kernel coverage of every module's missing-prerequisite creation and every discovery/configurator scenario remains incomplete.

Testing Store draft **21425** was prepared and verified: status `uploaded`, clone status `done`, exact candidate commit, updated German/English migration notes and documentation links, categories 1 and 5. Published Testing 21085 remains unchanged; Stable and Beta records were compared before and after and are unchanged. No Beta draft is created or edited. Its package targets the already available commit `d94f05c` (6.00, build 2473); this local report amendment will require a later owner commit/push to become part of a package. No release is submitted, no commit/push is performed and no version metadata is changed.


Additional runtime verification on Symcon 9.1 passed: all six fresh module types were created without prerequisites, applied and returned valid forms; five remained inactive and Discovery active. An unconfigured real Discovery scan persisted a valid cache with two MQTT connections. Eighteen integration checks passed for device/IEEE, group/GroupId and bridge isolation, same-topic Discovery matching and preservation of controlled configurations/connections. Temporary objects were removed and the final object search was empty. The installed build was 2473; normalized SHA-256 hashes of all six module entry files and ModulBase matched local build 2475. No deployment, Store change or hardware command was performed. Scope is kernel/API testing and real selection methods invoked through reflection; full MQTT response-driven Configurator rendering, visual browser checks, actual broker migration and Symcon 9.0 were not exercised. This supersedes the earlier missing-prerequisite creation and unconfigured Discovery evidence gaps while bounding the new isolation evidence precisely.
