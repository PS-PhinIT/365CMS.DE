<?php
/**
 * Alarme der Release-Pakete (4.5.1). Beide Fälle nutzen `content.release_failed:<Nummer>`: Ein geplantes Paket ist nicht erschienen, oder
 * die Folgeaktionen eines erschienenen Pakets ließen sich nicht abschließen. Der Text nennt nur Titel, Nummer und Verweis.
 *
 * @package CMSv2\Core\Services\Content\Releases
 */

declare(strict_types=1);

namespace CMS\Services\Content\Releases;

use CMS\Logger;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;

if (!defined('ABSPATH')) {
    exit;
}

final class ReleaseAlerts
{
    public const KEY = 'content.release_failed';

    private function __construct()
    {
    }

    public static function failed(int $releaseId, string $title): void
    {
        self::raise($releaseId, 'Geplantes Release-Paket nicht erschienen', 'Das Release-Paket „%s“ (Nr. %d) ist zum Termin nicht erschienen. Keiner seiner Inhalte wurde geändert. Die Gründe stehen am Paket: %s', $title);
    }

    public static function stepsGivenUp(int $releaseId, string $title): void
    {
        self::raise($releaseId, 'Folgeaktionen eines Release-Pakets offen', 'Die Inhalte des Release-Pakets „%s“ (Nr. %d) sind geändert, aber Folgeaktionen wie Suche, Benachrichtigungen oder Webhooks sind mehrmals gescheitert. Am Paket lassen sie sich erneut anstoßen: %s', $title);
    }

    /** Entwarnung, sobald sich jemand um das Paket gekümmert hat. */
    public static function resolve(int $releaseId): void
    {
        self::with(static fn (AlertService $alerts) => $alerts->resolve(self::KEY . ':' . $releaseId, 'Das Release-Paket Nr. ' . $releaseId . ' wurde bearbeitet.'));
    }

    private static function raise(int $releaseId, string $subject, string $text, string $title): void
    {
        $link = (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '') . ReleaseService::ROUTE . '?id=' . $releaseId;
        self::with(static fn (AlertService $alerts) => $alerts->raise(new Alert(self::KEY . ':' . $releaseId, 'system', 'error', $subject, sprintf($text, mb_substr($title, 0, 120), $releaseId, $link), ['release_id' => $releaseId])));
    }

    /** @param \Closure(AlertService): mixed $work */
    private static function with(\Closure $work): void
    {
        try {
            $alerts = AlertService::instance();
            if ($alerts->available()) {
                $work($alerts);
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.releases')->warning('Alarm zu einem Release-Paket nicht verarbeitet.', ['exception' => $e->getMessage()]);
        }
    }
}
