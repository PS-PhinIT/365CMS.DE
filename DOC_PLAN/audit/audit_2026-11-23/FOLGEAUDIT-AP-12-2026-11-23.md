# AP-12 – Geschwindigkeit, Skalierung, Missbrauchslast (Version 4.2.12)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank und ohne Browser. Maßstab: [Audit-Katalog, AP-12](../AUDIT-KATALOG-4.2.0.md#ap-12-geschwindigkeit-skalierung-missbrauchslast). Der Bericht betrifft nur AP-12; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund in den gelesenen Teilen (Drosselung, Größenkappung des 404-Monitors, Paginierung). Die meisten Punkte brauchen Datenbank, Lasttest oder Browser und bleiben offen.

**Nachtrag 07.12.2026:** Anlass war ein Betreiberbericht über mehrere Spam-Kommentare am Tag trotz AntiSpam und Firewall. Der Kommentarweg wurde mit MariaDB 10.11, PHP-Server und Browser durchgespielt (Bot-Anfragen mit `curl`, Gast und Mitglied mit Playwright). Vier Befunde, alle umgesetzt: AntiSpam war ab Werk aus (MEDIUM), die Mindestzeit für Kommentare ließ sich durch Weglassen oder Fälschen des Felds umgehen (MEDIUM), das Lockfeld war im Standard-Theme sichtbar (LOW), und die Moderation lernte nicht aus „Spam“-Markierungen (LOW).

**Nachtrag 10.12.2026 (MySQL 8.0, Planer der Community):** INFO-4 ist erledigt. Mit einer lokalen MySQL 8.0.46 wie im CI-Job und MariaDB 10.11.14 nachgemessen: Die Forenliste, „Erster ungelesener Beitrag“ und die Kandidatensuche nutzen ihren Index jetzt per `FORCE INDEX`, die globalen Listen „aktiv“ und „unbeantwortet“ lesen in zwei Schritten (IDs über den Index, Zeilen über den Primärschlüssel), und das Erledigen von Meldungen sperrt über den Primärschlüssel. Die Befunde stehen in [AP-10](FOLGEAUDIT-AP-10-2026-11-23.md) (TMP-AP10-5 bis TMP-AP10-7), weil sie die Keyset-Cursor (10.6) und das Sperrverhalten (10.2) betreffen. Zwei Abweichungen waren reine Planunterschiede ohne Folgen und sind jetzt in den Prüfregeln berücksichtigt (INFO-5). Die Suite `community-db` läuft auf beiden Servern grün.

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 12.1 Abfragen je Seite | offen | Nicht neu geprüft; die Suite `community-performance` legt Abfragebudgets für die Community-Seiten fest. | N+1 und `SELECT *` für Start, Beitrag, Listen, Suche, Admin-Listen auf MariaDB. |
| 12.2 Indizes | ja (Teil, Nachtrag 10.12.2026) | Community: die `EXPLAIN`-Abschnitte der Suite `community-db` (Listen, Cursor bis Position 6000, Zähl-, Dubletten-, Sperr- und Suchabfragen bei 24.000 bis 60.000 Themen) laufen auf MariaDB 10.11 und MySQL 8.0 grün; Korrekturen TMP-AP10-5 bis TMP-AP10-7 in AP-10, Prüfregeln INFO-5. Hinweis INFO-1. | `EXPLAIN` der häufigen Abfragen außerhalb der Community (Start, Beiträge, Admin-Listen). |
| 12.3 Pro Anfrage | offen | Nicht geprüft (`runSchemaOnce` wird an 12 Stellen verwendet). | Messung von Dateisystem-, Netzwerk- und Sitzungsarbeit je Anfrage. |
| 12.4 Cache | offen | Nicht geprüft; Antwort-Header für Gäste und Angemeldete siehe AP-05 (`Router.php:788–822`). | Schlüssel, Invalidierung, Stampede. |
| 12.5 Missbrauchslast | ja, mit Befund | Kommentar-Spam: TMP-AP12-1 bis TMP-AP12-4, Laufzeitmessung unten. Gedrosselt sind: Suche (`CMS/core/Routing/ThemeRouter.php:195–210`, mit `Retry-After`), Anmeldung und Registrierung (`Auth.php`, `PublicRouter.php:630`, 5 je 15 Minuten), Kommentare (Flood-Limit je Adresse und Konto, `CommentService.php:665–692`), Formulare (`FormSpamGuard`), Newsletter (`NewsletterFrontendController`), Web-Vitals (`ApiRouter`), API-Token-Erneuerung (30 je Stunde, `ApiRouter.php`), Community (`ContentGuard`, `CommunityAccess`). Der 404-Monitor ist auf 20 000 Zeilen begrenzt (`RedirectService.php:27, 207–211`), Aufräumen nach 90 Tagen (`:28, 232–240`). | Eingehende Zahlungs-Webhooks haben keine eigene Drosselung; sie verwerfen unsignierte Aufrufe vor jedem Datenbankzugriff (AP-08). |
| 12.6 Ressourcen | offen (Teil bestätigt) | Bildbomben: AP-06 (Pixelgrenze). | Exporte gestreamt, ReDoS, PDF, `memory_limit`. |
| 12.7 Cron, Queues | offen | Nicht geprüft. | Überlappung, Batchgröße, Backoff. |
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

