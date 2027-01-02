[Deutsch](README.md) | [English](README.en.md)

# Zigbee2MQTT Netzwerkkarte

Das Modul analysiert die Zigbee-Netzwerktopologie und stellt Geräte, Verbindungen, Routing-Tabellen und Scanfehler in Symcon dar. Die letzte Analyse wird lokal gespeichert und als interaktive HTML-SDK-Kachel visualisiert.

## Voraussetzungen

- Symcon 9.1 oder neuer und eine laufende Zigbee2MQTT-Installation.
- Ein erreichbarer Symcon-MQTT-Client oder MQTT-Server für diese Installation.
- Das Modul ist Bestandteil der [Zigbee2MQTT-Library](../README.md).

## Einrichtung

1. Eine Instanz **Zigbee2MQTT Netzwerkkarte** anlegen.
2. Den gleichen MQTT-Parent wie bei der zugehörigen Zigbee2MQTT-Bridge auswählen.
3. Das MQTT-Basistopic der Zigbee2MQTT-Installation eintragen.
4. Optional den LQI-Warnwert und die Standardansicht einstellen.
5. Eine Netzwerkanalyse starten.

Der LQI-Warnwert legt fest, ab welchem Wert eine Verbindung in der Kachel als schwach gilt. Die Standardansicht bestimmt nur die anfängliche Darstellung beim Öffnen der Kachel; sie kann später innerhalb der Kachel jederzeit temporär umgeschaltet werden.

## Netzwerkanalyse

Zigbee2MQTT fragt während einer Netzwerkanalyse jeden erreichbaren Router nacheinander ab. Dadurch kann das Zigbee-Netz vorübergehend stärker belastet werden.

- **Verbindungen analysieren** fordert LQI- und Nachbarschaftsdaten ohne Routing-Tabellen an.
- **Verbindungen und Routen analysieren** liest zusätzlich die Routing-Tabellen der Router.

Beim Start von **Verbindungen und Routen analysieren** erscheint deshalb zunächst ein Bestätigungsdialog:

![Bestätigung vor einer vollständigen Netzwerkanalyse](imgs/vollstaendige-netzwerkanalyse.png)

Die vollständige Analyse sollte nur gestartet werden, wenn die Routing-Tabellen tatsächlich für eine tiefergehende Diagnose benötigt werden. Sie fragt zusätzlich die Routing-Tabelle jedes erreichbaren Routers ab, kann dadurch deutlich länger dauern und die normale Zigbee-Kommunikation während des Scans spürbar belasten. In großen Netzwerken sind Laufzeiten von 20 Minuten oder länger möglich.

Mit **Vollständige Analyse starten** wird die Analyse verbindlich gestartet. **Abbrechen** schließt den Dialog, ohne eine Anfrage an Zigbee2MQTT zu senden. Für eine schnelle Prüfung der Geräte, Nachbarschaften und LQI-Werte genügt normalerweise **Verbindungen analysieren**.

Die Anfrage läuft vollständig asynchron. Die Symcon-Instanz wartet nicht blockierend auf die Antwort und zeigt währenddessen die verstrichene Zeit an. Bei großen Netzwerken kann die Analyse lange dauern. In einem Netzwerk mit ungefähr 100 Geräten und 69 Routern dauerte die Analyse ohne Routen etwa vier Minuten und mit Routen etwa 18 Minuten.

Während einer laufenden Analyse kann keine zweite Analyse gestartet werden. Falls Zigbee2MQTT keine Antwort mehr liefert, setzt **Scanstatus zurücksetzen** ausschließlich den lokalen Symcon-Status zurück.

Mit QoS 1 oder 2 und einem MQTT 5 Client mit auftragsbezogenen Bestätigungen zeigt der Scanstatus die Broker-Annahme mit Reason-Code an. Eine Ablehnung oder die Meldung über fehlende Abonnenten beendet den lokalen Wartezustand beim nächsten Statusabgleich. Die zuletzt gespeicherte Topologie bleibt verfügbar. Die neue Analyse ist abgeschlossen, sobald Zigbee2MQTT die zugehörigen Topologiedaten liefert.

