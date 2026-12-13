# AP-12 – Geschwindigkeit, Skalierung, Missbrauchslast (Version 4.2.12)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank und ohne Browser. Maßstab: [Audit-Katalog, AP-12](../AUDIT-KATALOG-4.2.0.md#ap-12-geschwindigkeit-skalierung-missbrauchslast). Der Bericht betrifft nur AP-12; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund in den gelesenen Teilen (Drosselung, Größenkappung des 404-Monitors, Paginierung). Die meisten Punkte brauchen Datenbank, Lasttest oder Browser und bleiben offen.

**Nachtrag 07.12.2026:** Anlass war ein Betreiberbericht über mehrere Spam-Kommentare am Tag trotz AntiSpam und Firewall. Der Kommentarweg wurde mit MariaDB 10.11, PHP-Server und Browser durchgespielt (Bot-Anfragen mit `curl`, Gast und Mitglied mit Playwright). Vier Befunde, alle umgesetzt: AntiSpam war ab Werk aus (MEDIUM), die Mindestzeit für Kommentare ließ sich durch Weglassen oder Fälschen des Felds umgehen (MEDIUM), das Lockfeld war im Standard-Theme sichtbar (LOW), und die Moderation lernte nicht aus „Spam“-Markierungen (LOW).

**Nachtrag 10.12.2026:** Punkt 12.7 (Cron und Warteschlangen) wurde gegen eine Testinstanz mit MariaDB 10.11, PHP-Server (sechs Worker) und einer lokalen SMTP-Attrappe geprüft, die annimmt, verzögert, hängt oder mit 451, 550, 421 und 4.7.1 ablehnt. Geprüft wurden parallele `cron.php`-Läufe über CLI und Web, Admin „Jetzt verarbeiten“ gleichzeitig mit Cron, Batchgröße, Versandlimit, Backoff, Abbruch per `SIGKILL` mitten im Versand und die Wiederaufnahme. In keinem Lauf wurde eine Mail doppelt zugestellt. Zwei Befunde: Ein nicht erreichbarer Mail-Server ließ den Batch Job für Job in den SMTP-Timeout laufen (TMP-AP12-5, MEDIUM, umgesetzt), und die Community-Benachrichtigungen samt Neu-Render-Job sind nirgends angemeldet, es entstehen also keine Benachrichtigungen (TMP-AP12-6, MEDIUM; umgesetzt am selben Tag in AP-11 als TMP-AP11-2).

**Nachtrag 10.12.2026 (MySQL 8.0, Planer der Community):** INFO-4 ist erledigt. Mit einer lokalen MySQL 8.0.46 wie im CI-Job und MariaDB 10.11.14 nachgemessen: Die Forenliste, „Erster ungelesener Beitrag“ und die Kandidatensuche nutzen ihren Index jetzt per `FORCE INDEX`, die globalen Listen „aktiv“ und „unbeantwortet“ lesen in zwei Schritten (IDs über den Index, Zeilen über den Primärschlüssel), und das Erledigen von Meldungen sperrt über den Primärschlüssel. Die Befunde stehen in [AP-10](FOLGEAUDIT-AP-10-2026-11-23.md) (TMP-AP10-5 bis TMP-AP10-7), weil sie die Keyset-Cursor (10.6) und das Sperrverhalten (10.2) betreffen. Zwei Abweichungen waren reine Planunterschiede ohne Folgen und sind jetzt in den Prüfregeln berücksichtigt (INFO-10). Die Suite `community-db` läuft auf beiden Servern grün.

**Nachtrag 10.12.2026 (Lasttest Community auf MariaDB und MySQL):** Nach TMP-AP10-5 und TMP-AP10-6 lief `community-load` (42X-02: 10.000 Themen, 500.000 Beiträge, 1 Mio. Reaktionen) gegen MariaDB 10.11.14 und MySQL 8.0.46: je 360 Prüfungen bestanden. Damit ist der MySQL-Rest aus 42X-02 erledigt. Die Pläne der korrigierten Abfragen halten unter Last auf beiden Servern: Liste „aktiv“ 80 bzw. 72 Lesezugriffe, „unbeantwortet“ Folgeseite 82 bzw. 74, tiefe Forumseite 84 bzw. 76, kein `OFFSET`. Der Befund B2 (Admin-Übersicht zählt alle Beiträge, rund 494.000 Lesezugriffe, 60 bis 65 ms) besteht auf beiden Servern unverändert. Einzelheiten in [AP-11](FOLGEAUDIT-AP-11-2026-11-23.md), 11.13.

**Nachtrag 10.12.2026 (12.1, 12.3, 12.4, 12.6, 12.8, außerhalb der Community):** Gemessen auf einer eigenen Installation mit MariaDB 10.11.14 und gewachsenem Bestand (5.000 Beiträge, 300 Seiten, 2.000 Benutzer, 10.000 Mediendateien, 20.000 Kommentare, 1.000 Bestellungen, 3.000 Formulareingänge; Fixture `TESTS/lib/CoreSiteFixture.php`). Abfragen wurden am Server gezählt (`Questions`, DDL über `Com_*`), Datei- und Netzzugriffe mit `strace`, Zeiten mit Messpunkten in einer Kopie, das Frontend mit Lighthouse (mobil) und Playwright. Acht Befunde, alle umgesetzt: Sprachkataloge wurden je Anfrage aus YAML geparst (TMP-AP12-7, MEDIUM), Rechteprüfungen führten je Aufruf `CREATE TABLE` und ein SELECT aus und die Benutzerliste brauchte 162 Abfragen (TMP-AP12-8, MEDIUM), die Bestellungen glichen bei jedem Seitenaufruf das Schema mit `ALTER TABLE` ab (TMP-AP12-9, MEDIUM), Passkeys prüften ihre Tabelle je Anfrage (TMP-AP12-10, LOW), die Mediathek öffnete für den Ordnerbaum jede Datei und lud Verwendungen einzeln (TMP-AP12-11, MEDIUM), die Kategorie-Leiste des Standard-Themes las alle Beiträge je Seitenaufruf (TMP-AP12-12, LOW), der Datei-Cache schrieb nicht atomar (TMP-AP12-13, MEDIUM) und die öffentliche PDF-Ansicht war unbegrenzt parallel aufrufbar (TMP-AP12-14, MEDIUM). Die neue Suite `TESTS/core-performance` legt Abfragebudgets für 30 Seiten fest und prüft N+1, Schema-Arbeit und Folgeseiten; ihr Teil ohne Datenbank läuft im Gesamtlauf mit. Vorher und nachher stehen unter „Messung Abfragen je Seite“.

