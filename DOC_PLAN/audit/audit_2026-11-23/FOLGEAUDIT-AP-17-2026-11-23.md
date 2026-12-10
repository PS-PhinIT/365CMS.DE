# AP-17 – Datenschutz und Compliance (Version 4.2.17)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank und ohne Browser. Maßstab: [Audit-Katalog, AP-17](../AUDIT-KATALOG-4.2.0.md#ap-17-datenschutz-und-compliance). Der Bericht betrifft nur AP-17; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Zwei Befunde (LOW bis MEDIUM, umgesetzt): Der 404-Monitor speicherte volle IP-Adressen, und beim endgültigen Löschen eines Kontos blieben Daten in Tabellen ohne Fremdschlüssel stehen. Offen: Consent, Rechtstexte, Kommentare und Protokolle.

**Nachtrag 06.12.2026:** Zwei weitere Befunde, umgesetzt: Die Selbstauskunft unter `/member/privacy` ließ Kommentare, Favoriten, Benachrichtigungen, Nachrichten, Bestellungen, Abos, Feed-Abos, Gruppen, SSO-Verknüpfungen, Passkeys und Sitzungen aus (TMP-AP17-3), und das Sicherheitsprotokoll wurde ohne eingeschaltete Firewall nie gelöscht (TMP-AP17-4).

**Nachtrag 07.12.2026:** INFO-3 umgesetzt: Die Admin-Auskunft schreibt jetzt eine Kern-Datei mit den Kontodaten (`AccountPrivacyExport`), auch für Anfragen ohne Konto. Die KI-Nutzung (`ai_quota_usage`) gehört zur Auskunft. TMP-AP17-2 lief auf MariaDB 10.11 mit den Fremdschlüsseln des Schemas ohne Rest durch (Abschnitt „Laufzeitprüfung“).