Meldet Zigbee2MQTT dieselbe Verbindung mehrfach mit identischen Angaben, speichert das Modul sie einmal. Der Analysestatus zeigt an, wie viele Wiederholungen übersprungen wurden. Die Karte kann unvollständig sein, wenn beispielsweise ein Teil der Nachbartabelle mehrfach geliefert wurde. Im RAW-Export enthält `duplicate_links` in diesem Fall die Anzahl der übersprungenen Einträge. Hin- und Rückrichtung bleiben getrennt.

Widersprechen sich die Angaben für dieselbe Richtung, etwa bei der Verbindungsqualität oder den Routen, bleibt die bisherige Karte erhalten. Das gilt auch bei abweichender Analyseart, fehlenden Listen, ungültigen Einträgen oder doppelten Geräten. Nach einer Fehlermeldung können Sie die Analyse erneut starten.

Eine ausdrücklich leere Verbindungsliste ist gültig und ersetzt die bisherigen Verbindungen. Aus der Anzahl der Einträge lässt sich nicht erkennen, ob Zigbee2MQTT alle Nachbarn und Routen erfasst hat. Gemeldete Abfragefehler werden weiterhin angezeigt.

## Diagnoseansichten

Die Konfiguration zeigt:

- Geräte mit Typ, Modell, Netzwerkadresse, IEEE-Adresse, `last_seen` und Scanstatus
- gerichtete Verbindungen mit LQI, Beziehung, Tiefe und Anzahl zugehöriger Routen
- Routing-Einträge mit Zieladresse, nächstem Hop und Status
- fehlgeschlagene LQI- oder Routing-Abfragen

Wählen Sie unter **Geräte** eine Zeile aus, um direkt darunter die ein- und ausgehenden Verbindungen des Geräts aus der letzten Analyse zu sehen. Die Auswahl startet keinen neuen Scan. Wenn eine neue Analyse vorliegt, können Sie das Gerät erneut auswählen.

**Ausgewähltes Gerät öffnen** führt direkt zur Gerätekonfiguration. Die Schaltfläche erscheint, wenn die IEEE-Adresse auf demselben MQTT-Splitter und Basistopic genau einer Geräteinstanz zugeordnet ist.

Wählen Sie unter **Verbindungen für \<Gerätename\>** oder in der Übersicht **Verbindungen** eine Zeile aus, um die gespeicherten Routen genau dieser Richtung zu sehen. Die Detailtabelle zeigt den Router, die Zieladresse, den nächsten Hop und den Status. Sind für die ausgewählte Verbindung keine Routing-Einträge gespeichert, erscheint ein Hinweis. Beim Wechsel zu einem anderen Gerät wird die Routentabelle ausgeblendet.

**Routen dieser Verbindung aktualisieren** liest ab Zigbee2MQTT 2.7.0 gezielt die Routing-Tabelle des Routers oder Koordinators in der Spalte **Ziel**. Die Anfrage verwendet die Netzwerkadressen aus der gespeicherten Topologie. Symcon übernimmt nur Einträge, deren nächster Hop der **Quelle** entspricht, und zeigt den Zeitpunkt der Einzelabfrage im Routendetail an. Nach einem Wechsel der Netzwerkadresse lässt sich die Verbindung mit **Verbindungen analysieren** neu erfassen.

Der Koordinator sendet die Funkabfrage an das ausgewählte Zielgerät. Ob eine Routing-Tabelle zurückkommt, hängt vom Zielgerät ab. Manche Router beantworten Nachbarschaftsabfragen (LQI), liefern aber auf die separate Routing-Tabellenabfrage keine Antwort.

LQI-Werte sind gerichtet und können für Hin- und Rückweg unterschiedlich sein. Ein niedriger LQI oder eine fehlende Verbindung ist ein Diagnosehinweis, aber nicht automatisch ein Gerätefehler.

## Visualisierung

