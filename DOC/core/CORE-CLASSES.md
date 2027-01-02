# 365CMS Projektdokumentation | Core: Klassenübersicht

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Schema:** v38 | **Status:** Stable

## English (summary)

Inventory of the classes directly under `CMS/core/` and the implemented Community runtime (`CMS\Services\Community`). Domain services are listed in [SERVICES.md](SERVICES.md). The Community routes use `PublicController`, `ComposeController`, `ApiController`, and `AttachmentController`; access and write decisions are centralized in `CommunityAccess` and `WriteGate`.

## Deutsch

### Laufzeit & Infrastruktur

| Klasse | Datei | Aufgabe | Wichtige Methoden |
|---|---|---|---|
| `Bootstrap` | `core/Bootstrap.php` | Start, Modus, Plattformprüfung, Initialisierung, Run | `instance()`, `run()`, `db()`, `auth()`, `security()`, `container()` |
| `Container` | `core/Container.php` | kleiner DI-Container | `bind()`, `singleton()`, `bindInstance()`, `make()`, `get()`, `has()`, `registered()`, `forget()`, `flush()` |
| `Router` | `core/Router.php` | URI-Auflösung, Routenregister, Dispatch, Redirect, 404, Inhaltsaufbereitung | `addRoute()`, `dispatch()`, `redirect()`, `render404()`, `renderError()`, `getRequestLocale()`, `prepareRenderableContent()`, `streamContentAsPdf()`, statisch `maintenanceResponseFor($pfad)` (seit 4.3.6: Wartungsweiche für direkt ausgelieferte Einstiegsdateien wie `orders.php`, gleiche Regel und Ausnahmen wie `dispatch()`, `true` = Wartungsseite mit 503 ausgegeben), ruft `dispatch()` die private Konto-Weiche `enforceAccountGates()` (abgelaufenes Passwort, MFA-Zwang) vor dem CSRF-Block auf und nimmt `/payments/webhook/` vom CSRF-Schutz aus; seit 4.3.6 zusätzlich `sendConditionalPublicPageHeaders()`/`sendConditionalListingHeaders()` (ETag, 304), `isDatabaseFailure()` (Datenbankfehler → 503 statt 404), Filter `cms_csrf_exempt_public_routes` und die 301-Weiterleitung von Login, Admin und Mitgliederbereich unter Hub-Domains |
| `Hooks` | `core/Hooks.php` | Actions/Filter | siehe [HOOKS-REFERENCE.md](HOOKS-REFERENCE.md) |
| `Database` | `core/Database.php` | PDO-Wrapper; `isWriteStatement()` erkennt schreibende Anweisungen, im Zweifel ja (4.5.0) | siehe [DATABASE-SCHEMA.md](DATABASE-SCHEMA.md) |
| `SchemaManager` | `core/SchemaManager.php` | Basisschema `v29` (121 Tabellendefinitionen; 28 Community-Tabellen mit 284 Spalten und 65 Nicht-Primär-Indizes seit `v27`, `alert_state` seit `v28`, `spam_blacklist` und `monitoring_trends` seit `v29`), `FEATURE_TABLES_V26`, `FEATURE_TABLES_V27`, `FEATURE_TABLES_V28`, `FEATURE_TABLES_V29`, Integritätskonstanten und `ensureFeatureSchema()` | `getSchemaQueries()`, `createTables()`, `getFlagFile()`, `clearFlag()` |
| `MigrationManager` | `core/MigrationManager.php` | Migrationen je Schemaversion; seit 4.3.3 nur unter der Sperre `schema` (belegt: Start-Migration überspringt, Reparatur meldet „läuft bereits“; `CMS_SCHEMA_BOOTSTRAP_LOCK` = false schaltet die Sperre für die Start-Migration ab) | `run()`, `repairTables()`, `runUnderSchemaLock()`, seit 4.3.4 `acquireSchemaLockForAction()` (Sperre für Admin-Aktionen und Dienste: `JobLock` oder Fehler-Array `lock_active`/`lock_unavailable`) |
| `DatabaseUpdateRunner` | `core/DatabaseUpdateRunner.php` | manuelles DB-Update | `getStatus()`, `run()` |
| `CacheManager` | `core/CacheManager.php` | Datei-/APCu-Cache (PSR-16-ähnlich, beide Ebenen liefern die JSON-Form: Objekte als Arrays; TTL ≤ 0 löscht), HTTP-Cache-Header | `get()`, `set()`, `delete()`, `clear()`, `clearAll()`, `getStatus()`, `sendResponseHeaders()`, `sendConditionalHeaders()` |
| `Logger` | `core/Logger.php` | PSR-3-ähnliches Logging in Kanal-Dateien | `withChannel()`, `debug()` … `emergency()`, `log()` |
| `AuditLogger` | `core/AuditLogger.php` | Audit-Log in `cms_audit_log` | `log()`, `loginSuccess()`, `loginFailed()`, `pluginAction()`, `themeSwitch()`, `userRoleChange()`, `backupAction()`, `getRecent()` |
| `Debug` | `core/Debug.php` | Checkpoints und Query-Telemetrie bei `CMS_DEBUG` | `checkpoint()`, `query()` |
| `Json` | `core/Json.php` | sichere JSON-Hilfen | `decodeArray()` u. a. |
| `Slug` | `core/Slug.php` | gemeinsame URL-Slug-Erzeugung für Beiträge, Kategorien, Tags, Seiten und Community: `ä/ö/ü/ß` → `ae/oe/ue/ss`; `ł, ø, æ, œ, þ, đ, ð, ı` werden explizit transliteriert; zusammengesetzte oder zerlegte Akzente werden normalisiert bzw. über die lokale Akzenttabelle entfernt. Anschließend bleiben nur `[a-z0-9-]`, Bindestriche werden zusammengefasst/getrimmt und optional auf eine ASCII-Länge gekürzt. Nicht transliterierbare Schriften können einen leeren Slug ergeben. | `fromText()`, `transliterate()` |
| `PlainText` | `core/PlainText.php` | `stripTags()` entfernt HTML-Tags aus Klartextfeldern, ohne Text nach einem „<“ zu verlieren (`TLS <1.2`, `<3`); ersetzt dort `strip_tags()`. Die Ausgabe escapt weiterhin. |
| `Version` | `core/Version.php` | `CURRENT = '4.6.1'`, `RELEASE_DATE = '2027-01-02'`, `STATUS = 'stable'` | `current()`, `releaseDate()` |
| `VendorRegistry` | `core/VendorRegistry.php` | Inventar und Laden gebündelter Bibliotheken | `loadAssetsAutoloader()`, `loadPackage()`, `getDiagnostics()` |
| `WP_Error` | `core/WP_Error.php` | WordPress-kompatibles Fehlerobjekt | `get_error_code()`, `get_error_message()`, `get_error_data()`, `add()` |
| `Api` | `core/Api.php` | generische JSON-API (Rate-Limit, `pages`, `users`) | `handleRequest()` |

