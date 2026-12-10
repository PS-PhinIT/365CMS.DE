# AP-12 – Geschwindigkeit, Skalierung, Missbrauchslast (Version 4.2.12)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank und ohne Browser. Maßstab: [Audit-Katalog, AP-12](../AUDIT-KATALOG-4.2.0.md#ap-12-geschwindigkeit-skalierung-missbrauchslast). Der Bericht betrifft nur AP-12; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund in den gelesenen Teilen (Drosselung, Größenkappung des 404-Monitors, Paginierung). Die meisten Punkte brauchen Datenbank, Lasttest oder Browser und bleiben offen.

**Nachtrag 07.12.2026:** Anlass war ein Betreiberbericht über mehrere Spam-Kommentare am Tag trotz AntiSpam und Firewall. Der Kommentarweg wurde mit MariaDB 10.11, PHP-Server und Browser durchgespielt (Bot-Anfragen mit `curl`, Gast und Mitglied mit Playwright). Vier Befunde, alle umgesetzt: AntiSpam war ab Werk aus (MEDIUM), die Mindestzeit für Kommentare ließ sich durch Weglassen oder Fälschen des Felds umgehen (MEDIUM), das Lockfeld war im Standard-Theme sichtbar (LOW), und die Moderation lernte nicht aus „Spam“-Markierungen (LOW).

**Nachtrag 10.12.2026:** Punkt 12.7 (Cron und Warteschlangen) wurde gegen eine Testinstanz mit MariaDB 10.11, PHP-Server (sechs Worker) und einer lokalen SMTP-Attrappe geprüft, die annimmt, verzögert, hängt oder mit 451, 550, 421 und 4.7.1 ablehnt. Geprüft wurden parallele `cron.php`-Läufe über CLI und Web, Admin „Jetzt verarbeiten“ gleichzeitig mit Cron, Batchgröße, Versandlimit, Backoff, Abbruch per `SIGKILL` mitten im Versand und die Wiederaufnahme. In keinem Lauf wurde eine Mail doppelt zugestellt. Zwei Befunde: Ein nicht erreichbarer Mail-Server ließ den Batch Job für Job in den SMTP-Timeout laufen (TMP-AP12-5, MEDIUM, umgesetzt), und die Community-Benachrichtigungen samt Neu-Render-Job sind nirgends angemeldet, es entstehen also keine Benachrichtigungen (TMP-AP12-6, MEDIUM; umgesetzt am selben Tag in AP-11 als TMP-AP11-2).

**Nachtrag 10.12.2026 (MySQL 8.0, Planer der Community):** INFO-4 ist erledigt. Mit einer lokalen MySQL 8.0.46 wie im CI-Job und MariaDB 10.11.14 nachgemessen: Die Forenliste, „Erster ungelesener Beitrag“ und die Kandidatensuche nutzen ihren Index jetzt per `FORCE INDEX`, die globalen Listen „aktiv“ und „unbeantwortet“ lesen in zwei Schritten (IDs über den Index, Zeilen über den Primärschlüssel), und das Erledigen von Meldungen sperrt über den Primärschlüssel. Die Befunde stehen in [AP-10](FOLGEAUDIT-AP-10-2026-11-23.md) (TMP-AP10-5 bis TMP-AP10-7), weil sie die Keyset-Cursor (10.6) und das Sperrverhalten (10.2) betreffen. Zwei Abweichungen waren reine Planunterschiede ohne Folgen und sind jetzt in den Prüfregeln berücksichtigt (INFO-10). Die Suite `community-db` läuft auf beiden Servern grün.

