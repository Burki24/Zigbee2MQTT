# Native Zigbee2MQTT-Hostwartung

[English](README.en.md)

Der Wartungsdienst läuft neben Zigbee2MQTT auf einem Linux-Host mit systemd. Symcon erreicht ihn über den MQTT-Broker der jeweiligen Bridge. Eine Installation auf mehreren Hosts verwendet pro Host ein eigenes MQTT-Basistopic und einen eigenen Wartungsschlüssel.

## Einrichten

Für die geführte Ersteinrichtung öffne **Bridge → Erweiterte Administration → Zigbee2MQTT-Wartung → Wartung einrichten**. Wähle **Natives Linux / Debian-LXC (systemd)** oder **Docker Compose** und öffne die Konsole des Systems, auf dem Zigbee2MQTT läuft.

- **HTTPS-Einmal-Befehl:** Trage die vom Zigbee2MQTT-Host aus erreichbare HTTPS-Adresse von Symcon ein, etwa `https://symcon.example:3777`. Wähle **HTTPS-Einmal-Befehl erzeugen**, kopiere den gesamten Befehl in die Konsole und bestätige mit Enter. Der Download benötigt `curl` und ein vom Host als vertrauenswürdig erkanntes Zertifikat. Er ist einmal möglich und läuft nach fünf Minuten ab. Bei einer unterbrochenen Übertragung kannst du einen neuen Befehl erzeugen.
- **Einfügeblock ohne HTTPS:** Wähle **Einfügeblock ohne HTTPS erzeugen**. Starte in der Konsole `bash --noprofile --norc +o history`, damit der Kopplungsschlüssel aus dem Block nicht im Befehlsverlauf landet. Kopiere den gesamten Block in diese Shell und bestätige mit Enter. Nach Abschluss kannst du die Shell mit `exit` verlassen.
- **Datei herunterladen:** Kopiere `symcon-z2m-setup.sh` in das System, auf dem Zigbee2MQTT läuft, und starte die Datei mit `bash ./symcon-z2m-setup.sh`.

Der Installer verwendet das Basistopic der ausgewählten Bridge. Broker-Zugangsdaten werden vor Ort ermittelt oder abgefragt.

- **Systemd:** Der Installer richtet den vorhandenen Wartungsdienst mit Administratorrechten ein. Er liest die üblichen Einstellungen aus der Zigbee2MQTT-Konfiguration und fragt bei Bedarf nach abweichenden Angaben. Pro Host kann aktuell eine native Installation auf diese Weise verwaltet werden.
- **Debian-LXC unter Proxmox:** Öffne die Konsole des Containers mit Zigbee2MQTT und starte die Installationsdatei dort. Der Installer erkennt auch die Standardinstallation der Proxmox Community Scripts unter `/opt/zigbee2mqtt`. Läuft sie als `root`, bittet er um Bestätigung, legt ein eigenes Dienstkonto an und startet Zigbee2MQTT damit neu. Dafür muss Zigbee2MQTT vorher laufen. Nach der Umstellung wartet der Installer auf eine neue MQTT-Online-Meldung. Bei einem Fehler stellt er die ursprüngliche Installation und Dienstkonfiguration wieder her und startet den bisherigen Dienst. Der Installer benötigt vorübergehend Platz für eine Kopie von Anwendung und Daten. Ein im Container eingebundener USB-Koordinator muss für das neue Konto über die Gruppe `dialout` erreichbar sein.
- **Docker Compose:** Der Installer sucht laufende Zigbee2MQTT-Compose-Dienste mit passendem Basistopic. Er startet einen separaten Begleitcontainer in den vorhandenen Anwendungsnetzen. Dort stehen Hoststatus und die Zigbee2MQTT-Datensicherung über die Bridge zur Verfügung. Container-Images und deren Wiederherstellung werden weiter in Docker Compose verwaltet.