### Sicherheit & Authentifizierung

| Klasse | Datei | Aufgabe |
|---|---|---|
| `Security` | `core/Security.php` | Header, CSP-Nonce, Session-Start, CSRF-Tokens, Rate-Limits, Passwort-Hash, Client-IP (`getClientIp()`), Sanitizing |
| `Auth` | `core/Auth.php` | Login (inkl. Verzögerung je Konto), Registrierung, Session-Benutzer, Rollen/Capabilities, Passwortrichtlinie, MFA (TOTP über `TotpAdapter`, Passkey mit User Verification als zweiter Schritt, `requiresSecondFactor()`), Geräte-Cookie, Logout, „Überall abmelden“ (`revokeAllSessions()`) |
| `Auth\AuthManager` | `core/Auth/AuthManager.php` | Fassade für Passwort-, Passkey-, LDAP-, MFA-Anmeldung; `getAvailableProviders()` |
| `Auth\Passkey\WebAuthnAdapter` | `core/Auth/Passkey/` | WebAuthn-Registrierung und -Anmeldung |
| `Auth\LDAP\LdapAuthProvider` | `core/Auth/LDAP/` | LDAP/AD-Anmeldung, Verzeichnis-Sync; seit 4.3.3 Zuordnung über die Verzeichniskennung (`directoryId()`, `uidAttributes()`, `user_meta` `ldap_guid`) und `findDn()` für `user:unlock --ldap` |
| `Auth\MFA\TotpAdapter`, `BackupCodesManager` | `core/Auth/MFA/` | Zweiter Faktor (Secrets seit 4.0.0 verschlüsselt über `CryptoService`), Backup-Codes |
| `Auth\SSO\EntraSsoService` | `core/Auth/SSO/` | Entra-ID-Anmeldung: Start, Callback (Rate-Limit → `state` → Code → ID-Token → Zuordnung → `completeLoginForUserId`), Verknüpfen/Trennen, frische SSO-Anmeldung als Re-Auth ([SSO-ENTRA.md](../admin/security/SSO-ENTRA.md)) |
| `Auth\SSO\EntraIdProvider` (`OidcProviderInterface`) | `core/Auth/SSO/` | Autorisierungs-URL (PKCE S256), Token-Tausch, ID-Token-Prüfung (nur RS256, JWKS-Cache 24 h, `iss`/`aud`/`nonce`/`tid`/`oid`/`ver`), `amr`, `xms_edov`, „Verbindung prüfen“ |
| `Auth\SSO\EntraSettings` | `core/Auth/SSO/` | Einstellungsgruppe `auth_entra` (Secret verschlüsselt), `passwordLoginAllowed()`, Secret-Ablaufhinweis |
| `Auth\SSO\IdentityLinker` (`IdentityStoreInterface`, `DatabaseIdentityStore`) | `core/Auth/SSO/` | Kontozuordnung über `tid`+`oid` (`user_identities`), bedingte automatische Verknüpfung, Provisioning, Rollen-Mapping |
| `Auth\SSO\OidcFlowState` | `core/Auth/SSO/` | `state`/`nonce`/PKCE-Verifier in der Sitzung, einmalig, 10 Minuten |
| `Services\Security\PasswordPolicyService` | `core/Services/Security/` | konfigurierbare Passwort-Richtlinie: Länge, Unicode-Zeichenklassen, Historie (`password_history`), Höchstalter (`users.password_changed_at`); Hook `cms_password_changed`, Filter `cms_password_policy` |
| `Http\RejectedInput` | `core/Http/RejectedInput.php` | 4.4.4: ungültige Eingaben behalten den gespeicherten Wert: `keep()`, `reject()`, `result()` |
| `Services\FixedTextTranslator` | `core/Services/FixedTextTranslator.php` | 4.4.4: feste deutsche Texte auf englischen Anmelde- und Mitgliederseiten |
| `Services\Retention\PrivacyRequestRetention` | `core/Services/Retention/` | 4.4.4: erledigte DSGVO-Anträge ohne Angaben zur Person behalten |
| `Services\AI\AiRetention` | `core/Services/AI/` | 4.4.4: tägliche Aufbewahrung für KI-Protokoll und Kontingentzähler |
| `PluginGuard` | `core/PluginGuard.php` | 4.4.3: Fehlerschutz: Abstürze einem Plugin zuordnen und es pausieren (`paused()`, `incidents()`); `ownerFromPath()` ordnet eine Datei einem Plugin oder Theme zu (4.5.0) |
| `Http\ReadOnlyMode` | `core/Http/ReadOnlyMode.php` | 4.5.4: Diese Anfrage darf nur lesen („Als Benutzer ansehen“). `active()` fragen, bevor Code nebenbei schreibt; `guard()` wirft `Db\ReadOnlyException`. Einschalten geht, ausschalten nicht |
| `Services\Security\EmergencyAccessService`, `EmergencyAccessPage` | `core/Services/Security/` | 4.4.3: abgesicherter Modus ohne Plugins und Einmal-Link per Mail (`/cms-emergency`) |
| `Services\Security\FileIntegrityService` | `core/Services/Security/` | 4.4.3: Dateien gegen `core/checksums.sha256` prüfen: `scan()`, `run()`, `accept()`, `verifyList()` |
| `Services\Update\OwnFileKeeper` | `core/Services/Update/` | 4.5.1: eigene und geänderte Dateien bei Updates nach `backups/update-dateien/` sichern: `collect()`, `store()`, `folders()` |
| `Services\Security\LeakedPasswordService` | `core/Services/Security/` | 4.4.3: Vergleich mit bekannten Datenlecks (nur die ersten fünf Zeichen des Hashes verlassen den Server) |
| `Services\Security\KnownDeviceService` | `core/Services/Security/` | 4.4.3: bekannte Geräte je Konto und Mail bei neuer Anmeldung |
| `Services\Security\SbomService` | `core/Services/Security/` | 4.4.3: Stückliste der mitgelieferten Bibliotheken, CycloneDX 1.6: `document()`, `json()` |
| `Services\AI\AiRoleAccess` | `core/Services/AI/` | 4.4.3: KI-Funktionen für Rollen ohne Admin-Status nach Recht und Kontingent: `allows()`, `tasks()`, `applyTo()` |
| `Services\Security\MfaEnforcementService` | `core/Services/Security/` | rollenbasierter MFA-Zwang: `isRequiredFor()`, `hasRecognisedFactor()`, `decide()` für die Konto-Weiche `Router::enforceAccountGates()`; Filter `cms_mfa_enforcement_required` |
| `Totp` | `core/Totp.php` | RFC-6238-TOTP: Secret, Code, `otpauth://`-URI, QR-Code |