**Nachtrag 10.12.2026 (Lasttest Community auf MariaDB und MySQL):** Nach TMP-AP10-5 und TMP-AP10-6 lief `community-load` (42X-02: 10.000 Themen, 500.000 Beiträge, 1 Mio. Reaktionen) gegen MariaDB 10.11.14 und MySQL 8.0.46: je 360 Prüfungen bestanden. Damit ist der MySQL-Rest aus 42X-02 erledigt. Die Pläne der korrigierten Abfragen halten unter Last auf beiden Servern: Liste „aktiv“ 80 bzw. 72 Lesezugriffe, „unbeantwortet“ Folgeseite 82 bzw. 74, tiefe Forumseite 84 bzw. 76, kein `OFFSET`. Der Befund B2 (Admin-Übersicht zählt alle Beiträge, rund 494.000 Lesezugriffe, 60 bis 65 ms) besteht auf beiden Servern unverändert. Einzelheiten in [AP-11](FOLGEAUDIT-AP-11-2026-11-23.md), 11.13.

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 12.1 Abfragen je Seite | offen | Nicht neu geprüft; die Suite `community-performance` legt Abfragebudgets für die Community-Seiten fest. | N+1 und `SELECT *` für Start, Beitrag, Listen, Suche, Admin-Listen auf MariaDB. |
| 12.2 Indizes | ja (Teil, Nachtrag 10.12.2026) | Community: die `EXPLAIN`-Abschnitte der Suite `community-db` (Listen, Cursor bis Position 6000, Zähl-, Dubletten-, Sperr- und Suchabfragen bei 24.000 bis 60.000 Themen) laufen auf MariaDB 10.11 und MySQL 8.0 grün; Korrekturen TMP-AP10-5 bis TMP-AP10-7 in AP-10, Prüfregeln INFO-10. Lasttest `community-load` (500.000 Beiträge) auf beiden Servern grün (Nachtrag 10.12.2026, AP-11 11.13). Hinweis INFO-1. | `EXPLAIN` der häufigen Abfragen außerhalb der Community (Start, Beiträge, Admin-Listen). |
| 12.3 Pro Anfrage | offen | Nicht geprüft (`runSchemaOnce` wird an 12 Stellen verwendet). | Messung von Dateisystem-, Netzwerk- und Sitzungsarbeit je Anfrage. |
| 12.4 Cache | offen | Nicht geprüft; Antwort-Header für Gäste und Angemeldete siehe AP-05 (`Router.php:788–822`). | Schlüssel, Invalidierung, Stampede. |
| 12.5 Missbrauchslast | ja, mit Befund | Kommentar-Spam: TMP-AP12-1 bis TMP-AP12-4, Laufzeitmessung unten. Gedrosselt sind: Suche (`CMS/core/Routing/ThemeRouter.php:195–210`, mit `Retry-After`), Anmeldung und Registrierung (`Auth.php`, `PublicRouter.php:630`, 5 je 15 Minuten), Kommentare (Flood-Limit je Adresse und Konto, `CommentService.php:665–692`), Formulare (`FormSpamGuard`), Newsletter (`NewsletterFrontendController`), Web-Vitals (`ApiRouter`), API-Token-Erneuerung (30 je Stunde, `ApiRouter.php`), Community (`ContentGuard`, `CommunityAccess`). Der 404-Monitor ist auf 20 000 Zeilen begrenzt (`RedirectService.php:27, 207–211`), Aufräumen nach 90 Tagen (`:28, 232–240`). | Eingehende Zahlungs-Webhooks haben keine eigene Drosselung; sie verwerfen unsignierte Aufrufe vor jedem Datenbankzugriff (AP-08). |
| 12.6 Ressourcen | offen (Teil bestätigt) | Bildbomben: AP-06 (Pixelgrenze). | Exporte gestreamt, ReDoS, PDF, `memory_limit`. |
| 12.7 Cron, Queues | ja, mit Befund (Nachtrag 10.12.2026) | Mit MariaDB, PHP-Server und SMTP-Attrappe gemessen: Überlappung (bis zu zehn parallele Läufe aus CLI, Web und Admin), Batchgröße und `--limit`, Versandlimit, Backoff je Fehlerart, Laufzeit bei hängendem Mail-Server, `SIGKILL` mitten im Versand und Wiederaufnahme über `locked_at`. Keine doppelte Zustellung. Befunde TMP-AP12-5 (umgesetzt) und TMP-AP12-6 (umgesetzt in AP-11, TMP-AP11-2), Hinweise INFO-5 bis INFO-9, Messung unten. Webhooks und DSGVO-Fristen nur im Quelltext: Sie laufen ausschließlich unter der Cron-Sperre. | Webhook-Zustellung praktisch (die SSRF-Prüfung lehnt lokale Ziele ab; braucht eine Testausnahme oder einen externen Empfänger) |
| 12.8 Frontend | offen | Nicht geprüft (Lighthouse braucht Browser und laufende Seite). | Assetgröße, Bilder, Schriften, Mobil-Wert. |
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

