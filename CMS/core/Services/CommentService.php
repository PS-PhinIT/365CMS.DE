<?php
/**
 * CommentService – Kommentarverwaltung (Frontend + Moderation)
 *
 * Verantwortlich für:
 * - Erstellen neuer Kommentare (pending)
 * - Laden freigegebener Kommentare je Beitrag
 * - Moderation im Admin (approve/spam/trash/delete)
 * - Benachrichtigung per Mail bei neuen wartenden Kommentaren
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Logger;
use CMS\Security;

if (!defined('ABSPATH')) {
    exit;
}

class CommentService
{
    private const MAX_AUTHOR_LENGTH = 100;
    private const MAX_EMAIL_LENGTH = 150;
    private const MAX_CONTENT_LENGTH = 5000;
    private const MAX_LIST_LIMIT = 200;
    /** Kommentare je Seite unter einem Beitrag (`?cpage=N`), Audit 4.3.6 PERF-07. */
    public const COMMENTS_PER_PAGE = 50;
    /** Audit 4.3.6 (PERF-03): c.id als Gleichstand-Regel, damit Seiten mit gleichem Datum stabil bleiben. */
    private const LIST_ORDER = 'c.post_date DESC, c.id DESC';
    private const MAX_FILTER_SEARCH_LENGTH = 80;
    /** Unsichtbare Lockfelder des Kommentarformulars (ausgefüllt = Bot). */
    public const HONEYPOT_FIELDS = ['comment_hp', 'url'];
    /** Formularschlüssel der signierten Startzeit: `FormSpamGuard::timestampToken(START_TOKEN_PREFIX . $postId)`. */
    public const START_TOKEN_PREFIX = 'comment-post|';
    private const FLOOD_WINDOW_MINUTES = 15;
    private const MAX_COMMENTS_PER_WINDOW = 5;
    /** Aktion der Platzreservierung in `login_attempts` (RACE-02). */
    public const RATE_LIMIT_ACTION = 'comment';
    private const IP_RETENTION_BATCH_SIZE = 500;
    private const IP_RETENTION_MAX_BATCHES = 40;

    /** Kommentar-IPs nach Ablauf der Frist kürzen (IPv4 /24, IPv6 /48) bzw. entfernen. */
    public const IP_RETENTION_ANONYMIZE = 'anonymize';
    public const IP_RETENTION_REMOVE = 'remove';

    /**
     * Bereits gekürzte Adressen (Fixpunkte von anonymizeIpAddress()); gilt für PHP (`preg_match`) und
     * MySQL/MariaDB (`REGEXP`), damit der Probelauf sie nicht erneut zählt.
     */
    public const ANONYMIZED_IP_PATTERN = '^([0-9]{1,3}[.][0-9]{1,3}[.][0-9]{1,3}[.]0|([0-9a-fA-F]{1,4}(:[0-9a-fA-F]{1,4}){0,2})?::)$';

    private static ?self $instance = null;

    private Database $db;
    private string $prefix;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    /**
     * Freigegebene Kommentare für einen Beitrag, älteste zuerst.
     *
     * Ohne `$limit` alle (Verhalten bis 4.3.5, für Themes ohne Seitenaufteilung). Seit 4.3.6 (Audit 4.3.6 PERF-07) mit
     * `$limit`/`$offset` seitenweise; `getApprovedPageForPost()` liefert dazu Gesamtzahl und Seitenangaben. Sortiert wird nach
     * Datum und ID, passend zum Index `idx_comments_post_status_date (post_id, status, post_date)` (Schema v29): kein
     * Filesort, auch bei vielen Kommentaren.
     *
     * 4.6.1: Kommentare verraten den Text. Wer den Beitrag nicht ganz lesen darf, bekommt keine, auch keine Anzahl.
     *
     * @return array<object>
     */
    public function getApprovedForPost(int $postId, ?int $limit = null, int $offset = 0): array
    {
        if ($postId <= 0 || !$this->isReadable($postId)) {
            return [];
        }

        if ($limit === null) {
            return $this->db->get_results(
                "SELECT id, user_id, author, content, post_date, edited_at,
                        CASE WHEN user_id IS NOT NULL AND author = 'Anonym' THEN 1 ELSE 0 END AS is_anonymous
                 FROM {$this->prefix}comments
                 WHERE post_id = ? AND status = 'approved'
                 ORDER BY post_date ASC, id ASC",
                [$postId]
            ) ?: [];
        }

        // Erst die IDs der Seite allein aus dem Index (post_id, status, post_date, id), dann die Zeilen über den Primärschlüssel.
        // Direkt mit allen Spalten wählte MySQL 8.0 für hintere Seiten einen Index-Merge mit Sortierung.
        $rows = $this->db->get_results(
            "SELECT c.id, c.user_id, c.author, c.content, c.post_date, c.edited_at,
                    CASE WHEN c.user_id IS NOT NULL AND c.author = 'Anonym' THEN 1 ELSE 0 END AS is_anonymous
             FROM {$this->prefix}comments c
             JOIN (SELECT id FROM {$this->prefix}comments
                   WHERE post_id = ? AND status = 'approved'
                   ORDER BY post_date ASC, id ASC
                   LIMIT " . max(1, min(self::MAX_LIST_LIMIT, $limit)) . ' OFFSET ' . max(0, $offset) . ') page ON page.id = c.id',
            [$postId]
        ) ?: [];
        usort($rows, static fn (object $a, object $b): int => [(string) $a->post_date, (int) $a->id] <=> [(string) $b->post_date, (int) $b->id]);

        return $rows;
    }

    /** Anzahl freigegebener Kommentare eines Beitrags (eigene Zählung, damit die Liste seitenweise laden kann). */
    public function countApprovedForPost(int $postId): int
    {
        if ($postId <= 0 || !$this->isReadable($postId)) {
            return 0;
        }

        return (int) ($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}comments WHERE post_id = ? AND status = 'approved'",
            [$postId]
        ) ?? 0);
    }

    /**
     * Eine Seite freigegebener Kommentare (Audit 4.3.6 PERF-07): vorher lud die Beitragsseite alle Kommentare auf einmal
     * (3.000 Kommentare = 2 MB HTML). `$page` wird auf 1 … letzte Seite begrenzt; ohne Kommentare entfällt die Listenabfrage.
     *
     * @return array{comments: array<object>, total: int, page: int, pages: int, per_page: int}
     */
    public function getApprovedPageForPost(int $postId, int $page = 1, int $perPage = self::COMMENTS_PER_PAGE): array
    {
        $perPage = max(1, min(self::MAX_LIST_LIMIT, $perPage));
        $total = $this->countApprovedForPost($postId);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));

        return [
            'comments' => $total > 0 ? $this->getApprovedForPost($postId, $perPage, ($page - 1) * $perPage) : [],
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'per_page' => $perPage,
        ];
    }

    /**
     * Kommentarseite (`?cpage=N`), auf der ein freigegebener Kommentar steht – gleiche Reihenfolge und Bedingungen wie
     * {@see getApprovedPageForPost()} (älteste zuerst, bei gleicher Zeit nach ID). 0, wenn der Kommentar nicht freigegeben ist
     * oder nicht zu diesem Beitrag gehört. Die Beitragsseite wertet `?comment=<id>` damit aus (Verweise auf einen Kommentar
     * hinter Seite 1, z. B. aus dem Import-Bericht).
     */
    public function pageForComment(int $postId, int $commentId, int $perPage = self::COMMENTS_PER_PAGE): int
    {
        if ($postId <= 0 || $commentId <= 0 || !$this->isReadable($postId)) {
            return 0;
        }

        $postDate = $this->db->get_var(
            "SELECT post_date FROM {$this->prefix}comments WHERE id = ? AND post_id = ? AND status = 'approved'",
            [$commentId, $postId]
        );
        if ($postDate === null || $postDate === false) {
            return 0;
        }

        $before = (int) ($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}comments
             WHERE post_id = ? AND status = 'approved' AND (post_date < ? OR (post_date = ? AND id < ?))",
            [$postId, $postDate, $postDate, $commentId]
        ) ?? 0);

        return intdiv($before, max(1, min(self::MAX_LIST_LIMIT, $perPage))) + 1;
    }

    /**
     * Öffentliche Kommentar-Erstellung (immer als pending).
     */
    public function createPendingComment(
        int $postId,
        string $authorName,
        string $authorEmail,
        string $content,
        string $authorIp = '',
        ?int $userId = null,
        bool $isAnonymous = false
    ): int|false {
        [$resolvedAuthorName, $resolvedAuthorEmail] = $this->resolveCommentAuthorIdentity($userId, $authorName, $authorEmail);

        if (($userId ?? 0) > 0 && $isAnonymous) {
            $resolvedAuthorName = 'Anonym';
        }

        $authorName = $this->sanitizeAuthorName($resolvedAuthorName);

        $authorEmail = $this->substringUtf8(trim($resolvedAuthorEmail), 0, self::MAX_EMAIL_LENGTH);
        $validatedEmail = filter_var($authorEmail, FILTER_VALIDATE_EMAIL);

        $cleanContent = $this->sanitizeCommentContent($content);
        $normalizedIp = $this->normalizeIpAddress($authorIp);

        if ($postId <= 0 || $authorName === '' || $validatedEmail === false || $cleanContent === '') {
            $this->logFailure('comments.create.invalid_payload', 'Kommentar mit ungültigen Eingaben verworfen.', [
                'post_id' => $postId,
                'user_id' => $userId,
                'has_author' => $authorName !== '',
                'has_valid_email' => $validatedEmail !== false,
                'has_content' => $cleanContent !== '',
            ]);
            return false;
        }

        if (!$this->isCommentablePost($postId)) {
            $this->logFailure('comments.create.post_not_commentable', 'Kommentar für nicht kommentierbaren Beitrag verworfen.', [
                'post_id' => $postId,
                'user_id' => $userId,
            ]);
            return false;
        }

        if ($this->isRateLimited((string) $validatedEmail, $normalizedIp, $userId)) {
            $this->logFailure('comments.create.rate_limited', 'Kommentar wegen Kommentar-Flood-Limit verworfen.', [
                'post_id' => $postId,
                'user_id' => $userId,
                'email_masked' => $this->maskEmailForAudit((string) $validatedEmail),
                'ip' => $normalizedIp,
            ]);
            return false;
        }

        if ($this->isRejectedByAntispam($postId, (string) $validatedEmail, $normalizedIp, $authorName, $cleanContent)) {
            $this->logFailure('comments.create.antispam_rejected', 'Kommentar durch AntiSpam-Regel verworfen.', [
                'post_id' => $postId,
                'user_id' => $userId,
                'email_masked' => $this->maskEmailForAudit((string) $validatedEmail),
                'ip' => $normalizedIp,
            ]);
            return false;
        }

        $insertId = $this->db->insert('comments', [
            'post_id' => $postId,
            'user_id' => $userId,
            'author' => $authorName,
            'author_email' => (string) $validatedEmail,
            'author_ip' => $normalizedIp,
            'content' => $cleanContent,
            'status' => 'pending',
        ]);

        if ($insertId === false) {
            $this->logFailure('comments.create.persist_failed', 'Kommentar konnte nicht gespeichert werden.', [
                'post_id' => $postId,
                'user_id' => $userId,
            ]);
            return false;
        }

        $this->logSuccess('comments.create.pending', 'Kommentar gespeichert und zur Moderation vorgemerkt.', [
            'comment_id' => $insertId,
            'post_id' => $postId,
            'user_id' => $userId,
            'is_anonymous' => $isAnonymous,
        ], $insertId);

        $this->notifyAdminForPendingComment($postId, $authorName, (string) $validatedEmail);

        return $insertId;
    }

    /**
     * Nutzt bei eingeloggten Nutzern immer das hinterlegte Profil statt frei gesendeter Formularwerte.
     *
     * @return array{0:string,1:string}
     */
    private function resolveCommentAuthorIdentity(?int $userId, string $fallbackName, string $fallbackEmail): array
    {
        $fallbackName = trim($fallbackName);
        $fallbackEmail = trim($fallbackEmail);

        if (($userId ?? 0) <= 0) {
            return [$fallbackName, $fallbackEmail];
        }

        $user = $this->db->get_row(
            "SELECT username, email, display_name
             FROM {$this->prefix}users
             WHERE id = ?
             LIMIT 1",
            [(int) $userId]
        );

        if (!$user) {
            return [$fallbackName, $fallbackEmail];
        }

        $resolvedName = trim((string) ($user->display_name ?? ''));
        if ($resolvedName === '') {
            $resolvedName = trim((string) ($user->username ?? ''));
        }
        if ($resolvedName === '') {
            $resolvedName = $fallbackName;
        }

        $resolvedEmail = trim((string) ($user->email ?? ''));
        if ($resolvedEmail === '') {
            $resolvedEmail = $fallbackEmail;
        }

        return [$resolvedName, $resolvedEmail];
    }

    /**
     * @param array<string, mixed> $filters
     * @param string $sort Sortierschlüssel aus ListRegistry (4.5.4); '' = neueste zuerst
     */
    public function getComments(string $status = 'all', int $limit = 50, int $offset = 0, array $filters = [], string $sort = ''): array
    {
        $order = $sort === '' ? self::LIST_ORDER : AdminLists\ListRegistry::orderSql('comments', $sort);
        $limit = max(1, min(self::MAX_LIST_LIMIT, $limit));
        $offset = max(0, $offset);
        [$whereSql, $params] = $this->buildListConditions($status, $filters);
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->get_results(
            "SELECT c.id, c.post_id, c.author, c.author_email, c.content, c.status, c.post_date,
                c.user_id, c.edited_at, c.edited_by,
                p.id AS linked_post_id,
                p.title AS post_title, p.slug AS post_slug,
                p.published_at AS post_published_at, p.created_at AS post_created_at
             FROM {$this->prefix}comments c
             LEFT JOIN {$this->prefix}posts p ON p.id = c.post_id
             {$whereSql}
             ORDER BY {$order}
             LIMIT ? OFFSET ?",
            $params
        ) ?: [];
    }

    /**
     * Anzahl der Kommentare mit denselben Bedingungen wie getComments() (Seitenleiste der Moderationsliste, Audit 4.3.6 PERF-03).
     *
     * @param array<string, mixed> $filters
     */
    public function countComments(string $status = 'all', array $filters = []): int
    {
        [$whereSql, $params] = $this->buildListConditions($status, $filters);
        $normalizedFilters = $this->normalizeListFilters($filters);
        // Der Beitrag wird nur für Suche und Beitragsbezug gebraucht.
        $join = $normalizedFilters['query'] !== '' || $normalizedFilters['link_scope'] !== 'all'
            ? "LEFT JOIN {$this->prefix}posts p ON p.id = c.post_id"
            : '';

        return (int) ($this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}comments c {$join} {$whereSql}", $params) ?? 0);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildListConditions(string $status, array $filters): array
    {
        $status = in_array($status, ['all', 'pending', 'approved', 'spam', 'trash'], true) ? $status : 'all';
        $normalizedFilters = $this->normalizeListFilters($filters);
        $where = [];
        $params = [];

        if (in_array($status, ['pending', 'approved', 'spam', 'trash'], true)) {
            $where[] = 'c.status = ?';
            $params[] = $status;
        } elseif ($status === 'all') {
            $where[] = "c.status <> 'spam'";
        }

        if ($normalizedFilters['query'] !== '') {
            $like = '%' . $this->escapeLikeValue($normalizedFilters['query']) . '%';
            // '!' als Escape-Zeichen: unabhängig von NO_BACKSLASH_ESCAPES/ANSI_QUOTES
            $where[] = "(c.author LIKE ? ESCAPE '!' OR c.author_email LIKE ? ESCAPE '!' OR c.content LIKE ? ESCAPE '!' OR COALESCE(p.title, '') LIKE ? ESCAPE '!')";
            array_push($params, $like, $like, $like, $like);
        }

        if ($normalizedFilters['author_scope'] === 'registered') {
            $where[] = 'c.user_id IS NOT NULL AND c.author <> ?';
            $params[] = 'Anonym';
        } elseif ($normalizedFilters['author_scope'] === 'guest') {
            $where[] = 'c.user_id IS NULL';
        } elseif ($normalizedFilters['author_scope'] === 'anonymous') {
            $where[] = 'c.user_id IS NOT NULL AND c.author = ?';
            $params[] = 'Anonym';
        }

        if ($normalizedFilters['link_scope'] === 'linked') {
            $where[] = 'p.id IS NOT NULL';
        } elseif ($normalizedFilters['link_scope'] === 'orphaned') {
            $where[] = 'p.id IS NULL';
        }

        return [$where !== [] ? 'WHERE ' . implode(' AND ', $where) : '', $params];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{query:string,author_scope:string,link_scope:string}
     */
    public function normalizeListFilters(array $filters): array
    {
        $query = trim((string) ($filters['query'] ?? $filters['q'] ?? ''));
        $query = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $query) ?? '';
        $query = preg_replace('/\s+/u', ' ', $query) ?? '';
        $query = $this->substringUtf8($query, 0, self::MAX_FILTER_SEARCH_LENGTH);

        $authorScope = strtolower(trim((string) ($filters['author_scope'] ?? 'all')));
        if (!in_array($authorScope, ['all', 'registered', 'guest', 'anonymous'], true)) {
            $authorScope = 'all';
        }

        $linkScope = strtolower(trim((string) ($filters['link_scope'] ?? 'all')));
        if (!in_array($linkScope, ['all', 'linked', 'orphaned'], true)) {
            $linkScope = 'all';
        }

        return [
            'query' => $query,
            'author_scope' => $authorScope,
            'link_scope' => $linkScope,
        ];
    }

    private function escapeLikeValue(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    public function getCounts(): array
    {
        $rows = $this->db->get_results(
            "SELECT status, COUNT(*) AS cnt
             FROM {$this->prefix}comments
             GROUP BY status"
        ) ?: [];

        $counts = [
            'all' => 0,
            'pending' => 0,
            'approved' => 0,
            'spam' => 0,
            'trash' => 0,
        ];

        foreach ($rows as $row) {
            $status = (string) ($row->status ?? '');
            $cnt = (int) ($row->cnt ?? 0);
            if (isset($counts[$status])) {
                $counts[$status] = $cnt;
            }
            if ($status !== 'spam') {
                $counts['all'] += $cnt;
            }
        }

        return $counts;
    }

    public function updateStatus(int $commentId, string $status): bool
    {
        if ($commentId <= 0 || !in_array($status, ['pending', 'approved', 'spam', 'trash'], true)) {
            return false;
        }

        return $this->db->update('comments', ['status' => $status], ['id' => $commentId]);
    }

    /**
     * Nachträgliche Bearbeitung durch die Moderation (z. B. sensible Angaben entfernen).
     * Markiert den Kommentar als „Bearbeitet vom Administrator“; Status und Datum bleiben unverändert.
     *
     * @return array{success:bool,changed:bool,error?:string}
     */
    public function updateByModerator(int $commentId, string $authorName, string $content, int $editorUserId): array
    {
        if ($commentId <= 0) {
            return ['success' => false, 'changed' => false, 'error' => 'Ungültige Kommentar-ID.'];
        }

        $current = $this->db->get_row(
            "SELECT id, author, content FROM {$this->prefix}comments WHERE id = ? LIMIT 1",
            [$commentId]
        );
        if (!$current) {
            return ['success' => false, 'changed' => false, 'error' => 'Kommentar wurde nicht gefunden.'];
        }

        $cleanAuthor = $this->sanitizeAuthorName($authorName);
        if ($cleanAuthor === '') {
            return ['success' => false, 'changed' => false, 'error' => 'Der Autorname darf nicht leer sein.'];
        }

        $cleanContent = $this->escapedPlainText($content);
        if ($cleanContent === '') {
            return ['success' => false, 'changed' => false, 'error' => 'Der Kommentar darf nicht leer sein.'];
        }

        if ($this->lengthUtf8($cleanContent) > self::MAX_CONTENT_LENGTH) {
            return [
                'success' => false,
                'changed' => false,
                'error' => 'Der Kommentar darf höchstens ' . self::MAX_CONTENT_LENGTH . ' Zeichen lang sein.',
            ];
        }

        if ($cleanAuthor === (string) ($current->author ?? '') && $cleanContent === (string) ($current->content ?? '')) {
            return ['success' => true, 'changed' => false];
        }

        $updated = $this->db->update('comments', [
            'author' => $cleanAuthor,
            'content' => $cleanContent,
            'edited_at' => date('Y-m-d H:i:s'),
            'edited_by' => $editorUserId > 0 ? $editorUserId : null,
        ], ['id' => $commentId]);

        if (!$updated) {
            return ['success' => false, 'changed' => false, 'error' => 'Kommentar konnte nicht gespeichert werden.'];
        }

        return ['success' => true, 'changed' => true];
    }

    public function delete(int $commentId): bool
    {
        if ($commentId <= 0) {
            return false;
        }

        return $this->db->delete('comments', ['id' => $commentId]);
    }

    /**
     * Alle Kommentare im Papierkorb endgültig löschen
     */
    public function deleteAllTrashed(): int
    {
        $ids = $this->db->get_col(
            "SELECT id FROM {$this->prefix}comments WHERE status = 'trash'"
        ) ?: [];

        if ($ids === []) {
            return 0;
        }

        if (!$this->db->delete('comments', ['status' => 'trash'])) {
            return 0;
        }

        return count($ids);
    }

    /**
     * Kürzt eine IP-Adresse: IPv4 auf /24 (letztes Oktett 0), IPv6 auf /48. Ungültige Werte ergeben ''.
     * Das Ergebnis ist ein Fixpunkt: erneutes Anwenden ändert nichts.
     */
    public static function anonymizeIpAddress(string $ipAddress): string
    {
        $packed = @inet_pton(trim($ipAddress));
        if (!is_string($packed) || !in_array(strlen($packed), [4, 16], true)) {
            return '';
        }

        $packed = strlen($packed) === 4
            ? substr($packed, 0, 3) . "\0"
            : substr($packed, 0, 6) . str_repeat("\0", 10);
        $result = @inet_ntop($packed);

        return is_string($result) ? $result : '';
    }

    public static function isAnonymizedIpAddress(string $ipAddress): bool
    {
        return preg_match('/' . self::ANONYMIZED_IP_PATTERN . '/', trim($ipAddress)) === 1;
    }

    /**
     * Probelauf der Aufbewahrungsregel „Kommentar-IP-Adressen“: Kommentare älter als `$days` Tage, deren
     * IP-Adresse noch gekürzt bzw. entfernt werden müsste. Bereits gekürzte Adressen zählen beim Kürzen nicht.
     */
    public function countIpsDue(int $days, string $mode): int
    {
        if ($days <= 0) {
            return 0;
        }

        [$where, $params] = $this->buildIpRetentionCondition($days, $mode);

        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}comments WHERE {$where}", $params);
    }

    /**
     * Kürzt bzw. entfernt die IP-Adressen fälliger Kommentare blockweise. Der Kommentar selbst bleibt bestehen.
     *
     * @return int Anzahl geänderter Kommentare
     */
    public function pruneIps(int $days, string $mode): int
    {
        if ($days <= 0) {
            return 0;
        }

        [$where, $params] = $this->buildIpRetentionCondition($days, $mode);
        $changed = 0;

        for ($batch = 0; $batch < self::IP_RETENTION_MAX_BATCHES; $batch++) {
            if ($mode === self::IP_RETENTION_REMOVE) {
                $stmt = $this->db->execute(
                    "UPDATE {$this->prefix}comments SET author_ip = '' WHERE {$where} LIMIT " . self::IP_RETENTION_BATCH_SIZE,
                    $params
                );
                $affected = $stmt->rowCount();
                $changed += $affected;
                if ($affected < self::IP_RETENTION_BATCH_SIZE) {
                    break;
                }
                continue;
            }

            $rows = $this->db->get_results(
                "SELECT id, author_ip FROM {$this->prefix}comments WHERE {$where} ORDER BY id ASC LIMIT " . self::IP_RETENTION_BATCH_SIZE,
                $params
            ) ?: [];

            $groups = [];
            foreach ($rows as $row) {
                $groups[self::anonymizeIpAddress((string) ($row->author_ip ?? ''))][] = (int) $row->id;
            }

            foreach ($groups as $anonymizedIp => $ids) {
                $placeholders = implode(', ', array_fill(0, count($ids), '?'));
                $this->db->execute(
                    "UPDATE {$this->prefix}comments SET author_ip = ? WHERE id IN ({$placeholders})",
                    array_merge([(string) $anonymizedIp], $ids)
                );
                $changed += count($ids);
            }

            if (count($rows) < self::IP_RETENTION_BATCH_SIZE) {
                break;
            }
        }

        return $changed;
    }

    /**
     * @return array{0:string,1:list<int|string>}
     */
    private function buildIpRetentionCondition(int $days, string $mode): array
    {
        $where = "post_date < (NOW() - INTERVAL ? DAY) AND author_ip IS NOT NULL AND author_ip <> ''";
        $params = [max(1, min(3650, $days))];

        if ($mode !== self::IP_RETENTION_REMOVE) {
            $where .= ' AND author_ip NOT REGEXP ?';
            $params[] = self::ANONYMIZED_IP_PATTERN;
        }

        return [$where, $params];
    }

    /**
     * Kommentartext als Klartext. Gespeichert ist bereinigtes HTML (`A &amp; B`); wer es für die Ausgabe erneut escapt, zeigt den
     * Lesern sonst die Zeichenfolge `&amp;`. Das Ergebnis muss bei der Ausgabe escapt werden.
     */
    public static function plainText(string $content): string
    {
        return html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function sanitizeAuthorName(string $authorName): string
    {
        $authorName = trim(\CMS\PlainText::stripTags($authorName));
        $authorName = preg_replace('/\s+/u', ' ', $authorName) ?? '';

        return $this->substringUtf8($authorName, 0, self::MAX_AUTHOR_LENGTH);
    }

    /**
     * Kommentare sind Klartext: Tags entfernen, den Rest escapt speichern (`A &amp; B`, `&lt;3`). HTMLPurifier verwarf bei
     * „Danke <3 toller Beitrag“ alles ab dem „<“. Umbrüche immer als "\n". Rückweg: plainText().
     */
    private function escapedPlainText(string $content): string
    {
        $content = \CMS\PlainText::stripTags(str_replace(["\r\n", "\r"], "\n", $content));

        return htmlspecialchars(trim($content), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function sanitizeCommentContent(string $content): string
    {
        $cleanContent = $this->escapedPlainText($content);
        if ($cleanContent === '') {
            return '';
        }

        if ($this->lengthUtf8($cleanContent) > self::MAX_CONTENT_LENGTH) {
            return '';
        }

        return $cleanContent;
    }

    private function normalizeIpAddress(string $authorIp): string
    {
        $authorIp = trim($authorIp);
        if ($authorIp === '') {
            return '';
        }

        return filter_var($authorIp, FILTER_VALIDATE_IP) ? $this->substringUtf8($authorIp, 0, 45) : '';
    }

    private function maskEmailForAudit(string $email): string
    {
        $email = trim($email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }

        [$local, $domain] = explode('@', $email, 2);
        $localLength = $this->lengthUtf8($local);

        if ($localLength <= 2) {
            $maskedLocal = $this->substringUtf8($local, 0, 1) . '*';
        } else {
            $maskedLocal = $this->substringUtf8($local, 0, 1)
                . str_repeat('*', max(1, $localLength - 2))
                . $this->substringUtf8($local, -1, 1);
        }

        return $maskedLocal . '@' . strtolower($domain);
    }

    private function substringUtf8(string $value, int $start, ?int $length = null): string
    {
        if (function_exists('mb_substr')) {
            return $length === null
                ? mb_substr($value, $start, null, 'UTF-8')
                : mb_substr($value, $start, $length, 'UTF-8');
        }

        return $length === null
            ? substr($value, $start)
            : substr($value, $start, $length);
    }

    private function lengthUtf8(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        return strlen($value);
    }

    /**
     * Globaler Schalter „Kommentare aktivieren“ (Einstellungen → Allgemein); Standard: an.
     */
    public function areCommentsEnabledGlobally(): bool
    {
        return (string) (OptionStore::getInstance()->get('comments_enabled') ?? '1') !== '0';
    }

    /** Darf die angemeldete Person den Beitrag ganz lesen? Ohne Zugriffsregeln immer, ohne Abfrage. */
    private function isReadable(int $postId): bool
    {
        return !Content\Access\RuleFlags::hasAccessRules() || Access\ContentAccess::decide(['id' => $postId], 'post')->isFull();
    }

    private function isCommentablePost(int $postId): bool
    {
        if (!$this->areCommentsEnabledGlobally()) {
            return false;
        }

        $row = $this->db->get_row(
            "SELECT id, status, published_at, allow_comments
             FROM {$this->prefix}posts
             WHERE id = ?
             LIMIT 1",
            [$postId]
        );

        if (!$row) {
            return false;
        }

        // 4.6.1 (B46-06): Vor dem Termin ist der Beitrag nicht öffentlich und nimmt keine Kommentare an.
        // Einen verborgenen Beitrag mit Zugriffsregel kommentieren die Personen, die ihn lesen dürfen.
        return (Content\Publication::isPublic($row) || in_array($postId, Access\ContentAccess::readableHidden('post'), true))
            && $this->isReadable($postId)
            && (int) ($row->allow_comments ?? 0) === 1;
    }

    private function isRateLimited(string $email, string $ipAddress, ?int $userId): bool
    {
        $conditions = [];
        $params = [];

        if ($ipAddress !== '') {
            $conditions[] = 'author_ip = ?';
            $params[] = $ipAddress;
        }

        $conditions[] = 'author_email = ?';
        $params[] = $email;

        if (($userId ?? 0) > 0) {
            $conditions[] = 'user_id = ?';
            $params[] = (int) $userId;
        }

        if ($conditions === []) {
            return false;
        }

        $query = implode(' OR ', $conditions);
        $count = (int) ($this->db->get_var(
            "SELECT COUNT(*)
             FROM {$this->prefix}comments
             WHERE ({$query})
               AND post_date >= (NOW() - INTERVAL " . self::FLOOD_WINDOW_MINUTES . " MINUTE)",
            $params
        ) ?? 0);

        if ($count >= self::MAX_COMMENTS_PER_WINDOW) {
            return true;
        }

        // Audit 4.3.6 RACE-02: Die Zählung oben sieht nur gespeicherte Kommentare; das INSERT folgt erst nach AntiSpam. Parallele
        // Anfragen lasen alle denselben Stand (16 parallel ergaben bis zu 8 statt 5 Kommentare). Deshalb vor der Prüfung einen
        // Platz je IP (IPv6 je /64) oder Adresse in `login_attempts` belegen und mitzählen; auch an AntiSpam gescheiterte Versuche
        // verbrauchen ihn (wie bei den Formularen). Die Adresse steht dort nur als Hash.
        $identifier = self::RATE_LIMIT_ACTION . ':' . substr(hash('sha256', strtolower(trim($email))), 0, 40);
        $window = self::FLOOD_WINDOW_MINUTES * 60;
        $claimed = $ipAddress !== ''
            ? Security::consumeDbRateLimitEither($ipAddress, $identifier, self::RATE_LIMIT_ACTION, self::MAX_COMMENTS_PER_WINDOW, $window)
            : Security::consumeDbIdentifierRateLimit($identifier, self::RATE_LIMIT_ACTION, self::MAX_COMMENTS_PER_WINDOW, $window);

        return !$claimed;
    }

    /**
     * Honeypots: `comment_hp` und das Lockfeld `url` („Website“, wie in verbreiteten Kommentarformularen), beide unsichtbar.
     * Die Startzeit zählt nur signiert (`FormSpamGuard::timestampToken('comment-post|<id>')` in `comment_started_at`
     * oder das signierte Formular-Token anonymer Besucher); eine frei gesendete Zahl oder ein fehlendes Feld setzt
     * die Mindestzeit nicht mehr außer Kraft.
     */
    private function isRejectedByAntispam(int $postId, string $email, string $ipAddress, string $authorName, string $content): bool
    {
        $honeypot = '';
        foreach (self::HONEYPOT_FIELDS as $field) {
            $value = $_POST[$field] ?? '';
            $honeypot .= is_scalar($value) ? trim((string) $value) : 'x';
        }

        $result = AntispamService::getInstance()->evaluate([
            'honeypot_value' => $honeypot,
            'started_at' => $this->signedStartTime($postId) ?? 0,
            'require_started_at' => true,
            'email' => $email,
            'ip_address' => $ipAddress,
            'author_name' => $authorName,
            'content' => $content,
            'user_agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            'source' => 'comment',
        ]);

        return !empty($result['rejected']);
    }

    /** Signierte Startzeit des Formulars oder null (fehlt, gefälscht, abgelaufen oder für einen anderen Beitrag). */
    private function signedStartTime(int $postId): ?int
    {
        foreach (['comment_started_at', 'csrf_token'] as $field) {
            $value = $_POST[$field] ?? '';
            if (!is_string($value) || $value === '') {
                continue;
            }
            $time = Forms\FormSpamGuard::verifyTimestamp($value, self::START_TOKEN_PREFIX . $postId);
            if ($time !== null) {
                return $time;
            }
        }

        return null;
    }




    private function notifyAdminForPendingComment(int $postId, string $author, string $email): void
    {
        $to = defined('ADMIN_EMAIL') ? (string) ADMIN_EMAIL : '';
        if ($to === '') {
            return;
        }

        $postTitle = (string) ($this->db->get_var(
            "SELECT title FROM {$this->prefix}posts WHERE id = ? LIMIT 1",
            [$postId]
        ) ?? ('Post #' . $postId));

        $subject = 'Neuer Kommentar wartet auf Freigabe';
        $body = '<p>Ein neuer Kommentar wurde eingereicht und wartet auf Moderation.</p>'
            . '<p><strong>Beitrag:</strong> ' . htmlspecialchars($postTitle, ENT_QUOTES) . '<br>'
            . '<strong>Autor:</strong> ' . htmlspecialchars($author, ENT_QUOTES) . '<br>'
            . '<strong>E-Mail:</strong> ' . htmlspecialchars($email, ENT_QUOTES) . '</p>'
            . '<p><a href="' . htmlspecialchars((string) SITE_URL, ENT_QUOTES) . '/admin/comments">➡️ Zur Moderation</a></p>';

        $headers = [
            'X-365CMS-Test-Source' => 'comments-pending-moderation',
        ];

        if (MailQueueService::getInstance()->shouldQueue($headers)) {
            MailQueueService::getInstance()->enqueue(
                $to,
                $subject,
                $body,
                $headers,
                null,
                'comments-pending-moderation'
            );
            return;
        }

        MailService::getInstance()->send($to, $subject, $body, $headers);
    }

    private function logFailure(string $action, string $message, array $context = []): void
    {
        $context = $this->sanitizeLogContext($context);
        Logger::instance()->withChannel('comments')->warning($message, $context);
        AuditLogger::instance()->log(
            AuditLogger::CAT_CONTENT,
            $action,
            $message,
            'comment',
            isset($context['comment_id']) ? (int) $context['comment_id'] : null,
            $context,
            'warning'
        );
    }

    private function logSuccess(string $action, string $message, array $context = [], ?int $commentId = null): void
    {
        $context = $this->sanitizeLogContext($context);
        Logger::instance()->withChannel('comments')->info($message, $context);
        AuditLogger::instance()->log(
            AuditLogger::CAT_CONTENT,
            $action,
            $message,
            'comment',
            $commentId,
            $context,
            'info'
        );
    }

    /** @param array<string,mixed> $context @return array<string,mixed> */
    private function sanitizeLogContext(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($value)) {
                $context[$key] = Security::escape(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? ''));
            } elseif (is_array($value)) {
                $context[$key] = $this->sanitizeLogContext($value);
            }
        }

        return $context;
    }
}
