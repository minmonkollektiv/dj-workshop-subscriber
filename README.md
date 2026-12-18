# DJ Workshop Subscriber

Eine eigenständige, datensparsame PHP-Webapp für die Anmeldung zu einem DJ-Workshop. Sie ist für PHP 8.2 oder neuer, MariaDB und den Betrieb auf ALL-INKL Privat+ ausgelegt.

## Funktionen

- Ein konfigurierbarer Workshop mit Claim, Datum, verlinkbarem Ortsnamen, Kartenlink und Startzeit, Slotanzahl, einheitlicher Slotdauer und Pause.
- Sofortige Reservierung ohne Warteliste; pro DJ-Name ist jeweils eine aktive Buchung möglich.
- Buchung mit DJ-Name und optionaler E-Mail-Adresse. Die E-Mail wird nur für den einmaligen Versand verarbeitet und nicht in der App-Datenbank gespeichert.
- Ohne E-Mail wird ein zufälliger Verwaltungscode einmal angezeigt. Mit E-Mail wird ein persönlicher Verwaltungslink versendet.
- Eigene Verwaltungsansicht zum Ändern des Slots oder Absagen. Änderungen sind bis zum Beginn des gebuchten Slots möglich.
- Kalenderdatei (`.ics`) für den gebuchten Slot nach der Buchung und in der Verwaltungsansicht, mit Erinnerung zwei Stunden vorher. Sie enthält nur Workshopdaten (Titel, Zeit, Ort), keinen DJ-Namen und keinen Verwaltungslink. So gibt es eine Erinnerung, ohne dass die App Kontaktdaten speichert.
- Adminbereich zum Ändern des Workshopplans, Bearbeiten und Absagen einzelner Buchungen, Mailversand-Test und Zurücksetzen der Buchungen. Ein druckbarer Ablaufplan (`print.php`) listet alle Slots mit DJ-Namen und Platz für Notizen.
- Der Adminbereich hat zwei Seiten: „Workshop-Tag“ (Teilnehmer bzw. Lostopf, Live-Anzeige, Ablaufplan) und „Einstellungen“ (Workshop, Datenschutz, Zeitzone, E-Mail, Zugang). Während der Workshop läuft, öffnet der Adminbereich auf „Workshop-Tag“ und die Einstellungen sind schreibgeschützt; „Trotzdem bearbeiten“ entsperrt sie für die laufende Sitzung.
- Öffentliche Live-Anzeige (`live.php`) für Beamer oder Monitor an den Decks: aktueller und nächster Slot mit Countdown, berechnet nach der Serverzeit. Nach dem Workshop zeigt sie das Line-up, bis die Buchungen gelöscht werden. Abstrakte Hintergrund-Visuals reagieren über das Mikrofon auf die Musik oder bewegen sich ohne Mikrofon langsam und zufällig; im Adminbereich lassen sie sich abschalten, eines von zehn Motiven wählen oder alle 2 Minuten zufällig wechseln und die Mikrofon-Empfindlichkeit einstellen. Das Mikrofon-Signal wird nur im Browser ausgewertet. Die Anzeige hält den Bildschirm wach (Screen Wake Lock, nur über HTTPS), hat einen Vollbild-Knopf (auch Taste F) und blendet den Mauszeiger nach drei Sekunden ohne Bewegung aus.
- Zwei Anmeldemodi, umschaltbar im Adminbereich, solange es keine Buchungen gibt: „Slot wählen“ (Standard) oder „Lostopf“. Im Lostopf tragen sich DJs ohne Slot-Wahl in eine Liste ein; jeder Slot wird automatisch und zufällig gezogen, sobald der vorherige beginnt (der erste eine Slotlänge plus Pause vor Beginn). Die Ziehung läuft bei normalen Seitenaufrufen, etwa durch die Live-Anzeige, und braucht keinen eigenen Cronjob. Hat ein laufender Slot noch niemanden, etwa weil in seinem Ziehungsfenster keine Seite aufgerufen wurde, wird er in seiner ersten Hälfte beim nächsten Aufruf nachgezogen; danach bleibt er offen. Schlägt eine Ziehung fehl (z. B. Datenbank-Timeout), wird das protokolliert, die Seite bleibt erreichbar und die Ziehung wird beim nächsten Aufruf wiederholt. Die öffentliche Seite zeigt nur die Anzahl der Einträge und die aktuelle Chance. Admins können Walk-ins von Hand eintragen und mit „Nicht da – neu ziehen“ den nächsten DJ ersetzen; nach der ersten Ziehung ist der Zeitplan gesperrt. Die Verwaltungsseite prüft im Lostopf alle 30 Sekunden selbst, ob die Person gezogen wurde, und kann auf Wunsch eine Browser-Benachrichtigung zeigen, solange sie in einem Tab geöffnet ist. Dafür gibt es keinen Push-Dienst und keine gespeicherten Kontaktdaten; ein kleiner lokaler Service Worker (`assets/notify-sw.js`) zeigt die Benachrichtigung nur an. Auf der Live-Anzeige erscheint ein frisch gezogener Name mit einem kurzen Effekt (bei „Bewegung reduzieren“ nur hervorgehoben).
- Wählbare Zeitzone des Workshops (Setup und Adminbereich). Buchungsschluss, Live-Anzeige und Löschfristen richten sich nach ihr.
- SMTP oder PHP `mail()` für Bestätigungen.
- Buchungen werden sieben Tage nach Ende des letzten Slots gelöscht. Der Admin kann Buchungen zusätzlich sofort zurücksetzen.

