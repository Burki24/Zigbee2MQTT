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

Ein optionaler Zonenname wird nur in der Editor-Instanz gespeichert. **Auf Sensor übertragen** schreibt die Maske und den Aktivierungszustand. Beim Löschen fragt der Editor nach einer Bestätigung. Bleibt die Bestätigung nach dem Speichern oder Löschen aus, fragt der Editor den Sensor einmal erneut nach der Zonenliste. Bei einer Zeitüberschreitung kannst du **Zonen einlesen** direkt in der geöffneten Kachel verwenden.

### Prüfung der Gerätezonen

Der Editor übernimmt eine Zonenliste nur vollständig. Jede Zone benötigt eine eindeutige ganze Nummer von 1 bis 8, eine Maske aus 80 Hex-Zeichen mit mindestens einer markierten Zelle und einen Aktivierungszustand (`true` oder `false`). Die Reihenfolge und die Groß- oder Kleinschreibung der Hex-Zeichen spielen keine Rolle. Eine leere Liste (`[]`) bedeutet, dass keine Zonen eingerichtet sind. Bei einem leeren Objekt (`{}`) oder einer fehlerhaften Zone bleibt die letzte gültige Liste erhalten.

Beim Speichern und Löschen muss die gesamte gemeldete Liste der erwarteten Änderung entsprechen. Fehlt beispielsweise eine weitere Zone, bleibt der Auftrag offen und der Editor behält die bisherigen Namen. Bei einer Zeitüberschreitung lies die Zonen erneut ein und prüfe den Stand vor einem weiteren Schreibversuch.