## Hinweise ohne Änderung

- **INFO-1:** `RedirectService::writeNotFoundLog()` zählt bei jedem neuen Pfad mit `SELECT COUNT(*)` die Tabelle (bis 20 000 Zeilen), bevor sie einfügt. Bei Bot-Wellen mit vielen verschiedenen Pfaden ist das eine zusätzliche Abfrage je 404; ein gecachter Zähler oder ein Index-Zählwert wäre billiger.
- **INFO-2:** Die Firewall (`SecurityRuntimeService`) begrenzt Anfragen je IP (Profile 60 bis 300 je Minute) und sperrt per Regel IPs, Netze, Länder und User-Agents. Sie prüft keine Inhalte; einzelne Spam-Kommentare am Tag liegen weit unter dem Limit. In der Doku (`FIREWALL.md`, `ANTISPAM.md`) jetzt ausdrücklich genannt.
- **INFO-3:** Wird die Beitragsseite für Gäste öffentlich gecacht, misst die Mindestzeit ab der Ausgabe in den Cache, nicht ab dem Seitenaufruf; Bots, die die Seite holen und sofort senden, kommen dann durch. Ein Captcha für Kommentare bräuchte eine Sitzung (die Seite ist bewusst sitzungsfrei, 4.1.0) oder ein nachgeladenes Fragment; offen als Folgeschritt.
- **INFO-4 (07.12.2026, MySQL 8.0 in der CI; erledigt am 10.12.2026, siehe Nachtrag und AP-10 TMP-AP10-5 bis TMP-AP10-7):** Die `EXPLAIN`-Prüfungen der Community-Suite sind auf den Planer von MariaDB 10.11 abgestimmt. Auf MySQL 8.0 weichen sie ab: Die Forenliste mit Cursor nutzt `ref` über das Forum mit dem Keyset nur als Filter und liest damit bis zur Cursor-Position (307, 1556 und 3055 Lesezugriffe an Position 250, 1500 und 3000 statt höchstens 100); „Unbeantwortet“, Folgeseite, sortiert per Filesort; „Erster ungelesener Beitrag“ geht über den Primärschlüssel statt über `idx_community_posts_topic`. Drei weitere Abweichungen sind harmlos (leere Trefferliste ohne Plan, Index-Schnitt mit einer Zeile, kurze Wartezeit einer neuen Meldung). Folge: Auf MySQL 8 werden tiefe Seiten großer Foren mit der Position langsamer. Vorschlag für 42X-02: Keyset-Bedingung als ausgeschriebene `OR`-Kette statt Zeilenvergleich oder Indexhinweis, Messung auf beiden Datenbanken.
- **INFO-5 (10.12.2026):** Die Wartezeit nach vorübergehenden Fehlern ist fest (`queue_retry_delay_seconds`, Standard 300 s, `MailQueueService.php:83`; Drosselung 900 s), nicht exponentiell. Bei kurzen Ausfällen ist der dritte Versuch nach zehn Minuten verbraucht; ein längerer Ausfall des Mail-Servers lässt Jobs endgültig scheitern. Mit TMP-AP12-5 verbraucht ein Ausfall je Lauf nur noch einen Versuch eines einzigen Jobs. Exponentielle Wartezeit wäre ein Folgeschritt.
- **INFO-6 (10.12.2026):** Nach einem Prozessende mitten im Versand bleibt der Job `processing` und wird erst nach `queue_lock_timeout_seconds` (Standard 900, mindestens 60) erneut versendet. Hat der Mail-Server die Mail vor dem Abbruch angenommen, geht sie ein zweites Mal hinaus (Zustellung mindestens einmal). Das ist die übliche Semantik einer Warteschlange ohne Rückmeldung des Servers; ein Abbruch genau zwischen Annahme und Statusänderung ist selten.
- **INFO-7 (10.12.2026):** Das Versandlimit zählt Zugriffe, nicht Versendungen: Bei acht gleichzeitigen Admin-Läufen zeigte das Fenster 8, versendet wurden 6. Das Limit wird nie überschritten, unter Gleichzeitigkeit aber nicht ausgeschöpft.
- **INFO-8 (10.12.2026):** `hourly_last_run` und `daily_last_run` werden gesetzt, bevor die Aufgaben laufen (`CronRunnerService.php:524, 672`). Endet der Prozess mittendrin, laufen die restlichen Aufgaben erst im nächsten Zeitfenster. Das verhindert Schleifen bei einer abstürzenden Aufgabe; jede Aufgabe ist einzeln gekapselt (`runCronHookIsolated`).
- **INFO-9 (10.12.2026):** Webhooks werden nicht per atomarem `UPDATE` übernommen; sie werden nur aus `cms_cron_mail_queue` und `cms_cron_hourly` zugestellt, beide unter der Cron-Sperre, und sind damit serialisiert. Theoretisch bleibt der Fall „Test senden“ im Admin gleichzeitig mit einem Cron-Lauf auf dieselbe gerade ausgelöste Testzustellung. Praktisch nicht geprüft, weil die SSRF-Prüfung lokale Ziele ablehnt.
- **INFO-10 (Nachtrag 10.12.2026):** Zwei Planunterschiede von MySQL 8.0 sind gewollt und jetzt in den Prüfregeln erlaubt: `renderBatch()` ohne Treffer (`rendered_version < 0` auf einer UNSIGNED-Spalte) ergibt auf MySQL „Impossible WHERE“ ohne Index und ohne Lesezugriff, und „offene Meldungen eines Melders“ nutzt bei wenigen Zeilen einen Index-Schnitt (`index_merge`) mit dem erwarteten Index (Regel `mergeRows`, höchstens 5 Zeilen). Beide Prüfungen bleiben auf MariaDB unverändert streng.

