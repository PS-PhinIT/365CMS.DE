# 365CMS Projektdokumentation | Core: Implementierungsstatus

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Schema:** v38 | **Status:** Stable

## English (summary)

Runtime snapshot verified against 4.2.0 on 2026-11-23; 4.2.21 to 4.2.23 (2026-12-13) add the audit fixes of 4.2.1 to 4.2.20, the legal-text fixes and the Editor.js blocks “Zeitleiste” (timeline) and “Vorfallsanzeige” (incidents) without a schema change; 4.2.24 only updates documentation. 4.3.0 (2026-12-14) adds the console `cli.php`, shared locks, a common preflight and alerts; schema `v28` adds the table `alert_state`. 4.3.1 (2026-12-20), 4.3.2 (2026-12-22) and 4.3.3 (2026-12-27) fix the medium findings, the low findings and the remaining points of the audit of 4.3.0 without a schema change. 4.3.4 (2026-12-27) fixes the remaining points of the audit of 4.2.0 and trims the bundled libraries; 4.3.5 (2026-12-27) adds link properties in the editor and the “Anzeige” label for sponsored posts, both without a schema change. 4.3.6 (2026-12-28) implements all findings of the audit of the 4.3.x line; schema `v29` adds the tables `spam_blacklist` and `monitoring_trends`, the column `post_tag_rel.sort_at`, new indexes and one-time data migrations. 4.3.7 (2026-12-28) fixes the bulk WebP conversion without a schema change. 4.3.8 (2026-12-28) adds the web server and `.htaccess` check without a schema change. 4.3.9 (2026-12-28) reworks the database maintenance page without a schema change. 4.3.10 (2026-12-29) contains corrections and hardening without a schema change; 4.3.11 (2026-12-29) repairs references to replaced images. 4.4.0 (2026-12-29) adds custom fields and content types, further languages, live preview, managed API, backup schedule, broken link checker; schema `v30` adds twelve tables and the column `custom_fields_json`. The Community module is implemented as a core module with public and member routes, admin management, Community-specific access/moderation services, retention/privacy integration and schema `v27`. Lists use keyset pagination without `OFFSET`; Community values are stored in UTC and access decisions fail closed.

## Deutsch

### Versionsstand

