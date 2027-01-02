# 365CMS Projektdokumentation | Core: Architektur

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Schema:** v38 | **PHP:** ≥ 8.4.1

## English (summary)

365CMS is a framework-less PHP 8.4.1+ application. Every web request enters through `CMS/index.php`, which loads `config/app.php`, configures the session cookie, includes `CMS/config.php` and the autoloader and starts `CMS\Bootstrap`. The bootstrap detects the runtime mode (`cli`, `api`, `admin`, `web`), validates bundled PHP requirements, connects to the database, runs pending migrations, sends security headers (CSP with nonce), starts the session, runs the application firewall, registers services in a small DI container, loads active plugins and, in web mode, the active theme, registers core cron hooks and finally fires `cms_init`. `Bootstrap::run()` lets plugins add routes (`register_routes`) and dispatches through `CMS\Router`, which loads exactly one route module group per request (API, admin, member or public+theme) and falls back to dynamic page/hub resolution and the theme's 404 page.

## Deutsch

### Schichten

```text
Browser / Cron / CLI
        │
        ▼
CMS/index.php ──► CMS/config.php ──► config/app.php (Konstanten)
        │                         └─► core/autoload.php + assets/autoload.php (Vendor)
        ▼
CMS\Bootstrap ─► Modus (cli | api | admin | web)
        │       ├─ Database (PDO) ─► MigrationManager::run()
        │       ├─ Security::init()  (Header, CSP-Nonce, Session)
        │       ├─ Auth             (Session-Benutzer, Rollen, MFA)
        │       ├─ SecurityRuntimeService::handleRequest()  (Firewall, Rate-Limit)
        │       ├─ Container        (Services als Singletons)
        │       ├─ PluginManager::loadPlugins()
        │       ├─ ThemeManager     (Theme-Runtime nur im Modus web)
        │       └─ Hooks: cms_init, cms_init_<modus>
        ▼
Bootstrap::run() ─► cms_before_route ─► register_routes ─► Router::dispatch() ─► cms_after_route
        │
        ▼
Route-Module: ApiRouter | AdminRouter | MemberRouter | PublicRouter + ThemeRouter
        │
        ▼
Admin-Module / Member-Controller / Theme-Templates ─► Services ─► Database
```

### Einstiegspunkte

| Datei | Zweck |
|---|---|
| `CMS/index.php` | Web-Einstieg für alle Routen (Rewrite auf `index.php`); HTTPS-Erkennung, Session-Cookie-Domain, Session-GC-Laufzeit aus `perf_session_timeout_*` |
| `CMS/config.php` | prüft PHP ≥ 8.4.1 (`CMS_MIN_PHP_VERSION`), lädt `config/app.php` oder leitet zum Installer |
| `CMS/config/app.php` | Konstanten: Datenbank, Schlüssel, `SITE_URL`, Pfade, Login-Limits, HTTPS/HSTS, LDAP, JWT, SMTP |
| `CMS/install.php` + `CMS/install/` | Installer ([../INSTALLATION.md](../INSTALLATION.md)) |
| `CMS/cron.php` | geplante Aufgaben (CLI oder Web-Cron mit Token) |
| `CMS/cli.php` | Konsole, nur Kommandozeile; im Web 404 ([CLI.md](CLI.md)) |
| `CMS/orders.php` | öffentlicher Checkout der Aboverwaltung |
| `CMS/update.php` | Datenbank-Updater: Web nur für Administratoren mit `manage_settings` + CSRF, CLI `php update.php [--status\|--dry-run] [--allow-root]`, seit 4.3.0 Alias von `cli.php schema:status` bzw. `schema:update` (Ausgabe wie 4.2, Audit `cli.schema:update`); seit 4.3.3 mit root-Sperre vor dem Öffnen der Datenbank und Vorprüfung `schema` |

### Laufzeitmodi (`Bootstrap::detectMode()`)