**Nachtrag 10.12.2026:** Die Punkte 17.2, 17.5 und 17.6 wurden gegen eine Testinstallation mit MariaDB 10.11 und PHP-Server im Browser geprüft (Chromium über Playwright, jede Anfrage an einen fremden Host protokolliert und abgebrochen). Ohne Entscheidung im Banner gab es keine Dritt-Anfrage. Sechs Befunde, alle umgesetzt: Der Dialog „Auswahl anpassen“ zeigte alle optionalen Kategorien angehakt und gesperrt, sodass „Auswahl speichern“ alles erlaubte (TMP-AP17-5, HIGH); die eigene Reichweitenmessung erfasste Angemeldete ohne und Gäste trotz Einwilligung nie (TMP-AP17-6, MEDIUM); ein Widerruf ließ geladene Tracker laufen und ihre Cookies stehen (TMP-AP17-7, MEDIUM); im Wartungsmodus waren Impressum, Datenschutz und Barrierefreiheitserklärung nicht erreichbar (TMP-AP17-8, MEDIUM); im Mitgliederbereich, auf den Anmeldeseiten und hinter dem Cookie-Banner fehlten Links auf Pflichtseiten (TMP-AP17-9, LOW bis MEDIUM); der Prüfhinweis der generierten Rechtstexte war grammatisch falsch (TMP-AP17-10, LOW).

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 17.1 Export, Löschung, Fristen | ja, mit Befund | Auskunft und Löschung über `dsgvo_export_data` und `dsgvo_delete_data` für Community, Formulare, Newsletter und Rechnungen (`CMS/core/Services/FeatureHooks/`), Feeds löschen. `MemberService::exportUserData()` exportierte Konto, Profilfelder und Einstellungen; seit dem Nachtrag über `UserDataExporter` auch die Kern-Tabellen ohne eigenen Hook (TMP-AP17-3). Fristen im `DataRetentionService`. Befund TMP-AP17-2. Seit dem Nachtrag vom 07.12.2026 auch KI-Nutzung im Export und Kern-Datei in der Admin-Auskunft (INFO-3). | Entscheidung zu Kommentaren (INFO-1). |
| 17.2 Consent | ja, mit Befund (Nachtrag 10.12.2026) | Im Browser: Startseite, Blogliste, Beitrag mit YouTube-, Vimeo- und Maps-Einbettung und externem Bild, Cookie-Einstellungen; Matomo, GA4, GTM und Meta-Pixel konfiguriert. Ohne Entscheidung keine Dritt-Anfrage, kein Cookie, keine Tracker-Objekte; Einbettungen und externe Bilder blockiert die CSP (INFO-4). Nach Zustimmung nur die gewählten Kategorien, nach Widerruf wieder nichts. Avatare sind Initialen (kein Gravatar), Google Fonts nur per Betreiberschalter (INFO-5). Eigene Messung mit Gast und Mitglied in der Datenbank nachgezählt. Befunde TMP-AP17-5 bis TMP-AP17-7. | Einbettungen mit Einwilligung statt Sperre (4.3); Funktionsnutzung Angemeldeter (INFO-6). |
| 17.3 Logs, IP | ja, mit Befund | Seitenaufrufe, Kommentare und Web-Vitals kürzen (`TrackingService::anonymizeIp()`, `CommentService::anonymizeIpAddress()`); Befund TMP-AP17-1 für den 404-Monitor. Sitzungsregister, Anmeldeversuche, Sicherheits- und Audit-Protokoll speichern die Adresse (Zweck: Sicherheit). Fristen: Anmeldeversuche werden beim Prüfen der Ratenbegrenzung gelegentlich bereinigt (`Security.php:693–698`, mindestens ein Tag) und von Status- und Systemdienst; abgelaufene Sitzungen ebenso. Sicherheitsprotokoll: Befund TMP-AP17-4. | Aktivitäts- und Audit-Protokoll ohne Frist (bewusst, Einstellung im Admin). |
| 17.4 Mails | ja (Teil) | Newsletter: Double-Opt-in, Bestätigen und Abmelden per Knopf (`POST`), einmalige-Klick-Abmeldung nach RFC 8058 (`NewsletterFrontendController.php`). | Keine Fremddaten in Mails: nicht geprüft. |
| 17.5 Rechtstexte | ja, mit Befund (Nachtrag 10.12.2026) | Im Admin bedient: Profil gespeichert, „Alle Seiten erzeugen“ (Impressum, Datenschutz, AGB, Widerruf, Barrierefreiheit, sobald deren Angaben gespeichert sind), Barrierefreiheitserklärung über das eigene Formular mit Seitenerzeugung. Baustein 8a folgt den Community-Einstellungen: Gastzugriff, Captcha und Mail-Benachrichtigung umgeschaltet, neu erzeugt, Text geändert. Befund TMP-AP17-10; Hinweise INFO-7 und INFO-8. | Abschnitte zu Kommentaren und Analyse folgen den Profilschaltern, nicht den Einstellungen (INFO-7); Zusage der Community-Mails (INFO-8, TMP-AP12-6). |
| 17.6 Impressum, Datenschutz, Erklärung | ja, mit Befund (Nachtrag 10.12.2026) | Im Browser als Gast, als Mitglied und im Wartungsmodus je 17 Wege: Startseite, Beitrag mit Kommentarformular, Kontakt, Registrierung, Newsletter, Forum, Anmeldung, Suche, 404, Mitgliederbereich (Dashboard, Profil, Sicherheit), Admin-Weiterleitung, die drei Pflichtseiten selbst und Cookie-Einstellungen; dazu Cookie-Banner und -Dialog. Ziel jeweils mit Status 200 geprüft. Befunde TMP-AP17-8 und TMP-AP17-9; nach der Korrektur auf allen Wegen alle drei Seiten verlinkt und erreichbar. | Datenschutzhinweis am Kommentarformular (INFO-9). |

## Abweichungen