**Nachtrag 13.12.2026 (12.2 außerhalb der Community, INFO-12, TMP-AP12-14 Rest, INFO-17, INFO-3, INFO-5, INFO-9):** Mit `EXPLAIN` gegen MariaDB 10.11.14 und MySQL 8.0.46 auf der Installation der Suite `core-performance` geprüft. Startseite „Beliebt“, Admin-Beitragsliste, Benutzerliste, Formulareingänge und die Benutzerzähler der Admin-Übersicht lasen die ganze Tabelle und sortierten sie; sechs Indizes über `REQUIRED_INDEXES` ohne neue Schema-Version, „heute“ als Bereich statt `DATE(spalte)` (TMP-AP12-15, LOW). Die festen Versionsabfragen je Anfrage kommen aus dem Options-Cache, die Tabellenprüfung des Newsletters läuft einmal je Codestand: Frontend 3 bis 4, Adminbereich 10 Abfragen weniger, Budgets gesenkt (TMP-AP12-16, LOW). TMP-AP12-14 ist vollständig: Inhalte über 300 KB erzeugen kein PDF mehr, erzeugte PDFs kommen aus `cache/pdf`. `emailDatabaseBackup()` ist entfernt (TMP-AP12-17, LOW). „Test senden“ und ein gleichzeitiger Cron konnten dieselbe Webhook-Zustellung zweimal senden; praktisch mit einem lokalen HTTP-Empfänger nachgestellt und behoben (TMP-AP12-18, LOW). Die Wartezeit der Mail-Warteschlange verdoppelt sich je Versuch (INFO-5). Für Kommentare gibt es bewusst kein Captcha (INFO-3).

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 12.1 Abfragen je Seite | ja, mit Befund (Nachtrag 10.12.2026) | 30 Seiten (Start, Blog, Beitrag, Seite, Kategorie, Schlagwort, Autor, Suche, 404, Feed, HTML-Sitemap, Mitgliederbereich, Admin-Listen Beiträge, Seiten, Benutzer, Medien, Bestellungen, Formulare, Kommentare) auf MariaDB mit gewachsenem Bestand gezählt; Budgets, N+1-Grenze, Schema-Arbeit und Folgeseiten als Regression in `TESTS/core-performance`. Befunde TMP-AP12-8, TMP-AP12-11, TMP-AP12-12; `SELECT *` und feste Abfragen je Anfrage INFO-11, INFO-12; Listengröße INFO-13. | Bündeln der festen Abfragen je Anfrage (INFO-12). |
| 12.2 Indizes | ja, mit Befund (Nachtrag 13.12.2026) | Nachtrag 13.12.2026: außerhalb der Community TMP-AP12-15 (sechs Indizes, Prüfung `EXPLAIN` in `core-performance` auf MariaDB und MySQL). Zuvor: Community: die `EXPLAIN`-Abschnitte der Suite `community-db` (Listen, Cursor bis Position 6000, Zähl-, Dubletten-, Sperr- und Suchabfragen bei 24.000 bis 60.000 Themen) laufen auf MariaDB 10.11 und MySQL 8.0 grün; Korrekturen TMP-AP10-5 bis TMP-AP10-7 in AP-10, Prüfregeln INFO-10. Lasttest `community-load` (500.000 Beiträge) auf beiden Servern grün (Nachtrag 10.12.2026, AP-11 11.13). Hinweis INFO-1. | Formulareingänge auf MySQL 8.0 (siehe TMP-AP12-15). |
| 12.3 Pro Anfrage | ja, mit Befund (Nachtrag 10.12.2026) | Datei-, Netz- und Sitzungsarbeit mit `strace` und Messpunkten: Gäste ohne Sitzung und ohne Set-Cookie, einziger Netzzugriff ist die Datenbank. Befunde TMP-AP12-7 (YAML je Anfrage), TMP-AP12-8 (DDL je Rechteprüfung), TMP-AP12-9 und TMP-AP12-10 (Schema-Abgleich je Aufruf), TMP-AP12-11 (jede Datei der Mediathek geöffnet). `runSchemaOnce` an den 12 Stellen: ein `hash_file` je Quelldatei, vernachlässigbar. Hinweise INFO-14. | Optionen per Autoload (bereits gebündelt), Plugin-Hooks nicht einzeln gemessen. |
| 12.4 Cache | ja, mit Befund (Nachtrag 10.12.2026) | Schlüssel, Invalidierung, Stampede und Trennung von Gast und Angemeldet geprüft (INFO-15); Befund TMP-AP12-13 (nicht atomares Schreiben, parallel gemessen). Antwort-Header für Gäste und Angemeldete siehe AP-05 (`Router.php:788–822`). | Gemeinsamer Cache über mehrere Server (APCu je Server, Datei-Cache je Installation) nicht geprüft. |
| 12.5 Missbrauchslast | ja, mit Befund | Kommentar-Spam: TMP-AP12-1 bis TMP-AP12-4, Laufzeitmessung unten. Gedrosselt sind: Suche (`CMS/core/Routing/ThemeRouter.php:195–210`, mit `Retry-After`), Anmeldung und Registrierung (`Auth.php`, `PublicRouter.php:630`, 5 je 15 Minuten), Kommentare (Flood-Limit je Adresse und Konto, `CommentService.php:665–692`), Formulare (`FormSpamGuard`), Newsletter (`NewsletterFrontendController`), Web-Vitals (`ApiRouter`), API-Token-Erneuerung (30 je Stunde, `ApiRouter.php`), Community (`ContentGuard`, `CommunityAccess`). Der 404-Monitor ist auf 20 000 Zeilen begrenzt (`RedirectService.php:27, 207–211`), Aufräumen nach 90 Tagen (`:28, 232–240`). | Eingehende Zahlungs-Webhooks haben keine eigene Drosselung; sie verwerfen unsignierte Aufrufe vor jedem Datenbankzugriff (AP-08). |
| 12.6 Ressourcen | ja, mit Befund (Nachtrag 10.12.2026) | Exporte (CSV, Selbstauskunft, Sicherungen) gemessen und gelesen (INFO-16, INFO-17), ReDoS (INFO-18), PDF mit langem Beitrag gemessen: Befund TMP-AP12-14. `memory_limit` setzt das CMS nicht; Spitzen unter INFO-16 und TMP-AP12-14. Bildbomben: AP-06 (Pixelgrenze). | – (Nachtrag 13.12.2026: Längengrenze und Cache, TMP-AP12-14) |
| 12.7 Cron, Queues | ja, mit Befund (Nachtrag 10.12.2026) | Mit MariaDB, PHP-Server und SMTP-Attrappe gemessen: Überlappung (bis zu zehn parallele Läufe aus CLI, Web und Admin), Batchgröße und `--limit`, Versandlimit, Backoff je Fehlerart, Laufzeit bei hängendem Mail-Server, `SIGKILL` mitten im Versand und Wiederaufnahme über `locked_at`. Keine doppelte Zustellung. Befunde TMP-AP12-5 (umgesetzt) und TMP-AP12-6 (umgesetzt in AP-11, TMP-AP11-2), Hinweise INFO-5 bis INFO-9, Messung unten. Webhooks und DSGVO-Fristen nur im Quelltext: Sie laufen ausschließlich unter der Cron-Sperre. | Webhook-Zustellung praktisch (die SSRF-Prüfung lehnt lokale Ziele ab; braucht eine Testausnahme oder einen externen Empfänger) |
| 12.8 Frontend | ja (Nachtrag 10.12.2026) | Lighthouse mobil (Standarddrosselung) und Playwright gegen die Testinstallation im Standard-Theme: Startseite, Beitrag, Seite, Kategorie und Forum mit Leistung 96 bis 100, CLS 0, keine Webfonts, Bilder mit Maßen, `loading` und `fetchpriority`; als Regression im Browser-Teil von `TESTS/core-performance` (Leistung mindestens 90, CLS höchstens 0,1). Hinweise INFO-19. Community-Seiten im schlanken Theme: `community-lighthouse`. | Bildgewicht mit echten Fotos (die Fixture nutzt 1×1-Bilder ohne Varianten). |
| 12.9 Redirect-Manager | ja (Teil) | Paginierung mit 250 Regeln je Seite (`RedirectService.php:32, 260–290`); Treffer im 404-Monitor schreiben nur in `not_found_logs`, nicht in die Regeln. | Kein Hintergrund-Reload: Oberfläche. |

## Abweichungen

### TMP-AP12-1 – AntiSpam ab Werk ausgeschaltet (MEDIUM, umgesetzt)

`AntispamService::loadSettings()` setzte `antispam_enabled` auf `0`, solange niemand die Seite *Sicherheit → Anti-Spam* gespeichert hatte; weder Installer noch Migration legen den Wert an. Damit liefen Kommentare (und die Standard-Stufe der Formulare, soweit sie die globale Auswertung nutzt) ohne Honeypot, Mindestzeit, User-Agent-, Link- und Blacklist-Prüfung durch. Das Sicherheits-Audit warnte zwar, der Betreiber musste es aber sehen. Gemessen auf der Testinstanz ohne gespeicherte Einstellung: fünf von fünf Bot-Varianten wurden gespeichert.

**Umsetzung:** Standardwert `1` (`CMS/core/Services/AntispamService.php`). Ein ausdrücklich gespeichertes `0` bleibt aus.

### TMP-AP12-2 – Mindestzeit für Kommentare umgehbar (MEDIUM, umgesetzt)

`CommentService::isRejectedByAntispam()` übernahm `comment_started_at` als freie Zahl, und `AntispamService::evaluate()` prüfte die Mindestzeit nur bei `started_at > 0`. Ein Bot, der das Feld weglässt oder eine alte Zahl sendet, übersprang die Prüfung. Das signierte Formular-Token anonymer Besucher (`FormSpamGuard::timestampToken('comment-post|<id>')`, 4.1.0) trug die echte Ausgabezeit bereits, wurde aber nur als CSRF-Schutz genutzt.

**Umsetzung:** Das Theme gibt die Startzeit signiert aus; `CommentService::signedStartTime()` akzeptiert nur ein gültiges Token für denselben Beitrag (ersatzweise `csrf_token` der Gäste). Neues Kontextfeld `require_started_at`: Fehlt die Startzeit, lehnt `AntispamService` mit `missing_timestamp` ab. Eigene Formulare ohne dieses Feld verhalten sich wie bisher.

### TMP-AP12-3 – Lockfeld im Standard-Theme sichtbar (LOW, umgesetzt)

`comment_hp` trug die Klasse `visually-hidden`, die `cms-default/style.css` nicht definiert (nur `.sr-only`). Im Browser gemessen: ein unbeschriftetes Textfeld von 181 × 19 Pixeln unter dem Formular. Wer es ausfüllte, wurde bei aktivem AntiSpam als Spam abgewiesen.

**Umsetzung:** `.visually-hidden` teilt sich die Regel mit `.sr-only`. Nachher 1 × 1 Pixel, abgeschnitten; axe-core meldet im Formular keine Verstöße.

### TMP-AP12-4 – Moderation lernte nicht, Domain-Sperre nur für Absender (LOW, umgesetzt)

„Als Spam markieren“ hatte keine Wirkung auf neue Kommentare; dieselbe Adresse oder IP konnte sofort weiter senden. Ein Blacklist-Eintrag vom Typ `domain` traf nur die Domain der Absenderadresse, nicht die beworbene Domain im Text, und Links ohne Schema (`www.…`) zählten nicht zum Linklimit.

**Umsetzung (`AntispamService`):**
- Kommentare von Adressen mit Spam-Kommentar der letzten 180 Tage und von IPs mit Spam-Kommentar der letzten 14 Tage werden abgewiesen (`known_spammer`). Die kurze IP-Frist begrenzt Fehlsperren bei geteilten Adressen (Mobilfunk, Firmen-NAT).
- `domain` trifft Absenderdomain und verlinkte Rechner, jeweils samt Subdomains.
- Das Linklimit zählt `http(s)://`, `href="//…"` und `www.…`. Die Community entfernt Schemata absichtlich und hat eine eigene Linkgrenze; sie setzt dafür jetzt ausdrücklich `skip_link_limit` (`ContentGuard.php`).
- Zweites Lockfeld `url` (beschriftet „Website“, unsichtbar), das Bots für das übliche Website-Feld halten.