### Inhalte, Themes, Plugins, Abos

| Klasse | Datei | Aufgabe |
|---|---|---|
| `PageManager` | `core/PageManager.php` | Seiten-CRUD, Slug, Suche, Revisionen, Sprachverfügbarkeit |
| `TableOfContents` | `core/TableOfContents.php` | Inhaltsverzeichnis aus Überschriften (Option `toc_settings`) |
| `ThemeManager` | `core/ThemeManager.php` | aktives Theme, Template-Rendering, Header/Footer, Menüs, Theme-Wechsel/-Löschen/-Health-Check, Custom Styles, Favicon |
| `PluginManager` | `core/PluginManager.php` | Plugins laden, aktivieren, deaktivieren, löschen; Abhängigkeitsprüfung. Die frühere ZIP-Installation `installPlugin(array)` lehnt seit 4.3.4 jeden Aufruf ab (Installation über den Marketplace) |
| `SubscriptionManager` | `core/SubscriptionManager.php` | Pakete, Abos, Limits, Plugin-Freigaben, Verlängerungshinweise |
| `Member\PluginDashboardRegistry` | `core/Member/` | Registrierung von Plugin-Widgets und -Bereichen im Mitglieder-Dashboard |

### Community (`CMS\Services\Community`)

| Klasse/Gruppe | Aufgabe |
|---|---|
| `Http\PublicController`, `ComposeController` | Leseseiten, Profile, Suche, Listen, neues Thema, Antwort und Bearbeiten unter `/forum`; Keyset-/Cursor-Navigation, `ReadScope`, JSON-LD auf öffentlichen ersten Themenseiten |
| `Http\ApiController`, `AttachmentController` | Nur-POST-Interaktionen unter `/forum/api/{aktion}` (CSRF mit dauerhaftem Token) sowie geschützte Auslieferung privater Anhänge |
| `Service\CommunityAccess` | einzige fail-closed Rechteentscheidung; Modul, Konto/E-Mail, Sperren, sechs Capabilities, Forumrechte, Vertrauensstufe, Moderationsbereich, Zustände und Filter |
| `Service\WriteGate`, `ContentGuard`, `CaptchaGate` | Schreibprüfung, Wortfilter/Spam/Rate-Limits/IP-HMAC sowie lokale Captchas (`pow`, `image`, `math`); der Filter darf Captcha nur verschärfen |
| `Service\DraftService` | Server-Entwürfe je Mitglied und Ziel; Laden/Speichern nur nach `can('read')`, Verwerfen nach erfolgreichem Absenden |
| `Support\ReadScope`, `Cursor` | Memoisierung pro Leseanforderung und Cursor-Keyset (`Y-m-d H:i:s UTC` + ID), keine `OFFSET`-Paginierung der Community-Listen |
| `Service\AttachmentService` | privater Dateispeicher, MIME-/Namens-/Bildprüfung, Limits, sichere Zuordnung und Auslieferungsprüfung |
| `Service\CounterBook`, `TopicTrashService`, `CommunityContentProvider` | atomare Zähler nach S1 und zentraler Papierkorb für Themen (`status = deleted`), Wiederherstellen/endgültiges Löschen |
| `CommunityPrivacy`, `CommunityRetention`, `CommunityLegal` | DSGVO-Export/Löschung, Aufbewahrungsregeln und dynamischer Abschnitt 8a der Datenschutzerklärung |

