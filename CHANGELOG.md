# Unveröffentlicht

[Deutsch](CHANGELOG.md) | [English](CHANGELOG.en.md)

Dieser Changelog beschreibt Version **7.0** für Symcon 9.1. Die Ausgangsbasis für die gemeinsame Entwicklung der 6.x-Reihe war die veröffentlichte Beta **5.43** (`ce8aba0de27c8e9a6ffbaa91759009fb34d11806`).

> [!CAUTION]
> **Beim Wechsel von 5.x wird „Erkennen“ als neue String-Variable angelegt.** Die neue Variable erwartet `identify` statt `true`. Bestehende Skripte, Links und Automationen müssen bei Bedarf auf die neue Variablen-ID umgestellt werden. Die alte Bool-Variable bleibt mit ihrer ID, ihrem Wert, ihrer bisherigen Sichtbarkeit und ihren Benutzeranpassungen erhalten; nur die veraltete Modul-Standardaktion wird deaktiviert. Benutzerdefinierte Aktionen bleiben erhalten. Es gibt keine automatische Weiterleitung alter Modulaufrufe.

Bereits durch ältere Testing-Versionen ausgeblendete Variablen oder entfernte Benutzeraktionen werden nicht automatisch wiederhergestellt: Die vorherigen Einstellungen sind nicht gespeichert und müssen bei Bedarf anhand eines Backups geprüft werden.

## 7.0 gegenüber dev_V6

- **[Konfigurator](Configurator/README.md).** Die Gerätesuche und **Listen aktualisieren** laden das Formular nicht mehr vollständig neu. Unveränderte Geräte- und Gruppentabellen behalten Filter und Scrollposition.
- **MQTT-Zuordnung.** Der Debug der Geräte- und Gruppeninstanz erklärt, warum Symcon einen Befehl blockiert (`MQTT-Versand`), eine Nachricht verwirft (`MQTT-Empfang`) oder die Aktualisierung der Informationen abbricht (`LoadDeviceInfo`). Mögliche Gründe sind eine abweichende IEEE-Adresse oder ein mehrdeutiges MQTT-Topic.
- **Zugangsverwaltung am Schloss.** Anlernen und Löschen erfordern einen vollständigen [Auftrag](Device/README.md). Einzelaktionen der Teilfelder entfallen. Zwei schreibgeschützte Statusvariablen kennzeichnen die Gültigkeit von Zugangskennung und Ergebniscode.
- **Numerische Schreibgrenzen.** Nach Einzel- und Sammelaktualisierungen prüft das [Gerätemodul](Device/README.md) Aktionen und Skriptbefehle vor dem Versand auf die aktuellen Grenzen und Schrittweiten. Ein ungültiger Wert stoppt den gesamten Auftrag.
- **Taster.** Die [Wertanzeige](Device/README.md) lernt neue `action`-Werte beim ersten Tastendruck und behält sie nach einem Geräteabruf oder Neustart. Fehlt eine Übersetzung, meldet Symcon das einmal pro gelerntem Wert.
- **Zugangscodes am Türschloss.** Benutzerplatz und PIN oder RFID gemeinsam im [Geräteformular](Device/README.md) eingeben. Zum Löschen den Platz erneut bestätigen. Das Modul maskiert den Auftrag im Debug und deaktiviert die Einzelaktionen. Bestehende Skripte prüfen.

- Die Variablen-Wartung der Bridge hat drei einzeln aufklappbare Bereiche für verwaiste Variablen, eigene Profile und Darstellungen sowie Variablennamen und Übersetzungen.
- Bridge, Geräte und Gruppen blenden im MQTT-Status enthaltene Review-Kandidaten standardmäßig aus. Ein Kontrollkästchen zeigt sie wieder an. Der Status nennt die sichtbare Anzahl und die Gesamtzahl.

- Der deutsche Sprachkatalog ergänzt Doppelklick, langen Tastendruck, Ein- und Ausschalten sowie Bezeichnungen für die interne Temperatur und Fehler bei der externen Temperaturmessung.

- **32-Bit-Systeme.** Geräte und Gruppen verarbeiten MQTT-Meldungen wieder. Bridge-Diagnosen, FP400-Zonen und MQTT-Anfragen berücksichtigen auch Zeitwerte und Transaktionsnummern oberhalb der 32-Bit-Grenze.