### TMP-AP12-5 – Nicht erreichbarer Mail-Server hält den Cron-Lauf je Job 15 Sekunden fest (MEDIUM, umgesetzt)

**Fundstelle:** `CMS/core/Services/MailQueueService.php`, `processDueJobs()` (Fehlerzweig nach dem Versand); SMTP-Timeout `MailService::SMTP_TIMEOUT_SECONDS = 15.0` (`CMS/core/Services/MailService.php:40`); Web-Zeitbudget `CronRunnerService::WEB_TIME_LIMIT_SECONDS = 300` (`CMS/core/Services/CronRunnerService.php:32`).

**Ablauf:** Antwortet der Mail-Server nicht (keine Begrüßung, Verbindung hängt) oder lehnt er die Verbindung ab, ordnet `classifyDeliveryFailure()` den Fehler als `network` ein. Der Job wurde neu geplant, der Batch lief aber mit dem nächsten Job weiter, der wieder bis zum Timeout wartete. Gemessen mit der hängenden Attrappe: drei Jobs brauchten 45 Sekunden. Mit der Standard-Batchgröße 10 sind das 150 Sekunden, mit der erlaubten Höchstgröße 100 sind es 25 Minuten.

**Auswirkung:** Solange der Lauf wartet, hält er `.cron-run.lock` beziehungsweise `.cron-mail.lock`; stündliche und tägliche Aufgaben (Aufbewahrungsfristen, Feeds, Webhooks) fallen in diesem Fenster aus, weitere Läufe enden mit `lock_active`. Über den Web-Cron überschreitet der Lauf das Zeitbudget von 300 Sekunden und bricht ohne Abschlussbericht ab. Jeder Job verbraucht dabei einen Versuch, obwohl der Fehler beim Server lag.

**Korrektur:** Nach einem Fehler der Kategorie `network` bricht der Batch ab, nachdem dieser eine Job neu geplant oder (beim letzten Versuch) als fehlgeschlagen markiert wurde. Die übrigen Jobs bleiben unverändert fällig, ohne gezählten Versuch. Die Zusammenfassung meldet `transport_unavailable`, die Meldung nennt den Abbruch, das Log erhält eine Warnung. Empfängerfehler (550) brechen nicht ab, Drosselung (4.7.1) brach schon vorher ab.

**Regression:** `TESTS/security/mail-queue-network.php` (SQLite, eingehängter Mail-Dienst): Ein Netzwerkfehler beim ersten Job führt zu genau einem Versandversuch, die anderen Jobs bleiben `pending` mit 0 Versuchen; ein Netzwerkfehler beim letzten Versuch markiert den Job als fehlgeschlagen und bricht ebenfalls ab; ein 550 bricht nicht ab. Gegenprobe mit dem alten Stand: 5 Fehlschläge.

**Status:** umgesetzt. Gemessen nach der Korrektur: 15 Sekunden, ein Job neu geplant, die übrigen unberührt; nach Rückkehr des Servers versendet der nächste Lauf alle.

**Konfidenz:** hoch (gemessen vor und nach der Korrektur).

### TMP-AP12-6 – Community-Benachrichtigungen und Neu-Render-Job sind nicht angemeldet (MEDIUM, umgesetzt in AP-11)

**Fundstelle:** `CMS/core/Services/Community/Service/NotificationDispatcher.php:262–335` (`onTopicCreated()` bis `onUserBanned()`), `:427` (`runQueue()`); `CMS/core/Services/Community/Service/SubscriptionService.php:382` (`onTopicCreated()`); `CMS/core/Services/Community/Service/RenderService.php:493` (`cronTick()`); `CMS/core/Services/FeatureHooks/CommunityHooks.php:44–130` (meldet Datenschutz, Aufbewahrung, Routen und Mitgliederbereich an, aber keinen dieser Empfänger).

**Ablauf:** Die Community löst Ereignisse wie `cms_community_topic_created`, `cms_community_post_created` und `cms_community_post_approved` aus. Zur Laufzeit hatten diese Ereignisse bei aktivem Modul keinen einzigen Empfänger. Dispatcher mit Lease-Verfahren, Abo-Logik und Neu-Render-Job sind vollständig implementiert und durch die Suiten `community-db` und `community-notify` direkt getestet, werden im Betrieb aber nie aufgerufen; weder ein Ereignis noch ein Cron-Hook ruft `runQueue()` oder `cronTick()`.

**Auswirkung:** Abonnements, Antworten, Zitate, Reaktionen und Moderationsentscheidungen erzeugen keine Benachrichtigung, weder im Mitgliederbereich noch per Mail; ein angestoßener Neu-Render nach Versionswechsel läuft nicht weiter. Changelog 4.2.0, `DOC/member/COMMUNITY.md` und der Datenschutzbaustein 8a (`CommunityLegal`, bei `notify_mail` ab Werk an) sagen diese Benachrichtigungen zu; der generierte Datenschutztext beschreibt damit eine Verarbeitung, die nicht stattfindet (AP-17, Nachtrag 10.12.2026). Eine doppelte Zustellung ist ausgeschlossen, aber nur weil gar nichts zugestellt wird.

**Korrektur:** in AP-11 umgesetzt (TMP-AP11-2, Nachtrag 10.12.2026 im [AP-11-Bericht](FOLGEAUDIT-AP-11-2026-11-23.md)): Anmeldung über `CommunityListeners` hinter dem Modul-Gate, Zustellung und Neu-Render im Cron, Abmeldelink; zwei gleichzeitige Zustell-Läufe gegen MariaDB ohne Doppelzustellung. Ursprüngliche Einordnung: Das Anmelden der Empfänger ändert Laufzeitverhalten, Last und Mailaufkommen der Community und gehört zur Abnahme von AP-11 (Community). Vorschlag: Anmeldung in `CommunityHooks::register()` hinter dem Modul-Gate, `runQueue()` und `cronTick()` in `cms_cron_mail_queue` beziehungsweise `cms_cron_hourly`, dazu ein Lauf mit zwei parallelen Cron-Prozessen gegen MariaDB.

**Status:** offen (AP-11).

**Konfidenz:** hoch (Quelltextsuche und Laufzeitzählung der Empfänger).

### TMP-AP12-7 · Sprachkataloge wurden bei jeder Anfrage aus YAML geparst (MEDIUM, umgesetzt)

**Fundstelle:** `CMS/core/Services/TranslationService.php:166–173` (Stand e7799539, `initTranslator()` ruft `parseCatalogFile()` für `de.yaml` und `en.yaml`).

**Ablauf:** Jede Anfrage, die einen übersetzten Text braucht (praktisch jede Seite), parste beide Sprachdateien mit Symfony Yaml. Zusammen sind das rund 500 KB. Gemessen in der Anfrage: `initTranslator()` 43 ms, das Parsen allein 30 ms (de) und 21 ms (en).

**Auswirkung:** Rund 40 bis 50 ms Rechenzeit je Seitenaufruf, für Gäste wie für angemeldete Konten, unabhängig von der Datenmenge. Auf der Startseite war das der größte Einzelposten.

**Korrektur:** Der geparste Katalog liegt im CacheManager (`lang_catalog_<Sprache>_<Prüfsumme>`, Gültigkeit 24 Stunden). Der Schlüssel enthält Pfad, Änderungszeit und Größe der Sprachdatei; ein Update erzeugt einen neuen Eintrag und löscht den vorigen. Der CacheManager prüft jeden Eintrag per HMAC, ein fremder Eintrag unter `cache/` wird verworfen. „Cache leeren“ im Admin leert auch die Kataloge. Ohne nutzbaren Cache wird wie bisher geparst.

**Regression:** `TESTS/core-performance/contracts.php` (ohne Datenbank): Katalog aus dem Cache gleich dem geparsten, zweiter Aufruf liest den Cache, geänderte Sprachdatei wird neu gelesen und der alte Eintrag entfernt, manipulierter Eintrag ohne gültige HMAC wird verworfen. Gegenprobe mit dem alten `TranslationService.php`: Fehlschlag.

**Status:** umgesetzt. Laden aus dem Cache rund 2 ms statt 30 bis 50 ms.

**Konfidenz:** hoch (gemessen vor und nach der Korrektur).

### TMP-AP12-8 · Rechteprüfung mit `CREATE TABLE` je Aufruf, Benutzerliste mit 162 Abfragen (MEDIUM, umgesetzt)

**Fundstelle:** `CMS/includes/functions/roles.php:314–324` (Stand e7799539, `cms_load_role_capabilities()` ruft `cms_ensure_role_permissions_table()` vor jedem SELECT); `CMS/core/Services/UserService.php:445–507` (`getUsers()` liest die Metadaten je Benutzer einzeln); `CMS/admin/modules/users/UsersModule.php:76–97, 399–432` (Bereiche des Mitgliederbereichs je Zeile, Schalter je Rolle neu gelesen).

**Ablauf:** Jede Rechteprüfung eines angemeldeten Kontos (`Auth::hasCapability()`) führte `CREATE TABLE IF NOT EXISTS …role_permissions` und ein SELECT aus. Die Benutzerliste prüfte das je Zeile, las je Zeile die Metadaten und je Zeile zwei Einstellungen. Gezählt am Server: Benutzerliste 162 Anweisungen, davon 25 DDL; jede Seite des Mitgliederbereichs 3 DDL (Rechte und Passkeys, TMP-AP12-10), die Übersicht 7.