| Merkmal | Wert | Quelle |
|---|---|---|
| Core-Version | `4.6.1`, Release `2027-01-02`, Status `stable` (Zugriffsregeln für Inhalte und Blöcke, Bereiche für Rollen in der Redaktion, Termine bei Seiten; 4.6.0: E-Rechnungen als ZUGFeRD und XRechnung, Angaben für Unternehmen in der Kasse, „Stornieren und neu ausstellen“; 4.5.4: gespeicherte Listenansichten, Prüfung auf Barrieren im Editor und als Bericht, „Als Benutzer ansehen“ mit Protokoll; 4.5.3: eigene Bilder und Screenshots für Downloads, Abgleich von Download-Kategorien mit öffentlichen Repositorys auf GitHub; 4.5.2: öffentliche Upload-Seite mit Einladungen und Eingang, Download-Seite abschaltbar, neue Seite „Cookies und Dienste“; 4.5.1: Release-Pakete, mehrstufige Freigabe und Notizen für Teams, Mehrfachauswahl in Listen, Newsletter aus Beiträgen, Updates lassen eigene Dateien stehen; 4.5.0: Arbeitsfassungen und Freigabe für veröffentlichte Inhalte, Befehlspalette mit Strg+K, Voreinstellungen für den Block-Editor; 4.4.6: zweites großes Audit mit 160 Korrekturen, Vollsicherung mit privaten Dateien, Farbe im Adminbereich; 4.4.5: Leistung mit großen Datenmengen, Benutzergruppen mit vielen Mitgliedern, Datenschutz und Barrierefreiheit; 4.4.4: Korrekturen aus den Audit-Läufen: Einstellungen, Mailversand, Sammelaktionen, DSGVO-Anträge und englische Mitgliederseiten; 4.4.3: Fehlerschutz für Plugins mit abgesichertem Modus, Dateiprüfung, bekannte Geräte und geleakte Passwörter, Stückliste und KI-Hilfe für weitere Rollen; 4.4.2: Consent Mode, strukturierte Daten aus Feldern, interne Linkvorschläge, Fachglossar und XLIFF; 4.4.1: Mediathek mit Fokuspunkt, Zuschnitt, Ersetzen und Upload in Teilstücken; 4.4.0: eigene Felder und Inhaltstypen, weitere Sprachen, Live-Vorschau, verwaltete API, Zeitplan für Sicherungen, Broken Link Checker; 4.3.11: Verweise auf fehlende Bilder, gleiche Warnungen im Protokoll zusammengefasst; 4.3.10: Korrekturen und Absicherung; 4.3.9: Datenbank-Wartung und Kapazitätsprüfung; 4.3.8: Prüfung von Webserver und `.htaccess`; 4.3.7: korrigierte WebP-Massenkonvertierung; davor alle Befunde aus dem Audit der Linie 4.3.x, Link-Eigenschaften im Editor, Kennzeichnung „Anzeige“ und Korrekturen aus den Audits von 4.2.0 und 4.3.0; seit 4.3.0 Konsole `cli.php`, gemeinsame Sperren und Vorprüfung, Alarme) | `CMS/core/Version.php`, `CMS/update.json` |
| Schema | `v37` seit 4.6.1 (158 Tabellen: 90 bis `v26`, 28 des Community-Moduls aus `v27`, `FEATURE_TABLES_V27`, `alert_state` aus `FEATURE_TABLES_V28` sowie `spam_blacklist` und `monitoring_trends` aus `FEATURE_TABLES_V29`, zwölf aus `FEATURE_TABLES_V30`, `content_drafts` aus `FEATURE_TABLES_V31`, sieben aus `FEATURE_TABLES_V32`, drei aus `FEATURE_TABLES_V33`, fünf aus `FEATURE_TABLES_V34`, fünf aus `FEATURE_TABLES_V35`, vier aus `FEATURE_TABLES_V37`) | `SchemaManager::SCHEMA_VERSION`, `MigrationManager::SCHEMA_VERSION`, `SchemaManager::FEATURE_TABLES_V26`, `SchemaManager::FEATURE_TABLES_V27`, `SchemaManager::FEATURE_TABLES_V28`, `SchemaManager::FEATURE_TABLES_V29`, `SchemaManager::FEATURE_TABLES_V30`, `SchemaManager::FEATURE_TABLES_V31`, `SchemaManager::FEATURE_TABLES_V32`, `SchemaManager::FEATURE_TABLES_V33`, `SchemaManager::FEATURE_TABLES_V34`, `SchemaManager::FEATURE_TABLES_V35`, `SchemaManager::FEATURE_TABLES_V37`, [DATABASE-SCHEMA.md](DATABASE-SCHEMA.md) |
| PHP | ≥ 8.4.1 | `CMS_MIN_PHP_VERSION` in `CMS/config.php` und `CMS\Version::MIN_PHP` (es zählt das Maximum, `Version::minimumPhp()`), `min_php` in `update.json` |
| Datenbank | MySQL ≥ 5.7 / MariaDB (empfohlen MySQL 8.0+ / MariaDB 10.6+) | Update-Preflight |
| Standard-Theme | `cms-default` 1.3.6 („Meridian CMS Default“) | `CMS/themes/cms-default/theme.json` |
| Mitgeliefertes Plugin | `cms-importer` 3.2.6 | `CMS/plugins/cms-importer/cms-importer.php` |
| Änderungshistorie | alle Releases | [../../Changelog.md](../../Changelog.md) |


### Funktionsbereiche

