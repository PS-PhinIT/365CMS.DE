# 365CMS 4.3: Quellen

> **Abrufstand externe Quellen:** 2026-11-23 | **Lokale Evidenz geprüft:** 2026-12-08 (`main` nach `12701b8`)

## Lokale Planungsquellen

| Quelle | Aussage |
|---|---|
| [../STATUS.md](../STATUS.md) | verbindlicher offener Stand |
| [../ROADMAP-CONTENT-PLATFORM.md](../ROADMAP-CONTENT-PLATFORM.md) | A erledigt, B/C offen und sequenziert |
| [../v4.1/06-CLI-ALERTING.md](../v4.1/06-CLI-ALERTING.md) | CLI-/Alerting-Spezifikation |
| [../v4.2/ROADMAP.md](../v4.2/ROADMAP.md) | Community P1, P2/P3 und Abnahmerest |
| [../v4.2.X/CATALOG.md](../v4.2.X/CATALOG.md) | nicht nach 4.3 umzuetikettierende Patcharbeit |
| [../v4.4/README.md](../v4.4/README.md) | Folgeplanung für Custom Fields, Sprachen, Preview und Managed API |
| [../../DOC/core/STATUS.md](../../DOC/core/STATUS.md) | Laufzeitstand 4.2.0 |
| [../../DOC/core/DATABASE-SCHEMA.md](../../DOC/core/DATABASE-SCHEMA.md) | Schema-v27-Vertrag |
| [../../Changelog.md](../../Changelog.md) | ausgelieferte Funktionen und Korrekturen |
| [../audit/AUDIT-KATALOG-4.2.0.md](../audit/AUDIT-KATALOG-4.2.0.md) | AP-12 (Cron/Queues), AP-18 (`cli.php` nur CLI) als Prüfmaßstab |

## Code-Evidenz für die Spezifikationen

| Stelle | Verwendet in |
|---|---|
| `CMS/cron.php` (Update-Sperre, Exitcode 75, Token-Web-Modus) | [SPEC-CLI §1–2](SPEC-CLI.md) |
| `CMS/core/Services/CronRunnerService.php` (`.cron-run.lock`, `.cron-mail.lock`, `WEB_TIME_LIMIT_SECONDS`, `recordRunStatus()`) | [SPEC-WORKER §1, §3](SPEC-WORKER.md), [SPEC-ALERTING §3](SPEC-ALERTING.md) |
| `CMS/core/Services/SecurityAlertService.php` (Schwellen, Cooldown, `maskIpAddress()`) | [SPEC-ALERTING §1, §6](SPEC-ALERTING.md) |
| `CMS/core/Services/AdminNoticeService.php` (`registerCheck()`, `makeNotice()`) | [SPEC-ALERTING §5](SPEC-ALERTING.md) |
| `CMS/core/Services/Webhooks/WebhookService.php` (`EVENTS`, `dispatch()`, `cms_webhook_endpoint_disabled`) | [SPEC-ALERTING §1, §3, §5](SPEC-ALERTING.md) |
| `CMS/core/AuditLogger.php` (`log()` mit Sitzungsbenutzer) | [SPEC-CLI §1, §5](SPEC-CLI.md) |
| `CMS/core/Database.php` (Sitzungszeitzone = PHP-Offset) | [SPEC-ALERTING §4](SPEC-ALERTING.md) |
| `BackupService`, `DataRetentionService`, `SearchService`, `MailQueueService`, `DatabaseUpdateRunner`, `UserService`, `CacheManager`, `OpcacheWarmupService` (öffentliche Methoden) | [SPEC-CLI §4](SPEC-CLI.md) |

## Offizielle externe Quellen

### WordPress

- REST API: https://developer.wordpress.org/rest-api/
- API-Authentifizierung: https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/
- WP-CLI-Befehle: https://developer.wordpress.org/cli/commands/
- WP-Cron: https://developer.wordpress.org/plugins/cron/
- Multisite: https://developer.wordpress.org/advanced-administration/multisite/
- Block Bindings: https://developer.wordpress.org/block-editor/reference-guides/block-api/block-bindings/
- Performance: https://developer.wordpress.org/advanced-administration/performance/optimization/
- Site Health: https://wordpress.org/documentation/article/site-health-screen/

### Drupal

- Configuration Management: https://www.drupal.org/docs/administering-a-drupal-site/configuration-management
- JSON:API: https://www.drupal.org/docs/core-modules-and-themes/core-modules/jsonapi-module
- Cache API: https://www.drupal.org/docs/develop/drupal-apis/cache-api
- Multilingual: https://www.drupal.org/docs/administering-a-drupal-site/multilingual-guide
- Content Moderation Übersicht: https://www.drupal.org/docs/8/core/modules/content-moderation/overview

### Joomla

- Workflows: https://guide.joomla.org/user-guide/workflows/workflows-workflow
- Scheduled Tasks: https://guide.joomla.org/user-guide/scheduled-tasks/how-to-choose-a-scheduler
- MFA: https://guide.joomla.org/user-guide/users/users-multi-factor-authentication
- WebAuthn: https://guide.joomla.org/user-guide/users/users-webauthn-passwordless-login
- Web Services API: https://manual.joomla.org/docs/next/web-services-api/

### TYPO3

- Workspaces: https://docs.typo3.org/c/typo3/cms-workspaces/main/en-us/
- Scheduler: https://docs.typo3.org/c/typo3/cms-scheduler/main/en-us/
- Site Handling: https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/ApiOverview/SiteHandling/Index.html
- MFA: https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/ApiOverview/Authentication/MultiFactorAuthentication/Index.html
- Caching: https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/ApiOverview/CachingFramework/Index.html
- File Abstraction Layer: https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/ApiOverview/Fal/Index.html
- Logging: https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/ApiOverview/Logging/Index.html
- Webhooks: https://docs.typo3.org/c/typo3/cms-webhooks/main/en-us/
- Forms: https://docs.typo3.org/c/typo3/cms-form/main/en-us/

### Ghost

- Content API: https://docs.ghost.org/content-api
- Admin API: https://docs.ghost.org/admin-api
- Ghost CLI: https://docs.ghost.org/ghost-cli
- Webhooks: https://docs.ghost.org/webhooks
- Mitglieder: https://docs.ghost.org/members
- Newsletter: https://docs.ghost.org/newsletters

### Craft CMS

- Drafts/Revisions: https://craftcms.com/docs/5.x/system/drafts-revisions.html
- Elemente/Felder: https://craftcms.com/docs/5.x/system/elements.html
- Sites: https://craftcms.com/docs/5.x/system/sites.html
- Benutzer: https://craftcms.com/docs/5.x/system/user-management.html
- Project Config: https://craftcms.com/docs/5.x/system/project-config.html

### Strapi

- Draft & Publish: https://docs.strapi.io/cms/features/draft-and-publish
- Review Workflows (Enterprise): https://docs.strapi.io/cms/features/review-workflows
- Audit Logs (Enterprise): https://docs.strapi.io/cms/features/audit-logs
- Internationalization: https://docs.strapi.io/cms/features/internationalization
- Webhooks: https://docs.strapi.io/cms/backend-customization/webhooks

### Directus

- Content Versioning: https://directus.com/docs/guides/content/content-versioning
- Flows: https://directus.com/docs/guides/flows

## Quellenregel

Offizielle Dokumentation belegt das Vorhandensein einer Fähigkeit, nicht deren
Priorität für 365CMS. Tarifabhängige oder produktspezifische Funktionen werden im
Katalog ausdrücklich als nicht-baseline gekennzeichnet.
