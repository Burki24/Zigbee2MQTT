# Gerätekompatibilität – Regressionstests aus den Arbeitspaketen 9, 11 und 14

[ConverterCompatibilityCases.php](ConverterCompatibilityCases.php) ergänzt die bestehende Testklasse ab Build 2759. Der MQTT-Client zeichnet Befehle auf. Das Testgerät protokolliert reguläre und direkte Wertzuweisungen getrennt, weil Helligkeit und Spannung den direkten Weg verwenden. Für die automatisierten Nachweise und die Grenzen der Simulation siehe [Verification](../docs/VERIFICATION.md).

## Arbeitspaket 9

[DeviceCompatibilityTest.php](DeviceCompatibilityTest.php) prüft den Gerätevertrag aus Teilpaket 9.6. Grundlage ist Modul 7.0, Build 2746, Commit `eed5796`. Die Tests prüfen die erwarteten Ergebnisse nach einer Korrektur. Alle Fälle werden im normalen PHPUnit-Lauf entdeckt. Es gibt keine erwarteten Ausnahmen für einen fehlerhaften Modulstand.

## Ausführung

Im Wurzelverzeichnis mit PHPUnit 10.5 ausführen. Für eine PHAR-Installation den Befehl `phpunit` durch `php <Pfad zur PHPUnit-PHAR>` ersetzen.

```sh
phpunit -c tests/phpunit.xml --do-not-cache-result tests/DeviceCompatibilityTest.php
phpunit -c tests/phpunit.xml --do-not-cache-result --exclude-group ap9-regression tests/DeviceCompatibilityTest.php
phpunit -c tests/phpunit.xml --do-not-cache-result --group ap9-regression tests/DeviceCompatibilityTest.php
phpunit -c tests/phpunit.xml --do-not-cache-result --fail-on-warning --fail-on-notice tests
```

Der zweite Lauf isoliert bestehende Verträge für die Diagnose. Der dritte Lauf reproduziert die anfänglichen Fehlerszenarien. Die Gruppe `ap9-regression` bezeichnet die Herkunft eines Tests und bleibt nach seiner Korrektur ausführbar. Für die Abnahme zählt der vollständige Lauf ohne Ausschluss. Die ganze neue Klasse ist auch über `--group device-compatibility` auswählbar.

## Ergebnisse auf dem Ausgangsstand

Der ursprüngliche Testbestand bestand mit 981 Tests und 10.833 Assertions. In 9.7 bestehen 50 weitere Kontrollen mit 2.122 Assertions. Die 53 Fälle der Gruppe `ap9-regression` schlagen auf dem Ausgangsstand fehl. Mehrere Datensätze und Befehlswege können dieselbe Ursache haben. Die Zahlen sind ein Vergleichsstand und kein freizugebendes Fehlerbudget.

| Fälle aus 9.6 | Fehlerfälle | Reproduktion und erwartetes Verhalten |
|---|---:|---|
| T01–T02 · Sunricher | 5 | Nach dem Wechsel von UNLOCK/LOCK auf LOCK/UNLOCK kippen Empfang und Versand über Formular und Bridge. Der bestehende Boolean muss seine Bedeutung behalten. Ein vorhandener Ident ohne belegte frühere Richtung darf keinen Boolean-Befehl auslösen. |
| T03–T04 · Moes | 9 | Bei der Bodenfühlervariante bleiben 37 alte Aktionen erhalten. Cache-Daten aktualisieren historische Werte. Sieben Eingänge lassen entfallene Schreibbefehle durch. Erwartet wird eine lokale Sperre vor der ersten Veröffentlichung. Die andere Variante, Sensorwahl, Bodenwert und das Preset program bleiben verfügbar. |
| T05–T06 · Yale | 10 | Boolean- und Stringaktionen erzeugen ON/OFF. Die Bestandsaktion sendet ohne Aktivierung. Der Batterieendpunkt akzeptiert einen Schlossbefehl. Reihenfolge, Wiederholung einer gespeicherten Aktion und ungültige Werte verletzen den Vertrag. Ein echter zweiter Tastenvorgang muss weiter aktualisieren. |
| T07, T12 · SONOFF | 3 | Bei widersprüchlicher Firmware bleibt ein Schreibweg offen. Nach Entfall bleibt eine Aktion aktiv. Entfernt die Bridge das Expose während der erfolgreichen Probe, wird der Schreibauftrag trotzdem gesendet. Nur die bereits begonnene Probe ist dann zulässig. |
| T08–T09, T13 · Mehrkanalschalter | 15 | Legacy-Paare, doppelte Endpunktschlüssel, gemischte Gesamt- und Einzelbefehle sowie widersprüchliche Topics werden weitergereicht. OFF und TOGGLE können ON erzeugen. Ein nicht angelegter Zusatzschlüssel verursacht einen Typfehler. Auswahl, direkte Aktion und Wartung unterscheiden alte Diagnosedaten unzureichend von regulären Kanälen. |
| T10–T13 · IMOU | 11 | Beim simulierten Wechsel auf contact wird die bisherige Alarm-ID falsch oder gar nicht aktualisiert. Alte, ungültige und gespeicherte Werte, Sabotage, Erstanzeige und Rückwechsel sind gesondert geprüft. Der Altalarm kann ohne registrierte Referenz zum Löschkandidaten werden. |