## Hinweise ohne Änderung

- **INFO-1:** `RedirectService::writeNotFoundLog()` zählt bei jedem neuen Pfad mit `SELECT COUNT(*)` die Tabelle (bis 20 000 Zeilen), bevor sie einfügt. Bei Bot-Wellen mit vielen verschiedenen Pfaden ist das eine zusätzliche Abfrage je 404; ein gecachter Zähler oder ein Index-Zählwert wäre billiger.
- **INFO-2:** Die Firewall (`SecurityRuntimeService`) begrenzt Anfragen je IP (Profile 60 bis 300 je Minute) und sperrt per Regel IPs, Netze, Länder und User-Agents. Sie prüft keine Inhalte; einzelne Spam-Kommentare am Tag liegen weit unter dem Limit. In der Doku (`FIREWALL.md`, `ANTISPAM.md`) jetzt ausdrücklich genannt.
- **INFO-3:** Wird die Beitragsseite für Gäste öffentlich gecacht, misst die Mindestzeit ab der Ausgabe in den Cache, nicht ab dem Seitenaufruf; Bots, die die Seite holen und sofort senden, kommen dann durch. Ein Captcha für Kommentare bräuchte eine Sitzung (die Seite ist bewusst sitzungsfrei, 4.1.0) oder ein nachgeladenes Fragment; offen als Folgeschritt.
- **INFO-4 (07.12.2026, MySQL 8.0 in der CI; erledigt am 10.12.2026, siehe Nachtrag und AP-10 TMP-AP10-5 bis TMP-AP10-7):** Die `EXPLAIN`-Prüfungen der Community-Suite sind auf den Planer von MariaDB 10.11 abgestimmt. Auf MySQL 8.0 weichen sie ab: Die Forenliste mit Cursor nutzt `ref` über das Forum mit dem Keyset nur als Filter und liest damit bis zur Cursor-Position (307, 1556 und 3055 Lesezugriffe an Position 250, 1500 und 3000 statt höchstens 100); „Unbeantwortet“, Folgeseite, sortiert per Filesort; „Erster ungelesener Beitrag“ geht über den Primärschlüssel statt über `idx_community_posts_topic`. Drei weitere Abweichungen sind harmlos (leere Trefferliste ohne Plan, Index-Schnitt mit einer Zeile, kurze Wartezeit einer neuen Meldung). Folge: Auf MySQL 8 werden tiefe Seiten großer Foren mit der Position langsamer. Vorschlag für 42X-02: Keyset-Bedingung als ausgeschriebene `OR`-Kette statt Zeilenvergleich oder Indexhinweis, Messung auf beiden Datenbanken.
- **INFO-5 (Nachtrag 10.12.2026):** Zwei Planunterschiede von MySQL 8.0 sind gewollt und jetzt in den Prüfregeln erlaubt: `renderBatch()` ohne Treffer (`rendered_version < 0` auf einer UNSIGNED-Spalte) ergibt auf MySQL „Impossible WHERE“ ohne Index und ohne Lesezugriff, und „offene Meldungen eines Melders“ nutzt bei wenigen Zeilen einen Index-Schnitt (`index_merge`) mit dem erwarteten Index (Regel `mergeRows`, höchstens 5 Zeilen). Beide Prüfungen bleiben auf MariaDB unverändert streng.

## Testlauf und Übergabe

Quelltextlesung und Skriptsuchen; Gesamtlauf aller Suiten grün.

Nachtrag: neue Schutzprüfung `TESTS/security/comment-spam.php` (SQLite, ohne MariaDB): Standardwert, fehlende und gefälschte Startzeit, Lockfelder, Linkzählung, Domain-Treffer, Spam-Gedächtnis mit beiden Fristen, Community-Ausnahme. Gegen den alten Stand 16 Fehlschläge. Angepasst: `TESTS/release-4.1.0/perf-frontend.php` (prüfte den alten Quelltext wörtlich) und `TESTS/community-spam/run.php` (Kontext mit `skip_link_limit`).

Nachtrag 10.12.2026: `community-db` gegen MySQL 8.0.46 und MariaDB 10.11.14 (eigene Server, PHP 8.3): 1121 (MySQL) und 1120 (MariaDB) bestanden, 0 fehlgeschlagen (MySQL vorher 12 Fehlschläge). Gegenprobe ohne die Korrekturen: MySQL 13, MariaDB 7 Fehlschläge in `explain*` und `race-resolve-report`. Angepasst: `TESTS/community-db/sections-render.php`, `sections-sanctions.php` (INFO-5).

**Offen:** 12.1, 12.3, 12.4, 12.6 bis 12.8 vollständig; 12.2 außerhalb der Community; Lasttest mit MariaDB; optionales Captcha für Kommentare (INFO-3).
