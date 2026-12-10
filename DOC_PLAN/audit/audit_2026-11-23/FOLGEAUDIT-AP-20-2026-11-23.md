# AP-20 – Integrationen und Austausch (Version 4.2.20)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank und ohne Browser. Maßstab: [Audit-Katalog, AP-20](../AUDIT-KATALOG-4.2.0.md#ap-20-integrationen-und-austausch). Der Bericht betrifft nur AP-20; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund in den gelesenen Teilen. Zwei Hinweise (SMTP ohne Auto-TLS bei „none“, mehrere CSV-Schutzfunktionen). Importe und Ausfallverhalten externer Dienste sind nicht geprüft.

**Nachtrag 06.12.2026:** Zwei Befunde (LOW, umgesetzt): Die Mail-Warteschlange gab abgebrochene Jobs endlos wieder frei (TMP-AP20-1), und drei CSV-Exporte nutzten einen schwächeren Formelschutz (TMP-AP20-2, vorher INFO-2). Die Mailer-Lücke beim erzwungenen TLS steht in AP-16 (AP16-1). XML-Importe ohne Befund.

**Nachtrag 10.12.2026:** 20.5 praktisch geprüft. Entra (Token, Schlüssel, Verbindungstest), Microsoft Graph, Azure-Mail-Token, Stripe und Mollie (Checkout, Webhook), S3 (Verbindungstest) und LDAP (Verbindungstest, Erstsynchronisierung) liefen gegen lokale Attrappen in einem eigenen Netz-Namespace (eigene CA, Rechnernamen der Anbieter auf Laboradressen umgelenkt). Ausfallarten: keine Antwort nach dem Verbindungsaufbau, langsame Antwort, Verbindung angenommen ohne TLS-Handshake, Verbindung verweigert, Pakete verworfen, falsches Zertifikat, HTTP 500, ungültiges JSON, HTML statt JSON, Verbindungsabbruch und eine Gegenstelle, die das Geheimnis im Fehlertext zurückspiegelt. Dazu eine Testinstallation auf MariaDB mit allen Diensten eingerichtet und deren öffentliche Seiten bei ausgefallenen Diensten abgerufen. Ergebnis: Die öffentlichen Seiten rufen keinen externen Dienst auf und antworten unverändert; jeder Dienstaufruf endet mit einer bereinigten Meldung, ohne Fatal Error, nach höchstens 20 s (S3 vorher 300 s). Drei Befunde, umgesetzt: LDAP funktionierte wegen eines falschen Konfigurationsschlüssels nie, StartTLS hatte kein Zeitlimit (TMP-AP20-3, MEDIUM); jede S3-Anfrage durfte 300 s dauern (TMP-AP20-4, LOW); das Log maskierte `client_secret=…` nicht (TMP-AP20-5, LOW). Vier Hinweise (INFO-3 bis INFO-6).

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 20.1 Mail | ja, mit Befund | SMTP mit `setRequireTls(true)` bei „tls“ und implizitem TLS bei „ssl“ (`CMS/core/Services/MailService.php:507–525`), Zertifikatsprüfung nicht abgeschaltet (kein `verify_peer`), Zeitlimit (`SMTP_TIMEOUT_SECONDS`), Header-Bereinigung (`sanitizeHeaderValue`, AP-03). Warteschlange: höchstens 1–20 Versuche, Wiederholung nur bei vorübergehenden Fehlern, Drosselung pausiert den Lauf; Befund TMP-AP20-1. Hinweis INFO-1. Absender (Nachtrag 07.12.2026): `From` kommt immer aus der Konfiguration (`MailService.php:373–378`, Formulare aus der Formular-Einstellung `from_email`, `Forms/FormMailer.php:307–315`); Angaben von Besuchern stehen nur in `Reply-To` (`FormMailer.php:98`), nie im Absender, also kein Spoofing über Formulare. | – |
| 20.2 Importe | ja, mit Befund | CSV-Formelschutz: seit dem Nachtrag in allen Exporten über `CsvExchange::sanitizeCell()` bzw. die gleichwertige Prüfung in `OrdersModule.php` (TMP-AP20-2). XML: WordPress-Import (`class-xml-parser.php`), Feeds (`FeedService::parseFeedXml()`) und OPML lösen keine externen Entitäten auf und brechen bei Entity-Vervielfachung ab (libxml 2.9.14, nachgestellt); OPML lehnt `DOCTYPE` ganz ab. WordPress-Import mit 50-MB-Grenze. | Zeichensatz, Dubletten und Wiederholbarkeit der Importe; PERF-410-49 (WXR in einer Anfrage) bleibt offen. |
| 20.3 Feeds, Sitemap | ja (Teil) | Sitemaps nur mit Status „published“ und `robots_index` (`SeoSitemapService.php:504, 596, 746, 774`); Feed-Kopf mit `X-Robots-Tag` (`FeedService.php:194`). | Auswahl der Feed-Beiträge im Einzelnen, Bereinigung der Feed-Inhalte. |
| 20.4 Downloads, Wissensdatenbank | offen | Auslieferung siehe AP-06 und AP-04; Rechte je Eintrag in `DownloadService::computeAccessState()` (AP-09, INFO-1). | Zähler, Rechte der Wissensdatenbank. |
| 20.5 Externe Dienste | ja, mit Befund (Nachtrag 10.12.2026) | Zeitlimits bei SMTP, KI-Anbietern (AP-19), Webhook-Zustellung (AP-08) und HTTP-Client. Nachtrag 10.12.2026, Ausfall praktisch nachgestellt (Tabelle unter „Testlauf und Übergabe“): Startseite, Inhaltsseite, Blog, Feed und Anmeldeseite mit SSO-Schaltfläche antworten bei jedem Ausfall in 0,1 s mit 200; der SSO-Start leitet ohne Serveraufruf weiter; der SSO-Rücksprung löst den Code höchstens 10 s lang ein und leitet dann mit Meldung zur Anmeldung (Audit `sso_login_failed`, Code `token_endpoint_unreachable`); „Passwort vergessen“ legt die Mail in die Warteschlange (0,5 s), die Warteschlange behält die Jobs mit „Mail-Authentifizierung … nicht verfügbar“; der Mollie-Webhook antwortet nach höchstens 20 s mit 400, der Stripe-Webhook ruft nichts ab. Admin-Aufrufe (Graph- und S3-Test, LDAP-Synchronisierung, Checkout) enden nach höchstens 20 s bzw. 30 s (S3) mit allgemeiner Meldung, Details nur im Log. Keine Labor-Geheimnisse in Antworten, Datei-Log, Audit-Log oder PHP-Fehlerlog, außer bei einer Gegenstelle, die sie selbst zurückspiegelt (TMP-AP20-5, INFO-3). | Gleichzeitige Last vieler hängender Webhooks auf einen FPM-Pool nicht gemessen. |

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

