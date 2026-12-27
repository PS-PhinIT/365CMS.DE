<?php
/**
 * Entfernt beim endgültigen Löschen eines Kontos die Datensätze, die keine Fremdschlüssel-Regel (ON DELETE CASCADE)
 * auf `users` haben und Personenbezug tragen: Sitzungsregister (IP, User-Agent), Passkeys, SSO-Verknüpfungen,
 * Passwort-Verlauf, Abos samt Nutzung, Gruppenzuordnung, KI-Nutzung und kontobezogene Theme-Anpassungen.
 *
 * Audit 4.3.6 (PRIV-05, Entscheidung F8-11): Seitenaufrufe und Core Web Vitals verlieren den Kontobezug (`user_id` NULL,
 * die Zeile bleibt für die Statistik), offene Passwort-Links und Anmeldeversuche der Adresse bzw. des Benutzernamens
 * werden gelöscht (`erase()` mit Kennungen), ebenso die Upload-Ordner `uploads/member/user-<id>` und
 * `uploads/editorjs/user-<id>` samt Medienzeilen (`eraseMemberUploads()`). Beiträge, die solche Bilder einbinden,
 * zeigen statt des Bildes einen Platzhalter (EditorJsRenderer).
 *
 * Bewusst nicht dabei: Bestellungen und Rechnungen (Aufbewahrungspflicht, eigene Hooks `cms_user_deleted` /
 * `dsgvo_delete_data`), Protokolle (Sicherheitsprotokoll, Audit- und Workflow-Einträge: Nachweis, Fristen unter
 * Recht → Löschfristen), Mail-Queue und Mail-Protokoll (eigene Fristen), Community, Formulare, Newsletter und Feeds
 * (eigene Hooks, seit 4.3.6 auch beim Löschen über die Benutzerverwaltung) sowie Beiträge und Seiten (Inhalt bleibt,
 * siehe Datenschutz-Einstellungen).
 *
 * Kommentare (seit 4.2.17): Der Text bleibt stehen, weil Antworten und Zitate anderer sich auf ihn beziehen; Name, E-Mail,
 * IP und Kontobezug werden entfernt (`anonymizeComments()`), der Kommentar erscheint unter COMMENT_AUTHOR_PLACEHOLDER.
 * Wer den Text selbst entfernt haben will, löscht den Kommentar in der Kommentarverwaltung.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

if (!defined('ABSPATH')) {
    exit;
}

final class UserDataEraser
{
    /** Tabellen ohne Präfix; jede hat eine Spalte `user_id`. */
    public const TABLES = [
        'sessions',
        'passkey_credentials',
        'user_identities',
        'password_history',
        'subscription_usage',
        'user_subscriptions',
        'user_group_members',
        'ai_quota_usage',
        // Audit 4.3.6 (PRIV-05): nur kontobezogene Anpassungen; die der Website haben `user_id` NULL.
        'theme_customizations',
    ];

    /**
     * Tabellen ohne Präfix => Spalte mit der Konto-ID, die beim Löschen auf NULL gesetzt wird; die Zeile bleibt.
     * 4.3.0 (Schema v28): `alert_state.acknowledged_by` (wer einen Alarm bestätigt hat; DOC_PLAN/v4.3/DATA-MODEL.md).
     */
    public const NULLIFY = [
        'alert_state' => 'acknowledged_by',
        // Audit 4.3.6 (PRIV-05): Statistikzeilen bleiben, der Kontobezug geht.
        'page_views' => 'user_id',
        'core_web_vitals' => 'user_id',
    ];

    /**
     * Audit 4.3.6 (PRIV-05): Tabellen ohne Präfix => Spalte mit E-Mail-Adresse oder Benutzername. Gelöscht wird jede Zeile, deren
     * Wert (ohne Groß-/Kleinschreibung) einer Kennung des Kontos entspricht: offene Passwort-Links und Anmeldeversuche.
     */
    public const BY_IDENTIFIER = [
        'password_resets' => 'email',
        'login_attempts' => 'username',
    ];

    /** Audit 4.3.6 (PRIV-05, F8-11): Upload-Ordner eines Mitglieds relativ zu `uploads/` (`%d` = Konto-ID). */
    public const MEMBER_UPLOAD_DIRS = ['member/user-%d', 'editorjs/user-%d'];

    /** Angezeigter Name anonymisierter Kommentare. */
    public const COMMENT_AUTHOR_PLACEHOLDER = 'Gelöschtes Konto';

    /**
     * @param list<string> $identifiers E-Mail-Adresse und Benutzername des Kontos (seit 4.3.6, für BY_IDENTIFIER); leere Werte
     *                                  werden ignoriert
     * @return array<string, int> Tabelle (ohne Präfix) => gelöschte Zeilen (bei NULLIFY: geänderte Zeilen); fehlende
     *                            Tabellen fehlen im Ergebnis
     */
    public static function erase(\PDO $pdo, string $prefix, int $userId, array $identifiers = []): array
    {
        if ($userId <= 0 || preg_match('/^[A-Za-z0-9_]*$/', $prefix) !== 1) {
            return [];
        }

        $deleted = [];
        foreach (self::TABLES as $table) {
            try {
                $statement = $pdo->prepare('DELETE FROM ' . $prefix . $table . ' WHERE user_id = ?');
                $statement->execute([$userId]);
                $deleted[$table] = $statement->rowCount();
            } catch (\PDOException) {
                // Tabelle fehlt (Altinstallation, Funktion nicht aktiv) oder ist durch eine Fremdschlüssel-Regel gesperrt.
            }
        }
        foreach (self::NULLIFY as $table => $column) {
            try {
                $statement = $pdo->prepare('UPDATE ' . $prefix . $table . ' SET ' . $column . ' = NULL WHERE ' . $column . ' = ?');
                $statement->execute([$userId]);
                $deleted[$table] = $statement->rowCount();
            } catch (\PDOException) {
                // Tabelle fehlt (Installation vor v28).
            }
        }

        $identifiers = array_values(array_unique(array_filter(
            array_map(static fn (mixed $value): string => mb_strtolower(trim((string) $value)), $identifiers),
            static fn (string $value): bool => $value !== ''
        )));
        if ($identifiers !== []) {
            $placeholders = implode(', ', array_fill(0, count($identifiers), '?'));
            foreach (self::BY_IDENTIFIER as $table => $column) {
                try {
                    $statement = $pdo->prepare('DELETE FROM ' . $prefix . $table . ' WHERE LOWER(' . $column . ') IN (' . $placeholders . ')');
                    $statement->execute($identifiers);
                    $deleted[$table] = $statement->rowCount();
                } catch (\PDOException) {
                    // Tabelle fehlt.
                }
            }
        }

        return $deleted;
    }

    /**
     * Audit 4.3.6 (PRIV-05, Entscheidung F8-11): löscht die Upload-Ordner des Mitglieds (MEMBER_UPLOAD_DIRS) samt Inhalt und die
     * Zeilen in `media`, deren Pfad darin liegt. Unumkehrbar. `$deleteFolder` (relativer Pfad => erfolgreich) übernimmt zuerst
     * das Löschen über die Mediathek (erzeugte Bildfassungen, Metadaten); was danach noch liegt, löscht diese Methode selbst.
     * Symbolische Verknüpfungen werden entfernt, nie verfolgt; Ordner außerhalb von `$uploadRoot` bleiben unberührt.
     *
     * @param (\Closure(string): bool)|null $deleteFolder
     * @return array{folders: int, files: int, media: int} gelöschte Ordner (je Mitgliedsordner), Dateien und Medienzeilen
     */
    public static function eraseMemberUploads(\PDO $pdo, string $prefix, int $userId, string $uploadRoot, ?\Closure $deleteFolder = null): array
    {
        $result = ['folders' => 0, 'files' => 0, 'media' => 0];
        if ($userId <= 0 || preg_match('/^[A-Za-z0-9_]*$/', $prefix) !== 1) {
            return $result;
        }

        $root = $uploadRoot !== '' ? realpath(rtrim($uploadRoot, '/\\')) : false;
        foreach (self::MEMBER_UPLOAD_DIRS as $pattern) {
            $relative = sprintf($pattern, $userId);
            if ($root !== false) {
                $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $existed = is_dir($absolute) && !is_link($absolute);
                $files = $existed ? self::countFiles($absolute) : 0;
                if ($existed && $deleteFolder !== null) {
                    try {
                        $deleteFolder($relative);
                    } catch (\Throwable) {
                        // Eigenes Löschen unten.
                    }
                    clearstatcache();
                }
                if (is_link($absolute)) {
                    @unlink($absolute);
                } elseif (is_dir($absolute)) {
                    $real = realpath($absolute);
                    if ($real !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                        self::removeTree($real);
                    }
                }
                clearstatcache();
                if ($existed && !file_exists($absolute)) {
                    $result['folders']++;
                    $result['files'] += $files;
                }
            }

            try {
                // Der Pfad besteht nur aus dem festen Muster und der Konto-ID (kein `%` oder `_`), deshalb ohne ESCAPE.
                $statement = $pdo->prepare('DELETE FROM ' . $prefix . 'media WHERE filepath = ? OR filepath LIKE ? OR filepath LIKE ?');
                $statement->execute([$relative, $relative . '/%', '/uploads/' . $relative . '/%']);
                $result['media'] += $statement->rowCount();
            } catch (\PDOException) {
                // Tabelle fehlt.
            }
        }

        return $result;
    }

    /**
     * Zeigt die Adresse auf eine Datei unter `uploads/member/user-<id>/` bzw. `uploads/editorjs/user-<id>/`, die es nicht
     * mehr gibt (Konto endgültig gelöscht)? Inhalte zeigen dann einen Platzhalter statt eines kaputten Bildes (F8-11).
     */
    public static function isRemovedMemberUpload(string $url, ?string $uploadRoot = null): bool
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match('#/uploads/((?:member|editorjs)/user-\d+/[^?\#]+)$#', $path, $matches) !== 1 || str_contains($matches[1], '..')) {
            return false;
        }
        $uploadRoot ??= defined('UPLOAD_PATH') ? (string) UPLOAD_PATH : '';
        if ($uploadRoot === '' || !is_dir($uploadRoot)) {
            return false;
        }

        return !is_file(rtrim($uploadRoot, '/\\') . '/' . rawurldecode($matches[1]));
    }

    private static function countFiles(string $directory): int
    {
        $count = 0;
        try {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($items as $item) {
                if (!$item->isLink() && $item->isFile()) {
                    $count++;
                }
            }
        } catch (\Throwable) {
        }

        return $count;
    }

    private static function removeTree(string $directory): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($directory);
    }

    /**
     * Entfernt Name, E-Mail, IP und Kontobezug aus den Kommentaren eines Kontos und, wenn eine Adresse angegeben ist,
     * aus den Gast-Kommentaren mit genau dieser Adresse. Der Text bleibt. Idempotent.
     *
     * @return int Zahl der geänderten Kommentare; -1, wenn die Tabelle fehlt
     */
    public static function anonymizeComments(\PDO $pdo, string $prefix, int $userId, string $email = ''): int
    {
        if (preg_match('/^[A-Za-z0-9_]*$/', $prefix) !== 1) {
            return 0;
        }
        $email = trim($email);
        $conditions = [];
        $params = [self::COMMENT_AUTHOR_PLACEHOLDER];
        if ($userId > 0) {
            $conditions[] = 'user_id = ?';
            $params[] = $userId;
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            // Nur Gast-Kommentare: Kommentare eines anderen Kontos mit gleicher Adresse gehören diesem Konto.
            $conditions[] = '(user_id IS NULL AND LOWER(author_email) = LOWER(?))';
            $params[] = $email;
        }
        if ($conditions === []) {
            return 0;
        }

        try {
            $statement = $pdo->prepare(
                'UPDATE ' . $prefix . "comments SET user_id = NULL, author = ?, author_email = '', author_ip = '' WHERE "
                . implode(' OR ', $conditions)
            );
            $statement->execute($params);

            return $statement->rowCount();
        } catch (\PDOException) {
            return -1;
        }
    }
}