### Routing (`CMS\Routing`)

| Klasse | Routen |
|---|---|
| `ApiRouter` | `/api/v1/*`, `/api/upload`, `/api/media` |
| `AdminRouter` | `/admin`, `/admin/:page`, `/admin/logs/:section`, `/admin/plugins/:plugin/:page` |
| `MemberRouter` | `/member`, `/member/:page`, `/member/plugin/:slug[/:action[/:id]]`, `/dashboard` |
| `PublicRouter` | Login/Registrierung/Passwort, Bestätigungslinks (`/cms-verify-email`, `/cms-confirm-email-change`), Logout, MFA, `/order`, `/comments/post`, `/cookies` mit den früheren Adressen `/cookie-einstellungen` und `/cookie-settings` (4.5.2), `/upload` (4.5.2, nur eingeschaltet), `/media-file` |
| `SsoRouter` | `/cms-login/sso/entra/start`, `/cms-login/sso/entra/callback` (Zwischenseite wegen `SameSite=Strict`) |
| `PaymentRouter` | `POST /payments/webhook/{stripe\|mollie}` (ohne Sitzung und CSRF, Signatur bzw. Abruf), `GET /payments/return/{Bestellnummer}?sig=…` (signierter Rücksprung) |
| `ThemeRouter` | `/`, `/blog`, Beitrags-Permalinks, Archive, `/search`, `/sitemap`, `/sitemap.xml`, `/robots.txt`, `/feed`, `/contact`, Autoren, `/security.txt`, IndexNow-Key, Tabellen-Export |
| `ThemeArchiveRepository` | Datenabfragen für Kategorie-/Tag-/Autoren-Archive; Übersichten und Gesamtzahlen der Listen im Cache (ungültig bei jedem Schreibzugriff auf Beiträge, nach 10 Minuten oder zur nächsten geplanten Veröffentlichung); `postSortKey()` liefert den Sortierschlüssel der öffentlichen Listen |
| `RedirectGate` | seit 4.6.1: prüft vor einer gespeicherten Weiterleitung, ob ihr Ziel öffentlich ist; private Ziele führen zur Anmeldung, geplante und Entwürfe antworten mit 404 |
| `ContentGate` | Einzelansicht (4.6.1): `ContentVisibility` samt Zugriffsregel, vor jeder Umleitung; `FORBIDDEN` = 403 ohne Titel über `Router::renderAccessDenied()` |
| `ContentVisibility` | eine Entscheidung für Beiträge und Seiten (öffentlich, privat für Angemeldete, Login-Weiterleitung, Vorschau für Autor und Berechtigte, sonst 404), dazu die Vorschau-Header; genutzt von `ThemeRouter` und der Seitenauflösung im `Router` |

