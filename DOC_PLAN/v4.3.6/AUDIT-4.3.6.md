# 365CMS Audit 4.3.6 (Sicherheit, Fehler, Best Practice, Funktion, Leistung, Verweise)

> **Stand:** 2026-12-27 | **Prüfstand:** 4.3.5 / Schema v28 / `main` = `c67fe11c2`
> **Vorgänger:** [Audit 4.3.x](../v4.3/AUDIT-4.3.md) (Prüfstand 4.3.0, umgesetzt mit 4.3.1 … 4.3.3)
> **Umsetzung:** Alle 179 bestätigten Befunde, jede Schwere einschließlich der Hinweise, werden in 4.3.6 umgesetzt. 23 Arbeitspakete AP-436-01 … AP-436-23 (Abschnitt 5) für parallele Umsetzung; Stand: alle Befunde und Pakete umgesetzt mit 4.3.6 (ausgeliefert 28.12.2026, unsigniert).
> **Vollständigkeit:** Alle 18 Prüfrunden sind ausgewertet: zwölf Bereiche und sechs Nachprüfungen („GAP“). Der Katalog ersetzt den Teilstand desselben Tages, der nur acht Bereiche enthielt.

## English (summary)

Audit of the whole 365CMS 4.3.x line at 4.3.5, including the showcase theme `cms-default`. It covers security, bugs,
best practice, known vulnerabilities of bundled libraries, bypass and injection paths, speed, functions and
references. Twelve areas ran first: AUTH, ACCESS, XSS, INJECT, FILES, UPD, DEPS, CORE, PERF, THEME, REFS and ADMIN-JS.
A review of their coverage found gaps, so six follow-up rounds ran:
- AI, hub sites and importer;
- concurrency and abuse;
- privacy and secrets;
- stored XSS in the admin and CSV injection;
- references;
- measured performance.

Each round used a throw-away install with MariaDB 10.11, plus MySQL 8.0 where relevant, and PHP 8.5. Probes ran outside the
repository. A second, adversarial pass re-checked every reported finding against the code at `c67fe11c2`.
Items fixed or accepted in 4.3.0 … 4.3.5 are not reported again.

Result: 208 reported findings, of which 9 are refuted. Merging 20 duplicates leaves **179 distinct confirmed
findings**: no critical, **4 high**, 26 medium, 75 low and 74 notes. The four high findings:
- an MFA-enforcement bypass: an account whose only factor is a passkey signs in with password, LDAP or Entra without a second factor;
- a broken public checkout: `orders.php` starts neither the bootstrap nor a session, so no order can be placed;
- the sitemap index goes empty above 25,000 URLs and is rebuilt on every request;
- the tag overview loads every post–tag row into PHP and returns HTTP 500 from about 55,000 posts.

Medium findings include:
- broken blog pagination, private pages and redirect loops;
- `/en` content in `cms-default`;
- backup and restore across a shared database;
- core updates deleting unknown root files;
- the site-table export;
- importer cleanup deleting hub sites;
- raw session IDs stored in analytics tables;
- slow deep pages, search and author archives;
- accessibility defects in the theme.

The operator decided that every confirmed finding ships in 4.3.6. The findings are grouped into 23 work packages
designed for parallel implementation in separate worktrees with minimal file overlap. One base package carries all
schema changes. Proposed: schema v29, see open question F8-1.

Status: all 179 findings and all 23 packages are implemented and shipped with 4.3.6 (2026-12-28, schema v29).

## Deutsch

### 1. Auftrag und Vorgehen

Geprüft wurde die gesamte Linie 4.3.x am Stand 4.3.5 einschließlich des Vorzeige-Themes `cms-default`. Prüfziele:
- **Sicherheit** und **Fehler**;
- **Best Practice**;
- **bekannte Sicherheitslücken** der Bibliotheken;
- **Umgehung und Einschleusen**;
- **Leistung**, **Funktion** und **Verweise**.

Jede Prüfrunde lief unabhängig. Proben liefen als Skripte außerhalb des Repositorys, meist gegen eine Wegwerf-Installation: Installer, MariaDB 10.11, PHP 8.5 im Projekt-Image, eingebauter PHP-Server. Testdatenbanken wurden gelöscht und Server beendet; das Repository blieb unverändert.

Ein zweiter, gegnerischer Durchgang hat jeden Befund am Code von `c67fe11c2` nachvollzogen. Er hat ihn abgeglichen gegen:
- [AUDIT-4.3.md](../v4.3/AUDIT-4.3.md);
- Changelog 4.3.0 … 4.3.5;
- [CARRYOVER-4.2X.md](../v4.3/CARRYOVER-4.2X.md);
- [DECISIONS.md](../v4.3/DECISIONS.md).

Dabei hat er die Schwere bestätigt oder angepasst. Maßgeblich ist die Schwere nach dieser Gegenprüfung.

**Erste Runde (zwölf Bereiche):**

| Bereich | Umfang | Wie geprüft |
|---|---|---|
| AUTH | `Auth.php` (Login, Sitzung, Geräte-Cookie, Registrierung, Logout), `AuthManager` (Passkey, LDAP, MFA), TOTP, Backup-Codes, `MfaEnforcementService`, WebAuthn, Entra-SSO (Flow, Claims, JWKS, IdentityLinker), LDAP, Passwort vergessen/Reset, E-Mail-Bestätigung, Sicherheitsaktionen im Mitgliederbereich, JWT-Ausgabe, Ratenlimits, `TrustedProxyService`, Login/Logout in `cms-default` | Code; Laufzeitprobe mit MFA-Richtlinie, Passkey-Zeile und Cookie-Manipulation |
| ACCESS | Zentrale CSRF-Prüfung, `AdminRouter`, delegierte Seiten, alle Admin-JSON-Endpunkte, `ApiRouter`/`Api`, Mitgliederbereich und `MemberController`, Nachrichten, Uploads, Vorschau-Links, Blog-/Seitenrouten, Site-Tables, Zahlungen, Bestellungen, Downloads, Community, Newsletter, Customizer und Abfragen in `cms-default` | Code; Laufzeitprobe als anonym, Mitglied und Admin |
| XSS | `EditorJsHtmlSanitizer`, `PurifierService`-Profile, `LinkRelPolicy`, Kennzeichnung „Anzeige“, JSON-LD, Meta/OG, RSS, Sitemaps, Mail-Header, Dompdf-Optionen, SVG-Sperre, CSP/Nonce/Trusted Types, Vorlagen von `cms-default` | Rund 35 Bypass-Vektoren unter libxml 2.9.14 und 2.15.2; Ende-zu-Ende über das Profilfeld `bio` und die Autorenseite |
| INJECT | Host/Proxy, Weiterleitungen, Reset-Link, SSRF (`Http\Client`, Feeds, Editor.js-Abruf, Importer), XML/Deserialisierung, Befehlsausführung (Doku-Sync), Pfade/Includes, SQL (Bezeichner, Whitelists, LIKE), Sicherung, Wartung, `config/app.php`-Writer, Mail-Header | Code; Proben zu DNS-Pinning, `safeLocalPath`, LIKE-Mustern auf MariaDB und MySQL 8.0 |
| FILES | Upload-Prüfung, `UploadHandler`, Mitglieder-Uploads und Kontingent, Editor.js-Uploads, Formular-Uploads, Logo-Upload des Themes, Importer, Bildgrenzen, `MediaDeliveryService`, `.htaccess`/nginx, Update-, Sicherungs- und Doku-Archive, Verschlüsselung, Offsite | Code; Proben zu `extractTo` mit Symlinks, Backup/Restore mit symlinktem `uploads/`, `uploads/.htaccess`, Editor.js-Upload mit EXIF |
| UPD | `update.php`, `UpdateService` (Prüfung, Signatur, ZIP, Staging, Tausch, Aufräumen), `update-recover.php`, Installer nach der Installation, `SettingsModule`-Writer, `cron.php`, `cli.php`, Redactor/Logger, Preflight, `/health`, `/api/v1/status`, Webhook-Signatur, Release-Werkzeuge | Code; Tausch per Reflection gegen ein Ziel mit Fremddateien, Installer-Writer, Redactor-Muster, Laufzeitprobe mit MFA-Richtlinie, `build-release --check=4.3.5` |
| DEPS | 44 PHP-Pakete unter `CMS/assets/` (inkl. CommonMark-Bündel), 32 npm-Pakete (DOMPurify, SunEditor, PhotoSwipe, Tabler, Editor.js samt 26 Plugins, Schriften), Erreichbarkeit im Code | Advisory-Abgleich über Packagist (enthält GHSA) und npm-Bulk-API mit eigenem Semver-Vergleich; Integrität gegen Registry-Pakete (diff, sha512); Proben zu HTMLPurifier-Cache, Dompdf-chroot, Billion Laughs |
| CORE | Router, ThemeRouter, Permalinks, `PageManager`, `Database`, `CacheManager`, `Hooks`, Suche, SEO-Kopf, Weiterleitungen, Übersetzungskataloge, Inhaltsverzeichnis, Newsletter, Landing, Status, Benutzer, Redaktionskalender, Einstellungen, `cms-default` (Startseite, Blog, Funktionen) | Laufzeitprobe mit Testdaten (gleiche Zeitstempel, geplant, privat, Umlaute, EN-Slugs, Kollisionen), HTTP-Proben anonym/Admin, PHP-8.5-Lint, Suiten `slugs`, `content-workflow`, `content-visibility`, `schema-upgrade`, `invoices`, `payments`, `theme-contract`, `newsletter-member`, `comments`, `member-area`, `sponsored-content`, `link-rel`, `content-types` |
| PERF | Laufzeit und Abfragen von Frontend, Mitgliederbereich und Admin; Cache-Header (ETag, Last-Modified, Cache-Control, Pragma) für Seiten, Beiträge, Feeds, Sitemap, 404 und Medien; Sitemap-Erzeugung; Archive; KB-Autolinker; Kommentare; Admin-Listen; Code von Router, ThemeRouter, CacheManager, FeedService, SitemapService, PostsModule, DashboardService, CommentService, RedirectService | Suite `core-performance` bei Faktor 5 (25.000 Beiträge, 10.000 Benutzer, 100.000 Kommentare) auf MariaDB 10.11 (284/0) und MySQL 8.0 (280/4, nur die bekannte Kategorie-Zählung); Abfrage-Mitschnitt über eigenen Router; EXPLAIN auf beiden Datenbanken; Sitemap mit 22.500 und 25.500 Beiträgen; Header-Proben |
| THEME | `cms-default` vollständig: alle Vorlagen, Partials, `functions.php` (2535 Zeilen), Customizer, `theme.json`, `update.json`, `theme.js`, `style.css` (Kontrast, Fokus, reduced motion, Druck, Dunkelmodus, Umbruch); Core-Seiten, die das Theme aufrufen (ThemeRouter, PublicRouter, ThemeManager, ThemeCustomizer, CSP) | Wegwerf-Installation mit gezielten Testdaten (EN-Felder, sehr lange Titel, „Anzeige“, Sonderzeichen im Auszug, ohne Auszug, ohne Kategorie); Suite `theme-contract`; Statusprüfung von rund 40 Adressen; Playwright mit axe-core 4.14.1 über 36 Adressen in 320, 768 und 1280 px; Tastatur-, reduced-motion-, Überlauf- und Label-Proben |
| REFS | Doku und Code: Hooks, 35 CLI-Befehle, Capabilities, Schema v28 (119 Tabellen), 14 API-Routen, Einstellungen aus 4.3.5, rund 55 Bezeichner aus Changelog 4.3.0–4.3.5, Versionsköpfe in 162 DOC-Dateien, Links und Anker, Dateilisten, Sprachdateien, toter Code, Kopfzeilen der Admin-Doku, Prüfungen des Sicherheits-Audits | Eigene Scanner; Neuinstallation zum Schema-Abgleich; `build-release --check=4.3.5`; Suiten `release-package` und `theme-contract` |
| AJS (ADMIN-JS) | Alle Senken in `CMS/assets/js` (innerHTML, insertAdjacentHTML, DOMParser, eval, href/src, `window.open`, postMessage, RegExp, setInterval, fetch, CSRF-Fluss, Prototype Pollution); `editor-link-properties.js`, `sponsored.js`, CSP-/Trusted-Types-Laufzeit, Admin-Shell, Editor.js-Blöcke Zeitleiste und Vorfälle, `admin-content-editor.js`, `admin.js`, `admin-content-exchange.js` | Code; Playwright/Chromium auf rund 150 Admin-Seiten (Konsole, HTTP, Seitenfehler) und bei 360 px; axe-core (WCAG 2.x A/AA) auf 11 Kernseiten und dem Link-Panel; Link-Panel mit 11 URL-Eingaben, Fokusfalle, Escape |

**Nachprüfungen (GAP).** Eine Durchsicht der Abdeckung nach der ersten Runde ergab sechs Lücken:
- Geschwindigkeit war nicht gemessen worden.
- Verweise waren nur nebenbei geprüft worden.
- Es gab keine Nebenläufigkeits- und Missbrauchsproben.
- Gespeichertes XSS im Admin und CSV-Injektion waren nicht geprüft.
- Datenschutz und Geheimnisse waren nicht geprüft.
- KI, Hub-Sites und Importer waren nicht geprüft.

Dafür liefen sechs weitere Runden. Die Befunde aus GAP-REFS gehen in REFS auf, die aus GAP-PERF in PERF.

| Runde | Umfang | Wie geprüft |
|---|---|---|
| AIHUB (GAP-AI-HUB-IMPORTER) | `Services/AI/*` (Factory, Execution, Quota, Settings, Pipelines, Provider OpenAI-kompatibel, Azure, Ollama), Admin-KI-Seiten und -Module, Rollen; Admin-Site-Kontext, Hub-Sites, Hub-Domains, `SiteTableRepository`, `HubSiteExchangeProvider`; Plugin `cms-importer` vollständig | Wegwerf-Installation (PHP 8.4 im Container); Fake-Ollama mit bösartigen Antworten (Übersetzung, SEO, Verstärkung); 20 parallele Quota-Reservierungen; Hub-Exchange mit Strategie „überschreiben“; Host-Header-Proben mit Abfragezählung; WXR-Import mit XSS-Nutzlasten in allen Feldern und Crawl in Chromium; MIME-Erkennung von WXR-Varianten; Parser-Speicher bei 46-MB-WXR; DDL-Zählung je Request |
| RACE (GAP-RACE-ABUSE) | Login, Passkey-Login, Passwort vergessen, Registrierung, Kommentar, Formular mit Eingangsbestätigung, Newsletter-Anmeldung und -Bestätigung, Suche, Zahlungs-Webhook, E-Mail-Änderung, Checkout `orders.php`; Captcha | Wegwerf-Installation mit 16 PHP-Workern auf 4 CPUs, Mail-Fänger; Node-Lasttreiber mit 16–60 parallelen Anfragen (je eigene Sitzung und CSRF-Token); Auszählung über Versuchs-, Mail-, Benutzer-, Kommentar-, Formular- und Audit-Tabellen; Captcha weggelassen, als Array, leer, per Skript gelöst, Token parallel wiederverwendet; Mailverstärkung über E-Mail-Änderung |
| PRIV (GAP-PRIVACY-SECRETS) | Etwa 60 Tabellen mit personenbezogenen Spalten; Selbst- und Admin-Exporte; Löschung über Löschanträge und Benutzerverwaltung; Aufbewahrung; Einwilligung, Tracking, Web-Vitals; `CryptoService`, gespeicherte Geheimnisse, Token-Provider; E-Mail-Änderung und -Bestätigung | Drei Mitglieder in rund 45 Tabellen und Dateien geseedet; Exporte auf Geheimnisse und Fremddaten geprüft; Löschung zweimal mit Marker-Vergleich; Zeitstempel um 400 Tage zurückgesetzt und täglichen Cron erzwungen; Einwilligung mit Playwright (Cookies, localStorage, Requests, Iframes) bei GA4, Matomo und Web-Vitals; Sitzungsübernahme mit gespeicherter ID; Entschlüsselung mit dem öffentlichen Platzhalter-Schlüssel nachgestellt |
| CSV (GAP-ADMIN-STORED-XSS-CSV) | Gespeichertes XSS im Admin aus Gast- und Mitgliederdaten; CSV- und Formel-Injektion in allen Exporten und Importen | Payloads über echte HTTP-Wege (404 mit Referer/User-Agent und fremdem Host, Suche, Web-Vitals, Fehlanmeldung, Kontaktformular mit Anhang, Kommentar, Newsletter, Registrierung, Profil, Nachricht, Bestellung) und direkt in rund zehn Tabellen; Admin-Crawl über 184 Seiten mit Dialog-, CSP-, Trusted-Types- und DOM-Prüfung; Exporte in LibreOffice geöffnet |
| REFS (GAP-REFS) | Links und Anker in 190 Markdown-Dateien, Pfad- und Datei:Zeile-Angaben, 711 Angaben `Klasse::methode()`; Übersetzungsschlüssel gegen Code (827 literal, 115 Präfix-Aufrufe); 131 Admin-Links gegen `AdminRouter`; Mitgliedermenü gegen `MemberRouter`; 125 ausgelöste und 68 registrierte Hooks; `class_exists`/`use`; Versionen von Theme und Core | Eigene Scanner über den Token-Strom; Suite `admin-menu` (1011 grün); Crawl einer Wegwerf-Installation ab `/` und `/en/` bis Tiefe 3, anonym und als Admin |
| PERF (GAP-PERF) | Abfragen und Zeiten je Seitentyp, Speicher, Arbeit je Request (Bootstrap, FeatureHooks, Übersetzungskataloge, OPcache-Warmup, Migrationsprüfung, CSP), Frontend-Gewicht | Suite `core-performance` (277/0); eigene Installation mit 500 sowie 50.000 und 60.000 Beiträgen und `memory_limit` 128M; Profiling-Router (SHOW PROFILES, gebundene Werte, Speicherspitze); EXPLAIN mit Gegenproben (Deferred Join, EXISTS, zusammengesetzter Index); Playwright/Chromium hinter nginx-gzip, 1280 px und 360 px mit 4G und vierfacher CPU-Drosselung |

**Stichprobe der Katalogprüfung.** Beim Zusammenstellen dieses Katalogs wurden neun Befunde der Schwere „hoch“ und „mittel“ noch einmal direkt am Code von `c67fe11c2` gelesen. Alle bestehen:

| Befund | Codestelle |
|---|---|
| AUTH-01 | `Auth.php:759`: `isMfaEnabled()` prüft nur TOTP |
| RACE-01 | `orders.php` lädt nur `config.php`, `CacheManager` und `autoload.php` |
| CORE-01 | `ThemeRouter.php:740` liest nur `p`; `blog.php` erzeugt `page=` |
| PERF-01 | `LinksBuilder::$maxUrls = 25000` |
| PRIV-01 | `TrackingService.php:104` speichert `session_id()` |
| AIHUB-02 | `HubSiteExchangeProvider.php:129` setzt `hub_domains = []` |
| AIHUB-01 | `trait-admin-cleanup.php:419` löscht ohne WHERE aus `site_tables` |
| PERF-03 | `LIMIT 200` in `PostsModule.php:661` und `PagesModule.php:340` |
| THEME-01 | `meridian_excerpt()` mit `strip_tags` und `htmlspecialchars`, danach ein zweites Escaping |

**Format eines Befunds:**
- ID `<BEREICH>-NN`;
- Schwere `kritisch | hoch | mittel | niedrig | Hinweis`;
- Art `Sicherheit | Umgehung/Einschleusen | Fehler | Funktion | Leistung | Best Practice | Verweis/Doku | Bekannte Lücke`;
- Fundstelle `Datei:Zeile`;
- Ablauf, Beleg mit Nachstellung, Gegenprüfung, Fix, Test.

IDs der ersten acht Bereiche sind gegenüber dem Teilstand unverändert. Quellangaben der Form `Bereich#n` verweisen auf den n-ten Eintrag (ab 0) der Ergebnisliste einer Prüfrunde. Sie stehen nur bei zusammengeführten und widerlegten Meldungen. Pfade der Form `[Prüfordner]/…` bezeichnen Probeskripte außerhalb des Repositorys; sie gehören nicht zur Auslieferung.

**Hinweise zur Methode:**
- Die GitHub-Advisory-Abfrage per `gh api /advisories` war in der Prüfsitzung gesperrt (HTTP 403). Der Advisory-Abgleich lief deshalb über die Packagist- und npm-Schnittstellen (F8-2).
- FILES-07 ist nur am Code belegt, weil im Container kein Dateisystem ohne Unterscheidung von Groß- und Kleinschreibung zur Verfügung stand. Ebenso die Objektinjektion in DEPS-01, weil keine Gadget-Kette geprüft wurde. Für die Umsetzung genügt das; die Einstufung bleibt.
- PERF-07 ist nur am Code belegt; die Messung mit 200.000 Kommentaren in GAP-PERF zeigt die Abfrage heute als unkritisch. Offen bleiben das Rendern aller Kommentare und der fehlende zusammengesetzte Index.

**Nicht eigens geprüft (Restrisiko):** Diese Teile hatte keine Runde als Schwerpunkt:
- Wissensdatenbank `PublicController`;
- Alarm-Kanäle (laut AUDIT-4.3 ohne Befund);
- `SubscriptionManager` mit Inhaltsfreigabe nach Ablauf oder Herabstufung eines Plans;
- `PluginMigration/*`;
- `AssetOptimizerService`;
- Vorfälle und Zeitleiste serverseitig.

Sie sind Kandidaten für das nächste Audit.

### 2. Ergebnis

Ausgewertet wurden 208 gemeldete Befunde aus 18 Prüfrunden:
- 9 sind widerlegt (Abschnitt 7).
- 199 sind bestätigt. Davon fallen 20 als Duplikat mit einem anderen Befund zusammen.
- Es bleiben **179 eigenständige bestätigte Befunde**.

Bei zusammengeführten Befunden gilt die höchste bestätigte Schwere der Gruppe. Einzige Ausnahme ist CORE-01 (siehe unten).

#### 2.1 Nach Bereich und Schwere

| Bereich | kritisch | hoch | mittel | niedrig | Hinweis | Summe |
|---|---:|---:|---:|---:|---:|---:|
| AUTH | 0 | 1 | 0 | 2 | 2 | 5 |
| ACCESS | 0 | 0 | 1 | 4 | 2 | 7 |
| XSS | 0 | 0 | 0 | 1 | 0 | 1 |
| INJECT | 0 | 0 | 1 | 1 | 3 | 5 |
| FILES | 0 | 0 | 1 | 4 | 6 | 11 |
| UPD | 0 | 0 | 1 | 2 | 6 | 9 |
| DEPS | 0 | 0 | 0 | 1 | 3 | 4 |
| CORE | 0 | 0 | 4 | 8 | 4 | 16 |
| PERF | 0 | 2 | 7 | 7 | 10 | 26 |
| THEME | 0 | 0 | 8 | 12 | 9 | 29 |
| REFS | 0 | 0 | 0 | 12 | 14 | 26 |
| AJS | 0 | 0 | 0 | 6 | 6 | 12 |
| AIHUB | 0 | 0 | 2 | 6 | 7 | 15 |
| RACE | 0 | 1 | 0 | 3 | 2 | 6 |
| PRIV | 0 | 0 | 1 | 5 | 0 | 6 |
| CSV | 0 | 0 | 0 | 1 | 0 | 1 |
| **Summe** | **0** | **4** | **26** | **75** | **74** | **179** |

#### 2.2 Nach Art

| Art | kritisch | hoch | mittel | niedrig | Hinweis | Summe |
|---|---:|---:|---:|---:|---:|---:|
| Best Practice | 0 | 0 | 2 | 7 | 33 | 42 |
| Fehler | 0 | 2 | 14 | 15 | 8 | 39 |
| Leistung | 0 | 1 | 6 | 10 | 9 | 26 |
| Verweis/Doku | 0 | 0 | 0 | 11 | 13 | 24 |
| Funktion | 0 | 0 | 2 | 18 | 4 | 24 |
| Umgehung/Einschleusen | 0 | 1 | 0 | 9 | 4 | 14 |
| Sicherheit | 0 | 0 | 1 | 5 | 3 | 9 |
| Bekannte Lücke | 0 | 0 | 1 | 0 | 0 | 1 |

Die Art „Bekannte Lücke“ steht hier nur bei PERF-05: Das ist der bekannte offene Punkt zur Kategorie-Archiv-Zählung unter MySQL 8.0 aus dem Changelog 4.3.5, keine Sicherheitslücke. **Bekannte Sicherheitslücken in Bibliotheken: keine.** Keine Packagist- oder npm-Advisory trifft eine gebündelte Version (Abschnitt 6).

#### 2.3 Zusammengeführte Duplikate

| Befund | zusammengeführt mit | Schwere | Bemerkung |
|---|---|---|---|
| CORE-01 | PERF#1, THEME#0, GAP-PERF#15 | mittel | Gleiche Ursache `?page` gegen `?p`. GAP-PERF#15 zeigt, dass Suite `core-performance` „Blog Seite 50“ in Wahrheit Seite 1 misst. Ihre Gegenprüfung stufte „hoch“ ein, die drei übrigen „mittel“. Es bleibt „mittel“, weil der Fehler die Erreichbarkeit älterer Beiträge über `/blog` betrifft, nicht Sicherheit oder Daten; der Test wird mit demselben Fix korrigiert. |
| CORE-04 | THEME#3 | mittel | `cms-default` unter `/en` |
| FILES-08 | UPD-06 (UPDATE-OPS#5) | Hinweis | Arbeitsordner `365cms_upd_*` ohne Websperre; ID UPD-06 bleibt als Verweis |
| PERF-01 | GAP-PERF#1 | hoch | Sitemap über 25.000 URLs |
| PERF-03 | GAP-PERF#5 | mittel | Admin-Listen auf 200 Einträge begrenzt (Kommentare, Beiträge, Seiten) |
| PERF-06 | GAP-PERF#10 | niedrig | Kein ETag/Last-Modified auf Beiträgen, Startseite, `/blog`, Archiven |
| PERF-08 | GAP-PERF#14 | niedrig | Doppelte, request-konstante Abfragen in Dashboard und Mitgliederbereich |
| PERF-10 | GAP-PERF#9 | niedrig (aus GAP-PERF#9) | Footer-Fallback mit `SELECT *` auf Seiten |
| PERF-11 | GAP-PERF#12 | Hinweis | `Pragma: no-cache` neben `Cache-Control: public` |
| PERF-15 | ADMIN-JS#10 | Hinweis | Admin-CSS/JS unminifiziert, Icon-CSS-Gewicht |
| THEME-15 | GAP-PERF#6 | mittel (aus GAP-PERF#6) | Hero-Bild ohne `srcset`; mobil wird das 821-KB-Original geladen |
| THEME-26 | REFS#10, GAP-REFS#9 | Hinweis | Theme-Version 1.1.1 und `min_cms_version` 4.0.0 nicht angehoben |
| REFS-09 | REFS#9, GAP-REFS#3 | niedrig | Lösch- und Mail-Löschregeln in der englischen Oberfläche deutsch |
| REFS-15 | GAP-REFS#12 | Hinweis | Ungenutzte Sprachschlüssel |
| REFS-16 | GAP-REFS#7 | Hinweis | Tote Links in DOC_PLAN und `MARKETPLACE.md` |
| RACE-01 | GAP-ADMIN-STORED-XSS-CSV#0 | hoch | Checkout `orders.php` ohne Bootstrap und Sitzung |

**Verwandt, aber getrennt geführt.** Die folgenden Befunde haben verschiedene Ursachen und eigene IDs; sie liegen jeweils im selben Paket:
- AUTH-04 (IPv6 ohne /64-Bündel) und RACE-02 (Ratenlimit „prüfen, dann zählen“) treffen dieselbe Methode `Security::checkDbRateLimit`.
- CORE-16 (Newsletter-Ratenbegrenzung nicht atomar) und RACE-03 (Sendesperre je Empfänger) betreffen beide den Newsletter.
- CORE-07 (Sortierung, `/blog?p=999` liefert 200) und PERF-20 (OFFSET ohne Deferred Join) betreffen beide die Blogliste.
- PERF-02, PERF-18 und PERF-19 haben die gemeinsame Wurzel in der Legacy-Spalte `posts.tags`.
- REFS-13 (Sicherheits-Audit prüft ein nie geladenes Kontakt-Plugin) und REFS-24 (Core-Sonderwege für fremde Plugins) liegen in verschiedenen Paketen, berühren aber beide das Kontakt-Plugin.
- ACCESS-07 (Bestellbestätigung als Mail-Relais) und RACE-01 betreffen beide `orders.php`.

#### 2.4 Angepasste Einstufungen

Die Gegenprüfung hat gegenüber der Meldung abgestuft:
- **UPD-02** mittel → niedrig: Ein Passwortdieb kann die MFA unter `/mfa-setup` ohnehin selbst einrichten, und ein Admin hat im Backend gleichwertige Rechte. Es bleiben der uneinheitliche Einstieg und eine zerstörerische Aktion ohne erneute Passwortabfrage.
- **PRIV-02** mittel → niedrig: Die Kontodaten selbst werden gelöscht. Es bleiben Formulareinsendungen, Newsletter- und Feed-Daten, weil `dsgvo_delete_data` nur bei Löschanträgen ausgelöst wird.
- **THEME-01** und **THEME-02** hoch → mittel: Darstellungs- und Strukturfehler ohne Sicherheitswirkung.
- **THEME-06** mittel → niedrig: betrifft nur Beiträge ohne Kategorie.
- **AUTH-03** niedrig → Hinweis: Einen UNIQUE-Konflikt verhindert schon `excludeCredentials`; übrig bleiben echte Schreibfehler der Datenbank.
- **UPD-04** niedrig → Hinweis: Die Doku verlangt `cron.php` ausdrücklich als Webserver-Benutzer, und `cron.php` ist bewusst kompatibler Einstieg.
- **PERF-09** niedrig → Hinweis: Auf MariaDB bricht der Plan wegen LIMIT 200 früh ab; teuer nur bei kleinen oder leeren Kategorien.
- **THEME-12** niedrig → Hinweis: Der Legacy-Banner erscheint nur bei ausgeschaltetem Rechtsmodul.
- **THEME-17** niedrig → Hinweis: Der Customizer verlangt Admin, `manage_settings` und CSRF.
- **THEME-18** niedrig → Hinweis: `meridian_nav_menu()` ruft das Theme selbst nicht auf; betroffen sind nur Child-Themes.
- **THEME-24** niedrig → Hinweis: Ein Druck-Stylesheet ist eher ein Funktionswunsch.
- **AJS-01** niedrig → Hinweis: Die Senke ist echt, aber die Produktiv-CSP blockiert die Ausführung. Erreichbar ist sie nur über eingefügte Block-Zwischenablage.
- **RACE-05** niedrig → Hinweis: Die kostenlose Rechenaufgabe ist dokumentierte Entscheidung E7 (barrierefreie Alternative).

Aufgestuft wurde:
- **REFS-13** Hinweis → niedrig: Bei abgeschaltetem Antispam meldet das Sicherheits-Audit einen falschen Status.
- **CSV-01** Hinweis → niedrig: Der Rückimport verliert Status, Sprache und Thema.

Durch Zusammenführung aufgestuft wurden THEME-15 (niedrig → mittel) und PERF-10 (Hinweis → niedrig). Die Gegenprüfungen der Duplikate haben dort höher eingestuft.

#### 2.5 Befunde der Schwere „hoch“

- **AUTH-01:** Ein Konto unter MFA-Zwang, dessen einziger Faktor ein Passkey ist, meldet sich mit Passwort, LDAP oder Entra-SSO ohne zweiten Faktor an. Ein gestohlenes Passwort reicht für vollen Admin-Zugang.
- **RACE-01:** `orders.php` startet weder Bootstrap noch Sitzung. Die CSRF-Prüfung scheitert immer, und die Kassenseite bricht im Standard-Theme mit einem Fatal Error ab. Niemand kann bestellen.
- **PERF-01:** Ab 25.000 URLs je Teil-Sitemap ist der Sitemap-Index leer. Jeder Aufruf von `/sitemap.xml` erzeugt die Sitemap neu (rund 2,8 s).
- **PERF-19:** Die Schlagwort-Übersicht lädt alle Beitrag-Schlagwort-Zeilen in PHP. Ab etwa 55.000 Beiträgen liefern Startseite, Blog, Kategorie und Tag HTTP 500 (Speicher).

### 3. Befunde der Schwere „hoch“ und „mittel“ (gegengeprüft)

Keine Befunde der Schwere „kritisch“. Reihenfolge: „hoch“, dann „mittel“, innerhalb der Schwere nach Bereich. Fundstellen beziehen sich auf `c67fe11c2`.

#### AUTH-01 · MFA-Zwang umgangen: Konto mit nur Passkey meldet sich per Passwort, LDAP oder Entra ohne zweiten Faktor an

- **Schwere:** hoch · **Art:** Umgehung/Einschleusen · **Paket:** AP-436-01 · **Aufwand:** M (Challenge-Seite um Passkey-Assertion erweitern, Flag in completeAuthenticatedSession/completePendingLogin)
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Auth.php:760 (isMfaEnabled = nur TOTP, Auth.php:1693-1696); CMS/core/Auth/AuthManager.php:308 (LDAP); CMS/core/Auth/SSO/EntraSsoService.php:239 (SSO ohne amr-MFA); CMS/core/Services/Security/MfaEnforcementService.php:170 (hasRecognisedFactor zählt UV-Passkey)
- **Ablauf:** Rolle steht in mfa_policy.enforced_roles. Konto hat einen Passkey mit user_verified=1, aber kein TOTP. Anmeldung mit Benutzername+Passwort an /cms-login: Auth::loginWithReservedAttempt fragt nur TOTP ab (isMfaEnabled), also kein MFA-Schritt, volle Sitzung. Danach lässt das Gate (Router::enforceAccountGates -> MfaEnforcementService::decide) durch, weil hasRecognisedFactor den vorhandenen UV-Passkey als Faktor zählt. Ergebnis: Ein gestohlenes Passwort reicht für ein Konto unter MFA-Zwang. Gleich bei LDAP-Login (AuthManager:308) und Entra-Login ohne amr-MFA (EntraSsoService:239). /mfa-setup empfiehlt den Passkey sogar als gleichwertige Alternative; DOC_PLAN/v4.1/01-IDENTITY.md:163 verlangt eine Passkey-Abfrage, die es nicht gibt.
- **Beleg:** Probe (Admin, enforced_roles=["admin"], Passkey-Zeile mit user_verified=1, kein TOTP): POST /cms-login -> 302 /admin; GET /admin -> 200; GET /admin/users -> 200. Kontrolle ohne Passkey: GET /admin -> 303 /mfa-setup. Code: Auth.php:760 `if ($this->isMfaEnabled((int)$user->id))`, isMfaEnabled() `return TotpAdapter::instance()->isEnabled($userId);`.
- **Nachstellung:** Probe [Prüfordner]/auth-verify/probe.php (Wegwerf-Installation, MariaDB 10.11, PHP 8.5): mfa_policy.enforced_roles='["admin"]'. Kontrolle ohne Passkey: POST /cms-login -> 302 /admin, GET /admin -> 303 /mfa-setup. Danach eine Zeile in cms_passkey_credentials (user_id=1, user_verified=1), kein TOTP, Anmeldung per Passwort: POST /cms-login -> 302 /admin, GET /admin -> 200, GET /admin/users -> 200.
- **Gegenprüfung:** Gilt bei c67fe11c2. Auth::loginWithReservedAttempt (Auth.php:760), AuthManager::loginViaLdap (AuthManager.php:308) und EntraSsoService::finishLogin (EntraSsoService.php:239) fragen als zweiten Schritt nur TOTP ab (isMfaEnabled = TotpAdapter::isEnabled, Auth.php:1693-1696). MfaEnforcementService::hasRecognisedFactor (Zeile 170) prüft nur, ob ein UV-Passkey existiert, nicht ob die Sitzung damit angemeldet wurde. Bisher weder behoben noch akzeptiert: AUDIT-4.3 behandelt nur CLI-05 (Passkeys bei user:mfa-reset). Der Changelog-Eintrag 4.1.0 („Anerkannt sind TOTP, Passkeys mit UV …“) beschreibt nur die Faktorliste. Der Plan DOC_PLAN/v4.1/01-IDENTITY.md §3.4 setzt eine „lokale TOTP-/Passkey-Abfrage wie beim Passwort-Login“ voraus, und die gibt es nicht. Der MFA-Zwang schützt Konten, die nur einen Passkey haben, also nicht gegen ein gestohlenes Passwort. Ergebnis ist voller Admin-Zugang, daher bleibt die Einstufung hoch.
- **Fix:** Einen Passkey als zweiten Schritt verlangen: Wenn das Konto einen UV-Passkey hat (oder die Rolle unter MFA-Zwang steht und ein Passkey der einzige Faktor ist), nach Passwort/LDAP/SSO-ohne-amr den Zustand mfa_pending setzen und auf /mfa-challenge eine WebAuthn-Assertion (userVerification=required, nur Credentials dieses Kontos) anbieten. Alternativ hasRecognisedFactor nur dann wahr werden lassen, wenn die aktuelle Sitzung tatsächlich per Passkey/TOTP/SSO-MFA angemeldet wurde (Sitzungsflag wie SESSION_SSO_MFA, z. B. auth_factor_used), statt nur auf das Vorhandensein eines Faktors zu prüfen.
- **Test:** Suite `mfa-enforcement`: Matrix Passwort/LDAP/SSO-ohne-amr x {nur TOTP, nur UV-Passkey, beides, nichts}; erwartet für 'nur UV-Passkey' Umleitung auf Faktorabfrage statt 200 auf /admin. (Suiten des Pakets: `mfa-enforcement`, `security`, `sso-entra`, `ldap-login`, `login-showcase`)

#### PERF-01 · Sitemap über 25.000 URLs: leerer Sitemap-Index und rund 2,8 s Neuerzeugung bei jedem Aufruf

- **Schwere:** hoch · **Art:** Leistung · **Paket:** AP-436-03 · **Aufwand:** M
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Services/SitemapService.php:157-271 (ein LinksBuilder je Datei, keine Teilung); CMS/core/Services/SEO/SeoSitemapService.php:53-84, :538-580 (Beitragseinträge ohne LIMIT oder Chunking), :913-922 (fallbackSitemapContent); CMS/assets/melbahja-seo/src/Sitemap/LinksBuilder.php:75 (maxUrls = 25000), :204-205
- **Ablauf:** Eine Website hat mehr als 25.000 indexierbare Beiträge. Ein anonymer Aufruf von /sitemap.xml findet kein gespeichertes Bundle und ruft saveSitemapBundleOnce auf. LinksBuilder wirft nach 25.000 URLs eine SitemapException('The maximum urls has been exhausted'). Danach versucht renderSitemapFile es noch einmal und scheitert genauso. Der Fallback liefert HTTP 200 mit leerem &lt;sitemapindex>. Weil kein Bundle gespeichert wird, wiederholt jede weitere Anfrage die gesamte Arbeit.
- **Beleg:** Bei Faktor 5 mit 22.500 indexierbaren Beiträgen dauert die erste Erzeugung 1,96 s. Dabei entstehen posts.xml mit 3,9 MB und images.xml mit 8 MB (je 22.500 URLs). Nach 3.000 zusätzlich veröffentlichten Beiträgen (25.500 indexierbar) dauert jeder Aufruf von /sitemap.xml etwa 2,8 s und liefert 200 mit leerem &lt;sitemapindex>. Das SEO-Log enthält je Anfrage zweimal 'SitemapException: The maximum urls has been exhausted' (aus saveSitemapBundle und renderSitemapFile). Die alten Teildateien bleiben stehen. Suchmaschinen verlieren damit alle URLs, und jeder anonyme Abruf ist eine teure Anfrage, die sich beliebig wiederholen lässt.
- **Nachstellung:** Behaltene core-performance-Installation (MariaDB 10.11, Faktor 1) per INSERT…SELECT auf 25.650 veröffentlichte Beiträge gebracht, danach sitemap.xml im Webroot gelöscht. 3-mal GET /sitemap.xml: jeweils 200 in 2,76 s, 2,83 s und 2,75 s, Body '&lt;sitemapindex …>&lt;/sitemapindex>' (leer). logs/seo-2026-12-27.log enthält 6-mal 'maximum urls' (2 je Anfrage). Die alten posts.xml (4.500 URLs) und images.xml bleiben liegen und werden weiter statisch ausgeliefert.
- **Gegenprüfung:** Geprüft an c67fe11c2: LinksBuilder.php:75 setzt maxUrls=25000, :204-205 wirft danach SitemapException. SitemapService::generate() (:157-271) schreibt posts.xml, pages.xml und images.xml je in einen einzigen LinksBuilder und teilt nicht auf. SeoSitemapService::getSitemapFile() (:53-80) ruft bei fehlendem sitemap.xml saveSitemapBundleOnce() auf, danach renderSitemapFile(). Beide scheitern, und fallbackSitemapContent (:913-916) liefert einen leeren &lt;sitemapindex>. Es gibt keinen negativen Cache, deshalb arbeitet jede Anfrage erneut. In AUDIT-4.3, im Changelog 4.3.0–4.3.5 und in DECISIONS ist der Punkt nicht als bekannt oder angenommen geführt. Die Schwere 'hoch' passt: Die Website verliert alle Sitemap-URLs, und jeder anonyme Aufruf kostet etwa 2,8 s ohne Rate-Limit. Der Fall tritt erst ab mehr als 25.000 Beiträgen oder Bildern auf.
- **Zusammengeführt:** GAP-PERF#1 „Sitemap bricht ab 25.000 URLs pro Teil-Sitemap ab: leerer Index, und jeder Aufruf von /sitemap.xml startet 10 s Neuaufbau (bei 128M: 500)“ (hoch)
- **Fix:** `posts.xml`, `pages.xml` und `images.xml` in Teile von höchstens 25.000 URLs aufteilen (`posts-1.xml`, `posts-2.xml` …), alle im Index; `SITEMAP_FILES` dynamisch. Einträge per Keyset in Blöcken laden statt als ein Array. Scheitert der Aufbau, Fehlversuch-Marker mit Sperrzeit setzen und die letzte gültige Fassung ausliefern (ohne sie 503 mit `Retry-After`), nie einen leeren Index mit 200. Verwaiste `sitemap-build-*` aufräumen.
- **Test:** Suite core-performance oder seo: Fixture mit 25.001 indexierbaren Beiträgen. Erwartet werden mindestens 2 posts-*.xml im Index, alle URLs vorhanden, ein zweiter Aufruf ohne Neuerzeugung (Abfragezahl klein) und kein leerer Index. (Suiten des Pakets: `core-performance`, `feeds-design`, `link-rel`)

#### PERF-19 · Schlagwort-Übersicht lädt alle Beitrag-Schlagwort-Zeilen in PHP: ab etwa 55.000 Beiträgen HTTP 500 auf Startseite, Blog, Kategorie und Tag

- **Schwere:** hoch · **Art:** Fehler · **Paket:** AP-436-04 · **Aufwand:** M
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Routing/ThemeArchiveRepository.php:342-400 (computeTagOverview: Relationsabfrage :351-357, Legacy-Spalte tags :372-379), :61 cachedOverview, :32 OVERVIEW_CACHE_TTL=600; Aufrufer CMS/themes/cms-default/functions.php:2199-2212 (meridian_get_tags) aus home.php:121, blog.php:34, category.php:50, tag.php:57, archive.php:35, author.php:40, partials/sidebar.php:24
- **Ablauf:** Bei leerem oder abgelaufenem Übersichts-Cache (alle 600 s, je Sprache) lädt computeTagOverview jede Zeile post_tag_rel×posts als PHP-Objekt und zusätzlich jede Zeile mit gefüllter Legacy-Spalte tags. Danach zählt es in PHP-Arrays. Der Speicher wächst linear mit der Zahl der Zuordnungen. Wird memory_limit überschritten, kommt es zum Fatal Error. Der Cache wird dann nie geschrieben, also läuft jeder folgende Request erneut in denselben Fehler.
- **Beleg:** Gemessen, Neuaufbau in einem frischen Prozess:
  - 50.000 Beiträge: Startseite 1.624–1.947 ms, Speicherspitze 116 MB. Davon Kategorie-Zählung 500 ms, Relationsabfrage 161 ms, Legacy-Abfrage 677 ms. Warm: 14 ms und 8 MB.
  - 60.000 Beiträge mit memory_limit=128M: „Allowed memory size of 134217728 bytes exhausted … core/Database.php on line 594“. /, /blog, /kategorie/kategorie-3 und /tag/schlagwort-5 liefern dauerhaft 500 (1,1–1,25 s pro Versuch, 3 Wiederholungen). /blog/beitrag-400 liefert weiter 200.
  - Direkt gemessen: Relationsabfrage 167.007 Zeilen = 87,4 MB in PHP, Legacy-Spalte 55.709 Zeilen = 27,4 MB.
  - Dieselbe Zählung als SQL GROUP BY: 200 Zeilen, 0,11 MB, 429 ms.
- **Nachstellung:** Fixture CoreSiteFixture mit 60.000 Beiträgen, PHP-Server mit -d memory_limit=128M. Gemessen mit PDO FETCH_OBJ: Relationsabfrage 161.168 Zeilen = 84,7 MB / 217 ms, Legacy-Abfrage 54.000 Zeilen = 26,5 MB / 709 ms. Dieselbe Zählung per GROUP BY: 200 Zeilen = 0,11 MB / 378 ms. Skript: [Prüfordner]/perfv/rawtags.php
- **Gegenprüfung:** Code (ThemeArchiveRepository.php:342-379) lädt alle post_tag_rel×posts-Zeilen und alle Zeilen mit Legacy-Spalte tags als Objekte. Die Admin-Speicherung schreibt beide Quellen (PostsModule.php:1186 'tags' => $legacyTags), die Doppelung tritt also im echten Betrieb auf. cachedOverview (:77-100) schreibt den Cache erst nach erfolgreichem compute(). Ein Fatal Error lässt den Cache leer, deshalb scheitert jeder weitere Request erneut. Live nachgestellt bei 60.000 Beiträgen (MariaDB 10.11, PHP 8.5, memory_limit=128M): /, /blog, /kategorie/kategorie-3 und /tag/schlagwort-5 liefern 500, /blog/beitrag-400 liefert 200. Log: 'Allowed memory size of 134217728 bytes exhausted … Database.php on line 594 (fetchAll)'. Bei 1G liefert / beim kalten Aufbau 200 nach 1,33 s, warm 58 ms.
- **Fix:** 1. Zählung in SQL verlagern: SELECT t.slug, MAX(t.name), MAX(t.slug_en), COUNT(DISTINCT ptr.post_id) … GROUP BY t.slug ORDER BY cnt DESC LIMIT n.
  2. Die Legacy-Spalte posts.tags per Migration einmalig in post_tag_rel überführen, statt sie bei jedem Neuaufbau zu parsen.
  3. Den Neuaufbau außerhalb des Requests erledigen (Cron, oder nach dem Speichern eines Beitrags), bzw. bei einem Fehler den alten Cache-Wert weiter ausliefern.
  4. In meridian_get_tags nur die tatsächlich angezeigten 20 Einträge laden.
- **Test:** core-performance: 60.000 Beiträge mit je 3 Schlagwörtern seeden, memory_limit=128M, Cache leeren. Erwartet: /, /blog und /tag/x liefern 200 mit Speicherspitze unter 32 MB. (Suiten des Pakets: `core-performance`, `content-visibility`, `theme-contract`, `feeds-design`)

#### RACE-01 · Checkout orders.php startet weder Bootstrap noch Sitzung: Bestellung für niemanden möglich, Kassenseite bricht im Standard-Theme mit Fatal error ab

- **Schwere:** hoch · **Art:** Fehler · **Paket:** AP-436-02 · **Aufwand:** klein
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/orders.php:68 und :87 (lädt nur config.php und autoload.php, kein Bootstrap::instance(), kein Security::init()); :546 (generateToken ohne aktive Sitzung); :371 (verifyToken scheitert immer); :697 (ThemeManager->render) → CMS/themes/cms-default/header.php:106 (esc_html undefiniert, includes/functions.php wird nur in CMS/core/Bootstrap.php:321 geladen); Weiterleitung /order → /orders.php in CMS/core/Routing/PublicRouter.php:928
- **Ablauf:** Gast oder angemeldetes Mitglied öffnet /orders.php?plan=1 (Ziel der Weiterleitung von /order). Die Datei wird direkt ausgeliefert, nicht über index.php. Security::init() läuft nie, also gibt es kein session_start(), keine Sicherheits-Header und keine globalen Funktionen.
- **Beleg:** Testinstallation mit aktivem Plan id=1. GET /orders.php?plan=1 liefert HTTP 200 mit 4.193 Bytes, error.log: „PHP Fatal error: Uncaught Error: Call to undefined function esc_html() in …/themes/cms-default/header.php:106“. Die Antwort enthält kein Set-Cookie und weder Content-Security-Policy noch X-Frame-Options. Mit nachgeladenem escaping.php (nur im Test) erscheint das Formular. Ein POST mit dem Token aus dem Formular meldet trotzdem „Sicherheitsüberprüfung fehlgeschlagen“, für Gast und für eingeloggten Admin (Login über /cms-login, dann derselbe Cookie). cms_orders bleibt bei 0 Zeilen. Den Ablauf mit Rate-Limit ab :373 erreicht deshalb keine Anfrage. Seit dem ersten Commit von orders.php ist das so (688554815); Suite `payments` prüft orders.php nur als Quelltext.
- **Nachstellung:** [Prüfordner]/rv/t_order.js (GET: Formular und Token; POST: CSRF-Fehler; SELECT COUNT(*) FROM cms_orders = 0). Fatal error im error.log der Testinstallation.
- **Gegenprüfung:** Bestätigt im Quelltext und zur Laufzeit. orders.php lädt nur config.php und autoload.php. session_start() steht nur in Security::init() (Security.php:353), und das ruft nur der Bootstrap auf (Bootstrap.php:392). includes/functions.php wird nur in Bootstrap.php:321 geladen. Apache liefert orders.php direkt aus, denn die .htaccess leitet vorhandene Dateien nicht auf index.php um. Eigene Testinstallation t436_rv mit aktivem Plan id=1: GET /orders.php?plan=1 ergibt HTTP 200 mit 4.193 Bytes. error.log: 'PHP Fatal error: Uncaught Error: Call to undefined function esc_html() in …/themes/cms-default/header.php:106'. Die Antwort enthält kein Set-Cookie, keine CSP und kein X-Frame-Options. Mit escaping.php, das nur im Test nachgeladen wird, erscheint das Formular. Der POST mit dem Token aus dem Formular meldet trotzdem 'Sicherheitsüberprüfung fehlgeschlagen', weil der Browser kein Session-Cookie hat. cms_orders bleibt bei 0. Der Checkout funktioniert damit gar nicht. Die Einstufung 'hoch' ist angemessen.
- **Zusammengeführt:** GAP-ADMIN-STORED-XSS-CSV#0 „Öffentlicher Checkout orders.php ist komplett defekt: keine Session (CSRF scheitert immer) und Fatal Error im Theme cms-default“ (hoch)
- **Fix:** orders.php wie index.php booten: nach config.php `CMS\Bootstrap::instance()` (Modus web), alternativ mindestens `Security::instance()->init()` und `require_once ABSPATH . 'includes/functions.php'`. Besser ist es, den Checkout als Route im PublicRouter (/order) zu rendern und orders.php nur noch weiterleiten zu lassen. Dazu einen Laufzeittest: GET 200 mit Formular, POST legt eine Bestellung an.
- **Test:** node t_order1.js / t_order_login.js unter [Prüfordner]/race/ (Suiten des Pakets: `payments`, `invoices`, `security`)

#### ACCESS-01 · Site-Table-Export ist komplett defekt: jeder Aufruf von /site-table/export/&lt;id>/&lt;csv|json> endet mit HTTP 500

- **Schwere:** mittel · **Art:** Fehler · **Paket:** AP-436-09 · **Aufwand:** klein
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Services/SiteTableService.php:183 (private Methode sanitizeSlug :326), CMS/core/Services/SiteTable/SiteTableTableRenderer.php:166
- **Ablauf:** Eine Tabelle mit allow_export_csv (Standard: an) zeigt im Frontend die Links „Export: CSV · JSON“ (SiteTableTableRenderer.php:276-289). Ein Klick führt zu ThemeRouter::streamSiteTableExport, dann zu SiteTableService::streamExportById. Dort wird [$this, 'sanitizeSlug'] an den Parameter `callable $slugSanitizer` übergeben. sanitizeSlug ist private. Im Gültigkeitsbereich von SiteTableTableRenderer ist das Array deshalb nicht aufrufbar, und PHP wirft einen TypeError.
- **Beleg:** Probe gegen eine frische Installation, GET /site-table/export/1/csv: HTTP 500. Eintrag in logs/error.log: „CMS Fatal Error: CMS\Services\SiteTable\SiteTableTableRenderer::streamExport(): Argument #4 ($slugSanitizer) must be of type callable, array given, called in CMS/core/Services/SiteTableService.php on line 183“. Die Übergabe stammt aus alter Zeit (git log -S, aba9227e6). Kein Test deckt den Export ab (keine Treffer für site-table/export in TESTS).
- **Nachstellung:** Minimal-Probe in [Prüfordner]/access-verify/p1.php, mit demselben Muster wie im CMS (Klasse S übergibt [$this,'s'] mit private s() an R::f(callable $c)). Ausgabe unter PHP 8.5: „R::f(): Argument #1 ($c) must be of type callable, array given“. Im CMS: GET /site-table/export/&lt;id>/csv ergibt HTTP 500. Fix: `$this->sanitizeSlug(...)` oder eine Closure übergeben.
- **Gegenprüfung:** An c67fe11c2 übergibt SiteTableService.php:183 `[$this, 'sanitizeSlug']`, und sanitizeSlug ist private (:326). Der Parameter `callable $slugSanitizer` von SiteTableTableRenderer::streamExport (:166) wird im Gültigkeitsbereich des aufgerufenen Renderers geprüft. Dort ist die private Methode nicht aufrufbar, also wirft PHP einen TypeError. Vorher greift kein Schutz: ThemeRouter.php:685-690 ruft streamExportById direkt auf, das Flag allow_export_csv ist standardmäßig true, und der Fehler entsteht schon beim Parameter-Check, bevor dieses Flag ausgewertet wird. In AUDIT-4.3, im Changelog 4.3.x, in CARRYOVER und DECISIONS ist der Fehler nicht erfasst. Weil der Export für alle Tabellen vollständig ausfällt, bleibt die Einstufung mittel.
- **Fix:** Eine aufrufbare Closure übergeben: `$this->tableRenderer->streamExport($table, $format, $respectFrontendPermissions, fn (string $v): string => $this->sanitizeSlug($v));` (alternativ `$this->sanitizeSlug(...)`). Dazu einen Regressionstest, der GET /site-table/export/&lt;id>/csv und /json mit Status 200 und Inhalt prüft. Vor dem Wiedereinschalten den folgenden Zugriffsbefund lösen.
- **Test:** Tabelle anlegen, anonym /site-table/export/&lt;id>/csv abrufen: erwartet 200 und text/csv, heute 500. (Suiten des Pakets: `member-area`, `content-visibility`, `security`)

#### INJECT-01 · Sicherung schreibt alle Tabellen der Datenbank mit DROP TABLE, die Wiederherstellung überschreibt fremde Installationen

- **Schwere:** mittel · **Art:** Fehler · **Paket:** AP-436-06 · **Aufwand:** klein (S)
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Services/BackupService.php:403-421 (writeDatabaseDumpBody); Wiederherstellung über executeSqlStreamOnConnection (ca. :1828-1910)
- **Ablauf:** Datenbank-Backup (manuell, Cron, Snapshot vor Wartung oder Update) → `SHOW TABLES` ohne Präfixfilter → für jede Tabelle der Datenbank `DROP TABLE IF EXISTS` + CREATE + Daten → Wiederherstellung spielt den Dump vollständig ab.
- **Beleg:** `$stmt = $this->db->query('SHOW TABLES'); $tables = $stmt->fetchAll(...)` und danach für jede Tabelle `$writer("DROP TABLE IF EXISTS {$quotedTable};\n")`. DB_PREFIX ist laut DOC/INSTALLATION.md und DOC/core/DATABASE-SCHEMA.md frei wählbar, also für eine gemeinsam genutzte Datenbank gedacht. Zwei Folgen: (1) Das Backup enthält Daten fremder Anwendungen oder Installationen und gelangt damit auch an Offsite- oder S3-Ziele. (2) Eine Wiederherstellung droppt deren Tabellen und setzt sie auf den Stand der Sicherung zurück; ihre seitdem geschriebenen Daten gehen verloren.
- **Nachstellung:** In einer gemeinsamen Datenbank liegen `cms_*` (diese Installation), `fremd_daten` und `cms2_posts`. BackupService::createDatabaseBackup() aufrufen. Der Dump enthält danach `DROP TABLE IF EXISTS `fremd_daten`;` und `DROP TABLE IF EXISTS `cms2_posts`;` samt Daten. Dann in `fremd_daten` eine Zeile einfügen und restoreBackup() ausführen: Die Zeile ist weg. Laut Code ist das zwingend, denn :403 liest ungefiltert per SHOW TABLES und :1828ff führt ohne Filter aus. Mit der Probe like.php habe ich bestätigt, dass SHOW TABLES alle vier Tabellen liefert.
- **Gegenprüfung:** An c67fe11c2 liest BackupService.php:403-404 die Tabellen mit `SHOW TABLES` ohne Präfixfilter. :419-420 schreibt für jede Tabelle `DROP TABLE IF EXISTS` und `CREATE`. restoreDatabaseDump (:1576-1588) gibt den Dump an executeSqlStreamOnConnection (:1828-1910) weiter, das jede Anweisung ungefiltert per `$pdo->exec()` ausführt. Präfix-Prüfung und Freigabeliste gibt es nicht. AUDIT-4.3, CARRYOVER und DECISIONS führen den Punkt nicht als erledigt oder angenommen. Das Projekt behandelt gemeinsame Datenbanken mit fremdem Präfix als realen Fall: Changelog-Zeile 969 behebt, dass der Installer beim „Datenbank bereinigen“ `cms2_…` löschte. Die Schwere mittel passt. Es braucht eine gemeinsame Datenbank und eine Wiederherstellung durch einen Admin. Dafür verlassen fremde Daten das System über Offsite- oder S3-Ziele, und fremde Tabellen werden auf den alten Stand zurückgesetzt. Kleine Ergänzung: getCriticalTablesForValidation (:2645-2680) nutzt zuerst das Präfix und fällt nur ohne Treffer auf alle Tabellen zurück.
- **Fix:** Sicherung und Prüfliste (auch getCriticalTablesForValidation, :2648) auf Tabellen mit dem eigenen Präfix beschränken: `SHOW TABLES LIKE ?` mit escaptem Präfix (wie DatabaseUpdateRunner.php:333-334) und zusätzlich `str_starts_with($table, $prefix)`. Bei der Wiederherstellung DROP und CREATE nur für Tabellen mit dem eigenen Präfix zulassen.
- **Test:** Gemeinsame Datenbank mit Tabelle `fremd_daten` und `cms2_posts`: Backup erstellen, dann prüfen, dass der Dump keine dieser Tabellen enthält und dass ein Restore sie unverändert lässt. (Suiten des Pakets: `backup-restore`, `cli`, `ops`, `functions`)

#### FILES-01 · Editor.js-Uploads mit Datumsordnern: EXIF/GPS bleibt erhalten, keine WebP/AVIF-Fassung und falsche URL (404)

- **Schwere:** mittel · **Art:** Fehler · **Paket:** AP-436-08 · **Aufwand:** klein (1-2 h inkl. Test)
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Services/MediaService.php:1708-1740 (v. a. :1722-1723); CMS/core/Services/Media/UploadHandler.php:81, :122, :141-143, :447; CMS/core/Services/EditorJs/EditorJsUploadService.php:102-109, :133, :149, :368-382
- **Ablauf:** Die Medien-Einstellung „Datumsordner Jahr/Monat/Tag“ (organize_month_year) ist eingeschaltet. EditorJsUploadService::validationSettings() übergibt diese Einstellung an MediaService::uploadFile(). UploadHandler::uploadFile legt die Datei unter &lt;ziel>/JJJJ/MM/TT/&lt;name> ab und gibt den Pfad in result['path'] zurück. MediaService::uploadFile verwendet diesen Pfad nicht, sondern baut den Pfad neu aus targetPath und name, also ohne Datumsordner. Auf diesen nicht vorhandenen Pfad laufen stripImageMetadataLosslessly/repairUploadedBrowserImage, die WebP- und AVIF-Erzeugung und applyGeneratedImageFileModes. Die Methode gibt nur den Dateinamen zurück, und buildFilePayload() baut daraus die URL ohne Datumsordner. Betroffen sind alle Editor.js-Wege: upload_image (Admin und Mitglied), fetch_image (EditorJsRemoteMediaService.php:72) und Beitragsbild (uploadFeaturedImage).
- **Beleg:** Probe mit dem Core in Docker: storeUploadedFile(['name'=>'foto.jpg', JPEG mit APP1-Segment, das den Text GPS-GEHEIM enthält], true, 'editorjs/user-7', true). Mit organize_month_year=true kam die Antwort {"url":"/uploads/editorjs/user-7/foto.jpg","size":0}, die Datei lag aber unter uploads/editorjs/user-7/2026/12/27/foto.jpg und enthielt den Marker weiterhin. Mit organize_month_year=false stimmten URL und Größe (651 Byte), und der Marker war entfernt. Code: `$storedRelativePath = trim(($targetPath !== '' ? trim($targetPath, '/\\') . '/' : '') . $storedName, '/');` (MediaService.php:1722) statt result['path']. uploadManagedFile (:1758) macht es richtig.
- **Nachstellung:** Code-Lesung bestätigt den Probenbefund: organize_month_year=true, EditorJsUploadService::storeUploadedFile(JPEG mit APP1-Marker, true, 'editorjs/user-7', true) -> Datei unter editorjs/user-7/&lt;J>/&lt;M>/&lt;T>/foto.jpg mit Marker, Antwort-URL /uploads/editorjs/user-7/foto.jpg, size 0.
- **Gegenprüfung:** MediaService.php:1722 baut storedRelativePath aus targetPath+name statt aus $result['path']; UploadHandler::uploadFile (:81 resolveManagedUploadPath, :122 relativePath, :141-143 return path) legt bei organize_month_year unter JJJJ/MM/TT ab. EditorJsUploadService::validationSettings (:102-109) reicht seit QUER-03 (4.3.1) die vollständigen Einstellungen inkl. organize_month_year durch, buildFilePayload (:368-382) baut URL/Größe ohne Datumsordner. Folge: strip_exif/WebP/AVIF/Dateimodus laufen ins Leere, URL 404, size 0. Gleicher Fehler beim Theme-Logo (themes/cms-default/admin/customizer/helpers.php:220), dort ohne Validierungseinstellungen also nur, falls null-Settings organize ignorieren (dann nicht betroffen). uploadManagedFile (:1758) macht es richtig. Kein Fix in Changelog 4.3.x. Einschränkung: nur bei nicht standardmäßiger Einstellung (Default false, MediaService.php:178), daher mittel und nicht höher.
- **Fix:** In MediaService::uploadFile den Pfad aus $result['path'] übernehmen (wie uploadManagedFile, Zeilen 1758-1762) und den relativen Pfad (oder result) an den Aufrufer zurückgeben. EditorJsUploadService::storeUploadedFile/buildFilePayload und den Theme-Logo-Upload (cms_default_theme_customizer_build_uploaded_logo_path) auf diesen Pfad umstellen. Die Signatur string|WP_Error ist öffentlich, deshalb besser eine neue Methode anbieten oder bei Editor.js uploadManagedFile verwenden.
- **Test:** Regressionstest: organize_month_year=true, Editor.js-Upload eines JPEG mit EXIF-GPS. Erwartet: zurückgegebene URL zeigt auf die vorhandene Datei, size > 0, keine GPS-Daten, bei auto_webp eine .webp-Fassung daneben. (Suiten des Pakets: `media-images`, `media-avif`, `media-usage`, `security`, `member-area`, `editorjs-blocks`)

#### UPD-01 · Core-Update löscht unbekannte Dateien und Ordner im CMS-Root unwiderruflich und überschreibt eine angepasste .htaccess

- **Schwere:** mittel · **Art:** Fehler · **Paket:** AP-436-07 · **Aufwand:** M
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Services/UpdateService.php:41 (RUNTIME_CORE_ENTRIES), :2485 ff. (buildContentSwapPlan), :2352 ff. (swapDirectoryContentsWithRollback, Rollback-Verzeichnis wird nach Erfolg gelöscht)
- **Ablauf:** Admin installiert ein Core-Update. buildContentSwapPlan verschiebt jeden Eintrag der obersten Ebene, der nicht in RUNTIME_CORE_ENTRIES (backups, cache, config, config.php, logs, marketplace, private, uploads) steht und nicht plugins/themes ist, ins Rollback-Verzeichnis; nach dem erfolgreichen Tausch wird das Rollback-Verzeichnis gelöscht.
- **Beleg:** Probe (swap-probe.php): Ziel enthielt .well-known/acme-challenge/tok, .well-known/security.txt, .user.ini, robots.txt, favicon.ico, google1234.html, update.json und eine .htaccess mit „RewriteBase /sub/“. Nach dem Tausch blieben nur .htaccess (Fassung aus dem Paket, RewriteBase weg), config/app.php, core/, index.php und uploads/ übrig. Alles andere war gelöscht, es gab keine Sicherung. DOC/admin/system-settings/UPDATES.md:8 nennt nur die Laufzeitverzeichnisse als erhalten, eigene Dateien im Root werden nicht erwähnt. Folgen: Let's-Encrypt-Challenge, security.txt und Site-Verifizierungen fallen weg. PHP-Einstellungen aus .user.ini gehen verloren. Bei Installation in einem Unterverzeichnis führt die überschriebene .htaccess zu 404 für alle Routen.
- **Nachstellung:** Probe [Prüfordner]/upd-verify/swap.php (Reflection wie Suite `update-swap`, Typ core). Ziel enthält .htaccess (RewriteBase /sub/), .user.ini, robots.txt, google1234.html, sitemap.xml, .well-known/acme-challenge/tok, uploads/ und core/. Paket enthält index.php, .htaccess (RewriteBase /) und core/. Ergebnis: Im Ziel bleiben nur .htaccess (Fassung aus dem Paket, RewriteBase /), core/x.php, index.php und uploads/. Das Rollback-Verzeichnis ist gelöscht, alles andere ist weg.
- **Gegenprüfung:** Bei c67fe11c2 unverändert. buildContentSwapPlan (UpdateService.php:2485–2541) schiebt jeden Eintrag der obersten Ebene, der weder in RUNTIME_CORE_ENTRIES (:41) noch plugins/themes ist, nach plan['backup']. Vorhandene Dateien, die auch im Paket stehen (.htaccess, index.php), werden nur kopiert und dann überschrieben (:2393–2401). Nach dem Erfolg löscht removeDirectory($backupPath) (:2470) beides. Es gibt keine Allowlist und kein Manifest des alten Pakets. Zusätzlich betroffen sind Dateien, die das CMS selbst in ABSPATH schreibt: robots.txt (SeoSitemapService.php:332) und das Sitemap-Bundle (sitemap.xml, wird bei Bedarf neu erzeugt). DOC/INSTALLATION.md:763/773 und UPDATES.md sagen nur, dass die Laufzeitpfade „unangetastet“ bleiben. Dass alles andere gelöscht wird, steht dort nicht. AUDIT-4.3, Changelog und DECISIONS enthalten dazu keine Annahme. Die Vorprüfung warnt nur, wenn die letzte Sicherung fehlt (sie sperrt nicht), und Dateisicherungen umfassen nicht unbedingt den Root. Die Schwere mittel passt: Daten gehen ohne Meldung verloren, und bei einer Unterverzeichnis-Installation fallen nach dem Update alle Routen aus.
- **Fix:** Den Tausch auf eine Allowlist umstellen: nur Einträge entfernen, die im alten Paket-Manifest standen bzw. vom Core stammen. Unbekannte Einträge (insbesondere Punktdateien, .well-known, robots.txt, favicon.ico, *.html) bleiben stehen. Eine vorhandene, vom Paket abweichende .htaccess als .htaccess.bak-&lt;Version> sichern und in der Warnzentrale melden. In UPDATES.md beschreiben, was erhalten bleibt.
- **Test:** Suite `update-swap`: Ziel mit .well-known/, .user.ini, robots.txt und eigener .htaccess. Nach dem Tausch sind die Dateien noch da und die .htaccess-Sicherung liegt vor (obsolete.php des Core wird weiterhin entfernt). (Suiten des Pakets: `update-swap`, `release-package`, `ops`, `cli`, `security`, `mfa-enforcement`)

#### CORE-01 · Blog-Seitenaufteilung defekt: Theme erzeugt ?page=N, ThemeRouter liest nur ?p

- **Schwere:** mittel · **Art:** Fehler · **Paket:** AP-436-04 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Einstufung:** Drei von vier Gegenprüfungen stufen „mittel“ ein; die Einstufung „hoch“ der Gegenprüfung zu GAP-PERF#15 betrifft die Testlücke in Suite `core-performance`, die mit demselben Fix geschlossen wird.
- **Fundstelle:** CMS/core/Routing/ThemeRouter.php:740; CMS/themes/cms-default/blog.php:73-109
- **Ablauf:** Besucher klickt auf /blog „Seite 2“ (Link ?page=2) und sieht wieder Seite 1. Ältere Beiträge sind über die Blog-Navigation nicht erreichbar. Alle anderen Archive lesen $_GET['page'] ?? $_GET['p'] (ThemeRouter.php:795, 891, 935, 1092), und SeoHeadRenderer::buildPaginationQuery setzt canonical/prev/next auf ?page=N. Dadurch zeigen Seite 2 und alle weiteren Seiten als eigenes canonical den Inhalt von Seite 1 (Duplicate Content).
- **Beleg:** ThemeRouter.php:740 `$page = min(max(1, (int)($_GET['p'] ?? 1)), …)`. Probe: /blog, /blog?page=2 und /blog?page=3 zeigen dieselben Beiträge 17–25; /blog?p=2 zeigt 8–16. Auch Suite `core-performance` misst „Blog Seite 50“ mit /blog?page=50, also tatsächlich nur Seite 1.
- **Nachstellung:** Testinstallation mit 25 Beiträgen: /blog und /blog?page=2 zeigen beide Beitrag 17–25, /blog?page=2 hat dabei canonical .../blog?page=2. /blog?p=2 zeigt 8–16. Alle Links der Seitennavigation sind ?page=1..3.
- **Gegenprüfung:** ThemeRouter.php:740 liest nur $_GET['p']. blog.php:73-109 erzeugt dagegen ausschließlich ?page=N. Die anderen Archive lesen page ?? p (:795, :891, :935, :1092). SeoHeadRenderer::buildPaginationQuery (:315) übernimmt page in das canonical. Es gibt keine Umschreibung von page auf p. Die Messung in core-performance mit /blog?page=50 prüft deshalb nur Seite 1.
- **Zusammengeführt:** PERF#1 „Blog-Paginierung defekt: der Theme-Paginator setzt ?page=N, der Router liest nur ?p“ (mittel); THEME#0 „Blog-Paginierung ohne Wirkung: Vorlage schreibt ?page=, Router liest nur ?p=“ (mittel); GAP-PERF#15 „core-performance-Test „Blog Seite 50“ misst Seite 1 (Parameter ?page statt ?p)“ (hoch)
- **Fix:** `renderBlog` liest wie die übrigen Archive `$_GET['page'] ?? $_GET['p'] ?? 1` (`Request::intFromGet`). Canonical und rel prev/next tragen den gültigen Parameter `?page=N`; die Basis-URL in `blog.php` entsteht über `meridian_archive_url` mit `/en`-Präfix. Suite `core-performance` misst „Blog Seite 50“ danach wirklich Seite 50 und erhält ein Budget für die letzte Seite (GAP-PERF#15).
- **Test:** HTTP-Test in Suite theme-contract oder content-visibility: page=2 liefert die Beiträge 9–16. (Suiten des Pakets: `core-performance`, `content-visibility`, `theme-contract`, `feeds-design`)

#### CORE-02 · Private Seiten bei Standard-Permalinkstruktur für alle unerreichbar, Entwurfsvorschau für Admins 404

- **Schwere:** mittel · **Art:** Fehler · **Paket:** AP-436-05 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Router.php:536-538 und 590-611; CMS/core/Routing/ThemeRouter.php:1309-1311 und 1514-1550
- **Ablauf:** Seite mit Status „Privat (nur Mitglieder)“ (admin/views/pages/edit.php:448) unter /privat aufrufen. Die Seitenroute im Router akzeptiert nur status === 'published' und rendert sonst 404. Den Rückfall renderPageFallback, der private Seiten für Angemeldete ausliefert und Anonyme zum Login schickt, ruft ThemeRouter nur bei der Struktur /%postname% auf. Bei der Standardstruktur /blog/%postname% sehen also auch angemeldete Mitglieder und Admins 404. Dasselbe gilt für die Vorschau von Entwurfsseiten per URL.
- **Beleg:** Probe Standardstruktur: /privat anonym 404, als Admin 404; /entwurfseite als Admin 404. Nach Umstellung auf setting_post_permalink_structure=/%postname%: /privat anonym 302 auf /cms-login, als Admin 200; /entwurfseite als Admin 200. Private Beiträge (/blog/privat-post) verhalten sich korrekt: anonym 302, Admin 200.
- **Nachstellung:** Standardstruktur: /privat (status private) liefert anonym 404 und als Admin 404. /entwurfseite als Admin 404. /blog/privat-post liefert anonym 302 auf /cms-login und als Admin 200.
- **Gegenprüfung:** Router.php:539 rendert nur status==='published', sonst 404 (:612). renderPageFallback (ThemeRouter.php:1514ff.) behandelt private Seiten und Entwurfsvorschau, wird aber nur bei usesSlugOnlyStructure() aufgerufen (:1309). Die Buttons „Vorschau DE/EN“ im Seiteneditor (admin/views/pages/edit.php:387-394) verlinken /&lt;slug> und liefern bei Entwürfen deshalb 404. Ausweg wäre nur die Token-Vorschau /preview/:token.
- **Fix:** In Router.php die Statusprüfung der Seitenroute durch dieselbe Logik wie renderPageFallback ersetzen (private → Login-Redirect oder Auslieferung, sonst canCurrentViewerAccessUnpublishedContent), oder bei Nicht-published unabhängig von der Permalinkstruktur renderPageFallback aufrufen.
- **Test:** Suite content-visibility: private Seite anonym 302, angemeldet 200; Entwurfsseite als Admin 200 mit noindex, anonym 404. (Suiten des Pakets: `content-visibility`, `slugs`, `admin-redirects`, `security`, `core-performance`)

#### CORE-03 · Automatische Slug-Weiterleitungen erzeugen Endlosschleife, wenn ein Slug zurückgeändert wird

- **Schwere:** mittel · **Art:** Fehler · **Paket:** AP-436-05 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Services/RedirectService.php:536-574; CMS/admin/modules/posts/PostsModule.php:4362-4420
- **Ablauf:** Redakteur ändert den Beitrags-Slug a → b. Das legt die Regel /blog/a → /blog/b an. Später ändert er b → a zurück. Das legt /blog/b → /blog/a an, die alte Regel /blog/a → /blog/b bleibt aktiv. Redirect-Regeln greifen vor dem Inhalt, also leiten beide URLs im Kreis und der Beitrag ist nicht mehr erreichbar. Gleiches gilt für EN-Slugs und Legacy-Pfade.
- **Beleg:** createAutomaticRedirect prüft nur, ob für source_path schon eine Regel existiert. Ziel-Regeln mit source_path = neuer Pfad werden weder gelöscht noch deaktiviert, und es gibt keine Prüfung auf Zyklen. Probe: createAutomaticRedirect('/blog/beitrag-2','/blog/beitrag-2-neu') und danach ('/blog/beitrag-2-neu','/blog/beitrag-2'). curl -L /blog/beitrag-2 bricht nach 6 Weiterleitungen mit 301 ab.
- **Nachstellung:** Regeln /blog/beitrag-2 → /blog/beitrag-2-neu und /blog/beitrag-2-neu → /blog/beitrag-2 angelegt (Payload wie createAutomaticRedirect), Slug wieder beitrag-2. curl -L --max-redirs 6 /blog/beitrag-2 bricht mit 301 nach 6 Weiterleitungen ab.
- **Gegenprüfung:** createAutomaticRedirect (RedirectService.php:536-574) sucht nur nach einer vorhandenen Regel mit source_path = neue Quelle. Regeln, deren Quelle das neue Ziel ist, bleiben aktiv, und es gibt keine Zyklusprüfung. Router.php:256-263 wendet Regeln vor jedem Inhalt an. Dasselbe Muster haben PagesModule.php:1647ff., die Taxonomie-Weiterleitungen (PostsModule.php:4274) und der Wechsel der Permalinkstruktur (SettingsModule.php:1131ff.). Der Admin kann die Regeln von Hand löschen, deshalb bleibt es bei mittel.
- **Fix:** Beim Anlegen Regeln mit source_path = neuer Zielpfad löschen oder deaktivieren, weil der Inhalt dort jetzt wieder lebt. Zusätzlich vorhandene Regeln, die auf die alte Quelle zeigen, auf das neue Ziel umschreiben (Ketten auflösen). Zyklusprüfung vor insert/update.
- **Test:** Suite slugs oder redirects: a→b→a ergibt 200 auf /blog/a und keine aktive Regel mit source /blog/a. (Suiten des Pakets: `content-visibility`, `slugs`, `admin-redirects`, `security`, `core-performance`)

#### CORE-04 · cms-default unter /en: deutsche Titel, nur-deutsche Beiträge mit 404-Links, deutsches Standardmenü ohne /en

- **Schwere:** mittel · **Art:** Funktion · **Paket:** AP-436-12 · **Aufwand:** M
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/themes/cms-default/home.php:31-110; CMS/themes/cms-default/functions.php:2234-2255, 2260-2280, 755-790; CMS/core/ThemeManager.php:1033
- **Ablauf:** Besucher ruft /en/ oder die Seitenleiste von /en/blog auf. Die Abfragen auf der Startseite sowie meridian_get_recent_posts und meridian_get_related_posts filtern nicht nach Sprachverfügbarkeit (meridian_post_locale_availability_expression fehlt) und nutzen nur p.title/p.slug. Gezeigt werden nur-deutsche Beiträge mit Links /en/blog/&lt;de-slug>, die 404 liefern. EN-Beiträge erscheinen mit deutschem Titel. seedDefaultMenus legt deutsche Bezeichnungen („Startseite“, „Suche“, „Ressourcen“) mit Links ohne /en an, ThemeManager::getMenu kennt keine Sprache. Außerdem verlinkt das Standardmenü /about, /impressum und /datenschutz, die nach einer frischen Installation nicht existieren (404).
- **Beleg:** Probe: /en/ listet „Beitrag 17–25“ mit /en/blog/beitrag-23 → 404 (/blog/beitrag-23 → 200). Der EN-Beitrag erscheint auf /en/ als „Deutsch EN“ statt mit title_en.
- **Nachstellung:** /en/ verlinkt /en/blog/beitrag-16…25. /en/blog/beitrag-23 liefert 404, /blog/beitrag-23 liefert 200. /en/blog/english-en zeigt in der Seitenleiste /en/blog/beitrag-23…25. Auf /en/ steht der EN-Beitrag als „Deutsch EN“. Links auf /about, /impressum und /datenschutz kommen nicht vor.
- **Gegenprüfung:** Teilweise bestätigt. home.php und meridian_get_recent_posts/meridian_get_related_posts (functions.php:2234-2280) filtern nicht nach Sprache und nutzen p.title. Auf /en/, /en/blog und in der Seitenleiste jedes EN-Beitrags stehen deshalb Links /en/blog/&lt;nur-deutscher-slug>, die 404 liefern. Der EN-Beitrag erscheint mit deutschem Titel, sein Link (english-en) stimmt aber. Widerlegt ist der Teil zum Standardmenü: /about, /impressum und /datenschutz werden über meridian_default_link_available (functions.php:1654ff.) ausgeblendet, das HTML von / und /en/ enthält keinen dieser Links. Deutsche Menübezeichnungen sind seit 4.3.5 bewusst so gewollt (CARRYOVER-4.2X.md AP-14.5: Texte von Menüs bleiben wie eingegeben). Dieser Teil ist also eine Entscheidung und kein Fehler; zu melden bleibt höchstens das fehlende /en-Präfix der Standardziele.
- **Teilweise widerlegt:** Teil Standardmenü widerlegt, siehe Abschnitt 7; offen bleiben Inhalte, Titel und `/en`-Präfix.
- **Zusammengeführt:** THEME#3 „Englische Startseite und Sidebars: keine Sprachfilterung, deutsche Titel, Links laufen auf 404 oder 301“ (mittel)
- **Fix:** Alle Theme-Abfragen in `home.php` und den Sidebar-Hilfen über den Sprachausdruck des Routers filtern (wie `ThemeRouter::buildPostLocaleAvailabilityExpression`). Titel, Auszug und Slug über `ContentLocalizationService` bzw. `PermalinkService::buildPostUrl($post, $locale)` auflösen, `COALESCE(NULLIF(title_en, ''), title)`; verwandte Beiträge über `post_category_rel`. Interne Standardziele mit `/en`-Präfix (F8-6); gespeicherte Menütexte bleiben (Entscheidung AP-14.5).
- **Test:** Theme-Contract-Test: Auf /en/ sind alle internen Links 200. (Suiten des Pakets: `theme-contract`, `slugs`, `login-showcase`)

#### PERF-02 · Unbekannter Tag-Slug löst einen Vollscan aller veröffentlichten Beiträge aus (legacy p.tags)

- **Schwere:** mittel · **Art:** Leistung · **Paket:** AP-436-04 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Routing/ThemeRouter.php:1006-1013 (renderTagArchive, Fallback 'SELECT p.id, p.tags … WHERE {publication} AND p.tags IS NOT NULL AND p.tags != ""' ohne LIMIT, Parsing in PHP)
- **Ablauf:** Ein anonymer Aufruf von /tag/&lt;beliebig> mit einem Slug, den es in post_tags nicht gibt, fällt in den Legacy-Fallback. Dieser lädt alle veröffentlichten Beiträge mit gefülltem tags-Feld und zerlegt jedes Feld in PHP.
- **Beleg:** Bei 25.000 Beiträgen braucht /tag/&lt;zufällig> 0,38–0,40 s bis zur 404, ein bekannter Tag 0,03 s. Das ist ein Faktor von etwa 13 pro Anfrage, auslösbar mit beliebigen zufälligen URLs ohne Rate-Limit. Die Last wächst linear mit der Zahl der Beiträge.
- **Nachstellung:** Query-Mitschnitt /tag/gibtsnicht-zz9: Query 8 ist der ungebremste Fallback, und alle 5.000 Fixture-Beiträge haben tags gefüllt. Zeiten bei 4.650 veröffentlichten Beiträgen: bekannter Tag 0,02 s, unbekannter Tag 0,03 s (404). Bei 25.650 Beiträgen: bekannter Tag 0,03 s, unbekannter Tag 0,24–0,32 s (404). Die SQL-Abfrage allein dauert 0,21 s (SHOW PROFILES).
- **Gegenprüfung:** ThemeRouter.php:1006-1013 lädt für jeden in post_tags unbekannten Slug 'SELECT p.id, p.tags … WHERE {publication} AND p.tags IS NOT NULL AND p.tags != ""' ohne LIMIT und zerlegt das Ergebnis in PHP. Wichtig für den Fix: PostsModule schreibt posts.tags weiterhin parallel (PostsModule.php:1249, :2787, :3944). Damit hat praktisch jeder getaggte Beitrag ein gefülltes tags-Feld, und die Annahme 'nur Altdaten' trifft nicht zu. Eine Option der Art 'Fallback nur bei Altdaten' setzt voraus, dass das Doppelschreiben endet oder die Migration erledigt ist. Die gemessene Zeit liegt etwas unter der Angabe im Befund, der Faktor stimmt aber.
- **Fix:** Den Fallback nur ausführen, wenn noch Altdaten vorhanden sind. Dazu eine Option oder Migration verwenden, die p.tags einmalig nach post_tag_rel überführt und danach p.tags nicht mehr liest. Andernfalls den Fallback auf ein LIKE mit Index/Volltext begrenzen oder das Negativergebnis je Slug cachen.
- **Test:** core-performance: /tag/gibt-es-nicht muss bei Faktor 5 mit höchstens 25 Abfragen und ohne Abfrage ohne LIMIT auf posts in unter 0,1 s eine 404 liefern. (Suiten des Pakets: `core-performance`, `content-visibility`, `theme-contract`, `feeds-design`)

#### PERF-03 · Admin-Listen Beiträge und Seiten auf 200 Zeilen begrenzt, ohne Seitenwechsel

- **Schwere:** mittel · **Art:** Funktion · **Paket:** AP-436-15 · **Aufwand:** M
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/admin/modules/posts/PostsModule.php:661 (LIMIT 200); CMS/admin/modules/pages/PagesModule.php:340 (LIMIT 200)
- **Ablauf:** Ein Redakteur öffnet /admin/posts auf einer Website mit mehr als 200 Beiträgen und will Beitrag 201 oder älter bearbeiten. Die Liste zeigt nur die neuesten 200, ?page=N wird ignoriert.
- **Beleg:** /admin/posts?page=20 liefert dasselbe HTML wie Seite 1 (200 Zeilen, 1,22 MB). /admin/pages zeigt ebenfalls 200 Zeilen (1,06 MB). Ältere Einträge sind nur über die Suche oder Filter erreichbar. Die Zähler oben (7 COUNT-Abfragen) melden zum Beispiel 25.000 Beiträge, die Liste zeigt 200.
- **Nachstellung:** Admin-Login auf der Testinstallation: /admin/posts und /admin/posts?page=20 liefern byte-gleich 1.200.200 Byte (203 tr), /admin/pages liefert 1.039.300 Byte. Der Zähler zeigt 5.000 Beiträge.
- **Gegenprüfung:** PostsModule.php:661 und PagesModule.php:340 haben ein festes LIMIT 200 ohne Offset. Die Paginierung in CMS/admin/views/posts/list.php:516-543 (applyPagination) blättert nur clientseitig innerhalb dieser 200 Zeilen. Die Zusammenfassung lautet deshalb 'von 200 Einträgen', während die Zähler die Gesamtzahl melden. Ältere Einträge sind nur über Suche oder Filter erreichbar. Weder in DOC_PLAN noch im Changelog ist das als Entscheidung dokumentiert.
- **Zusammengeführt:** GAP-PERF#5 „Admin-Listen zeigen fest die neuesten 200 Einträge ohne Paginierung; Kommentarseite 2,57 MB HTML“ (mittel)
- **Fix:** Serverseitige Paginierung (50 je Seite, Seitenleiste, Gesamtzahl) gemeinsam für Beiträge, Seiten und Kommentare, wie in `/admin/users`. Die 7 Zähler in eine Abfrage mit `SUM(CASE …)` zusammenfassen. Zeilenaktionen als ein gemeinsames Menü mit `data`-Attributen statt vier Formularen je Zeile.
- **Test:** admin-Suite: /admin/posts?page=2 zeigt andere IDs als Seite 1, und die letzte Seite enthält den ältesten Beitrag. (Suiten des Pakets: `admin-menu`, `core-performance`, `comments`, `content-workflow`)

#### PERF-04 · KB-Autolinker skaliert mit Einträgen × Begriffen × Textsegmenten und ist standardmäßig aktiv

- **Schwere:** mittel · **Art:** Leistung · **Paket:** AP-436-14 · **Aufwand:** M
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Services/Knowledgebase/Service/Linker.php:98-137 (linkHtml), :145-201 (replaceTextSegment: Regex je Segment × Eintrag × Begriff, kein Cache kompilierter Muster), :204; CMS/core/Services/Knowledgebase/Repository/EntryRepository.php:134-162 (getActiveEntriesForLinking ohne LIMIT), :167-172 (countActiveEntries bei jeder Frontend-Anfrage)
- **Ablauf:** Eine Website pflegt ein Glossar mit vielen Einträgen. Jeder Beitragsaufruf lädt alle aktiven Einträge, baut für jeden Begriff und jedes Synonym ein Muster und prüft es gegen jedes Textsegment des Inhalts.
- **Beleg:** Mit 1.000 KB-Einträgen (Keyword und 2 Synonyme) steigt die Antwortzeit eines Beitrags von etwa 23 ms auf etwa 250–300 ms, also um mehr als das Zehnfache. Die Startseite bleibt unverändert. Zusätzlich läuft auf jeder Frontend-Seite 'SELECT COUNT(*) FROM cms_kb_entries WHERE is_active = 1 AND trashed_at IS NULL' (Mitschnitt Query 5). enable_autolink steht in kb_settings standardmäßig auf 1.
- **Nachstellung:** 1.000 aktive KB-Einträge per SQL angelegt (Keyword und 2 Synonyme). /blog/beitrag-4000 wird von 15,6 ms (Median aus 5) auf 201 ms langsamer, /seite-5 braucht 185 ms. Die Startseite bleibt bei 17 ms. Die Einträge wurden danach wieder gelöscht.
- **Gegenprüfung:** Linker.php:145-201 ruft je Textsegment, Eintrag und Begriff buildPattern() sowie preg_match() auf, und EntryRepository::getActiveEntriesForLinking() (:134-162) arbeitet ohne LIMIT. enable_autolink=1 ist Standard (kb_settings). countActiveEntries steht in jedem Frontend-Mitschnitt (Query 4). Korrektur im Detail: PHP cached kompilierte PCRE-Muster intern (pcre-Cache, 4096 Einträge). Die Kosten entstehen durch die Zahl der preg_match-Aufrufe, nicht durch erneutes Kompilieren. Außerdem sind neben Beiträgen auch Seiten betroffen, nicht nur Beitragsaufrufe.
- **Fix:** Alle Begriffe in ein gemeinsames Alternations-Muster je Sprache zusammenfassen, längste zuerst, oder Aho-Corasick verwenden. Das kompilierte Muster und die Begriffsliste mit der KB-Version als Schlüssel cachen (CacheManager/APCu). Das Ergebnis je Beitrag und KB-Version zwischenspeichern. countActiveEntries cachen oder entfernen.
- **Test:** core-performance: Fixture mit 1.000 KB-Einträgen. Ein Beitrag mit Autolink darf um höchstens 30 ms langsamer werden, die Abfragezahl bleibt gleich. (Suiten des Pakets: `core-performance`, `comments`, `csp-style-rewriter`, `editorjs-csp`, `functions`)

#### PERF-05 · MySQL 8.0: Kategorie-Archiv wählt idx_expires (bekannt, weiterhin offen)

- **Schwere:** mittel · **Art:** Bekannte Lücke · **Paket:** AP-436-04 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Routing/ThemeRouter.php:822-824 ($joinOrder = $query !== '' ? 'STRAIGHT_JOIN ' : '')
- **Ablauf:** Aufruf von /kategorie/&lt;slug> oder ?page=N ohne Suchbegriff auf MySQL 8.0 mit etwa 25.000 Beiträgen. COUNT und die Liste laufen ohne STRAIGHT_JOIN. Der Optimierer beginnt bei posts über idx_expires.
- **Beleg:** core-performance MySQL 8.0 Faktor 5: 4 von 284 Prüfungen rot, und zwar /kategorie/kategorie-3 und ?page=20 (je count und list). EXPLAIN p: key=idx_expires, rows=8334, filtered=5. MariaDB ist grün. Der Punkt steht im Changelog 4.3.5 unter offene Punkte und gilt bei c67fe11c2 unverändert.
- **Nachstellung:** sed -n 818-830 CMS/core/Routing/ThemeRouter.php zeigt `$joinOrder = $query !== '' ? 'STRAIGHT_JOIN ' : ''`. Changelog.md:71 beschreibt dieselben 4 roten Prüfungen für /kategorie/kategorie-3 auf MySQL 8.0.
- **Gegenprüfung:** Der Code ist unverändert: ThemeRouter.php:822 setzt STRAIGHT_JOIN nur bei Suchbegriff. Der Punkt ist aber kein neuer Befund. Er steht wörtlich im Changelog 4.3.5 unter 'Bekannte offene Punkte' (Changelog.md:71). In 4.3.6 als Übernahme des bekannten offenen Punkts führen, nicht als Neufund. Ich habe ihn nicht selbst auf MySQL 8.0 Faktor 5 nachgemessen. Der Beleg stützt sich auf den Code und die Angabe des Projekts selbst.
- **Fix:** STRAIGHT_JOIN beziehungsweise die Reihenfolge Kategorie-Relation zuerst auch ohne q verwenden, wie es Feed und Admin-API bereits tun, oder einen Index-Hint auf idx_status_published setzen.
- **Test:** core-performance auf MySQL 8.0 Faktor 5: alle 284 Prüfungen grün. (Suiten des Pakets: `core-performance`, `content-visibility`, `theme-contract`, `feeds-design`)

#### PERF-20 · Blog-Paginierung mit OFFSET ohne Deferred Join: tiefe Seiten kosten 0,6–0,87 s, ?p=99999 wird auf die letzte Seite geklemmt und kostet ebenso viel

- **Schwere:** mittel · **Art:** Leistung · **Paket:** AP-436-04 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Routing/ThemeRouter.php:738-751 (renderBlog: Klemmung :740, SELECT p.* … ORDER BY p.published_at DESC LIMIT/OFFSET)
- **Ablauf:** MariaDB läuft per idx_status_published rückwärts und liest für OFFSET n alle n+9 Zeilen komplett (p.* einschließlich LONGTEXT content) plus die JOINs. Weil ein zu großes ?p auf die letzte Seite geklemmt wird, löst jede beliebige große Zahl (auch von Crawlern oder Bots) den teuersten Fall aus.
- **Beleg:** 50.000 Beiträge (46.500 veröffentlicht):
  - OFFSET 0: 0,84 ms
  - OFFSET 4.500: 16,3 ms
  - OFFSET 44.000: 599,8 ms (EXPLAIN p:ref:idx_status_published rows 15834 Using where)
  
  Seitenaufrufe:
  - /blog?p=500: 44,5 ms
  - /blog?p=5100: 869 ms wall (SQL 854 ms)
  - /blog?p=99999: 665 ms, Status 200
  
  Gegenprobe bei 60.000 Beiträgen, OFFSET 45.000:
  - aktuelle Abfrage 787,7 ms
  - Deferred Join (SELECT p.id … ORDER BY … LIMIT 9 OFFSET n als abgeleitete Tabelle, danach JOIN posts/users/categories) 14,6 ms
- **Nachstellung:** 60.000 Beiträge: /blog?p=2 37 ms, /blog?p=5000 618 ms, /blog?p=99999 820 ms (Status 200, letzte Seite). SQL mit OFFSET 45000: Originalabfrage 689 ms, Deferred Join (Unterabfrage nur mit id, danach JOIN) 13,8 ms.
- **Gegenprüfung:** ThemeRouter.php:740-751 verwendet SELECT p.* mit OFFSET, ohne Deferred Join, und klemmt ?p auf die letzte Seite. Zu beachten: Die eigenen Paginierungslinks des Themes setzen ?page (siehe Befund 15). Die tiefen Seiten erreicht man daher nur über ?p, also über Bots, Crawler, alte Links oder gezielte Aufrufe. Wer ?page in renderBlog nachrüstet, macht die teuren Seiten über die normalen Links erreichbar. Der Fix gehört deshalb zusammen mit Befund 15 umgesetzt.
- **Fix:** Die Listenabfrage auf einen Deferred Join umstellen: zuerst nur IDs über den Index, dann die Zeilen nachladen. Optional ab einer Seitentiefe Keyset-Paginierung (published_at < ?) verwenden. Das gleiche Muster in Kategorie-, Tag- und Autorenarchiv übernehmen.
- **Test:** core-performance: 50.000 Beiträge, /blog auf der letzten Seite. Budget: unter 50 ms SQL. (Suiten des Pakets: `core-performance`, `content-visibility`, `theme-contract`, `feeds-design`)

#### PERF-21 · Autorenarchiv bei Autor mit vielen Beiträgen 2,15–2,5 s: COUNT statt EXISTS, fehlender Index und Sortierung nach COALESCE

- **Schwere:** mittel · **Art:** Leistung · **Paket:** AP-436-04 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Routing/ThemeRouter.php:1237-1242 (resolveAuthorPageProfile: COUNT nur für > 0), :1152 (COUNT), :1171 (ORDER BY COALESCE(p.published_at, p.created_at) DESC); ebenso ORDER BY COALESCE in :981/:1043 (Tag), CMS/core/Services/FeedService.php:248; Indizes in SchemaManager (posts: idx_author, idx_status_published)
- **Ablauf:** Ein Request auf /author/&lt;name> führt drei Abfragen über alle Beiträge des Autors aus:
  1. COUNT, um zu prüfen, ob es Beiträge gibt.
  2. COUNT für die Paginierung.
  3. Die Liste mit Sortierung nach COALESCE. Die Sortierung nach einem Ausdruck kann keinen Index nutzen und erzwingt einen Filesort über alle Treffer.
  Bei Ein-Autor-Blogs, dem häufigen Fall, betrifft das alle Beiträge.
- **Beleg:** 60.000 Beiträge, alle von Autor 1:
  - /author/admin: 2.147 ms
  - /author/admin?page=2: 2.151 ms
  - ?page=4000: 2.517 ms
  - Einzelabfragen: COUNT :1240 707 ms, COUNT :1152 680 ms, Liste :1171 731 ms (Seite 4000: 1.212 ms)
  
  Gegenprobe:
  - EXISTS (SELECT 1 … LIMIT 1) statt COUNT: 0,1 ms
  - Liste mit ORDER BY p.published_at DESC: 0,5 ms statt 625,7 ms
  - COUNT mit zusätzlichem Index (author_id, status, has_locale_de, published_at): 11 ms statt 512 ms
  
  Feed-Neuaufbau (FeedService.php:248, COALESCE): 681 ms alle 5 Minuten.
- **Nachstellung:** 60.000 Beiträge, alle author_id=1: /author/admin 2,53 s und 2,08 s, ?page=2 1,94 s, ?page=4000 2,28 s. SQL: COUNT(*) für author_id=1 697 ms, SELECT 1 … LIMIT 1 1,0 ms.
- **Gegenprüfung:** Code wie beschrieben: zuerst COUNT (:1237-1242), dann ein zweites COUNT (:1151) und die Liste mit ORDER BY COALESCE(published_at, created_at) (:1171). Hinweis zum Fix: cms_post_publication_where lässt published_at IS NULL zu. Eine Sortierung nur nach published_at reiht deshalb Altbeiträge ohne published_at anders ein, das Befüllen per Migration ist Voraussetzung.
- **Fix:** 1. resolveAuthorPageProfile: SELECT 1 … LIMIT 1 statt COUNT.
  2. Sortierung auf p.published_at DESC, p.id DESC umstellen (wie renderBlog). published_at beim Veröffentlichen immer setzen bzw. per Migration aus created_at befüllen.
  3. Index (author_id, status, published_at) in SchemaManager ergänzen.
  4. Dasselbe für Tag-Archiv und Feed.
- **Test:** 10.000 Beiträge eines Autors seeden. Budget: /author/x unter 50 ms SQL. (Suiten des Pakets: `core-performance`, `content-visibility`, `theme-contract`, `feeds-design`)

#### PERF-22 · Seitensuche scannt alle Beiträge per LIKE über LONGTEXT: 0,75–2,25 s pro Suche bei 60.000 Beiträgen, Rate-Limit erlaubt Dauerlast

- **Schwere:** mittel · **Art:** Leistung · **Paket:** AP-436-14 · **Aufwand:** M
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Services/SiteSearchService.php:326-375 (searchTable: title/excerpt/content LIKE '%…%', ORDER BY COALESCE … LIMIT CANDIDATE_LIMIT=400 :47); CMS/core/Routing/ThemeRouter.php:33-34 (SEARCH_RATE_LIMIT=30/60 s), :192-211
- **Ablauf:** Jede Suche mit Begriffen führt für Beiträge (und Seiten) einen vollständigen Tabellenscan mit LIKE '%wort%' auf content aus. Ohne Treffer muss die ganze Tabelle gelesen werden. Der vorhandene TNT-Suchindex (SearchService) wird nur zusätzlich geprüft und ersetzt den Scan nicht. Das Rate-Limit gilt pro IP mit 30 Anfragen pro Minute.
- **Beleg:** 60.000 Beiträge:
  - /search?q=Technik: 825 ms wall (Beitragsabfrage 745 ms), Speicherspitze 172 MB
  - /search?q=zzqx (kein Treffer): 2.267 ms (Abfrage 2.250 ms)
  - 12 Suchen in Folge lieferten alle 200
  - 30 Suchen ohne Treffer pro Minute und IP ergeben etwa 67 s DB-Zeit pro Minute, eine IP hält also einen DB-Kern dauerhaft ausgelastet
  
  Zum Vergleich bei 500 Beiträgen: 48 ms, 14 MB.
- **Nachstellung:** 60.000 Beiträge: /search?q=Technik 200 in 0,82 s, /search?q=zzqx 200 in 2,00 s, /search?q=zzqy 2,04 s.
- **Gegenprüfung:** SiteSearchService.php:340-375 baut je Wort LIKE '%…%' über title, excerpt und content mit ORDER BY COALESCE … LIMIT 400. Ohne Treffer läuft ein vollständiger Scan. In AUDIT-4.3 ist der Punkt weder als erledigt noch als akzeptiert geführt.
- **Fix:** Kandidaten zuerst aus dem Suchindex (TNT, SearchService::search) oder aus einem FULLTEXT-Index auf title/excerpt/content holen und LIKE nur noch auf diese IDs anwenden (WHERE p.id IN (…)). Den LIKE-Vollscan nur als Rückfall verwenden, wenn der Index fehlt, und dann mit Zeitlimit (MAX_EXECUTION_TIME bzw. max_statement_time). Zusätzlich ein globales Limit für gleichzeitige Suchen setzen.
- **Test:** 50.000 Beiträge, Suche ohne Treffer. Budget: unter 100 ms SQL. (Suiten des Pakets: `core-performance`, `comments`, `csp-style-rewriter`, `editorjs-csp`, `functions`)

#### THEME-01 · Auszug zeigt rohes Editor.js-JSON und doppelt escapte Sonderzeichen

- **Schwere:** mittel (gemeldet: hoch) · **Art:** Fehler · **Paket:** AP-436-13 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/themes/cms-default/functions.php:1501-1513; CMS/themes/cms-default/home.php:182,245-247,300,323; CMS/themes/cms-default/partials/blog-list-cards.php:30-32; CMS/themes/cms-default/partials/blog-grid-cards.php:49-51; CMS/themes/cms-default/search.php:139,160
- **Ablauf:** Ein Beitrag oder eine Seite hat keinen Auszug. meridian_excerpt() wendet strip_tags auf das Editor.js-JSON an und gibt das JSON gekürzt und bereits escapt zurück. Die Aufrufer escapen ein zweites Mal. Auch gepflegte Auszüge mit & oder Anführungszeichen werden in home.php:182 doppelt escapt.
- **Beleg:** In Startseite, /blog und /search?q=Seite&type=pages steht der Text `{&amp;quot;time&amp;quot;:1733800000000,&amp;quot;blocks&amp;quot;:[…` sichtbar als Auszug. Der Auszug `Tom & Jerry "zitiert"` erscheint als `&amp;amp;`.
- **Nachstellung:** UPDATE cms_posts SET excerpt='' WHERE id=38 → /: art-excerpt zeigt `{&amp;quot;time&amp;quot;:1733800000000,&amp;quot;blocks…`. Mit excerpt='Tom & Jerry "zitiert"' zeigt der Hero-Auszug in home.php:182 `Tom &amp;amp; Jerry &amp;quot;zitiert&amp;quot;`, ebenso die Karten in home.php:300/323.
- **Gegenprüfung:** meridian_excerpt() (functions.php:1501-1513) macht strip_tags auf das Editor.js-JSON und gibt htmlspecialchars zurück. Die Aufrufer escapen ein zweites Mal: home.php:182/247/300/323, blog-list-cards.php:30, blog-grid-cards.php:49, search.php:160. Einen automatisch erzeugten Auszug gibt es im Core nicht. Es ist ein Darstellungsfehler ohne Sicherheitswirkung, deshalb mittel.
- **Fix:** meridian_excerpt soll reinen Text liefern, nicht escapen. Bei JSON mit blocks zuerst über EditorService::renderContent() rendern, dann strip_tags und html_entity_decode, dann kürzen. Escapen nur einmal beim Ausgeben. home-landing.php:472 gibt den Auszug ohne Escaping aus und muss dann escapen.
- **Test:** Unit-Test meridian_excerpt mit Editor.js-JSON und `&`. Snapshot von /blog ohne `&amp;quot;`. (Suiten des Pakets: `theme-contract`, `core-performance`, `newsletter-member`)

#### THEME-02 · /sitemap und /authors: Theme hat keine Vorlagen, Rückfall index.php erzeugt doppelten Seitenrahmen und falschen Inhalt

- **Schwere:** mittel (gemeldet: hoch) · **Art:** Fehler · **Paket:** AP-436-13 · **Aufwand:** M
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/themes/cms-default/index.php:12,220; CMS/core/Routing/ThemeRouter.php:1124-1132; CMS/core/ThemeManager.php:443-462; Suite `theme-contract` (run.php:89-92)
- **Ablauf:** Die Core-Routen /sitemap und /authors rufen render('sitemap') bzw. render('authors') auf. cms-default hat weder sitemap.php noch authors.php, also fällt ThemeManager auf index.php zurück. Er bindet Header und Footer selbst ein, index.php tut das ein zweites Mal per require_once. Der Header wird wegen _once nicht verdoppelt, der Footer schon. Ausgegeben wird eine Startseiten-Beitragsliste statt Sitemap oder Autorenverzeichnis, ohne h1, mit Titel = Seitenname und indexierbar.
- **Beleg:** Probe /sitemap und /en/sitemap: 2× `<footer class="site-footer">`, 2× `</main>`, 2× `</body></html>`, doppelte id="scrollTop", 0× `<h1`, `<meta name="robots" content="index,follow">`, Canonical /sitemap. /authors liefert dasselbe mit HTTP 200. Der Theme-Vertragstest sucht nur get_header()/get_footer() am Zeilenanfang und übersieht require_once.
- **Nachstellung:** /sitemap, /authors und /en/sitemap mit HTTP 200: je 2× &lt;footer class="site-footer">, 2× &lt;/main>, 2× &lt;/body>, 2× id="scrollTop", 0× &lt;h1, meta robots index,follow.
- **Gegenprüfung:** Das Theme hat weder sitemap.php noch authors.php. ThemeManager:443-462 fällt auf index.php zurück und bindet header und footer selbst ein. index.php:12/220 ruft zusätzlich require_once auf. Der Vertragstest (theme-contract/run.php:89-92) prüft nur get_header()/get_footer() und übersieht das. Es ist ein Struktur- und SEO-Fehler auf zwei Core-Routen, deshalb mittel statt hoch.
- **Fix:** sitemap.php (Seiten, Kategorien, Tags, Beiträge sprachbezogen) und authors.php (öffentliche Autorenprofile) im Theme anlegen. Aus index.php das require_once auf header.php und footer.php entfernen. Den Theme-Vertragstest auf require/include von header.php/footer.php erweitern und die Vorlagen prüfen, die die Core-Routen brauchen.
- **Test:** theme-contract erweitert. HTTP-Test: /sitemap und /authors haben genau ein `<footer`, ein `<h1`, keine doppelten IDs. (Suiten des Pakets: `theme-contract`, `core-performance`, `newsletter-member`)

#### THEME-03 · Skip-Link setzt den Fokus nicht in den Inhalt und ignoriert prefers-reduced-motion

- **Schwere:** mittel · **Art:** Fehler · **Paket:** AP-436-11 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/themes/cms-default/js/theme.js:332-343
- **Ablauf:** Ein Tastaturnutzer drückt Tab und dann Enter auf „Zum Inhalt springen“. Der Anker-Handler ruft preventDefault() auf und scrollt nur per scrollTo({behavior:'smooth'}). Er verschiebt den Fokus nicht nach #main-content und setzt keinen Hash. Der nächste Tab landet wieder im Header. Das verletzt WCAG 2.4.1. Bei reduzierter Bewegung wird trotzdem weich gescrollt, denn CSS scroll-behavior wirkt nicht auf ein explizites JS-behavior.
- **Beleg:** Playwright-Probe: Nach Enter auf dem Skip-Link ist activeElement weiter A.skip-link, location.hash ist leer, der nächste Tab geht auf A.site-logo. Mit reducedMotion:'reduce' wird scrollTo mit {"top":11,"behavior":"smooth"} aufgerufen.
- **Nachstellung:** Playwright mit reducedMotion 'reduce' auf /blog: Tab, dann Enter auf dem Skip-Link. activeElement bleibt A.skip-link, hash ist '', scrollTo-Aufruf {"top":11,"behavior":"smooth"}. Der nächste Tab geht auf A.site-logo.
- **Gegenprüfung:** theme.js:332-343: preventDefault, scrollTo mit behavior 'smooth' fest, kein focus(), kein Hash. Kein anderes Skript im Core behandelt .skip-link. Außerdem ist siteHeader null (#site-header fehlt), daher fester Offset 80.
- **Fix:** Im Handler target.focus({preventScroll:true}) aufrufen (main hat tabindex=-1) und history.replaceState den Hash setzen lassen. behavior nur 'smooth' setzen, wenn matchMedia('(prefers-reduced-motion: reduce)') nicht zutrifft, wie bei scroll-top in theme.js:266.
- **Test:** Playwright: Tab, Enter auf dem Skip-Link, dann Tab. Der Fokus liegt im main. (Suiten des Pakets: `theme-contract`)

#### THEME-04 · Escape-Taste reißt den Fokus aus jedem Formular in den Header-Suchknopf

- **Schwere:** mittel · **Art:** Fehler · **Paket:** AP-436-11 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/themes/cms-default/js/theme.js:97-102,193-201
- **Ablauf:** Ein Besucher schreibt einen Kommentar und drückt Escape, etwa um Autovervollständigung zu schließen. Der globale keydown-Handler ruft closeSearch() auf. Mit restoreFocus=true ruft das immer searchToggle.focus() auf, auch wenn die Suche gar nicht offen war. Der Fokus springt in den Header, die Seite scrollt. Das verletzt WCAG 3.2.1 und 2.4.3.
- **Beleg:** Playwright-Probe auf /blog/beitrag-39: Fokus in textarea[name=comment], dann Escape. activeElement ist BUTTON#searchToggle, scrollY wechselt.
- **Nachstellung:** Playwright /blog/beitrag-39: textarea[name=comment] fokussieren, Escape drücken → activeElement ist BUTTON#searchToggle.
- **Gegenprüfung:** Der globale keydown-Handler in theme.js:97-102 ruft closeSearch() ohne Prüfung auf is-open auf. closeSearch(restoreFocus=true) fokussiert immer searchToggle (theme.js:193-201). Den Scrollsprung konnte ich nicht reproduzieren, weil der Header fixiert ist. Der Fokusverlust ist reproduzierbar.
- **Fix:** closeSearch() und closeMobileNav() nur ausführen und den Fokus nur zurückgeben, wenn headerSearch bzw. mobileNavPanel die Klasse is-open trägt.
- **Test:** Playwright: Escape im Kommentarfeld lässt den Fokus im Feld. (Suiten des Pakets: `theme-contract`)

#### THEME-05 · Kommentarformular: Beschriftungen nicht mit den Feldern verknüpft

- **Schwere:** mittel · **Art:** Best Practice · **Paket:** AP-436-11 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/themes/cms-default/blog-single.php:367-369
- **Ablauf:** Die Felder Name, E-Mail und Kommentar stehen als Geschwister neben einem &lt;label> ohne for und id. Screenreader nennen nur den Platzhalter, der beim Tippen verschwindet. Die Pflichtmarkierung * wird nicht angesagt. Das verletzt WCAG 1.3.1 und 3.3.2.
- **Beleg:** Probe: Für input[name=author], input[name=email] und textarea[name=comment] ist labels.length 0. axe meldet keinen Fehler, weil der Platzhalter als Name zählt.
- **Nachstellung:** Playwright /blog/beitrag-39: input[name=author], input[name=email] und textarea[name=comment] haben je labels.length 0, kein aria-label und keine id.
- **Gegenprüfung:** blog-single.php:367-369: Das &lt;label> hat weder for noch id, und das Feld steht als Geschwister daneben, nicht darin.
- **Fix:** Je Feld eine eindeutige id vergeben (z. B. comment-author-&lt;postId>) und &lt;label for> setzen oder das Feld in das Label schachteln. Bei Pflichtfeldern aria-required bzw. required behalten.
- **Test:** Playwright: Alle sichtbaren Formularfelder auf Beitragsseiten haben labels.length ≥ 1. (Suiten des Pakets: `theme-contract`)

#### THEME-07 · Leerer Wortmarken-Text: Logo ohne sichtbaren Namen und mit leerem Accessible Name

- **Schwere:** mittel · **Art:** Fehler · **Paket:** AP-436-13 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/themes/cms-default/header.php:23,123-127; CMS/themes/cms-default/footer.php:14,83-84; CMS/themes/cms-default/theme.json:81-84; CMS/core/Services/ThemeCustomizer.php:400-415
- **Ablauf:** Auf einer frischen Installation ist kein Logo hinterlegt. meridian_setting('header','logo_text', SITE_NAME) bekommt von ThemeCustomizer::get den theme.json-Default "" vor dem Fallback des Aufrufers, also greift SITE_NAME nie.
- **Beleg:** HTML: `<span class="logo-word"></span>`, `aria-label=" – Startseite"` im Header und `<span class="lw"></span>` im Footer. Der Nächste-Tab-Fokus liegt auf A.site-logo mit leerem Text (Probe).
- **Nachstellung:** Frische Installation, Playwright: a.site-logo hat aria-label " – Startseite" und leeren Text.
- **Gegenprüfung:** Der Default von logo_text in theme.json:81-84 ist "". ThemeCustomizer::get liefert ihn vor dem Fallback SITE_NAME des Aufrufers (header.php:23, footer.php:14).
- **Fix:** Im Theme `$logoText = trim(...) ?: SITE_NAME` (Header und Footer). Alternativ den theme.json-Default weglassen, damit der Fallback greift.
- **Test:** Frische Installation: .logo-word ist nicht leer, aria-label beginnt mit dem Seitennamen. (Suiten des Pakets: `theme-contract`, `core-performance`, `newsletter-member`)

#### THEME-08 · Formularrahmen unter 3:1 (WCAG 1.4.11); Laufzeit-CSS überschreibt --rule-heavy mit --rule

- **Schwere:** mittel · **Art:** Best Practice · **Paket:** AP-436-11 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/themes/cms-default/functions.php:487; CMS/themes/cms-default/style.css:29,1360,2107,2215
- **Ablauf:** Eingabefelder (.form-field input, .form-control, Kommentar, Suche) sind nur über einen 1-px-Rahmen in var(--rule-heavy) erkennbar. outputCustomStyles setzt --rule-heavy auf den Wert von --rule (#e2e0d8).
- **Beleg:** Ausgeliefertes CSS: `--rule-heavy: #e2e0d8;`. Kontrast #e2e0d8 auf #fff ist 1,32:1, auf #f7f6f2 1,22:1. Selbst der style.css-Wert #c8c6bc erreicht nur 1,71:1. Gefordert sind 3:1.
- **Nachstellung:** Playwright /blog: computed border-top-color des Sidebar-Suchfelds ist rgb(226,224,216), --rule-heavy ist #e2e0d8, Hintergrund #fff. Rechnerisch 1,32:1 (Soll 3:1).
- **Gegenprüfung:** functions.php:487 gibt --rule-heavy mit dem Wert von $rule aus. Formularfelder (.form-control, .form-field input, Kommentar) erkennt man nur am 1-px-Rahmen in var(--rule-heavy). Der Feldhintergrund #fff hebt sich vom Seitengrund #f7f6f2 kaum ab (≈1,07:1). Der Changelog-Eintrag von Theme 1.1.1 zu WCAG 1.4.11 betrifft die Fokusrahmen, nicht den Ruhezustand.
- **Fix:** Eigenen Customizer-Wert für --rule-heavy (bzw. --input-border) einführen und nicht mit $rule überschreiben. Den Standard für Eingaberahmen auf mindestens 3:1 setzen, etwa #8a887f (≈3,5:1 auf #fff).
- **Test:** axe bzw. ein Kontrastskript misst den Rahmen von input.form-control gegen den Hintergrund ≥ 3:1. (Suiten des Pakets: `theme-contract`)

#### THEME-15 · LCP-Bilder (Beitrags-Hero, Startseiten-Hero) ohne srcset/sizes; Alt-Text = Titel

- **Schwere:** mittel (gemeldet: niedrig) · **Art:** Leistung · **Paket:** AP-436-13 · **Aufwand:** S
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Einstufung:** Schwere aus Duplikat übernommen (niedrig → mittel).
- **Fundstelle:** CMS/themes/cms-default/blog-single.php:190-203; CMS/themes/cms-default/home.php:144-166
- **Ablauf:** Die Listen-Partials nutzen meridian_get_responsive_picture_sources mit srcset. Die größten Bilder der Seite laden dagegen immer in voller Breite (1600 px), auch auf Mobilgeräten. Der Alt-Text wiederholt den direkt daneben stehenden Titel.
- **Beleg:** Code: Es wird nur meridian_get_picture_sources verwendet, ohne srcset- und sizes-Attribut. Die Listen nutzen …responsive… (blog-list-cards.php:38).
- **Nachstellung:** Code-Beleg: &lt;img src=…> und &lt;source srcset="…"> mit nur einer Kandidaten-URL, kein sizes.
- **Gegenprüfung:** blog-single.php:190-203 und home.php:144-166 nutzen meridian_get_picture_sources (1600×900) ohne srcset und sizes. Die Listen nutzen meridian_get_responsive_picture_sources. alt ist der Titel. Den Leistungsgewinn habe ich nicht gemessen.
- **Zusammengeführt:** GAP-PERF#6 „Hero-Bild in Beitrag, Startseite und Seite ohne srcset: mobil wird das 821-KB-Original statt der 235-KB-Variante geladen“ (mittel)
- **Fix:** Hero in `blog-single.php`, `home.php` und `page.php` über `meridian_get_responsive_picture_sources` mit `sizes` (Containerbreite, mobil `100vw`), `width`/`height` und `fetchpriority=high`. Alt-Text aus der Medienbibliothek, bei dekorativen Bildern `alt=""` statt Titel.
- **Test:** (Suiten des Pakets: `theme-contract`, `core-performance`, `newsletter-member`)

#### AIHUB-01 · Importer „Nur Tabellen löschen“ entfernt auch alle Hub-Sites und setzt AUTO_INCREMENT zurück

- **Schwere:** mittel · **Art:** Fehler · **Paket:** AP-436-16 · **Aufwand:** klein
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/plugins/cms-importer/includes/trait-admin-cleanup.php:396-424 (DELETE FROM site_tables :419, reset_auto_increment :420/:654); Hinweistext CMS/plugins/cms-importer/admin/page.php:72-76
- **Ablauf:** Admin klickt im Importer „Nur Tabellen löschen“ → cleanup_tables_entries löscht ohne Filter jede Zeile in site_tables (auch content_mode=hub, also Hub-Sites samt Domains, sowie nicht importierte, manuell angelegte Tabellen) und setzt den Zähler unabhängig von $resetSequences auf 1 → neue Tabellen erhalten wieder IDs 1, 2, … und bestehende Shortcodes [site-table id=N]/[hub-site id=N] in Beiträgen zeigen danach auf fremde Inhalte.
- **Beleg:** Code: `$db->execute("DELETE FROM {$p}site_tables"); $this->reset_auto_increment($db, $p . 'site_tables');` ohne WHERE und ohne Prüfung von $resetSequences; Bestätigungsdialog spricht nur von „alle Tabellen“, Hub-Sites werden nicht erwähnt.
- **Nachstellung:** Code: trait-admin-cleanup.php:417-421 (`if has_table … DELETE FROM site_tables; reset_auto_increment(site_tables)`), dazu :440-447 (bei $resetSequences wird nur import_items zurückgesetzt). Laufzeit: eine Hub-Site und eine Tabelle anlegen, Aktion cleanup_tables auslösen. Danach ist COUNT(site_tables WHERE content_mode=hub) = 0, und die nächste neue Tabelle erhält id=1.
- **Gegenprüfung:** Stand c67fe11c2: In CMS/plugins/cms-importer/includes/trait-admin-cleanup.php:419 steht `DELETE FROM {$p}site_tables` ohne WHERE. Damit werden auch Zeilen mit settings_json.content_mode='hub' gelöscht (Hub-Sites liegen laut SiteTableRepository.php:64/84 und KLARSTELLUNGEN.md:47 in derselben Tabelle), außerdem Tabellen im Papierkorb und manuell angelegte Tabellen. :420 ruft reset_auto_increment ohne $resetSequences auf. Die anderen cleanup_*-Varianten setzen den Zähler nur über buildSequenceResetNotice bei gewählter Option zurück, und das auch nur für import_items. Der Dialogtext in admin/page.php:72-76 spricht nur von „alle Tabellen“. HUBSITES.md sagt ausdrücklich: „Hub-Sites erscheinen nicht in der Tabellenliste“. Den Verlust der Hub-Sites samt Domains erwartet der Admin also nicht. Die Aktion ist auf Admins beschränkt und als destruktiv markiert, daher bleibt die Schwere bei mittel.
- **Fix:** Nur importierte Tabellen löschen (IDs aus import_items target_type='site_table') oder mindestens content_mode='hub' ausschließen; AUTO_INCREMENT nur bei ausdrücklich gewählter Option zurücksetzen; Dialogtext um Hub-Sites ergänzen.
- **Test:** Tabelle + Hub-Site anlegen, Shortcode in Beitrag, Bereinigung ausführen → Hub-Site muss bleiben, neue Tabelle darf alte ID nicht wiederverwenden. (Suiten des Pakets: `importer-steps`, `csv-imports`)

#### AIHUB-02 · Content-Exchange „überschreiben“ löscht die Domains der bestehenden Hub-Site

- **Schwere:** mittel · **Art:** Fehler · **Paket:** AP-436-09 · **Aufwand:** klein
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Services/Exchange/HubSiteExchangeProvider.php:118-151 (hub_domains = [] :129, update :151); Leerung ungültiger JSON-Felder :133-146
- **Ablauf:** Hub-Site „mein-hub“ ist live unter hub.example.de → Admin importiert Exchange-Paket mit gleicher Hub-Site, Strategie overwrite → settings_json des Ziels wird komplett ersetzt, hub_domains auf [] gesetzt → die Produktivdomain liefert die Hub-Site nicht mehr, Meldung nennt nur die nicht übernommenen Domains des Pakets.
- **Beleg:** Laufzeitprobe: vorher settings hub_domains ["hub.example.de"], isHubDomain=true; nach import(STRATEGY_OVERWRITE) Status updated, Meldung „Domains nicht übernommen: staging.example.de“, settings hub_domains []. Zusätzlich setzt $jsonField bei ungültigem columns_json/rows_json NULL und überschreibt damit vorhandene Daten.
- **Nachstellung:** Code: HubSiteExchangeProvider.php:117-120 (Konflikt + overwrite → targetId=existing), :128-129 (Domains geleert), :141-151 (update mit neuem settings_json). Probe: Hub-Site mit hub_domains ["hub.example.de"] anlegen und ein Paket mit gleicher table_slug per import() und STRATEGY_OVERWRITE einspielen. Danach liefert SiteTableService::isHubDomain('hub.example.de') false.
- **Gegenprüfung:** HubSiteExchangeProvider.php:127-129 dekodiert settings_json aus dem Paket und setzt immer `$settings['hub_domains'] = []`. Bei STRATEGY_OVERWRITE ersetzt :150-151 per update() das komplette settings_json der bestehenden Zeile. Die Domains des Ziels gehen damit verloren. CONTENT-EXCHANGE.md:54 dokumentiert nur, dass die Domains aus dem Paket nicht übernommen werden, nicht dass das Ziel seine Domains verliert. Die Meldung (:166-168) nennt nur die Paketdomains. Der Closure $jsonField (:133-139) liefert bei ungültigem oder fehlendem columns_json/rows_json NULL und überschreibt damit vorhandene Daten. Das trifft nur bei manipulierten oder defekten Paketen zu, die Ursache liegt aber im Code.
- **Fix:** Beim Überschreiben die hub_domains (und andere installationsspezifische Schlüssel) des Ziels beibehalten; ungültige JSON-Felder als Fehler/Überspringen behandeln statt NULL zu schreiben.
- **Test:** Exchange-Test: bestehende Hub-Site mit Domain, Import overwrite → Domain bleibt erhalten; Paket mit kaputtem rows_json → Ziel unverändert, Status failed/skipped. (Suiten des Pakets: `member-area`, `content-visibility`, `security`)

#### PRIV-01 · Rohe PHP-Session-ID angemeldeter Benutzer wird in page_views und core_web_vitals gespeichert und erlaubt die Übernahme der Sitzung

- **Schwere:** mittel · **Art:** Sicherheit · **Paket:** AP-436-10 · **Aufwand:** klein (2 Stellen + Migration)
- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Fundstelle:** CMS/core/Services/TrackingService.php:104 (session_id()), CMS/core/Services/CoreWebVitalsService.php:135, :142; Gegenstück CMS/core/Auth.php:214-247 (Registry speichert nur sha256)
- **Ablauf:** Ein Mitglied oder Admin stimmt Analytics zu, meldet sich an und ruft eine Frontend-Seite auf. ThemeManager::trackPageView ruft TrackingService::trackPageView mit user_id auf, und in page_views.session_id landet der unveränderte Wert von session_id(). Dasselbe passiert in core_web_vitals.session_id über den Beacon. Eine periodische Rotation der Session-ID gibt es nicht, die ID wechselt nur beim Login (Security.php:354-358, Auth.php:159/284). Wer die Tabelle lesen kann (DB-Dump, Sicherung, SQL-Lesezugriff), übernimmt die laufende Sitzung.
- **Beleg:** Laufzeit: nach Login von member5 und Aufruf von /blog/beitrag-3 enthielt cms_page_views die Zeile user_id=5, session_id=1854c51539bc15870b48cf2432cb830e. Dieser Wert ist identisch mit dem PHPSESSID-Cookie. curl mit Cookie PHPSESSID=&lt;Wert aus page_views> auf /member/profile ergab HTTP 200 mit member5@example.test im HTML. Die Sitzungsregistry hält dagegen ausdrücklich nur hash('sha256', session_id) (Auth.php, Kommentar „nie die ID selbst“).
- **Nachstellung:** Code-Review: TrackingService.php:104, CoreWebVitalsService.php:135/142, Auth.php:126-128 (fehlendes Gerätecookie wird nur neu gebunden), Auth.php:213-215. Eine erneute Laufzeitprüfung war nicht nötig, weil session_id() per Definition dem Cookie-Wert entspricht.
- **Gegenprüfung:** Code bei c67fe11c2 belegt es: TrackingService.php:104 schreibt 'session_id' => session_id() und CoreWebVitalsService.php:135/142 übernimmt session_id() unverändert. Das ist der PHPSESSID-Wert. Die Registry dagegen speichert nur einen Hash (Auth.php:213-215, Kommentar „nie die ID selbst“). Ein Gegenargument greift nicht: Die Gerätebindung wird nicht erzwungen. Fehlt das Gerätecookie, bindet Auth.php:126-128 die Sitzung einfach neu, statt sie abzuweisen. Es gibt weder eine IP- noch eine UA-Bindung. Die Session-ID wechselt nur beim Login, bei einem Rollenwechsel (Auth.php:156-159) und bei der Erstinitialisierung (Security.php:354-358). Periodisch rotiert sie nicht. Eine Mitgliedssitzung läuft bis zu 30 Tage. Damit genügt der Wert aus page_views oder core_web_vitals, etwa aus einem DB-Dump oder einer Sicherung, zur Übernahme der Sitzung. Die Statistik nutzt nur COUNT(DISTINCT session_id) (AnalyticsService.php:96-101, TrackingService.php:234). Mit HMAC-Werten funktioniert sie also unverändert. Die Schwere mittel passt, weil Lesezugriff auf DB oder Backup nötig ist.
- **Fix:** In TrackingService und CoreWebVitalsService statt session_id() einen nicht umkehrbaren Besucher-Schlüssel speichern, z. B. hash_hmac('sha256', session_id(), &lt;Server-Geheimnis>) gekürzt auf 32 Zeichen. Bestandsdaten per Migration hashen oder leeren. Die Statistik nutzt nur COUNT(DISTINCT session_id) (AnalyticsService.php:96-101, TrackingService.php:234/266) und funktioniert mit Hashes unverändert.
- **Test:** Nach Login und Seitenaufruf darf page_views.session_id nicht dem PHPSESSID-Cookie entsprechen. Ein Aufruf von /member/profile mit dem gespeicherten Wert als Cookie liefert eine Weiterleitung zum Login. (Suiten des Pakets: `analytics-consent`, `member-area`, `security`, `cli`, `invoices`)

### 4. Befunde „niedrig“ und Hinweise

Fundstellen beziehen sich auf `c67fe11c2`. Ablauf, Beleg und Gegenprüfung dieser Befunde sind wie in Abschnitt 3 erhoben; die Tabelle nennt Fundstelle, Kurzbeschreibung und Fix. Die Spalte *Paket* verweist auf Abschnitt 5.

#### 4.1 AUTH

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| AUTH-02 | niedrig | Verweis/Doku | CMS/core/Auth.php:126-127; DOC/core/SECURITY.md:54; Changelog.md (2.6.x, Abschnitt Geräte-Cookie) | Geräte-Cookie cms_device wird nie durchgesetzt, Doku verspricht Schutz vor Session-Diebstahl | Entweder durchsetzen (fehlt/passt nicht -> forceExpireSession, außer direkt nach Login) oder Doku und Changelog-Verweis korrigieren (reines Hilfscookie für Lazy Sessions, kein Diebstahlschutz). | AP-436-01 | umgesetzt mit 4.3.6 |
| AUTH-03 | Hinweis | Fehler | CMS/core/Auth/Passkey/WebAuthnAdapter.php:304 (storeCredential), :159-169 (processRegistration) | Passkey-Registrierung meldet Erfolg, auch wenn das Speichern fehlschlägt (gemeldet „niedrig“) | Rückgabe prüfen: `if ($db->insert(...) === false) { throw new \RuntimeException('Passkey konnte nicht gespeichert werden.'); }`; zugleich im Catch-Block keine Roh-Exception-Texte ($e->getMessage(), Zeilen 173/175) an den Nutzer geben, sondern loggen und feste Meldung zeigen. | AP-436-01 | umgesetzt mit 4.3.6 |
| AUTH-04 | niedrig | Umgehung/Einschleusen | CMS/core/Security.php:672 (checkDbRateLimit), :776 (recordDbRateLimitAttempt); Aufrufer Auth::login, AuthManager (passkey_login, mfa_verify-IP), CmsAuthPageService (forgot_password, reset), register, reauth, sso_callback | Rate-Limits der Anmeldung zählen je volle IPv6-Adresse, kein /64-Bündel | Für IPv6 den Rate-Limit-Schlüssel auf das /64-Präfix normalisieren (gemeinsame Hilfsfunktion mit IpHash), IPv4 unverändert. | AP-436-17 | umgesetzt mit 4.3.6 |
| AUTH-05 | Hinweis | Best Practice | member/includes/class-member-controller.php:1865 (setzen), :1771-1783 (prüfen) | Registrierungs-Challenge für Passkeys ohne Ablaufzeit | Zeitstempel mitschreiben und wie beim Login nach 5 Minuten verwerfen. | AP-436-01 | umgesetzt mit 4.3.6 |

#### 4.2 ACCESS

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| ACCESS-02 | niedrig | Sicherheit | CMS/core/Routing/ThemeRouter.php:105 und :681-688, CMS/core/Services/SiteTable/SiteTableRepository.php:32-46 (getTableById), CMS/core/Services/SiteTable/SiteTableTableRenderer.php:166-221, Standard allow_export_csv=true in SiteTableTemplateRegistry.php:19 und TablesModule.php:50 | Site-Table-Export prüft nicht, ob die Tabelle öffentlich eingebunden ist: anonyme Abfrage per ID-Enumeration (wirksam, sobald der Export repariert ist) | Export nur erlauben, wenn die Tabelle in mindestens einem öffentlich sichtbaren Inhalt eingebunden ist (Abgleich der Shortcode- und Block-Verwendung mit cms_post_publication_where bzw. status='published') oder der Betrachter manage_site_tables besitzt. Alternativ den Export per HMAC über die Tabellen-ID signieren und den Link nur beim Rendern in öffentlichem Kontext ausgeben. Den Standard für allow_export_csv auf false setzen. | AP-436-09 | umgesetzt mit 4.3.6 |
| ACCESS-03 | niedrig | Umgehung/Einschleusen | CMS/core/Services/MemberService.php:369-392 (resolveMessageRecipientId), CMS/member/includes/class-member-controller.php:1514-1531, CMS/core/Services/MessageService.php (send, Gesprächsliste mit recipient_display_name/recipient_name) | Nachrichtenempfänger per E-Mail-Adresse oder fortlaufender ID: E-Mail-Existenz-Orakel und Zuordnung E-Mail → Anzeige-/Benutzername trotz privater Profile | Empfänger nur über Benutzernamen oder eine Auswahl aus Konten auflösen, die Nachrichten erlauben, nicht über E-Mail-Adresse und nicht über die rohe ID aus Freitext. Konten mit profile_visibility=private nur nach vorherigem Kontakt anschreibbar machen. Die Rückmeldung für unbekannte und für gesperrte Empfänger angleichen, z. B. immer „gesendet, sofern der Empfänger existiert“, und unzustellbare Nachrichten verwerfen. Optional ein eigenes Tageslimit für neue Empfänger. | AP-436-09 | umgesetzt mit 4.3.6 |
| ACCESS-04 | niedrig | Funktion | CMS/core/Services/MessageService.php:122-134 (getThread ohne markAsRead), :95-113 (getMessage, einziger Aufrufer von markAsRead, wird nirgends verwendet), CMS/member/messages.php:22-23, CMS/member/includes/class-member-controller.php:629 und :1895-1897 | Mitglieder-Nachrichten werden nie als gelesen markiert: Zähler „ungelesene Nachrichten“ wächst dauerhaft | In der Thread-Ansicht (MemberController::getThread oder MessageService::getThread) für die angezeigten Nachrichten mit recipient_id = aktueller Nutzer gesammelt `UPDATE … SET is_read=1, read_at=NOW() WHERE (id=? OR parent_id=?) AND recipient_id=? AND is_read=0` ausführen. Ungenutztes getMessage entfernen oder verwenden. | AP-436-09 | umgesetzt mit 4.3.6 |
| ACCESS-05 | niedrig | Sicherheit | CMS/core/Api.php:92-117 (handlePages, sendResponse($page)), CMS/core/PageManager.php:261-273 (getPageBySlug, SELECT *) | /api/v1/pages/&lt;slug> liefert angemeldeten Mitgliedern die volle Datenbankzeile inklusive interner Spalten | In handlePages für Nutzer ohne manage_pages dieselbe Spaltenliste ausgeben wie PageManager::search, als gemeinsame Konstante. Am besten eine eigene Abfrage getPublicPageBySlug() mit expliziter Spaltenliste. | AP-436-09 | umgesetzt mit 4.3.6 |
| ACCESS-06 | Hinweis | Best Practice | CMS/admin/invoices.php:14, :25, :111-136 | Delegierte Fähigkeit invoices.view erlaubt Schreibaktionen (Rechnung anlegen, stornieren, neu senden, Rechnungseinstellungen ändern) | Eigene Fähigkeiten einführen, z. B. invoices.manage für create/cancel/resend und invoices.settings oder manage_settings für settings, und im post_handler je Aktion prüfen. Alternativ invoices.view umbenennen und die Doku (INVOICES.md, RBAC.md) um Neuanlage und Einstellungen ergänzen. | AP-436-02 | umgesetzt mit 4.3.6 |
| ACCESS-07 | Hinweis | Umgehung/Einschleusen | CMS/orders.php:154-160 (cms_mail an $to), :373 (checkDbRateLimit 5/3600 je IP), :416 (customer_name) | Bestellbestätigung geht an jede eingegebene Adresse mit frei wählbarem Kundennamen (Mail-Relais in kleinem Umfang) | Bestätigungsmail für Gäste nur nach Double-Opt-in senden oder den Kundennamen nicht in den Mailtext übernehmen bzw. auf Buchstaben, Leerzeichen und Bindestrich begrenzen und kürzen. Zusätzlich ein Limit je Empfängeradresse (z. B. 3 je Tag). | AP-436-02 | umgesetzt mit 4.3.6 |

#### 4.3 XSS

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| XSS-01 | niedrig | Sicherheit | CMS/core/Services/EditorJs/EditorJsHtmlSanitizer.php:153-184 (sanitizeFragment, loadHTML/saveHTML über die alte \DOMDocument-API); Einbau u. a. core/Services/EditorJs/EditorJsContentNormalizer.php:86,201 und member/includes/class-member-controller.php:1356-1366 | EditorJsHtmlSanitizer nicht idempotent: Rohtext-Elemente (xmp/noembed/noframes/title/plaintext) schleusen auf libxml ≥ 2.14 roh-unescapte Markup-Payloads durch und werden so gespeichert | Sanitizer auf den HTML5-Parser Dom\HTMLDocument umstellen (wie bereits in LinkRelPolicy::transformAnchors), der Rohtext-Elemente spec-konform parst und beim Serialisieren Textknoten korrekt escaped; alternativ xmp/noembed/noframes/noscript/title/plaintext/textarea vor dem Parsen wie BLOCKED_TAGS verwerfen UND Textknoten beim Serialisieren hart escapen. Idempotenz herstellen (sanitize(sanitize(x)) == sanitize(x)). Regressionstest in Suite editorjs-blocks/community-xss, der GEGEN beide libxml-Stände läuft (2.9.x und ≥2.15) und für die genannten Rohtext-Hüllen leere bzw. escapte Ausgabe erzwingt; zusätzlich Idempotenz-Assertion. | AP-436-20 | umgesetzt mit 4.3.6 |

#### 4.4 INJECT

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| INJECT-02 | niedrig | Fehler | CMS/core/Services/SystemService.php:656-664 (getCmsTableMaintenanceTargets → repairTables/optimizeTables); :147-153 (Tabellenzählung); CMS/admin/modules/seo/PerformanceModule.php:1095-1099 (Tabellenmetriken und Wartungsvorschau) | Tabellenwartung (OPTIMIZE/REPAIR) und Tabellenzählung erfassen fremde Tabellen, weil `_` im Präfix ein LIKE-Platzhalter ist | Präfix escapen: `str_replace(['\\','_','%'], ['\\\\','\\_','\\%'], $prefix) . '%'`. Am besten zusätzlich in PHP mit `str_starts_with($row['table_name'], $prefix)` filtern; das bleibt auch unter NO_BACKSLASH_ESCAPES korrekt. | AP-436-06 | umgesetzt mit 4.3.6 |
| INJECT-03 | Hinweis | Best Practice | CMS/core/Services/StatusService.php:415-425 (repairDatabaseLocked: SHOW TABLES, `CHECK TABLE `{$table_name}``, `REPAIR TABLE …`); :463-471 (cleanupOverheadLocked: alle Tabellen mit data_free>0, `OPTIMIZE TABLE `{$table->table_name}``) | StatusService::repairDatabase()/cleanupOverhead() bearbeiten alle Tabellen der Datenbank und setzen Namen ungeescapt in Backticks | Methoden auf SystemService::repairTables()/optimizeTables() umleiten oder entfernen. Falls sie bleiben: auf Tabellen mit dem eigenen Präfix filtern und Bezeichner mit verdoppelten Backticks quoten. | AP-436-06 | umgesetzt mit 4.3.6 |
| INJECT-04 | Hinweis | Best Practice | CMS/includes/functions/options-runtime.php:376 (cms_escape_like) und alle `LIKE ?`-Aufrufer ohne ESCAPE-Klausel | cms_escape_like() setzt das Standard-Escape `\` voraus und wirkt unter sql_mode NO_BACKSLASH_ESCAPES nicht | In cms_escape_like ein eigenes Escape-Zeichen verwenden (z. B. `!`) und `ESCAPE '!'` in den Abfragen ergänzen, oder beim Verbindungsaufbau den sql_mode ohne NO_BACKSLASH_ESCAPES setzen. | AP-436-06 | umgesetzt mit 4.3.6 |
| INJECT-05 | Hinweis | Umgehung/Einschleusen | CMS/core/Services/EditorJs/EditorJsRequestGuard.php (keine Ratenbegrenzung); CMS/core/Services/EditorJs/EditorJsRemoteMediaService.php (fetch_link) | fetch_link (Link-Vorschau) für Mitglieder ohne Ratenbegrenzung | Security::checkDbRateLimit pro Nutzer-ID für fetch_link/fetch_image ergänzen (z. B. 30/10 min). | AP-436-08 | umgesetzt mit 4.3.6 |

#### 4.5 FILES

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| FILES-02 | niedrig | Fehler | CMS/core/Services/BackupService.php:1676-1690 (rename live → rollback, staging → live), :1735 (removeDirectory rollback); Kommentar in addDirectoryToZip :624ff. | Restore ersetzt symlinkte uploads/, themes/ oder plugins/ durch lokale Ordner und trennt den externen Speicher ab | In restoreFilesArchive vor dem Tausch is_link($livePath) prüfen. Bei einem Symlink nicht umbenennen, sondern den Inhalt im Linkziel ersetzen: Staging-Ordner neben realpath(Ziel) anlegen und dort tauschen. Alternativ den Restore für diesen Ordner mit klarer Meldung ablehnen. Das Verhalten in DOC/admin/system-settings/BACKUP.md beschreiben. | AP-436-06 | umgesetzt mit 4.3.6 |
| FILES-03 | niedrig | Umgehung/Einschleusen | CMS/core/Services/MediaService.php:1026-1074 (syncUploadsProtection), Aufruf im Konstruktor :120-121; mitgelieferte Fassung CMS/uploads/.htaccess:1-14 | Erzeugte uploads/.htaccess überschreibt die mitgelieferte, strengere Fassung: Groß-/Kleinschreibung, versteckte Dateien und MultiViews ungeschützt | Die erzeugte Vorlage an CMS/uploads/.htaccess angleichen: `Options -Indexes -MultiViews`, FilesMatch mit (?i), Regel für versteckte Dateien `^\.`, Ausweichregel mit IfModule !mod_authz_core.c. Bei Bildmustern ebenfalls (?i). | AP-436-08 | umgesetzt mit 4.3.6 |
| FILES-04 | niedrig | Leistung | CMS/core/Services/MediaService.php:120-121 (Konstruktor), :1026-1074, :2321ff. (writeFileAtomically) | MediaService schreibt uploads/.htaccess bei jeder Instanziierung neu | Nur schreiben, wenn sich der Inhalt unterscheidet (vorher hash_equals mit file_get_contents), und den Aufruf aus dem Konstruktor in das Speichern der Medien-Einstellungen bzw. in Installation/Update verlegen. Beim Abschalten des Schutzes die mitgelieferte Datei nicht löschen, sondern nur die erzeugten Header-Regeln entfernen. | AP-436-08 | umgesetzt mit 4.3.6 |
| FILES-05 | niedrig | Umgehung/Einschleusen | CMS/core/Services/EditorJs/EditorJsMediaService.php:49-58; CMS/core/Services/EditorJs/EditorJsUploadService.php:116-133; Kontingent nur in CMS/core/Services/FileUploadService.php:126-149 | Editor.js-Uploads von Mitgliedern umgehen das Upload-Kontingent | Im Mitglieder-Zweig von EditorJsMediaService vor storeUploadedFile denselben Ablauf wie in FileUploadService verwenden: MemberUploadQuota::lock(userId), belegte Bytes von member/user-&lt;id> plus editorjs/user-&lt;id> ermitteln, allows() prüfen, nach dem Speichern release(). Beim fetch_image die Größe der heruntergeladenen Datei einrechnen. | AP-436-08 | umgesetzt mit 4.3.6 |
| FILES-06 | Hinweis | Funktion | CMS/core/Services/MediaService.php:1045-1058 (erzeugte FilesMatch-Regel für Bilder ohne (?i)); CMS/.htaccess:300 (`<FilesMatch "\.(jpg\|jpeg\|gif\|png\|webp\|avif\|ico\|svg)$">` ohne Beachtung der Groß-/Kleinschreibung) | Großgeschriebene Bildendungen (.JPG/.PNG) werden als Download ausgeliefert und nicht gecacht | (?i) in beiden FilesMatch-Mustern ergänzen oder lowercase_filenames standardmäßig einschalten. | AP-436-08 | umgesetzt mit 4.3.6 |
| FILES-07 | Hinweis | Best Practice | CMS/core/Services/BackupService.php:2022-2090 (inspectRestoreArchive, Schlüssel ohne Normalisierung), :1631ff. (extractTo ohne Größen-/CRC-Prüfung); Vergleich UpdateService.php:2158 (assertExtractedEntriesComplete) | Restore-Archiv: Duplikatprüfung unterscheidet Groß-/Kleinschreibung, keine Nachprüfung nach dem Entpacken | Duplikatschlüssel mit mb_strtolower(Normalizer::normalize($name, NFC)) bilden oder nach dem Entpacken wie UpdateService::assertExtractedEntriesComplete Größe und CRC32 je Eintrag prüfen. | AP-436-06 | umgesetzt mit 4.3.6 |
| FILES-08 | Hinweis | Best Practice | CMS/core/Services/UpdateService.php:2188ff. (createAdjacentTemporaryDirectory, 0755, ohne .htaccess), :2720ff. (cleanupUpdateWorkdirs schützt behaltene Sicherungen erst beim nächsten Lauf); CMS/.htaccess:59-64 (nur ^\.?365cms_restore_); DOC/INSTALLATION.md nginx-Abschnitt (keine Regel) | Update-Staging- und Sicherungsordner 365cms_upd_* sind während des Updates ungeschützt (zusammengeführt mit UPDATE-OPS#5 (UPD-06)) | In CMS/.htaccess die Regel für private Pfade um `(?:^\|/)365cms_upd_(?:stage\|backup)_` ergänzen ([F,NC]), dazu eine passende nginx-location in INSTALLATION.md und Suite `security` Zusätzlich direkt nach mkdir eine .htaccess mit Require all denied anlegen. | AP-436-07 | umgesetzt mit 4.3.6 |
| FILES-09 | Hinweis | Verweis/Doku | DOC/INSTALLATION.md:448-455; CMS/.htaccess:135 (globale CSP per setifempty), :286-288 (für uploads nur nosniff) | Doku: nginx-Uploads-CSP soll Apache entsprechen, Apache liefert aber die globale CSP mit script-src 'self' | In CMS/.htaccess für CMS_UPLOAD_REQUEST die CSP der nginx-Doku setzen (`Header always set Content-Security-Policy "default-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'" env=CMS_UPLOAD_REQUEST`) oder den Doku-Satz korrigieren. | AP-436-07 | umgesetzt mit 4.3.6 |
| FILES-10 | Hinweis | Best Practice | CMS/core/Services/MediaDeliveryService.php:19 (ELFINDER_TMB_PREFIX), :365-468 | Toter Code: elFinder-Vorschaubilder in MediaDeliveryService nach Entfernen des Connectors | Sonderfall und Konstante entfernen, bei Update alte uploads/.elfinder-Ordner aufräumen oder in der Sicherheitsprüfung als Altbestand melden. | AP-436-08 | umgesetzt mit 4.3.6 |
| FILES-11 | Hinweis | Best Practice | CMS/core/Services/Exchange/MediaExchangeProvider.php:170-176 | Medien-Import kopiert ohne Prüfung, ob das Ziel ein vorhandener Symlink ist | Vor copy() `if (is_link($target)) { Fehler }` ergänzen oder per tempnam + rename im Zielordner schreiben. | AP-436-08 | umgesetzt mit 4.3.6 |

#### 4.6 UPD

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| UPD-02 | niedrig | Umgehung/Einschleusen | CMS/install/InstallerController.php:55 ff. (guardInstalledInstaller), CMS/install/InstallerService.php:334 (canAccessInstalledInstaller → Auth::isAdmin()); Vergleich CMS/update.php:145 | install.php ist für angemeldete Admins ohne MFA-Pflicht und ohne erneute Anmeldung erreichbar (Neuinstallation, Konfiguration neu schreiben) (gemeldet „mittel“) | In guardInstalledInstaller() für den Web-Zugriff dieselbe Kette wie in update.php verwenden: Bootstrap mit Session, MfaEnforcementService::enforceOnEntryPoint('/install.php'), Recht manage_settings. Für reinstall zusätzlich das Admin-Passwort abfragen. Noch besser ist es, nach der Installation nur die CLI zuzulassen (Neuinstallation per Konsole). | AP-436-07 | umgesetzt mit 4.3.6 |
| UPD-03 | niedrig | Fehler | CMS/install/InstallerService.php:351 (parseExistingConfig, feste Liste), :730 (updateConfigFile → createConfigFile → buildConfigContent); CMS/admin/modules/settings/SettingsModule.php:780 ff. (Ersatzvorlage, wenn patchConfigContent :967 scheitert), :842, :936 | Neu geschriebene config/app.php verliert manuell ergänzte Konstanten, darunter CMS_UPDATE_TRUST_ANCHORS und CMS_UPDATE_SIGNATURE_MODE (Signaturzwang fällt still weg) | Unbekannte define()-Zeilen der alten Datei in einen markierten Block „Eigene Konstanten“ übernehmen, oder nur gezielt patchen wie in SettingsModule. Fehlt eine Konstante danach, die vorher gesetzt war, das Schreiben abbrechen oder eine Warnung in der Warnzentrale erzeugen. Alternativ die Zusatzkonstanten in eine eigene config/local.php auslagern, die nie neu geschrieben wird. | AP-436-07 | umgesetzt mit 4.3.6 |
| UPD-04 | Hinweis | Best Practice | CMS/cron.php:12, :40, :118 (CLI-Zweige ohne posix_geteuid()-Prüfung) | cron.php weist Ausführung als root nicht ab (anders als cli.php, update.php, update-recover.php) (gemeldet „niedrig“) | Dieselbe Root-Abweisung wie in cli.php übernehmen (mit Override-Option, falls gewünscht). Den angezeigten Cron-Befehl mit „sudo -u &lt;Webserver-Benutzer>“ bzw. als Hinweis auf die Crontab des Webserver-Benutzers formulieren. | AP-436-07 | umgesetzt mit 4.3.6 |
| UPD-05 | Hinweis | Sicherheit | CMS/core/Logger.php:352 (maskCredentialsInText), CMS/core/Ops/Redactor.php; vgl. SENSITIVE_KEY_PATTERN Logger.php:37 | Logger-/Redactor-Textmaskierung lässt gängige Geheimnisformate durch | Den Freitext-Regex an SENSITIVE_KEY_PATTERN angleichen (Schlüssel mit _pass/_pwd/cookie/otp/hmac/signature, Trenner = : oder Leerzeichen, JSON-Schlüssel, define('…PASS…')). Zusätzlich bekannte Token-Präfixe maskieren (sk_live_, rk_live_, whsec_, AKIA, xox[bp]-, hooks.slack.com/services/). | AP-436-07 | umgesetzt mit 4.3.6 |
| UPD-07 | Hinweis | Best Practice | CMS/core/Services/UpdateService.php:165–186 (checkCoreUpdates, $latestVersion aus dem Marktplatz-Feed) | Web-Pfad der Core-Update-Prüfung validiert latest_version nicht (anders als update:check, OPS-03) | Dieselbe Prüfung ^\d+\.\d+\.\d+$ in checkCoreUpdates() verwenden. Bei Abweichung das Update als nicht verfügbar melden und den Fehler protokollieren. | AP-436-07 | umgesetzt mit 4.3.6 |
| UPD-08 | Hinweis | Fehler | RELEASE/tools/build-public.php:256–259 (removeTree vor :291 readJson RELEASE/365CMS-&lt;v>-update.json), :303–307 | build-public.php löscht PUBLIC/ vor der Prüfung, ob das Core-Manifest vorhanden ist; full.zip fehlt dann ohne Meldung | Alle Eingaben (Manifest, update.zip, full.zip, Seed-Katalog) vor dem Löschen prüfen. In ein temporäres Verzeichnis bauen und erst am Ende atomar umbenennen. Fehlendes full.zip als Fehler behandeln (oder nur mit --no-full zulassen). | AP-436-07 | umgesetzt mit 4.3.6 |
| UPD-09 | Hinweis | Best Practice | RELEASE/tools/build-release.php (Prüfmodus --check, Zweig mit vorhandenem RELEASE/365CMS-&lt;v>-update.json) | build-release.php --check prüft die Manifest-Prüfsumme gegen update.zip nicht, wenn das lokale Manifest existiert | Im Prüfmodus immer hash_file('sha256', update.zip) mit checksum_sha256 aus RELEASE-, PUBLIC- und CMS/update.json vergleichen. | AP-436-07 | umgesetzt mit 4.3.6 |
| UPD-10 | Hinweis | Sicherheit | CMS/.htaccess (keine Regel für *.json im Root), CMS/update.json; CMS/core/Routing/PublicRouter.php:75 (renderHealth) | CMS/update.json ist im Git-Checkout per Web abrufbar (Versionsangabe), /health antwortet bei DB-Ausfall trotz Abschaltung mit 503-JSON (Teil `/health` widerlegt, siehe Abschnitt 7.) | `<Files "update.json">` mit `Require all denied` in `CMS/.htaccess` und die passende nginx-Regel in `DOC/INSTALLATION.md` ergänzen. Der Teil zu `/health` ist widerlegt und entfällt. | AP-436-07 | umgesetzt mit 4.3.6 |

#### 4.7 DEPS

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| DEPS-01 | niedrig | Umgehung/Einschleusen | CMS/core/Services/PurifierService.php:570-599 (Rückfall :578, ensureDirectory :592-598), CMS/assets/htmlpurifier/HTMLPurifier/DefinitionCache/Serializer.php:67-74 (unserialize(file_get_contents($file))) | HTMLPurifier-Definitionscache fällt auf ein gemeinsames Temp-Verzeichnis zurück; ein lokaler Mitbenutzer kann die Definition austauschen (Purifier lässt &lt;script> durch, Objektinjektion per unserialize) | - Rückfall auf sys_get_temp_dir() streichen. Ohne beschreibbares ABSPATH/cache/htmlpurifier `Cache.DefinitionImpl = null` setzen, also nicht cachen (kostet nur Rechenzeit), und einmal warnen. - Wenn ein Rückfall bleiben soll: ein eigenes Verzeichnis je Installation (z. B. Hash von ABSPATH im Namen), mit 0700 anlegen und vor der Nutzung prüfen: fileowner() === posix_geteuid(), keine Gruppen- oder Weltschreibrechte, kein Symlink. - mkdir() mit @ aufrufen. | AP-436-20 | umgesetzt mit 4.3.6 |
| DEPS-02 | Hinweis | Best Practice | CMS/core/Services/PdfService.php:309 (`$options->setChroot(ABSPATH)`), :330-421 (localizeSameOriginImages/resolveLocalImagePath, Whitelist nur uploads/ und assets/), CMS/core/Router.php:1436-1480 (öffentliche PDF-Ansicht), CMS/core/Services/PrivateStorageService.php:44-46 (Standard ABSPATH/private/) | Dompdf-chroot umfasst die ganze Installation: Bilder aus dem privaten Speicher (Standard CMS/private/) landen in öffentlichen PDFs | - chroot auf die Verzeichnisse begrenzen, die die Bild-Lokalisierung ohnehin erlaubt: `$options->setChroot([realpath(ABSPATH.'uploads'), realpath(ABSPATH.'assets')])`. Dompdf 3 akzeptiert ein Array. - Zusätzlich in localizeSameOriginImages alle `<img>` entfernen, die nicht zu einem erlaubten lokalen Pfad aufgelöst wurden, statt sie unverändert durchzureichen. | AP-436-20 | umgesetzt mit 4.3.6 |
| DEPS-03 | Hinweis | Verweis/Doku | DOC/assets/ASSET.md:15, :20, :21, :41, :61, :99, :131-134; DOC/assets/README.md:178, :214, :235-236, :294; DOC/assets/editorjs/README.md:12; DOC/assets/tabler/README.md:28 | Doku verweist auf den nicht mehr vorhandenen Quellordner CMS_ASSETS/; der lokal gebaute Editor.js-Link-Build lässt sich nicht nachprüfen | - In der Doku „CMS_ASSETS/ (privates Repository)“ schreiben oder auf die Registry-Quellen (npm/Packagist mit Version und Prüfsumme) umstellen. - Für link.umd.js Quelle und Build-Schritt (Patch gegen @editorjs/link@2.6.2) ins Repository legen oder die SHA-256 der ausgelieferten Datei dokumentieren. | AP-436-20 | umgesetzt mit 4.3.6 |
| DEPS-04 | Hinweis | Best Practice | CMS/assets/masterminds-html5/bin/entities.php, CMS/assets/dompdf/phpunit.xml, README/CHANGELOG/composer.json/RELEASE.md/UPGRADING.md unter CMS/assets/dompdf*, masterminds-html5, sabberworm-php-css-parser | Nicht-Laufzeitdateien der Bibliotheken werden mit ausgeliefert, darunter ein ausführbares Skript im Webroot | bin/, phpunit.xml und die Paket-Doku beim Übernehmen der Bundles weglassen. Alternativ eine Ausschlussliste in RELEASE/tools/build-release.php pflegen. | AP-436-20 | umgesetzt mit 4.3.6 |

#### 4.8 CORE

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| CORE-05 | niedrig | Fehler | CMS/core/Router.php:833-866; CMS/core/CacheManager.php:478-510; CMS/core/Routing/ThemeRouter.php:33-34 und Suche (http_response_code(429)) | Öffentliche Cache-Header (max-age=300) auf 429, 404 und Login-Redirect privater Inhalte | Bei 429 und beim Login-Redirect sendResponseHeaders('private') setzen. Für 404 eine kurze oder keine öffentliche Cache-Dauer verwenden (z. B. in render404 public_no_cache). | AP-436-05 | umgesetzt mit 4.3.6 |
| CORE-06 | niedrig | Fehler | CMS/core/Database.php:609-615 (lastStatement nur in :469 und :511 gesetzt); CMS/core/Services/Landing/LandingRepository.php:141-149; CMS/admin/modules/landing/LandingPageModule.php:182; CMS/core/Services/StatusService.php:492-519 | Database::affected_rows() liefert Werte der letzten insert()/update(), nicht von execute()/query()/delete() | lastStatement in execute(), query() und delete() setzen oder in den Aufrufern rowCount() des zurückgegebenen Statements nutzen. cleanupOrphans entfernen oder korrigieren. | AP-436-06 | umgesetzt mit 4.3.6 |
| CORE-07 | niedrig | Fehler | CMS/core/Routing/ThemeRouter.php:740-751; CMS/themes/cms-default/home.php:39,59,105; CMS/themes/cms-default/functions.php:2248,2273 | Blog-Sortierung ohne Gleichstand-Regel und ohne COALESCE; /blog?p=999 liefert 200 statt 404 | ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC an allen genannten Stellen. Seitenzahl > totalPages im Blog wie in den Archiven mit 404 beantworten. | AP-436-04 | umgesetzt mit 4.3.6 |
| CORE-08 | niedrig | Fehler | CMS/core/PageManager.php:261-272; CMS/core/Router.php:539-552; CMS/admin/modules/pages/PagesModule.php:1554-1567; gleiches Muster ThemeRouter.php:1278, PostsModule.php:3770 | EN-Slug-Kollision: getPageBySlug('en') ohne Rangfolge, Eindeutigkeit prüft slug_en anderer Seiten nicht | `ORDER BY (slug_en = ?) DESC, id ASC`. Eindeutigkeit über beide Spalten beim Speichern (slug gegen slug_en anderer Datensätze und umgekehrt), ebenso für Beiträge. | AP-436-05 | umgesetzt mit 4.3.6 |
| CORE-09 | niedrig | Funktion | CMS/admin/modules/settings/SettingsModule.php:365; CMS/config/app.php:97; CMS/install/InstallerService.php:1002 (Vorlage :924); CMS/core/Services/EditorialCalendarService.php:306-315; CMS/core/Services/Community/Support/I18n.php:141 | Einstellung „Zeitzone“ wirkt nur im Redaktionskalender und in der Community | Option im Bootstrap vor dem ersten date() anwenden (date_default_timezone_set plus Database::syncSessionTimeZone) oder das Feld entfernen bzw. als „nur Kalender“ kennzeichnen. | AP-436-21 | umgesetzt mit 4.3.6 |
| CORE-10 | niedrig | Fehler | CMS/core/Router.php:603-611 | DB-Fehler bei Seitenabfrage werden als 404 statt 5xx ausgeliefert | PDOException und DB-Ausnahmen weiterwerfen bzw. renderError(503) mit Retry-After. Nur „nicht gefunden“ als 404. | AP-436-05 | umgesetzt mit 4.3.6 |
| CORE-11 | niedrig | Funktion | CMS/core/Services/SiteSearchService.php:139-144, 172-178 (FOLD_MAP :78-84), 327-360; Kommentar :108-113 | Suche findet ß/ss- und Großschreibvarianten nicht (LIKE-Vorauswahl ungefaltet) | Für ß/ss und Umlaut-Umschreibungen (ae/oe/ue) die gefalteten Varianten zusätzlich als OR-LIKE in die Vorauswahl aufnehmen oder eine gefaltete Suchspalte im Index pflegen. Kommentar korrigieren. | AP-436-14 | umgesetzt mit 4.3.6 |
| CORE-12 | niedrig | Fehler | CMS/core/Services/SEO/SeoHeadRenderer.php:129-136; CMS/core/Router.php:58-73 | Canonical übernimmt rohen Anfragepfad (abschließender Schrägstrich, doppelte Schrägstriche, Fremdsprach-Slugs) | Canonical aus routingUri bzw. Permalink des Objekts bilden oder nicht-kanonische Pfade per 301 normalisieren. | AP-436-03 | umgesetzt mit 4.3.6 |
| CORE-13 | Hinweis | Fehler | CMS/admin/modules/users/UsersModule.php:43,51; CMS/core/Services/UserService.php:508 | Benutzerliste: riesige page-Werte erzeugen Float-Offset und PHP-Warnung | page auf ceil(total/perPage) oder einen festen Höchstwert begrenzen, bevor der Offset berechnet wird (wie in den anderen Admin-Listen). | AP-436-15 | umgesetzt mit 4.3.6 |
| CORE-14 | Hinweis | Best Practice | CMS/core/Hooks.php (doAction/applyFilters) | Hooks: ksort bei jedem Aufruf, während eines Laufs hinzugefügte Callbacks laufen nicht | Sortierstatus je Hook merken (nur nach addAction neu sortieren). Verhalten bei Registrierung während eines Laufs in DOC/HOOKS dokumentieren. | AP-436-21 | umgesetzt mit 4.3.6 |
| CORE-15 | Hinweis | Best Practice | CMS/core/CacheManager.php:172-196 | CacheManager: L1 (APCu) und L2 (Datei/JSON) liefern unterschiedliche Typen | Nur skalare Werte und Arrays zulassen (Typprüfung in set) oder auf beiden Ebenen gleich serialisieren. | AP-436-05 | umgesetzt mit 4.3.6 |
| CORE-16 | Hinweis | Best Practice | CMS/core/Services/Newsletter/NewsletterFrontendController.php:304-312 | Newsletter-Ratenbegrenzung nicht atomar (get, filtern, set) | Atomaren Zähler verwenden (apcu_inc bzw. DB-Zeile mit UPDATE … SET n = n + 1) oder die gemeinsame Rate-Limit-Hilfe des Kerns nutzen. | AP-436-17 | umgesetzt mit 4.3.6 |

#### 4.9 PERF

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| PERF-06 | niedrig | Leistung | CMS/core/Routing/ThemeRouter.php:1267-1388 (renderBlogSingle, kein sendConditionalPublicPageHeaders), :1358-1362 (UPDATE posts SET views = views + 1); CMS/core/Router.php:527, :561, :914-950 (Conditional-Header nur für hub und page) | Beitragsseiten ohne ETag/Last-Modified und mit UPDATE views bei jedem Aufruf (zusammengeführt mit GAP-PERF#10) | `sendConditionalPublicPageHeaders` in `renderBlogSingle` (mit `content_updated_at` bzw. `updated_at` und `siteContentVersion`) sowie in Startseite, `/blog` und Archiven (mit `MAX(updated_at)` der angezeigten Beiträge plus Theme- und Options-Version) aufrufen. Aufrufe gepuffert zählen (APCu oder Zählertabelle, per Cron gebündelt schreiben) oder höchstens einmal je Sitzung und Beitrag. | AP-436-05 | umgesetzt mit 4.3.6 |
| PERF-07 | niedrig | Leistung | CMS/core/Services/CommentService.php:81-95 (getApprovedForPost: ORDER BY post_date ASC ohne LIMIT); Kommentartabelle nur mit Einzelindizes post_id, status, post_date | Kommentare ohne Paginierung und ohne zusammengesetzten Index (post_id, status, post_date) | Einen Index (post_id, status, post_date) anlegen. Kommentare seitenweise laden (zum Beispiel 50 mit 'Weitere laden' oder ?cpage) und die Gesamtzahl separat zählen. | AP-436-14 | umgesetzt mit 4.3.6 |
| PERF-08 | niedrig | Leistung | CMS/core/Services/DashboardService.php:207-209 (LOWER(TRIM(status))), :438, :818-836 (hasColumn/tableExists über columnExists); CMS/core/Database.php:678-735 (Cache nur positiv und nur je Anfrage) | Admin-Dashboard: information_schema-Abfragen bei jedem Aufruf, doppelte Abfragen, LOWER(TRIM(status)) ohne Indexnutzung (zusammengeführt mit GAP-PERF#14) | Ergebnisse von `tableExists`/`columnExists` je Schema-Version cachen bzw. durch den Schema-Stand ersetzen (kein `information_schema` im warmen Aufruf). Request-konstante Abfragen in `DashboardService` und `ContentWorkflow::pendingItems` je Request memoisieren. Status beim Schreiben normalisieren und mit `status IN (…)` abfragen; COUNTs per `SUM(CASE …)` bündeln, ohne Kappe bei 200. | AP-436-15 | umgesetzt mit 4.3.6 |
| PERF-09 | Hinweis | Leistung | CMS/admin/modules/posts/PostsModule.php:614-622 | PostsModule (HTML-Liste): Kategoriefilter weiterhin mit 'category_id = ? OR EXISTS (…)' (gemeldet „niedrig“) | Wie in der Admin-API als UNION der IDs aus category_id und Relation, anschließend Join nach posts. | AP-436-15 | umgesetzt mit 4.3.6 |
| PERF-10 | niedrig | Leistung | CMS/themes/cms-default/functions.php:1684 (meridian_default_link_available), :1711 (meridian_footer_fallback_links); CMS/core/PageManager.php:260-273 (getPageBySlug: SELECT * … LIMIT 1) | Theme-Footer prüft die Existenz von Seiten mit 'SELECT * FROM pages' (inkl. longtext content) (gemeldet „Hinweis“; zusammengeführt mit GAP-PERF#9) | Eine leichte Existenzprüfung verwenden ('SELECT slug FROM pages WHERE slug IN (?,?,?) AND status = "published"'), einmal je Anfrage und gecacht mit siteContentVersion. | AP-436-13 | umgesetzt mit 4.3.6 |
| PERF-11 | Hinweis | Best Practice | CMS/config.php:22-27 (sendResponseHeaders('private') für jede Nicht-CLI-Anfrage); CMS/core/CacheManager.php:478-512 (Profil private setzt Pragma, Profil public entfernt es nicht) | Öffentliche Antworten tragen 'Pragma: no-cache' neben 'Cache-Control: public' (zusammengeführt mit GAP-PERF#12) | Im public-Profil header_remove('Pragma') aufrufen oder Pragma nur im private/no-store-Profil setzen und beim Wechsel entfernen. | AP-436-05 | umgesetzt mit 4.3.6 |
| PERF-12 | Hinweis | Best Practice | CMS/core/Routing/ThemeRouter.php:1454-1463 (serveSitemapFile: header('Cache-Control: public, max-age=3600')) zusammen mit dem vorher gesetzten Public-Profil aus Router::applyRequestCacheHeaders | Sitemap-Antwort mit widersprüchlichen Cache-Angaben (max-age=3600 und Expires/Surrogate 300) | Die Sitemap-TTL über CacheManager::sendResponseHeaders('public', 3600) setzen, damit alle Header konsistent sind, und ETag/Last-Modified aus dem mtime der Bundle-Datei mitsenden. | AP-436-03 | umgesetzt mit 4.3.6 |
| PERF-13 | Hinweis | Leistung | Admin-Kommentarliste (CMS/admin/modules/comments, Zeilen-Template mit Inline-SVG-Icons je Aktion); ähnlich /admin/posts 1,22 MB, /admin/pages 1,06 MB, /admin/orders 1,2 MB | Admin-Listen mit sehr großem DOM: /admin/comments 2,57 MB und 1.201 Inline-SVGs | Icons per &lt;svg>&lt;use href="#icon-…"/>&lt;/svg> aus einem einmal eingebundenen Sprite verwenden. Die Seitengröße auf 50 Zeilen setzen. Unnötigen Leerraum im Template entfernen. | AP-436-15 | umgesetzt mit 4.3.6 |
| PERF-14 | Hinweis | Leistung | CMS/includes/functions/options-runtime.php:740-776 (inline ausgegebenes Laufzeit-Skript) | Inline-CSP-Laufzeit (etwa 7,7 KB inklusive unminifiziertem Doc-Kommentar) auf jeder Frontend-Seite | Als versionierte externe Datei (?v=) mit Nonce/SRI ausliefern oder zumindest den Kommentar entfernen und minifizieren. | AP-436-14 | umgesetzt mit 4.3.6 |
| PERF-15 | Hinweis | Leistung | CMS/assets/css/admin.css, CMS/assets/js/editor-init.js, CMS/assets/js/admin-content-editor.js | Admin-JS/CSS unminifiziert (admin.css 244 KB, editor-init.js 255 KB, admin-content-editor.js 218 KB) (zusammengeführt mit ADMIN-JS#10) | Eigene Admin-JS- und CSS-Dateien beim Paketbau minifizieren (`.min`-Varianten ausliefern, Quellen im Repository behalten). Icon-CSS auf die genutzten Klassen reduzieren. Kompression und lange Cache-Zeiten in `INSTALLATION.md` festhalten. | AP-436-19 | umgesetzt mit 4.3.6 |
| PERF-16 | Hinweis | Leistung | CMS/includes/functions/redirects-auth.php:190-209 (time_ago → \Carbon\Carbon::createFromTimestamp()->diffForHumans()) | time_ago() lädt Carbon (72 Dateien, etwa 1,6 MB Quellcode) auf öffentlichen Seiten | Für die einfachen Stufen (Sekunden, Minuten, Stunden, Tage, Monate, Jahre) eine eigene schlanke Formatierung mit den vorhandenen Übersetzungen verwenden. Carbon nur nutzen, wenn ein Plugin es braucht. | AP-436-14 | umgesetzt mit 4.3.6 |
| PERF-17 | niedrig | Funktion | CMS/core/Services/SeoBrokenLinkService.php:104 (Rohinhalt an extractInternalPathsFromHtml), :533-550 (Regex /&lt;a\b[^>]*href=["']([^"']+)["']/i); CMS/core/Services/SEO/SeoAuditService.php:26-58 (bis zu 1.000 Beiträge und Seiten mit vollem content) | Broken-Link-Scan findet keine Links in Editor.js-Inhalten (Regex erwartet unescaptes href="…") | Den Inhalt vor dem Scan dekodieren: bei JSON json_decode und die Block-Texte extrahieren, oder EditorJsRenderer verwenden. Alternativ die Regex auf href=\\?["'] erweitern. Für den Scan nur id, slug und content in Blöcken laden. | AP-436-03 | umgesetzt mit 4.3.6 |
| PERF-18 | Hinweis | Leistung | CMS/core/Services/FeedService.php (Tag-Feed: AND EXISTS (SELECT 1 FROM post_tag_rel ptr WHERE ptr.post_id = p.id AND ptr.tag_id = ?)); CMS/core/Routing/ThemeRouter.php:923-1086 (Tag-Archiv, Join über post_tag_rel) | Tag-Feed und Tag-Archiv: filesort über alle Beiträge des Tags | Optional sort_at denormalisiert in post_tag_rel führen, mit Index (tag_id, sort_at), oder eine generierte Spalte für COALESCE(published_at, created_at) in posts mit Index verwenden. | AP-436-04 | umgesetzt mit 4.3.6 |
| PERF-23 | niedrig | Leistung | CMS/core/Services/EditorJsRenderer.php:1592-1608 (getLazyLoadingAttribute: erstes Inhaltsbild eager + fetchpriority=high), :1634-1656 (perf_lazy_loading_eager_images Standard 1); CMS/themes/cms-default/blog-single.php:41 und :190-203 (Hero ebenfalls high); functions.php:921-936 | Zwei Bilder mit fetchpriority=high pro Beitrag (Theme-Hero und erstes Editor.js-Bild): LCP mobil 7,9 s statt 4,3 s | Hat das Theme ein Hero bzw. featured_image ausgegeben, dem Renderer ein Kontext-Flag übergeben (z. B. Filter oder Option hero_rendered), damit Inhaltsbilder loading=lazy ohne fetchpriority bekommen. Alternativ in cms-default perf_lazy_loading_eager_images für Beiträge mit Hero ignorieren. | AP-436-14 | umgesetzt mit 4.3.6 |
| PERF-24 | niedrig | Leistung | CMS/core/Services/TranslationService.php:47-55, :171-208 (initTranslator lädt alle Locales), :219-254 (loadCatalogFile mit HMAC-Prüfung); ausgelöst durch CMS/core/Services/FeatureHooks/NewsletterHooks.php:41-44 und :112-124 (registerRetentionRule ruft __() in cms_init) | Beide Übersetzungskataloge (de und en) werden bei jedem Request geladen, auch für Feed und API | 1. Den Katalog der Fallback-Sprache erst laden, wenn ein Schlüssel in der aktiven Sprache fehlt. 2. Kataloge als PHP-Array-Datei cachen (OPcache-fähig, keine HMAC-Prüfung der ganzen Datei pro Request). 3. In NewsletterHooks::registerRetentionRule das Label lazy übersetzen (Closure bzw. Schlüssel statt __() in cms_init). | AP-436-14 | umgesetzt mit 4.3.6 |
| PERF-25 | Hinweis | Leistung | CMS/core/Bootstrap.php:805-820 (Stylesheet global mit Head-Priorität 95) | editorjs-content.css (47 KB) blockiert das Rendering auf jeder Frontend-Seite, auch ohne Editor.js-Inhalt | Nur einbinden, wenn die Seite gerenderten Editor.js-Inhalt enthält (Flag aus EditorJsRenderer), oder per media="print" onload bzw. preload nachladen. | AP-436-14 | umgesetzt mit 4.3.6 |
| PERF-26 | Hinweis | Best Practice | CMS/assets/js/photoswipe-init.js:37-38 (import ohne ?ver), CMS/.htaccess:313-316 (js immutable, max-age 1 Jahr) | PhotoSwipe-ESM-Module unversioniert, aber 1 Jahr immutable gecacht | Den Import-Pfad mit der CMS-Version versehen (z. B. über data-Attribut oder Importmap mit ?ver=) oder für unversionierte Pfade kein immutable setzen. | AP-436-14 | umgesetzt mit 4.3.6 |

#### 4.10 THEME

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| THEME-06 | niedrig | Verweis/Doku | CMS/themes/cms-default/blog-single.php:33-34,119,128 | Beitrag ohne Kategorie verlinkt /kategorie/blog (404) (gemeldet „mittel“) | Ohne Kategorie das Breadcrumb-Glied und das Badge weglassen oder auf die Blog-Übersicht (sprachbezogen) verlinken. Kein fester Slug. | AP-436-12 | umgesetzt mit 4.3.6 |
| THEME-09 | niedrig | Best Practice | CMS/themes/cms-default/blog.php:143-146 | Sidebar-Suchfeld im Blog ohne Beschriftung | aria-label="&lt;?= esc_attr(meridian_t('theme.search.articles_placeholder')) ?>" oder ein sr-only-Label ergänzen. | AP-436-11 | umgesetzt mit 4.3.6 |
| THEME-10 | niedrig | Funktion | CMS/themes/cms-default/footer.php:15,18-20 | Footer auf /en mit deutschen Standardtexten | meridian_setting_text() verwenden und die Schlüssel in CMS/lang/en.yaml ergänzen. | AP-436-12 | umgesetzt mit 4.3.6 |
| THEME-11 | niedrig | Funktion | CMS/themes/cms-default/functions.php:755-797; CMS/themes/cms-default/header.php:123,143-144,228,247,287,344; CMS/themes/cms-default/footer.php:134,146-149,177; CMS/themes/cms-default/category.php:57-59; CMS/themes/cms-default/tag.php:61-63,67; CMS/themes/cms-default/author.php:45-47 | Seed-Menüs, Breadcrumbs und Footer-Links deutsch und ohne Sprachpräfix (Teilweise widerlegt: `/about` wird gefiltert, deutsche Menütexte sind Entscheidung AP-14.5; offen bleiben feste Links ohne `/en`-Präfix.) | Interne Ziele in Header, Footer, Breadcrumbs und `tag.php` über eine Sprach-URL-Hilfe (`meridian_localized_url`) bilden; feste Texte („Blog“, „Tag: “, Suche) über `meridian_t`. Seed-Menüs neuer Installationen mit präfixfähigen Zielen und nur auf vorhandene Seiten; gespeicherte Menütexte bleiben (AP-14.5). | AP-436-12 | umgesetzt mit 4.3.6 |
| THEME-12 | Hinweis | Funktion | CMS/themes/cms-default/functions.php:686-738 | Legacy-Cookie-Banner: nur Deutsch und ohne JavaScript dauerhaft sichtbar (gemeldet „niedrig“) | Texte über meridian_t. Das Element mit hidden ausliefern und erst per Skript einblenden. | AP-436-12 | umgesetzt mit 4.3.6 |
| THEME-13 | niedrig | Fehler | CMS/themes/cms-default/style.css (keine Regel overflow-wrap/word-break) | Lange Wörter oder URLs in Titeln sprengen das mobile Layout auf allen Listen | `h1,h2,h3,.art-title,.recent-body a,.card-body h3,.post-hero__title{overflow-wrap:anywhere}` sowie min-width:0 für .content-main und .sidebar. | AP-436-11 | umgesetzt mit 4.3.6 |
| THEME-14 | niedrig | Best Practice | CMS/themes/cms-default/style.css:2037; CMS/themes/cms-default/functions.php:1448 | Kontrast „aktualisiert“-Badge 4,26:1 | Textfarbe var(--ink-muted) oder dunkler. Schriftgröße mindestens .7rem. | AP-436-11 | umgesetzt mit 4.3.6 |
| THEME-16 | niedrig | Sicherheit | CMS/themes/cms-default/functions.php:2302; CMS/themes/cms-default/index.php:49,63-66 | Theme-Abfrage meridian_get_posts gibt den Login-Namen als Autor aus | Wie in home.php COALESCE(NULLIF(p.author_display_name,''), NULLIF(u.display_name,''), …) verwenden, ohne Rückfall auf username (stattdessen theme.post.default_author). | AP-436-13 | umgesetzt mit 4.3.6 |
| THEME-17 | Hinweis | Umgehung/Einschleusen | CMS/themes/cms-default/admin/customizer/helpers.php:170-195; CMS/themes/cms-default/functions.php:470-494,548-574; CMS/themes/cms-default/partials/home-landing.php:87,173-224 | Customizer speichert Werte ungeprüft; Schriftstapel und Farben ungefiltert im &lt;style> (gemeldet „niedrig“) | Je Feldtyp prüfen: color per Regex #[0-9a-f]{3,8}, number per Min/Max, select per Whitelist, url per cms_default_theme_customizer_sanitize_asset_url bzw. http/https/mailto/tel. Schriftstapel per Whitelist von Zeichen [A-Za-z0-9 ,'"-]. Den Rückgabewert von set() auswerten. | AP-436-13 | umgesetzt mit 4.3.6 |
| THEME-18 | Hinweis | Fehler | CMS/themes/cms-default/functions.php:1580 | Menü-Hilfe macht mailto:/tel:/#-Ziele kaputt (gemeldet „niedrig“) | Schemata (mailto:, tel:, #, //) unverändert lassen und nur relative Pfade präfixen. | AP-436-13 | umgesetzt mit 4.3.6 |
| THEME-19 | niedrig | Verweis/Doku | CMS/themes/cms-default/footer.php:28,114 | RSS-Symbol im Footer auch bei abgeschalteten Feeds | Dieselbe Feed-Prüfung wie im Header verwenden und den sprachbezogenen Feed verlinken. | AP-436-12 | umgesetzt mit 4.3.6 |
| THEME-20 | niedrig | Funktion | CMS/themes/cms-default/home.php:352; CMS/themes/cms-default/partials/newsletter.php:21; CMS/themes/cms-default/index.php:164 | Newsletter-Widgets schicken an die Registrierung statt an das Newsletter-Formular | Das Widget auf das Core-Newsletter-Formular umstellen (Shortcode bzw. Renderer) oder auf /newsletter verlinken. | AP-436-13 | umgesetzt mit 4.3.6 |
| THEME-21 | niedrig | Funktion | CMS/themes/cms-default/blog-single.php:229-230 | Erfundene Autorenbiografie statt Profiltext | Die Bio wie in author.php:28-31 aus dem Profil lesen. Ohne Bio den Text weglassen. | AP-436-13 | umgesetzt mit 4.3.6 |
| THEME-22 | niedrig | Funktion | CMS/themes/cms-default/header.php:207 | Fester Text „Logout“ im Desktop-Header | esc_html(meridian_t('theme.header.logout')). | AP-436-12 | umgesetzt mit 4.3.6 |
| THEME-23 | niedrig | Best Practice | CMS/themes/cms-default/js/theme.js:106-176,234-250,273-307,311-328 | Toter JavaScript-Code: Selektoren passen nicht zum Markup | Dropdown-Code auf .nav-group umstellen, aria-haspopup und aria-expanded im Header setzen, Escape schließt das Untermenü. Die übrigen toten Blöcke entfernen. | AP-436-11 | umgesetzt mit 4.3.6 |
| THEME-24 | Hinweis | Best Practice | CMS/themes/cms-default/style.css | Kein Druck-Stylesheet (gemeldet „niedrig“) | @media print: .site-header, .sidebar, .share-*, .comment-form-wrap, .site-footer, #cms-cookie-bar, .scroll-top ausblenden. Schwarz auf Weiß, a[href^=http]::after{content:" (" attr(href) ")"}. | AP-436-11 | umgesetzt mit 4.3.6 |
| THEME-25 | Hinweis | Best Practice | CMS/themes/cms-default/functions.php:338-352,1758-1826 | Archive ohne hreflang-Paare, Meta-Beschreibung und rel prev/next | hreflang de/en/x-default für Archive ausgeben, wenn die Gegenseite existiert. Die Beschreibung aus Kategorie, Tag oder Autor-Bio nehmen. og:locale setzen. Den Titel über meridian_t. | AP-436-12 | umgesetzt mit 4.3.6 |
| THEME-26 | Hinweis | Verweis/Doku | CMS/themes/cms-default/theme.json:4; CMS/themes/cms-default/update.json:6-8; CMS/themes/cms-default/functions.php:8 | Theme-Version nicht angehoben, update.json-Changelog veraltet (zusammengeführt mit REFS#10, GAP-REFS#9) | Version 1.2.0 in `theme.json`, `style.css`-Kopf, `MERIDIAN_THEME_VERSION` und `@version`; `min_cms_version` 4.3.6; Changelog-Einträge für 4.3.4 bis 4.3.6 in `update.json`. Verweise auf „cms-default 1.1.1“ in der Theme-Doku anpassen; die Versionen im Release-Check vergleichen. | AP-436-13 | umgesetzt mit 4.3.6 |
| THEME-27 | Hinweis | Funktion | CMS/themes/cms-default/login.php:102-141; CMS/themes/cms-default/register.php; CMS/themes/cms-default/forgot-password.php; CMS/themes/cms-default/js/theme.js:228; CMS/themes/cms-default/functions.php:2405-2444 | Legacy-Auth-Vorlagen vollständig deutsch | Texte über meridian_t und für JS über data-Attribute. Alternativ die Vorlagen entfernen, wenn der Showcase-Weg sie nicht mehr braucht. | AP-436-12 | umgesetzt mit 4.3.6 |
| THEME-28 | Hinweis | Best Practice | CMS/themes/cms-default/home.php:169; CMS/themes/cms-default/page.php:64-66; CMS/themes/cms-default/functions.php:1366-1385; CMS/themes/cms-default/blog-single.php:14-17,116; CMS/themes/cms-default/partials/blog-list-cards.php:83 | Kleinere Markup- und Textpunkte | Kategorienamen anzeigen, die Slug-Zeile entfernen, preg_split('/\s+/u') und mb_strtoupper verwenden, Weiterleitung in den Router verlegen, Labels über meridian_t, datetime ISO-8601, h3 für Listentitel. | AP-436-13 | umgesetzt mit 4.3.6 |
| THEME-29 | Hinweis | Best Practice | CMS/themes/cms-default/style.css; CMS/themes/cms-default/functions.php:337 | Kein Dunkelmodus und kein color-scheme | Mindestens :root{color-scheme:light} und theme-color aus dem Customizer setzen. Optional ein Dunkel-Satz über die vorhandenen CSS-Variablen. | AP-436-11 | umgesetzt mit 4.3.6 |

#### 4.11 REFS

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| REFS-01 | niedrig | Verweis/Doku | CMS/core/Services/Trash/HubSiteTrashProvider.php:34,269; CMS/core/Services/FeatureHooks/MediaFeatureHooks.php:80; DOC/core/HOOKS-REFERENCE.md | Hook hub_deleted nicht in der Hook-Referenz | In HOOKS-REFERENCE.md im Abschnitt Inhalte/Papierkorb eine Zeile `hub_deleted` ergänzen: Action, Parameter wie bei doAction in Zeile 269, ausgelöst nach dem endgültigen Löschen einer Hub-Site. | AP-436-22 | umgesetzt mit 4.3.6 |
| REFS-02 | Hinweis | Verweis/Doku | DOC/core/HOOKS-REFERENCE.md:7 (gegen Zeile 107–109) | Englische Zusammenfassung der Hook-Referenz veraltet | Zeile 7 auf den Stand 4.3.x bringen und die drei Filter aus 4.3.5 nennen, außerdem die Alarm- und CLI-Hooks aus 4.3.0 (cms_alert_types, cms_cli_commands). | AP-436-22 | umgesetzt mit 4.3.6 |
| REFS-03 | niedrig | Verweis/Doku | DOC/core/STRUCTURE.md:7,66 | STRUCTURE.md nennt noch CMS/vendor/ mit Dompdf | Beide Stellen auf CMS/assets/ (dompdf, dompdf-php-svg-lib, sabberworm-php-css-parser …) ändern und die vendor-Zeile streichen. | AP-436-22 | umgesetzt mit 4.3.6 |
| REFS-04 | niedrig | Verweis/Doku | DOC/DEVLIST.md:701,713; Changelog.md:5,7 | DEVLIST schreibt ein Changelog-Format vor, das Changelog.md nicht verwendet | DEVLIST.md:701–713 auf `## [X.Y.Z] - YYYY-MM-DD` mit den Unterabschnitten Added/Changed/Fixed/Security umstellen, so wie Changelog.md tatsächlich aufgebaut ist. | AP-436-22 | umgesetzt mit 4.3.6 |
| REFS-05 | niedrig | Verweis/Doku | DOC/DEVLIST.md:719–733 | DEVLIST Abschnitt 31: Konsole und Alarme als „nicht veröffentlicht“, CI behauptet | Abschnitt 31 neu schreiben: Konsole und Alarme als ausgeliefert (4.3.0) mit Verweis auf CLI.md und MONITORING.md; Tests: „lokal mit dem Testlauf `run-all.php` (alle Suiten), kein CI-Workflow“; einen 4.3.x-Stand ergänzen. | AP-436-22 | umgesetzt mit 4.3.6 |
| REFS-06 | niedrig | Verweis/Doku | DOC/plugins/LEITFADEN.md:66 | Plugin-Leitfaden beschreibt den 2026 entfernten ZIP-Upload | Zeile 66 ersetzen durch „Bereitstellen \| Dateisystem/Marketplace \| Ordner unter CMS/plugins/&lt;slug>/ ablegen, ZIP-Upload seit 4.3.4 entfernt“ und auf PLUGINS.md verweisen. | AP-436-22 | umgesetzt mit 4.3.6 |
| REFS-07 | niedrig | Verweis/Doku | DOC/admin/pages-posts/TABLES.md:4; CMS/admin/site-tables.php:199,243 | Kopfzeile von TABLES.md nennt die falsche CSRF-Aktion | TABLES.md:4 auf `admin_tables` korrigieren. | AP-436-22 | umgesetzt mit 4.3.6 |
| REFS-08 | niedrig | Verweis/Doku | CMS/admin/modules/security/SecurityAuditModule.php:519–540; DOC/admin/security/SECURITY-AUDIT.md:8,28–29 | Sicherheits-Audit-Prüfung „Reste abgebrochener Updates“ nicht dokumentiert | In SECURITY-AUDIT.md eine Tabellenzeile „Reste abgebrochener Updates“ ergänzen (seit 4.3.5; Schwelle 6 h; Bewertung wie update_swap; Behebung über update-recover.php oder Löschen nach Prüfung; Verweis auf UPDATES.md#abbruch-und-wiederherstellung) und die englische Einleitung in Zeile 8 um „Since 4.3.5 …“ erweitern. | AP-436-22 | umgesetzt mit 4.3.6 |
| REFS-09 | niedrig | Funktion | CMS/core/Services/Retention/MailRetention.php:85,87,97,98,118–127; CMS/lang/de.yaml:1777–1778; CMS/lang/en.yaml | Englische Oberfläche zeigt Mail-Löschregeln auf Deutsch (Schlüssel fehlen) (zusammengeführt mit REFS#9, GAP-REFS#3; Teil „Save Changes“ aus REFS#9 widerlegt: der Schlüssel existiert und wird übersetzt.) | Schlüssel `retention.rule.<regel>` und `retention.rule.<regel>_desc` für alle eingebauten Regeln (Core, Mail, Webhook, Rechnungen, Community) sowie `retention.rule.filter_hint` in `de.yaml` und `en.yaml` anlegen und `DataRetentionService::getRules()`, `MailRetention`, Webhook-, Invoice- und CommunityRetention darauf umstellen. „Save Changes“ ist ein vorhandener Schlüssel und bleibt; „Core Web Vitals“ bleibt als Eigenname. | AP-436-10 | umgesetzt mit 4.3.6 |
| REFS-10 | Hinweis | Best Practice | CMS/admin/modules/system/SupportModule.php; CMS/admin/views/system/support.php; CMS/admin/support.php | Toter Code: SupportModule mit View support.php | Beide Dateien löschen; CMSFILESTRUCTUR/FILELIST anpassen (Zahl der Admin-Dateien 421 → 419). Suite `release-4.1.0` (run.php:31) liest `views/system/support.php` und wird mit angepasst. | AP-436-21 | umgesetzt mit 4.3.6 |
| REFS-11 | Hinweis | Best Practice | CMS/admin/partials/editorjs-inline-boot.php | Toter Code: Partial editorjs-inline-boot.php | Datei löschen und die Dateilisten anpassen. | AP-436-21 | umgesetzt mit 4.3.6 |
| REFS-12 | Hinweis | Verweis/Doku | CMS/core/Services/ContentLanguageCopyService.php (290 Zeilen); DOC/core/SERVICES.md:33; CMS/admin/modules/posts/PostsModule.php:3532; CMS/admin/modules/pages/PagesModule.php:1434 | Toter Code: ContentLanguageCopyService, trotzdem in SERVICES.md beschrieben | Entweder die privaten Kopierroutinen in Posts- und PagesModule auf den Dienst umstellen (eine Implementierung) oder den Dienst löschen und SERVICES.md:33 sowie Suite `slugs` anpassen. | AP-436-21 | umgesetzt mit 4.3.6 |
| REFS-13 | niedrig | Fehler | CMS/admin/modules/security/SecurityAuditModule.php:657–700 | Sicherheits-Audit prüft ein Kontakt-Plugin, das nie geladen wird (gemeldet „Hinweis“) | Die Prüfung auf das integrierte Formular umstellen (Einstellungen für Honeypot, Captcha und Rate-Limit des Core-Kontaktformulars) oder sie entfernen. | AP-436-21 | umgesetzt mit 4.3.6 |
| REFS-14 | Hinweis | Best Practice | CMS/admin/documentation.php:77 (cms_admin_documentation_redirect); CMS/admin/theme-explorer.php:101 (cms_admin_theme_explorer_current_file); CMS/admin/orders.php:78 (cms_admin_orders_redirect); CMS/themes/cms-default/functions.php:2449 (meridian_get_category_post_count) | Unbenutzte Hilfsfunktionen in Admin und Theme | Funktionen entfernen. meridian_get_category_post_count nur behalten, wenn sie für Kind-Themes in THEME-DEVELOPMENT.md beschrieben ist, und dann eine Einzelabfrage pro Kategorie verwenden. | AP-436-21 | umgesetzt mit 4.3.6 |
| REFS-15 | Hinweis | Best Practice | CMS/lang/de.yaml:439, CMS/lang/en.yaml (forms.captcha.question); Präfixe cms_events.*, cms_experts.*, cms_companies.*, cms_speakers.* | Verwaister Sprachschlüssel forms.captcha.question und Plugin-Schlüssel im Core (zusammengeführt mit GAP-REFS#12; Teil „Save Changes“ aus GAP-REFS#12 widerlegt; 8 statt 9 ungenutzte Schlüssel.) | Die 8 ungenutzten Core-Schlüssel entfernen: `Settings`, `Posts`, `Pages`, `forms.captcha.question`, `forms.inbox.manage_forms`, `community.report.status.open`, `community.report.status.valid` und `community.report.status.invalid`. Alternativ die Statusanzeige der Community-Meldungen auf `community.report.status.*` vereinheitlichen. Die Plugin-Schlüssel (`cms_events.*`, `cms_experts.*`, `cms_companies.*`, `cms_speakers.*`) bleiben, weil `TranslationService` keine Plugin-Kataloge lädt; ihren Verbleib in der Übersetzungsdoku begründen. | AP-436-21 | umgesetzt mit 4.3.6 |
| REFS-16 | Hinweis | Verweis/Doku | DOC_PLAN/README.md:57; DOC_PLAN/STATUS.md:119; DOC_PLAN/v4.3/README.md:8; DOC_PLAN/v4.3/SOURCES.md:12; DOC_PLAN/v4.3/CARRYOVER-4.2X.md:3; dazu rund 36 Links in DOC_PLAN/v4.2/* (ROADMAP.md, MIGRATION-CMS-FORUM.md, HANDOFF-PR2-PR5.md) | Tote Links in DOC_PLAN auf die gelöschte ROADMAP und die Audit-Kataloge von 4.2 (zusammengeführt mit GAP-REFS#7) | Links auf die gelöschte ROADMAP und die 4.2-Kataloge auf `git show 7070b4eaf^:…` bzw. `DOC_PLAN/v4.2/README.md` umstellen oder als archiviert kennzeichnen. README-Verweise auf das Vollpaket bzw. den Git-Stand ändern. `MARKETPLACE.md` auf `RELEASE/PUBLIC/plugins/index.json` verweisen. | AP-436-22 | umgesetzt mit 4.3.6 |
| REFS-17 | Hinweis | Verweis/Doku | CMS/core/Debug.php:496; CMS/core/Services/BackupService.php:1750; DOC/INSTALLATION.md | Konfigurationskonstanten CMS_DEBUG_LOG_ALL_QUERIES und DB_COLLATE nicht dokumentiert | In INSTALLATION.md (DE/EN, Abschnitt Konfigurationskonstanten) beide eintragen: Standardwert, Wirkung, beim Debug-Schalter Warnung vor Logvolumen und personenbezogenen Daten in Queries. | AP-436-22 | umgesetzt mit 4.3.6 |
| REFS-18 | niedrig | Verweis/Doku | CMS/core/Services/Forms/FormSettings.php:57, :213-215; CMS/core/Services/Newsletter/NewsletterFrontendController.php:327-332; CMS/core/Services/CookieConsentService.php:74, :309; CMS/admin/modules/legal/LegalSitesModule.php:1715-1724; CMS/themes/cms-default/register.php:132 | Datenschutz-Link der Core-Formulare (Kontakt, Newsletter) und des Cookie-Banners fest auf /datenschutz, führt auf frischer Installation zu 404 | Datenschutz-URL zentral aus privacy_page_id ableiten (LegalPageLinks) und nur bei veröffentlichter Seite verlinken. In syncRelatedSettingsForType('privacy') auch forms.privacy_url setzen. register.php und CookieConsentService auf denselben Helfer umstellen. | AP-436-10 | umgesetzt mit 4.3.6 |
| REFS-19 | niedrig | Fehler | CMS/core/Routing/PublicRouter.php:137-139 (renderLogin → redirectToSafeTarget, Standard /member), :561-586 (renderRegister, renderForgotPassword, handleForgotPassword: redirect('/member')), :1132-1153 (resolveSuccessfulLoginRedirect/resolvePendingLoginRedirect liefern /member); CMS/core/Routing/MemberRouter.php:69-77 (renderMember leitet erneut weiter) | Weiterleitungskette mit zwei Sprüngen nach jeder Anmeldung und beim Aufruf von /cms-login, /cms-register, /cms-password-forgot im angemeldeten Zustand | Statt '/member' direkt MemberController::getHomePath() (/member/dashboard oder /member/profile) als Ziel verwenden, auch in resolveSuccessfulLoginRedirect und resolvePendingLoginRedirect. | AP-436-01 | umgesetzt mit 4.3.6 |
| REFS-20 | niedrig | Funktion | CMS/themes/cms-default/functions.php:764-768 (seedDefaultMenus, mobile: 'Anmelden' → meridian_auth_path('login')); CMS/themes/cms-default/header.php:300-318 (Menüeinträge ohne Prüfung des Anmeldestatus), :326-338 (eigene Links Konto/Abmelden bzw. Anmelden/Registrieren) | Standard-Mobilmenü von cms-default enthält einen festen Eintrag „Anmelden“: ohne Anmeldung doppelt, angemeldet sichtbar | Eintrag „Anmelden“ aus den Standardmenüs entfernen, weil header.php die Auth-Links selbst ausgibt. Alternativ Menüeinträge, die auf die Login-/Registrierungs-URL zeigen, bei angemeldeten Benutzern ausblenden. | AP-436-12 | umgesetzt mit 4.3.6 |
| REFS-21 | Hinweis | Verweis/Doku | CMS/admin/modules/system/DocumentationCatalog.php:103-131 (resolveLink: pathinfo('X.md#anker') ergibt die Endung 'md#anker' → '#'; '../' wird über die DOC-Wurzel hinaus nur abgeschnitten) | In-App-Dokumentation: 143 Links mit Anker werden zu „#“, 62 Links aus DOC/ heraus führen auf nicht vorhandene ?doc=-Dokumente | Anker vor der Endungsprüfung abtrennen und als '#'+Anker an die Admin-URL hängen. Ziele außerhalb von docsRoot als GitHub-URL (Repo/Branch aus DocumentationSync) oder als reinen Text ausgeben. | AP-436-21 | umgesetzt mit 4.3.6 |
| REFS-22 | Hinweis | Verweis/Doku | CMS/core/SchemaManager.php:38, :42, :74, :1792; CMS/core/Services/AdminMenu/ProfileLayouts.php:5; CMS/core/Services/Community/Support/CommunityCapabilities.php:14; CMS/core/Services/Security/PasswordPolicyService.php:9; Suite `admin-menu` (run.php:12, :23, :837); Suite `release-4.1.0` (run.php:3); Suite `security` (audit-410.php:4) | Code-Kommentare und Tests verweisen auf nicht mehr vorhandene Spezifikationen unter DOC/workflow/specs/ und DOC/audit/ | Pfade auf DOC_PLAN/… umstellen. Für DOC/audit/RELEASE-AUDIT-4.1.0-2026-11-15.md auf `git show 7070b4eaf^:…` verweisen wie AUDIT-4.3.md:4. | AP-436-22 | umgesetzt mit 4.3.6 |
| REFS-23 | Hinweis | Verweis/Doku | DOC/assets/README.md:213 („Build-Skript in `.github/deps/`, Eingabe ist die Lockdatei, `--verify` …, ein automatischer Test vergleicht … mit Lockdatei“), :227 („die genauen Stände stehen in `.github/deps/composer.lock`“); Kopf von CMS/assets/commonmark/commonmark.php:4 | DOC/assets/README.md beschreibt .github/deps/ als vorhanden, im Widerspruch zur Entfernung am 27.12.2026 | :213 und :227 wie :159 formulieren (früher .github/deps/, Stände jetzt in der Spalte Runtime-Stand). Kopfkommentar von commonmark.php beim nächsten Bundle-Bau anpassen. | AP-436-20 | umgesetzt mit 4.3.6 |
| REFS-24 | Hinweis | Best Practice | CMS/core/Router.php:296, :771-812 (CMS_M365LIC_Repository, CSRF-Ausnahme für /&lt;route_slug> und /&lt;route_slug>/eu-vergleich); CMS/core/Routing/AdminRouter.php:315-347 (CMS_M365Azure_Admin_Pages, CMS_M365Landing_Admin_Pages, CMS_M365MATRICES_Admin_Pages); CMS/admin/modules/security/SecurityAuditModule.php:657-668 (CMS_Contact_Frontend, CMS_CONTACT_PLUGIN_DIR); CMS/core/Services/SEOService.php:373 (Filter phinit_head_meta_data); CMS/views/knowledgebase/single.php:42, :66 (phinit_format_date, phinit_reading_time); CMS/admin/theme-editor.php:288 (phinit_customizer) | Core enthält Sonderwege für Plugins und Themes, die weder im Repository noch im Marktplatz existieren (M365-Plugins, Kontakt-Plugin, phinit-Theme) | Sonderwege entfernen oder durch generische Erweiterungspunkte ersetzen, z. B. Filter für CSRF-freie Routen mit Signaturprüfung im Plugin und den Menü-Fallback über cms_admin_menu. Totes phinit_head_meta_data entfernen. | AP-436-05 | umgesetzt mit 4.3.6 |
| REFS-25 | Hinweis | Fehler | CMS/admin/modules/system/SystemInfoModule.php:2691-2703 (loadLatestResponseTimeSnapshot); CMS/core/Services/MonitoringTrendService.php:36-58 (CREATE TABLE IF NOT EXISTS nur zur Laufzeit); CMS/core/SchemaManager.php (Tabelle fehlt); DOC/core/DATABASE-SCHEMA.md:343 | Fehlende Tabelle monitoring_trends wird abgefragt: Systeminfo/Monitor schreibt auf frischer Installation einen DB-Fehler ins Log | monitoring_trends in SchemaManager/MigrationManager aufnehmen (wie andere Tabellen in DATABASE-SCHEMA.md) oder vor der Abfrage MonitoringTrendService::ensureTables() bzw. eine Existenzprüfung ohne Log aufrufen. | AP-436-23 | umgesetzt mit 4.3.6 |
| REFS-26 | Hinweis | Verweis/Doku | CMS/themes/cms-default/functions.php:128-140 (outputLocalFonts); Erzeugung tatsächlich in CMS/admin/modules/themes/FontManagerModule.php:923-950 (uploads/fonts/&lt;slug>.css), Ausgabe in CMS/core/Bootstrap.php:821ff. | cms-default lädt assets/css/local-fonts.css, die keine Komponente erzeugt (toter Zweig) | Zweig entfernen (der Core gibt die lokalen Schriften im Hook head aus) oder auf die vom Font-Manager erzeugten Dateien umstellen. | AP-436-13 | umgesetzt mit 4.3.6 |

#### 4.12 AJS

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| AJS-01 | Hinweis | Sicherheit | CMS/assets/js/editor-init.js:348-375, :1132; CMS/assets/js/editor-blocks/timeline-block.js:108-112, :440; CMS/assets/js/editor-blocks/incident-block.js:184-188, :712 | Zeitleiste/Vorfallsanzeige schreiben Blockdaten ungeprüft als HTML in das Live-DOM; per Block-Zwischenablage einschleusbar (XSS ohne durchgesetzte CSP) (gemeldet „niedrig“) | - In beiden Tools in normalize()/normalizeItem() jedes HTML-Feld (text, impact, workaround, update.text …) mit derselben Inline-Bereinigung wie editor-init (sanitizeEditableHtml, über window.CmsEditorLinkRel o. ä. exportieren) säubern. - isEmptyHtml() auf einen inerten Container umstellen: `document.implementation.createHTMLDocument('')` oder `textContent`-Vergleich über einen `<template>`. - In normalizeBlock() für Registry-Blöcke eine optionale `definition.normalize` des Tools aufrufen. | AP-436-19 | umgesetzt mit 4.3.6 |
| AJS-02 | niedrig | Funktion | CMS/core/Services/EditorJs/EditorJsAssetService.php:53 (EDITOR_CSS_FILES = []), :541; CMS/member/partials/header.php:66-68; CMS/assets/css/admin.css:6408-6620 | Link-Eigenschaften (und Editor-Schnellleiste) im Mitgliederprofil ohne Styles: Panel liegt unformatiert am Seitenende | Panel- und Editor-UI-Styles in eine eigene Datei auslagern (z. B. assets/css/editor-ui.css) und über getEditorCssUrls()/EDITOR_CSS_FILES überall mitladen, wo EditorJsAssetService rendert. Alternativ den Mitgliederbereich admin-unabhängig mit diesen Regeln versorgen. | AP-436-19 | umgesetzt mit 4.3.6 |
| AJS-03 | niedrig | Fehler | CMS/assets/js/post-editor/sponsored.js:17, :33-35, :52-62; Gegenstück CMS/core/Services/PostPublishChecklistService.php:218-252 | Hinweis „Beitrag als Anzeige kennzeichnen?“ verschwindet nach dem Laden, wenn der sponsored-Link in einem HTML-Block steht | Im Client dieselbe Quelle wie auf dem Server prüfen: Beim Rendern und nach Änderungen editor.save() bzw. die Werte von raw-textareas mit derselben Regel testen. Alternativ das Server-Ergebnis als ODER-Bedingung behalten, bis ein Block ohne sponsored gespeichert wurde. | AP-436-19 | umgesetzt mit 4.3.6 |
| AJS-04 | niedrig | Best Practice | CMS/assets/js/editor-init.js:2561-2570 (closePicker/handleKeydown), :2668-2700 | Mediathek-Auswahl des Editors: aria-modal ohne Fokusfalle und ohne Fokus-Rückgabe | Auslöser beim Öffnen merken und in closePicker() fokussieren. Tab/Shift+Tab im Dialog halten wie in admin-hub-site-edit.js, oder ein natives &lt;dialog> mit showModal() verwenden. Den Escape-Listener in die Capture-Phase legen und stopPropagation aufrufen. | AP-436-19 | umgesetzt mit 4.3.6 |
| AJS-05 | niedrig | Funktion | CMS/assets/js/editor-init.js:3171, :3598, :4051 (libraryButton „Aus Mediathek wählen“; die Tool-Wrapper haben keine Tastatur-Isolation) | Enter auf Buttons in Bild-, Galerie- und Bild+Text-Block legt einen neuen Absatz an statt den Button auszulösen | An den Wrappern der eigenen Tools (image, imageGallery, mediaText) einen keydown-Listener setzen, der bei Fokus auf BUTTON/INPUT/SELECT/TEXTAREA stopPropagation() aufruft, analog zu bindKeyboardIsolation. | AP-436-19 | umgesetzt mit 4.3.6 |
| AJS-06 | niedrig | Best Practice | CMS/assets/js/admin-content-editor.js:169-178 (Markup role=dialog aria-modal=true), :206-230 (Öffnen/Schließen) | Dialog „Änderungen verwerfen?“: kein Fokus im Dialog, Tab in den Hintergrund, Escape wirkungslos | Natives &lt;dialog> mit setupDialog() aus post-editor/dialog.js verwenden (showModal: Fokusfalle, Escape, inert, Fokus-Rückgabe). Alternativ den Fokus auf „Abbrechen“ setzen, Tab halten, Escape schließen lassen und den Fokus an backLink zurückgeben. | AP-436-19 | umgesetzt mit 4.3.6 |
| AJS-07 | niedrig | Fehler | CMS/assets/js/admin-content-exchange.js:84-101 (exportDone), :137-163 (importDone), :31-39 (post ohne response.ok-Prüfung) | Inhaltsaustausch: Ergebnisabruf nach Export/Import ohne Fehlerbehandlung, Export-Knopf bleibt gesperrt | `.catch()` ergänzen, das den Button freigibt und `toast('danger', labels.error)` zeigt. Bei `!payload.success` payload.error anzeigen. In post() vor json() response.ok bzw. Content-Type prüfen. | AP-436-19 | umgesetzt mit 4.3.6 |
| AJS-08 | Hinweis | Funktion | CMS/assets/js/editor-link-properties.js:97-109 (completeUrl), CMS/assets/js/editor-init.js:433-452 (sanitizeEditableUrl) | Link-Panel: Adresse mit Port ohne Schema wird abgelehnt, E-Mail-Adresse oder Text mit Leerzeichen wird als relativer Link übernommen | - In completeUrl() `host:port` (Punkt im Host oder localhost, Port numerisch) zu https:// ergänzen. - Reine E-Mail-Adressen zu `mailto:` ergänzen. - Relative Adressen nur mit führendem `/`, `./`, `../`, `#` oder `?` zulassen, Leerzeichen ablehnen. | AP-436-19 | umgesetzt mit 4.3.6 |
| AJS-09 | Hinweis | Fehler | CMS/assets/js/editor-link-properties.js:161-163 (linkScope), :552-554; CMS/core/Services/Content/LinkRelPolicy.php:149-152 | Link-Panel zeigt `/\host` als „Interner Link“, der Server wertet die Adresse als extern | In linkScope() wie auf dem Server zuerst `\` durch `/` ersetzen, Tab/CR/LF entfernen und dann klassifizieren. Optional `/\` in sanitizeEditableUrl zu `//` normalisieren. | AP-436-19 | umgesetzt mit 4.3.6 |
| AJS-10 | Hinweis | Best Practice | CMS/assets/js/editor-init.js:274-278 (logInfo); CMS/assets/js/admin-content-editor.js:36-49 (logEditor 'log'), :616-617 ([EditorJS][Debug]), :3783, :3789 | Unbedingte Debug-Ausgaben des Editors in der Konsole (Produktivbetrieb) | info/log nur ausgeben, wenn ein Debug-Schalter gesetzt ist (z. B. `data-cms-debug` am &lt;body>, nur bei CMS_DEBUG gesetzt); warn/error unverändert lassen. | AP-436-19 | umgesetzt mit 4.3.6 |
| AJS-11 | Hinweis | Best Practice | CMS/assets/js/editor-link-properties.js:269-284 (checkbox()), CMS/assets/css/admin.css:6498-6502 | Link-Panel: Checkboxen der Linkbeziehung unter WCAG 2.5.8 (Zielgröße 24 px) | Zeilenabstand .cms-link-props__check auf mindestens 24 px erhöhen bzw. min-height: 24px setzen, oder das ganze Label als Trefferfläche (display:flex, min-height 24px) gestalten. | AP-436-19 | umgesetzt mit 4.3.6 |
| AJS-12 | Hinweis | Best Practice | CMS/assets/js/admin.js:744, :823 | Taxonomie-Panel setzt Fehlermeldungen per innerHTML zusammen (latente Senke) | Zeilen per textContent und createElement('br') aufbauen, wie in cmsAlert (footer.php). | AP-436-19 | umgesetzt mit 4.3.6 |

#### 4.13 AIHUB

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| AIHUB-03 | niedrig | Leistung | CMS/plugins/cms-importer/cms-importer.php:77-81 (init an cms_init); CMS/plugins/cms-importer/includes/class-importer.php:50-170 (create_tables, ensure_* mit SHOW COLUMNS :134/:147/:160) | cms-importer führt bei jedem Request 3× CREATE TABLE und 3× SHOW COLUMNS aus | Tabellen nur bei Aktivierung bzw. über eine gespeicherte Schemaversion (Option) anlegen/migrieren; ensure_* nur bei Versionswechsel ausführen. | AP-436-16 | umgesetzt mit 4.3.6 |
| AIHUB-04 | niedrig | Funktion | CMS/plugins/cms-importer/includes/class-admin.php:1179-1187 (Ordner-Import), :625-632 und :771-778 (Upload) | Gültige WXR-Datei mit frühem &lt;svg> wird als image/svg+xml abgewiesen | Für .xml zusätzlich image/svg+xml zulassen, wenn der Wurzelknoten &lt;rss> mit WXR-Namespace ist (z. B. XMLReader erster Elementname), statt nur der finfo-Erkennung zu vertrauen. | AP-436-16 | umgesetzt mit 4.3.6 |
| AIHUB-05 | niedrig | Fehler | CMS/plugins/cms-importer/includes/trait-admin-cleanup.php:211-263 (cleanup_posts_entries), :317-350 (cleanup_pages_entries); Vergleich cleanup_content_entries :65-128 | Einzelbereinigung Beiträge/Seiten hinterlässt verwaiste abhängige Datensätze | Abhängigen-Bereinigung aus cleanup_content_entries in eine gemeinsame Methode auslagern und in beiden Einzelvarianten mit content_type 'post' bzw. 'page' aufrufen. | AP-436-16 | umgesetzt mit 4.3.6 |
| AIHUB-06 | niedrig | Best Practice | CMS/plugins/cms-importer/includes/class-admin.php:815-833 (process_admin_request); trait-admin-cleanup.php:65 ff. | Bereinigungsaktionen ohne JobLock/Transaktion neben laufenden Schritt-Importen | Vor Bereinigung denselben JobLock wie der Schritt-Import nehmen bzw. bei laufendem Import ablehnen; Mehrfach-DELETEs in eine Transaktion fassen. | AP-436-16 | umgesetzt mit 4.3.6 |
| AIHUB-07 | niedrig | Leistung | CMS/plugins/cms-importer/includes/class-admin.php:510-545 (continue_import) | Schritt-Import parst die komplette WXR in jedem Schritt erneut, vor der Sperre | Lock zuerst nehmen; geparste Items einmalig in import_items/Zwischenspeicher ablegen oder mit XMLReader ab Offset streamen. | AP-436-16 | umgesetzt mit 4.3.6 |
| AIHUB-08 | niedrig | Leistung | CMS/core/Services/AI/EditorJsTranslationPipeline.php:13-15, :234 (looksUntranslated-Retry); AiExecutionService (Retry ganzer Operation); QuotaAwareAiProvider | Eine Übersetzungsanfrage kann über 200 kostenpflichtige Provider-Aufrufe auslösen | Obergrenze Provider-Aufrufe je Operation (z. B. 3× Batchanzahl, max. 40) einführen und Einzel-Retries bei looksUntranslated nur einmal pro Batch, nicht pro Segment; Aufrufe zusätzlich gegen die Benutzerquote zählen. | AP-436-18 | umgesetzt mit 4.3.6 |
| AIHUB-09 | Hinweis | Best Practice | CMS/core/Services/AI/AiSettingsService.php:298-362 (saveProviders, Secret nur bei neuem Wert ersetzt :339-350); CMS/admin/modules/system/AiServicesModule.php:510-521 | Gespeicherter API-Key bleibt bei Änderung des Provider-Endpunkts erhalten | Bei geändertem Endpoint-Host das Secret verwerfen oder Neueingabe erzwingen (wie bei Passwort-Feldern für SMTP-Host-Wechsel üblich). | AP-436-18 | umgesetzt mit 4.3.6 |
| AIHUB-10 | Hinweis | Verweis/Doku | CMS/includes/functions/roles.php:151-154, :204-207; CMS/admin/modules/users/RolesModule.php:672; CMS/admin/ai-generate-seo-metadata.php, ai-translate-editorjs.php (isAdmin-Prüfung zuerst); DOC/admin/users-groups/RBAC.md:38 | use_ai_*-Capabilities der Rolle editor sind wirkungslos | Entweder Caps aus Standardrollen/RBAC.md entfernen bzw. als „derzeit nur Admin“ kennzeichnen oder Endpunkte bewusst für Redakteure öffnen. | AP-436-18 | umgesetzt mit 4.3.6 |
| AIHUB-11 | Hinweis | Best Practice | CMS/core/Services/AI/SeoMetadataGenerationPipeline.php:292; CMS/core/Services/AI/ContentDraftGenerationPipeline.php:209 | SEO- und Entwurfs-Pipeline lassen entity-kodierte, ungeschlossene Tags stehen | Nach dem Dekodieren erneut strip_tags anwenden bzw. „<“ entfernen; Fall in Suite `ai-injection` aufnehmen. | AP-436-18 | umgesetzt mit 4.3.6 |
| AIHUB-12 | Hinweis | Verweis/Doku | CMS/core/Router.php:705-740 (Alias-Redirect); CMS/includes/functions/options-runtime.php:505-600; DOC/admin/pages-posts/HUBSITES.md:58 | Hub-Domains liefern die gesamte Installation aus | Dokumentation an Redirect-Verhalten anpassen; optional Nicht-Hub-Pfade unter Hub-Domains per 301 auf die Hauptdomain umleiten (Login/Admin immer). | AP-436-05 | umgesetzt mit 4.3.6 |
| AIHUB-13 | Hinweis | Leistung | CMS/core/Services/SiteTable/SiteTableRepository.php:73-104 (getHubTableByDomain lädt alle Hub-Zeilen inkl. columns_json/rows_json); CMS/core/Services/SiteTableService.php:138; SiteTableHubRenderer.php:35-50 | Fremder Host-Header löst je Request eine Abfrage aller Hub-Zeilen aus | Domain→ID-Zuordnung als kleine gecachte Map (Option/Cache) pflegen und nur id/settings_json selektieren; Ergebnis je Request memoizen. | AP-436-09 | umgesetzt mit 4.3.6 |
| AIHUB-14 | Hinweis | Leistung | CMS/core/Services/AI/AiQuotaService.php:26, :220-255 | AiQuotaService führt CREATE TABLE IF NOT EXISTS bei jeder Instanziierung aus | Tabelle ausschließlich über SchemaManager/Migration anlegen; ensureTable entfernen oder einmal per statischem Flag. | AP-436-18 | umgesetzt mit 4.3.6 |
| AIHUB-15 | Hinweis | Fehler | CMS/core/Services/AI/Providers/OpenAiCompatibleProvider.php:137; CMS/core/Services/AI/Providers/AzureOpenAiProvider.php:152 | Provider-Fehlerauswertung erzeugt „Array to string conversion“ | Nur skalare Werte übernehmen: is_string-Prüfung je Kandidat, sonst json_encode gekürzt oder generischer Text. | AP-436-18 | umgesetzt mit 4.3.6 |

#### 4.14 RACE

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| RACE-02 | niedrig | Umgehung/Einschleusen | CMS/core/Security.php:672 (checkDbRateLimit: SELECT COUNT) und :776 (recordDbRateLimitAttempt: getrenntes INSERT). Aufrufer mit Lücke zwischen Prüfen und Zählen: CMS/core/Services/CommentService.php:142 und :675-707 (Zählung über comments), INSERT erst :162; CMS/core/Routing/PublicRouter.php:651/:656 (register); CMS/core/Services/CmsAuthPageService.php:669/:703-704 (forgot_password_request) und :796/:823-824 (reset); CMS/core/Routing/ThemeRouter.php:195/:210 (site_search); CMS/core/Routing/PaymentRouter.php:45/:50; CMS/core/Auth/AuthManager.php:151/:157,:179 (passkey_login); CMS/orders.php:373/:449 (vier Abfragen dazwischen, Zählung nur bei Erfolg); dasselbe Muster in ApiRouter.php:78/81 und :121/124, EmailChangeService.php:130/133, EmailVerificationService.php:226/253, Auth.php:1544/1552 und :1599/1602 | Rate-Limits nach dem Muster „prüfen, dann zählen“ lassen unter Parallelität mehr Versuche durch als erlaubt (Kommentare bis +60 %) | Zentral in Security eine atomare Reservierung `consumeDbRateLimit($ip, $action, $max, $window, $user = '')`: zuerst INSERT, dann `SELECT COUNT(*) … <= $max` (wie FormSpamGuard und Auth::login), bei Ablehnung oder Erfolg optional releaseDbRateLimitAttempt(). Alternativ GET_LOCK(CONCAT(prefix,'rl:',action,':',ip),1) um Prüfen und Zählen legen. Alle genannten Aufrufer umstellen. CommentService::isRateLimited zählt erst nach dem INSERT; deshalb vor der Prüfung einen login_attempts-Eintrag `comment` je IP/E-Mail reservieren oder das INSERT unter GET_LOCK('comment:'.ip) ausführen. orders.php zählt vor dem INSERT, nicht nur bei Erfolg. | AP-436-17 | umgesetzt mit 4.3.6 |
| RACE-03 | niedrig | Umgehung/Einschleusen | CMS/core/Services/Newsletter/NewsletterRepository.php:257-259 (send_confirmation nach confirmationResendWait() auf gelesener Zeile), :302-305 (markConfirmationSent erst nach dem Versand), :312-318; CMS/core/Services/Newsletter/NewsletterMailer.php:141-147 (direkter Versand, erst danach UPDATE optin_sent_at); CMS/core/Services/Newsletter/NewsletterFrontendController.php:136-141 | Newsletter: Sendesperre je Empfänger (eine Bestätigungsmail je 10 Minuten) greift bei parallelen Anmeldungen nicht | Den Versand vor dem Senden atomar beanspruchen: `UPDATE newsletter_subscribers SET optin_sent_at = NOW() WHERE id = ? AND status = 'pending' AND (optin_sent_at IS NULL OR optin_sent_at < NOW() - INTERVAL 600 SECOND)`. Nur bei rowCount() === 1 senden, bei einem Versandfehler optin_sent_at auf den alten Wert zurücksetzen. Die IP-Grenze in NewsletterFrontendController::rateLimited auf ein atomares Zählen umstellen (siehe Befund Rate-Limits). | AP-436-17 | umgesetzt mit 4.3.6 |
| RACE-04 | niedrig | Umgehung/Einschleusen | CMS/core/Services/EmailChangeService.php:42-43 (REQUEST_LIMIT 5 je Konto und Stunde), :129-133 (nur Kennung uid:&lt;id>), :145-147 und :419-433 (sendConfirmationMail an neue, unbestätigte Adresse ohne Empfängergrenze), Grenze je Adresse nur für belegte Adressen :437-445; Einstieg CMS/core/Services/MemberService.php:130; Registrierung 5 je 15 min und IP in CMS/core/Routing/PublicRouter.php:651, ohne Mailbestätigung im Standard (Konten sofort active) | E-Mail-Änderung als Mail-Kanone: keine Grenze je Empfänger, 5 Bestätigungsmails je Konto und Stunde an jede beliebige Adresse | Zusätzlich zur Kontogrenze eine atomare Grenze je Zieladresse für Bestätigungsmails, etwa `addr:<lower(email)>` mit 3 je Stunde über claim-artiges record→check wie FormSpamGuard::claimConfirmation(). Über der Grenze den Antrag speichern, aber keine weitere Mail senden (Meldung „Link bereits versendet“). Optional ebenso den Hinweis an die bisherige Adresse begrenzen. | AP-436-17 | umgesetzt mit 4.3.6 |
| RACE-05 | Hinweis | Umgehung/Einschleusen | CMS/core/Services/Security/Captcha/MathChallenge.php:62-71 (question als Klartext), :78-82 (field: Frage im &lt;label>), :47-55 (check); CMS/core/Services/Security/Captcha/ProofOfWorkProvider.php:80-92 (verify: Rechenaufgabe immer gültige Alternative); CMS/core/Services/Security/Captcha/ImageProvider.php:77-88; Einsatz u. a. CMS/core/Routing/PublicRouter.php:658-662, CMS/core/Services/Forms/FormSpamGuard.php:155 | Captcha per Skript ohne Rechenaufwand lösbar: Proof-of-Work und Bild-Captcha nehmen immer auch die Rechenaufgabe an, die als Klartext im HTML steht (gemeldet „niedrig“) | Die barrierefreie Alternative nicht kostenlos machen. Rechenaufgaben-Lösungen je IP atomar zählen (z. B. `captcha_math` 3 je Stunde), darüber nur noch PoW annehmen. Oder die Rechenaufgabe erst serverseitig freigeben, wenn der Client den PoW-Fehlschlag meldet, und dann mit Mindestwartezeit. In der Doku (Changelog 4.2.0 „Captcha“, Admin-Hinweis bei register_captcha) offen sagen, dass das Captcha gegen gezielte Skripte nur bremst. | AP-436-17 | umgesetzt mit 4.3.6 |
| RACE-06 | Hinweis | Fehler | CMS/core/Services/AntispamService.php:203-207 (SELECT … FROM spam_blacklist, Fehler abgefangen, aber von Database::prepare() geloggt); Tabelle entsteht nur in CMS/admin/modules/security/AntispamModule.php:23-41 (runSchemaOnce beim Öffnen der Admin-Seite), weder im Installer noch im SchemaManager | Frische Installation ohne Tabelle spam_blacklist: jede anonyme Kommentar- und Formulareinsendung schreibt einen Datenbankfehler ins error.log | spam_blacklist in SchemaManager/Installer anlegen (mit uniq_type_value) und per Migration nachziehen; AntispamService vor dem SELECT auf die Existenz prüfen (Ergebnis im Options-Cache) statt den Fehler zu loggen. | AP-436-23 | umgesetzt mit 4.3.6 |

#### 4.15 PRIV

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| PRIV-02 | niedrig | Funktion | CMS/core/Services/UserService.php:374-417 (deleteUser hard: nur cms_user_deleted), CMS/admin/modules/users/UsersModule.php:1002-1005; Handler nur auf dsgvo_delete_data: CMS/core/Services/FeatureHooks/FormHooks.php:79, NewsletterHooks.php:65, FeedHooks.php:78; Doku CMS/core/Services/UserDataEraser.php:7-9, DOC/admin/users-groups/USERS.md:77 | Endgültiges Löschen über die Benutzerverwaltung löst dsgvo_delete_data nicht aus: Formulareinsendungen, Newsletter-Abo (weiter aktiv) und Feed-Abos bleiben (gemeldet „mittel“) | In UserService::deleteUser($id, true) vor dem Löschen zusätzlich Hooks::doAction('dsgvo_delete_data', $id, $email) mit der E-Mail des Kontos feuern, oder Forms, Newsletter und Feeds zusätzlich auf cms_user_deleted registrieren. Die Handler sind idempotent. USERS.md:77 entsprechend ergänzen. | AP-436-10 | umgesetzt mit 4.3.6 |
| PRIV-03 | niedrig | Funktion | CMS/core/Services/AccountPrivacyExport.php:69, :117 (pruneExports nur in handleExport, KEEP_DAYS=30); CMS/core/Services/Invoices/InvoicePrivacy.php:53; CMS/admin/modules/legal/DeletionRequestsModule.php:157-240 | Datenschutz-Exportdateien (Konto, Rechnungen) werden weder vom Cron aufgeräumt noch bei der Löschung des Kontos entfernt | AccountPrivacyExport::pruneExports und das Pendant in InvoicePrivacy auf einen täglichen Cron-Hook hängen (wie die Formular- und Newsletter-Exporte). In executeDeletion bzw. per dsgvo_delete_data die Exportdateien der betroffenen user_id/E-Mail löschen (Dateiname oder Index-Datei führen). | AP-436-10 | umgesetzt mit 4.3.6 |
| PRIV-04 | niedrig | Best Practice | CMS/core/Services/DataRetentionService.php:34-48 (Regelliste), CMS/core/Auth.php:229-261 (Registry, Löschung nur bei Logout/Passwortwechsel/revokeAll), CMS/core/Security.php:697-701 (Aufräumen nur zufällig 1:20 bei neuem Fehlversuch), CmsAuthPageService.php:749/860/872 (password_resets nur bei Nutzung/Neuanforderung) | Keine Aufbewahrungsregel für cms_sessions, password_resets und login_attempts: abgelaufene Einträge mit IP, User-Agent und E-Mail bleiben unbegrenzt | DataRetentionService um Regeln erweitern: cms_sessions mit expires_at < NOW() bzw. last_activity älter als Sitzungsdauer, password_resets mit expires_at < NOW(), login_attempts älter als Lockout-Fenster + 1 Tag, abgelaufene pending_email_*/email_verification_*-Metas. Optional Abmeldungen nach X Tagen auf einen E-Mail-Hash (Sperrliste) reduzieren. | AP-436-10 | umgesetzt mit 4.3.6 |
| PRIV-05 | niedrig | Funktion | CMS/core/Services/UserDataEraser.php (TABLES/NULLIFY), CMS/admin/modules/legal/DeletionRequestsModule.php:157-240, DOC/admin/legal/DELETION-REQUESTS.md:39 | Kontolöschung lässt Uploads des Mitglieds und weitere Tabellen mit user_id/IP/UA unberührt | UserDataEraser erweitern: page_views/core_web_vitals user_id auf NULL setzen bzw. Zeilen löschen, theme_customizations löschen, password_resets/login_attempts per E-Mail löschen, Ordner uploads/member/user-&lt;id> und uploads/editorjs/user-&lt;id> samt cms_media-Zeilen entfernen (oder als Option). security_log/workflow-Einträge als Protokolle dokumentieren oder pseudonymisieren. | AP-436-10 | umgesetzt mit 4.3.6 |
| PRIV-06 | niedrig | Sicherheit | CMS/core/Services/CryptoService.php:70-71 (weakKey), :170ff. (encrypt ohne Abbruch), :586-591; CMS/config/app.php:42-43 (Platzhalter); einzige Anzeige CMS/core/Services/BackupService.php:3099 | CryptoService verschlüsselt mit öffentlich ableitbarem Schlüssel, wenn AUTH_KEY/SECURE_AUTH_KEY noch Platzhalter sind; Warnung nur im Backup-Status | Bei hasWeakKey() das Speichern neuer Geheimnisse verweigern oder zumindest im Sicherheits-Audit (SecurityAuditModule, StoredSecretKeyReport::summarize) und im Systemstatus als kritisch melden. Optional beim ersten Start einen zufälligen CMS_ENCRYPTION_KEY erzeugen und in config/app.php schreiben. | AP-436-10 | umgesetzt mit 4.3.6 |

#### 4.16 CSV

| ID | Schwere | Art | Fundstelle | Kurzbeschreibung | Fix | Paket | Stand |
|---|---|---|---|---|---|---|---|
| CSV-01 | niedrig | Funktion | CMS/admin/modules/newsletter/NewsletterModule.php:283 (Export-Kopf email; first_name; last_name; status; segment; language; source; …), :441-456 (Import liest positionsweise $cols[3] als Thema, ignoriert die Kopfzeile); CMS/lang/de.yaml:2671 (Hinweis „E-Mail; Vorname; Nachname; Thema“) | Newsletter: exportierte Abonnenten-CSV lässt sich nicht verlustfrei wieder importieren (Spalte 4 = Status wird als Thema gelesen) (gemeldet „Hinweis“) | Den Import über die Kopfzeile zuordnen (wie CsvExchange::parse mit headerAliases: email, first_name, last_name, segment/thema, language). Ohne Kopfzeile bleibt die bisherige Reihenfolge. Alternativ den Export auf das dokumentierte Importformat umstellen (email;first_name;last_name;segment;…). | AP-436-17 | umgesetzt mit 4.3.6 |

### 5. Arbeitspakete

**Alle Befunde werden in 4.3.6 umgesetzt** (Stand 28.12.2026: alle 23 Pakete umgesetzt mit 4.3.6). Das hat der Betreiber entschieden. Es gilt für jede Schwere einschließlich der Hinweise: 179 Befunde in 23 Paketen, jeder Befund in genau einem Paket.

Die Pakete sind für die **parallele Umsetzung in getrennten Git-Worktrees** geschnitten:
- Jedes Paket besitzt seine Dateien.
- Überschneidungen sind auf wenige große Dateien begrenzt (Tabelle unten).
- Reihenfolge nach Schwere.
- Jedes Paket ist für einen Bearbeiter in einem Durchgang bemessen, mit 2 bis 13 Befunden.
- Große Themen (Theme, Leistung, Verweise) sind nach Teilsystem geteilt.

**Regeln für alle Pakete:**
- Vor der Änderung den Befund am aktuellen Stand nachstellen. Jeder Befund bekommt einen Regressionstest, der ohne die Änderung scheitert.
- Changelog-Text liefert jedes Paket im PR. In `Changelog.md` trägt ihn erst die Integration ein; ebenso hebt sie die DOC-Köpfe auf 4.3.6.
- Sprachschlüssel in `CMS/lang/de.yaml` und `en.yaml` nur blockweise anhängen, keine bestehenden umsortieren.
- Schemaänderungen nur in AP-436-23. Abhängige Pakete müssen ohne die neuen Indizes korrekt (nur langsamer) laufen.
- In DOC keine Pfade auf TESTS, nur Suite-Namen.
- Gesamtlauf aller Suiten nach der Integration, zusätzlich Suite `core-performance` auf MariaDB 10.11 und MySQL 8.0.

**Gemeinsam berührte Dateien und Zusammenführung:**

| Datei | Pakete | Regel |
|---|---|---|
| `CMS/core/Routing/ThemeRouter.php` | 04, 03, 05, 09 | 04 besitzt Blog, Kategorie-, Tag- und Autorenarchiv. 03 ändert nur `serveSitemapFile`, 05 nur Vorschau und Header in `renderBlogSingle`, 09 nur die Site-Table-Export-Route. Zusammenführen nach 04. |
| `CMS/themes/cms-default/functions.php` | 13, 12, 11, 04, 21 | Reihenfolge 13 → 12 → 11. 04 ändert nur `meridian_get_tags`, 21 entfernt nur unbenutzte Hilfsfunktionen und kommt zuletzt. |
| `CMS/themes/cms-default/blog-single.php`, `home.php`, `header.php`, `footer.php`, `style.css`, `blog.php` | 11, 12, 13, 14, 04 | Theme-Pakete in der Reihenfolge 13 → 12 → 11. 14 ändert nur die Kommentarliste, 04 nur den Paginator in `blog.php` und die Sortierung in `home.php`. |
| `CMS/includes/functions/options-runtime.php` | 05, 06, 14 | 05 ändert `cms_runtime_host`, 06 `cms_escape_like`, 14 die Inline-CSP-Laufzeit. Getrennte Funktionen. |
| `CMS/lang/de.yaml`, `CMS/lang/en.yaml` | 10, 21 (dazu neue Schlüssel aus 11 … 13, 17) | Nur anhängen; 21 entfernt Schlüssel und kommt zuletzt. |
| `CMS/admin/modules/pages/PagesModule.php` | 05, 15 | 05 ändert die Eindeutigkeitsprüfung `slug_en`, 15 die Liste. |
| `CMS/core/Services/UserService.php` | 10, 15 | 10 ändert `deleteUser`, 15 die Seitenberechnung. |
| `CMS/includes/functions/roles.php`, `DOC/admin/users-groups/RBAC.md` | 02, 18 | 02 ergänzt `invoices.manage`, 18 kennzeichnet `use_ai_*`. |
| `CMS/admin/modules/settings/SettingsModule.php` | 07, 21 | 07 ändert den Writer, 21 nur Beschriftung und Hilfetext der Zeitzone. |
| `CMS/member/includes/class-member-controller.php` | 01, 09 | 01 ändert die Passkey-Registrierung, 09 die Nachrichten. |
| `DOC/INSTALLATION.md` | 07, 22, 19 | 07 ändert nginx-Regeln und Uploads-CSP, 22 die Konstanten-Tabelle, 19 ergänzt nur einen Absatz zu Kompression und Cache-Zeiten der Admin-Assets. |
| `CMS/orders.php` | 02, 17 | 02 besitzt die Datei (Bootstrap, Checkout, Bestätigungsmail). 17 ändert nur die Zählung des Ratenlimits vor dem INSERT und kommt nach 02. |
| `CMS/core/Services/CommentService.php` | 14, 17 | 14 ändert das Laden der Kommentarliste (seitenweise), 17 nur die Ratenlimit-Reservierung vor dem INSERT. |
| `CMS/themes/cms-default/register.php` | 12, 10 | 12 ändert die Texte (THEME-27), 10 nur den Datenschutz-Link (REFS-18). Entfernt 12 die Vorlage, entfällt die Änderung aus 10. |
| `CMS/core/SchemaManager.php` | 23, 22 | 22 ändert nur Kommentare und kommt nach 23. |

**Zusammenführungsreihenfolge:**
1. AP-436-23 (Schema).
2. Danach AP-436-01 … 10 in Nummernfolge.
3. Die Theme-Pakete 13 → 12 → 11.
4. Danach AP-436-14 … 22.
5. Zuletzt: die Theme-Version (AP-436-13, THEME-26) und die Minifizierung (AP-436-19, PERF-15) nach allen Theme- bzw. JS-Änderungen. Die Release-Werkzeuge aus AP-436-07 erst für den Bau von 4.3.6.

**Übersicht:**

| Paket | Titel | Befunde | höchste Schwere | Anzahl | Aufwand | Entscheidung | Stand |
|---|---|---|---|---:|---|---|---|
| AP-436-01 | Anmeldung: MFA-Zwang auch für Passkey-Konten, Passkey-Registrierung, Login-Weiterleitung | AUTH-01, AUTH-02, AUTH-03, AUTH-05, REFS-19 | hoch | 5 | M (1–3 Tage) | F8-3 | umgesetzt mit 4.3.6 |
| AP-436-02 | Checkout `orders.php` und Rechnungsrechte | RACE-01, ACCESS-07, ACCESS-06 | hoch | 3 | M (1–3 Tage) | F8-10 | umgesetzt mit 4.3.6 |
| AP-436-03 | Sitemap und SEO-Dienste | PERF-01, PERF-12, PERF-17, CORE-12 | hoch | 4 | M (1–3 Tage) | – | umgesetzt mit 4.3.6 |
| AP-436-04 | Blog, Archive und Schlagwörter (Routing und Abfragen) | PERF-19, CORE-01, PERF-20, PERF-02, PERF-21, PERF-05, CORE-07, PERF-18 | hoch | 8 | L (3–5 Tage) | – | umgesetzt mit 4.3.6 |
| AP-436-05 | Router, Sichtbarkeit, Weiterleitungen und Cache-Header | CORE-02, CORE-03, CORE-05, CORE-08, CORE-10, CORE-15, PERF-06, PERF-11, REFS-24, AIHUB-12 | mittel | 10 | L (3–5 Tage) | F8-12, F8-13 | umgesetzt mit 4.3.6 |
| AP-436-06 | Sicherung, Datenbankwartung und Datenbankschicht | INJECT-01, INJECT-02, FILES-02, CORE-06, INJECT-03, INJECT-04, FILES-07 | mittel | 7 | M (1–3 Tage) | – | umgesetzt mit 4.3.6 |
| AP-436-07 | Core-Update, Installer, Betrieb und Release-Werkzeuge | UPD-01, UPD-02, UPD-03, UPD-04, UPD-05, FILES-08, UPD-07, UPD-08, UPD-09, UPD-10, FILES-09 | mittel | 11 | L (3–5 Tage) | F8-5 | umgesetzt mit 4.3.6 |
| AP-436-08 | Medien und Uploads | FILES-01, FILES-03, FILES-04, FILES-05, FILES-06, FILES-10, FILES-11, INJECT-05 | mittel | 8 | M (1–3 Tage) | – | umgesetzt mit 4.3.6 |
| AP-436-09 | Site-Tables, Hub-Sites, Mitgliedernachrichten und API | ACCESS-01, AIHUB-02, ACCESS-02, ACCESS-03, ACCESS-04, ACCESS-05, AIHUB-13 | mittel | 7 | M (1–3 Tage) | F8-9 | umgesetzt mit 4.3.6 |
| AP-436-10 | Datenschutz: Sitzungskennungen, Löschung, Aufbewahrung, Schlüssel | PRIV-01, PRIV-02, PRIV-03, PRIV-04, PRIV-05, PRIV-06, REFS-09, REFS-18 | mittel | 8 | L (3–5 Tage) | F8-11 | umgesetzt mit 4.3.6 |
| AP-436-11 | cms-default: Barrierefreiheit, Darstellung und Skript | THEME-03, THEME-04, THEME-05, THEME-08, THEME-09, THEME-13, THEME-14, THEME-23, THEME-24, THEME-29 | mittel | 10 | M (1–3 Tage) | – | umgesetzt mit 4.3.6 |
| AP-436-12 | cms-default: Sprache `/en`, Navigation und Standardtexte | CORE-04, THEME-06, THEME-10, THEME-11, THEME-19, THEME-22, REFS-20, THEME-12, THEME-25, THEME-27 | mittel | 10 | L (3–5 Tage) | F8-6 | umgesetzt mit 4.3.6 |
| AP-436-13 | cms-default: Vorlagen, Bilder, Auszüge und Theme-Version | THEME-01, THEME-02, THEME-07, THEME-15, THEME-16, THEME-20, THEME-21, PERF-10, THEME-17, THEME-18, THEME-26, THEME-28, REFS-26 | mittel | 13 | L (3–5 Tage) | – | umgesetzt mit 4.3.6 |
| AP-436-14 | Suche, Autolinker, Kommentare und Frontend-Ladeleistung | PERF-22, PERF-04, CORE-11, PERF-07, PERF-23, PERF-24, PERF-14, PERF-16, PERF-25, PERF-26 | mittel | 10 | L (3–5 Tage) | – | umgesetzt mit 4.3.6 |
| AP-436-15 | Admin-Listen, Dashboard und Benutzerliste | PERF-03, PERF-08, PERF-13, PERF-09, CORE-13 | mittel | 5 | M (1–3 Tage) | – | umgesetzt mit 4.3.6 |
| AP-436-16 | Plugin cms-importer: Bereinigung, Erkennung, Schritt-Import | AIHUB-01, AIHUB-03, AIHUB-04, AIHUB-05, AIHUB-06, AIHUB-07 | mittel | 6 | M (1–3 Tage) | – | umgesetzt mit 4.3.6 |
| AP-436-17 | Missbrauchsschutz: Ratenlimits, Newsletter, E-Mail-Änderung, Captcha | AUTH-04, RACE-02, RACE-03, RACE-04, CSV-01, RACE-05, CORE-16 | niedrig | 7 | M (1–3 Tage) | F8-7 | umgesetzt mit 4.3.6 |
| AP-436-18 | KI-Dienste | AIHUB-08, AIHUB-09, AIHUB-10, AIHUB-11, AIHUB-14, AIHUB-15 | niedrig | 6 | M (1–3 Tage) | F8-8 | umgesetzt mit 4.3.6 |
| AP-436-19 | Admin-Editor JavaScript und Admin-Assets | AJS-02, AJS-03, AJS-04, AJS-05, AJS-06, AJS-07, AJS-01, AJS-08, AJS-09, AJS-10, AJS-11, AJS-12, PERF-15 | niedrig | 13 | L (3–5 Tage) | – | umgesetzt mit 4.3.6 |
| AP-436-20 | Sanitizer, Bibliotheken und PDF | XSS-01, DEPS-01, DEPS-02, DEPS-03, DEPS-04, REFS-23 | niedrig | 6 | S (bis 1 Tag) | – | umgesetzt mit 4.3.6 |
| AP-436-21 | System, Einstellungen, Hooks, toter Code und Sprachkataloge | REFS-13, CORE-09, CORE-14, REFS-10, REFS-11, REFS-12, REFS-14, REFS-15, REFS-21 | niedrig | 9 | M (1–3 Tage) | F8-4 | umgesetzt mit 4.3.6 |
| AP-436-22 | Dokumentation und Verweise | REFS-01, REFS-03, REFS-04, REFS-05, REFS-06, REFS-07, REFS-08, REFS-02, REFS-16, REFS-17, REFS-22 | niedrig | 11 | S (bis 1 Tag) | – | umgesetzt mit 4.3.6 |
| AP-436-23 | Datenbankschema v29: Indizes, fehlende Tabellen, Datenübernahmen (Basis) | RACE-06, REFS-25 | Hinweis | 2 | M (1–3 Tage) | F8-1 | umgesetzt mit 4.3.6 |

#### AP-436-01 · Anmeldung: MFA-Zwang auch für Passkey-Konten, Passkey-Registrierung, Login-Weiterleitung

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| AUTH-01 | hoch | Umgehung/Einschleusen | `isMfaEnabled()` durch eine Prüfung „hat irgendeinen zweiten Faktor“ ersetzen (TOTP oder Passkey). Bei Passwort-, LDAP- und Entra-Anmeldung eines Kontos mit Passkey als einzigem Faktor die MFA-Challenge mit Passkey-Assertion verlangen (Challenge-Seite um Passkey erweitern, Flag in `completeAuthenticatedSession`/`completePendingLogin`). Konten ohne Faktor laufen wie bisher in die Pflichteinrichtung. |
| AUTH-02 | niedrig | Verweis/Doku | Standard laut F8-3: Doku (`SECURITY.md`) und Changelog-Verweis korrigieren, `cms_device` als Hilfscookie für verzögerte Sitzungen beschreiben. Nur bei anderer Entscheidung: Durchsetzung mit `forceExpireSession`. |
| AUTH-03 | Hinweis | Fehler | Rückgabe prüfen: `if ($db->insert(...) === false) { throw new \RuntimeException('Passkey konnte nicht gespeichert werden.'); }`; |
| AUTH-05 | Hinweis | Best Practice | Zeitstempel mitschreiben und wie beim Login nach 5 Minuten verwerfen. |
| REFS-19 | niedrig | Fehler | Statt '/member' direkt MemberController::getHomePath() (/member/dashboard oder /member/profile) als Ziel verwenden, auch in resolveSuccessfulLoginRedirect und resolvePendingLoginRedirect. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Auth.php`, `CMS/core/Auth/AuthManager.php`, `CMS/core/Auth/SSO/EntraSsoService.php`, `CMS/core/Auth/Passkey/WebAuthnAdapter.php`, `CMS/member/includes/class-member-controller.php`, `CMS/core/Routing/PublicRouter.php`, `DOC/core/SECURITY.md`, `CMS/core/Services/Security/MfaEnforcementService.php`, `CMS/core/Routing/MemberRouter.php`
- **Tests:** Suite `mfa-enforcement`, Suite `security`, Suite `sso-entra`, Suite `ldap-login`, Suite `login-showcase`; neue Fälle: Passkey-only-Konto unter MFA-Richtlinie per Passwort, LDAP und Entra (ohne Assertion kein Login), Registrierung mit Schreibfehler meldet Fehler, abgelaufene Registrierungs-Challenge, Login ohne Zwischen-Weiterleitung
- **Risiken:** Konten mit nur Passkey, die sich bisher per Passwort ohne zweiten Faktor anmelden, brauchen danach ihren Passkey; Hinweis im Changelog. Entra-Rückkehr darf beim zusätzlichen Schritt `state` nicht verlieren.
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** F8-3 (Geräte-Cookie: Doku statt Durchsetzung)

#### AP-436-02 · Checkout `orders.php` und Rechnungsrechte

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| RACE-01 | hoch | Fehler | `orders.php` über den normalen Bootstrap starten (Sitzung, `Security::init`, Hilfsfunktionen) bzw. den Checkout als Route im `PublicRouter` bedienen; danach CSRF, Ratenlimit und Ausgabe-Helfer wie überall. Regressionstest ruft den echten Einstieg per HTTP auf. |
| ACCESS-07 | Hinweis | Umgehung/Einschleusen | Bestätigungsmail für Gäste nur nach Double-Opt-in senden oder den Kundennamen nicht in den Mailtext übernehmen bzw. auf Buchstaben, Leerzeichen und Bindestrich begrenzen und kürzen. Zusätzlich ein Limit je Empfängeradresse (z. B. 3 je Tag). |
| ACCESS-06 | Hinweis | Best Practice | Neue Fähigkeit `invoices.manage` für Anlegen, Stornieren und Neu-Senden; Einstellungen nur mit `manage_settings`. `invoices.view` bleibt lesend (Standard laut F8-10). |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/orders.php`, `CMS/admin/invoices.php`, `CMS/includes/functions/roles.php`, `DOC/admin/subscription/INVOICES.md`, `DOC/admin/users-groups/RBAC.md`
- **Tests:** Suite `payments`, Suite `invoices`, Suite `security`; neue Suite `checkout` (HTTP-Ende-zu-Ende über `orders.php`: Formular, CSRF, Bestellung, Mail an Kunde, Ratenlimit)
- **Risiken:** Der Checkout war seit dem Umbau ohne Bootstrap defekt; der Test muss den Einstieg per HTTP prüfen, nicht die Dienste direkt. Rollen mit `invoices.view` verlieren Schreibaktionen. Die Bootstrap-Variante in `orders.php` wählen; eine Checkout-Route im `PublicRouter` würde eine Datei von AP-436-01 berühren.
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** F8-10 (Schreibrechte bei Rechnungen)

#### AP-436-03 · Sitemap und SEO-Dienste

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| PERF-01 | hoch | Leistung | Teil-Sitemaps je 25.000 URLs (posts-1.xml, posts-2.xml …) erzeugen, Index aus den tatsächlich geschriebenen Dateien bauen; Fehler beim Schreiben nicht als leeren Index cachen, sondern alten Stand weiter ausliefern. Neuaufbau nur per Cron oder nach Speichern, nicht bei jedem Aufruf. |
| PERF-12 | Hinweis | Best Practice | Die Sitemap-TTL über CacheManager::sendResponseHeaders('public', 3600) setzen, damit alle Header konsistent sind, und ETag/Last-Modified aus dem mtime der Bundle-Datei mitsenden. |
| PERF-17 | niedrig | Funktion | Den Inhalt vor dem Scan dekodieren: bei JSON json_decode und die Block-Texte extrahieren, oder EditorJsRenderer verwenden. Alternativ die Regex auf href=\\?["'] erweitern. Für den Scan nur id, slug und content in Blöcken laden. |
| CORE-12 | niedrig | Fehler | Canonical aus routingUri bzw. Permalink des Objekts bilden oder nicht-kanonische Pfade per 301 normalisieren. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Services/SitemapService.php`, `CMS/core/Services/SEO/SeoSitemapService.php`, `CMS/assets/melbahja-seo/src/Sitemap/LinksBuilder.php`, `CMS/core/Services/SeoBrokenLinkService.php`, `CMS/core/Services/SEO/SeoHeadRenderer.php`, `CMS/core/Routing/ThemeRouter.php`, `CMS/core/Services/SEO/SeoAuditService.php`
- **Tests:** Suite `core-performance`, Suite `feeds-design`, Suite `link-rel`; neue Suite `sitemap` (25.500 Beiträge: Index mit zwei Teilen, zweiter Aufruf ohne Neuaufbau, einheitliche Cache-Header; Broken-Link-Scan findet Links in Editor.js-JSON; Canonical normalisiert)
- **Risiken:** `ThemeRouter::serveSitemapFile` liegt in derselben Datei wie AP-436-04 und AP-436-05; nur diese Methode ändern. Suchmaschinen sehen neue Teil-Sitemap-Namen; `sitemap:regenerate` und robots.txt prüfen.
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** nein

#### AP-436-04 · Blog, Archive und Schlagwörter (Routing und Abfragen)

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| PERF-19 | hoch | Fehler | Zählung in SQL (`COUNT(DISTINCT post_id) … GROUP BY slug ORDER BY cnt DESC LIMIT n`), Neuaufbau außerhalb des Requests oder alten Cache-Wert behalten; `meridian_get_tags` lädt nur die angezeigten Einträge. Legacy-Spalte `posts.tags` wird nicht mehr gelesen (Datenübernahme in AP-436-23). |
| CORE-01 | mittel | Fehler | `renderBlog` liest wie alle anderen Archive `page ?? p`; Paginator, Canonical und rel prev/next bleiben bei `?page=N`, Basis-URL in `blog.php` mit `/en`-Präfix. Suite `core-performance` „Blog Seite 50“ misst danach wirklich Seite 50 (GAP-PERF#15). |
| PERF-20 | mittel | Leistung | Blogliste per Deferred Join (`SELECT id … ORDER BY published_at DESC, id DESC LIMIT/OFFSET`, danach Zeilen per `IN`), Seite über der letzten Seite liefert 404 statt Klemmung (zusammen mit CORE-07). |
| PERF-02 | mittel | Leistung | Fallback auf `p.tags` entfällt, sobald die Übernahme nach `post_tag_rel` gelaufen ist (Option aus AP-436-23); bis dahin Negativergebnis je Slug cachen. |
| PERF-21 | mittel | Leistung | `SELECT 1 … LIMIT 1` statt COUNT, Sortierung `published_at DESC, id DESC` wie im Blog; Index `(author_id, status, published_at)` und Befüllen von `published_at` liefert AP-436-23. |
| PERF-05 | mittel | Bekannte Lücke | STRAIGHT_JOIN beziehungsweise die Reihenfolge Kategorie-Relation zuerst auch ohne q verwenden, wie es Feed und Admin-API bereits tun, oder einen Index-Hint auf idx_status_published setzen. |
| CORE-07 | niedrig | Fehler | Gleichstand-Regel `id DESC` an allen Listen (Blog, Startseite, Archive). Statt `COALESCE(published_at, created_at)` direkt nach `published_at` sortieren, das AP-436-23 für alle veröffentlichten Beiträge befüllt (Index bleibt nutzbar). Seitenzahl über der letzten Seite im Blog wie in den Archiven mit 404 beantworten. |
| PERF-18 | Hinweis | Leistung | Tag-Feed und Tag-Archiv sortieren über die Spalte `sort_at` in `post_tag_rel` mit Index `(tag_id, sort_at)` (Spalte und Befüllung aus AP-436-23, gepflegt beim Speichern eines Beitrags); EXPLAIN ohne filesort als Test. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Routing/ThemeRouter.php`, `CMS/core/Routing/ThemeArchiveRepository.php`, `CMS/core/Services/FeedService.php`, `CMS/themes/cms-default/blog.php`, `CMS/themes/cms-default/functions.php`, `CMS/themes/cms-default/home.php`
- **Tests:** Suite `core-performance`, Suite `content-visibility`, Suite `theme-contract`, Suite `feeds-design`; neue Fälle in `core-performance`: Blog Seite 50 per `?p` und `?page`, Seite hinter der letzten 404, Tag-Übersicht bei 60.000 Beiträgen mit 128 MB, unbekannter Tag ohne Vollscan (EXPLAIN), Autorenarchiv, MySQL-8.0-Lauf Kategorie-Archiv grün
- **Risiken:** Größtes Konfliktrisiko in `ThemeRouter.php` (auch AP-436-03, -05, -09); dieses Paket besitzt `renderBlog`, Kategorie-, Tag- und Autorenarchiv. MySQL-8.0-Plan nur mit eigenem Lauf belegen. Sortierung ändert die Reihenfolge bei gleichen Zeitstempeln.
- **Aufwand:** L (3–5 Tage)
- **Abhängigkeit:** Indizes, `published_at`-Befüllung und Übernahme der Legacy-Schlagwörter kommen aus AP-436-23; der Code muss auch ohne sie korrekt (nur langsamer) laufen.
- **Entscheidung nötig:** nein

#### AP-436-05 · Router, Sichtbarkeit, Weiterleitungen und Cache-Header

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| CORE-02 | mittel | Fehler | Private Seiten für berechtigte Benutzer auch bei Standard-Permalinks ausliefern; Entwurfsvorschau für Admins/Redakteure über denselben Pfad wie Beiträge (Sichtbarkeitsprüfung zentral im Router). |
| CORE-03 | mittel | Fehler | Beim Anlegen Regeln mit source_path = neuer Zielpfad löschen oder deaktivieren, weil der Inhalt dort jetzt wieder lebt. Zusätzlich vorhandene Regeln, die auf die alte Quelle zeigen, auf das neue Ziel umschreiben (Ketten auflösen). |
| CORE-05 | niedrig | Fehler | Bei 429 und beim Login-Redirect sendResponseHeaders('private') setzen. Für 404 eine kurze oder keine öffentliche Cache-Dauer verwenden (z. B. in render404 public_no_cache). |
| CORE-08 | niedrig | Fehler | `ORDER BY (slug_en = ?) DESC, id ASC`. Eindeutigkeit über beide Spalten beim Speichern (slug gegen slug_en anderer Datensätze und umgekehrt), ebenso für Beiträge. |
| CORE-10 | niedrig | Fehler | PDOException und DB-Ausnahmen weiterwerfen bzw. renderError(503) mit Retry-After. Nur „nicht gefunden“ als 404. |
| CORE-15 | Hinweis | Best Practice | Nur skalare Werte und Arrays zulassen (Typprüfung in set) oder auf beiden Ebenen gleich serialisieren. |
| PERF-06 | niedrig | Leistung | `sendConditionalPublicPageHeaders` auch für Beiträge, Startseite, `/blog` und Archive (ETag aus Inhaltsversion); Aufrufzähler nicht per `UPDATE` bei jedem Aufruf, sondern gepuffert (Cron oder Beacon). |
| PERF-11 | Hinweis | Best Practice | Im public-Profil header_remove('Pragma') aufrufen oder Pragma nur im private/no-store-Profil setzen und beim Wechsel entfernen. |
| REFS-24 | Hinweis | Best Practice | Standard laut F8-12: Sonderwege für fremde Plugins (M365-Lizenzen, Kontakt-Plugin, `phinit_head_meta_data`) durch generische Filter ersetzen (CSRF-freie Plugin-Routen mit Signaturprüfung im Plugin, Menü-Fallback über `cms_admin_menu`); im Changelog ankündigen. |
| AIHUB-12 | Hinweis | Verweis/Doku | Standard laut F8-13: Login, Admin und Mitgliederbereich unter Hub-Domains per 301 auf die Hauptdomain; übrige Pfade wie bisher, Verhalten in `MULTISITES.md` beschreiben. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Router.php`, `CMS/core/PageManager.php`, `CMS/core/Services/RedirectService.php`, `CMS/core/CacheManager.php`, `CMS/config.php`, `CMS/core/Routing/ThemeRouter.php`, `CMS/admin/modules/pages/PagesModule.php`, `CMS/core/Routing/AdminRouter.php`, `CMS/core/Services/SEOService.php`, `CMS/views/knowledgebase/single.php`, `CMS/admin/theme-editor.php`, `CMS/includes/functions/options-runtime.php`, `DOC/admin/pages-posts/HUBSITES.md`, `DOC/admin/system-settings/MULTISITES.md`
- **Tests:** Suite `content-visibility`, Suite `slugs`, Suite `admin-redirects`, Suite `security`, Suite `core-performance`; neue Fälle: private Seite für Mitglied/Anonym, Entwurfsvorschau Admin, Slug A→B→A ohne Schleife, 404/429 mit `no-store`, EN-Slug `en` mit Rangfolge, DB-Fehler ergibt 503, kein `Pragma` bei `public`, 304 auf Beitrag, Hub-Domain `/admin` → 301
- **Risiken:** `Router.php` ist zentral; Reihenfolge der Prüfungen (Weiterleitung, Sichtbarkeit, Cache-Header) nicht verändern, ohne Suite `content-visibility` voll laufen zu lassen. Fremde Plugins, die die Core-Sonderwege nutzen, brauchen den neuen Filter (F8-12). `renderBlogSingle` in `ThemeRouter.php` nur für den Aufruf der Header ändern.
- **Aufwand:** L (3–5 Tage)
- **Entscheidung nötig:** F8-12 (Plugin-Sonderwege), F8-13 (Hub-Domains)

#### AP-436-06 · Sicherung, Datenbankwartung und Datenbankschicht

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| INJECT-01 | mittel | Fehler | Sicherung nur über Tabellen mit dem Präfix der Installation (`SHOW TABLES LIKE` mit escaptem Präfix und exakter Nachprüfung); Wiederherstellung verweigert Dumps mit fremden Tabellen bzw. überspringt sie und meldet es. |
| INJECT-02 | niedrig | Fehler | Präfix escapen: `str_replace(['\\','_','%'], ['\\\\','\\_','\\%'], $prefix) . '%'`. Am besten zusätzlich in PHP mit `str_starts_with($row['table_name'], $prefix)` filtern; das bleibt auch unter NO_BACKSLASH_ESCAPES korrekt. |
| FILES-02 | niedrig | Fehler | In restoreFilesArchive vor dem Tausch is_link($livePath) prüfen. Bei einem Symlink nicht umbenennen, sondern den Inhalt im Linkziel ersetzen: Staging-Ordner neben realpath(Ziel) anlegen und dort tauschen. |
| CORE-06 | niedrig | Fehler | lastStatement in execute(), query() und delete() setzen oder in den Aufrufern rowCount() des zurückgegebenen Statements nutzen. cleanupOrphans entfernen oder korrigieren. |
| INJECT-03 | Hinweis | Best Practice | Methoden auf SystemService::repairTables()/optimizeTables() umleiten oder entfernen. Falls sie bleiben: auf Tabellen mit dem eigenen Präfix filtern und Bezeichner mit verdoppelten Backticks quoten. |
| INJECT-04 | Hinweis | Best Practice | `cms_escape_like()` mit explizitem `ESCAPE '!'` (oder Prüfung von `NO_BACKSLASH_ESCAPES`) und alle Aufrufer angleichen; nur die Funktion in `options-runtime.php` ändern. |
| FILES-07 | Hinweis | Best Practice | Duplikatschlüssel mit mb_strtolower(Normalizer::normalize($name, NFC)) bilden oder nach dem Entpacken wie UpdateService::assertExtractedEntriesComplete Größe und CRC32 je Eintrag prüfen. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Services/BackupService.php`, `CMS/core/Services/SystemService.php`, `CMS/core/Services/StatusService.php`, `CMS/core/Database.php`, `CMS/includes/functions/options-runtime.php`, `CMS/admin/modules/seo/PerformanceModule.php`, `CMS/core/Services/Landing/LandingRepository.php`
- **Tests:** Suite `backup-restore`, Suite `cli`, Suite `ops`, Suite `functions`; neue Fälle: zweite Installation mit anderem Präfix und `_` im Präfix in derselben DB bleibt bei Sicherung, Restore, OPTIMIZE/REPAIR unberührt; symlinktes `uploads/` bleibt nach Restore Symlink; `affected_rows()` nach `execute()`; LIKE unter `NO_BACKSLASH_ESCAPES`
- **Risiken:** Bestehende Sicherungen mit fremden Tabellen müssen weiter wiederherstellbar sein (nur eigene Tabellen einspielen, Rest melden). `options-runtime.php` teilen sich AP-436-05 (Host) und AP-436-14 (CSP-Laufzeit); nur `cms_escape_like` ändern.
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** nein

#### AP-436-07 · Core-Update, Installer, Betrieb und Release-Werkzeuge

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| UPD-01 | mittel | Fehler | Tausch auf Allowlist: nur Einträge entfernen, die im alten Paket-Manifest standen; unbekannte Einträge (`.well-known`, `.user.ini`, `robots.txt`, `*.html`) bleiben. Abweichende `.htaccess` als `.htaccess.bak-<Version>` sichern und in der Warnzentrale melden; `UPDATES.md` ergänzen. |
| UPD-02 | niedrig | Umgehung/Einschleusen | In guardInstalledInstaller() für den Web-Zugriff dieselbe Kette wie in update.php verwenden: Bootstrap mit Session, MfaEnforcementService::enforceOnEntryPoint('/install.php'), Recht manage_settings. Für reinstall zusätzlich das Admin-Passwort abfragen. |
| UPD-03 | niedrig | Fehler | Unbekannte define()-Zeilen der alten Datei in einen markierten Block „Eigene Konstanten“ übernehmen, oder nur gezielt patchen wie in SettingsModule. |
| UPD-04 | Hinweis | Best Practice | Standard laut F8-5: `cron.php` als root mit Warnung im Log, in `status`/`check` und als Alarm; harte Sperre mit `CMS_CRON_ALLOW_ROOT` für 4.4 ankündigen. Angezeigter Cron-Befehl mit Webserver-Benutzer. |
| UPD-05 | Hinweis | Sicherheit | Den Freitext-Regex an SENSITIVE_KEY_PATTERN angleichen (Schlüssel mit _pass/_pwd/cookie/otp/hmac/signature, Trenner = : oder Leerzeichen, JSON-Schlüssel, define('…PASS…')). |
| FILES-08 | Hinweis | Best Practice | Staging- und Rollback-Ordner `365cms_upd_*` mit `.htaccess deny` und Zufallsnamen anlegen bzw. außerhalb des Webroots (`CMS/private/`) stagen; nginx-Regel in `INSTALLATION.md` (zusammengeführt mit UPD-06). |
| UPD-07 | Hinweis | Best Practice | Dieselbe Prüfung ^\d+\.\d+\.\d+$ in checkCoreUpdates() verwenden. Bei Abweichung das Update als nicht verfügbar melden und den Fehler protokollieren. |
| UPD-08 | Hinweis | Fehler | Alle Eingaben (Manifest, update.zip, full.zip, Seed-Katalog) vor dem Löschen prüfen. In ein temporäres Verzeichnis bauen und erst am Ende atomar umbenennen. Fehlendes full.zip als Fehler behandeln (oder nur mit --no-full zulassen). |
| UPD-09 | Hinweis | Best Practice | Im Prüfmodus immer hash_file('sha256', update.zip) mit checksum_sha256 aus RELEASE-, PUBLIC- und CMS/update.json vergleichen. |
| UPD-10 | Hinweis | Sicherheit | `<Files "update.json">` mit `Require all denied` in `CMS/.htaccess` und die passende nginx-Regel in `DOC/INSTALLATION.md` ergänzen. Der Teil zu `/health` ist widerlegt und entfällt. |
| FILES-09 | Hinweis | Verweis/Doku | In CMS/.htaccess für CMS_UPLOAD_REQUEST die CSP der nginx-Doku setzen (`Header always set Content-Security-Policy "default-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Services/UpdateService.php`, `CMS/install/InstallerController.php`, `CMS/install/InstallerService.php`, `CMS/cron.php`, `CMS/core/Logger.php`, `CMS/core/Ops/Redactor.php`, `RELEASE/tools/build-public.php`, `RELEASE/tools/build-release.php`, `CMS/.htaccess`, `DOC/INSTALLATION.md`, `DOC/admin/system-settings/UPDATES.md`, `CMS/update.php`, `CMS/admin/modules/settings/SettingsModule.php`
- **Tests:** Suite `update-swap`, Suite `release-package`, Suite `ops`, Suite `cli`, Suite `security`, Suite `mfa-enforcement`; neue Fälle: Tausch erhält Fremddateien und sichert `.htaccess`; `install.php` verlangt MFA/Re-Auth; Writer erhält manuelle Konstanten; Redactor maskiert gängige Token-Formate; `build-public.php` lässt PUBLIC bei fehlendem Manifest unverändert; `--check` erkennt falsche Manifest-Prüfsumme
- **Risiken:** Update-Tausch ist sicherheitskritisch; Rollback-Pfad mit Suite `update-swap` vollständig prüfen. Die Release-Werkzeuge erst nach den übrigen Paketen für den 4.3.6-Bau verwenden.
- **Aufwand:** L (3–5 Tage)
- **Entscheidung nötig:** F8-5 (`cron.php` als root)

#### AP-436-08 · Medien und Uploads

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| FILES-01 | mittel | Fehler | In MediaService::uploadFile den Pfad aus $result['path'] übernehmen (wie uploadManagedFile, Zeilen 1758-1762) und den relativen Pfad (oder result) an den Aufrufer zurückgeben. |
| FILES-03 | niedrig | Umgehung/Einschleusen | Die erzeugte Vorlage an CMS/uploads/.htaccess angleichen: `Options -Indexes -MultiViews`, FilesMatch mit (?i), Regel für versteckte Dateien `^\.`, Ausweichregel mit IfModule !mod_authz_core.c. Bei Bildmustern ebenfalls (?i). |
| FILES-04 | niedrig | Leistung | Nur schreiben, wenn sich der Inhalt unterscheidet (vorher hash_equals mit file_get_contents), und den Aufruf aus dem Konstruktor in das Speichern der Medien-Einstellungen bzw. in Installation/Update verlegen. |
| FILES-05 | niedrig | Umgehung/Einschleusen | Im Mitglieder-Zweig von EditorJsMediaService vor storeUploadedFile denselben Ablauf wie in FileUploadService verwenden: MemberUploadQuota::lock(userId), belegte Bytes von member/user-&lt;id> plus editorjs/user-&lt;id> ermitteln, allows() prüfen, nach dem Speichern … |
| FILES-06 | Hinweis | Funktion | (?i) in beiden FilesMatch-Mustern ergänzen oder lowercase_filenames standardmäßig einschalten. |
| FILES-10 | Hinweis | Best Practice | Sonderfall und Konstante entfernen, bei Update alte uploads/.elfinder-Ordner aufräumen oder in der Sicherheitsprüfung als Altbestand melden. |
| FILES-11 | Hinweis | Best Practice | Vor copy() `if (is_link($target)) { Fehler }` ergänzen oder per tempnam + rename im Zielordner schreiben. |
| INJECT-05 | Hinweis | Umgehung/Einschleusen | Security::checkDbRateLimit pro Nutzer-ID für fetch_link/fetch_image ergänzen (z. B. 30/10 min). |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Services/MediaService.php`, `CMS/core/Services/EditorJs/EditorJsMediaService.php`, `CMS/core/Services/MediaDeliveryService.php`, `CMS/core/Services/Exchange/MediaExchangeProvider.php`, `CMS/core/Services/EditorJs/EditorJsRequestGuard.php`, `CMS/core/Services/Media/UploadHandler.php`, `CMS/core/Services/EditorJs/EditorJsUploadService.php`, `CMS/core/Services/FileUploadService.php`, `CMS/core/Services/EditorJs/EditorJsRemoteMediaService.php`
- **Tests:** Suite `media-images`, Suite `media-avif`, Suite `media-usage`, Suite `security`, Suite `member-area`, Suite `editorjs-blocks`; neue Fälle: Editor.js-Upload mit Datumsordner ohne EXIF/GPS, mit WebP/AVIF und richtiger URL; `.htaccess` nur bei Änderung geschrieben und strengere mitgelieferte Fassung bleibt; Kontingent gilt für Editor.js; `.JPG` inline; Import schreibt nicht durch Symlink; `fetch_link`-Limit
- **Risiken:** Bestehende falsche URLs aus Editor.js-Uploads in Inhalten: Reparatur der gespeicherten Pfade (Migration über den Medien-Verwendungsindex) mit einplanen.
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** nein

#### AP-436-09 · Site-Tables, Hub-Sites, Mitgliedernachrichten und API

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| ACCESS-01 | mittel | Fehler | Eine aufrufbare Closure übergeben: `$this->tableRenderer->streamExport($table, $format, $respectFrontendPermissions, fn (string $v): string => $this->sanitizeSlug($v));` (alternativ `$this->sanitizeSlug(...)`). |
| AIHUB-02 | mittel | Fehler | Beim Überschreiben die hub_domains (und andere installationsspezifische Schlüssel) des Ziels beibehalten; ungültige JSON-Felder als Fehler/Überspringen behandeln statt NULL zu schreiben. |
| ACCESS-02 | niedrig | Sicherheit | Export nur erlauben, wenn die Tabelle in mindestens einem öffentlich sichtbaren Inhalt eingebunden ist (Abgleich der Shortcode- und Block-Verwendung mit cms_post_publication_where bzw. status='published') oder der Betrachter manage_site_tables besitzt. |
| ACCESS-03 | niedrig | Umgehung/Einschleusen | Standard laut F8-9: Empfänger nur über Benutzernamen oder Auswahl aus Konten, die Nachrichten erlauben; keine Auflösung per E-Mail oder roher ID; private Profile nur nach vorherigem Kontakt; einheitliche Rückmeldung. |
| ACCESS-04 | niedrig | Funktion | In der Thread-Ansicht (MemberController::getThread oder MessageService::getThread) für die angezeigten Nachrichten mit recipient_id = aktueller Nutzer gesammelt `UPDATE … SET is_read=1, read_at=NOW() WHERE (id=? OR parent_id=?) AND recipient_id=? AND … |
| ACCESS-05 | niedrig | Sicherheit | In handlePages für Nutzer ohne manage_pages dieselbe Spaltenliste ausgeben wie PageManager::search, als gemeinsame Konstante. Am besten eine eigene Abfrage getPublicPageBySlug() mit expliziter Spaltenliste. |
| AIHUB-13 | Hinweis | Leistung | Domain→ID-Zuordnung als kleine gecachte Map (Option/Cache) pflegen und nur id/settings_json selektieren; Ergebnis je Request memoizen. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Services/SiteTableService.php`, `CMS/core/Services/SiteTable/SiteTableRepository.php`, `CMS/core/Services/Exchange/HubSiteExchangeProvider.php`, `CMS/core/Services/MemberService.php`, `CMS/core/Services/MessageService.php`, `CMS/core/Api.php`, `CMS/core/Services/SiteTable/SiteTableTableRenderer.php`, `CMS/core/Routing/ThemeRouter.php`, `CMS/member/includes/class-member-controller.php`, `CMS/member/messages.php`
- **Tests:** Suite `member-area`, Suite `content-visibility`, Suite `security`; neue Suite `site-tables` (Export CSV/JSON 200, nur öffentlich eingebundene Tabellen anonym), neue Fälle: Exchange „überschreiben“ erhält Hub-Domains, Nachricht an E-Mail-Adresse abgewiesen, Thread öffnen setzt gelesen, `/api/v1/pages` ohne interne Felder, fremder Host ohne Hub-Abfrage
- **Risiken:** Export-Route liegt in `ThemeRouter.php` (nur die Export-Methode ändern). Nachrichten-Empfängerauflösung ändert ein sichtbares Verhalten im Mitgliederbereich (F8-9). Die Spaltenliste für `/api/v1/pages` in `Api.php` halten; `PageManager.php` gehört AP-436-05 (CORE-08).
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** F8-9 (wer darf private Profile anschreiben)

#### AP-436-10 · Datenschutz: Sitzungskennungen, Löschung, Aufbewahrung, Schlüssel

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| PRIV-01 | mittel | Sicherheit | Statt `session_id()` einen HMAC-Besucherschlüssel speichern (`hash_hmac('sha256', session_id(), Geheimnis)`, 32 Zeichen); Bestandsdaten hasht AP-436-23 einmalig. Statistik nutzt nur `COUNT(DISTINCT)` und bleibt gleich. |
| PRIV-02 | niedrig | Funktion | In UserService::deleteUser($id, true) vor dem Löschen zusätzlich Hooks::doAction('dsgvo_delete_data', $id, $email) mit der E-Mail des Kontos feuern, oder Forms, Newsletter und Feeds zusätzlich auf cms_user_deleted registrieren. Die Handler sind idempotent. |
| PRIV-03 | niedrig | Funktion | AccountPrivacyExport::pruneExports und das Pendant in InvoicePrivacy auf einen täglichen Cron-Hook hängen (wie die Formular- und Newsletter-Exporte). In executeDeletion bzw. |
| PRIV-04 | niedrig | Best Practice | DataRetentionService um Regeln erweitern: cms_sessions mit expires_at < NOW() bzw. last_activity älter als Sitzungsdauer, password_resets mit expires_at < NOW(), login_attempts älter als Lockout-Fenster + 1 Tag, abgelaufene … |
| PRIV-05 | niedrig | Funktion | Standard laut F8-11: `UserDataEraser` löscht `uploads/member/user-<id>` und `uploads/editorjs/user-<id>` samt `cms_media`-Zeilen, setzt `user_id` in `page_views`/`core_web_vitals` auf NULL, löscht `theme_customizations`, `password_resets`, `login_attempts` der Adresse. |
| PRIV-06 | niedrig | Sicherheit | Bei schwachem Schlüssel neue Geheimnisse nicht speichern, im Sicherheits-Audit und Systemstatus als kritisch melden; Installer erzeugt `CMS_ENCRYPTION_KEY`. |
| REFS-09 | niedrig | Funktion | Eingebaute Lösch- und Mail-Löschregeln über Sprachschlüssel (`retention.rule.*`) statt deutscher Literale; „Save Changes“ ist korrekt und bleibt. |
| REFS-18 | niedrig | Verweis/Doku | Datenschutz-URL zentral aus privacy_page_id ableiten (LegalPageLinks) und nur bei veröffentlichter Seite verlinken. In syncRelatedSettingsForType('privacy') auch forms.privacy_url setzen. register.php und CookieConsentService auf denselben Helfer umstellen. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Services/TrackingService.php`, `CMS/core/Services/CoreWebVitalsService.php`, `CMS/core/Services/UserService.php`, `CMS/core/Services/UserDataEraser.php`, `CMS/core/Services/AccountPrivacyExport.php`, `CMS/core/Services/DataRetentionService.php`, `CMS/core/Services/Retention/MailRetention.php`, `CMS/core/Services/CryptoService.php`, `CMS/core/Services/Forms/FormSettings.php`, `CMS/lang/de.yaml`, `CMS/lang/en.yaml`, `DOC/admin/legal/DATA-RETENTION.md`, `CMS/admin/modules/legal/DeletionRequestsModule.php`, `CMS/core/Services/FeatureHooks/FormHooks.php`, `CMS/core/Services/Payments/InvoicePrivacy.php`, `CMS/core/Services/CookieConsentService.php`, `CMS/admin/modules/legal/LegalSitesModule.php`, `CMS/core/Services/Security/StoredSecretKeyReport.php`, `DOC/admin/legal/DELETION-REQUESTS.md`, `DOC/admin/users-groups/USERS.md`, `CMS/themes/cms-default/register.php`
- **Tests:** Suite `analytics-consent`, Suite `member-area`, Suite `security`, Suite `cli`, Suite `invoices`; neue Suite `privacy-data` (keine Session-ID in `page_views`/`core_web_vitals`, Hard-Delete löst `dsgvo_delete_data` aus, Exportdateien nach Frist gelöscht, Aufbewahrung für Sitzungen/Resets/Versuche, Uploads des Mitglieds gelöscht, schwacher Schlüssel blockiert)
- **Risiken:** `CMS/lang/*.yaml` bearbeiten auch AP-436-11 … 13 und -21: nur neue Schlüssel blockweise anhängen. Löschen von Uploads ist unumkehrbar (F8-11). `register.php` (AP-436-12) nur beim Datenschutz-Link auf den gemeinsamen Helfer umstellen.
- **Aufwand:** L (3–5 Tage)
- **Abhängigkeit:** Hashing der gespeicherten Session-IDs als Datenmigration in AP-436-23.
- **Entscheidung nötig:** F8-11 (Uploads bei Kontolöschung)

#### AP-436-11 · cms-default: Barrierefreiheit, Darstellung und Skript

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| THEME-03 | mittel | Fehler | Im Handler target.focus({preventScroll:true}) aufrufen (main hat tabindex=-1) und history.replaceState den Hash setzen lassen. behavior nur 'smooth' setzen, wenn matchMedia('(prefers-reduced-motion: reduce)') nicht zutrifft, wie bei scroll-top in theme.js:266. |
| THEME-04 | mittel | Fehler | closeSearch() und closeMobileNav() nur ausführen und den Fokus nur zurückgeben, wenn headerSearch bzw. mobileNavPanel die Klasse is-open trägt. |
| THEME-05 | mittel | Best Practice | Je Feld eine eindeutige id vergeben (z. B. comment-author-&lt;postId>) und &lt;label for> setzen oder das Feld in das Label schachteln. Bei Pflichtfeldern aria-required bzw. required behalten. |
| THEME-08 | mittel | Best Practice | Eigenen Customizer-Wert für --rule-heavy (bzw. --input-border) einführen und nicht mit $rule überschreiben. Den Standard für Eingaberahmen auf mindestens 3:1 setzen, etwa #8a887f (≈3,5:1 auf #fff). |
| THEME-09 | niedrig | Best Practice | aria-label="&lt;?= esc_attr(meridian_t('theme.search.articles_placeholder')) ?>" oder ein sr-only-Label ergänzen. |
| THEME-13 | niedrig | Fehler | `h1,h2,h3,.art-title,.recent-body a,.card-body h3,.post-hero__title{overflow-wrap:anywhere}` sowie min-width:0 für .content-main und .sidebar. |
| THEME-14 | niedrig | Best Practice | Textfarbe var(--ink-muted) oder dunkler. Schriftgröße mindestens .7rem. |
| THEME-23 | niedrig | Best Practice | Dropdown-Code auf .nav-group umstellen, aria-haspopup und aria-expanded im Header setzen, Escape schließt das Untermenü. Die übrigen toten Blöcke entfernen. |
| THEME-24 | Hinweis | Best Practice | @media print: .site-header, .sidebar, .share-*, .comment-form-wrap, .site-footer, #cms-cookie-bar, .scroll-top ausblenden. Schwarz auf Weiß, a[href^=http]::after{content:" (" attr(href) ")"}. |
| THEME-29 | Hinweis | Best Practice | `color-scheme: light` und `theme-color` aus dem Customizer; kein Dunkelmodus in 4.3.6. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/themes/cms-default/js/theme.js`, `CMS/themes/cms-default/style.css`, `CMS/themes/cms-default/blog-single.php`, `CMS/themes/cms-default/blog.php`, `CMS/themes/cms-default/functions.php`
- **Tests:** Suite `theme-contract`; neue Suite `theme-a11y` (Playwright mit axe-core: Skip-Link setzt Fokus, Escape in Formularfeld behält Fokus, Labels verknüpft, Kontrast Rahmen ≥ 3:1 und Badge ≥ 4,5:1, 320 px ohne Überlauf, Druckansicht)
- **Risiken:** `functions.php`, `blog.php` und `blog-single.php` teilen sich die Theme-Pakete AP-436-11 … 13 und AP-436-04/-14; nur die genannten Stellen (Laufzeit-CSS Zeile ~487, Sidebar-Suche, Kommentarformular) ändern. Zusammenführen in der Reihenfolge 13 → 12 → 11.
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** nein

#### AP-436-12 · cms-default: Sprache `/en`, Navigation und Standardtexte

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| CORE-04 | mittel | Funktion | Startseite, Sidebars und Listen unter `/en` nach Sprache filtern (nur Beiträge mit EN-Fassung bzw. Rückfall laut Einstellung), Titel aus `title_en`; interne Standardziele mit `/en`-Präfix (Standard laut F8-6), Menütexte bleiben wie eingegeben. |
| THEME-06 | niedrig | Verweis/Doku | Ohne Kategorie das Breadcrumb-Glied und das Badge weglassen oder auf die Blog-Übersicht (sprachbezogen) verlinken. Kein fester Slug. |
| THEME-10 | niedrig | Funktion | meridian_setting_text() verwenden und die Schlüssel in CMS/lang/en.yaml ergänzen. |
| THEME-11 | niedrig | Funktion | Interne Ziele in Header, Footer, Breadcrumbs und `tag.php` über eine Sprach-URL-Hilfe (`meridian_localized_url`) bilden; feste Texte („Blog“, „Tag: “, Suche) über `meridian_t`. |
| THEME-19 | niedrig | Verweis/Doku | Dieselbe Feed-Prüfung wie im Header verwenden und den sprachbezogenen Feed verlinken. |
| THEME-22 | niedrig | Funktion | esc_html(meridian_t('theme.header.logout')). |
| REFS-20 | niedrig | Funktion | Eintrag „Anmelden“ aus den Standardmenüs entfernen, weil header.php die Auth-Links selbst ausgibt. Alternativ Menüeinträge, die auf die Login-/Registrierungs-URL zeigen, bei angemeldeten Benutzern ausblenden. |
| THEME-12 | Hinweis | Funktion | Texte über meridian_t. Das Element mit hidden ausliefern und erst per Skript einblenden. |
| THEME-25 | Hinweis | Best Practice | hreflang de/en/x-default für Archive ausgeben, wenn die Gegenseite existiert. Die Beschreibung aus Kategorie, Tag oder Autor-Bio nehmen. og:locale setzen. Den Titel über meridian_t. |
| THEME-27 | Hinweis | Funktion | Texte über meridian_t und für JS über data-Attribute. Alternativ die Vorlagen entfernen, wenn der Showcase-Weg sie nicht mehr braucht. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/themes/cms-default/home.php`, `CMS/themes/cms-default/footer.php`, `CMS/themes/cms-default/header.php`, `CMS/themes/cms-default/functions.php`, `CMS/themes/cms-default/partials/sidebar.php`, `CMS/themes/cms-default/tag.php`, `CMS/themes/cms-default/login.php`, `CMS/themes/cms-default/register.php`, `CMS/themes/cms-default/forgot-password.php`, `CMS/themes/cms-default/category.php`, `CMS/themes/cms-default/author.php`, `CMS/themes/cms-default/blog-single.php`
- **Tests:** Suite `theme-contract`, Suite `slugs`, Suite `login-showcase`; neue Fälle in `theme-contract`: Crawl `/en/` Tiefe 3 ohne interne 404, keine deutschen Standardtexte im Footer/Header unter `/en`, Mobilmenü ohne doppelten „Anmelden“, RSS-Symbol nur bei aktiven Feeds, Archive mit hreflang und Meta-Beschreibung
- **Risiken:** Überschneidung mit AP-436-11/-13 in `functions.php` und `header.php`; Seed-Menüs ändern nur Neuinstallationen, bestehende Menüs bleiben (AP-14.5).
- **Aufwand:** L (3–5 Tage)
- **Entscheidung nötig:** F8-6 (`/en`-Präfix der Standardziele)

#### AP-436-13 · cms-default: Vorlagen, Bilder, Auszüge und Theme-Version

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| THEME-01 | mittel | Fehler | meridian_excerpt soll reinen Text liefern, nicht escapen. Bei JSON mit blocks zuerst über EditorService::renderContent() rendern, dann strip_tags und html_entity_decode, dann kürzen. Escapen nur einmal beim Ausgeben. |
| THEME-02 | mittel | Fehler | Eigene Vorlagen `sitemap.php` und `authors.php` im Theme (ohne doppelten Seitenrahmen), Rückfall `index.php` rendert keinen zweiten Header/Footer. |
| THEME-07 | mittel | Fehler | Im Theme `$logoText = trim(...) ?: SITE_NAME` (Header und Footer). Alternativ den theme.json-Default weglassen, damit der Fallback greift. |
| THEME-15 | mittel | Leistung | Hero in Beitrag, Startseite und Seite mit `srcset`/`sizes` aus den vorhandenen Größen (wie Listenbilder), Alt-Text aus den Medien-Metadaten statt Titel (zusammengeführt mit GAP-PERF#6, mobil 821-KB-Original). |
| THEME-16 | niedrig | Sicherheit | Wie in home.php COALESCE(NULLIF(p.author_display_name,''), NULLIF(u.display_name,''), …) verwenden, ohne Rückfall auf username (stattdessen theme.post.default_author). |
| THEME-20 | niedrig | Funktion | Das Widget auf das Core-Newsletter-Formular umstellen (Shortcode bzw. Renderer) oder auf /newsletter verlinken. |
| THEME-21 | niedrig | Funktion | Die Bio wie in author.php:28-31 aus dem Profil lesen. Ohne Bio den Text weglassen. |
| PERF-10 | niedrig | Leistung | Eine leichte Existenzprüfung verwenden ('SELECT slug FROM pages WHERE slug IN (?,?,?) AND status = "published"'), einmal je Anfrage und gecacht mit siteContentVersion. |
| THEME-17 | Hinweis | Umgehung/Einschleusen | Je Feldtyp prüfen: color per Regex #[0-9a-f]{3,8}, number per Min/Max, select per Whitelist, url per cms_default_theme_customizer_sanitize_asset_url bzw. http/https/mailto/tel. Schriftstapel per Whitelist von Zeichen [A-Za-z0-9 ,'"-]. |
| THEME-18 | Hinweis | Fehler | Schemata (mailto:, tel:, #, //) unverändert lassen und nur relative Pfade präfixen. |
| THEME-26 | Hinweis | Verweis/Doku | Theme-Version 1.2.0, `min_cms_version` 4.3.6, `update.json`-Changelog nachtragen, Docblock angleichen; als letzter Schritt nach AP-436-11 und -12 (zusammengeführt mit REFS#10, GAP-REFS#9). |
| THEME-28 | Hinweis | Best Practice | Kategorienamen anzeigen, die Slug-Zeile entfernen, preg_split('/\s+/u') und mb_strtoupper verwenden, Weiterleitung in den Router verlegen, Labels über meridian_t, datetime ISO-8601, h3 für Listentitel. |
| REFS-26 | Hinweis | Verweis/Doku | Zweig entfernen (der Core gibt die lokalen Schriften im Hook head aus) oder auf die vom Font-Manager erzeugten Dateien umstellen. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/themes/cms-default/functions.php`, `CMS/themes/cms-default/index.php`, `CMS/themes/cms-default/header.php`, `CMS/themes/cms-default/blog-single.php`, `CMS/themes/cms-default/home.php`, `CMS/themes/cms-default/page.php`, `CMS/themes/cms-default/partials/newsletter.php`, `CMS/themes/cms-default/admin/customizer/helpers.php`, `CMS/themes/cms-default/theme.json`, `CMS/themes/cms-default/update.json`, `CMS/themes/cms-default/style.css`, `CMS/themes/cms-default/partials/blog-list-cards.php`, `CMS/themes/cms-default/partials/blog-grid-cards.php`, `CMS/themes/cms-default/search.php`, `CMS/themes/cms-default/footer.php`, `CMS/themes/cms-default/partials/home-landing.php`, `CMS/admin/modules/themes/FontManagerModule.php`
- **Tests:** Suite `theme-contract`, Suite `core-performance`, Suite `newsletter-member`; neue Fälle: Auszug ohne JSON und ohne doppeltes Escaping, `/sitemap` und `/authors` mit genau einem `h1`, Logo mit Accessible Name, Hero mit `srcset`, kein Login-Name als Autor, Customizer weist ungültige Farben/Schriften ab, Footer ohne `SELECT *`
- **Risiken:** Meiste Änderungen in `functions.php`; zuerst zusammenführen (vor AP-436-12 und -11). Theme-Version zuletzt anheben, Suite `theme-contract` prüft synchronisierte Versionen.
- **Aufwand:** L (3–5 Tage)
- **Entscheidung nötig:** nein

#### AP-436-14 · Suche, Autolinker, Kommentare und Frontend-Ladeleistung

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| PERF-22 | mittel | Leistung | Kandidaten aus dem vorhandenen Suchindex (`SearchService::search`) holen und LIKE nur auf diese IDs anwenden; LIKE-Vollscan nur als Rückfall mit `MAX_EXECUTION_TIME`/`max_statement_time`; Faltung ß/ss und Groß/Klein in derselben Vorauswahl (CORE-11). |
| PERF-04 | mittel | Leistung | Alle Begriffe in ein gemeinsames Alternations-Muster je Sprache zusammenfassen, längste zuerst, oder Aho-Corasick verwenden. Das kompilierte Muster und die Begriffsliste mit der KB-Version als Schlüssel cachen (CacheManager/APCu). |
| CORE-11 | niedrig | Funktion | Für ß/ss und Umlaut-Umschreibungen (ae/oe/ue) die gefalteten Varianten zusätzlich als OR-LIKE in die Vorauswahl aufnehmen oder eine gefaltete Suchspalte im Index pflegen. Kommentar korrigieren. |
| PERF-07 | niedrig | Leistung | Kommentare seitenweise (50, „Weitere laden“ bzw. `?cpage`), Gesamtzahl separat; Index `(post_id, status, post_date)` aus AP-436-23. |
| PERF-23 | niedrig | Leistung | Hat das Theme ein Hero bzw. featured_image ausgegeben, dem Renderer ein Kontext-Flag übergeben (z. B. Filter oder Option hero_rendered), damit Inhaltsbilder loading=lazy ohne fetchpriority bekommen. |
| PERF-24 | niedrig | Leistung | 1. Den Katalog der Fallback-Sprache erst laden, wenn ein Schlüssel in der aktiven Sprache fehlt. 2. Kataloge als PHP-Array-Datei cachen (OPcache-fähig, keine HMAC-Prüfung der ganzen Datei pro Request). 3. |
| PERF-14 | Hinweis | Leistung | Doc-Kommentar entfernen und minifizieren; inline mit Nonce lassen (kein zusätzlicher Request). |
| PERF-16 | Hinweis | Leistung | Für die einfachen Stufen (Sekunden, Minuten, Stunden, Tage, Monate, Jahre) eine eigene schlanke Formatierung mit den vorhandenen Übersetzungen verwenden. Carbon nur nutzen, wenn ein Plugin es braucht. |
| PERF-25 | Hinweis | Leistung | Nur einbinden, wenn die Seite gerenderten Editor.js-Inhalt enthält (Flag aus EditorJsRenderer), oder per media="print" onload bzw. preload nachladen. |
| PERF-26 | Hinweis | Best Practice | Den Import-Pfad mit der CMS-Version versehen (z. B. über data-Attribut oder Importmap mit ?ver=) oder für unversionierte Pfade kein immutable setzen. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Services/SiteSearchService.php`, `CMS/core/Services/Knowledgebase/Service/Linker.php`, `CMS/core/Services/CommentService.php`, `CMS/core/Services/EditorJsRenderer.php`, `CMS/core/Services/TranslationService.php`, `CMS/includes/functions/options-runtime.php`, `CMS/includes/functions/redirects-auth.php`, `CMS/core/Bootstrap.php`, `CMS/assets/js/photoswipe-init.js`, `CMS/core/Services/Knowledgebase/Repository/EntryRepository.php`, `CMS/themes/cms-default/blog-single.php`
- **Tests:** Suite `core-performance`, Suite `comments`, Suite `csp-style-rewriter`, Suite `editorjs-csp`, Suite `functions`; neue Fälle in `core-performance`: Suche bei 60.000 Beiträgen unter Zeitgrenze und mit „Straße/STRASSE“, Autolinker 1.000 Einträge unter Budget, Beitrag mit 3.000 Kommentaren seitenweise, nur ein `fetchpriority=high`, nur aktiver Sprachkatalog geladen, `editorjs-content.css` nur bei Editor-Inhalt, PhotoSwipe-Module versioniert
- **Risiken:** Suchindex muss gefüllt sein (Cron `search:reindex`); ohne Index greift der begrenzte Rückfall. `blog-single.php` (Kommentarliste) überschneidet sich mit AP-436-11 (Formular) und -13 (Hero).
- **Aufwand:** L (3–5 Tage)
- **Abhängigkeit:** Kommentar-Index aus AP-436-23.
- **Entscheidung nötig:** nein

#### AP-436-15 · Admin-Listen, Dashboard und Benutzerliste

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| PERF-03 | mittel | Funktion | Seitenweise Listen (Keyset oder LIMIT/OFFSET mit Seitenwahl, 50/100/200 je Seite) für Beiträge, Seiten, Kommentare, Bestellungen und Medien; Suche/Filter serverseitig (zusammengeführt mit GAP-PERF#5). |
| PERF-08 | niedrig | Leistung | `information_schema`-Prüfungen cachen bzw. über Schema-Flag ersetzen, doppelte request-konstante Abfragen memoisieren (`ContentWorkflow::pendingItems`, Zähler), `LOWER(TRIM(status))` entfernen, Zählung ohne 200er-Kappe (zusammengeführt mit GAP-PERF#14). |
| PERF-13 | Hinweis | Leistung | Icons per &lt;svg>&lt;use href="#icon-…"/>&lt;/svg> aus einem einmal eingebundenen Sprite verwenden. Die Seitengröße auf 50 Zeilen setzen. Unnötigen Leerraum im Template entfernen. |
| PERF-09 | Hinweis | Leistung | Wie in der Admin-API als UNION der IDs aus category_id und Relation, anschließend Join nach posts. |
| CORE-13 | Hinweis | Fehler | page auf ceil(total/perPage) oder einen festen Höchstwert begrenzen, bevor der Offset berechnet wird (wie in den anderen Admin-Listen). |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/admin/modules/posts/PostsModule.php`, `CMS/admin/modules/pages/PagesModule.php`, `CMS/admin/modules/comments/CommentsModule.php`, `CMS/core/Services/DashboardService.php`, `CMS/core/Services/Content/ContentWorkflow.php`, `CMS/admin/modules/users/UsersModule.php`, `CMS/core/Services/UserService.php`
- **Tests:** Suite `admin-menu`, Suite `core-performance`, Suite `comments`, Suite `content-workflow`; neue Fälle: Beitragsliste Seite 2 bei 25.000 Beiträgen, Kommentare HTML < 500 KB je Seite, Dashboard ohne `information_schema` im warmen Aufruf, `?page=1e20` ohne Warnung
- **Risiken:** `PostsModule.php` berührt auch die Redirect-Erzeugung (AP-436-05 ändert nur `RedirectService`). Inline-SVGs über `<use>`-Sprite ersetzen, ohne CSP zu lockern.
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** nein

#### AP-436-16 · Plugin cms-importer: Bereinigung, Erkennung, Schritt-Import

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| AIHUB-01 | mittel | Fehler | „Nur Tabellen löschen“ löscht nur importierte Site-Tables (Herkunftsmarke `import_source`) und keine Hub-Sites; kein `AUTO_INCREMENT`-Reset; Bestätigungsdialog nennt die Anzahl. |
| AIHUB-03 | niedrig | Leistung | Tabellen nur bei Aktivierung bzw. über eine gespeicherte Schemaversion (Option) anlegen/migrieren; ensure_* nur bei Versionswechsel ausführen. |
| AIHUB-04 | niedrig | Funktion | Für .xml zusätzlich image/svg+xml zulassen, wenn der Wurzelknoten &lt;rss> mit WXR-Namespace ist (z. B. XMLReader erster Elementname), statt nur der finfo-Erkennung zu vertrauen. |
| AIHUB-05 | niedrig | Fehler | Abhängigen-Bereinigung aus cleanup_content_entries in eine gemeinsame Methode auslagern und in beiden Einzelvarianten mit content_type 'post' bzw. 'page' aufrufen. |
| AIHUB-06 | niedrig | Best Practice | Vor Bereinigung denselben JobLock wie der Schritt-Import nehmen bzw. bei laufendem Import ablehnen; Mehrfach-DELETEs in eine Transaktion fassen. |
| AIHUB-07 | niedrig | Leistung | Lock zuerst nehmen; geparste Items einmalig in import_items/Zwischenspeicher ablegen oder mit XMLReader ab Offset streamen. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/plugins/cms-importer/includes/trait-admin-cleanup.php`, `CMS/plugins/cms-importer/includes/class-admin.php`, `CMS/plugins/cms-importer/cms-importer.php`, `CMS/plugins/cms-importer/admin/page.php`, `CMS/plugins/cms-importer/includes/class-importer.php`
- **Tests:** Suite `importer-steps`, Suite `csv-imports`; neue Fälle: Bereinigung lässt Hub-Sites stehen, WXR mit frühem `<svg>` wird erkannt, Einzelbereinigung ohne Waisen, Bereinigung während laufendem Schritt-Import wird abgewiesen, Schritt-Import parst nur einmal je Sperre, kein `CREATE TABLE` im normalen Request
- **Risiken:** Plugin-Version anheben (cms-importer) und Changelog des Plugins; keine Core-Dateien.
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** nein

#### AP-436-17 · Missbrauchsschutz: Ratenlimits, Newsletter, E-Mail-Änderung, Captcha

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| AUTH-04 | niedrig | Umgehung/Einschleusen | Für IPv6 den Rate-Limit-Schlüssel auf das /64-Präfix normalisieren (gemeinsame Hilfsfunktion mit IpHash), IPv4 unverändert. |
| RACE-02 | niedrig | Umgehung/Einschleusen | `checkDbRateLimit`/`recordDbRateLimitAttempt` zu einem atomaren „zählen, dann prüfen“ zusammenführen (INSERT, danach COUNT inkl. eigenem Versuch), wie `Auth::login`; IPv6 auf /64 bündeln (AUTH-04). |
| RACE-03 | niedrig | Umgehung/Einschleusen | Den Versand vor dem Senden atomar beanspruchen: `UPDATE newsletter_subscribers SET optin_sent_at = NOW() WHERE id = ? AND status = 'pending' AND (optin_sent_at IS NULL OR optin_sent_at < NOW() - INTERVAL 600 SECOND)`. |
| RACE-04 | niedrig | Umgehung/Einschleusen | Zusätzlich zur Kontogrenze eine atomare Grenze je Zieladresse für Bestätigungsmails, etwa `addr:<lower(email)>` mit 3 je Stunde über claim-artiges record→check wie FormSpamGuard::claimConfirmation(). |
| CSV-01 | niedrig | Funktion | Den Import über die Kopfzeile zuordnen (wie CsvExchange::parse mit headerAliases: email, first_name, last_name, segment/thema, language). Ohne Kopfzeile bleibt die bisherige Reihenfolge. |
| RACE-05 | Hinweis | Umgehung/Einschleusen | Standard laut F8-7: Rechenaufgaben-Lösungen je IP atomar zählen (`captcha_math` 3 je Stunde), darüber nur PoW; barrierefreie Alternative bleibt; Doku sagt offen, dass das Captcha gezielte Skripte nur bremst. |
| CORE-16 | Hinweis | Best Practice | Atomaren Zähler verwenden (apcu_inc bzw. DB-Zeile mit UPDATE … SET n = n + 1) oder die gemeinsame Rate-Limit-Hilfe des Kerns nutzen. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Security.php`, `CMS/core/Services/Newsletter/NewsletterFrontendController.php`, `CMS/core/Services/Newsletter/NewsletterRepository.php`, `CMS/admin/modules/newsletter/NewsletterModule.php`, `CMS/core/Services/EmailChangeService.php`, `CMS/core/Services/Security/Captcha/MathChallenge.php`, `CMS/core/Services/Security/Captcha/ProofOfWorkProvider.php`, `CMS/core/Services/Security/Captcha/ImageProvider.php`, `CMS/core/Services/Newsletter/NewsletterMailer.php`, `CMS/core/Services/CommentService.php`, `CMS/orders.php`
- **Tests:** Suite `captcha`, Suite `newsletter-member`, Suite `csv-imports`, Suite `security`, Suite `comments`; neue Fälle: 30 parallele Versuche ergeben genau das Limit (Kommentar, Newsletter, Passkey-Login), IPv6 aus einem /64 zählt gemeinsam, Newsletter-Bestätigung je Empfänger einmal je 10 min auch parallel, E-Mail-Änderung mit Grenze je Empfänger, Export-CSV re-importierbar
- **Risiken:** `Security.php` ändert nur die Ratenlimit-Methoden (CSP bleibt unberührt). Strengere Limits können legitime Nutzer hinter CGNAT/IPv6-/64 treffen; Schwellen als Konstanten dokumentieren. `CommentService.php` (AP-436-14) nur bei der Ratenlimit-Reservierung vor dem INSERT ändern, `orders.php` (AP-436-02) nur bei der Zählung vor dem INSERT; beides nach 14 bzw. 02 zusammenführen. `checkDbRateLimit` behält seine Signatur, damit die Aufrufer in `PublicRouter`, `AuthManager` und `ThemeRouter` unverändert bleiben.
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** F8-7 (Captcha-Rechenalternative)

#### AP-436-18 · KI-Dienste

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| AIHUB-08 | niedrig | Leistung | Blöcke zu Stapeln bündeln (Zeichenbudget je Aufruf), Obergrenze an Provider-Aufrufen je Übersetzung, Kontingent vor dem Start reservieren. |
| AIHUB-09 | Hinweis | Best Practice | Bei geändertem Endpoint-Host das Secret verwerfen oder Neueingabe erzwingen (wie bei Passwort-Feldern für SMTP-Host-Wechsel üblich). |
| AIHUB-10 | Hinweis | Verweis/Doku | Standard laut F8-8: `use_ai_*` in Standardrollen und `RBAC.md` als „derzeit nur Admin“ kennzeichnen; Endpunkte bleiben Admin. |
| AIHUB-11 | Hinweis | Best Practice | Nach dem Dekodieren erneut strip_tags anwenden bzw. „<“ entfernen; Fall in Suite `ai-injection` aufnehmen. |
| AIHUB-14 | Hinweis | Leistung | `CREATE TABLE` aus dem Konstruktor entfernen; Tabelle liefert bereits `SchemaManager::ensureRuntimeSchema`. |
| AIHUB-15 | Hinweis | Fehler | Nur skalare Werte übernehmen: is_string-Prüfung je Kandidat, sonst json_encode gekürzt oder generischer Text. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Services/AI/EditorJsTranslationPipeline.php`, `CMS/core/Services/AI/AiSettingsService.php`, `CMS/core/Services/AI/SeoMetadataGenerationPipeline.php`, `CMS/core/Services/AI/AiQuotaService.php`, `CMS/core/Services/AI/Providers/OpenAiCompatibleProvider.php`, `DOC/admin/users-groups/RBAC.md`, `CMS/admin/modules/system/AiServicesModule.php`, `CMS/includes/functions/roles.php`, `CMS/admin/modules/users/RolesModule.php`, `CMS/core/Services/AI/ContentDraftGenerationPipeline.php`, `CMS/core/Services/AI/Providers/AzureOpenAiProvider.php`
- **Tests:** Suite `ai-editorjs-translation`, Suite `ai-seo-metadata`, Suite `ai-admin-contract`, Suite `ai-policy`, Suite `ai-injection`; neue Fälle: Übersetzung von 300 Blöcken mit begrenzter Aufrufzahl, Endpunktwechsel verwirft gespeicherten Schlüssel, entity-kodierte Tags entfernt, Fehlerantwort als Array ohne Warnung, kein DDL je Instanz
- **Risiken:** Bündeln ändert die Prompt-Struktur; Ausgabe weiter durch `EditorJsSanitizer`. `roles.php` teilt sich AP-436-02 (nur `invoices.manage`).
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** F8-8 (`use_ai_*` für Redakteure)

#### AP-436-19 · Admin-Editor JavaScript und Admin-Assets

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| AJS-02 | niedrig | Funktion | Panel- und Editor-UI-Styles in eine eigene Datei auslagern (z. B. assets/css/editor-ui.css) und über getEditorCssUrls()/EDITOR_CSS_FILES überall mitladen, wo EditorJsAssetService rendert. |
| AJS-03 | niedrig | Fehler | Im Client dieselbe Quelle wie auf dem Server prüfen: Beim Rendern und nach Änderungen editor.save() bzw. die Werte von raw-textareas mit derselben Regel testen. |
| AJS-04 | niedrig | Best Practice | Auslöser beim Öffnen merken und in closePicker() fokussieren. Tab/Shift+Tab im Dialog halten wie in admin-hub-site-edit.js, oder ein natives &lt;dialog> mit showModal() verwenden. Den Escape-Listener in die Capture-Phase legen und stopPropagation aufrufen. |
| AJS-05 | niedrig | Funktion | An den Wrappern der eigenen Tools (image, imageGallery, mediaText) einen keydown-Listener setzen, der bei Fokus auf BUTTON/INPUT/SELECT/TEXTAREA stopPropagation() aufruft, analog zu bindKeyboardIsolation. |
| AJS-06 | niedrig | Best Practice | Natives &lt;dialog> mit setupDialog() aus post-editor/dialog.js verwenden (showModal: Fokusfalle, Escape, inert, Fokus-Rückgabe). Alternativ den Fokus auf „Abbrechen“ setzen, Tab halten, Escape schließen lassen und den Fokus an backLink zurückgeben. |
| AJS-07 | niedrig | Fehler | `.catch()` ergänzen, das den Button freigibt und `toast('danger', labels.error)` zeigt. Bei `!payload.success` payload.error anzeigen. In post() vor json() response.ok bzw. Content-Type prüfen. |
| AJS-01 | Hinweis | Sicherheit | Zeitleiste und Vorfälle per `textContent`/`createElement` statt HTML-Strings rendern bzw. durch `sanitizeEditableHtml` schicken. |
| AJS-08 | Hinweis | Funktion | - In completeUrl() `host:port` (Punkt im Host oder localhost, Port numerisch) zu https:// ergänzen. - Reine E-Mail-Adressen zu `mailto:` ergänzen. - Relative Adressen nur mit führendem `/`, `./`, `../`, `#` oder `?` zulassen, Leerzeichen ablehnen. |
| AJS-09 | Hinweis | Fehler | In linkScope() wie auf dem Server zuerst `\` durch `/` ersetzen, Tab/CR/LF entfernen und dann klassifizieren. Optional `/\` in sanitizeEditableUrl zu `//` normalisieren. |
| AJS-10 | Hinweis | Best Practice | info/log nur ausgeben, wenn ein Debug-Schalter gesetzt ist (z. B. `data-cms-debug` am &lt;body>, nur bei CMS_DEBUG gesetzt); warn/error unverändert lassen. |
| AJS-11 | Hinweis | Best Practice | Zeilenabstand .cms-link-props__check auf mindestens 24 px erhöhen bzw. min-height: 24px setzen, oder das ganze Label als Trefferfläche (display:flex, min-height 24px) gestalten. |
| AJS-12 | Hinweis | Best Practice | Zeilen per textContent und createElement('br') aufbauen, wie in cmsAlert (footer.php). |
| PERF-15 | Hinweis | Leistung | Minifizierte Fassungen (`*.min.js`/`*.min.css`) per Build erzeugen und ausliefern, Quellen bleiben; Icon-CSS auf genutzte Glyphen reduzieren (zusammengeführt mit ADMIN-JS#10). Als letzter Schritt des Pakets, nach den JS-Änderungen. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/assets/js/editor-init.js`, `CMS/assets/js/admin-content-editor.js`, `CMS/assets/js/editor-link-properties.js`, `CMS/assets/js/post-editor/sponsored.js`, `CMS/assets/js/admin-content-exchange.js`, `CMS/assets/js/admin.js`, `CMS/core/Services/EditorJs/EditorJsAssetService.php`, `CMS/assets/css/admin.css`, `CMS/member/partials/header.php`, `CMS/core/Services/PostPublishChecklistService.php`, `CMS/assets/js/editor-blocks/timeline-block.js`, `CMS/assets/js/editor-blocks/incident-block.js`, `DOC/INSTALLATION.md`
- **Tests:** Suite `editorjs-blocks`, Suite `editorjs-csp`, Suite `sponsored-content`, Suite `link-rel`, Suite `asset-inventory`; neue Suite `admin-js` (Playwright: Link-Panel im Mitgliederprofil gestylt, Anzeige-Hinweis bleibt nach Laden, Mediathek-Fokusfalle, Enter auf Block-Buttons, Verwerfen-Dialog mit Fokus/Escape, Exchange-Fehler, Port-URL, `/\host` extern, keine Konsolen-Debugausgabe, Checkbox-Zielgröße)
- **Risiken:** Minifizierung erst nach allen JS-Änderungen; Release-Paket und `asset-inventory` müssen die `.min`-Dateien kennen. In `DOC/INSTALLATION.md` (auch AP-436-07 und -22) nur einen Absatz zu Kompression und Cache-Zeiten der Admin-Assets ergänzen.
- **Aufwand:** L (3–5 Tage)
- **Entscheidung nötig:** nein

#### AP-436-20 · Sanitizer, Bibliotheken und PDF

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| XSS-01 | niedrig | Sicherheit | Sanitizer auf den HTML5-Parser Dom\HTMLDocument umstellen (wie bereits in LinkRelPolicy::transformAnchors), der Rohtext-Elemente spec-konform parst und beim Serialisieren Textknoten korrekt escaped; |
| DEPS-01 | niedrig | Umgehung/Einschleusen | - Rückfall auf sys_get_temp_dir() streichen. Ohne beschreibbares ABSPATH/cache/htmlpurifier `Cache.DefinitionImpl = null` setzen, also nicht cachen (kostet nur Rechenzeit), und einmal warnen. |
| DEPS-02 | Hinweis | Best Practice | - chroot auf die Verzeichnisse begrenzen, die die Bild-Lokalisierung ohnehin erlaubt: `$options->setChroot([realpath(ABSPATH.'uploads'), realpath(ABSPATH.'assets')])`. Dompdf 3 akzeptiert ein Array. |
| DEPS-03 | Hinweis | Verweis/Doku | - In der Doku „CMS_ASSETS/ (privates Repository)“ schreiben oder auf die Registry-Quellen (npm/Packagist mit Version und Prüfsumme) umstellen. |
| DEPS-04 | Hinweis | Best Practice | bin/, phpunit.xml und die Paket-Doku beim Übernehmen der Bundles weglassen. Alternativ eine Ausschlussliste in RELEASE/tools/build-release.php pflegen. |
| REFS-23 | Hinweis | Verweis/Doku | :213 und :227 wie :159 formulieren (früher .github/deps/, Stände jetzt in der Spalte Runtime-Stand). Kopfkommentar von commonmark.php beim nächsten Bundle-Bau anpassen. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/Services/EditorJs/EditorJsHtmlSanitizer.php`, `CMS/core/Services/PurifierService.php`, `CMS/core/Services/PdfService.php`, `DOC/assets/ASSET.md`, `DOC/assets/README.md`, `CMS/assets/masterminds-html5/bin/entities.php`, `CMS/assets/dompdf/phpunit.xml`, `DOC/assets/editorjs/README.md`, `DOC/assets/tabler/README.md`
- **Tests:** Suite `security`, Suite `invoices`, Suite `release-package`, Suite `asset-inventory`, Suite `lib`; neue Fälle: Sanitizer idempotent für `xmp/noembed/noframes/title/plaintext`, Purifier-Cache nur im CMS-Cache, Dompdf liest kein Bild aus `private/`, Paket ohne `bin/`, `phpunit`-Dateien
- **Risiken:** Entfernte Bibliotheksdateien gegen `asset-inventory` und Lizenzhinweise abgleichen. DEPS-04 über das Weglassen der Dateien beim Übernehmen der Bundles lösen; die Alternative (Ausschlussliste in `RELEASE/tools/build-release.php`) berührt AP-436-07.
- **Aufwand:** S (bis 1 Tag)
- **Entscheidung nötig:** nein

#### AP-436-21 · System, Einstellungen, Hooks, toter Code und Sprachkataloge

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| REFS-13 | niedrig | Fehler | Die Prüfung auf das integrierte Formular umstellen (Einstellungen für Honeypot, Captcha und Rate-Limit des Core-Kontaktformulars) oder sie entfernen. |
| CORE-09 | niedrig | Funktion | Standard laut F8-4: Feld als „Zeitzone für Redaktionskalender und Community“ beschriften und Hilfetext ergänzen; globale Anwendung in 4.4 vormerken. |
| CORE-14 | Hinweis | Best Practice | Sortierstatus je Hook merken (nur nach addAction neu sortieren). Verhalten bei Registrierung während eines Laufs in DOC/HOOKS dokumentieren. |
| REFS-10 | Hinweis | Best Practice | Beide Dateien löschen; CMSFILESTRUCTUR/FILELIST anpassen (Zahl der Admin-Dateien 421 → 419). Suite `release-4.1.0` (run.php:31) liest `views/system/support.php` und wird mit angepasst. |
| REFS-11 | Hinweis | Best Practice | Datei löschen und die Dateilisten anpassen. |
| REFS-12 | Hinweis | Verweis/Doku | Dienst löschen (die Module behalten ihre erprobten Kopierroutinen), `SERVICES.md` und Suite `slugs` anpassen. |
| REFS-14 | Hinweis | Best Practice | Funktionen entfernen. meridian_get_category_post_count nur behalten, wenn sie für Kind-Themes in THEME-DEVELOPMENT.md beschrieben ist, und dann eine Einzelabfrage pro Kategorie verwenden. |
| REFS-15 | Hinweis | Best Practice | Ungenutzte Core-Schlüssel (`forms.captcha.question` und 8 weitere aus GAP-REFS#12) entfernen; Plugin-Schlüssel (`cms_events.*` u. a.) bleiben und werden als Plugin-Bestand in der Übersetzungsdoku vermerkt, weil der Core keine Plugin-Kataloge lädt. |
| REFS-21 | Hinweis | Verweis/Doku | Anker vor der Endungsprüfung abtrennen und als '#'+Anker an die Admin-URL hängen. Ziele außerhalb von docsRoot als GitHub-URL (Repo/Branch aus DocumentationSync) oder als reinen Text ausgeben. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/admin/modules/security/SecurityAuditModule.php`, `CMS/admin/modules/settings/SettingsModule.php`, `CMS/core/Hooks.php`, `CMS/admin/modules/system/SupportModule.php`, `CMS/admin/partials/editorjs-inline-boot.php`, `CMS/core/Services/ContentLanguageCopyService.php`, `CMS/admin/modules/system/DocumentationCatalog.php`, `CMS/lang/de.yaml`, `CMS/lang/en.yaml`, `DOC/core/SERVICES.md`, `CMS/admin/views/system/support.php`, `CMS/admin/support.php`, `CMS/admin/documentation.php`, `CMS/admin/theme-explorer.php`, `CMS/admin/orders.php`, `CMS/themes/cms-default/functions.php`
- **Tests:** Suite `admin-menu`, Suite `security`, Suite `slugs`, Suite `functions`; neue Fälle: Sicherheits-Audit ohne Kontakt-Plugin-Prüfung, während eines Laufs hinzugefügter Hook läuft bzw. ist dokumentiert, In-App-Doku-Links mit Anker auflösbar, Katalogabgleich ohne ungenutzte Core-Schlüssel
- **Risiken:** Entfernen von totem Code kann fremde Plugins treffen, die die Klassen nutzen (vorher Suche im Marktplatz-Bestand).
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** F8-4 (Zeitzone)

#### AP-436-22 · Dokumentation und Verweise

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| REFS-01 | niedrig | Verweis/Doku | In HOOKS-REFERENCE.md im Abschnitt Inhalte/Papierkorb eine Zeile `hub_deleted` ergänzen: Action, Parameter wie bei doAction in Zeile 269, ausgelöst nach dem endgültigen Löschen einer Hub-Site. |
| REFS-03 | niedrig | Verweis/Doku | Beide Stellen auf CMS/assets/ (dompdf, dompdf-php-svg-lib, sabberworm-php-css-parser …) ändern und die vendor-Zeile streichen. |
| REFS-04 | niedrig | Verweis/Doku | DEVLIST.md:701–713 auf `## [X.Y.Z] - YYYY-MM-DD` mit den Unterabschnitten Added/Changed/Fixed/Security umstellen, so wie Changelog.md tatsächlich aufgebaut ist. |
| REFS-05 | niedrig | Verweis/Doku | Abschnitt 31 neu schreiben: Konsole und Alarme als ausgeliefert (4.3.0) mit Verweis auf CLI.md und MONITORING.md; Tests: „lokal mit dem Testlauf `run-all.php` (alle Suiten), kein CI-Workflow“; einen 4.3.x-Stand ergänzen. |
| REFS-06 | niedrig | Verweis/Doku | Zeile 66 ersetzen durch „Bereitstellen \| Dateisystem/Marketplace \| Ordner unter CMS/plugins/&lt;slug>/ ablegen, ZIP-Upload seit 4.3.4 entfernt“ und auf PLUGINS.md verweisen. |
| REFS-07 | niedrig | Verweis/Doku | TABLES.md:4 auf `admin_tables` korrigieren. |
| REFS-08 | niedrig | Verweis/Doku | In SECURITY-AUDIT.md eine Tabellenzeile „Reste abgebrochener Updates“ ergänzen (seit 4.3.5; Schwelle 6 h; Bewertung wie update_swap; Behebung über update-recover.php oder Löschen nach Prüfung; |
| REFS-02 | Hinweis | Verweis/Doku | Zeile 7 auf den Stand 4.3.x bringen und die drei Filter aus 4.3.5 nennen, außerdem die Alarm- und CLI-Hooks aus 4.3.0 (cms_alert_types, cms_cli_commands). |
| REFS-16 | Hinweis | Verweis/Doku | Tote Links in `DOC_PLAN/README.md`, `DOC_PLAN/STATUS.md`, `DOC_PLAN/v4.3/*` auf ROADMAP und 4.2-Kataloge durch `git show`-Verweise ersetzen; Registry-Pfad in `MARKETPLACE.md` korrigieren (zusammengeführt mit GAP-REFS#7). |
| REFS-17 | Hinweis | Verweis/Doku | In INSTALLATION.md (DE/EN, Abschnitt Konfigurationskonstanten) beide eintragen: Standardwert, Wirkung, beim Debug-Schalter Warnung vor Logvolumen und personenbezogenen Daten in Queries. |
| REFS-22 | Hinweis | Verweis/Doku | Pfade auf DOC_PLAN/… umstellen. Für DOC/audit/RELEASE-AUDIT-4.1.0-2026-11-15.md auf `git show 7070b4eaf^:…` verweisen wie AUDIT-4.3.md:4. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `DOC/core/HOOKS-REFERENCE.md`, `DOC/core/STRUCTURE.md`, `DOC/DEVLIST.md`, `DOC/plugins/LEITFADEN.md`, `DOC/admin/pages-posts/TABLES.md`, `DOC/INSTALLATION.md`, `DOC_PLAN/README.md`, `DOC_PLAN/v4.3/README.md`, `DOC_PLAN/v4.3/SOURCES.md`, `DOC/admin/plugins/MARKETPLACE.md`, `DOC_PLAN/STATUS.md`, `DOC_PLAN/v4.3/CARRYOVER-4.2X.md`, `DOC/admin/security/SECURITY-AUDIT.md`, `CMS/core/SchemaManager.php`, `CMS/core/Services/AdminMenu/ProfileLayouts.php`, `CMS/core/Services/Community/Support/CommunityCapabilities.php`, `CMS/core/Services/Security/PasswordPolicyService.php`
- **Tests:** Suite `release-package`; Linkprüfung über DOC/ und DOC_PLAN/ (relative Links und Anker) im Release-Check; keine Pfade auf das Testverzeichnis in DOC
- **Risiken:** Reine Doku; `DOC/INSTALLATION.md` bearbeitet auch AP-436-07 (nginx-Regeln) – Abschnitte getrennt halten. Kommentaränderungen in `SchemaManager.php` (REFS-22) mit AP-436-23 abstimmen.
- **Aufwand:** S (bis 1 Tag)
- **Entscheidung nötig:** nein

#### AP-436-23 · Datenbankschema v29: Indizes, fehlende Tabellen, Datenübernahmen (Basis)

Basis-Paket für alle Schemaänderungen (Indizes `comments(post_id, status, post_date)` und `posts(author_id, status, published_at)`, Spalte `post_tag_rel.sort_at`, Tabellen `spam_blacklist` und `monitoring_trends`, Datenübernahmen für `published_at`, Legacy-Schlagwörter und gespeicherte Session-IDs), damit `SchemaManager.php` und `MigrationManager.php` nur ein Paket bearbeitet. Zuerst zusammenführen; die abhängigen Pakete (AP-436-04, -10, -14) bleiben ohne diese Änderungen funktional korrekt.

| Befund | Schwere | Art | Umsetzung |
|---|---|---|---|
| RACE-06 | Hinweis | Fehler | Tabelle `spam_blacklist` (mit `uniq_type_value`) in Schema und Migration; `AntispamService` prüft die Existenz über das Schema-Flag statt den Fehler je Einsendung zu loggen. |
| REFS-25 | Hinweis | Fehler | Tabelle `monitoring_trends` in Schema und Migration aufnehmen; Abfrage in `SystemInfoModule` ohne Log bei fehlender Tabelle. |

- **Stand:** umgesetzt mit 4.3.6 (28.12.2026).
- **Dateien:** `CMS/core/SchemaManager.php`, `CMS/core/MigrationManager.php`, `CMS/core/Services/AntispamService.php`, `CMS/admin/modules/system/SystemInfoModule.php`, `DOC/core/DATABASE-SCHEMA.md`, `CMS/core/Services/MonitoringTrendService.php`
- **Tests:** Suite `schema-upgrade`, Suite `schema-v28`, Suite `comments`, Suite `core-performance`; neue Suite `schema-v29` (Neuinstallation und Upgrade v28 → v29: Tabellen `spam_blacklist`, `monitoring_trends`, Indizes `comments(post_id,status,post_date)` und `posts(author_id,status,published_at)`, `published_at` befüllt, `post_tag_rel.sort_at` mit Index `(tag_id, sort_at)`, Legacy-Schlagwörter in `post_tag_rel`, Session-IDs in `page_views`/`core_web_vitals` gehasht, Integritätsprüfung kennt alle Elemente)
- **Risiken:** Index-Aufbau auf großen Tabellen dauert; nur im Datenbank-Update (`schema:update --backup`), nicht im Web-Request. Schema-Sprung in einer Patch-Version (F8-1).
- **Aufwand:** M (1–3 Tage)
- **Entscheidung nötig:** F8-1 (Schema v29 in 4.3.6)

### 6. Geprüft ohne Befund (Auszug)

- **Anmeldung und Sitzung:**
  - Login mit Platzhalter-Hash gegen Timing; gleiche Meldung für unbekanntes Konto und falsches Passwort; IP-Versuch vor der Prüfung gezählt; inaktive und unbestätigte Konten vor MFA abgewiesen.
  - Unter Parallelität gezählt: 3 Runden mit je 30 parallelen Fehlversuchen ergaben genau 5. Login, Reauth, LDAP und `mfa_verify` zählen vor der Prüfung.
  - `session_regenerate_id(true)` bei Login, MFA-Abschluss und Rollenwechsel.
  - Sitzungscookie mit HttpOnly, Secure und SameSite=Strict; `use_strict_mode` und `use_only_cookies`; der Passwort-Fingerprint beendet andere Sitzungen.
  - MFA: Pending-TTL 600 s; Limits je IP, Konto, Tag und Login; TOTP-Replay-Sperre; Backup-Codes bcrypt mit atomarem Verbrauch; TOTP-Geheimnisse verschlüsselt.
  - Passkey-Login: exakte Origin, Challenge 5 min und einmalig, IP-Limit, UV-Auswertung.
  - Entra-SSO: `state`, `nonce` und PKCE gehasht und einmalig; nur RS256 mit `kid`; alle Claims geprüft; JWKS-Refresh gedrosselt. Auto-Link nur bei bestätigter Domain-Mail und nicht für privilegierte oder MFA-Rollen.
  - Passwort-Reset und E-Mail-Bestätigung: 256-Bit-Token gehasht, atomar eingelöst (auch bei 8 bzw. 12 parallelen POSTs genau einmal), Limits, Mindestantwortzeit. Registrierung ohne Konto-Enumeration.
  - Re-Auth für Sicherheitsaktionen; der letzte Faktor ist nicht entfernbar. API-JWT nur aus einer Web-Sitzung mit Same-Origin und Passwort-Bindung.
  - Redirect nach Login nur auf gleiche Herkunft; Forward-Header nur von vertrauenswürdigen Proxys.
- **Zugriff:**
  - Zentrale CSRF-Prüfung samt Ausnahmen. Admin-Abschnittsrahmen und alle Admin-JSON-Endpunkte mit Rolle, Fähigkeit, POST-Pflicht und CSRF; ebenso die delegierten Admin-Seiten.
  - Suite `admin-menu` 1011/1011: Die Capability im Katalog entspricht dem Gate der Seite. Alle 131 Admin-Link-Literale lösen auf.
  - `ApiRouter`: Admin-Endpunkte mit Fähigkeit; Entwürfe, private und geplante Seiten für Nicht-Redakteure gesperrt.
  - Mitgliederbereich: alle Aktionen mit CSRF und an die eigene `user_id` gebunden; Nachrichten-Threads nur für Teilnehmer; Menü löst über `MemberRouter` auf.
  - Vorschau-Links: SHA-256, 7 Tage gültig, widerrufbar, `noindex`/`no-store`. Geplante und private Beiträge sind in Blog, Archiven, Autorenseiten, Startseite und `cms-default` gefiltert.
  - Zahlungs-Rückkehrseite signiert. Downloads, Community-API und -Anhänge, Newsletter und Formular-Uploads geprüft.
- **XSS und Ausgabe:**
  - JSON-LD mit `JSON_HEX_TAG`; Meta, OG, canonical und hreflang escaped; RSS mit `escapeXml` und korrektem CDATA-Split; Sitemaps über XMLWriter.
  - Dompdf ohne Remote, PHP und JS; SVG-Upload gesperrt; Kennzeichnung „Anzeige“ escaped.
  - `sanitizeUrl` gegen `javascript:`, `data:` und `vbscript:` in allen Kodierungen.
  - CSP mit Nonce, `object-src 'none'` und Trusted Types; Mail-Header ohne Injection; alle Vorlagen von `cms-default` escapen am Kopf.
- **Admin-Backend und CSV:**
  - Keine gespeicherte HTML- oder Script-Injektion aus Gast- oder Mitgliederdaten auf 184 Admin-Seiten, auch nicht in Modals, `data-*`-Attributen oder JSON in HTML.
  - Der 404-Monitor übernimmt Daten nur über `.value`/`.textContent`. Rechnungs-HTML escaped alle Kundenfelder.
  - Alle CSV-Exporte setzen vor `= + - @`, TAB, CR, LF, führende Leerzeichen und Vollbreiten-Zeichen ein TAB-Präfix (LibreOffice zeigt Text). Das betrifft Formulare, Newsletter, Bestellungen, Nutzung, Weiterleitungen, 404, SEO-Meta, Downloads und SiteTable.
  - `CsvExchange::parse` entfernt den Formelschutz beim Rückimport; Grenzen für Größe und Zeilen gelten.
- **Admin-JavaScript:**
  - Keine Konsolen-, Seiten- oder HTTP-Fehler auf rund 150 Admin-Seiten. axe ohne Verstoß auf 11 Kernseiten.
  - Trusted-Types-Default-Policy (DOMPurify, fail closed).
  - Link-Panel nur über `createElement`/`textContent`, gefährliche Schemata abgewiesen, Fokusfalle und `destroy()` sauber.
  - Kein `eval` oder `new Function`, keine postMessage-Handler, keine Prototype Pollution. CSRF-Erneuerung einmalig.
  - Drawer, `<dialog>` und Hub-Mediathek mit Fokusfalle und Fokus-Rückgabe.
- **Einschleusen:**
  - Host-Header nur per Allowlist (`cms_runtime_host` nur `SITE_URL`, www und eingetragene Hub-Domains); Reset-Link aus `SITE_URL`.
  - `safeLocalPath` gegen `//`, `/\`, Steuerzeichen und Punktpfade.
  - SSRF-Schutz in `Http\Client`: alle privaten Bereiche, DNS-Pinning auch bei abschließendem Punkt und Großschreibung, keine automatische Weiterleitung.
  - XXE ausgeschlossen (`LIBXML_NONET`, kein `NOENT`); `unserialize` nur ohne Klassen; Doku-Sync mit git-Allowlist.
  - Kein Path Traversal in Sprachkatalogen, beim Laden von Themes und Plugins und bei Medien.
  - SQL: Bezeichner, Whitelists und `IN`-Platzhalter geprüft; der Writer für `config/app.php` escaped.
- **Dateien:**
  - Endungs- und Sperrliste, Doppelendungen, MIME-Prüfung; Pixelgrenzen vor dem GD-Decode.
  - `MediaDeliveryService` mit `realpath`, privaten Pfaden, `nosniff`, Range, ETag und Last-Modified.
  - Mitglieder-Uploads mit Kontingent; Formular-Uploads privat.
  - `extractTo` legt keine Symlinks an; Update-ZIP mit sha256, Duplikat- und CRC-Prüfung.
  - Backup-Verschlüsselung authentifiziert; Restore-Arbeitsordner gesperrt.
- **Update und Betrieb:**
  - Signaturprüfung fail-closed, Downgrade-Sperre, Update-Hosts per Allowlist.
  - `update.php` mit Admin, `manage_settings`, CSRF und MFA-Gate. `cli.php` und `update-recover.php` nur per CLI und nicht als root. Sperren `update-install` und `schema`.
  - Token für `cron.php` per `hash_equals`; `/api/v1/status` ohne Version für Nicht-Admins.
  - Release 4.3.5: Prüfsummen in PUBLIC, `update.json`, Manifest und `SHA256SUMS` identisch; `build-release --check=4.3.5` grün.
- **Bibliotheken:**
  - Keine Advisory trifft eine der 44 PHP- oder 32 npm-Versionen.
  - Integrität: PHP-Pakete byte-gleich mit Packagist, bis auf dokumentierte Anpassungen; npm-Tarballs per sha512 geprüft.
  - CommonMark mit `html_input = escape`; php-jwt fest HS256; Billion Laughs abgewiesen.
- **Kern:**
  - Slugs mit Umlauten. Geplante und Entwurfs-Beiträge anonym 404. 301 bei Groß-/Kleinschreibung und EN-Slug; ungültige Sprachpräfixe 404.
  - Kategoriearchiv stabil sortiert. Sitemaps und Feeds ohne geplante Beiträge. 405 mit `Allow`; Array-Parameter ohne 500.
  - Keine Deprecated-Meldungen unter PHP 8.5.
  - Newsletter-Versand mit `GET_LOCK`.
  - Cache-Header: anonym `public`; angemeldet `private, no-store` mit `Vary: Cookie`.
- **Leistung:**
  - Abfragebudgets bei Faktor 5 auf MariaDB grün: Frontend 10–29, Mitglieder 24–47, Admin 19–59 Abfragen. Kein N+1 auf Blog, Beitrag, Archiven, Feed, Sitemap und API.
  - CSV-Export von 15.000 Zeilen per Keyset mit 41 Abfragen in 0,41 s.
  - Feed-Cache 300 s mit ETag und 304. Seiten und Hubs mit ETag und Last-Modified.
  - `.htaccess` mit brotli/deflate und ein Jahr `immutable` für versionierte Assets.
  - Weiterleitungs-Lookup 0,08 ms bei 20.000 Regeln. Seitenleiste und „Beliebt“ sind auch bei 50.000 Beiträgen unkritisch.
  - OptionStore mit einer Abfrage für alle Autoload-Optionen. Sitzungen nur bei Bedarf.
  - Spitzenspeicher 8–10 MB je Anfrage. CLS 0 und TBT 26–36 ms (mobil gedrosselt).
- **Theme `cms-default`:**
  - Suite `theme-contract` grün. Keine CSP-, Trusted-Types- oder JS-Fehler auf 36 Adressen in drei Breiten.
  - Genau ein `h1` je Seite (außer `/sitemap` und `/authors`); alle Bilder mit `alt`; Landmarks vollständig.
  - Sichtbarer Fokus; `prefers-reduced-motion` im CSS. Mobile Navigation mit `inert`, Fokus, Escape und Fokusrückgabe.
  - Kommentarformular mit CSRF, Honeypot und signierter Startzeit. Kategorie-, Tag- und Autor-Paginierung über `page` funktioniert.
  - Google Fonts standardmäßig aus.
- **Verweise:**
  - Jeder ausgelöste Hook ist dokumentiert, außer `hub_deleted` (REFS-01). Jeder dokumentierte Hook wird ausgelöst.
  - Alle 35 CLI-Befehle mit Optionen dokumentiert. Schema v28 (119 Tabellen, Spalten in Reihenfolge) entspricht `DATABASE-SCHEMA.md`. 14 API-Routen dokumentiert.
  - 711 `Klasse::methode()`-Angaben vorhanden. 162 DOC-Köpfe auf 4.3.5. Keine verwaisten Doku-Dateien.
  - Keine TESTS-Pfade in DOC. Kataloge `de.yaml`/`en.yaml` deckungsgleich (4094 Schlüssel). Alle 827 literal verwendeten Schlüssel vorhanden.
- **Nebenläufigkeit:**
  - Formulare: höchstens 4 von 16 parallelen Einsendungen gespeichert (Limit 5). Eingangsbestätigung je Adresse hält.
  - Web-Vitals-Zähler unter `flock`. Captcha einmalig auch bei 4 parallelen Einsendungen.
  - KI-Kontingent: 20 parallele Reservierungen bei Limit 5 ergeben genau 5.
- **Datenschutz und Geheimnisse:**
  - Selbstexport ohne Geheimnisse und ohne Fremddaten. Admin-Exporte unter `private/` mit 0640/0750.
  - Ohne Einwilligung und mit „Nur Essenzielle“ nur das Sitzungscookie: keine Requests an GA4, Matomo oder Web-Vitals, YouTube als Platzhalter.
  - IP-Anonymisierung (IPv4 /24, IPv6 /48).
  - `CryptoService` mit XChaCha20-Poly1305 bzw. AES-256-GCM, HKDF je Kontext und Associated Data; Schlüsselring mit Umschlüsselung.
  - Alle Dienst-Geheimnisse verschlüsselt. Admin-Formulare geben Geheimnisse nicht in `value=` aus.
- **KI, Hub und Importer:**
  - Bösartige Modellausgaben werden beim Übersetzen und bei SEO-Metadaten bereinigt.
  - Cloud-Provider nur per HTTPS; Ollama nur auf freigegebenen Hosts; keine Redirects; Antwortgröße begrenzt.
  - Site-Kontextwechsel nur per POST mit CSRF. Hub-Domains ohne Hauptdomain und Dubletten.
  - Importer: alle Handler mit Token und nur für Admin; XSS-Nutzlasten bereinigt; `LIBXML_NONET`, DOCTYPE-Abweisung, 50-MB-Grenze; Berichte gesperrt und escaped.

### 7. Widerlegte Befunde

| ID | Gemeldet | Begründung |
|---|---|---|
| AUTH-W1 | Einstellung „Passkey-Login anzeigen“ schaltet den Passkey-Login nicht ab | Die Einstellung heißt „anzeigen“ und ist in `CMS-LOGINPAGE.md:38/111` als Button-Schalter beschrieben. Ohne registrierten Passkey gibt es keine Anmeldung; kein Sicherheitsproblem. |
| AUTH-W2 | Logout-Token per GET-Query landet in Logs | Das Token ist einmalig und wird beim Aufruf verbraucht, der zugleich die Sitzung beendet. Ein mitgeloggtes Token ist wertlos. |
| INJECT-W1 | Weitere LIKE-Präfixe ohne Escaping (Einstellungsgruppen, Forum, Weiterleitungen, Suchen-und-Ersetzen) | Überall gibt es eine exakte Nachfilterung (`str_starts_with`, Regex, `REPLACE` mit exaktem Wert). Kein abweichendes Ergebnis, keine falsche Zählung. |
| DEPS-W1 | Editor.js-Plugins upstream inaktiv, WebAuthn-RP-ID-Suffixvergleich upstream | Keine Advisory, alle Pakete auf letztem Stand. Der RP-ID-Patch ist dokumentiert und durch einen Test der Suite `security` abgesichert. Allgemeiner Rat, kein Mangel. |
| REFS-W1 | `AiProviderGateway` ohne Aufrufer, in der KI-Doku als Fassade beschrieben | Bewusste Abwärtskompatibilitäts-Fassade für Fremdcode (Docblock „New features must use AiService directly“). `AI-SERVICES.md` nennt `AiService` als Fassade, die Klasse nur als Datei. |
| REFS-W2 | Rückfall auf die nicht definierte Konstante `PLUGINS_PATH` | Zuerst wird `PLUGIN_PATH` geprüft und verwendet (`config/app.php`, `Bootstrap`). `PLUGINS_PATH` ist nur ein toter zweiter Rückfall ohne Fehlverhalten. |
| AJS-W1 | CSP erlaubt ungenutzte Trusted-Types-Policy-Namen | `cms365` und `sanitize-html` sind als Erweiterungspunkt für Themes dokumentiert (`DOC/theme/JAVASCRIPT.md`). Eine Policy anlegen kann nur bereits laufendes Skript; Namen sind ohne `allow-duplicates` einmalig. |
| AJS-W2 | Bild-Overlay im Editor nur per Maus erreichbar, Eingabe ohne Label | Das Overlay ist toter Code: Es sucht `.image-tool`, das Bild-Tool ist aber `CmsImageTool`. Kein unerreichbares Bedienelement. |
| AJS-W3 | Link-Panel berechnet die Position bei jedem Scroll-Ereignis ohne Drosselung | Scroll-Ereignisse feuern laut HTML-Spezifikation höchstens einmal je Frame. Der Listener hängt nur bei offenem Panel; kein Layout-Thrashing belegt. |

**Teilweise widerlegt** (die bestätigten Teile bleiben):

| Befund | Widerlegter Teil | Begründung |
|---|---|---|
| UPD-10 | `/health` antwortet bei DB-Ausfall mit 503-JSON | Bei DB-Ausfall scheitert schon der Bootstrap mit der 503-Fehlerseite; `renderHealth()` wird nicht erreicht. |
| CORE-04 | Standardmenü verlinkt fehlende Seiten und ist deutsch | `meridian_default_link_available()` blendet fehlende Ziele aus. Deutsche Menütexte sind Entscheidung AP-14.5 aus 4.3.5. Offen bleibt das `/en`-Präfix (F8-6). |
| THEME-11 | `/about` wird verlinkt; deutsche Menütexte | Wie CORE-04: `/about` wird gefiltert, Menütexte bleiben wie eingegeben. Offen bleiben feste Links ohne `/en`-Präfix in Header, Footer und `tag.php`. |
| REFS-09 (aus REFS#9) | „Save Changes“ als Freitext übersetzt | „Save Changes“ ist ein vorhandener Schlüssel und wird übersetzt. Nur die Löschregeln bleiben. |
| REFS-15 (aus GAP-REFS#12) | „Save Changes“ ungenutzt | Zehnmal literal verwendet; es bleiben 8 statt 9 ungenutzte Schlüssel. |

### 8. Offene Fragen

**Entscheidung des Betreibers (27.12.2026):** Schema v29 (nur hinzufügend) wird eingeführt, und für alle übrigen Fragen gilt der vorgeschlagene Standard. Alle bestätigten Befunde werden in 4.3.6 umgesetzt.

**Stand 4.3.6 (28.12.2026):** F8-1 und F8-3 … F8-13 sind wie vorgeschlagen umgesetzt. F8-2 ist erledigt: Der Gegencheck gegen die GitHub-Advisory-Datenbank lief über deren Datenbestand (`github/advisory-database`, geprüfte Advisories), kein gebündeltes Paket ist betroffen; Tabelle in [ADVISORIES-4.3.6.md](ADVISORIES-4.3.6.md).

Zu jeder Frage steht ein Vorschlag. Die Pakete setzen diesen Vorschlag um, solange der Betreiber nichts anderes entscheidet.

- **F8-1 · Schema v29 in einer Patch-Version (AP-436-23).**
  - Für 4.3.6 nötig: zwei zusammengesetzte Indizes auf großen Tabellen, die Sortierspalte `post_tag_rel.sort_at`, die fehlenden Tabellen `spam_blacklist` und `monitoring_trends` sowie Datenübernahmen (Legacy-Schlagwörter nach `post_tag_rel`, Befüllen von `published_at`, Hashen gespeicherter Session-IDs).
  - Die Linie 4.3.x blieb bisher bei v28.
  - **Vorschlag:** Schema v29 mit ausschließlich additiven Änderungen, ausgeführt über `schema:update --backup` bzw. *System → Updates*. Index-Aufbau auf großen Tabellen gehört nicht in einen Web-Request.
  - Alternative: bei v28 bleiben und die Elemente über die Laufzeit-Revision von `SchemaManager::ensureRuntimeSchema()` nachziehen.
- **F8-2 · GitHub-Advisories.**
  - Der direkte Abgleich über `gh api /advisories` war gesperrt; geprüft wurde über Packagist (enthält GHSA) und npm.
  - **Vorschlag:** Gegencheck gegen die GitHub-Advisory-Datenbank durch den Betreiber vor der Auslieferung von 4.3.6. Ohne Treffer keine Änderung.
- **F8-3 · Geräte-Cookie (AUTH-02).**
  - Durchsetzen oder nur die Doku korrigieren? Durchsetzen hieße: Die Sitzung endet ohne gültiges Cookie, die TTL wird an die Sitzungsdauer angeglichen.
  - **Vorschlag:** Doku korrigieren (Hilfscookie für verzögerte Sitzungen, kein Diebstahlschutz). Durchsetzen bräche Sitzungen hinter Proxys und bei Cookie-Blockern, und der Passwort-Fingerprint deckt den Diebstahlfall teilweise ab.
- **F8-4 · Zeitzone (CORE-09).**
  - Die Option global anwenden oder auf die bisherige Wirkung beschränken?
  - Global anwenden verschiebt die Anzeige von Planungszeiten bestehender Inhalte und braucht eine Upgrade-Notiz.
  - **Vorschlag:** In 4.3.6 das Feld ehrlich beschriften („gilt für Redaktionskalender und Community“). Die globale Anwendung mit Migration und Upgrade-Notiz für 4.4 vormerken.
- **F8-5 · `cron.php` als root (UPD-04).**
  - Warnung oder harte Sperre?
  - **Vorschlag:** In 4.3.6 Warnung in Log, `status`, `check` und als Alarm. Die harte Sperre mit Override `CMS_CRON_ALLOW_ROOT` für 4.4 im Changelog ankündigen, damit bestehende root-Crontabs nicht still ausfallen.
- **F8-6 · `/en`-Präfix der Standardziele (CORE-04, THEME-11).**
  - Sollen die Standardziele des Themes unter `/en` mit Präfix verlinken, obwohl Menütexte bewusst unübersetzt bleiben?
  - **Vorschlag:** Ja für interne Standardziele (Blog, Suche, Tag, Login) und für Seed-Menüs neuer Installationen. Gespeicherte Menüs bleiben unverändert.
- **F8-7 · Rechenaufgabe im Captcha (RACE-05, Entscheidung E7).**
  - **Vorschlag:** Die barrierefreie Alternative bleibt, wird aber je IP gezählt (3 je Stunde), darüber nur Proof-of-Work. Die Doku sagt offen, dass das Captcha gezielte Skripte nur bremst.
- **F8-8 · `use_ai_*` für Redakteure (AIHUB-10).**
  - Die Fähigkeiten stehen in den Standardrollen, die Endpunkte verlangen aber Admin.
  - **Vorschlag:** Als „derzeit nur Admin“ kennzeichnen. KI-Funktionen für Redakteure zu öffnen ist eine eigene Funktion für 4.4, mit Kontingent je Rolle.
- **F8-9 · Wer darf private Profile anschreiben (ACCESS-03)?**
  - **Vorschlag:** Empfänger nur per Benutzername oder Auswahl. Private Profile nur nach vorherigem Kontakt (bestehender Thread). Einheitliche Rückmeldung „gesendet, sofern der Empfänger existiert“.
- **F8-10 · Schreibrechte bei Rechnungen (ACCESS-06).**
  - **Vorschlag:** Neue Fähigkeit `invoices.manage` für Anlegen, Stornieren und Neu-Senden, standardmäßig nur Admin. Einstellungen nur mit `manage_settings`. Delegierte Rollen mit `invoices.view` verlieren die Schreibaktionen; Hinweis im Changelog.
- **F8-11 · Uploads bei Kontolöschung (PRIV-05).**
  - **Vorschlag:** Beim endgültigen Löschen werden `uploads/member/user-<id>` und `uploads/editorjs/user-<id>` samt Medienzeilen gelöscht. Inhalte, die diese Medien in Beiträgen verwenden, behalten einen Platzhalter.
  - Alternative: Option „Uploads behalten“ in den Datenschutz-Einstellungen.
- **F8-12 · Core-Sonderwege für fremde Plugins (REFS-24).**
  - Der Core enthält Pfade für Plugins, die weder im Repository noch im Marktplatz liegen: die M365-Lizenzen mit CSRF-Ausnahme, das Kontakt-Plugin und `phinit_head_meta_data`.
  - **Vorschlag:** Durch generische Filter ersetzen: CSRF-freie Plugin-Routen nur mit Signaturprüfung im Plugin, Menü über `cms_admin_menu`. Den toten Hook entfernen und im Changelog ankündigen.
  - Bitte bestätigen, dass keine eigenen externen Plugins des Betreibers davon abhängen.
- **F8-13 · Hub-Domains (AIHUB-12).**
  - **Vorschlag:** Login, Admin und Mitgliederbereich unter Hub-Domains per 301 auf die Hauptdomain umleiten; übrige Pfade wie bisher. Das Verhalten in `MULTISITES.md` und `HUBSITES.md` beschreiben.