## Testlauf und Übergabe

Quelltextlesung und Skriptsuchen; Gesamtlauf aller Suiten grün.

Nachtrag: neue Schutzprüfung `TESTS/security/comment-spam.php` (SQLite, ohne MariaDB): Standardwert, fehlende und gefälschte Startzeit, Lockfelder, Linkzählung, Domain-Treffer, Spam-Gedächtnis mit beiden Fristen, Community-Ausnahme. Gegen den alten Stand 16 Fehlschläge. Angepasst: `TESTS/release-4.1.0/perf-frontend.php` (prüfte den alten Quelltext wörtlich) und `TESTS/community-spam/run.php` (Kontext mit `skip_link_limit`).

Nachtrag 10.12.2026: Testinstanz mit MariaDB 10.11 (eigener Port), PHP-Server und SMTP-Attrappe; parallele Läufe per Shell-Skript, Admin-Läufe über `MailQueueService::processDueJobs(…, 'admin-manual', true)`. Neue Schutzprüfung `TESTS/security/mail-queue-network.php` (SQLite, ohne MariaDB), gegen den alten Stand 5 Fehlschläge. Gesamtlauf aller Suiten grün.
Nachtrag 10.12.2026: `community-db` gegen MySQL 8.0.46 und MariaDB 10.11.14 (eigene Server, PHP 8.3): 1121 (MySQL) und 1120 (MariaDB) bestanden, 0 fehlgeschlagen (MySQL vorher 12 Fehlschläge). Gegenprobe ohne die Korrekturen: MySQL 13, MariaDB 7 Fehlschläge in `explain*` und `race-resolve-report`. Angepasst: `TESTS/community-db/sections-render.php`, `sections-sanctions.php` (INFO-10).
Nachtrag 10.12.2026 (Lasttest): `CMS_TEST_LOAD=1 php TESTS/community-load/run.php` gegen eigene Server MariaDB 10.11.14 und MySQL 8.0.46: je 360 bestanden, 0 fehlgeschlagen. Angepasst nur die Suite (Budgets der zweistufigen Listen, `FORCE INDEX (PRIMARY)` in den Regeln der LIKE-Fenster).

**Offen:** 12.1, 12.3, 12.4, 12.6 und 12.8 vollständig; 12.2 außerhalb der Community; Lasttest mit MariaDB außerhalb der Community; optionales Captcha für Kommentare (INFO-3); Webhook-Zustellung praktisch (INFO-9); exponentielle Wartezeit (INFO-5).