**Auswirkung:** DDL hält unter MariaDB und MySQL eine Metadatensperre und beendet eine offene Transaktion. Bei vielen gleichzeitig angemeldeten Konten entsteht so Sperrverkehr auf einer Tabelle, die nur gelesen werden müsste. Die Benutzerliste wuchs mit der Seitengröße (200 Zeilen).

**Korrektur:** Rechte je Rolle werden je Anfrage gemerkt (`cms_role_capability_memo()`); `Database::noteWrite()` verwirft sie bei jedem Schreibzugriff auf `role_permissions`. In einer offenen Transaktion wird immer frisch gelesen und nichts gemerkt (Community: erneute Prüfung nach der Forumsperre). Die Tabelle wird nur noch angelegt, wenn das Lesen scheitert. `getUsers()` liest die Metadaten aller Zeilen in einer Abfrage; die Benutzerliste merkt die Bereiche je Rolle und die Schalter je Schlüssel.

**Regression:** `TESTS/core-performance/contracts.php` (SQLite): 50 Prüfungen für zwei Rollen ergeben zwei SELECTs und kein DDL, ein Schreibzugriff über `Database` verwirft den Speicher, in einer Transaktion wird jedes Mal gelesen, eine fehlende Tabelle wird angelegt. `TESTS/core-performance/run.php` (MariaDB): Benutzerliste höchstens 50 Abfragen, kein Muster öfter als erlaubt, keine Schema-Arbeit. Gegenprobe: mit dem alten `roles.php` Fehlschlag; mit dem alten `Database.php` (ohne Verwerfen) 3 Fehlschläge; DB-Teil mit dem alten Stand 162 Abfragen, 25 DDL, 53 gleiche Einstellungsabfragen.

**Status:** umgesetzt. Benutzerliste 162 → 44 Abfragen, Mitgliederbereich ohne DDL.

**Konfidenz:** hoch.

### TMP-AP12-9 · Bestellungen glichen bei jedem Seitenaufruf das Schema ab, mit `ALTER TABLE` (MEDIUM, umgesetzt)

**Fundstelle:** `CMS/admin/modules/subscriptions/OrdersModule.php:115` (Stand e7799539, `ensureTable()` im Konstruktor), `:182` (`ALTER TABLE … MODIFY COLUMN status`), `:202` (`SHOW COLUMNS` je Spalte).

**Ablauf:** Der Konstruktor prüfte bei jedem Aufruf der Bestellungen jede Spalte mit `SHOW COLUMNS` und führte ein `ALTER TABLE … MODIFY COLUMN status` aus, auch wenn sich nichts änderte. Gezählt: 54 Anweisungen, davon 24 Schema-Anweisungen.

**Auswirkung:** Ein `ALTER TABLE` je Seitenaufruf nimmt eine exklusive Metadatensperre auf `orders`; laufende Bestellvorgänge warten in dieser Zeit. Je nach Server und Spaltendefinition baut es die Tabelle neu auf.

**Korrektur:** Der Abgleich läuft über `Database::runSchemaOnce('orders_module', …)` einmal je Codestand; `hasColumn()` nutzt `columnExists()` mit Request-Cache.

**Regression:** `TESTS/core-performance/run.php` (MariaDB): Bestellungen höchstens 36 Abfragen, keine Schema-Arbeit laut Server. Gegenprobe mit dem alten Stand: 54 Abfragen, 24 Schema-Anweisungen, 23 gleiche `SHOW COLUMNS`.

**Status:** umgesetzt. 54 → 30 Abfragen.

**Konfidenz:** hoch.

### TMP-AP12-10 · Passkeys prüften ihre Tabelle bei jeder Anfrage im Mitgliederbereich (LOW, umgesetzt)

**Fundstelle:** `CMS/core/Auth/Passkey/WebAuthnAdapter.php:433–523` (Stand e7799539, `ensureCredentialsTable()` mit `SHOW TABLES LIKE` und `SHOW COLUMNS`).

**Ablauf:** Jede Seite des Mitgliederbereichs fragte über die Passkey-Übersicht nach, ob die Tabelle existiert und welche Spalten sie hat.

**Auswirkung:** Zwei Schema-Abfragen je Seitenaufruf angemeldeter Mitglieder.

**Korrektur:** Die Prüfung läuft über `runSchemaOnce('passkey_credentials', …)`; danach gelten Tabelle und Spalten (`CREDENTIAL_COLUMNS`) als vorhanden.

**Regression:** `TESTS/core-performance/run.php` (MariaDB): Mitglied Übersicht ohne Schema-Arbeit laut Server. Gegenprobe: vor dieser Korrektur 1 Schema-Anweisung auf der Übersicht.

**Status:** umgesetzt.

**Konfidenz:** hoch.

### TMP-AP12-11 · Mediathek öffnete für den Ordnerbaum jede Datei und lud Verwendungen einzeln (MEDIUM, umgesetzt)

**Fundstelle:** `CMS/admin/modules/media/MediaModule.php:2309–2315` (Stand e7799539, `appendMoveTargetOptions()` ruft `getItems()` je Ordner); `CMS/core/Services/Media/MediaRepository.php:540` (`mime_content_type()` je Datei); `CMS/core/Services/Media/MediaUsageIndex.php:272–297` (`usageMap()` lädt jeden verwendenden Inhalt über `load()` samt Inhalt DE und EN).

**Ablauf:** Für die Auswahl „Verschieben nach“ baute die Mediathek den Ordnerbaum über `getItems()`. Das liest je Datei Größe, Zeit und MIME-Typ und öffnet dafür jede Datei. Gemessen mit `strace` bei 10.000 Dateien: 10.166 `openat` je Aufruf der Mediathek, 277 ms. Die Ordneransicht lud danach je verwendendem Beitrag den ganzen Datensatz: 247 Abfragen für einen Ordner mit 416 Bildern.

**Auswirkung:** Die Mediathek wurde mit jeder Datei langsamer, auch wenn nur ein Ordner angezeigt wurde; die Ordneransicht las je Bild die Inhaltsspalten aller verwendenden Beiträge.

**Korrektur:** `MediaRepository::getFolders()` (über `MediaService::getFolders()`) liest nur Unterordner; der Baum nutzt sie. Neue Schnittstelle `MediaReferenceTitles` mit `describeMany()`: Beiträge und Seiten liefern Titel und Link vieler Inhalte in einer Abfrage ohne Inhaltsspalten; andere Extraktoren laden wie bisher einzeln.

**Regression:** `TESTS/core-performance/contracts.php`: `getFolders()` liefert dieselben Ordner wie `getItems()`, der Baum entsteht ohne `getItems()`. `TESTS/media-usage/run.php`: eine Sammelabfrage für zwölf Beiträge, kein `load()`, Ergebnis gleich dem Weg über `load()`, fehlende IDs fallen weg. `TESTS/core-performance/run.php`: Medienordner höchstens 35 Abfragen. Gegenprobe: alter `MediaModule.php` 7 Aufrufe von `getItems()`; alter `MediaUsageIndex.php` 3 Fehlschläge; DB-Teil mit dem alten Stand 247 Abfragen, 207 gleiche Einzelabfragen.

**Status:** umgesetzt. Mediathek 277 → 51 ms und 10.166 → 503 `openat`; Medienordner 247 → 29 Abfragen.

**Konfidenz:** hoch.

### TMP-AP12-12 · Kategorie-Leiste des Standard-Themes las alle Beiträge bei jedem Seitenaufruf (LOW, umgesetzt)

**Fundstelle:** `CMS/themes/cms-default/functions.php:2053–2094` (Stand e7799539, `meridian_load_categories()`).

**Ablauf:** Für die Beitragszahl je Kategorie in Kopf, Seitenleiste und Fuß las das Theme bei jeder Seite alle veröffentlichten Beiträge mit Hauptkategorie und alle Zuordnungen, bei 5.000 Beiträgen rund 6.000 Zeilen in zwei Abfragen (rund 14 ms am Datenbankserver).

**Auswirkung:** Kosten auf jeder Frontend-Seite, linear mit der Zahl der Beiträge.

**Korrektur:** `ThemeArchiveRepository::getPublishedCategoryPostCounts()` zählt in einer Abfrage (`UNION` aus Haupt- und Zusatzkategorie, jeder Beitrag einmal) und legt das Ergebnis in den Übersichts-Cache des Cores. Den verwirft `Database::noteWrite()` bei Änderungen an Beiträgen und Kategorien (nicht beim Aufrufzähler), spätestens nach 10 Minuten oder zur nächsten geplanten Veröffentlichung.

**Regression:** `TESTS/core-performance/contracts.php` (SQLite): Zahlen je Kategorie ohne Entwurf, Papierkorb und geplante Beiträge, zweiter Aufruf aus dem Cache, Änderung verwirft ihn, Aufrufzähler nicht; das Theme nutzt die Zahlen. `TESTS/core-performance/run.php`: Budgets der Frontend-Seiten. Gegenprobe: alter Stand ohne die Methode Fehlschlag; DB-Teil zwei Abfragen mehr auf jeder Frontend-Seite.

**Status:** umgesetzt.

**Konfidenz:** hoch.

