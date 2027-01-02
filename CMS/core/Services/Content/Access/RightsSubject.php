<?php
declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Database;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Types\ContentTypeRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Worum es geht (4.6.1): Typ, Nummer, Autor, Hauptkategorie und Status eines Inhalts. Einträge eigener Inhaltstypen haben keine
 * Kategorie und gelten wie „ohne Kategorie“.
 */
final readonly class RightsSubject
{
    /** Tabellenart der Einträge; der Typ steht dort in `content_type_id`. */
    public const TYPE_ENTRY = 'content_entry';

    private function __construct(
        public string $type,
        public int $id,
        public int $authorId,
        public ?int $categoryId,
        public string $status,
        public bool $isDraft,
        private bool $complete,
    ) {
    }

    /**
     * Aus einer gelesenen Zeile. Fehlen `author_id` oder `category_id`, liest ContentRights sie bei Bedarf über `id` nach.
     *
     * @param string $type `post`, `page`, Schlüssel eines Inhaltstyps oder `content_entry` (dann mit `content_type_id`)
     * @param array<string, mixed>|object $row
     */
    public static function ofRow(string $type, array|object $row): self
    {
        $row = is_object($row) ? get_object_vars($row) : $row;
        if ($type === self::TYPE_ENTRY) {
            $type = (string) ContentTypeRepository::getInstance()->find((int) ($row['content_type_id'] ?? 0))?->key;
        }
        $categories = self::hasCategories($type);

        return new self(
            $type,
            (int) ($row['id'] ?? 0),
            (int) ($row['author_id'] ?? 0),
            $categories ? self::category($row['category_id'] ?? null) : null,
            (string) ($row['status'] ?? ''),
            false,
            array_key_exists('author_id', $row) && (!$categories || array_key_exists('category_id', $row)),
        );
    }

    /** Inhalt frisch lesen; null, wenn es ihn nicht gibt. Auch Inhalte im Papierkorb. */
    public static function load(string $type, int $id): ?self
    {
        if ($id <= 0 || $type === '') {
            return null;
        }
        $definition = $type === self::TYPE_ENTRY || self::hasCategories($type) ? null : ContentTypeRepository::getInstance()->byKey($type);
        if ($definition === null && $type !== self::TYPE_ENTRY && !self::hasCategories($type)) {
            return null;
        }
        $db = Database::instance();
        [$table, $column] = match ($type) {
            ContentWorkflow::TYPE_POST => ['posts', 'category_id'],
            ContentWorkflow::TYPE_PAGE => ['pages', 'category_id'],
            default => ['content_entries', 'content_type_id'],
        };
        $row = $db->get_row(
            "SELECT id, author_id, status, {$column} FROM {$db->getPrefix()}{$table} WHERE id = ?" . ($definition !== null ? ' AND content_type_id = ' . $definition->id : ''),
            [$id]
        );

        return $row ? self::ofRow($type, $row) : null;
    }

    /** Ein neuer Inhalt oder das Ziel eines Kategoriewechsels: Gefragt wird, ob er hier liegen darf. */
    public static function draft(string $type, int $authorId, ?int $categoryId = null): self
    {
        return new self($type, 0, $authorId, self::hasCategories($type) ? self::category($categoryId) : null, '', true, true);
    }

    public static function hasCategories(string $type): bool
    {
        return $type === ContentWorkflow::TYPE_POST || $type === ContentWorkflow::TYPE_PAGE;
    }

    /** @internal Vollständig, notfalls nachgelesen; null, wenn das nicht geht. */
    public function completed(): ?self
    {
        return $this->complete ? $this : self::load($this->type, $this->id);
    }

    private static function category(mixed $value): ?int
    {
        return (int) $value > 0 ? (int) $value : null;
    }
}
