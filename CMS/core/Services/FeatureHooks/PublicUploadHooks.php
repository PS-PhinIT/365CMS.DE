<?php
/**
 * Hooks der öffentlichen Upload-Seite (4.5.2): Aufbewahrung, Löschung nach DSGVO und Aufräumen. Ohne Abfragen in Website-Aufrufen.
 *
 * Abgebrochene Uploads räumt `ChunkedUploadService::cleanupExpired()` nach 24 Stunden weg (stündlich über MediaFeatureHooks).
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Logger;
use CMS\Services\AdminMenu\BadgeProvider;
use CMS\Services\DataRetentionService;
use CMS\Services\PublicUpload\PublicUploadSettings;
use CMS\Services\PublicUpload\UploadInbox;
use CMS\Services\PublicUpload\UploadIntake;
use CMS\Services\PublicUpload\UploadNotifier;
use CMS\Services\PublicUpload\UploadPage;
use CMS\Services\PublicUpload\UploadRepository;
use CMS\Services\Retention\RetentionRule;

if (!defined('ABSPATH')) {
    exit;
}

final class PublicUploadHooks
{
    public static function register(): void
    {
        Hooks::addAction('cms_init_admin', [self::class, 'registerRetentionRule'], 5);
        Hooks::addAction('cms_cron_daily', [self::class, 'registerRetentionRule'], 1);
        Hooks::addAction(DataRetentionService::REGISTER_ACTION, [self::class, 'registerRetentionRule'], 5);
        Hooks::addAction(UploadIntake::RECEIVED_ACTION, static fn () => UploadInbox::markOpen(), 1);
        Hooks::addAction(UploadIntake::RECEIVED_ACTION, static fn () => self::guard('Meldungen zu neuen Einsendungen', static fn (): int => UploadNotifier::getInstance()->received()), 50);
        foreach (['cms_cron_mail_queue', 'cms_cron_hourly'] as $hook) {
            Hooks::addAction($hook, static fn () => self::guard('Meldungen zu neuen Einsendungen', static fn (): int => UploadNotifier::getInstance()->flush()));
        }
        BadgeProvider::register(BadgeProvider::PUBLIC_UPLOADS, static fn (): int => UploadInbox::pending());
        Hooks::addAction('dsgvo_delete_data', static function (mixed $userId = null, mixed $email = null): void {
            self::guard('Einsendungen der Person', static fn (): int => UploadRepository::getInstance()->erasePerson((int) (is_scalar($userId) ? $userId : 0), is_string($email) ? $email : ''));
        });
        Hooks::addAction('cms_cron_daily', static function (): void {
            self::guard('Reste gelöschter Konten', static fn (): int => UploadRepository::getInstance()->eraseRemovedAccounts());
            self::guard('Ordner abgebrochener Einsendungen', static fn (): int => UploadRepository::getInstance()->cleanupOrphans());
        });
    }

    public static function registerRetentionRule(): void
    {
        DataRetentionService::registerRule(new RetentionRule(
            'public_uploads.submissions',
            RetentionRule::text('retention.rule.public_uploads.submissions', 'Einsendungen der Upload-Seite'),
            RetentionRule::text('retention.rule.public_uploads.submissions_desc', 'Nicht bearbeitete Einsendungen samt Dateien, abgelehnte Einträge und abgelaufene Einladungen. Bei übernommenen Einsendungen entfallen Konto, Name, E-Mail und Nachricht.'),
            static fn (): int => PublicUploadSettings::getInstance()->int('retention_days'),
            static fn (): int => UploadRepository::getInstance()->countDue(PublicUploadSettings::getInstance()->int('retention_days')),
            static fn (): int => UploadRepository::getInstance()->prune(PublicUploadSettings::getInstance()->int('retention_days')),
            UploadPage::ADMIN_ROUTE
        ));
    }

    private static function guard(string $task, \Closure $run): void
    {
        try {
            $run();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('public.uploads')->warning($task . ' konnten nicht verarbeitet werden.', ['exception' => $e::class]);
        }
    }
}
