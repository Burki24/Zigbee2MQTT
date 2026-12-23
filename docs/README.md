# Dokumentation / Documentation

## Benutzeranleitungen / User guides

- [Deutsch](../README.md) / [English](../README.en.md): Installation, Upgrade von 5.x auf 6.0, Voraussetzungen und Übersicht.
- [Testing 7.0 – Änderungen von Build 2661 bis 2828](TESTING_7.0_2661-2828.md) mit Hinweisen zum Update und zu bestehenden Automationen.
- [Beta-Hinweise / Beta release notes](BETA_RELEASE_NOTES.md): synchronisierte Texte in Deutsch und Englisch, einschließlich Erkennen-Migration und WebFront-Einschränkung.
- [Changelog Deutsch](../CHANGELOG.md) / [English changelog](../CHANGELOG.en.md): konsolidierter Vergleich mit der letzten Beta 5.43.
- [Historische Änderungsnotizen](CHANGELOG_HISTORY.md): deutsche Entwicklungschronik und ältere 5.x-Einträge; Zwischenstände sind keine aktuelle Bedienungsanleitung.

Alle Modulverzeichnisse und `actions/` enthalten deutsche und englische READMEs. Die englischen Texte beschreiben denselben aktuellen Funktionsumfang. Screenshots können deutsche Oberflächen zeigen.

All module directories and `actions/` include German and English READMEs covering the current functionality. Screenshots may show the German interface. Historical German development notes are retained as history rather than presented as current release behavior.

## Entwicklung und Nachweise / Development and evidence