Die Kanalmatrix umfasst 69 Einzelkanäle, 414 zulässige geordnete Paare moderner Varianten und 20 abzulehnende Legacy-Paare. Prüfgegenstand ist die Symcon-seitige MQTT-Nutzlast. Die Tests simulieren fehlerhafte Echos unabhängig vom installierten Converter. Grundlage sind [Converter 26.144.0](https://github.com/Koenkk/zigbee-herdsman-converters/releases/tag/v26.144.0), [Zigbee2MQTT #34071](https://github.com/Koenkk/zigbee2mqtt/issues/34071) und der vorgeschlagene [IMOU-Wechsel #14219](https://github.com/Koenkk/zigbee-herdsman-converters/pull/14219). Die IMOU-Szenarien setzen keine Veröffentlichung dieses Vorschlags voraus.

## Gemeinsame Prüfung und Migration in 9.8

Die Gruppe `ap9-core` ergänzt 13 Prüfungen für den gemeinsamen Code. Sie umfasst abgebrochene und beschädigte Migrationen, ungültige Gerätedaten, Wechsel der Zuordnung, Pufferverlust, historische Variablen, Leserechte sowie direkte und instanzübergreifende Befehle. Bei gemischten Zeitplandaten muss ein ungültiges Feld den gesamten Schreibauftrag stoppen. Im Empfang bleiben gültige Nachbarfelder nutzbar.

```sh
phpunit -c tests/phpunit.xml --do-not-cache-result --group ap9-core tests/DeviceCompatibilityTest.php
```

Auf dem Zwischenstand 9.8 bestanden 50 Kontrollen, 13 neue Fälle und 45 der 53 ursprünglichen Fehlerfälle. Offen waren fünf IMOU-Fälle zur Alarm-ID und drei zur Kachel.

## Geräteprüfung in 9.9 und Abschluss in 9.10

Alle 53 ursprünglichen Fehlerfälle sind behoben und bleiben dauerhaft aktiv. Die [IMOU-Prüfungen](ImouCompatibilityCases.php) sind in die Geräteklasse eingebunden. Die [zusätzlichen Kanalprüfungen](ChannelCompatibilityTest.php) gehören zur selben PHPUnit-Gruppe. Alle 144 Fälle lassen sich gemeinsam ausführen.

```sh
phpunit -c tests/phpunit.xml --do-not-cache-result --group device-compatibility tests
```

Der simulierte Formularablauf prüft die einmalige Auswahl beider Sunricher-Richtungen und die Yale-Freigabe bis zum abgefangenen Versand. Ein falscher Endpunkt, eine andere IEEE-Adresse, eine ersetzte Variable und eine veraltete Bestätigung dürfen keine Entriegelung bewirken. Die Yale-Kachel trennt einzelne Meldungen, Retain, Sabotage, Blockaden und konsistente Zustandspaare. Der Test für die sieben zusätzlichen Aktionen folgt dem [Yale-Converter](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/devices/yale.ts#L352-L398). Die generische TOGGLE-Angabe ist für die betroffenen [Legacy-Schalter](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/lib/legacy.ts#L5113-L5123) und [modernen Datenpunkte](https://github.com/Koenkk/zigbee-herdsman-converters/blob/v26.144.0/src/lib/tuya.ts#L1627) kein Nachweis der Unterstützung.

## Zemismart ZMS-206EU-3 in 9.11

Die fünf Fälle der Gruppe `ap9-zemismart` ergänzen die 144 Fälle aus 9.10. Sie prüfen getrennte Kanal- und Gesamtmeldungen, identische und gespeicherte Werte, alte Kachelaufrufe, beide Befehlsrichtungen, fehlende Berechtigungen, eigene Aktionen und andere Geräte. [MeteredSwitchTileTest.cjs](MeteredSwitchTileTest.cjs) führt das eingebettete Skript mit einem simulierten DOM aus. Die Scrollregeln werden zusätzlich im Browser geprüft.

Für 9.11i prüft ein zusätzlicher Test die nutzbare Höhe bei 192 × 164 Pixeln anhand der CSS-Regeln. Er berücksichtigt die eigene Zeile der Gesamtbeschriftung, beide Tastenreihen, Abstände und den Fokusrahmen. Vor der Korrektur standen 96 von mindestens 107 Pixeln zur Verfügung. Die [Browserprüfung](../docs/VERIFICATION.md) ergänzt diese Rechnung um echte Scrollereignisse und wiederholte Zustandsmeldungen.

```sh
phpunit -c tests/phpunit.xml --do-not-cache-result --group ap9-zemismart tests/DeviceCompatibilityTest.php
node --test tests/MeteredSwitchTileTest.cjs
```

## Spannungswerte in Arbeitspaket 14

Der Filter `--filter testVoltage` in [DeviceCompatibilityTest.php](DeviceCompatibilityTest.php) startet die 14 Fälle für Spannung und Einheiten. Die Tests vergleichen MQTT-Rohwert und Symcon-Wert, protokollieren direkte und reguläre Schreibvorgänge und öffnen die Archivansicht der Schalterkachel mit synthetischen Messpunkten. Die [Ergebnisse](../docs/VERIFICATION.md#spannungswerte-und-einheiten) enthalten die Grenzfälle und den rein lesenden Bestandsvergleich.

## Skriptbefehle in Arbeitspaket 15

Die [13 Fälle](ConverterCommandCases.php) laufen in [DeviceCompatibilityTest.php](DeviceCompatibilityTest.php) mit dem Filter `--filter 'test(Tongou|WritableTuya|UnknownConverter|PhilipsHardware|AtlanticQuiet|SonoffZero|MoesFault)'`. Der Testclient prüft auch den Empfänger bei Befehlen aus einer zweiten Instanz. Beim Rückwechsel der Moes-Definition während der Probe darf nur die Probe erscheinen. Die [Ergebnisse](../docs/VERIFICATION.md#skriptbefehle-und-geänderte-exposes) unterscheiden die angebotene Auswahl von den tatsächlich im Converter implementierten Stufen.

## Ereignisse in Arbeitspaket 16

Die [acht Fälle](ConverterCompatibilityCases.php) starten in [DeviceCompatibilityTest.php](DeviceCompatibilityTest.php) mit `--filter 'test(EnOcean|IkeaMotion|AqaraMotion)'`. Die beiden EnOcean-Folgen bilden die Ausgabe des Converters mit und ohne verspätete Kopie ab. Ein verworfenes Telegramm erzeugt keinen Aufruf von `ReceiveData`. Eine folgende Meldung zur Verbindungsqualität prüft, dass die gespeicherte Aktion im Modul nicht erneut ausgelöst wird.

Der Kernel-Stub speichert Sekunden. Die Tests setzen vor der nächsten Meldung nur seine beiden Zeitfelder auf unterschiedliche feste Ausgangswerte und prüfen sie danach getrennt. Der Testclient erfasst den Versand, die Testinstanz protokolliert die Variablenschreibvorgänge. Bei IKEA liest sie unmittelbar nach dem Schreiben von `action` auch `occupancy`. [Prüfnachweis und Grenzen](../docs/VERIFICATION.md#tastendrücke-und-bewegungsmeldungen).

## Reporting-Attribute

- `node --test --test-name-pattern="reporting:" tests/ExtensionsTest.cjs` prüft die Extension mit gemeinsam genutzten Attributobjekten, Rückverweisen, alten Feldnamen und numerischen IDs. Der Größenvergleich im automatisierten Test verwendet bewusst große synthetische Befehlstabellen und Binding-Ziele. Das Prüfziel von weniger als 5.000 Byte gilt nur für diese Testdaten.
- `phpunit -c tests/phpunit.xml --filter testInterviewReporting tests/DevicesTest.php` prüft die sechs sichtbaren Einträge aus zehn Rohzeilen, die Endpunktanzahl der Reportings, die Auswahl von Spannung neben Wirkleistung und den Schutz unvollständiger Altbestände. Die gespeicherten Zeilen bleiben unverändert.
- Der [Vergleich mit den originalen Clusterdefinitionen](../docs/VERIFICATION.md#reporting-attribute-und-antwortgröße) ist ein zusätzlicher lokaler Nachweis. Die Tests benötigen weder eine installierte Herdsman-Bibliothek noch eine laufende Bridge.


## Geräteinterviews und Endpunkte

Mit `phpunit -c tests/phpunit.xml --filter testInterview tests` die Geräte-, Gruppen-, Bridge- und Routingfälle gemeinsam ausführen. Für die Extension `node --test --test-name-pattern="interview:" tests/ExtensionsTest.cjs` verwenden. Beide Läufe arbeiten ohne Funkgerät.

- [Geräteabruf](DeviceCompatibilityTest.php) prüft konkurrierende Formular- und Sammelabfragen in beiden Reihenfolgen, die Variablenwartung und die Übernahme eines bestätigten Endpunktwechsels ohne alte Bindings.
- [Gruppen](GroupTest.php) prüfen Szenen und Lichtfunktionen bei unvollständigen Mitgliedern und älteren Antworten. [Bridge](BridgeTest.php) prüft Topic und Zeitlimit des Interviewauftrags.
- [MQTT-Versand](MQTTCommandRoutingTest.php) prüft die veröffentlichten Topics vor und nach einem Wechsel von 1 auf 2. [Reporting](DevicesTest.php) unterscheidet leere und numerische Herstellercodes.
- [Extension](ExtensionsTest.cjs) simuliert neu aufgebaute Endpunkte und unvollständige Mitglieder. [Auslöser und Prüfgrenzen](../docs/VERIFICATION.md#geräteinterviews-und-endpunkte) beim nächsten Versionswechsel erneut abgleichen.


## Nachweisgrenzen und ergänzende Tests

- Die Instanz läuft mit Symcon-Stubs, synthetischen Gerätebeschreibungen und dem vorhandenen [MQTT-5-Testclient](fixtures/DiscoveryMqtt5Client/module.php). Er zeichnet klassische Nachrichten, Proben und bestätigte Anfragen auf. Auch ein einziger unerlaubter Versand verletzt die Sperre. Ein simuliertes `ok` prüft die Transaktionszuordnung und bestätigt keine physische Schaltung.
- Die Schreibfolge wird beim erfolgreichen Aufruf von `SetValue` erfasst. Der Test für den ersten false-Wert prüft zusätzlich die Zeitfelder des Kernel-Stubs. Damit sind identische Meldungen auch innerhalb derselben Sekunde unterscheidbar. Die tatsächliche Ausführungsreihenfolge mehrerer produktiver Ereignisskripte bleibt offen.
- T12 nutzt leere Puffer mit erneutem ApplyChanges, falsche IEEE-Angaben, einen erfolglosen Definitionsabruf und eine zweite Meldung innerhalb eines Schreibvorgangs. Die Tests ergänzen [Konkurrenz](MQTTConcurrencyTest.php) und [Wiederverbindung](MQTTReconnectTest.php). Ein vollständiger Neustart des Symcon-Dienstes sowie Parallelität mehrerer Kernel-Threads sind damit nicht nachgewiesen.
- T13 berücksichtigt Aktionsskripte, eigene Darstellung, Archivierung, Referenzen, abgewählte Variablen und die Wartung nach Pufferverlust. Die Schutzprüfung ohne registrierte Referenz bildet den Fall einer nur per Nummer genutzten Variable nach.
- T14 umfasst die sieben Schreibwege bei Moes, Endpunkt- und Fremdtopics, Teilfehler und Zeitüberschreitungen. Die vorhandenen [Empfängertests](MQTTCommandRoutingTest.php) und [Transaktionstests](MQTTTransactionResponseTest.php) decken ergänzend Gruppen, wiederverwendete Namen und Teilantworten ab.
- Die Formularstruktur und die Aktionen sind mit Stubs geprüft. Für die spätere Praxisprüfung und die Grenzen der lokalen Browserprüfung gilt der [Prüfnachweis](../docs/VERIFICATION.md).
