<?php
/**
 * Entfernt beim endgültigen Löschen eines Kontos die Datensätze, die keine Fremdschlüssel-Regel (ON DELETE CASCADE)
 * auf `users` haben und Personenbezug tragen: Sitzungsregister (IP, User-Agent), Passkeys, SSO-Verknüpfungen,
 * Passwort-Verlauf, Abos samt Nutzung, Gruppenzuordnung und KI-Nutzung.
 *
 * Bewusst nicht dabei: Bestellungen und Rechnungen (Aufbewahrungspflicht, eigene Hooks `cms_user_deleted` /
 * `dsgvo_delete_data`), Protokolle (Nachweis), Community, Formulare, Newsletter und Feeds (eigene Hooks) sowie
 * Beiträge und Seiten (Inhalt bleibt, siehe Datenschutz-Einstellungen).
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
    ];

    /**
     * Tabellen ohne Präfix => Spalte mit der Konto-ID, die beim Löschen auf NULL gesetzt wird; die Zeile bleibt.
     * 4.3.0 (Schema v28): `alert_state.acknowledged_by` (wer einen Alarm bestätigt hat; DOC_PLAN/v4.3/DATA-MODEL.md).
     */
    public const NULLIFY = [
        'alert_state' => 'acknowledged_by',
    ];

    /** Angezeigter Name anonymisierter Kommentare. */
    public const COMMENT_AUTHOR_PLACEHOLDER = 'Gelöschtes Konto';

    /**
     * @return array<string, int> Tabelle (ohne Präfix) => gelöschte Zeilen (bei NULLIFY: geänderte Zeilen); fehlende
     *                            Tabellen fehlen im Ergebnis
     */
    public static function erase(\PDO $pdo, string $prefix, int $userId): array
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

        return $deleted;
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
