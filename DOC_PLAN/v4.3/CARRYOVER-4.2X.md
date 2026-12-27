# 365CMS 4.3: Übernahme offener 4.2.x-Punkte

> **Stand:** 2026-12-14 (W5.1: Abgleich vor 4.3.0; 4.2.21 freigegeben) | **Quellen:** Audit 4.2.0, archiviert (mit 7070b4eaf entfernt): `git show 7070b4eaf^:DOC_PLAN/audit/AUDIT-KATALOG-4.2.0.md` (Berichte: `git show 7070b4eaf^:DOC_PLAN/audit/audit_2026-11-23/FOLGEAUDIT-AP-<nn>-2026-11-23.md`), [v4.2.X-Katalog](../v4.2/CATALOG.md) | **Regel:** [D43-10](DECISIONS.md#d43-10--abnahme-der-offenen-42x-punkte)

Offene Punkte bleiben in der 4.2.x-Linie und werden nicht als 4.3-Funktion umbenannt. Diese Liste legt fest, welche
davon **vor 4.3.0 geschlossen** sein müssen (Gate), welche 4.3 selbst **mit erledigt** (die neue Funktion deckt den
Prüfpunkt ab) und welche **unabhängig** weiterlaufen.

Spalte „Braucht“: was zur Prüfung nötig ist und im Repository allein nicht vorhanden ist.

## Gate vor 4.3.0

**Stand 13.12.2026:** Alle Gate-Punkte sind geprüft; 4.2.21 ist als Abschluss der 4.2.x-Linie freigegeben. Was noch
fehlt, braucht ein echtes Fremdsystem oder einen Schlüssel des Betreibers und ist in der Spalte „Rest“ benannt.

**Abgleich 14.12.2026 (W5.1):** Alle Gate-Punkte bleiben geschlossen. Reste, die 4.3 selbst abdeckt, sind in der Spalte
„Rest“ als erledigt markiert (mit Paket). Was danach offen bleibt, braucht ein Fremdsystem, einen Menschen oder einen
Schlüssel des Betreibers; keiner dieser Reste ist eine Sicherheitslücke ohne Gegenmaßnahme, keiner blockiert 4.3.0.

**Abgleich 27.12.2026 (nach 4.3.4):** Reste, die 4.3.4 (Pakete AP-434-01 bis 07) geschlossen hat, sind als
„erledigt mit 4.3.4“ mit der Suite markiert, die sie absichert. Was die Nachprüfung von 4.3.4 als unvollständig gefunden
hat, ist mit 4.3.5 geschlossen und steht als „erledigt mit 4.3.5“ im jeweiligen Rest und gesammelt im Abschnitt
[Mit 4.3.5 geschlossen](#mit-435-geschlossen). Offen bleiben nur Punkte, die einen Menschen, einen Zugang oder einen Schlüssel
des Betreibers brauchen oder eine Entscheidung zur Oberfläche (Spalte „Braucht“).

| Punkt | Stand | Rest | Verweis 4.3 |
|---|---|---|---|
| AP-07.4 | **geschlossen 07.12.2026:** Secrets nie in Logs, Fehlern, Exporten, Sicherungen (statisch und mit Testinstallation, `Redactor`) | Rotation mit echter Schlüsseländerung: **erledigt mit 4.3.4 (AP-434-03):** Wechsel K1 → K2 mit `CMS_ENCRYPTION_KEYS_PREVIOUS`, Start-Migration für Einstellungen, TOTP und Webhook-Geheimnisse (NEW-07-1), erneute Migration nach Wiederherstellung einer älteren Sicherung (NEW-07-2), Audit-Prüfung „Gespeicherte Geheimnisse und Schlüsselring“; Suite `backup-restore` (Block „AP-07 Schlüsselwechsel“, MariaDB und MySQL 8.0) und `webhooks` („Schlüsselwechsel“). Grenze: Werte, die Plugins selbst mit `CryptoService` verschlüsseln, werden weder gezählt noch umgeschlüsselt ([SECURITY.md](../../DOC/core/SECURITY.md)) | V43-05 |
| AP-09.3 | **geschlossen 10.12.2026:** Update mit präparierten Paketen praktisch geprüft; Update-Sperre, CRC32 und Größe je Eintrag, Rückfall bei Fehlern, `db_migration_failures` (TMP-AP09-1 bis 4) | INFO-3 erledigt mit 4.3 (Hinweis „Letzte Sicherung“ beim Core-Update W1.3, `schema:update --backup` und `backup:create` W2.2); INFO-4 (Wiederherstellung nach Abbruch mitten im Tausch) **erledigt mit 4.3.4 (AP-434-05):** Tauschjournal `cache/.update-swap.json`, Sperre ohne Ablauf in allen Einstiegsdateien, `CMS/update-recover.php` (`--rollback`/`--forward`, ohne Core), Vorprüfungszeile `update_swap`; Reste abgebrochener Plugin-/Theme-Updates (NEW-UM-02) werden nicht mehr gelistet und beim nächsten Lauf zurückgeschoben. Geprüft mit SIGKILL mitten im Tausch (strace, Suite `update-swap`). Grenzen: SIGKILL in der Phase `swapped` (Aufräumen) nicht getestet, strace-Fälle im Docker-Image mit PHP 8.5 übersprungen ([UPDATES.md](../../DOC/admin/system-settings/UPDATES.md#abbruch-und-wiederherstellung)); **erledigt mit 4.3.5:** Zeile „Reste abgebrochener Updates“ im Sicherheits-Audit und `data.update_leftovers` in `cli.php status` (Suite `ops`) | V43-03, V43-04 |
| AP-10.2, 10.3, 10.6 | **geschlossen 10.12.2026:** Transaktionen, Sperrfolge, Zähler und Zeitzonen auf MariaDB 10.11 und MySQL 8.0 mit Parallel-Läufen; Befunde TMP-AP10-3 bis 10 behoben | erledigt: Storno und Gutschrift unter Parallelität (4.2.10, AP-10.1, Suite `invoices` auf MariaDB, 13.12.2026); Zähler-Neuberechnung (INFO-3) mit 4.3 W4.6 `community:recount` | V43-02, V43-03 |
| AP-12.7 | **geschlossen 10.12.2026:** Cron und Warteschlangen; Netzfehler bricht den Mail-Stapel ab (TMP-AP12-5), Ereignisse der Community angebunden (TMP-AP12-6); Wartezeit verdoppelt sich (13.12.2026, TMP-AP12-18) | – | V43-03 |
| AP-17.2 | **geschlossen 10.12.2026:** Tracking erst nach Zustimmung, im Browser geprüft (TMP-AP17-5 bis 10) | – | – |
| AP-18.4 | **geschlossen 10.12.2026:** Sicherung und Wiederherstellung praktisch auf MariaDB und MySQL 8.0 (`backup-restore`, TMP-AP18-7); S3-kompatibles Ziel (MinIO) am 13.12.2026 geprüft (TMP-AP06-3) | – | V43-01, V43-04 |
| AP-18.5 | **geschlossen 08.12.2026:** Status, Diagnose und Fehlerberichte ohne Datenabfluss | einmal mit echten Logzeilen auf einer Testinstallation: **erledigt mit 4.3.4 (Prüfung 27.12.2026, ohne Befund):** Lauf auf MariaDB 10.11 mit echten Logzeilen (Passwort-Reset über dem Limit, Fehlanmeldungen über IPv4, IPv6, IPv4-mapped und Link-Local, Altroute media-proxy, Web-Cron, PDO-Ausnahme, `error_log`); Diagnosebericht und Sicherheitsalarm ohne Klartextadresse. Regression: Suite `security` (`monitoring-reports.php`) | V43-05 |
| AP-20.1 | **geschlossen 07.12.2026:** TLS, Header-Bereinigung, Warteschlange (TMP-AP20-1), Absender nur aus Konfiguration | – | V43-02 |
| AP-20.5 | **geschlossen 10.12.2026:** Zeitlimit und Fehlerfall externer Dienste mit Attrappen; LDAP-Zeitlimit, S3-Zeitlimit nach Nutzlast, Log-Maske (TMP-AP20-3 bis 5) | gemeinsame Maske für Fremdtexte (INFO-3): **erledigt mit 4.3.4 (AP-434-02)**, Suite `security` (`foreign-text.php`), `payments`, `sso-entra`; viele hängende Webhooks: **erledigt mit 4.3.4 (AP-434-02)**, ausgehend Suite `webhooks` („AP-20.5: hängende Empfänger …“), eingehend (Mollie, Plätze und 503) Suite `payments`; **erledigt mit 4.3.5:** Entra-Rückruf mit `?error[]=…` ohne PHP-Warnung (Suite `sso-entra`) | V43-04 |
| 42X-03 | **geschlossen 07.12.2026:** MariaDB-Prüflauf in der CI | – | – |
| 42X-06 | **umgesetzt 08.12.2026 (4.2.9):** Signaturprüfung der Update-Pakete; **Entscheidung 13.12.2026:** 4.2.21 wird unsigniert ausgeliefert wie 4.2.0, der Anker folgt | Ed25519-Schlüssel des Betreibers erzeugen und als Anker hinterlegen; 4.3.0 wird ebenfalls unsigniert ausgeliefert ([D43-12](DECISIONS.md#d43-12--paketsignatur)) | V43-03 |
| AP-16.2 | **geschlossen 08.12.2026:** Bibliotheken mit Upstream abgeglichen (AP16-4) | – | – |

## Durch 4.3 mit erledigt

| Punkt | Inhalt | Wird abgedeckt durch |
|---|---|---|
| AP-12.7 (Teil) | Admin „Jetzt verarbeiten“ ohne Warteschlangen-Sperre | Sperre `mail-queue` ([WORKER-PREFLIGHT.md](WORKER-PREFLIGHT.md#sperrnamen)), erledigt mit W1.2 |
| AP-09.3 (Teil) | keine Sicherung vor Update (INFO-3), Tausch nicht atomar (INFO-4) | INFO-3: Hinweis „Letzte Sicherung“ beim Core-Update (W1.3) und `schema:update --backup` (W2.2), beide erledigt 14.12.2026; INFO-4 erledigt mit 4.3.4, siehe Gate-Tabelle |
| AP-18.4 (Teil) | Sicherung ohne Fehler-Hook | Hook `cms_backup_failed` (W1.5) und Alarm `backup.failed:<typ>` (W3.3), erledigt 14.12.2026 |
| AP-15.2 (Teil), 42X-15 (Teil) | Cron-Fehlerisolierung: in 4.2.15 umgesetzt (07.12.2026); 4.3 ergänzt nur den Alarm | Hook `cms_cron_callback_failed` (W1.5) und Alarm `cron.callback_failed:<hook>` (W3.3), erledigt 14.12.2026 |
| AP-20 (PERF-410-49) | WXR-Import läuft hinter nginx nach 60 s in 504 | W4.1 (erledigt 14.12.2026): Import in Schritten von 20 s, `cms-importer` 3.2.0 |
| AP-20 INFO-4 | LDAP-Anmeldung ohne Anbindung an die Login-Seite | W4.5 (erledigt 14.12.2026): `/cms-login?method=ldap`, Knopf per Einstellung, gemeinsame Anmeldesperre |
| AP-08 INFO-1 bis INFO-6 (ohne Restrisiken mit echtem Anbieter) | `livemode`, Webhook-Ziel beim Anlegen, Zahlung nach Storno, Erstattung, PDF-Umbruch, Monatsletzter | W4.2 bis W4.4 (D43-14), erledigt 14.12.2026 |
| AP-10 INFO-3 | kein Werkzeug zum Neuberechnen der Community-Zähler | W4.6 `community:recount` (erledigt 14.12.2026) |

## Unabhängig (blockiert 4.3.0 nicht)

| Punkt | Stand 13.12.2026 | Rest | Braucht |
|---|---|---|---|
| AP-01 | erledigt: alle zehn Prüfpunkte zur Laufzeit (Browser mit virtuellem Authenticator, OIDC-Attrappe, OpenLDAP); acht Befunde behoben (TMP-AP01-1 bis 8) | – | – |
| AP-02.4 | entschieden 13.12.2026: Site-Kontext ist Darstellung, keine Datenisolation; dokumentiert ([MULTISITES.md](../../DOC/admin/system-settings/MULTISITES.md), [KLARSTELLUNGEN.md](../KLARSTELLUNGEN.md)) und mit `TESTS/security/site-context.php` festgehalten | – | – |
| AP-05 | erledigt 13.12.2026: Vorschau-Rahmen und Header unter Apache 2.4 mit PHP-FPM im Browser, TMP-AP05-3 bis 7 behoben; CORP für öffentliche Bilder entschieden (INFO-3) | – | – |
| AP-06.5–06.7 | 06.6 erledigt (TMP-AP06-2); 06.7 erledigt mit S3-kompatiblem Ziel, Aufbewahrung nach Sicherungszeit (TMP-AP06-3, 13.12.2026) | 06.5 präparierte Archive: **erledigt mit 4.3.4 (AP-434-01):** gegen `ContentExchangeService::stageArchive()`, den Code hinter dem Upload unter *Inhalte → Import/Export* (Zip-Slip, absolute Pfade, Symlinks, gefälschte Größen, zu viele Einträge, Dubletten), Suite `security` (`archive-import.php`); ein eigener Browserlauf ist nicht mehr nötig. TMP-AP06-4 (0-Byte-WebP ab 16384 px): **erledigt mit 4.3.4**, Suiten `media-images`, `media-avif`; TMP-AP06-5 (`Content-Length` leerer Datei): **erledigt mit 4.3.4**, Suite `security` (`media-delivery.php`). **Erledigt mit 4.3.5:** Kollision Datei/Ordner in beiden Reihenfolgen (`data/a/b` vor `data/a`) endet mit „Unzulässiger Eintrag“ ohne PHP-Warnung; Update, Sicherung und Doku-Sync prüfen Dubletten und Kollisionen ebenfalls (Suiten `security`, `backup-restore`) | – |
| AP-07 | erledigt | Rotation mit echter Schlüsseländerung: **erledigt mit 4.3.4**, siehe AP-07.4 in der Gate-Tabelle (Suite `backup-restore`, MariaDB und MySQL 8.0) | – |
| AP-08.3–08.8 | erledigt 10.12.2026 mit Anbieter-Attrappe: Zustandswechsel atomar (TMP-AP08-1), keine Rechnung aus Testkäufen (TMP-AP08-2), Webhooks, Test-/Live-Modus; **Entscheidung 13.12.2026:** die Attrappe genügt als Abnahme | Entscheidungen INFO-1 bis INFO-6 erledigt mit 4.3 W4.2 bis W4.4; Löschfrist alter offener Zustellungen (08.7): **erledigt mit 4.3.4 (AP-434-02):** offene Zustellungen werden nach 30 Tagen aufgegeben und gelöscht, beim Wiedereinschalten eines Empfängers werden die liegen gebliebenen Zustellungen aufgegeben; auf MariaDB mit der echten Löschregel geprüft, Regression Suite `webhooks` (Block „Löschfrist“) | – |
| AP-09 | erledigt | parallele erste Requests nach dem Tausch (Migration): erledigt mit 4.3.3 F7-2, mit parallelen HTTP-Anfragen geprüft 27.12.2026 ([Nachweis](../v4.2/nachweise/AP09-parallel-2026-12-27.md)), Regression in der Suite `schema-upgrade` | – |
| AP-10 | erledigt bis auf INFO-3 | Werkzeug zum Neuberechnen der Community-Zähler erledigt mit 4.3 W4.6; Schritt 4.1.8 → 4.2.0 erledigt mit 4.3.5: Paket aus der Git-Historie (fester Commit, Prüfsumme im Test; im flachen Checkout per Einzelabruf des Commits), MariaDB und MySQL grün ([Nachweis](../v4.2/nachweise/AP-12-LAST-2026-12-27.md)) | – |
| AP-11 | erledigt bis auf Browser-Reste: Ereignisse angebunden, Abmeldelink (RFC 8058), Rechte (TMP-AP11-2 bis 7); INFO-5 `touchSeen()` gedrosselt (13.12.2026) | **erledigt mit 4.3.4 (Browserlauf 27.12.2026, ohne Befund):** 11.6 Löschmodi im Einzelnen (Suite `community-privacy`, Blöcke „Löschung“ und „Wirkung: erase_mode“), 11.10 verwaiste Uploads (Suite `community-uploads`, `purgeOrphans()`), Export und Papierkorb (Suiten `community-privacy` „Auskunft“, `community-trash`); 11.11 Massenaktionen im Browser erledigt, der Befund, dass Sammellöschungen nicht im Moderationsprotokoll standen, ist mit 4.3.4 behoben (Suite `community-moderation`) | – |
| AP-12.1–12.6, 12.8, 42X-02 | erledigt: 42X-02 und 11.13 auf MariaDB und MySQL 8.0; Suite `core-performance`; Befunde TMP-AP12-7 bis 18 behoben, darunter Indizes über `REQUIRED_INDEXES` (INFO-11), weniger feste Abfragen (INFO-12), PDF-Grenze, `emailDatabaseBackup()` entfernt (INFO-17) | erledigt mit 4.3.5: Formulareingänge auf MySQL 8.0 (ohne LEFT JOIN, CSV-Export ohne OFFSET); Lasttest außerhalb der Community (`CMS_TEST_LOAD=1` in `core-performance`, MariaDB und MySQL), dabei Kategoriearchiv beschleunigt (NEW-01) ([Nachweis](../v4.2/nachweise/AP-12-LAST-2026-12-27.md)); **erledigt mit 4.3.5:** Kategoriefilter in `ApiRouter` und `FeedService` über die Indizes wie das Kategoriearchiv (Suite `core-performance`, MariaDB und MySQL 8.0); offen: Lauf hinter nginx/PHP-FPM, Kategoriefilter im Redaktionskalender (`EditorialCalendarService`), Zählung im Kategoriearchiv auf MySQL 8.0 ab rund 25.000 Beiträgen (`ThemeRouter`, beginnt mit `idx_expires`; auf MariaDB grün), Seitenaufteilung des Medienordners (INFO-13, braucht eine Entscheidung zur Oberfläche), Suchen unter Last (nicht gemessen) | UI-Entscheidung (INFO-13) |
| AP-13.3 (Rest) | erledigt 13.12.2026: INFO-2 bis INFO-4 entschieden und umgesetzt (Kontakt-Einstellungen, Customizer, `cms-importer` 3.1.1), tote Theme-Dateien entfernt | – | – |
| AP-14.3 | erledigt im Browser (Fehlermeldungen, Pflichtfelder, Zoom 200 %, Fokus; TMP-AP14-5 bis 7) | Bildschirmleser (mit 42X-04) | NVDA/VoiceOver |
| AP-14 | erledigt 13.12.2026: 514 Ansichten (öffentlich, Mitgliederbereich, Admin; hell/dunkel, 1280 und 320 px) ohne serious/critical, Fokusrahmen überall ≥ 3:1; TMP-AP14-8 bis 14 behoben; mit 4.3.4 (27.12.2026): Textabstände (WCAG 1.4.12) in 210 Ansichten gemessen und behoben, Kartenkürzung aus dem Theme im Mitgliederbereich (NEW-AP14-01), 14.5 Sprachformate im Theme, Rechtstexte-Ansicht neu gemessen (Reiter nach WAI-ARIA, 320 px); Suite `functions` (`a11y-pages.php`) | **erledigt mit 4.3.5:** die zwei Reste aus der Messung der Textabstände (WCAG 1.4.12) im Menüeditor (1280 px) und in `/admin/ai-translation` (320 px), mit Playwright gemessen; 14.5: feste Texte der Archiv-, Autor-, Kategorie-, Schlagwort- und Blogseiten folgen der Seitensprache, unveränderte Customizer-Vorgaben werden übersetzt, selbst eingegebene Texte von Customizer, Widgets, Menüs und Plugins bleiben wie eingegeben (Suite `functions`). Offen: Bildschirmleser (42X-04, braucht einen Menschen); weitere Admin-Dialoge mit Testdaten | NVDA/VoiceOver, Browser |
| AP-15.2–15.4 | erledigt 08.12.2026; Semgrep blockierend seit 13.12.2026; CodeQL lokal reproduziert (19 Treffer, eingeordnet in `v4.2/nachweise/AP-15-CODEQL-2026-12-27.md`), `stripTags()`/`htmlToBlocks()` gehärtet mit 4.3.4 | Abgleich der offenen Alarme in der GitHub-Ansicht durch Betreiber, Fehlalarme dort schließen | Lesezugriff Code-Scanning |
| AP-16.3 | erledigt 13.12.2026: Trusted Types im Browser auf öffentlichen Seiten, Mitgliederbereich und allen Admin-Seiten ohne Verstoß; TMP-AP16-6 und 7 behoben; INFO-6 (Enter in der Bildunterschrift eines Embeds) umgangen mit 4.3.4 | – | – |
| AP-17.5, 17.6 | erledigt: Rechtstext-Hinweis, Pflichtseiten auch im Wartungsmodus erreichbar; Kommentare gelöschter Konten werden anonymisiert (INFO-1); Einbettungen als Zwei-Klick-Platzhalter (INFO-4), Funktionsnutzung nur mit Einwilligung (INFO-6), Profilschalter mit Abgleich der Einstellungen (INFO-7); Rechtstexte mit Editor.js und Haken „Rechtstexte geprüft“ (alle 13.12.2026) | – | – |
| AP-19.2–19.4 | erledigt 07.12.2026 | ein Lauf mit Anbieter-Antwort, die Anweisungen einschleust: **erledigt mit 4.3.4 (AP-434-03):** Ollama-Attrappe über echtes HTTP, kein Werkzeugaufruf, nichts gespeichert; der SEO-Assistent übernimmt keine Robots-Vorschläge mehr, übersetzter Titel und Kurzfassung sind reiner Text; Suiten `ai-injection`, `ai-seo-metadata` | – |
| AP-20 (PERF-410-49) | nachgestellt 13.12.2026: WXR-Import mit 5600 Einträgen läuft hinter nginx nach 60 s in 504; erledigt mit 4.3.0 W4.1 (14.12.2026): Schritte von 20 s, hinter nginx 2 Anfragen ohne 504, zweiter Lauf überspringt alle | – | – |
| AP-20.2–20.5 | 20.4 erledigt ohne Befund (INFO-7) | 20.2 CSV mit Latin-1 und BOM, Dubletten, Wiederholbarkeit: **erledigt mit 4.3.4 (AP-434-04)**, Suite `csv-imports` (MariaDB); 20.3 Feeds/Sitemap: **erledigt mit 4.3.4 (AP-434-04)**, Suite `feeds-import` (RSS 1.0, fehlerhafte Feeds, internationale Adressen, OPML, Bild-Sitemap, keine Dubletten); gemeinsame Maske für Fremdtexte (INFO-3) und viele hängende Webhooks: **erledigt mit 4.3.4**, siehe AP-20.5 in der Gate-Tabelle; LDAP-Anmeldung auf der Login-Seite (INFO-4): erledigt mit W4.5 | – |
| 42X-01 | erledigt im Core (4.2.11) | Theme-Patch `nachweise/42X-01-cms-phinit.patch` spielt der Betreiber selbst im Theme-Repository ein (Entscheidung 13.12.2026) | externes Theme |
| 42X-04 | automatisch vorbereitet, drei Befunde behoben | Stichprobe mit NVDA und VoiceOver durch einen Menschen | NVDA/VoiceOver |
| 42X-05 | erledigt (4.2.11) | – | – |
| 42X-07 | geklärt (07.12.2026): Umfragen nur vorbereitet, Funktion folgt mit Community P2 | – | – |
| 42X-08 bis 42X-15 | erledigt 08.12.2026, Befunde behoben; 42X-13 mit Anbieter-Attrappe abgenommen (Entscheidung 13.12.2026) | 42X-09: Isolation von `user_role_changed`: **erledigt mit 4.3.4 (AP-434-03):** jeder Verbraucher läuft einzeln abgesichert, auch beim Rollen-Mapping der Entra-Anmeldung (`UserService::ROLE_SOURCE_SSO`), dazu `cms_sso_user_provisioned` und `cms_sso_login` (NEW-RH-01); Suiten `user-role-hook`, `sso-entra` | – |

Alle Reste dieser Tabelle sind in der 4.2.x-Linie dokumentiert und werden als Patch auf 4.2.21 oder mit 4.3 nachgezogen;
keiner von ihnen ist eine bekannte Sicherheitslücke ohne Gegenmaßnahme.

## Mit 4.3.5 geschlossen

Die Nachprüfung von 4.3.4 (27.12.2026) hat diese Lücken gefunden; 4.3.5 (ausgeliefert 27.12.2026) schließt sie, jeweils mit Test.

| Punkt | Lücke | Bezug |
|---|---|---|
| AP-14.5 | Feste Texte im Theme `cms-default` noch deutsch auf `/en/…`: „Startseite“ im Brotkrumenpfad (Archiv, Autor, Kategorie, Schlagwort), „Lesen →“, „– Seite N“. Selbst eingegebene Texte von Customizer, Widgets, Menüs und Plugins bleiben wie eingegeben | AP-14 |
| AP-06.5 | Kollision Datei/Ordner im Content-Import in umgekehrter Reihenfolge (`data/a/b` vor `data/a`): PHP-Warnung und Meldung „kein gültiges Archiv“ statt „Unzulässiger Eintrag“ | AP-06.5–06.7 |
| AP-09.3 INFO-4 | Sicherheits-Audit meldet liegen gebliebene `365cms_upd_*` nicht; bisher nur die Vorprüfung (`update_leftovers`, `check` und Update-Seite) | AP-09.3 |
| NEW-AP20-MASK-2 (Rest) | Entra-Rückruf mit `?error[]=…` erzeugt „Array to string conversion“ | AP-20.5 |
| AUDIT-4.3 | `AdminNoticeService`: ein gemeinsamer Cache-Schlüssel für alle Konten, auch für Hinweise mit Rechteprüfung ([AUDIT-4.3.md](AUDIT-4.3.md), Restpunkte nach 4.3.3) | – |
| NEW-01 (Folge) | Abfragemuster `OR EXISTS` über `post_category_rel` auch in `ApiRouter` und `FeedService` (Lauf hinter nginx/PHP-FPM bleibt offen) | AP-12 |
| AP-14 (WCAG 1.4.12) | Menüeditor bei 1280 px („Bearbeiten“ überdeckt den Namen), `/admin/ai-translation` bei 320 px 4 px zu breit | AP-14 |

Zusätzlich lehnen Update, Sicherung und Doku-Sync doppelte Einträge und Datei/Ordner-Kollisionen vor dem Entpacken ab.

Bewusst offen über 4.3.5 hinaus (Spalte „Braucht“): Bildschirmleser-Stichprobe (42X-04, AP-14.3), Abgleich der
CodeQL-Alarme in der GitHub-Ansicht (AP-15, Lesezugriff Code-Scanning), Ed25519-Schlüssel des Betreibers (42X-06),
Theme-Patch im externen Theme (42X-01), Seitenaufteilung des Medienordners (INFO-13), Suchen unter Last und Lauf hinter nginx/PHP-FPM (AP-12).

## Fortschreibung

- Ein Gate-Punkt gilt als geschlossen, wenn der zugehörige Prüfbericht ihn mit Nachweis als erledigt führt oder der
  Betreiber ein Restrisiko schriftlich annimmt (Eintrag in [DECISIONS.md](DECISIONS.md)).
- Neue Befunde aus 4.3-Arbeit an 4.2-Code werden als 4.2.n-Eintrag im Changelog geführt, wenn sie 4.2.0 betreffen.