| Bereich | Status | Dokumentation |
|---|---|---|
| Seiten/Beiträge (DE/EN, Revisionen mit Vergleich/Wiederherstellen, Planung, Veröffentlichungs-Checkliste, Autosave) | produktiv | [../admin/pages-posts/](../admin/pages-posts/README.md) |
| Admin-Oberfläche (Seitenleiste, Site-Umschalter, Plugin-Zuweisung je Site, Systemhinweise) | produktiv | [../admin/README.md](../admin/README.md) |
| Editor.js / SunEditor | produktiv | [../assets/editorjs/README.md](../assets/editorjs/README.md) |
| Editor.js-Blöcke „Zeitleiste“ (seit 4.2.21) und „Vorfallsanzeige“ (seit 4.2.23) | produktiv | [../admin/pages-posts/TIMELINE.md](../admin/pages-posts/TIMELINE.md), [../admin/pages-posts/INCIDENTS.md](../admin/pages-posts/INCIDENTS.md) |
| Medien (Bibliothek, WebP, Thumbnails) | produktiv | [../admin/media/MEDIA.md](../admin/media/MEDIA.md) |
| Medien: AVIF-Fassungen, `<picture>`-Ausgabe, Verwendungsnachweis | produktiv | [../admin/media/MEDIA-TOOLS.md](../admin/media/MEDIA-TOOLS.md) |
| Vier-Augen-Prinzip, Vorschau-Links, EditorJS Block Vorlagen, Ablauf und Wiedervorlage | produktiv | [../admin/pages-posts/REVIEW.md](../admin/pages-posts/REVIEW.md), [../admin/pages-posts/BLOCK-TEMPLATES.md](../admin/pages-posts/BLOCK-TEMPLATES.md), [../admin/pages-posts/EDITORIAL-CALENDAR.md](../admin/pages-posts/EDITORIAL-CALENDAR.md) |
| Benutzer, Rollen, Gruppen | produktiv | [../admin/users-groups/](../admin/users-groups/README.md) |
| Anmeldung (Passwort, TOTP, Passkeys, LDAP) | produktiv | [SECURITY.md](SECURITY.md) |
| Passwort-Richtlinie, MFA-Zwang je Rolle, Microsoft Entra ID (SSO) | produktiv | [../admin/security/LOGIN-THRESHOLDS.md](../admin/security/LOGIN-THRESHOLDS.md), [../admin/security/SSO-ENTRA.md](../admin/security/SSO-ENTRA.md) |
| Mitgliederbereich | produktiv | [../member/README.md](../member/README.md) |
| Aboverwaltung | produktiv, mit Online-Zahlung (Stripe, Mollie) | [../admin/subscription/](../admin/subscription/README.md), [../admin/subscription/PAYMENTS.md](../admin/subscription/PAYMENTS.md) |
| SEO-Suite, Sitemaps, Weiterleitungen | produktiv | [../admin/seo/](../admin/seo/README.md) |
| Rechtstexte, Cookie-Consent, DSGVO-Anfragen | produktiv | [../admin/legal/](../admin/legal/README.md) |
| Firewall, Anti-Spam, Audit | produktiv | [../admin/security/](../admin/security/README.md) |
| KI-Dienste | produktiv (nur Admin, keine Auto-Veröffentlichung) | [../ai/AI-SERVICES.md](../ai/AI-SERVICES.md) |
| Backups, Updates, Monitoring, Cron | produktiv, mit S3-Offsite-Kopien | [../admin/system-settings/](../admin/system-settings/README.md) |
| Ausgehende Webhooks | produktiv | [../admin/system-settings/WEBHOOKS.md](../admin/system-settings/WEBHOOKS.md) |
| Zentrale CLI (`CMS/cli.php`), Echtzeit-Alarme (`alert.raised`) | produktiv seit 4.3.0 | [CLI.md](CLI.md), [../admin/system-settings/MONITORING.md](../admin/system-settings/MONITORING.md) |
| Community-Modul (Forum, Moderation, Anhänge, Benachrichtigungen) | produktiv; Kernmodul `community`, Schema `v27`, standardmäßig deaktiviert | [../member/COMMUNITY.md](../member/COMMUNITY.md), [../admin/community/README.md](../admin/community/README.md) |
| JSON-API | lesend + Admin-Listen, Session oder optional Bearer-Token (`JWT_SECRET`) | [API-REFERENCE.md](API-REFERENCE.md) |
| Verwaltete API mit Integrationen, Scopes und OpenAPI | seit 4.4.0, ab Werk aus | [../admin/system-settings/API-INTEGRATIONS.md](../admin/system-settings/API-INTEGRATIONS.md) |