### HTTP & Verträge

| Klasse | Aufgabe |
|---|---|
| `Http\Client` | ausgehende HTTP-Anfragen (cURL) mit Host-Prüfung, Timeouts, Größenlimits |
| `Http\Request` | Request-Hilfen |
| `Http\BulkAction` | 4.5.1: Mehrfachauswahl der Admin-Listen: `handle()`, `headCheckbox()`, `checkbox()` ([../admin/BULK-ACTIONS.md](../admin/BULK-ACTIONS.md)) |
| `Http\PublicPageOptimizer` | 4.4.0: Ladeverhalten der fertigen öffentlichen Seite (kritisches CSS, Skripte verzögern, Lazy Loading, Vorab-Laden) |
| `Http\MediaOutputRewriter` | 4.4.1: Fokuspunkt und `?v=` nach dem Ersetzen in der fertigen öffentlichen Seite |
| `Http\AliasHostRewriter` | 4.5.1: Dateien und Formulare laden bei Aufruf über eine andere Domain von dieser Domain |
| `Http\PrefetchRequest` | 4.4.0: Vorabrufe erkennen, erlaubte Adressen |
| `Http\InlineStyleRewriter` | wandelt `style`-Attribute in nonce-geschützte Klassen (CSP) |
| `Http\SessionLock` | `withoutLock()` gibt die Sperre der Session-Datei für langsame, nur lesende Arbeit frei (Monitoring, Update-Prüfung); der Callback darf `$_SESSION` nicht ändern |
| `Contracts\CacheInterface`, `DatabaseInterface`, `LoggerInterface` | Schnittstellen für Cache, Datenbank, Logger |

### Betrieb (seit 4.3.0)

