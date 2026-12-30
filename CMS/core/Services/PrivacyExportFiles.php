<?php
/**
 * Datenschutz-Exportdateien aller Bereiche (Audit 4.3.6, PRIV-03).
 *
 * Die Auskunft (Einstellungen → Auskunft & Löschen, „Abschließen & exportieren“) schreibt je Bereich eine JSON-Datei mit allen
 * Personendaten in den privaten Speicher: Konto (`privacy/account-exports/`), Rechnungen (`invoices/privacy-exports/`),
 * Formulare, Newsletter und Community. Jede Datei nennt im Schlüssel `subject` die betroffene Person (`user_id`, `email`).
 *
 * - `deleteForSubject()` löscht beim endgültigen Löschen eines Kontos bzw. beim ausgeführten Löschantrag (Hook
 *   `dsgvo_delete_data`, PrivacyHooks) alle Exportdateien dieser Person, auch vor Ablauf der Frist.
 * - `pruneCoreExports()` hängt am täglichen Cron und löscht Konto- und Rechnungsexporte nach 30 Tagen (KEEP_DAYS der
 *   Bereiche); Formulare, Newsletter und Community räumen ihre Exporte selbst auf.
 *
 * Gelesen werden nur die ersten SUBJECT_READ_BYTES Bytes einer Datei: `subject` steht in allen Exporten vor den Daten.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\AuditLogger;
use CMS\Logger;
use CMS\Services\Community\CommunityPrivacy;
use CMS\Services\Forms\FormPrivacyService;
use CMS\Services\Newsletter\NewsletterPrivacy;
use CMS\Services\Payments\InvoicePrivacy;

if (!defined('ABSPATH')) {
    exit;
}

final class PrivacyExportFiles
{
    /** Bereich im privaten Speicher (EXPORT_AREA der Dienste) => Muster der Dateinamen (wie in den jeweiligen Diensten). */
    public const AREAS = [
        AccountPrivacyExport::EXPORT_AREA => '/^account-\d{8}-\d{6}-[a-f0-9]{12}\.json$/D',
        InvoicePrivacy::EXPORT_AREA => '/^invoices-\d{8}-\d{6}-[a-f0-9]{12}\.json$/D',
        FormPrivacyService::EXPORT_AREA => '/^forms-\d{8}-\d{6}-[a-f0-9]{12}\.json$/D',
        NewsletterPrivacy::EXPORT_AREA => '/^newsletter-\d{8}-\d{6}-[a-f0-9]{12}\.json$/D',
        CommunityPrivacy::EXPORT_AREA => '/^community-\d{8}-\d{6}-[a-f0-9]{12}\.json$/D',
    ];

    /**
     * Objekt unter dem Schlüssel `subject`; Zeichenketten darin (auch mit `{`, `}` oder maskierten Anführungszeichen, etwa in
     * einer E-Mail-Adresse) werden als Ganzes übersprungen.
     */
    private const SUBJECT_PATTERN = '/"subject"\s*:\s*(\{(?:[^{}"]|"(?:[^"\\\\]|\\\\.)*")*\})/s';

    private const SUBJECT_READ_BYTES = 8192;

    private function __construct()
    {
    }

    /**
     * Löscht alle Exportdateien, deren `subject` die Konto-ID oder (ohne Groß-/Kleinschreibung) die Adresse nennt.
     *
     * @return int gelöschte Dateien
     */
    public static function deleteForSubject(int $userId, string $email): int
    {
        $email = mb_strtolower(trim($email));
        if ($userId <= 0 && ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            return 0;
        }

        $deleted = 0;
        $names = [];
        foreach (self::AREAS as $area => $pattern) {
            try {
                $dir = PrivateStorageService::getInstance()->path($area);
            } catch (\Throwable) {
                continue;
            }
            foreach (scandir($dir) ?: [] as $name) {
                $path = $dir . $name;
                if (preg_match($pattern, $name) !== 1 || !is_file($path) || is_link($path)) {
                    continue;
                }
                $subject = self::readSubject($path);
                if ($subject === null || !self::matches($subject, $userId, $email)) {
                    continue;
                }
                if (@unlink($path)) {
                    $deleted++;
                    $names[] = $area . '/' . $name;
                }
            }
        }

        if ($deleted > 0) {
            try {
                AuditLogger::instance()->log(
                    AuditLogger::CAT_USER,
                    'legal.privacy.exports_deleted',
                    'DSGVO-Löschung: Exportdateien der Person gelöscht',
                    'user',
                    $userId > 0 ? $userId : null,
                    ['count' => $deleted, 'files' => array_slice($names, 0, 20)],
                    'info'
                );
            } catch (\Throwable) {
            }
        }

        return $deleted;
    }

    /**
     * Täglicher Cron: Konto- und Rechnungsexporte nach Ablauf ihrer Frist löschen (vorher nur beim nächsten Export).
     *
     * @return array{account: int, invoices: int}
     */
    public static function pruneCoreExports(): array
    {
        $result = ['account' => 0, 'invoices' => 0];
        try {
            $result['account'] = AccountPrivacyExport::pruneExports();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('privacy')->warning('Kontoexporte konnten nicht aufgeräumt werden.', ['exception' => $e::class]);
        }
        try {
            $result['invoices'] = InvoicePrivacy::pruneExports();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('privacy')->warning('Rechnungsexporte konnten nicht aufgeräumt werden.', ['exception' => $e::class]);
        }

        return $result;
    }

    /** @return array<string, mixed>|null */
    private static function readSubject(string $path): ?array
    {
        $head = @file_get_contents($path, false, null, 0, self::SUBJECT_READ_BYTES);
        if (!is_string($head) || preg_match(self::SUBJECT_PATTERN, $head, $matches) !== 1) {
            return null;
        }
        $subject = json_decode($matches[1], true);

        return is_array($subject) ? $subject : null;
    }

    /** @param array<string, mixed> $subject */
    private static function matches(array $subject, int $userId, string $email): bool
    {
        if ($userId > 0 && is_numeric($subject['user_id'] ?? null) && (int) $subject['user_id'] === $userId) {
            return true;
        }

        return $email !== '' && is_string($subject['email'] ?? null) && mb_strtolower(trim($subject['email'])) === $email;
    }
}
