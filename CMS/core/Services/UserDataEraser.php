<?php
/**
 * Entfernt beim endgültigen Löschen eines Kontos die Datensätze, die keine Fremdschlüssel-Regel (ON DELETE CASCADE)
 * auf `users` haben und Personenbezug tragen: Sitzungsregister (IP, User-Agent), Passkeys, SSO-Verknüpfungen,
 * Passwort-Verlauf, Abos samt Nutzung, Gruppenzuordnung, KI-Nutzung und kontobezogene Theme-Anpassungen.
 *
 * Audit 4.3.6 (PRIV-05, Entscheidung F8-11): Seitenaufrufe, Core Web Vitals und Funktionsnutzung verlieren den Kontobezug
 * (`user_id` NULL, die Zeile bleibt für die Statistik), offene Passwort-Links und Anmeldeversuche des Kontos werden gelöscht
 * (`erase()` mit den Kennungen aus `accountIdentifiers()`), ebenso die Upload-Ordner `uploads/member/user-<id>` und
 * `uploads/editorjs/user-<id>` samt Medienzeilen (`eraseMemberUploads()`). Beiträge, die solche Bilder einbinden,
 * zeigen statt des Bildes einen Platzhalter (EditorJsRenderer).
 *
 * Bewusst nicht dabei: Bestellungen und Rechnungen (Aufbewahrungspflicht, eigene Hooks `cms_user_deleted` /
 * `dsgvo_delete_data`; nie bezahlte Bestellungen löscht `Payments\UnpaidOrders`), Protokolle (Sicherheitsprotokoll, Audit- und Workflow-Einträge: Nachweis, Fristen unter
 * Einstellungen → Löschfristen), genutzte Testphasen (`Retention\PersonKeyRetention`, 4.6.2), Mail-Queue und Mail-Protokoll (eigene Fristen), Community, Formulare, Newsletter und Feeds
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
     * Tabellen ohne Präfix => Spalte oder Liste von Spalten mit der Konto-ID, die beim Löschen auf NULL gesetzt werden; die Zeile
     * bleibt.
     * 4.3.0 (Schema v28): `alert_state.acknowledged_by` (wer einen Alarm bestätigt hat; DOC_PLAN/v4/4.3-DATA-MODEL.md).
     */
    public const NULLIFY = [
        'alert_state' => 'acknowledged_by',
        // Audit 4.3.6 (PRIV-05): Statistikzeilen bleiben, der Kontobezug geht.
        'page_views' => 'user_id',
        'core_web_vitals' => 'user_id',
        'feature_usage' => 'user_id',
        // 4.5.0: Arbeitsfassungen gehören zum Inhalt und bleiben; `editors_json` leert eraseEditor().
        'content_drafts' => ['created_by', 'updated_by', 'submitted_by'],
        // 4.5.1: Notizen, Freigaben und Pakete bleiben ohne Konto; geplante Pakete gehen vorher auf Entwurf (unscheduleReleases()).
        'content_notes' => ['author_id', 'assignee_id', 'resolved_by'],
        'content_approval_runs' => ['author_id', 'submitted_by'],
        'content_approvals' => ['user_id', 'approval_key'],
        'content_releases' => ['scheduled_by', 'published_by', 'reverted_by', 'created_by'],
        // 4.5.0: Downloads und ihre Versionen bleiben, wer sie angelegt, geändert oder gelöscht hat, steht nicht mehr dabei.
        'downloads_items' => ['created_by', 'updated_by', 'trashed_by'],
        'downloads_versions' => 'created_by',
        // 4.5.3: Ohne das bestätigende Konto legt der Abgleich mit GitHub neue Einträge nur noch als Entwurf an.
        'downloads_images' => 'created_by',
        'downloads_sources' => ['created_by', 'publish_confirmed_by'],
        'downloads_source_runs' => 'user_id',
        // 4.5.2: Einsendungen der Person selbst samt Dateien löscht FeatureHooks\PublicUploadHooks.
        'upload_invitations' => 'created_by',
        'upload_submissions' => 'handled_by',
        // 4.5.4: Ausgeblendete Funde bleiben ausgeblendet. Listenansichten und Protokoll der fremden Ansicht: eraseViews().
        'accessibility_findings' => 'ignored_by',
    ];

    /**
     * 4.5.1: Tabellen der Zusammenarbeit, die auch der Tageslauf bereinigt (eraseRemovedAccounts()); Erwähnungen werden gelöscht. Seit 4.5.3
     * auch Bilder der Downloads, Verbindungen zu GitHub und ihre Berichte, seit 4.5.4 ausgeblendete Funde zur Barrierefreiheit.
     */
    private const COLLABORATION_TABLES = ['content_drafts', 'content_notes', 'content_note_mentions', 'content_approval_runs', 'content_approvals', 'content_releases',
        'downloads_images', 'downloads_sources', 'downloads_source_runs', 'accessibility_findings'];

    /** 4.5.4: Tabellen mit Kontobezug, bei denen ein geleertes Feld nicht genügt (eraseViews()); auch sie bereinigt der Tageslauf. */
    private const VIEW_TABLES = ['admin_list_views' => ['user_id'], 'view_as_sessions' => ['admin_id', 'target_id']];

    /** Tabellen mit der Liste der Bearbeiter in `editors_json`. */
    private const EDITOR_TABLES = ['content_drafts', 'content_approval_runs'];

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
     * Audit 4.3.6 (PRIV-05): Kennungen eines Kontos für BY_IDENTIFIER. Neben Adresse und Benutzername auch die Schlüssel, unter
     * denen Auth und AuthManager Anmeldeversuche und Sperren mit IP-Adresse speichern (`uid:<id>`, `user:<id>`,
     * `login:<name>`, `regname:<name>`, `regnotice:<adresse>`). Kennungen über Security::RATE_LIMIT_IDENTIFIER_MAX_LENGTH
     * stehen dort als SHA-256 (Security::normalizeRateLimitIdentifier()); sie werden ebenso umgerechnet, in der Schreibweise
     * des Kontos und klein geschrieben.
     *
     * @return list<string>
     */
    public static function accountIdentifiers(int $userId, string $email, string $username): array
    {
        $email = trim($email);
        $username = trim($username);
        $plain = [$email, $username, mb_strtolower($email, 'UTF-8'), mb_strtolower($username, 'UTF-8')];
        if ($userId > 0) {
            array_push($plain, 'uid:' . $userId, 'user:' . $userId);
        }
        foreach (['login:' => [$email, $username], 'ldap:' => [$email, $username], 'regname:' => [$username], 'regnotice:' => [$email]] as $prefix => $values) {
            foreach ($values as $value) {
                if ($value !== '') {
                    $plain[] = $prefix . mb_strtolower($value, 'UTF-8');
                }
            }
        }

        $identifiers = [];
        foreach ($plain as $value) {
            if ($value === '' || str_ends_with($value, ':')) {
                continue;
            }
            $identifiers[] = $value;
            $identifiers[] = \CMS\Security::normalizeRateLimitIdentifier($value);
        }

        return array_values(array_unique($identifiers));
    }

    /**
     * @param list<string> $identifiers E-Mail-Adresse und Benutzername des Kontos (seit 4.3.6 accountIdentifiers()) (seit 4.3.6, für BY_IDENTIFIER); leere Werte
     *                                  werden ignoriert
     * @param (\Closure(array{id: int, title: string, scheduled_at: string, created_by: int}): mixed)|null $announceRelease seit 4.5.1, je
     *                                  geplantem Paket dieses Kontos, das auf Entwurf geht (CollaborationData::notifyUnscheduled())
     * @return array<string, int> Tabelle (ohne Präfix) => gelöschte Zeilen (bei NULLIFY: geleerte Felder); fehlende
     *                            Tabellen fehlen im Ergebnis
     */
    public static function erase(\PDO $pdo, string $prefix, int $userId, array $identifiers = [], ?\Closure $announceRelease = null): array
    {
        if ($userId <= 0 || preg_match('/^[A-Za-z0-9_]*$/', $prefix) !== 1) {
            return [];
        }

        $deleted = [];
        foreach (self::TABLES as $table) {
            $deleted += self::deleteRows($pdo, $prefix, $table, $userId);
        }
        foreach (array_diff_key(self::NULLIFY, array_flip(self::COLLABORATION_TABLES)) as $table => $columns) {
            $deleted += self::nullify($pdo, $prefix, $table, (array) $columns, $userId);
        }
        $deleted += self::eraseCollaboration($pdo, $prefix, $userId, $announceRelease);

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
     * Nimmt das Konto aus den Bearbeiterlisten (`editors_json`) der Arbeitsfassungen und Freigabedurchläufe (4.5.1). Geschrieben wird nur,
     * wenn die Liste noch die gelesene ist; hat dazwischen jemand gespeichert, beginnt der Schritt von vorn.
     */
    private static function eraseEditor(\PDO $pdo, string $prefix, string $table, int $userId): void
    {
        try {
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $select = $pdo->prepare("SELECT id, editors_json FROM {$prefix}{$table} WHERE editors_json LIKE ?");
                $select->execute(['%' . $userId . '%']);
                $update = $pdo->prepare("UPDATE {$prefix}{$table} SET editors_json = ? WHERE id = ? AND editors_json = ?");
                $changedMeanwhile = false;
                foreach ($select->fetchAll(\PDO::FETCH_NUM) as [$id, $json]) {
                    $editors = json_decode((string) $json, true);
                    if (!is_array($editors)) {
                        continue;
                    }
                    $kept = array_values(array_filter($editors, static fn (mixed $editor): bool => !is_scalar($editor) || (int) $editor !== $userId));
                    if (count($kept) !== count($editors)) {
                        $update->execute([(string) json_encode($kept), $id, $json]);
                        $changedMeanwhile = $changedMeanwhile || $update->rowCount() === 0;
                    }
                }
                if (!$changedMeanwhile) {
                    return;
                }
            }
        } catch (\PDOException) {
            // Tabelle fehlt (Datenbank-Update steht aus).
        }
    }

    /**
     * 4.5.1: Ein geplantes Paket handelt mit den Rechten des planenden Kontos. Ohne dieses Konto geht es auf Entwurf, der Termin entfällt.
     * Die Bedingung im UPDATE entscheidet, falls das Paket gerade erscheint.
     *
     * @param (\Closure(array{id: int, title: string, scheduled_at: string, created_by: int}): mixed)|null $announce
     */
    private static function unscheduleReleases(\PDO $pdo, string $prefix, int $userId, ?\Closure $announce): void
    {
        $withdrawn = [];
        try {
            $select = $pdo->prepare("SELECT id, title, scheduled_at, created_by FROM {$prefix}content_releases WHERE scheduled_by = ? AND status = 'scheduled' ORDER BY id");
            $select->execute([$userId]);
            $update = $pdo->prepare("UPDATE {$prefix}content_releases SET status = 'draft', scheduled_at = NULL, scheduled_by = NULL, attempts = 0 WHERE id = ? AND scheduled_by = ? AND status = 'scheduled'");
            foreach ($select->fetchAll(\PDO::FETCH_NUM) as [$id, $title, $scheduledAt, $createdBy]) {
                $update->execute([$id, $userId]);
                if ($update->rowCount() > 0) {
                    $withdrawn[] = ['id' => (int) $id, 'title' => (string) $title, 'scheduled_at' => (string) $scheduledAt, 'created_by' => (int) $createdBy === $userId ? 0 : (int) $createdBy];
                }
            }
        } catch (\PDOException) {
            // Tabelle fehlt (Installation vor v32).
        }
        foreach ($announce !== null ? $withdrawn : [] as $release) {
            try {
                $announce($release);
            } catch (\Throwable) {
                // Die Mitteilung darf das Löschen nicht aufhalten.
            }
        }
    }

    /**
     * Tageslauf (4.5.1): Nummern gelöschter Konten in den Tabellen aus COLLABORATION_TABLES und VIEW_TABLES, falls das Löschen abgebrochen ist.
     *
     * @param (\Closure(array{id: int, title: string, scheduled_at: string, created_by: int}): mixed)|null $announceRelease
     * @return list<int> bereinigte Kontonummern
     */
    public static function eraseRemovedAccounts(\PDO $pdo, string $prefix, ?\Closure $announceRelease = null): array
    {
        if (preg_match('/^[A-Za-z0-9_]*$/', $prefix) !== 1) {
            return [];
        }
        $ids = [];
        foreach ([...self::COLLABORATION_TABLES, ...array_keys(self::VIEW_TABLES)] as $table) {
            $columns = $table === 'content_note_mentions' ? ['user_id'] : (array) (self::VIEW_TABLES[$table] ?? self::NULLIFY[$table] ?? []);
            foreach ($columns as $column) {
                try {
                    $rows = $pdo->query("SELECT DISTINCT t.{$column} FROM {$prefix}{$table} t WHERE t.{$column} > 0 AND NOT EXISTS (SELECT 1 FROM {$prefix}users u WHERE u.id = t.{$column})");
                    array_push($ids, ...array_map(intval(...), $rows !== false ? $rows->fetchAll(\PDO::FETCH_COLUMN) : []));
                } catch (\PDOException) {
                    // Tabelle fehlt.
                }
            }
        }
        $editors = [];
        foreach (self::EDITOR_TABLES as $table) {
            try {
                $rows = $pdo->query("SELECT DISTINCT editors_json FROM {$prefix}{$table} WHERE editors_json <> '[]'");
                while ($rows !== false && is_string($json = $rows->fetchColumn())) {
                    $editors += array_fill_keys(array_filter(array_map(intval(...), array_filter((array) json_decode($json, true), is_scalar(...)))), true);
                }
            } catch (\PDOException) {
                // Tabelle fehlt.
            }
        }
        foreach (array_chunk(array_keys($editors), 500) as $chunk) {
            try {
                $rows = $pdo->query("SELECT id FROM {$prefix}users WHERE id IN (" . implode(', ', $chunk) . ')');
                array_push($ids, ...array_diff($chunk, array_map(intval(...), $rows !== false ? $rows->fetchAll(\PDO::FETCH_COLUMN) : $chunk)));
            } catch (\PDOException) {
                // Ohne Kontotabelle gilt kein Konto als gelöscht.
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        foreach ($ids as $userId) {
            self::eraseCollaboration($pdo, $prefix, $userId, $announceRelease);
        }

        return $ids;
    }

    /**
     * Kontobezug in den Tabellen aus COLLABORATION_TABLES und VIEW_TABLES entfernen.
     *
     * @return array<string, int> Tabelle => gelöschte Zeilen bzw. geleerte Felder
     */
    private static function eraseCollaboration(\PDO $pdo, string $prefix, int $userId, ?\Closure $announceRelease): array
    {
        self::unscheduleReleases($pdo, $prefix, $userId, $announceRelease);
        $erased = [];
        foreach (self::COLLABORATION_TABLES as $table) {
            $erased += $table === 'content_note_mentions'
                ? self::deleteRows($pdo, $prefix, $table, $userId)
                : self::nullify($pdo, $prefix, $table, (array) self::NULLIFY[$table], $userId);
        }
        foreach (self::EDITOR_TABLES as $table) {
            self::eraseEditor($pdo, $prefix, $table, $userId);
        }

        return $erased + self::eraseViews($pdo, $prefix, $userId);
    }

    /**
     * 4.5.4: Eigene Listenansichten löschen, geteilte ohne Konto behalten. Im Protokoll der fremden Ansicht entfallen beim angesehenen Konto
     * Bezug und Grund, beim Admin Bezug und Name. Jede Tabelle hat ihren eigenen Schritt; was scheitert, holt der Tageslauf nach.
     *
     * @param int|null $userId null: alle Konten, die es nicht mehr gibt (nach dem Einspielen einer älteren Sicherung)
     * @return array<string, int> Tabelle => gelöschte und geänderte Zeilen; fehlende Tabellen fehlen
     */
    public static function eraseViews(\PDO $pdo, string $prefix, ?int $userId): array
    {
        if (($userId !== null && $userId <= 0) || preg_match('/^[A-Za-z0-9_]*$/', $prefix) !== 1) {
            return [];
        }
        $account = static fn (string $table, string $column): string => $userId !== null
            ? "{$column} = {$userId}"
            : "{$column} IS NOT NULL AND NOT EXISTS (SELECT 1 FROM {$prefix}users u WHERE u.id = {$prefix}{$table}.{$column})";
        $name = $pdo->quote(self::COMMENT_AUTHOR_PLACEHOLDER);
        $steps = [
            'admin_list_views' => [
                "DELETE FROM {$prefix}admin_list_views WHERE is_shared = 0 AND " . $account('admin_list_views', 'user_id'),
                "UPDATE {$prefix}admin_list_views SET user_id = NULL WHERE is_shared = 1 AND " . $account('admin_list_views', 'user_id'),
            ],
            'view_as_sessions' => [
                "UPDATE {$prefix}view_as_sessions SET target_id = NULL, reason = '' WHERE " . $account('view_as_sessions', 'target_id'),
                "UPDATE {$prefix}view_as_sessions SET admin_id = NULL, admin_name = {$name} WHERE " . $account('view_as_sessions', 'admin_id'),
            ],
        ];
        $erased = [];
        foreach ($steps as $table => $statements) {
            foreach ($statements as $sql) {
                try {
                    $erased[$table] = ($erased[$table] ?? 0) + (int) $pdo->exec($sql);
                } catch (\PDOException) {
                    // Tabelle fehlt (Datenbank-Update steht aus) oder ist gerade gesperrt.
                }
            }
        }

        return $erased;
    }

    /** @return array<string, int> */
    private static function deleteRows(\PDO $pdo, string $prefix, string $table, int $userId): array
    {
        try {
            $statement = $pdo->prepare('DELETE FROM ' . $prefix . $table . ' WHERE user_id = ?');
            $statement->execute([$userId]);

            return [$table => $statement->rowCount()];
        } catch (\PDOException) {
            // Tabelle fehlt (Altinstallation, Funktion nicht aktiv) oder ist durch eine Fremdschlüssel-Regel gesperrt.
            return [];
        }
    }

    /**
     * @param list<string> $columns
     * @return array<string, int>
     */
    private static function nullify(\PDO $pdo, string $prefix, string $table, array $columns, int $userId): array
    {
        $erased = [];
        foreach ($columns as $column) {
            try {
                // Der Download zeigt sein Änderungsdatum öffentlich; das Löschen eines Kontos ist keine Änderung.
                $keep = $table === 'downloads_items' ? ', updated_at = updated_at' : '';
                $statement = $pdo->prepare('UPDATE ' . $prefix . $table . ' SET ' . $column . ' = NULL' . $keep . ' WHERE ' . $column . ' = ?');
                $statement->execute([$userId]);
                $erased[$table] = ($erased[$table] ?? 0) + $statement->rowCount();
            } catch (\PDOException) {
                // Tabelle fehlt (Installation vor v28).
            }
        }

        return $erased;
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
     *
     * Nur Adressen dieser Website (ohne Host oder mit dem Host von SITE_URL bzw. `$siteHost`); Bilder fremder Server bleiben.
     * Der Pfad wird vor der Prüfung dekodiert; `..`, `%`, Backslash, Steuerzeichen und leere Segmente gelten nie als entfernt,
     * damit der Platzhalter nichts über Dateien außerhalb des Mitgliedsordners verrät.
     */
    public static function isRemovedMemberUpload(string $url, ?string $uploadRoot = null, ?string $siteHost = null): bool
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== '') {
            $siteHost ??= defined('SITE_URL') ? (string) parse_url((string) SITE_URL, PHP_URL_HOST) : '';
            if ($siteHost === '' || $host !== strtolower($siteHost)) {
                return false;
            }
        }
        $path = rawurldecode((string) ($parts['path'] ?? ''));
        if (preg_match('#^(?:/[^/]+)*/uploads/((?:member|editorjs)/user-\d+/[^/][^?\#]*)$#D', $path, $matches) !== 1) {
            return false;
        }
        $relative = $matches[1];
        if (str_contains($relative, '..') || str_contains($relative, '%') || str_contains($relative, '\\') || str_contains($relative, '//')
            || preg_match('/[\x00-\x1f\x7f]/', $relative) === 1) {
            return false;
        }
        $uploadRoot ??= defined('UPLOAD_PATH') ? (string) UPLOAD_PATH : '';
        $root = $uploadRoot !== '' ? realpath(rtrim($uploadRoot, '/\\')) : false;
        if ($root === false || !is_dir($root)) {
            return false;
        }
        $file = $root . '/' . $relative;
        // Liegt der Ordner (noch) außerhalb des Upload-Verzeichnisses (symbolische Verknüpfung), entscheidet nicht diese Datei.
        $parent = realpath(dirname($file));
        if ($parent !== false && !str_starts_with($parent . '/', $root . '/')) {
            return false;
        }

        return !is_file($file);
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