### TMP-AP20-3 · LDAP scheitert immer an der Konfiguration, StartTLS ohne Zeitlimit (MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/core/Auth/LDAP/LdapAuthProvider.php`, `getConnection()`, neu `connectionConfig()`.
- **Ablauf:** Die Konfiguration für `LdapRecord\Connection` enthielt `use_ssl` und `use_tls`. LdapRecord 3 kennt `use_tls` (ldaps) und `use_starttls`; den unbekannten Schlüssel `use_ssl` weist der Konstruktor ab. Außerdem galt nur das Zeitlimit für den Verbindungsaufbau (`LDAP_OPT_NETWORK_TIMEOUT`), nicht für StartTLS, Bind und Suche.
- **Auswirkung:** Mit der PHP-Erweiterung ldap endete jede LDAP-Erstsynchronisierung sofort mit „LDAP-Sync fehlgeschlagen: Option use_ssl does not exist.“, gleich ob der Server erreichbar war; LDAP war damit nicht nutzbar. Mit korrigiertem Schlüssel, aber ohne Operationslimit wartete StartTLS (Standard) gegen einen Server, der die Verbindung annimmt und schweigt, bis die Gegenstelle die Verbindung schloss (im Labor 60 s, ohne Gegenstelle unbegrenzt) und hielt den Admin-Request fest.
- **Korrektur:** `connectionConfig()` setzt `use_tls` aus `LDAP_USE_SSL` (ldaps, Standardport 636) und sonst `use_starttls` aus `LDAP_USE_TLS`, dazu `timeout` und `LDAP_OPT_TIMEOUT` (Standard 5 s, neue optionale Konstante `LDAP_TIMEOUT` 1 bis 60 s). Im Labor danach: Verbindung verweigert, falsches Ziel oder schweigender Server enden nach höchstens 5 s mit einer Fehlermeldung ohne Bind-Passwort. Dokumentation in `DOC/admin/users-groups/AUTH-SETTINGS.md` ergänzt.
- **Regression:** `TESTS/security/ldap-config.php`: LdapRecord nimmt die Konfiguration für StartTLS, ldaps und unverschlüsselt an, Verschlüsselungsart und Zeitlimit stimmen (Kindprozess je Fall); mit ext-ldap zusätzlich ein lokaler Server, der annimmt und schweigt: `testConnection()` endet mit `LDAP_TIMEOUT = 2` mit Fehlermeldung (Schranke 15 s) statt zu hängen, für StartTLS und ldaps. Gegenproben: Stand vor der Korrektur rot („Option use_ssl does not exist“, 3 Fehlschläge); Korrektur ohne `LDAP_OPT_TIMEOUT` rot (StartTLS nach 25 s abgebrochen). **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP20-4 · S3-Anfragen durften jeweils 300 s dauern (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Services/Backup/S3Client.php`, Standard-Transport, neu `requestTimeout()`.
- **Ablauf:** Jede Anfrage an den Speicher hatte ein Gesamtlimit von 300 s, auch HEAD, DELETE, Listen, der Beginn eines Multipart-Uploads und der kleine PUT des Verbindungstests. Die Offsite-Kopie läuft nach „Backup anlegen“ im selben Admin-Request (`cms_backup_created`).
- **Auswirkung:** Ein Speicher, der TLS annimmt und dann nicht antwortet, hielt „Verbindung prüfen“ im Labor 300 s fest (vorher gemessen), ebenso jedes Anlegen eines Backups mit aktiver Offsite-Kopie. Webserver brechen meist nach 60 s mit 504 ab, der PHP-Prozess blieb belegt.
- **Korrektur:** Zeitlimit 30 s plus 1 s je 64 KB Nutzlast, höchstens 300 s; Teile ab etwa 17 MB behalten 300 s. Im Labor danach: Verbindungstest nach 30 s mit „Schreiben fehlgeschlagen: Speicher nicht erreichbar.“.
- **Regression:** `TESTS/s3-backup/run.php`, Fall „Zeitlimit des Standard-Transports richtet sich nach der Nutzlast“: Kindprozess mit aufzeichnendem HTTP-Client, echter Standard-Transport; PUT klein, HEAD, DELETE, Multipart-Beginn 30 s, Teil mit 1 MB 46 s, Teil mit 32 MB 300 s. Gegenprobe rot (alle 300 s). **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP20-5 · Log maskierte zusammengesetzte Geheimnis-Namen nicht (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Logger.php`, `maskInlineSecrets()`.
- **Ablauf:** Die Maske für Text in Meldungen und Kontextwerten verlangte eine Wortgrenze direkt vor `secret`, `token` usw. In `client_secret=…`, `access_token=…`, `secret_key=…` und in JSON (`"client_secret":"…"`) steht davor ein Unterstrich bzw. ein Anführungszeichen; diese Werte blieben im Klartext.
- **Auswirkung:** Im Labor spiegelte die Graph-Attrappe bei HTTP 500 das Formular zurück; `GraphApiService::testConnection()` und der Azure-Token-Abruf schrieben die Ausnahme mit `client_secret=LAB-…` unmaskiert ins Datei-Log. Microsoft spiegelt das Secret nicht; betroffen sind aber alle Meldungen, die solche Namen enthalten.
- **Korrektur:** Die Maske erfasst Namen, die auf `password`, `passphrase`, `secret`, `token`, `credential`, `api_key` oder `secret_key`/`private_key`/`access_key` enden, auch mit Anführungszeichen. `token_endpoint=…` und gewöhnliche Fehlertexte bleiben lesbar.
- **Regression:** `TESTS/security/logging-errors.php`, Fall „Log maskiert Geheimnisse in Fehlertexten externer Dienste“ (Graph-Fehlertext aus dem Labor, sieben Schreibweisen, drei unveränderte Texte). Gegenprobe rot (6 Fehlschläge). **Status:** umgesetzt. **Konfidenz:** hoch.

## Hinweise ohne Änderung

- **INFO-1:** Bei der Einstellung „keine Verschlüsselung“ schaltet `MailService::createTransport()` auch die automatische STARTTLS-Aufrüstung ab (`setAutoTls(false)`); Zugangsdaten gehen dann im Klartext, selbst wenn der Server STARTTLS anbietet. Das ist eine gewählte Einstellung. Als Verbesserung könnte „keine“ künftig opportunistisches TLS erlauben; das würde Server mit unvollständigem STARTTLS betreffen und braucht daher eine Einstellung.
- **INFO-2 (umgesetzt als TMP-AP20-2):** Fünf Stellen schützten CSV-Zellen unterschiedlich: `CsvExchange::sanitizeCell()` (führende Leerzeichen, Vollbreiten-Zeichen, Tabulator als Präfix), die übrigen setzen ein `'` vor `=`, `+`, `-`, `@`, Tabulator, Zeilenumbruch. Die Überschriftenzeile der Formular-Eingänge wird nicht geschützt (Feldnamen legt ein Administrator fest). Zusammenführen auf eine Funktion ist Aufgabe für AP-15.

- **INFO-3 (Nachtrag 10.12.2026):** Fehlertexte der Gegenstelle werden gekürzt weitergegeben: als `description` des Audit-Eintrags `sso_login_failed` (Entra, Gleichheitszeichen entfernt), als Fehler im Mail-Protokoll und in der Warteschlange (Azure) und als Fehlertext der Zahlungs-Gateways. Das Datei-Log maskiert seit TMP-AP20-5, Audit-Log und Mail-Protokoll in der Datenbank nicht. Nur eine Gegenstelle, die das Geheimnis selbst zurückspiegelt, bringt es dorthin (im Labor nachgestellt); Microsoft, Stripe und Mollie tun das nicht, Stripe kürzt Schlüssel in Fehlertexten. Besucher sehen nur allgemeine Meldungen. Eine gemeinsame Maske für alle gespeicherten Fremdtexte wäre die Härtung.
- **INFO-4 (Nachtrag 10.12.2026):** Die LDAP-Anmeldung ist nicht an die Anmeldeseite angebunden: `AuthManager::authenticateViaLdap()` und `LdapAuthProvider::testConnection()` haben keinen Aufrufer, erreichbar ist nur die Erstsynchronisierung unter Benutzer-Einstellungen. `DOC/admin/users-groups/AUTH-SETTINGS.md` führt LDAP in der Tabelle der Anmeldeverfahren. Klären, ob die Anmeldung fehlt oder die Dokumentation zu weit geht.
- **INFO-5 (Nachtrag 10.12.2026):** Die Mail-Warteschlange holt bei OAuth2 für jeden Job einen Token. Hängt der Token-Endpunkt, wartet jeder Job 20 s (Labor: 4 Jobs, 80 s); das Zeitbudget des Cron-Laufs begrenzt das, die Jobs bleiben `pending` mit „Mail-Authentifizierung … nicht verfügbar“. Eine Pause der Warteschlange nach dem ersten OAuth-Fehler würde die Zeit sparen.
- **INFO-6 (Nachtrag 10.12.2026):** Der Mollie-Webhook antwortet bei nicht erreichbarer API mit 400 „Ungültig.“; Mollie wiederholt Webhooks bei jeder Antwort außer 2xx, der Status kommt also nach. 503 beschriebe den Zustand genauer. Liefert der Entra-Token-Endpunkt `error` als Objekt statt als Zeichenkette, entsteht in `EntraIdProvider::exchangeCode()` die Warnung „Array to string conversion“ (der Abruf gilt trotzdem als gescheitert, Fehlercode `array`); Entra liefert eine Zeichenkette.

## Testlauf und Übergabe

Quelltextlesung; Gesamtlauf aller Suiten grün.

Nachtrag 10.12.2026: Attrappen in Node.js im eigenen Netz- und Mount-Namespace (Laboradressen 93.184.216.34 bis .38, `/etc/hosts` per Bind-Mount, eigene CA nur für diese Prozesse über `curl.cainfo`/`openssl.cafile`), Treiber über die echten Klassen des CMS, Testinstallation auf MariaDB 10.11 mit eingebautem PHP-Server (4 Worker) und PHP 8.3.6 mit ext-ldap. Je Aufruf gemessen: Dauer, Ergebnis, neue Zeilen in Datei-Log, Audit-Log und PHP-Fehlerlog, Suche nach sieben Labor-Geheimnissen. Längste Dauer je Aufruf nach den Korrekturen:

| Dienst | verweigert, falsches Zertifikat, Abbruch, HTTP 500, ungültiges JSON | angenommen ohne Handshake, verworfen | keine bzw. langsame Antwort | Meldung |
|---|---|---|---|---|
| Entra (Token, Schlüssel, Discovery) | 0 s | 5 s | 10 s | `token_endpoint_unreachable`, `kid_unknown`, `discovery_failed` |
| Graph-Test, Azure-Mail-Token | 0 s | 10 s | 20 s | „Microsoft-Graph-Verbindung fehlgeschlagen …“, „Azure OAuth2 lieferte keine Antwort.“ |
| Stripe, Mollie (Checkout, Webhook) | 0 s | 10 s | 20 s | Besucher: „Die Zahlung konnte gerade nicht gestartet werden …“, Webhook 400 |
| S3-Verbindungstest | 0 s | 10 s | 30 s (vorher 300 s) | „Schreiben fehlgeschlagen: Speicher nicht erreichbar.“ |
| LDAP-Synchronisierung | 0 s | 5 s | 5 s | vorher immer „Option use_ssl does not exist.“ |

Regressionen: `TESTS/security/ldap-config.php`, `TESTS/s3-backup/run.php` (Zeitlimit), `TESTS/security/logging-errors.php` (Maske). Gesamtlauf grün.

**Offen:** 20.2 Zeichensatz, Dubletten, Wiederholbarkeit; 20.3, 20.4. Aus 20.5: gemeinsame Maske für gespeicherte Fremdtexte (INFO-3), LDAP-Anmeldung (INFO-4), Last vieler gleichzeitig hängender Webhooks.
