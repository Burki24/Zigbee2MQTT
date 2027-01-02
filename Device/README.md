[Deutsch](README.md) | [English](README.en.md)

[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FBurki24%2FZigbee2MQTT%2Frefs%2Fheads%2FSymcon-9.1%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-zigbee2mqtt-version-5-x/139819)
[![Symcon Version](https://img.shields.io/badge/Symcon%20Version-9.1%3E-green)](https://www.symcon.de/de/service/dokumentation/einfuehrung/systemvoraussetzungen/versionenuebersicht/#version-91)
[![License](https://img.shields.io/badge/License-CC%20BY--NC--SA%204.0-green.svg)](https://creativecommons.org/licenses/by-nc-sa/4.0/)
[![Check Style](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/style.yml/badge.svg?branch=Symcon-9.1)](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/style.yml?query=branch%3ASymcon-9.1)
[![Run Tests](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/tests.yml/badge.svg?branch=Symcon-9.1)](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/tests.yml?query=branch%3ASymcon-9.1)

# Zigbee2MQTT-Gerät  <!-- omit in toc -->  

   Mit diesem Modul werden die Geräte von Zigbee2MQTT in Symcon als Instanz abgebildet

## Inhaltsverzeichnis <!-- omit in toc -->  

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Konfiguration](#4-konfiguration)
  - [4.1 Praxisablauf nach dem Anlegen](#41-praxisablauf-nach-dem-anlegen)
  - [4.2 Visualisierung und Kacheln](#42-visualisierung-und-kacheln)
  - [4.3 Temperatur-Visualisierung](#43-temperatur-visualisierung)
  - [4.4 Farbtemperatur in der Beleuchtungs-Kachel](#44-farbtemperatur-in-der-beleuchtungs-kachel)
  - [4.5 Gerätewartung](#45-gerätewartung)
  - [4.6 Erweiterte Geräteentfernung](#46-erweiterte-geräteentfernung)
  - [4.7 Geräteoptionen](#47-geräteoptionen)
  - [4.8 Binding und Reporting](#48-binding-und-reporting)
  - [4.9 Variablenverwaltung](#49-variablenverwaltung)
  - [4.10 Troubleshooting](#410-troubleshooting)
- [5. Statusvariablen](#5-statusvariablen)
- [6. PHP-Funktionsreferenz](#6-php-funktionsreferenz)
- [7. Aktionen](#7-aktionen)
- [8. Anhang](#8-anhang)
  - [1. Changelog](#1-changelog)
  - [2. Spenden](#2-spenden)
  - [3. Lizenz](#3-lizenz)

## 1. Funktionsumfang

- Darstellung aller von Z2M gelieferten Werte in Symcon
- Inklusive der Verfügbarkeit des Gerätes als Variable (Online-Variable), wenn dies in Z2M aktiviert ist: [availability](https://www.zigbee2mqtt.io/guide/configuration/device-availability.html).
- Automatische Auswahl passender Variablentypen anhand der Daten aus Z2M
- Automatische Zuordnung moderner Variablendarstellungen, soweit die Exposes dies zulassen
- Eigene HTML-SDK-Kacheln für häufige Gerätetypen wie Schaltaktoren mit Messwerten, Heizungen, Sensoren, Sicherheitskontakte, Fenstergriffe und Aktionsgeräte
- Komfortable Pflege von Zigbee2MQTT-Geräteoptionen inklusive typisierter Editoren und Attributauswahl
- Gerätewartung für ein erneutes Interview oder eine erneute gerätespezifische Konfiguration
- Bestätigungspflichtige Expertenaktionen für normales, erzwungenes oder anschließend blockiertes Entfernen eines Geräts
- Binding- und Reporting-Verwaltung anhand der von Zigbee2MQTT gelieferten Endpoint- und Cluster-Daten
- Variablenverwaltung für automatisch erkannte, nachgelieferte, deaktivierte oder vom Anwender gelöschte Variablen
- Erstellen von Variablen für reine Aktionen wie Voreinstellungen wählen, Effekte aufrufen oder Identifizieren starten
  
Beim Anlegen eines Geräts oder beim Wechsel von Gateway, Basistopic, Gerätetopic oder IEEE-Adresse prüft das Modul die letzte Verfügbarkeitsmeldung der zugehörigen Bridge. Ist die Zuordnung eindeutig, übernimmt das Gerät den Zustand. Ein unbekannter Zustand löst keine Offline-Meldung aus. Liegt noch keine passende Meldung vor, wartet das Gerät auf die nächste reguläre Nachricht. Gelöschte oder deaktivierte Statusvariablen bleiben bei dieser Synchronisierung unangetastet.

## 2. Voraussetzungen

- mindestens Symcon Version 9.1
- MQTT-Broker (interner MQTT-Server von Symcon oder externer z.B. Mosquitto)
- installiertes und lauffähiges [Zigbee2MQTT](https://www.zigbee2mqtt.io) mit installierter Symcon-Extension. Installation und Update müssen in der Bridge manuell bestätigt werden.
  
## 3. Software-Installation

- Dieses Modul ist Bestandteil der [Zigbee2MQTT-Library](../README.md#3-installation).  

## 4. Konfiguration

![Konfiguration Device](imgs/config.png)  

| **Nummer** | **Feld**                        | **Beschreibung**                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| ---------- | ------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **1**      | **MQTT Base Topic**             | Dieses wird vom [Konfigurator](../Configurator/README.md) bei Anlage der Instanz automatisch auf den korrekten Wert gesetzt und sollte auch so belassen werden.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| **2**      | **MQTT Topic**                  | Das Topic, welches die Instanz in Z2M nutzt. Beim Anlernen von Geräten an Z2M erhält jedes Gerät einen Namen (`friendly_name`). Standard ist hier die IEEE-Adresse. Dies kann im Nachgang aber geändert werden.<br>**Bei jeder Änderung des Namen ändert sich auch das Topic in MQTT.**<br>Entsprechend muss das neue Topic in Symcon übernommen werden. Dies kann per Hand, oder über den [Konfigurator](../Configurator/README.md) erfolgen (Prüfen Button), welcher geänderte Topics anhand der Geräte IEEE Adresse erkennt.                                                                                                                       |
| **3**      | **IEEE Adresse**                | Anhand dieser Adresse ist, unabhängig vom Topic, eine eindeutige Identifikation von Geräten in Z2M möglich. **Die IEEE Adresse sollte nicht geändert werden!** Ausnahme wäre der 1:1 Austausch von einem baugleichen Gerät, so muss die Instanz in Symcon nicht gelöscht und neu angelegt werden.                                                                                                                                                                                                                                                                                                                                                     |
| **4**     | **Geräteinformationen**         | Das Formular zeigt Modell und Link zur Zigbee2MQTT-Dokumentation auch dann an, wenn das Bild fehlt. Mit **Geräteinformationen aktualisieren** versucht das Modul erneut, ein fehlendes Bild zu laden. Es speichert geprüfte PNG- und WebP-Bilder je Modell unter `user/IPSZigbee2MQTT/icons` und lädt sie beim Öffnen des Formulars aus dem Cache. Das Bild kann vom tatsächlichen Gerät abweichen. |
| **5**      | **Geräteinformationen aktualisieren** | Über diesen Button können alle Informationen zu einem Gerät aus Z2M erneut abgerufen werden. Dies ist manchmal notwendig, wenn das Gerät bezüglich der betreffenden Daten (Exposes) aus Z2M ein Update erhalten hat, z. B. neue Effekte oder zusätzliche Datenpunkte. Beim Anlegen der Instanz wird dies automatisch durchgeführt. Nach der manuellen Aktualisierung zeigt die Konfiguration eine verständliche Erfolgs- oder Fehlermeldung. Ist in einer bestehenden Instanz noch keine IEEE-Adresse konfiguriert, wird eine erkannte Adresse ausschließlich in das Formularfeld eingetragen. Prüfen Sie die Adresse und speichern Sie sie anschließend regulär mit **Übernehmen**. |
| **6**      | **Erweiterte Geräteeinstellungen** | Enthält die regulären, aber seltener benötigten Bereiche für Visualisierung, Gerätewartung, Geräteoptionen, Binding und Reporting sowie Variablenverwaltung. Es werden nur Bereiche angezeigt, die für das Gerät fachlich verfügbar sind.                                                                                                                                                                                                                                                                                                                                                                                                             |
| **7**      | **Expertenwerkzeuge**           | Enthält besonders wirkungsvolle oder selten benötigte Funktionen wie erweiterte Geräteentfernung, Variablen-Wartung, Debug-Export, Änderung der IEEE-Adresse und fehlende Übersetzungen. Das Testcenter befindet sich als eigener Bereich auf der obersten Formularebene.                                                                                                                                                                                                                                                                                                                                                                              |
| **8**      | **Dokumentation**               | Direkter Zugriff auf die Dokumentation der Instanz.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| **9**      | **Gateway konfigurieren**       | Unter diesem Punkt kann der verbundene MQTT-Splitter (Client oder Server) aufgerufen werden.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| **10**     | **Gateway ändern**              | Dient zur Auswahl des von der Instanz genutzten MQTT-Splitters (Client oder Server). Wird beim Anlegen von Geräten über den [Konfigurator](../Configurator/README.md) automatisch gesetzt und kann auch über diesen korrigiert werden.                                                                                                                                                                                                                                                                                                                                                                                                                |
| **11**     | **InstanzID kopieren**          | Kopiert die Instanz-ID in die Zwischenablage.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| **12**     | **Instanzobjekt bearbeiten**    | Öffnet den gleichen Dialog wie im Objektbaum unter `Instanz bearbeiten`.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| **13**     | **Ereignisse**                  | Zeigt eine Übersicht, welche Ereignisse mit der Instanz verbunden sind. Über den Button Neu lassen sich neue Ereignisse zu der Instanz einrichten (Ausgelöst, zyklisch oder per Wochenplan). Die zugehörigen Ereignisse können direkt bearbeitet werden. ![Ereignisse](imgs/events.jpg)                                                                                                                                                                                                                                                                                                                                                                |
| **14**     | **Statusvariablen**             | Hier lassen sich alle der Instanz zugehörigen Variablen bearbeiten. ![Variablen](imgs/variablen.png)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| **15**     | **Debug**                       | Öffnet eine Debug-Ausgabe dieser Instanz. Protokolle der Debug-Ausgabe werden im Fehlerfall von den Entwicklern abgefragt. Hier ist u. a. sichtbar, welche MQTT-Payloads empfangen oder gesendet werden, ob Werte nicht zugeordnet werden können, Darstellungen fehlen oder Schaltaktionen nicht ausgeführt werden.<br>Sollte es Probleme mit einer Instanz geben, können diese nur adäquat bearbeitet werden, wenn der Meldung (unter Issues oder im Forum) ein Debug beigelegt wird. Dazu bitte im Debug-Fenster zuerst das Limit ausschalten und später über ![Download](imgs/download-debug.png) die heruntergeladene Debug-Datei der Meldung im Forum beifügen. |

Im Debug-Fenster markieren `HelperTrace`-Einträge mit `processPayload` den Beginn und das Ende der Verarbeitung einer MQTT-Meldung. Die Einträge `processPayload`, `SetValue` und `SetValueDirect` zeigen die empfangenen Werte und die einzelnen Schreibversuche, auch bei wiederholten Werten. Bei einem Schreibfehler nach **Schreiben fehlgeschlagen** und der Variablen-ID suchen.

### 4.1 Praxisablauf nach dem Anlegen

Nach dem Anlegen einer Geräteinstanz sind in der Regel nur wenige Schritte nötig. Die meisten Einstellungen werden automatisch aus den von Zigbee2MQTT gelieferten Geräteinformationen abgeleitet.

Die Konfiguration priorisiert die tägliche Bedienung: **Visualisierung** bleibt als eigener Bereich sichtbar. Seltener benötigte, aber regulär unterstützte Funktionen wie **Gerätewartung**, **Geräteoptionen**, **Variablen** sowie **Binding und Reporting** befinden sich gesammelt unter **Erweiterte Geräteeinstellungen**. Erweiterte Geräteentfernung, Variablen-Wartung, Debug-Export, IEEE-Adressänderung und fehlende Übersetzungen sind unter **Expertenwerkzeuge** zusammengefasst. Das Testcenter ist davon getrennt direkt auf der obersten Formularebene erreichbar.

1. **Geräteinformationen prüfen oder neu abrufen**
   Kontrollieren Sie, ob Gerätebild, Modell-Link, IEEE-Adresse und MQTT-Topic passen. Wenn Zigbee2MQTT neue oder geänderte Exposes liefert, können die Informationen über **Geräteinformationen aktualisieren** neu geladen werden. Eine erfolgreiche Aktualisierung wird im Formular bestätigt. Eine dabei erkannte, bislang nicht konfigurierte IEEE-Adresse wird nur als noch nicht gespeicherter Formularwert eingetragen. Prüfen Sie die Adresse und klicken Sie anschließend regulär auf **Übernehmen**, um sie zu speichern.

   Falls die MQTT-Zuordnung die Abfrage blockiert, nennt `LoadDeviceInfo` im Debug der Instanz den Grund. Bei Schaltbefehlen steht der Grund unter `MQTT-Versand`, bei verworfenen Status- und Verfügbarkeitsmeldungen unter `MQTT-Empfang`. Meldet die Bridge eine andere IEEE-Adresse, vergleichen Sie die Adresse und das MQTT-Topic der Instanz mit dem Gerät in Zigbee2MQTT.

2. **Variablen prüfen**
   Öffnen Sie unter **Erweiterte Geräteeinstellungen** den Bereich **Variablen** und prüfen Sie, welche Werte angelegt, deaktiviert, gelöscht oder noch nicht angelegt sind. Deaktivierte Variablen werden nicht automatisch neu erzeugt, können dort aber später wieder aktiviert werden.

3. **Visualisierung prüfen**
   Im Bereich **Visualisierung** zeigt das Modul, welche Kachel automatisch verwendet wird. Wenn mehrere Darstellungen fachlich passen, kann eine spezielle Kachel deaktiviert werden, damit die nächste passende Darstellung oder die Symcon-Standarddarstellung verwendet wird.

4. **Geräteoptionen nur bei Bedarf anpassen**
   Optionen wie `transition`, `debounce`, `retain`, `optimistic` oder `filtered_attributes` sollten nur geändert werden, wenn das gewünschte Verhalten bekannt ist. Änderungen werden direkt an Zigbee2MQTT gesendet.

5. **Binding und Reporting nur bewusst konfigurieren**
   Binding und Reporting greifen direkt in Zigbee-Funktionen ein. Sie sind hilfreich für direkte Geräteverknüpfungen oder angepasste Meldeintervalle, sollten aber erst genutzt werden, wenn klar ist, welche Endpoints, Cluster und Attribute das Gerät unterstützt.

6. **Funktion testen**
   Bedienbare Variablen können im Testcenter oder in der Tile-Visualisierung geprüft werden. Wenn Aktionen nicht funktionieren, hilft der Debug der Instanz, weil dort die gesendeten MQTT-Payloads und mögliche Zuordnungsprobleme sichtbar sind.

**Einzel- und Sammelaktualisierung.** Mit **Instanzen aktualisieren** an der Bridge ergänzen Sie neue Gerätevariablen. Der Sammelabruf behält die bisherigen Darstellungen bei. Für neue Auswahlwerte oder geänderte Grenzen nutzen Sie am einzelnen Gerät **Geräteinformationen aktualisieren**. Die Modulvorgabe kann sich dabei ändern. Eigene Darstellungen, Profile und Aktionen behalten Vorrang. Prüfen Sie deshalb auch die Grenzen einer eigenen Darstellung.

**Numerische Schreibgrenzen.** Nach beiden Aktualisierungswegen gelten beim Senden die zuletzt abgerufenen Grenzen und Schrittweiten des Geräts, auch wenn der Regler noch den alten Bereich zeigt. Das Modul prüft die Werte nach der Umrechnung in die Geräteeinheit. Schritte zählen ab dem angegebenen Minimum, sonst ab null. Ausdrücklich angebotene Preset-Werte bleiben zulässig. Ist ein Wert ungültig, verwirft das Modul den gesamten Auftrag. Bereits gemeldete Werte bleiben erhalten. Prüfen Sie nach einer Änderung der Grenzen auch Ihre Automationen.

Bei `Z2M_WriteValueInteger` und `Z2M_WriteValueFloat` bestätigt `true` nur den Aufruf der Aktion. Benötigt ein Skript eine Rückmeldung zur Prüfung, liefert `Z2M_SendSetCommand` bei einem ungültigen Wert `false` und `Z2M_RequestSet` den Status `invalid`.

**Typkonflikt oder entzogenes Schreibrecht.** Wenn ein bekanntes Feld einen anderen Symcon-Typ benötigt, bleibt sein letzter Wert stehen. Das Meldungsfenster nennt Ident und ID. Prüfen Sie vor einer manuellen Umstellung Skripte, Ereignisse und Archiv. Bei kompatiblem Typ laufen neue Meldungen wieder ein. Entfällt nur das Schreibrecht, aktualisiert sich der Wert weiter. Das Modul setzt die bisherige Standardaktion aus. Bei Rückkehr des passenden Typs und Schreibrechts kann die zuvor ausgesetzte Aktion wieder aktiv werden. Eigene Skripte und freie MQTT-Befehle sind getrennt zu prüfen. Bei umbenannten Feldern bleiben Verweise auf der bisherigen ID.

**Zugangscodes am Türschloss.** Rufen Sie **Geräteinformationen aktualisieren** auf und öffnen Sie das Formular erneut. Bei einem eindeutig erkannten Schloss mit passenden Eingaben für Benutzerplatz und Textcode erscheint **Zugangscodes**. Prüfen Sie die angezeigte IEEE-Adresse und wählen Sie PIN oder RFID. Geben Sie den Platz und den Code gemeinsam ein. **Code speichern oder ersetzen** kann einen vorhandenen Zugang überschreiben. Führende Nullen bleiben erhalten.

- **Löschen** entzieht dem Benutzer den Zugang. Wählen Sie **Benutzer löschen…**, geben Sie denselben Platz zur Bestätigung erneut ein und wählen Sie **Benutzer endgültig löschen**. Ein leeres Codefeld löst keine Löschung aus. Prüfen Sie die Wirkung am Schloss. Die Versandmeldung bestätigt nur die Übergabe an den MQTT-Client.
- Die bisherigen Einzelvariablen behalten ihre IDs. Die Modulaktionen für einzelne PIN- und RFID-Felder entfallen. Prüfen Sie eigene Aktionen und Skripte. Für eine vollständige Eingabe können Sie am zugehörigen Gerät etwa `Z2M_SendSetCommand($id, ['pin_code' => ['user' => $platz, 'pin_code' => $pin]])` mit ganzzahligem Platz und PIN als Zeichenkette verwenden. Leere Codes und Teilaufträge werden abgewiesen.
- Das Modul maskiert die Aufträge im Debug. Der Broker und Zigbee2MQTT erhalten die Zugangsdaten zur Verarbeitung. Schützen Sie den MQTT-Zugang und geben Sie keine Protokolle mit Zugangsdaten weiter. Den Integrationscode richten Sie direkt in Zigbee2MQTT ein.

**Zeitlich begrenzte Zugänge.** Aktualisieren Sie die Geräteinformationen und öffnen Sie das Formular erneut. Bei passender Gerätedefinition finden Sie unter **Zeitlich begrenzte Zugänge** die unterstützten Befehle. Prüfen Sie vor dem Senden die angezeigte IEEE-Adresse.

- Wählen Sie einen PIN-Platz (1–20) oder Kartenplatz (501–520) im angezeigten Bereich. Geben Sie Beginn und Ende als Unix-Zeit in Sekunden ein. Bei der Anzahl der Nutzungen bedeutet 0 unbegrenzt. Falls das Gerät eine UTC-Abweichung anbietet, tragen Sie Stunden in Viertelstufen ein. Der Wert gilt für den gesamten Zeitraum.
- Geben Sie die PIN als Ziffernfolge oder die Kartennummer mit acht Hexadezimalstellen ein. **Code speichern oder ersetzen** sendet die Angaben zusammen. Bestehende Plätze können überschrieben werden. Das Modul maskiert Zugangsdaten im Versandprotokoll. Prüfen Sie die Wirkung am Gerät und schützen Sie auch die Protokolle von Broker und Zigbee2MQTT.
- Zum Löschen wiederholen Sie den PIN-Platz. **Alle zeitlich begrenzten PINs löschen** verlangt die Eingabe `ALL`. Diese Löschbefehle lassen sich nur über die bestätigte Formularaktion senden. Nach einem Gerätewechsel öffnen Sie das Formular neu.
- Die bisherigen Teilvariablen behalten ihre IDs. Die einzelnen Modulaktionen für PIN, Karte, zeitgesteuertes Entriegeln und mehrteilige Tastenfeldbefehle sind gesperrt. Prüfen Sie eigene Aktionen. Für das zeitgesteuerte Entriegeln müssen `pin_code` als Text und `timeout` als ganze Sekunden zusammen unter `unlock_door_with_timeout` stehen.

**PIN oder Fingerabdruck am Schloss verwalten.** Wenn das Gerät `credential_enroll` oder `credential_delete` anbietet, senden Sie mit `Z2M_SendSetCommand` oder `Z2M_RequestSet` genau einen vollständigen Auftrag an die zugehörige Geräteinstanz. Prüfen Sie vor dem Löschen Mitglied, Rolle und Zugangskennung. Die Modulaktionen der einzelnen Teilfelder sind gesperrt. Bestehende Variablen-IDs und eigene Aktionen bleiben erhalten.

- Zum Anlernen benötigt `credential_enroll` die Art `type` (`pin` oder `fingerprint`) und die ganzzahlige Mitgliedsnummer `member_id` (1–999). Die PIN oder den Fingerabdruck geben Sie direkt am Schloss ein.
- Zum Löschen benötigt `credential_delete` zusätzlich die ganzzahlige Zugangskennung `credential_id` (1–998). Die Kennung darf beim Anlernen nicht mitgesendet werden.
- Die optionale Rolle `administrator` akzeptiert bei entsprechender Gerätedefinition `true` oder `false`. Beachten Sie die vom Gerät angebotenen Auswahlwerte und Grenzen. Fehlende Angaben ergänzt das Modul nie aus früheren Meldungen.

Werten Sie `credential_status` für den Fortschritt aus. Die Versandbestätigung allein belegt keinen erfolgreichen Abschluss. Bei numerischen Rückmeldungen zeigen `credential_id_valid` und `credential_code_valid`, ob die Zugangskennung und der Ergebniscode gültig sind. Beide Statusvariablen sind schreibgeschützt. Bei `null` bleibt der letzte Zahlenwert erhalten und die zugehörige Gültigkeit wird falsch. Fehlt das Feld, bleiben beide unverändert. Das Modul verarbeitet die gemeldeten Werte und ihre Gültigkeit vor `credential_status`. Verwenden Sie für wiederholte Statusmeldungen **Aktualisiert**.

**Tastenfeld und Skripte.** Übergeben Sie unter `arm_mode` den vollständigen Auftrag an `Z2M_SendSetCommand`. Eine Antwort auf eine Eingabe enthält `mode` und die zugehörige `transaction`. Eine Statusanzeige verwendet `mode` und gegebenenfalls die vom Gerät angebotenen Zeit- und Tonfelder. Verwenden Sie für wiederholte Eingaben das Ereignis **Aktualisiert**. Bei Tastenfeldern mit passender Antwortdefinition verarbeitet das Modul eine gemeinsam gemeldete Transaktionsnummer vor der Aktion. Übernehmen Sie ausschließlich die Nummer aus der aktuellen Meldung.

**Parameterlose Befehle.** Eine ausdrücklich leere Feldliste bei einem reinen Schreibbefehl verhindert den Geräteabruf nicht. Für einen solchen Befehl ohne besondere Bestätigung senden Skripte ein leeres JSON-Objekt, etwa `Z2M_SendSetCommand($id, [$eigenschaft => new stdClass()])`. Eine leere Liste oder `null` löst ihn nicht aus.

**Helligkeit.** Lichtfunktionen verwenden weiterhin Prozent. Eine eigenständige numerische Einstellung `brightness` mit eigener Skala verwendet die Stufen des Geräts, etwa 0 bis 8. Aktualisieren Sie bei bestehenden Geräten die Geräteinformationen einzeln und prüfen Sie eigene Regler, Schwellwerte und Archivvergleiche. Bereits archivierte Werte bleiben unverändert.

**Zusammengehörige Einstellungen.** Bietet ein MINI-ZBRBS beide Eigenschaften an, kann ein einzelner Zeitbefehl bei unbekanntem Status die Zusatzlaufzeit deaktivieren. Für einen festen Zustand senden Sie beide Werte zusammen, z. B. `Z2M_SendSetCommand($id, ['manual_calibration_compensation' => 'ON', 'manual_calibration_compensation_time' => 2.5])`. Prüfen Sie anschließend die Rückmeldung des Geräts.

### 4.2 Visualisierung und Kacheln

Das Modul prüft anhand der Zigbee2MQTT-Exposes automatisch, ob eine eigene HTML-SDK-Kachel sinnvoll ist. Wenn eine passende Kachel verfügbar ist, wird diese automatisch als Visualisierung der Instanz verwendet. In der Konfiguration erscheint dann der Bereich **Visualisierung** mit der aktuell aktiven Kachel und den passenden Abschaltoptionen.

Es werden nur Optionen angezeigt, die für das jeweilige Gerät fachlich passen. Ein einfacher Temperatursensor zeigt also keine Schalter-Kachel-Option, ein Schaltaktor ohne Messwerte keine Messwert-Kachel-Option.

| Kachel | Typische Exposes | Darstellung |
| ------ | ---------------- | ----------- |
| Heizungs-Kachel | `occupied_heating_setpoint` oder `current_heating_setpoint`, `local_temperature`, optional Ventil- und Betriebswerte | Ist- und Solltemperatur als Hauptansicht mit Plus-/Minus-Tasten und Presets, Detailseiten für weitere Heizungswerte und Einstellungen |
| Schalter-/Leistungsmessungs-Kachel | `state`, optional `state_1` bis `state_4`, `power`, `energy`, `voltage`, `current`, `ac_frequency`, `power_factor`, `power_apparent`, `power_reactive`, `produced_energy`, `consumption` | Schalten auf der Hauptseite, mehrere Schaltausgänge in einer Kachel, Messwertseite mit optionalem Archiv-Graphen bei archivierten Variablen |
| Fenstergriff-Kachel | `position`, `alarm`, optional `action`, `action_left`, `action_right`, `button_left`, `button_right` | Griffzustand Geschlossen/Offen/Gekippt, Alarmstatus und Tasten |
| Sicherheits-Kachel | z.B. `contact`, `window_open`, `opening_state`, `alarm_state`, `tamper`, `smoke`, `gas`, `water_leak`, `battery_low` | Status-/Alarmdarstellung mit Priorität auf Kontakt- bzw. Öffnungszustand, Detailseite für Alarm-, Batterie- und Sirenenwerte |
| Aktions-Kachel | Taster-, Fernbedienungs-, Button- oder Szenen-Exposes | Letzte Aktion und verfügbare Aktionswerte |
| Sensor-Kachel | z.B. `temperature`, `humidity`, `soil_moisture`, `illuminance`, `occupancy`, `motion`, `presence`, `target_distance` | Messwertdarstellung für reine Sensoren und Radar-/Präsenzmelder, inklusive Detail-/Einstellseite wenn passende Einstellwerte vorhanden sind |

Bei Leuchtmitteln erhalten nur die tatsächlichen Schaltzustände aus den `light`-Exposes die Rolle **Ein/Aus**. Das gilt auch für mehrere Endpoints. Zusätzliche Bool-Einstellungen wie **Nicht stören**, verzögertes Einschalten und Impulssteuerung erhalten **Keine dieser Verwendungen** und bleiben als eigene Schalter bedienbar. Benutzerdefinierte Darstellungen werden nicht überschrieben.

> [!CAUTION]
> **Erkennen wird als neue Variable angelegt.** Die aktuelle Erkennen-Variable ist eine String-Enum mit dem Wert `identify`. Skripte, Links und Automationen müssen bei Bedarf auf die neue Variablen-ID umgestellt werden, beispielsweise `RequestAction($neueErkennenVariableID, 'identify')`. Ein boolesches `true` ist für die neue Aktion nicht zulässig.

Die neue Variable zeigt den zuletzt über ihre Aktion gesendeten Befehl, keinen dauerhaften Gerätezustand. Die alte Bool-Variable behält ihre ID, Werte, Referenzen, Sichtbarkeit, Namen, Icons, Beschreibung, Position, Profile, Darstellungen und benutzerdefinierte Aktion. Sie erhält einen internen Legacy-Ident; nur ihre veraltete Modul-Standardaktion wird deaktiviert. Eigene Aktionen bleiben zugewiesen und sollten auf ihre weitere Funktion geprüft werden. Es gibt keine automatische Weiterleitung alter Modulaufrufe. Die Migration selbst führt keinen Identify-Befehl aus.

Bei bereits mit älteren Testing-Versionen migrierten Instanzen lassen sich frühere Sichtbarkeit und entfernte Benutzeraktionen nicht automatisch rekonstruieren. Diese Einstellungen müssen gegebenenfalls anhand eines Backups manuell geprüft werden.

Einmalige Befehle wie **Erkennen** werden als separate Schaltfläche dargestellt. Der eigentliche Ein/Aus-Status bleibt dadurch für die native Schaltbedienung der Kachel verfügbar. Benutzerdefinierte Variablendarstellungen bleiben erhalten.

#### Beispiel Schaltaktor mit Leistungsmessung
![Schaltaktor mit Leistungsmessung](imgs/Schaltaktoren-Kachel.png)

Bei kombinierten Aktor-/Sensorgeräten bleibt die automatische Auswahl zunächst bei der Aktor- bzw. Standarddarstellung. Sobald passende Sensorwerte vorhanden sind, kann in der Instanzkonfiguration bewusst **Sensor-Kachel verwenden** aktiviert werden.

Die drei Solltemperatur-Presets der Heizungs-Kachel sind pro Instanz im Bereich **Visualisierung** konfigurierbar. Standardwerte sind `18,0 °C`, `20,0 °C` und `22,0 °C`.
![Heizungs-Kachel mit Einstellung](imgs/Heizungs-Kachel.png)

Die eigenen Kacheln geben keine festen Schriftarten oder Grundfarben vor. Dadurch übernehmen sie Hell-/Dunkelmodus, Schrift und Basisfarben der Symcon Tile-Visualisierung. Eigene Farben werden nur für fachliche Zustände verwendet, z. B. Alarm, OK, aktiv, inaktiv oder den Farbverlauf eines Messwerts.

Wenn mehrere Kacheln fachlich passen, gilt folgende Priorität:

1. Heizungs-Kachel
2. Schalter-/Leistungsmessungs-Kachel
3. Fenstergriff-Kachel
4. Sicherheits-Kachel
5. Aktions-Kachel
6. Sensor-Kachel
7. Standard-Visualisierung von Symcon

Die höher priorisierte Kachel kann in der Instanz-Konfiguration deaktiviert werden, wenn stattdessen die nächste passende Kachel oder die Standard-Visualisierung verwendet werden soll.

![Kachel-Auswahl](imgs/Instanz_Visualisierung.png)

Für Gerätetypen, die Symcon bereits nativ gut darstellen kann, erstellt das Modul bewusst keine eigene HTML-Kachel. Rollladen/Jalousien mit `type: "cover"` und `position` werden über die Symcon-Shutter-Darstellung abgebildet. Einfache Türschlösser, Lüfter oder Sirenen bleiben bei den passenden Standarddarstellungen wie Schalter, Slider oder Aufzählung, solange die Exposes keine eigenständige zusammengefasste Kachel nötig machen.

Empfohlene moderne Variablendarstellungen werden als Modul-Standarddarstellung über die `RegisterVariable*`-Methoden gesetzt. Beim erneuten Übernehmen der Instanz registriert das Modul auch vorhandene Variablen mit der aktuellen Modul-Standarddefinition. In Symcon haben benutzerdefinierte Darstellungen und benutzerdefinierte Profile eine höhere Priorität als die vom Modul gesetzte Standarddarstellung. Das Modul überschreibt oder entfernt deshalb keine Benutzeranpassungen nachträglich.

Neue und erneut registrierte Variablen verwenden moderne Symcon-Variablendarstellungen. Das Modul setzt keine Symcon-Standardprofile und erzeugt keine dynamischen `Z2M.*`-Profile mehr. Slider, Aufzählungen, Datum/Uhrzeit, Dauer, Farbe, Messwerte und Wertebereiche werden über die Modul-Standarddarstellung registriert. Alte, vom Modul gesetzte Legacy-Profile werden nicht gelöscht, aber bei der erneuten Registrierung durch passende Darstellungen ersetzt, sofern keine Benutzeranpassung Vorrang hat.

### 4.3 Temperatur-Visualisierung

Für Temperatur-Exposes setzt das Modul automatisch eine moderne Variablendarstellung. Wenn Zigbee2MQTT `value_min` und `value_max` liefert, werden diese Werte für den Darstellungsbereich genutzt.

Falls ein Temperatur-Expose keinen Wertebereich mitliefert, verwendet das Modul den Fallback-Bereich aus der Instanz-Konfiguration. Standard ist:

| Einstellung | Standard |
| ----------- | -------- |
| Minimum | `-40,0 °C` |
| Maximum | `80,0 °C` |

Der Bereich ist nur für die Darstellung relevant. Er ändert keine Gerätewerte und keine von Zigbee2MQTT gelieferten Exposes.

### 4.4 Farbtemperatur in der Beleuchtungs-Kachel

Für Leuchtmittel mit `color_temp` legt das Modul zusätzlich die Variable `color_temp_kelvin` an. Diese Variable wird von der Symcon-Standardkachel **Beleuchtung** verwendet, damit die Bedienung in Kelvin statt in Mired erfolgt. Farbtemperatur-Presets bleiben als eigene native Aufzählungsvariable verfügbar.

Zigbee2MQTT liefert den Bereich für `color_temp` normalerweise in Mired. Das Modul rechnet diesen Bereich automatisch in Kelvin um:

| Zigbee2MQTT Expose | Symcon-Variable | Darstellung |
| ------------------ | --------------- | ----------- |
| `color_temp` | `color_temp` | Mired-Wert für Zigbee2MQTT |
| `color_temp` | `color_temp_kelvin` | Kelvin-Bedienung für die Beleuchtungs-Kachel |

Wenn Zigbee2MQTT `value_min` und `value_max` für `color_temp` liefert, wird daraus der Kelvin-Bereich berechnet. Mired und Kelvin laufen dabei entgegengesetzt: ein kleiner Mired-Wert bedeutet eine hohe Kelvin-Zahl, ein großer Mired-Wert eine niedrige Kelvin-Zahl. Beispiel: Aus `value_min: 200` und `value_max: 454` wird ungefähr `2202 K` bis `5000 K`.

Falls kein Wertebereich vorhanden ist, verwendet das Modul den Standardbereich `1000 K` bis `12000 K`. Zusätzlich wird ein Farbverlauf von Warmweiß bis Kaltweiß gesetzt, der zum jeweiligen Kelvin-Bereich passt.

Einige Zigbee2MQTT-Device-Definitionen melden für `color_temp` jedoch einen zu großen oder nicht zum konkreten Leuchtmittel passenden Bereich. Das ist kein Fehler der Symcon-Visualisierung und kein Fehler dieses Moduls: Das Modul kann zunächst nur die Werte verwenden, die Zigbee2MQTT über das Expose liefert. Wenn die Zigbee2MQTT-Definition z. B. `153..555 mired` meldet, ergibt das rechnerisch ungefähr `1801 K` bis `6535 K`, auch wenn das reale Leuchtmittel nur etwa `2202 K` bis `5000 K` unterstützt.

Für solche Fälle kann der Kelvin-Bereich in der Instanz-Konfiguration unter **Farbtemperatur-Visualisierung** überschrieben werden:

| Einstellung | Bedeutung |
| ----------- | --------- |
| `Minimum = 0` und `Maximum = 0` | Bereich automatisch aus dem Zigbee2MQTT-Expose berechnen |
| `Minimum > 0` und `Maximum > 0` | diesen Kelvin-Bereich für die Symcon-Darstellung verwenden |

Der Override korrigiert die Symcon-Darstellung der `color_temp_kelvin`-Variable, begrenzt Kelvin-Aktionen auf diesen Bereich und passt die abgeleitete Weiß-Farbe entsprechend an. Er ändert keine Zigbee2MQTT-Device-Definition und keine technischen Fähigkeiten des Leuchtmittels.

RGB-, HS- und XY-Farb-Exposes werden als Integer-Variable ohne Modulprofil angelegt und nutzen die native Symcon-Farbdarstellung für Hex/sRGB-Farbwerte. Dadurch kann die Symcon-Standardkachel für RGB-Leuchtmittel die Farbe über den üblichen ColorHex-Wert verwenden, ohne dass ein Legacy-Profil wie `~Color` benötigt wird.

RGB-, RGBW-, RGBWW- und Tunable-White-Leuchten verwenden die responsive Symcon-Standardkachel. Dadurch bleiben die native Farbauswahl und die von Symcon bereitgestellten Detailansichten erhalten.

Bei reinen Tunable-White-Leuchtmitteln ohne RGB/HS/XY-Farb-Expose legt das Modul zusätzlich eine abgeleitete Variable `color` ohne Modulprofil an. Diese Variable nutzt ebenfalls die native Symcon-Farbdarstellung für Hex/sRGB-Farbwerte und zeigt den aktuellen Weißton an, bleibt aber eine reine Darstellung und ersetzt keine echte RGB-Steuerung.

### 4.5 Gerätewartung

Unter **Erweiterte Geräteeinstellungen** steht für konfigurierte Geräte der Bereich **Gerätewartung** zur Verfügung. Die beiden Aktionen greifen direkt auf die offiziellen Zigbee2MQTT-Requests [`device/interview`](https://www.zigbee2mqtt.io/guide/usage/mqtt_topics_and_messages.html#zigbee2mqtt-bridge-request-device-interview) und [`device/configure`](https://www.zigbee2mqtt.io/guide/usage/mqtt_topics_and_messages.html#zigbee2mqtt-bridge-request-device-configure) zu.

| Aktion | Verwendung |
| --- | --- |
| **Gerät erneut interviewen** | Liest Endpoints, Cluster und Basisattribute erneut vom Gerät ein. Dies ist besonders nach Firmwareupdates oder bei unvollständigen Endpoint- und Geräteinformationen sinnvoll. |
| **Gerät neu konfigurieren** | Führt die in der Zigbee2MQTT-Gerätedefinition hinterlegte Konfiguration erneut aus. Dies kann fehlende Bindings oder Reporting-Einstellungen wiederherstellen. Nicht jedes Gerät besitzt eine solche Configure-Definition. |

Unter **Erweiterte Geräteeinstellungen → Routing-Tabelle** liest **Routing-Tabelle aktualisieren** ab Zigbee2MQTT 2.7.0 die Tabelle des ausgewählten Zigbee-Routers. Der Bereich erscheint, sobald die passende Bridge den Router samt Netzwerkadresse kennt. Die Tabelle zeigt alle Zieladressen, nächsten Hops und Routenstatus dieses Routers.

**Weg zum Koordinator** zeigt den zuletzt beobachteten Pfad des Geräts mit Zeitstempel. Die Anzeige benötigt Zigbee2MQTT 2.x und einen Koordinator, der Route Records meldet. Die Symcon-Extension erfasst diese Meldungen im laufenden Betrieb für Z-Stack ab **6.10** und für Ember ab **6.11**. Bis eine Meldung für das Gerät vorliegt, steht dort **Noch kein Pfad beobachtet**. Bei unbekannten Zwischenstationen zeigt Symcon die Zigbee-Kurzadresse an.

#### Was bedeutet „Gerät neu konfigurieren“?

Zigbee2MQTT-Gerätedefinitionen können eine gerätespezifische `configure`-Funktion enthalten. Diese wird normalerweise nach dem Anlernen eines Geräts ausgeführt und richtet das Gerät so ein, wie es der jeweilige Zigbee2MQTT-Gerätetreiber erwartet. Über **Gerät neu konfigurieren** wird genau diese Funktion erneut ausgeführt.

Abhängig von der Gerätedefinition kann Zigbee2MQTT dabei:

- benötigte Cluster an den Coordinator binden,
- automatische Reporting-Intervalle und Änderungsschwellen einrichten,
- gerätespezifische Attribute lesen oder schreiben,
- herstellerspezifische Grundeinstellungen erneut setzen.

Die Aktion führt **keinen Factory-Reset** durch, lernt das Gerät nicht neu an und ändert weder Friendly Name noch allgemeine Geräteoptionen. Sie kann jedoch zuvor manuell angepasste Bindings oder Reporting-Einstellungen wieder auf die von der Zigbee2MQTT-Gerätedefinition vorgesehenen Werte setzen. Deshalb sollte sie vor allem verwendet werden, wenn Werte nicht mehr gemeldet werden, Bindings fehlen oder ein Gerät nach einem Firmwareupdate nicht mehr vollständig arbeitet.

Enthält die Zigbee2MQTT-Gerätedefinition keine `configure`-Funktion, kann das Gerät nicht neu konfiguriert werden. Zigbee2MQTT meldet dies entsprechend zurück.

Beide Aktionen müssen vor dem Start bestätigt werden und können bis zu zwei Minuten dauern. Batteriegeräte müssen unmittelbar vorher aufgeweckt werden. Nach erfolgreichem Interview sollten **Geräteinformationen aktualisieren**, nach erfolgreicher Konfiguration bei Bedarf **Endpoint-Daten aktualisieren** ausgeführt werden. Fehler und Zeitüberschreitungen erscheinen als verständliche Meldung in der Geräte-Konfiguration.

Auch nach einem OTA-Update kann Zigbee2MQTT ein Interview starten. Warten Sie den Abschluss ab und wählen Sie danach **Geräteinformationen aktualisieren**. Die Extension 6.18 meldet den Interviewstatus. Bei laufendem oder fehlgeschlagenem Interview sowie widersprüchlichen Endpunktlisten bleibt die bisherige Definition erhalten. Wiederholen Sie den Abruf, sobald der Bestand der Bridge aktuell ist. Prüfen Sie vor der Variablenwartung, ob die Endpunkte noch zu Ihren Automationen passen.

Die Reporting-Anzeige zählt identische Einträge je Endpunkt einmal, wenn Cluster und Attribut bekannt sind. Ein fehlender Herstellercode und `null` sind dabei gleichwertig. Unterschiedliche Attribute, Herstellercodes, Meldeintervalle oder Änderungsschwellen bleiben getrennt. Bei älteren Daten ohne Attribut können mehrere gleich aussehende Zeilen erscheinen.

**Fehlende Attributnamen nach einem Update.** Prüfen Sie in der zuständigen Bridge, ob die Extension 6.18 für Zigbee2MQTT 2.x geladen ist. Wählen Sie anschließend beim betroffenen Gerät **Geräteinformationen aktualisieren**. Die Aktion liest die aktuelle Definition ein und kann Symcon-Variablen aktualisieren. Die reine Aktualisierung der Endpunktdaten aus dem Cache ersetzt vorhandene unvollständige Einträge nicht zuverlässig. Ein neues Geräteinterview oder eine Änderung des Reportings am Gerät ist dafür nicht erforderlich.

### 4.6 Erweiterte Geräteentfernung

Unter **Expertenwerkzeuge** steht für konfigurierte Geräte der Bereich **Erweiterte Geräteentfernung** zur Verfügung. Jede Aktion muss über einen eigenen Hinweisdialog bestätigt werden. Das Entfernen aus Zigbee2MQTT löscht weder die zugehörige Symcon-Instanz noch ihre Variablen.

![Erweiterte Geräteentfernung](imgs/geraeteentfernung.png)

| Aktion | Verhalten |
| --- | --- |
| **Gerät normal entfernen** | Zigbee2MQTT fordert das erreichbare Gerät auf, das Zigbee-Netzwerk zu verlassen. Das Gerät muss online sein; Batteriegeräte müssen eventuell aufgeweckt werden. |
| **Entfernen erzwingen** | Löscht das Gerät ausschließlich aus der Zigbee2MQTT-Datenbank. Das Gerät behält den Netzwerkschlüssel und kann bis zu einem Factory-Reset weiterhin mit dem Netzwerk kommunizieren. |
| **Gerät entfernen und blockieren** | Entfernt das Gerät regulär und fügt es anschließend der Zigbee2MQTT-Blocklist hinzu, damit es dem Netzwerk nicht erneut beitreten kann. |

Erzwungenes Entfernen sollte nur verwendet werden, wenn die reguläre Entfernung dauerhaft fehlschlägt. Vor einem erneuten Anlernen muss das Gerät anschließend auf Werkseinstellungen zurückgesetzt werden. Ein blockiertes Gerät muss zuerst aus der Blocklist der Bridge entfernt werden, bevor es erneut beitreten kann.

Die Aktionen verwenden den offiziellen Zigbee2MQTT-Request [`device/remove`](https://www.zigbee2mqtt.io/guide/usage/mqtt_topics_and_messages.html#zigbee2mqtt-bridge-request-device-remove) mit den optionalen Parametern `force` und `block`.

### 4.7 Geräteoptionen

Zigbee2MQTT liefert je nach Gerät allgemeine und gerätespezifische Optionen. In der Instanz-Konfiguration erscheint dafür unter **Erweiterte Geräteeinstellungen** der Bereich **Geräteoptionen**. Dort werden bekannte Optionen mit aktuellem Wert, Typ und Beschreibung angezeigt.

![Geräteoptionen](imgs/geraeteoptionen.png)

Beim Markieren einer Zeile übernimmt der Editor den aktuellen Wert und passt sich an den Optionstyp an. Bei `Wahr/Falsch` erscheint z. B. ein Schalter, bei Listen eine JSON-/Attributauswahl und bei Zahlen oder Texten ein Eingabefeld.

![Geräteoptionen Editor](imgs/geraeteoptionen-editor.png)

**Option übernehmen** sendet die Änderung über `bridge/request/device/options` an Zigbee2MQTT. Wenn eine passende Bridge-Instanz mit gleichem MQTT-Basistopic und demselben verbundenen MQTT-Splitter vorhanden ist, wird diese für die Anfrage genutzt und die Zigbee2MQTT-Antwort geprüft.

Soweit der Typ bekannt ist, zeigt das Formular passende Editoren:

| Optionstyp | Darstellung |
| ---------- | ----------- |
| Boolean/Binary | Schalter |
| Enum/Select | Auswahlliste mit bekannten Werten |
| Numeric | Zahlen-/Textfeld mit Typkonvertierung |
| Text | Textfeld |
| Array | JSON-Array oder, bei Attributoptionen, eine auswählbare Attributliste |
| Object | JSON-Objekt |

Das Modul kennt die häufigsten allgemeinen Zigbee2MQTT-Geräteoptionen wie `debounce`, `debounce_ignore`, `disable_automatic_update_check`, `disabled`, `filtered_attributes`, `filtered_cache`, `filtered_optimistic`, `homeassistant`, `icon`, `optimistic`, `qos`, `retain`, `retention`, `throttle` und `transition`. Zusätzlich werden gerätespezifische Optionen aus `definition.options` angezeigt, wenn Zigbee2MQTT sie für das Gerät liefert.

Bei `retention` zeigt das Formular die zuletzt von Zigbee2MQTT gemeldete MQTT-Version an. Die Ablaufzeit in Sekunden betrifft Gerätenachrichten von Zigbee2MQTT und setzt dort `mqtt.version: 5` voraus. Symcon-Befehle haben eine eigene Ablaufzeit in der Bridge.

Häufige Optionen in Kurzform:

| Option | Bedeutung |
| --- | --- |
| `transition` | Übergangszeit in Sekunden, z. B. für Ein-/Ausschalten, Helligkeit oder Farbwechsel bei Leuchtmitteln. |
| `debounce` | Entprellt schnelle Meldungen. Mehrere Werte innerhalb der angegebenen Zeit werden zusammengefasst bzw. verzögert verarbeitet. |
| `optimistic` | Zigbee2MQTT veröffentlicht erwartete Zustände direkt nach einem Set-Befehl, auch bevor das Gerät den Zustand bestätigt hat. |
| `retain` | MQTT-Nachrichten dieses Geräts werden vom Broker behalten. Neue MQTT-Clients erhalten dadurch den letzten bekannten Wert sofort. |
| `filtered_attributes` | Filtert ausgewählte Attribute aus veröffentlichten Payloads heraus. Das kann nützlich sein, wenn bestimmte Werte nicht verarbeitet werden sollen. |
| `disabled` | Deaktiviert das Gerät in Zigbee2MQTT, z. B. damit es von Scans oder Verfügbarkeitsprüfungen ausgenommen wird. |
| `qos` | MQTT-Quality-of-Service für Nachrichten dieses Geräts. Standard ist meistens ausreichend. |

Für Listen und Objekte muss JSON-Schreibweise verwendet werden, z. B. `["battery"]` für `filtered_attributes` oder `{"key":"value"}` für Objektwerte. Bei Attributoptionen schlägt das Formular bekannte Payload-Attribute aus Exposes, Variablenkatalog und vorhandenen Variablen vor.

Optionen, die Zigbee2MQTT erst nach einem Neustart übernimmt, lösen in der Bridge eine entsprechende Meldung aus.

### 4.8 Binding und Reporting

Binding und Reporting sind Zigbee-Funktionen, mit denen Geräte direkter und effizienter miteinander arbeiten können. Beim Binding sendet ein Gerät bestimmte Cluster direkt an ein Zielgerät oder eine Zielgruppe, ohne dass jede Aktion erst über eine Automatisierung abgebildet werden muss. Reporting legt fest, welche Attribute ein Gerät selbstständig meldet und in welchen Intervallen oder ab welcher Änderung neue Werte übertragen werden. Beides ist besonders bei Tastern, Leuchtmitteln, Sensoren und batteriebetriebenen Geräten hilfreich, sollte aber bewusst konfiguriert werden, da nicht jedes Gerät jeden Cluster oder jedes Attribut unterstützt.

![Binding und Reporting](imgs/binding-reporting.png)

Wenn Zigbee2MQTT Endpoint-Daten liefert, zeigt die Instanz-Konfiguration unter **Erweiterte Geräteeinstellungen** den Bereich **Binding und Reporting**. Dort sind Endpoints, Eingangs-/Ausgangscluster sowie vorhandene Bindings und konfigurierte Reportings sichtbar. Bekannte Bindings werden zusätzlich als eigene Übersicht mit Quell-Endpoint, Cluster, Zieltyp, Ziel und Ziel-Endpoint aufgelistet. Konfigurierte Reportings werden separat mit Endpoint, Cluster, Attribut, Intervallen und Reportable Change angezeigt.

Die Auswahl eines bestehenden Bindings füllt **Binden** und **Lösen** mit Quelle, Ziel, Ziel-Endpoint und Cluster. Bei einer Gruppen-ID übernimmt Symcon den Namen aus den Bridge-Daten oder einer passenden Gruppeninstanz. Ist der Gruppenname unbekannt, bleibt das Ziel leer. Die Auswahl eines bestehenden Reportings füllt den Assistenten mit Endpoint, Cluster, Attribut, Intervallen und Änderungsschwelle. Für Änderungen öffnen Sie den jeweiligen Dialog und bestätigen die Aktion dort.

Vorhandene Bindings und Reportings werden aus dem von Zigbee2MQTT veröffentlichten `bridge/devices` Cache gelesen. Zigbee2MQTT stellt dafür keinen separaten "Binding lesen"-Request bereit. Wenn ein Binding gerade erst angelegt oder in Zigbee2MQTT geändert wurde, kann die Anzeige zunächst leer bleiben. Mit **Endpoint-Daten aktualisieren** liest die Device-Konfiguration den aktuellen Bridge-Cache erneut ein und baut die Übersichten neu auf. Der Button ruft keine Geräteinformationen über die Symcon-Extension ab und ist deshalb unabhängig vom `getDeviceInfo` Request.

Meldet die Extension ein erfolgreiches Interview, behält **Endpoint-Daten aktualisieren** die bestätigten Details bei, solange der Bridge-Cache unverändert ist oder aus einer gespeicherten MQTT-Meldung stammt. Das gilt auch nach einem Neustart der Geräteinstanz. Eine geänderte Live-Liste kann neue Details liefern. Bei veraltetem Bestand nach Abschluss des Interviews **Geräteinformationen aktualisieren** wählen.

Über den Binding-Bereich können Geräte oder Gruppen direkt gebunden oder wieder gelöst werden. Der Quell-Endpoint wird aus den bekannten Endpoints des Geräts als Auswahl angeboten. Als Ziel können lokale Zigbee2MQTT-Geräte- und Gruppeninstanzen desselben MQTT-Splitters und MQTT-Basistopics sowie von der zugehörigen Bridge gemeldete Geräte und Gruppen ausgewählt werden. Die Cluster-Auswahl wird aus den bekannten Clustern des Quell-Endpoints aufgebaut und beim Wechsel von Endpoint oder Zielgerät aktualisiert. Bleibt der Quell-Endpoint leer, wird das Gerät ohne Endpoint-Suffix verwendet.

Ein typisches Beispiel ist ein Zigbee-Taster, der eine Lampe oder eine Gruppe direkt schalten soll:

1. Beim Taster **Binding → Binden** öffnen. Quell-Endpoint und Zielgerät oder Gruppe auswählen. Bei einem Zielgerät kann zusätzlich der Ziel-Endpoint angegeben werden. **Weiter** wählen.
2. Einen Cluster auswählen, etwa `genOnOff` für Ein/Aus oder `genLevelCtrl` für Helligkeit. Ohne ausgewählten Cluster übernimmt Zigbee2MQTT die Auswahl.
3. Die Zusammenfassung prüfen. Erst **OK** sendet den Binding-Befehl. Das Ergebnis erscheint im Binding-Bereich.

**Lösen** öffnet einen eigenen Dialog für Quelle, Ziel und Cluster. **Bindings löschen** ist eine eigene Aktion.

Nach einem erfolgreichen Binding kann der Taster das Zielgerät auch dann direkt ansprechen, wenn keine Symcon-Automation dafür angelegt wurde. Ob ein Gerät Binding unterstützt und welche Cluster sinnvoll sind, hängt vom Gerät ab.

Über den Reporting-Bereich kann Attribute Reporting gelesen oder konfiguriert werden. Endpoint, Cluster und Attribut werden als Auswahl angeboten und aus den bekannten Endpoint-Daten, bereits konfigurierten Reportings und typischen Zigbee-Clustern abgeleitet. Batteriebetriebene Geräte müssen dafür unter Umständen direkt vor dem Ausführen geweckt werden. Nicht jedes Gerät und nicht jedes Attribut unterstützt Reporting.

1. **Reporting konfigurieren** öffnet den Assistenten. Wählen Sie Endpoint, Cluster und Attribut. **Reporting lesen** fragt bei Bedarf die aktuelle Konfiguration vom Gerät ab.
2. Wählen Sie **Weiter** und tragen Sie die Intervalle und die Änderungsschwelle ein. **Erweiterte Optionen verwenden** blendet bei Bedarf das Feld für ein JSON-Objekt ein. Erst **OK** sendet die Konfiguration an Zigbee2MQTT. Das Ergebnis erscheint im Reporting-Bereich.

Für die Bedienung sind vor allem diese Felder wichtig:

| Feld | Bedeutung |
| --- | --- |
| `Endpoint` | Der Geräte-Endpunkt, für den das Reporting geändert werden soll. Bei einfachen Geräten ist meistens nur ein Endpoint vorhanden. |
| `Cluster` | Der Zigbee-Funktionsbereich, z. B. `genOnOff`, `msTemperatureMeasurement` oder `haElectricalMeasurement`. |
| `Attribut` | Der konkrete Wert innerhalb des Clusters, der automatisch gemeldet werden soll. |
| `Minimum-Intervall` | Frühester Abstand zwischen zwei automatischen Meldungen. Ein zu kleiner Wert kann das Zigbee-Netz und Batteriegeräte belasten. |
| `Maximum-Intervall` | Spätester Abstand, nach dem das Gerät den Wert erneut melden soll, auch wenn er sich nicht geändert hat. |
| `Reportable Change` | Änderungsschwelle, ab der ein neuer Wert gemeldet wird. Das Feld kann leer bleiben, wenn das Attribut keine Schwelle unterstützt. |
| `Options-JSON` | Optionales Expertenfeld für zusätzliche Zigbee2MQTT-Optionen. Im Normalfall bleibt es leer. |

Wenn ein Gerät nicht antwortet oder ein Attribut nicht unterstützt, muss die Einstellung am Gerät selbst geprüft werden. Bei Batteriegeräten hilft es oft, das Gerät direkt vor dem Lesen oder Bestätigen aufzuwecken.

Die Endpoint-Liste wird aus den von Zigbee2MQTT gelieferten Geräteinformationen aufgebaut. Sie zeigt Endpoint, Name, Eingangscluster, Ausgangscluster sowie die Anzahl bekannter Bindings und konfigurierter Reportings.

### 4.9 Variablenverwaltung

**Einkanalige Impulssteuerung**

Bei Varianten mit einkanaligem `inching_control_set` benötigt Zigbee2MQTT immer die Aktivierung und die Impulsdauer zusammen. Gib ganze Sekunden innerhalb der gemeldeten Grenzen und Schrittweite ein. Du kannst mit jeder der beiden Einstellungen beginnen. Fehlt der andere Wert, merkt das Modul die erste Eingabe vor. Die Anzeige bleibt bis zum Versand unverändert. Eine Gerätemeldung zum selben Feld ersetzt die vorgemerkte Eingabe und löst selbst keinen Befehl aus.

Sobald du den zweiten Wert eingibst, sendet das Modul beide Werte gemeinsam. Bei späteren Änderungen verwendet es den zuletzt gemeldeten oder erfolgreich gesendeten Partnerwert.

**Geänderte Statusmeldungen ab Converter 26.143.0**

- Beim **Moes AM43-0.45/40-ES-EB** zeigt die schreibgeschützte Variable `moving` die Fahrtrichtung (`UP`, `DOWN`) oder den Stillstand (`STOP`) an. Die Position bleibt separat verfügbar.
- Beim **Tuya TS0601_thermostat_4** bleibt `system_mode` auf `heat`. Verwende für Automationen zum tatsächlichen Heizbetrieb `running_state` mit `heat` (heizt) und `idle` (heizt momentan nicht).

**Einschaltverzögerung beim SONOFF MINI-ZBDIM**

Verwende `delayed_power_on_time` in Automationen nur, wenn die schreibgeschützte Variable `delayed_power_on_time_valid` den Wert `true` hat. Sie entsteht mit der ersten Meldung der Verzögerung, auch bei `null`. Der Status sagt aus, ob der Zeitwert gültig ist. Ob die Einschaltverzögerung aktiviert ist, zeigt er nicht an.

| Meldung | Zeitwert in Sekunden | Gültigkeit |
| --- | --- | --- |
| Gültige Zahl | Zuerst aktualisiert, auch bei gleichem Wert | Danach `true` |
| `null` oder ungültiger Wert | Letzter Wert und Zeitstempel bleiben erhalten | `false` |
| Feld fehlt | Unverändert | Unverändert |

Der MINI-ZBDIM erlaubt 0,5 bis 3599,5 Sekunden in Schritten von 0,5 Sekunden. Meldet ein älterer Converter `0`, liegt der Wert außerhalb dieses Bereichs. Erlaubt die Gerätedefinition ausdrücklich `0`, bleibt der Wert gültig und einstellbar. Die bisherige Zeitvariable behält ihre ID.

**Timer-Solltemperatur**

Sobald das Gerät mit dem numerischen Expose `timer_mode_target_temp` erstmals einen Timer-Sollwert oder `null` meldet, legt das Modul die schreibgeschützte Ja/Nein-Variable `timer_mode_target_temp_valid` an. Sie zeigt an, ob ein gültiger Sollwert vorliegt. Ob der Timer gerade läuft, lässt sich daraus allein nicht ableiten.

| Meldung | `timer_mode_target_temp` (°C) | `timer_mode_target_temp_valid` |
| --- | --- | --- |
| Gültige Temperatur | Der Sollwert wird zuerst aktualisiert, auch bei gleichem Wert. | Danach `true` |
| `null` | Wert und Zeitstempel bleiben erhalten. | `false` |
| Feld fehlt | Unverändert | Unverändert |

„Aktualisiert“ zeigt, wann Symcon den Sollwert zuletzt gespeichert hat. Der Zeitstempel sagt nicht, ob dieser Wert noch gilt. Verwende für Automationen **Bei Änderung** an der Gültigkeitsvariable, um zwischen gültig und ungültig zu unterscheiden. **Bei Aktualisierung** an derselben Variable erfasst auch wiederholte Meldungen. Lies den Sollwert nur bei `true`. Auch ein Wert außerhalb des gemeldeten Bereichs oder ein fehlgeschlagener Schreibversuch setzt den Status auf `false`.

Die bisherige Temperaturvariable behält ihre ID und Bedienung. Ältere Converter, die das Feld beim Löschen weglassen, liefern kein eindeutiges Löschsignal.

**Dynamische Listen in Automationen**

Unter **Erweiterte Geräteeinstellungen → Variablen** kannst du für jede lesbare MQTT-Liste mit eindeutig beschriebenen Elementen `<Pfad>_report_status` und `<Pfad>_count` einzeln anlegen. Die Auswahl verwendet bereits vorliegende Meldungen und löst keine Geräteabfrage aus. Die Tabelle zeigt Beispiele. Neue Property-Namen erfordern kein Modulupdate.

Das Modul liest `type: list` und `item_type` aus dem Expose. Eine Liste kann Zahlen, Binärwerte, Auswahlwerte, Text, zusammengesetzte Objekte und weitere Listen enthalten. Das Modul prüft die angegebenen Längen, Wertebereiche, Schrittweiten, Binärwerte und Auswahlmöglichkeiten. Beispielsweise enthält `temperature_history__0` die erste Temperatur und `records__0__samples__1` den zweiten Messwert des ersten Eintrags. Die Anzahl bezieht sich auf die äußere Liste. Die Positionen beginnen bei null. Werte dürfen sich wiederholen. Ein Feld namens `id` ändert die Reihenfolge nicht.

Neue Positionsvariablen übernehmen Datentyp und Einheit aus dem Expose. Sie sind auch dann schreibgeschützt, wenn das Gerät vollständige Listen annimmt. Vorhandene Variablen behalten IDs, Typen, eigene Aktionen und Aktualisierungsreihenfolge. Eine bisher als Text gespeicherte Zahl bleibt Text. Fehlende Werte behalten ihren letzten Stand. Ein typgerechter Wert kann eine Position auch außerhalb der angegebenen Grenzen aktualisieren. Prüfe deshalb vor der Auswertung den Meldungsstatus.

**Vollständige Liste empfangen**

Die vorhandene Textvariable der Liste, etwa `schedule`, enthält nach einer vollständigen, gültigen MQTT-Meldung das gesamte JSON-Array. Eine kürzere Liste ersetzt die vorherige vollständig. Eine zulässige leere Liste ergibt `[]`. Reihenfolge, Wiederholungen und verschachtelte Objekte bleiben erhalten. Zum Lesen in PHP eignet sich `json_decode(GetValueString($listenID), true, 512, JSON_THROW_ON_ERROR)`. Prüfe vor dem ersten Lesen, ob die Variable bereits eine Liste enthält.

Fehlt die Liste, ist sie unvollständig, ungültig oder `null`, bleibt der bisherige Text erhalten. Das gilt auch für Nachrichten mit Retain-Flag. Fehlende Hauptvariablen werden beim Empfang nicht nachträglich angelegt. Eine bestehende Variable mit anderem Typ bleibt unverändert. Für native FP400-Zonen gilt weiterhin der separate Ablauf im Zoneneditor.

**Hinweis zum Update.** Auch identische gültige Meldungen aktualisieren jetzt die Hauptvariable. Prüfe vorhandene Ereignisse und die Archivierung dieser Variable. Ein Skript, das die Liste bei jeder Aktualisierung zurücksendet, kann eine Schleife auslösen. Der Empfang selbst sendet keinen Befehl.

**Vollständige Liste senden**

Verwende die Aktion der Hauptvariable der Liste. Gib dort ein JSON-Array als Text ein, zum Beispiel `[1.2,1.2,-1]` für eine Zahlenliste mit passendem Wertebereich. Für eine Liste namens `entries` mit den schreibbaren Feldern `mode` und `hour` kann ein Skript zwei Einträge so senden.

```php
$listenID = IPS_GetObjectIDByIdent('entries', $geraeteID);
RequestAction($listenID, json_encode([
    ['mode' => 'eco', 'hour' => 8],
    ['mode' => 'auto', 'hour' => 18]
], JSON_THROW_ON_ERROR));
```

Übergib die vollständige Liste in der gewünschten Reihenfolge. Das Modul sendet einen MQTT-Befehl mit einem Array unter der Listen-Property. Es ergänzt keine Werte aus alten Positionen. Verwende `[]` nur, wenn du eine leere Liste senden möchtest und die Mindestlänge das erlaubt.

Die Liste und übergeordnete Objekte müssen SET erlauben. Elemente und Felder erben die Rechte, sofern das Expose sie nicht einschränkt. Gib alle schreibbaren Felder an und lasse schreibgeschützte Felder weg. Verwende auch bei Binärwerten die im Expose definierten Werte. Ist ein Eintrag ungültig, fehlt ein Pflichtfeld oder enthält der Auftrag ein unbekanntes oder schreibgeschütztes Feld, sendet das Modul nichts. Einzelne Positionen bleiben schreibgeschützt.

Der Versand aktualisiert weder Positionen noch Anzahl oder Meldungsstatus. Warte dafür auf eine Gerätemeldung. Bei reinen Schreiblisten speichert die Hauptvariable die letzte erfolgreich versendete Eingabe. Das Gerät hat sie damit noch nicht bestätigt. Verwende für native FP400-Zonen weiterhin den Zonen-Editor.

**Beispiele für optionale Meldungsvariablen**

| Liste (Beispielgerät) | Meldungsstatus (String) | Anzahl (Integer) |
| --- | --- | --- |
| Tuya – Fehler | `faults_report_status` | `faults_count` |
| amina S – Alarme | `alarms_report_status` | `alarms_count` |
| Aqara FP400 – Radarziele | `targets_report_status` | `targets_count` |
| Inovelli VZM32-SN – Radarziele | `mmwave_targets_report_status` | `mmwave_targets_count` |
| Aqara ZNCWWSQ01LM – Fütterungsplan | `schedule_report_status` | `schedule_count` |
| Philips Hue – Farbverlauf | `gradient_report_status` | `gradient_count` |
| HALO+ – ausgewählte Wetterwarnungen | `weather_alerts_interest_report_status` | `weather_alerts_interest_count` |

**Für eine Automation wähle „Bei Aktualisierung“ am Meldungsstatus der gewünschten Liste.** Symcon schreibt zuerst die Positionswerte des Telegramms und anschließend die vollständigen Listen in ihre Hauptvariablen. Danach aktualisiert es für jede gemeldete Liste die Anzahl, falls sie sich geändert hat, und zuletzt den zugehörigen Status. Auch eine identische Meldung löst „Bei Aktualisierung“ aus. „Bei Änderung“ reagiert nur auf einen Statuswechsel.

**Beispiel mit zwei Listen.** Meldet ein Gerät `faults` und `alarms` gemeinsam, erhalten beide Listen ihren eigenen Status. Enthält das nächste Telegramm nur `faults`, bleiben `alarms_count` und `alarms_report_status` unverändert. Eine Automation am Alarmstatus wird dadurch nicht ausgelöst. Ist eine Liste ungültig, wird die andere weiterhin ausgewertet.

| Wert im Skript | Bedeutung |
| --- | --- |
| `reported` | Die Liste entspricht dem Expose. Die Anzahl gibt die gemeldeten Positionen an. |
| `incomplete` | Angaben fehlen. Bei einer auswertbaren Teilliste zählt die Anzahl nur die empfangenen Positionen. |
| `invalid` | Die Struktur oder ein Wert der Liste ist ungültig. |
| `unknown` | Es liegt keine verlässliche Meldung vor, etwa nach einem Neustart, Topicwechsel oder einer vom Broker gespeicherten Meldung. |

Beispiel für einen Tuya-Zähler. Werte `faults__1` nur aus, wenn `faults_report_status` den Wert `reported` hat und `faults_count` mindestens 2 beträgt. Bei `reported` und Anzahl 0 wurde eine leere Liste gemeldet. Die bisherigen Fehlerwerte bleiben gespeichert. Nach einer Umsortierung kann an derselben Position ein anderer Fehler stehen.

Ohne auswertbare Länge bleibt die letzte Anzahl erhalten. Auch der Anfangswert 0 allein ist keine Entwarnung. `reported` beschreibt die empfangene Liste, die bei Teilmeldungen nur einen Ausschnitt enthalten kann. Für die direkte Bestätigung nativer FP400-Zonen gilt weiterhin `native_zones_valid`.

**Nach dem Update** prüfe Automationen, die `conflicting` ausgewertet oder eine Änderung von `alarm_active` als Listenereignis genutzt haben. Beide Exposes sind unabhängig. Verwende für Änderungen des Alarmzustands direkt `alarm_active`. Der Listenstatus liefert kein `conflicting` mehr. Bis zur nächsten aktuellen Meldung kann er `unknown` anzeigen.

**Aqara FP400 – Radarziele.** Zigbee2MQTT veröffentlicht neue `targets` nur bei aktivierter [Geräteoption `tracking`](https://www.zigbee2mqtt.io/devices/FP400.html#options). Sie ist standardmäßig ausgeschaltet. Beim Anlegen der beiden Statusvariablen bleibt diese Einstellung unverändert. Bereits veröffentlichte Positionsdaten können nach dem Ausschalten im Cache verbleiben.

Bei `unknown` mit dem Anfangswert `0` liegt noch keine verlässliche Liste vor. Erst `targets_report_status = reported` zusammen mit `targets_count = 0` kennzeichnet eine als leer gemeldete Liste. Die bisherigen Positionsvariablen behalten dabei ihre letzten Werte. Werte zum Beispiel `targets__0__x` nur aus, wenn der Status `reported` lautet und die Anzahl mindestens 1 beträgt.

Das Modul verarbeitet überlappende Listenmeldungen je Gerät nacheinander. Bleibt die Verarbeitung länger als fünf Sekunden blockiert, verwirft das Modul die wartenden Listendaten und setzt den Status auf `unknown`. Unabhängige Messwerte derselben Meldung werden weiter verarbeitet. Wechselt das Gerät oder das MQTT-Topic, verliert die bisherige Meldung ihre Gültigkeit. Ein später gestartetes Skript kann bereits die Werte der nächsten Meldung lesen.

Scheitert das Schreiben einer Listenposition oder der vollständigen Liste, setzt das Modul den Meldungsstatus auf `unknown` und wartet auf eine neue Meldung. Die letzte Anzahl bleibt erhalten. Bei einem blockierten oder fehlgeschlagenen Schreibzugriff auf die optionalen Statusvariablen versucht das Modul die Aktualisierung nach zwei Sekunden lokal erneut. Positionswerte und Hauptvariable werden dabei nicht erneut geschrieben. Lässt sich der Timer nicht starten, prüft das Modul den Status beim nächsten Abgleich der Geräteeinstellungen. Solange Symcon den Status nicht schreiben kann, kann der vorherige Wert sichtbar bleiben.

**Aqara FP400 – Status der nativen Sensorzonen**

Unter **Erweiterte Geräteeinstellungen → Variablen** kannst du bei einem FP400 mit nativen Zonen bis zu zehn schreibgeschützte Variablen einzeln anlegen. Starte mit `native_zones_valid` und wähle danach die für deine Automation benötigten Angaben. Die Auswahl löst keine Sensorabfrage aus.

| Ident | Typ | Bedeutung |
| --- | --- | --- |
| `native_zones_valid` | Boolean | Der zuletzt direkt bestätigte Zonenstand ist weiterhin gültig. |
| `native_zones_count` | Integer | Anzahl der bestätigten Sensorzonen von 0 bis 8, einschließlich deaktivierter Zonen. |
| `native_zone_1_present` bis `native_zone_8_present` | Boolean | Die Zone mit dieser `zone_id` existiert. Eine deaktivierte oder unbelegte Zone zählt ebenfalls als vorhanden. |

**Werte Anzahl und einzelne Zonen nur aus, wenn `native_zones_valid` wahr ist.** Vor der ersten Bestätigung sind die Anfangswerte unbekannt. Nach einem Neustart, Gerätewechsel, Schreibversuch, fehlgeschlagenen Direktabruf oder einer widersprüchlichen MQTT-Meldung kann die Gültigkeit entfallen. Die letzten bestätigten Detailwerte bleiben erhalten. Nur eine direkt bestätigte leere Liste bedeutet bei gültigem Status, dass keine Zone vorhanden ist.

Für eine Automation zur Sensorzone 2 wählst du **Bei Aktualisierung** an `native_zones_valid`. Prüfe zuerst, ob der Wert wahr ist, und lies dann `native_zone_2_present`. Der [Direktabruf](#fp400-gerätezonen-direkt-lesen) über die Symcon Extension aktualisiert zuerst die geänderten Zonenstatus, dann die gegebenenfalls geänderte Anzahl und zuletzt die Gültigkeit. Auch bei unverändertem Ergebnis wird die Gültigkeit erneut aktualisiert. Gewöhnliche MQTT-Meldungen bestätigen den Stand nicht.

**Bei Änderung** an einer einzelnen Zone eignet sich für den Wechsel zwischen vorhanden und entfallen. Wenn du mehrere Werte zusammen auswertest, warte auf die abschließende Aktualisierung von `native_zones_valid`. Während Symcon die einzelnen Werte nacheinander schreibt, kann die Gültigkeit noch vom vorherigen Stand auf `true` stehen. Dadurch entsteht bei einer regulären Bestätigung kein zusätzlicher Wechsel auf `false`.

Kann das Modul nach einem Geräte- oder Topicwechsel den Kontext vorübergehend nicht prüfen, versucht es sofort, die Gültigkeit auf `false` zu setzen. Bei einer blockierten Prüfung oder einem fehlgeschlagenen Schreibzugriff auf eine Statusvariable prüft es nach zwei Sekunden lokal erneut. Es sendet dafür keine MQTT-Abfrage. Während eines laufenden Direktabrufs wartet es auf dessen Ergebnis oder Zeitüberschreitung. Solange Symcon die Gültigkeitsvariable nicht schreiben kann, kann ihr bisheriger Wert sichtbar bleiben.

Für Maske und Aktivierung suche in `Z2M_GetFP400ZoneState($id)['zones']` nach der passenden `zone_id`. Die bisherigen Variablen wie `native_zones__1__enabled` folgen weiterhin der Reihenfolge im MQTT-Payload. Die zweite Listenposition kann daher eine andere Zone als Sensorzone 2 enthalten.

**Variablenkatalog**

Die Instanz merkt sich alle aus Exposes, Payloads und Systemmeldungen bekannten Variablen in einem lokalen Variablenkatalog. In der Konfiguration erscheint dazu unter **Erweiterte Geräteeinstellungen** der Bereich **Variablen**. Dort kann pro Variable gesteuert werden, ob das Modul sie automatisch anlegen darf.

![Variablenverwaltung](imgs/variablenverwaltung.png)

Über **Variablen aktualisieren** wird die Liste bewusst neu aus den aktuellen Exposes und dem zuletzt empfangenen Geräte-Payload aufgebaut. Dadurch verschwinden historische Einträge, die das Gerät nicht mehr liefert. Die zugehörigen Symcon-Variablen werden dabei nicht gelöscht und können anschließend kontrolliert in derselben Instanz unter **Expertenwerkzeuge → Variablen-Wartung** geprüft werden. Ausdrücklich deaktivierte oder gelöschte Einträge bleiben erhalten, solange sie weiterhin fachlich zum aktuellen Gerät gehören.

Einzelne Variablen können über die Aktion in der jeweiligen Zeile angelegt, aktiviert oder deaktiviert werden. Die Liste wird dabei nur aktualisiert und das Formular springt nicht mehr an den Anfang der Konfiguration.

Die wichtigsten Zustände in der Liste sind:

| Status | Bedeutung | Aktion |
| --- | --- | --- |
| `Angelegt` | Die Variable existiert im Objektbaum und darf vom Modul verwaltet werden. | `Deaktivieren` |
| `Nicht angelegt` | Die Variable ist aus Exposes, Payloads oder Systemmeldungen bekannt, existiert aber noch nicht im Objektbaum. | `Anlegen` |
| `Deaktiviert, existiert` | Die Variable existiert noch im Objektbaum, ist aber für die automatische Neuanlage gesperrt. | `Aktivieren` |
| `Gelöscht` | Die Variable ist erlaubt, fehlt aber im Objektbaum. | `Anlegen` |

Deaktivierte Variablen werden nicht automatisch gelöscht. Bestehende Variablen bleiben erhalten, werden aber nach einer manuellen Löschung nicht wieder neu erzeugt, solange sie deaktiviert sind.

Typische Fälle in der Praxis:

| Fall | Verhalten |
| --- | --- |
| Eine nicht benötigte Variable wird im Objektbaum gelöscht | Die Variable wird als `Gelöscht` erkannt. Sie wird erst wieder angelegt, wenn im Bereich **Variablen** die Aktion `Anlegen` ausgeführt wird. |
| Eine Variable wird über `Deaktivieren` gesperrt | Das Modul legt diese Variable nicht automatisch neu an. Existiert sie noch im Objektbaum, bleibt sie erhalten. |
| Ein Wert erscheint später erstmals im Payload | Die Variable wird im Katalog als bekannt aufgenommen. Wenn sie erlaubt ist, kann sie automatisch angelegt oder über `Anlegen` nachträglich erstellt werden. |
| Update- und Systemwerte wie `update__*` oder `last_seen` fehlen in den Exposes | Das ist normal. Diese Werte kommen oft erst später über Payloads oder Systemmeldungen. Bei einem laut Zigbee2MQTT OTA-fähigen Gerät bleiben stabile OTA-Metadaten wie installierte und neueste Version oder Update-Status beim manuellen Aktualisieren der Variablenliste erhalten. Temporäre Werte wie `update__progress` und `update__remaining` bleiben nur sichtbar, solange sie im zuletzt empfangenen Geräte-Payload tatsächlich enthalten sind. Historische OTA-Werte werden nicht dauerhaft für Geräte ohne gemeldete OTA-Fähigkeit geführt. |

Composite-Exposes werden dabei auf die tatsächlich anlegbaren Untervariablen reduziert. Ein nicht selbst nutzbarer Composite-Elternknoten wird nicht als eigene Variable angeboten, während Unterwerte wie `options__motor_speed` sauber im Variablenkatalog erscheinen.

Unter **Expertenwerkzeuge → Variablen-Wartung**, direkt unterhalb der **Erweiterten Geräteentfernung**, kann die Geräteinstanz ausschließlich ihre eigenen direkten Variablen auf veraltete Expose- oder Payload-Zuordnungen prüfen. Klare Löschkandidaten werden getrennt von unsicheren Review-Kandidaten und Suchlauf-Hinweisen dargestellt. Archivierte oder von anderen Symcon-Objekten referenzierte Variablen sind geschützt. Eine klare Kandidatenvariable kann erst nach einer erneuten Schutz- und Besitzprüfung sowie einer ausdrücklichen Bestätigung gelöscht werden.

Die Review-Liste blendet Variablen mit dem Prüfgrund **Im MQTT-Status enthalten** aus dem letzten Suchlauf standardmäßig aus. Mit **Im MQTT-Status enthaltene Variablen anzeigen** blenden Sie diese wieder ein. Der Status zeigt die Anzahl der sichtbaren und aller Review-Einträge. Sämtliche Schutz- und Löschprüfungen bleiben unverändert.

Wenn nach einem Neustart noch keine MQTT-Statusmeldung vorliegt, bleiben mögliche Löschkandidaten geschützt. Sie erscheinen mit dem Hinweis **Fehlender MQTT-Status** unter den Review-Kandidaten. Warten Sie auf eine Statusmeldung der Instanz und starten Sie die Suche erneut. Eine einzelne Meldung kann nur einen Teil der Werte enthalten.

#### Unvollständige Meldungen und Empfangshistorie

Das Modul entfernt erkannte Zugangsdaten wie `arm_code`, `pin_code` und `rfid_code` aus eingehenden Zustandsmeldungen, bevor es sie puffert oder für die Variablenpflege verwendet. Das gilt auch für verschachtelte Werte und erneut zugestellte Meldungen (Retain). Bei `code`, `pin` und `action_code` entscheidet der Kontext, etwa ein Türschloss oder eine Alarmanlage. Ausgehende Befehle bleiben unverändert.

Beim Anwenden der Konfiguration bereinigt das Modul auch die beiden bisherigen Zustandspuffer. Bereits gespeicherte Protokolle, Archivwerte und Meldungen auf dem Broker bleiben erhalten. Prüfen Sie den Support-Export vor der Weitergabe, da er weiterhin Geräte- und Instanzdaten enthält.

Auch wenn nach einem Neustart bereits die Verbindungsqualität eingetroffen ist, können andere Eigenschaften erst viel später folgen. Die Wartung speichert dafür je Instanz und Eigenschaft den ersten und letzten bestätigten MQTT-Empfang, die Herkunft und den letzten Expose-Nachweis. Die Historie enthält keine Messwerte. Zeitstempel werden höchstens einmal in 24 Stunden je Eigenschaft und Nachweisart fortgeschrieben. Ein unveränderter Wert gilt ebenfalls als Empfang. Wiederholte Retain-Meldungen und lokale Schreibvorgänge setzen die Empfangszeit nicht neu.

In den Prüflisten stehen **Letzter MQTT-Empfang**, **Letztes Expose**, **Quelle** und das Alter des jüngsten dieser beiden Nachweise in Tagen. Ein Strich bedeutet, dass der Zeitpunkt unbekannt ist. **Zuletzt geschrieben** bezieht sich auf Symcon. Bei der Übernahme vorhandener Variablen werden gespeicherte Definitionen, Katalog und Status berücksichtigt, ohne aus alten Wertzuweisungen einen MQTT-Zeitpunkt abzuleiten.

- Während der ersten 30 Tage nach Übernahme oder Wechsel der Zuordnung bleiben unklare Variablen geschützt. Ein lokaler Schreibvorgang schützt zusätzlich für 30 Tage.
- Die Wartung unterscheidet einen Empfang innerhalb der letzten 30 Tage von einem Empfang vor 31 bis 90 Tagen. Beide Gruppen bleiben geschützt.
- Auch nach mehr als 90 Tagen oder bei unbekanntem Empfang bleibt eine fehlende Eigenschaft ein Review-Kandidat. Bei Meldern und saisonalen Geräten können lange Pausen normal sein.

**Eine ersetzte Variable prüfen**

1. Starten Sie **Verwaiste Variablen suchen** und prüfen Sie die Zeile mit dem Hinweis **Nachfolger erforderlich**. Vergewissern Sie sich anhand der Gerätedefinition, dass eine andere Variable tatsächlich dieselbe Funktion übernommen hat. Prüfen Sie auch Skripte und externe Automationen, die dynamisch auf die alte ID zugreifen.
2. Wählen Sie unter **Nachfolger zuordnen** die bisherige Variable und ihren Nachfolger. Beide müssen direkte Kinder derselben Instanz sein. Für den Nachfolger muss ein aktuelles Expose vorliegen.
3. **Zuordnung bestätigen und erneut suchen** prüft genau dieses Paar. Die Zuordnung gilt nur für diesen Suchlauf. Eine spätere normale Suche verwirft die Zuordnung.
4. Erst **Löschen** und die gesonderte Bestätigung erlauben das Entfernen. Unmittelbar davor prüft das Modul die Zuordnung, Meldungen, Definitionen, Archivierung und erkannten Verweise erneut. Bei einem Konflikt bleibt die Variable erhalten.

Bei **nativen FP400-Zonen** bezeichnet die Zahl in `native_zones__4__enabled` die fünfte Position der MQTT-Liste. Welche Zone dort steht, ergibt sich aus `native_zones__4__zone_id`. Nach einer Umsortierung kann diese Position zu einer anderen Zone gehören.

Die Wartung verwendet die bereits vorliegenden Daten und löst keine Sensorabfrage aus. Stimmen die direkt bestätigte Liste und die MQTT-Meldung überein, erscheinen aktuelle Felder nicht als Kandidaten. Für native Zonen gibt es unter **Review-Kandidaten** drei mögliche Prüfgründe.

- **Entfallene Listenposition** bedeutet, dass die direkt bestätigte Liste kürzer ist. Bei einer leeren Liste betrifft das alle bisherigen Positionen.
- **Fehlendes Feld an dieser Listenposition** bedeutet, dass die Position noch belegt ist, aber eine frühere Eigenschaft fehlt oder als `null` gemeldet wurde.
- **Unbestätigte Listenposition** bedeutet, dass die Bestätigung fehlt oder die MQTT-Meldung keine verlässliche Zuordnung zur bestätigten Liste erlaubt.

Die Wartung schützt die Positionen **aller erkannten dynamischen Listen**. Ist dieselbe Listen-Property mehrfach definiert, bleiben ihre bisherigen Positionen geschützt. Nur für diese Property entfällt die Statusauswertung. Eine vorhandene Statusvariable zeigt dann `unknown`, die letzte Anzahl bleibt erhalten. Entscheidend sind lesbare Elemente, passende Datentypen und die Felder der Liste. Für Werte und Listenlängen gelten die Grenzen des Exposes.

Meldet ein Zähler beispielsweise nur noch einen Fehler, bleibt `faults__1` mit seinem letzten Wert erhalten. **Position zuletzt nicht gemeldet** bezieht sich auf die letzte Listenmeldung. Der Fehler kann nach einer Umsortierung an einer anderen Position stehen. Fehlt bei einem weiterhin gemeldeten Ziel nur die Zone, erscheint allein das betroffene Feld unter **Fehlendes Feld an dieser Listenposition**.

Bei unvollständigen oder ungültigen Meldungen zeigt die Wartung den jeweiligen Prüfgrund an. Ohne verlässliche Meldung bleibt die Zuordnung unbestätigt. Das gilt auch nach einem Neustart oder bei einer vom Broker gespeicherten Meldung. `alarm_active` gibt Auskunft über den Alarmzustand, auch wenn alte Alarmdetails weiterhin angezeigt werden.

Die geschützten Variablen lassen sich in der Wartung auch über ältere Suchergebnisse nicht löschen. Ihre IDs, letzten Werte und benutzerdefinierten Einstellungen bleiben erhalten. Starte nach einer neuen Meldung oder einem Direktabruf den Suchlauf erneut, um die Einstufung zu aktualisieren.

Im Bereich **Darstellungswechsel** protokolliert die Instanz zusätzlich, bei welchen vorhandenen Variablen ein altes `Z2M.*`-Profil durch eine moderne Symcon-Darstellung ersetzt wurde. Die Liste zeigt Variable, Ident, bisheriges Profil, neue Darstellung, Zeitpunkt und ob bereits eine benutzerdefinierte Darstellung oder ein benutzerdefiniertes Profil vorhanden war. Benutzerdefinierte Einstellungen werden dabei nicht verändert.

Unter **Suchlauf-Hinweise** erscheinen keine Löschkandidaten, sondern diagnostische Meldungen zu einem unvollständigen oder übersprungenen Suchlauf. Das ist beispielsweise der Fall, wenn für die Instanz weder aktuelle Exposes noch Daten aus dem letzten Payload vorhanden sind, Debugdaten nicht gelesen oder decodiert werden konnten oder während der Prüfung ein Fehler auftrat. Eine leere Liste bedeutet, dass der Suchlauf für diese Instanz ohne besondere Hinweise abgeschlossen wurde.

Die zentrale Variablen-Wartung der Bridge zeigt ergänzend eine kompakte Übersicht aller betroffenen Instanzen und kann die jeweils zuständige Geräte- oder Gruppeninstanz direkt öffnen.

### 4.10 Troubleshooting

Bei Problemen mit einer Geräteinstanz hilft zuerst der Debug der Instanz. Dort ist sichtbar, welche Payloads von Zigbee2MQTT empfangen werden, welche Variablen erkannt werden und welche Befehle an Zigbee2MQTT gesendet werden.

| Problem | Mögliche Ursache | Vorgehen |
| --- | --- | --- |
| Keine Endpoint-Daten vorhanden | Zigbee2MQTT hat für das Gerät noch keine Endpoint-Informationen geliefert oder `bridge/devices` wurde noch nicht aktualisiert. | **Endpoint-Daten aktualisieren** ausführen und prüfen, ob Zigbee2MQTT das Gerät vollständig interviewt hat. Falls grundsätzliche Gerätedaten fehlen, zusätzlich **Geräteinformationen aktualisieren** ausführen und die Symcon-Erweiterung prüfen. |
| Geräteinformationen können nicht abgerufen werden | Zigbee2MQTT oder die Symcon-Extension antwortet nicht rechtzeitig auf den `getDeviceInfo` Request. Das kann kurz nach einem Z2M-Neustart, bei hoher Last oder bei einer nicht aktuellen Extension passieren. | Einige Sekunden warten und erneut versuchen. Wenn es dauerhaft auftritt, prüfen, ob Zigbee2MQTT online ist und die Symcon-Extension aktuell installiert wurde. Die Instanz zeigt dafür eine lesbare Meldung im Formular. |
| Vorhandenes Binding wird nicht angezeigt | Die Binding-Übersicht wird aus `bridge/devices` gelesen. Nach einem neuen Binding kann der Cache erst verzögert aktualisiert werden. | **Endpoint-Daten aktualisieren** ausführen. Bleibt die Liste leer, in Zigbee2MQTT prüfen, ob das Binding dort unter dem Gerät angezeigt wird und ob `bridge/devices` aktuelle Endpoint-Daten enthält. |
| Binding oder Reporting zeigt keine Cluster oder Attribute | Für den gewählten Endpoint sind keine passenden Cluster bekannt oder das Gerät unterstützt die Funktion nicht. | Endpoint wechseln, Geräteinformationen neu abrufen und in Zigbee2MQTT prüfen, welche Cluster das Gerät tatsächlich anbietet. Bei Batteriegeräten das Gerät vorher aufwecken. |
| Gerät offline oder antwortet nicht | Das Gerät ist nicht erreichbar, schläft, hat keine Route oder ist in Zigbee2MQTT als offline markiert. | Gerät aufwecken, Stromversorgung/Batterie prüfen und in Zigbee2MQTT kontrollieren, ob es online ist. Danach die Aktion erneut ausführen. |
| Geräteinterview schlägt fehl | Das Gerät antwortet während des Interviews nicht oder ein Batteriegerät schläft wieder ein. | Gerät aufwecken und **Gerät erneut interviewen** wiederholen. Nach Erfolg anschließend **Geräteinformationen aktualisieren** ausführen. |
| Gerät kann nicht neu konfiguriert werden | Das Gerät ist nicht erreichbar oder seine Zigbee2MQTT-Definition enthält keine Configure-Funktion. | Gerät aufwecken und erneut versuchen. Meldet Zigbee2MQTT weiterhin, dass das Gerät nicht konfiguriert werden kann, unterstützt die Gerätedefinition diese Aktion nicht. |
| Gerät kann nicht normal entfernt werden | Das Gerät ist offline, schläft oder antwortet nicht auf die Aufforderung, das Netzwerk zu verlassen. | Gerät aufwecken und **Gerät normal entfernen** erneut ausführen. Nur wenn dies dauerhaft fehlschlägt, unter **Expertenwerkzeuge** das Entfernen erzwingen. |
| Kachel erscheint nicht oder es wird die Standarddarstellung verwendet | Die benötigten Exposes fehlen, eine höher priorisierte Kachel ist aktiv oder die Spezialkachel wurde in der Instanz deaktiviert. | Bereich **Visualisierung** prüfen, Geräteinformationen neu abrufen und kontrollieren, ob die für die gewünschte Kachel nötigen Exposes vorhanden sind. |
| Farbtemperaturbereich passt nicht | Zigbee2MQTT meldet für `color_temp` einen zu großen oder falschen Mired-Bereich. | Im Bereich **Farbtemperatur-Visualisierung** eigene Kelvin-Minimum- und Maximumwerte setzen. Mit `0`/`0` wird wieder der Zigbee2MQTT-Expose-Bereich verwendet. |
| Variable wird nach dem Löschen nicht wieder angelegt | Die Variable ist im Variablenkatalog als gelöscht oder deaktiviert vermerkt. | Im Bereich **Variablen** die betroffene Variable über `Anlegen` wieder erstellen oder über `Aktivieren` für die automatische Anlage freigeben. |
| Bedienaktion sendet den falschen Wert | Die Variablenaktion, Darstellung oder Expose-Zuordnung passt nicht zum Gerät, z. B. bei enum-basierten `state`-Variablen. | Im Debug prüfen, welcher Payload gesendet wird. Bei Rollladen und ähnlichen Geräten müssen Originalwerte wie `OPEN`, `CLOSE` oder `STOP` gesendet werden. |

> [!NOTE]
> Im klassischen WebFront können neue Variablen zunächst Rohwerte und Eingabefelder zeigen. Nach dem Neuladen der Browserseite werden die nativen Darstellungen korrekt übernommen. Das Verhalten wurde unter Symcon 9.1 unabhängig vom Modul reproduziert und für 9.0 gemeldet; die Kachel-Visualisierung ist nicht betroffen.

## 5. Statusvariablen

Die Statusvariablen werden je nach Funktion und Fähigkeiten der Geräte dynamisch erstellt.  

Auch wenn ein Gerät denselben Wert erneut meldet, aktualisiert das Modul die zugehörige Statusvariable. „Bei Aktualisierung“ reagiert auf jede solche Meldung. „Bei Änderung“ reagiert auf einen Wertwechsel. So kannst Du den letzten Empfang und die letzte Wertänderung getrennt auswerten.

## 6. PHP-Funktionsreferenz

### Nach einem Geräte- oder Converter-Update

Wählen Sie am Gerät **Geräteinformationen aktualisieren** und prüfen Sie die verwendeten Variablen und Skripte. Maßgeblich sind die von Zigbee2MQTT gemeldeten Eigenschaften (Exposes) mit ihren Endpunkten, Zugriffsrechten, Werten und Grenzen. Das Modul korrigiert diese Angaben weder nach Modell noch nach Firmwareversion. Die gerätespezifische Ausnahme ist der [Zoneneditor für den Aqara FP400](../FP400ZoneEditor/README.md).

- **Schreibrechte.** Eine Zustandsmeldung erteilt kein Schreibrecht. Für eine bestehende Variable ohne bisherige Modulaktion nutzen Sie die Einzelaktualisierung. Entfällt nur das Schreibrecht, aktualisieren neue Meldungen den Wert weiter. Entfällt die Eigenschaft ganz, bleibt der letzte Wert gespeichert. In beiden Fällen deaktiviert das Modul die betroffene Standardaktion. IDs, Verweise und eigene Aktionen bleiben erhalten. Befehle werden bei einer Umbenennung nicht umgeleitet.
- **Schaltwerte.** Prüfen Sie `value_on` und `value_off` im Expose. Tauscht der Converter die beiden Werte, erhält das Modul bei bekannter bisheriger Zuordnung die Bedeutung von `true` und `false` an derselben Variablen-ID. Skripte mit wörtlichen MQTT-Werten senden weiterhin genau diese Werte. Verwenden Sie `TOGGLE` nur, wenn der Kanal es anbietet.
- **Schlösser und Kindersicherungen.** Prüfen Sie zuerst alle Skripte und Ereignisse. Wählen Sie bei ungeklärter **Zuordnung der Kindersicherung** im Instanzformular die bisherige Bedeutung von `true` (`LOCK` oder `UNLOCK`). Geben Sie alte **Schlossaktionen** erst nach Prüfung frei. Ein zuvor wirkungsloses `false` kann die Tür entriegeln. Die Bestätigung selbst sendet keinen Befehl. Ohne eindeutigen Schlossendpunkt bleibt die Bedienung gesperrt.
- **Auswahlwerte.** Für `motion_sensitivity` sind `very_high` und `max` nur verfügbar, wenn Zigbee2MQTT sie anbietet. Das gilt auch für Skripte.

> [!WARNING]
> **IMOU ZD1-EN und andere Kontakte.** Wechselt die Gerätebeschreibung von `alarm` zu `contact`, erzeugt das Modul aus dem Kontakt keinen Alarm mehr. Die alte Alarm-ID kann einen veralteten Wert anzeigen. Stellen Sie Ereignisse, Skripte und die Archivierung auf die neue Variable um. Prüfen Sie am Gerät, ob `contact = false` einen offenen Kontakt bedeutet.

**Tasteraktionen und Übersetzungen**

Die schreibgeschützte String-Variable `action` speichert den letzten Tastendruck. Die Wertanzeige ergänzt die von Zigbee2MQTT gelieferte Liste, sobald der Taster eine neue Aktion meldet. Bei `tripple` sehen Sie „Dreimal“. Für eine Automation verwenden Sie den exakten Wert `tripple`. Wählen Sie „Bei Aktualisierung“ und als Bedingung beispielsweise `action = single`, um das Wohnzimmerlicht bei jedem einfachen Tastendruck einzuschalten.

Fehlt die Übersetzung, zeigt das Modul beispielsweise `new_gesture` als „New Gesture“ an. Beim ersten Lernen erscheint ein Hinweis in den Symcon-Meldungen. Die fehlenden Beschriftungen finden Sie unter **Expertenwerkzeuge → Zeige fehlende Übersetzungen** und beim Sammelabruf in der Bridge.

Gelernte Werte bleiben nach einem Neustart und Geräteabruf erhalten. Das Modul lässt eigene Darstellungen unverändert. Mit **Auf Standard zurücksetzen** übernehmen Sie die Wertanzeige des Moduls. Gespeicherte MQTT-Meldungen mit Retain-Flag lösen keinen Tastendruck aus. Die Anzeige lernt pro Gerät bis zu 256 zusätzliche Werte mit jeweils bis zu 256 Byte. Darüber hinaus empfangene Werte aktualisieren weiterhin die Variable.

**Beispiele für Automationen**

- **Schalterkachel.** Bei einem gemeinsamen `state` mit `ON`/`OFF` und getrennten Kanälen wie `state_l1` und `state_l2` stehen unter „Gesamt“ eigene Tasten für Ein und Aus bereit. Werten Sie für den tatsächlichen Zustand der einzelnen Kanäle deren Meldungen aus.
- **Sicherheitskachel.** Prüfen Sie `alarm_state` und `smoke` getrennt. Auch bei normaler Alarmstufe kann `smoke` aktiv sein. Eine fehlende Meldung ist keine Entwarnung.
- **Aqara KD-R01D und Lutron Z3-1BRL.** Verwenden Sie ein Ereignis „Bei Aktualisierung“, um direkt aufeinanderfolgende identische `action`-Meldungen auszuwerten. Die Gestenerkennung übernimmt der Converter. Die Lutron-Option `onoff_read_response` steuert die Antwort des Koordinators an die Fernbedienung.
- **EnOcean Green Power.** Verwenden Sie für jede empfangene Betätigung ein Ereignis „Bei Aktualisierung“ auf `action`. Zwei Tastendrücke können denselben Wert liefern. „Bei Änderung“ reagiert nur auf einen Wertwechsel. Der Converter kann Kopien eines Funktelegramms vor dem MQTT-Versand verwerfen. Erreichen zwei identische Meldungen Symcon, verarbeitet das Modul beide.
- **IKEA E1525/E1745.** Wenn der Converter `action=motion` unterstützt, wählen Sie für jeden Bewegungsimpuls die Aktualisierung von `action` und prüfen den Wert `motion`. Für den Wechsel zwischen belegt und frei verwenden Sie die Änderung von `occupancy`. Eine Meldung kann beide Variablen aktualisieren. Lösen Sie dieselbe Schaltung nur über eine davon aus. Steht `action` zuerst in der Nachricht, kann `occupancy` beim Auswerten noch den vorherigen Wert haben. Eine Freimeldung setzt die letzte Aktion nicht zurück.
- **Aqara E1 und FP300.** Ein fehlender Wert für `occupancy` beim E1 ist keine Freimeldung. Prüfen Sie auch den Zeitpunkt der letzten Aktualisierung. Beim FP300 können `pir_detection` und `presence` voneinander abweichen. Werten Sie beide Signale entsprechend dem Zweck der Automation getrennt aus.
- **Moes ZM9LT1.** Mit passendem Converter gibt `countdown` die Zeit in Sekunden an. Werten Sie für die Schalterstellung `state` aus. Ein Countdown von null allein sagt nichts über das Relais aus.
- **AVATTO TS0601_thermostat_14.** Wenn Zigbee2MQTT `state` als schreibbar meldet, können Sie das Ventil über diese Variable schalten. **Achtung!** `OFF` stoppt das Heizen unabhängig vom Heizmodus. `ON` setzt den vorherigen Modus fort. Den Heizmodus wählen Sie weiterhin über `system_mode`. War `state` bisher schreibgeschützt, wählen Sie am Gerät **Geräteinformationen aktualisieren**. Die Sammelaktualisierung vergibt für eine bestehende Variable keine erstmalige Modulaktion.
  Entfallen `boost_heating` oder `scale_protection`, bleiben IDs, letzte Werte und eigene Aktionen erhalten. Das Modul deaktiviert die entfallenen Modulaktionen und leitet keine Befehle auf `state` um. Prüfen Sie Skripte und Ereignisse, die diese Variablen verwenden.
- **Tuya TO-Q-SA1.** Prüfen Sie die Aktualisierungszeiten von Spannung, Strom und Leistung einzeln. Ein neuer Energiezählerstand belegt keine aktuellen Messwerte dieser drei Größen. MQTT kann gespeicherte Werte erneut übertragen.
- **Spannungswerte.** Für `voltage` verwendet das Modul die Einheit der aktuellen Gerätebeschreibung. Aus 400 mV werden 0,4 V, 415 V bleiben 415 V. Fehlt eine eindeutige Angabe in mV oder V, gilt wie bisher ein Rohwert über 400 als Millivolt. `battery_voltage` und Kanalwerte wie `voltage_1` behalten ihre jeweilige Einheit. Nach einem Converter-Wechsel aktualisieren Sie die Geräteinformationen. Erst die nächste Meldung aktualisiert den Messwert. Die Variablen-ID, eigene Darstellungen und bisherige Archivwerte bleiben erhalten. Prüfen Sie eigene Umrechnungen in Skripten und Grenzwerte in Automationen.
### Skriptbefehle und Rückmeldungen

Für bekannte Eigenschaften prüft das Modul die benötigten GET- oder SET-Rechte. Ein unzulässiger Wert verhindert den gesamten Versand. Bei Ablehnung vor der Probe liefern `RequestSet` und `RequestGet` den Status `invalid`. `SendSetCommand`, `Command` und `CommandExt` liefern bei dieser Sperre `false`. Ein `true` von `WriteValue*` bestätigt nur den Aufruf der Aktionsverarbeitung.

Freie MQTT-Befehle für unbekannte Schlüssel ohne Bezug zu einer bekannten Variablen bleiben möglich. Gesperrte oder entfallene Eigenschaften und nicht angebotene Schaltkanäle bleiben geschützt. Prüfen Sie solche Befehle und eigene Aktionen gesondert. Der MQTT-Cache kann reguläre Meldungen um ältere Werte ergänzen. Nutzen Sie diese Werte allein niemals als Freigabe für eine sicherheitskritische Aktion.

`InstanzId` ist die Geräteinstanz. `RequestAction` erhält dagegen die ID der Variablen und führt deren hinterlegte Aktion aus.

| Befehlsweg | Bedeutung der Rückgabe |
| --- | --- |
| `Z2M_WriteValue*` | Ruft die Modulaktion direkt auf und umgeht eine eigene Variablenaktion. Nach Rückkehr der Modulaktion liefert die Funktion auch dann `true`, wenn kein MQTT-Befehl gesendet wurde. |
| `Z2M_ReadValue`, `Z2M_SendGetCommand`, `Z2M_SendSetCommand` | `true` meldet die lokale Übergabe an MQTT. `false` meldet eine Sperre oder einen erkannten Sendefehler. `Z2M_SendGetCommand` liefert auch dann `false`, wenn keine ungefilterte Eigenschaft mit GET-Zugriff vorhanden ist. Messwerte kommen später über das Zustandstopic. |
| `Z2M_Command` | Das Topic ist relativ zum Gerät. Für `set`, `get` und andere klassische Pfade gilt die lokale Versandmeldung. Nur `request/set` und `request/get` nutzen die [Geräteanfrage mit Antwort](#bestätigte-gerätebefehle). |
| `Z2M_CommandExt` | Das Topic ist relativ zum Basistopic und enthält den Empfänger. Die Funktion wartet auf keine Antwort und startet keine Transaktionsprobe. `true` meldet nur die lokale Übergabe. |

Beide freien Befehle erwarten ein JSON-Objekt oder JSON-Array als Zeichenfolge. Ungültiges JSON, skalare Werte und gesperrte Ziele ergeben `false`. Für die beiden Geräteanfragen über `Z2M_Command` ist ein nicht leeres Objekt mit Eigenschaftsnamen erforderlich.

**Bei mehreren Bridges.** Prüfen Sie die [Zuordnung zum MQTT-Netz](../Bridge/README.md). Auf demselben Splitter zählen `home` und `home/` als dasselbe Basistopic. Passen mehrere Bridges, bleiben Schaltbefehle und die Übernahme neuer Zustandsmeldungen gesperrt.

Die Warnung im Formular zeigt die Gateway-ID, das Basistopic sowie Namen und IDs der betroffenen Bridges. Die Werte zeigen den letzten übernommenen Stand. Nach der Korrektur der Bridge-Zuordnung verschwindet die Warnung und die nächste gültige Meldung wird wieder verarbeitet.

**Nach einer Umbenennung.** Das Modul prüft das konfigurierte Topic mit der IEEE-Adresse anhand der zuletzt bekannten Bridge-Listen. Fehlt das Gerät in der vorliegenden Geräteliste oder gehört das Topic inzwischen einem anderen Ziel, stoppt der Versand. Fremde Zustandsmeldungen lösen keine Aktualisierung der bisherigen Variablen aus. Prüfen Sie die IEEE-Adresse und passen Sie das Topic in der bestehenden Instanz an. Ohne Geräteliste oder hinterlegte IEEE-Adresse lassen sich Besitzerwechsel nur eingeschränkt erkennen.

Ein relativer Befehl wie `right/set` darf den Endpunkt des konfigurierten Geräts ansprechen. Gibt es unter dem vollständigen Pfad ein anderes Gerät oder eine Gruppe, wird der Befehl abgelehnt. Mit `Z2M_CommandExt` können Sie weiterhin gezielt andere Empfänger ansprechen. Bei Anfragen über ein IEEE-Topic erwartet das Modul die Antwort unter dem aktuell zugeordneten Gerätenamen, sofern dieser bekannt ist. Sonst verwendet es dafür das konfigurierte Topic. Das ausgehende Topic bleibt unverändert.

### Bestätigte Gerätebefehle <!-- omit in toc -->

```php
array Z2M_RequestSet(int $InstanzId, array $Payload, int $Timeout = 10000);
array Z2M_RequestGet(int $InstanzId, array $Payload, int $Timeout = 10000);
```

Verwenden Sie diese Funktionen nur an einer Geräteinstanz. Übergeben Sie ein nicht leeres assoziatives PHP-Array mit den gewünschten Eigenschaften. Eine Liste, ein leeres Array oder ein Zeitlimit kleiner als 1 ms ergibt `invalid`. Die Vorgabe von 10.000 ms gilt für den eigentlichen Transaktionsbefehl. Eine erforderliche Probe hat ein eigenes Zeitlimit von 1.500 ms.

```php
$result = Z2M_RequestGet(12345, ['state' => ''], 5000);
if ($result['status'] === 'error') {
    $details = $result['error_details'] ?? [];
}
```

**Was das Ergebnis bedeutet**

| `status` | Bedeutung für Automationen |
| --- | --- |
| `ok` | Zigbee2MQTT hat die Verarbeitung bestätigt. Den tatsächlichen Gerätewert liefert weiterhin die Zustandsmeldung. |
| `error` | Zigbee2MQTT hat einen Fehler gemeldet. `error` und `error_details` können den Grund und Fehler je Eigenschaft enthalten. Andere Eigenschaften können bereits angewendet worden sein. |
| `sent` | Das Modul hat einen klassischen Befehl an MQTT übergeben und wartet auf keine Bestätigung. |
| `invalid` | Die Eingabe oder der angeforderte Befehlsweg ist unzulässig. |
| `unavailable` | Der eigentliche Befehl konnte nicht übergeben werden. Mögliche Ursachen sind ein unklarer Empfänger, eine getrennte Verbindung, eine Offline-Meldung der Bridge oder eine fehlgeschlagene Probe. |
| `unconfirmed` | Der Transaktionsbefehl wurde übergeben, aber es fehlt eine gültige Bestätigung aus derselben Sitzung. Prüfen Sie vor einem erneuten Versuch den Gerätezustand. |

Die Antwort enthält `status`. Bei `ok` enthält sie auch `data`. Bei `error` kann `data` fehlen. Bei den vier lokal erzeugten Statuswerten ist `data` ein leeres Array. Die interne Transaktions-ID wird entfernt. Bei Teilfehlern bleiben die gemeldeten Fehlerdetails erhalten. Das Modul wiederholt weder den Befehl noch einzelne Eigenschaften automatisch.

`Z2M_Command(12345, 'request/set', '{"brightness":80}')` verwendet dieselbe Logik wie `Z2M_RequestSet(12345, ['brightness' => 80], 10000)`. Entsprechendes gilt für `request/get`. Die boolesche Rückgabe ist nur bei `ok` oder `sent` wahr. Verwenden Sie für die Unterscheidung und für Fehlerdetails die Array-Funktionen.

**Auswahl des Befehlswegs**

1. Das Modul prüft Verbindung und Empfänger. Meldet die zugehörige Bridge `offline`, wird die Anfrage gesperrt. Eine fehlende Bridge oder eine unbekannte Version allein verhindert eine Probe nicht.
2. Bei [bestätigter stabiler Version bis einschließlich 2.14.4](../Bridge/README.md#befehlssitzung) verwendet das Modul **für alle Gerätenamen** direkt `<Gerät>/set` oder `<Gerät>/get`. Auch ein eigener Schlüssel `transaction` im Payload steht für eine echte Geräteeigenschaft und erfordert den klassischen Weg. Das Modul führt in diesen Fällen keine Probe aus.
3. Sonst prüft das Modul über `<Gerät>/request/get` mit einer automatisch vergebenen Transaktions-ID und ohne Geräteattribute, ob Zigbee2MQTT Transaktionen unterstützt. Es merkt sich sowohl eine bestätigte Unterstützung als auch eine stille Zeitüberschreitung für bis zu 60 Sekunden je Instanz, Sitzung und Ziel. Bei unveränderter Zuordnung entfällt in dieser Zeit die erneute Probe.
4. Bei erfolgreicher Probe sendet das Modul an `<Gerät>/request/set` oder `<Gerät>/request/get`. Es akzeptiert nur die erste gültige Antwort mit passender ID auf dem zugehörigen `response/set` oder `response/get`. Nur eine stille Zeitüberschreitung der **Probe** erlaubt nach erneuter Empfängerprüfung einen einmaligen klassischen Versand. Eine abgelehnte Probe, ein passender fehlerhafter Antwortversuch ohne spätere gültige Antwort oder ein Sitzungswechsel erlauben keinen Ersatzversand.

**Besondere Namen.** Für `Raum/request` lauten die Transaktionstopics `Raum/request/request/set` und `Raum/request/request/get`. Ohne Freigabe für den klassischen Versand ergibt eine stille Probe hier `unavailable`, die echte Eigenschaft `transaction` ergibt `invalid`. Auch `Z2M_CommandExt` behandelt `Raum/request/set` als klassischen Pfad zum Ziel `Raum/request`. Für eine bestätigte Anfrage an `Raum` verwenden Sie die Geräteinstanz von `Raum`. [Eingebettete Segmente `/get` oder `/set`](../Configurator/README.md#3-verwendung-der-instanzen) führen bei der Namensprüfung vor der Probe zu `invalid`.

Nach einer Wiederverbindung, einem Versionswechsel oder einem unbestätigten Auftrag prüft das Modul die Unterstützung bei Bedarf erneut. Ein Sitzungswechsel vor dem eigentlichen Versand ergibt `unavailable`, danach `unconfirmed`. Eine Wiederverbindung löst keinen Schaltbefehl aus. Gespeicherte Zustandsmeldungen können weiterhin „Bei Aktualisierung“ auslösen. Antworten mit Retain-Flag bestätigen keinen Auftrag.

Treffen mehrere Meldungen gleichzeitig ein, verarbeitet die Instanz zuerst alle Werte einer Meldung und dann die nächste Meldung. Bei einem Zweikanalschalter kann eine Automation am ersten Kanal weiterhin den bisherigen Wert des zweiten Kanals sehen, bis auch dieser geschrieben wurde. Wiederholte Werte bleiben für „Bei Aktualisierung“ erhalten. Antworten auf Folgeanfragen können bereits während einer Aktualisierung eintreffen.

### FP400-Gerätezonen direkt lesen <!-- omit in toc -->

Mit der Symcon Extension **6.14** für Zigbee2MQTT 2.x kann ein Skript die nativen Zonen direkt am FP400 abfragen. Die Geräteinstanz benötigt die IEEE-Adresse und die Exposes für native Zonen. Das Update der Extension wird in der Bridge manuell bestätigt. **Zonen einlesen** im [Zoneneditor](../FP400ZoneEditor/README.md) verwendet weiterhin den bisherigen Leseweg.

1. Lies mit `$state = Z2M_GetFP400ZoneState($id)` den Gerätekontext. Brich bei `[]` ab. Prüfe `native` und übergib den aktuellen `scope` an `Z2M_RequestFP400ZoneCommand($id, 'read_direct', ['scope' => $state['scope']])`. Eine 24-stellige hexadezimale Auftrags-ID bestätigt den Versand. Bei `busy`, `offline`, `unavailable` oder `send_failed` liegt keine Auftrags-ID vor. Für `read_direct` muss die Extension die ID als `transaction` zurückliefern.
2. Lies den Zustand später erneut. Verwende ausschließlich `result.zones` und `result.revision`, wenn `scope` unverändert ist, `result.id` zur Auftrags-ID passt und `result.status` den Wert `direct` hat. Die Liste kann leer sein. Das Feld `zones` auf der obersten Ebene kann sich durch gewöhnliche MQTT-Meldungen ändern.
3. Bei `unavailable`, `read_failed`, `invalid_zones` oder nach 15 Sekunden ohne Bestätigung (`unconfirmed`) liegt kein gesicherter Lesestand vor. Ältere Extensions beantworten den Auftrag nicht. Es gibt keinen automatischen Rückgriff auf den MQTT-Cache.

Die [manuelle Sicherung im Zoneneditor](../FP400ZoneEditor/README.md#gerätezonen-manuell-sichern) verwendet diesen Direktabruf. Das zusätzliche Feld `firmware` in `Z2M_GetFP400ZoneState` enthält die zuletzt gemeldete installierte Version oder `null`.

**Bereichsmasken ab Extension 6.19.** Ergänze bei `areaSupported = true` den Direktabruf um `'areas' => true`. Verwende `result.areas` und `result.areaRevision` nur nach derselben Auftragsprüfung. Die Schlüssel `entry_exit_mask_hex`, `interference_mask_hex` und `edge_mask_hex` enthalten jeweils 80 Hex-Zeichen. Eine Maske aus Nullen ist leer. Bei der Randmaske markieren gesetzte Bits ausgeschlossene Zellen. Prüfe bei `invalid_areas` die installierte Extension. Der [Zoneneditor](../FP400ZoneEditor/README.md#bereichsmasken-bearbeiten) übernimmt Bestätigung, erneutes Lesen und das Schreiben einer einzelnen Maske. Der normale MQTT-Gerätestatus kann zwischengespeicherte Felder enthalten und bestätigt den Schreibvorgang daher nicht.

Eine bereits vor dem Auftrag empfangene Zonenliste kann diesen Auftrag auch bei verzögerter Verarbeitung nicht bestätigen. Eine wartende MQTT-Meldung kann die später direkt eingelesenen Zonen nicht ersetzen. Andere Werte derselben Meldung, etwa die Belegung, werden weiterhin verarbeitet.

Verwende in Skripten die gelieferte Revision. Symcon kann die Felder jeder Zone beim Aufruf zwischen Instanzen anders anordnen. Ein SHA-256-Hash über die unverändert erneut kodierte Antwort kann deshalb abweichen. Die Geräteinstanz berechnet die Revision über die nach Zonennummer aufsteigend geordnete Liste mit der Feldfolge `zone_id`, `mask_hex`, `enabled`.

Bei der [Wiederherstellung](../FP400ZoneEditor/README.md#ausgewählte-gerätezonen-wiederherstellen) übergibt der Editor bei jedem Folgeauftrag die vorherige Auftrags-ID in `previousCommand`. Wurde inzwischen ein anderer Auftrag abgeschlossen, antwortet die Geräteinstanz mit `refresh`. Nach einem unklaren Versand eines Schreib- oder Löschbefehls muss vor der nächsten Bearbeitung erneut gelesen werden.

### RequestAction <!-- omit in toc -->  

   ```php
   RequestAction(int $VariablenID, mixed $Value);
   ```  

   Mit dieser Funktion können alle Aktionen einer Variable ausgelöst werden.  

   > [!IMPORTANT]
   > Bei der Nutzung von RequestAction innerhalb eines Aktionsskriptes darf nicht die Variable übergeben werden, welche dieses Aktionsskript nutzt. Sonst wird eine Endlosschleife ausgelöst. Anstatt RequestAction sind die Z2M_Command oder Z2M_WriteValue* Instanz-Funktionen zu benutzen.

   **Beispiel:**

   Variable ID Status: 12345

   ```php
   RequestAction(12345, true); //Einschalten
   RequestAction(12345, false); //Ausschalten
   ```

   Bei enum-basierten `state`-Variablen werden die Originalwerte von Zigbee2MQTT gesendet. Das ist z. B. für Rollladen wichtig, deren `state` nicht `ON`/`OFF`, sondern `OPEN`, `CLOSE` und `STOP` erwartet.

   ```php
   RequestAction(12345, 'OPEN');  // Rollladen öffnen
   RequestAction(12345, 'STOP');  // Rollladen stoppen
   RequestAction(12345, 'CLOSE'); // Rollladen schließen
   ```

---

### Z2M_WriteValueBoolean <!-- omit in toc -->

   ```php
   bool Z2M_WriteValueBoolean(int $InstanzId, string $Ident, bool $Value);
   ```

   Mit dieser Funktion können Bool Werte an eine Instanz gesendet werden.

   **Beispiel:**

   Variablen-Ident `state` der Instanz 12345

   ```php
   Z2M_WriteValueBoolean(12345, 'state', true); //Einschalten
   ```

---

### Z2M_WriteValueInteger <!-- omit in toc -->

   ```php
   bool Z2M_WriteValueInteger(int $InstanzId, string $Ident, int $Value);
   ```

   Mit dieser Funktion können Integer Werte an eine Instanz gesendet werden.

   **Beispiel:**

   Variablen-Ident `position` der Instanz 12345

   ```php
   Z2M_WriteValueInteger(12345, 'position', 50); // Setze Position auf 50
   ```

---

### Z2M_WriteValueFloat <!-- omit in toc -->

   ```php
   bool Z2M_WriteValueFloat(int $InstanzId, string $Ident, float $Value);
   ```

   Mit dieser Funktion können Float Werte an eine Instanz gesendet werden.

   **Beispiel:**

   Variablen-Ident `calibration_time` der Instanz 12345

   ```php
   Z2M_WriteValueFloat(12345, 'calibration_time', 22.5); // Setze Kalibrierung auf 22,5 Sekunden
   ```

---

### Z2M_WriteValueString <!-- omit in toc -->

   ```php
   bool Z2M_WriteValueString(int $InstanzId, string $Ident, string $Value);
   ```

   Mit dieser Funktion können String Werte an eine Instanz gesendet werden.

   **Beispiel:**

   Variablen-Ident `effect` der Instanz 12345

   ```php
   Z2M_WriteValueString(12345, 'effect', 'blink'); // Effekt Blinken ausführen
   ```

   ---

### Z2M_ReadValue <!-- omit in toc -->

   ```php
   mixed Z2M_ReadValue(int $InstanzId, string $Property);
   ```

   Die Funktion sendet die angegebene Eigenschaft mit einer leeren Zeichenfolge an `/get`. Für bekannte Eigenschaften muss das Expose GET erlauben. Die Filterliste wird dabei nicht ausgewertet.

   **Beispiel:**

   Property `wifi_status` der Instanz 12345

   ```php
   Z2M_ReadValue(12345, 'wifi_status'); // Lese WiFi-Status
   ```

   ---

### Z2M_SendGetCommand <!-- omit in toc -->

   ```php
   bool Z2M_SendGetCommand(int $InstanzId);
   ```

   Mit dieser Funktion wird eine Leseanfrage für alle laut Exposes lesbaren und nicht gefilterten Eigenschaften an das Gerät gesendet.

   **Beispiel:**

   ```php
      Z2M_SendGetCommand(12345);
   ```

   Sendet eine Leseanfrage für alle laut Exposes lesbaren und nicht gefilterten Eigenschaften an das Gerät der Instanz 12345.

---

### Z2M_SendSetCommand <!-- omit in toc -->

   ```php
   bool Z2M_SendSetCommand(int $InstanzId, array $Payload);
   ```

   Mit dieser Funktion kann ein beliebiger Payload (Datensatz) an das Gerät gesendet werden.

   **Beispiel:**

   ```php
   $Payload['brightness_step_onoff'] = 10;
   Z2M_SendSetCommand(12345, $Payload);
   ```

   Sendet `brightness_step_onoff` mit dem Wert 10 an das Gerät, welches entsprechend die Helligkeit um den Rohwert 10 erhöht und, falls es vorher ausgeschaltet war, eingeschaltet wird.

---

### Z2M_Command <!-- omit in toc -->

   ```php
   bool Z2M_Command(int $InstanzId, string $Topic, string $Value);
   ```

   Geben Sie einen Pfad relativ zum Gerätetopic und den JSON-Text an. Für `request/get` und `request/set` gelten die [Regeln für bestätigte Gerätebefehle](#bestätigte-gerätebefehle).

   **Beispiel:**

   ```php
   $Payload['brightness_step_onoff'] = 10;
   Z2M_Command(12345, 'set', json_encode($Payload));
   ```

   Sendet `brightness_step_onoff` mit dem Wert 10 an das Gerät, welches entsprechend die Helligkeit um den Rohwert 10 erhöht und, falls es vorher ausgeschaltet war, eingeschaltet wird.

---

### Z2M_CommandExt <!-- omit in toc -->

   ```php
   bool Z2M_CommandExt(int $InstanzId, string $Topic, string $Value);
   ```

   Geben Sie das Topic einschließlich Ziel, aber ohne Basistopic an. Der Aufruf wartet auf keine Antwort.

   **Beispiel:**

   ```php
   $Payload['state'] = '';
   Z2M_CommandExt(12345, 'Keller/Lampe1/get', json_encode($Payload));
   ```

   Das Beispiel sendet die Abfrage für `state` an `{BaseTopic}/Keller/Lampe1/get`. Den Wert meldet das Gerät anschließend über sein Zustandstopic.

---

### Z2M_SetColorExt <!-- omit in toc -->

   ```php
   bool Z2M_SetColorExt(int $InstanzId, int $Color, int $TransitionTime);
   ```

   Setzt eine Farbe mit Übergangszeit. Ohne natives Farb-Expose liefert die Funktion `false`. `Color` ist ein Symcon-Farbwert als Integer, `TransitionTime` die Übergangszeit in Sekunden.

   In den Modi XY, HS und HSV bleibt eine separat unterstützte Helligkeit unverändert. Schwarz (`0x000000`) hat keinen Farbton und wird in diesem Fall ohne MQTT-Befehl mit `true` beantwortet; Farbe und Helligkeit bleiben erhalten. Zum Ausschalten den Schaltzustand oder die Helligkeit verwenden. Dasselbe Farbverhalten gilt für Aktionen auf die Farbvariable. Ohne separate Helligkeitssteuerung wird die Helligkeit weiterhin aus dem Farbwert abgeleitet.

---

### Z2M_GetVariableMaintenanceInputs <!-- omit in toc -->

   ```php
   array Z2M_GetVariableMaintenanceInputs(int $InstanzId);
   ```

   Liefert für die Sammelprüfung der Bridge die Exposes, das zusammengeführte und das letzte Payload, die zugeordnete Bridge-ID, das Topic und die IEEE-Adresse, sofern vorhanden. `DeviceSupportsOTA` enthält nur die lokale Angabe. Für die Einzelprüfung einschließlich der OTA-Auskunft der Bridge steht `array Z2M_GetVariableMaintenanceData(int $InstanzId)` zur Verfügung. Beide Funktionen lesen gespeicherte Daten.

---

### Z2M_UIExportDebugData <!-- omit in toc -->

   ```php
   string Z2M_UIExportDebugData(int $InstanzId);
   ```

   Gibt die für Support und Fehlersuche relevanten Instanzdaten als `data:application/json;base64,...`-URI zurück, nicht als unverpackten JSON-String. Die Funktion wird vom Button **Debug-Daten herunterladen** in der Instanz-Konfiguration genutzt.

## 7. Aktionen

> [!NOTE]  
> **Nutzung von Aktionen mit Ziel Variable:**  
> Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit 'Auf Wert schalten' angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.

**Zusätzlich** gibt es Sonderfunktionen in Form von speziellen Aktionen, welche für die Zigbee2MQTT-Geräte und Gruppen Instanzen zur Verfügung stehen, wenn diese als Ziel einer Aktion ausgewählt wurden.

Die möglichen Aktionen werden anhand der Statusvariablen der Instanz angeboten, somit sind nicht alle Aktionen immer verfügbar.  

> [!TIP]  
> Über das `i` hinter einer Aktion kann eine Erklärung der Aktion angezeigt werden.  
> Hier als Beispiel das Schrittweise auf/abdimmen.  
> ![Aktionen](imgs/actions.png)  

Liste aller Aktionen:

| Funktion                            | Voraussetzung (Variable) |
| :---------------------------------- | :------------------------ |
| Einschaltverzögerung                | Countdown                 |
| Ausschaltverzögerung                | Countdown                 |
| Status umschalten                   | Status                    |
| Licht mit Übergangszeit schalten    | Status und Helligkeit      |
| Helligkeit mit Übergangszeit        | Helligkeit                |
| Dimmen der Helligkeit (absolut)     | Helligkeit                |
| Dimmen der Helligkeit (relativ)     | Helligkeit                |
| Dimmen der Farbtemperatur (absolut) | Farbtemperatur            |
| Dimmen der Farbtemperatur (relativ) | Farbtemperatur            |
| Farbtemperatur mit Übergangszeit    | Farbtemperatur in Kelvin  |
| Farbe mit Übergangszeit             | Farbe                     |
| Szene abrufen                       | Zigbee-Szenen-ID           |

Die Aktion **Szene abrufen** wird für Geräte und Gruppen angeboten. Sie setzt voraus, dass die angegebene Szenen-ID zuvor in Zigbee2MQTT für das Ziel gespeichert wurde. Nicht jedes Gerät unterstützt Zigbee-Szenen.

## 8. Anhang

### 1. Changelog

[Changelog der Library](../CHANGELOG.md)

### 2. Spenden

Dieses Modul ist für die nicht kommerzielle Nutzung kostenlos, Schenkungen als Unterstützung für den Autor werden hier akzeptiert:

<a href="https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=EK4JRP87XLSHW" target="_blank"><img src="https://www.paypalobjects.com/de_DE/DE/i/btn/btn_donate_LG.gif" border="0" /></a> <a href="https://www.amazon.de/hz/wishlist/ls/3JVWED9SZMDPK?ref_=wl_share" target="_blank">Amazon Wunschzettel</a>

### 3. Lizenz

[CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)