| Modus | Bedingung | Besonderheiten |
|---|---|---|
| `cli` | `PHP_SAPI === 'cli'` | keine Header/Session, kein Router; Plugins werden trotzdem geladen (Cron-Hooks), außer bei `cli.php --no-plugins` |
| `api` | Pfad `/api` oder `/api/…` | `Cache-Control: no-store`, nur `ApiRouter` |
| `admin` | Pfad `/admin` oder `/admin/…` | `no-store`, `X-Robots-Tag: noindex`, nur `AdminRouter`; Theme-Runtime nicht gebootet |
| `web` | alles andere | Theme wird geladen, Frontend-Assets (Cookie-Consent, Analytics, PhotoSwipe, Hub-Styles) über `head`/`body_end` |

Der Modus steht als `CMS_MODE` zur Verfügung; zusätzlich wird `cms_init_<modus>` ausgelöst.

### Bootstrap im Detail (`Bootstrap::initializeCore()`)

1. **Konstanten** sicherstellen (`ensureConstants()`), Plattformprüfung der gebündelten Bibliotheken (`validateBundledPhpPlatform()` liest Mindest-PHP-Versionen aus den Vendor-Manifests).
2. **Datenbank** (`Database::instance()`), danach `MigrationManager::run()`: führt auf `SCHEMA_VERSION = v38` (4.6.2) und verwendet die dazugehörige Flag-Datei. Seit 4.0.0 folgt `migrateStoredSecrets()`: verschlüsselte Einstellungen, TOTP-Secrets und seit 4.3.4 Webhook-Geheimnisse werden einmal je Code- und Schlüsselstand auf das aktuelle Format und den aktuellen Schlüssel gebracht (`Database::runSchemaOnce()` mit der Schlüsselring-ID als Variante, seit 4.3.4 mit Endung `w`; Flag `cache/db_runtime_stored_secrets_<prefix><crc>_<keyRingId>w.flag`, das Flag des vorherigen Schlüsselstands wird entfernt). Eine Wiederherstellung löscht das Flag (`Database::forgetSchemaOnce()`), damit der nächste Request die eingespielten Geheimnisse erneut prüft.
3. **Security** (`Security::init()`): CSP-Nonce, Sicherheitsheader, Session-Start.
4. **Auth** (`Auth::instance()`): Session-Benutzer laden, Rollen-Lebensdauer prüfen.
5. **Firewall** (`SecurityRuntimeService::handleRequest()`), nicht im CLI.
6. **Container**: Logger, Cache und Services (siehe [SERVICES.md](SERVICES.md)) als Singletons, jeweils unter Klassenname und Kurzname (`'mail'`, `'seo'`, `'search'` …).
7. **Router** (außer CLI), **PluginManager::loadPlugins()** (`plugin_loaded`, `plugins_loaded`), **ThemeManager** (Theme-Runtime nur `web`).
8. **Frontend-Hooks** (nur `web`): Cookie-Consent, Analytics (consent-gesteuert, CSP-Quellen über `cms_csp_prepare`), Core-Web-Vitals-Skript, PhotoSwipe für Galerien/Hub-Seiten, Hub-Styles.
9. **Cron-Hooks**: `cms_cron_mail_queue`, `cms_cron_hourly` (Broken-Links, SEO-Trend, Monitoring-Trend, Sicherheitsalarme, IndexNow-Versand, seit 4.3.0 Zustandsprüfer der Alarme und Zusammenfassungen unterdrückter Wiederholungen), `cms_cron_daily` (Sitemap, Daten-Aufbewahrung über `DataRetentionService`).
10. **OPcache-Warmup** nach Deployments als Shutdown-Funktion.
11. **Core-Funktionsbereiche**: `FeatureHooks\Registry::register()` ruft je Bereich `register()` auf (Routen, Cron, Inhalts-Hooks, Aufbewahrungsregeln, Systemhinweise). Fehlt eine Klasse oder wirft sie, bleiben die übrigen Bereiche aktiv; der Fehler landet im Kanal `core.features`.
12. `cms_init`, `cms_init_<modus>`.

### Routing (`CMS\Router`)

**Registrierung:** Pro Request wird nur die passende Modulgruppe geladen:

| Pfadpräfix | Module |
|---|---|
| `/api` | `Routing\ApiRouter` |
| `/admin` | `Routing\AdminRouter` |
| `/member`, `/dashboard` | `Routing\MemberRouter` |
| `/cms-login/sso/` | `Routing\PublicRouter` + `Routing\SsoRouter` + `Routing\ThemeRouter` (seit 4.1.0) |
| `/payments/` | `Routing\PublicRouter` + `Routing\PaymentRouter` + `Routing\ThemeRouter` (seit 4.1.0) |
| sonst | `Routing\PublicRouter` + `Routing\ThemeRouter` |

