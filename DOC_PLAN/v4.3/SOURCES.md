# 365CMS 4.3: Quellen

> **Abrufstand:** 2026-11-23 | **Code-Abgleich:** 2026-12-07

## Lokale Planungsquellen

| Quelle | Aussage |
|---|---|
| [../STATUS.md](../STATUS.md) | verbindlicher offener Stand |
| [../ROADMAP-CONTENT-PLATFORM.md](../ROADMAP-CONTENT-PLATFORM.md) | A erledigt, B/C offen und sequenziert |
| [../v4.1/06-CLI-ALERTING.md](../v4.1/06-CLI-ALERTING.md) | CLI-/Alerting-Spezifikation |
| Community-Roadmap, archiviert: `git show 7070b4eaf^:DOC_PLAN/v4.2/ROADMAP.md` | Community P1, P2/P3 und Abnahmerest |
| [../v4.2/CATALOG.md](../v4.2/CATALOG.md) | nicht nach 4.3 umzuetikettierende Patcharbeit |
| [../v4.4/README.md](../v4.4/README.md) | Folgeplanung für Custom Fields, Sprachen, Preview und Managed API |
| [../../DOC/core/STATUS.md](../../DOC/core/STATUS.md) | Laufzeitstand 4.2.0 |
| [../../DOC/core/DATABASE-SCHEMA.md](../../DOC/core/DATABASE-SCHEMA.md) | Schema-v27-Vertrag |
| [../../Changelog.md](../../Changelog.md) | ausgelieferte Funktionen und Korrekturen |

## Code-Anker 4.2.0 (nachgeprüft 07.12.2026)

Pfade relativ zu `CMS/`. Die Zeilenangaben gelten für den Stand des Audits 4.2.0 und dienen als Einstieg.

| Thema | Fundstelle |
|---|---|
| Cron-Einstieg, Update-Sperre, Token, Argumente | `cron.php:7–36, 80–93, 231–318` |
| Cron-Runner, Tasks, Sperren, Zeitbudget, Status | `core/Services/CronRunnerService.php:24–25, 40–43, 58, 99, 416–427, 464–484, 523–540, 559–572, 671–689` |
| Datenbank-Update | `update.php:29–79`, `core/DatabaseUpdateRunner.php:44, 82, 127` |
| Schema-Version | `core/SchemaManager.php:44`, `core/MigrationManager.php:33` |
| Bootstrap im CLI-Modus | `core/Bootstrap.php:63–67, 375–377, 520–533` |
| Core-Update, Vorprüfung, Sperren | `core/Services/UpdateService.php:39–48, 145, 1251, 1723, 1961–1979, 2440`; `admin/modules/system/UpdatesModule.php:356–470, 497, 587` |
| Sicherung, Offsite | `core/Services/BackupService.php:138, 234, 776, 1030, 1099, 2544`; `core/Services/Backup/OffsiteBackupService.php:34–36, 207, 272, 512` |
| Mail-Warteschlange | `core/Services/MailQueueService.php:73–79, 357, 510, 539, 581, 679`; Admin ohne Sperre `admin/modules/system/MailSettingsModule.php:413` |
| Sicherheitsalarme | `core/Services/SecurityAlertService.php:16–40, 85, 227, 483–509, 664–713` |
| Admin-Hinweise | `core/Services/AdminNoticeService.php:27–32, 54, 63` |
| Monitoring-Mail-Einstellungen | `admin/system-monitor-page.php:18, 77–79`, `admin/views/system/email-alerts.php` |
| Webhooks | `core/Services/Webhooks/WebhookService.php:35–45, 100–123, 272, 318, 535` |
| Audit, Logger | `core/AuditLogger.php:27–35, 64, 280`; `core/Logger.php:194–209, 226` |
| Hooks | `core/Hooks.php:46, 74, 178` |
| Löschfristen | `core/Services/DataRetentionService.php:33–59, 126, 173, 335` |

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