- [Prüfnachweis / Verification](VERIFICATION.md) – Geräteereignisse, Lichtgruppen, Szenen, Gerätekompatibilität, MQTT-Befehle, dynamische MQTT-Listen, FP400-Praxistests, Erkennen-Migration, Dokumentationsprüfung, Abgleich mit Beta 5.43 und Grenzen der Prüfungen.
- [Arbeitsplan / Work plan](WORK_PLAN.md) – Prioritäten aus den Änderungsberichten, Versionsabnahme 18.10 und Ergebnisse der Pakete 10 bis 19.
- [Praxisabschluss 18.8b und 18.9 / Live verification](VERIFICATION.md#praxisabschluss-188b-und-189) – Listenempfang, Ereignisreihenfolge und Spannungsumstellung auf Build 2826.
- [Geräteaktualisierungen 18.6 / Device updates](VERIFICATION.md#186--geräteaktualisierungen-und-automationen) – gekoppelte Befehle, Typwechsel, Schreibrechte und Bestandsprüfung.
- [Entwicklungsvergleich 18.5 / Development comparison](VERIFICATION.md#185--ergebnis-des-entwicklungsvergleichs) – Converter 26.145.0, Auswirkungen auf bestehende Automationen und Grenzen der lokalen Prüfung.
- [Bereichsmasken / FP400 area masks](VERIFICATION.md#arbeitspaket-19--bereichsmasken-des-fp400) – Direktabfrage, Sicherungsformate und [Praxisprüfung beider Übersichten](VERIFICATION.md#praxisprüfung-der-beiden-übersichten) mit automatischer Beschriftung.
- [Abschluss 18.1 bis 18.4 / Compatibility checks](VERIFICATION.md#vorprüfung-für-arbeitspaket-18) – Gerätebefehle, Tastenereignisse, Variablenwartung und [Praxisprüfung des Endpunkt-Caches](VERIFICATION.md#praxisprüfung-der-cache-korrekturen).
- [Abschluss 17 / Final checks](VERIFICATION.md#abschluss-von-arbeitspaket-17) – Geräteantworten, Karte, Endpunkte und WebP-Gerätebilder.
- [Reporting / Reporting attributes](VERIFICATION.md#reporting-attribute-und-antwortgröße) – Attributnamen, Dubletten und Antwortgröße mit Extension 6.18.
- [Geräteinterviews / Device interviews](VERIFICATION.md#geräteinterviews-und-endpunkte) – manuelle und OTA-Abläufe, Endpunktwechsel, Gruppen, Bindings und Reporting.
- [Ereignisse / Events](VERIFICATION.md#tastendrücke-und-bewegungsmeldungen) – Tastendrücke, Bewegungsmeldungen und Reihenfolge der Variablenaktualisierungen.
- [Skriptbefehle / Script commands](VERIFICATION.md#skriptbefehle-und-geänderte-exposes) – Schreibschutz, unterstützte Empfindlichkeitsstufen und Rückwechsel der Gerätebeschreibung.
- [Spannungswerte / Voltage readings](VERIFICATION.md#spannungswerte-und-einheiten) – Umrechnung, Einheiten der Kanäle, Archiv und Grenzen des Bestandsvergleichs.
- [Große RAW-Netzwerkkarten / Large RAW network maps](VERIFICATION.md#raw-export) – abgeschlossene Größen-, Datei- und Blockprüfung einschließlich beider gespeicherten Karten im Produktivsystem.
- [Exposes und Bestandsvariablen / Exposes and existing variables](../tests/DeviceCompatibility.md) – maßgebliche Regeln für Geräteaktionen, Migration und Regressionstests.
- [Simulator Deutsch](../tests/DeviceSimulator/README.md) / [English simulator guide](../tests/DeviceSimulator/README.en.md): isolierte MQTT-Simulation ohne Funkhardware.
- [Übersetzungssuche](SymconScripts/FindMissingTranslations.php): bewusst auszuführendes Symcon-Skript, das standardmäßig einen Bericht als Stringvariable unterhalb des Skripts erzeugt. `refreshInstancesBeforeScan` ist standardmäßig aus; die Aktivierung kann Instanzen neu übernehmen und MQTT-Kommunikation auslösen. Nur nach Prüfung der Optionen verwenden.

The translation scanner is a manually executed Symcon script. By default it creates a report variable beneath the script. Its optional pre-scan refresh is disabled; enabling it reapplies instance configuration and can cause MQTT traffic. Review the settings before running it. It does not automatically install translations or publish anything.

`tests/stubs` and `.style` are external submodules. Their upstream READMEs are maintained by their respective projects and are not translated or rewritten as part of the library's user documentation.

## Arbeitspaket 6 – Aqara FP400 / Work package 6

**Abgeschlossen am 18.12.2026 · Completed on 18 December 2026** · [Prüfnachweis / Verification](VERIFICATION.md#aqara-fp400)

- [x] **6.1–6.2** – Im [Zoneneditor](../FP400ZoneEditor/README.md) die Zonenliste direkt vom Sensor lesen und Nummern, Masken, Aktivierungszustände und lokale Namen manuell sichern.

  Read the zone list directly from the sensor and manually back up zone IDs, masks, enabled states and local names in the [zone editor](../FP400ZoneEditor/README.en.md).

- [x] **6.3** – Sicherungen verwalten, importieren, exportieren und einzeln nach Bestätigung löschen.

  Manage, import and export backups and confirm individual deletions.

- [x] **6.4** – Sicherung mit den direkt ausgelesenen Gerätezonen vergleichen und Maskenunterschiede grafisch darstellen.

  Compare a backup with a fresh direct read and display mask differences on the grid.

- [x] **6.5** – Gerätestand erneut prüfen, ausgewählte Zonen nach Bestätigung wiederherstellen und Fortschritt pro Zone anzeigen.

  Recheck the device state, restore selected zones after confirmation and show progress for each zone.

- [x] **6.6** – Teilabbrüche, konkurrierende Aufträge, Speicherfehler und verlorene Rückmeldungen der Wiederherstellung lokal mit simuliertem Sensor prüfen.

  Test partial restores, intervening commands, storage failures and lost status updates locally with a simulated sensor.

- [x] **6.7** – Direktabruf, Sicherung und Vergleich in der nativen Kachel mit Build 2685 ohne temporäre Feldkorrektur prüfen.

  Verify direct reads, backup and comparison in the native tile on build 2685 without a field-order workaround.

- [x] **6.8–6.9** – Aktivierungszustand, geänderte Maske, fehlende Zone und mehrere Zonen am Sensor wiederherstellen. Testzonen und Testsicherung entfernen und den Ausgangszustand bestätigen.

  Restore an enabled state, a changed mask, a missing zone and multiple zones on the sensor. Remove the test zones and temporary backup and verify the original state.

- [x] **6.10a–f** – Entfallene Listenfelder schützen und die zehn optionalen [Statusvariablen](../Device/README.md) einschließlich ihrer Aktualisierungsreihenfolge prüfen.

  Protect fields at removed list positions and verify the ten optional [status variables](../Device/README.en.md) and their update order.

- [x] **6.11** – Praxisergebnisse, Regressionstests und Prüfgrenzen dokumentieren und Arbeitspaket 6 abschließen.

  Record device tests, regression results and coverage limits and close work package 6.

## Arbeitspaket 7 – Weitere dynamische Gerätelisten / Work package 7 – Other dynamic device lists

**Abgeschlossen am 19.12.2026 · Completed on 19 December 2026** · [Prüfnachweis / Verification](VERIFICATION.md#dynamische-mqtt-listen)

- [x] **7.1** – Den Prüfauftrag aus 6.10g übernehmen und für Variante E+ vollständige Listen, Teilmeldungen und Ereignisse unterscheiden.

  Complete the investigation transferred from 6.10g and distinguish full lists, partial reports and events for variant E+.

- [x] **7.2–7.3** – [Regressionstests](../tests/DynamicListTest.php) für verkürzte, leere und umsortierte Listen sowie fehlende Felder ergänzen. Sieben Listen anhand der Exposes erkennen und gemeinsam auswerten.

  Add regression tests for shorter, empty and reordered lists and missing fields. Identify seven supported lists by their exposes and process them through shared logic.

- [x] **7.4** – Entfallene und unbestätigte Listenfelder in der lokalen und zentralen Variablenwartung schützen. IDs, letzte Werte, Archive und Referenzen erhalten.

  Protect missing and unconfirmed fields in local and centralized maintenance. Preserve IDs, last values, archives and references.

- [x] **7.5** – Für [Automationen](../Device/README.md) je Liste zwei optionale, schreibgeschützte Variablen für Meldungsstatus und Anzahl bereitstellen.

  Provide two optional read-only variables per list for [automations](../Device/README.en.md), one for report status and one for count.

- [x] **7.6 und 7.6.1** – Ereignisreihenfolge und Neustartverhalten prüfen. Vier Fehler bei überlappenden Meldungen, Kontextwechseln, Wiederholungen und Alarmen beheben und mit elf zusätzlichen Testfällen absichern.

  Check event order and restart behavior. Fix four issues involving overlapping reports, context changes, retries and alarms and cover them with eleven additional test cases.

- [x] **7.7** – Regression und Dokumentation prüfen. Am FP400 den Übergang von einer unbekannten Liste über ein erkanntes Ziel zur leeren Liste nachweisen und die Prüfgrenzen festhalten.

  Verify regressions and documentation. Confirm the transition from an unknown list to one target and then an empty list on the FP400 and record coverage limits.