Die HTML-SDK-Kachel bietet eine interaktive Darstellung der zuletzt gespeicherten Analyse:

- Coordinator, Router und Endgeräte werden unterschiedlich dargestellt.
- Schwache Verbindungen und Verbindungen mit aktiven Routen können hervorgehoben werden.
- Geräte lassen sich anklicken, verschieben, zoomen und gemeinsam in die Ansicht einpassen.
- Die Gerätesuche findet Knoten anhand von Name, Modell, Typ oder Adresse und kann ein einzelnes Gerät oder dessen direktes Netzwerkumfeld hervorheben.
- Beschriftungen lassen sich für eine ruhigere Darstellung großer Netze ausblenden.
- Die Kachel startet selbst keine Netzwerkanalyse.

![Interaktive Netzwerkkarten-Kachel](imgs/netzwerkkarte-kachel.png)

Die Buttons der Kachel haben folgende Aufgaben:

| Button | Funktion |
|---|---|
| **Einpassen** | Zentriert die aktuell sichtbaren Geräte und Verbindungen und passt sie an die verfügbare Kachelfläche an. |
| **Schwache LQI** | Zeigt ausschließlich Verbindungen, deren LQI unterhalb des in der Instanz konfigurierten Warnwerts liegt. |
| **Routen** | Zeigt Verbindungen an, für die Routing-Einträge gespeichert sind. |
| **Ansicht** | Öffnet die Werkzeuge für Layoutwechsel, Gerätesuche, Umfeldfokus und das Ein- oder Ausblenden der Beschriftungen. |

Im Abschnitt **Ansicht** der Instanzkonfiguration werden das beim Öffnen verwendete Standardlayout und die anfängliche Sichtbarkeit der Beschriftungen festgelegt. Änderungen über den Button **Ansicht** innerhalb der Kachel gelten nur für die aktuell geöffnete Darstellung und verändern diese gespeicherten Vorgaben nicht.

![Ansicht der Netzwerkkarte konfigurieren](imgs/ansicht-konfiguration.png)

Die verfügbaren Layouts sind:

| Layout | Zweck |
|---|---|
| **Übersicht** | Ordnet Coordinator, Router und Endgeräte ringförmig an und ist für große Netze meist der beste Einstieg. |
| **Hierarchie** | Stellt das Netz stärker als Ebenenstruktur dar. Das kann bei kleineren Netzen oder Routing-Analysen hilfreich sein. |
| **Kreis** | Verteilt alle sichtbaren Geräte gleichmäßig auf einem Kreis. |
| **Raster** | Legt die Geräte in einem gleichmäßigen Raster ab und ist vor allem für sehr dichte Ansichten nützlich. |
| **Netzstruktur** | Lässt Cytoscape.js die Knoten anhand der Verbindungen frei anordnen. Das kann aussagekräftig sein, braucht bei großen Netzen aber mehr Platz. |

Über **Gerät suchen** kann ein Gerät anhand von Name, Modell, Typ, IEEE-Adresse oder Netzwerkadresse gefunden werden. **Umfeld** blendet anschließend nur das ausgewählte Gerät und seine direkten Nachbarn ein. **Alle anzeigen** hebt die Einschränkung wieder auf.

### Netzwerkkarte vergrößern

Der Vergrößern-Pfeil der Kachel öffnet die interaktive Netzwerkkarte in der großen Symcon-Ansicht.

### Routing-Ansicht

Der Button **Routen** reduziert die Darstellung auf Verbindungen mit mindestens einem gespeicherten Routing-Eintrag. Routing-Einträge lassen sich über **Verbindungen und Routen analysieren** oder für eine einzelne Verbindung über **Routen dieser Verbindung aktualisieren** laden.

![Routing-Ansicht der Netzwerkkarte](imgs/routing-ansicht.png)

Die Darstellung verwendet folgende Markierungen:

