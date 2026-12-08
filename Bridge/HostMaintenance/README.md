# Native Zigbee2MQTT-Hostwartung

[English](README.en.md)

Der Wartungsdienst läuft neben Zigbee2MQTT auf einem Linux-Host mit systemd. Symcon erreicht ihn über den MQTT-Broker der jeweiligen Bridge. Eine Installation auf mehreren Hosts verwendet pro Host ein eigenes MQTT-Basistopic und einen eigenen Wartungsschlüssel.

## Einrichten

1. Prüfe am Zigbee2MQTT-Host mit `systemctl show -p User -p WorkingDirectory zigbee2mqtt.service`, unter welchem Benutzer und in welchem Verzeichnis die Anwendung läuft. Der Dienst muss unter einem Benutzer ohne Root-Rechte laufen. Die übergeordneten Verzeichnisse der Anwendung und eines externen Datenverzeichnisses müssen unter Root-Kontrolle stehen.
2. Kopiere das Verzeichnis `Bridge/HostMaintenance` auf den Zigbee2MQTT-Host. Kopiere `config.example.json` in eine lokale, private Datei und passe Dienstname, Anwendungs- und Datenverzeichnis, Basistopic und MQTT-Verbindung an. Bei einer nativen Installation liegt der Datenordner üblicherweise unter `data` im Anwendungsverzeichnis oder an dem über `ZIGBEE2MQTT_DATA` gesetzten Pfad. `nodeBinDirectory` verweist auf Node.js und Corepack für den Build. Das Verzeichnis liegt außerhalb von Anwendung und Daten.
3. Führe im kopierten Verzeichnis auf dem Host `sudo bash install.sh /pfad/zur/maintenance-config.json` aus. Der Host benötigt systemweit Node.js ab 22 und npm für den Wartungsdienst sowie Git, Python 3, Corepack und die Build-Voraussetzungen der gewünschten Zigbee2MQTT-Version.
4. Öffne in der zugehörigen Symcon-Bridge **Erweiterte Administration → Zigbee2MQTT-Wartung → Wartung des nativen Linux-Hosts** und wähle **Zigbee2MQTT-Host prüfen**. Gib den auf diesem Host erzeugten Schlüssel ein und klicke auf **Status abfragen**. Version und Dienststatus erscheinen im geöffneten Dialog. Wiederhole die Einrichtung mit den passenden Werten für jeden Pi.

Mit **Wartungsschlüssel für diese Bridge speichern** kannst du den Schlüssel nach einer verifizierten Antwort hinterlegen. Lass bei späteren Statusabfragen das Schlüsselfeld leer. Die Assistenten für Updates, Kanalwechsel und Wiederherstellung zeigen an, wenn sie den gespeicherten Schlüssel verwenden. Dann genügt **Weiter**. Symcon verwendet den Schlüssel für das zugehörige MQTT-Gateway und Basistopic. Der Schlüssel liegt als Attribut der Bridge in Symcon und kann in Backups im Klartext enthalten sein. Über **Gespeicherten Wartungsschlüssel löschen** entfernst du ihn aus der Bridge.

Die MQTT-Einstellung `version: 3` verwendet MQTT 3.1.1. Mit `version: 5` nutzt der Wartungsdienst MQTT 5. Für TLS verwende `mqtts://`. Optionale Dateien für `ca`, `cert` und `key` können in der MQTT-Konfiguration angegeben werden. Relative Pfade beziehen sich auf `/etc/symcon-z2m-maintenance`. Der Benutzer des Wartungsdienstes braucht Leserechte auf diese Dateien. Die MQTT-Zugangsdaten des Wartungsdienstes liegen auf dem Host.

Bei MQTT-Zugriffsregeln benötigt der Wartungsdienst Lesezugriff auf `<Basistopic>/bridge/info`, `<Basistopic>/bridge/state` und `<Basistopic>/bridge/symcon-native-update/request/+` sowie Schreibzugriff auf `<Basistopic>/bridge/symcon-native-update/response/+`. Die Symcon-Verbindung braucht Schreibzugriff auf die Anfragen und Lesezugriff auf die Antworten. Die Wartungsrechner verwenden synchronisierte Uhren, damit abgelaufene Aufträge erkannt werden.

## Wartung

- **Stable-Update** prüft die neueste offizielle Stable-Version.
- **Auf Dev wechseln** setzt eine laufende Stable-Installation voraus. Der Assistent zeigt vor der Bestätigung den genauen Dev-Commit. Der Host bewahrt die Stable-Anwendung und ihre Daten auf.
- **Stable wiederherstellen** setzt die Anwendung und den gesicherten Datenstand zurück. Änderungen aus der Dev-Zeit werden separat gesichert.

Vor jedem Wechsel zeigt die Bridge das Basistopic und den Zielstand an. Der Host baut neue Versionen vor der Unterbrechung und meldet Erfolg, sobald die erwartete Version frisch über MQTT als online gemeldet wurde. Schlägt der Start fehl, stellt der Dienst die vorige Anwendung und ihre Daten wieder her. Eine unterbrochene Dateiumstellung wird beim nächsten Wartungsauftrag zuerst zurückgerollt. Host und Broker müssen für die Fernwartung erreichbar sein.

Die Sicherungen liegen im Verzeichnis `.<Anwendungsverzeichnis>-symcon-maintenance` neben der Anwendung. Plane dort und im Datenverzeichnis Platz für eine weitere Installation und eine Datenkopie ein. Zigbee2MQTT läuft während der Einrichtung des Wartungsdienstes weiter. Status und Fehler stehen in `journalctl -u symcon-z2m-maintenance.service -u 'symcon-z2m-worker@*'`. [Offizielle Linux-Installationsanleitung](https://www.zigbee2mqtt.io/guide/installation/01_linux.html)