### TMP-AP12-13 · Datei-Cache schrieb nicht atomar, parallele Leser verwarfen Einträge als Manipulation (MEDIUM, umgesetzt)

**Fundstelle:** `CMS/core/CacheManager.php:186` (Stand e7799539, `file_put_contents(…, LOCK_EX)` in `set()`), `:767` (`readCacheFile()` liest ohne Sperre).

**Ablauf:** `file_put_contents()` mit `LOCK_EX` kürzt die Datei und schreibt sie dann; `get()` liest ohne Sperre. Ein paralleler Leser sah eine leere oder halbe Datei, hielt sie für ein altes Format oder eine Manipulation, schrieb bei HMAC-Fehlern „mögliche Manipulation“ ins Fehlerlog und löschte die Datei. Gemessen mit einem Schreiber und drei Lesern auf demselben Schlüssel (1 s): 20 Treffer und rund 3 Millionen Fehlversuche, in einzelnen Läufen HMAC-Alarme.

**Auswirkung:** Unter Last fiel der Cache gerade dann aus, wenn er gebraucht wurde (Feed, Übersichten, Menüs, jetzt auch Sprachkataloge), und Fehlalarme im Log verdecken echte Manipulationen.

**Korrektur:** `set()` schreibt in eine temporäre Datei im selben Verzeichnis und benennt sie mit `rename()` um. Ein Leser sieht immer den alten oder den neuen Eintrag.

**Regression:** `TESTS/core-performance/contracts.php` mit `TESTS/core-performance/cache-race-worker.php`: ein Schreiber und drei Leser in eigenen Prozessen, keine HMAC-Alarme, höchstens 1 % Fehlversuche, keine temporären Dateien. Gegenprobe mit dem alten `CacheManager.php`: 0 Treffer und rund 3 Millionen Fehlversuche, Fehlschlag.

**Status:** umgesetzt. Nachher 1.864 Treffer, 0 Fehlversuche, 0 Alarme.

**Konfidenz:** hoch.

### TMP-AP12-14 · Öffentliche PDF-Ansicht ohne Begrenzung (MEDIUM, umgesetzt)

**Fundstelle:** `CMS/core/Router.php:577, 1403` und `CMS/core/Routing/ThemeRouter.php:1338` (Stand e7799539, `?pdf=1` an jeder öffentlichen Seite und jedem Beitrag, `streamContentAsPdf()`); dokumentiert in `DOC/theme/COMPONENTS.md`.

**Ablauf:** Jeder Besucher kann `?pdf=1` an jede Seiten- und Beitragsadresse hängen; Dompdf rendert dann ohne Cache und ohne Drosselung. Gemessen: ein Beitrag mit 4 KB Inhalt 70 ms und 66 bis 96 MB Spitze, ein langer Beitrag (144 KB, Tabelle mit 300 Zeilen) 2,1 s und 122 MB Spitze je Anfrage.

**Auswirkung:** Wenige parallele Anfragen belegen alle PHP-Prozesse und mehrere hundert MB Speicher. Bei `memory_limit = 128M` liegt ein einzelner langer Beitrag knapp unter der Grenze.

**Korrektur:** `PdfService::acquireRenderSlot()` vergibt höchstens `RENDER_SLOTS = 2` gleichzeitige Erzeugungen je Installation (Dateisperren `cache/pdf-render-<n>.lock`, gelten für alle PHP-Prozesse). Ohne freien Platz antwortet der Router mit 503, `Retry-After: 10` und `Cache-Control: no-store`; der Platz wird auch bei einem Fehler freigegeben. Ohne beschreibbares `cache/` bleibt es beim bisherigen Verhalten.

**Regression:** `TESTS/core-performance/contracts.php`: zwei Plätze, der dritte gleichzeitige Versuch erhält keinen, nach Freigabe wieder frei; der Router holt den Platz vor Dompdf und gibt ihn im `finally` frei. Gegenprobe mit altem `PdfService.php` und `Router.php`: Fehlschlag. Praktisch geprüft: sechs parallele Anfragen auf den langen Beitrag ergaben 2 × 200 nach je 2,1 s und 4 × 503 nach 0,15 s.

**Status:** umgesetzt. Offen: Speicherbedarf einer einzelnen Erzeugung sehr langer Inhalte; ein Cache der fertigen PDF je Inhaltsstand und eine Obergrenze für die Inhaltsgröße wären Folgeschritte.

**Konfidenz:** hoch.


**Nachtrag 13.12.2026 (Rest umgesetzt):** Dompdf wächst stärker als linear (gemessen: 140 KB HTML 1,4 s und 54 MB, 300 KB 3,8 s und 86 MB, 600 KB 9,4 s und 150 MB, 1,2 MB 31 s und 284 MB). `Router::streamContentAsPdf()` erzeugt für Inhalte über `PdfService::MAX_PUBLIC_HTML_BYTES` (300 KB) kein PDF (422 mit Hinweis auf die Druckfunktion) und liefert erzeugte PDFs aus `cache/pdf/<sha256>.pdf` (Schlüssel aus Titel, Inhalt, Stand der Vorlage; 24 h, höchstens 200 Dateien, atomar geschrieben) ohne Platz und ohne Dompdf. Regression `TESTS/core-performance/contracts.php` („Längengrenze und Zwischenspeicher“): Inhalt über der Grenze ohne Dompdf, zweiter Aufruf bei belegten Plätzen aus dem Cache, geänderter Inhalt neuer Schlüssel, Ablauf. Gegenprobe mit dem alten Router: der Lauf bricht ab (Dompdf erzeugt den 330-KB-Inhalt, `stream()` scheitert).

### Laufzeitmessung

Testinstanz mit MariaDB 10.11 und PHP-Server, Beitrag mit offenen Kommentaren, keine gespeicherten AntiSpam-Einstellungen. Jede Anfrage holt vorher die Seite (gültiges Formular-Token).

| Fall | Vorher (`e1d6105`) | Nachher |
|---|---|---|
| 1 Bot sendet sofort, ohne `comment_started_at` | gespeichert | abgewiesen (`minimum_time`, Startzeit aus dem Formular-Token) |
| 2 Bot sendet sofort, Startzeit `1000000000` | gespeichert | abgewiesen (`minimum_time`) |
| 3 Bot füllt alle Textfelder (`url`) | gespeichert | abgewiesen (`honeypot`) |
| 4 Absender nach 4 Sekunden, Felder wie im Theme | gespeichert | gespeichert |
| 5 Dieselbe Adresse, nachdem 4 als Spam markiert wurde | gespeichert | abgewiesen (`known_spammer`) |
| 6 Link `www.shop.pills.example`, Domain `pills.example` gesperrt | abgewiesen (Flood-Limit, 5 je 15 Minuten) | abgewiesen (`blacklist`) |

Gast und angemeldetes Mitglied im Browser (Playwright, 3,5 Sekunden Bearbeitung): beide Kommentare gespeichert.

### Messung Cron und Warteschlangen (Nachtrag 10.12.2026)

Testinstanz mit MariaDB 10.11, PHP-Server mit sechs Workern, SMTP-Attrappe auf einem lokalen Port. Doppelte Zustellung wurde an den Empfangsprotokollen der Attrappe gezählt (gleicher Job zweimal angenommen).

| Fall | Ergebnis |
|---|---|
| 60 Jobs, Versand je 200 ms; sechsmal `cron.php --task=mail-queue`, zweimal `--task=all --force`, zwei Admin-Läufe gleichzeitig | 0 doppelt; weitere Läufe enden mit `lock_active` oder `skipped`; `mail-queue` läuft während eines `all`-Laufs über die eigene Sperre |
| 40 Jobs; vier Web-Läufe (Token im Header), zwei CLI-Läufe `all`, ein Admin-Lauf | 21 versendet, 0 doppelt; Web-Lauf mit HTTP 429, CLI mit Exit-Code 1 |
| Admin „Jetzt verarbeiten“ (ohne Dateisperre) gleichzeitig mit Cron | 0 doppelt: Der Zugriff auf einen Job ist ein atomares `UPDATE … WHERE status = 'pending'`; eine Korrektur in 4.2 ist nicht nötig |
| Versandlimit 8 je Minute, acht parallele Admin-Läufe; versetzt Cron und zwei Admin-Läufe | keine Überschreitung (5 bis 6 versendet), siehe INFO-7 |
| 25 Jobs, Batchgröße 10; `--limit=3` | 10 beziehungsweise 3; `--task=all` verarbeitet die Warteschlange zweimal (vor und nach den stündlichen Aufgaben) |
| 451 (vorübergehend) | Kategorie `network`, Wartezeit gleichbleibend 300 s, Versuche 1, 2, 3, dann fehlgeschlagen (`max_attempts` 3), siehe INFO-5 |
| 550 (Empfänger) | sofort fehlgeschlagen, Batch läuft weiter |
| 4.7.1 (Drosselung) | Batch hält nach einem Job an, Wartezeit 900 s |
| Mail-Server hängt (keine Begrüßung), 3 Jobs | vorher 45 s, alle drei mit Versuch; nachher 15 s, ein Job neu geplant (TMP-AP12-5) |
| `SIGKILL` nach 3 s während eines Versands von 8 s | Job bleibt `processing` mit Versuch 1; die Dateisperren gibt das Betriebssystem frei; der nächste Lauf startet sofort und versendet die übrigen Jobs |
| derselbe Job, `locked_at` 16 Minuten zurück | `released_stale` 1, erneut versendet (mindestens einmal, siehe INFO-6); bei ausgeschöpften Versuchen fehlgeschlagen mit `stale_lock` |

