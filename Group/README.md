[Deutsch](README.md) | [English](README.en.md)

[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FBurki24%2FZigbee2MQTT%2Frefs%2Fheads%2FSymcon-9.1%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-zigbee2mqtt-version-5-x/139819)
[![Symcon Version](https://img.shields.io/badge/Symcon%20Version-9.1%3E-green)](https://www.symcon.de/de/service/dokumentation/einfuehrung/systemvoraussetzungen/versionenuebersicht/#version-91)
[![License](https://img.shields.io/badge/License-CC%20BY--NC--SA%204.0-green.svg)](https://creativecommons.org/licenses/by-nc-sa/4.0/)
[![Check Style](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/style.yml/badge.svg?branch=Symcon-9.1)](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/style.yml?query=branch%3ASymcon-9.1)
[![Run Tests](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/tests.yml/badge.svg?branch=Symcon-9.1)](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/tests.yml?query=branch%3ASymcon-9.1)

# Zigbee2MQTT-Gruppen  <!-- omit in toc -->

   Mit diesem Modul werden die Gruppen von Zigbee2MQTT in Symcon als Instanz abgebildet

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Konfiguration](#4-konfiguration)
  - [4.1 Gruppen in Z2M](#41-gruppen-in-z2m)
  - [4.2 Konfiguration](#42-konfiguration)
- [5. Statusvariablen](#5-statusvariablen)
- [6. PHP-Funktionsreferenz](#6-php-funktionsreferenz)
- [7. Aktionen](#7-aktionen)
- [8. Anhang](#8-anhang)
  - [1. Changelog](#1-changelog)
  - [2. Spenden](#2-spenden)
  - [3. Lizenz](#3-lizenz)

## 1. Funktionsumfang

- Darstellung aller von Z2M gelieferten Werte der Gruppe in Symcon
- Automatische Anlage der benötigten Variablen mit passenden Symcon-Variablendarstellungen aus Exposes und Payload-Daten
- Verwaltung von Gruppenmitgliedern inklusive Endpoint-Auswahl
- Pflege von Zigbee2MQTT-Gruppenoptionen
- Speichern, Abrufen, Umbenennen und Löschen von Szenen
  
## 2. Voraussetzungen

- mindestens Symcon Version 9.1
- MQTT-Broker (interner MQTT-Server von Symcon oder externer z.B. Mosquitto)
- installiertes und lauffähiges [Zigbee2MQTT](https://www.zigbee2mqtt.io) mit passender Symcon-Extension. Installation und Update müssen in der Bridge manuell bestätigt werden.
  
## 3. Software-Installation

- Dieses Modul ist Bestandteil der [Zigbee2MQTT-Library](../README.md#3-installation).  

## 4. Konfiguration

### 4.1 Gruppen in Z2M  

   In Z2M gibt es die Möglichkeit, Geräte in Gruppen zusammen zu fassen und diese dann wie ein einzelnes Gerät zu steuern. Sinn macht Dies zum Beispiel, wenn man mehrere Leuchtmittel als eine Gerät ansprechen will:
   ![Gruppen_Übersicht](imgs/groups.jpg)  

   Hier als Beispiel die Gruppe `Bad/Beleuchtung/Deckenlicht`:  

   ![Gruppen_details](imgs/detail.jpg)

   Genauere Informationen gibt es direkt auf der Seite von Zigbee2mqtt: [Gerätegruppen](https://www.zigbee2mqtt.io/guide/configuration/devices-groups.html)  

   **Wichtig:**  
   Bitte die Themen in der Z2M-Anleitung genauestens lesen. In Gruppen können nicht alle Eigenschaften der enthaltenen Geräte bedient werden. Zusätzlich lassen sich über Z2M noch Szenen erstellen, welche den Gruppen oder einzelnen Geräten zugeordnet werden können.  

   **Das Handling von Gruppen in Symcon ist dem der einzelnen Geräte gleich.**

### 4.2 Konfiguration

   Die Konfiguration entspricht grundsätzlich der Konfiguration der einzelnen [Zigbee2MQTT-Geräte](../Device/README.md#4-konfiguration). Statt einer IEEE-Adresse wird die Gruppen-ID angezeigt. Gruppen besitzen keine Geräteinformationen im engeren Sinn; Mitglieder, Optionen und Szenen werden über **Gruppeninformationen aktualisieren** aus Zigbee2MQTT übernommen.

   Falls die MQTT-Zuordnung die Abfrage blockiert, nennt `LoadDeviceInfo` im Debug der Gruppe den Grund. Bei Schaltbefehlen steht der Grund unter `MQTT-Versand`, bei verworfenen Meldungen unter `MQTT-Empfang`. Vergleichen Sie bei einer abweichenden Gruppen-ID das MQTT-Topic und die Gruppen-ID mit den Angaben in Zigbee2MQTT.

   Die Geräte- und Endpoint-Auswahl verwendet den vorhandenen Gerätecache der Bridge mit demselben MQTT-Basistopic und demselben MQTT-Splitter. Beim Öffnen des Formulars und Auswählen eines Geräts wird keine vollständige Geräteliste per MQTT angefordert. Auch Geräte ohne eigene Symcon-Instanz sind über den Bridge-Cache auswählbar. Fehlt eine passende Bridge oder ihr Cache, bleiben lokale Geräteinstanzen und gespeicherte Gruppenmitglieder verfügbar; der Cache wird durch neue `bridge/devices`-Nachrichten aktualisiert.

   Bei einer Unterbrechung bleibt die Geräteliste derselben Verbindung sichtbar. Nach einem Wechsel des Splitters oder Basistopics wartet die Auswahl auf die Liste des neuen Netzes. Ältere Listen ohne Herkunftsangabe dienen nur der Offline-Anzeige bei der ersten Zuordnung.

   ![Konfiguration Device](imgs/config.png)  

   Zusätzlich bietet die Gruppeninstanz eigene Bereiche für Gruppenfunktionen:

| Bereich             | Beschreibung                                                                                                                                 |
| ------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- |
| Gruppenmitglieder   | Zeigt die von Zigbee2MQTT gemeldeten Mitglieder der Gruppe. Geräte können mit optionalem Endpoint hinzugefügt oder entfernt werden.          |
| Gruppenoptionen     | Erlaubt Änderungen einzelner Optionen als Auswahlliste, Schalter, JSON-, Zahlen- oder Textwert. |
| Szenen              | Speichert den aktuellen Gruppenstatus als Szene, fügt erweiterte Szenen per JSON hinzu, ruft Szenen ab, benennt sie um oder löscht sie.     |

   Änderungen werden über die Bridge an Zigbee2MQTT gesendet. Wenn Zigbee2MQTT für geänderte Gruppenoptionen einen Neustart verlangt, wird dies in der Bridge protokolliert.

   Die allgemeine Variablenverwaltung folgt der Geräteinstanz: Exposes und Payload-Daten bestimmen, welche Variablen angelegt werden können. Neue oder erneut registrierte Gruppenvariablen verwenden moderne Symcon-Variablendarstellungen. Das Modul setzt keine Symcon-Standardprofile und erzeugt keine dynamischen `Z2M.*`-Profile mehr. Benutzerdefinierte Darstellungen oder Profile haben Vorrang und werden nicht überschrieben.

   Lichtgruppen verwenden wie einzelne Leuchtmittel die Symcon-Standarddarstellung. Native Farb-, Helligkeits- und Kelvin-Variablen sowie Farbtemperatur-Presets bleiben entsprechend den gemeinsamen Exposes der Gruppe verfügbar.

Mit Extension **6.09** werden dynamische Gruppen-Exposes anhand der aktuellen Geräteoptionen ausgewertet. Fehlende Definitionen oder Fehler eines Mitglieds brechen die Gruppenabfrage nicht mehr vollständig ab; die übrigen Mitglieder und Gruppenmetadaten bleiben verfügbar. Nach Behebung werden betroffene Mitglieder bei der nächsten Aktualisierung erneut berücksichtigt.

Nach Änderungen an Mitgliedern oder Endpunkten wählen Sie **Gruppeninformationen aktualisieren**. Die Extension **6.18** für Zigbee2MQTT 2.x und **6.12** für 1.x meldet, ob die Lichtfähigkeiten vollständig ermittelt wurden. Entfällt das letzte passende Mitglied, entfernt das Modul nicht mehr unterstützte Werte für Helligkeit, Farbtemperatur, Farbe und Farbmodus aus seinem Gruppenspeicher. Teilmeldungen und ältere Extensions belegen keinen solchen Wegfall. Wiederholen Sie die Abfrage, sobald fehlende Mitglieder wieder verfügbar sind.

Meldet die Extension 6.18 für ein Mitglied ein unvollständiges Interview oder fehlt sein Endpunkt im bestätigten Bestand, behält die Gruppe die bisherigen Informationen einschließlich Szenen und Lichtfunktionen. Aktualisieren Sie nach erfolgreichem Interview zuerst die Geräteinformationen, prüfen Sie die Endpunkte der Mitglieder in Zigbee2MQTT und rufen Sie dann die Gruppeninformationen erneut ab. Die Mitgliedschaft wird nicht automatisch angepasst.

Bestehende Variablen behalten ihre IDs und letzten Werte. Die Variablenwartung schützt die betroffenen Variablen. Ein gespeicherter Wert allein belegt keine aktuelle Unterstützung. Nach der Rückkehr der Funktion aktualisieren eingehende Meldungen dieselben Variablen. Das Speichern oder Abrufen einer Szene erzeugt keine Ersatzmeldung.

**Schreibschutz nach einem Gruppenwechsel.** Bestätigt die vollständige Gruppenabfrage, dass Farbe, Farbtemperatur oder Helligkeit nicht mehr steuerbar sind, deaktiviert das Modul die zugehörigen Standardaktionen einschließlich Kelvin und Presets. Eigene Aktionen und Archive bleiben erhalten. Prüfen Sie Skripte und Ereignisse, die diese Variablen verwenden.

Die Gruppeninstanz lehnt auch direkte Schreibbefehle an diese Gruppe vollständig ab, wenn sie einen gesperrten Wert enthalten. So wird bei einem gemeinsamen Auftrag für Einschalten und Helligkeit auch das Einschalten unterdrückt. Eine einzelne Statusmeldung hebt die Sperre nicht auf. Sobald die Gruppe die Funktion wieder unterstützt, wählen Sie erneut **Gruppeninformationen aktualisieren**.

**Gruppenmitglieder**

![Gruppenmitglieder verwalten](imgs/members.png)

| Nr. | Bereich | Bedeutung |
| --- | --- | --- |
| **1** | Gruppeninformationen aktualisieren | Liest Mitglieder, Gruppenoptionen und Szenen erneut aus Zigbee2MQTT ein. |
| **2** | Aktuelle Gruppenmitglieder | Zeigt die von Zigbee2MQTT gemeldeten Mitglieder einschließlich ihres Endpoints. |
| **3** | Verfügbare Geräte zum Hinzufügen | Zeigt Geräte, die der Gruppe hinzugefügt werden können. Die Liste enthält ausschließlich Geräte desselben MQTT-Splitters und MQTT-Basistopics sowie, wenn möglich, direkt von der zugehörigen Zigbee2MQTT-Erweiterung gelieferte Geräte. |

Das Markieren einer Zeile in beiden Listen füllt die Felder **Gerät** und **Endpoint**. **Mitglied hinzufügen** und **Mitglied entfernen** führen die jeweilige Aktion aus.

Die Liste verfügbarer Geräte enthält auch Geräte ohne eigene Symcon-Geräteinstanz. **Gruppeninformationen aktualisieren** liest Änderungen ein, die außerhalb von Symcon vorgenommen wurden.

Bei mehreren Zigbee2MQTT-Systemen trennt die Gruppeninstanz die verfügbaren Geräte anhand des verbundenen MQTT-Splitters und des MQTT-Basistopics. Geräte eines anderen Zigbee-Netzes werden auch bei identischem Basistopic nicht zur Auswahl angeboten.

Wenn Zigbee2MQTT Endpoints für ein Gerät liefert, werden diese in der Geräteliste angezeigt und nach Auswahl des Geräts als Endpoint-Auswahl angeboten. Bei mehrkanaligen oder mehrfach endpointfähigen Geräten muss der passende Endpoint ausgewählt werden, damit Zigbee2MQTT das Gerät korrekt zur Gruppe hinzufügt.

Beim Entfernen kann **Reporting beim Entfernen behalten** aktiviert bleiben. Dann wird `skip_disable_reporting` an Zigbee2MQTT übergeben, damit vorhandene Reporting-Konfigurationen nicht automatisch entfernt werden.

Antwortet ein Gerät bei einem Gruppenbefehl nicht, zeigt die Gruppeninstanz eine verständliche Meldung **Gerät offline** im Formular. Die technische Zigbee2MQTT-Fehlermeldung wird weiter im Debug protokolliert.

Bei eingehenden Gruppenmeldungen markieren `HelperTrace`-Einträge mit `processPayload` den Beginn und das Ende der Verarbeitung. Wiederholte Schreibversuche bleiben einzeln sichtbar. Bei einem Schreibfehler nach **Schreiben fehlgeschlagen** und der Variablen-ID suchen.

**Variablen-Wartung**

Unter **Expertenwerkzeuge → Variablen-Wartung** prüft die Gruppeninstanz ausschließlich ihre eigenen direkten Variablen. Klare Löschkandidaten werden von Review-Kandidaten und Suchlauf-Hinweisen getrennt. Archivierte oder referenzierte Variablen bleiben geschützt; eine klare Kandidatenvariable wird erst nach erneuter Prüfung und ausdrücklicher Bestätigung gelöscht. Die Bridge zeigt ergänzend eine kompakte Übersicht betroffener Geräte- und Gruppeninstanzen und kann die zuständige Instanz direkt öffnen. Das Testcenter ist unabhängig davon als eigener Bereich auf der obersten Formularebene erreichbar.

Die Review-Liste blendet Variablen mit dem Prüfgrund **Im MQTT-Status enthalten** aus dem letzten Suchlauf standardmäßig aus. Mit **Im MQTT-Status enthaltene Variablen anzeigen** blenden Sie diese wieder ein. Der Status zeigt die Anzahl der sichtbaren und aller Review-Einträge. Sämtliche Schutz- und Löschprüfungen bleiben unverändert.

Wenn nach einem Neustart noch keine MQTT-Statusmeldung vorliegt, bleiben mögliche Löschkandidaten geschützt. Sie erscheinen mit dem Hinweis **Fehlender MQTT-Status** unter den Review-Kandidaten. Warten Sie auf eine Statusmeldung der Instanz und starten Sie die Suche erneut. Eine einzelne Meldung kann nur einen Teil der Werte enthalten.

Die [Regeln zur Empfangshistorie und Nachfolgerprüfung](../Device/README.md#unvollständige-meldungen-und-empfangshistorie) gelten auch für Gruppen. Zur Zuordnung gehört die Gruppen-ID. Beim Wechsel zu einer anderen Gruppe beginnt die Beobachtungszeit neu. Wählen Sie nur einen Nachfolger mit einem Expose dieser Gruppe.

Unter **Suchlauf-Hinweise** erscheinen keine Löschkandidaten, sondern diagnostische Meldungen zu einem unvollständigen oder übersprungenen Suchlauf. Das ist beispielsweise der Fall, wenn für die Instanz weder aktuelle Exposes noch Daten aus dem letzten Payload vorhanden sind, Debugdaten nicht gelesen oder decodiert werden konnten oder während der Prüfung ein Fehler auftrat. Eine leere Liste bedeutet, dass der Suchlauf für diese Instanz ohne besondere Hinweise abgeschlossen wurde.

**Gruppenoptionen**

Das Modul kennt die wichtigsten Zigbee2MQTT-Gruppenoptionen:

| Option | Typ | Bedeutung |
| ------ | --- | --------- |
| `retain` | Boolean | MQTT-Nachrichten der Gruppe mit Retain-Flag veröffentlichen |
| `transition` | Numeric | Standarddauer in Sekunden ab null, auch mit Nachkommastellen. Null Sekunden deaktivieren die Überblendung. Eine Zeitangabe im Befehl hat Vorrang. |
| `optimistic` | Boolean | Gruppenstatus optimistisch aktualisieren, wenn Mitglieder ihren Status ändern |
| `qos` | Enum | MQTT QoS für Nachrichten der Gruppe (`-`, `0`, `1`, `2`) |
| `off_state` | Enum | Legt fest, wann `OFF`/`CLOSE` für die Gruppe veröffentlicht wird |
| `filtered_attributes` | Array | Attribute, die Zigbee2MQTT für diese Gruppe nicht veröffentlichen soll |
| `homeassistant` | Object | Home-Assistant-Discovery-Eigenschaften der Gruppe überschreiben |

Beim Markieren einer Zeile übernimmt der passende Editor den aktuellen Wert oder den Standardwert. **Option übernehmen** sendet die neue Einstellung. Für Boolean- und Enum-Optionen werden Schalter bzw. Auswahllisten angezeigt. Für `filtered_attributes` gibt es eine Attributauswahl aus bekannten Exposes, vorhandenen Variablen und bereits gesetzten Werten. Objektwerte wie `homeassistant` müssen als JSON-Objekt eingetragen werden.

**Szenen**

Beim Markieren einer Szene werden ID und Name übernommen. Speichern, Hinzufügen, Abrufen, Umbenennen und Löschen erfolgen über die jeweiligen Schaltflächen. **Szenen-JSON** kann beim Hinzufügen eine erweiterte Szenendefinition mit Werten wie Helligkeit oder Farbe aufnehmen.

> [!NOTE]
> Im klassischen WebFront können neue Variablen zunächst Rohwerte und Eingabefelder zeigen. Nach dem Neuladen der Browserseite werden die nativen Darstellungen korrekt übernommen. Das Verhalten wurde unter Symcon 9.1 unabhängig vom Modul reproduziert und für 9.0 gemeldet; die Kachel-Visualisierung ist nicht betroffen.

## 5. Statusvariablen

   Die Statusvariablen werden je nach Funktion und Fähigkeiten der Gruppe dynamisch erstellt. Exposes und Payload-Daten bestimmen Typ, Aktion und Standarddarstellung. Bereits vorhandene Benutzeranpassungen an Darstellung oder Profil bleiben erhalten.

## 6. PHP-Funktionsreferenz

`InstanzId` ist die Gruppeninstanz. `RequestAction` erhält die ID der Variablen und führt deren hinterlegte Aktion aus. `Z2M_WriteValue*` ruft die Modulaktion direkt auf und umgeht eine eigene Variablenaktion. Nach Rückkehr der Modulaktion liefert die Funktion auch dann `true`, wenn kein MQTT-Befehl gesendet wurde.

`Z2M_ReadValue`, `Z2M_SendGetCommand`, `Z2M_SendSetCommand`, `Z2M_Command` und `Z2M_CommandExt` melden mit `true` die lokale Übergabe an MQTT. Eine Sperre oder ein erkannter Sendefehler ergibt `false`. `Z2M_SendGetCommand` liefert auch dann `false`, wenn keine ungefilterte Eigenschaft mit GET-Zugriff vorhanden ist. Werte kommen über Zustandsmeldungen. Die Rückgabe lässt offen, welche Gruppenmitglieder den Befehl ausgeführt haben.

Gruppen verwenden den klassischen Weg über `<Gruppe>/get` und `<Gruppe>/set`. Nur [Geräteinstanzen](../Device/README.md#bestätigte-gerätebefehle) unterstützen `Z2M_RequestGet` und `Z2M_RequestSet`. An einer Gruppe lehnt `Z2M_Command` die relativen Pfade `request/get` und `request/set` mit `false` ab. Für Gruppennamen mit der Endung `/request` benötigen klassische Befehle und Szenen die [Freigabe der Bridge](../Bridge/README.md#befehlssitzung).

**Bei mehreren Bridges.** Prüfen Sie die [Zuordnung zum MQTT-Netz](../Bridge/README.md). Auf demselben Splitter zählen `home` und `home/` als dasselbe Basistopic. Passen mehrere Bridges, bleiben Schaltbefehle und die Übernahme neuer Zustandsmeldungen gesperrt.

Die Warnung im Formular zeigt die Gateway-ID, das Basistopic sowie Namen und IDs der betroffenen Bridges. Die Werte zeigen den letzten übernommenen Stand. Nach der Korrektur der Bridge-Zuordnung verschwindet die Warnung und die nächste gültige Meldung wird wieder verarbeitet.

**Nach einer Umbenennung.** Prüfen Sie die Gruppen-ID und aktualisieren Sie das Topic der bestehenden Instanz. Zeigen die letzten Bridge-Listen eine fehlende oder abweichende Zuordnung, sendet die Instanz keine Schaltbefehle und ignoriert fremde Zustandsmeldungen. Ohne Gruppenliste oder Gruppen-ID kann ein Wechsel des Empfängers unbemerkt bleiben. Bei `Z2M_CommandExt` bleiben ausdrücklich gewählte andere Ziele möglich. Ein entfallener Unterpfad darf dabei keinen Befehl an die gesamte übergeordnete Gruppe auslösen.

Bei überlappenden Zustandsmeldungen verarbeitet die Gruppeninstanz jede Meldung der Reihe nach. Eine Teilmeldung aktualisiert nur die enthaltenen Werte. Gleiche Werte können weiterhin „Bei Aktualisierung“ auslösen.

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

   Die Funktion sendet die angegebene Eigenschaft mit einer leeren Zeichenfolge an `/get`. Sie prüft weder die Exposes noch die Filterliste. Wählen Sie eine Eigenschaft, die das Ziel lesen kann.

   **Beispiel:**

   ```php
   Z2M_ReadValue(12345, 'state'); // Lese Status
   ```

---

### Z2M_SendGetCommand <!-- omit in toc -->

   ```php
   bool Z2M_SendGetCommand(int $InstanzId);
   ```

   Mit dieser Funktion wird eine Leseanfrage für alle laut Exposes lesbaren und nicht gefilterten Eigenschaften an die Gruppe gesendet.

   **Beispiel:**

   ```php
   Z2M_SendGetCommand(12345);
   ```

---

### Z2M_SendSetCommand <!-- omit in toc -->

   ```php
   bool Z2M_SendSetCommand(int $InstanzId, array $Payload);
   ```

   Mit dieser Funktion kann ein beliebiger Payload (Datensatz) an die Gruppe gesendet werden.

   **Beispiel:**

   ```php
   $Payload['brightness_step_onoff'] = 10;
   Z2M_SendSetCommand(12345, $Payload);
   ```

---

### Z2M_Command <!-- omit in toc -->

   ```php
   bool Z2M_Command(int $InstanzId, string $Topic, string $Value);
   ```

   Geben Sie einen Pfad relativ zum Gruppentopic an, zum Beispiel `set`. Beide freien Befehle erwarten ein JSON-Objekt oder JSON-Array als Text. Ungültiges JSON und skalare Werte ergeben `false`.

   **Beispiel:**

   ```php
   $Payload['brightness_step_onoff'] = 10;
   Z2M_Command(12345, 'set', json_encode($Payload));
   ```

   Der Befehl fordert die Gruppenmitglieder auf, die Helligkeit um den Rohwert 10 zu erhöhen und sich gegebenenfalls einzuschalten.

---

### Z2M_CommandExt <!-- omit in toc -->

   ```php
   bool Z2M_CommandExt(int $InstanzId, string $Topic, string $Value);
   ```

   Geben Sie das Topic einschließlich Ziel, aber ohne Basistopic an. Der Aufruf kann auch ein anderes Gerät ansprechen und wartet auf keine Antwort.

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

   Setzt eine Farbe mit Übergangszeit in Sekunden. Fehlt der Gruppe ein natives Farb-Expose, liefert die Funktion `false`.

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

**Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit 'Auf Wert schalten' angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.**

**Zusätzlich** gibt es Sonderfunktionen in Form von speziellen Aktionen, welche für die Zigbee2MQTT-Geräte und Gruppen Instanzen zur Verfügung stehen, wenn diese als Ziel einer Aktion ausgewählt wurden.

Die möglichen Aktionen werden anhand der Statusvariablen der Instanz angeboten, somit sind nicht alle Aktionen immer verfügbar.  
Über das `i` hinter einer Aktion kann eine Erklärung der Aktion angezeigt werden.
Hier als Beispiel das Schrittweise auf/abdimmen.  

![Aktionen](../Device/imgs/actions.png)  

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

Die Aktion **Szene abrufen** ist besonders für Gruppen sinnvoll: Zigbee2MQTT sendet dabei nur die Szenen-ID an die Gruppe und die beteiligten Geräte stellen den gespeicherten Zustand mit geringem Netzwerkverkehr wieder her. Die Szenen-ID muss zuvor in Zigbee2MQTT gespeichert worden sein.

## 8. Anhang

### 1. Changelog

[Changelog der Library](../CHANGELOG.md)

### 2. Spenden

Dieses Modul ist für die nicht kommerzielle Nutzung kostenlos, Schenkungen als Unterstützung für den Autor werden hier akzeptiert:

<a href="https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=EK4JRP87XLSHW" target="_blank"><img src="https://www.paypalobjects.com/de_DE/DE/i/btn/btn_donate_LG.gif" border="0" /></a> <a href="https://www.amazon.de/hz/wishlist/ls/3JVWED9SZMDPK?ref_=wl_share" target="_blank">Amazon Wunschzettel</a>

### 3. Lizenz

[CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)
