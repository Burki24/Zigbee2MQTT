[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FBurki24%2FZigbee2MQTT%2Frefs%2Fheads%2FSymcon-9.1%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-zigbee2mqtt-v6-0-testing/144007)
[![Symcon Version](https://img.shields.io/badge/Symcon%20Version-9.1%3E-green)](https://www.symcon.de/de/service/dokumentation/einfuehrung/systemvoraussetzungen/versionenuebersicht/#version-91)
[![License](https://img.shields.io/badge/License-CC%20BY--NC--SA%204.0-green.svg)](https://creativecommons.org/licenses/by-nc-sa/4.0/)
[![Check Style](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/style.yml/badge.svg?branch=Symcon-9.1)](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/style.yml?query=branch%3ASymcon-9.1)
[![Run Tests](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/tests.yml/badge.svg?branch=Symcon-9.1)](https://github.com/Burki24/Zigbee2MQTT/actions/workflows/tests.yml?query=branch%3ASymcon-9.1)

[Deutsch](README.md) | [English](README.en.md)

# Zigbee2MQTT-Bridge  <!-- omit in toc -->

   Modul für alle Systemweiten Funktionen von Zigbee2MQTT

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Konfiguration](#4-konfiguration)
- [5. Bridge-Funktionen](#5-bridge-funktionen)
  - [5.1 Anlernen](#51-anlernen)
  - [5.2 Diagnose](#52-diagnose)
  - [5.3 Netzwerksicherheit](#53-netzwerksicherheit)
  - [5.4 OTA-Updates](#54-ota-updates)
  - [5.5 Variablen-Wartung](#55-variablen-wartung)
  - [5.6 Zigbee2MQTT-Wartung](#56-zigbee2mqtt-wartung)
    - [5.6.1 Backup](#561-backup)
    - [5.6.2 Install-Codes](#562-install-codes)
    - [5.6.3 Touchlink](#563-touchlink)
    - [5.6.4 Bridge-Expertenaktion](#564-bridge-expertenaktion)
- [6. Statusvariablen](#6-statusvariablen)
- [7. PHP-Funktionsreferenz](#7-php-funktionsreferenz)
- [8. Aktionen](#8-aktionen)
- [9. Anhang](#9-anhang)
  - [1. Changelog](#1-changelog)
  - [2. Spenden](#2-spenden)
  - [3. Lizenz](#3-lizenz)

## 1. Funktionsumfang

- Verfügbarkeit von Zigbee2MQTT in Symcon darstellen (Online-Variable)
- Verwaltung der für das Modul benötigten Extension in Zigbee2MQTT
- Systemweite Einstellungen in Zigbee2MQTT aus Symcon anpassen
- Netzwerkbeitritt aus Symcon steuern und darstellen
- Globale Zigbee2MQTT-Blocklist und -Passlist verwalten
- Diagnosebereich für Health Check, Coordinator Check, Bridge-Events, Warnungen/Fehler und auffällige Geräte
- Zentrale OTA-Verwaltung für Update-Prüfung, Planung, Start, Fortschritt und Abschlussmeldungen
- Kompakte Variablen-Wartungsübersicht zum Finden betroffener Geräte- und Gruppeninstanzen
- Zigbee2MQTT-Wartung für Zigbee2MQTT-Backup, Install-Code, Touchlink-Scan/Identify/Factory-Reset und gewarnte Bridge-Expertenaktionen
- Viele PHP-Funktionen um interne Zigbee2MQTT Funktionen auszuführen (Gruppen verwalten, Geräte umbenennen usw...)

## 2. Voraussetzungen

- mindestens Symcon Version 9.1
- MQTT-Broker (interner MQTT-Server von Symcon oder externer z.B. Mosquitto)
- installiertes und lauffähiges [zigbee2mqtt](https://www.zigbee2mqtt.io)

## 3. Software-Installation

- Dieses Modul ist Bestandteil der [Zigbee2MQTT-Library](../README.md#3-installation).

## 4. Konfiguration

Legen Sie die **Zigbee2MQTT Bridge** als eigene Instanz im Symcon-Objektbaum an. Wählen Sie denselben MQTT-Splitter und dasselbe Basistopic wie für die zugehörige Zigbee2MQTT-Installation aus.

![Konfiguration der Bridge](imgs/config.png)

| **Nummer** | **Bereich** | **Beschreibung** |
| ---------- | ----------- | ---------------- |
| **1** | **MQTT Base Topic** | Basistopic der zugehörigen Zigbee2MQTT-Installation. Ändern Sie es bei einer bestehenden Instanz nur, wenn auch Zigbee2MQTT ein anderes Basistopic verwendet. |
| **2** | **Symcon-Erweiterung** | Zeigt, ob die Symcon-Erweiterung in Zigbee2MQTT installiert und aktuell ist. Bei einer fehlenden oder veralteten Erweiterung kann sie über dieselbe Schaltfläche installiert beziehungsweise aktualisiert werden. |
| **3** | **last_seen-Einstellung** | Prüft, ob Zigbee2MQTT `last_seen` im benötigten Format `epoch` veröffentlicht. Ist die Einstellung nicht korrekt, kann sie über dieselbe Schaltfläche angepasst werden. |
| **4** | **Anlernen** | Öffnet den Netzwerkbeitritt für eine wählbare Dauer über das gesamte Netzwerk, den Coordinator oder einen bestimmten Router. |
| **5** | **Diagnose** | Enthält Health Check, Coordinator Check, Bridge-Ereignisse, Warnungen sowie Übersichten auffälliger oder nicht vollständig interviewter Geräte. |
| **6** | **OTA-Updates** | Verwaltet verfügbare, geplante und laufende Geräte-Firmwareupdates zentral. |
| **7** | **Erweiterte Administration** | Enthält die seltener benötigten Bereiche Netzwerksicherheit, Variablen-Wartung und Zigbee2MQTT-Wartung. |
| **8** | **Testcenter** | Direkte Prüfung und Bedienung der Bridge-Statusvariablen auf der obersten Formularebene. |

Die Bridge erkennt den MQTT 5 Client aus MQTT5Klient und aus dem früheren Mosquitto-Paket. Bestehende Verbindungen bleiben erhalten. Bereits gespeicherte Einstellungen für QoS und Ablaufzeit gelten auch für den eigenständigen Client.

**Zuordnung zum MQTT-Netz.** Verwenden Sie pro MQTT-Splitter und Basistopic eine Bridge. Beim Senden, beim Empfang und bei der Empfängerprüfung ignoriert das Modul äußere Schrägstriche in der Konfiguration. So verwenden `home`, `/home` und `home/` das Topic `home/Lampe/set`. Die gespeicherten Einstellungen bleiben erhalten. Groß- und Kleinschreibung und innere Schrägstriche bleiben relevant. Eingehende MQTT-Topics müssen genau passen.

Beim Ändern des Basistopics warnt die Bridge vor dem Speichern, wenn eine andere Bridge am aktuellen Gateway dieses Topic bereits verwendet. Beim Wechsel des Gateways erfolgt die Prüfung, sobald Symcon die neue Verbindung meldet. Die Vorschau sendet keine MQTT-Nachricht und ändert keine Zuordnung.

Passen mehrere Bridges zum selben Netz, sperrt das Modul Geräte- und Gruppenschaltbefehle, Szenen und Namensänderungen. Geräte und Gruppen übernehmen in diesem Fall keine neuen Zustandsmeldungen. Prüfen Sie die MQTT-Verbindung und das Basistopic jeder Bridge. Installationen ohne Bridge bleiben nutzbar. Ohne Bestandslisten ist der Schutz vor einer Neubelegung von Namen eingeschränkt.

**Warnung bei doppelter Zuordnung.** Die Formulare der betroffenen Bridges, Geräte und Gruppen zeigen die Gateway-ID, das Basistopic und alle passenden Bridges mit Namen und Instanz-ID. Die Bridge mit der kleinsten ID schreibt einmal pro Konflikt eine Warnung ins Meldungsfenster. Vergleichen Sie die Zuordnung mit Ihrer Zigbee2MQTT-Konfiguration und korrigieren Sie die falsch zugeordnete Bridge. Bestehende Geräte und Gruppen müssen Sie dafür nicht neu anlegen.

Im MQTT-Debug des Gateways können Sie eingehende Meldungen weiterhin prüfen. Die angezeigten Variablen behalten den letzten übernommenen Stand. Auch eine Aktualisierung mit demselben Wert könnte eine Automation auslösen. Sobald die Zuordnung eindeutig ist, verschwindet die Warnung automatisch. Die nächste gültige Meldung wird wieder verarbeitet. Während des Konflikts verworfene Meldungen werden nicht nachträglich eingespielt.

**Geräte- und Gruppenlisten.** Die Bridge prüft jede Meldung auf `bridge/devices` und `bridge/groups` vor der Übernahme. Bei fehlerhaftem JSON, einem Objekt wie `{}` oder einem unbrauchbaren Eintrag behält sie die letzte gültige Liste samt Empfangszeitpunkt. Das gilt auch für gespeicherte MQTT-Meldungen mit Retain-Flag. Eine leere Liste `[]` leert gezielt den jeweiligen Bestand.

Eine gespeicherte Meldung auf `bridge/devices` kann den Anfangsbestand liefern. Nach einer laufend empfangenen Geräteliste mit Interviewdaten oder einem expliziten `[]` ohne Retain-Flag ignoriert die Bridge auf derselben Verbindung weitere nicht leere Gerätelisten mit Retain-Flag. So kann ein erneutes Abonnement entfernte Endpunkte nicht wieder freigeben. Nach Wiederverbindung oder Wechsel des Basistopics ist die Initialisierung erneut möglich. Für ältere Listen ohne Interviewdaten bleibt das bisherige Verhalten erhalten.

Bis zur nächsten gültigen Meldung prüft das Modul die Empfänger von Automationsbefehlen weiterhin anhand des bisherigen Bestands. Eine inzwischen erfolgte Umbenennung oder Neubelegung kann dabei unerkannt bleiben. Prüfen Sie nach einer solchen Änderung die Zuordnung im Konfigurator. Verkürzte OTA-Listen ohne IEEE-Adressen können bekannte Gerätezuordnungen nicht ersetzen.

Die Bridge merkt sich im Arbeitsspeicher bis zu 512 Gerätezuordnungen und deren Verfügbarkeit aus den bereits empfangenen MQTT-Meldungen. Die Funktion arbeitet auch über die nativen MQTT-Gateways. Sie benötigt kein zusätzliches Abonnement. Nach einer Trennung, einem Wechsel des Basistopics oder einem Neustart füllen neue Meldungen den Speicher wieder. Solange die MQTT-Verbindung unterbrochen ist oder Zigbee2MQTT sich offline gemeldet hat, füllen Verfügbarkeitsmeldungen der Geräte diesen Speicher nicht wieder auf.

`Z2M_GetCachedAvailability($bridgeID, $gatewayID, $baseTopic, $deviceTopic, $ieee)` liefert bei passender Zuordnung `online` oder `offline`. Bei fehlenden oder widersprüchlichen Daten liefert die Funktion eine leere Zeichenfolge.

Weitere Skriptfunktionen lesen den lokalen Bestand der Bridge ohne MQTT-Anfrage.

| Aufruf | Rückgabe |
| --- | --- |
| `Z2M_GetConfiguratorSnapshot($bridgeID)` | JSON-Text mit `devices` und/oder `groups`, jeweils mit `received` und `list`, ohne Endpunktdaten. Eine fehlende Liste hat keinen Eintrag. Eine bestätigt leere Liste enthält `list: []`. Ohne Daten erhalten Sie `[]`. Bei einer gespeicherten Geräteliste enthält `devices.retained` optional den Wert `true`. |
| `Z2M_GetCachedBindingGroupName($bridgeID, $groupID)` | Gespeicherter Gruppenname zur ID oder eine leere Zeichenfolge. |
| `Z2M_GetReportedMQTTProtocol($bridgeID)` | Zuletzt von Zigbee2MQTT gemeldete Protokollstufe (`3`, `4` oder `5`), sonst `0`. Dies ist keine Online-Prüfung. |

### Befehlssitzung <!-- omit in toc -->

`Z2M_GetMQTTCommandSession($bridgeID, $gatewayID, $baseTopic)` liefert bei aktiver, passender MQTT-Verbindung ein Array mit `id`, `offline` und `legacy`. Sonst erhalten Sie `[]`. Die Sitzungskennung `id` kann anfangs leer sein und dient nur zum Vergleich innerhalb eines laufenden Vorgangs. `offline = false` kann auch „noch unbekannt“ bedeuten.

`Z2M_UsesLegacyCommandTopics($bridgeID, $gatewayID, $baseTopic)` liefert den Wert von `legacy`, sonst `false`. Für `true` muss die Bridge in der aktuellen Verbindung zwei Meldungen **ohne Retain-Flag** erhalten, in beliebiger Reihenfolge.

- `bridge/state` meldet `online`.
- `bridge/info` enthält eine stabile Zigbee2MQTT-Version bis einschließlich `2.14.4`. Ein vorangestelltes `v` ist zulässig. `2.14.4-dev` und Vorabversionen erfüllen die Bedingung nicht.

Eine Trennung, ein Wechsel des MQTT-Netzes, eine Offline-Meldung (auch mit Retain-Flag) oder ein leerer Payload auf einem dieser Topics hebt die Freigabe auf. Die gespeicherte Versionsanzeige genügt nicht. Bei einer neuen Versionsmeldung gilt die Versionsprüfung erneut.

Mit dieser Freigabe verwenden [Geräteanfragen](../Device/README.md#bestätigte-gerätebefehle) direkt klassische Topics. Für Namen mit der Endung `/request` ist sie auch bei klassischen Schaltbefehlen und Szenen erforderlich. Die Empfängerprüfung gilt weiterhin.

### MQTT-Namen und Befehlswege <!-- omit in toc -->

**Namen für Geräte und Gruppen.** `Z2M_CreateGroup`, `Z2M_RenameGroup` und `Z2M_RenameDevice` prüfen den neuen Namen vor dem Versand. Die Prüfung gilt auch für freie Befehle, deren Pfad auf `bridge/request/group/add`, `bridge/request/group/rename` oder `bridge/request/device/rename` führt. Bei einem ungültigen, reservierten oder belegten Namen liefern die Funktionen `false` und senden keine MQTT-Nachricht. Ein problematischer bisheriger Name darf zur Korrektur als Quelle angegeben werden.

Verwenden Sie einen nicht leeren Namen ohne führenden oder abschließenden Schrägstrich, Steuerzeichen, `+`, `#` oder rein numerisches Endsegment wie `/01`. Reserviert sind `bridge` und seine Unterpfade, `coordinator` in jeder Schreibweise sowie die Anfrage- und Antwortpfade der Symcon-Erweiterung. Die Pfadsegmente `/get` und `/set` und die Endung `/request` sind gesperrt. Die Prüfung berücksichtigt auch die Schreibweise ohne äußere Leerzeichen. Namen wie `Küche/1/Lampe` und `0` sind zulässig, sofern sie frei sind.

Die Prüfung nutzt die zuletzt bekannten Geräte und Gruppen derselben MQTT-Verbindung und desselben Basistopics. Fehlt eine der Listen, berücksichtigt das Modul dafür lokal konfigurierte Instanzen. Unbekannte oder zwischenzeitlich geänderte Einträge können der Prüfung entgehen. Prüfen Sie vor dem Umbenennen die [Hinweise im Konfigurator](../Configurator/README.md) und die betroffenen Automationen.

**Bestehende Kollisionen.** Sind sowohl `Raum` als auch `Raum/response` bekannt, erfordern klassische Schaltbefehle an `Raum/response` die [Freigabe für ältere Versionen](#befehlssitzung). Bei `Raum` und `Raum/availability` übernimmt das Modul auf dem gemeinsamen Topic weder die Verfügbarkeit für `Raum` noch `state`-Meldungen mit `online` oder `offline` als Schaltzustand von `Raum/availability`.

**Szenen und freie MQTT-Befehle.** Ist etwa `Raum/Lampe` entfallen und `Raum` eine bekannte Gruppe, blockiert die Bridge den Versand von `Raum/Lampe/set` an die Gruppe. Sie prüft dabei auch die lokal hinterlegten Zuordnungen für das angegebene Ziel. Nach einer Umbenennung müssen Sie die Namen in Szenenaufrufen und Skripten selbst anpassen.

**Skriptaufrufe.** Verwenden Sie für die Bridge die [Fachfunktionen](#7-php-funktionsreferenz) mit der Bridge-ID. Für einen freien Pfad verwenden Sie `Z2M_CommandExt($bridgeID, 'Raum/Lampe/get', '{"state":""}')`. Der Pfad beginnt unterhalb des Basistopics. Die Funktion erwartet ein JSON-Objekt oder JSON-Array als Text und meldet nur die lokale Übergabe an MQTT. Für einen Health-Check mit Ergebnis rufen Sie `Z2M_HealthCheck($bridgeID)` auf.

`Z2M_Command` benötigt ein konfiguriertes Geräte- oder Gruppentopic. Verwenden Sie dafür die [Geräteinstanz-ID](../Device/README.md#6-php-funktionsreferenz) oder [Gruppeninstanz-ID](../Group/README.md#6-php-funktionsreferenz). Die Bridge besitzt nur ein Basistopic.

### MQTT-Bestätigungen und Zeitlimits <!-- omit in toc -->

Bei einem verbundenen MQTT 5 Client können Sie in der Bridge **QoS für ausgehende MQTT-Befehle** auf 0, 1 oder 2 stellen. Die Einstellung gilt für die Bridge und alle zugehörigen Modulinstanzen mit demselben MQTT-Splitter und Basistopic. Der Standard ist QoS 0. Bei QoS 1 kann MQTT Nachrichten wiederholt zustellen. Die Broker-Bestätigung bei QoS 1 oder 2 betrifft ausschließlich die Veröffentlichung.

Mit **Ablaufzeit für MQTT-Befehle (0 = aus)** können Sie für dieselben ausgehenden Befehle und Anfragen eine Gültigkeitsdauer in Sekunden einstellen. Der MQTT-5-Broker verwirft wartende Nachrichten, wenn er die Zustellung innerhalb der Frist noch nicht begonnen hat. Bereits zugestellte Befehle werden weiter ausgeführt. Die Voreinstellung `0` sendet ohne Ablaufzeit. Die Einstellung ist bei einem verbundenen MQTT 5 Client verfügbar.

Bei Anfragen mit Wartezeit kann das Modul eine MQTT-5-Bestätigung der jeweiligen Veröffentlichung zuordnen, sofern der Client diese Funktion unterstützt. Eine Ablehnung durch den Broker kann die Wartezeit vorzeitig beenden. Auch eine erfolgreiche Broker-Bestätigung ersetzt keine Antwort von Zigbee2MQTT. Die MQTT-Ablaufzeit und die Wartezeit des Skripts sind unabhängig.

**Zuordnung von Antworten**

- Bei Anfragen mit Wartezeit zählt die erste gültige, fristgerecht gespeicherte Antwort auf dem erwarteten Antworttopic derselben Instanz, Verbindung und desselben Basistopics. Weitere Antworten ändern das Ergebnis nicht. Antworten mit Retain-Flag werden ignoriert.
- Nach einer Trennung, einem Neustart von Zigbee2MQTT oder einem Wechsel der gemeldeten Version können Antworten der alten Sitzung offene Bridge- und Extension-Anfragen nicht mehr abschließen. Nach einem Timeout gilt die kurze Sperre für mehrdeutige Antworten ohne ID auch bei erneuter Verbindung mit demselben Netz. Ein Timeout lässt offen, ob das Gerät den Befehl ausgeführt hat. Prüfen Sie vor einer Wiederholung von `TOGGLE` den aktuellen Zustand.
- Das Modul vergibt `transaction` selbst. Es akzeptiert die passende positive Ganzzahl oder deren dezimale Zeichenfolge ohne führende Nullen. Eine vorhandene falsche oder ungültige ID, auch `null`, darf nie durch einen Vergleich des Topics ersetzt werden. [Gerätetransaktionen](../Device/README.md#bestätigte-gerätebefehle) erfordern immer eine passende ID.
- Antworten auf `bridge/response/…` müssen den Status `ok` oder `error` tragen. Widersprüchliche Erfolgsmeldungen mit Fehlerangaben zählen nicht. Für die Symcon Extension gilt das jeweilige Antwortformat.
- Fehlt das Feld `transaction` vollständig, kann eine ältere Bridge- oder Extension-Antwort genau eine passende offene Anfrage abschließen. Bei mehreren passenden Anfragen entfällt diese Möglichkeit. Nach einem Timeout gilt auf demselben Antworttopic derselben Verbindung eine Schutzfrist von fünf Sekunden. In dieser Frist gestartete Folgeanfragen benötigen bis zum Abschluss eine ID. Andere Topics bleiben verfügbar. Später eintreffende Antworten ohne ID können nach Ablauf der Frist mit einer neuen Anfrage verwechselt werden.

**Versionsanzeige und Extension**

Das Formular zeigt die Zigbee2MQTT-Version sowie die installierte und die mitgelieferte Symcon-Extension-Version. Eine separate Statuszeile berücksichtigt den zuletzt gemeldeten Z2M-Zustand und die aktuelle MQTT-Verbindung. Sie aktualisiert sich auch im geöffneten Formular bei Verbindungsabbruch und Wiederverbindung und zeigt „Online“ beziehungsweise „Offline“ und weist bei Offline-Status auf den zuletzt gemeldeten Versionsstand hin. Verbindungswechsel verändern die Versionszeile nicht. Die Prüfung berücksichtigt die mitgelieferte Datei auch direkt nach einem Modulupdate. Starten Sie die Installation oder das Update ausdrücklich über **Symcon Erweiterung installieren oder updaten** oder per Skript mit `Z2M_InstallSymconExtension`.

Die Zeile darunter zeigt das MQTT-Protokoll des Symcon-Gateways und das von Zigbee2MQTT über `bridge/info` gemeldete Protokoll getrennt an. Bei einer unterbrochenen Verbindung wird die Zigbee2MQTT-Angabe als „zuletzt gemeldet“ gekennzeichnet. Nach einem Wechsel des Gateways oder Basistopics wartet die Anzeige auf einen Bericht für die neue Verbindung.

Mitgeliefert werden die Extension-Versionen `6.19` für Zigbee2MQTT 2.x und `6.12` für 1.x. Beide berücksichtigen dynamische Gerätefunktionen auch bei Gruppenabfragen. Wenn eine Gerätedefinition fehlt oder sich die Exposes eines Mitglieds nicht ermitteln lassen, wertet die Extension die übrigen Mitglieder weiter aus. Sie protokolliert das betroffene Gerät und berücksichtigt es bei der nächsten Abfrage erneut. Die OTA-Erkennung verwendet das Feld `ota` der Gerätedefinition und greift bei älteren Definitionen ohne dieses Feld auf `supports_ota` zurück. Nach dem manuell bestätigten Extension-Update können Sie die Geräte- beziehungsweise Gruppeninformationen erneut abfragen.

Bei einem laufenden oder fehlgeschlagenen Interview wartet man mit Änderungen an Bindings, Reporting und Gruppenmitgliedschaften bis zur erfolgreichen Aktualisierung des Gerätebestands. Die Bridge prüft explizite numerische Endpunkte vor dem Versand gegen die bestätigte Liste. Ein entfallener Endpunkt wird nicht automatisch ersetzt. Symbolische Namen können mehrere Aliase haben. Prüfen Sie deren Zuordnung nach einem Firmwarewechsel in Zigbee2MQTT.

Ab `6.11` zeigen die Geräteinstanz und die Netzwerkkarte für Z-Stack und Ember den zuletzt beobachteten Weg zum Koordinator mit Zeitstempel an, sobald die Extension einen Pfad erfasst hat. Ab `6.13` meldet die Extension geänderte Routen sofort und aktualisiert den Zeitstempel einer unveränderten Route bei erneuter Beobachtung höchstens einmal pro Minute je Gerät.

## 5. Bridge-Funktionen

Zusätzlich zu den Grundeinstellungen enthält die Bridge folgende Funktionsbereiche:

Die Oberfläche trennt häufig benötigte Funktionen von administrativen Werkzeugen. Die Schaltflächen für Erweiterungsstatus, `last_seen` und `permit_join` sind direkt sichtbar. **Diagnose** und **OTA-Updates** bilden die regulären Arbeitsbereiche. **Netzwerksicherheit**, **Variablen-Wartung** und **Zigbee2MQTT-Wartung** sind unter **Erweiterte Administration** zusammengefasst. Das Testcenter ist als eigener Bereich direkt auf der obersten Formularebene erreichbar.

| Bereich | Beschreibung |
| ------- | ------------ |
| Anlernen | Öffnet den Netzwerkbeitritt für eine wählbare Dauer über das gesamte Netzwerk, den Coordinator oder einen bestimmten Router und zeigt die verbleibende Zeit an. |
| Diagnose | Führt Health Check und Coordinator Check aus, fordert die Netzwerkkarte an und zeigt fehlende Router, nicht unterstützte Geräte, Interview-Probleme, Bridge-Events sowie Warnungen und Fehler an. |
| Netzwerksicherheit | Verwaltet `blocklist` und `passlist` direkt über bekannte Zigbee2MQTT-Geräte oder manuelle IEEE-Adressen. |
| OTA-Updates | Listet bekannte OTA-fähige Geräte, prüft einzelne Geräte auf Updates, plant Aktualisierungen für die nächste Geräteanfrage und startet genau ein aktives Update gleichzeitig. Geplante Updates können aufgehoben, laufende Updates abgebrochen und Fortschritt, Restzeit sowie Abschlussmeldungen zentral angezeigt werden. |
| Variablen-Wartung | Sucht verwaiste Variablen, zeigt eigene Profile und Darstellungen und bietet Übersetzungen für bestehende Variablennamen an. |
| Zigbee2MQTT-Wartung | Erstellt ein Zigbee2MQTT-Backup als ZIP-Datei auf dem Symcon-Server, sendet Zigbee-3.0-Install-Codes, bietet Touchlink-Scan, Identify und Factory-Reset an und kann dokumentierte Zigbee2MQTT-Expertenaktionen senden. |

### 5.1 Anlernen

Der Bereich **Anlernen** öffnet den Zigbee-Netzwerkbeitritt für eine frei wählbare Dauer von maximal 254 Sekunden. Als Ziel kann das gesamte Netzwerk, der Coordinator oder ein bereits bekannter Router gewählt werden. Die Bridge zeigt währenddessen das gewählte Ziel und die verbleibende Zeit an; über **Anlernen beenden** kann der Netzwerkbeitritt jederzeit vorzeitig geschlossen werden.

![Anlernen neuer Zigbee-Geräte](imgs/pairing.png)

| Nr. | Bedienelement | Bedeutung |
| --- | --- | --- |
| **1** | Statuszeile | Zeigt, ob der Anlernmodus geschlossen oder geöffnet ist. Bei geöffnetem Netzwerkbeitritt werden zusätzlich das gewählte Ziel und die verbleibende Zeit angezeigt. |
| **2** | Dauer | Legt fest, wie viele Sekunden der Netzwerkbeitritt geöffnet bleibt. Zigbee2MQTT erlaubt maximal `254` Sekunden. |
| **3** | Anlernen über | Wählt aus, ob der Netzwerkbeitritt über das gesamte Netzwerk, ausschließlich über den Coordinator oder gezielt über einen bekannten Router freigegeben wird. |
| **4** | Anlernen starten | Öffnet den Netzwerkbeitritt mit der gewählten Dauer und dem gewählten Ziel. |
| **5** | Anlernen beenden | Schließt einen laufenden Netzwerkbeitritt vorzeitig. |

Das gezielte Anlernen über einen Router kann bei Geräten helfen, die einen ungünstigen Router auswählen oder in einem bestimmten Netzbereich eingebunden werden sollen. Zigbee2MQTT weist jedoch darauf hin, dass die Auswahl weder garantiert, dass das neue Gerät diesen Router tatsächlich verwendet, noch dass es dauerhaft mit ihm verbunden bleibt. Der ausgewählte Router muss eingeschaltet und erreichbar sein.

Der vorhandene Schalter **Beitritt zum Netzwerk zulassen** bleibt für Skripte und bestehende Bedienoberflächen kompatibel. Beim Einschalten öffnet er den Netzwerkbeitritt weiterhin global für die maximale Dauer von 254 Sekunden.

### 5.2 Diagnose

Der Diagnosebereich bündelt zentrale Prüfungen für die Zigbee2MQTT-Installation. Er führt Health Check und Coordinator Check aus, fordert die Netzwerkkarte an und zeigt auffällige Zustände wie fehlende Router, nicht unterstützte Geräte, Interview-Probleme, Bridge-Events sowie Warnungen und Fehler an. Wenn Zigbee2MQTT nicht läuft oder nicht auf MQTT antwortet, zeigen Health Check und Coordinator Check in der Bridge-Konfiguration eine lesbare Meldung anstatt einer technischen Symcon-Notice.

Ist die Bridge mit einem MQTT 5 Client verbunden, zeigt **MQTT‑5-Gateway-Diagnose** den Verbindungsstatus, die Ergebnisse der Abonnements und die letzte Sendebestätigung dieses Gateways samt MQTT-Reason-Code. Die Sendebestätigung kann von jeder Instanz stammen, die dieses Gateway verwendet. Für einen Zigbee2MQTT-Auftrag bleibt die Zigbee2MQTT-Antwort maßgeblich. **MQTT‑5-Diagnose aktualisieren** liest die vorhandenen Gateway-Werte erneut ein.

Mit einem aktuellen MQTT 5 Client zeigt die Diagnose außerdem die Broker-Grenzen für QoS, Paketgröße, unbestätigte QoS-1/2-Nachrichten und Retain. Überschreitet die eingestellte QoS-Stufe das Broker-Limit, erscheint ein Hinweis. Die Bridge behält die Einstellung bei.

![Diagnose der Zigbee2MQTT-Bridge](imgs/diagnostics.png)

| Nr. | Bereich | Bedeutung |
| --- | --- | --- |
| **1** | Health-Status / Health Check ausführen | Prüft, ob Zigbee2MQTT erreichbar ist und Health-Daten liefert. Der zuletzt empfangene Status wird mit Zeitstempel angezeigt. |
| **2** | Coordinator-Status / Coordinator Check ausführen | Prüft die Verbindung und Funktionsbereitschaft des Zigbee-Coordinators. |
| **3** | Netzwerkkarte anfordern | Fordert die bisherige Graphviz-Netzwerkkarte von Zigbee2MQTT an. Für eine ausführliche und interaktive Netzwerkanalyse eignet sich das eigenständige Netzwerkkarten-Modul. |
| **4** | Diagnoseverlauf löschen | Löscht die von der Bridge gesammelten Diagnoseereignisse, Warnungen und Fehler sowie die Listen nicht unterstützter Geräte und Geräte mit Interview-Problemen. Geräte und Zigbee2MQTT-Einstellungen werden dadurch nicht verändert. |
| **5** | Fehlende Router | Zeigt Router, die von der Diagnose als fehlend gemeldet wurden. |
| **6** | Nicht unterstützte Geräte | Zeigt Geräte, für die Zigbee2MQTT keine unterstützte Gerätedefinition gefunden hat. |
| **7** | Interview-Probleme | Zeigt Geräte mit einem unvollständigen oder fehlgeschlagenen Interview. |
| **8** | Letzte Bridge-Events | Zeigt zuletzt empfangene Bridge-Ereignisse, beispielsweise die erneute Anmeldung eines Geräts am Netzwerk. |
| **9** | Letzte Warnungen und Fehler | Zeigt die zuletzt von Zigbee2MQTT gemeldeten Warnungen und Fehler zur weiteren Fehlersuche. |

Die Schnellfilter oberhalb der Listen erleichtern die Suche in größeren Installationen. Ein Eintrag ist zunächst ein Diagnosehinweis und nicht automatisch der Nachweis eines Hardwaredefekts.

Für eine strukturierte Analyse mit Geräte-, Verbindungs-, Routen- und Fehlerlisten sowie einer interaktiven grafischen Darstellung steht zusätzlich das eigenständige Modul [Zigbee2MQTT Netzwerkkarte](../NetworkMap/README.md) zur Verfügung. Die bisherige Bridge-Funktion zur Graphviz-Anforderung bleibt aus Kompatibilitätsgründen erhalten.

### 5.3 Netzwerksicherheit

Die Netzwerksicherheit befindet sich unter **Erweiterte Administration**. Die `blocklist` blockiert Geräte anhand ihrer IEEE-Adresse. Die `passlist` ist restriktiver: Zigbee2MQTT entfernt Geräte aus dem Netzwerk, die nicht in der Passlist stehen. Deshalb verlangt die Bridge-Konfiguration vor Passlist-Änderungen eine Bestätigung. Die Geräteauswahl wird als filterbare Liste aus bereits empfangenen Zigbee2MQTT-Gerätedaten, vorhandenen Device-Instanzen mit demselben MQTT-Splitter und MQTT-Basistopic sowie bei Bedarf aus der Symcon-Extension aufgebaut. Über **Verfügbare Geräte aktualisieren** wird die geöffnete Liste neu aus diesen Datenquellen aufgebaut.

| Bereich | Bedeutung |
| --- | --- |
| Verfügbare Geräte aktualisieren | Baut die Auswahlliste aus den aktuell bekannten Zigbee2MQTT-Geräten und passenden Symcon-Instanzen neu auf. |
| Verfügbare Geräte | Der Schnellfilter durchsucht Gerätenamen und IEEE-Adressen. Die Auswahl einer Zeile übernimmt das Gerät für die nächste Aktion. |
| Ausgewähltes Gerät / Manuelle IEEE-Adresse | Zeigt das ausgewählte Gerät und dessen IEEE-Adresse. Alternativ kann eine IEEE-Adresse im Format `0x` gefolgt von 16 Hexadezimalzeichen manuell eingegeben werden. |
| Zur Blocklist hinzufügen | Fügt das ausgewählte oder manuell eingegebene Gerät unmittelbar zur Zigbee2MQTT-Blocklist hinzu. |
| Zur Passlist hinzufügen | Fügt das Gerät nach einer Sicherheitsabfrage zur restriktiven Zigbee2MQTT-Passlist hinzu. |
| Blocklist | Zeigt alle aktuell blockierten IEEE-Adressen. Vorhandene Einträge können über die Aktion in der jeweiligen Zeile entfernt werden. |
| Passlist | Zeigt alle ausdrücklich zugelassenen IEEE-Adressen. Das Entfernen eines Eintrags erfordert ebenfalls eine Sicherheitsabfrage. |

> [!WARNING]
> Die Passlist ist restriktiv. Sobald sie verwendet wird, entfernt Zigbee2MQTT Geräte aus dem Netzwerk, deren IEEE-Adresse nicht in der Passlist enthalten ist. Vor dem Hinzufügen oder Entfernen von Einträgen sollte deshalb geprüft werden, ob alle weiterhin benötigten Geräte enthalten sind.

### 5.4 OTA-Updates

Die OTA-Verwaltung bietet nur Geräte desselben MQTT-Splitters und MQTT-Basistopics an, die Zigbee2MQTT beziehungsweise die Symcon-Extension ausdrücklich als OTA-fähig meldet. Die Extension wertet dafür das aktuelle Definitionsfeld `ota` aus; nur wenn dieses fehlt, wird das ältere Feld `supports_ota` verwendet. Die normalisierte Geräteinformation für Symcon heißt weiterhin `supports_ota`. Historische `update__*`-Variablen einer Symcon-Instanz reichen dafür nicht aus. Über **Update prüfen** wird ein einzelnes Gerät aktiv geprüft. Verfügbare Updates können direkt gestartet oder für die nächste OTA-Anfrage des Geräts geplant werden. Batteriegeräte müssen vor Prüfung oder Planung eventuell aufgeweckt werden. Ein direkt gestartetes Update dauert laut Zigbee2MQTT abhängig von Gerät, Einstellungen und Netzwerkstabilität etwa 10 bis 100 Minuten. Deshalb erlaubt die Bridge immer nur ein aktives Update gleichzeitig. Während eines Updates werden Fortschritt und Restzeit in der geöffneten Bridge-Konfiguration automatisch aktualisiert. Geplante Updates können in der Liste **Aktive und geplante OTA-Updates** über **Planung aufheben** wieder aus der Zigbee2MQTT-Planung entfernt werden. Bereits angeforderte oder laufende Updates können über **Abbrechen** an Zigbee2MQTT zum Abbruch übergeben werden. Über **Status aktualisieren** oder die Aktualisieren-Schaltfläche direkt oberhalb einer OTA-Tabelle können die Werte zusätzlich manuell neu aus den Geräteinstanzen eingelesen werden. Später eintreffende Erfolgs-, Abbruch- oder Fehlermeldungen speichert die Bridge zusätzlich im Ergebnisverlauf.

Bei QoS 1 oder 2 und einem MQTT 5 Client mit auftragsbezogenen Bestätigungen zeigt die Bridge die Annahme des bestätigten Startauftrags unter **Aktive und geplante OTA-Updates**. Eine Ablehnung oder fehlende MQTT-Abonnenten erscheinen mit Reason-Code im Ergebnisverlauf und beenden den lokalen Wartezustand. Fortschritt und Abschluss stammen aus den Rückmeldungen von Zigbee2MQTT.

![OTA-Updates](imgs/ota-updates.png)

| Nr. | Bereich | Bedeutung |
| --- | --- | --- |
| **1** | Status aktualisieren | Liest OTA-Fähigkeiten und den aktuellen Zustand erneut aus den bekannten Geräteinstanzen ein und aktualisiert alle OTA-Listen. |
| **2** | Zusammenfassung | Zeigt die Anzahl bekannter OTA-Geräte, verfügbarer Updates sowie aktiver oder geplanter Updates. |
| **3** | Bekannte OTA-Geräte | Zeigt alle Geräte, die Zigbee2MQTT ausdrücklich als OTA-fähig meldet. Über **Update prüfen** wird ein einzelnes Gerät aktiv auf eine neuere Firmware geprüft. |
| **4** | Verfügbare OTA-Updates | Zeigt geprüfte Geräte mit einer verfügbaren neueren Firmware. Beim Starten und Planen zeigt der Bestätigungsdialog das Gerät, die Aktion sowie die installierte und die angebotene Firmware-Version. Erst die Bestätigung sendet den Auftrag. |
| **5** | Aktive und geplante OTA-Updates | Zeigt laufende und geplante Updates mit Status, Fortschritt und Restzeit. Geplante Updates können aufgehoben und angeforderte oder laufende Updates abgebrochen werden. |
| **6** | Letzte OTA-Update-Ergebnisse | Zeigt den Ergebnisverlauf abgeschlossener, abgebrochener oder fehlgeschlagener OTA-Vorgänge. |

### 5.5 Variablen-Wartung

Unter **Erweiterte Administration → Variablen-Wartung** lassen sich drei Bereiche unabhängig voneinander aufklappen. Jeder Bereich enthält die zugehörigen Schaltflächen und Ergebnisse. Beim Öffnen sind alle drei eingeklappt.

#### Verwaiste Variablen

Über **Verwaiste Variablen suchen** prüft die Bridge ausschließlich Zigbee2MQTT-Geräte- und Gruppeninstanzen, die mit demselben MQTT-Splitter verbunden sind und dasselbe MQTT-Basistopic verwenden. Das Ergebnis wird nach Instanzen zusammengefasst und zeigt je Instanz die Anzahl klarer Löschkandidaten, Review-Kandidaten und Suchlauf-Hinweise.

Die Review-Liste blendet Variablen mit dem Prüfgrund **Im MQTT-Status enthalten** aus dem letzten Suchlauf standardmäßig aus. Mit **Im MQTT-Status enthaltene Variablen anzeigen** blenden Sie diese wieder ein. Die Übersicht zählt pro Instanz die sichtbaren Review-Einträge. Instanzen mit ausschließlich ausgeblendeten Einträgen entfallen. Suchlauf-Hinweise bleiben sichtbar.

Fehlt einer Instanz der gespeicherte MQTT-Status, zählt die Übersicht ihre möglichen Löschkandidaten als Review-Kandidaten. Starten Sie die Suche nach Eingang einer Statusmeldung erneut.

Eine Teilmeldung belegt keinen Wegfall einer Eigenschaft. Die Bridge zählt solche Fälle als Review-Kandidaten. Öffnen Sie die zugehörige Instanz, um [Empfangszeiten und Schutzgründe](../Device/README.md#unvollständige-meldungen-und-empfangshistorie) zu prüfen und einen nachgewiesenen Nachfolger zu bestätigen. Eine solche Bestätigung gilt nur für den lokalen Suchlauf.

![Variablen-Wartung](imgs/variable-maintenance.png)

Fehlende oder unbestätigte Felder unterstützter dynamischer Listen zählen zu den geschützten **Review-Kandidaten**. Die [Geräteinstanz](../Device/README.md) zeigt den Prüfgrund für jede betroffene Variable. Nach einer neuen Listenmeldung aktualisiert ein erneuter Suchlauf die Übersicht.

Für die OTA-Prüfung wertet die Bridge die gespeicherte Geräteliste einmal pro Suchlauf aus. Die Liste muss zum aktuellen MQTT-Splitter und Basistopic gehören. Fehlt eine passende Liste oder sind Topic und IEEE-Adresse mehrdeutig oder widersprüchlich, greift die bisherige Einzelprüfung.

Nach Auswahl einer Zeile öffnet **Ausgewählte Instanz öffnen** direkt die zuständige Geräte- oder Gruppeninstanz. Die konkrete Prüfung und ein mögliches Löschen erfolgen dort unter **Expertenwerkzeuge → Variablen-Wartung**. Dadurch kann eine Instanz ausschließlich ihre eigenen direkten Variablen verwalten; die Bridge löscht keine Variablen fremder Instanzen.

In der lokalen Wartung bleiben archivierte oder von anderen Symcon-Objekten referenzierte Variablen geschützt. Jeder Löschvorgang betrifft genau eine klare Kandidatenvariable, wird unmittelbar vor dem Löschen erneut geprüft und muss über ein Popup bestätigt werden.

Bei OTA-fähigen Geräten bleiben stabile Update-Metadaten wie installierte Version, neueste Version und Status geschützt. Fortschritt und verbleibende Dauer sind hingegen temporäre Werte und werden nur berücksichtigt, solange Zigbee2MQTT sie im aktuellen Payload liefert. Dadurch bleiben bei Geräten ohne OTA-Fähigkeit keine historischen Update-Reste dauerhaft geschützt.

#### Eigene Profile und Darstellungen

Mit **Custom-Profile suchen** finden Sie Variablen mit einem eigenen Profil oder einer eigenen Darstellung in den zugeordneten Geräte- und Gruppeninstanzen. Markieren Sie eine Zeile und wählen Sie **Ausgewählte Variable öffnen**, um die Einstellungen zu prüfen.

#### Variablennamen und Übersetzungen

Mit **Variablennamen prüfen** durchsuchen Sie die vorhandenen Variablen der Geräteinstanzen am selben MQTT-Gateway und Basistopic. Die Prüfung funktioniert auch bei getrennter MQTT-Verbindung. Sie liest weder Geräte aus noch legt sie Variablen an. Gruppen sind ausgenommen. Der Bericht bleibt beim erneuten Öffnen erhalten. Starten Sie nach einer Änderung der Sprachdateien eine neue Prüfung.

| Liste | Bedeutung |
| --- | --- |
| **Verfügbare Übersetzungen** | Der Name entspricht genau dem englischen Standardnamen für diesen Ident. Beispielsweise wird für „Level Config Dim To Warm“ der Name „Warmdimmen“ angeboten. |
| **Mögliche Übersetzungen** | Ältere Schreibweisen mit Unterstrichen oder mehrfachen Leerzeichen, etwa `Color_mode`. Prüfen Sie jeden Eintrag einzeln. |
| **Fehlende Übersetzungen für bestehende Variablennamen** | Für den englischen Standardnamen fehlt ein Eintrag im Sprachkatalog. **Fehlende Variablennamen herunterladen (JSON)** exportiert die Schlüssel einmalig und sortiert in `locale_z2m_missing.json`, ohne Gerätedaten und IDs. |

Unter jeder gefüllten Vorschlagsliste öffnet **Alle übernehmen** die Vorschau für genau diese Liste. Sie umfasst auch Zeilen, die der Schnellfilter ausblendet. Häkchen in der anderen Liste haben darauf keinen Einfluss. Für eine eigene Auswahl markieren Sie die gewünschten Zeilen in einer oder beiden Listen und klicken auf **Auswahl prüfen**. Keine Zeile ist vorausgewählt.

Prüfen Sie vor der Bestätigung, ob Skripte oder externe Anwendungen Namen verwenden. Selbst gewählte Namen können mit Standardnamen übereinstimmen. Erst **Aufgeführte Variablen umbenennen** übernimmt die Namen der Vorschau. Die Bridge prüft jede Zuordnung erneut, überspringt zwischenzeitlich geänderte oder belegte Namen und aktualisiert den Bericht. ID, Ident, Werte, Darstellung, Archivierung und Aktionen bleiben erhalten. Die Zahlen im Bericht zählen Variablen, auch wenn mehrere denselben Übersetzungsschlüssel verwenden.

### 5.6 Zigbee2MQTT-Wartung

Der unter **Erweiterte Administration** einsortierte Bereich **Zigbee2MQTT-Wartung** stellt Werkzeuge für administrative Aufgaben bereit. Backups werden als ZIP-Datei auf dem Symcon-Server gespeichert. Zusätzlich können Zigbee-3.0-Install-Codes gesendet, Touchlink-Scan, Identify sowie Factory-Reset ausgeführt und dokumentierte Zigbee2MQTT-Expertenaktionen an `bridge/request/action` gesendet werden.

Status, Version, Diagnose, Neustart und Datensicherung stehen über die vorhandene MQTT-Verbindung zur Verfügung. Unter **Auf neue Stable-Version prüfen** vergleicht Symcon die zuletzt gemeldete Version mit dem aktuellen Stable-Release von Zigbee2MQTT. Updates, Kanalwechsel und Wiederherstellungen erfolgen in der jeweiligen Installationsumgebung. [Zigbee2MQTT-Installations- und Updateanleitungen](https://www.zigbee2mqtt.io/guide/installation/)

#### Instanzen aktualisieren

Nach einem Zigbee2MQTT-Update ruft **Instanzen aktualisieren** über die Symcon-Erweiterung die aktuellen Gerätemerkmale ab. Die Prüfung läuft im Hintergrund für alle Geräteinstanzen mit demselben MQTT-Gateway und Basistopic. Bis zum Start des nächsten Laufs können Sie das Ergebnis hier erneut öffnen. Die Bridge zeigt nur Listen mit Einträgen an. Bei einer Unterbrechung sehen Sie die bis dahin geprüften Geräte.

- **Neu angelegte Variablen** zeigt jede neue Variable mit Geräteinstanz, Name, Ident und Variablen-ID. Nutzen Sie die Suche auch für gleichnamige Variablen verschiedener Geräte. Bei älteren Berichten ohne gespeicherte ID bleibt diese Spalte leer.
- **Fehlende Übersetzungen** nennt pro Instanz den Schlüssel und unterscheidet Variablennamen von Auswahlwerten.
- **Verfügbare Übersetzungen für bestehende Variablennamen** zeigt den bisherigen und den vorgeschlagenen Namen. Ein Vorschlag erscheint nach einem abgeschlossenen Lauf, wenn die Variable den in der Gerätedefinition vorgesehenen Variablentyp hat und noch exakt den englischen Standardnamen trägt.
- **Fehler und übersprungene Instanzen** nennt die betroffene Instanz und den Grund.

Über **Name prüfen** sehen Sie Gerät, Variablen-ID und beide Namen. Prüfen Sie vorab, ob Skripte oder externe Anwendungen den bisherigen Namen verwenden. Erst **Variable umbenennen** übernimmt den Vorschlag für diese eine Variable. ID, Ident, Wert, Darstellung und Aktionen bleiben bei der Umbenennung erhalten. Die Bridge prüft die Zuordnung und den bisherigen Namen erneut und blockiert bereits belegte Zielnamen. Nach einem Modulupdate starten Sie **Instanzen aktualisieren** erneut, um neue Vorschläge zu erhalten.

Über **Übersetzungsvorlage herunterladen (JSON)** erhalten Sie `locale_z2m_missing.json`. Die Datei enthält jeden Schlüssel einmal, alphabetisch sortiert und ohne Gerätepfade oder IDs. Tragen Sie für Deutsch die Übersetzungen unter `translations.de` ein. Übernehmen Sie anschließend nur die ausgefüllten Einträge in [libs/locale_z2m.json](../libs/locale_z2m.json). Die Vorlage enthält keine vorhandenen Übersetzungen und ersetzt daher die Sprachdatei nicht. Der Download ändert weder Geräte noch Sprachdateien.

**Für Skripte.** `Z2M_UIExportInstanceTranslations($InstanzID)` liefert dieselbe JSON-Vorlage als Base64-kodierte Daten-URL. Während des Laufs oder ohne fehlende Schlüssel ist die Rückgabe eine leere Zeichenkette.

Vorhandene Variablen und die Einstellungen zur Variablenanlage bleiben erhalten. Die bisherigen Darstellungen bleiben beim Sammelabruf bestehen. Geänderte Grenzen und Auswahllisten übernehmen Sie über **Geräteinformationen aktualisieren** am [einzelnen Gerät](../Device/README.md#41-praxisablauf-nach-dem-anlegen). Bei einem Typkonflikt pausiert das Modul die Aktualisierung der betroffenen Variable. Entfällt das Schreibrecht, wird die bisherige Modulaktion ausgesetzt.

Falls ein älterer Teststand einen separaten Wartungsdienst eingerichtet hat, bleibt dieser auf dem Zigbee2MQTT-Host bestehen. Die Bridge entfernt beim Übernehmen der Konfiguration die alten Kopplungsdaten aus der Instanz. Vorhandene ZIP-Sicherungen bleiben im privaten Symcon-Datenverzeichnis erhalten.

#### 5.6.1 Backup

Über **Backup-Datei erstellen** wird ein Backup des Zigbee2MQTT-Datenordners erstellt und als ZIP-Datei auf dem Symcon-Server gespeichert. Bei großen Datenordnern kann die Erstellung bis zu fünf Minuten dauern.

Die ZIPs liegen im privaten Symcon-Datenverzeichnis unter `IPSZigbee2MQTT/backups`. Beim Anwenden der Bridge-Konfiguration werden vorhandene Modul-Backups aus `user/IPSZigbee2MQTT/backups` dorthin verschoben. Bei gleichen Namen bleiben beide Dateien erhalten. Meldet Symcon beim Verschieben einen Fehler, liegt die betroffene Datei weiter am alten Ort.

#### 5.6.2 Install-Codes

Install-Codes können einmalig gesendet oder mit einer frei wählbaren Bezeichnung lokal in der Bridge-Instanz gespeichert und später erneut gesendet werden. An Zigbee2MQTT wird dabei ausschließlich der eigentliche Install-Code übertragen. Die Liste zeigt gespeicherte Codes nur maskiert an. Beim Bearbeiten kann das Code-Feld leer bleiben, wenn lediglich die Bezeichnung geändert werden soll.

![Install-Codes](imgs/install-codes.png)

> [!WARNING]
> Gespeicherte Install-Codes sind sensible Daten. Die Maskierung schützt nur vor einem versehentlichen Ablesen in der Bridge-Konfiguration. Die Codes werden nicht verschlüsselt in einem privaten Bridge-Attribut gespeichert und können deshalb auch Bestandteil von Symcon-Backups sein. Speichern Sie Codes nur auf entsprechend geschützten Symcon-Systemen.

#### 5.6.3 Touchlink

Touchlink-Scan und Touchlink-Factory-Reset können die Zigbee-Kommunikation kurzfristig stören. Ein Factory-Reset ohne ausgewähltes Ziel kann das nächste per Touchlink erreichbare Gerät zurücksetzen und sollte daher nur bewusst genutzt werden.

![Touchlink](imgs/touchlink.png)

| Nr. | Bereich | Bedeutung |
| --- | --- | --- |
| **1** | Sicherheitshinweis | Weist darauf hin, dass Touchlink-Scan und Factory-Reset die Zigbee-Kommunikation vorübergehend stören können. |
| **2** | Touchlink-Scan | Sucht nach erreichbaren Touchlink-Geräten. Der Scan kann bis zu etwa einer Minute dauern und füllt anschließend die Ergebnisliste. |
| **3** | Touchlink-Identifikation | Lässt das ausgewählte Touchlink-Gerät eine Identifikationsaktion ausführen, damit es vor weiteren Aktionen eindeutig erkannt werden kann. |
| **4** | Touchlink-Factory-Reset | Setzt das ausgewählte Gerät über Touchlink auf Werkseinstellungen zurück. Ohne ausgewähltes Ziel kann Zigbee2MQTT das nächstgelegene erreichbare Touchlink-Gerät zurücksetzen. |
| **5** | Touchlink-Scan-Ergebnisse | Zeigt gefundene Geräte mit IEEE-Adresse und Zigbee-Kanal. Über die Aktion einer Zeile wird das Gerät als Ziel übernommen. |
| **6** | Zielgerät | Zeigt beziehungsweise übernimmt IEEE-Adresse und Kanal des ausgewählten Scan-Ergebnisses. Beide Werte können für ein bekanntes Ziel auch manuell eingetragen werden. |

> [!WARNING]
> Verwenden Sie den Factory-Reset möglichst nur mit einer zuvor per Scan ausgewählten und identifizierten IEEE-Adresse. Ein Reset ohne eindeutiges Ziel kann unbeabsichtigt ein anderes, nahe gelegenes Touchlink-Gerät zurücksetzen.

#### 5.6.4 Bridge-Expertenaktion

Die Bridge-Wartung enthält eine bewusst einfache Expertenfunktion für `bridge/request/action`. Zigbee2MQTT veröffentlicht mögliche Actions über `bridge/definitions`; je nach Zigbee2MQTT-Version, Adapter und Gerät können diese Actions Bridge- oder Gerätezustände direkt verändern.

Das Formular erwartet den Action-Namen und optional ein JSON-Objekt für `params`. Die `transaction` wird vom Modul selbst verwaltet und darf nicht mit angegeben werden.

Beispiel für das Parameterfeld:

```json
{
  "option": "value"
}
```

> [!WARNING]
> Verwenden Sie diese Funktion nur für Actions, die von Ihrer Zigbee2MQTT-Installation unter bridge/definitions veröffentlicht werden und deren Parameter und Auswirkungen vollständig bekannt sind. Die Action raw ermöglicht Low-Level-Zigbee-Befehle und kann bei fehlerhafter Verwendung das Zigbee-Netzwerk beeinträchtigen. Für reguläre Bedien- und Verwaltungsaufgaben sollten die spezialisierten Bridge-, Device- und Group-Funktionen verwendet werden. [Zigbee2MQTT-Doku](https://www.zigbee2mqtt.io/guide/usage/mqtt_topics_and_messages.html#action)

## 6. Statusvariablen

### Zigbee2MQTT-Watchdog

Unter **Zigbee2MQTT-Watchdog** in der Bridge-Konfiguration lässt sich die Überwachung für das jeweilige MQTT-Gateway und Basistopic aktivieren. Voreingestellt sind 30 Sekunden Prüfintervall und 30 Sekunden Alarmverzögerung. Antwortet Zigbee2MQTT auf einen [Health-Check](https://www.zigbee2mqtt.io/guide/usage/mqtt_topics_and_messages.html#zigbee2mqttbridgerequesthealth_check) innerhalb von 10 Sekunden nicht, beginnt die Alarmverzögerung mit dem erkannten Timeout. Bei einem gemeldeten Offline-Status oder einer getrennten MQTT-Verbindung beginnt sie mit der Erkennung dieser Störung.

Der Watchdog verwendet für jede Prüfung eine eigene Zeichenfolge mit dem Präfix `symcon-watchdog-` als Transaktions-ID. Er akzeptiert nur eine rechtzeitige Antwort auf `bridge/response/health_check` mit dieser ID, `status = ok` und einem booleschen `data.healthy`. Bei `false` hat die Bridge geantwortet und eine Störung gemeldet. Eine Antwort ohne ID genügt hier nie.

Ein Sitzungswechsel macht die offene Prüfung ungültig. Bei aktiver MQTT-Verbindung kann der nächste Watchdog-Takt eine neue Prüfung starten. Eine gespeicherte `online`-Meldung mit Retain-Flag beendet weder die laufende Prüfung noch einen Alarm. Meldet sich ein einzelnes Gerät wieder an, können mehrere Zustandsmeldungen kurz aufeinander folgen. Sie aktualisieren die Gerätevariablen und zählen nicht als Watchdog-Antwort.

- **Watchdog-Status** zeigt die Ursache, etwa MQTT-Verbindungsabbruch, Offline-Meldung von Zigbee2MQTT oder einen fehlgeschlagenen Health-Check.
- **Watchdog-Alarm** bleibt während eines Ausfalls aktiv, auch wenn sich die Ursache ändert. Die Variable kann auch in eigenen Automationen verwendet werden.
- **Letzter bestätigter Kontakt** zeigt den Zeitpunkt der letzten gültigen Antwort auf den Health-Check.
- **Watchdog-Protokoll** enthält bis zu 50 Einträge mit Uhrzeit, Störungsursache und Ausfalldauer bei Wiederverbindung.

Wähle für den direkten Push-Versand unter **Kachel-Visualisierung für Push-Benachrichtigungen** deine Visualisierung und übernimm die Einstellungen. Die Bridge sendet je eine Meldung bei einem bestätigten Ausfall und bei der Wiederverbindung. Symcon stellt die Meldungen den registrierten Geräten der gewählten Visualisierung zu.

### Allgemeine Statusvariablen

| Name                               | Typ     | Darstellung                 | Beschreibung                                 |
| ---------------------------------- | ------- | --------------------------- | -------------------------------------------- |
| Anlernmodus endet                  | integer | keine feste Darstellungsvorgabe | Zeitpunkt, zu dem der Netzwerkbeitritt endet |
| Anlernziel                         | string  | keine feste Darstellungsvorgabe | Gewähltes Ziel für den Netzwerkbeitritt      |
| Beitritt zum Netzwerk zulassen     | bool    | keine feste Darstellungsvorgabe | Status und Steuern des Netzwerkbeitritt      |
| Erweiterung geladen                | bool    | keine feste Darstellungsvorgabe | true wenn die Erweiterung geladen wurde      |
| Erweiterung ist aktuell            | bool    | keine feste Darstellungsvorgabe | true wenn die Erweiterung aktuell ist        |
| Erweiterung Version                | string  | keine feste Darstellungsvorgabe | Version der Erweiterung                      |
| Netzwerkkanal                      | integer | keine feste Darstellungsvorgabe | Netzwerkkanal des Zigbee-Netzwerks           |
| Neustart durchführen               | integer | native Aufzählung           | Action Variable um einen Neustart auszulösen |
| Neustart erforderlich              | bool    | keine feste Darstellungsvorgabe | true wenn eine Neustart von Z2M nötig ist    |
| Protokollierung                    | string  | native Aufzählung           | Log-Level von Zigbee2MQTT                    |
| Status                             | bool    | keine feste Darstellungsvorgabe | Online Status von Zigbee2MQTT                |
| Verbleibende Anlernzeit            | integer | keine feste Darstellungsvorgabe | Restzeit des geöffneten Netzwerkbeitritts    |
| Version                            | string  | keine feste Darstellungsvorgabe | Version von Zigbee2MQTT                      |
| Zigbee2MQTT-Commit (`commit`)       | string  | keine feste Darstellungsvorgabe | Zuletzt gemeldete Git-Commit-ID, nur lesbar |
| Zigbee Herdsman Converters Version | string  | keine feste Darstellungsvorgabe | Version des Zigbee Herdsman Converters       |
| Zigbee Herdsman Version            | string  | keine feste Darstellungsvorgabe | Version vom Zigbee Herdsman-Modul            |

Die Variable `commit` unterscheidet Entwicklungsstände mit derselben Versionsnummer. Die Bridge übernimmt die kurze oder vollständige ID aus `bridge/info`, auch aus einer gespeicherten MQTT-Meldung (Retain). Sie fragt dafür keine Daten ab. Bei einer Offline-Meldung bleibt der letzte Stand sichtbar. Nach einem Wechsel des MQTT-Gateways oder Basistopics bleibt das Feld bis zur nächsten gültigen Meldung leer. Es ist auch leer, wenn Zigbee2MQTT keinen gültigen Commit meldet, etwa bei `unknown`.

## 7. PHP-Funktionsreferenz

Übergeben Sie als erstes Argument die **Bridge-Instanz-ID**. Die folgenden Funktionsgruppen haben unterschiedliche Rückgabewerte.

| Aufruf | Bedeutung |
| --- | --- |
| Geprüfte Änderungen über `bridge/request/…` | `true` bei erfolgreicher Antwort. Eine lokale Ablehnung, ein gemeldeter Fehler oder eine Zeitüberschreitung ergibt `false`. Bei Bindings können dennoch einzelne Cluster unter `data.failed` stehen. |
| Szenen, `Z2M_RequestNetworkmap`, `Z2M_PerformOTA*`, `Z2M_CommandExt` | `true` meldet die lokale Übergabe an MQTT. Der Aufruf wartet auf keine Zigbee2MQTT-Antwort. Szenen verwenden `<Ziel>/set`. |
| `Z2M_HealthCheck`, `Z2M_CoordinatorCheck`, `Z2M_CheckOTA*` | `true` bedeutet jeweils gesunde Bridge, keine gemeldeten fehlenden Router oder verfügbare Firmware. `false` kann auch auf einen Anfragefehler hinweisen. |
| `Z2M_ScheduleOTA*`, `Z2M_UnscheduleOTAUpdate`, `Z2M_AbortOTAUpdate` | Die Funktionen warten auf die Antwort zur Planung, Aufhebung oder Abbruchanforderung. Der Installationsstand ergibt sich aus den OTA-Meldungen. |
| `Z2M_ReadReporting`, `Z2M_TouchlinkScan`, `Z2M_CreateBackupFile` | Die ersten beiden liefern die Antwortdaten als JSON-Text, das Backup liefert den lokalen Dateipfad. Bei Fehler erhalten Sie jeweils eine leere Zeichenfolge. |

**Wartezeiten der Skriptfunktionen**

Für geprüfte Bridge-Anfragen gilt in der Regel eine Frist von 5 Sekunden. Das Zeitlimit beendet das Warten im Modul. Ein bereits übergebener Auftrag kann weiterlaufen. Prüfen Sie vor einer Wiederholung den aktuellen Zustand.

| Funktion oder Vorgang | Zeitlimit je Anfrage |
| --- | ---: |
| Health- und Coordinator-Check, Reporting lesen und konfigurieren, OTA-Verfügbarkeit prüfen, Touchlink Identify | 10 s |
| Gerät entfernen | 11 s |
| Bind, Unbind, jeweils auch mit Optionen, und ClearBinds | 15 s |
| `Z2M_RequestOptions` | 20 s als Vorgabe |
| `Z2M_SendBridgeAction` | 30 s |
| Touchlink-Scan und Touchlink-Werksreset | 70 s |
| Geräteinterview und Gerätekonfiguration | 120 s |
| Backup anfordern | 300 s |

Viele Geräte- und Gruppenfunktionen werden auch von den Device- und Group-Konfigurationsformularen genutzt. In der Regel ist die Bedienung dort komfortabler, während die Bridge-Funktionen vor allem für Skripte, Abläufe und eigene Automationen gedacht sind.

OTA-Aktualisierungen können zentral über den Bereich **OTA-Updates** in der Bridge-Konfiguration bedient werden. Die folgenden Funktionen bleiben für eigene Skripte und Automationen verfügbar.

### Z2M_InstallSymconExtension <!-- omit in toc -->

```php
bool Z2M_InstallSymconExtension(int $InstanzID);
```

Speichert die mitgelieferte Symcon Extension über `bridge/request/extension/save`. `true` bestätigt das Speichern. Prüfen Sie anschließend die geladene Version in der Bridge.

---

### Z2M_RequestOptions <!-- omit in toc -->

```php
bool Z2M_RequestOptions(int $InstanzID, int $Timeout = 20000);
```

Sendet `bridge/request/options` mit einem leeren Optionssatz. Bei positivem `Timeout` in Millisekunden meldet `true` eine erfolgreiche Antwort. Die Funktion gibt keine Optionswerte zurück. Die Anzeige wird über `bridge/info` aktualisiert. Der Standard beträgt 20.000 ms. Beim Übernehmen der Bridge-Konfiguration verwendet das Modul intern 5.000 ms. Mit `0` wartet die Funktion auf keine Antwort und meldet nur die lokale Übergabe.

---

### Z2M_SetLastSeen <!-- omit in toc -->

```php
bool Z2M_SetLastSeen(int $InstanzID);
```

Die Konfiguration der `last_seen` Einstellung in Z2M wird auf `epoch` verändert, damit die Instanzen in Symcon den Wert korrekt darstellen können.

---

### Z2M_SetPermitJoinOption <!-- omit in toc -->

```php
bool Z2M_SetPermitJoinOption(int $InstanzID, bool $PermitJoin);
```

Setzt die globale Zigbee2MQTT-Option `permit_join`. Diese Option sollte aus Sicherheitsgründen normalerweise deaktiviert sein.

---

### Z2M_SetPermitJoin <!-- omit in toc -->

```php
bool Z2M_SetPermitJoin(int $InstanzID, bool $PermitJoin);
```

Aktiviert oder deaktiviert den Netzwerkbeitritt zur Laufzeit. Bei `true` wird Zigbee2MQTT angewiesen, neue Geräte temporär beitreten zu lassen; bei `false` wird der Beitritt beendet.

---

### Z2M_SetPermitJoinTarget <!-- omit in toc -->

```php
bool Z2M_SetPermitJoinTarget(int $InstanzID, int $Duration, string $Device = '');
```

Das Modul begrenzt `Duration` auf 0 bis 254 Sekunden. Mit `0` endet der Netzwerkbeitritt. Geben Sie das Ziel im Skript ausdrücklich an. Der Standardwert `''` öffnet bei positiver Dauer den Beitritt für das gesamte Netzwerk, etwa `Z2M_SetPermitJoinTarget($bridgeID, 60, '')`. Für gezieltes Anlernen verwenden Sie `coordinator`, den Friendly Name oder die IEEE-Adresse eines Routers.

---

### Z2M_SetBlocklist <!-- omit in toc -->

```php
bool Z2M_SetBlocklist(int $InstanzID, string $DevicesJSON);
```

Setzt die globale Zigbee2MQTT-Option `blocklist` über `bridge/request/options`. `DevicesJSON` muss ein JSON-Array mit IEEE-Adressen enthalten, z. B. `["0x000b57fffec6a5b2"]`.

---

### Z2M_SetPasslist <!-- omit in toc -->

```php
bool Z2M_SetPasslist(int $InstanzID, string $DevicesJSON);
```

Setzt die globale Zigbee2MQTT-Option `passlist` über `bridge/request/options`. `DevicesJSON` muss ein JSON-Array mit IEEE-Adressen enthalten.

Wichtig: Zigbee2MQTT entfernt Geräte, die nicht in der Passlist enthalten sind. Die Bridge-Konfiguration zeigt deshalb vor Passlist-Änderungen eine Sicherheitsabfrage.

---

### Z2M_SetLogLevel <!-- omit in toc -->

```php
bool Z2M_SetLogLevel(int $InstanzID, string $LogLevel);
```

Setzt den Zigbee2MQTT-Loglevel. Übliche Werte sind `error`, `warning`, `info` und `debug`.

---

### Z2M_Restart <!-- omit in toc -->

```php
bool Z2M_Restart(int $InstanzID);
```

Fordert einen Neustart von Zigbee2MQTT an.

---

### Z2M_CreateGroup <!-- omit in toc -->

```php
bool Z2M_CreateGroup(int $InstanzID, string $GroupName);
```

Legt eine neue Zigbee2MQTT-Gruppe mit dem angegebenen Namen an.

---

### Z2M_DeleteGroup <!-- omit in toc -->

```php
bool Z2M_DeleteGroup(int $InstanzID, string $GroupName);
```

Löscht eine Zigbee2MQTT-Gruppe.

---

### Z2M_RenameGroup <!-- omit in toc -->

```php
bool Z2M_RenameGroup(int $InstanzID, string $OldName, string $NewName);
```

Benennt eine Zigbee2MQTT-Gruppe um.

---

### Z2M_AddDeviceToGroup <!-- omit in toc -->

```php
bool Z2M_AddDeviceToGroup(int $InstanzID, string $GroupName, string $DeviceName, string $Endpoint = '');
```

Fügt ein Gerät einer Gruppe hinzu. Bei Geräten mit mehreren Endpoints kann `Endpoint` mit dem Endpoint-Namen oder der Endpoint-ID gefüllt werden.

---

### Z2M_RemoveDeviceFromGroup <!-- omit in toc -->

```php
bool Z2M_RemoveDeviceFromGroup(int $InstanzID, string $GroupName, string $DeviceName, string $Endpoint = '', bool $SkipDisableReporting = true);
```

Entfernt ein Gerät aus einer Gruppe. `SkipDisableReporting` verhindert, dass Zigbee2MQTT beim Entfernen automatisch Reporting deaktiviert.

---

### Z2M_RemoveAllDevicesFromGroup <!-- omit in toc -->

```php
bool Z2M_RemoveAllDevicesFromGroup(int $InstanzID, string $GroupName);
```

Entfernt alle Mitglieder aus der angegebenen Zigbee2MQTT-Gruppe.

---

### Z2M_RemoveDeviceFromAllGroups <!-- omit in toc -->

```php
bool Z2M_RemoveDeviceFromAllGroups(int $InstanzID, string $DeviceName, bool $SkipDisableReporting = true);
```

Entfernt ein Gerät aus allen Zigbee2MQTT-Gruppen.

---

### Z2M_SetGroupOptions <!-- omit in toc -->

```php
bool Z2M_SetGroupOptions(int $InstanzID, string $GroupName, string $OptionsJSON);
```

Setzt Zigbee2MQTT-Gruppenoptionen. `OptionsJSON` muss ein JSON-Objekt sein, z.B. `{"transition":1}`.

Für `transition` ist eine endliche JSON-Zahl ab null Sekunden zulässig. `{"transition":0.5}` setzt eine halbe Sekunde, `0` schaltet die Überblendung aus und `null` entfernt die gespeicherte Option. Bei negativen Zahlen, Zahlen in Anführungszeichen und Wahrheitswerten liefert die Funktion vor dem Versand `false`. Eine im einzelnen Befehl angegebene Zeit hat Vorrang.

Typische Optionen sind `retain`, `transition`, `optimistic`, `qos`, `off_state`, `filtered_attributes` und `homeassistant`. Die Gruppeninstanz bietet dafür, soweit möglich, passende Editoren und eine Auswahl bekannter Payload-Attribute an.

---

### Z2M_StoreScene <!-- omit in toc -->

```php
bool Z2M_StoreScene(int $InstanzID, string $FriendlyName, int $SceneID, string $SceneName = '', int $GroupID = 0);
```

Speichert den aktuellen Zustand eines Geräts oder einer Gruppe als Szene. Optional kann ein Name und bei Geräteszenen eine Gruppen-ID mitgegeben werden.

---

### Z2M_AddScene <!-- omit in toc -->

```php
bool Z2M_AddScene(int $InstanzID, string $FriendlyName, string $SceneJSON);
```

Legt eine Szene mit vollständiger Szenendefinition an. `SceneJSON` muss ein JSON-Objekt enthalten, z.B. `{"ID":3,"name":"Abend","brightness":180}`.

---

### Z2M_RecallScene <!-- omit in toc -->

```php
bool Z2M_RecallScene(int $InstanzID, string $FriendlyName, int $SceneID);
```

Ruft eine gespeicherte Szene auf.

---

### Z2M_RemoveScene <!-- omit in toc -->

```php
bool Z2M_RemoveScene(int $InstanzID, string $FriendlyName, int $SceneID);
```

Entfernt eine Szene.

---

### Z2M_RemoveAllScenes <!-- omit in toc -->

```php
bool Z2M_RemoveAllScenes(int $InstanzID, string $FriendlyName);
```

Entfernt alle Szenen eines Geräts oder einer Gruppe.

---

### Z2M_RenameScene <!-- omit in toc -->

```php
bool Z2M_RenameScene(int $InstanzID, string $FriendlyName, int $SceneID, string $SceneName);
```

Benennt eine Szene um.

---

### Z2M_Bind <!-- omit in toc -->

```php
bool Z2M_Bind(int $InstanzID, string $SourceDevice, string $TargetDevice);
```

Erstellt ein Binding zwischen Quelle und Ziel ohne zusätzliche Cluster-Auswahl. Für neue Automationen ist `Z2M_BindWithOptions()` meistens flexibler.

---

### Z2M_BindWithOptions <!-- omit in toc -->

```php
bool Z2M_BindWithOptions(int $InstanzID, string $SourceDevice, string $TargetDevice, string $ClustersJSON, bool $SkipDisableReporting, string $SourceEndpoint = '', string $TargetEndpoint = '');
```

Erstellt ein Binding mit optionaler Cluster-Auswahl. `ClustersJSON` kann ein JSON-Array wie `["genOnOff"]` oder eine kommaseparierte Liste sein. Die optionalen Endpoint-Parameter akzeptieren jeweils eine ID oder einen Namen.

Bei Bindings und Unbindings bedeutet `true`, dass Zigbee2MQTT den Auftrag angenommen hat. Einzelne Cluster können trotzdem fehlgeschlagen sein. Zigbee2MQTT führt sie in der MQTT-Antwort unter `data.failed` auf. Die Skriptfunktionen liefern weiterhin einen booleschen Wert.

---

### Z2M_Unbind <!-- omit in toc -->

```php
bool Z2M_Unbind(int $InstanzID, string $SourceDevice, string $TargetDevice);
```

Entfernt ein Binding zwischen Quelle und Ziel ohne zusätzliche Cluster-Auswahl.

---

### Z2M_UnbindWithOptions <!-- omit in toc -->

```php
bool Z2M_UnbindWithOptions(int $InstanzID, string $SourceDevice, string $TargetDevice, string $ClustersJSON, bool $SkipDisableReporting, string $SourceEndpoint = '', string $TargetEndpoint = '');
```

Entfernt ein Binding mit optionaler Cluster- und Endpoint-Auswahl. Mit `SkipDisableReporting` kann verhindert werden, dass Zigbee2MQTT automatisch zugehöriges Reporting entfernt.

---

### Z2M_ClearBinds <!-- omit in toc -->

```php
bool Z2M_ClearBinds(int $InstanzID, string $DeviceName);
```

Fordert über `bridge/request/device/binds/clear` das Entfernen der Bindings an. Das Modul übergibt den Gerätenamen oder die IEEE-Adresse im Feld `target`. Prüfen Sie den neuen Stand nach der nächsten gültigen Geräteliste.

---

### Z2M_GetCachedDeviceEndpoints <!-- omit in toc -->

```php
string Z2M_GetCachedDeviceEndpoints(int $InstanzID, string $DeviceName);
```

Liefert die Endpunkte des Geräts aus der letzten gültigen Liste auf `bridge/devices` als JSON-Text, einschließlich `bindings` und `configured_reportings`, sofern vorhanden. Fehlen passende Daten, erhalten Sie `[]`. Die Abfrage liest ausschließlich den Cache der aktuellen Verbindung und des aktuellen Basistopics.

---

### Z2M_GetCachedNetworkDevices <!-- omit in toc -->

```php
string Z2M_GetCachedNetworkDevices(int $InstanzID);
```

Liefert den Gerätebestand ohne Coordinator als JSON-Liste oder `[]`, wenn keine Geräte verfügbar sind. Der Aufruf liest den Cache ohne MQTT-Anfrage. Gültige Meldungen auf `bridge/devices` aktualisieren ihn mit und ohne Retain-Flag. Für die Offline-Anzeige kann der ursprüngliche Bestand weiterhin sichtbar sein.

---

### Z2M_ConfigureReporting <!-- omit in toc -->

```php
bool Z2M_ConfigureReporting(int $InstanzID, string $DeviceName, string $Endpoint, string $Cluster, string $Attribute, int $MinimumReportInterval, int $MaximumReportInterval, string $ReportableChange, string $OptionsJSON);
```

Konfiguriert Zigbee Attribute Reporting; Minimum- und Maximum-Intervall werden in Sekunden angegeben. `ReportableChange` kann leer bleiben, wenn das Attribut keinen Change-Wert unterstützt. `OptionsJSON` darf als leerer String übergeben werden und muss bei Nutzung ein JSON-Objekt sein. Alle Parameter der PHP-Signatur müssen angegeben werden.

---

### Z2M_ReadReporting <!-- omit in toc -->

```php
string Z2M_ReadReporting(int $InstanzID, string $DeviceName, string $Endpoint, string $Cluster, string $AttributesJSON, string $ManufacturerCode);
```

Liest die Reporting-Konfiguration eines oder mehrerer Attribute. `AttributesJSON` kann ein JSON-Array oder eine kommaseparierte Attributliste sein. `ManufacturerCode` kann als leerer String übergeben werden, wenn kein herstellerspezifischer Code benötigt wird. Rückgabe ist ein JSON-String mit den Antwortdaten oder leer bei Fehler.

---

### Z2M_RequestNetworkmap <!-- omit in toc -->

```php
bool Z2M_RequestNetworkmap(int $InstanzID);
```

Fordert über `bridge/request/networkmap` asynchron `graphviz` mit Routen an. `true` bestätigt nur die lokale Übergabe. Die Bridge speichert erfolgreiche Antworten ohne Retain-Flag auf `bridge/response/networkmap` je Format in einer Variablen. Sie ordnet die Antwort keinem einzelnen Skriptaufruf zu. Für einen RAW-Scan mit eigener Transaktions-ID verwenden Sie die [Netzwerkkarte](../NetworkMap/README.md#skriptfunktionen).

---

### Z2M_HealthCheck <!-- omit in toc -->

```php
bool Z2M_HealthCheck(int $InstanzID);
```

Führt `bridge/request/health_check` aus und speichert das Ergebnis im Diagnosebereich der Bridge. `true` bedeutet, dass Zigbee2MQTT `healthy: true` gemeldet hat.

Für Health- und Koordinatorprüfungen gilt jeweils die zuletzt gestartete Prüfung, die eine erfolgreiche Antwort erhalten hat. Jeder Skriptaufruf gibt sein eigenes Ergebnis zurück. Ein älterer Aufruf kann die neuere Anzeige auch dann nicht überschreiben, wenn er später endet. Eine aktuelle Meldung auf `bridge/health` ohne `healthy` ergänzt die Diagnose und lässt das letzte Prüfergebnis bestehen.

---

### Z2M_CoordinatorCheck <!-- omit in toc -->

```php
bool Z2M_CoordinatorCheck(int $InstanzID);
```

Führt `bridge/request/coordinator_check` aus und zeigt fehlende Router im Diagnosebereich der Bridge an. `true` bedeutet, dass keine fehlenden Router gemeldet wurden.

---

### Z2M_ClearBridgeDiagnostics <!-- omit in toc -->

```php
bool Z2M_ClearBridgeDiagnostics(int $InstanzID);
```

Leert die gesammelten Bridge-Events, Warnungen/Fehler und Gerätediagnosen. Die letzten Health- und Coordinator-Check-Ergebnisse bleiben erhalten.

---

### Z2M_CreateBackupFile <!-- omit in toc -->

```php
string Z2M_CreateBackupFile(int $InstanzID);
```

Erstellt ein Zigbee2MQTT-Backup und speichert es als ZIP-Datei unter `IPSZigbee2MQTT/backups` im privaten Symcon-Datenverzeichnis. Der Rückgabewert ist der absolute Dateipfad oder ein leerer String bei Fehler.

Der Bridge-Wartungsbereich nutzt diese Funktion über die Schaltfläche **Backup-Datei erstellen**. Nach erfolgreicher Erstellung zeigt ein Popup den vollständigen Speicherpfad der ZIP-Datei an.

Da große Zigbee2MQTT-Data-Verzeichnisse länger benötigen können, wartet der Backup-Request bis zu fünf Minuten auf die Antwort von Zigbee2MQTT.

Die Backupdaten werden intern dateibasiert verarbeitet. Eine öffentliche Base64-Rückgabe und direkte Formular-Downloads werden bewusst nicht angeboten: Größere Zigbee2MQTT-Backups können sonst durch die Symcon-Ausgabegrenze mit `Output-Buffer exceeds Limit` abbrechen.

---

### Z2M_AddInstallCode <!-- omit in toc -->

```php
bool Z2M_AddInstallCode(int $InstanzID, string $Code);
```

Sendet einen Zigbee-3.0-Install-Code einmalig an Zigbee2MQTT. Der Code wird durch diese PHP-Funktion nicht in Symcon gespeichert.

Die Bridge-Konfiguration bietet zusätzlich einen optionalen lokalen Install-Code-Katalog mit Bezeichnung, maskierter Anzeige sowie Aktionen zum erneuten Senden, Bearbeiten und bestätigten Löschen. Das Speichern in diesem Katalog erfolgt ausschließlich über die Bridge-Konfiguration.

---

### Z2M_TouchlinkScan <!-- omit in toc -->

```php
string Z2M_TouchlinkScan(int $InstanzID);
```

Startet einen Touchlink-Scan. Der Aufruf wartet bis zu 70 Sekunden und kann die Zigbee-Kommunikation vorübergehend stören. Die gefundenen Geräte erscheinen im Wartungsbereich. Die Funktion liefert das Feld `data` der Antwort als JSON-Text oder bei einem Fehler eine leere Zeichenfolge.

---

### Z2M_TouchlinkIdentify <!-- omit in toc -->

```php
bool Z2M_TouchlinkIdentify(int $InstanzID, string $IeeeAddress, int $Channel);
```

Lässt ein per Touchlink-Scan gefundenes Gerät identifizieren.

---

### Z2M_TouchlinkFactoryReset <!-- omit in toc -->

```php
bool Z2M_TouchlinkFactoryReset(int $InstanzID, string $IeeeAddress = '', int $Channel = 0);
```

Startet einen Touchlink-Factory-Reset. Mit IEEE-Adresse und Kanal wird ein konkretes Scan-Ergebnis adressiert. Ohne Ziel setzt Zigbee2MQTT das nächstgelegene gefundene Touchlink-Gerät zurück; diese Funktion sollte nur bewusst genutzt werden.

---

### Z2M_SendBridgeAction <!-- omit in toc -->

```php
bool Z2M_SendBridgeAction(int $InstanzID, string $Action, array $Params = []);
```

Sendet eine dokumentierte Zigbee2MQTT-Aktion über `bridge/request/action`. Übergeben Sie den Aktionsnamen separat und die Parameter als PHP-Array. Das Modul entfernt `action` und `transaction` aus diesem Array, sendet `params` als Objekt und vergibt die Transaktions-ID selbst. Ein leerer Aktionsname ergibt `false`.

Beispiel:

```php
Z2M_SendBridgeAction($bridgeID, 'example/action', ['option' => 'value']);
```

---

### Z2M_RenameDevice <!-- omit in toc -->

```php
bool Z2M_RenameDevice(int $InstanzID, string $OldDeviceName, string $NewDeviceName);
```

Benennt ein Zigbee2MQTT-Gerät um. Danach ändert sich auch das MQTT-Topic des Geräts.

---

### Z2M_RemoveDevice <!-- omit in toc -->

```php
bool Z2M_RemoveDevice(int $InstanzID, string $DeviceName, bool $Force = false, bool $Block = false);
```

Entfernt ein Gerät aus Zigbee2MQTT. Ohne optionale Parameter fordert Zigbee2MQTT das erreichbare Gerät regulär auf, das Netzwerk zu verlassen.

Mit `Force = true` wird das Gerät nur aus der Zigbee2MQTT-Datenbank entfernt. Es behält dabei den Netzwerkschlüssel und kann bis zu einem Factory-Reset weiterhin kommunizieren. Mit `Block = true` wird das Gerät nach dem Entfernen zusätzlich zur Zigbee2MQTT-Blocklist hinzugefügt. Die Symcon-Geräteinstanz und ihre Variablen werden durch diese Funktion nicht gelöscht.

---

### Z2M_SetDeviceOptions <!-- omit in toc -->

```php
bool Z2M_SetDeviceOptions(int $InstanzID, string $DeviceName, string $OptionsJSON);
```

Setzt Zigbee2MQTT-Geräteoptionen über `bridge/request/device/options`. `OptionsJSON` muss ein JSON-Objekt sein, z. B. `{"transition":1}` oder `{"filtered_attributes":["battery"]}`.

Typische Optionen sind `transition`, `debounce`, `debounce_ignore`, `disable_automatic_update_check`, `disabled`, `filtered_attributes`, `filtered_cache`, `filtered_optimistic`, `icon`, `optimistic`, `qos`, `retain`, `retention`, `throttle`, `homeassistant` sowie gerätespezifische `definition.options`. Die Geräteinstanz zeigt hierfür passende Editoren an.

---

### Z2M_InterviewDevice <!-- omit in toc -->

```php
bool Z2M_InterviewDevice(int $InstanzID, string $DeviceName);
```

Liest Endpoints, Cluster und Basisattribute eines Geräts erneut ein. Der Vorgang kann bis zu zwei Minuten dauern. Batteriegeräte müssen vorher aufgeweckt werden.

---

### Z2M_ConfigureDevice <!-- omit in toc -->

```php
bool Z2M_ConfigureDevice(int $InstanzID, string $DeviceName);
```

Führt die gerätespezifische Zigbee2MQTT-Konfiguration erneut aus. Die Funktion ist nur erfolgreich, wenn die Zigbee2MQTT-Gerätedefinition eine Configure-Funktion bereitstellt. Batteriegeräte müssen vorher aufgeweckt werden.

---

### Z2M_CheckOTAUpdate <!-- omit in toc -->

```php
bool Z2M_CheckOTAUpdate(int $InstanzID, string $DeviceName);
```

Prüft, ob für das angegebene Gerät ein OTA-Update verfügbar ist.
`true` bedeutet, dass Zigbee2MQTT ein verfügbares Update meldet. `false` bedeutet entweder kein verfügbares Update oder einen Fehler bei der Anfrage.

---

### Z2M_CheckOTAUpdateWithUrl <!-- omit in toc -->

```php
bool Z2M_CheckOTAUpdateWithUrl(int $InstanzID, string $DeviceName, string $Url);
```

Prüft ein OTA-Update gegen einen eigenen OTA-Index. `Url` kann eine erreichbare URL oder ein lokaler Pfad aus Sicht der Zigbee2MQTT-Installation sein.

---

### Z2M_CheckOTADowngrade <!-- omit in toc -->

```php
bool Z2M_CheckOTADowngrade(int $InstanzID, string $DeviceName);
```

Prüft, ob für das angegebene Gerät ein OTA-Downgrade verfügbar ist.

---

### Z2M_CheckOTADowngradeWithUrl <!-- omit in toc -->

```php
bool Z2M_CheckOTADowngradeWithUrl(int $InstanzID, string $DeviceName, string $Url);
```

Prüft ein OTA-Downgrade gegen einen eigenen OTA-Index. `Url` kann eine erreichbare URL oder ein lokaler Pfad aus Sicht der Zigbee2MQTT-Installation sein.

---

### Z2M_PerformOTAUpdate <!-- omit in toc -->

```php
bool Z2M_PerformOTAUpdate(int $InstanzID, string $DeviceName);
```

Startet ein OTA-Update für das angegebene Gerät. Die Anfrage wird asynchron gesendet, da der Updatevorgang in Zigbee2MQTT länger dauern kann.
`true` bestätigt die lokale Übergabe an MQTT. Prüfen Sie Start, Fortschritt und Abschluss anhand der OTA-Meldungen.

---

### Z2M_PerformOTAUpdateWithUrl <!-- omit in toc -->

```php
bool Z2M_PerformOTAUpdateWithUrl(int $InstanzID, string $DeviceName, string $Url);
```

Startet ein OTA-Update mit einer eigenen Firmware-Datei oder einem eigenen OTA-Index. Die Anfrage wird asynchron gesendet.

---

### Z2M_PerformOTADowngrade <!-- omit in toc -->

```php
bool Z2M_PerformOTADowngrade(int $InstanzID, string $DeviceName);
```

Startet ein OTA-Downgrade für das angegebene Gerät. Die Anfrage wird asynchron gesendet.

---

### Z2M_PerformOTADowngradeWithUrl <!-- omit in toc -->

```php
bool Z2M_PerformOTADowngradeWithUrl(int $InstanzID, string $DeviceName, string $Url);
```

Startet ein OTA-Downgrade mit einer eigenen Firmware-Datei oder einem eigenen OTA-Index. Die Anfrage wird asynchron gesendet.

---

### Z2M_ScheduleOTAUpdate <!-- omit in toc -->

```php
bool Z2M_ScheduleOTAUpdate(int $InstanzID, string $DeviceName);
```

Plant ein OTA-Update für die nächste OTA-Anfrage des Geräts. Das ist besonders für batteriebetriebene Geräte hilfreich.

---

### Z2M_ScheduleOTAUpdateWithUrl <!-- omit in toc -->

```php
bool Z2M_ScheduleOTAUpdateWithUrl(int $InstanzID, string $DeviceName, string $Url);
```

Plant ein OTA-Update mit eigener Firmware-Datei oder eigenem OTA-Index für die nächste OTA-Anfrage des Geräts.

---

### Z2M_ScheduleOTADowngrade <!-- omit in toc -->

```php
bool Z2M_ScheduleOTADowngrade(int $InstanzID, string $DeviceName);
```

Plant ein OTA-Downgrade für die nächste OTA-Anfrage des Geräts.

---

### Z2M_ScheduleOTADowngradeWithUrl <!-- omit in toc -->

```php
bool Z2M_ScheduleOTADowngradeWithUrl(int $InstanzID, string $DeviceName, string $Url);
```

Plant ein OTA-Downgrade mit eigener Firmware-Datei oder eigenem OTA-Index für die nächste OTA-Anfrage des Geräts.

---

### Z2M_UnscheduleOTAUpdate <!-- omit in toc -->

```php
bool Z2M_UnscheduleOTAUpdate(int $InstanzID, string $DeviceName);
```

Hebt eine geplante OTA-Aktualisierung oder ein geplantes OTA-Downgrade für das angegebene Gerät wieder auf.

---

### Z2M_AbortOTAUpdate <!-- omit in toc -->

```php
bool Z2M_AbortOTAUpdate(int $InstanzID, string $DeviceName);
```

Bricht ein bereits angefordertes oder laufendes OTA-Update über die Zigbee2MQTT-API ab. Der Abbruch wird an Zigbee2MQTT übergeben; abhängig von Gerät und Funkstatus kann es einen Moment dauern, bis der neue Zustand in der OTA-Übersicht sichtbar wird.

## 8. Aktionen

Die Bridge wird über ihre Formularschaltflächen, bedienbare Statusvariablen und die oben aufgeführten PHP-Funktionen gesteuert. Eigene Aktionsvorlagen für Ablaufpläne werden für die Bridge nicht mitgeliefert; die [mitgelieferten Symcon-Actions](../actions/README.md) richten sich an Geräte und Gruppen.

## 9. Anhang

### 1. Changelog

[Changelog der Library](../CHANGELOG.md)

### 2. Spenden

Dieses Modul ist für die nicht kommerzielle Nutzung kostenlos, Schenkungen als Unterstützung für den Autor werden hier akzeptiert:

<a href="https://www.paypal.com/cgi-bin/webscr?cmd=_s-xclick&hosted_button_id=EK4JRP87XLSHW" target="_blank"><img src="https://www.paypalobjects.com/de_DE/DE/i/btn/btn_donate_LG.gif" border="0" /></a> <a href="https://www.amazon.de/hz/wishlist/ls/3JVWED9SZMDPK?ref_=wl_share" target="_blank">Amazon Wunschzettel</a>

### 3. Lizenz

[CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)