Plugins ergänzen Routen im Hook `register_routes` (`$router->addRoute('GET', '/mein-pfad', $callback)`; Platzhalter `:name`).

**Dispatch-Ablauf (`Router::dispatch()`):**

1. Sprachkontext auflösen (`ContentLocalizationService::resolveRequestContext()`): `/en/…` → `locale = en`, `base_uri` ohne Präfix.
2. Cache-Header setzen (öffentlich/privat, siehe [../admin/performance/PERFORMANCE.md](../admin/performance/PERFORMANCE.md)). Endet eine zunächst öffentliche Antwort mit einem Status ab 400 oder einer vorübergehenden Weiterleitung, stellt ein Header-Rückruf sie auf `private, no-store` um (seit 4.3.6).
3. Hub-Domains: Login, Registrierung, Passwort, MFA, `/admin…`, `/member…` und `/dashboard…` per 301 (andere Methoden 308) auf dieselbe Adresse unter `SITE_URL` (seit 4.3.6), danach Hub-Alias-Domains umleiten.
4. Weiterleitungsregeln prüfen (`RedirectService::findRedirect()`).
5. Unter `/api` optionale Bearer-Anmeldung (`Auth::authenticateBearerToken()`), danach die Konto-Weiche `enforceAccountGates()` (abgelaufenes Passwort, MFA-Zwang je Rolle; seit 4.1.0).
6. **Globaler CSRF-Schutz** für `POST/PUT/PATCH/DELETE` außerhalb von `/api`, `/admin`, `/member`: Token `csrf_token` der Aktion `form_guard` erforderlich (Ausnahmen: Login/Registrierung/Passwort, Logout, Kontakt, Kommentare, MFA sowie Formulare mit dauerhaftem Token, die ein Theme oder Plugin über den Filter `cms_public_form_persistent_token` anmeldet, etwa Favoriten; der Router prüft deren Token mit `verifyPersistentToken()`). Fehlender Token → 404, ungültiger → 403. Ohne Token laufen außerdem `/contact/`, `/newsletter/`, `/cms-community-unsubscribe/`, `/cms-contents-unsubscribe/` (seit 4.6.2) und `/payments/webhook/` (eigene Prüfung, Signatur im Link oder Signatur des Zahlungsanbieters). Plugins nennen eigene Routen ohne Core-Token über den Filter `cms_csrf_exempt_public_routes`, jeweils mit einem Prüfer, der die Anfrage selbst bestätigt (seit 4.3.6, siehe [HOOKS-REFERENCE.md](HOOKS-REFERENCE.md)).
7. Exakter Routentreffer → Muster-Treffer (`/pfad/:param`).
8. Landing-Alias, dann **dynamische Auflösung**: zuerst Hub-Site per Slug, dann Seite per Slug (DE/EN), beide werden über das Theme-Template `page` gerendert. Seiten folgen dabei `Routing\ContentVisibility` wie Beiträge: private Seiten nur für Angemeldete (Anonyme erhalten 302 auf den Login), Entwürfe als Vorschau mit `noindex` nur für Autor und Berechtigte, sonst 404. Unter `/en/` hat ein passender EN-Slug Vorrang vor dem DE-Slug einer anderen Seite. Wirft die Abfrage einen Datenbankfehler, antwortet der Router mit 503 und `Retry-After` statt 404 (seit 4.3.6). Beiträge laufen über die vom `ThemeRouter` registrierte Permalink-Route (`PermalinkService`).
9. Sonst `render404()` (404-Protokoll, Theme-Template `404.php`).

`HEAD` wird wie `GET` behandelt. `Router::redirect()` erlaubt nur interne bzw. zulässige Ziele.

### Inhalte rendern

`Router::prepareRenderableContent()` wandelt gespeicherte Inhalte in HTML: Editor.js-JSON → `EditorJsRenderer`, Shortcodes (`[site-table]`, `[hub-site]`), Inhaltsverzeichnis (`TableOfContents`), Bild-Lazy-Loading. Themes erhalten fertiges HTML und Metadaten.

