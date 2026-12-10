# AP-20 – Integrationen und Austausch (Version 4.2.20)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank und ohne Browser. Maßstab: [Audit-Katalog, AP-20](../AUDIT-KATALOG-4.2.0.md#ap-20-integrationen-und-austausch). Der Bericht betrifft nur AP-20; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund in den gelesenen Teilen. Zwei Hinweise (SMTP ohne Auto-TLS bei „none“, mehrere CSV-Schutzfunktionen). Importe und Ausfallverhalten externer Dienste sind nicht geprüft.

**Nachtrag 06.12.2026:** Zwei Befunde (LOW, umgesetzt): Die Mail-Warteschlange gab abgebrochene Jobs endlos wieder frei (TMP-AP20-1), und drei CSV-Exporte nutzten einen schwächeren Formelschutz (TMP-AP20-2, vorher INFO-2). Die Mailer-Lücke beim erzwungenen TLS steht in AP-16 (AP16-1). XML-Importe ohne Befund.

**Nachtrag 10.12.2026:** 20.4 am laufenden PHP-Server gegen eine eigene MariaDB 10.11 geprüft, mit sieben Downloads (öffentlich, angemeldet, Rolle, Mitgliedschaft mit Plan, Entwurf, archiviert, Papierkorb), einem Download mit zwei Versionen, fünf Konten (anonym, zwei Mitglieder, ein Mitglied mit aktivem und eines mit abgelaufenem Abo, Admin) und vier Einträgen der Wissensdatenbank (aktiv, inaktiv, Papierkorb, Markup). Rechte, Pfade, Zähler und Ausgabe verhalten sich wie vorgesehen; kein Befund. Ein Hinweis zum Zähler (INFO-3).

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 20.1 Mail | ja, mit Befund | SMTP mit `setRequireTls(true)` bei „tls“ und implizitem TLS bei „ssl“ (`CMS/core/Services/MailService.php:507–525`), Zertifikatsprüfung nicht abgeschaltet (kein `verify_peer`), Zeitlimit (`SMTP_TIMEOUT_SECONDS`), Header-Bereinigung (`sanitizeHeaderValue`, AP-03). Warteschlange: höchstens 1–20 Versuche, Wiederholung nur bei vorübergehenden Fehlern, Drosselung pausiert den Lauf; Befund TMP-AP20-1. Hinweis INFO-1. Absender (Nachtrag 07.12.2026): `From` kommt immer aus der Konfiguration (`MailService.php:373–378`, Formulare aus der Formular-Einstellung `from_email`, `Forms/FormMailer.php:307–315`); Angaben von Besuchern stehen nur in `Reply-To` (`FormMailer.php:98`), nie im Absender, also kein Spoofing über Formulare. | – |
| 20.2 Importe | ja, mit Befund | CSV-Formelschutz: seit dem Nachtrag in allen Exporten über `CsvExchange::sanitizeCell()` bzw. die gleichwertige Prüfung in `OrdersModule.php` (TMP-AP20-2). XML: WordPress-Import (`class-xml-parser.php`), Feeds (`FeedService::parseFeedXml()`) und OPML lösen keine externen Entitäten auf und brechen bei Entity-Vervielfachung ab (libxml 2.9.14, nachgestellt); OPML lehnt `DOCTYPE` ganz ab. WordPress-Import mit 50-MB-Grenze. | Zeichensatz, Dubletten und Wiederholbarkeit der Importe; PERF-410-49 (WXR in einer Anfrage) bleibt offen. |
| 20.3 Feeds, Sitemap | ja (Teil) | Sitemaps nur mit Status „published“ und `robots_index` (`SeoSitemapService.php:504, 596, 746, 774`); Feed-Kopf mit `X-Robots-Tag` (`FeedService.php:194`). | Auswahl der Feed-Beiträge im Einzelnen, Bereinigung der Feed-Inhalte. |
| 20.4 Downloads, Wissensdatenbank | ja (Nachtrag 10.12.2026) | Rechte gemessen (`CMS/core/Services/Downloads/DownloadService.php:771–830`, `DownloadFrontendController.php:62–125`): öffentlich für alle 200; „angemeldet“ anonym 302 auf die Anmeldung, angemeldet 200; „Rolle editor“ für Mitglieder 403, Admin 200; „Mitgliedschaft Plan A“ mit aktivem Abo 200, mit abgelaufenem Abo und ohne Abo 403; Entwurf nur für Personal, archiviert, Papierkorb und unbekannter Slug 404 für alle. Pfade: gepinnte Version `/download/<slug>/1.0` liefert die alte Datei, unbekannte Version, `..%2F`, `%00` und Versionsangaben mit Schrägstrich 404; Datei liegt im privaten Speicher, direkter Abruf 403, unter `/uploads/downloads/` 404. Antwortkopf: `attachment` mit bereinigtem Namen, `nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, `private, no-store`, `noindex`. Detailseiten eingeschränkter Downloads nennen keinen Dateipfad, das Archiv listet keine Entwürfe, archivierten oder gelöschten Einträge. Zähler (`DownloadStatsService.php:59–104`): ein Abruf je Besucher im 30-Minuten-Fenster, HEAD und Range ab Byte > 0 zählen nicht, Bots und leere Kennung nicht, Personal nicht (Standard), verweigerte Abrufe nicht, Version und Download getrennt; Grenzwert 30 Abrufe je Fenster, danach 429. Wissensdatenbank: inaktive und gelöschte Einträge 404 und weder in Archiv, Glossar noch Sitemap (`EntryRepository.php:121–125`, `:204–214`); Markup in Titel, Kurztext und Inhalt wird beim Speichern entfernt bzw. bereinigt, Suchbegriff, Kategorie, Seite und Slug werden nicht roh ausgegeben; Verwaltung für Mitglieder und anonym gesperrt. | Doppelzählung bei gleichzeitigen Abrufen nur theoretisch (INFO-3). Direkter Abruf des privaten Speichers unter nginx ohne `.htaccess`: AP-18. |
| 20.5 Externe Dienste | ja (Teil) | Zeitlimits bei SMTP, KI-Anbietern (AP-19), Webhook-Zustellung (AP-08) und HTTP-Client. | Verhalten bei Ausfall (Entra, LDAP, S3, Zahlungen, Graph) ohne Folgen für die Seite. |

## Abweichungen

### TMP-AP20-1 · Mail-Warteschlange gibt abgebrochene Jobs endlos frei (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Services/MailQueueService.php` (`releaseStaleProcessingJobs()`, Aufruf zu Beginn jedes Laufs und über *Mail → Queue → hängende Jobs freigeben*).
- **Ablauf:** Beim Übernehmen zählt ein Job einen Versuch (`claimJob()`). Bricht der Versand den Worker hart ab (Speicher- oder Zeitlimit, etwa bei einem großen Anhang), bleibt der Job auf `processing`. Nach dem Lock-Timeout setzte die Freigabe ihn wieder auf `pending`, ohne die Versuche mit `max_attempts` zu vergleichen.
- **Auswirkung:** Ein solcher Job („Giftnachricht“) lief ohne Ende weiter und brach jeden Lauf an derselben Stelle ab; die Jobs dahinter im selben Lauf blieben liegen.
- **Korrektur:** Hängende Jobs mit aufgebrauchten Versuchen werden bei der Freigabe endgültig auf `failed` gesetzt (`error_category = stale_lock`, Protokollwarnung); Jobs mit verbleibenden Versuchen werden wie bisher freigegeben.
- **Nachweis:** Auf MariaDB: von zwei hängenden Jobs wird der mit 5/5 Versuchen `failed`, der mit 1/5 `pending`.
- **Regression:** `TESTS/security/mail-queue-poison.php` (SQLite: aufgebraucht, überschritten, Versuche übrig, frische Sperre, nicht gesperrt); ohne Korrektur rot. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP20-2 · Schwächerer Formelschutz in drei CSV-Exporten (LOW, umgesetzt)