- **Gerätebefehle.** Die Exposes von Zigbee2MQTT bestimmen je Eigenschaft die Schaltwerte, Auswahlmöglichkeiten, Grenzen und Rechte. Modell und Firmware ändern diese Angaben nicht mehr. Aktualisiere am Gerät die Geräteinformationen und prüfe bestehende [Automationen](Device/README.md#nach-einem-geräte--oder-converter-update), besonders `TOGGLE`, `motion_sensitivity` und Schlossaktionen. Alte IDs und eigene Aktionen bleiben erhalten. Entfallene Modulaktionen werden deaktiviert.
- **Achtung!** Beim Wechsel von `alarm` zu `contact` (z. B. IMOU ZD1-EN) entfällt der abgeleitete Alarm. Stelle Skripte, Ereignisse und Archivierung auf `contact` um und prüfe die Schaltrichtung. Die alte Alarm-ID kann einen veralteten Wert anzeigen.

- Beide FP400-Übersichten passen Position und Größe der Zonennummern an die sichtbare Fläche an. Auch bei gedrehtem Grundriss und ausgeblendeten Masken bleiben die Nummern innerhalb der Zone. Reicht der Platz nicht aus, steht die Nummer nur in der Legende.

- Im FP400-Menü **Ansichten** wählst du zwischen **Konfigurationsansicht**, **Zonen + Bereiche** und **Softwarezonen + Bereiche**. Die letzte Ansicht blendet alle Gerätezonen aus. Beide Übersichten markieren Überschneidungen mit Störquellen orange und mit dem ausgeschlossenen Rand rot. Bei doppelter Überlagerung kreuzen sich die Schraffuren.

- Die FP400-Ansicht **Zonen + Bereiche** zeigt Gerätezonen und Bereichsmasken aus einer gemeinsamen Abfrage. Du kannst jede Ebene einzeln ein- und ausblenden.

- Mit der Symcon Extension 6.19 kannst du im FP400-Zoneneditor Ein- und Ausgänge, Störquellen und ausgeschlossene Randbereiche einzeichnen. Du kannst alle drei Masken mitsichern, grafisch vergleichen und einzeln wiederherstellen. Bisherige Sicherungen bleiben verwendbar und lassen die Bereichsmasken unverändert.

- Der [Konfigurator](Configurator/README.md#3-verwendung-der-instanzen) warnt vor mehrdeutigen MQTT-Namen. Für bestehende Namen wie `Raum/request` sind [Geräteanfragen](Device/README.md#bestätigte-gerätebefehle) nach erfolgreicher Probe möglich. Klassische Befehle und Szenen erfordern aktuelle Meldungen ohne Retain-Flag für `online` und eine stabile Version bis einschließlich 2.14.4. Das Modul verhindert unsichere Ersatzbefehle und lehnt mehrdeutige neue Namen ab. Bestehende Namen bleiben unverändert.
- Beim Anlegen von Gruppen und beim Umbenennen prüft die Bridge neue MQTT-Namen auf Konflikte mit bekannten Geräten und Gruppen in beiden Richtungen. Der Konfigurator zeigt beide betroffenen Namen an. Geräte und Gruppen mit dem Topic `0` können wieder Meldungen empfangen.
- Fehlerhafte MQTT-Listen für Geräte oder Gruppen lassen den letzten gültigen Bestand der Bridge unverändert. Eine leere Liste `[]` leert weiterhin den jeweiligen Bestand.
- Bei der Empfängerprüfung gelten `home`, `home/` und `/home` am selben MQTT-Splitter als dasselbe konfigurierte Basistopic. Mehrere passende Bridges sperren Geräte- und Gruppenschaltbefehle sowie Szenen, bis die Zuordnung eindeutig ist.
- Bei Umbenennung oder Entfernung prüfen Geräte, Gruppen und Bridge das Ziel anhand der bekannten Zuordnungen. Das schützt bestehende Automationen vor Befehlen und Zustandsmeldungen für einen anderen Empfänger. Der Konfigurator berücksichtigt gebundene IEEE-Adressen und Gruppen-IDs unabhängig von der Listenreihenfolge.
- Bei MQTT-Anfragen mit Wartezeit zählt die erste gültige, fristgerechte Antwort auf dem passenden Antworttopic derselben Verbindung. Gerätetransaktionen erfordern die passende ID. Für ältere Bridge- und Extension-Antworten ohne ID gelten [besondere Zuordnungsregeln](Bridge/README.md#mqtt-bestätigungen-und-zeitlimits). Bei diesen Anfragen bestätigt eine Antwort mit Retain-Flag keinen neuen Befehl. Bei Teilfehlern bleiben die Fehler je Eigenschaft erhalten. Nach einem Timeout wiederholt das Modul einen bereits übergebenen Gerätebefehl nicht.
- Nach einem Verbindungs- oder Versionswechsel prüft das Modul die Transaktionsunterstützung bei Bedarf neu. Ein Wiederanlauf wiederholt keine Gerätebefehle. Für Namen mit der Endung `/request` können gespeicherte Online- und Versionsmeldungen den klassischen Versand nicht freigeben. Gerätelisten, Endpunkte und Gruppen bleiben ihrer MQTT-Verbindung und ihrem Basistopic zugeordnet.
- Geräte und Gruppen verarbeiten überlappende MQTT-Zustandsmeldungen je Instanz der Reihe nach. Auch gleiche Werte können weiterhin „Bei Aktualisierung“ auslösen. Frühere FP400-Zonenmeldungen können keine späteren Aufträge bestätigen. In der Bridge-Diagnose überschreiben verspätete Aufrufe keine neueren Prüfergebnisse.
- Das Gerät erkennt lesbare MQTT-Listen anhand ihrer Exposes, einschließlich verschachtelter Listen und Objekte. Meldungsstatus und Anzahl sind je Liste optional. Neue Positionen verwenden die gemeldeten Datentypen. Vorhandene IDs, Variablentypen und Aktualisierungsereignisse bleiben erhalten. Die Wartung schützt fehlende Positionen und Felder auch bei älteren Suchergebnissen.
- Vollständige, gültige MQTT-Listen aktualisieren die vorhandene Textvariable als JSON-Array nach den Positionen und vor Anzahl und Meldungsstatus. Auch gleiche Listen lösen „Bei Aktualisierung“ aus. Prüfe Automationen und Archivierung. Unvollständige, ungültige oder als Retain zugestellte Listen lassen den letzten gültigen Text stehen.
- Über die Hauptvariable lassen sich vollständige schreibbare Listen als JSON-Array senden. Das Modul prüft Rechte, Typen, Längen und Werte vor dem Versand. Ein ungültiger Eintrag stoppt den gesamten Auftrag. Einzelpositionen bleiben schreibgeschützt.
- Listen verwenden Positionen und erlauben wiederholte Werte. Für Änderungen des Alarmzustands direkt `alarm_active` auswerten. Der Listenstatus meldet kein `conflicting` aufgrund einer anderen Property mehr.
- Der FP400 wiederholt blockierte Kontextprüfungen und fehlgeschlagene Statusaktualisierungen lokal. Nach einem Topicwechsel kann eine alte Zonenbestätigung auch bei vorübergehend blockierter Prüfung nicht wieder gültig werden.
- Für den Aqara FP400 kannst du in der Variablenverwaltung zehn schreibgeschützte Statusvariablen einzeln anlegen. Automationen können die Gültigkeit der Sensorzonen, ihre Anzahl und das Vorhandensein jeder Zone anhand ihrer festen Zonennummer prüfen.
- Die Variablen-Wartung schützt die Felder nativer FP400-Zonen vor dem Löschen. Sie zeigt entfallene Listenpositionen, fehlende Felder und unbestätigte Zuordnungen getrennt nach Prüfgrund an.
- Die Variablen-Wartung schützt Geräte- und Gruppenvariablen bei leerem MQTT-Statusspeicher auch vor bereits vorgemerkten Löschungen.
- Die Variablen-Wartung merkt sich den Empfang einzelner Eigenschaften über Neustarts hinweg. Teilmeldungen und Alter allein führen zu keinem Löschvorschlag. Eine bestätigte Nachfolgevariable in derselben Instanz und eine erneute Schutzprüfung sind vor dem Löschen erforderlich.
- Der FP400-Zoneneditor akzeptiert gültige Direktantworten auch dann, wenn Symcon die Felder einer Zone anders anordnet. Die Prüfung der vollständigen Zonenliste bleibt bei Sicherung, Vergleich und Wiederherstellung erhalten.
- Der FP400-Zoneneditor prüft beim Wiederherstellen auch lokale Namen und dazwischenliegende Zonenaufträge. Bei Fehlern stoppt er die Übertragung. Fehlt eine Fortschrittsmeldung, fragt die Kachel den Status ab, ohne einen Schreibbefehl zu wiederholen.
- Im FP400-Zoneneditor kannst du ausgewählte Gerätezonen und auf Wunsch ihre Namen nach Bestätigung wiederherstellen. Der Editor zeigt den Fortschritt je Zone und prüft vor dem ersten Schreiben und nach jeder Übertragung alle Zonen direkt am Sensor.
- Der FP400-Zoneneditor vergleicht eine Sicherung mit den direkt ausgelesenen Gerätezonen. Er zeigt fehlende und zusätzliche Zonen, geänderte Namen und Aktivierungszustände sowie Maskenunterschiede im Raster an.
- Der FP400-Zoneneditor zeigt vorhandene Sicherungen an. Du kannst sie als JSON exportieren, nach Prüfung importieren und einzeln nach Bestätigung löschen. Der Import verändert keine Sensorzonen.
- Im FP400-Zoneneditor kannst du Gerätezonen mit der Symcon Extension ab 6.14 direkt vom Sensor lesen, prüfen und mit Namen und Kommentar als separate JSON-Dateien in Symcon sichern.
- Der FP400-Zoneneditor verwirft fehlerhafte Zonenlisten vollständig. Speichern und Löschen werden erst bestätigt, wenn auch alle übrigen Gerätezonen dem erwarteten Stand entsprechen.
- Mit der Symcon Extension 6.14 für Zigbee2MQTT 2.x können Skripte die nativen FP400-Zonen direkt am Sensor auslesen. Die Geräteinstanz ordnet das Ergebnis dem jeweiligen Leseauftrag zu. Das Update der Extension wird in der Bridge manuell bestätigt.
- Die einkanalige Impulssteuerung (`inching_control_set`) zeigt `ENABLE` und `DISABLE` korrekt an. Das Modul sendet Aktivierung und Dauer gemeinsam und wartet bei fehlenden Werten auf die Eingabe.
- Deutsche Bezeichnungen für Impulssteuerung, Tastenaktionen, Reglerbetrieb, Abwesenheitsverzögerung und Efekta-Lufterfrischer ergänzt.
- Beim SONOFF MINI-ZBDIM zeigt die schreibgeschützte Variable `delayed_power_on_time_valid` an, ob die Einschaltverzögerung gültig ist. **Achtung:** Bei `null` oder einem unzulässigen Wert bleibt der letzte Zeitwert erhalten. Verwende ihn in Automationen nur bei `true`. Für Eingaben gelten die Grenzen und die Schrittweite der Gerätedefinition.
- Bei numerischem `timer_mode_target_temp` zeigt die neue schreibgeschützte Variable `timer_mode_target_temp_valid` an, ob die gespeicherte Timer-Solltemperatur noch gilt. Bei `null` bleibt der letzte Zahlenwert erhalten. Automationen sollten ihn nur bei gültigem Status verwenden.
- Das Löschen aller Bindings eines Geräts verwendet den von Zigbee2MQTT erwarteten Payload-Schlüssel target.
- Die Discovery liest bereits beobachtete Statusmeldungen über den lokalen MQTT-5-Snapshot. Eine leere Antwort entfernt veraltete Treffer. Ältere Klienten bleiben ohne Änderungen an der Konfiguration nutzbar.
- Die Discovery nutzt die lokale Nachrichtenbeobachtung neuer MQTT5Klienten. Ältere Clients bleiben unterstützt. Neu angelegte oder neu zugeordnete Geräte übernehmen die zuletzt empfangene Verfügbarkeit aus ihrer Bridge, wenn Gateway, Basistopic, Gerätetopic und IEEE-Adresse übereinstimmen. Dafür ist kein Umbau bestehender Instanzen erforderlich.
- Discovery und Bridge erkennen den MQTT 5 Client aus MQTT5Klient und dem früheren Mosquitto-Paket. Bestehende Gateways bleiben verbunden. Die Bridge berücksichtigt gespeicherte QoS- und Ablaufwerte jetzt auch beim eigenständigen Client.
- Geräte und Gruppen erzeugen bei umfangreichen MQTT-Meldungen weniger Debug-Einträge. Empfangene Werte und wiederholte Schreibversuche bleiben nachvollziehbar. Fehlgeschlagene Schreibvorgänge nennen die betroffene Variable und ihre ID.
- Die Bridge prüft verwaiste Variablen in größeren Netzen schneller. Sie wertet die Geräteliste bei eindeutigen Zuordnungen einmal pro Suchlauf aus. Die Referenzprüfung fragt nur noch Instanzen ab.
- Die Zuordnung von Gerätevariablen und der Aufbau von HTML-Kacheln benötigen weniger Zeit. Beim Öffnen eines Geräteformulars wird die Geräteliste der passenden Bridge nur einmal abgerufen.
- Wiederholte Gerätemeldungen aktualisieren den Aktualisierungszeitpunkt und lösen „Bei Aktualisierung“ auch bei gleichem Wert aus. Der Änderungszeitpunkt bleibt dabei erhalten. Das gilt auch für die Belegungszonen des Aqara FP400.
- Discovery exportiert die Docker-Konfiguration für Zigbee2MQTT ohne MQTT-Zugangsdaten. Die Bridge zeigt auf Anfrage, ob eine neuere Stable-Version verfügbar ist, und verlinkt auf die offiziellen Installations- und Updateanleitungen. Updates, Stable-/Dev-Wechsel und Wiederherstellungen erfolgen in der jeweiligen Installationsumgebung.
- Die gezielte Routing-Abfrage zeigt MQTT-5-Broker-Ablehnungen mit Reason-Code an. Ein angenommener Auftrag wartet weiterhin auf die Antwort des Routers.
- Die Bridge zeigt mit einem aktuellen MQTT 5 Client die Broker-Grenzen an und weist auf einen zu hohen eingestellten QoS-Wert hin.
- Discovery findet Zigbee2MQTT-Installationen über die bestehende Verbindung eines aktuellen MQTT 5 Clients, wenn dieser die Online-Meldungen des jeweiligen Basistopics abonniert hat.
- Die Geräteoption `retention` zeigt an, ob Zigbee2MQTT zuletzt MQTT 5 gemeldet hat. Sie betrifft Gerätenachrichten, die Zigbee2MQTT veröffentlicht.

- Der MQTT-5-Zweig meldet Broker-Ablehnungen bei QoS 1 oder 2 für einzelne Anfragen mit Reason-Code. Bleibt die Zigbee2MQTT-Antwort aus, zeigt die Meldung an, ob der Broker die Nachricht angenommen hat. Dafür ist ein MQTT 5 Client mit auftragsbezogenen Bestätigungen erforderlich.
- Die Netzwerkkarte zeigt bei QoS 1 oder 2 im MQTT-5-Zweig die Broker-Bestätigung zur laufenden Analyse. Eine Ablehnung oder fehlende Abonnenten beendet den lokalen Wartezustand. Die letzte vollständige Analyse bleibt verfügbar.
- Die OTA-Zentrale zeigt im MQTT-5-Zweig bei QoS 1 oder 2 die Broker-Bestätigung für den bestätigten OTA-Start. Bei Ablehnung oder fehlenden Abonnenten erscheint der Reason-Code im Ergebnis und der lokale Wartezustand endet.
- `Symcon-9.1_MQTT5` setzt Symcon 9.1 voraus. Unter Symcon 9.0 kann `dev_V6` weiter genutzt werden. Beim Wechsel zuerst Symcon aktualisieren und dann die vorhandene Modulbibliothek auf den neuen Zweig umstellen.
- Zeilenauswahl übernimmt das Gerät und den Endpoint für Gruppenmitglieder sowie die Angaben für Gruppenszenen, Gruppenoptionen, Geräteoptionen, Bindings, Reportings und Netzwerksicherheit. Änderungen werden über eigene Aktionen ausgeführt.
- Die Assistenten für Binding und Reporting senden erst nach der letzten Bestätigung. Erweiterte Reporting-Parameter in JSON werden nur bei eingeblendeten erweiterten Optionen mitgesendet.
- Der Binding-Assistent deaktiviert Cluster, die laut bekannten Endpoint-Daten nicht zur gewählten Geräteverbindung passen. Geräte- und Gruppenoptionen zeigen direkt das passende Eingabefeld für Zahl, Schalter, Auswahl, Attributliste oder Text und JSON.
- Die Netzwerkkarte nutzt natives Vollbild und zeigt die Verbindungen des ausgewählten Geräts in beiden Richtungen. Sie kann die zugehörige Geräteinstanz öffnen und bei unterstützten Routern eine Routing-Tabelle gezielt abfragen. Die Geräteauswahl verwendet gespeicherte Daten und startet keinen Scan.
- Der zuletzt beobachtete Weg zum Koordinator erscheint mit Zeitstempel in Gerätedetails und Netzwerkkarte, sobald die Extension einen Pfad erfasst hat. Z-Stack wird ab Extension 6.10 und Ember ab 6.11 unterstützt. Mitgeliefert sind 6.11 für Zigbee2MQTT 2.x und 6.09 für 1.x.
- Start und Planung eines OTA-Updates zeigen im selben Bestätigungsdialog das Gerät, die Aktion und die beiden Firmware-Versionen. Der Auftrag wird erst nach Bestätigung übertragen.
- Die Bridge speichert Zigbee2MQTT-Backups außerhalb des WebServer-Verzeichnisses. Sie übernimmt die bisherigen Modul-Backups beim Anwenden der Konfiguration und erhält gleichnamige Dateien.

## Neu

- Die [Bridge](Bridge/README.md) zeigt den zuletzt gemeldeten Zigbee2MQTT-Commit in der schreibgeschützten Variablen `commit`. Damit lassen sich Entwicklungsstände mit gleicher Versionsnummer unterscheiden.

- **Zeitlich begrenzte Zugänge.** Das [Geräteformular](Device/README.md) bietet bei passender Definition gemeinsame Eingaben für PINs und Karten. Zum Löschen ist eine Bestätigung erforderlich.

- **Discovery und Konfigurator.** Die Discovery erkennt vorhandene Konfiguratoren auch bei äußeren Schrägstrichen im Basistopic. Bei mehreren Treffern entfällt das Angebot zur Neuanlage oder zum Umzug für dieses Ziel. Der Konfigurator zeigt die zugehörige Bridge mit Name und ID. Die Bridge warnt schon vor dem Speichern eines doppelt verwendeten Basistopics am selben Gateway.

- **Bridge, Geräte und Gruppen.** Die Formulare warnen bei mehrfacher Zuordnung desselben MQTT-Gateways und Basistopics. Die betroffenen Bridges erscheinen mit Name und ID. Symcon protokolliert jeden Konflikt einmal. Der Empfängerschutz bleibt unverändert.

- **Bridge.** Unter **Erweiterte Administration → Variablen-Wartung** können Sie jetzt Variablennamen prüfen, vorgeschlagene Übersetzungen übernehmen und fehlende Schlüssel als JSON herunterladen.

- **Bridge.** Unter **Variablennamen prüfen** hat jede Vorschlagsliste einen eigenen Button **Alle übernehmen**. Die Vorschau enthält auch ausgefilterte Zeilen. Erst nach Bestätigung ändern sich die Namen.

- **Geräte.** Der deutsche Sprachkatalog erkennt 18 weitere Bezeichnungen für Batteriespannung, Countdown L4 und L5, Ein-Tasten-Modus, manuelle Kalibrierung und Radarziele. Bestehende Namen bleiben bis zur Bestätigung in der Bridge erhalten.

- **Bridge.** **Variablennamen prüfen** findet lokal verfügbare und mögliche Übersetzungen auch für ältere oder dynamisch angelegte Variablen. Sie können mehrere Namen gemeinsam prüfen und bestätigen sowie fehlende Schlüssel als JSON herunterladen.

- **Bridge.** Nach **Instanzen aktualisieren** können Sie vorhandene englische Standardnamen einzeln prüfen und die Übersetzung ausdrücklich bestätigen. Eigene Bezeichnungen bleiben erhalten.

- **Bridge.** Nach **Instanzen aktualisieren** zeigt die Bridge die neu angelegten Variablen mit Name, Ident und ID je Gerät. Fehlende Übersetzungen und Fehler erscheinen in getrennten Listen. Die fehlenden Schlüssel lassen sich als JSON-Übersetzungsvorlage herunterladen.

- **Netzwerkkarte.** Vollständige RAW-Daten lassen sich auch oberhalb des Skriptausgabelimits als private JSON-Datei speichern oder blockweise abrufen.

- Mindestversion Symcon 9.1; alle sechs Module verwenden `IPSModuleStrict`. Vor einem Update von 5.x oder früherem Testing ist ein vollständiges Backup erforderlich; ein Downgrade erfolgt nur durch dessen Wiederherstellung.
- Native Symcon-Darstellungen für Schalter, Aufzählungen, Messwerte, Helligkeit, Farbe, Rollläden, Dauer und Datum/Uhrzeit ersetzen automatisch erzeugte Modul-Standardprofile. Benutzerdefinierte Profile und Darstellungen haben weiterhin Vorrang. Alte `Z2M.*`-Profile werden nicht global gelöscht; profilabhängige Skripte müssen geprüft werden.
- Eigene, an das Symcon-Theme angepasste Kacheln für Heizungen, Schaltaktoren mit optionalen Messwerten und mehreren Kanälen, Sensoren, Sicherheitsgeräte, Fenstergriffe und Aktionen. Archivdiagramme werden nur für aufgezeichnete Variablen angeboten. Leuchten und Rollläden verwenden native Symcon-Darstellungen; separate RGB-/Tunable-White-HTML-Kacheln gehören nicht zum aktuellen Lieferumfang.
- Heizungs-Vorgabewerte sowie Fallback-Temperaturbereiche und Kelvin-Grenzen lassen sich pro Geräteinstanz einstellen. Abgeleitete Kelvin- und Farbwerte unterstützen passende native Lichtdarstellungen und Voreinstellungen.
- Lokaler Variablenkatalog mit Einzel- und Mehrfachauswahl, gezielter Anlage, Deaktivierung, Wiederfreigabe manuell gelöschter Variablen und Anzeige von Darstellungswechseln. Ein manueller Neuaufbau berücksichtigt aktuelle Exposes und bekannte Payloads.
- Instanzbezogene Variablen-Wartung erkennt verwaiste Variablen. Archivierte oder referenzierte Variablen sind geschützt; jede Löschung wird erneut geprüft und einzeln bestätigt. Die Bridge liefert eine nach MQTT-Verbindung und Basistopic getrennte Übersicht, löscht aber nicht zentral.
- Geräteoptionen mit typisierten Editoren für Boolean, Enum, Zahl, Text, JSON und Attributlisten. Bekannte Werte und gerätespezifische Optionsdefinitionen werden zusammen angezeigt.
- Binding und Reporting mit Endpoint-, Cluster-, Attribut- und Zielauswahl, Anzeige bestehender Konfiguration und explizitem Aktualisieren der Endpoint-Daten aus dem passenden Bridge-Cache.
- Gerätewartung für erneutes Interview, Neukonfiguration und bestätigtes normales, erzwungenes oder blockierendes Entfernen aus Zigbee2MQTT. Die Symcon-Instanz wird dabei nicht automatisch gelöscht.
- Gruppenverwaltung für Mitglieder einschließlich Endpoints, Gruppenoptionen und Zigbee-Szenen. Ein Klick auf eine Zeile der Mitglieder- oder Geräteliste übernimmt Gerät und Endpoint. Gruppenauswahlen bleiben auf die passende MQTT-Verbindung beschränkt.
- Neues Netzwerkkarten-Modul mit asynchronem Scan, Topologie, Verbindungsqualität, Routing, Suche, Filtern, einstellbarer Ansicht, nativer Symcon-Vergrößerung und Export. Eine vollständige Netzwerkanalyse erfordert Bestätigung und kann das Zigbee-Netz vorübergehend belasten.
- Zentrale OTA-Verwaltung für ausdrücklich unterstützte Geräte: Prüfungen, Updates, Downgrades, eigene Firmware-URLs, Planung, Aufheben der Planung, Abbruch, Fortschritt, Restzeit und Ergebnisübersichten. Die Oberfläche verhindert mehrere gleichzeitig gestartete Updates.
- Erweiterte Bridge-Diagnose mit Health Check, Coordinator Check, Events, Warnungen, Fehlern sowie nicht unterstützten oder unvollständig interviewten Geräten.
- Erweiterte Anlernsteuerung mit Zielauswahl und Zeitbegrenzung sowie Verwaltung von Blocklist und Passlist. Restriktive Passlist-Änderungen erfordern eine Sicherheitsbestätigung.
- Zigbee2MQTT-Backups werden als ZIP-Datei auf dem Symcon-Server gespeichert. Große Antworten werden begrenzt und stückweise verarbeitet; ein direkter Base64-Export über die öffentliche PHP-Schnittstelle wird nicht angeboten.
- Install-Code-Katalog mit maskierter Anzeige, erneutem Senden und bestätigtem Löschen sowie Touchlink-Scan, Identify und bestätigtem Factory-Reset. Gespeicherte Install-Codes sind nicht verschlüsselt und können Bestandteil von Symcon-Backups sein.
- Bestätigte Bridge-Expertenaktionen für ausgewählte administrative Befehle, einschließlich klarer Rückmeldungen und bewusst gewählter JSON-Parameter.
- Zusätzliche Ablaufplan-Actions für Umschalten, Übergänge, Kelvin-Farbtemperatur und Szenenabruf; Übergangsaktionen sind auf passende Geräte- und Gruppeninstanzen begrenzt.
- Vollständige englische Haupt- und Modul-Anleitungen, synchronisierte Beta-/Migrationshinweise und ein konsolidierter Changelog. Frühere chronologische Entwicklungsnotizen bleiben als ausdrücklich gekennzeichnete Historie verfügbar.
- Entwicklungswerkzeuge für isolierte MQTT-Gerätesimulation und die Suche fehlender Übersetzungen sowie deutlich erweiterte Regressionsprüfungen und interne Helper-Diagnose.

## Fixes

- Die Netzwerkkarte behält bei fehlerhaft aufgebauten Analyseantworten den bisherigen Stand. Ausdrücklich leere Listen bleiben gültig.
- Die Netzwerkkarte übernimmt identische Verbindungen nur einmal und zeigt die Anzahl übersprungener Wiederholungen an. Bei widersprüchlichen Angaben bleibt die bisherige Karte erhalten.
- Der zentrale DebugHelper maskiert sensible Felder in strukturierten MQTT-Diagnosen. Bridge und Konfigurator geben eingehende MQTT-Rahmen nicht mehr als Hexdaten aus.
- Geräte und Gruppen entfernen erkannte Zugangsdaten wie `arm_code` vor der Empfangswarteschlange. Variablenpflege und Support-Export filtern auch frühere Zustandspuffer.
- **Geräteabruf und Befehle.** Parameterlose Schreibbefehle blockieren die Variablenanlage nicht mehr. Zeitlich begrenzte Zugänge, Entriegeln mit Zeitangabe und Tastenfeldbefehle werden zusammen geprüft. Prüfen Sie eigene Aktionen auf bisherige Teilvariablen.
- **Helligkeit.** Eigenständige numerische Einstellungen verwenden die Geräteskala. Prüfen Sie nach einem Einzelabruf eigene Regler und Automationen. Lampen behalten die Prozentsteuerung.

- **Lichtgruppen.** Nach einer vollständigen Gruppenabfrage sperrt das Modul entfallene Lichtfunktionen auch für Skripte und Presets. Eigene Aktionen, IDs und Archive bleiben erhalten. Fehlt der Farbmodus, nutzt die Gruppe einen unterstützten Farbraum. **Achtung:** Prüfen Sie nach einem Mitgliederwechsel Ihre Automationen und wählen Sie [Gruppeninformationen aktualisieren](Group/README.md). Ein gesperrter Wert verhindert den gesamten Schreibauftrag.

- Die Bridge ignoriert ungültige Werte für dauerhaftes `permit_join` sowie leere oder falsch typisierte `last_seen`-Angaben. Sie warnt pro MQTT-Netz nur bei neu aktiviertem `permit_join` oder einer Änderung auf ein anderes Format als `epoch`. Die Meldung zu `last_seen` nennt das MQTT-Topic und den gemeldeten Wert.

- **Geräteaktualisierung.** Bei einem Typkonflikt bleibt die vorhandene Variable mit ihrer ID und ihren Einstellungen erhalten. Das Modul warnt im Protokoll und setzt Wertübernahme und Modulaktion für diese Variable aus. Entzieht ein Expose das Schreibrecht, bleibt die bisherige Standardaktion auch nach einem Sammelabruf gesperrt. Eigene Aktionen bleiben erhalten.

- **Endpunkt-Cache.** Beim erneuten Lesen eines unveränderten Cache-Eintrags bleiben bestätigte Cluster, Bindings und Reportings erhalten. Eine gespeicherte Geräteliste kann nach einer Live-Meldung mit Interviewdaten auf derselben Verbindung keine entfernten Endpunkte mehr freigeben.

- Modell und Dokumentationslink bleiben auch bei fehlendem Gerätebild verfügbar. Das Modul erkennt WebP-Bilder auch unter einer PNG-Adresse, etwa beim SBTR-001AEU. Eine manuelle Aktualisierung der Geräteinformationen lädt fehlende Bilder erneut.
- **Reporting.** Die Extension 6.18 für Zigbee2MQTT 2.x überträgt gemeinsam verwendete Attribute vollständig und verkleinert die Geräteantworten. Die Anzeige trennt alte Einträge ohne eindeutige Attributzuordnung. Bei fehlenden Namen nach dem Extension-Update am betroffenen Gerät **Geräteinformationen aktualisieren** wählen.

- **Geräteinterviews.** Die Extension 6.17 für Zigbee2MQTT 2.x meldet unvollständige Interviews. Geräte und Gruppen behalten bei erkannten Zwischenständen ihre bisherigen Definitionen. Befehle an entfallene numerische Endpunkte werden bei bestätigtem Bestand abgewiesen. Die Reporting-Anzeige fasst identische Einträge pro Endpunkt zusammen.

- **Netzwerkkartenexporte.** Der direkte JSON-Abruf wechselt bei Bedarf zur kompakten Darstellung und liefert bei Übergröße einen leeren String mit Hinweis. Zusammengehörige Dateien verwenden denselben Datenstand und einen gemeinsamen zufälligen Namenszusatz, damit sich zeitgleiche Exporte nicht überschreiben.

- **MQTT-Wiederverbindung.** Verspätete Antworten der alten Sitzung bestätigen keine offenen Bridge-, Extension- oder Watchdog-Anfragen mehr. Verfügbarkeitsmeldungen während eines Ausfalls füllen den Bridge-Speicher nicht wieder auf. Nach einem unterbrochenen RAW-Scan bleibt die letzte Topologie erhalten. Ein neuer Scan startet nur manuell.

- Die Sicherheitskachel unterscheidet Alarmstufen und berücksichtigt aktive Alarme auch bei geschlossenem Kontakt. Frühere Alarm- und Kontaktvariablen dienen nach Wegfall des Exposes nicht mehr als Zustandsquelle.
- **Spannung.** Bei eindeutiger Einheit verarbeitet das Modul `voltage` auch bis einschließlich 400 mV und oberhalb von 400 V korrekt. Die Schalterkachel zeigt Kanalwerte in mV auch im Archivdiagramm mit der richtigen Einheit an. Vorhandene Archivwerte bleiben unverändert.
- **Lichtgruppen und Szenen.** Nach vollständiger Aktualisierung mit Extension 6.16 (2.x) oder 6.12 (1.x) entfallen nicht mehr unterstützte Lichtwerte aus dem Gruppenspeicher. Bestehende Variablen bleiben erhalten. Die Gruppenoption `transition` unterstützt Sekundenbruchteile und weist negative Werte vor dem Versand zurück.

- Bei einem gemeinsamen `state` mit `ON`/`OFF` und getrennten Kanälen bietet die Schalterkachel getrennte Tasten für „Gesamt ein“ und „Gesamt aus“. Sie startet auch ohne Archivwahl. Lange Kanallisten und der Verlauf sind in kleinen Kacheln scrollbar.

- Bei vertauschten Schaltwerten behält eine bestehende Variable ihre bisherige Boolean-Zuordnung, sofern sie bekannt ist. Prüfe ungeklärte Zuordnungen und bisher gesperrte Schlossaktionen vor der Freigabe.
- Überlappende MQTT-Listenmeldungen vermischen keine Positionswerte mehr. Nach einem Geräte- oder Topicwechsel bleibt der alte Meldungsstatus ungültig.
- Scheitert das Speichern von `alarm_active`, bleibt der Meldungsstatus unbekannt. Das Modul holt ausgefallene Statusaktualisierungen auch nach einem Fehler beim Einrichten der Wiederholung nach.
- Geräte und Gruppen verwenden Übersetzungen und Metadaten innerhalb eines Aufrufs erneut. Zustandskacheln zeigen pro MQTT-Meldung den Endstand. Alle Variablenupdates und einzelnen Tastenimpulse bleiben erhalten.
- Der Konfigurator lädt fehlende Listen im Hintergrund. Die klassische Discovery begrenzt die Wartezeit. Die Netzwerkkarte behält beim Aktualisieren des Scanstatus die aktuelle Ansicht.
- Die Extension 6.12 für Zigbee2MQTT 2.x und 6.10 für 1.x baut Gerätelisten schneller auf. In der 2.x-Variante bleiben Gruppenmerkmale bei zyklischen Geräteobjekten erhalten.
- Gemeldete Zigbee-Helligkeitswerte werden auf den nächsten ganzen Prozentwert gerundet. Bei üblichen Helligkeitsbereichen stimmt der gemeldete Prozentwert dadurch mit dem eingestellten Wert überein.
- Verspätete MQTT-Antworten mit Transaktions-ID können nach einem Timeout keine neue Anfrage mehr durch eine wiederverwendete ID abschließen. Die ID-Vergabe bleibt auch nach Konfigurationsänderungen und Neustarts fortlaufend.

- Die neue Erkennen-Migration wurde zusätzlich im echten Symcon-9.1-Testsystem mit sichtbaren und ausgeblendeten Altvariablen, Benutzerprofilen, Darstellungen, funktionierenden Benutzeraktionen und wiederholter Ausführung geprüft.
- Farb- und Helligkeitsbefehle sind unabhängig: Farbbefehle übernehmen nicht ungefragt die aktuelle Helligkeit. Schwarz und fehlende beziehungsweise unbrauchbare Helligkeitswerte werden korrekt behandelt; HSV-/RGB-Konvertierungen wurden abgesichert.
- Native Zahlenparameter werden passend zum Integer-/Float-Typ registriert und erfüllen die strengere Validierung in Symcon 9.1. Einheiten, Millivolt-/Volt-Umrechnung und nachgelieferte Temperatur-/Taupunktwerte werden konsistent behandelt.
- Schreibgeschützte Exposes erhalten keine Bedienaktion. Beschreibbare Textwerte nutzen die kompatible Werteingabe; Status-Texte erhalten keine aktionspflichtige Darstellung. Voreinstellungen behalten Bruchwerte und besondere Enum-Werte, vermeiden Dubletten und lassen sich gezielt wiederherstellen.
- Schaltwerte werden nicht vorzeitig als erfolgreich gesetzt; wiederholte empfangene Werte aktualisieren wieder den Schreibzeitpunkt. Partielle MQTT-Payloads werden zusammengeführt, verschachtelte Objekte bleiben erhalten und Listen werden vollständig ersetzt. GET-Abfragen berücksichtigen nur lesbare und nicht gefilterte Properties.
- Große Exposes-, Geräte-, Discovery- und Transaktionsdaten verwenden begrenzte beziehungsweise komprimierte Puffer. Formulare nutzen Caches, Discovery kann veraltete Daten asynchron aktualisieren und Katalogänderungen werden gesammelt statt mehrfach gespeichert.
- Konfiguratoren und Gruppenlisten unterscheiden MQTT-Verbindungen auch bei gleichem Basistopic. Bereits zugeordnete Instanzen bleiben bei fehlendem physischem Gerät sichtbar; Konfigurator-Anlage, Umzug und Eigenschaftsänderungen benötigen die entsprechende Anwenderauswahl.
- Gerätebild-Downloads prüfen TLS, Größe und Bildformat (PNG oder WebP). Direkte Discovery-Verbindungen über MQTT-TLS prüfen Zertifikat und Hostnamen, sofern dies nicht ausdrücklich deaktiviert wird; es erfolgt kein automatischer unverschlüsselter Rückfall. Zugangsdaten, Tokens und Install-Codes werden in den vorgesehenen Diagnoseausgaben maskiert.
- Exposes-Migrationen behalten Wiederherstellungsdaten, Benutzeranpassungen und kontrollierte Fehlerzustände. Kurzzeitig nicht verfügbare Instanzschnittstellen während Modulupdates führen nicht mehr zu den bekannten Formular-/Timer-Warnungen. OTA-Statusmeldungen verursachen keine rekursive MessageSink-Flut mehr.
- Weitere deutsche Geräte-, Energie-, Schutz-, Wetter- und Modusübersetzungen wurden ergänzt. Fehlende Enum-/Preset-Übersetzungen werden wieder erkannt; Diagnoseberichte enthalten die nötigen Informationen ohne die vorgesehenen Geheimnisse offenzulegen.
- Der Extension-Installationspfad wurde korrigiert; Lesefehler brechen die Installation ab. Zusätzliche MQTT-Abonnements der Extension wurden entfernt. Installation und Aktualisierung erfolgen ausschließlich nach Anwenderaktion.

- Seit Extension 6.09 brechen fehlende Gerätedefinitionen und Fehler einzelner Mitglieder beim Ermitteln der Gruppen-Exposes die Gruppenabfrage nicht mehr ab. Gruppendaten und verfügbare Funktionen der übrigen Mitglieder werden weiterhin geliefert; betroffene Geräte werden protokolliert und bei der nächsten Abfrage erneut berücksichtigt.

- Beide Symcon-Extensions sind auf Version 6.08 angehoben. Gruppenabfragen verwenden die von Zigbee2MQTT für das jeweilige Gerät und seine Optionen aufgelösten Exposes. Dynamische Funktionen fehlen dadurch nicht mehr in den Gruppen; ältere Definitionen bleiben unterstützt.
- Die OTA-Erkennung beider Extensions berücksichtigt das aktuelle Definitionsfeld `ota`, einschließlich einer ausdrücklich deaktivierten Unterstützung. Nur bei fehlendem Feld wird das ältere `supports_ota` verwendet. Das Extension-Update wird weiterhin manuell über die Bridge bestätigt.

- Discovery bietet den Umzug falsch verbundener oder unverbundener Konfiguratoren wieder an. Vorhandener Konfigurator und Zielverbindung werden ausdrücklich ausgewählt; gleiche Basistopics auf verschiedenen MQTT-Verbindungen werden weiterhin nicht automatisch zusammengeführt.

- Das Schalter-Symbol bleibt bei Ein und Aus identisch. Der unpassende Symbolname für den eingeschalteten Zustand wurde korrigiert.

- Die Erkennen-Migration lässt die Sichtbarkeit, Namen, Icons, Beschreibungen, Positionen, Darstellungen, Profile und benutzerdefinierten Aktionen bestehender Bool-Variablen unverändert. Die neue Enum-Variable wird zusätzlich angelegt. Wiederholtes Übernehmen verändert auch nachträgliche Benutzeranpassungen an der alten Variable nicht. Die Migration sendet keinen Gerätebefehl und kann nach einem Abbruch erneut ausgeführt werden.

- Bei Leuchtmitteln erhalten nur die tatsächlichen Lichtstatusvariablen aus den `light`-Exposes die Ein/Aus-Rolle, auch bei mehreren Endpoints. Zusatzoptionen wie „Nicht stören“, verzögertes Einschalten und Impulssteuerung bleiben bedienbar, werden jedoch nicht mehr als Lichtstatus angeboten.

- Einmalige Befehle wie „Erkennen“ erhalten eine Schaltfläche statt einer Ein/Aus-Darstellung. Dadurch konkurrieren sie in nativen Kacheln nicht mehr mit dem eigentlichen Schaltstatus eines Leuchtmittels.

- Die Online-Anzeige der Bridge berücksichtigt zusätzlich die aktuelle MQTT-Verbindung und aktualisiert sich auch in geöffneten Formularen bei Verbindungsabbruch und Wiederverbindung. Gemeldete Versionsinformationen bleiben erhalten.
- RAW-Netzwerkkarten werden in der Bridge als JSON-Text gespeichert. Der bisherige Typfehler beim Empfang einer Netzwerkanalyse entfällt; Graphviz- und PlantUML-Ausgaben bleiben Text.

- Geräte und Gruppen verarbeiten Availability-Meldungen älterer Zigbee2MQTT-Versionen wieder als Klartext (`online`/`offline`). Die Prüfung ungültiger Payloads bleibt für andere Nachrichten aktiv.
- Manuell hinzugefügte MQTT-Broker bleiben in Discovery auch bei gleichem Basistopic auf anderen Servern sichtbar. Dubletten werden anhand von Broker-Verbindung und Basistopic erkannt.

- Verspätete MQTT-Antworten mit abweichender Transaktions-ID schließen keine neueren Anfragen mehr ab. Antworten ohne ID werden nur bei einer eindeutig passenden offenen Anfrage übernommen.
- Geräte und Gruppen verwerfen skalare und fehlerhafte JSON-Payloads ohne TypeError. Leere Availability-Nachrichten bleiben unterstützt.
- Die Netzwerkkarte übernimmt nur Antworten mit passender Transaktions-ID für den laufenden RAW-Scan. Antworten mit gesetztem Retain-Flag können auch bei passender ID weder den Scan beenden noch die gespeicherte Topologie ersetzen.
- Discovery ordnet vorhandene Konfiguratoren anhand von Basistopic und MQTT-Verbindung zu. Gleiche Basistopics auf unterschiedlichen Servern werden nicht mehr verwechselt.

- Beide Symcon-Extensions sind auf Version 6.07 angehoben. Ungültige JSON-Anfragen werden kontrolliert verworfen; Geräte- und Gruppenanfragen funktionieren auch mit mehrstufigen MQTT-Basistopics. Das Extension-Update wird weiterhin manuell gestartet.

- Abgebrochene Migrationen stellen den vorherigen MQTT-Verarbeitungszustand wieder her. Alte Exposes-Dateien bleiben als Wiederherstellungsquelle erhalten; ungültige Altdaten brechen die Migration ausdrücklich ab.
- MQTT-Anfragen warten bei vorübergehend belegter Transaktionssperre innerhalb ihres Zeitlimits weiter. Fertige Antworten werden atomar entnommen; abgelaufene Transaktionen werden beim nächsten erfolgreichen Zugriff aufgeräumt.

- Die Gruppenverwaltung verwendet für Geräte und Endpoints den vorhandenen Cache der passenden Bridge. Dadurch entfallen die wiederholten vollständigen Geräteabfragen und deren Timeouts beim Öffnen und Bedienen des Formulars.

- Eine vorübergehend belegte MQTT-Transaktionssperre führt nicht mehr zum fatalen Abbruch einer Anfrage oder Formularaktion. Bestehende Transaktionsdaten bleiben geschützt.
- Kann die Installation einer Extension nicht bestätigt werden, enthält die Bridge-Fehlermeldung Hinweise zur Prüfung von Verbindung und Versionsinformationen.

## Bekannte Einschränkungen

- Das klassische WebFront kann neue native Darstellungen erst nach einem Neuladen der Browserseite korrekt anzeigen. Unter Symcon 9.1 wurde das Verhalten unabhängig vom Modul reproduziert; für Symcon 9.0 liegt eine Nutzermeldung vor. Die Kachel-Visualisierung ist nicht betroffen.
- Ein automatischer Rückweg auf 5.x ist nicht vorgesehen. Besonders profilabhängige Skripte sowie Verweise auf die frühere Erkennen-Variable müssen nach dem Update geprüft werden.

Frühere Entwicklungszwischenstände und ältere 5.x-Einträge: [Historische Änderungsnotizen](docs/CHANGELOG_HISTORY.md). Der technische Abgleich mit der letzten Beta steht im [Dokumentations- und Migrationsnachweis](docs/VERIFICATION.md).