### TMP-AP17-1 · 404-Monitor speichert die volle IP-Adresse (LOW bis MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/core/Services/RedirectService.php` (`logNotFound()`, `writeNotFoundLog()`), Aufruf `CMS/core/Router.php:947`.
- **Ablauf:** Jeder 404-Aufruf legt Pfad, Host, Referrer, User-Agent und die volle Client-IP in `not_found_logs` ab, bei jedem weiteren Treffer wird die Adresse mit der letzten überschrieben. Aufbewahrung 90 Tage. Gelesen wird die Adresse nirgends: Die Oberfläche und der CSV-Export wählen nur Pfad, Host, Referrer und Zähler (`RedirectService.php:601`, Verwaltungsliste ohne Anzeige der Spalte).
- **Auswirkung:** Personenbezogene Daten ohne erkennbaren Zweck; widerspricht dem Vorgehen des Projekts, Adressen bei Statistik und Kommentaren zu kürzen.
- **Korrektur:** Die Adresse wird vor dem Speichern mit `TrackingService::anonymizeIp()` gekürzt (IPv4 letztes Oktett 0, IPv6 erste 48 Bit). Bestehende Zeilen behalten die volle Adresse, bis die 90-Tage-Frist sie entfernt.
- **Regression:** `TESTS/security/ip-minimization.php` (Quelltextvertrag auf `logNotFound()` und Funktionsaufruf der Kürzung); die Mutante ohne Kürzung lässt zwei Prüfungen fehlschlagen. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP17-2 · Endgültiges Löschen lässt Personenbezug zurück (MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/core/Services/UserService.php` (`deleteUser()`, Zweig `$hard_delete`).
- **Ablauf:** `UserService::deleteUser($id, true)` löscht die Zeile in `users`. Mit Fremdschlüssel `ON DELETE CASCADE` auf `users` sind nur `user_meta`, `favorites` und `notifications` versehen (`SchemaManager.php`). Weitere 35 Tabellen tragen `user_id` ohne Regel; für Community, Formulare, Newsletter, Rechnungen und Feeds gibt es eigene Hooks, aber für `sessions` (IP, User-Agent), `passkey_credentials` (Schlüssel, Gerätename), `user_identities` (SSO-Kennung, E-Mail), `password_history` (Passwort-Hashes), `user_subscriptions`, `subscription_usage`, `user_group_members` und `ai_quota_usage` löscht nirgends Code (Skriptsuche nach `DELETE FROM` und `->delete(` je Tabelle). Auch die Löschanträge der Betroffenen (`DeletionRequestsModule.php:199`) laufen über diesen Weg.
- **Auswirkung:** Nach der „Löschung“ bleiben Zugangs- und Geräte-Daten der Person in der Datenbank (Art. 17 DSGVO); alte SSO-Verknüpfungen können eine spätere Neuanlage derselben Person stören (eindeutiger Schlüssel auf `provider, tenant_id, subject`).
- **Korrektur:** Neue Klasse `UserDataEraser` löscht diese acht Tabellen nach dem Löschen des Kontos und vor dem Hook `cms_user_deleted`; fehlende Tabellen und Sperren durch Fremdschlüssel brechen nicht ab. Bestellungen und Rechnungen (Aufbewahrungspflicht), Protokolle, Beiträge, Seiten und Kommentare bleiben bewusst.
- **Regression:** `TESTS/security/user-erasure.php`: SQLite im Speicher mit den Tabellen, Löschung für ein Konto, Zeilen anderer Konten und Bestellungen bleiben, fehlende Tabelle, ungültiges Präfix und Konto-ID 0; Quelltextvertrag auf den Aufruf im Zweig „endgültig löschen“. Die Mutante ohne Aufruf lässt eine Prüfung fehlschlagen. **Status:** umgesetzt. **Konfidenz:** hoch (SQLite im Test, MariaDB 10.11 im Nachtrag vom 07.12.2026).

### TMP-AP17-3 · Selbstauskunft unvollständig (MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/core/Services/MemberService.php` (`exportUserData()`), Aufruf `CMS/member/includes/class-member-controller.php:1488`.
- **Ablauf:** Der Download unter `/member/privacy` enthielt das Konto (Name, Adresse, Rolle, Status), Profilfelder, Datenschutz- und Benachrichtigungseinstellungen sowie die Bereiche, die sich über `cms_member_export_data` anmelden (Rechnungen, Newsletter, Formulare, Community). Kern-Tabellen mit Personenbezug ohne eigenen Hook fehlten: eigene Kommentare (mit E-Mail und IP), Favoriten, Benachrichtigungen, private Nachrichten, Bestellungen (Name, Anschrift, Telefon), Abos samt Nutzung, Feed-Abos, Gruppen, SSO-Verknüpfungen, Passkeys und Sitzungen (IP, Browser).
- **Auswirkung:** Die Auskunft nach Art. 15 DSGVO war unvollständig; die Seite verspricht einen vollständigen Selbstexport.
- **Korrektur:** Neue Klasse `UserDataExporter` (Gegenstück zu `UserDataEraser`) mit zwölf Abschnitten und fest benannten Spalten; Geheimnisse und technische Kennungen bleiben draußen (Sitzungs-ID und -Inhalt, Passkey-Schlüssel, Kennungen beim Zahlungsanbieter). Gast-Kommentare und Gast-Bestellungen kommen nur über die bestätigte Adresse dazu (`EmailVerificationService::matchableEmail()`), wie bei den Funktionsbereichen. Je Abschnitt höchstens 5 000 Zeilen, Kürzungen in `_truncated`. Aufruf in `exportUserData()` vor dem Filter `cms_member_export_data`.
- **Nachweis:** Auf MariaDB 10.11 laufen alle zwölf Abfragen gegen das echte Schema. Im Browser (Playwright, PHP-Entwicklungsserver) enthielt der Download nach dem Anlegen von Testdaten den eigenen Kommentar, Favorit, Benachrichtigung, Nachricht und Bestellung, nicht den fremden Gast-Kommentar und keine Anbieter-Kennungen.
- **Regression:** `TESTS/security/user-export.php`: SQLite im Speicher mit allen Abschnitt-Tabellen samt geheimer Spalten; nur Zeilen des Kontos, keine Geheimnisse, Gast-Zeilen nur mit Adresse, Zeilengrenze, fehlende Tabelle, ungültiges Präfix; Quelltextvertrag auf den Aufruf vor dem Filter. Mutanten (Sitzungsinhalt in der Spaltenliste, fremde Nachrichten, Aufruf entfernt) fallen auf. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP17-4 · Sicherheitsprotokoll ohne Frist bei ausgeschalteter Firewall (LOW bis MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/core/Services/SecurityRuntimeService.php:322–335` (`cleanupExpiredRuntimeBlocks()`), Schreiber `AntispamService.php:235`, `Forms/FormSpamGuard.php:241`, `Community/Service/ContentGuard.php:707`.
- **Ablauf:** `security_log` speichert IP-Adresse, Pfad und Browserkennung jeder Abweisung durch Firewall, Antispam, Formular-Spamschutz und Community-Inhaltsprüfung. Gelöscht wurde nur in `cleanupExpiredRuntimeBlocks()` nach 7 Tagen, und die Methode läuft nur, wenn die Firewall eingeschaltet ist (`firewall_enabled`, Standard aus). Antispam, Formulare und Community schreiben unabhängig davon.
- **Auswirkung:** Auf Installationen ohne Firewall wuchs das Protokoll unbegrenzt; IP-Adressen blieben ohne Frist gespeichert.
- **Korrektur:** Regel `security_log` im `DataRetentionService` (Standard 7 Tage, Spalte `created_at`, Filter `cms_data_retention_days`), sichtbar unter *Rechtliches → Löschfristen*. Die Bereinigung der Firewall bleibt zusätzlich bestehen.
- **Nachweis:** Auf MariaDB bei ausgeschalteter Firewall: Trockenlauf meldet einen fälligen Eintrag, der Lauf löscht den 30 Tage alten und lässt den einen Tag alten stehen.
- **Regression:** `TESTS/security/security-log-retention.php` (Frist, Datumsspalte, Regel in der Übersicht, Schreiber ohne Firewall-Bezug); ohne Korrektur rot. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP17-5 · Consent-Dialog wählt alle Kategorien vor und sperrt sie (HIGH, umgesetzt)

- **Fundstelle:** `CMS/assets/js/cookieconsent-init.js:17–40` (`createElement()`), Kontrollkästchen im Dialog „Auswahl anpassen“.
- **Ablauf:** `createElement()` setzte jedes Attribut mit `setAttribute()`, auch den Wert `false`. Die Kästchen der optionalen Kategorien erhielten so `checked="false"` und `disabled="false"`; für HTML zählt bei booleschen Attributen nur das Vorhandensein. Im Browser waren „Statistik“ und „Marketing“ angehakt und nicht abwählbar.
- **Auswirkung:** Wer im Dialog „Auswahl speichern“ drückte, ohne etwas zu ändern, stimmte allen Kategorien zu; gemessen wurden danach Anfragen an `matomo.js`, `gtag/js`, `gtm.js` und `fbevents.js`. Eine Auswahl einzelner Kategorien war nicht möglich. Eine vorausgewählte Einwilligung ist keine wirksame Einwilligung (Art. 4 Nr. 11 und Art. 7 DSGVO, § 25 TDDDG).
- **Korrektur:** `false` wird wie `null` übersprungen. Ohne Änderung speichert der Dialog nur `necessary`; „Statistik“ allein lädt nur Matomo und GA4.
- **Regression:** `TESTS/analytics-consent/run.php`, Abschnitt 6 (Quelltext) und Abschnitt 7 (Browser über `TESTS/analytics-consent/browser.cjs`, nur mit node und Playwright): Kästchen nicht angehakt und bedienbar, Speichern ohne Änderung ergibt `['necessary']` ohne Dritt-Anfrage, nur Statistik lädt nur das Statistik-Skript. Gegenprobe mit dem alten Skript: Kästchen angehakt und gesperrt, alle drei Kategorien gespeichert, Matomo und Meta-Pixel geladen. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP17-6 · Eigene Reichweitenmessung ohne Einwilligung für Angemeldete, nie für Gäste (MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/core/Services/TrackingService.php:128` (`hasAnalyticsConsent()`), genutzt von `ThemeManager::trackPageView()` (`CMS/core/ThemeManager.php:499`), `CoreWebVitalsService.php:407` und `FeatureUsageService.php:175`.
- **Ablauf:** Angemeldete galten pauschal als eingewilligt („implicitly consented via registration T&C“). Für alle anderen zählte `$_SESSION['analytics_consent']`, das nirgends gesetzt wird; die Entscheidung im Cookie-Banner wurde nicht gelesen.
- **Auswirkung:** Gemessen: Ein Mitglied ohne Entscheidung erzeugte für drei Seiten drei Zeilen in `page_views` (Konto-ID, Sitzung, Browserkennung, gekürzte IP) und drei Web-Vitals-Zeilen. Gäste mit Einwilligung wurden nie erfasst. Eine Einwilligung lässt sich nicht über Nutzungsbedingungen einholen; die Statistik war zudem einseitig.
- **Korrektur:** Einwilligung nur, wenn der Consent-Banner aktiv ist und die Kategorie `analytics` gewählt wurde, für Gäste und Angemeldete gleich. Ist der Banner aus, wird nichts erfasst. `DOC/admin/seo/ANALYTICS.md` beschreibt das.
- **Nachweis:** Mitglied ohne Einwilligung 0 Seitenaufrufe und 0 Web-Vitals; Mitglied mit `analytics` 3 Seitenaufrufe; Gast mit `analytics` 2 Seitenaufrufe ohne Konto.
- **Regression:** `TESTS/security/consent-tracking.php` (Banner aus, keine Entscheidung, nur notwendige, nur Marketing, Statistik, Gast und Angemeldete); gegen den alten Stand 5 Fehlschläge. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP17-7 · Widerruf stoppt geladene Tracker nicht und lässt ihre Cookies stehen (MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/assets/js/cms-analytics.js:152–197` (`providerCookies`, `revokeIfNeeded()`).
- **Ablauf:** Der Lader startete Anbieter bei Zustimmung, reagierte auf einen Widerruf aber nicht. Die bereits geladenen Skripte liefen auf der Seite weiter, ihre Cookies (`_ga`, `_pk_id.*`, `_fbp`) blieben bestehen.
- **Auswirkung:** Nach dem Widerruf unter `/cookie-einstellungen` blieben Kennungen der Anbieter gespeichert und wurden beim nächsten Laden mitgesendet, sobald ein Skript sie las. Der Widerruf muss so einfach wirken wie die Einwilligung (Art. 7 Abs. 3 DSGVO).
- **Korrektur:** Bei einem Widerruf einer Kategorie mit gestartetem Anbieter löscht der Lader dessen Cookies (Pfad `/`, Host und übergeordnete Domains) und lädt die Seite einmal neu. `DOC/admin/legal/COOKIES.md` beschreibt den Ablauf.
- **Nachweis:** Widerruf über alle drei Wege der Seite `/cookie-einstellungen`: einmal neu geladen, `_ga`, `_pk_id.1.abcd` und `_fbp` entfernt, eigene Cookies bleiben, danach keine Dritt-Anfrage.
- **Regression:** `TESTS/analytics-consent/run.php`, Abschnitte 6 und 7; Gegenprobe mit dem alten Lader: kein Neuladen, `_pk_id` bleibt. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP17-8 · Wartungsmodus sperrt Impressum, Datenschutz und Barrierefreiheitserklärung (MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/core/Router.php:395` (`shouldServeMaintenancePage()`), `:435` (`renderMaintenancePage()`).
- **Ablauf:** Im Wartungsmodus erhielt jede Seite außer Anmeldung und Admin den Status 503, auch `/impressum`, `/datenschutz` und `/barrierefreiheit`. Die Wartungsseite verlinkte nur die Startseite, die selbst 503 liefert.
- **Auswirkung:** Während einer Wartung war die Anbieterkennzeichnung nicht erreichbar, obwohl sie ständig verfügbar sein muss (§ 5 DDG); dasselbe galt für Datenschutzerklärung und Barrierefreiheitserklärung. Die Anmeldeseite blieb erreichbar und verlinkte auf diese Seiten, die Links endeten in der Wartungsseite.
- **Korrektur:** Die in den Rechtstexten zugeordneten (`imprint_page_id`, `privacy_page_id`, `accessibility_page_id`), veröffentlichten und nicht gelöschten Seiten bleiben im Wartungsmodus erreichbar; andere Pfade nicht, auch nicht AGB. Die Wartungsseite (Theme und Rückfall) verlinkt sie. Die Auflösung liegt in `CMS/core/Services/Legal/LegalPageLinks.php` und wird auch von TMP-AP17-9 genutzt.
- **Nachweis:** Im Browser bei eingeschaltetem Wartungsmodus: die drei Seiten mit 200 und vollem Theme, alle anderen 503 mit Linkleiste „Impressum · Datenschutzerklärung · Erklärung zur Barrierefreiheit“.
- **Regression:** `TESTS/security/maintenance-legal-pages.php`, erster Block (zugeordnete Seiten frei, AGB, Entwurf, Papierkorb und fehlende Zuordnung gesperrt, Linkleiste); gegen den alten Stand 5 Fehlschläge. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP17-9 · Pflichtseiten im Mitgliederbereich, auf Anmeldeseiten und hinter dem Cookie-Banner nicht verlinkt (LOW bis MEDIUM, umgesetzt)

- **Fundstelle:** `CMS/member/partials/footer.php` (Fuß des Mitgliederbereichs), `CMS/core/Services/CmsAuthPageService.php:1244` (`resolveLegalLinks()`) mit `CMS/views/auth/cms-auth.php`, `CMS/assets/js/cookieconsent-init.js:409` mit `CookieConsentService.php` (Banner-Konfiguration).
- **Ablauf:** Der Mitgliederbereich hat keinen Theme-Fuß; sein eigener Fuß nannte nur Jahr und Seitenname. Gemessen: weder Impressum noch Barrierefreiheitserklärung auf Dashboard, Profil und Sicherheit. Anmelde- und Registrierungsseite nannten Impressum und Datenschutz, nicht die Barrierefreiheitserklärung. Der Cookie-Banner liegt am unteren Rand über dem Seitenfuß; ein Klick auf „Impressum“ im Fuß wurde vom Banner abgefangen, im Banner selbst stand nur „Datenschutz“.
- **Auswirkung:** Angemeldete Mitglieder erreichten das Impressum nur über einen Umweg aus dem Bereich heraus; Besucher erreichten es vor ihrer Entscheidung im Banner nicht per Klick. Impressum und Datenschutzerklärung dürfen vom Banner nicht verdeckt werden; die Barrierefreiheitserklärung soll von jeder Seite aus erreichbar sein.
- **Korrektur:** Linkleiste mit den drei Pflichtseiten im Fuß des Mitgliederbereichs; Barrierefreiheitserklärung auf den Anmeldeseiten aus `accessibility_page_id`; Impressum im Banner und im Dialog neben dem Datenschutz-Link (`imprintUrl`, nur wenn eine veröffentlichte Seite zugeordnet ist).
- **Nachweis:** Erneuter Durchlauf als Gast und Mitglied: auf allen 17 Wegen Impressum, Datenschutz und Barrierefreiheit verlinkt, Banner mit `/datenschutz` und `/impressum`.
- **Regression:** `TESTS/security/maintenance-legal-pages.php`, zweiter Block (Linkleiste, Fuß des Mitgliederbereichs, Auflösung für die Anmeldeseiten); gegen den alten Stand 3 Fehlschläge. `TESTS/analytics-consent/run.php` (Banner und Dialog mit beiden Links im Browser, Quelltextvertrag); Gegenprobe ohne `imprintUrl`: nur `/datenschutz`. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP17-10 · Prüfhinweis der Rechtstexte grammatisch falsch (LOW, umgesetzt)

- **Fundstelle:** `CMS/admin/modules/legal/LegalSitesModule.php:1571` (`buildTemplateNotice()`).
- **Ablauf:** Der Hinweis über jeder generierten Seite begann fest mit „Dieses“. Auf veröffentlichten Seiten stand „Dieses Datenschutzerklärung wurde …“, „Dieses Widerrufsbelehrung“ und „Dieses Widerrufs-Hinweis“.
- **Auswirkung:** Sichtbarer Fehler auf öffentlichen Rechtstexten; inhaltlich ohne Folgen.
- **Korrektur:** „Die Vorlage „Datenschutzerklärung“ wurde … erzeugt. Sie ist …“ für alle Bezeichnungen. Die Vorlagenversion bleibt, weil sich nur der Hinweis ändert.
- **Regression:** `TESTS/security/legal-template-notice.php` (jede Bezeichnung aus dem Quelltext); gegen den alten Stand 8 Fehlschläge. **Status:** umgesetzt. **Konfidenz:** hoch.

## Hinweise ohne Änderung

- **INFO-1:** Kommentare angemeldeter Personen behalten nach dem endgültigen Löschen Name und E-Mail im Kommentar; die IP wird nach der Frist entfernt (`CommentService.php:549`). Ob Kommentare anonymisiert oder gelöscht werden sollen, ist eine Entscheidung des Betreibers.
- **INFO-2:** Die Tabellen `failed_logins` und `blocked_ips` kommen im Schema vor, werden aber nirgends beschrieben (`DashboardService.php:508` vermerkt „existiert noch nicht“); Rest einer früheren Fassung.
- **INFO-3 (umgesetzt 07.12.2026):** Die Admin-Auskunft (*Rechtliches → Auskunft & Löschen*, „abschließen“) löste nur `dsgvo_export_data` aus; Kontodaten des Kerns kamen dort nicht mit, für Anfragen per Post oder E-Mail fehlte eine Kern-Datei. Jetzt schreibt `CMS/core/Services/AccountPrivacyExport.php` beim Abschließen eine JSON-Datei in den privaten Speicher (`privacy/account-exports/`, 30 Tage): mit Konto dieselben Kerndaten wie die Selbstauskunft (`MemberService::exportCoreUserData()`, ohne die Bereiche aus `cms_member_export_data`, die ihre eigenen Dateien schreiben), ohne Konto nur die Abschnitte mit Adressbezug (Gast-Kommentare, Gast-Bestellungen); liefert die Adresse nichts, entsteht keine Datei. Download im Admin nur über einen gegen ein festes Muster geprüften Dateinamen (`admin/data-requests.php`, `?account_export=`), Audit-Eintrag `legal.privacy.account_export`. Dabei auch die KI-Nutzung (`ai_quota_usage`: Bereich, Zeitraum, Anbieter, Zähler) als Abschnitt `ai_usage` in `UserDataExporter`. Regression: `TESTS/security/user-export.php` (Gast-Auskunft nur mit Adressabschnitten, Abschnitt `ai_usage`, Dateiname mit Pfad oder fremder Endung abgelehnt, Quelltextvertrag auf Admin-Ablauf und Download).
- **INFO-4 (10.12.2026):** YouTube-, Vimeo- und Maps-Einbettungen sowie Bilder von fremden Hosts lädt der Browser nicht, weil die CSP (`default-src 'self'`, kein `frame-src`) sie blockiert. Das ist datenschutzfreundlich, die Einbettungen funktionieren aber nie, auch nicht nach Zustimmung. Einbettungen mit Zwei-Klick-Lösung und Kategorie im Banner gehören zu 4.3.
- **INFO-5 (10.12.2026):** Google Fonts lädt das Standard-Theme nur, wenn der Betreiber es einschaltet (`typography.google_fonts`, ab Werk aus, mit Warnung im Admin); der Schalter fragt keine Einwilligung ab. Ohne Schalter kommen alle Schriften vom eigenen Server.
- **INFO-6 (10.12.2026):** `FeatureUsageService` erfasst Funktionsnutzung Angemeldeter weiter ohne Einwilligung (`FeatureUsageService.php:175`), Gäste nur mit `analytics`. Ob die Funktionsnutzung als Betriebsstatistik ohne Einwilligung zulässig ist, entscheidet der Betreiber; die Datenschutzerklärung nennt sie nicht.
- **INFO-7 (10.12.2026):** Die Abschnitte des Datenschutztexts folgen den Profilschaltern (`legal_profile_has_*`), nicht den Einstellungen. Gemessen: Kommentare waren auf der Testseite offen und Matomo, GA4 und Meta-Pixel konfiguriert, der Text enthielt dennoch weder Kommentar- noch Analyseabschnitt, weil beide Schalter ab Werk aus sind. Der Prüfhinweis verlangt die Kontrolle; eine Vorbelegung der Schalter aus den Einstellungen wäre ein Folgeschritt.
- **INFO-8 (10.12.2026):** Baustein 8a sagt bei `notify_mail` (ab Werk an) Mail-Benachrichtigungen für Abos, Antworten, Zitate und Reaktionen zu. Diese entstehen derzeit nicht, weil die Empfänger nicht angemeldet sind (AP-12, TMP-AP12-6). Der Text beschreibt damit mehr Verarbeitung, als stattfindet; mit der Verdrahtung in AP-11 stimmt er wieder.
- **INFO-9 (10.12.2026):** Kontakt-, Registrierungs- und Newsletterformular verlinken die Datenschutzerklärung am Formular, das Kommentarformular nicht (nur über den Seitenfuß). Im Wartungsmodus liefert `/cookie-einstellungen` 503; die Wartungsseite lädt keine Tracker, daher ohne Folgen.

## Testlauf und Übergabe

PHP 8.3.6 CLI unter Linux, `pdo_sqlite`. Gesamtlauf aller Suiten grün; neue Prüfungen rot ohne, grün mit der Korrektur (Mutanten).

### Laufzeitprüfung 07.12.2026

MariaDB 10.11, PHP 8.3.6, Testinstallation mit Schema v27 und PHP-Entwicklungsserver, Browser über Playwright.

- **Fremdschlüssel (TMP-AP17-2):** Auf `users` verweisen mit `ON DELETE CASCADE` nur `favorites`, `messages` (Absender, Empfänger), `notifications` und `user_meta`. Keine der acht Tabellen aus `UserDataEraser` hat einen Fremdschlüssel; nichts sperrt die Reihenfolge. Ein Konto mit je einer Zeile in allen acht Tabellen und einem Profilfeld wurde über `UserService::deleteUser($id, true)` gelöscht: danach 0 Zeilen in allen acht Tabellen, in `user_meta` und in `users`.
- **Admin-Auskunft (INFO-3):** Anfrage mit Konto abgeschlossen: Datei mit Konto, Profilfeldern, Einstellungen und den Abschnitten aus `UserDataExporter` einschließlich `ai_usage`, ohne Passwort-Hash und Sitzungsinhalt. Anfrage ohne Konto (Adresse mit Gast-Kommentar und Gast-Bestellung): Datei nur mit `comments` und `orders`. Download angemeldet als Admin mit `Cache-Control: no-store`; ohne Anmeldung Weiterleitung zur Anmeldung; Dateiname mit `../` führt zurück zur Übersicht.

Nachtrag 10.12.2026: Testinstallation mit MariaDB 10.11 (eigener Port) und PHP-Server, Chromium über Playwright mit protokollierten und abgebrochenen Dritt-Anfragen; Gast, Mitglied und Admin; Wartungsmodus über die Option `maintenance_mode`. Neue Schutzprüfungen `TESTS/security/consent-tracking.php`, `TESTS/security/maintenance-legal-pages.php` und `TESTS/security/legal-template-notice.php`; Suite `analytics-consent` um Quelltextvertrag und Browserprüfung (`TESTS/analytics-consent/browser.cjs`) erweitert. Jede Prüfung gegen den alten Stand rot. Gesamtlauf aller Suiten grün.

**Offen:** Entscheidung zu Kommentaren (INFO-1); Einbettungen mit Einwilligung (INFO-4, 4.3); Funktionsnutzung Angemeldeter (INFO-6); Vorbelegung der Profilschalter (INFO-7); Community-Benachrichtigungen (INFO-8, AP-11).
