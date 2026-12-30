<?php
/**
 * Eine Inhaltsquelle der verwalteten API: Beiträge, Seiten oder ein eigener Inhaltstyp (4.4.0, V44-04).
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentLocalizationService;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiContentSource
{
    /**
     * @param string $key Name in der API: `posts`, `pages` oder Schlüssel des Inhaltstyps
     * @param string $kind `post`, `page` oder `content_entry`
     */
    private function __construct(public readonly string $key, public readonly string $kind, public readonly string $table, public readonly ?ContentTypeDefinition $definition = null)
    {
    }

    public static function find(string $key): ?self
    {
        if ($key === 'posts' || $key === 'pages') {
            return new self($key, substr($key, 0, -1), $key);
        }
        $definition = ContentTypeRepository::getInstance()->byKey($key);

        return $definition !== null && $definition->active ? new self($key, 'content_entry', 'content_entries', $definition) : null;
    }

    /** Typ für Felder, Suche und Ausgabe des Inhalts. */
    public function contentType(): string
    {
        return $this->definition->key ?? $this->kind;
    }

    /**
     * Die eine Sichtbarkeitsregel der API (Tabellenalias `e`): veröffentlicht, Termin erreicht, richtiger Typ.
     * Listen, Einzelabruf, Suche und Sitemap verwenden nur sie.
     */
    public function visibleSql(): string
    {
        return \cms_post_publication_where('e') . ($this->definition !== null ? ' AND e.content_type_id = ' . $this->definition->id : '');
    }

    /** SQL-Bedingung „es gibt eine Fassung in dieser Sprache“. Die Sprache ist vorher gegen die Liste der Website geprüft. */
    public function availableSql(string $locale): string
    {
        $localization = ContentLocalizationService::getInstance();

        return match ($this->kind) {
            'post' => $localization->buildPostAvailabilitySql('e', $locale),
            'page' => $localization->buildPageAvailabilitySql('e', $locale),
            default => match (true) {
                $locale === 'de' => "e.title <> ''",
                LocaleRegistry::isTableLocale($locale) => TranslationRepository::availabilitySql('content_entry', 'e', $locale),
                default => ContentLocalizationService::pageLocaleAvailabilityExpression($locale, 'e'),
            },
        };
    }
}
