# Regressionstests für Exposes und bestehende Automationen

[Geräteaktionen](DeviceCompatibilityTest.php), [Geräteupdates](DeviceUpdateCases.php) und [dynamische Listen](DynamicListTest.php) nutzen synthetische Definitionen. Modellnamen in den Tests dokumentieren Beispiele und dürfen das Ergebnis bei identischen Exposes nicht ändern. Der native Zoneneditor des Aqara FP400 hat einen eigenen Funktionsumfang.

## Ausführung

Im Wurzelverzeichnis mit PHPUnit 10.5 ausführen. Für eine PHAR-Installation den Befehl `phpunit` durch `php <Pfad zur PHPUnit-PHAR>` ersetzen.

```sh
phpunit -c tests/phpunit.xml --do-not-cache-result tests/DeviceCompatibilityTest.php tests/DynamicListTest.php
node --test tests/MeteredSwitchTileTest.cjs
phpunit -c tests/phpunit.xml --do-not-cache-result --fail-on-warning --fail-on-notice tests
```

## Kriterien für neue Fälle

| Änderung | Erwartetes Verhalten |
|---|---|
| Hersteller, Modell oder Firmware wechseln | Bei gleichbleibenden Exposes bleiben die Berechtigungen, Eingabegrenzen und Kachelfunktionen gleich. |
| Geänderte Rechte und Auswahlwerte | GET und SET getrennt prüfen. Für Befehle ergänzt das Modul weder einen fehlenden Schaltwert noch eine zusätzliche Enum-Stufe. Fehlerhafte Aufträge dürfen nicht teilweise gesendet werden. |
| Eigenschaft entfällt oder wird umbenannt | ID, letzter Wert, Referenzen, Archiv und eigene Aktionen bleiben bestehen. Die Standardaktion entfällt. Keine Befehlsumleitung, kein abgeleiteter Alarm aus `contact`. |
| Binäre Schaltwerte sind vertauscht | An derselben ID die bekannte Boolean-Bedeutung beim Empfang und Senden prüfen. Ungeklärte Zuordnungen und gesperrte Schlossaktionen erfordern eine bewusste Freigabe. |
| Liste mit passenden Elementen und Feldern | Typen, Grenzen und Auswahlwerte stammen aus dem Expose. `reported` beschreibt die eingegangene Liste. Fehlende Positionen bleiben geschützt. |
| Vollständige Listen empfangen | Mit `--filter ListSnapshot` gültige, fehlende, verkürzte, leere und unvollständige Listen prüfen. JSON nur aus der aktuellen Meldung übernehmen. Reihenfolge bei mehreren Listen, Retain, Pufferverlust, Fehler beim Schreiben und Neustart separat prüfen. |
| Manuelle Spannungsumstellung | `--filter ManualVoltage` prüft den expliziten Identwechsel, Erhalt der alten ID und erste mV-Meldung nach der Neuanlage. Keine automatische Migration. |
| Vollständige Listen schreiben | Mit `--filter WholeListAction` den MQTT-Befehl der Hauptvariable prüfen. Verschachtelte Arrays, SET ohne Rückmeldung, ungültige Einträge, Rechtewechsel, eigene Aktionen und Neustart abdecken. Keine Ergänzung aus alten Werten, keine künstliche Statusmeldung und kein Teilversand. |
| Positionsvariablen | Dezimalwerte, Einheit, binäre Zuordnung, gleiche Werte, geänderte Reihenfolge und Teilmeldungen prüfen. Alte String-Variablen, eigene Aktionen und IDs erhalten. Kein SET für Einzelpositionen. |
| Unabhängige Exposes | Wiederholte Enum-Werte und IDs sind zulässig. Keine Hex-Prüfung für Text. `alarm_active` allein löst kein Listenereignis aus. |
| Mehrere Listen am selben Gerät | Beliebige Property-Namen, Funktionsgruppen, verschachtelte Listen und Objekte gemeinsam prüfen. Teilmeldungen und lokale Wiederholungen dürfen keine Ereignisse anderer Listen auslösen. Mehrdeutige Properties und fehlende Positionen bleiben vor der Löschung geschützt. |
| Zugangscodes | Mit `--filter UserCode` die gemeinsame Übergabe von Platz und Code, Bestätigung beim Löschen, die Maskierung und den Schutz alter Einzelvariablen prüfen. Nur synthetische Eingaben und den Testclient verwenden. |
| Gesamt- und Einzelschalter | Bei gemeinsamem binärem `state` mit `ON`/`OFF` und getrennten Kanälen senden die Gesamttasten explizite Befehle unabhängig vom letzten Gesamtwert. |

Die [früheren Prüfungen](../docs/VERIFICATION.md#gerätekompatibilität-und-bestehende-automationen) zeigen, wie die damaligen Modellregeln entstanden. Für neue Fälle sind die aktuellen [Hinweise zur Migration](../Device/README.md#nach-einem-geräte--oder-converter-update) maßgeblich.

## Gelernte Tasteraktionen

Mit `--filter ButtonAction` in [DeviceCompatibilityTest.php](DeviceCompatibilityTest.php) den Empfang von schreibgeschützten `action`-Enums und Textwerten prüfen. Die [Testfälle](DeviceUpdateCases.php) vergleichen Rohwerte, übersetzte Beschriftungen, Mehrfachbetätigungen, benutzerdefinierte Darstellungen und die fehlenden Übersetzungen im Gerät und im Bridge-Bericht. Der einmalige Hinweis darf nach dem Neustart nicht erneut erscheinen. Ungültige und gespeicherte MQTT-Meldungen, andere Enums, Schreibbefehle und Gerätewechsel separat prüfen.

## Ereignisse in Arbeitspaket 16

Die [Ereignistests](ConverterCompatibilityCases.php) simulieren unter anderem Meldungen von Tastern und Bewegungssensoren. Ein verworfenes Telegramm erzeugt keinen Aufruf von `ReceiveData`. Eine folgende Meldung zur Verbindungsqualität prüft, dass die gespeicherte Aktion im Modul nicht erneut ausgelöst wird.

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
- Der Kernel-Stub zeigt Wertänderungen und Schreibvorgänge. Die Ausführungsreihenfolge produktiver Ereignisskripte, einen vollständigen Dienstneustart und das Verhalten echter Hardware deckt er nur eingeschränkt ab.
- Ergänzend prüfen die Tests [Konkurrenz](MQTTConcurrencyTest.php), [Wiederverbindung](MQTTReconnectTest.php), [Empfänger](MQTTCommandRoutingTest.php) und [Transaktionen](MQTTTransactionResponseTest.php).