| Element | Bedeutung |
|---|---|
| Roter Knoten | Coordinator des Zigbee-Netzwerks |
| Blauer Knoten | Router |
| Türkiser Knoten | Endgerät |
| Grüner Pfeil | Gerichtete Verbindung, für die mindestens ein Routing-Eintrag vorliegt |
| Orangefarbener Rand | Bei diesem Gerät ist während der letzten Analyse mindestens eine Abfrage fehlgeschlagen |
| Kontrastreicher dunkler oder heller Rand | Aktuell ausgewähltes Gerät |

Die Pfeilrichtung entspricht der in den von Zigbee2MQTT gelieferten Topologiedaten enthaltenen Richtung von Quelle zu Ziel. Die Routing-Ansicht ist eine Diagnosehilfe und keine garantierte Echtzeitdarstellung des Weges jedes einzelnen Zigbee-Pakets. Routing-Tabellen können sich ändern und einzelne Abfragen können unvollständig bleiben.

Nach einem Klick auf ein Gerät erscheint unten links eine Detailkarte. Sie zeigt:

- den Anzeigenamen beziehungsweise die IEEE-Adresse des Geräts,
- den Gerätetyp, beispielsweise `Router`, sowie das Modell, sofern bekannt,
- fehlgeschlagene Abfragen der letzten Analyse.

Der Hinweis `Scanfehler: routingTable` bedeutet, dass Zigbee2MQTT die Routing-Tabelle dieses Routers während der letzten Analyse nicht erfolgreich lesen konnte. Das Gerät ist dadurch nicht automatisch offline oder defekt. Mögliche Ursachen sind beispielsweise eine Zeitüberschreitung, eine vorübergehend gestörte Kommunikation oder eine vom Gerät nicht beantwortete Routing-Abfrage. Ein erneuter Scan kann deshalb ein anderes Ergebnis liefern.

Ein Klick auf eine freie Stelle der Netzwerkkarte schließt die Detailkarte wieder.

