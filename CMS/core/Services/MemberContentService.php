<?php
/**
 * Member Content Service
 *
 * Inhalte eines Mitglieds für den Mitgliederbereich und Themes: Zähler (Favoriten, Kommentare, Beiträge),
 * letzte Kommentare und die Merkliste (Tabelle `favorites`) inklusive Merken/Entfernen (MD-16).
 * Templates rufen diese Methoden auf, statt selbst SQL auszuführen.
 *
 * @package CMS\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;
use CMS\Member\MemberI18n;
use CMS\Services\Access\AccessDecision;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\Access\RuleFlags;

if (!defined('ABSPATH')) {
    exit;
}

final class MemberContentService
{
    private const EXCERPT_LENGTH = 160;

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
     * @return array{favorites:int, comments:int, posts:int}
     */
    public function getContentStats(int $userId): array
    {
        if ($userId <= 0) {
            return ['favorites' => 0, 'comments' => 0, 'posts' => 0];
        }

        // Audit 4.3.6 (PERF-08): drei Zählungen in einer Anweisung (Mitglieder-Dashboard); einzeln nur, wenn sie scheitert.
        try {
            $row = $this->db->get_row(
                "SELECT
                    (SELECT COUNT(*) FROM {$this->prefix}favorites f
                        INNER JOIN {$this->prefix}posts p ON p.id = f.post_id
                        WHERE f.user_id = ? AND p.status = 'published' AND (p.published_at IS NULL OR p.published_at <= ?) AND p.trashed_at IS NULL) AS favorites,
                    (SELECT COUNT(*) FROM {$this->prefix}comments WHERE user_id = ? AND status IN ('approved', 'pending')) AS comments,
                    (SELECT COUNT(*) FROM {$this->prefix}posts WHERE author_id = ? AND status = 'published' AND trashed_at IS NULL) AS posts",
                [$userId, self::now(), $userId, $userId]
            );
            if (is_object($row)) {
                return ['favorites' => (int) ($row->favorites ?? 0), 'comments' => (int) ($row->comments ?? 0), 'posts' => (int) ($row->posts ?? 0)];
            }
        } catch (\Throwable) {
            // einzeln weiter unten
        }

        return [
            'favorites' => $this->count(
                "SELECT COUNT(*) FROM {$this->prefix}favorites f
                 INNER JOIN {$this->prefix}posts p ON p.id = f.post_id
                 WHERE f.user_id = ? AND p.status = 'published' AND (p.published_at IS NULL OR p.published_at <= ?) AND p.trashed_at IS NULL",
                [$userId, self::now()]
            ),
            'comments' => $this->count(
                "SELECT COUNT(*) FROM {$this->prefix}comments WHERE user_id = ? AND status IN ('approved', 'pending')",
                [$userId]
            ),
            'posts' => $this->count(
                "SELECT COUNT(*) FROM {$this->prefix}posts WHERE author_id = ? AND status = 'published' AND trashed_at IS NULL",
                [$userId]
            ),
        ];
    }

    /**
     * Letzte eigene Kommentare (freigegeben oder in Prüfung), neueste zuerst.
     *
     * @return list<array{id:int, post_id:int, post_title:string, post_url:string, content:string, status:string, created_at:string}>
     */
    public function getRecentComments(int $userId, int $limit = 5): array
    {
        if ($userId <= 0) {
            return [];
        }

        try {
            $rows = $this->db->get_results(
                "SELECT c.id, c.post_id, c.content, c.status, c.post_date,
                        p.title, p.title_en, p.slug, p.slug_en, p.published_at, p.created_at, p.status AS post_status
                 FROM {$this->prefix}comments c
                 LEFT JOIN {$this->prefix}posts p ON p.id = c.post_id
                 WHERE c.user_id = ? AND c.status IN ('approved', 'pending')
                 ORDER BY c.post_date DESC, c.id DESC
                 LIMIT ?",
                [$userId, max(1, min(50, $limit))]
            );
        } catch (\Throwable) {
            return [];
        }

        $comments = [];
        foreach ($this->withoutHidden($rows) as $row) {
            $isPublic = Content\Publication::isPublic(['status' => $row->post_status ?? '', 'published_at' => $row->published_at ?? null]) && (string) ($row->slug ?? '') !== '';
            $comments[] = [
                'id' => (int) ($row->id ?? 0),
                'post_id' => (int) ($row->post_id ?? 0),
                'post_title' => $this->localizedTitle($row),
                'post_url' => $isPublic ? $this->postPath($row) : '',
                'content' => $this->excerpt((string) ($row->content ?? '')),
                'status' => (string) ($row->status ?? 'pending'),
                'created_at' => (string) ($row->post_date ?? ''),
            ];
        }

        return $comments;
    }

    /**
     * Gemerkte, veröffentlichte Beiträge mit Titel und Permalink, zuletzt gemerkte zuerst.
     *
     * @return list<array{id:int, post_id:int, title:string, url:string, created_at:string}>
     */
    public function getFavoritePosts(int $userId, int $limit = 20): array
    {
        if ($userId <= 0) {
            return [];
        }

        try {
            $rows = $this->db->get_results(
                "SELECT f.id, f.post_id, f.created_at AS favorited_at,
                        p.title, p.title_en, p.slug, p.slug_en, p.published_at, p.created_at
                 FROM {$this->prefix}favorites f
                 INNER JOIN {$this->prefix}posts p ON p.id = f.post_id
                 WHERE f.user_id = ? AND p.status = 'published' AND (p.published_at IS NULL OR p.published_at <= ?) AND p.trashed_at IS NULL
                 ORDER BY f.created_at DESC, f.id DESC
                 LIMIT ?",
                [$userId, self::now(), max(1, min(200, $limit))]
            );
        } catch (\Throwable) {
            return [];
        }

        $favorites = [];
        foreach ($this->withoutHidden($rows) as $row) {
            $favorites[] = [
                'id' => (int) ($row->id ?? 0),
                'post_id' => (int) ($row->post_id ?? 0),
                'title' => $this->localizedTitle($row),
                'url' => $this->postPath($row),
                'created_at' => (string) ($row->favorited_at ?? ''),
            ];
        }

        return $favorites;
    }

    public function isFavorite(int $userId, int $postId): bool
    {
        if ($userId <= 0 || $postId <= 0) {
            return false;
        }

        return $this->count("SELECT COUNT(*) FROM {$this->prefix}favorites WHERE user_id = ? AND post_id = ?", [$userId, $postId]) > 0;
    }

    /**
     * Merkt einen veröffentlichten Beitrag bzw. entfernt ihn wieder.
     *
     * @return bool neuer Zustand (true = gemerkt)
     */
    public function toggleFavorite(int $userId, int $postId): bool
    {
        if ($userId <= 0 || $postId <= 0) {
            return false;
        }

        if ($this->isFavorite($userId, $postId)) {
            $this->removeFavorite($userId, $postId);

            return $this->isFavorite($userId, $postId);
        }

        if (!$this->isPublishedPost($postId)) {
            return false;
        }

        try {
            $this->db->execute(
                "INSERT IGNORE INTO {$this->prefix}favorites (user_id, post_id) VALUES (?, ?)",
                [$userId, $postId]
            );
        } catch (\Throwable) {
            return false;
        }

        return $this->isFavorite($userId, $postId);
    }

    /** @return bool true, wenn ein Eintrag entfernt wurde */
    public function removeFavorite(int $userId, int $postId): bool
    {
        if ($userId <= 0 || $postId <= 0) {
            return false;
        }

        try {
            $statement = $this->db->execute(
                "DELETE FROM {$this->prefix}favorites WHERE user_id = ? AND post_id = ?",
                [$userId, $postId]
            );

            return $statement->rowCount() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Öffentlich sichtbar: veröffentlicht und nicht geplant (Audit 4.3 QUER-04: sonst ließen sich geplante Beiträge über
     * durchprobierte IDs merken, und die Merkliste zeigte Titel und Permalink vor der Veröffentlichung). Gleiche Regel wie
     * `cms_post_publication_where()`; Veröffentlichungszeiten sind in Ortszeit gespeichert.
     */
    private function isPublishedPost(int $postId): bool
    {
        return $this->count(
            "SELECT COUNT(*) FROM {$this->prefix}posts WHERE id = ? AND status = 'published' AND (published_at IS NULL OR published_at <= ?) AND trashed_at IS NULL",
            [$postId, self::now()]
        ) > 0;
    }

    /**
     * Beiträge mit Zugriffsregel, von denen die Person nicht einmal den Titel sehen darf, fehlen (4.6.1); Teaser bleiben.
     *
     * @param array<int, object> $rows mit `post_id`
     * @return array<int, object>
     */
    private function withoutHidden(array $rows): array
    {
        if (!RuleFlags::hasAccessRules()) {
            return $rows;
        }
        // Nur vorhandene Beiträge: Der Kommentar zu einem gelöschten nennt ohnehin keinen Titel.
        $posts = array_map(static fn (object $row): array => ['id' => (int) $row->post_id], array_filter($rows, static fn (object $row): bool => $row->slug !== null));
        $hidden = array_filter(ContentAccess::decideRows($posts, 'post'), static fn (AccessDecision $decision): bool => $decision->isHidden());

        return array_diff_key($rows, $hidden);
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /**
     * @param list<mixed> $params
     */
    private function count(string $sql, array $params): int
    {
        try {
            return (int) ($this->db->get_var($sql, $params) ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function localizedTitle(object $row): string
    {
        $locale = MemberI18n::locale();
        $title = $locale !== 'de' ? trim((string) ($row->title_en ?? '')) : '';
        if ($title === '') {
            $title = trim((string) ($row->title ?? ''));
        }

        return $title !== '' ? $title : MemberI18n::t('member.favorites.untitled');
    }

    private function postPath(object $row): string
    {
        try {
            return PermalinkService::getInstance()->buildPostPath($row, MemberI18n::locale());
        } catch (\Throwable) {
            return '';
        }
    }

    private function excerpt(string $content): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (mb_strlen($text, 'UTF-8') <= self::EXCERPT_LENGTH) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, self::EXCERPT_LENGTH - 1, 'UTF-8')) . '…';
    }
}
