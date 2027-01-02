<?php
/**
 * Sammelnachricht über neu freie Inhalte (4.6.2): Tageslauf, stündliche Fortsetzung und der Abmeldelink der Mails.
 *
 * `/cms-contents-unsubscribe/<token>`: GET fragt nur nach, denn Postfächer öffnen Links vorab. POST bestellt ab, auch mit einem Klick aus dem
 * Postfach (RFC 8058). Statt eines Formular-Tokens schützt ihn die Signatur im Link; Postfachanbieter senden ohne Sitzung.
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Member\MemberI18n;
use CMS\Services\Access\MemberDigest;
use CMS\Services\Access\MembershipRuns;
use CMS\ThemeManager;

if (!defined('ABSPATH')) {
    exit;
}

final class MemberDigestHooks
{
    public static function register(): void
    {
        Hooks::addAction('cms_cron_daily', static fn () => self::run(true), 40);
        Hooks::addAction('cms_cron_hourly', static fn () => self::run(false), 40);
        Hooks::addAction('register_routes', static function (mixed $router = null): void {
            if (!is_object($router) || !method_exists($router, 'addRoute')) {
                return;
            }
            $router->addRoute('GET', '/cms-contents-unsubscribe/:token', static fn (string $token = '') => self::page(MemberDigest::userOfToken($token) > 0 ? 'confirm' : 'invalid', $token));
            $router->addRoute('POST', '/cms-contents-unsubscribe/:token', static fn (string $token = '') => self::unsubscribe($token));
        });
    }

    private static function run(bool $start): void
    {
        if (!MemberDigest::isEnabled()) {
            return;
        }
        try {
            $before = $start ? '' : MemberDigest::openSince();
            $count = (new MemberDigest(Database::instance()))->run($start);
            if ($start || $before !== '') {
                MembershipRuns::record(MembershipRuns::CONTENTS, ['messages' => $count], 0);
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('access')->warning('Sammelnachricht über neu freie Inhalte abgebrochen, der nächste Lauf setzt sie fort.', ['exception' => $e::class, 'code' => (string) $e->getCode()]);
            MembershipRuns::record(MembershipRuns::CONTENTS, ['messages' => 0], 1);
        }
    }

    private static function unsubscribe(string $token): void
    {
        $userId = MemberDigest::userOfToken($token);
        $state = $userId > 0 ? 'done' : 'invalid';
        if ($userId > 0) {
            try {
                (new MemberDigest(Database::instance()))->unsubscribe($userId);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('access')->warning('Abbestellen der Sammelnachricht fehlgeschlagen.', ['user_id' => $userId, 'exception' => $e::class]);
                $state = 'failed';
            }
        }
        if (is_string($_POST['List-Unsubscribe'] ?? null) && str_contains($_POST['List-Unsubscribe'], 'One-Click')) {
            http_response_code(self::status($state));
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: private, no-store');
            echo match ($state) {
                'done' => 'Unsubscribed',
                'failed' => 'Try again later',
                default => 'Unknown token',
            };

            return;
        }
        self::page($state, $token);
    }

    /** @param string $state `confirm`, `done`, `failed` oder `invalid` */
    private static function page(string $state, string $token): void
    {
        $locale = MemberI18n::locale();
        $text = static fn (string $key): string => MemberI18n::t('member.contents_digest.unsubscribe_' . $key, [], $locale);
        http_response_code(self::status($state));
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        $theme = ThemeManager::instance();
        $theme->getHeader(['title' => $text('title')]);
        $digest = ['state' => $state, 'title' => $text('title'), 'text' => $text($state === 'confirm' ? 'text' : $state), 'button' => $text('button'), 'action' => MemberDigest::UNSUBSCRIBE_PATH . rawurlencode($token)];
        include ABSPATH . 'views/member/contents-unsubscribe.php';
        $theme->getFooter();
    }

    private static function status(string $state): int
    {
        return ['failed' => 500, 'invalid' => 404][$state] ?? 200;
    }
}
