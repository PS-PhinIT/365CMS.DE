<?php
/**
 * Admin-Auskunft (Einstellungen → Auskunft & Löschen, „Abschließen“): Kern-Datei mit Konto, Profilfeldern, Einstellungen
 * und den Kern-Tabellen aus `UserDataExporter` – dieselben Daten wie die Selbstauskunft unter `/member/privacy`, ohne
 * die Funktionsbereiche (Community, Formulare, Newsletter, Rechnungen schreiben eigene Dateien über `dsgvo_export_data`).
 *
 * Ohne Konto (Anfrage per Post oder E-Mail) enthält die Datei nur die Abschnitte mit Adressbezug (Gast-Kommentare,
 * Gast-Bestellungen). Ablage im privaten Speicher (`privacy/account-exports/`), Download nur im Admin über einen
 * geprüften Dateinamen, Löschung nach KEEP_DAYS.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Logger;

if (!defined('ABSPATH')) {
    exit;
}

final class AccountPrivacyExport
{
    public const EXPORT_AREA = 'privacy/account-exports';
    public const FILE_PATTERN = '/^account-\d{8}-\d{6}-[a-f0-9]{12}\.json$/';
    public const KEEP_DAYS = 30;

    /**
     * Auskunftsdokument oder null, wenn weder Konto noch Adresse etwas liefern.
     *
     * @return array<string, mixed>|null
     */
    public static function document(int $userId, string $email): ?array
    {
        $email = trim($email);
        $data = null;
        if ($userId > 0) {
            $data = MemberService::getInstance()->exportCoreUserData($userId, $email);
            if (is_array($data)) {
                unset($data['_match_email']);
            }
        }
        if ($data === null) {
            $db = Database::instance();
            $data = UserDataExporter::collect($db->getPdo(), $db->getPrefix(), 0, $email);
            if ($data === []) {
                return null;
            }
        }

        return [
            'type' => 'account',
            'generated_at' => date('c'),
            'subject' => ['user_id' => $userId > 0 ? $userId : null, 'email' => $email],
            'data' => $data,
        ];
    }

    /** Schreibt die Datei. Rückgabe: Dateiname oder '' (nichts zu exportieren oder Fehler). */
    public static function handleExport(mixed $userId = null, mixed $email = null): string
    {
        $userId = is_numeric($userId) ? (int) $userId : 0;
        $email = is_string($email) ? trim($email) : '';
        try {
            self::pruneExports();
            $document = self::document($userId, $email);
            if ($document === null) {
                return '';
            }
            $name = 'account-' . date('Ymd-His') . '-' . substr(hash('sha256', $userId . '|' . strtolower($email) . '|' . microtime(true)), 0, 12) . '.json';
            $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $dir = PrivateStorageService::getInstance()->path(self::EXPORT_AREA);
            if (!is_string($json) || file_put_contents($dir . $name, $json, LOCK_EX) === false) {
                throw new \RuntimeException('Export-Datei konnte nicht geschrieben werden.');
            }
            @chmod($dir . $name, 0640);
            AuditLogger::instance()->log(AuditLogger::CAT_SETTING, 'legal.privacy.account_export', 'DSGVO-Auskunft: Kontodaten exportiert', 'user', $userId > 0 ? $userId : null, ['file' => $name], 'info');

            return $name;
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('privacy')->error('DSGVO-Export der Kontodaten fehlgeschlagen.', ['exception' => $e::class]);

            return '';
        }
    }

    /** @return list<array{name: string, size: int, created_at: string}> */
    public static function listExports(): array
    {
        $files = [];
        foreach (glob(PrivateStorageService::getInstance()->path(self::EXPORT_AREA) . 'account-*.json') ?: [] as $path) {
            $name = basename($path);
            if (preg_match(self::FILE_PATTERN, $name) === 1) {
                $files[] = ['name' => $name, 'size' => (int) filesize($path), 'created_at' => date('Y-m-d H:i:s', (int) filemtime($path))];
            }
        }
        usort($files, static fn (array $a, array $b): int => strcmp($b['name'], $a['name']));

        return $files;
    }

    /** Pfad einer Export-Datei nach Namensprüfung (kein Pfad aus der Anfrage), sonst null. */
    public static function exportPath(string $name): ?string
    {
        if (preg_match(self::FILE_PATTERN, $name) !== 1) {
            return null;
        }
        $path = PrivateStorageService::getInstance()->path(self::EXPORT_AREA) . $name;

        return is_file($path) ? $path : null;
    }

    public static function pruneExports(): int
    {
        $removed = 0;
        $limit = time() - self::KEEP_DAYS * 86400;
        foreach (self::listExports() as $file) {
            $path = self::exportPath($file['name']);
            if ($path !== null && (int) filemtime($path) < $limit && @unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }
}