Die Prüfung des Inhalts allein belegt nicht, wann der Sensor die Liste gesendet hat. **Zonen einlesen** verwendet weiterhin den normalen MQTT-Gerätestatus. Der [Direktabruf über die Geräteinstanz](../Device/README.md#fp400-gerätezonen-direkt-lesen) ordnet die Antwort einem bestimmten Leseauftrag zu.

## Zonen und Bereiche gemeinsam anzeigen

Unter **Ansichten** stehen je nach Geräteunterstützung zwei Übersichten zur Wahl.

- **Zonen + Bereiche** zeigt die nummerierten Gerätezonen und alle drei Bereichsmasken aus der letzten gemeinsamen Direktabfrage. Mit **Zonen und Bereiche einlesen** aktualisierst du beides über die Symcon Extension ab 6.19. Fehlt ein gemeinsamer Stand, bleibt die Übersicht bis zum Einlesen leer. Die Voraussetzungen sind unter [Bereichsmasken bearbeiten](#bereichsmasken-bearbeiten) beschrieben.
- **Softwarezonen + Bereiche** zeigt ausschließlich die Softwarezonen und die drei Bereichsmasken. Wähle bei Bedarf **Masken einlesen** und anschließend **Softwarezonen einlesen**. Die Ansicht benötigt gültige Masken und funktioniert auch dann, wenn die Gerätezonen inzwischen separat aktualisiert wurden.

Für beide Ansichten gilt Folgendes.

- Wechsle zwischen Raumansicht und Sensorraster. Klicke rechts auf eine Zone oder einen Bereich, um die Ebene aus- oder einzublenden. Ein Häkchen kennzeichnet sichtbare Ebenen. Beim erneuten Öffnen der Übersicht sind alle Ebenen eingeblendet.
- Die Farben und Nummern gehören zu den Gerätezonen. Inaktive Zonen haben gestrichelte Umrisse. Pfeile zeigen Ein- und Ausgänge, Punkte Störquellen und Kreuze ausgeschlossene Randzellen. Mehrere Symbole in derselben Zelle zeigen eine Überschneidung. Die Zellzahlen beziehen sich auf das vollständige Raster.
- Der Editor platziert jede Zonennummer möglichst mittig in der sichtbaren Zone. Er hält eingeblendete Bereichsmasken, die Sensormarkierung und andere Nummern frei. Bei wenig Platz verkleinert er die Schrift. Passt die Nummer auch dann nicht vollständig in die Zone, findest du sie weiterhin in der Legende.
- Unterstützt dein Gerät [Softwarezonen](#softwarezonen), zeigt die Übersicht die zuletzt aus Zigbee2MQTT eingelesenen Rechtecke als **S1**, **S2** usw. Mit **Softwarezonen einlesen** aktualisierst du sie separat. Wie im Modus **Softwarezonen** kann Symcon dabei fehlende Variablen für Belegung und Anzahl anlegen. Schlägt das Einlesen fehl, bleiben die Rechtecke bis zum erfolgreichen Abruf ausgeblendet. Die übrigen Ebenen bleiben sichtbar.
- **Orange Schraffur** zeigt, wo sichtbare Zonen eine **Störquelle** überlappen. **Rote Schraffur** markiert den Teil einer Zone im **ausgeschlossenen Randbereich**. Treffen beide Masken auf dieselbe Zonenfläche, kreuzen sich die Streifen. Bei Softwarezonen zählt die genaue Schnittfläche in Zentimetern. Eine gemeinsame Kante genügt nicht.
- Blende eine Maske aus, um ihre Schraffur auszublenden. Die Legende zeigt nur die Muster an, die für die eingeblendeten Zonen und Masken zutreffen.
- Beide Übersichten dienen nur zur Anzeige. Ein- und Ausblenden sendet keine Befehle. Die Schraffur verändert weder Zonen noch deren Auswertung. Mit **Ansichten → Konfigurationsansicht** kehrst du zum bisherigen **Zonentyp** zurück. Dort stehen je nach Gerät **Gerätezonen**, **Bereichsmasken** und **Softwarezonen** zur Wahl. Speichere oder verwirf einen offenen Entwurf vor dem Ansichtswechsel.

## Bereichsmasken bearbeiten

Mit der **Symcon Extension ab 6.19** für Zigbee2MQTT 2.x kannst du drei zusätzliche Bereiche zeichnen. Bestätige das Update in der zuständigen Bridge. Die Geräteinstanz benötigt die eingetragene IEEE-Adresse, native Zonen und alle drei les- und schreibbaren Masken. Fehlt **Bereichsmasken** unter **Zonentyp**, prüfe die [FP400-Funktionen in Zigbee2MQTT](https://www.zigbee2mqtt.io/devices/FP400.html) und aktualisiere die Geräteinformationen in Symcon.

| Bereich | Wirkung der markierten Zellen |
|---|---|
| Ein- und Ausgänge | Der Sensor erkennt schneller, wenn jemand den Raum betritt oder verlässt. |
| Störquellen | Der Sensor ignoriert Bewegungen, beispielsweise von Vorhängen. |
| Ausgeschlossener Randbereich | **Markiere die Fläche außerhalb des überwachten Bereichs.** Markierte Zellen werden von der Erkennung ausgeschlossen. Wer das ganze Raster markiert, schließt den gesamten Bereich aus. |

1. Wähle **Bereichsmasken** und **Masken einlesen**. Der Editor fragt die Zonen und die drei Masken direkt am Sensor ab. Die Masken belegen keinen der acht Zonenplätze.
2. Wähle eine Maske und zeichne im Raum oder im Sensorraster. **Andere Masken einblenden** zeigt die übrigen Bereiche zum Vergleich. Farben, Symbole und Zellzahlen helfen bei der Zuordnung. Bearbeitet wird nur die ausgewählte Maske.
3. Prüfe vor dem Speichern auch das vollständige Sensorraster. **Maske leeren** entfernt im Entwurf alle Markierungen dieser Maske, einschließlich der Zellen außerhalb der Raumansicht. Mit **Entwurf verwerfen** kehrst du zum eingelesenen Stand zurück.
4. Wähle **Auf Sensor übertragen** und bestätige den Vorgang. Eine vollständig leere Maske erfordert eine zusätzliche Bestätigung. Sie hebt die jeweilige Sonderbehandlung auf.

Vor dem Schreiben liest der Editor die Masken erneut. Bei einer zwischenzeitlichen Änderung stoppt er. Nach dem Schreiben prüft er alle drei Masken und die nummerierten Zonen direkt am Gerät. Jeder Leseauftrag kann bis zu 15 Sekunden dauern. Bearbeite währenddessen keine Bereiche in einem zweiten Editor. Fehlt die Bestätigung, kann die Änderung bereits wirksam sein. Verwirf den Entwurf und lies die Masken vor einem neuen Versuch erneut ein.

## Gerätezonen manuell sichern

**Umfang auswählen.** Ohne zusätzliche Auswahl entsteht wie bisher eine Sicherung im Format 1. Für Format 2 aktiviere unter **Sicherungen** vor dem Erstellen **Alle drei Bereichsmasken einschließen**. Dafür müssen die Voraussetzungen aus [Bereichsmasken bearbeiten](#bereichsmasken-bearbeiten) erfüllt sein. Auch leere Masken werden gespeichert. Bei fehlenden Masken bricht der Editor ab. Ältere Modulstände können nur Format 1 öffnen.

Für die Sicherung brauchst du Zigbee2MQTT 2.x, die Symcon Extension ab **6.14** und eine Geräteinstanz mit eingetragener IEEE-Adresse. Die Bridge zeigt die installierte Version der Extension an.

Der Editor prüft die vollständige Zonenliste anhand der von der Geräteinstanz gelieferten Revision. Die Reihenfolge der Felder innerhalb einer Zone spielt dabei keine Rolle. Vorhandene Sicherungen im Format Version 1 bleiben verwendbar.

1. Wähle **Gerätezonen**. Speichere oder verwirf einen offenen Entwurf und warte, bis laufende Zonenbefehle abgeschlossen sind.
2. Öffne **Sicherungen** und wähle **Neue Sicherung erstellen**. Der Editor fordert die Zonen direkt beim FP400 an. Bei einer fehlerhaften Liste oder nach 15 Sekunden ohne passende Antwort entsteht keine Sicherung.
3. Prüfe Nummer, Name, Aktivierungszustand und Anzahl der Rasterzellen jeder Zone. Eine leere Liste musst du zusätzlich bestätigen. Du kannst einen einzeiligen Kommentar mit bis zu 200 Zeichen ergänzen.
4. Wähle **Sicherung speichern**. Der Editor bestätigt den Erfolg erst, wenn er die neue Datei wieder eingelesen und die SHA-256-Prüfsumme geprüft hat. Beim Schließen vor dem Speichern entsteht keine Datei.

Jede Sicherung liegt als eigene JSON-Datei im privaten Symcon-Datenverzeichnis unter `IPSZigbee2MQTT/fp400/<IEEE-Adresse>/`. Ältere Dateien bleiben erhalten, auch wenn du die Editorinstanz löschst. Die Dateien enthalten die vollständigen Masken, Aktivierungszustände und im Editor gespeicherten Namen sowie Zeitpunkt, Kommentar, Modell, IEEE-Adresse, Gerätename und die verfügbaren Angaben zu Firmware, Montage und Ausrichtung. Nur die Zonenliste kommt aus dem Direktabruf. Die übrigen Angaben stammen aus Symcon.

Beide Formate enthalten keine Softwarezonen, Belegungsdaten, Grundrisse oder Kalibrierungen. Sie schreibt nichts auf den Sensor.

## Sicherungen verwalten

Unter **Gerätezonen → Sicherungen** zeigt der Editor die Sicherungen des ausgewählten FP400 mit Datum, Zonenanzahl und Kommentar. Die neueste Sicherung steht oben. Ab elf Dateien kannst du zwischen Seiten wechseln. Mit **Liste aktualisieren** lädst du Änderungen aus anderen Editorinstanzen. Das Öffnen der Liste löst keine Sensorabfrage aus.

- **JSON exportieren** lädt die ausgewählte Sicherung als Datei herunter. Bewahre sie geschützt auf. Sie enthält unter anderem die IEEE-Adresse, den Gerätenamen und die Zonendaten.
- **Sicherung importieren** öffnet die Dateiauswahl. Wähle eine unveränderte FP400-JSON-Sicherung im Format 1 oder 2 mit höchstens 32 KiB. Prüfe Gerät, Zeitpunkt, Kommentar und Zonen und wähle **Import bestätigen**. Der Editor prüft Dateiformat, Prüfsumme und alle Zonen. Er legt eine neue Datei an und überspringt bereits vorhandene Sicherungen mit derselben Prüfsumme.
- **Sicherung löschen** zeigt die gewählte Sicherung zur Kontrolle. Erst **Endgültig löschen** entfernt diese einzelne Datei. Hat sich die Datei seit der Auswahl geändert, aktualisiere die Liste und prüfe sie erneut. Eine beschädigte Datei wird gekennzeichnet und lässt sich nicht exportieren.

Bei einer leeren Liste und bei einer Sicherung eines anderen FP400 ist jeweils eine zusätzliche Bestätigung erforderlich. Der Editor speichert eine Kopie beim ausgewählten FP400 und behält die ursprüngliche Gerätekennung in der Datei. Solche Einträge sind als **Anderer FP400** markiert. Ein Import ändert weder Sensorzonen noch Namen im Editor. Import und Export setzen eine Ansicht voraus, die Dateiauswahl und Downloads unterstützt.

## Sicherung mit dem Sensor vergleichen

1. Speichere oder verwirf einen offenen Entwurf. Wähle unter **Gerätezonen → Sicherungen** eine Sicherung und dann **Vergleichen**.
2. Der Editor prüft die Datei und fragt die Zonen über die Symcon Extension ab Version 6.14 direkt beim FP400 ab. Er übernimmt nur die Antwort auf diesen Auftrag. Fehlt sie nach 15 Sekunden oder hat sich die Datei inzwischen geändert, erhältst du keinen Vergleich.
3. Prüfe für jede Zonennummer den Namen, den Aktivierungszustand und die Anzahl der Zellen. Die Spalte **Ergebnis** nennt alle Unterschiede. Auch bei gleicher Zellanzahl können sich die Masken unterscheiden. Die aktuellen Namen stammen aus dieser Editorinstanz. Auf dem Sensor liegen die Masken und Aktivierungszustände.
4. Wähle ein Ergebnis, um die zugehörige Zone im Raster mit 16 × 20 Zellen zu sehen. **Erneut vergleichen** startet eine neue Direktabfrage und hebt die Auswahl auf.

| Markierung | Bedeutung bei der Wiederherstellung |
|---|---|
| Grün • | Zelle in beiden Masken |
| Blau + | Zelle aus der Sicherung würde hinzukommen |
| Rot − | Zelle würde aus der vorhandenen Zone entfernt |
| Hellgrau | Zelle außerhalb beider Masken |
| Dunkelgrau ◆ | Die gesamte Zone existiert nur auf dem Sensor und bleibt erhalten |

Der Vergleich zeigt den Zeitpunkt der Sicherung und des Abrufs. Er warnt bei einer anderen IEEE-Adresse oder abweichender Montage und Ausrichtung. Die Montageangaben stammen aus dem letzten bekannten Gerätestand und der im Editor gespeicherten Positionierung. Fehlende Angaben werden separat ausgewiesen.

Anfangs ist keine Zone ausgewählt. **Fehlende Zonen auswählen** markiert die Zonen, die nur in der Sicherung stehen. **Alle abweichenden Zonen auswählen** umfasst zusätzlich geänderte Masken, Aktivierungszustände und Namen. Identische Zonen und reine Sensorzonen sind nicht auswählbar. Der Vergleich schreibt weder auf den Sensor noch in die Sicherung.

Bei Format 2 vergleicht der Editor mit Extension ab 6.19 zusätzlich alle drei Bereichsmasken und zeigt ihre Unterschiede im selben Raster. Wähle jede gewünschte Maske einzeln aus. Die Sammelauswahl betrifft nur nummerierte Zonen. Bei der Randmaske bedeutet eine hinzugefügte Markierung, dass die Zelle künftig ausgeschlossen ist.

## Ausgewählte Gerätezonen wiederherstellen

Bei Format 1 bleiben alle Bereichsmasken unverändert. Bei Format 2 folgen die einzeln ausgewählten Masken nach den nummerierten Zonen. Bestätige das Leeren gesondert, wenn die gesicherte Maske leer ist. Nach jedem Schritt prüft der Editor auch die übrigen Masken. Ein Abbruch setzt bereits ausgeführte Schritte nicht zurück.

1. Vergleiche die Sicherung mit dem Sensor. Markiere die gewünschten Zonen und wähle **Ausgewählte Zonen prüfen**.
2. Prüfe Zielgerät, Sicherungszeitpunkt, Zonennummern und die Anzahl neuer Zonen, überschriebener Masken und geänderter Aktivierungszustände. Bei einem anderen FP400 oder einer abweichenden Montage oder Ausrichtung musst du jeden Hinweis gesondert bestätigen. Der Editor dreht die Masken nicht.
3. **Zonennamen wiederherstellen** ist vorausgewählt. Prüfe für jede Namensänderung den bisherigen und den gesicherten Namen. Auch für eine fehlende Sensorzone kann der Editor noch einen Namen gespeichert haben. Ein leerer gesicherter Name löscht diesen Namen. Deaktiviere die Option, um lokale Namen zu behalten. Zonen mit reinen Namensänderungen entfallen dann aus der Auswahl.
4. Wähle **Jetzt wiederherstellen**. Bis dahin kannst du mit **Abbrechen** zur Auswahl zurückkehren. Verfolge danach im Dialog den Fortschritt für jede Zone.

Der Editor prüft die Sicherung und liest vor dem ersten Schreiben die vollständige Zonenliste erneut direkt vom FP400. Stimmt der Stand noch mit dem Vergleich überein, überträgt er die ausgewählten Zonen einzeln in aufsteigender Nummernfolge. Er löscht keine Zone. Bei reinen Namensänderungen aktualisiert er nach der Prüfung nur den lokalen Namen.

Fehlt die Rückmeldung zu einer übertragenen Zone, fragt der Editor nach fünf Sekunden einmal über `/get` nach. Nach der Rückmeldung prüft er die gesamte erwartete Liste über die Symcon Extension direkt am Sensor. Erst dann übernimmt er den Namen und fährt fort. Die letzte Direktprüfung ist zugleich der Abschlussvergleich.

Bei einer Abweichung oder nach 15 Sekunden ohne passende Antwort auf einen Auftrag stoppt der Ablauf. Bisherige Änderungen bleiben erhalten. Eine unbestätigte Zone kann bereits auf dem Sensor angekommen sein. **Erneut vergleichen** zeigt den aktuellen Stand. Wähle dann nur die noch benötigten Zonen aus. Nach einem Neustart läuft die Wiederherstellung nicht automatisch weiter.

### Wenn die Wiederherstellung stoppt

- **Name nicht bestätigt** bedeutet, dass der Editor den gespeicherten Namen nicht verifizieren konnte. Die Zone selbst kann bereits korrekt sein. Weicht beim nächsten Vergleich nur der Name ab, kannst du ihn ohne erneute Übertragung der Maske wiederherstellen.
- Bei einem zwischenzeitlichen Zonenauftrag oder geänderten lokalen Namen prüfe zuerst die Änderungen in anderen geöffneten Ansichten. Starte anschließend einen neuen Vergleich.
- Bleibt die Fortschrittsanzeige 20 Sekunden lang ohne Meldung, fragt die Kachel nur den Auftragsstatus nach. Der letzte Abschlussbericht bleibt vorübergehend im Editor verfügbar. Scheitert auch die Statusabfrage, kann der Auftrag noch laufen. Prüfe den Gerätestand vor einem neuen Versuch.

## Softwarezonen

Mit einem Converter, der die FP400-Geräteoption `software_zones` meldet, steht der zusätzliche Modus **Softwarezonen** zur Verfügung. Die Option ist ab Converter 26.141.0 verfügbar. Aktualisiere nach einem Zigbee2MQTT-Update bei Bedarf zuerst die Geräteinformationen, damit Symcon die neue Option erkennt.

Wähle **Softwarezonen** und **Zonen einlesen**. Ziehe auf dem kalibrierten Grundriss oder der Raumskizze ein Rechteck entlang der Sensorachsen. Die vier Grenzen lassen sich auch direkt in Zentimetern eingeben. X ist seitlich, mit negativen Werten links vom Sensor. Y verläuft in Blickrichtung. **In Zigbee2MQTT speichern** schreibt die Liste über die passende Bridge. Die Belegung und die Anzahl erkannter Ziele stammen aus den Positionsmeldungen des FP400.

Die Reihenfolge der Softwarezonen bestimmt ihre Nummern. Vor dem Entfernen zeigt die Kachel, welche Zonen aufrücken und welche direkten Verweise in Symcon-Ereignissen, Ablaufplänen und PHP-Skripten auf die betroffenen Variablen gefunden wurden. Prüfe die aufgeführten Verwendungen vor der Bestätigung. Auf betroffenen Ember-Koordinatoren kann die Erweiterung unten auch für vollständige Positionsmeldungen erforderlich sein.

## Nach einem Stromausfall

Wenn sich der FP400 erneut im Zigbee-Netz meldet, versucht [Converter 26.143.0](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.143.0/src/lib/lumi.ts#L2475-L2620), bis zu zwölf bekannte Einstellungen und die Abwesenheitszeit (`absence_timeout`) aus dem Gerätezustand in Zigbee2MQTT zurückzuschreiben. Dazu gehören die Montage, die Personenzählung und die Erkennungsempfindlichkeit des Raums. Welche Werte zurückgeschrieben werden, hängt davon ab, welche beim Anmelden noch in Zigbee2MQTT vorliegen.

1. Prüfe die gemeldete Montage in **Sensor positionieren**. Die in Symcon gespeicherte Position, Kalibrierung und die Zonennamen bleiben getrennt von den Geräteeinstellungen erhalten.
2. Wähle unter **Gerätezonen** die Aktion **Zonen einlesen**, bevor du etwas änderst. Der Editor kann noch den zuletzt gemeldeten Stand anzeigen. Die automatische Wiederherstellung umfasst weder die Gerätezonen noch die Masken für Ein- und Ausgänge, Störquellen und den Überwachungsbereich. Symcon überträgt alte Zonen nicht automatisch. Ein gespeicherter Name allein enthält keine Zonenmaske.
3. Prüfe **Softwarezonen** separat mit **Zonen einlesen**. Die Rechtecke sind in der Zigbee2MQTT-Geräteoption `software_zones` gespeichert.

## Workaround für Ember-Koordinatoren

Bei betroffenen Ember-Koordinatoren kann die Antwort des FP400 bei zwei oder mehr Zonen unvollständig ankommen. Dadurch kann der Editor die Zonenliste nicht vollständig einlesen oder eine Änderung nicht bestätigen. Die externe Zigbee2MQTT-Erweiterung `ember_fragments.mjs` setzt eingehende Zigbee-APS-Fragmente wieder zusammen. [Fehlerbericht zu Ember](https://github.com/Koenkk/zigbee-herdsman/issues/1886)

1. Speichere [`ember_fragments.mjs`](https://github.com/errieman/zigbee2mqtt-aqara-fp400/blob/main/external_extensions/ember_fragments.mjs) im Verzeichnis `external_extensions` innerhalb des Zigbee2MQTT-Datenverzeichnisses. Der integrierte FP400-Konverter genügt, wenn Zigbee2MQTT bereits `native_zones` anbietet.
2. Setze bei Bedarf `advanced.enable_external_js` auf `true` und starte Zigbee2MQTT neu. [Zigbee2MQTT-Anleitung für externe Erweiterungen](https://www.zigbee2mqtt.io/advanced/more/external_extensions.html)
3. Prüfe im Zigbee2MQTT-Log die Meldung `z2m:ember-fragments: Reassembling incoming APS fragments`. Wähle anschließend im Zoneneditor **Zonen einlesen** und prüfe, ob alle eingerichteten Zonen erscheinen.

### Live-Test mit vier Zonen

Am 8. Dezember 2026 wurden mit Ember und geladener Erweiterung vier Zonen im Editor angelegt und an den FP400 übertragen. Zigbee2MQTT bestätigte den Zonenstand und meldete in `native_zones` alle vier Zonen mit den IDs 1 bis 4, jeweils aktiv und mit vollständiger Maske. Im Editor waren die Zonen Waschbecken, Toilette, Dusche und Badewanne sichtbar.