- **Fundstelle:** `CMS/admin/modules/forms/FormSubmissionsModule.php`, `newsletter/NewsletterModule.php`, `downloads/DownloadsModule.php`.
- **Ablauf:** Die drei Exporte prüften nur das erste Zeichen auf `=`, `+`, `-`, `@`, Tabulator und Zeilenumbruch. Führende Leerzeichen und Vollbreiten-Zeichen (`＝＋－＠`), die `CsvExchange::sanitizeCell()` abfängt, gingen durch. Die Formulareinsendungen stammen von anonymen Besuchern.
- **Auswirkung:** Je nach Tabellenprogramm und Spracheinstellung konnte eine Zelle als Formel ausgewertet werden (CSV-Injection beim Öffnen durch Administratoren).
- **Korrektur:** Alle drei nutzen `CsvExchange::sanitizeCell()`. Der Schutz ist damit an einer Stelle; das Präfix ist jetzt ein Tabulator statt `'`, wie in den übrigen Exporten (der Newsletter-Import entfernt Leerraum am Zellrand).
- **Regression:** `TESTS/security/csv-exports.php` (13 Schreibweisen, unveränderte Werte, alle Dateien mit `fputcsv()` erfasst, keine eigene Erstzeichen-Prüfung); ohne Korrektur rot. Die Prüfung `SEC-410-21` in `audit-410.php` prüft jetzt auf `sanitizeCell(`. **Status:** umgesetzt. **Konfidenz:** hoch.

