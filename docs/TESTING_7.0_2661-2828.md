# Zigbee2MQTT 7.0 für Symcon ab 9.1 – Änderungen seit Testing-Build 2661

Diese Übersicht vergleicht die im Symcon Module Store veröffentlichte Testing-Version 7.0 (Build 2661) mit dem Funktionsstand von Build 2828 im Branch `Symcon-9.1_MQTT5`.

| Bestandteil | Testing-Build 2661 | Build 2828 |
| --- | --- | --- |
| Modulversion | 7.0 | 7.0 |
| Symcon ab | 9.1 | 9.1 |
| Symcon Extension für Zigbee2MQTT 2.x | 6.13 | **6.19** |
| Symcon Extension für Zigbee2MQTT 1.x | 6.10 | **6.12** |
| Git-Stand | [4eecb66](https://github.com/Burki24/Zigbee2MQTT/commit/4eecb6658419f292f63e174ba9890149c585f442) | [70e085c](https://github.com/Burki24/Zigbee2MQTT/commit/70e085cf64a3ba25eb414628db262ddd4568aad2) |

## Hinweise zum Update

1. **Vor dem Update** empfehlen wir ein vollständiges Symcon-Backup. Die folgenden Hinweise gelten für den Wechsel von Testing-Build 2661. Wer von einer älteren Hauptversion kommt, findet die [Migrationshinweise in der Modulanleitung](../README.md).
2. **Nach dem Modulupdate** in jeder verwendeten [Bridge](../Bridge/README.md) **Symcon Erweiterung installieren oder updaten** wählen und die Aktualisierung bestätigen. Anschließend die installierte Version mit der mitgelieferten Version vergleichen.
3. **Neue Gerätevariablen** lassen sich über **Instanzen aktualisieren** ergänzen. Für geänderte Auswahlwerte und Grenzen am betroffenen Gerät **Geräteinformationen aktualisieren** wählen. Bei geänderten Gruppen oder Endpunkten anschließend **Gruppeninformationen aktualisieren** ausführen.
4. **Automationen prüfen**, wenn sich Datentypen, Schaltwerte oder Rechte geändert haben. Besonders wichtig sind [Schlossaktionen und Kontaktmeldungen](#10-gerätefunktionen-und-kompatibilität) sowie Ereignisse und Archivierung für [Listenvariablen](#3-dynamische-listen).

## 1. Bridge

- **Ergebnisbericht nach „Instanzen aktualisieren“.** Für jede neu angelegte Variable zeigt die Bridge die Geräteinstanz, den Namen, den Ident und die Variablen-ID. Separate Listen zeigen verfügbare und fehlende Übersetzungen sowie Fehler und übersprungene Instanzen mit Begründung.
- **Bestehende Namen nachträglich übersetzen.** Unter **Erweiterte Administration → Variablen-Wartung → Variablennamen prüfen** durchsucht die Bridge die vorhandenen Gerätevariablen ihres MQTT-Netzes. Das funktioniert auch ohne MQTT-Verbindung und ohne erneuten Geräteabruf.
- **Drei Ergebnislisten.** „Verfügbare Übersetzungen“ enthält genaue Treffer wie „Level Config Dim To Warm“ für „Warmdimmen“. „Mögliche Übersetzungen“ umfasst ältere Schreibweisen wie `Color_mode`. Die dritte Liste enthält Namen, deren Übersetzung im Sprachkatalog fehlt.
- **Einzeln oder gesammelt übernehmen.** Beide Vorschlagslisten unterstützen Mehrfachauswahl und **Alle übernehmen**. Diese Schaltfläche erfasst auch ausgefilterte Zeilen der jeweiligen Liste. Erst die Bestätigung der Vorschau benennt Variablen um. IDs, Idents, Werte, Archivdaten und Darstellungen bleiben erhalten. Prüft vorher Skripte, die Variablen über den Namen suchen.
- **Fehlende Übersetzungen exportieren.** Beide Prüfwege liefern eine alphabetisch sortierte Vorlage namens `locale_z2m_missing.json`. Jeder Schlüssel kommt einmal vor. Gerätepfade und IDs sind in der Vorlage nicht enthalten.
- **Weniger wiederholte Warnungen.** Die Bridge prüft `permit_join` und `last_seen` je MQTT-Netz, ignoriert ungültige Angaben und meldet relevante Änderungen. Die Warnung zu `last_seen` nennt Topic und Wert.
- **Bindings löschen.** `ClearBinds()` verwendet den von Zigbee2MQTT erwarteten Schlüssel `target`, um alle Bindings eines Geräts zu entfernen.

## 2. Geräteverwaltung und Geräteaktualisierung

- **Geräteeigenschaften automatisch übernehmen.** Die von Zigbee2MQTT gemeldeten Eigenschaften, die sogenannten Exposes, bestimmen Datentyp, Rechte, Grenzen, Schrittweite, Auswahl- und Schaltwerte. Das Modul berücksichtigt dabei auch zusammengesetzte Eigenschaften und Listen.
- **Variablen bei Typwechsel behalten.** Bei einem inkompatiblen Datentyp bleiben ID, letzter Wert, Archiv, Verknüpfungen und Benutzereinstellungen erhalten. Symcon meldet Ident und ID. Die Wertübernahme und die Modulaktion pausieren, solange der Typ nicht passt.
- **Schreibrechte beachten.** Entfällt nur das Schreibrecht, empfängt die Variable weiterhin Werte. Die bisherige Standardaktion wird deaktiviert und kann bei Rückkehr des passenden Schreibrechts wieder aktiv werden. Eigene Aktionen bleiben erhalten.
- **Eigene Darstellungen schützen.** Der Sammelabruf behält bisherige Darstellungen bei. Die gezielte Geräteaktualisierung kann neue Grenzen und Auswahlwerte in die Modulvorgabe übernehmen. Eigene Darstellungen und Profile haben Vorrang.
- **Unvollständige Geräteinterviews erkennen.** Während einer laufenden oder fehlgeschlagenen Geräteerkennung bleiben die bisherigen Geräte- und Gruppendefinitionen erhalten. Nach Abschluss kann die Instanz erneut aktualisiert werden.
- **Endpunktdaten erhalten.** Wiederholte Abrufe eines unveränderten Zwischenspeichers erhalten bestätigte Cluster, Bindings und Reporting-Daten. Eine ältere gespeicherte MQTT-Liste gibt nachweislich entfallene Endpunkte nicht wieder frei.
- **Reporting übersichtlicher anzeigen.** Identische Einträge werden je Endpunkt zusammengefasst. Unterschiedliche Attribute, Herstellercodes, Intervalle und Schwellenwerte bleiben getrennt. Die Extension überträgt gemeinsam verwendete Attribute vollständiger und verkleinert die Geräteantworten.
- **Gerätebilder in WebP.** Das Modul erkennt WebP auch unter einer PNG-Adresse. Modell und Dokumentationslink bleiben bei fehlendem Bild sichtbar. Beim manuellen Aktualisieren versucht das Modul erneut, das Bild zu laden.

## 3. Dynamische Listen

- **Listen aus Exposes erkennen.** Das Modul verarbeitet mehrere unabhängige Listen eines Geräts, etwa Radarziele, Alarme, Fehler und Zeitpläne. Auch verschachtelte Listen und Objekte werden unterstützt.
- **Positionsvariablen anlegen.** Neue Positionen übernehmen Datentyp und Einheit aus der Gerätebeschreibung. Bestehende Positionen behalten ihre IDs und Typen.
- **Vollständige Liste als JSON speichern.** Die Hauptvariable enthält nach einer gültigen aktuellen Meldung das gesamte JSON-Array. Eine kürzere Liste ersetzt die vorherige, eine zulässige leere Liste ergibt `[]`. Reihenfolge und Wiederholungen bleiben erhalten. Ungültige, unvollständige oder vom Broker als Retain zugestellte Listen lassen den letzten gültigen JSON-Text stehen.
- **Ganze Listen senden.** Bei schreibbaren Listen akzeptiert die Hauptvariable ein JSON-Array. Das Modul prüft Rechte, Typen, Länge, Wertebereiche und Pflichtfelder. Ein ungültiger Eintrag stoppt den gesamten Auftrag. Einzelpositionen bleiben schreibgeschützt.
- **Optionale Statusvariablen.** `*_count` liefert die Anzahl und `*_report_status` die Qualität der Listenmeldung. Fehlende Felder können ihren letzten Wert behalten. Für eine gemeinsame Auswertung empfiehlt sich ein Ereignis **Bei Aktualisierung** am Meldungsstatus.
- **Definierte Reihenfolge.** Zuerst werden die Positionen geschrieben, danach die vollständige Liste, bei Änderung die Anzahl und zuletzt der Meldungsstatus. Auch identische gültige Listen können **Bei Aktualisierung** auslösen. Prüft deshalb bestehende Ereignisse und die Archivierung der Hauptvariable.
- **Gleichzeitige Meldungen trennen.** Das Modul verarbeitet überlappende Meldungen der Reihe nach und kann fehlgeschlagene Statusaktualisierungen lokal nachholen.

## 4. Variablen-Wartung

- **Dynamische Einträge schützen.** Wenn ein Präsenzmelder vorübergehend keine Personen erkennt, bleiben die Variablen früherer Listenpositionen vor einer automatischen Bereinigung geschützt. Das gilt auch für die Felder nativer FP400-Zonen.
- **Prüfgrund anzeigen.** Die Wartung unterscheidet entfallene Positionen, fehlende Untereigenschaften und unbestätigte Zuordnungen. So lässt sich erkennen, warum eine Variable zur Prüfung vorgemerkt ist.
- **Ältere Suchergebnisse absichern.** Vor der Bereinigung berücksichtigt das Modul den aktuellen Schutzstatus. Zwischenzeitlich wieder benötigte Variablen bleiben erhalten.

## 5. Aqara FP400 – Zoneneditor

- **Gerätezonen direkt lesen.** Die Extension fragt die nativen Zonen am Sensor ab. Der Editor ordnet die Antwort dem jeweiligen Auftrag zu und prüft die vollständige Liste. Das schafft eine verlässliche Grundlage für Sicherungen und Vergleiche.
- **Manuelle Sicherungen.** Eine Sicherung enthält Zonennummern, Flächen, Aktivierungszustände, lokale Namen, Gerätezuordnung, Zeitpunkt und auf Wunsch einen Kommentar.
- **Sicherungen verwalten.** Sicherungen lassen sich anzeigen, als JSON exportieren, nach Prüfung importieren und einzeln löschen. Ein Import verändert weder den Sensor noch die lokalen Zonennamen.
- **Grafisch vergleichen.** Der Editor zeigt fehlende und zusätzliche Zonen sowie Unterschiede bei Namen, Aktivierung und belegten Rasterzellen. Auch gleich große Flächen an unterschiedlichen Stellen lassen sich unterscheiden.
- **Gezielt wiederherstellen.** Einzelne oder mehrere Zonen und auf Wunsch ihre Namen lassen sich zurückspielen. Eine Fortschrittsanzeige zeigt das Ergebnis je Zone. Zusätzliche Zonen auf dem Sensor werden dabei nicht automatisch gelöscht.
- **Nach jedem Schritt prüfen.** Vor dem ersten Schreiben und nach jeder Übertragung liest der Editor den Sensorstand direkt ein. Bei Abweichungen oder Zeitüberschreitungen stoppt er. Bereits ausgeführte Änderungen bleiben bestehen. Vor einem erneuten Versuch bitte nochmals vergleichen.
- **Bereichsmasken bearbeiten.** Mit Extension 6.19 für Zigbee2MQTT 2.x lassen sich Ein- und Ausgänge, Störquellen und ausgeschlossene Randbereiche einzeichnen, leeren und auf den Sensor übertragen. Die Masken belegen keinen der acht Zonenplätze.
- **Masken mitsichern.** Die Option **Alle drei Bereichsmasken einschließen** erstellt Format 2. Jede Maske lässt sich einzeln vergleichen und wiederherstellen. Format 1 umfasst nur Gerätezonen und lässt vorhandene Masken unverändert. Softwarezonen werden getrennt über Zigbee2MQTT verwaltet.
- **Drei Ansichten.** Die **Konfigurationsansicht** dient zum Bearbeiten. **Zonen + Bereiche** zeigt Gerätezonen und Masken sowie eingelesene Softwarezonen. **Softwarezonen + Bereiche** blendet die Gerätezonen aus. In beiden Übersichten lassen sich Ebenen einzeln ein- und ausblenden.
- **Überschneidungen erkennen.** Orange Schraffur zeigt Überschneidungen mit Störquellen, rote Schraffur die Überlagerung mit dem ausgeschlossenen Rand. Treffen beide Masken zusammen, kreuzen sich die Streifen. Die Legende folgt der Ebenenauswahl.
- **Zonennummern besser lesen.** Position und Schriftgröße passen sich der sichtbaren Fläche an. Der Editor berücksichtigt Masken, Sensorposition, Drehung und andere Beschriftungen. Bei Platzmangel bleibt die Nummer in der Legende sichtbar.
- **Zehn optionale Statusvariablen.** Automationen können die Gültigkeit des direkt bestätigten Zonenbestands, die Anzahl und das Vorhandensein der Zonen 1 bis 8 abfragen. Auch eine deaktivierte Zone ist weiterhin vorhanden. Die Detailwerte sollten nur bei gültigem `native_zones_valid` ausgewertet werden.

Die [Anleitung zum FP400-Zoneneditor](../FP400ZoneEditor/README.md) beschreibt Voraussetzungen, Bedienung und Wiederherstellung.

## 6. MQTT-Kommunikation und Betriebssicherheit

- **Bestätigte Gerätebefehle.** Mit `Z2M_RequestSet()` und `Z2M_RequestGet()` können Skripte auf eine Antwort von Zigbee2MQTT warten. Das Modul berücksichtigt die Unterstützung durch die eingesetzte Version und kann auf dem klassischen Weg senden. Die [Funktionsbeschreibung](../Device/README.md#bestätigte-gerätebefehle) erläutert die Wahl des Befehlswegs.
- **Aussagekräftige Rückgaben.** `ok` bestätigt die Verarbeitung durch Zigbee2MQTT, `sent` die Übergabe an MQTT. Den tatsächlichen Gerätewert liefert die Zustandsmeldung. Skripte können außerdem Fehler (`error`), ungültige Aufträge (`invalid`), fehlende Verfügbarkeit (`unavailable`) und ausgebliebene Bestätigungen (`unconfirmed`) unterscheiden.
- **Antworten eindeutig zuordnen.** Bei Geräteanfragen zählt die erste gültige, fristgerechte Antwort mit passender Transaktions-ID auf dem richtigen Antworttopic derselben Verbindung. Gespeicherte Antworten mit Retain-Flag bestätigen keinen neuen Auftrag.
- **Teilfehler auswerten.** Meldet Zigbee2MQTT Fehler zu einzelnen Eigenschaften, stehen die Details für Skripte zur Verfügung. Andere Eigenschaften können bereits erfolgreich geändert worden sein.
- **Doppelte Ausführung vermeiden.** Nach einer Zeitüberschreitung oder einem Verbindungsabbruch wiederholt das Modul einen bereits übergebenen Gerätebefehl nicht automatisch. Vor einem erneuten Versuch den tatsächlichen Gerätezustand prüfen.
- **Wiederverbindungen absichern.** Nach Neustarts, Verbindungs- oder Versionswechseln prüft das Modul die Transaktionsunterstützung bei Bedarf neu. Verspätete Antworten der vorherigen Verbindung bestätigen keine laufenden Anfragen.
- **Ereignisreihenfolge erhalten.** Geräte und Gruppen verarbeiten gleichzeitig eintreffende Zustandsmeldungen je Instanz nacheinander. Wiederholte Werte können weiterhin **Bei Aktualisierung** auslösen.

## 7. MQTT-Namen und Empfänger

- **Namenskonflikte erkennen.** Beim Anlegen von Gruppen und beim Umbenennen prüft die Bridge neue Namen gegen bekannte Geräte, Gruppen und reservierte Topic-Bestandteile. Der [Konfigurator](../Configurator/README.md) nennt beide betroffenen Namen. Bestehende Namen bleiben unverändert.
- **Ziele nach Umbenennung oder Entfernung prüfen.** Anhand bekannter IEEE-Adressen, Gruppen-IDs und Topics erkennt das Modul abweichende Zuordnungen. Bei einem erkannten Besitzerwechsel sperrt es Befehle und die Übernahme fremder Zustandsmeldungen.
- **Endpunkte und freie Befehle prüfen.** Ein relativer Pfad wie `right/set` kann einen Endpunkt bezeichnen. Gehört der vollständige Pfad zu einem anderen Gerät oder einer Gruppe, blockiert das Modul den mehrdeutigen Versand.
- **Mehrere Bridges unterscheiden.** Am selben MQTT-Splitter gelten beispielsweise `home`, `/home` und `home/` als dasselbe konfigurierte Basistopic. Bei mehreren passenden Bridges bleiben Befehle gesperrt, bis die Zuordnung eindeutig ist. Geräte- und Gruppendaten bleiben dem jeweiligen MQTT-Netz zugeordnet.
- **Bestandslisten prüfen.** Fehlerhafte Geräte- oder Gruppenlisten überschreiben den letzten gültigen Bestand nicht. Ein gültiges `[]` leert die jeweilige Liste. Geräte und Gruppen mit dem Topic `0` können wieder Meldungen empfangen.

## 8. Gruppen und Szenen

- **Lichtfunktionen aus den Mitgliedern ermitteln.** Nach einer vollständigen Aktualisierung entfernt die Gruppe veraltete Werte für Helligkeit, Farbtemperatur, Farbe und Farbmodus aus ihrem Speicher, wenn kein Mitglied die Funktion mehr unterstützt. Bestehende Variablen behalten ihre IDs und letzten Werte.
- **Unvollständige Informationen abfangen.** Bei fehlenden Mitgliedern, laufenden Geräteinterviews oder widersprüchlichen Endpunkten bleiben die bisherigen Informationen zu Lichtfunktionen und Szenen erhalten.
- **Übergänge genauer steuern.** Die Gruppenoption `transition` erlaubt Sekundenbruchteile, etwa 0,5 Sekunden. Null deaktiviert die Überblendung. Negative Zeiten werden vor dem Versand abgewiesen.
- **Szenen an den richtigen Empfänger senden.** Auch Szenenbefehle berücksichtigen geänderte Gruppenzuordnungen und mehrdeutige MQTT-Namen. Einzelheiten stehen in der [Gruppenanleitung](../Group/README.md).

## 9. Netzwerkkarte

- **Große RAW-Daten exportieren.** `Z2M_ExportNetworkMapRaw()` liefert bei Bedarf kompaktes JSON. Überschreitet auch das kompakte Ergebnis das Skriptausgabelimit, gibt die Funktion einen leeren String mit Hinweis zurück. Die vollständige Karte ist dann als private Datei oder blockweise abrufbar.
- **Neue Exportfunktionen.** `Z2M_CreateNetworkMapRawFile()` erstellt eine private JSON-Datei. `Z2M_BeginNetworkMapExport()`, `Z2M_ReadNetworkMapExportChunk()` und `Z2M_EndNetworkMapExport()` ermöglichen den blockweisen Abruf mit Größenangaben und Prüfsumme.
- **Zusammengehörige Dateien erhalten.** JSON, Graphviz und PlantUML eines Exportvorgangs verwenden denselben Datenstand. Eindeutige Dateinamen schützen gleichzeitig erstellte Pakete vor gegenseitigem Überschreiben.
- **Scanantworten prüfen.** Nur die passende Antwort zum laufenden RAW-Scan kann die gespeicherte Karte ersetzen. Das gilt auch dann, wenn eine ältere Nachricht mit Retain-Flag dieselbe Scan-ID enthält.
- **Letzte Karte bei Abbruch behalten.** Eine Unterbrechung der MQTT-Verbindung, ein Neustart oder eine geänderte Zuordnung macht den laufenden Scan ungültig. Die letzte erfolgreiche Topologie bleibt verfügbar. Ein neuer Scan startet nur manuell.

Die [Anleitung zur Netzwerkkarte](../NetworkMap/README.md) beschreibt die Exportwege und ihre Rückgabewerte.

## 10. Gerätefunktionen und Kompatibilität

- **SONOFF TRVZB.** Die schreibgeschützte Variable `timer_mode_target_temp_valid` zeigt, ob die letzte Timer-Solltemperatur noch gilt. Bei `null` bleiben der letzte Zahlenwert und sein Zeitstempel erhalten. Die Gültigkeit wechselt auf `false`. Der Status allein sagt nichts darüber aus, ob der Timer läuft.
- **TS0001.** Die einkanalige Impulssteuerung wertet `ENABLE` und `DISABLE` korrekt aus. Das Modul sendet Aktivierung und Impulsdauer gemeinsam. Fehlt der zweite Wert, wartet es auf die Eingabe.
- **Kindersicherungen.** Bei vertauschten Schaltwerten behält das Modul die bisherige Bedeutung von `true` und `false` bei, sofern sie bekannt ist. Eine ungeklärte Zuordnung lässt sich im Geräteformular bestätigen.
- **Türschlösser.** Bestehende gesperrte Schlossaktionen lassen sich nach Prüfung ausdrücklich freigeben. Die Freigabe selbst sendet keinen Befehl. Ohne eindeutigen Endpunkt bleibt die Bedienung gesperrt. Prüft vor der Freigabe alle Automationen, denn ein zuvor wirkungsloses `false` kann entriegeln.
- **Alarme und Kontakte.** Wechselt ein Gerät wie der IMOU ZD1-EN von `alarm` zu `contact`, kann die alte Alarmvariable ihren letzten Wert behalten. Das Modul leitet aus dem Kontakt keinen Alarm ab. Stellt betroffene Ereignisse, Skripte und die Archivierung auf `contact` um und prüft die Schaltrichtung am Gerät.
- **Spannung.** Bei eindeutiger Einheit rechnet das Modul `voltage` korrekt um. Aus 400 mV werden 0,4 V, aus 2.800 mV werden 2,8 V und 415 V bleiben 415 V. Bestehende Archivwerte bleiben unverändert. Prüft eigene Umrechnungen und Grenzwerte.
- **Gerätebefehle.** Für bekannte Eigenschaften prüft das Modul die gemeldeten Rechte und zulässigen Werte. Das betrifft auch Skriptbefehle, etwa `TOGGLE`, Ventilsteuerungen und Empfindlichkeitsstufen.

Weitere Beispiele stehen unter [Automationen nach einem Geräte- oder Converter-Update](../Device/README.md#nach-einem-geräte--oder-converter-update).

## 11. Visualisierung und Kacheln

- **Mehrkanalschalter.** Bei gemeinsamem `state` mit `ON` und `OFF` sowie getrennten Kanälen bietet die Kachel eigene Tasten für **Gesamt ein** und **Gesamt aus**, etwa beim Zemismart ZMS-206EU-3. Die Einzelkanäle bleiben unabhängig bedienbar.
- **Kleine Kacheln.** Kanalbeschriftungen und Gesamtsteuerung sind besser angeordnet. Lange Kanallisten und der Verlauf lassen sich scrollen. Die Schalterkachel startet auch ohne Archivwahl.
- **Messwerte.** Die Schalterkachel berücksichtigt die Einheit kanalbezogener Spannungswerte auch im Archivdiagramm.
- **Sicherheitskachel.** Die Anzeige unterscheidet Alarmstufen und berücksichtigt aktive Alarme auch bei geschlossenem Kontakt. Entfallene Eigenschaften dienen nicht mehr als aktuelle Zustandsquelle.

## 12. Übersetzungen

Der deutsche Zigbee2MQTT-Sprachkatalog enthält **98 zusätzliche Einträge**. Dazu gehören Batteriespannung, Impulssteuerung, Countdown, Tastenaktionen, Ein-Tasten-Betrieb, Reglerfunktionen, manuelle Kalibrierung, Abwesenheitsverzögerung, Radarziele, Alarm- und Fehlerlisten, Meldungsstatus und Lufterfrischer. Bestehende Variablennamen können über die [Namensprüfung der Bridge](#1-bridge) übernommen werden.

## 13. Symcon Extension

- **Zigbee2MQTT 2.x und 1.x.** Die Extensions 6.19 und 6.12 ermitteln die Lichtfunktionen der Gruppen anhand der Mitglieder und ihrer Endpunkte.
- **Zigbee2MQTT 2.x.** Extension 6.19 unterstützt zusätzlich den Direktabruf der FP400-Gerätezonen und Bereichsmasken, die Übermittlung des Interviewstatus sowie kompaktere Endpunktdaten mit vollständigerer Zuordnung der Reporting-Attribute.

## 14. Dokumentation

Die deutschen und englischen Modulanleitungen erläutern die Variablen-Wartung, Geräteaktualisierungen, dynamische Listen, geänderte Geräteeigenschaften, MQTT-Befehle und den Betrieb mehrerer Bridges. Sie enthalten außerdem Anleitungen zum FP400-Zoneneditor, zum Export großer Netzwerkkarten und Beispiele für die öffentlichen PHP-Funktionen.

[Zur Modulanleitung](../README.md) · [Zum technischen Vergleich der beiden Builds](https://github.com/Burki24/Zigbee2MQTT/compare/4eecb6658419f292f63e174ba9890149c585f442...70e085cf64a3ba25eb414628db262ddd4568aad2)