| Klasse | Aufgabe |
|---|---|
| `Ops\JobLock` | Benannte Sperre für Cron, Konsole und Admin: `acquire($name, $ttlSeconds, $source)` liefert die Sperre oder `null`, wenn ein anderer Prozess sie hält; `holder($name)` zeigt Quelle, PID, Host, Startzeit und `overdue`. Technik: `flock` auf `cache/locks/<name>.lock` (oder `CMS_LOCK_PATH`). Die Sperre endet mit `release()`, dem Objekt oder dem Prozess; der Ablauf (`ttlSeconds`) bricht sie nie, er markiert nur überfällige Läufe. Die 4.2-Dateien `cache/.cron-run.lock`, `.cron-mail.lock` und `.update-install.lock` werden für den Übergang mitgeprüft und mitgehalten. Namen: `a-z`, `0-9`, Bindestrich. Belegte Namen im Core: `cron`, `mail-queue` (Cron und Admin-Knopf), `schema` (`DatabaseUpdateRunner`; seit 4.3.3 auch Wiederherstellung, Start-Migration und Diagnose-Reparatur), `backup` (Erstellung, Wiederherstellung, Offsite-Nachholen), `retention`, `update-install`, `community-recount`, seit 4.3.4 `payment-webhook-1` … `-<n>` (Plätze gleichzeitiger Mollie-Webhooks, `CMS_PAYMENT_WEBHOOK_SLOTS`); Plugins melden eigene Namen mit `registerName($name)` bzw. `registerName($präfix, true)` an (seit 4.3.3, z. B. `cms-importer-`). `busyMessage($name, $was)` liefert „<was> läuft bereits seit <Zeit>.“ für Meldungen. Die Sperre gilt je Dateibeschreibung: Wer sie hält, darf innen kein zweites `acquire()` auf denselben Namen aufrufen. Seit 4.3.2: Sperrdateien 0660; symbolische Links, harte Links und Nicht-Dateien an ihrer Stelle ergeben `JobLockException`. `directoryProblem()` meldet ein für alle beschreibbares Sperrverzeichnis; seit 4.3.3 lehnt `acquire()` es ab (`JobLockException` mit Grund `lock_dir_insecure`, `check` blockiert), außer mit `CMS_LOCK_ALLOW_WORLD_WRITABLE` = true; gehört es dem Prozess und hat kein Sticky-Bit, entzieht `acquire()` vorher das Schreibrecht für alle. `pruneFree($sekunden)` entfernt freie, lange unbenutzte Sperrdateien (Regel `lock_files` der Datenaufbewahrung), seit 4.3.3 nur erkennbare von 365CMS (bekannter oder angemeldeter Name, leer oder mit Sperrinfo); `pruneFreeReport()` nennt zusätzlich die übersprungenen fremden Dateien. `acquire()` öffnet eine entfernte Datei neu. Seit 4.3.3: `heldLocks()` (alle gerade gehaltenen Sperren mit `overdue`, für den Alarm `ops.lock_overdue`), `isHeldHere($name)` (hält dieser Prozess die Sperre?) |
| `Ops\Preflight` | Gemeinsame Vorprüfung für Admin, Konsole und Cron (4.3.0): `run($profil)` mit den Profilen `status`, `general`, `update`, `schema`, `backup` prüft je nach Profil PHP-Version, Datenbank, Erweiterungen, freien Speicher (unter 1 GB blockiert, unter 2 GB Hinweis), Schreibrechte, Schema-Stand, Update-Sperre, Wartungsmodus, letzte Sicherung und Signaturprüfung. `component($typ, $paket, $sperrgründe)` prüft ein Core-, Plugin- oder Theme-Paket. Die Update-Seite und `UpdateService::getSystemRequirements()` nutzen dieselben Prüfungen. Seit 4.3.2 prüft nur das Profil `general` (`cli.php check`) zusätzlich Sperrverzeichnis (`lockDirectoryRow()`, `lockRunningRow()`), dessen Dateisystem (`lockFilesystemRow()`, NFS/SMB) und meldet die Besitzer der Datenverzeichnisse (`ownerRow()`); eine werfende Einzelprüfung protokolliert ihre Ursache im Log-Kanal `preflight` |
| `Ops\PreflightReport` | Ergebnis von `Preflight::run()`: Zeilen mit `key`, `label`, `current`, `required`, `status` (`ok`, `info`, `warning`, `blocked`), `instruction`, `code` (z. B. `disk_low`, `extension_missing`, `update_in_progress`, seit 4.3.2 `lock_dir_unusable`, `lock_permissions`, `lock_overdue`, `lock_on_network_fs`, seit 4.3.3 `lock_dir_insecure`); `blocked()`, `blockingMessages()`, `warnings()`, `codes()`, `toArray()`. `info` erscheint nur auf der Update-Seite, nicht in der Warnzentrale |
| `Ops\RunResult` | Einheitliches Laufergebnis (4.3.0): `status` (`ok`, `error`, `usage`, `blocked`, `denied`, `busy`), `code`, `message`, `data`, `warnings`, `durationMs`; `exitCode()` 0/1/2/3/4/75; `fromLegacy()` übersetzt `['success' => …, 'error_code' => …]` aus Cron, Datenbank-Update und Backup (`lock_active` und `maintenance` → `busy`); `fromPreflight()` (seit 4.3.2: blockiert nur die Update-Sperre, `busy` mit Exit 75); `toArray()` gibt Daten nur redigiert heraus |
| `Ops\Redactor` | Entfernt Zugangsdaten und Personenbezug (4.3.0): Schlüssel wie im Logger plus `email`, `ip`, `user_agent`, `iban`, `phone`, `recipient`, `dsn`; in Texten Bearer-Token, PEM-Blöcke, JWT, Zugangsdaten in URLs, `password=…`, E-Mail- und IP-Adressen (seit 4.3.2 über `Logger::maskCredentialsInText()` dieselben Muster wie Logger und Audit, etwa `Authorization: Basic …` und `redis://:passwort@host`); Objekte und Ausnahmen nur als Klassenname. Ersatz: `[entfernt]`. Seit 4.3.4 `foreignText($text, $maxLength = 500)`: die gemeinsame Maske für gespeicherte Fehlertexte von Gegenstellen (Mail-Protokoll, Mail-Warteschlange, Zahlungsereignisse, Webhook-Protokoll, Azure, Entra): Eingabe auf 16 KB begrenzen, ungültiges UTF-8 ersetzen, Steuerzeichen (C0, DEL, C1, Bidi) zu Leerzeichen, maskieren, erst dann kürzen; idempotent. IPv4-Adressen mit Port (`203.0.113.7:443`) werden seit 4.3.4 ebenfalls maskiert, der Port bleibt |
| `Ops\OpsContext` | Herkunft eines Laufs (4.3.0): Quelle `cli`, `cron`, `admin` oder `web`, OS-Benutzer, Befehl. `activate()`/`restore()` für die Dauer eines Laufs; solange einer aktiv ist, ergänzt `AuditLogger::log()` die Metadaten um `source`, `os_user`, `command` (Werte des Aufrufers haben Vorrang). Der Cron-Lauf setzt `cron`. `os_user` kommt aus `posix`; ohne die Erweiterung seit 4.3.2 `unknown` (`effectiveUid()` liefert dann `null`) |
| `Ops\OpcacheResetRequest` | Marke und Ergebnis des OPcache-Resets im Webserver (4.3.2): `request()` (Konsole, `cache:opcache-reset`), `consume()` (erster Web-Request; Gründe `reset`, `not_loaded`, `disabled`, `refused`), `pending()`, `lastResult()` für `status`. Schreibt nie über symbolische Links |
| `Ops\JobLockException` | Sperrverzeichnis oder -datei nicht anlegbar (`path()`); der Cron meldet das als `lock_unavailable`, nicht als „läuft bereits“. Seit 4.3.3 `reason()` (`lock_unavailable` oder `lock_dir_insecure`) und `advice()` (Abhilfe für die Meldung; alle Aufrufer hängen sie an) |

