<?php
/**
 * Cookies und Speichereinträge, die 365CMS selbst im Browser anlegt (4.5.2, V45-COOKIE).
 *
 * Zweck und Dauer stammen aus dem Code und den Einstellungen. Die Gruppe TESTS/cookie-page vergleicht SOURCES mit dem Quelltext: Setzt eine
 * weitere Datei ein Cookie oder nutzt sie den Speicher des Browsers, gehört sie hierher und der Eintrag in entries().
 *
 * @package CMSv2\Core\Services\Cookies
 */

declare(strict_types=1);

namespace CMS\Services\Cookies;

use CMS\Services\Community\Support\CommunityModule;
use CMS\Services\OptionStore;
use CMS\Services\PublicUpload\UploadPage;
use CMS\Services\Security\KnownDeviceService;

if (!defined('ABSPATH')) {
    exit;
}

final class CoreCookies
{
    public const COOKIE = 'cookie';
    public const LOCAL_STORAGE = 'local';
    public const SESSION_STORAGE = 'session';

    /** Name des Sitzungscookies in SOURCES; wirklich heißt es, wie PHP es vorgibt. */
    public const SESSION_COOKIE = '{session}';

    /**
     * Dateien unter `CMS/`, die Cookies setzen oder den Speicher des Browsers nutzen, mit den Namen. Öffentliche Namen nennt entries().
     *
     * @var array<string, list<string>>
     */
    public const SOURCES = [
        'index.php' => [self::SESSION_COOKIE, 'cms_device'],
        'install/InstallerController.php' => [self::SESSION_COOKIE],
        'core/Auth.php' => [self::SESSION_COOKIE, 'cms_device'],
        'core/Services/Security/KnownDeviceService.php' => ['cms_known_device'],
        'assets/js/cookieconsent-init.js' => ['cc_cookie'],
        'assets/js/community/compose.js' => ['cc-draft:*'],
        'assets/js/upload-page.js' => ['cms-upload'],
        // Löschen nur Cookies der Anbieter bzw. lesen die Auswahl.
        'assets/js/cms-analytics.js' => [],
        'assets/js/cms-embed-consent.js' => [],
        // Das Theme meldet seinen Eintrag selbst über den Filter `cms_cookie_entries`.
        'themes/cms-default/functions.php' => ['cms_cookie_consent'],
    ];

    /**
     * Speichereinträge, die nur in der Verwaltung und in den Editoren entstehen. Besucher und Mitglieder bekommen sie nicht.
     *
     * @var list<string>
     */
    public const ADMIN_SOURCES = [
        'assets/editorjs/text-color.umd.js',
        'assets/js/admin-dashboard.js',
        'assets/js/admin-seo-redirects.js',
        'assets/js/admin-shell/command-palette.js',
        'assets/js/admin-shell/recent-links.js',
        'assets/js/admin-sidebar-editor.js',
        'assets/js/editor-link-properties.js',
        'assets/js/post-editor/focus-mode.js',
        'assets/js/post-editor/live-preview.js',
        'assets/tabler/js/tabler.min.js',
    ];

    /**
     * Einträge, die auf dieser Website vorkommen können, in der Sprache der Seite.
     *
     * @param bool $banner Läuft der Cookie-Banner? Nur er speichert eine Auswahl.
     * @return list<array{name: string, purpose: string, provider: string, duration: string, required: bool, storage: string, category: string}>
     */
    public static function entries(bool $banner): array
    {
        // „Bis zu“ nennt die längere der beiden Zeiten, damit die Angabe für jedes Konto stimmt (siehe Auth).
        $session = max(self::seconds('perf_session_timeout_member', 2_592_000, 31_536_000), self::seconds('perf_session_timeout_admin', 28_800, 604_800));
        $entries = [
            self::entry(session_name() ?: 'PHPSESSID', 'session', CookieTexts::text('core.session.duration', null, [
                '{member}' => self::period($session),
            ])),
            self::entry('cms_device', 'device', CookieTexts::text('core.device.duration', null, ['{time}' => self::period(7200)])),
        ];
        $devices = self::knownDevices();
        if ($devices !== 'off') {
            $entry = self::entry(KnownDeviceService::COOKIE, 'known_device', self::period(KnownDeviceService::MAX_AGE));
            if ($devices === 'privileged') {
                $entry['purpose'] .= ' ' . CookieTexts::text('core.known_device.privileged');
            }
            $entries[] = $entry;
        }
        if ($banner) {
            $entries[] = self::entry('cc_cookie', 'choice', self::period(self::seconds('cookie_lifetime_days', 182, 365, 1) * 86400));
        }
        if (self::community()) {
            $entries[] = self::entry('cc-draft:*', 'draft', self::period(2_592_000), self::LOCAL_STORAGE);
        }
        if (UploadPage::isEnabled()) {
            $entries[] = self::entry('cms-upload', 'upload', CookieTexts::text('core.upload.duration'), self::SESSION_STORAGE);
        }

        return $entries;
    }

    /** Dauer in ganzen Jahren, Tagen, Stunden oder Minuten. */
    public static function period(int $seconds): string
    {
        [$unit, $length] = match (true) {
            $seconds >= 31_536_000 && $seconds % 31_536_000 === 0 => ['year', 31_536_000],
            $seconds >= 86_400 => ['day', 86_400],
            $seconds >= 3600 => ['hour', 3600],
            default => ['minute', 60],
        };
        $count = max(1, (int) round($seconds / $length));

        return CookieTexts::text('period.' . $unit . ($count === 1 ? '' : 's'), null, ['{count}' => (string) $count]);
    }

    /** @return array{name: string, purpose: string, provider: string, duration: string, required: bool, storage: string, category: string} */
    private static function entry(string $name, string $key, string $duration, string $storage = self::COOKIE): array
    {
        return [
            'name' => $name,
            'purpose' => CookieTexts::text('core.' . $key . '.purpose'),
            'provider' => CookieTexts::text('page.own_provider'),
            'duration' => $duration,
            'required' => true,
            'storage' => $storage,
            'category' => 'necessary',
        ];
    }

    private static function seconds(string $option, int $default, int $maximum, int $minimum = 300): int
    {
        $value = (int) (OptionStore::getInstance()->get($option) ?? '0');

        return $value > 0 ? max($minimum, min($maximum, $value)) : $default;
    }

    private static function knownDevices(): string
    {
        try {
            return KnownDeviceService::mode();
        } catch (\Throwable) {
            return KnownDeviceService::DEFAULT_MODE;
        }
    }

    private static function community(): bool
    {
        try {
            return CommunityModule::isEnabled();
        } catch (\Throwable) {
            return false;
        }
    }
}