### Offene Punkte

| Punkt | Stand | Weiterführend |
|---|---|---|
| Signierte Update-Pakete (OFFEN-27) | Signaturprüfung seit 4.2.9 im Code ([SECURITY.md](SECURITY.md) §8a); noch kein Vertrauensanker hinterlegt, die Pakete sind unsigniert, geprüft wird die SHA-256-Prüfsumme | [SECURITY.md](SECURITY.md) §8a |
| Empfang von E-Rechnungen, Peppol, UBL | nicht enthalten; Ausstellen als ZUGFeRD und XRechnung seit 4.6.0 | [../admin/subscription/E-INVOICES.md](../admin/subscription/E-INVOICES.md) |

Behobene Befunde früherer Prüfungen stehen im [Changelog](../../Changelog.md). Der aktuelle Stand 4.3.7/v29 wird durch diese Statusseite, das Schema und die Tests verifiziert.

### Community 4.2.0 – umgesetzte Architektur

- `CoreModuleService` verwaltet den standardmäßig ausgeschalteten Schalter `community`; `CommunityModule::isEnabled()` legt darüber eine fail-closed-Abfrage. Bei einer nicht lesbaren Modulkonfiguration ist Community aus.
- `CommunityAccess` ist die einzige Entscheidungsstelle für Lesen, Schreiben und Moderation. Es vereinigt Modulstatus, Konto/SSO-Reife, Sperren, sechs globale Capabilities, Forenrechte, Vertrauensstufe, Zustände, Gründe, Rate-Limits und den Filter `cms_community_can`.
- Die Lesecontroller verwenden `ReadScope` zur Request-Lokalisierung wiederholter Foren-/Themen-Lesen; große Listen verwenden `Cursor`/Keyset statt SQL-`OFFSET`.
- Schreibvorgänge laufen über `WriteGate` und `ContentGuard`; `CaptchaGate` nutzt ausschließlich lokale Verfahren (`pow`, `image`, `math`) des Core.
- Öffentliche Adressen (`/forum`, englisch `/en/forum`) liefern Berechtigungsfehler als 404. Interaktionen liegen unter `/forum/api/*`; Dateien liegen privat und werden nur nach erneuter Rechteprüfung ausgeliefert. Öffentliche Themenseiten erhalten JSON-LD.
- `TopicTrashService`/`CommunityContentProvider` verbinden Themen mit dem zentralen Papierkorb. Zähler folgen der einheitlichen Semantik S1 in `CounterBook`.
- `CommunityRetention`, `CommunityPrivacy` und `CommunityLegal` registrieren Aufbewahrung, Export/Löschung (`anonymize` oder `delete`) und den Abschnitt „8a. Forum (Community)“ unabhängig vom aktuellen Modulschalter.

### Grundsatz dieser Dokumentation

Dokumentiert wird, was im ausgelieferten Code nachvollziehbar ist: Pfade, Klassen, Routen, Tabellen und Hooks lassen sich in `CMS/` finden. Wo Code und Doku abweichen, gilt der Code.

### Verwandte Dokumente

[README.md](README.md) · [../README.md](../README.md) · [../../Changelog.md](../../Changelog.md)
