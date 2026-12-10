# DJ Workshop Subscriber

Eigenständige, datensparsame PHP-Anmeldung für einen einzelnen DJ-Workshop. Zielplattform: PHP 8.2+ und MariaDB auf ALL-INKL Privat+.

## Installation

1. Lade den Inhalt dieses Repos in ein eigenes Verzeichnis oder eine Subdomain hoch.
2. Wähle im KAS PHP 8.2 oder neuer und stelle sicher, dass pdo_mysql, OpenSSL und mbstring verfügbar sind.
3. Lege eine MariaDB-Datenbank und einen Mail-Absender an.
4. Öffne setup.php über HTTPS und richte Datenbank, Workshop, Admin-Konto und Mailversand ein. Die öffentliche HTTPS-Adresse ist die Basis für Magic Links und den Cronjob.
5. Der Setup-Assistent sperrt sich nach erfolgreicher Installation. config.php wird durch .htaccess geschützt; setze die Schreibrechte nach der Einrichtung auf das notwendige Minimum.
6. Richte im KAS einen täglichen Cronjob auf die im Adminbereich angezeigte Purge-URL ein.
7. Ergänze verantwortliche Stelle und Datenschutzkontakt und prüfe den Datenschutzhinweis, bevor du die Seite öffentlich teilst.

## Funktionen

- Ein Workshop mit Titel, Beschreibung, Ort, Datum, Startzeit, Slotanzahl, Dauer und Pause zwischen den Slots.
- Direkte Buchung, ein aktiver Platz pro DJ-Name, keine Warteliste.
- Teilnehmende ändern oder stornieren bis zum Beginn ihres Slots. Der Admin kann Buchungen bearbeiten oder absagen.
- E-Mail-Adresse optional: Die App verarbeitet sie nur beim Versand und speichert sie nicht. Ohne E-Mail wird ein zufälliger Verwaltungscode einmal angezeigt; mit E-Mail kommt ein Magic Link.
- SMTP ist vorausgewählt; PHP mail() ist ebenfalls verfügbar. Eine Testmail kann im Adminbereich versendet werden.
- Admin-Änderungen an einem gebuchten Zeitplan öffnen einen Zuordnungsschritt, damit bestehende Buchungen verschoben oder abgesagt werden, bevor der neue Plan gilt.

## Datenschutz und Betrieb

- Buchungen werden in MariaDB gespeichert; E-Mail-Adressen werden nicht in Tabellen geschrieben.
- ALL-INKL und das Empfängerpostfach verarbeiten die Adresse für den E-Mail-Versand. Transportmetadaten können beim Mailanbieter anfallen.
- Verwaltungstokens werden nur als SHA-256-Hash gespeichert. Der Magic Link liegt im URL-Fragment (#manage=...), damit der Token nicht in HTTP-Zugriffsprotokollen landet.
- Buchungen werden sieben Tage nach Ende des Workshops gelöscht. Der Admin kann Buchungen sofort zurücksetzen; Workshop-Einstellungen bleiben erhalten.
- Admin-Login-Statistik wird 30 Tage gehalten. Für die Anmeldebegrenzung wird eine HMAC-IP-Kennung mit 24-Stunden-Ablauf gespeichert und durch den täglichen Cronjob bereinigt. Die App speichert keine rohen IP-Adressen.
- Es gibt keine Analytics, externen Schriftarten oder automatisch geladenen Drittanbieter-Inhalte.

## Sicherheitshinweise

- Verwende HTTPS für Anmeldung und Adminbereich.
- Teile Magic Links und Verwaltungscodes nicht weiter; sie geben Zugriff auf eine Buchung. Bei verlorenem Zugang kann der Admin nach persönlicher Prüfung einen neuen Code ausgeben.
- Die Zugangsdaten für MariaDB und SMTP liegen in der geschützten config.php, nicht im Repository.
- mail() kann je nach Absender- und Providerkonfiguration unterschiedlich zugestellt werden. Sende nach jeder Änderung der Versandkonfiguration eine Testmail.
- Die Cronjob-URL enthält ein geheimes Bearer-Token. Kopiere sie nicht in öffentliche Tickets oder Dokumente.

## Entwicklung und Tests

- PHP-Regressionstests: `php tests/lib_test.php`
- Magic-Link-Tests: `node tests/manage-link.test.mjs`
- PHP-Syntax prüfen: `find . -name '*.php' -not -path './vendor/*' -print0 | xargs -0 -n1 php -l -q`

GitHub Actions führt diese Prüfungen auf PHP 8.2, 8.3 und 8.4 sowie Node.js 22 bei Pushes und Pull Requests gegen `v1` aus.