### Gemeinsame Slugs

`CMS\Slug::fromText()` ist in 4.2.0 die gemeinsame Quelle für Beiträge, Seiten, Sprachkopien und Community-Themen. Vor der Filterung werden deutsche Umlaute ausdrücklich (`ä/ö/ü/ß` → `ae/oe/ue/ss`) und Buchstaben ohne Unicode-Akzentzerlegung (`ł, ø, æ, œ, þ, đ, ð, ı`) lesbar umgeschrieben. Anschließend entfernt die Unicode-Kompatibilitätszerlegung kombinierende Akzente (`é` → `e`); ohne `intl` deckt eine lokale Akzenttabelle häufige Zeichen ab. Übrig bleiben klein geschriebene `[a-z0-9-]`, zusammengefasste/abgeschnittene Bindestriche und optional eine ASCII-Längenkürzung. Bereits ASCII-geformte gespeicherte Slugs bleiben beim erneuten Durchlauf stabil; Schrift ohne Umschrift kann einen leeren Slug ergeben.

### Sicherheits- und Medienbausteine (4.2.0)

- `Security\CaptchaService` ist eine gemeinsame, lokale Aufgabe für Formulare (`FormSpamGuard`), Registrierung (`PublicRouter`) und Community (`CaptchaGate`). Anbieter `pow` (ALTCHA-Prinzip), `image` (GD) und `math` fallen bei Nichtverfügbarkeit auf `math`; `CaptchaStore` bindet sie zwei Stunden an Sitzung und Kontext und verbraucht sie einmalig. Theme-Helfer sind `cms_captcha_field()` und `cms_captcha_asset_tags()`.
- `Media\ImageMetadataStripper` entfernt JPEG-/PNG-/WebP-Metadaten aus Containersegmenten, ohne kodierte Pixel neu zu berechnen; ICC, Farbraum, Alpha, Animation und bei Bedarf das minimale Orientation-Tag bleiben. Neu kodierte GD-Ausgaben laufen über `ImageOrientation` (alle acht JPEG-EXIF-Werte) und setzen vor dem Speichern den Alphakanal.

### Mehrsprachigkeit

Zwei Inhaltssprachen (DE als Standard, EN unter `/en/…`): Inhalte führen `*_en`-Spalten, Slugs je Sprache, Archiv-Basen je Sprache. `ContentLocalizationService::buildLocalizedPath()` erzeugt Links, Hreflang-Gruppen verbinden Übersetzungen ([../admin/seo/SEO.md](../admin/seo/SEO.md)). Die Admin-Oberfläche ist deutsch; Übersetzungsdateien liegen unter `CMS/lang/`.

### Erweiterbarkeit

- **Hooks** (Actions/Filter): [HOOKS-REFERENCE.md](HOOKS-REFERENCE.md)
- **Plugins**: `CMS/plugins/<slug>/<slug>.php` ([../plugins/PLUGIN-DEVELOPMENT.md](../plugins/PLUGIN-DEVELOPMENT.md))
- **Themes**: `CMS/themes/<slug>/` ([../theme/THEME-DEVELOPMENT.md](../theme/THEME-DEVELOPMENT.md))
- **WordPress-Kompatibilität**: Hilfsfunktionen in `CMS/includes/functions/` (`add_menu_page`, `current_user_can`, `get_option`, `WP_Error` …) erleichtern die Portierung.

### Fehlertoleranz

Fehler in optionalen Teilen (Plugin-Callback, Admin-View, Firewall, Hub-Auflösung) werden abgefangen und protokolliert; die Seite bleibt erreichbar. Mit `CMS_DEBUG = true` liefert `CMS\Debug` Checkpoints (`bootstrap.*`, `router.*`) und Details.

### Verwandte Dokumente

[CORE-CLASSES.md](CORE-CLASSES.md) · [SERVICES.md](SERVICES.md) · [SECURITY.md](SECURITY.md) · [DATABASE-SCHEMA.md](DATABASE-SCHEMA.md) · [STRUCTURE.md](STRUCTURE.md)