Die Bridge legt ihren Kopplungsschlüssel in den Installer. Nach der Installation klicke in **Verbinden und prüfen** auf **Weiter**. Symcon speichert den Schlüssel erst nach einer gültigen signierten Antwort. Beide Befehle entfernen die temporäre Datei selbst. Lösche eine manuell heruntergeladene Installationsdatei nach der Einrichtung. Ist die Bridge bereits gekoppelt oder wurde die Installationsdatei bereits ausgeführt, lässt sich die Installationsseite über **Der Wartungsdienst ist bereits installiert** überspringen. Beim Verbinden eines älteren Dienstes mit einer neuen Bridge fordert der Installer eine ausdrückliche Bestätigung, bevor er die bisherige Kopplung ersetzt.

### Native Installation mit einer vorhandenen Konfigurationsdatei

1. Prüfe am Zigbee2MQTT-Host mit `systemctl show -p User -p WorkingDirectory zigbee2mqtt.service`, unter welchem Benutzer und in welchem Verzeichnis die Anwendung läuft. Der Dienst muss unter einem Benutzer ohne Root-Rechte laufen. Die übergeordneten Verzeichnisse der Anwendung und eines externen Datenverzeichnisses müssen unter Root-Kontrolle stehen.
2. Kopiere das Verzeichnis `Bridge/HostMaintenance` auf den Zigbee2MQTT-Host. Kopiere `config.example.json` in eine lokale, private Datei und passe Dienstname, Anwendungs- und Datenverzeichnis, Basistopic und MQTT-Verbindung an. Bei einer nativen Installation liegt der Datenordner üblicherweise unter `data` im Anwendungsverzeichnis oder an dem über `ZIGBEE2MQTT_DATA` gesetzten Pfad. `nodeBinDirectory` verweist auf Node.js und Corepack für den Build. Das Verzeichnis liegt außerhalb von Anwendung und Daten.
3. Führe im kopierten Verzeichnis auf dem Host `sudo bash install.sh /pfad/zur/maintenance-config.json` aus. Der Host benötigt systemweit Node.js ab 22 und npm für den Wartungsdienst sowie Git, Python 3, Corepack und die Build-Voraussetzungen der gewünschten Zigbee2MQTT-Version.
4. Öffne in der zugehörigen Symcon-Bridge **Erweiterte Administration → Zigbee2MQTT-Wartung → Wartung des nativen Linux-Hosts** und wähle **Zigbee2MQTT-Host prüfen**. Gib den auf diesem Host erzeugten Schlüssel ein und klicke auf **Status abfragen**. Version und Dienststatus erscheinen im geöffneten Dialog. Wiederhole die Einrichtung mit den passenden Werten für jeden Pi.

Für Dev-Updates aktualisierst du die Symcon-Modulbibliothek und den Wartungsdienst auf dem Zigbee2MQTT-Host. Führe dort im aktuellen Verzeichnis `Bridge/HostMaintenance` den Befehl `sudo bash install.sh /etc/symcon-z2m-maintenance/config.json` aus. Der Installer verwendet die vorhandene Konfiguration und den Wartungsschlüssel weiter.

Mit **Wartungsschlüssel für diese Bridge speichern** kannst du den Schlüssel nach einer verifizierten Antwort hinterlegen. Lass bei späteren Statusabfragen das Schlüsselfeld leer. Die Assistenten für Updates, Kanalwechsel und Wiederherstellung zeigen an, wenn sie den gespeicherten Schlüssel verwenden. Dann genügt **Weiter**. Symcon verwendet den Schlüssel für das zugehörige MQTT-Gateway und Basistopic. Der Schlüssel liegt als Attribut der Bridge in Symcon und kann in Backups im Klartext enthalten sein. Über **Gespeicherten Wartungsschlüssel löschen** entfernst du ihn aus der Bridge.

Die MQTT-Einstellung `version: 3` verwendet MQTT 3.1.1. Mit `version: 5` nutzt der Wartungsdienst MQTT 5. Für TLS verwende `mqtts://`. Optionale Dateien für `ca`, `cert` und `key` können in der MQTT-Konfiguration angegeben werden. Relative Pfade beziehen sich auf `/etc/symcon-z2m-maintenance`. Der Benutzer des Wartungsdienstes braucht Leserechte auf diese Dateien. Die MQTT-Zugangsdaten des Wartungsdienstes liegen auf dem Host.