### Messung Abfragen je Seite (Nachtrag 10.12.2026)

Anweisungen je Anfrage am Server (`Questions`), zweiter Aufruf, MariaDB 10.11.14, Bestand wie im Nachtrag. „Vorher“ ist der Stand e7799539 mit derselben Suite; in Klammern Schema-Anweisungen.

| Seite | vorher | nachher | Budget |
|---|---|---|---|
| Startseite | 27 | 25 | 26 |
| Blog, Blog Seite 50 | 26, 26 | 24, 24 | 25 |
| Beitrag | 30 | 28 | 28 |
| Seite | 27 | 25 | 26 |
| Kategorie, Schlagwort, Autor | 28, 27, 30 | 26, 25, 28 | 27, 26, 29 |
| Suche, Suche ohne Treffer | 34, 32 | 32, 30 | 33, 31 |
| 404, RSS-Feed, HTML-Sitemap | 27, 13, 29 | 25, 13, 27 | 26, 14, 28 |
| Mitglied: Übersicht | 62 (7) | 49 (0) | 50 |
| Mitglied: Profil, Benachrichtigungen, Abo, Rechnungen, Dateien | 31 bis 35 (je 3) | 26 bis 30 (0) | 27 bis 31 |
| Admin: Übersicht | 64 (1) | 63 (0) | 69 |
| Admin: Beiträge, Seiten | 39, 38 | 39, 38 | 45, 44 |
| Admin: Benutzer | 162 (25) | 44 (0) | 50 |
| Admin: Medien | 23 | 23 | 29 |
| Admin: Medienordner (416 Bilder) | 247 | 29 | 35 |
| Admin: Bestellungen | 54 (24) | 30 (0) | 36 |
| Admin: Formulare, Formulareingänge, Kommentare | 30, 25, 23 | 30, 25, 23 | 36, 31, 29 |

Zeiten (Messpunkte in einer Kopie, PHP 8.3 mit OPcache): Sprachkataloge 43 ms → 2 ms je Anfrage (TMP-AP12-7), Mediathek 277 → 51 ms (TMP-AP12-11), Medienordner 115 → 86 ms. Frontend mobil (Lighthouse, Standarddrosselung, PHP-Server ohne Kompression): Leistung 96 bis 97, LCP 2,3 bis 2,5 s, TBT 0 ms, CLS 0; über einen gzip-Proxy 100. Gewicht unkomprimiert: Dokument 28 bis 51 KB, Stylesheets 138 bis 145 KB (gzip 24 bis 26 KB), Skripte 43 bis 61 KB.

### TMP-AP12-15 · Startseite „Beliebt“ und Admin-Listen ohne passenden Index (LOW, umgesetzt)

**Fundstelle:** `CMS/themes/cms-default/home.php` (`ORDER BY p.views DESC LIMIT 3`), `CMS/admin/modules/posts/PostsModule.php` (`status <> 'trash' ORDER BY created_at DESC`), Benutzerliste (`ORDER BY u.created_at DESC`), `FormSubmissionService` (`ORDER BY s.created_at DESC, s.id DESC`), `DashboardService::getUserStats()` (Zähler nach `status`, `DATE(last_login) = CURDATE()`, `DATE(created_at) = CURDATE()`, `created_at >= …`).

**Ablauf:** `EXPLAIN` auf MariaDB 10.11 mit 5.000 Beiträgen, 2.000 Benutzern und 3.000 Formulareingängen: `type ALL` mit „Using filesort“ für Beitrags- und Formularliste, `ref idx_status_published` plus Sortierung aller veröffentlichten Beiträge für „Beliebt“ (INFO-11), Vollscans für jeden Benutzerzähler; `DATE()` auf der Spalte schließt jeden Index aus.

**Auswirkung:** Kosten wachsen linear mit dem Bestand auf jeder Startseite und jeder Admin-Übersicht; keine Datenfolgen.

**Korrektur:** Indizes `posts.idx_posts_status_views (status, views)`, `posts.idx_posts_created (created_at)`, `users.idx_users_status`, `users.idx_users_created`, `users.idx_users_last_login`, `form_submissions.idx_form_submissions_created`, je im CREATE von `SchemaManager::getSchemaQueries()` und in `REQUIRED_INDEXES` (Laufzeitprüfung und Datenbank-Update ergänzen sie ohne neue Schema-Version). „Heute“ als Bereich `spalte >= CURDATE() AND spalte < CURDATE() + INTERVAL 1 DAY` (auch für Sitzungen).

**Regression:** `TESTS/core-performance/run.php` („Indizes für Startseite „Beliebt“ und Admin-Listen“): `EXPLAIN` ohne Vollscan und ohne Sortierung; die Benutzerliste an einer Kopie mit 40.000 Zeilen, weil der Optimierer 2.000 Zeilen mit und ohne Index im Speicher sortiert. Vor der Korrektur zeigte `EXPLAIN` dieselben Anweisungen als Vollscan mit Sortierung (Messung vom 13.12.2026 auf MariaDB, Skript außerhalb des Repositorys), die Prüfung ist ohne die Indizes also rot. `schema-v27` (Strukturregel für `REQUIRED_INDEXES`) grün. Auf MySQL 8.0.46 wählt der Optimierer für die Formulareingänge bei zwei Formularen einen Hash-Join mit Sortierung; dort nur Hinweis, offen.

**Status:** umgesetzt; Formulareingänge auf MySQL offen. **Konfidenz:** hoch.

### TMP-AP12-16 · Feste Abfragen je Anfrage (LOW, umgesetzt)

**Fundstelle:** `Knowledgebase\Database\Installer::maybeUpgrade()` (eigene Abfrage, Option mit `autoload = 0`), `NewsletterInstaller::maybeUpgrade()` (Versionsabfrage und `information_schema` je Anfrage), `IntegratedPluginService::readJsonOption()` (je Aufruf eine Abfrage, im Adminbereich mehrfach je Seite).

**Ablauf/Auswirkung:** INFO-12: drei bis vier Abfragen auf jeder Seite, im Adminbereich zehn, unabhängig vom Inhalt.

**Korrektur:** Versionsstände über `OptionStore` (eine Abfrage für alle Autoload-Optionen); die Wissensdatenbank speichert ihren Stand mit `autoload = 1` und hebt einen Bestand mit `autoload = 0` einmalig an (`OptionStore::isLazy()`); die Tabellenprüfung des Newsletters läuft über `runSchemaOnce()` einmal je Codestand.

**Regression:** Budgets in `TESTS/core-performance/run.php` auf die Messung vom 13.12.2026 gesenkt (z. B. Startseite 26 → 22, Admin-Übersicht 69 → 59, Admin-Benutzer 50 → 40), Grenze für Einzelabfragen in `settings` 6 → 3; MariaDB und MySQL grün. Mit dem alten Stand überschreiten alle Seiten ihr Budget.

**Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP12-17 · Datenbanksicherung per E-Mail löschte die Sicherung vor dem Versand (LOW, umgesetzt)

**Fundstelle:** `CMS/core/Services/BackupService.php`, `emailDatabaseBackup()` und `sendEmailWithAttachment()` (Stand d8fc6e06).

**Ablauf:** Bei aktiver Warteschlange wurde die Mail mit dem Pfad der temporären Sicherung eingereiht und die Datei sofort gelöscht; der spätere Versand scheiterte mit „Anhang ist nicht lesbar“ (INFO-17). Die Methode war nirgends angebunden.

**Auswirkung:** Keine im Betrieb; bei einer Anbindung wäre jede Sicherung verloren gewesen, und der Dump läge unverschlüsselt in einem fremden Postfach.

**Korrektur:** **entschieden 13.12.2026:** entfernt statt angebunden, weil ein Dump per E-Mail Passwort-Hashes und personenbezogene Daten unverschlüsselt über fremde Mailserver verteilt, die üblichen Anhanggrenzen schon mittlere Installationen nicht tragen und verschlüsselte Offsite-Kopien bereits über `Backup\OffsiteBackupService` laufen. `DOC/admin/system-settings/BACKUP.md` nachgezogen.

**Regression:** `TESTS/security/backup-restore-sql.php` („keine Datenbanksicherung per E-Mail“); mit dem alten Stand rot.

**Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP12-18 · Webhook-Zustellung ohne Übernahme, doppelte Zustellung möglich (LOW, umgesetzt)

**Fundstelle:** `CMS/core/Services/Webhooks/WebhookService.php`, `deliver()`.

**Ablauf:** `deliver()` las die Zustellung und sendete, ohne sie zu übernehmen. „Test senden“ im Adminbereich stellt sofort zu; ein gleichzeitiger Cron-Lauf (`deliverDue()`) sah dieselbe Zustellung noch als ausstehend und sendete sie ebenfalls (INFO-9). Auch ein erneuter Aufruf für eine bereits zugestellte ID sendete erneut.

**Auswirkung:** Doppelte Zustellung an den Empfänger (gleiche Zustell-ID); Empfänger ohne Entdoppelung verarbeiten das Ereignis zweimal.

