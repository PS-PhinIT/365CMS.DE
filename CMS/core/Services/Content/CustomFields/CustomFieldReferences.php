<?php
/**
 * Verweise in eigenen Feldern (V44-09): Beitrag, Seite, Eintrag, Kategorie, Schlagwort, Benutzer und Tabelle.
 *
 * Gespeichert wird `typ:id`. Exportpakete enthalten `typ:@slug`; der Import übernimmt das unverändert, und gelesen wird es, sobald
 * es das Ziel gibt (ein Paket kann Inhalte enthalten, die aufeinander verweisen). Benutzer haben keinen Slug und folgen beim
 * Import der Zuordnung der Autoren.
 *
 * `links()` liefert nur öffentlich sichtbare Ziele, `label()` und `search()` sind für den Adminbereich. E-Mail-Adressen und
 * Anmeldenamen gibt diese Klasse nirgends aus.
 *
 * @package CMSv2\Core\Services\Content\CustomFields
 */

declare(strict_types=1);

namespace CMS\Services\Content\CustomFields;

use CMS\Database;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\MemberService;
use CMS\Services\Search\EntrySearchProvider;
use CMS\Services\Search\PageSearchProvider;
use CMS\Services\Search\PostSearchProvider;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldReferences
{
    public const PATTERN = '/^([a-z][a-z0-9_]{0,39}):(?:([1-9]\d{0,9})|@([^\s:<>"\'\x00-\x1F]{1,255}))$/uD';
    /** Ziele, die keine Inhalte sind; als Schlüssel eigener Inhaltstypen gesperrt. */
    public const NON_CONTENT = ['category', 'tag', 'user', 'table'];
    /** Aktion des Sicherheitstokens für die Suche aus dem Editor (`/api/v1/admin/field-references`). */
    public const TOKEN_ACTION = 'custom_field_references';
    private const STATUS_LABELS = ['draft' => 'Entwurf', 'pending' => 'in Prüfung', 'private' => 'privat', 'trash' => 'im Papierkorb'];

    private static ?self $instance = null;

    private Database $db;
    /** @var array<string, int> */
    private array $ids = [];
    /** @var array<string, array{title: string, url: string}|null> */
    private array $links = [];

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
    }

    public function forget(): void
    {
        $this->ids = $this->links = [];
    }

    /** Darf ein Feld dieses Typs auf diese Art verweisen? Quellen des Feldes gelten nur beim Speichern. */
    public static function accepts(CustomFieldDefinition $field, string $reference, bool $stored = false): bool
    {
        if (preg_match(self::PATTERN, $reference, $match) !== 1) {
            return false;
        }
        $fits = match ($field->type) {
            CustomFieldTypes::TAXONOMY => $match[1] === 'category' || $match[1] === 'tag',
            CustomFieldTypes::USER => $match[1] === 'user',
            CustomFieldTypes::TABLE => $match[1] === 'table',
            default => !in_array($match[1], self::NON_CONTENT, true),
        };

        return $fits && ($stored || $field->sources() === [] || in_array($match[1], $field->sources(), true));
    }

    /** ID des Ziels oder 0, wenn es das Ziel (noch) nicht gibt. Bei `typ:id` ohne Prüfung. */
    public function id(string $reference): int
    {
        if (preg_match(self::PATTERN, $reference, $match) !== 1) {
            return 0;
        }
        if (($match[2] ?? '') !== '') {
            return (int) $match[2];
        }
        if (!isset($this->ids[$reference])) {
            $target = $this->target($match[1]);
            $this->ids[$reference] = $target === null || $target['slug'] === '' ? 0
                : (int) $this->db->get_var("SELECT id FROM {$target['table']} WHERE {$target['slug']} = ? {$target['scope']} LIMIT 1", [$match[3]]);
        }

        return $this->ids[$reference];
    }

    /** Verweis für ein Exportpaket (`typ:@slug`); Benutzer unverändert, ohne Ziel null. */
    public function portable(string $reference): ?string
    {
        $kind = strstr($reference, ':', true) ?: '';
        if ($kind === 'user' || str_contains($reference, ':@')) {
            return $reference;
        }
        $target = $this->target($kind);
        $slug = $target === null ? '' : trim((string) $this->db->get_var("SELECT {$target['slug']} FROM {$target['table']} WHERE id = ? {$target['scope']} LIMIT 1", [$this->id($reference)]));

        return $slug !== '' && preg_match(self::PATTERN, $kind . ':@' . $slug) === 1 ? $kind . ':@' . $slug : null;
    }

    /**
     * Öffentlich sichtbare Ziele in der Reihenfolge der Verweise. Tabellen und Konten ohne öffentliche Autorenseite haben eine
     * leere Adresse.
     *
     * @param list<string> $references
     * @return array<string, array{type: string, id: int, title: string, url: string}>
     */
    public function links(array $references, string $locale = 'de'): array
    {
        $missing = [];
        foreach ($references as $reference) {
            $id = $this->id($reference);
            $kind = (string) strstr($reference, ':', true);
            if ($id > 0 && !array_key_exists("{$locale}|{$kind}:{$id}", $this->links)) {
                $missing[$kind][$id] = $id;
            }
        }
        foreach ($missing as $kind => $ids) {
            $found = $this->load((string) $kind, array_values($ids), $locale);
            foreach ($ids as $id) {
                $this->links["{$locale}|{$kind}:{$id}"] = $found[$id] ?? null;
            }
        }

        $links = [];
        foreach ($references as $reference) {
            $kind = (string) strstr($reference, ':', true);
            $id = $this->id($reference);
            $link = $this->links["{$locale}|{$kind}:{$id}"] ?? null;
            if ($link !== null) {
                $links[$reference] = ['type' => $kind, 'id' => $id] + $link;
            }
        }

        return $links;
    }

    /** Bezeichnung im Adminbereich, auch für nicht öffentliche oder fehlende Ziele. */
    public function label(string $reference): string
    {
        $kind = (string) strstr($reference, ':', true);
        $target = $this->target($kind);
        $id = $this->id($reference);
        $row = $target !== null && $id > 0
            ? $this->db->get_row("SELECT {$target['select']} FROM {$target['table']} WHERE id = ? {$target['scope']} LIMIT 1", [$id])
            : null;

        return $row !== null ? self::rowLabel((array) $row, $kind) : sprintf('%s (nicht gefunden)', substr($reference, strlen($kind) + 1));
    }

    /**
     * Treffer für die Auswahl im Editor, neueste zuerst.
     *
     * @param list<string> $kinds
     * @param bool $publicOnly nur veröffentlichte Inhalte (Konten ohne Zugang zum ganzen Adminbereich)
     * @return list<array{ref: string, label: string, kind: string}>
     */
    public function search(array $kinds, string $query, bool $publicOnly = false, int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        $like = '%' . \cms_escape_like(mb_substr(trim($query), 0, 100)) . '%';
        $names = CustomFieldDefinitionRepository::contentTargets() + CustomFieldSettings::TAXONOMIES + ['user' => 'Benutzer', 'table' => 'Tabelle'];
        $results = [];
        foreach ($kinds as $kind) {
            $target = $this->target($kind);
            if ($target === null) {
                continue;
            }
            $visible = $publicOnly && str_contains($target['select'], 'status') ? "AND status = 'published' AND (published_at IS NULL OR published_at <= NOW())" : '';
            $rows = $this->db->get_results(
                "SELECT {$target['select']} FROM {$target['table']} WHERE {$target['title']} LIKE ? {$target['scope']} {$target['hide']} {$visible} ORDER BY id DESC LIMIT {$limit}",
                [$like]
            ) ?: [];
            foreach ($rows as $row) {
                $results[] = ['ref' => $kind . ':' . (int) $row->id, 'label' => self::rowLabel((array) $row, $kind), 'kind' => $names[$kind] ?? $kind];
            }
        }

        return array_slice($results, 0, $limit * 2);
    }

    /**
     * Arten, auf die ein Feld verweisen darf.
     *
     * @return list<string>
     */
    public static function kinds(CustomFieldDefinition $field): array
    {
        $all = match ($field->type) {
            CustomFieldTypes::TAXONOMY => array_keys(CustomFieldSettings::TAXONOMIES),
            CustomFieldTypes::USER => ['user'],
            CustomFieldTypes::TABLE => ['table'],
            default => array_map('strval', array_keys(CustomFieldDefinitionRepository::contentTargets())),
        };

        return $field->sources() !== [] ? array_values(array_intersect($all, $field->sources())) : $all;
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /**
     * @param list<int> $ids
     * @return array<int, array{title: string, url: string}>
     */
    private function load(string $kind, array $ids, string $locale): array
    {
        if ($kind === 'user') {
            return $this->users($ids, $locale);
        }
        if (in_array($kind, self::NON_CONTENT, true)) {
            $target = $this->target($kind);
            $links = [];
            $rows = $this->db->get_results("SELECT * FROM {$target['table']} WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") {$target['hide']}", $ids) ?: [];
            foreach ($rows as $row) {
                $slug = $locale === 'en' && trim((string) ($row->slug_en ?? '')) !== '' ? (string) $row->slug_en : (string) ($row->slug ?? '');
                $links[(int) $row->id] = [
                    'title' => (string) ($row->{$target['title']} ?? ''),
                    'url' => $kind === 'table' || $slug === '' ? '' : \cms_get_archive_url($kind, $slug, $locale),
                ];
            }

            return $links;
        }

        $provider = match ($kind) {
            'post' => new PostSearchProvider($this->db),
            'page' => new PageSearchProvider($this->db),
            default => null,
        };
        if ($provider === null) {
            $type = ContentTypeRepository::getInstance()->byKey($kind);
            $provider = $type !== null && $type->active ? new EntrySearchProvider($type, $this->db) : null;
        }

        return $provider?->publicLinks($ids, $locale) ?? [];
    }

    /**
     * Anzeigenamen aktiver Konten, deren Profil nicht auf „privat“ steht; verlinkt nur mit öffentlicher Autorenseite.
     *
     * @param list<int> $ids
     * @return array<int, array{title: string, url: string}>
     */
    private function users(array $ids, string $locale): array
    {
        $prefix = $this->db->getPrefix();
        $rows = $this->db->get_results(
            "SELECT u.id, u.display_name,
                    EXISTS (SELECT 1 FROM {$prefix}posts p WHERE p.author_id = u.id AND p.trashed_at IS NULL AND " . \cms_post_publication_where('p') . ") AS has_posts
             FROM {$prefix}users u WHERE u.status = 'active' AND u.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids
        ) ?: [];
        $members = MemberService::getInstance();
        $links = [];
        foreach ($rows as $row) {
            $visibility = (string) ($members->getPrivacySettings((int) $row->id)['profile_visibility'] ?? 'members');
            $name = trim((string) ($row->display_name ?? ''));
            if ($name === '' || str_contains($name, '@') || $visibility === 'private') {
                continue;
            }
            $path = !empty($row->has_posts) || $visibility === 'public' ? $members->buildPublicAuthorPath((int) $row->id) : '';
            $links[(int) $row->id] = [
                'title' => $name,
                'url' => $path !== '' ? \CMS\Services\ContentLocalizationService::getInstance()->buildLocalizedPath($path, $locale) : '',
            ];
        }

        return $links;
    }

    /** @return array{table: string, title: string, slug: string, select: string, scope: string, hide: string}|null */
    private function target(string $kind): ?array
    {
        $prefix = $this->db->getPrefix();
        $content = 'id, title, status, published_at, trashed_at';

        return match ($kind) {
            'post', 'page' => ['table' => $prefix . $kind . 's', 'title' => 'title', 'slug' => 'slug', 'select' => $content, 'scope' => '', 'hide' => 'AND trashed_at IS NULL'],
            'category' => ['table' => $prefix . 'post_categories', 'title' => 'name', 'slug' => 'slug', 'select' => 'id, name AS title', 'scope' => '', 'hide' => ''],
            'tag' => ['table' => $prefix . 'post_tags', 'title' => 'name', 'slug' => 'slug', 'select' => 'id, name AS title', 'scope' => '', 'hide' => ''],
            'table' => [
                'table' => $prefix . 'site_tables', 'title' => 'table_name', 'slug' => 'table_slug', 'select' => 'id, table_name AS title, trashed_at', 'scope' => '',
                // Hub-Sites liegen in derselben Tabelle, sind aber ganze Seiten.
                'hide' => "AND trashed_at IS NULL AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(settings_json, '$.content_mode')), 'table') <> 'hub'",
            ],
            'user' => ['table' => $prefix . 'users', 'title' => 'display_name', 'slug' => '', 'select' => 'id, display_name AS title', 'scope' => '', 'hide' => "AND status = 'active'"],
            default => ($type = ContentTypeRepository::getInstance()->byKey($kind)) !== null
                ? ['table' => $prefix . 'content_entries', 'title' => 'title', 'slug' => 'slug', 'select' => $content, 'scope' => 'AND content_type_id = ' . $type->id, 'hide' => 'AND trashed_at IS NULL']
                : null,
        };
    }

    /** @param array<string, mixed> $row */
    private static function rowLabel(array $row, string $kind): string
    {
        $title = trim((string) ($row['title'] ?? ''));
        if ($kind === 'user' && str_contains($title, '@')) {
            $title = '';
        }
        $title = $title !== '' ? $title : 'Ohne Namen #' . (int) $row['id'];
        $status = !empty($row['trashed_at']) ? 'trash' : (string) ($row['status'] ?? '');
        $hint = self::STATUS_LABELS[$status] ?? ($status === 'published' && !empty($row['published_at']) && (string) $row['published_at'] > date('Y-m-d H:i:s') ? 'geplant' : '');

        return $hint !== '' ? $title . ' (' . $hint . ')' : $title;
    }
}