### Konsole (seit 4.3.0)

Einstieg `CMS/cli.php`; Aufruf, Exitcodes, JSON-Ausgabe und Audit in [CLI.md](CLI.md).

| Klasse | Aufgabe |
|---|---|
| `Cli\Application` | Registriert die Befehle, zerlegt die Kommandozeile, beantwortet `help` und `--version` ohne CMS, sperrt den Lauf als root ohne `--allow-root`, fragt vor zerstörenden Befehlen nach, startet das CMS, nimmt Plugin-Befehle aus dem Filter `cms_cli_commands` auf (nur bei einem möglichen Plugin-Befehl oder `help plugins`, nach der root-Sperre; nicht mit `--no-plugins`), setzt den `OpsContext` `cli`, führt die Vorprüfung des Befehls aus, schreibt den Audit-Eintrag `cli.<befehl>` und gibt das Ergebnis aus. Seit 4.3.3 liegt über dem Lauf ein `OutputCapture` (abschaltbar für Text und Quiet mit `CMS_CLI_STRAY_OUTPUT = 'passthrough'`, `strayOutputPassthrough()`). `run($argv)` liefert den Exitcode |
| `Cli\Command` | Schnittstelle eines Befehls: `description()`, `options()`, `arguments()`, `writes()`, `destructive()`, `auditCategory()`, `preflightProfile()`, `execute(Input, Output): RunResult` |
| `Cli\AbstractCommand` | Standardwerte für `Command`: ohne Optionen und Argumente, lesend, Kategorie `system`, ohne Vorprüfung, ohne zusätzliche Audit-Metadaten (`auditMetadata()`); dazu `MAX_SECONDS`/`maxSeconds()` für `--max-seconds` und die Warnung `BUDGET_EXHAUSTED` |
| `Cli\Input` | Zerlegte Kommandozeile: `option()`, `flag()`, `has()`, `argument()`, `arguments()`, `global()`; globale Schalter in `GLOBAL_FLAGS` |
| `Cli\Output` | Ausgabe als Text, JSON oder still: `line()` (STDOUT, nur Text), `progress()` (STDERR), `notice()` (`Hinweis: …` auf STDERR, auch bei `--json`, nicht bei `--quiet`), `error()`, `result()` mit dem JSON-Rahmen |
| `Cli\OutputCapture` | seit 4.3.3 (Audit 4.3 F7-3): Ausgabepuffer, der Ausgaben neben `Output` (`echo`, angezeigte Warnungen) zählt und einen Auszug von höchstens `MAX_BYTES` (2 048) behält, ohne etwas auf STDOUT durchzulassen; `start()`, `ensure()` (öffnet den Puffer wieder, wenn ein Plugin ihn geschlossen hat), `stop()` (Bericht oder null); bei `exit` meldet eine Shutdown-Funktion den Auszug. `RunResult::withExtra()` hängt ihn an das Ergebnis |
| `Cli\PluginCommands` | `validate($rückgabe, $vorhanden)`: prüft die Rückgabe des Filters `cms_cli_commands` (Name `<namensraum>:<aktion>`, kein Namensraum aus `RESERVED_NAMESPACES`, keine Kollision, Wert ist `Command`, seit 4.3.2 ein bekanntes Vorprüfungsprofil) und liefert angenommene Befehle und Hinweise; `couldBePlugin($name)` entscheidet, ob die Konsole für einen unbekannten Namen Plugins lädt |
| `Cli\Commands\*` | Core-Befehle (`StatusCommand`, `CheckCommand`, `DiagnoseCommand`, `MaintenanceCommand`, `CacheClearCommand`, `OpcacheResetCommand`, `CronRunCommand`, `CronStatusCommand`, `QueueStatusCommand`, `QueueRunCommand`, `QueueReleaseStaleCommand`, `SchemaStatusCommand`, `SchemaUpdateCommand`, `UpdateCheckCommand`, `UpdatePreflightCommand`, `BackupCreateCommand`, `BackupListCommand`, `BackupVerifyCommand`, `BackupOffsiteRetryCommand`, `BackupRunDueCommand`, `BackupRestoreCommand`, `SearchReindexCommand`, `SitemapRegenerateCommand`, `WebhooksDeliverCommand`, `RetentionRunCommand`, `UserCreateCommand`, `UserResetPasswordCommand`, `UserUnlockCommand`, `UserMfaResetCommand`, `AlertsListCommand`, `AlertsTestCommand`, `AlertsAckCommand`, `AlertsResolveCommand` (seit 4.3.3), `AlertsCheckCommand`, `CommunityRecountCommand`; `UserLookup` findet das Konto zu `--user`); registriert in `Application::coreCommands()`. `Application::recordAudit()` schreibt den Eintrag `cli.<befehl>` auch für Einstiege, die ein Alias sind (`update.php`) |
| `Cli\SecretInput` | `read()`: Passwort für `--password-stdin`, eine Zeile von STDIN (höchstens 4096 Bytes), im Terminal zweimal ohne Echo; leer → `missing_value`, abweichend → `password_mismatch` |
| `Services\Security\LoginLockoutService` | `clear($userId, $username, $email, $scopes, $ip = null)`: Fehlversuche genau eines Kontos aus `login_attempts` entfernen (`login`: je Konto, seit 4.3.2 auch `ldap_account` je Verzeichniskonto; Anmeldeversuche mit Benutzername oder Adresse, die in die Sperre je IP zählen, seit 4.3.2 nur mit `$ip` und nur von dieser Adresse; `mfa`: zweiter Faktor); `countIpAttempts($username, $email)`: solche Versuche innerhalb der Sperrdauer; seit 4.3.3 `clearLdap($nameOrDn, $ip = null)`: Sperre je Verzeichniskonto über Anmeldenamen (DN-Suche im Verzeichnis) oder DN aufheben, auch ohne lokales Konto (`user:unlock --ldap`, Ergebnis `removed`, `directory`, `local_user_id`); für `user:unlock` und `user:mfa-reset`, getrennt von `Auth`, damit der Passwort-Login den MFA-Zähler nie zurücksetzt |
| `Cli\UsageException` | Benutzungsfehler mit festem Code (`errorCode`), z. B. `unknown_command`, `invalid_option`, `missing_argument`, `confirmation_required`; endet mit Exit 2 |

### Hilfsfunktionen (`CMS/includes/`)

`functions.php` lädt `includes/functions/*.php`: `admin-menu.php` (Admin-Menü-API), `escaping.php` (Escaping-Helfer), `mail.php`, `options-runtime.php` (Optionen, `cms_post_publication_where()`, CSP-Vorbereitung), `plugin-public-i18n.php`, `redirects-auth.php` (`current_user_can()`, Redirect-Helfer), `roles.php` (Rollen/Capabilities), `translation.php`, `wordpress-compat.php` (`add_action`, `get_option`, `esc_html` …). `subscription-helpers.php` enthält Abo-Helfer.

### Verwandte Dokumente

[SERVICES.md](SERVICES.md) · [ARCHITECTURE.md](ARCHITECTURE.md) · [STRUCTURE.md](STRUCTURE.md) · [CLI.md](CLI.md)