**Korrektur:** Bedingtes UPDATE vor dem Senden (`next_attempt_at` auf jetzt + `CLAIM_SECONDS` = 300 s, nur bei `status = 'pending'` und fälligem Termin); ohne Übernahme `skipped`. Bricht der Prozess ab, ist die Zustellung nach 300 s wieder fällig.

**Regression:** `TESTS/webhooks/run.php` („Zustellung praktisch“): lokaler HTTP-Empfänger (PHP-Server), der die Signatur `v1=HMAC-SHA256(Geheimnis, Zeitstempel.Body)` und den Zeitstempel selbst prüft; während der Testzustellung läuft der Cron. Erwartet: zwei Anfragen, jede ID einmal, Signaturen gültig. Gegenprobe mit dem alten Dienst: 4 Fehlschläge (Testereignis doppelt).

**Status:** umgesetzt. **Konfidenz:** hoch.

## Hinweise ohne Änderung

- **INFO-1:** `RedirectService::writeNotFoundLog()` zählt bei jedem neuen Pfad mit `SELECT COUNT(*)` die Tabelle (bis 20 000 Zeilen), bevor sie einfügt. Bei Bot-Wellen mit vielen verschiedenen Pfaden ist das eine zusätzliche Abfrage je 404; ein gecachter Zähler oder ein Index-Zählwert wäre billiger.
- **INFO-2:** Die Firewall (`SecurityRuntimeService`) begrenzt Anfragen je IP (Profile 60 bis 300 je Minute) und sperrt per Regel IPs, Netze, Länder und User-Agents. Sie prüft keine Inhalte; einzelne Spam-Kommentare am Tag liegen weit unter dem Limit. In der Doku (`FIREWALL.md`, `ANTISPAM.md`) jetzt ausdrücklich genannt.
- **INFO-3 (entschieden 13.12.2026):** kein Captcha für Kommentare, weil jeder Kommentar ohnehin in die Freigabe geht (`status = 'pending'`), Flood-Grenze und Honeypots unabhängig vom Seiten-Cache greifen und ein Captcha eine Sitzung auf der bewusst sitzungsfreien, öffentlich cachebaren Beitragsseite (4.1.0) erzwingen würde. Ursprünglicher Hinweis: Wird die Beitragsseite für Gäste öffentlich gecacht, misst die Mindestzeit ab der Ausgabe in den Cache, nicht ab dem Seitenaufruf; Bots, die die Seite holen und sofort senden, kommen dann durch. Ein Captcha für Kommentare bräuchte eine Sitzung (die Seite ist bewusst sitzungsfrei, 4.1.0) oder ein nachgeladenes Fragment; offen als Folgeschritt.
- **INFO-4 (07.12.2026, MySQL 8.0 in der CI; erledigt am 10.12.2026, siehe Nachtrag und AP-10 TMP-AP10-5 bis TMP-AP10-7):** Die `EXPLAIN`-Prüfungen der Community-Suite sind auf den Planer von MariaDB 10.11 abgestimmt. Auf MySQL 8.0 weichen sie ab: Die Forenliste mit Cursor nutzt `ref` über das Forum mit dem Keyset nur als Filter und liest damit bis zur Cursor-Position (307, 1556 und 3055 Lesezugriffe an Position 250, 1500 und 3000 statt höchstens 100); „Unbeantwortet“, Folgeseite, sortiert per Filesort; „Erster ungelesener Beitrag“ geht über den Primärschlüssel statt über `idx_community_posts_topic`. Drei weitere Abweichungen sind harmlos (leere Trefferliste ohne Plan, Index-Schnitt mit einer Zeile, kurze Wartezeit einer neuen Meldung). Folge: Auf MySQL 8 werden tiefe Seiten großer Foren mit der Position langsamer. Vorschlag für 42X-02: Keyset-Bedingung als ausgeschriebene `OR`-Kette statt Zeilenvergleich oder Indexhinweis, Messung auf beiden Datenbanken.
- **INFO-5 (10.12.2026, umgesetzt 13.12.2026):** `MailQueueService::resolveRetryDelay()` verdoppelt die Wartezeit je Versuch (300, 600, 1.200, 2.400 s bei Standardwerten, höchstens ein Tag); empfohlene Wartezeit des Mailers und Drosselung bleiben fest. Regression `TESTS/security/mail-queue-network.php`; mit dem alten Stand rot (300 s je Versuch). `DOC/admin/system-settings/MAIL.md` nachgezogen. Ursprünglich: Die Wartezeit nach vorübergehenden Fehlern ist fest (`queue_retry_delay_seconds`, Standard 300 s, `MailQueueService.php:83`; Drosselung 900 s), nicht exponentiell. Bei kurzen Ausfällen ist der dritte Versuch nach zehn Minuten verbraucht; ein längerer Ausfall des Mail-Servers lässt Jobs endgültig scheitern. Mit TMP-AP12-5 verbraucht ein Ausfall je Lauf nur noch einen Versuch eines einzigen Jobs. Exponentielle Wartezeit wäre ein Folgeschritt.
- **INFO-6 (10.12.2026):** Nach einem Prozessende mitten im Versand bleibt der Job `processing` und wird erst nach `queue_lock_timeout_seconds` (Standard 900, mindestens 60) erneut versendet. Hat der Mail-Server die Mail vor dem Abbruch angenommen, geht sie ein zweites Mal hinaus (Zustellung mindestens einmal). Das ist die übliche Semantik einer Warteschlange ohne Rückmeldung des Servers; ein Abbruch genau zwischen Annahme und Statusänderung ist selten.
- **INFO-7 (10.12.2026):** Das Versandlimit zählt Zugriffe, nicht Versendungen: Bei acht gleichzeitigen Admin-Läufen zeigte das Fenster 8, versendet wurden 6. Das Limit wird nie überschritten, unter Gleichzeitigkeit aber nicht ausgeschöpft.
- **INFO-8 (10.12.2026):** `hourly_last_run` und `daily_last_run` werden gesetzt, bevor die Aufgaben laufen (`CronRunnerService.php:524, 672`). Endet der Prozess mittendrin, laufen die restlichen Aufgaben erst im nächsten Zeitfenster. Das verhindert Schleifen bei einer abstürzenden Aufgabe; jede Aufgabe ist einzeln gekapselt (`runCronHookIsolated`).
- **INFO-9 (10.12.2026, umgesetzt 13.12.2026 als TMP-AP12-18):** Webhooks werden nicht per atomarem `UPDATE` übernommen; sie werden nur aus `cms_cron_mail_queue` und `cms_cron_hourly` zugestellt, beide unter der Cron-Sperre, und sind damit serialisiert. Theoretisch bleibt der Fall „Test senden“ im Admin gleichzeitig mit einem Cron-Lauf auf dieselbe gerade ausgelöste Testzustellung. Praktisch nicht geprüft, weil die SSRF-Prüfung lokale Ziele ablehnt.
- **INFO-10 (Nachtrag 10.12.2026):** Zwei Planunterschiede von MySQL 8.0 sind gewollt und jetzt in den Prüfregeln erlaubt: `renderBatch()` ohne Treffer (`rendered_version < 0` auf einer UNSIGNED-Spalte) ergibt auf MySQL „Impossible WHERE“ ohne Index und ohne Lesezugriff, und „offene Meldungen eines Melders“ nutzt bei wenigen Zeilen einen Index-Schnitt (`index_merge`) mit dem erwarteten Index (Regel `mergeRows`, höchstens 5 Zeilen). Beide Prüfungen bleiben auf MariaDB unverändert streng.
- **INFO-11 (10.12.2026, umgesetzt 13.12.2026 in TMP-AP12-15):** Startseite des Standard-Themes: Die Liste „Beliebt“ (`CMS/themes/cms-default/home.php:81`) sortiert alle veröffentlichten Beiträge nach `views` ohne Index (Filesort über rund 4.500 Zeilen, rund 12 ms, wächst linear) und liest `p.*`. Dazu drei `SELECT * FROM cms_pages WHERE slug = ?` für die Rechtstexte im Fuß (mit Inhaltsspalten) und `SELECT p.*` für die Karten. Ein Index auf `(status, views)` und benannte Spalten wären Folgeschritte für 12.2.
- **INFO-12 (10.12.2026, umgesetzt 13.12.2026 als TMP-AP12-16):** Feste Abfragen je Anfrage, unabhängig von der Seite: drei Versionsstände als Einzelabfragen (`cms_knowledgebase_version`, `cms_newsletter_version`, `integrated_plugins_migration`), `COUNT(*)` über `kb_entries`, `tableExists()` für `newsletter_subscribers` (der positive Cache gilt nur je Anfrage), auf der Suche zwei weitere `tableExists()` (`search_queries`, `search_term_daily`). Zusammen rund sechs Abfragen je Seite, bündelbar über Autoload-Optionen und `runSchemaOnce`. Die Suite erlaubt dafür höchstens sechs gleiche Einzelabfragen von Einstellungen.
- **INFO-13 (10.12.2026):** Admin-Listen zeigen 200 Zeilen je Seite: Beiträge 1,2 MB HTML (gzip 40 KB), Kommentare 2,5 MB (49 KB), Bestellungen 1,2 MB. Die Ordneransicht der Mediathek ist nicht paginiert: 416 Dateien ergaben 4,3 MB HTML. Die Abfragen bleiben je Seite gleich (Folgeseiten geprüft); die Seitengröße wäre eine Entscheidung der Oberfläche.
- **INFO-14 (10.12.2026):** Mediathek: Ohne aufgebauten Verwendungsindex durchsucht `MediaUsageService` je Ordneransicht den Inhalt aller Beiträge und Seiten (rund 0,85 bis 1 s bei 5.000 Beiträgen). Der Index wird unter Medien → Werkzeuge aufgebaut; ein Hinweis in der Mediathek, solange er fehlt, wäre ein Folgeschritt. `getDiskUsage()` läuft bei jeder Ansicht über den ganzen Upload-Baum (10.000 `stat`, rund 20 ms). Je Frontend-Anfrage liest das Theme `theme.json` (22 KB) und je Beitragsbild bis zu 15 `stat` für Varianten; beides gering.
- **INFO-15 (10.12.2026, 12.4):** Cache-Prüfung ohne weiteren Befund. Schlüssel: Datei-Cache `sha512(Schlüssel)`, APCu mit Präfix aus ABSPATH (mehrere Installationen getrennt), Admin-Menü mit der Rechte-Matrix des Kontos im Schlüssel, RSS-Feed mit Sprache, Kategorie, Schlagwort und Einstellungen, Übersichten je Sprache und Sprachausdruck. Invalidierung: `Database::noteWrite()` verwirft Feed und Übersichten bei Schreibzugriffen auf Beiträge und Taxonomien (nicht beim Aufrufzähler), Einstellungen leeren OptionStore und Gruppen-Cache, Rechte je Rolle jetzt ebenso (TMP-AP12-8). Stampede: keine Sperren; die teuerste Neuberechnung ist der Sprachkatalog (rund 50 ms einmal je Sprache nach dem Leeren), Feed und Übersichten liegen im einstelligen Millisekundenbereich. Gast und Angemeldet: Es gibt keinen serverseitigen Seiten-Cache. HTML ist nur ohne Anmeldezustand `public` (`Router::requestHasPersonalizedAuthState()`, auch `cms_device` und MFA-Zwischenzustand), sonst `private, no-store`; `Vary: Cookie`; Gäste erhalten kein Set-Cookie.
- **INFO-16 (10.12.2026, 12.6):** Exporte: `CsvExchange::stream()` schreibt zeilenweise, Formulareingänge kommen aus einem Generator in Blöcken zu 500, Newsletter-Abonnenten seitenweise zu 5.000; Bestellungen, Weiterleitungen, 404-Protokoll und SEO-Metadaten sind auf 5.000 Zeilen begrenzt und werden vorher ganz gelesen. Selbstauskunft (`UserDataExporter`): je Abschnitt höchstens 5.000 Zeilen im Speicher; gemessen mit 5.000 Kommentaren und 5.000 Nachrichten zu je 2 KB: 22 MB JSON, 51 MB Spitze, 0,1 s. Sicherungen: Datenbank-Dump ungepuffert Zeile für Zeile (`gzwrite`), Dateien über `ZipArchive`. Das CMS setzt kein `memory_limit`; die gemessenen Spitzen liegen unter 128 MB.
- **INFO-17 (10.12.2026, entschieden 13.12.2026: entfernt, TMP-AP12-17):** `BackupService::emailDatabaseBackup()` ist an keine Oberfläche und keinen Cron angebunden. Bei aktiver Mail-Warteschlange löscht die Methode die temporäre Sicherung direkt nach dem Einreihen; der spätere Versand scheitert mit „Anhang ist nicht lesbar“. Der Ersatzweg ohne Mailer liest die ganze Sicherung als Base64 in den Speicher. Vor einer Anbindung zu korrigieren.
- **INFO-18 (10.12.2026, 12.6):** ReDoS: Muster aus Formularfeldern (`FormFieldTypes::compilePattern()`) und dem Wortfilter der Community wirken auf Besuchereingaben. PCRE begrenzt katastrophale Muster über `pcre.backtrack_limit` (1.000.000): gemessen rund 1,5 ms mit JIT und 10 ms ohne je Aufruf, unabhängig von der Eingabelänge. Beide Stellen schlagen dann geschlossen fehl (`FormValidator` lehnt ab, `ContentGuard` wirft). Weiterleitungen vergleichen exakte Pfade; der Permalink-Ausdruck entsteht aus maskierten Platzhaltern.
- **INFO-19 (10.12.2026, 12.8):** Blockierend geladen werden `style.css` des Themes (95 KB, gzip 16,5 KB) und `editorjs-content.css` (44 KB, gzip 7,4 KB) auch auf der Startseite ohne Editor-Inhalt, `photoswipe.css` auch auf Seiten ohne Galerie; `purify.min.js` (30 KB, gzip 12 KB) auf jeder Seite, nicht blockierend. Keine Webfonts. Lighthouse meldet außerhalb der Leistung `aria-hidden-focus` und `target-size` (Barrierefreiheit, Übergabe an AP-14) sowie eine fehlende Beschreibung der Startseite und des Forums (SEO, Übergabe an AP-07); `/forum` ist in einer frischen Installation aus (404).

