<?php
/**
 * Sammelt für die Selbstauskunft (`MemberService::exportUserData()`, `/member/privacy`) die Personendaten des Kontos
 * aus Kern-Tabellen, die kein Funktionsbereich über `cms_member_export_data` beisteuert: Kommentare, Favoriten,
 * Benachrichtigungen, Nachrichten, Bestellungen, Abos samt Nutzung, Feed-Abos, Gruppen, SSO-Verknüpfungen, Passkeys,
 * Sitzungen, Arbeitsfassungen (seit 4.5.0, ohne Inhalt), Downloads (seit 4.5.0, seit 4.5.3 mit Screenshots und Verbindungen zu GitHub), Notizen, Freigaben und Release-Pakete (seit 4.5.1), Einträge im Audit- und Sicherheitsprotokoll (seit 4.4.6) und
 * KI-Nutzung (Zähler je Zeitraum und Anbieter, keine Eingaben).
 *
 * Ausgegeben werden nur benannte Spalten. Geheimnisse und technische Schlüssel bleiben draußen (Sitzungs-ID und
 * -Inhalt, Passkey-Schlüssel, Kennungen beim Zahlungsanbieter). Je Abschnitt höchstens MAX_ROWS Zeilen, neueste zuerst;
 * gekürzte Abschnitte stehen in `_truncated`. Fehlende Tabellen (Altinstallation, Funktion nie genutzt) werden
 * übersprungen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

if (!defined('ABSPATH')) {
    exit;
}

final class UserDataExporter
{
    public const MAX_ROWS = 5000;

    /** Steht die Nummer in `editors_json` („[3,7]“)? */
    private const IS_EDITOR = "INSTR(REPLACE(REPLACE(REPLACE(REPLACE(editors_json, ' ', ''), '\"', ''), '[', ','), ']', ','), REPLACE(',#,', '#', ?)) > 0";

    /**
     * Abschnitt => [Tabelle ohne Präfix, Spalten, Bedingung für das Konto, Bedingung zusätzlich über die bestätigte
     * E-Mail-Adresse oder null, Sortierspalte]. `?` in den Bedingungen steht für die Konto-ID bzw. die Adresse.
     */
    public const SECTIONS = [
        'comments' => ['comments', ['id', 'post_id', 'author', 'author_email', 'author_ip', 'content', 'status', 'post_date', 'modified_at', 'edited_at'], 'user_id = ?', 'author_email = ?', 'id'],
        'favorites' => ['favorites', ['post_id', 'created_at'], 'user_id = ?', null, 'id'],
        'notification_history' => ['notifications', ['type', 'title', 'message', 'url', 'event_count', 'is_read', 'read_at', 'created_at'], 'user_id = ?', null, 'id'],
        'messages' => ['messages', ['id', 'sender_id', 'recipient_id', 'subject', 'body', 'is_read', 'read_at', 'parent_id', 'created_at'], '(sender_id = ? OR recipient_id = ?)', null, 'id'],
        'orders' => ['orders', ['order_number', 'plan_id', 'customer_name', 'customer_email', 'forename', 'lastname', 'company', 'email', 'phone', 'street', 'zip', 'city', 'country', 'contact_data', 'notes', 'amount', 'tax_amount', 'total_amount', 'currency', 'status', 'payment_method', 'billing_cycle', 'provider', 'paid_at', 'created_at', 'updated_at'], 'user_id = ?', '(email = ? OR customer_email = ?)', 'id'],
        'subscriptions' => ['user_subscriptions', ['plan_id', 'status', 'billing_cycle', 'start_date', 'end_date', 'next_billing_date', 'current_period_end', 'cancelled_at', 'provider', 'access_since', 'paused_at', 'created_at', 'updated_at'], 'user_id = ?', null, 'id'],
        // 4.6.2: genutzte Testphase, auch die eines gelöschten Kontos mit demselben bestätigten Postfach. Der Prüfwert steht nicht dabei.
        'trial_uses' => ['trial_uses', ['plan_id', 'started_at', 'ends_at', 'converted_at'], 'user_id = ?', '(user_id IS NULL AND person_key = ?)', 'id'],
        'subscription_usage' => ['subscription_usage', ['resource_type', 'current_count', 'last_updated'], 'user_id = ?', null, 'id'],
        'feed_subscriptions' => ['feeds_subscriptions', ['source_ids', 'frequency', 'daily_mode', 'weekly_day', 'weekly_time', 'language', 'is_active', 'last_sent_at', 'created_at', 'updated_at'], 'user_id = ?', null, 'id'],
        'groups' => ['user_group_members', ['group_id', 'joined_at'], 'user_id = ?', null, 'id'],
        'sso_identities' => ['user_identities', ['provider', 'tenant_id', 'subject', 'email_at_link', 'provisioned', 'linked_at', 'last_login_at'], 'user_id = ?', null, 'id'],
        'passkeys' => ['passkey_credentials', ['name', 'aaguid', 'user_verified', 'created_at', 'last_used_at'], 'user_id = ?', null, 'id'],
        'sessions' => ['sessions', ['ip_address', 'user_agent', 'created_at', 'last_activity', 'expires_at'], 'user_id = ?', null, 'last_activity'],
        'ai_usage' => ['ai_quota_usage', ['scope_name', 'period_key', 'provider_id', 'request_count', 'character_count', 'created_at', 'updated_at'], 'user_id = ?', null, 'id'],
        // 4.4.6: Protokolle zum eigenen Konto. Beschreibungen nur bei Anmeldeereignissen; die übrigen nennen bei Redaktion und
        // Verwaltung andere Personen.
        'activity_log' => ['audit_log', ['category', 'action', 'description', 'ip_address', 'user_agent', 'created_at'], 'user_id = ?', null, 'id'],
        'security_log' => ['security_log', ['action', 'request_uri', 'ip_address', 'user_agent', 'created_at'], 'user_id = ?', null, 'id'],
        // 4.4.0 (V44-04): Integrationen der API, die das Konto angelegt hat, ohne Geheimnis.
        'api_integrations' => ['api_clients', ['name', 'description', 'kind', 'status', 'created_at'], 'created_by = ?', null, 'id'],
        // 4.5.0: Arbeitsfassungen, an denen das Konto beteiligt war, ohne Inhalt.
        'content_drafts' => ['content_drafts', ['entity_type', 'entity_id', 'locale', 'status', 'created_at', 'updated_at', 'submitted_at'],
            '(created_by = ? OR updated_by = ? OR submitted_by = ? OR ' . self::IS_EDITOR . ')', null, 'id'],
        // 4.5.0: Downloads und Versionen, die das Konto angelegt, geändert oder in den Papierkorb gelegt hat.
        'downloads' => ['downloads_items', ['id', 'title', 'status', 'created_at', 'updated_at', 'trashed_at'], '(created_by = ? OR updated_by = ? OR trashed_by = ?)', null, 'id'],
        'download_versions' => ['downloads_versions', ['download_id', 'version', 'file_name', 'created_at'], 'created_by = ?', null, 'id'],
        // 4.5.3: hinzugefügte Screenshots, angelegte oder zum Veröffentlichen freigegebene Verbindungen zu GitHub und gestartete Abgleiche.
        'download_images' => ['downloads_images', ['download_id', 'created_at'], 'created_by = ?', null, 'id'],
        'download_sources' => ['downloads_sources', ['provider', 'owner', 'repo', 'ref_name', 'sub_path', 'created_at'], '(created_by = ? OR publish_confirmed_by = ?)', null, 'id'],
        'download_source_runs' => ['downloads_source_runs', ['source_id', 'mode', 'result', 'started_at', 'finished_at'], 'user_id = ?', null, 'id'],
        // 4.5.1: eigene Notizen mit Text; der Auszug aus dem Inhalt ist fremder Text und fehlt.
        'content_notes' => ['content_notes', ['content_type', 'content_id', 'locale', 'body', 'due_on', 'status', 'created_at', 'edited_at'], 'author_id = ?', null, 'id'],
        // Zugewiesene Aufgaben ohne Text, den hat jemand anders geschrieben.
        'content_tasks' => ['content_notes', ['content_type', 'content_id', 'locale', 'due_on', 'status', 'created_at', 'resolved_at'], 'assignee_id = ?', null, 'id'],
        'content_approval_runs' => ['content_approval_runs', ['content_type', 'content_id', 'locale', 'status', 'submitted_at', 'finished_at'],
            '(author_id = ? OR submitted_by = ? OR ' . self::IS_EDITOR . ')', null, 'id'],
        'content_releases' => ['content_releases', ['title', 'status', 'scheduled_at', 'published_at', 'reverted_at', 'created_at'],
            '(created_by = ? OR scheduled_by = ? OR published_by = ? OR reverted_by = ?)', null, 'id'],
        // 4.5.2: Einsendungen über die Upload-Seite, auch ohne Konto über die bestätigte Adresse.
        'upload_submissions' => ['upload_submissions', ['reference', 'sender_name', 'sender_email', 'message', 'status', 'created_at', 'handled_at'], 'user_id = ?', 'sender_email = ?', 'id'],
        // Angelegte und über die bestätigte Adresse erhaltene Einladungen, ohne Adresse und Link: Sie können eine andere Person betreffen.
        'upload_invitations' => ['upload_invitations', ['label', 'max_submissions', 'used_submissions', 'expires_at', 'revoked_at', 'created_at'], 'created_by = ?', 'email = ?', 'id'],
        // 4.5.4: eigene Listenansichten mit ihren Filtern.
        'admin_list_views' => ['admin_list_views', ['list_key', 'name', 'is_shared', 'state_json', 'created_at', 'updated_at'], 'user_id = ?', null, 'id'],
        // Selbst gestartete Ansichten fremder Konten nur mit Zeit: Grund und Wege betreffen die andere Person.
        'view_as_started' => ['view_as_sessions', ['started_at', 'ended_at'], 'admin_id = ?', null, 'id'],
    ];

    /**
     * Abschnitte, deren Angaben zum Inhalt in einer zweiten Tabelle stehen (4.5.1): Abschnitt => [Tabelle, Spalten, zweite Tabelle, Verweis
     * darauf], seit 4.5.2 wahlweise dazu Bedingung für das Konto (sonst `t.user_id = ?`) und über die bestätigte Adresse.
     */
    public const JOINED_SECTIONS = [
        'content_mentions' => ['content_note_mentions', ['p.content_type', 'p.content_id', 'p.locale', 'p.created_at'], 'content_notes', 'note_id'],
        'content_approvals' => ['content_approvals', ['p.content_type', 'p.content_id', 'p.locale', 't.position', 't.stage_name', 't.decision', 't.comment', 't.created_at'], 'content_approval_runs', 'run_id'],
        'upload_files' => ['upload_files', ['p.reference', 't.original_name', 't.size_bytes', 'p.created_at'], 'upload_submissions', 'submission_id', 'p.user_id = ?', 'p.sender_email = ?'],
    ];

    /** Spalten, die auf großen Tabellen erst das Datenbank-Update ergänzt (4.6.2); ohne sie kommt der Abschnitt ohne diese Angaben. */
    private const LATE_COLUMNS = ['access_since', 'paused_at'];

    /**
     * Ohne Konto (`$userId` 0, Auskunft per Post oder E-Mail) nur die Abschnitte mit Adressbezug (Gast-Kommentare,
     * Gast-Bestellungen) über `$matchEmail`.
     *
     * @param string $matchEmail bestätigte Adresse des Kontos oder '' (dann zählt nur die Konto-ID)
     * @return array<string, mixed> Abschnitt => Zeilen; fehlende Tabellen fehlen im Ergebnis
     */
    public static function collect(\PDO $pdo, string $prefix, int $userId, string $matchEmail = '', int $maxRows = self::MAX_ROWS): array
    {
        $matchEmail = trim($matchEmail);
        if (($userId <= 0 && $matchEmail === '') || preg_match('/^[A-Za-z0-9_]*$/', $prefix) !== 1) {
            return [];
        }

        $maxRows = max(1, $maxRows);
        $export = [];
        $truncated = [];
        foreach (self::SECTIONS as $section => [$table, $columns, $userCondition, $emailCondition, $order]) {
            $match = $section === 'trial_uses' ? Access\PersonKey::forEmail($matchEmail) : $matchEmail;
            if ($userId <= 0) {
                if ($emailCondition === null) {
                    continue;
                }
                $where = $emailCondition;
                $params = array_fill(0, substr_count($emailCondition, '?'), $match);
            } else {
                $where = $userCondition;
                $params = array_fill(0, substr_count($userCondition, '?'), $userId);
                if ($emailCondition !== null && $matchEmail !== '') {
                    $where = '(' . $userCondition . ') OR ' . $emailCondition;
                    $params = array_merge($params, array_fill(0, substr_count($emailCondition, '?'), $match));
                }
            }

            $read = static function (array $columns) use ($pdo, $prefix, $table, $where, $params, $order, $maxRows): array {
                $statement = $pdo->prepare(
                    'SELECT ' . implode(', ', $columns) . ' FROM ' . $prefix . $table
                    . ' WHERE ' . $where . ' ORDER BY ' . $order . ' DESC LIMIT ' . ($maxRows + 1)
                );
                $statement->execute($params);

                return $statement->fetchAll(\PDO::FETCH_ASSOC);
            };
            try {
                $rows = $read($columns);
            } catch (\PDOException) {
                $known = array_diff($columns, self::LATE_COLUMNS);
                if (count($known) === count($columns)) {
                    continue;
                }
                try {
                    $rows = $read($known);
                } catch (\PDOException) {
                    continue;
                }
            }

            if (count($rows) > $maxRows) {
                $rows = array_slice($rows, 0, $maxRows);
                $truncated[] = $section;
            }
            if ($section === 'activity_log') {
                $rows = array_map(static fn (array $row): array => $row['category'] === 'auth' ? $row : ['description' => null] + $row, $rows);
            }
            if ($section === 'api_integrations') {
                // Die Tabelle speichert Unix-Zeiten; in der Auskunft steht ein lesbares Datum.
                $rows = array_map(static fn (array $row): array => ctype_digit((string) $row['created_at']) ? ['created_at' => date('Y-m-d H:i:s', (int) $row['created_at'])] + $row : $row, $rows);
            }
            $export[$section] = $rows;
        }

        foreach (self::JOINED_SECTIONS as $section => $definition) {
            [$table, $columns, $parent, $reference] = $definition;
            $where = [];
            $params = [];
            if ($userId > 0) {
                $where[] = $definition[4] ?? 't.user_id = ?';
                $params[] = $userId;
            }
            if (isset($definition[5]) && $matchEmail !== '') {
                $where[] = $definition[5];
                $params[] = $matchEmail;
            }
            if ($where === []) {
                continue;
            }
            try {
                $statement = $pdo->prepare(
                    'SELECT ' . implode(', ', $columns) . ' FROM ' . $prefix . $table . ' t INNER JOIN ' . $prefix . $parent . ' p ON p.id = t.' . $reference
                    . ' WHERE ' . implode(' OR ', $where) . ' ORDER BY t.id DESC LIMIT ' . ($maxRows + 1)
                );
                $statement->execute($params);
                $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
            } catch (\PDOException) {
                continue;
            }
            if (count($rows) > $maxRows) {
                $rows = array_slice($rows, 0, $maxRows);
                $truncated[] = $section;
            }
            $export[$section] = $rows;
        }

        if ($userId > 0) {
            try {
                [$export['view_as_sessions'], $cut] = self::viewsOfAccount($pdo, $prefix, $userId, $maxRows);
                if ($cut) {
                    $truncated[] = 'view_as_sessions';
                }
            } catch (\PDOException) {
                unset($export['view_as_sessions']);
            }
        }

        if ($truncated !== []) {
            $export['_truncated'] = $truncated;
        }

        return $export;
    }

    /**
     * 4.5.4 (D45-61): Wann jemand aus der Verwaltung die Website als dieses Konto angesehen hat, mit Grund und aufgerufenen Wegen. Wer es war,
     * steht nicht dabei. Die Zeilengrenze gilt für Ansichten und für alle Aufrufe zusammen.
     *
     * @return array{0: list<array<string, mixed>>, 1: bool} Ansichten, gekürzt
     */
    private static function viewsOfAccount(\PDO $pdo, string $prefix, int $userId, int $maxRows): array
    {
        $read = static function (string $sql) use ($pdo, $userId, $maxRows, &$cut): array {
            $statement = $pdo->prepare($sql . ' LIMIT ' . ($maxRows + 1));
            $statement->execute([$userId]);
            $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
            $cut = $cut || count($rows) > $maxRows;

            return array_slice($rows, 0, $maxRows);
        };
        $cut = false;
        $views = [];
        foreach ($read("SELECT id, started_at, ended_at, reason FROM {$prefix}view_as_sessions WHERE target_id = ? ORDER BY id DESC") as $row) {
            $views[(int) $row['id']] = ['viewed_by' => 'Administrator', 'started_at' => $row['started_at'], 'ended_at' => $row['ended_at'], 'reason' => $row['reason'], 'requests' => []];
        }
        foreach ($views === [] ? [] : $read("SELECT r.view_id, r.requested_at, r.path, r.result FROM {$prefix}view_as_requests r INNER JOIN {$prefix}view_as_sessions s ON s.id = r.view_id WHERE s.target_id = ? ORDER BY r.id DESC") as $row) {
            $view = (int) $row['view_id'];
            unset($row['view_id']);
            if (isset($views[$view])) {
                $views[$view]['requests'][] = $row;
            }
        }

        return [array_values($views), $cut];
    }
}
