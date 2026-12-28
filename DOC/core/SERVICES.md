# 365CMS Projektdokumentation | Core: Service-Schicht

> **Stand:** 2026-12-27 | **Version:** 4.3.5 | **Schema:** v28 | **Status:** Stable

## English (summary)

Business logic lives in `CMS/core/Services/` (namespace `CMS\Services`). Services are singletons (`Service::getInstance()`); the most important ones are also registered in the DI container under their class name and a short alias (`Bootstrap::initializeCore()`), e.g. `'mail'`, `'seo'`, `'search'`, `'settings'`. Larger domains are split into sub-namespaces: `AI\`, `AdminMenu\`, `Alerts\` (since 4.3.0), `Backup\`, `Content\`, `ContentTypes\`, `Downloads\`, `EditorJs\`, `Exchange\`, `FeatureHooks\`, `Feed\`, `Forms\`, `Incident\`, `Knowledgebase\`, `Landing\`, `Legal\`, `Media\`, `Newsletter\`, `Payments\`, `PluginMigration\`, `Retention\`, `ReusableBlocks\`, `Schema\` (since 4.3.6), `SEO\`, `Search\`, `Security\`, `SiteTable\`, `Timeline\`, `Trash\`, `Webhooks\`. Since 4.0.0 shared extension points serve the core features: `FeatureHooks\Registry`, `BatchJobService` (table `batch_jobs`), `PrivateStorageService` (`CMS_PRIVATE_PATH`), `IntegratedPluginService` with `PluginMigration\PluginMigrator`, `EditorJs\EditorJsBlockRegistry`, retention rules (`DataRetentionService::registerRule()`), notice checks (`AdminNoticeService::registerCheck()`) and the content type provider registry `ContentTypes\ContentTypeRegistry` for trash, export/import and search. Admin modules and themes should call services instead of accessing tables directly.

## Deutsch

### Zugriff

```php
use CMS\Services\MailService;