Für die lokale Graphdarstellung wird [Cytoscape.js](https://js.cytoscape.org/) unter MIT-Lizenz mitgeliefert. Der vollständige Lizenztext liegt unter `NetworkMap/assets/CYTOSCAPE-LICENSE.txt`. Es werden keine externen Webressourcen nachgeladen.

## Exporte

Aus der gespeicherten Topologie und ihren Routing-Einträgen erzeugt Symcon lokal:

- JSON-Rohdaten
- Graphviz-DOT
- PlantUML

Die Exporte starten keinen zusätzlichen Netzwerkscan. Wegen der Größe vollständiger Netzwerkanalysen werden die Dateien nicht über den begrenzten Symcon-Ausgabepuffer heruntergeladen, sondern unter `user/IPSZigbee2MQTT/networkmaps` auf dem Symcon-Server gespeichert.

Die erzeugten Dateien enthalten einen Zeitstempel im Dateinamen. JSON eignet sich zur späteren technischen Analyse, Graphviz-DOT und PlantUML können in passenden externen Werkzeugen weiter visualisiert oder dokumentiert werden.

Die drei Dateien verwenden denselben Datenstand und einen gemeinsamen Zeitstempel mit zufälligem Zusatz. Verwenden Sie für die Zuordnung den vollständigen gemeinsamen Dateinamen ohne Endung. Skripte, die den Dateinamen allein aus der Uhrzeit bilden, müssen den Zusatz berücksichtigen. Die JSON-Datei erscheint zuletzt. Bei einem Schreibfehler entfernt das Modul die Dateien dieses Versuchs. Frühere Exporte bleiben erhalten.

**Den passenden Export wählen**

- Für kleine Karten genügt der direkte JSON-Abruf. Prüfen Sie vor dem Dekodieren auf einen leeren String. Ohne gespeicherte Daten erhalten Sie `[]`.
- Verwenden Sie für große Karten in einem lokalen Skript `Z2M_CreateNetworkMapRawFile`. Die Funktion liefert einen absoluten JSON-Dateipfad unter `IPSZigbee2MQTT/networkmaps` im Symcon-Datenverzeichnis außerhalb des Webserver-Ordners `user`. Lesen Sie die Datei lokal und löschen Sie sie nach Gebrauch. Schützen Sie die Dateien vor fremdem Zugriff, da sie Gerätenamen, Netzwerkadressen und Verbindungen enthalten.
- Für externe Anwendungen eignet sich die unten beschriebene blockweise Übertragung. Sie benötigt keinen Zugriff auf das Dateisystem des Servers. Kein Export löst einen Scan oder MQTT-Befehl aus.

## Skriptfunktionen

| Signatur | Beschreibung |
|---|---|
| `bool Z2M_StartNetworkScan(int $InstanceID, bool $IncludeRoutes)` | Startet eine asynchrone RAW-Netzwerkanalyse. Mit `IncludeRoutes = true` werden zusätzlich Routing-Tabellen abgefragt. |
| `bool Z2M_ResetNetworkScanStatus(int $InstanceID)` | Setzt ausschließlich den lokalen Status einer vermeintlich hängen gebliebenen Analyse zurück. |
| `string Z2M_ExportNetworkMapRaw(int $InstanceID)` | Liefert die gespeicherte Topologie als JSON oder bei Übergröße einen leeren String mit Hinweis. |
| `string Z2M_ExportNetworkMapGraphviz(int $InstanceID)` | Erzeugt aus der gespeicherten Topologie eine Graphviz-DOT-Darstellung. |
| `string Z2M_ExportNetworkMapPlantUML(int $InstanceID)` | Erzeugt aus der gespeicherten Topologie eine PlantUML-Darstellung. |
| `string Z2M_CreateNetworkMapExportFiles(int $InstanceID)` | Speichert RAW-, Graphviz- und PlantUML-Dateien unter `user/IPSZigbee2MQTT/networkmaps`; Rückgabewert ist der Verzeichnispfad, bei einem Fehler eine leere Zeichenkette. |
| `string Z2M_CreateNetworkMapRawFile(int $InstanceID)` | Erzeugt nur die vollständige JSON-Datei. Liefert den Pfad oder bei einem Fehler einen leeren String. |
| `array Z2M_BeginNetworkMapExport(int $InstanceID)` | Erstellt eine temporäre Kopie und liefert ihre Metadaten. |
| `array Z2M_ReadNetworkMapExportChunk(int $InstanceID, string $ExportID, int $Index)` | Liefert einen Block mit nullbasiertem Index. |
| `bool Z2M_EndNetworkMapExport(int $InstanceID, string $ExportID)` | Löscht die temporäre Kopie. Liefert bei unbekannter, abgelaufener oder nicht freigebbarer Kennung `false`. |

Verwenden Sie die Instanz-ID der Netzwerkkarte. `Z2M_StartNetworkScan` meldet mit `true` die Übergabe an MQTT auf `bridge/request/networkmap`. Ein laufender Scan, eine laufende Routenabfrage, eine belegte Sperre oder ein erkannter Sendefehler ergeben `false`. `Z2M_ResetNetworkScanStatus` meldet mit `true` das lokale Zurücksetzen und mit `false` eine nicht erhaltene Sperre. Ein bereits gestarteter Scan kann in Zigbee2MQTT weiterlaufen. Die Exporte verwenden die gespeicherte Topologie.

**Grenze der Direktausgabe.** Die bisherige Formatierung bleibt erhalten, solange sie passt. Bei Bedarf entfallen Einrückungen und Zeilenumbrüche. Alle Daten bleiben erhalten. Das Modul reserviert bis zu 4 KiB des Symcon-Ausgabelimits. Ist auch das kompakte JSON zu groß, meldet die Funktion einen Hinweis und liefert `''`. Nutzen Sie bei großen Karten direkt den Datei- oder Blockexport. Auch die Ausgabe des zusammengesetzten JSON per `echo` kann die Grenze erneut überschreiten.

**Blockweise Übertragung.** Bei Erfolg ist `status` gleich `ok`. Der Start liefert `export_id`, `size` in Byte, `chunk_size` bis 65.536 Byte, `chunks`, `encoding` (`base64`), `sha256` für die gesamte Datei und `expires_at` als Unix-Zeitstempel. Jeder Leseaufruf liefert `index` und `data`. Dekodieren Sie jeden Block einzeln, bevor Sie die Bytes zusammensetzen. Sie können Blöcke erneut lesen. Ein Timer entfernt abgelaufene Kopien automatisch. Pro Instanz sind vier parallele Übertragungen möglich. Kennungen verfallen nach fünf Minuten oder bei einem Kernel-Neustart. Ein neuer Scan verändert die bestehende Kopie nicht.

Fehler beim Start oder Lesen erkennen Sie an `busy` (später erneut versuchen), `output_limit` (Dateiexport nutzen), `invalid_index` (Blocknummer prüfen), `not_found` (Instanz und Kennung prüfen oder neu beginnen) oder `io_error` (Speicherplatz und Rechte prüfen). Geben Sie die Kennung nach Gebrauch immer frei. Das Beispiel sammelt die dekodierten Bytes im Speicher. Für große Datenmengen können externe Anwendungen die Bytes fortlaufend in eine lokale Datei schreiben und dabei die Prüfsumme berechnen.

```php
$transfer = Z2M_BeginNetworkMapExport($InstanceID);
if ($transfer['status'] !== 'ok') {
    throw new RuntimeException($transfer['status']);
}

$id = $transfer['export_id'];
try {
    $json = '';
    for ($i = 0; $i < $transfer['chunks']; ++$i) {
        $part = Z2M_ReadNetworkMapExportChunk($InstanceID, $id, $i);
        if ($part['status'] !== 'ok' || $part['index'] !== $i) {
            throw new RuntimeException('Invalid export block');
        }
        $bytes = base64_decode($part['data'], true);
        if ($bytes === false) {
            throw new RuntimeException('Invalid Base64');
        }
        $json .= $bytes;
    }
    if (strlen($json) !== $transfer['size'] || hash('sha256', $json) !== $transfer['sha256']) {
        throw new RuntimeException('Incomplete export');
    }
    $topology = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
} finally {
    Z2M_EndNetworkMapExport($InstanceID, $id);
}
```

**Antworten auf den RAW-Scan.** Während des Scans prüft die Instanz auf `bridge/response/networkmap` unter dem aktuellen Basistopic die Scan-ID als Ganzzahl oder gleichlautende Ziffernfolge. Antworten mit gesetztem Retain-Flag werden auch bei passender ID ignoriert. So bleibt der Scan offen und die gespeicherte Topologie erhalten. Fehlt das Feld `Retain` oder hat es den Wert `false` oder `0`, verarbeitet die Instanz die Antwort wie bisher. Nur `status = ok` mit `data.type = raw` und auswertbarem `data.value` ersetzt die Topologie. Ein anderer Status beendet den Scan mit einem Fehler. Bleibt die Antwort aus, können Sie den lokalen Status zurücksetzen.

**Unterbrochener Scan.** Eine getrennte MQTT-Verbindung, ein Wechsel des Basistopics oder ein Neustart macht den laufenden Scan ungültig. Bei zugeordneter Bridge gilt das auch für einen Wechsel der Zigbee2MQTT-Sitzung oder -Version. Die Instanz meldet den Fehler bei der nächsten Prüfung oder Antwort, auch wenn der Broker die Anfrage bereits angenommen hat. Die letzte gespeicherte Topologie bleibt erhalten. Der Scan in Zigbee2MQTT kann noch laufen. Warten Sie dessen Ende ab, bevor Sie bei Bedarf manuell einen neuen Scan starten. Das Modul wiederholt den Scan nicht automatisch.

**Routen einer einzelnen Verbindung.** Die gezielte Aktualisierung im Formular verwendet `bridge/request/action` mit `action = raw`. Jede Seite benötigt ihre eigene Zeichenfolge als Transaktions-ID auf `bridge/response/action`. Für alle Seiten zusammen gelten 60 Sekunden.

## Weitere Informationen

[Changelog](../CHANGELOG.md) · [Hauptanleitung](../README.md) · [CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)
