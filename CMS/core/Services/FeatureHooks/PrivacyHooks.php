<?php
/**
 * Hooks des Datenschutzes, die keinem Funktionsbereich gehören (Audit 4.3.6, PRIV-03).
 *
 * - `dsgvo_delete_data` (Löschantrag ausgeführt oder Konto über die Benutzerverwaltung endgültig gelöscht): alle
 *   Datenschutz-Exportdateien der Person löschen (Konto, Rechnungen, Formulare, Newsletter, Community). Priorität 90, also
 *   nach den Bereichen, die beim Löschen selbst noch nichts exportieren.
 * - `cms_cron_daily`: Konto- und Rechnungsexporte nach 30 Tagen löschen (Formulare, Newsletter und Community haben eigene
 *   Aufräumläufe an diesem Hook). Dazu (4.5.4) abgelaufene Ansichten schließen, nach denen niemand mehr etwas aufgerufen hat.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Logger;
use CMS\Services\PrivacyExportFiles;
use CMS\Services\ViewAs\ViewAsLog;

if (!defined('ABSPATH')) {
    exit;
}

final class PrivacyHooks
{
    public static function register(): void
    {
        Hooks::addAction('dsgvo_delete_data', static function (mixed $userId = null, mixed $email = null): void {
            self::guard('Exportdateien der Person löschen', static fn () => PrivacyExportFiles::deleteForSubject(
                is_numeric($userId) ? (int) $userId : 0,
                is_string($email) ? $email : ''
            ));
        }, 90);

        Hooks::addAction('cms_cron_daily', static function (): void {
            self::guard('Aufräumen der Konto- und Rechnungsexporte', static fn () => PrivacyExportFiles::pruneCoreExports());
            self::guard('Schließen abgelaufener Ansichten als Benutzer', static fn () => ViewAsLog::ready() && ViewAsLog::closeExpired());
        }, 47);
    }

    private static function guard(string $task, \Closure $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('privacy')->warning($task . ' fehlgeschlagen.', ['exception' => $e::class]);
        }
    }
}