$mail = MailService::getInstance();                       // direkt
$mail = \CMS\Container::instance()->get('mail');          // über den Container
$mail = \CMS\Container::instance()->get(MailService::class);
```

Container-Aliase: `db`, `logger`, `cache`, `purifier`, `mail`, `settings`, `mail.azure`, `mail.logs`, `mail.queue`, `graph`, `search`, `image`, `feed`, `translation`, `editorjs`, `editorjs.renderer`, `fileupload`, `comments`, `seo`, `member`, `messages`, `users`, `status`, `dashboard`, `landingpage`, `tracking`, `featureusage`, `backup`, `system`, `update`.

### Inhalte & Darstellung

| Service | Aufgabe |
|---|---|
| `EditorJsService` | Editor.js-Assets, Medien-API (`/api/media`), Upload-Token |
| `EditorJsRenderer` | Editor.js-JSON → HTML (Blöcke, Galerien, Tabellen, Embeds) |
| `EditorJs\…` | `ContentNormalizer`, `Sanitizer`, `HtmlSanitizer`, `MediaService`, `UploadService`, `RemoteMediaService`, `ImageLibraryService`, `AssetService`, `RequestGuard`, `EmbedConsent` (Einbettungen als Zwei-Klick-Platzhalter, Freigabeliste, `frame-src`-Hosts) |
| `EditorService` | Auswahl/Integration SunEditor bzw. Editor.js |
| `PurifierService` | HTMLPurifier-Konfiguration für Rich-Text; Profile `default`, `hub`, `table`, `strict`, `minimal` und `community` (`community` seit 4.2.0: Ausgabe des Community-Renderers, Links `nofollow ugc`, Schemata http, https und mailto, keine externen Bilder, nur festgelegte Klassen für Code-Sprachen, Tabellenausrichtung, Aufgaben, Zitate und Spoiler). `strict`, `minimal` und `community` gelten als nutzergenerierte Inhalte (`nofollow ugc`, auch für `//host`) |
| `ContentLocalizationService` | Sprachkontext (`/en/…`), lokalisierte Pfade und Payloads |
| `ContentLanguageCopyService` | DE→EN-Kopie von Inhalten |
| `ContentMediaPlacementService` | Platzierung von Medien in Inhalten |
| `ContentChangesService` | Übersicht *Letzte Änderungen* über Beiträge und Seiten aus Revisionen und Anlage ([CHANGES.md](../admin/pages-posts/CHANGES.md)) |
| `Content\ContentStatus`, `Content\ContentWorkflow` | Statuswerte (`draft`, `pending`, `published`, `private`, `trash`) und Freigabe-Ablauf: `canPublish()` (inkl. „zweite Person“), `resolveSaveStatus()`, Einreichen/Freigeben/Zurückgeben mit Verlauf (`content_workflow_events`) und Benachrichtigung, `pendingItems()`, Vorschau-Links (`content_preview_links`), Rechte-Migration ([REVIEW.md](../admin/pages-posts/REVIEW.md)) |
| `ReusableBlocks\ReusableBlockService` (+ `ReusableBlock`, `ReusableBlockMediaExtractor`) | EditorJS Block Vorlagen: Vorlagen mit Verlauf (20 Fassungen), Nutzungsindex `reusable_block_usage`, Rendern des Blocks „Vorlagen“ (`reusableBlock`) mit Rekursionsschutz, Aktualisieren verknüpfter Inhalte, Suchtext, Umwandeln ([BLOCK-TEMPLATES.md](../admin/pages-posts/BLOCK-TEMPLATES.md)) |
| `Content\ContentExpiryService` | Ablauf- und Prüfdaten: `processExpired()` (stündlich, 100 je Lauf, Entwurf oder nur Markierung), `processDueReviews()` (täglich, einmal je Termin), `markReviewed()` (+ Intervall in Monaten) ([POSTS.md](../admin/pages-posts/POSTS.md#gültigkeit-ablauf-und-wiedervorlage)) |
| `ContentEditPermission` | Element-Rechte für Seiten und Beiträge außerhalb der Editoren (Redaktionskalender, Übersetzungsstatus), gleiche Regeln wie die Editoren |
| `EditorialCalendarService` | Redaktionskalender: Termine von Beiträgen und Seiten, Verschieben, „Geplantes Datum“ (`planned_at`), Dashboard-Widgets *Meine Entwürfe* und *Demnächst geplant* |
| `TranslationStatusService` | Übersetzungsstatus von Beiträgen und Seiten (`missing`, `current`, `outdated`; Tabelle `translation_sync`, [TRANSLATIONS.md](../admin/pages-posts/TRANSLATIONS.md)) |
| `PermalinkService` | Beitrags-URLs aus der Permalink-Struktur (`/blog/%postname%` …) |
| `PageTemplateService` | Seitenvorlagen aus dem Theme-Manifest (`theme.json` → `page_templates`), Prüfung der Zusatzfelder |
| `CommentService` | Kommentare anlegen (pending), moderieren, durch Moderation bearbeiten (`updateByModerator()`), Flood-Limit, Admin-Benachrichtigung |
| `SiteTableService` + `SiteTable\…` | Tabellen und Hub-Sites rendern, Shortcodes, Export (nur öffentlich eingebundene Tabellen, `SiteTableExportGuard`); Zuordnung Domain → Hub-Site als Autoload-Option (`SiteTableRepository`) |
| `LandingPageService` + `Landing\…` | Landingpage-Daten, Plugin-Overrides |
| `ThemeCustomizer` | Theme-Optionen speichern/lesen, CSS generieren, Import/Export |
| `TranslationService` | UI-Übersetzungen (`CMS/lang/*.yaml`, Symfony Translation); geparste Kataloge im CacheManager, neu gelesen bei geänderter Sprachdatei |
| `PdfService` | PDF-Erzeugung mit Dompdf (`CMS/assets/dompdf/`); `acquireRenderSlot()`/`releaseRenderSlot()` begrenzen gleichzeitige Erzeugungen auf `RENDER_SLOTS` (2, Sperrdateien `cache/pdf-render-*.lock`) |
| `FeedService` | öffentlicher RSS-2.0-Feed `/feed` mit Kategorie-, Tag- und Sprachvarianten (`serveRssFeed()`, Einstellungen `feeds.*`, ETag/304, Cache-Invalidierung über `FeatureHooks\FeedHooks`, [FEEDS.md](../admin/system-settings/FEEDS.md)) sowie natives RSS/Atom-Parsing für Plugins/Widgets |

### Suche & SEO

| Service | Aufgabe |
|---|---|
| `SiteSearchService` | Seitensuche `/search`: Vorauswahl per LIKE (seit 4.3.6 für Seiten und Beiträge eingegrenzt über den Suchindex, ohne Index mit Zeitlimit und höchstens zwei gleichzeitigen Tabellendurchläufen; Akzente, Umlaute, ß/ss und ae/oe/ue in beide Richtungen gleichwertig), Prüfung auf sichtbaren Text, Relevanz-/Datumssortierung, Plugin-Treffer (seit 3.4.06) |
| `SearchService` | TNTSearch-Volltextindex für Plugins (`search_register_indices`) |
| `SEOService` + `SEO\…` | Head-Ausgabe (Meta, OG, Twitter, Canonical, Hreflang), Schema.org, Sitemaps, Analytics-Einbindung, Einstellungen, Audit |
| `SeoAnalysisService` | SEO-/Lesbarkeitsanalyse im Editor, Auflösung von Titel-Variablen (`%title%`, `%%sitename%%`, seit 3.4.08) |
| `SeoBrokenLinkService` | stündlicher Broken-Link-Scan |
| `SeoTrendService` | SEO-Kennzahlen-Verlauf |
| `SitemapService` | Sitemap-Erzeugung mit `melbahja/seo`; seit 4.3.6 streamend und mit Teil-Sitemaps zu höchstens 25 000 URLs (`posts-1.xml` …) |
| `IndexingService` | IndexNow, Google-URL-Benachrichtigungen |
| `PostViewCounter` | Aufrufzähler der Beiträge: merkt Aufrufe in `cache/post-views.buffer` vor und schreibt sie höchstens einmal je Minute gesammelt (eine Anweisung je 500 Beiträge, `updated_at` bleibt) |
| `RedirectService` | Weiterleitungen, 404-Protokoll, automatische Slug-Redirects (ohne Schleifen: Rückbenennung schaltet die alte Regel ab, Ketten werden aufgelöst, Formular und CSV-Import lehnen Schleifen ab) |

### Medien

| Service | Aufgabe |
|---|---|
| `Media\MediaUsageIndex` (+ `MediaPathNormalizer`, `MediaReferenceExtractor`, `Media\Usage\*`, `MediaUsageRebuildService`) | Verwendungsnachweis: Tabelle `media_usage`, `reindexContent()`/`removeContent()` über die Inhalts-Hooks, Neuaufbau in Schritten (Auftrag `media_usage`), `usageMap()` im Format von `MediaUsageService::buildUsageMap()` (das nach dem ersten Aufbau delegiert), `unusedMedia()`; Extraktoren für Beiträge, Seiten, Hub-Sites, Downloads, Formulare und Design (Beiträge und Seiten liefern über `MediaReferenceTitles::describeMany()` Titel vieler Inhalte in einer Abfrage), weitere über `cms_register_media_reference_extractors` ([MEDIA.md](../admin/media/MEDIA.md)) |
| `Media\AvifDerivativeService`, `Media\AvifRegenerationService` | AVIF-Fassungen: Probe-Kodierung → Option `media_capabilities`, Erzeugung je Bildgröße nur wenn kleiner als WebP, Pixel-Budget 25 MP, `pictureSources()`/`pictureHtml()` für `<picture>`, Derivate beim Löschen; Auftrag `media_avif` (Schritte à 20) unter *Medien-Werkzeuge*; Hook `cms_media_derivative_created` ([MEDIA-TOOLS.md](../admin/media/MEDIA-TOOLS.md)) |
| `Media\ImageOrientation`, `Media\ImageMetadataStripper` | EXIF-Ausrichtung (alle acht Werte, `exif_read_data`, nur JPEG) vor jedem Neukodieren, Skalieren und vor WebP-, AVIF- und Vorschaubildern; `strip_exif` ohne Neukodierung für erhaltene Originale (JPEG, PNG, WebP: EXIF/GPS, XMP, IPTC, Kommentare und angehängte Daten entfernt, Farbprofil und Ausrichtung bleiben) ([MEDIA.md](../admin/media/MEDIA.md)) |
| `MediaService` (+ `Media\MediaRepository`, `Media\UploadHandler`, `Media\ImageProcessor`) | Dateisystem-Bibliothek, Metadaten, Kategorien/Tags, Upload-Regeln, `.htaccess`-Schutz (seit 4.3.6 nur bei geändertem Inhalt geschrieben). `uploadFileDetailed()` (seit 4.3.6) liefert Ablagepfad samt Datumsordner und Größe nach der Nachbearbeitung, `uploadFile()` weiter nur den Dateinamen; `memberUploadBytes()` zählt `member/user-<id>` und `editorjs/user-<id>` für das Mitgliederkontingent; `repairMisplacedDatedUpload()` und `Media\UploadPathRepairService` reparieren Fehlablagen bis 4.3.5 (`media:repair-paths`). Metadaten-Schreibzugriffe nur über `MediaRepository::updateMeta()` (Dateisperre) bzw. `setFileMeta()`/`mergeFileMeta()` je Datei |
| `MediaUsageService` | Verwendungsnachweis (Beitragsbilder, Inhalte) |
| `MediaDeliveryService` | geschützte Auslieferung `/media-file` |
| `FileUploadService` | allgemeiner Upload-Endpunkt `/api/upload` |
| `ImageService` | GD-Bildbearbeitung (Skalieren, WebP, Thumbnails) |

### Benutzer, Mitglieder, Kommunikation

| Service | Aufgabe |
|---|---|
| `UserService` | Benutzer-CRUD, Sammelaktionen, Rollen, Statistik |
| `VisitorKey` (seit 4.3.6) | Besucherschlüssel statt Sitzungskennung für Statistiktabellen (`page_views`, `core_web_vitals`, `feature_usage`): `forCurrentSession()`, `fromSessionId($id)` liefern `vk1:` + 32 Hex-Zeichen (HMAC-SHA256, Schlüssel aus `AUTH_KEY`/`SECURE_AUTH_KEY`), `isKey($wert)` erkennt schon umgestellte Werte. Dieselbe Sitzung ergibt denselben Schlüssel; die Kennung selbst ist daraus nicht zu gewinnen ([DATABASE-SCHEMA.md](DATABASE-SCHEMA.md#schema-v29-436)) |
| `AccountPrivacyExport` | Schreibt beim Abschließen einer Admin-Auskunft die Kern-Datei mit den Kontodaten (`privacy/account-exports/`, 30 Tage); ohne Konto nur Gast-Kommentare und -Bestellungen. Download nur über geprüften Dateinamen |
| `UserDataEraser` | Räumt beim endgültigen Löschen eines Kontos die Tabellen ohne Fremdschlüssel auf (Sitzungsregister, Passkeys, SSO-Verknüpfungen, Passwort-Verlauf, Abos samt Nutzung, Gruppen, KI-Nutzung, seit 4.3.6 kontobezogene Theme-Anpassungen); seit 4.3.6 auch Passwort-Links und Anmeldeversuche des Kontos (`erase(..., $identifiers)` mit `accountIdentifiers()`: Adresse, Benutzername und die Sperrschlüssel `uid:<id>`, `user:<id>`, `login:<name>`, `regname:<name>`, `regnotice:<adresse>`, lange Kennungen als SHA-256 wie in `Security::normalizeRateLimitIdentifier()`), Kontobezug in Seitenaufrufen, Web-Vitals und Funktionsnutzung (`user_id` NULL) und die Upload-Ordner `uploads/member/user-<id>`/`uploads/editorjs/user-<id>` samt Medienzeilen (`eraseMemberUploads()`; `isRemovedMemberUpload()` für den Platzhalter „Bild entfernt“ im Editor.js-Renderer, nur für Adressen dieser Website ohne `..`, `%` oder Backslash nach dem Dekodieren). Bestellungen, Rechnungen, Protokolle und Inhalte bleiben |
| `PrivacyExportFiles` | Seit 4.3.6. Datenschutz-Exportdateien aller Bereiche (Konto, Rechnungen, Formulare, Newsletter, Community): `deleteForSubject($userId, $email)` löscht beim endgültigen Löschen bzw. Löschantrag (`dsgvo_delete_data`, über `FeatureHooks\PrivacyHooks`) alle Dateien der Person (Abgleich über `subject` der Datei); `pruneCoreExports()` löscht im täglichen Cron Konto- und Rechnungsexporte nach 30 Tagen |
| `WeakEncryptionKeyException` | Seit 4.3.6. Ausnahme von `CryptoService::encrypt()`, wenn kein sicherer Schlüssel konfiguriert ist; die Meldung nennt die Abhilfe (`CMS_ENCRYPTION_KEY` setzen). `MFA_USER_MESSAGE` ist der Hinweis für Mitglieder bei der TOTP-Einrichtung. Gefangen von `SettingsService::set()`, `Webhooks\WebhookService` (Fehlermeldung, kein Empfänger ohne Geheimnis) und der TOTP-Einrichtung (Mitgliederbereich, `/mfa-setup`) |
| `UserDataExporter` | Liefert für die Selbstauskunft (`MemberService::exportUserData()`) und die Admin-Auskunft (`AccountPrivacyExport`) die Kern-Tabellen ohne eigenen Hook: Kommentare, Favoriten, Benachrichtigungen, Nachrichten, Bestellungen, Abos samt Nutzung, Feed-Abos, Gruppen, SSO-Verknüpfungen, Passkeys, Sitzungen und KI-Nutzung. Nur benannte Spalten (keine Sitzungsinhalte, Passkey-Schlüssel oder Anbieter-Kennungen), je Abschnitt höchstens 5 000 Zeilen; Gast-Kommentare und -Bestellungen nur über die bestätigte Adresse |
| `MemberContentService` | Inhalte eines Mitglieds: `getContentStats()`, `getRecentComments()`, `getFavoritePosts()`, `isFavorite()`, `toggleFavorite()`, `removeFavorite()` |
| `MemberService` | Profil, Privatsphäre, Datenexport, Löschantrag, Sicherheitsempfehlungen; Request-Cache für `getUserMeta()` (`flushUserMetaCache()`), `getRecentActivity()`, `getMemberOrders()`, `resolveMessageRecipientId()` (nur Benutzername), `canReceiveMessageFrom()` (private Profile nur nach Kontakt), `setUserMeta()` |
| `MessageService` | Nachrichten zwischen Mitgliedern; legt beim Senden eine Benachrichtigung `message` für den Empfänger an; `getThread()` markiert empfangene Nachrichten als gelesen (`markThreadRead()`), `getThreadPartner()`, `hasPriorContact()` |
| `NotificationService` | In-App-Benachrichtigungen der Mitglieder: `create()`, `markRead()`, `markAllRead()`, `countUnread()`, `getRecent()`; seit 4.2.0 Typen `community.*`, gebündelte Hinweise über `group_key`/`event_count` (`notifyGrouped()` ohne Hook, danach `announceCreated()`), `markGroupRead()`, `countUnreadByType()`; wertet `notification_preferences` aus, Action `cms_member_notification_created` |
| `JwtService` | JWT erzeugen/prüfen für die optionale Bearer-Anmeldung der API (`/api/v1/auth/token`, nur mit `JWT_SECRET`, siehe [API-REFERENCE.md](API-REFERENCE.md)) |
| `EmailVerificationService` | Bestätigung neuer Konten per Link (`/cms-verify-email`, Option `member_email_verification`, Status `unverified`), danach Zuordnung von Gastbestellungen |
| `EmailChangeService` | E-Mail-Änderung mit Bestätigungslink an die neue Adresse (`/cms-confirm-email-change`, 48 h), Hinweis an die alte Adresse, Zuordnung von Gastbestellungen |
| `CmsAuthPageService` | CMS-eigene Login-/Registrierungs-/Passwort-Seiten, Reset-Ablauf, Login-Showcase `getShowcase(string $pageType = 'login'): ?array` (Rohwerte), `renderShowcase()` (bindet `<theme>/auth/showcase.php` oder `views/auth/partials/showcase.php` ein) und Farbimport `getThemeLoginColors()`/`importThemeColors()` aus `theme.json` → `login_page.colors` |

### Mail & Integration

| Service | Aufgabe |
|---|---|
| `MailService` | Versand über `mail()`/SMTP (Symfony Mailer), XOAUTH2 |
| `MailQueueService` | Warteschlange, Retry/Backoff, Cron-Token; `enqueuePlainStrict()` (seit 4.2.0) reicht Datenbankfehler weiter, damit Transaktionen Deadlocks wiederholen; Quelle `community` gilt als Massenversand |
| `MailLogService` | Versandprotokoll |
| `AzureMailTokenProvider` | OAuth2-Token für SMTP mit Microsoft 365 |
| `GraphApiService` | Microsoft-Graph-Token (Client Credentials) |
| `AI\…` | KI-Dienste ([../ai/AI-SERVICES.md](../ai/AI-SERVICES.md)) |

### Sicherheit, Recht, Abos

| Service | Aufgabe |
|---|---|
| `SecurityRuntimeService` | Firewall und Rate-Limit je Request |
| `SecurityAlertService` | Alarm-Scans (Brute Force, Spam, Firewall); seit 4.3.0 meldet der stündliche Scan an den `AlertService` (`security.<art>`, warning) statt selbst zu mailen; Schwellen, Fenster und Einstellungen `security_alert_*` bleiben |
| `AntispamService` | Formular-Spamprüfung |
| `Security\CaptchaService` (+ `Captcha\ProofOfWorkProvider`, `ImageProvider`, `MathProvider`, `CaptchaStore`) | lokale, drittanbieterfreie Captchas für Formulare, Registrierung und Community; `pow` (ALTCHA-Prinzip), `image` (GD/PNG) und immer verfügbare barrierearme Alternative `math`. Aufgaben sind an Sitzung und Kontext gebunden, laufen nach zwei Stunden ab und werden bei jeder Prüfung verbraucht. Nicht bekannte/nicht verfügbare/einwilligungspflichtige Auswahl fällt auf `math`; Theme-Helfer `cms_captcha_field()` und `cms_captcha_asset_tags()`. Filter: `cms_captcha_providers` ([ANTISPAM.md](../admin/security/ANTISPAM.md)) |
| `CookieConsentService` | Consent-Banner, Zustimmungsabfrage |
| `CoreModuleService` | Feature-Module an/aus ([../admin/system-settings/MODULES.md](../admin/system-settings/MODULES.md)). Bekannte Slugs verwenden ihren Standard oder gespeicherten Zustand; unbekannte Slugs bleiben aus Kompatibilitätsgründen aktiv. `community` wird deshalb ausschließlich über `CommunityModule::isEnabled()` abgefragt: der Wrapper prüft den bekannten Slug und liefert bei jeder Ausnahme `false` (fail-closed) |
| `SettingsService` | gruppierte, optional verschlüsselte Einstellungen (Secrets über `CryptoService`) |
| `CryptoService` | authentifizierte Verschlüsselung gespeicherter Geheimnisse (Einstellungen, TOTP, Webhook-Geheimnisse) und Backups; seit 4.3.6 lehnt `encrypt()` bei schwachem Schlüssel (`hasWeakKey()`: kein `CMS_ENCRYPTION_KEY`, `AUTH_KEY`/`SECURE_AUTH_KEY` leer oder Platzhalter) mit `WeakEncryptionKeyException` ab, `SettingsService::set()` meldet dann `false`; `encryptFile()` (Backups) verschlüsselt weiter, Backup-Status und Schlüsselprüfung warnen; seit 4.3.4 `keyIdOf()` (Schlüssel-ID eines Werts) und `previousKeyCount()`; Schlüsselring mit `CMS_ENCRYPTION_KEY`/`CMS_ENCRYPTION_KEYS_PREVIOUS` ([SECURITY.md](SECURITY.md)) |
| `Auth\SSO\EntraSsoService` (+ `EntraIdProvider`, `EntraSettings`, `IdentityLinker`, `OidcFlowState`) | Anmeldung mit Microsoft Entra ID (Namespace `CMS\Auth\SSO`; Details in [CORE-CLASSES.md](CORE-CLASSES.md) und [../admin/security/SSO-ENTRA.md](../admin/security/SSO-ENTRA.md)) |
| `LoginThrottleSettings` | einstellbare Login-Grenzwerte (Gruppe `security`: `max_login_attempts`, `login_timeout`), sonst die Konstanten aus `config/app.php`; genutzt von `Auth::login()` und der Passwort-Zurücksetzung ([LOGIN-THRESHOLDS.md](../admin/security/LOGIN-THRESHOLDS.md)) |
| `TrustedProxyService` | vertrauenswürdige Proxys/CDNs, echte Client-IP (über `Security::getClientIp()`) und Länder-Header |

### Betrieb & Analyse

| Service | Aufgabe |
|---|---|
| `SystemService` | Systeminfo, Tabellenprüfung, Logs, Wartung; `optimizeTables()`/`repairTables()` seit 4.3.4 unter der Sperre `schema` (belegt oder nicht anlegbar → `RuntimeException`; hält der Aufrufer sie schon, kein zweiter Versuch). Seit 4.3.6 nur für Tabellen mit dem eigenen Präfix (`_` im Präfix maskiert, exakte Prüfung) und auch unter MySQL 8 mit den Tabellennamen als Schlüssel; ebenso die Zahl der CMS-Tabellen in `getDatabaseStatus()` |
| `StatusService` | Health-Checks (DB, Dateisystem, PHP, Sicherheit, Performance); `repairDatabase()`/`cleanupOverhead()` seit 4.3.4 unter der Sperre `schema` (belegt → `WP_Error` `lock_active`). Seit 4.3.6 nur für Tabellen mit dem eigenen Präfix (bis 4.3.5 jede Tabelle der Datenbank) und mit gequoteten Bezeichnern; ebenso summiert `checkDatabase()` Overhead und Größe nur über eigene Tabellen, damit die Empfehlung `cleanup_overhead` auf einer gemeinsamen Datenbank nach dem Bereinigen verschwindet; `cleanupOrphans()` zählt die gelöschten Zeilen je Anweisung |
| `DashboardService` | Kennzahlen für das Admin-Dashboard |
| `AnalyticsService`, `TrackingService`, `CoreWebVitalsService` | Seitenaufrufe, Besucher, Web Vitals |
| `FeatureUsageService` | Nutzung von Admin-Funktionen |
| `MonitoringTrendService` | Verläufe für Monitoring |
| `ErrorReportService` | Fehlerberichte |
| `BackupService` | Backups, Restore, Validierung; Ablageort `CMS_BACKUP_PATH` und optionale Verschlüsselung ([../admin/system-settings/BACKUP.md](../admin/system-settings/BACKUP.md)); Hook `cms_backup_created` |
| `Payments\BillingCycle` | Seit 4.3.0: Monats- und Jahresschritte am Monatsletzten (`shift()`, `addMonths()`; 31.01. + 1 Monat = 28./29.02.) für Periodenende, Leistungszeitraum und `next_billing_date` ([PAYMENTS.md](../admin/subscription/PAYMENTS.md#zeitzonen)) |
| `Payments\InvoiceService` | Rechnungen: lückenloser Nummernkreis, Snapshot, PDF im privaten Speicher, Storno, Pflichtangaben § 14 UStG, Sperrvermerk statt Löschung ([INVOICES.md](../admin/subscription/INVOICES.md)) |
| `Payments\PaymentService` | Zahlungen: Stripe/Mollie-Checkout, signierte Webhooks als einzige Quelle, Idempotenz über `payment_events`, Abo-Aktivierung und -Verlängerung; seit 4.3.0 meldet eine Zahlung für eine stornierte Bestellung den Alarm `payment.after_cancel:<bestellung>` (`raiseAfterCancel()`, nach dem Commit) statt sie zu ignorieren, seit 4.3.1 beendet sie dabei ein zugehöriges Anbieter-Abo und eine Verlängerung für ein unbekanntes oder gekündigtes Abo meldet `payment.unexpected_renewal:<abo>` (`raiseUnexpectedRenewal()`); die Erstattung einer früheren Periode beendet das Abo nicht, und Stripe-Ereignisse müssen `livemode` passend zum Modus tragen ([PAYMENTS.md](../admin/subscription/PAYMENTS.md)) |
| `Webhooks\WebhookService` | Ausgehende Webhooks: Empfänger mit verschlüsseltem Geheimnis, Warteschlange `webhook_deliveries`, signierte Zustellung im Cron, Wiederholungen, Deaktivieren bei 410/20 Fehlschlägen; seit 4.3.0 löst `checkTarget($url)` ein neues oder geändertes Ziel beim Speichern auf und lehnt private oder nicht auflösbare Hosts ab; seit 4.3.4 bringt `migrateStoredSecrets()` die Geheimnisse nach einem Schlüsselwechsel auf den aktuellen Schlüssel (Start-Migration) ([WEBHOOKS.md](../admin/system-settings/WEBHOOKS.md)) |
| `Backup\OffsiteBackupService` (+ `S3Client`, `S3Config`, `SigV4Signer`) | Offsite-Kopien auf S3-kompatible Ziele: nur verschlüsselte Backups, Multipart, Status `backup_offsite_uploads`, Nachholen per Cron, Aufbewahrung, Verbindungstest; SigV4 ohne SDK |
| `UpdateService` | Update-Prüfung und -Installation, Systemvoraussetzungen; Core-Pakete seit 4.2.9 mit Signaturprüfung vor dem Entpacken, sobald ein Vertrauensanker hinterlegt ist (bisher keiner, es gilt die SHA-256-Prüfung) |
| `Security\UpdateSignatureVerifier`, `Security\UpdateTrustAnchors` | seit 4.2.9: Ed25519-Signaturen der Core-Update-Pakete (kanonische Nachricht aus Paket, Typ, Version, SHA-256), Vertrauensanker im Code plus `CMS_UPDATE_TRUST_ANCHORS`, Modus `CMS_UPDATE_SIGNATURE_MODE` ([SECURITY.md](SECURITY.md) §8a) |
| `Security\StoredSecretKeyReport` | seit 4.3.4: zählt die verschlüsselten Werte (Einstellungen, TOTP-Secrets, Webhook-Geheimnisse) je Schlüssel-ID (`collect()`, nur lesend) und bewertet sie für das Sicherheits-Audit (`summarize()`: früherer Schlüssel noch nötig, Schlüssel fehlt, alles aktuell); siehe [SECURITY.md](SECURITY.md) |
| `CronRunnerService`, `CronExpressionAdapter` | Cron-Tasks und -Ausdrücke; seit 4.3.0 unter den Sperren `cron` und `mail-queue` aus `Ops\JobLock`, gemeinsam mit dem Admin-Knopf und `cli.php cron:run` |
| Betriebsbausteine (seit 4.3.0, `CMS\Ops`, kein Service) | `JobLock` (Sperren für Cron, Mail-Warteschlange, Sicherung, Datenbank-Update, Aufbewahrung), `Preflight` (Vorprüfung mit den Profilen `status`, `general`, `update`, `schema`, `backup`), `RunResult` (Ergebnis mit Status und Exitcode), `OpsContext` (Quelle eines Laufs: Admin, Konsole, Cron), `Redactor` (Geheimnisse aus Texten und Kontext entfernen; seit 4.3.4 `foreignText()` als gemeinsame Maske für gespeicherte Fehlertexte von Gegenstellen). Beschreibung in [CORE-CLASSES.md](CORE-CLASSES.md#betrieb-seit-430); die Konsole `CMS\Cli\…` nutzt sie für jeden Befehl ([CLI.md](CLI.md)) |
| `OpcacheWarmupService` | OPcache-Vorwärmen |
| `AssetOptimizerService` | Asset-Versionierung/Minifizierung |
| `PerformanceSafetyNetService` | Snapshots/Rollback für Wartungsaktionen |
| `DataRetentionService` | tägliches Löschen alter Telemetrie- und Protokolldaten (Filter `cms_data_retention_days`); weitere Regeln über `registerRule()` (siehe unten) |
| `EnvironmentInfoService` | Umgebungsinfo für *System › Info*: PHP-Erweiterungen mit der Funktion, die sie brauchen, OPcache und Datenbank |
| `OptionStore` | Request-Cache für die Tabelle `settings` (Autoload-Werte in einer Abfrage) |
| `CsvExchange` | CSV-Export/-Import im Admin (BOM, Trennzeichen-Erkennung inkl. Excel-Zeile `sep=`, Zeichensatz über `toUtf8()`: UTF-8, UTF-16 mit BOM, Windows-1252; Schutz vor Formel-Injection) |
| `MarketplaceEndpoints` | zentrale Marketplace- und Core-Update-URLs mit Fallback auf die offiziellen Werte |

### Admin-Oberfläche

| Service | Aufgabe |
|---|---|
| `AdminMenu\AdminMenuService` | Einstieg für den Menübaum der Seitenleiste ([ADMIN-MENU.md](../admin/ADMIN-MENU.md)): wählt Profil bzw. eigenes Layout (je Site oder global), liest Katalog und registrierte Plugin-Menüs ein (nur lesend) und cacht den Baum. Der Cache-Schlüssel enthält Rechte, Site, Profil, Layout-Version, Core-Module, vorhandene Seitendateien, Marketplace-Einstellung, Sprache und Plugin-Fingerprint |
| `AdminMenu\CoreCatalog`, `AdminMenu\ProfileLayouts` | Katalog aller Core-Seiten (Route, Capabilities, Seitendatei, Kachelkategorie, Badge) und die Bäume der Profile *Klassisch* und *Strukturiert* |
| `AdminMenu\MenuRegistry`, `AdminMenu\MenuBuilder` | Registry aus Katalog und Plugin-Menüs (Standard-Icon `puzzle`); der Builder setzt Layout, Rechte, Module und Plugin-Einträge zum Baum zusammen und sammelt nicht platzierte Plugin-Seiten im Abschnitt „Aktive Plugins“ |
| `AdminMenu\LayoutValidator`, `AdminMenu\LayoutRepository` | prüft eigene Layouts (Editor, Import) bzw. speichert sie in der Tabelle `admin_menu_layouts` (global oder je Site, mit Version) |
| `AdminMenu\BadgeProvider` | Badge-Zähler (Updates, Kommentare, Protokolle, DSGVO-Anfragen); nie gecacht, weitere Quellen über `register()` |
| `AdminNavigationService` | bereitet den Baum für die Ausgabe auf (`build()`): aktiver Eintrag, Badges, Brotkrumen, Aufklappzustand (Abschnitte offen, Gruppen zu, aktive Gruppe offen), Kachelseiten und Plugin-Hinweis |
| `AdminListIcons` | seit 4.3.6: SVG-Sprite der Zeilensymbole in Admin-Listen (`sprite($namen)` einmal je Seite, `icon($name)` als `<use href="#cms-li-…">`); ersetzt je Zeile und Aktion wiederholte Inline-SVGs (Kommentare, Beiträge, Seiten). Seitenzahl und Seitengröße der Listen liefert `CMS\Http\ListPagination` (`page()`, `perPage()`, `resolve()`, `window()`), die Seitenleiste `admin/views/partials/list-pagination.php` |
| `AdminUiPreferenceService` | Admin-Oberflächen-Präferenzen je Benutzer in `user_meta` (`admin_ui_prefs`): eingeklappte Seitenleiste, Gruppenzustände, gewählte Site |
| `AdminSiteContextService` | Site-Kontext der Administration (Sites aus Option `admin_sites`, gepflegt unter *Einstellungen › MultiSites*; ohne Einträge nur die Haupt-Site aus `SITE_URL`): Akzentfarben, `<html data-site>`, Site-Wechsel. Auflösung: Benutzer-Präferenz > Request-Host > erste Site |
| `PluginSiteAssignmentService` | Plugin-Zuweisung je Site (Option `admin_plugin_site_assignments`, ohne Eintrag = alle Sites), Zuordnung Menü → Plugin; Grundlage für den Hinweis-Banner (`partials/sidebar.php`), wenn eine Plugin-Seite in einer nicht zugewiesenen Site aufgerufen wird |
| `AdminNoticeService` | Systemhinweise für den Sidebar-Footer: letzter Cron-Lauf fehlgeschlagen, letztes Backup älter als 24 h oder keines vorhanden, Core-/Plugin-Updates; Cache 5 Minuten (Plugin-Update-Abfrage zusätzlich 1 Stunde). Weitere Prüfungen über `registerCheck($name, $prüfung, $capability = '')`, Einträge über `makeNotice(..., $capability = '')`. Der Cache gilt für alle Konten; seit 4.3.5 trägt ein Hinweis mit Berechtigung diese im Cache, und `getNotices()` zeigt ihn nur Konten mit dieser Berechtigung (`forViewer()`). Prüfungen fragen deshalb keine Berechtigungen des angemeldeten Kontos ab |
| `AdminToolbarService` | Aktionen der Admin-Toolbar: Cache leeren (alles, Seiten, Assets, OPcache) und Wartungsmodus schalten, mit Audit-Log ([TOOLBAR.md](../admin/system-settings/TOOLBAR.md)) |
| `PostPublishChecklistService` | Veröffentlichungs-Checkliste (Beitragsbild, Meta-Beschreibung 120–160 Zeichen, Kategorie), serverseitige Prüfung beim Veröffentlichen/Planen |
| `PostRevisionService` | Beitragsrevisionen (Tabelle `post_revisions`, max. 30 je Beitrag, Autosave-Revision höchstens alle 10 Minuten), Vergleich blockweise, Wiederherstellen als neue Revision |

### Erweiterungspunkte der Core-Funktionen

| Service | Aufgabe |
|---|---|
| `FeatureHooks\Registry` | registriert am Ende von `Bootstrap::initializeCore()` die Core-Funktionsbereiche: je Bereich eine Klasse `FeatureHooks\<Bereich>Hooks` mit `register()` (Routen, Cron, Inhalts-Hooks, Aufbewahrungsregeln, Systemhinweise). Noch nicht vorhandene Klassen werden übersprungen; wirft ein Bereich, bleiben die übrigen aktiv (Kanal `core.features`) |
| `BatchJobService` | lange Admin-Aufgaben in Schritten (Tabelle `batch_jobs`, [DATABASE-SCHEMA.md](DATABASE-SCHEMA.md)): `start()`, `step()` mit Worker-Callback, `cancel()`, `findActive()`. Je Typ und Scope höchstens ein aktiver Auftrag; jeder Schritt läuft unter einer Sperre mit Ablaufzeit. Browser-Gegenstück: `assets/js/admin-batch-runner.js` |
| `PrivateStorageService` | privater Dateispeicher für geschützte Downloads, Formular-Uploads und Import-/Exportdateien: `CMS_PRIVATE_PATH` (absolut, empfohlen außerhalb des Webroots), sonst `CMS/private/`. `path('<bereich>')` legt Bereiche an, `resolve()` prüft Pfade per `realpath` gegen Traversal, `randomFilename()` vergibt nicht erratbare Namen. Jeder Ordner erhält `.htaccess` und `index.html`; Nginx siehe [../INSTALLATION.md](../INSTALLATION.md) |
| `IntegratedPluginService`, `PluginMigration\PluginMigrator` | in den Core übernommene Plugins (`cms-feed`, `cms-downloads`, `cms-newsletter`, `cms-knowledgebase`, `cms-contact`): aktive Exemplare werden deaktiviert (nicht gelöscht) und nicht mehr geladen. Ihre Daten übernimmt je Plugin ein idempotenter Migrator in Blöcken (bei Admin-Aufrufen mit 5 s Zeitbudget und im täglichen Cron mit 60 s). Alte Plugin-Adminseiten leiten per 301 auf die Core-Seiten um; der Sidebar-Footer zeigt 30 Tage lang den Hinweis „jetzt Teil des Cores“. `isIntegrated()` prüft dafür je Plugin, ob die Migrator-Klasse vorhanden ist; seit 4.0.0 liegen alle fünf Migratoren unter `PluginMigration\` |
| `EditorJs\EditorJsBlockRegistry` | zusätzliche Editor.js-Blöcke aus Core-Funktionen (z. B. Download, Formular): ein Eintrag registriert das Tool-Skript (vor `editor-init.js`, Anmeldung über `window.CMS_EDITORJS_BLOCKS`), den Sanitizer beim Speichern und den Renderer. `render($type, $data, $tunes, $context)` übergibt den Kontext `['mode' => 'frontend']` bzw. `['mode' => 'preview']`; die Server-Vorschau im Editor läuft über `window.CMSBlockPreview` und `POST /admin/post-editor-api action=block_preview` ([../admin/ADMIN-API-AJAX.md](../admin/ADMIN-API-AJAX.md)) |
| `ContentTypes\ContentTypeRegistry` | Inhaltstyp-Provider für Papierkorb (`TrashProvider`), Export/Import (`ExchangeProvider`) und Suchindex (`SearchDocumentProvider`); Anmeldung über die Action `cms_register_content_type_providers`. Diese Funktionen enthalten keine Sonderfälle je Typ ([CONTENT-TYPE-PROVIDERS.md](CONTENT-TYPE-PROVIDERS.md)) |
| `Retention\RetentionRule` | Aufbewahrungsregel eines Funktionsbereichs (Frist, Trockenlauf-Zählung, Löschen oder Anonymisieren), registriert über `DataRetentionService::registerRule()` (seit 4.3.4 am besten an der Action `cms_retention_register_rules` = `DataRetentionService::REGISTER_ACTION`, die einmal je Prozess vor dem ersten Lesen der Regeln läuft; so sehen Admin-Seite, Cron und `retention:run` dieselben Regeln). Der tägliche Cron ruft `prune()` auf; die Seite *Löschfristen* (`/admin/data-retention`) zeigt Frist, Trockenlauf und letzten Lauf |
| `Security\PasswordPolicyService` | Konfigurierbare Passwort-Richtlinie: Mindestlänge, Unicode-Zeichenklassen, Passwort-Historie (`password_history`), optionales Höchstalter (`users.password_changed_at`). `Auth::evaluatePasswordPolicy()`/`validatePasswordPolicy()` delegieren hierher; nach jedem gespeicherten Passwort `recordChange()` (Hook `cms_password_changed`); Filter `cms_password_policy` darf nur verschärfen. Einstellungen unter *Einstellungen → Login & Sperren* (Gruppe `password_policy`) |
| `Security\MfaEnforcementService` | Rollenbasierter MFA-Zwang: Rollen aus Gruppe `mfa_policy`, anerkannte Faktoren (TOTP, Passkey mit `user_verified = 1`, SSO-MFA der Sitzung), `decide()` für die Konto-Weiche in `Router::dispatch()` (Passwort-Ablauf vor MFA), `canRemoveFactor()` gegen das Entfernen des letzten Faktors, `wouldLockOut()` beim Speichern; Filter `cms_mfa_enforcement_required` |

### Funktionsbereiche

| Namespace | Aufgabe |
|---|---|
| `Alerts\…` (seit 4.3.0) | Alarme. `AlertService::instance()`: `raise(Alert)` → `AlertOutcome` (`Delivered`, `Suppressed`, `Rejected`; wirft nie), `resolve($key, $message)` (seit 4.3.3 `bool`: true, wenn dieser Aufruf entwarnt hat), `acknowledge($key, $userId)`, `resolveManually($key, $userId, 'admin'|'cli')` (seit 4.3.3: von Hand entwarnen und zugleich bestätigen, Audit `alerts.resolved_manually`; `resolveSourceManually($source, $userId, $origin)` für alle offenen Alarme einer Plugin-Quelle, Rückgabe der entwarnten Schlüssel), `flushSuppressed()` (stündlich im Cron), `openAlerts($limit)`. Zustand je Schlüssel in `alert_state` (UTC), Entprellung über Cooldowns je Schwere, Mail-Budget je Stunde (seit 4.3.2 mit Reserve für `critical`, `AlertSettings::criticalMailReserve()`), Redaktion und danach Kürzung (150/2 000 Zeichen) von Titel, Text und Kontext, Rekursionsschutz für Hooks und Kanäle (die sofortige Webhook-Zustellung eines `critical`-Alarms läuft seit 4.3.2 erst nach dem geschützten Abschnitt). Ab `AlertService::MAX_STATE_ROWS` (1 000) Zeilen nimmt `raise()` keine neuen `plugin:*`-Schlüssel an (seit 4.3.2). Kanäle implementieren `AlertChannel` (`Channels\AdminNoticeChannel`, `Channels\WebhookChannel` mit Ereignis `alert.raised`, `Channels\MailChannel`), registriert über `FeatureHooks\AlertHooks`; Einstellungen liest `AlertSettings`. `Sources\EventSources` verbindet die Betriebs-Hooks (Cron, Sicherung, Offsite, Update, Schema, Webhooks) mit `raise()`/`resolve()`; `available()` meldet, ob `alert_state` schon existiert. Prüfer (`Sources\AlertCheck`: `cron.stale`, `backup.stale`, `mail.queue_stale`, `mail.queue_poisoned`, `disk.low`, `schema.pending`, seit 4.3.3 `Sources\LockOverdueCheck` für `ops.lock_overdue:<name>` über `JobLock::heldLocks()`, Grenze `AlertSettings::lockOverduePercent()`) prüfen Zustände; `AlertService::openKeys($präfix)` (seit 4.3.3) liefert die offenen Schlüssel einer Familie wie `ops.lock_overdue:`; `Sources\AlertChecks::create()->run()` führt sie stündlich und für `alerts:check` aus, jeder Prüfer in eigenem `try`/`catch`. In den ersten 24 h nach Schema v28 gehen die Schlüssel aus `AlertService::QUIET_KEYS` nur an den Admin-Hinweis. `pendingAlerts()` liefert offene und unbestätigte entwarnte `error`/`critical`, `state($key)` den Zustand eines Schlüssels, `sendTest($severity, 'admin'|'cli')` den Testalarm `system.test` (neue Phase, sofort entwarnt), `onlyChannels($names)` eine Kopie mit weniger Kanälen (für `alerts:test --channel=`). `AlertAdmin` trägt die Logik der Seite *Monitoring → Alarme* (Übersicht, Einstellungen über `AlertSettings::sanitize()`/`save()`, Bestätigen, seit 4.3.3 Entwarnen mit `resolve($post)`, Testalarm; Recht `manage_alerts`). `AlertTypes` liest die Plugin-Alarmtypen aus dem Filter `cms_alert_types`; `raise()` nimmt unter `plugin:<slug>` nur angemeldete, eingeschaltete Typen an, `threshold($key, $name)` liefert deren eingestellte Schwelle, `resolveSource('plugin:<slug>')` entwarnt beim Deaktivieren oder Löschen des Plugins, seit 4.3.2 auch bei der automatischen Deaktivierung in `PluginManager::loadPlugins()`; seit 4.3.3 zählt es nur Alarme, die der Aufruf wirklich entwarnt hat. `AlertSchema`: einmaliger Schritt `capabilities_v28` von Schema v28 (Recht `manage_alerts`, Übernahme von `security_alerts.last_sent`; [DATABASE-SCHEMA.md](DATABASE-SCHEMA.md#schema-v28-430)). Ablauf und Einstellungen: [MONITORING.md](../admin/system-settings/MONITORING.md#alarmierung-seit-430) |
| `Schema\…` (seit 4.3.6) | `SchemaV29`: Indizes und einmalige Datenübernahmen von Schema v29 (`published_at`, Legacy-Schlagwörter aus `posts.tags`, `post_tag_rel.sort_at`, Besucherschlüssel). `migrate($db, $explicit)` und `ensureIndexes($db, $explicit)` (auch die Indizes je Sprache `LOCALE_INDEXES`, sobald die Spalten `has_locale_*` existieren) arbeiten im Web-Request nur auf Tabellen bis `REQUEST_ROW_LIMIT` (5 000) Zeilen, sonst im Datenbank-Update; `isDone($db, $marke)`, `pendingMarkers($db)`, `fitsInRequest($db, $tabelle)` und `refreshTagSortAt($db, $postId)` (nach Änderung von Schlagwörtern oder Datum eines Beitrags) für andere Dienste ([DATABASE-SCHEMA.md](DATABASE-SCHEMA.md#schema-v29-436)) |
| `Community\…` (Ordner `Community\`) | Implementiertes Kernmodul 4.2.0, standardmäßig aus; `FeatureHooks\CommunityHooks` registriert Controller, Suche, Cron, Papierkorb, Datenschutz, Rechtstext und Medienreferenzen. `Support\ReadScope` memoisiert wiederholte Leseobjekte pro Anfrage und wird von den Lesecaches invalidiert; `Cursor` paginiert Foren-/Themenlisten als Keyset ohne SQL-`OFFSET`; alle Community-Zeiten sind UTC. `CommunityAccess` ist die einzige fail-closed Entscheidungsstelle für Modul, Konto/E-Mail, Sperren, sechs globale Capabilities, Forenmatrix, Vertrauensstufe, Zustand und Moderationsbereich; der Filter `cms_community_can` darf nur ablehnen/verschärfen. `WriteGate` untersucht Markdown einmal, reicht Kontext an `CommunityAccess` und delegiert Wortfilter, Spam, Limits und `ip_hash` an `ContentGuard`; `CaptchaGate` schützt neues Thema/Antwort mit lokalen Verfahren `pow`, `image` oder `math` und verlangt bei Profilfehlern ein Captcha. `DraftService` liefert Server-Entwürfe für `forum`/`topic`; der Browser-SunEditor arbeitet über `assets/js/community/md-bridge.js` gegen dieselbe Markdown-Quelle. `AttachmentService` prüft Datei und Inhalt, speichert im privaten Bereich `community` und prüft jede Auslieferung neu. `CounterBook` setzt die S1-Zählregel für Themen und Autoren ein, seit 4.3.0 auch beim Löschen eines Beitrags; `CounterRecount` (4.3.0, `community:recount`) berechnet die Zähler mit `Repository\RecountRepository` aus den Daten neu, je Thema, Forum und 100 Mitglieder in einer Transaktion unter Sperren, mit Trockenlauf und Sperre `community-recount`; `Support\RecountHint` (4.3.3) zeigt nach einem Update von einer Version vor 4.3.0 einmalig den Hinweis „Community-Zähler neu berechnen“ (Marker `capabilities_v28` gegen das Alter der Beiträge; Ende nach vollständigem Lauf, Ausblenden oder `CMS_COMMUNITY_RECOUNT_HINT = false`); `TopicTrashService` und `CommunityContentProvider` integrieren Themen (`status=deleted`) in den zentralen Papierkorb. `PublicController`/`ComposeController`/`ApiController`/`AttachmentController` bedienen `/forum`, Schreibformulare, nur-POST-Aktionen `/forum/api/*` und private Anhänge; öffentliche erste Themenseiten erhalten `QAPage`/`Question` oder `DiscussionForumPosting` als JSON-LD. Moderation, Benachrichtigungen, Suche, Reaktionen, Abos, Ränge, Profile, Berichte und Sperren sind als Dienste/Repositories getrennt. `CommunityPrivacy`/`CommunityRetention`/`CommunityLegal` implementieren Export, Löschmodi `anonymize`/`delete`, Community-Fristen und Abschnitt 8a; Hooks laufen auch bei deaktiviertem Modul. Details: [../member/COMMUNITY.md](../member/COMMUNITY.md), [../admin/community/README.md](../admin/community/README.md) |
| `Forms\…` | Formulare, Eingänge, Uploads, Spamprüfung, Versand ([FORMS.md](../admin/pages-posts/FORMS.md)) |
| `Incident\…` | Editor.js-Block „Vorfallsanzeige“ (`IncidentBlock`: Bereinigung, Renderer, bis 50 Vorfälle mit Zeitraum, Art, Schweregrad, Status, Betrieb, Diensten, Ursachen, CVE/CVSS, Links und Verlauf; Registrierung über `FeatureHooks\IncidentHooks`) ([INCIDENTS.md](../admin/pages-posts/INCIDENTS.md)) |
| `Timeline\…` | Editor.js-Block „Zeitleiste“ (`TimelineBlock`: Bereinigung, Renderer, bis 25 Einträge; Registrierung über `FeatureHooks\TimelineHooks`) ([TIMELINE.md](../admin/pages-posts/TIMELINE.md)) |
| `Downloads\…` | Downloads mit Versionen, Zugriffsschutz, Statistik und Editor-Block ([DOWNLOADS.md](../admin/media/DOWNLOADS.md)) |
| `Feed\…` | Feed-Aggregator: Quellen, Abruf-Warteschlange, OPML, Digest-Versand ([FEEDS.md](../admin/system-settings/FEEDS.md)) |
| `Knowledgebase\…` | Knowledgebase-Einträge, automatische Verlinkung, CSV-Pakete ([KNOWLEDGEBASE.md](../admin/pages-posts/KNOWLEDGEBASE.md)) |
| `Newsletter\…` | Abonnenten, Kampagnen, Versand, Frontend-Seiten ([NEWSLETTER.md](../admin/pages-posts/NEWSLETTER.md)), `NewsletterMemberService` (Status, An-/Abmeldung, Einstellungen, erneutes Senden im Mitgliederbereich, Rate-Limit 10/h je Konto) und `NewsletterConsentLog` (Einwilligungsverlauf im Audit-Log, Kategorie `newsletter`) |
| `Trash\…` | Papierkorb (`TrashService`) mit Providern für Beiträge, Seiten, Hub-Sites und Medien ([TRASH.md](../admin/pages-posts/TRASH.md)) |
| `Exchange\…` | Export/Import von Inhalten (`ContentExchangeService` und Provider, [CONTENT-EXCHANGE.md](../admin/system-settings/CONTENT-EXCHANGE.md)) |
| `Search\…` | Suchindex (`SearchIndexService`), Suchbegriff-Statistik (`SearchTermStatsService`) und Suchprovider ([SEARCH-INDEX.md](../admin/system-settings/SEARCH-INDEX.md)) |
| `Legal\…` | `AccessibilityStatementService`: Erklärung zur Barrierefreiheit ([ACCESSIBILITY.md](../admin/legal/ACCESSIBILITY.md)) |

### Konventionen für eigene Services (Plugins)

- Singleton mit `getInstance()`, keine globalen Variablen.
- Datenbank nur über `CMS\Database` mit Platzhaltern.
- Fehler per `Logger::instance()->withChannel('plugin.<slug>')` protokollieren, Ergebnis-Arrays `['success' => bool, 'error' => '…']` zurückgeben.
- Ausgehende HTTP-Aufrufe über `CMS\Http\Client`. Adressen mit Umlauten oder internationaler Domain vorher mit `Client::asciiUrl()` umwandeln (IDN-Host in Punycode, übrige Nicht-ASCII-Bytes prozentkodiert, seit 4.3.4); geprüft wird die URL dadurch nicht.

### Verwandte Dokumente

[CORE-CLASSES.md](CORE-CLASSES.md) · [ARCHITECTURE.md](ARCHITECTURE.md) · [HOOKS-REFERENCE.md](HOOKS-REFERENCE.md) · [CONTENT-TYPE-PROVIDERS.md](CONTENT-TYPE-PROVIDERS.md)
