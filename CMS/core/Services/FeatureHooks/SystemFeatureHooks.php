<?php
/**
 * Hooks des Funktionsbereichs „System“: Aufbewahrungsregeln des Cores und Systemhinweise.
 *
 * Die Aufbewahrungsregeln `comment_ips` (Kommentar-IP-Adressen kürzen oder entfernen) sowie `mail_queue` und
 * `mail_log` (erledigte Mail-Jobs und Mail-Protokoll, siehe Retention\MailRetention) erscheinen in der
 * Übersicht Einstellungen → Löschfristen und laufen im täglichen Lauf von `DataRetentionService` mit. Registriert
 * werden sie erst im Admin (`cms_init_admin`) und vor dem täglichen Lauf (`cms_cron_daily`, Priorität 1 –
 * der Lauf selbst hängt an Priorität 40), damit Frontend- und API-Anfragen den Übersetzungsdienst nicht
 * allein für die Regelbezeichnung laden müssen. Seit 4.3.4 zusätzlich an `DataRetentionService::REGISTER_ACTION`
 * (einmal je Prozess vor dem ersten Lesen der Regeln, z. B. durch `retention:run` auf der Konsole).
 *
 * Die jährliche Prüf-Erinnerung der Erklärung zur Barrierefreiheit (Einstellungen → Rechtstexte) hängt als Prüfung an
 * `AdminNoticeService`; sie wird erst ausgewertet, wenn das Admin-Dashboard die Systemhinweise abruft.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Services\AdminNoticeService;
use CMS\Services\DataRetentionService;
use CMS\Services\Legal\AccessibilityStatementService;
use CMS\Services\RedirectService;
use CMS\Services\Retention\CommentIpRetention;
use CMS\Services\Retention\MailRetention;

if (!defined('ABSPATH')) {
    exit;
}

final class SystemFeatureHooks
{
    public static function register(): void
    {
        // 4.4.3 (V50-55): Nach einer Passwortänderung gelten andere Geräte wieder als neu.
        Hooks::addAction('cms_password_changed', static function (mixed $userId = 0): void {
            \CMS\Services\Security\KnownDeviceService::getInstance()->keepOnlyCurrent((int) $userId);
        });
        // 4.4.3 (V50-54): tägliche Dateiprüfung; ohne Prüfsummenliste (Git-Checkout) endet sie sofort.
        Hooks::addAction('cms_cron_daily', static function (): void {
            \CMS\Services\Security\FileIntegrityService::getInstance()->run();
        });
        Hooks::addAction('cms_init_admin', [self::class, 'registerRetentionRules'], 5);
        Hooks::addAction('cms_cron_daily', [self::class, 'registerRetentionRules'], 1);
        // 4.3.4 (NEW-BC-01): auch für `retention:run` auf der Konsole und jeden anderen Leser der Regeln.
        Hooks::addAction(DataRetentionService::REGISTER_ACTION, [self::class, 'registerRetentionRules'], 5);
        // Vor Sitemap und Suche: Ein veröffentlichter Inhalt schaltet alte automatische Weiterleitungen von seiner Adresse ab.
        foreach (['cms_after_post_save' => 'post', 'cms_after_page_save' => 'page'] as $hook => $type) {
            Hooks::addAction($hook, static function (mixed $id = 0) use ($type): void {
                RedirectService::getInstance()->releaseForContent($type, (int) (is_scalar($id) ? $id : 0));
            }, 5);
        }
        AdminNoticeService::registerCheck(
            'Barrierefreiheitserklärung',
            static fn (): ?array => AccessibilityStatementService::getInstance()->reviewNotice()
        );
        // 4.1.0 (1c): Client-Secret der Entra-ID-Anmeldung läuft in 30 Tagen ab (oder ist abgelaufen).
        AdminNoticeService::registerCheck(
            'Entra-ID-Anmeldung',
            static fn (): ?array => \CMS\Auth\SSO\EntraSettings::secretExpiryNotice(\CMS\Auth\SSO\EntraSettings::load())
        );
    }

    public static function registerRetentionRules(): void
    {
        DataRetentionService::registerRule(CommentIpRetention::rule());
        DataRetentionService::registerRule(\CMS\Services\AI\AiRetention::rule());
        DataRetentionService::registerRule(\CMS\Services\Retention\PrivacyRequestRetention::rule());
        DataRetentionService::registerRule(\CMS\Services\ErrorReportService::retentionRule());
        // 4.5.1: früherer Stand der Inhalte veröffentlichter Pakete, nur für die Rücknahme (30 Tage).
        DataRetentionService::registerRule(\CMS\Services\Content\CollaborationData::undoRule());
        // Release-Prüfung 4.1.0 (PERF, batch:0): erledigte Mail-Queue-Jobs (30 Tage) und Mail-Protokoll (90 Tage).
        // Release-Prüfung 4.1.0 (PERF, batch:10): Aufbewahrung der Feature-Telemetrie (cms_feature_usage).
        \CMS\Services\FeatureUsageService::registerRetentionRule();
        foreach (MailRetention::rules() as $rule) {
            DataRetentionService::registerRule($rule);
        }
        foreach (\CMS\Services\Retention\PerformanceRetention::rules() as $rule) {
            DataRetentionService::registerRule($rule);
        }
    }
}
