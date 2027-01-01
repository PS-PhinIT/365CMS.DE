<?php
/**
 * Wer darf die Notizen eines Inhalts sehen und schreiben (4.5.1)? Dieselben Konten, die den Inhalt bearbeiten dürfen.
 *
 * Beiträge und Seiten wie ContentEditPermission, eigene Einträge nach den Rechten ihres Inhaltstyps, weitere Sprachfassungen nur mit
 * „Übersetzungen verwalten“ und dem Recht an allen Inhalten des Typs (TranslationEditorService::canEdit()). Inhalte im Papierkorb haben
 * keine Notizen zum Ansehen; gespeichert bleiben sie.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Notes;

use CMS\Database;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentEditPermission;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentNoteAccess
{
    public const NONE = 0;
    /** Nur eigene Inhalte */
    public const OWN = 1;
    public const ALL = 2;

    /** Sprachen, deren Text am Inhalt selbst steht; alle anderen sind Sprachfassungen. */
    public const MAIN_LOCALES = ['de', 'en'];

    /** @var \Closure(string, string): bool Rolle, Recht */
    private \Closure $roleCan;

    public function __construct(private readonly Database $db, ?\Closure $roleCan = null)
    {
        $this->roleCan = $roleCan ?? static fn (string $role, string $capability): bool => $role === 'admin' || !empty(cms_load_role_capabilities($role)[$capability]);
    }

    /** Typen mit Notizen: Beiträge, Seiten und eigene Inhaltstypen. Wissensdatenbank und Downloads haben keine. */
    public static function supports(string $type): bool
    {
        return in_array($type, [ContentWorkflow::TYPE_POST, ContentWorkflow::TYPE_PAGE], true) || ContentTypeRepository::getInstance()->byKey($type) !== null;
    }

    /** Was darf eine Rolle an Inhalten dieses Typs und dieser Sprache? */
    public function level(string $role, string $type, string $locale): int
    {
        $can = fn (string $capability): bool => ($this->roleCan)($role, $capability);
        if ($type === ContentWorkflow::TYPE_POST || $type === ContentWorkflow::TYPE_PAGE) {
            $level = ContentEditPermission::canEdit($type, 0, 0, $can) ? self::ALL : (ContentEditPermission::canEditAnyOfType($type, $can) ? self::OWN : self::NONE);
        } else {
            $definition = ContentTypeRepository::getInstance()->byKey($type);
            $level = match (true) {
                $definition === null => self::NONE,
                $can($definition->manageCapability()) => self::ALL,
                $can($definition->editCapability()) => self::OWN,
                default => self::NONE,
            };
        }

        return in_array($locale, self::MAIN_LOCALES, true) || ($level === self::ALL && $can('manage_translations')) ? $level : self::NONE;
    }

    public function canOpen(string $role, int $userId, string $type, string $locale, int $contentAuthorId): bool
    {
        $level = $this->level($role, $type, $locale);

        return $userId > 0 && ($level === self::ALL || ($level === self::OWN && $contentAuthorId === $userId));
    }

    /**
     * Inhalt, zu dem Notizen gehören können; null, wenn es ihn oder die Sprachfassung nicht gibt oder er im Papierkorb liegt.
     *
     * @return array{type: string, id: int, locale: string, title: string, author_id: int, status: string}|null
     */
    public function content(string $type, int $id, string $locale): ?array
    {
        if ($id <= 0 || !self::supports($type) || (!in_array($locale, self::MAIN_LOCALES, true) && !LocaleRegistry::isTableLocale($locale))) {
            return null;
        }
        $definition = ContentTypeRepository::getInstance()->byKey($type);
        $table = ContentWorkflow::TYPE_POST === $type ? 'posts' : (ContentWorkflow::TYPE_PAGE === $type ? 'pages' : 'content_entries');
        $row = $this->db->get_row(
            "SELECT title, author_id, status FROM {$this->db->getPrefix()}{$table} WHERE id = ?" . ($table === 'content_entries' ? ' AND content_type_id = ' . (int) $definition?->id : ''),
            [$id]
        );
        if ($row === null || $row === false || (string) $row->status === ContentStatus::TRASH) {
            return null;
        }
        $title = (string) $row->title;
        if (!in_array($locale, self::MAIN_LOCALES, true)) {
            $translation = TranslationRepository::getInstance()->find(ContentWorkflow::draftEntity($type), $id, $locale);
            if ($translation === null) {
                return null;
            }
            $title = trim((string) ($translation['title'] ?? '')) ?: $title;
        }

        return ['type' => $type, 'id' => $id, 'locale' => $locale, 'title' => $title, 'author_id' => (int) $row->author_id, 'status' => (string) $row->status];
    }

    /**
     * Aktive Konten unter diesen Nummern, die den Inhalt öffnen dürfen. Liest Konto und Rolle frisch.
     *
     * @param list<int> $userIds
     * @param array{type: string, locale: string, author_id: int} $content
     * @return array<int, array{id: int, name: string, email: string, role: string}>
     */
    public function readers(array $userIds, array $content): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
        if ($userIds === []) {
            return [];
        }
        $readers = [];
        foreach ($this->db->get_results(
            "SELECT id, username, display_name, email, role FROM {$this->db->getPrefix()}users WHERE status = 'active' AND id IN (" . implode(', ', array_fill(0, count($userIds), '?')) . ')',
            $userIds
        ) ?: [] as $user) {
            if ($this->canOpen((string) $user->role, (int) $user->id, $content['type'], $content['locale'], $content['author_id'])) {
                $readers[(int) $user->id] = ['id' => (int) $user->id, 'name' => self::name((string) $user->display_name, (string) $user->username, (int) $user->id), 'email' => (string) $user->email, 'role' => (string) $user->role];
            }
        }

        return $readers;
    }

    /**
     * Personen für Erwähnung und Zuständigkeit: nur Konten, die den Inhalt öffnen dürfen, ohne Mailadressen.
     *
     * @param array{type: string, locale: string, author_id: int} $content
     * @return list<array{id: int, name: string}>
     */
    public function search(string $term, array $content, int $limit = 10): array
    {
        $term = trim((string) preg_replace('/\s+/u', ' ', $term));
        if (mb_strlen($term) < ContentNoteService::PEOPLE_MIN_CHARS || mb_strlen($term) > 100) {
            return [];
        }
        $prefix = $this->db->getPrefix();
        $all = $own = [];
        foreach ($this->db->get_col("SELECT DISTINCT role FROM {$prefix}users WHERE status = 'active'") ?: [] as $role) {
            match ($this->level((string) $role, $content['type'], $content['locale'])) {
                self::ALL => $all[] = (string) $role,
                self::OWN => $own[] = (string) $role,
                default => null,
            };
        }
        $conditions = $params = [];
        if ($all !== []) {
            $conditions[] = 'role IN (' . implode(', ', array_fill(0, count($all), '?')) . ')';
            $params = $all;
        }
        if ($own !== [] && $content['author_id'] > 0) {
            $conditions[] = '(id = ? AND role IN (' . implode(', ', array_fill(0, count($own), '?')) . '))';
            array_push($params, $content['author_id'], ...$own);
        }
        if ($conditions === []) {
            return [];
        }
        // Ein Name, der selbst eine Mailadresse ist, wird weder gefunden noch gezeigt.
        $like = '%' . addcslashes($term, '\\%_') . '%';
        $people = [];
        foreach ($this->db->get_results(
            "SELECT id, username, display_name FROM {$prefix}users WHERE status = 'active' AND (" . implode(' OR ', $conditions) . ")
                AND ((display_name LIKE ? AND display_name NOT LIKE '%@%') OR (username LIKE ? AND username NOT LIKE '%@%'))
              ORDER BY display_name, id LIMIT " . max(1, min(ContentNoteService::PEOPLE_MAX, $limit)),
            [...$params, $like, $like]
        ) ?: [] as $user) {
            $people[] = ['id' => (int) $user->id, 'name' => self::name((string) $user->display_name, (string) $user->username, (int) $user->id)];
        }

        return $people;
    }

    /** Anzeigename ohne Mailadresse; gelöschte und namenlose Konten heißen neutral. */
    public static function name(?string $displayName, ?string $username, int $userId): string
    {
        foreach ([(string) $displayName, (string) $username] as $name) {
            $name = trim($name);
            if ($name !== '' && !str_contains($name, '@')) {
                return $name;
            }
        }

        return $userId > 0 && ((string) $displayName !== '' || (string) $username !== '') ? ContentNoteService::text('account', $userId) : ContentNoteService::text('deleted_account');
    }
}
