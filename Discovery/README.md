[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FBurki24%2FZigbee2MQTT%2Frefs%2Fheads%2FSymcon-9.1%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-zigbee2mqtt-v6-0-testing/144007)
[![Symcon Version](https://img.shields.io/badge/Symcon%20Version-9.1%3E-green)](https://www.symcon.de/de/service/dokumentation/einfuehrung/systemvoraussetzungen/versionenuebersicht/#version-91)
[![License](https://img.shields.io/badge/License-CC%20BY--NC--SA%204.0-green.svg)](https://creativecommons.org/licenses/by-nc-sa/4.0/)
[![Check Style](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/style.yml/badge.svg?branch=Symcon-9.1)](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/style.yml?query=branch%3ASymcon-9.1)
[![Run Tests](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/tests.yml/badge.svg?branch=Symcon-9.1)](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/tests.yml?query=branch%3ASymcon-9.1)

[Deutsch](README.md) | [English](README.en.md)

# Zigbee2MQTT-Discovery <!-- omit in toc -->

Mit dieser Instanz werden alle mit MQTT-Brokern(Servern) verbundenen Zigbee2MQTT Installationen erkannt.

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Voraussetzungen](#1-voraussetzungen)
- [2. Software-Installation](#2-software-installation)
- [3. Verwendung der Instanzen](#3-verwendung-der-instanzen)
  - [Zigbee2MQTT mit Docker einrichten](#zigbee2mqtt-mit-docker-einrichten)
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
- Für die automatische Erkennung eine laufende [Zigbee2MQTT](https://www.zigbee2mqtt.io)-Installation. Für eine Neuinstallation steht der Einrichtungsassistent zur Verfügung.
  
## 2. Software-Installation

- Dieses Modul ist Bestandteil der [Zigbee2MQTT-Library](../README.md#3-installation).  

## 3. Verwendung der Instanzen

 Beim Öffnen der Instanz wird der zuletzt bekannte Discovery-Stand sofort angezeigt. Ist der Cache älter als 60 Sekunden, wird im Hintergrund automatisch ein Suchlauf an den in Symcon eingerichteten MQTT-Clients und -Servern gestartet und das Formular anschließend aktualisiert. Über `Discovery aktualisieren` kann dieser Suchlauf jederzeit manuell angestoßen werden.
 Alternativ kann ein externer Broker manuell angegeben werden.  
![Übersicht Konfigurator](imgs/config1.png)
![Übersicht Konfigurator](imgs/config2.png)

Die Spalte **Gateway** zeigt die zugehörige Symcon-Instanz mit **MQTT 3.1.1** oder **MQTT 5** an. Die Discovery erkennt sowohl den eigenständigen MQTT5Klienten als auch den MQTT 5 Client aus dem früheren Mosquitto-Paket. Wenn der Client die Online-Meldungen bereitstellt, nutzt die Discovery dafür die bestehende Verbindung. Dazu muss eines seiner Abonnements `<Basistopic>/bridge/state` abdecken, beispielsweise `zigbee2mqtt/#` oder `+/bridge/state`. Beim Erstellen eines Konfigurators verwendet Symcon den Gateway-Typ aus der gewählten Zeile. Für ältere Gateways und die direkte Brokersuche steht weiterhin die Suche über MQTT 3.1.1 zur Verfügung.

Bei einem MQTT5Klienten mit lokaler Nachrichtenbeobachtung wertet die Discovery `+/bridge/state` selbst aus. Sie berücksichtigt Online- und Offline-Meldungen, leere Nutzdaten und Ablaufzeiten getrennt je Gateway. Unterstützt der Klient `MOSQ5_GetTopicObserverSnapshot`, liest die Discovery auch bereits lokal beobachtete Meldungen. Ein leerer Snapshot enthält keine aktive Bridge. Bei älteren Klienten oder wenn der Snapshot nicht verfügbar ist, verwendet die Discovery automatisch die bisherigen Schnittstellen einschließlich der veralteten Funktion `MOSQ5_GetZigbeeBridgeTopics`. Beide Module können in beliebiger Reihenfolge aktualisiert werden. Bestehende Verbindungen und Abonnements bleiben erhalten.

Beim manuellen Hinzufügen eines externen Brokers entscheidet der Anwender über das Schema der Broker-Adresse:

- `mqtt://` verwendet eine unverschlüsselte MQTT-Verbindung.
- `mqtts://` verwendet eine verschlüsselte TLS-Verbindung. Serverzertifikat und Hostname werden standardmäßig geprüft.

Bei TLS benötigt der Broker im sicheren Standardfall ein gültiges, vom Symcon-System als vertrauenswürdig erkanntes Zertifikat, dessen Name zum eingetragenen Host passt. Für lokale Broker mit selbstsignierten Zertifikaten können **TLS-Zertifikat prüfen** und **TLS-Hostnamen prüfen** bewusst deaktiviert werden. Die Verbindung bleibt dann verschlüsselt, die Identität des Brokers wird aber nicht mehr vollständig geprüft. Das sollte nur bei lokalen Brokern genutzt werden, denen ausdrücklich vertraut wird.

Die Discovery fällt nach einem TLS-Fehler niemals automatisch auf eine unverschlüsselte Verbindung zurück.

Benutzername und Passwort sind von dieser Auswahl unabhängig. Leere Zugangsdaten funktionieren bei Brokern, die anonymen Zugriff erlauben.

Die Zertifikatsprüfung betrifft ausschließlich die direkte Suche der Discovery an externen MQTT-Brokern. Bereits konfigurierte Zigbee2MQTT-Instanzen kommunizieren weiterhin über ihren vorhandenen Symcon-MQTT-Splitter.

Die Discovery erkennt vorhandene [Konfiguratoren](../Configurator/README.md) am MQTT-Gateway und Basistopic. Am selben Gateway gelten `home`, `/home` und `home/` als gleich. Groß- und Kleinschreibung und innere Schrägstriche bleiben relevant. Bei mehreren Treffern zeigt die Discovery die Namen und IDs an. Für dieses Ziel bietet sie weder eine Neuanlage noch einen Umzug an.

Mit **Erstellen** legen Sie einen fehlenden Konfigurator und bei einem externen Broker den benötigten MQTT-Client mit Client Socket an. Eine Bridge wird dabei nicht angelegt.

Über den Button `Konfigurieren` wird die weitere Konfiguration in der [Konfigurator](../Configurator/README.md)-Instanz fortgesetzt.  

Bei einem Umzug auf eine andere MQTT-Verbindung kann unter **Vorhandenen Konfigurator wiederverwenden (optional)** ein vorhandener Konfigurator mit gleichem Basistopic für ein gefundenes Ziel ausgewählt werden. Das gilt auch für Konfiguratoren ohne Verbindung. Die Liste bietet anschließend dessen Konfiguration für das gewählte Ziel an. Erst das bewusste Übernehmen dieser Konfiguration führt den Umzug aus; die Auswahl allein ändert keine Verbindung. Bereits passend verbundene Konfiguratoren bleiben ihrer MQTT-Verbindung zugeordnet. Bei mehreren möglichen Quellen oder Zielen muss die gewünschte Kombination ausdrücklich ausgewählt werden.

### Zigbee2MQTT mit Docker einrichten

Öffnen Sie in der Discovery **Docker-Konfiguration für Zigbee2MQTT vorbereiten**. Geben Sie die aus dem Container erreichbare MQTT-Broker-Adresse und ein einteiliges Basistopic wie `zigbee2mqtt` ein. Wählen Sie den Adaptertyp des Koordinators. Für USB verwenden Sie den Gerätepfad auf dem Linux-Docker-Host, vorzugsweise `/dev/serial/by-id/...`. Für einen Netzwerkkoordinator geben Sie eine Adresse wie `tcp://koordinator:6638` ein.

MQTT 3.1.1 ist voreingestellt. Wenn Ihr Broker MQTT 5 unterstützt, können Sie im Assistenten **MQTT 5 für Zigbee2MQTT verwenden** aktivieren. Dann enthält die exportierte `data/configuration.yaml` den Eintrag `mqtt.version: 5`. Das Symcon-Gateway wird separat konfiguriert.

Laden Sie `zigbee2mqtt-docker.zip` herunter und entpacken Sie die Dateien in einen neuen Ordner auf dem Docker-Host. Das ZIP enthält `compose.yaml` sowie `data/configuration.yaml` und ist frei von MQTT-Zugangsdaten.

Wenn Ihr Broker eine Anmeldung erfordert, legen Sie die MQTT-Zugangsdaten vor dem ersten Start auf dem Docker-Host in `data/secret.yaml` ab und verweisen Sie im Abschnitt `mqtt` der `data/configuration.yaml` darauf. [Zigbee2MQTT-Dokumentation zur MQTT-Konfiguration](https://www.zigbee2mqtt.io/guide/configuration/mqtt.html)

Führen Sie im neuen Ordner `docker compose up -d` aus. Zigbee2MQTT liest die fertige Konfiguration beim Start. Das Zigbee2MQTT-Frontend ist auf dem Docker-Host unter `http://127.0.0.1:8080` erreichbar. Sobald Zigbee2MQTT online ist, aktualisieren Sie die Discovery und erstellen den passenden Konfigurator.

## 4. Statusvariablen

Dieses Modul erzeugt keine Statusvariablen.  

## 5. PHP-Funktionsreferenz

Keine Funktionen verfügbar.  

## 6. Aktionen

Keine Aktionen verfügbar.

## 7. Anhang

### 1. Changelog

[Changelog der Library](../CHANGELOG.md)

### 2. Spenden

Dieses Modul ist für die nicht kommerzielle Nutzung kostenlos, Schenkungen als Unterstützung für den Autor werden hier akzeptiert:

<a href="https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=EK4JRP87XLSHW" target="_blank"><img src="https://www.paypalobjects.com/de_DE/DE/i/btn/btn_donate_LG.gif" border="0" /></a> <a href="https://www.amazon.de/hz/wishlist/ls/3JVWED9SZMDPK?ref_=wl_share" target="_blank">Amazon Wunschzettel</a>

### 3. Lizenz

[CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)
