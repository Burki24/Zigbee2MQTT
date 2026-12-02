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
  - [Zigbee2MQTT nativ mit systemd installieren](#zigbee2mqtt-nativ-mit-systemd-installieren)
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

Die Spalte **Gateway** zeigt die zugehörige Symcon-Instanz mit **MQTT 3.1.1** oder **MQTT 5** an. Ein aktueller MQTT 5 Client aus dem Mosquitto-Modul liefert die Online-Meldungen über seine bestehende Verbindung. Dazu muss eines seiner Abonnements `<Basistopic>/bridge/state` abdecken, beispielsweise `zigbee2mqtt/#` oder `+/bridge/state`. Beim Erstellen eines Konfigurators verwendet Symcon den Gateway-Typ aus der gewählten Zeile. Für ältere Gateways und die direkte Brokersuche steht weiterhin die Suche über MQTT 3.1.1 zur Verfügung.

Beim manuellen Hinzufügen eines externen Brokers entscheidet der Anwender über das Schema der Broker-Adresse:

- `mqtt://` verwendet eine unverschlüsselte MQTT-Verbindung.
- `mqtts://` verwendet eine verschlüsselte TLS-Verbindung. Serverzertifikat und Hostname werden standardmäßig geprüft.

Bei TLS benötigt der Broker im sicheren Standardfall ein gültiges, vom Symcon-System als vertrauenswürdig erkanntes Zertifikat, dessen Name zum eingetragenen Host passt. Für lokale Broker mit selbstsignierten Zertifikaten können **TLS-Zertifikat prüfen** und **TLS-Hostnamen prüfen** bewusst deaktiviert werden. Die Verbindung bleibt dann verschlüsselt, die Identität des Brokers wird aber nicht mehr vollständig geprüft. Das sollte nur bei lokalen Brokern genutzt werden, denen ausdrücklich vertraut wird.

Die Discovery fällt nach einem TLS-Fehler niemals automatisch auf eine unverschlüsselte Verbindung zurück.

Benutzername und Passwort sind von dieser Auswahl unabhängig. Leere Zugangsdaten funktionieren bei Brokern, die anonymen Zugriff erlauben.

Die Zertifikatsprüfung betrifft ausschließlich die direkte Suche der Discovery an externen MQTT-Brokern. Bereits konfigurierte Zigbee2MQTT-Instanzen kommunizieren weiterhin über ihren vorhandenen Symcon-MQTT-Splitter.

Wird eine Zeile selektiert und die Schaltfläche `Erstellen` betätigt, so wird automatisch eine [Konfigurator](../Configurator/README.md)-Instanz, und bei Angabe eines externen Brokern auch der benötigten MQTT-Client mit  Client Socket, in Symcon angelegt.  

Über den Button `Konfigurieren` wird die weitere Konfiguration in der [Konfigurator](../Configurator/README.md)-Instanz fortgesetzt.  

Bei einem Umzug auf eine andere MQTT-Verbindung kann unter **Vorhandenen Konfigurator wiederverwenden (optional)** ein vorhandener Konfigurator mit gleichem Basistopic für ein gefundenes Ziel ausgewählt werden. Das gilt auch für Konfiguratoren ohne Verbindung. Die Liste bietet anschließend dessen Konfiguration für das gewählte Ziel an. Erst das bewusste Übernehmen dieser Konfiguration führt den Umzug aus; die Auswahl allein ändert keine Verbindung. Bereits passend verbundene Konfiguratoren bleiben ihrer MQTT-Verbindung zugeordnet. Bei mehreren möglichen Quellen oder Zielen muss die gewünschte Kombination ausdrücklich ausgewählt werden.

### Zigbee2MQTT mit Docker einrichten

Öffnen Sie in der Discovery **Zigbee2MQTT einrichten** und wählen Sie **Docker**. Geben Sie die aus dem Container erreichbare MQTT-Broker-Adresse, ein einteiliges Basistopic wie `zigbee2mqtt` und bei Bedarf die MQTT-Zugangsdaten für Zigbee2MQTT ein. Wählen Sie den Adaptertyp des Koordinators. Für USB verwenden Sie den Gerätepfad auf dem Linux-Docker-Host, vorzugsweise `/dev/serial/by-id/...`. Für einen Netzwerkkoordinator geben Sie eine Adresse wie `tcp://koordinator:6638` ein.

MQTT 3.1.1 ist bei beiden Installationsarten voreingestellt. Wenn Ihr Broker MQTT 5 unterstützt, können Sie im Assistenten **MQTT 5 für Zigbee2MQTT verwenden** aktivieren. Dann enthält die exportierte `data/configuration.yaml` den Eintrag `mqtt.version: 5`. Das Symcon-Gateway wird separat konfiguriert.

Laden Sie `zigbee2mqtt-docker.zip` herunter und entpacken Sie die Dateien in einen neuen Ordner auf dem Docker-Host. Das ZIP enthält `compose.yaml` sowie `data/configuration.yaml`. Wenn Sie Zugangsdaten angegeben haben, enthält es zusätzlich `data/secret.yaml` mit den Zugangsdaten im Klartext. Bewahren Sie das ZIP und die Datei vertraulich auf. Der Assistent speichert die Zugangsdaten nicht in Symcon.

Führen Sie im neuen Ordner `docker compose up -d` aus. Zigbee2MQTT liest die fertige Konfiguration beim Start. Das Zigbee2MQTT-Frontend ist auf dem Docker-Host unter `http://127.0.0.1:8080` erreichbar. Sobald Zigbee2MQTT online ist, aktualisieren Sie die Discovery und erstellen den passenden Konfigurator.

### Zigbee2MQTT nativ mit systemd installieren

Wählen Sie in **Zigbee2MQTT einrichten** die Installationsart **Nativ mit systemd (Debian oder Ubuntu)**. Sie benötigen einen Debian- oder Ubuntu-Host mit laufendem systemd, eine 64-Bit-CPU (amd64 oder arm64), Internetzugang für die Installation und einen erreichbaren MQTT-Broker. Geben Sie dessen Adresse, Basistopic, optionale Zugangsdaten sowie Ihren USB- oder Netzwerkkoordinator ein.

Entpacken Sie `zigbee2mqtt-native.zip` auf dem Linux-Host und führen Sie im entpackten Ordner `sudo bash install.sh` aus. Der Installer richtet Zigbee2MQTT 2.14.3 mit eigener Node.js-Laufzeit unter `/opt/zigbee2mqtt` ein und aktiviert den Dienst `zigbee2mqtt.service` für den Systemstart. Bestehende Installationen an den Zielpfaden werden geschützt. Zigbee2MQTT läuft unter dem Systembenutzer `zigbee2mqtt`. Die Konfiguration und die Betriebsdaten liegen unter `/var/lib/zigbee2mqtt`. MQTT-Zugangsdaten stehen bei Bedarf in `data/secret.yaml` im ZIP und nach der Installation in `/var/lib/zigbee2mqtt/secret.yaml`. Bewahren Sie das ZIP vertraulich auf.

Das Frontend ist lokal auf dem Linux-Host unter `http://127.0.0.1:8080` erreichbar. Mit `systemctl status zigbee2mqtt` prüfen Sie den Dienst. Bei Startproblemen zeigt `journalctl -u zigbee2mqtt -n 50` das Protokoll. Sobald Zigbee2MQTT online ist, aktualisieren Sie die Discovery.

Für Stable-Updates und den Wechsel zwischen Stable und Dev aus der [Bridge-Wartung](../Bridge/README.md#56-zigbee2mqtt-wartung) führen Sie im entpackten nativen ZIP `sudo bash enable-updates.sh` auf dem Linux-Host aus. Bei einem bereits eingerichteten Wartungsdienst führen Sie den Befehl aus dem aktuellen ZIP erneut aus. Der Befehl zeigt den Wartungsschlüssel zur Eingabe in Symcon an. Ein vorhandener Schlüssel wird weiterverwendet.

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