## Voraussetzungen

- PHP 8.2 oder neuer
- MariaDB
- PHP-Erweiterungen `pdo_mysql`, OpenSSL und `mbstring`
- HTTPS und Apache-`.htaccess`-Unterstützung
- Ein Mail-Absender; für SMTP die Zugangsdaten des Mailservers

## Installation auf ALL-INKL

1. Lade den Inhalt des Repos in ein eigenes Verzeichnis oder auf eine Subdomain, einschließlich der versteckten `.htaccess`-Dateien (auch `inc/.htaccess`).
2. Wähle im KAS PHP 8.2 oder neuer und richte eine MariaDB-Datenbank sowie einen Mail-Absender ein.
3. Öffne `setup.php` über HTTPS. Trage die Datenbankverbindung, öffentliche HTTPS-Adresse, Workshopdaten mit Zeitzone, Admin-Passwort, Versandart und Datenschutz-Kontakt ein.
4. Prüfe den Mailversand im Adminbereich. Bei SMTP auf ALL-INKL ist der Host üblicherweise `KAS-Login.kasserver.com`; richte Host, Port und Verschlüsselung passend zum Mailkonto ein. Alternativ kann `mail()` gewählt werden.
5. Setze nach erfolgreicher Installation die Schreibrechte für `config.php` auf das notwendige Minimum. Die Datei enthält Datenbank- und Mailzugangsdaten und ist durch `.htaccess` gegen direkten Webzugriff geschützt.
6. Richte im KAS einen täglichen Cronjob mit der im Adminbereich angezeigten geheimen Purge-URL ein.
7. Ergänze und prüfe den Datenschutzhinweis, bevor du die Anmeldeseite teilst.

Der Setup-Assistent sperrt sich nach der Einrichtung. Workshop-Titel, Ort, Datum und Zeitplan lassen sich anschließend im Adminbereich ändern.

## Übersetzungen

Die statischen Texte der Seiten und der Bestätigungsmail liegen in `translations/de.php`. Vorlagen und Statusmeldungen fragen den Katalog über `th()` (HTML) oder `tr()` (Text) ab; `thHtml()` setzt bereits escapte Bausteine wie Links in einen Satz ein. Die deutschen Ausgangstexte sind die Katalogschlüssel; Workshop-Einstellungen, DJ-Namen, Uhrzeiten, Zähler und andere Laufzeitdaten bleiben dynamisch und werden als `%s` in ganze Sätze eingesetzt, damit andere Sprachen die Wortstellung frei wählen können. Satzzeichen ohne Text gehören nicht in den Katalog.

Meldungen werden dort übersetzt, wo sie entstehen: `flash()` und die Fehlermeldungen im Adminbereich und Setup zeigen ihren Text unverändert an. Nach Textänderungen schreibt `php tests/translations_test.php --update` den deutschen Katalog neu; ohne Option prüft der Test, dass Vorlagen und Katalog übereinstimmen, keine Einträge fehlen oder verwaist sind und jede Übersetzung dieselben Platzhalter wie ihr Schlüssel behält.

Die App verwendet derzeit Deutsch. Für eine weitere Sprache wird `translations/de.php` nach `translations/<locale>.php` kopiert und jede rechte Seite der Zuordnung übersetzt. Danach kann die Locale in `config.php` auf den Dateinamen gesetzt werden, zum Beispiel `en`. Fehlt ein Katalog, fällt die App auf Deutsch zurück. Die Sprache wird aktuell nicht im Adminbereich umgeschaltet.

Bei einem Update einer bestehenden Installation ergänzt die App fehlende Datenbankspalten einmalig, sobald sich der Admin anmeldet, und vermerkt die Schemaversion in `config.php`. Öffentliche Seiten ändern das Schema nie. Der Datenbanknutzer braucht dafür einmalig ALTER-Rechte; fehlen sie, zeigt der Adminbereich einen Hinweis.

