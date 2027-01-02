# 365CMS Projektdokumentation | Plugin-Entwicklung

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable | **Website:** [365CMS.DE](https://365cms.de/)
> **Kurzbeschreibung:** Complete development reference for 365CMS plugins, covering lifecycle, hooks, admin and member integration, persistence, security, assets, routing, testing, and release quality.

# 365CMS Plugin Development

## English

### User-friendly guide

365CMS plugins are self-contained feature packages. They run from `CMS/plugins/<slug>/`, register behavior through the CMS hook system, expose only the pages and data they need, and must keep their own presentation assets namespaced.

#### Recommended plugin structure

```text
CMS/plugins/my-plugin/
├── my-plugin.php
├── includes/
│   ├── class-plugin.php
│   ├── class-admin.php
│   └── class-member.php
├── admin/
│   └── page.php
├── templates/
│   ├── frontend.php
│   └── member-widget.php
└── assets/
    ├── css/my-plugin.css
    └── js/my-plugin.js
```

Keep the bootstrap small. Load classes from the plugin directory, initialize one clear runtime entry point, and register hooks from that entry point. Do not copy core classes or depend on another plugin without checking that it is active.

#### User-visible integration

Use `/admin/plugins` to activate or deactivate the plugin. A plugin admin page should be reachable below `/admin/plugins/<plugin>/<page>` after registering a top-level menu and optional submenus. In the admin sidebar every plugin menu appears in the last section **"Aktive Plugins"** (collapsed by default, sorted alphabetically; see the sidebar rules below); registered submenus are nested below it. Since 4.0.0, *Einstellungen › Plugins › Plugin-Zuweisung* controls per site in which admin a plugin's menu entries appear (default: all sites; see [../admin/plugins/PLUGINS.md](../admin/plugins/PLUGINS.md#plugin-zuweisung)). Member features should be exposed through a capability-aware menu item or dashboard widget and should require an authenticated member.

Use templates for HTML, the central admin shell for admin pages, and plugin-prefixed CSS such as `.my-plugin-card`. Do not use generic classes such as `.card` for plugin-specific styling, inline styles, inline scripts, or unescaped request values.

#### Safe form workflow

1. Render a persistent CSRF token with the action-specific token name.
2. Accept state changes only through POST.
3. Verify authentication, capability, token, and normalized input on the server.
4. Persist through a service or repository and return an explicit success or error.
5. Redirect after a successful admin POST and show a flash message.

#### Database and migrations

Create plugin tables idempotently with `InnoDB`, `utf8mb4`, and the runtime database prefix. Add indexes for frequent filters. Store structured values as JSON in `TEXT` or `LONGTEXT` and handle encoding errors explicitly. Migrations must be repeatable and must not assume a hard-coded `cms_` prefix.

### Technical reference

#### Bootstrap and lifecycle

Every PHP file starts with `declare(strict_types=1)` and an `ABSPATH` guard. A plugin bootstrap normally:

1. declares the CMS plugin header;
2. defines version, path, and optional URL constants;
3. requires the plugin classes;
4. creates the singleton or equivalent bootstrap object.

The runtime emits `cms_init`, plugin-specific hooks, `cms_admin_menu`, `plugin_loaded`, and `plugins_loaded` through `CMS\Hooks`. A plugin should register its own hooks from `cms_init` or its constructor and avoid work at file load time except safe definitions and requires.

#### Core hooks used by plugins

| Hook | Type | Use |
|---|---|---|
| `cms_init` | action | initialize runtime services and idempotent migrations |
| `cms_admin_menu` | action | register admin menus and submenus |
| `head` | action | add approved head-level output or assets |
| `after_header` | action | add early frontend content |
| `before_footer` | action | add footer-area output (runs once per request, before `footer.php`) |
| `body_end` | action | add scripts or modals through the asset policy (runs once per request, before `</body>`) |
| `plugin_loaded` | action | react to a plugin that loaded successfully |
| `plugins_loaded` | action | run work that requires all active plugins |
| `member_menu_items` | filter | add a member navigation item |
| `member_dashboard_widgets` | filter | register a member dashboard widget |
| `cms_sitemap_entries` | filter | add public plugin URLs to `plugins.xml` of the sitemap bundle |
| `search_results` | filter | add plugin hits to the site search (`/search`) and `SearchService::searchAll()` |
| `cms_cli_commands` | filter | add console commands `<namespace>:<action>` (since 4.3.0, see below) |

The canonical hook names and signatures are maintained in the Core hook documentation. Do not invent a second hook bus.

#### Sitemap, search and SEO metadata for public plugin pages

- **Sitemap:** `cms_sitemap_entries` receives an array and returns it with additional entries `['url' => 'path/relative/to/SITE_URL', 'lastmod' => '2026-09-29 12:00:00', 'changefreq' => 'daily', 'priority' => 0.6]`. Absolute URLs are accepted for the site's own host only; foreign hosts and duplicates are dropped. The core writes the entries to `plugins.xml` (daily via `cms_cron_daily` or *SEO → Sitemap & robots.txt*). List only indexable pages (no filter, search or sort variants).
- **Search:** `search_results($results, $query, $limit, $context = [])` appends hits with at least `title` and `url` (own host or path relative to `SITE_URL`) plus optional `excerpt`, `_type` (search scope, e.g. `messagecenter`), `_type_label` and `date` (publication or modification date, used by *newest first*). The core computes relevance from title and excerpt and sorts plugin hits together with pages and posts (`?sort=relevance` or `?sort=date`), so return only hits that contain every search word. `$context` contains `type`, `locale` and `source`; the search page only asks plugins when no core scope (`pages`, `posts`, …) is selected, and `?type=<_type>` shows only that plugin's hits. Split the query into words and match all of them against the plugin tables with prepared statements.
- **Meta tags:** set title, description, canonical and robots of plugin pages per request with `\CMS\Services\SEOService::getInstance()->setRequestMeta([...])` (keys `title`, `description`, `canonical_url`, `robots_index`, `robots_follow`, `og_type`, `schema_type`). `SeoAnalysisService::resolveMetaTitle()` applies the title format from the SEO settings.

#### Admin menu and routing contract

Use `add_menu_page()` for a top-level menu and `add_submenu_page()` for child pages. Both helpers store capability, title, slug, callback, and menu relationships in the central registry. The admin router resolves:

- `/admin/plugins/:plugin/:page` for registered plugin pages;
- `/admin/plugins/:plugin` for the plugin's main page (top-level callback, otherwise its first submenu); `?page=<subpage>` selects a registered subpage;
- the plugin callback or a compatibility fallback (since 4.3.6 a plugin can provide a page without a menu entry through the filter `cms_plugin_admin_page_fallback`, arguments `null, $plugin, $page`, return `['title' => …, 'callback' => callable]`; the former built-in fallbacks for the M365 plugins are gone);
- normal and AJAX output paths;
- the central shell when the callback does not provide a complete layout.

Admin callbacks should render content only. They should use `renderAdminLayoutStart()` and `renderAdminLayoutEnd()` only when the compatibility path requires it, because the router already supplies the current shell for ordinary plugin callbacks.

Sidebar presentation: the registration contract above is unchanged, the hook `cms_admin_menu`, the signatures of `add_menu_page()` / `add_submenu_page()` and the call order stay the same, so existing plugins need no changes. The admin menu (`CMS\Services\AdminMenu\AdminMenuService`) only reads `get_registered_admin_menus()` and places the entries the same way in every sidebar profile:

- a menu without submenus becomes a plain link in the collapsed sidebar section "Aktive Plugins" (active plugins) at the end of the sidebar, sorted alphabetically by title;
- a menu with submenus becomes a group of its own in that section; "Übersicht" is prepended when the top-level slug is not registered as a submenu itself;
- other places can only be set by an administrator in a custom layout; `cms_admin_menu_set_preferred_parent()` and the filter `cms_admin_menu_preferred_parents` remain for compatibility but no longer affect placement.
- icon (6th argument of `add_menu_page()`): a Tabler class (`ti-…`), inline `<svg>` up to 20,000 characters, a `data:image/…;base64` URI, a same-origin path/URL or text/emoji of at most 4 characters; anything else falls back to the neutral default icon (`puzzle`);
- the per-site plugin assignment only filters the display. A menu is mapped to its plugin via the file of its (sub)menu callbacks under `CMS/plugins/<slug>/` (fallback: `menu_slug` equals the plugin slug or starts with `<slug>-`). Pages stay reachable; opening one in a site the plugin is not assigned to shows an info banner.

#### Unified admin design

The admin router loads `assets/css/admin-plugins.css` after the plugin stylesheets on every plugin page. It styles the shared building blocks inside `.cms-plugin-admin-content` in the flat 365CMS core look: `.admin-page-header` (title as `<h1>`, exactly one per page, with cards starting at `<h2>`; description, `.header-actions`), `.dashboard-grid` with `.stat-card` (`.stat-number`, `.stat-label`), `.admin-card` with `*-panel-header`, info/note/action cards (`*-info-card`, `*-note-card`, `*-action-card` with `__eyebrow`, `__value`, `__title`, `__text`), left sub-navigation, `.users-table` and empty states. Use these classes instead of plugin-specific card, hero or emoji styling; decorative icon tiles are hidden. Icon-only buttons use Tabler icons (`<i class="ti ti-pencil" aria-hidden="true"></i>`) plus a `title`. The top-level menu title follows the pattern `<family> | <name>`: `365CMS | …` for the public plugins (e.g. `365CMS | Kontakt`), `M365 | …` for the M365 plugins by PhinIT and `PHINIT | …` for the other PhinIT plugins. The core sorts plugin menus alphabetically in the section **"Aktive Plugins"**, so each family stays together; submenus and page titles keep the plain feature name.

For path routes (`/admin/plugins/:plugin/:page`) the router sets `$_GET['page']` to the requested page before calling the callback, so dispatchers and the active sidebar entry can rely on it. Pass the active page slug to `renderAdminLayoutStart()`.

#### Plugin layout contract

Every plugin admin page uses the same two-level structure inside `.cms-plugin-admin-content`:

```text
.cms-plugin-layout
├── .cms-plugin-header            name (h1), version/status badge, one-line description | 3–4 KPI cards
└── .cms-plugin-workspace         grid: 240px minmax(0, 1fr), gap 1.5rem; one column below 992px
    ├── .cms-plugin-sidebar       plugin menu, first item "Übersicht", aria-current="page", Tabler icons, optional badges
    └── .cms-plugin-main          content: overview (dashboard) or subpage (header → toolbar/filter → content)
```

- **Header:** from 992px name left and KPI cards (`.cms-plugin-kpi`, at most four) right in one row; on smaller screens the cards wrap below the title.
- **Plugin menu:** lists every subpage; tabs of a subpage (`?tab=`) belong in this menu as items (optionally under a group heading), not as a second tab bar inside the content. Below 992px the menu becomes a wrapping bar above the content.
- **Overview:** quick actions, status/system check (API connection, cron/sync, configuration, tables …) and recent activity as a compact list.
- **Rendering:** the router loads `admin/partials/plugin-workspace.php` before the plugin callback. `cms_plugin_workspace_open([...])` (keys `plugin`, `title`, `icon`, `version`, `status`, `description`, `stats`, `nav`) prints header, grid, menu and opens the content column, `cms_plugin_workspace_close()` closes it, `cms_plugin_dashboard(['actions' => …, 'checks' => …, 'activity' => …])` renders the overview. The active menu item is derived from `?view=`, the path `/admin/plugins/<plugin>/<subpage>` and `$_GET['page']` unless an item sets `active`. Check `function_exists('cms_plugin_workspace_open')` to stay compatible with older cores.
- **Layout contract version (4.1.0 documentation):** `admin/partials/plugin-workspace.php` defines `CMS_PLUGIN_WORKSPACE_VERSION` (currently `'1.0.0'`). A plugin that must also run on older cores checks `defined('CMS_PLUGIN_WORKSPACE_VERSION') && function_exists('cms_plugin_workspace_open')` and otherwise renders its own wrapper. The partial also provides the helpers `cms_plugin_workspace_header()`, `cms_plugin_workspace_sidebar()`, `cms_plugin_workspace_close()` and `cms_plugin_dashboard()`; all output is CSP-safe (no inline styles, scripts or event handlers) and only `/`, `#`, `?` and `http(s)` link targets are accepted.
- **Short address:** `/admin/plugins/<plugin>` opens the plugin's main page (top-level callback, otherwise the first submenu); subpages live at `/admin/plugins/<plugin>/<page>`, and the active subpage is resolved from `?view=`, the path and `$_GET['page']` in that order.
- **Styling:** `admin-plugins.css` (classes `.cms-plugin-header`, `__info`, `__stats`, `.cms-plugin-workspace`, `.cms-plugin-sidebar`, `.cms-plugin-main`, `.cms-plugin-panel`, `.cms-plugin-actions`, `.cms-plugin-checks`, `.cms-plugin-activity`) uses the `--cms-*`/`--tblr-*` tokens only, a corner radius of at most 2px, and follows the Tabler dark theme (`data-bs-theme="dark"`). The markup contains no inline styles, inline scripts or event handlers.

#### Changes for plugins in 4.1.0

- **Content status `pending` ("Zur Prüfung").** Posts and pages gain the status `pending` (four-eyes review, [REVIEW.md](../admin/pages-posts/REVIEW.md)). It is never public; queries for `status = 'published'` stay correct. Plugins that keep their own status lists should treat `pending` as "not public". Use `CMS\Services\Content\ContentStatus` instead of string literals.
- **New hooks:** `cms_content_submitted`, `cms_content_approved`, `cms_content_returned`, `cms_content_status_changed`, `cms_content_expired`, `cms_content_review_due`, `cms_reusable_block_saved|deleted|changed`, `cms_media_derivative_created`, `cms_backup_created`, `cms_backup_offsite_uploaded|failed`, `cms_payment_succeeded|failed`, `cms_subscription_renewed|ended`, `cms_invoice_created`, `cms_sso_login`, `cms_sso_user_provisioned`, `cms_password_changed`; filters `cms_password_policy`, `cms_mfa_enforcement_required`, `cms_webhook_event`, signatures in [HOOKS-REFERENCE.md](../core/HOOKS-REFERENCE.md).
- **Media usage.** Plugins that store media references register an extractor on the action `cms_register_media_reference_extractors` (`$index->register(new MyExtractor())`, interface `CMS\Services\Media\MediaReferenceExtractor`) so the library shows "used in …" and warns before deleting.
- **Webhooks.** Custom events: filter `cms_webhook_event` (`['area.action' => 'Label']`) plus `WebhookService::getInstance()->dispatch('area.action', [...])` ([WEBHOOKS.md](../admin/system-settings/WEBHOOKS.md)).
- **Capabilities.** New: `security.sso`, `posts.publish`, `pages.publish`, `blocks.reusable`, `backups.offsite`, `payments.manage`, `invoices.view`, `webhooks.manage`, `api.manage` (4.4.0) ([RBAC.md](../admin/users-groups/RBAC.md)).
- **Markup.** Images in content may be wrapped in `<picture>` (`display: contents`); selectors like `figure > img` no longer match.

#### Changes for plugins in 4.2.x

- **Community module (4.2.0):** events `cms_community_*` (after commit, IDs and status values only), filter `cms_community_can` (may only deny or tighten), `cms_community_spam_check`, `cms_community_render_post`, `cms_community_notification_types`; capabilities `community.*`.
- **Roles:** `cms_role_renamed` and `cms_role_deleted`; `user_role_changed` now also fires from user management, bulk actions and role management (argument `$source`).
- **Isolated consumers:** `Hooks::doActionIsolated()` runs every callback separately; role hooks (since 4.2.2) and `cms_cron_hourly`/`cms_cron_daily` (since 4.2.15) use it, so a throwing listener no longer stops the others.
- **Captcha:** `cms_captcha_field($context, $provider)` plus `CaptchaService::instance()->verify($_POST, $context)` for plugin forms; own providers via `cms_captcha_providers`.
- **No `admin_ajax_*` hooks:** the core never fires them; register AJAX endpoints through `register_routes` or the plugin admin page.
- **Member uploads:** `/api/upload` counts against a per-member quota since 4.2.6 (`CMS_MEMBER_UPLOAD_QUOTA_MB`, default 200 MB).

#### Console commands (since 4.3.0)

Plugins add commands to `php CMS/cli.php` through the filter `cms_cli_commands`. It starts with an empty array and receives the existing commands as second argument (read-only). Register it at file load or from `cms_init`; both run in console mode.

```php
namespace MyPlugin\Cli;

final class SyncCommand extends \CMS\Cli\AbstractCommand
{
    public function description(): string
    {
        return 'Synchronise products of a shop';
    }

    public function arguments(): array
    {
        return ['shop' => ['required' => true, 'description' => 'shop slug']];
    }

    public function options(): array
    {
        return ['dry-run' => ['description' => 'count only']];
    }

    public function writes(): bool
    {
        return true;
    }

    public function auditCategory(): string
    {
        return 'plugin';
    }

    public function execute(\CMS\Cli\Input $input, \CMS\Cli\Output $output): \CMS\Ops\RunResult
    {
        $output->progress('Synchronising …');
        $count = MyShopSync::run((string) $input->argument(0), $input->flag('dry-run'));

        return \CMS\Ops\RunResult::ok('Products synchronised.', ['items' => $count]);
    }
}

\CMS\Hooks::addFilter('cms_cli_commands', static function (array $commands): array {
    $commands['shop:sync'] = new SyncCommand();

    return $commands;
});
```

- Names are `<namespace>:<action>` (lower case, digits, hyphen, at most 64 characters) in the plugin's own namespace. Core namespaces (`alerts`, `backup`, `cache`, `check`, `cli`, `community`, `core`, `cron`, `diagnose`, `help`, `maintenance`, `media` (seit 4.3.6), `queue`, `retention`, `schema`, `search`, `sitemap`, `status`, `system`, `update`, `user`, `webhooks`) are reserved; such entries, invalid names and values that do not implement `CMS\Cli\Command` are dropped with a notice on STDERR and in the log channel `cli`. Since 4.3.2 the same applies to commands whose `preflightProfile()` returns an unknown profile (allowed: `null`, `status`, `general`, `update`, `schema`, `backup`) or throws.
- The console only asks the filter when the first word could be a plugin command (and for `help plugins`); core commands run without it. `--no-plugins` turns plugin commands off (exit 4, `plugins_disabled`).
- The core frame applies: required arguments and options, confirmation for `destructive()`, preflight, exactly one audit entry `cli.shop:sync`, exit codes and redaction. Never take passwords as arguments; use `\CMS\Cli\SecretInput::read()` with `--password-stdin` style options. Details: [CLI.md](../core/CLI.md#erweiterung-durch-plugins).

#### Alerts from plugins (since 4.3.0)

Plugins raise alerts through the core alert service. They first announce their alert types with the filter `cms_alert_types`; the alert service accepts only announced types that are switched on, and only under the plugin's own source `plugin:<slug>`.

```php
\CMS\Hooks::addFilter('cms_alert_types', static function (array $types): array {
    $types[] = [
        'key' => 'plugin:my-shop:sync',            // plugin:<slug>:<type>
        'label' => 'Shop synchronisation',         // required, at most 80 characters
        'description' => 'ERP synchronisation is late',
        'severity' => 'warning',                   // default severity
        'thresholds' => [                          // optional, at most five
            'max_age' => ['label' => 'Maximum age', 'unit' => 'min', 'default' => 60, 'min' => 5, 'max' => 1440],
        ],
    ];

    return $types;
});

$alerts = \CMS\Services\Alerts\AlertService::instance();
if ($alerts->available()) {
    $maxAge = $alerts->threshold('plugin:my-shop:sync', 'max_age') ?? 60;
    if ($minutesSinceSync > $maxAge) {
        $alerts->raise(new \CMS\Services\Alerts\Alert('plugin:my-shop:sync', 'plugin:my-shop', 'warning', 'Shop sync is late', "No sync for {$minutesSinceSync} min."));
    } else {
        $alerts->resolve('plugin:my-shop:sync', 'Sync is running again.');
    }
}
```

- *Website-Zustand → Alarme* shows the types per plugin with on/off, severity and thresholds; the values are stored under `alerts.plugin.<slug>.<type>.*`. The severity set there replaces the one passed to `raise()`. `threshold()` returns the configured value within the type's limits, otherwise the default; `null` for unknown types or thresholds.
- A key may carry a suffix after the type (`plugin:my-shop:sync:eu`); settings apply to the type. Thresholds are integers from 0 to 10 000 000 with `min` ≤ `default` ≤ `max`. Invalid entries are dropped and noted in the log channel `alerts`; at most 100 types are accepted.
- `raise()` rejects (`AlertOutcome::Rejected`) core keys under a plugin source, unknown or switched-off types and types under another plugin's source, and since 4.3.2 new keys while `alert_state` holds 1,000 rows (log reason `state_full`); keep suffixes after the type bounded. When the plugin is deactivated or deleted, its open alerts are resolved, since 4.3.2 also when the CMS deactivates it on load (missing bootstrap file, load error); its settings stay for a later activation.

#### Content Security Policy

In production the CSP is enforced with request nonces and Trusted Types. Inline `<script>` blocks without a nonce and inline event handlers (`onclick`, `onchange`, `onsubmit`) do not run. Put JavaScript in plugin files and wire it through `data-*` attributes; for simple confirmations use the core attribute `data-cms-confirm="…"`. Unavoidable inline `<style>`/`<script>` blocks must carry `\CMS\Security::instance()->nonceAttr()`.

#### Localized public routes

`includes/functions/plugin-public-i18n.php` provides `cms_plugin_public_language()`, `cms_plugin_public_content_locale()`, `cms_plugin_public_path_without_lang()`, `cms_plugin_public_localized_path()` and related helpers for `/en/…` routes. Plugins must not depend on a shared folder outside their own directory.

#### Example: protected settings page

```php
public function renderSettingsPage(): void
{
    $security = \CMS\Security::instance();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!$security->verifyPersistentToken(
            (string) ($_POST['csrf_token'] ?? ''),
            'my_plugin_settings'
        )) {
            $this->addError('Security validation failed.');
        } elseif (!\CMS\Auth::instance()->hasCapability('manage_settings')) {
            $this->addError('Permission denied.');
        } else {
            $value = sanitize_text_field((string) ($_POST['my_setting'] ?? ''));
            \CMS\Services\SettingsService::getInstance()->set('my_plugin', 'setting', $value);
            $this->redirectWithNotice('Saved.');
        }
    }

    $csrfToken = $security->generateToken('my_plugin_settings');
    include MY_PLUGIN_PATH . 'admin/page.php';
}
```

`generateToken()` creates the token (1 h, up to 20 per action); `verifyToken()` consumes it once, `verifyPersistentToken()` checks without consuming (useful for AJAX forms that submit several times). Never rely on hidden fields alone; authorization and CSRF are both server-side checks.

#### Member integration

Register member navigation through `member_menu_items` and widgets through `member_dashboard_widgets`. Member routes are resolved by `MemberController`, which enforces authentication, private cache headers, plugin slug normalization, and template overrides. A plugin must not expose a member page as a public route accidentally.

Use the plugin dashboard registry when the plugin needs structured member tabs or settings. Restrict user data by the current member ID, escape output, and use a plugin-specific capability for privileged operations.

#### Persistence and SQL

Use `\CMS\Database::instance()` and its prepared statement API:

```php
$db = \CMS\Database::instance();
$prefix = $db->getPrefix();
$statement = $db->prepare(
    "SELECT id, status FROM {$prefix}my_plugin_items WHERE user_id = ?"
);
$statement->execute([$userId]);
$rows = $statement->fetchAll() ?: [];
```

Only trusted, internally generated identifiers may appear in interpolated SQL. Values always use bindings. Use `getPrefix()` rather than hard-coded table names, add indexes for `user_id` and status fields, and use an explicit schema version for migrations.

#### English texts (since 4.5.0)

The columns `title_en`, `slug_en`, `content_en` and `excerpt_en` of `posts`, `pages` and `content_entries` will be removed in 5.0.0. Use the core helpers instead of naming the columns:

```php
use CMS\Services\Content\Translation\EnglishTextReader;
use CMS\Services\Content\Translation\EnglishTextWriter;
use CMS\Services\ContentLocalizationService;

// List in the language of the page
$localization = ContentLocalizationService::getInstance();
$rows = $db->get_results(
    'SELECT p.id, ' . EnglishTextReader::columns('post', 'p', ['title', 'slug', 'excerpt'])
    . " FROM {$prefix}posts p WHERE " . cms_post_publication_where('p')
    . ' AND ' . $localization->buildPostAvailabilitySql('p', $locale)
);
$posts = array_map(static fn (object $row): array => $localization->localizePost((array) $row, $locale), $rows);

// Single texts and lookup by German or English slug or title
$text = EnglishTextReader::find('page', $id, ['title', 'content'])['english'] ?? null;
$match = EnglishTextReader::match('post', 'slug', 'first-post', ['status'])[0] ?? null;

// Write; the mirror in content_translations follows immediately
$id = EnglishTextWriter::insert('post', ['title' => 'Hallo', 'slug' => 'hallo', 'status' => 'draft'], ['title' => 'Hello', 'slug' => 'hello']);
EnglishTextWriter::update('post', $id, ['excerpt' => 'Short text']);
```

Permissions, sanitizing, unique slugs, revisions and the save hooks remain the task of the caller. In translated lists of further languages call `$localization->primeTranslations('post', $ids, $locale)` first, so that they are loaded in one query.

365CMS reports queries of plugins and themes that name these columns: one line per location and day in the log channel `schema.deprecated` and an overview under `/admin/diagnose` (up to 200 locations, removed after 30 days without access), both without query text and values. The location is the line that calls `CMS\Database`. Not detected: `SELECT *`, queries through `Database::getPdo()` or `Database::getConnection()`, and column names in upper case. Search the code for `_en` as well.

#### Content access rules (since 4.6.1)

An access rule can lock the text of posts, pages and custom entries. Plugins that read this text themselves pass their rows through the core helpers, in the same function and with `id` among the columns:

```php
$rows = $db->fetchAll("SELECT p.id, p.title, p.content FROM {$prefix}posts p WHERE " . cms_content_access_list_sql('p'));
$rows = cms_content_access_rows($rows);
```

`PageManager::getPage()`, `getPageBySlug()` and `EnglishTextReader::find()` already leave out locked text. Searches in the text add `cms_content_access_sql()`. As soon as a rule exists, 365CMS reports queries without these helpers under `/admin/access-rules` and in the log channel `content.access`. Not detected: pages nobody visits, queries through `Database::getPdo()` or `Database::getConnection()`, and copies of the text in tables, files or caches of the plugin. Details: [CONTENT-ACCESS.md](../core/CONTENT-ACCESS.md#themes-und-plugins).

Since 4.6.2, `cms_memberships()` returns the plans and groups of an account with start and end, and `cms_trial_offer($plan)` tells whether the visitor may try a plan for free. Both are for display; `cms_content_access()` decides who may read.

#### REST, AJAX, and routes

Expose an endpoint only when the feature requires it. Use the core router or the established CMS endpoint registration, restrict methods, require authentication for member data, require a capability for admin data, and validate CSRF for browser state changes. Return explicit JSON errors with appropriate status codes. Never use an unrestricted public permission callback for private plugin data.

#### Assets and templates

Use plugin-specific CSS and JavaScript files. Register or enqueue them through the current CMS asset loader so cache versions and CSP rules remain consistent. Keep JavaScript external and use `data-*` configuration rather than inline scripts. Resolve template paths from the plugin directory and provide theme overrides only through the documented template-loader contract.

#### Security and error handling

- guard every direct PHP entry point;
- sanitize text, email, URL, and HTML according to the input type;
- escape text, attributes, URLs, and allowed HTML at output;
- verify capability and CSRF before every write;
- use rate limiting for public or expensive endpoints;
- do not log secrets, tokens, raw credentials, or unnecessary personal data;
- return explicit errors rather than silent success fallbacks;
- keep optional integrations fail-closed when their dependency is disabled.

#### Test and release gate

Before release, run syntax checks and the existing project test or quality commands, test activation/deactivation and missing-file behavior, exercise admin and member authorization, test invalid input and CSRF rejection, inspect database migrations on an empty and an existing installation, verify asset loading and CSP compatibility, and update the plugin's documentation, changelog, and version metadata.

## Deutsch

### Anwenderleitfaden

365CMS-Plugins sind eigenständige Funktionspakete. Sie laufen unter `CMS/plugins/<slug>/`, registrieren Verhalten über das CMS-Hook-System, stellen nur die benötigten Seiten und Daten bereit und kapseln ihre Darstellungs-Assets mit eigenen Präfixen.

#### Empfohlene Plugin-Struktur

```text
CMS/plugins/my-plugin/
├── my-plugin.php
├── includes/
│   ├── class-plugin.php
│   ├── class-admin.php
│   └── class-member.php
├── admin/
│   └── page.php
├── templates/
│   ├── frontend.php
│   └── member-widget.php
└── assets/
    ├── css/my-plugin.css
    └── js/my-plugin.js
```

Halten Sie die Bootstrap-Datei klein. Laden Sie Klassen aus dem Plugin-Ordner, verwenden Sie einen klaren Runtime-Einstieg und registrieren Sie Hooks dort. Kopieren Sie keine Core-Klassen und prüfen Sie vor einer Abhängigkeit, ob das andere Plugin aktiv ist.

#### Sichtbare Integration

Über `/admin/plugins` wird das Plugin aktiviert oder deaktiviert. Eine Plugin-Adminseite liegt nach der Registrierung eines Hauptmenüs und optionaler Untermenüs unter `/admin/plugins/<plugin>/<page>`. In der Admin-Sidebar erscheint jedes Plugin-Hauptmenü im letzten Abschnitt **„Aktive Plugins“** (standardmäßig eingeklappt, alphabetisch; Regeln siehe unten), registrierte Untermenüs eingerückt darunter; eine Einsortierung zwischen Core-Menüpunkten legt nur ein Administrator in einem eigenen Layout fest. Seit 4.0.0 legt *Einstellungen › Plugins › Plugin-Zuweisung* je Site fest, in welcher Administration die Menüeinträge eines Plugins erscheinen (Standard: alle Sites; siehe [../admin/plugins/PLUGINS.md](../admin/plugins/PLUGINS.md#plugin-zuweisung)). Member-Funktionen werden über einen berechtigungsgeprüften Menüeintrag oder ein Dashboard-Widget angeboten und verlangen einen angemeldeten Member.

Verwenden Sie Templates für HTML, die zentrale Admin-Shell für Adminseiten und Plugin-Präfixe wie `.my-plugin-card` für CSS. Generische Klassen wie `.card` für Plugin-Styles, Inline-Styles, Inline-Scripts und ungeescapte Request-Werte sind unzulässig.

#### Sicherer Formularablauf

1. Ein persistentes, aktionsbezogenes CSRF-Token ausgeben.
2. Zustandsänderungen ausschließlich per POST akzeptieren.
3. Serverseitig Anmeldung, Capability, Token und normalisierte Eingaben prüfen.
4. Über Service oder Repository speichern und expliziten Erfolg oder Fehler liefern.
5. Nach erfolgreichem Admin-POST weiterleiten und eine Flash-Meldung ausgeben.

#### Datenbank und Migrationen

Plugin-Tabellen idempotent mit `InnoDB`, `utf8mb4` und dem Runtime-Datenbankpräfix anlegen. Für häufige Filter werden Indizes angelegt. Strukturwerte liegen als JSON in `TEXT` oder `LONGTEXT`; Kodierungsfehler werden explizit behandelt. Migrationen sind wiederholbar und verwenden niemals ein fest codiertes `cms_`-Präfix.

### Technische Referenz

#### Bootstrap und Lebenszyklus

Jede PHP-Datei beginnt mit `declare(strict_types=1)` und einem `ABSPATH`-Guard. Ein Plugin-Bootstrap:

1. definiert den CMS-Plugin-Header;
2. definiert Versions-, Pfad- und optionale URL-Konstanten;
3. lädt die Plugin-Klassen;
4. erzeugt Singleton oder gleichwertigen Bootstrap.

Die Runtime löst `cms_init`, Plugin-Hooks, `cms_admin_menu`, `plugin_loaded` und `plugins_loaded` über `CMS\Hooks` aus. Plugins registrieren eigene Hooks aus `cms_init` oder dem Konstruktor und vermeiden Logik beim Dateiladen, außer sicheren Definitionen und `require`s.

#### Core-Hooks für Plugins

| Hook | Typ | Verwendung |
|---|---|---|
| `cms_init` | Action | Runtime-Services und idempotente Migrationen initialisieren |
| `cms_admin_menu` | Action | Admin-Menüs und Untermenüs registrieren |
| `head` | Action | freigegebene Head-Ausgaben oder Assets ergänzen |
| `after_header` | Action | frühen Frontend-Inhalt ergänzen |
| `before_footer` | Action | Ausgaben im Footer-Bereich ergänzen (einmal pro Request, vor `footer.php`) |
| `body_end` | Action | Scripts oder Modals über die Asset-Regeln ergänzen (einmal pro Request, vor `</body>`) |
| `plugin_loaded` | Action | auf erfolgreich geladenes Plugin reagieren |
| `plugins_loaded` | Action | von allen aktiven Plugins abhängige Logik ausführen |
| `member_menu_items` | Filter | Member-Navigation erweitern |
| `member_dashboard_widgets` | Filter | Member-Dashboard-Widget registrieren |
| `cms_sitemap_entries` | Filter | öffentliche Plugin-URLs in `plugins.xml` des Sitemap-Bundles aufnehmen |
| `search_results` | Filter | Plugin-Treffer in der Seitensuche (`/search`) und in `SearchService::searchAll()` ergänzen |
| `cms_cli_commands` | Filter | Konsolenbefehle `<namensraum>:<aktion>` ergänzen (seit 4.3.0, siehe unten) |

Die kanonischen Hook-Namen und Signaturen stehen in der Core-Hook-Dokumentation. Es wird kein zweiter Hook-Bus eingeführt.

#### Sitemap, Suche und SEO-Metadaten für öffentliche Plugin-Seiten

- **Sitemap:** `cms_sitemap_entries` erhält ein Array und gibt es um Einträge `['url' => 'pfad/relativ/zu/SITE_URL', 'lastmod' => '2026-09-29 12:00:00', 'changefreq' => 'daily', 'priority' => 0.6]` ergänzt zurück. Absolute URLs sind nur für die eigene Domain erlaubt; fremde Hosts und Duplikate werden verworfen. Der Core schreibt die Einträge in `plugins.xml` (täglich über `cms_cron_daily` oder unter *SEO → Sitemap & robots.txt*). Nur indexierbare Seiten melden, keine Filter-, Such- oder Sortiervarianten.
- **Suche:** `search_results($results, $query, $limit, $context = [])` hängt Treffer mit mindestens `title` und `url` (eigene Domain oder Pfad relativ zu `SITE_URL`) an, optional `excerpt`, `_type` (Such-Scope, z. B. `messagecenter`), `_type_label` und `date` (Veröffentlichungs- oder Änderungsdatum für „Neueste zuerst“). Die Relevanz berechnet der Core aus Titel und Auszug und sortiert Plugin-Treffer gemeinsam mit Seiten und Beiträgen (`?sort=relevance` bzw. `?sort=date`); Plugins liefern deshalb nur Treffer, die alle Suchwörter enthalten. `$context` enthält `type`, `locale` und `source`; die Suchseite fragt Plugins nur, wenn kein Core-Scope (`pages`, `posts`, …) gewählt ist, und `?type=<_type>` zeigt nur die Treffer dieses Plugins. Den Suchbegriff in Wörter zerlegen und alle Wörter per Prepared Statement gegen die Plugin-Tabellen prüfen.
- **Meta-Tags:** Titel, Beschreibung, Canonical und Robots von Plugin-Seiten pro Request über `\CMS\Services\SEOService::getInstance()->setRequestMeta([...])` setzen (Schlüssel `title`, `description`, `canonical_url`, `robots_index`, `robots_follow`, `og_type`, `schema_type`). `SeoAnalysisService::resolveMetaTitle()` wendet das Titelformat der SEO-Einstellungen an.

#### Admin-Menü und Routing

Für ein Hauptmenü wird `add_menu_page()`, für Unterseiten `add_submenu_page()` verwendet. Beide Helfer speichern Capability, Titel, Slug, Callback und Menübeziehungen in der zentralen Registry. Der AdminRouter löst auf:

- `/admin/plugins/:plugin/:page` für registrierte Pluginseiten;
- `/admin/plugins/:plugin` für die Hauptseite des Plugins (Hauptmenü-Callback, sonst die erste Unterseite); `?page=<unterseite>` wählt eine registrierte Unterseite;
- Plugin-Callback oder Kompatibilitätsfallback (seit 4.3.6 liefert ein Plugin eine Seite ohne Menüeintrag über den Filter `cms_plugin_admin_page_fallback`, Argumente `null, $plugin, $page`, Rückgabe `['title' => …, 'callback' => callable]`; die früher fest eingebauten Fallbacks der M365-Plugins entfallen);
- normale und AJAX-Ausgabewege;
- zentrale Shell, wenn der Callback kein vollständiges Layout liefert.

Admin-Callbacks rendern ausschließlich Inhalt. `renderAdminLayoutStart()` und `renderAdminLayoutEnd()` werden nur im Kompatibilitätspfad verwendet, weil der Router bei normalen Plugin-Callbacks bereits die aktuelle Shell bereitstellt.

Darstellung in der Seitenleiste: Der Registrierungsvertrag oben bleibt unverändert. Hook `cms_admin_menu`, Signaturen von `add_menu_page()` / `add_submenu_page()` und Aufrufreihenfolge sind dieselben, bestehende Plugins brauchen keine Anpassung. Das Admin-Menü (`CMS\Services\AdminMenu\AdminMenuService`) liest nur `get_registered_admin_menus()` und platziert die Einträge nach dem aktiven Sidebar-Profil:

- ein Menü ohne Untermenüs wird ein einfacher Link im eingeklappten Abschnitt „Aktive Plugins“ am Ende der Seitenleiste (alphabetisch nach Titel);
- ein Menü mit Untermenüs wird dort eine eigene Gruppe; „Übersicht“ wird vorangestellt, wenn der Hauptslug nicht selbst als Untermenü registriert ist;
- andere Plätze legt nur der Administrator in einem eigenen Layout fest; `cms_admin_menu_set_preferred_parent()` und der Filter `cms_admin_menu_preferred_parents` bleiben aus Kompatibilität erhalten, wirken aber nicht mehr.
- Icon (6. Parameter von `add_menu_page()`): Tabler-Klasse (`ti-…`), Inline-`<svg>` bis 20.000 Zeichen, `data:image/…;base64`-URI, Pfad/URL derselben Herkunft oder Text/Emoji mit höchstens 4 Zeichen; alles andere ergibt das neutrale Standard-Icon (`puzzle`);
- die Plugin-Zuweisung je Site filtert nur die Anzeige. Ein Menü wird seinem Plugin über die Datei seiner (Unter-)Menü-Callbacks unter `CMS/plugins/<slug>/` zugeordnet (Fallback: `menu_slug` entspricht dem Plugin-Slug oder beginnt mit `<slug>-`). Seiten bleiben erreichbar; in einer nicht zugewiesenen Site erscheint nur ein Info-Banner.

#### Einheitliches Admin-Design

Der AdminRouter lädt auf jeder Plugin-Seite `assets/css/admin-plugins.css` nach den Plugin-Stylesheets. Die Datei gestaltet die gemeinsamen Bausteine innerhalb von `.cms-plugin-admin-content` im flachen Stil der 365CMS-Kernseiten: `.admin-page-header` (Titel als `<h1>`, genau eine je Seite, Karten beginnen mit `<h2>`; Beschreibung, `.header-actions`), `.dashboard-grid` mit `.stat-card` (`.stat-number`, `.stat-label`), `.admin-card` mit `*-panel-header`, Info-/Hinweis-/Schnellzugriffskarten (`*-info-card`, `*-note-card`, `*-action-card` mit `__eyebrow`, `__value`, `__title`, `__text`), linke Unternavigation, `.users-table` und Leerzustände. Plugins verwenden diese Klassen statt eigener Karten-, Hero- oder Emoji-Gestaltung; dekorative Icon-Kacheln werden ausgeblendet. Reine Icon-Buttons nutzen Tabler-Icons (`<i class="ti ti-pencil" aria-hidden="true"></i>`) plus `title`. Der Hauptmenütitel folgt dem Schema `<Familie> | <Name>`: `365CMS | …` für die öffentlichen Plugins (z. B. `365CMS | Kontakt`), `M365 | …` für die M365-Plugins von PhinIT und `PHINIT | …` für die weiteren PhinIT-Plugins. Der Core sortiert Plugin-Menüs im Abschnitt **„Aktive Plugins“** alphabetisch, dadurch stehen die Familien zusammen; Untermenüs und Seitentitel behalten den schlichten Funktionsnamen.

Bei Pfad-Routen (`/admin/plugins/:plugin/:page`) setzt der Router vor dem Callback `$_GET['page']` auf die angeforderte Seite, sodass Dispatcher und aktive Sidebar-Markierung sich darauf verlassen können. Den aktiven Seiten-Slug an `renderAdminLayoutStart()` übergeben.

#### Plugin-Layout-Vertrag

Jede Plugin-Adminseite folgt innerhalb von `.cms-plugin-admin-content` derselben zweistufigen Struktur:

```text
.cms-plugin-layout
├── .cms-plugin-header            Name (h1), Versions-/Status-Badge, Einzeiler | 3–4 KPI-Karten
└── .cms-plugin-workspace         Grid: 240px minmax(0, 1fr), Gap 1.5rem; unter 992px einspaltig
    ├── .cms-plugin-sidebar       Plugin-Menü, erster Punkt „Übersicht“, aria-current="page", Tabler-Icons, optionale Zähler-Badges
    └── .cms-plugin-main          Inhalt: Übersicht (Dashboard) oder Unterseite (Header → Toolbar/Filter → Inhalt)
```

- **Kopfzeile:** Ab 992px stehen Name links und KPI-Karten (`.cms-plugin-kpi`, höchstens vier) rechtsbündig in einer Zeile; darunter brechen die Karten unter den Titel um.
- **Plugin-Menü:** enthält alle Unterseiten. Reiter einer Unterseite (`?tab=`) gehören als Menüpunkte hierher (optional unter einer Zwischenüberschrift), nicht als zweite Reiterleiste im Inhalt. Unter 992px wird das Menü zur umbrechenden Leiste über dem Inhalt.
- **Übersicht:** Schnellaktionen, Status-/System-Check (API-Verbindung, Cron/Sync, Konfiguration, Tabellen …) und letzte Aktivitäten als kompakte Liste.
- **Rendern:** Der Router lädt vor dem Plugin-Callback `admin/partials/plugin-workspace.php`. `cms_plugin_workspace_open([...])` (Schlüssel `plugin`, `title`, `icon`, `version`, `status`, `description`, `stats`, `nav`, optional `nav_explicit`) gibt Kopfzeile, Grid und Menü aus und öffnet die Inhaltsspalte, `cms_plugin_workspace_close()` schließt sie, `cms_plugin_dashboard(['actions' => …, 'checks' => …, 'activity' => …, 'sections' => …])` rendert die Übersicht. Den aktiven Menüpunkt ermittelt das Partial aus `?view=`, dem Pfad `/admin/plugins/<plugin>/<unterseite>` und `$_GET['page']`, sofern kein Punkt `active` setzt. Mit `function_exists('cms_plugin_workspace_open')` bleiben Plugins mit älteren Cores kompatibel.

```php
echo cms_plugin_workspace_open([
    'plugin'      => 'mein-plugin',
    'title'       => 'PHINIT | Mein Plugin',
    'icon'        => 'ti ti-puzzle',
    'version'     => MEIN_PLUGIN_VERSION,
    'status'      => ['label' => 'Aktiv', 'tone' => 'success'],
    'description' => 'Einzeiler zum Zweck des Plugins.',
    'stats'       => [['label' => 'Einträge', 'value' => 12, 'icon' => 'ti ti-list', 'url' => '/admin/plugins/mein-plugin/mein-plugin-entries']],
    'nav'         => [
        ['slug' => 'mein-plugin', 'label' => 'Übersicht', 'icon' => 'ti ti-layout-dashboard'],
        ['slug' => 'mein-plugin-entries', 'label' => 'Einträge', 'icon' => 'ti ti-list', 'badge' => 3],
        ['slug' => 'mein-plugin-settings', 'label' => 'Einstellungen', 'icon' => 'ti ti-settings'],
    ],
]);
echo cms_plugin_dashboard([
    'actions'  => [['label' => 'Neuer Eintrag', 'url' => '/admin/plugins/mein-plugin/mein-plugin-entries?action=new', 'icon' => 'ti ti-plus', 'primary' => true]],
    'checks'   => [['label' => 'API-Verbindung', 'status' => 'ok', 'value' => 'verbunden'], ['label' => 'Cron', 'status' => 'warning', 'value' => 'seit 3 Tagen nicht gelaufen']],
    'activity' => ['heading' => 'Zuletzt bearbeitet', 'items' => [['title' => 'Eintrag A', 'meta' => '14.11.2026', 'badge' => 'Entwurf', 'tone' => 'warning']]],
]);
echo cms_plugin_workspace_close();
```

- **Version des Layout-Vertrags:** `admin/partials/plugin-workspace.php` definiert `CMS_PLUGIN_WORKSPACE_VERSION` (derzeit `'1.0.0'`). Ein Plugin, das auch auf älteren Cores laufen soll, prüft `defined('CMS_PLUGIN_WORKSPACE_VERSION') && function_exists('cms_plugin_workspace_open')` und rendert sonst einen eigenen Rahmen. Das Partial stellt außerdem `cms_plugin_workspace_header()`, `cms_plugin_workspace_sidebar()`, `cms_plugin_workspace_close()` und `cms_plugin_dashboard()` bereit; die Ausgabe ist CSP-sicher (keine Inline-Styles, -Scripts oder Event-Handler), als Linkziel werden nur `/`, `#`, `?` und `http(s)` akzeptiert.
- **Kurzadresse:** `/admin/plugins/<plugin>` öffnet die Hauptseite des Plugins (Hauptmenü-Callback, sonst erstes Untermenü); Unterseiten liegen unter `/admin/plugins/<plugin>/<seite>`, die aktive Unterseite wird in der Reihenfolge `?view=`, Pfad, `$_GET['page']` bestimmt.
- **Gestaltung:** `admin-plugins.css` (Klassen `.cms-plugin-header`, `__info`, `__stats`, `.cms-plugin-workspace`, `.cms-plugin-sidebar`, `.cms-plugin-main`, `.cms-plugin-panel`, `.cms-plugin-actions`, `.cms-plugin-checks`, `.cms-plugin-activity`) nutzt ausschließlich die Tokens `--cms-*`/`--tblr-*`, höchstens 2px Kantenrundung und folgt dem Tabler-Dark-Theme (`data-bs-theme="dark"`). Das Markup enthält keine Inline-Styles, Inline-Scripts oder Event-Handler.
- **Status-Werte:** `ok`/`success`, `warning`, `error`/`danger`, `info`, `muted`; Badges und KPI-Karten nutzen dieselben Töne.

#### Änderungen für Plugins in 4.1.0

- **Inhaltsstatus `pending` („Zur Prüfung“).** Beiträge und Seiten kennen den Status `pending` (Vier-Augen-Prinzip, [REVIEW.md](../admin/pages-posts/REVIEW.md)). Er ist nie öffentlich; Abfragen auf `status = 'published'` bleiben korrekt. Plugins mit eigenen Statuslisten sollten `pending` als „nicht öffentlich“ behandeln und `CMS\Services\Content\ContentStatus` statt Zeichenketten verwenden.
- **Neue Hooks:** `cms_content_submitted`, `cms_content_approved`, `cms_content_returned`, `cms_content_status_changed`, `cms_content_expired`, `cms_content_review_due`, `cms_reusable_block_saved|deleted|changed`, `cms_media_derivative_created`, `cms_backup_created`, `cms_backup_offsite_uploaded|failed`, `cms_payment_succeeded|failed`, `cms_subscription_renewed|ended`, `cms_sso_login`, `cms_sso_user_provisioned`, `cms_password_changed`; Filter `cms_password_policy`, `cms_mfa_enforcement_required`, `cms_webhook_event`. Signaturen in [HOOKS-REFERENCE.md](../core/HOOKS-REFERENCE.md).
- **Medien-Verwendung.** Plugins, die Medienverweise speichern, melden einen Extraktor an der Action `cms_register_media_reference_extractors` an (`$index->register(new MeinExtractor())`, Schnittstelle `CMS\Services\Media\MediaReferenceExtractor`), damit die Mediathek „verwendet in …“ zeigt und vor dem Löschen warnt.
- **Webhooks.** Eigene Ereignisse: Filter `cms_webhook_event` (`['bereich.aktion' => 'Bezeichnung']`) und `WebhookService::getInstance()->dispatch('bereich.aktion', [...])` ([WEBHOOKS.md](../admin/system-settings/WEBHOOKS.md)).
- **Capabilities.** Neu: `security.sso`, `posts.publish`, `pages.publish`, `blocks.reusable`, `backups.offsite`, `payments.manage`, `invoices.view`, `webhooks.manage`, `api.manage` (4.4.0) ([RBAC.md](../admin/users-groups/RBAC.md)).
- **Markup.** Bilder in Inhalten können in `<picture>` stehen (`display: contents`); Selektoren wie `figure > img` greifen nicht mehr.

#### Änderungen für Plugins in 4.2.x

- **Community-Modul (4.2.0).** Ereignisse `cms_community_*` (nach dem Commit, nur IDs und Statuswerte), Filter `cms_community_can` (darf nur ablehnen oder verschärfen), `cms_community_spam_check`, `cms_community_render_post`, `cms_community_notification_types`; Rechte `community.*` ([HOOKS-REFERENCE.md](../core/HOOKS-REFERENCE.md#community-420), [../member/COMMUNITY.md](../member/COMMUNITY.md)).
- **Rollen.** `cms_role_renamed` und `cms_role_deleted` melden umbenannte bzw. gelöschte Rollen; `user_role_changed` kommt jetzt auch aus Benutzerverwaltung, Sammelaktion und Rollenverwaltung (Argument `$source`). Wer Rechte an Rollen-Slugs speichert, schreibt sie hier um.
- **Abgesicherte Verbraucher.** `Hooks::doActionIsolated()` (4.2.0) ruft jeden Callback einzeln abgesichert auf; so laufen die Rollen-Hooks (seit 4.2.2) und seit 4.2.15 `cms_cron_hourly` und `cms_cron_daily`: Ein werfender Listener hält die übrigen nicht mehr auf, der Cron-Lauf gilt dann aber als fehlgeschlagen.
- **Captcha.** `Security\CaptchaService` mit `cms_captcha_field($kontext, $verfahren)` und `CaptchaService::instance()->verify($_POST, $kontext)` steht auch Plugin-Formularen zur Verfügung; eigene Verfahren über `cms_captcha_providers` ([../admin/security/ANTISPAM.md](../admin/security/ANTISPAM.md)).
- **Selbstauskunft.** Eigene personenbezogene Daten gehören weiter in `dsgvo_export_data`/`cms_member_export_data` und `dsgvo_delete_data`; die Kern-Tabellen ergänzt seit 4.2.17 `UserDataExporter`.
- **Keine `admin_ajax_*`-Hooks.** Der Core löst keine Hooks dieses Musters aus (4.2.13 hat solche Registrierungen aus `cms-importer` entfernt). AJAX-Endpunkte registrieren Plugins über `register_routes` oder ihre Admin-Seite.
- **Mitglieder-Uploads.** Uploads über `/api/upload` zählen seit 4.2.6 gegen ein Kontingent je Mitglied (`CMS_MEMBER_UPLOAD_QUOTA_MB`, Standard 200 MB, `0` = unbegrenzt).

#### Konsolenbefehle (seit 4.3.0)

Plugins ergänzen `php CMS/cli.php` über den Filter `cms_cli_commands`. Er beginnt mit einem leeren Array und erhält die vorhandenen Befehle als zweites Argument (nur zum Lesen). Registriert wird er beim Laden der Plugin-Datei oder in `cms_init`; beides läuft auch im Konsolenmodus.

```php
namespace MyPlugin\Cli;

final class SyncCommand extends \CMS\Cli\AbstractCommand
{
    public function description(): string
    {
        return 'Produkte eines Shops abgleichen';
    }

    public function arguments(): array
    {
        return ['shop' => ['required' => true, 'description' => 'Kürzel des Shops']];
    }

    public function options(): array
    {
        return ['dry-run' => ['description' => 'nur zählen']];
    }

    public function writes(): bool
    {
        return true;
    }

    public function auditCategory(): string
    {
        return 'plugin';
    }

    public function execute(\CMS\Cli\Input $input, \CMS\Cli\Output $output): \CMS\Ops\RunResult
    {
        $output->progress('Gleiche ab …');
        $count = MyShopSync::run((string) $input->argument(0), $input->flag('dry-run'));

        return \CMS\Ops\RunResult::ok('Produkte abgeglichen.', ['items' => $count]);
    }
}

\CMS\Hooks::addFilter('cms_cli_commands', static function (array $commands): array {
    $commands['shop:sync'] = new SyncCommand();

    return $commands;
});
```

- Namen haben die Form `<namensraum>:<aktion>` (Kleinbuchstaben, Ziffern, Bindestrich, höchstens 64 Zeichen) im eigenen Namensraum des Plugins. Core-Namensräume (`alerts`, `backup`, `cache`, `check`, `cli`, `community`, `core`, `cron`, `diagnose`, `help`, `maintenance`, `queue`, `retention`, `schema`, `search`, `sitemap`, `status`, `system`, `update`, `user`, `webhooks`) sind reserviert. Solche Einträge, ungültige Namen und Werte ohne `CMS\Cli\Command` verwirft die Konsole mit einem Hinweis auf STDERR und im Log-Kanal `cli`. Seit 4.3.2 gilt das auch für Befehle, deren `preflightProfile()` ein unbekanntes Profil liefert (erlaubt: `null`, `status`, `general`, `update`, `schema`, `backup`) oder eine Ausnahme wirft.
- Die Konsole fragt den Filter nur ab, wenn das erste Wort ein Plugin-Befehl sein kann (und bei `help plugins`); Core-Befehle laufen ohne ihn. `--no-plugins` schaltet Plugin-Befehle ab (Exit 4, `plugins_disabled`).
- Es gilt der Rahmen des Core: Pflichtargumente und -optionen, Bestätigung bei `destructive()`, Vorprüfung, genau ein Audit-Eintrag `cli.shop:sync`, Exitcodes und Redaktion. Passwörter nie als Argument annehmen, sondern über eine Option nach dem Muster `--password-stdin` mit `\CMS\Cli\SecretInput::read()`. Einzelheiten: [CLI.md](../core/CLI.md#erweiterung-durch-plugins).
- Ausgaben nur über `$output->line()`/`progress()` und das `RunResult`. Seit 4.3.3 fängt die Konsole `echo`, `print`, `var_dump()` und angezeigte PHP-Warnungen ab, beim Laden des Plugins wie im Befehl: Sie erscheinen als Warnung „Unerwartete Ausgabe abgefangen …“ (mit `--json` zusätzlich in `data.captured_output`) und im Log-Kanal `cli`, nie auf STDOUT. Betreiber können das für Text- und Quiet-Modus mit `define('CMS_CLI_STRAY_OUTPUT', 'passthrough');` abschalten. Nicht abgefangen werden `fwrite(STDOUT)` und `php://stdout`; Code, der alle Ausgabepuffer schließt (`while (ob_get_level() > 0) ob_end_clean();`), schließt auch den der Konsole.

#### Alarme aus Plugins (seit 4.3.0)

Plugins lösen Alarme über den Alarmdienst des Core aus. Vorher melden sie ihre Alarmtypen über den Filter `cms_alert_types` an; der Alarmdienst nimmt nur angemeldete, eingeschaltete Typen an, und nur unter der eigenen Quelle `plugin:<slug>`.

```php
\CMS\Hooks::addFilter('cms_alert_types', static function (array $types): array {
    $types[] = [
        'key' => 'plugin:my-shop:sync',            // plugin:<slug>:<typ>
        'label' => 'Shop-Abgleich',                // Pflicht, höchstens 80 Zeichen
        'description' => 'Abgleich mit der Warenwirtschaft hängt',
        'severity' => 'warning',                   // Standard-Schwere
        'thresholds' => [                          // optional, höchstens fünf
            'max_age' => ['label' => 'Höchstalter', 'unit' => 'min', 'default' => 60, 'min' => 5, 'max' => 1440],
        ],
    ];

    return $types;
});

$alerts = \CMS\Services\Alerts\AlertService::instance();
if ($alerts->available()) {
    $maxAge = $alerts->threshold('plugin:my-shop:sync', 'max_age') ?? 60;
    if ($minutesSinceSync > $maxAge) {
        $alerts->raise(new \CMS\Services\Alerts\Alert('plugin:my-shop:sync', 'plugin:my-shop', 'warning', 'Shop-Abgleich hängt', "Seit {$minutesSinceSync} min kein Abgleich."));
    } else {
        $alerts->resolve('plugin:my-shop:sync', 'Abgleich läuft wieder.');
    }
}
```

- *Website-Zustand → Alarme* zeigt die Typen je Plugin mit Ein/Aus, Schwere und Schwellen; die Werte liegen unter `alerts.plugin.<slug>.<typ>.*`. Die dort eingestellte Schwere ersetzt die an `raise()` übergebene. `threshold()` liefert den eingestellten Wert in den Grenzen des Typs, sonst den Standard; `null` für unbekannte Typen oder Schwellen.
- Ein Schlüssel darf hinter dem Typ einen Zusatz tragen (`plugin:my-shop:sync:eu`); die Einstellungen gelten für den Typ. Schwellen sind ganze Zahlen von 0 bis 10 000 000 mit `min` ≤ `default` ≤ `max`. Ungültige Einträge werden verworfen und im Log-Kanal `alerts` vermerkt; angenommen werden höchstens 100 Typen.
- `raise()` lehnt Core-Schlüssel unter einer Plugin-Quelle, unbekannte oder abgeschaltete Typen und Typen unter der Quelle eines anderen Plugins ab (`AlertOutcome::Rejected`), seit 4.3.2 auch neue Schlüssel, solange `alert_state` 1 000 Zeilen hält (Grund `state_full`); Zusätze hinter dem Typ deshalb begrenzt halten. Wird das Plugin deaktiviert oder gelöscht, werden seine offenen Alarme entwarnt, seit 4.3.2 auch, wenn das CMS es beim Laden selbst deaktiviert (Startdatei fehlt, Ladefehler); seine Einstellungen bleiben für eine spätere Aktivierung.
- Seit 4.3.3 können Admins offene Alarme von Hand entwarnen (*Website-Zustand → Alarme* → „Entwarnen“, `php cli.php alerts:resolve`). Besteht der Zustand weiter, beginnt der nächste `raise()` eine neue Phase. `resolve()` liefert seit 4.3.3 `true`, wenn der Aufruf entwarnt hat (bisher ohne Rückgabewert); Code, der den Wert nicht nutzt, läuft unverändert.

#### Content Security Policy

Im Produktivbetrieb wird die CSP mit Request-Nonces und Trusted Types erzwungen. Inline-`<script>`-Blöcke ohne Nonce und Inline-Event-Handler (`onclick`, `onchange`, `onsubmit`) werden nicht ausgeführt. JavaScript gehört in Plugin-Dateien und wird über `data-*`-Attribute angebunden; für einfache Bestätigungen dient das Core-Attribut `data-cms-confirm="…"`. Unvermeidbare Inline-`<style>`/`<script>`-Blöcke erhalten `\CMS\Security::instance()->nonceAttr()`.

#### Lokalisierte öffentliche Routen

`includes/functions/plugin-public-i18n.php` stellt `cms_plugin_public_language()`, `cms_plugin_public_content_locale()`, `cms_plugin_public_path_without_lang()`, `cms_plugin_public_localized_path()` und weitere Helfer für `/en/…`-Routen bereit. Plugins hängen nicht von einem gemeinsamen Ordner außerhalb ihres eigenen Verzeichnisses ab.

#### Beispiel: geschützte Settings-Seite

```php
public function renderSettingsPage(): void
{
    $security = \CMS\Security::instance();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!$security->verifyPersistentToken(
            (string) ($_POST['csrf_token'] ?? ''),
            'my_plugin_settings'
        )) {
            $this->addError('Sicherheitsprüfung fehlgeschlagen.');
        } elseif (!\CMS\Auth::instance()->hasCapability('manage_settings')) {
            $this->addError('Keine Berechtigung.');
        } else {
            $value = sanitize_text_field((string) ($_POST['my_setting'] ?? ''));
            \CMS\Services\SettingsService::getInstance()->set('my_plugin', 'setting', $value);
            $this->redirectWithNotice('Gespeichert.');
        }
    }

    $csrfToken = $security->generateToken('my_plugin_settings');
    include MY_PLUGIN_PATH . 'admin/page.php';
}
```

`generateToken()` erzeugt das Token (1 h gültig, bis zu 20 je Aktion); `verifyToken()` entwertet es nach einmaliger Prüfung, `verifyPersistentToken()` prüft ohne Entwertung (für AJAX-Formulare mit mehreren Absendungen). Versteckte Felder allein schützen nicht; Autorisierung und CSRF werden beide serverseitig geprüft.

#### Member-Integration

Member-Navigation wird über `member_menu_items`, Widgets über `member_dashboard_widgets` registriert. `MemberController` erzwingt Authentifizierung, private Cache-Header, Plugin-Slug-Normalisierung und Template-Overrides. Eine Memberseite darf nicht unbeabsichtigt öffentlich erreichbar sein.

Für strukturierte Member-Tabs oder Einstellungen wird die Plugin-Dashboard-Registry verwendet. Benutzerdaten werden auf die aktuelle Member-ID begrenzt, Ausgaben escaped und privilegierte Aktionen mit einer pluginbezogenen Capability geschützt.

#### Persistenz und SQL

Verwenden Sie `\CMS\Database::instance()` und die Prepared-Statement-API:

```php
$db = \CMS\Database::instance();
$prefix = $db->getPrefix();
$statement = $db->prepare(
    "SELECT id, status FROM {$prefix}my_plugin_items WHERE user_id = ?"
);
$statement->execute([$userId]);
$rows = $statement->fetchAll() ?: [];
```

Nur vertrauenswürdige, intern erzeugte Bezeichner dürfen in interpoliertem SQL erscheinen. Werte werden immer gebunden. Verwenden Sie `getPrefix()` statt harter Tabellennamen, indizieren Sie `user_id` und Statusfelder und führen Sie Migrationen mit einer expliziten Schema-Version.

#### Englische Texte (seit 4.5.0)

Die Spalten `title_en`, `slug_en`, `content_en` und `excerpt_en` von `posts`, `pages` und `content_entries` entfallen mit 5.0.0. Nutzen Sie statt der Spaltennamen die Helfer des Kerns:

```php
use CMS\Services\Content\Translation\EnglishTextReader;
use CMS\Services\Content\Translation\EnglishTextWriter;
use CMS\Services\ContentLocalizationService;

// Liste in der Sprache der Seite
$localization = ContentLocalizationService::getInstance();
$rows = $db->get_results(
    'SELECT p.id, ' . EnglishTextReader::columns('post', 'p', ['title', 'slug', 'excerpt'])
    . " FROM {$prefix}posts p WHERE " . cms_post_publication_where('p')
    . ' AND ' . $localization->buildPostAvailabilitySql('p', $locale)
);
$posts = array_map(static fn (object $row): array => $localization->localizePost((array) $row, $locale), $rows);

// Einzelne Texte und Suche nach deutscher oder englischer Adresse oder Titel
$text = EnglishTextReader::find('page', $id, ['title', 'content'])['english'] ?? null;
$match = EnglishTextReader::match('post', 'slug', 'first-post', ['status'])[0] ?? null;

// Schreiben; der Spiegel in content_translations folgt sofort
$id = EnglishTextWriter::insert('post', ['title' => 'Hallo', 'slug' => 'hallo', 'status' => 'draft'], ['title' => 'Hello', 'slug' => 'hello']);
EnglishTextWriter::update('post', $id, ['excerpt' => 'Short text']);
```

Rechte, Bereinigung, eindeutige Adressen, Revisionen und die Speicher-Hooks bleiben Aufgabe des Aufrufers. Rufen Sie bei Listen in weiteren Sprachen zuerst `$localization->primeTranslations('post', $ids, $locale)` auf, dann kommen alle Fassungen aus einer Abfrage.

365CMS meldet Abfragen aus Plugins und Themes, die diese Spalten nennen: eine Zeile je Stelle und Tag im Protokollkanal `schema.deprecated` und eine Übersicht unter `/admin/diagnose` (höchstens 200 Stellen, nach 30 Tagen ohne Zugriff entfernt), beides ohne Abfragetext und Werte. Als Stelle gilt die Zeile, die `CMS\Database` aufruft. Nicht erkannt werden `SELECT *`, Abfragen über `Database::getPdo()` oder `Database::getConnection()` und groß geschriebene Spaltennamen. Durchsuchen Sie den Code deshalb zusätzlich nach `_en`.

#### Zugriffsregeln für Inhalte (seit 4.6.1)

Eine Zugriffsregel kann den Text von Beiträgen, Seiten und eigenen Einträgen sperren. Liest Ihr Plugin diesen Text selbst, geben Sie die Zeilen in derselben Funktion durch die Helfer des Kerns und lesen `id` mit:

```php
$rows = $db->fetchAll("SELECT p.id, p.title, p.content FROM {$prefix}posts p WHERE " . cms_content_access_list_sql('p'));
$rows = cms_content_access_rows($rows);
```

`PageManager::getPage()`, `getPageBySlug()` und `EnglishTextReader::find()` lassen gesperrten Text schon weg. Suchen im Text ergänzen `cms_content_access_sql()`. Sobald es eine Regel gibt, meldet 365CMS Abfragen ohne diese Helfer unter `/admin/access-rules` und im Protokollkanal `content.access`. Nicht erkannt werden Seiten, die niemand aufruft, Abfragen über `Database::getPdo()` oder `Database::getConnection()` und Kopien des Textes in Tabellen, Dateien oder Zwischenspeichern des Plugins. Einzelheiten: [CONTENT-ACCESS.md](../core/CONTENT-ACCESS.md#themes-und-plugins).

Seit 4.6.2 liefert `cms_memberships()` Pakete und Gruppen eines Kontos mit Beginn und Ende, `cms_trial_offer($plan)` sagt, ob die Person ein Paket kostenlos testen darf. Beide sind für die Anzeige; über das Lesen entscheidet `cms_content_access()`.

#### REST, AJAX und Routen

Ein Endpoint wird nur bei fachlichem Bedarf bereitgestellt. Verwenden Sie den Core-Router oder die etablierte CMS-Registrierung, beschränken Sie Methoden, verlangen Sie Authentifizierung für Memberdaten, Capabilities für Admindaten und CSRF für browserbasierte Zustandsänderungen. JSON-Fehler enthalten klare Statuscodes. Für private Plugin-Daten wird niemals ein uneingeschränkter öffentlicher Permission-Callback verwendet.

#### Assets und Templates

Verwenden Sie pluginbezogene CSS- und JavaScript-Dateien. Binden Sie sie über den aktuellen CMS-Asset-Loader ein, damit Cache-Versionen und CSP-Regeln erhalten bleiben. JavaScript bleibt extern und erhält Konfiguration über `data-*` statt Inline-Scripts. Templatepfade werden aus dem Plugin-Ordner aufgelöst; Theme-Overrides verwenden ausschließlich den dokumentierten Template-Loader-Vertrag.

#### Sicherheit und Fehlerbehandlung

- jede direkte PHP-Datei absichern;
- Text, E-Mail, URL und HTML passend zum Eingabetyp sanitizen;
- Text, Attribute, URLs und erlaubtes HTML bei der Ausgabe escapen;
- vor jedem Schreiben Capability und CSRF prüfen;
- öffentliche oder teure Endpoints rate-limiten;
- Secrets, Tokens, Zugangsdaten und unnötige personenbezogene Daten nicht loggen;
- explizite Fehler statt stiller Erfolgs-Fallbacks zurückgeben;
- optionale Integrationen bei deaktivierter Abhängigkeit geschlossen halten.

#### Prüf- und Release-Gate

Vor dem Release Syntaxprüfungen und vorhandene Projekt-Tests beziehungsweise Quality-Gates ausführen, Aktivierung/Deaktivierung und fehlende Dateien testen, Admin- und Member-Autorisierung prüfen, ungültige Eingaben und CSRF-Ablehnung testen, Migrationen auf leerer und bestehender Installation prüfen, Asset-Laden und CSP-Kompatibilität kontrollieren und Dokumentation, Changelog und Versionsmetadaten aktualisieren.


---

## Ergänzung (Stand 2026-10-02) / Addendum

> English: plugin header fields, lifecycle callbacks, the activation security scan, WordPress-compatible helpers, custom routes, subscription gating, GDPR and cron hooks, verified against `CMS/core/PluginManager.php` and `CMS/includes/functions/`.

### Plugin-Header

Gelesen aus der Bootstrap-Datei `CMS/plugins/<slug>/<slug>.php`:

```php
<?php
/**
 * Plugin Name: Mein Plugin
 * Description: Kurzbeschreibung für /admin/plugins
 * Version:     1.0.0
 * Author:      Firma
 * Requires CMS: 3.4.00
 * Requires Plugins: anderes-plugin, drittes-plugin
 */
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }
```

`Requires Plugins` (bzw. `Requires`) listet Abhängigkeiten; fehlt ein Plugin, ist es inaktiv oder pausiert, wird die Aktivierung mit Meldung abgelehnt. Seit 4.4.6 lässt sich umgekehrt ein Plugin nicht deaktivieren oder von Hand pausieren, solange ein aktives es verlangt. `Requires CMS` (oder `requires_cms`/`min_cms_version` in `update.json`) verhindert die Aktivierung auf zu alten Core-Versionen.

### Lebenszyklus-Callbacks

Der `PluginManager` ruft nach dem Laden der Bootstrap-Datei optionale **Funktionen** auf, deren Name aus dem Slug (Bindestriche → Unterstriche) gebildet wird:

| Ereignis | Funktion | Hook danach |
|---|---|---|
| Aktivieren | `mein_plugin_activate()` | `plugin_activated` |
| Deaktivieren | `mein_plugin_deactivate()` | `plugin_deactivated` |
| Löschen | `mein_plugin_uninstall()` | `plugin_before_delete`, `plugin_deleted` |

Fehler in Callbacks werden protokolliert (Kanal `plugins`, Audit `plugin.lifecycle_error`) und brechen den Vorgang nicht ab. Tabellen in `_activate()` idempotent anlegen, in `_uninstall()` aufräumen.

### Sicherheits-Scan bei der Aktivierung

Vor dem Aktivieren prüft `PluginManager::securityScanPlugin()` die PHP-Dateien des Plugins auf Aufrufe von `eval`, `exec`, `shell_exec`, `system`, `passthru`, `popen`, `proc_open`, `pcntl_exec` und den Backtick-Operator. Seit 4.4.6 wertet der Scan PHP-Tokens aus: Kommentare, Zeichenketten, eingebettetes JavaScript, Methoden gleichen Namens und Funktionen in eigenen Namensräumen zählen nicht. Ein Treffer verhindert Aktivierung und Fortsetzen. Der Scan ist ein Hinweis, keine Sicherheitsgrenze.

### WordPress-kompatible Hilfsfunktionen

`CMS/includes/functions/wordpress-compat.php`, `escaping.php`, `admin-menu.php` u. a. stellen bereit:

- Hooks: `add_action`, `do_action`, `add_filter`, `apply_filters`, `remove_action`, `remove_filter`, `has_action`, `has_filter`
- Admin: `add_menu_page`, `add_submenu_page`, `admin_url`, `submit_button`, `check_admin_referer`, `wp_create_nonce`, `wp_verify_nonce`
- Ausgabe/Validierung: `esc_html`, `esc_attr`, `esc_url`, `esc_textarea`, `esc_js`, `wp_kses_post`, `sanitize_text_field`, `sanitize_email`, `sanitize_key`, `sanitize_title`, `absint`, `wp_unslash`
- Optionen: `get_option`, `update_option`; Daten: `wp_parse_args`, `wp_json_encode`, `maybe_serialize`
- Antworten: `wp_send_json_success`, `wp_send_json_error`, `wp_redirect`, `wp_safe_redirect`, `wp_die`
- Assets: `plugins_url`; seit 3.4.13 laden `wp_register_style/script`, `wp_enqueue_style/script`, `wp_dequeue_*` und `wp_localize_script` tatsächlich: Styles und Header-Scripts erscheinen im Hook `head` bzw. `admin_head`, Footer-Scripts (`$in_footer = true`) und alles nach `head` Eingereihte in `body_end`. Abhängigkeiten werden aufgelöst, `$ver` hängt `?ver=` an, alle Tags tragen den CSP-Nonce, `javascript:`/`data:`-URLs werden verworfen, `wp_localize_script` akzeptiert nur gültige JS-Bezeichner. Externe Hosts müssen weiterhin in der CSP erlaubt sein
- Rechte: `current_user_can()`; Datenbank: globales `$wpdb` (`CMS_WPDB_Compat`) mit `prepare`, `get_row`, `get_results`, `get_var`, `insert`, `update`, `delete`, `query`, `esc_like`

Sie erleichtern die Portierung, ersetzen aber nicht die Core-APIs (`CMS\Hooks`, `CMS\Database`, `CMS\Security`).

### Eigene öffentliche Routen

```php
\CMS\Hooks::addAction('register_routes', static function (\CMS\Router $router): void {
    $router->addRoute('GET', '/veranstaltungen', [MeinPlugin\Frontend::class, 'list']);
    $router->addRoute('GET', '/veranstaltungen/:slug', [MeinPlugin\Frontend::class, 'show']);
});
```

Ausgabe über `ThemeManager::instance()->render('page', ['page' => [...]])` oder ein eigenes Template; öffentliche POST-Formulare brauchen das Token `form_guard` (globale Router-Prüfung). Für `/en/…` die Helfer aus `plugin-public-i18n.php` nutzen.

Seit 4.3.6 kennt der Core keine Sonderwege mehr für einzelne Plugins (früher M365-Lizenzvergleich, M365-Adminseiten, PHINIT-Theme). Plugins melden ihre Ausnahmen über zwei Filter an:

- **POST ohne `form_guard`-Token** (etwa für ein Formular, das in einer zwischengespeicherten Seite eingebettet ist und seine Anfrage selbst signiert): Filter `cms_csrf_exempt_public_routes` (`Router::CSRF_EXEMPT_ROUTES_FILTER`). Jeder Eintrag nennt einen exakten Pfad und einen Prüfer; nur wenn der Prüfer genau `true` liefert, entfällt die Core-Prüfung. Unterpfade, `/`, Einträge ohne Prüfer und Prüfer mit Ausnahme zählen nicht.

```php
\CMS\Hooks::addFilter('cms_csrf_exempt_public_routes', static function (array $routes): array {
    $routes[] = [
        'path' => '/lizenzvergleich',
        'verify' => static fn (string $uri, string $method): bool => MeinPlugin\Signatur::pruefe($_POST),
    ];

    return $routes;
});
```

- **Adminseite ohne eigenen Menüeintrag**: Filter `cms_plugin_admin_page_fallback` (`AdminRouter::PLUGIN_ADMIN_FALLBACK_FILTER`, Argumente `null, $plugin, $page`) liefert `['title' => …, 'callback' => callable]`. Der reguläre Weg bleibt `add_menu_page()`/`add_submenu_page()` in `cms_admin_menu`.

### Abo-Freigaben

```php
$subs = \CMS\SubscriptionManager::instance();
if (!$subs->canAccessPlugin($userId, 'events')) { /* Upgrade-Hinweis */ }
if (!$subs->checkLimit($userId, 'events'))       { /* Limit erreicht */ }
$subs->updateUsage($userId, 'events', $neueAnzahl);
```

Details: [../admin/subscription/SUBSCRIPTION-SYSTEM.md](../admin/subscription/SUBSCRIPTION-SYSTEM.md).

### DSGVO und Cron

- `dsgvo_export_data($userId, $email)`: eigene personenbezogene Daten zur Auskunft beitragen.
- `dsgvo_delete_data($userId, $email)`: vor der endgültigen Kontolöschung eigene Daten löschen.
- `cms_cron_hourly`, `cms_cron_daily`, `cms_cron_<name>`: geplante Aufgaben (`cron.php --task=<name>`).

### Betriebssperren

Lange Aufgaben, die nicht doppelt laufen dürfen, nutzen `\CMS\Ops\JobLock::acquire($name, $ttlSekunden, $quelle)`: `null` heißt „läuft bereits“ (`JobLock::busyMessage($name, $was)` für die Meldung), eine `\CMS\Ops\JobLockException` heißt, dass die Sperrdatei nicht anlegbar ist. Seit 4.3.3 gehört dazu auch ein für alle beschreibbares Sperrverzeichnis (`reason()` = `lock_dir_insecure`); `advice()` liefert die Abhilfe für die Meldung. Die Ausnahme fangen und mit `advice()` melden, nie zu „läuft bereits“ umdeuten. Freigabe mit `release()` in `finally`.

- Eigene Namen mit dem Plugin-Präfix bilden (`a-z`, `0-9`, Bindestrich), etwa `mein-plugin-sync` oder `mein-plugin-<id>`.
- Seit 4.3.3 löscht die Regel `lock_files` der Datenaufbewahrung nur Sperrdateien, die sie als 365CMS-Sperren erkennt. Damit leere, lange unbenutzte Dateien eines Plugins mit aufgeräumt werden, den Namen beim Laden anmelden: `JobLock::registerName('mein-plugin-sync')` bzw. für Namen mit Präfix `JobLock::registerName('mein-plugin-', true)`. Nicht angemeldete Dateien bleiben liegen und erscheinen im Protokoll `retention` als fremd.
- Eine Sperre, die deutlich länger als `$ttlSekunden` gehalten wird, meldet seit 4.3.3 der Alarm `ops.lock_overdue:<name>`; die Laufzeit deshalb realistisch angeben.

### Mitglieder-Dashboard

Strukturierte Bereiche und Kacheln über `member_dashboard_init` und `PluginDashboardRegistry::register()`, vollständiges Beispiel in [../member/MEMBER-DASHBOARD.md](../member/MEMBER-DASHBOARD.md).

### Landingpage

Bausteine über den Filter `landing_page_plugins`, siehe [../admin/landing-page/LANDING-PAGE.md](../admin/landing-page/LANDING-PAGE.md).

### Weiterführend

[GUIDE.md](GUIDE.md) · [PLUGIN-MARKETPLACE.md](PLUGIN-MARKETPLACE.md) · [../core/HOOKS-REFERENCE.md](../core/HOOKS-REFERENCE.md) · [../admin/PANEL-INTEGRATION.md](../admin/PANEL-INTEGRATION.md)
