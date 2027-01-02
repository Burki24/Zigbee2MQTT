[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FBurki24%2FZigbee2MQTT%2Frefs%2Fheads%2FSymcon-9.1%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-zigbee2mqtt-v6-0-testing/144007)
[![Symcon Version](https://img.shields.io/badge/Symcon%20Version-9.1%3E-green)](https://www.symcon.de/de/service/dokumentation/einfuehrung/systemvoraussetzungen/versionenuebersicht/#version-91)
[![License](https://img.shields.io/badge/License-CC%20BY--NC--SA%204.0-green.svg)](https://creativecommons.org/licenses/by-nc-sa/4.0/)
[![Check Style](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/style.yml/badge.svg?branch=Symcon-9.1)](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/style.yml?query=branch%3ASymcon-9.1)
[![Run Tests](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/tests.yml/badge.svg?branch=Symcon-9.1)](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/tests.yml?query=branch%3ASymcon-9.1)

[Deutsch](README.md) | [English](README.en.md)

# Zigbee2MQTT-Konfigurator <!-- omit in toc -->

Mit dieser Instanz werden die Geräte und Gruppen aus Zigbee2MQTT ausgelesen und können in Symcon als Instanz angelegt werden.

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Voraussetzungen](#1-voraussetzungen)
- [2. Software-Installation](#2-software-installation)
- [3. Verwendung der Instanzen](#3-verwendung-der-instanzen)
- [4. Statusvariablen](#4-statusvariablen)
- [5. PHP-Funktionsreferenz](#5-php-funktionsreferenz)
- [6. Aktionen](#6-aktionen)
- [7. Anhang](#7-anhang)
  - [1. Changelog](#1-changelog)
  - [2. Spenden](#2-spenden)
  - [3. Lizenz](#3-lizenz)

## 1. Voraussetzungen

- mindestens Symcon Version 9.1
- MQTT-Broker (interner MQTT-Server von Symcon oder externer z.B. Mosquitto)  
- installiertes und lauffähiges [zigbee2mqtt](https://www.zigbee2mqtt.io)  
  
## 2. Software-Installation

- Dieses Modul ist Bestandteil der [Zigbee2MQTT-Library](../README.md#3-installation).  

## 3. Verwendung der Instanzen

**Mehrdeutige MQTT-Namen.** Der Konfigurator zeigt betroffene Geräte und Gruppen aus Zigbee2MQTT sowie lokal konfigurierte Topics derselben Installation an. Beispielsweise kann Zigbee2MQTT den Befehl `Raum/request/set` an `Raum` statt an `Raum/request` richten. Vermeide deshalb die Endung `/request` und die Pfadsegmente `/set` und `/get`. Namen wie `Raum/request/Lampe`, `Raum/Request` oder `request` bleiben gültig.

Bei Kollisionen zeigt der Konfigurator beide Namen an. Ist beispielsweise `Raum` vergeben, überschneiden sich die Topics von `Raum/request`, `Raum/response` oder `Raum/availability` mit denen von `Raum`. Die [Bridge](../Bridge/README.md) prüft beide Richtungen, auch zwischen einer Gruppe und einem Gerät. Ohne passenden Gegenpart sind die Endungen `/response` und `/availability` allein kein Konflikt.

Bei der Zuordnung haben IEEE-Adresse und Gruppen-ID Vorrang. Ein neuer Teilnehmer mit dem alten Namen übernimmt keine bereits an eine andere Identität gebundene Instanz. Der Abgleich über das Topic bleibt für Instanzen ohne hinterlegte Kennung verfügbar. Prüfen Sie bei einem Namenswechsel die bestehende Instanz, bevor Sie eine weitere anlegen.

Beim Aktualisieren prüft der Konfigurator zuerst `bridge/request/options`. Nach erfolgreicher Antwort fragt er bei Bedarf `getDevicesLight` und `getGroups` über die Symcon Extension getrennt ab. Jede dieser Anfragen hat ein eigenes Zeitlimit von 5 Sekunden. Nur Antworten auf dem jeweils erwarteten Topic zählen. Antworten mit Retain-Flag oder einer fremden ID schließen die Anfrage nicht ab. Für ältere Antworten ohne ID gelten die [Zuordnungsregeln der Bridge](../Bridge/README.md#mqtt-bestätigungen-und-zeitlimits).

Für klassische Befehle und Szenen an bestehende Namen mit der Endung `/request` muss die passende Bridge in der [aktuellen Verbindung](../Bridge/README.md#befehlssitzung) sowohl `online` als auch eine stabile Zigbee2MQTT-Version bis einschließlich 2.14.4 ohne Retain-Flag erhalten haben. Nach einer Trennung sind beide Meldungen erneut erforderlich. Bei `2.14.4-dev`, 2.15.0 oder unbekannter Version bleiben diese klassischen Pfade gesperrt. [Geräteanfragen](../Device/README.md#bestätigte-gerätebefehle) sind nach erfolgreicher Probe möglich. Für Gruppen gibt es diesen Weg nicht. Eingebettete `/get`- oder `/set`-Segmente bleiben gesperrt.

Das Modul benennt nichts automatisch um. Ändere betroffene Namen bei Bedarf manuell in Zigbee2MQTT, aktualisiere die Listen und prüfe das Topic der vorhandenen Symcon-Instanz sowie Skripte und externe MQTT-Abonnements.

Der Konfigurator liest die von Zigbee2MQTT bereitgestellten Geräte und Gruppen aus und gleicht sie mit den vorhandenen Symcon-Instanzen ab. Voraussetzung ist eine passende [Bridge-Instanz](../Bridge/README.md) mit gleicher MQTT-Verbindung und gleichem MQTT-Basistopic.

Unter dem Basistopic zeigt der Konfigurator die passende Bridge mit Name und Instanz-ID an, auch bei inaktivem Gateway. Fehlt die Bridge oder passen mehrere, prüfen Sie zuerst Gateway und Basistopic der vorhandenen Instanzen. Der Konfigurator erstellt keine Bridge.

Nur wenn für dieses Netz noch keine Bridge vorhanden ist, legen Sie sie als eigene Instanz im Symcon-Objektbaum an. Installieren oder aktualisieren Sie anschließend in der Bridge-Konfiguration die [Symcon-Erweiterung in Zigbee2MQTT](../README.md).

Ist die Erweiterung verfügbar, werden die in Zigbee2MQTT bekannten Geräte und Gruppen sowie die dazugehörigen Symcon-Instanzen aufgelistet. Bereits vorhandene Geräte- und Gruppeninstanzen derselben MQTT-Verbindung und desselben Basistopics bleiben auch bei einer leeren Zigbee2MQTT-Geräteliste sichtbar.

![Konfigurator](imgs/configurator.png)  

Für eine kompaktere Standardansicht ist die Geräteliste geöffnet und die Gruppenliste zunächst eingeklappt. Der Screenshot zeigt beide Listen zur gemeinsamen Erklärung. Selten benötigte technische Gerätedetails wie Netzwerkadresse, Beschreibung und Energiequelle werden nicht als Standardspalten angezeigt; sie bleiben Bestandteil der von Zigbee2MQTT gelieferten Gerätedaten. Über **Aktualisieren** kann jede Liste neu aus den aktuellen Zigbee2MQTT- und Bridge-Daten aufgebaut werden.

| Nummer | Name                           | Beschreibung                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| :----: | ------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **1**  | **MQTT Base Topic**            | Das Topic unter welchem Zigbee2MQTT erreichbar ist. Werden mehrere Zigbee2MQTT Installationen am gleichen MQTT Broker (Server) betrieben, so muss pro Installation ein neues Base Topic genutzt werden.                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| **2**  | **Geräte**                     | Zeigt die in Zigbee2MQTT angelernten Geräte und die vorhandenen [Zigbee2MQTT-Geräteinstanzen](../Device/README.md) mit passendem MQTT-Splitter und Basistopic. |
| **3**  | **Gruppen**                    | Zeigt die Liste aller Gruppen, die in Zigbee2MQTT angelegt wurden. Bereits vorhandene [Zigbee2MQTT-Gruppen](../Group/README.md) werden nur zugeordnet, wenn MQTT-Basistopic und verbundener MQTT-Splitter zum Konfigurator passen.                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| **4**  | **Gateway konfigurieren**      | Unter diesem Punkt kann der verbundene MQTT-Splitter (Client oder Server) aufgerufen werden.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| **5**  | **Gateway ändern**             | Hier werden alle in Symcon vorhandenen MQTT-Splitter (Client und Server) angezeigt.<br>Und durch wählen eines Eintrag wird die Verbindung zu einem anderen Splitter ausgewählt.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| **6**  | **Erstelle neue Instanzen in** | Hier kann eine Startkategorie aus dem Objektbaum ausgewählt werden, unter welcher neue Instanzen angelegt werden.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| **7**  | **Topic**                      | Gibt den in Zigbee2MQTT (Z2M) angegebenen Namen an. <br> **WICHTIG: MQTT unterstützt eine Ordnerstruktur bei Topics. Ein Schrägstrich (`/`) im Zigbee2MQTT-Namen trennt die einzelnen Ebenen. Beispiel: `Etage/Raum/Sparte/Gerätename`.**<br>![MQTT Struktur](imgs/mqtt_struktur.png)<br>Der Konfigurator zeigt diese Ordnerstruktur an und erstellt Instanzen in entsprechenden Kategorien unterhalb der in **6** angegebenen Kategorie. Verwenden Sie eindeutige Namen und vermeiden Sie leere Pfadsegmente oder einen abschließenden `/`. |
| **8**  | **Name**                       | Bei vorhandenen Instanzen zeigt der Konfigurator den Instanznamen an. Für neue Instanzen verwendet er den letzten Teil des Topics.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| **9**  | **Zeileneintrag**              | Jede Zeile stellt entweder einen Ordner der Topic-Struktur, ein Gerät oder eine Gruppe dar. Die verschiedenen Farben und Bedeutungen entsprechen dem [Symcon-Standard aller Konfiguratoren](https://www.symcon.de/de/service/dokumentation/grundlagen/instanzen/konfiguratoren/).                                                                                                                                                                                                                                                                                                                                                                                         |
| **10** | **Erstellen/Konfigurieren**     | Erstellt die ausgewählte oder alle noch fehlenden Instanzen. Bei einer bereits vorhandenen Instanz öffnet **Konfigurieren** deren Instanzkonfiguration.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |

Weitere allgemeine Hinweise zu Konfiguratoren sind der [Symcon Dokumentation](https://www.symcon.de/de/service/dokumentation/grundlagen/instanzen/konfiguratoren/) zu entnehmen.

### Aktualisieren der Listen

Das Formular zeigt sofort die zuletzt verfügbaren Daten der passenden Bridge und die lokalen Instanzen. Es prüft die Verbindung im Hintergrund und lädt fehlende oder mehr als 60 Sekunden alte Listen über die Extension nach. Die Statuszeile zeigt, ob die Aktualisierung noch läuft oder eine Antwort fehlt.

Die Gerätesuche der Konsole kann diese Prüfung auch bei geöffnetem Konfigurator auslösen. Der Konfigurator aktualisiert die betroffenen Felder im geöffneten Formular. Bleiben die Einträge und die Möglichkeiten zur Neuanlage gleich, bleiben Filter und Scrollposition in der jeweiligen Tabelle erhalten.

Mit **Listen aktualisieren** fordern Sie beide Listen erneut an, etwa nach dem Umbenennen eines Geräts. Bei einer fehlgeschlagenen Verbindung oder einer veralteten Liste bleiben vorhandene Zuordnungen sichtbar. Die Neuanlage aus betroffenen Einträgen ist erst mit aktuellen Daten möglich.

### Trennung mehrerer Zigbee2MQTT-Installationen

Jeder Konfigurator verwaltet und zeigt ausschließlich Geräte- und Gruppeninstanzen an, die mit demselben MQTT-Splitter und MQTT-Basistopic verbunden sind. Dadurch können mehrere Zigbee2MQTT-Installationen und MQTT-Verbindungen sauber voneinander getrennt betrieben werden.

Existiert ein Gerät oder eine Gruppe im aktuellen Zigbee2MQTT-Netz, aber nur als Symcon-Instanz an einem anderen MQTT-Splitter, wird für den aktuellen Konfigurator eine eigene passende Instanz zur Erstellung angeboten. Eine versehentlich falsch verbundene Instanz muss der Anwender über die regulären Symcon-Funktionen prüfen und korrigieren.

### Typische Hinweise und Fehlermeldungen

- **Instanz hat keinen aktiven Parent**: Der Konfigurator ist noch nicht mit einem aktiven MQTT-Splitter verbunden. Öffnen Sie über **Gateway konfigurieren** oder **Gateway ändern** die passende MQTT-Verbindung.
- **Zigbee2MQTT hat keine Gerätedaten geliefert**: Prüfen Sie in der separat eingerichteten Bridge-Instanz, ob die Symcon-Erweiterung installiert und aktuell ist.
- **Zigbee2MQTT antwortet nicht**: Zigbee2MQTT, der MQTT-Broker oder das MQTT-Basistopic ist nicht erreichbar. Prüfen Sie Dienst, Broker-Verbindung, Basistopic und die Bridge-Konfiguration.
- **Gerät oder Gruppe erscheint erneut als neu**: Prüfen Sie, ob die vorhandene Instanz mit demselben MQTT-Splitter und demselben MQTT-Basistopic verbunden ist. Instanzen anderer Zigbee2MQTT-Installationen werden bewusst nicht zugeordnet.

## 4. Statusvariablen

Dieses Modul erzeugt keine Statusvariablen.  

## 5. PHP-Funktionsreferenz

Der Konfigurator stellt keine für Anwenderskripte vorgesehene PHP-Funktionsreferenz bereit. Die Bedienung erfolgt über das Konfigurationsformular und den regulären Symcon-Konfigurator.

## 6. Aktionen

Es sind keine extern aufzurufenden Aktionen vorgesehen. Formularschaltflächen wie **Aktualisieren** dienen ausschließlich der Bedienung innerhalb der Instanzkonfiguration.

## 7. Anhang

### 1. Changelog

[Changelog der Library](../CHANGELOG.md)

### 2. Spenden

Dieses Modul ist für die nicht kommerzielle Nutzung kostenlos, Schenkungen als Unterstützung für den Autor werden hier akzeptiert:

<a href="https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=EK4JRP87XLSHW" target="_blank"><img src="https://www.paypalobjects.com/de_DE/DE/i/btn/btn_donate_LG.gif" border="0" /></a> <a href="https://www.amazon.de/hz/wishlist/ls/3JVWED9SZMDPK?ref_=wl_share" target="_blank">Amazon Wunschzettel</a>

### 3. Lizenz

[CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)