Bei MQTT-Zugriffsregeln benötigt der Wartungsdienst Lesezugriff auf `<Basistopic>/bridge/info`, `<Basistopic>/bridge/state` und `<Basistopic>/bridge/symcon-native-update/request/+` sowie Schreibzugriff auf `<Basistopic>/bridge/symcon-native-update/response/+`. Die Symcon-Verbindung braucht Schreibzugriff auf die Anfragen und Lesezugriff auf die Antworten. Die Wartungsrechner verwenden synchronisierte Uhren, damit abgelaufene Aufträge erkannt werden.

## Wartung

- **Stable-Update** prüft die neueste offizielle Stable-Version. Schlägt der Start fehl, stellt der Host den bisherigen lokalen Stand und seine Daten wieder her.
- **Auf natives Dev-Update prüfen oder auf Dev wechseln** ermittelt den neuesten Dev-Commit für eine laufende Stable- oder Dev-Installation. Beim Wechsel von Stable auf Dev sichert der Host die Stable-Anwendung und ihre Daten. Bei einem Dev-Update bleibt eine vorhandene Stable-Sicherung für die spätere Wiederherstellung erhalten.
- **Bei einem fehlgeschlagenen Dev-Update** stellt der Host den unmittelbar vorherigen lokalen Dev-Stand samt Daten wieder her. Der Worker legt diese Sicherung vor dem Wechsel an. Sie funktioniert auch bei Installationen, die bereits auf Dev liefen und keine Stable-Sicherung haben.
- **Stable wiederherstellen** setzt die Anwendung und den gesicherten Datenstand zurück. Änderungen aus der Dev-Zeit werden separat gesichert.

Vor jedem Wechsel zeigt die Bridge das Basistopic und den Zielstand an. Der Host baut neue Versionen vor der Unterbrechung und meldet Erfolg nach einer frischen MQTT-Online-Meldung mit der erwarteten Version. Bei Dev wird zusätzlich der bestätigte Commit geprüft. Eine unterbrochene Dateiumstellung wird beim nächsten Wartungsauftrag zuerst zurückgerollt. Host und Broker müssen für die Fernwartung erreichbar sein.

Die Sicherungen liegen im Verzeichnis `.<Anwendungsverzeichnis>-symcon-maintenance` neben der Anwendung. Plane dort und im Datenverzeichnis Platz für eine weitere Installation und eine Datenkopie ein. Zigbee2MQTT läuft während der Einrichtung des Wartungsdienstes weiter. Status und Fehler stehen in `journalctl -u symcon-z2m-maintenance.service -u 'symcon-z2m-worker@*'`. [Offizielle Linux-Installationsanleitung](https://www.zigbee2mqtt.io/guide/installation/01_linux.html)

## Wartungsdienst über die Bridge aktualisieren

Richte die Update-Funktion einmal direkt auf dem Linux-Host mit dem aktuellen Installer ein. Bei einem bereits eingerichteten Host verwendest du `sudo bash install.sh /etc/symcon-z2m-maintenance/config.json`. Der Installer übernimmt die vorhandene Konfiguration und den Wartungsschlüssel.

Öffne danach **Auf Update des Wartungsdienstes prüfen**. Die Bridge zeigt den freigegebenen Commit aus `Burki24/Zigbee2MQTT` im Branch `Symcon-9.1_MQTT5` zur Bestätigung an. Der Worker prüft die Paketdateien, installiert die Abhängigkeiten aus der Lockdatei und startet ausschließlich den Wartungsdienst neu. Zigbee2MQTT läuft währenddessen weiter.

Die Rückmeldung erscheint unter der Schaltfläche. **Grün** bedeutet, dass der neue Wartungsdienst gestartet ist und seine MQTT-Themen wieder abonniert hat. Schlägt das fehl, startet der Worker die vorherige Dienstversion und meldet die Wiederherstellung. Die Meldung wird auf dem Host gespeichert und nach der Verbindung zur Bridge übertragen.
