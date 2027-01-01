<?php
/**
 * Alarme der GitHub-Verbindungen (4.5.3), Quelle `downloads`. Der nächste gute Lauf hebt sie auf.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;
use CMS\Services\PublicUpload\UploadText;

if (!defined('ABSPATH')) {
    exit;
}

final class SourceAlerts
{
    public const SOURCE = 'downloads';
    public const TOKEN = 'downloads.github_token';
    public const QUESTION = 'downloads.source_question:';
    public const UNREACHABLE = 'downloads.source_unreachable:';

    private function __construct()
    {
    }

    /** Die Verbindung wartet auf eine Antwort des Betreibers. */
    public static function question(int $sourceId, string $name, string $message): void
    {
        self::raise(self::QUESTION . $sourceId, 'question', $sourceId, $name, $message);
    }

    /** Mehrere Läufe hintereinander sind gescheitert. */
    public static function unreachable(int $sourceId, string $name, string $message): void
    {
        self::raise(self::UNREACHABLE . $sourceId, 'unreachable', $sourceId, $name, $message);
    }

    /** GitHub hat den Zugangsschlüssel abgelehnt, oder er lässt sich nicht lesen. Betrifft alle Verbindungen. */
    public static function token(string $message): void
    {
        self::raise(self::TOKEN, 'token', 0, '', $message);
    }

    /** Ein Lauf ist gut ausgegangen. */
    public static function clear(int $sourceId, bool $token = false): void
    {
        $alerts = AlertService::instance();
        $alerts->resolve(self::QUESTION . $sourceId);
        $alerts->resolve(self::UNREACHABLE . $sourceId);
        if ($token) {
            $alerts->resolve(self::TOKEN);
        }
    }

    private static function raise(string $key, string $type, int $sourceId, string $name, string $message): void
    {
        AlertService::instance()->raise(new Alert($key, self::SOURCE, 'warning', UploadText::t('downloads.source.alert.' . $type, null, ['{name}' => $name]), $message, $sourceId > 0 ? ['source_id' => $sourceId] : []));
    }
}