## Buchung und Verwaltung

Teilnehmende wählen einen freien Slot und geben einen DJ-Namen an. Die E-Mail-Adresse ist optional. Wird sie angegeben, sendet die App den Verwaltungslink, speichert die Adresse aber nicht in MariaDB. Der Link enthält das Zugriffstoken im URL-Fragment; beim Öffnen tauscht die App es per POST gegen eine Sitzung ein. Ohne E-Mail muss der angezeigte Verwaltungscode sicher aufbewahrt werden.

Der Admin meldet sich mit einem separaten Passwort an. Änderungen an einem Zeitplan zeigen vor dem Speichern, welche Buchungen betroffen sind, und lassen diese zuordnen oder absagen. Manuelles Zurücksetzen der Buchungen verlangt eine zusätzliche Bestätigung. Workshop-Einstellungen bleiben dabei erhalten.

## Datenschutz und Sicherheit

- Buchungsdaten enthalten DJ-Name, Slot, Erstellungszeitpunkt und einen SHA-256-Hash des Verwaltungstokens. E-Mail-Adressen werden nicht in Tabellen gespeichert.
- Buchungen werden sieben Tage nach Ende des letzten Slots gelöscht. Die Admin-Zugriffsstatistik enthält nur Tageszähler und wird nach 30 Tagen gelöscht.
- Für die Begrenzung fehlgeschlagener Admin-Anmeldungen wird eine HMAC-Kennung der IP-Adresse verwendet; sie läuft nach 24 Stunden ab. Rohe IP-Adressen speichert die App nicht in der Datenbank.
- Die App lädt keine Analytics, externen Schriften oder automatisch eingebetteten Drittanbieter-Inhalte. Der MinMon-Link, die optionale Ortswebseite am Locationnamen und der separate Kartenlink öffnen externe Seiten erst nach einem Klick.
- Magic Links und Verwaltungscodes sind Zugangsdaten zur Buchung. Teile sie nicht weiter. Der Admin kann einen Zugang nach Prüfung neu ausstellen.
- Ergänze im Setup die verantwortliche Stelle und einen Datenschutzkontakt. Prüfe die Angaben und den Datenschutzhinweis passend zum eigenen Betrieb.

## Tests und CI

Lokal ausführen:

```sh
php tests/lib_test.php
php tests/translations_test.php
node tests/manage-link.test.mjs
node tests/live.test.mjs
node tests/live-visuals.test.mjs
node tests/live-screen.test.mjs
node tests/app.test.mjs
node tests/manage-status.test.mjs
find . -name '*.php' -not -path './vendor/*' -print0 | xargs -0 -n1 php -l -q
```

GitHub Actions führt PHP-Syntaxprüfung und PHP-Tests mit PHP 8.2, 8.3 und 8.4 sowie JavaScript-Syntaxprüfung, Magic-Link- und Live-Anzeige-Tests mit Node.js 22 aus. Der Workflow läuft bei Pushes nach `v1` und bei Pull Requests gegen `main` oder `v1`.

## Projektstruktur

- `setup.php` – Erstinstallation und Datenbankeinrichtung
- `index.php` – öffentliche Anmeldung und Buchungsaktionen
- `manage.php` – dedizierte Verwaltungsansicht für Magic Link und Verwaltungscode
- `live.php` – öffentliche Live-Anzeige der aktuellen und nächsten Slots
- `calendar.php` – Kalenderdatei für einen Slot
- `print.php` – druckbarer Ablaufplan (nur Admin)
- `admin.php` – Admin-Anmeldung und Workshopverwaltung; die Formularaktionen und die beiden Seiten Workshop-Tag und Einstellungen liegen in `inc/` (per `.htaccess` gesperrt und nur über `admin.php` erreichbar)
- `lib.php`, `validation.php`, `translations.php` – Datenbank, Sitzungen, Sicherheitshelfer, gemeinsame Validierung und Übersetzungsfunktionen
- `translations/` – Kataloge für statische Seitentexte (aktuell Deutsch)
- `cron.php` – tägliche Bereinigung
- `privacy.php` – öffentlicher Datenschutzhinweis
- `assets/` – Gestaltung, Bestätigungsdialoge, Magic-Link-Verarbeitung, Live-Anzeige und Lostopf-Statusabfrage
- `.github/workflows/ci.yml` – Tests und Syntaxprüfung

## Lizenz

Copyright (C) 2026 MinMon Kollektiv. Dieses Projekt steht unter der GNU Affero General Public License, Version 3 oder einer späteren Version (`AGPL-3.0-or-later`). Der vollständige Lizenztext liegt in [`LICENSE`](LICENSE).
