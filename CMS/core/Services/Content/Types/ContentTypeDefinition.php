<?php
/**
 * Definition eines eigenen Inhaltstyps (4.4.0, V44-01), unveränderlich. Einträge aller Typen liegen in `content_entries`.
 *
 * @package CMSv2\Core\Services\Content\Types
 */

declare(strict_types=1);

namespace CMS\Services\Content\Types;

use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\ContentLocalizationService;
use CMS\Services\SEO\EntrySchema;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentTypeDefinition
{
    /**
     * Schlüssel: Teil von Fähigkeiten, Papierkorb- und Suchtyp; steht nach dem Anlegen fest. Kein Unterstrich am Ende:
     * cms_normalize_role_capability() schneidet ihn ab, `ab_` teilte sich sonst die Rechte mit `ab`.
     */
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,28}[a-z0-9]$/D';
    public const PREFIX_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';
    /** Format von `settings_json`. */
    public const SETTINGS_VERSION = 1;
    /** Auswahl für das Admin-Menü; alle Symbole liegen im Admin-Teilsatz der Schrift. */
    public const ICONS = ['box', 'list-details', 'photo', 'calendar', 'tags', 'users', 'star', 'book', 'map', 'building'];

    /**
     * @param array{type: string, map: array<string, string>, fixed: array<string, string>}|array{} $schema Strukturierte Daten, siehe EntrySchema
     * @param int|null $accessRuleId Vorgabe für Zugriffsregeln (4.6.1): null = keine, 0 = öffentlich; setzt AccessRuleRepository::setTypeDefault()
     */
    public function __construct(
        public readonly int $id,
        public readonly string $key,
        public readonly string $label,
        public readonly string $singular,
        public readonly string $routePrefix,
        public readonly string $labelEn = '',
        public readonly string $singularEn = '',
        public readonly string $description = '',
        public readonly string $descriptionEn = '',
        public readonly string $icon = 'box',
        public readonly bool $hasContent = true,
        public readonly bool $hasExcerpt = true,
        public readonly bool $hasImage = true,
        public readonly bool $hasArchive = true,
        public readonly int $perPage = 12,
        public readonly bool $searchable = true,
        public readonly bool $inSitemap = true,
        public readonly bool $active = true,
        public readonly array $schema = [],
        public readonly ?int $accessRuleId = null,
    ) {
    }

    /** @param array<string, mixed> $row Zeile aus `content_types` */
    public static function fromRow(array $row): self
    {
        $settings = json_decode((string) ($row['settings_json'] ?? ''), true);
        $settings = is_array($settings) ? $settings : [];
        $text = static fn (string $key): string => is_string($settings[$key] ?? null) ? $settings[$key] : '';
        $flag = static fn (string $key): bool => !array_key_exists($key, $settings) || !empty($settings[$key]);
        $label = (string) $row['label'];

        return new self(
            (int) $row['id'],
            (string) $row['slug'],
            $label,
            $text('singular') ?: $label,
            (string) $row['route_prefix'],
            $text('label_en'),
            $text('singular_en'),
            $text('description'),
            $text('description_en'),
            in_array($text('icon'), self::ICONS, true) ? $text('icon') : self::ICONS[0],
            $flag('content'),
            $flag('excerpt'),
            $flag('image'),
            $flag('archive'),
            max(1, min(100, (int) ($settings['per_page'] ?? 12))),
            $flag('search'),
            $flag('sitemap'),
            !empty($row['is_active']),
            EntrySchema::normalize($settings['schema'] ?? null),
            AccessRuleRepository::storedRule($settings['access_rule_id'] ?? null),
        );
    }

    /** Eigene Einträge anlegen, bearbeiten und einreichen. */
    public function editCapability(): string
    {
        return 'edit_content_' . $this->key;
    }

    /** Alle Einträge verwalten, veröffentlichen und löschen. */
    public function manageCapability(): string
    {
        return 'manage_content_' . $this->key;
    }

    public function labelFor(string $locale): string
    {
        return $locale !== 'de' && $this->labelEn !== '' ? $this->labelEn : $this->label;
    }

    public function singularFor(string $locale): string
    {
        return $locale !== 'de' && $this->singularEn !== '' ? $this->singularEn : $this->singular;
    }

    public function descriptionFor(string $locale): string
    {
        return $locale !== 'de' && $this->descriptionEn !== '' ? $this->descriptionEn : $this->description;
    }

    /** @param array<string, string|int> $query leere Werte entfallen */
    public function adminUrl(array $query = []): string
    {
        return '/admin/content-entries?' . http_build_query(['type' => $this->key] + array_filter($query, static fn (string|int $value): bool => $value !== '' && $value !== 0));
    }

    /** Wurzelrelativer Pfad der Übersicht. */
    public function archivePath(string $locale = 'de'): string
    {
        return ContentLocalizationService::getInstance()->buildLocalizedPath('/' . $this->routePrefix, $locale);
    }

    /**
     * Wurzelrelativer Pfad eines Eintrags; ohne eigenen Slug der Sprache gilt der deutsche.
     *
     * @param array<string, mixed> $entry Zeile mit `slug`, `slug_en` und ggf. `slug_base`
     */
    public function entryPath(array $entry, string $locale = 'de'): string
    {
        $slug = trim((string) ($entry['slug_base'] ?? $entry['slug'] ?? ''));
        if ($locale !== 'de' && trim((string) ($entry['slug_' . $locale] ?? '')) !== '') {
            $slug = trim((string) $entry['slug_' . $locale]);
        }

        return ContentLocalizationService::getInstance()->buildLocalizedPath('/' . $this->routePrefix . '/' . $slug, $locale);
    }
}