## Hinweise ohne Änderung

- **INFO-1:** Bei der Einstellung „keine Verschlüsselung“ schaltet `MailService::createTransport()` auch die automatische STARTTLS-Aufrüstung ab (`setAutoTls(false)`); Zugangsdaten gehen dann im Klartext, selbst wenn der Server STARTTLS anbietet. Das ist eine gewählte Einstellung. Als Verbesserung könnte „keine“ künftig opportunistisches TLS erlauben; das würde Server mit unvollständigem STARTTLS betreffen und braucht daher eine Einstellung.
- **INFO-2 (umgesetzt als TMP-AP20-2):** Fünf Stellen schützten CSV-Zellen unterschiedlich: `CsvExchange::sanitizeCell()` (führende Leerzeichen, Vollbreiten-Zeichen, Tabulator als Präfix), die übrigen setzen ein `'` vor `=`, `+`, `-`, `@`, Tabulator, Zeilenumbruch. Die Überschriftenzeile der Formular-Eingänge wird nicht geschützt (Feldnamen legt ein Administrator fest). Zusammenführen auf eine Funktion ist Aufgabe für AP-15.

- **INFO-3:** Die Doppelzählung je Besucher prüft vor dem Einfügen, ob im Fenster schon ein Ereignis mit demselben `dedupe_hash` existiert (`DownloadStatsService::recordHit()`, ohne eindeutigen Schlüssel). Gleichzeitige Abrufe desselben Besuchers könnten so zweimal zählen. Gemessen: 10 Runden mit je 8 gleichzeitigen Abrufen, jedes Mal genau eine Zählung. Betroffen wäre nur die Statistik; keine Änderung.

## Testlauf und Übergabe

Quelltextlesung; Gesamtlauf aller Suiten grün.

Nachtrag 10.12.2026: 20.4 mit PHP 8.3 (eingebauter Server, 8 Worker) und eigener MariaDB 10.11 per HTTP-Skript geprüft (Testdaten über `DownloadService` und `EntryRepository` angelegt). Keine Codeänderung, daher keine neue Regression.

**Offen:** 20.2 Zeichensatz, Dubletten, Wiederholbarkeit; 20.3, 20.5 im Ausfallfall.
