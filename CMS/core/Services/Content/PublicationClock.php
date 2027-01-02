<?php
declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\CacheManager;
use CMS\Database;
use CMS\Http\PrefetchRequest;
use CMS\Http\ReadOnlyMode;
use CMS\Logger;
use CMS\Services\FeedService;
use CMS\Services\OptionStore;
use CMS\Services\SEOService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Verwirft Zwischenspeicher, sobald ein geplanter Inhalt erscheint (4.6.1, B46-05).
 *
 * Sitemap, Feed, Übersichten und die Validatoren der Seiten merken sich den Stand vor dem Termin. Bisher räumte erst der stündliche
 * Cron auf, und nur nach Beiträgen und Einträgen. Jetzt steht der nächste Termin in einer Einstellung, die jede Anfrage ohnehin lädt:
 * Der erste Aufruf danach räumt auf. Eine Abfrage kostet das nur nach dem Speichern, im Cron und einmal je Termin.
 *
 * Gespeichert ist Unix-Zeit. So stimmt der Termin auch, wenn die Zeitzone der Website wechselt und die Ortszeiten umgerechnet werden.
 */
final class PublicationClock
{
    /** '0' = kein Termin; fehlt die Einstellung, ist der Termin noch nicht ermittelt. */
    public const OPTION = 'publication_next_at';

    private const TABLES = ['posts', 'pages', 'content_entries'];

    private static bool $scheduled = false;

    private function __construct()
    {
    }

    /** Zu Beginn einer Anfrage an die Website: Ist seit dem letzten Aufruf ein Inhalt erschienen? */
    public static function tick(): bool
    {
        if (ReadOnlyMode::active() || PrefetchRequest::isPrefetch()) {
            return false;
        }
        try {
            $stored = OptionStore::getInstance()->get(self::OPTION);
            if ($stored === null) {
                self::refresh();

                return false;
            }
            if ((int) $stored <= 0 || (int) $stored > time()) {
                return false;
            }
            $db = Database::instance();
            // Nur eine von mehreren gleichzeitigen Anfragen räumt auf.
            $won = $db->execute(
                "UPDATE {$db->getPrefix()}settings SET option_value = ? WHERE option_name = ? AND option_value = ?",
                [(string) self::next($db), self::OPTION, $stored]
            )->rowCount() > 0;
            OptionStore::getInstance()->flush();
            if ($won) {
                self::clearCaches();
            }

            return $won;
        } catch (\Throwable $e) {
            self::log($e);

            return false;
        }
    }

    /** Nächsten Termin neu ermitteln und merken. */
    public static function refresh(): void
    {
        if (ReadOnlyMode::active()) {
            return;
        }
        try {
            $db = Database::instance();
            $next = (string) self::next($db);
            $stored = OptionStore::getInstance()->get(self::OPTION);
            if ($stored !== $next) {
                $db->execute(
                    "INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 1)
                     ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 1",
                    [self::OPTION, $next]
                );
                OptionStore::getInstance()->flush();
                if ($stored === null) {
                    // Erster Aufruf nach dem Update von vor 4.6.1: Die gespeicherte Sitemap nennt noch Seiten, deren Termin aussteht.
                    self::clearCaches();
                }
            }
        } catch (\Throwable $e) {
            self::log($e);
        }
    }

    /** Wie refresh(), aber einmal am Ende der Anfrage: Sammelaktionen und Importe speichern viele Inhalte nacheinander. */
    public static function refreshLater(): void
    {
        if (self::$scheduled || ReadOnlyMode::active()) {
            return;
        }
        self::$scheduled = true;
        register_shutdown_function(static function (): void {
            self::$scheduled = false;
            self::refresh();
        });
    }

    /** Unix-Zeit des nächsten Termins über alle Inhaltsarten; 0 ohne Termin. */
    private static function next(Database $db): int
    {
        $now = date('Y-m-d H:i:s');
        $next = '';
        foreach (self::TABLES as $table) {
            try {
                $value = (string) $db->get_var(
                    "SELECT MIN(published_at) FROM {$db->getPrefix()}{$table} WHERE status = 'published' AND published_at > ?",
                    [$now]
                );
            } catch (\Throwable) {
                // `content_entries` fehlt vor dem Datenbank-Update auf 4.4.0.
                continue;
            }
            if ($value !== '' && ($next === '' || $value < $next)) {
                $next = $value;
            }
        }
        $timestamp = $next !== '' ? strtotime($next) : false;

        // In der doppelten Stunde der Zeitumstellung kann der Termin als Unix-Zeit schon vorbei sein: dann in einer Minute wieder prüfen.
        return $timestamp === false ? 0 : max($timestamp, time() + 60 * (int) ($timestamp <= time()));
    }

    private static function clearCaches(): void
    {
        SEOService::getInstance()->invalidateSavedSitemaps();
        FeedService::invalidatePublicFeedCache();
        CacheManager::instance()->delete('router_latest_publication');
        CacheManager::bumpSiteContentVersion();
    }

    private static function log(\Throwable $e): void
    {
        try {
            Logger::instance()->withChannel('content')->warning('Nächster Veröffentlichungstermin konnte nicht geprüft werden.', ['exception' => $e]);
        } catch (\Throwable) {
        }
    }
}