## Testlauf und Übergabe

Quelltextlesung und Skriptsuchen; Gesamtlauf aller Suiten grün.

Nachtrag: neue Schutzprüfung `TESTS/security/comment-spam.php` (SQLite, ohne MariaDB): Standardwert, fehlende und gefälschte Startzeit, Lockfelder, Linkzählung, Domain-Treffer, Spam-Gedächtnis mit beiden Fristen, Community-Ausnahme. Gegen den alten Stand 16 Fehlschläge. Angepasst: `TESTS/release-4.1.0/perf-frontend.php` (prüfte den alten Quelltext wörtlich) und `TESTS/community-spam/run.php` (Kontext mit `skip_link_limit`).

Nachtrag 10.12.2026: Testinstanz mit MariaDB 10.11 (eigener Port), PHP-Server und SMTP-Attrappe; parallele Läufe per Shell-Skript, Admin-Läufe über `MailQueueService::processDueJobs(…, 'admin-manual', true)`. Neue Schutzprüfung `TESTS/security/mail-queue-network.php` (SQLite, ohne MariaDB), gegen den alten Stand 5 Fehlschläge. Gesamtlauf aller Suiten grün.
Nachtrag 10.12.2026: `community-db` gegen MySQL 8.0.46 und MariaDB 10.11.14 (eigene Server, PHP 8.3): 1121 (MySQL) und 1120 (MariaDB) bestanden, 0 fehlgeschlagen (MySQL vorher 12 Fehlschläge). Gegenprobe ohne die Korrekturen: MySQL 13, MariaDB 7 Fehlschläge in `explain*` und `race-resolve-report`. Angepasst: `TESTS/community-db/sections-render.php`, `sections-sanctions.php` (INFO-10).
Nachtrag 10.12.2026 (Lasttest): `CMS_TEST_LOAD=1 php TESTS/community-load/run.php` gegen eigene Server MariaDB 10.11.14 und MySQL 8.0.46: je 360 bestanden, 0 fehlgeschlagen. Angepasst nur die Suite (Budgets der zweistufigen Listen, `FORCE INDEX (PRIMARY)` in den Regeln der LIKE-Fenster).
Nachtrag 10.12.2026 (12.1, 12.3, 12.4, 12.6, 12.8): neue Suite `TESTS/core-performance` (Teil ohne Datenbank immer; Budgets mit `CMS_TEST_DB_*`; Lighthouse mit `NODE_PATH`), Fixture `TESTS/lib/CoreSiteFixture.php`, Ergänzung in `TESTS/media-usage/run.php`. MariaDB 10.11.14 und MySQL 8.0.46 (eigene Server und Ports): je 176 bestanden, 0 fehlgeschlagen, gleiche Abfragezahlen auf beiden Servern; mit dem Stand e7799539 auf MariaDB 34 Fehlschläge. Lighthouse wiederholt eine Seite bis zu zweimal, wenn Lighthouse selbst einen Laufzeitfehler meldet (NO_NAVSTART unter paralleler Last gesehen); Messwerte werden nicht wiederholt. Gegenproben ohne Datenbank je Korrektur (TMP-AP12-7, -8, -11, -12, -13, -14): jeweils Fehlschlag. Wegen der neuen Suite meldet `release-4.1.0` erwartungsgemäß DOC-410-01.

Nachtrag 13.12.2026: `core-performance` gegen eigene Server MariaDB 10.11.14 und MySQL 8.0.46: MariaDB 187 bestanden, MySQL 185 bestanden, je 0 fehlgeschlagen (MySQL ohne die Formularprüfung, siehe TMP-AP12-15). Neue Prüfungen in bestehenden Suiten (`core-performance/run.php` und `contracts.php`, `webhooks`, `security/mail-queue-network.php`, `security/backup-restore-sql.php`), keine neue Suite. `php TESTS/run-all.php`: 69 Suiten; der Lauf fand drei Quelltext-Wächter (doppelter Suchtext einer Mutante und das Wort `OFFSET` in einem Kommentar von `PostRepository.php`), danach `community-mutants`, `community-repositories` und `community-settings` einzeln grün.

**Offen:** Formulareingänge auf MySQL 8.0 (Hash-Join mit Sortierung bei zwei Formularen; Prüfvorgehen: `core-performance` mit `CMS_TEST_PERF_SCALE=10` auf MySQL und `EXPLAIN` der Liste, gegebenenfalls Index `(status, created_at)` nutzen oder Join umstellen); Lasttest mit MariaDB außerhalb der Community.
