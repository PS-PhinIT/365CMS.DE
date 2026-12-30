<?php
/**
 * Content Localization Service
 *
 * Verwaltet sprachspezifische Content-Varianten für Seiten, Beiträge und Hub-Sites.
 * Die Standardsprache bleibt Deutsch; Englisch steht in Spalten wie `title_en`, weitere
 * Sprachen (4.4.0) stehen in `content_translations` und werden als `title_fr` usw. eingeblendet
 * (Content\Translation\TranslationRepository). Ausgeliefert werden sie über Prefix-Pfade wie `/en/...`.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Hooks;
use CMS\Services\Content\Translation\HubTranslationService;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TermTranslationService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Schema\LocaleColumnWatch;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentLocalizationService
{
    private static ?self $instance = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
    }

    /**
     * @return string[]
     */
    public function getContentLocales(): array
    {
        $locales = ['en', ...LocaleRegistry::additional()];

        $filtered = Hooks::applyFilters('cms_content_supported_locales', $locales);
        if (!is_array($filtered)) {
            return $locales;
        }

        $normalized = [];
        foreach ($filtered as $locale) {
            if (!is_string($locale)) {
                continue;
            }

            $locale = $this->normalizeLocale($locale);
            if ($locale === '' || $locale === 'de') {
                continue;
            }

            $normalized[] = $locale;
        }

        $normalized = array_values(array_unique($normalized));
        sort($normalized);

        return $normalized !== [] ? $normalized : $locales;
    }

    public function normalizeLocale(string $locale): string
    {
        $locale = strtolower(trim($locale));
        return preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/', $locale) === 1 ? $locale : '';
    }

    /** Option, die SchemaManager setzt, sobald die generierten Spalten `posts.has_locale_de/_en` existieren. */
    public const POST_LOCALE_COLUMNS_OPTION = 'posts_locale_columns';

    /**
     * SQL-Bedingung „Beitrag ist in dieser Sprache verfügbar“ für Listen-, Archiv- und Tag-Abfragen.
     *
     * Für `de` und `en` nutzt sie die gespeicherten, indizierten Spalten `has_locale_de`/`has_locale_en`
     * (siehe SchemaManager::ensurePostLocaleColumns()); ohne diese Spalten fällt sie auf den
     * gleichwertigen Ausdruck über die Inhaltsspalten zurück.
     */
    public function buildPostAvailabilitySql(string $alias, string $locale): string
    {
        $locale = $this->normalizeLocale($locale);
        if ($locale === '') {
            $locale = 'de';
        }

        if ($locale !== 'de' && !in_array($locale, $this->getContentLocales(), true)) {
            return '1=1';
        }

        if (($locale === 'de' || $locale === 'en') && $this->hasPostLocaleColumns()) {
            return self::columnPrefix($alias) . 'has_locale_' . $locale . ' = 1';
        }

        if (LocaleRegistry::isTableLocale($locale)) {
            return TranslationRepository::availabilitySql('post', $alias, $locale);
        }

        return LocaleColumnWatch::mark(self::postLocaleAvailabilityExpression($locale, $alias));
    }

    /**
     * Ausdruck über die Inhaltsspalten; dient als Definition der generierten Spalten und als Fallback.
     *
     * - `de`: deutscher Inhalt vorhanden und kein reiner Alt-Beitrag mit nur englischem Slug
     * - `en`: englischer Inhalt vorhanden oder englischer Slug gesetzt
     * - andere Sprachen: Inhalt in `*_{locale}` vorhanden
     */
    public static function postLocaleAvailabilityExpression(string $locale, string $alias = ''): string
    {
        $p = self::columnPrefix($alias);
        $filled = static fn (string $column): string => "CHAR_LENGTH(TRIM(COALESCE({$p}{$column}, ''))) > 0";
        $content = static fn (string $suffix): string => '(' . $filled('content' . $suffix)
            . ' OR ' . $filled('excerpt' . $suffix)
            . ' OR ' . $filled('title' . $suffix) . ')';

        if ($locale === '' || $locale === 'de') {
            return '(' . $content('') . ' AND NOT (' . $filled('slug_en') . ' AND NOT ' . $content('_en') . '))';
        }

        if ($locale === 'en') {
            return '(' . $content('_en') . ' OR ' . $filled('slug_en') . ')';
        }

        return $content('_' . $locale);
    }

    /**
     * Wie postLocaleAvailabilityExpression() für Seiten (ohne Kurzfassung; Seiten führen kein `excerpt_*`).
     *
     * - `de`: deutscher Titel oder Inhalt vorhanden
     * - `en`: englischer Titel/Inhalt vorhanden oder englischer Slug gesetzt
     * - andere Sprachen: Titel oder Inhalt in `*_{locale}` vorhanden
     */
    public static function pageLocaleAvailabilityExpression(string $locale, string $alias = ''): string
    {
        $p = self::columnPrefix($alias);
        $filled = static fn (string $column): string => "CHAR_LENGTH(TRIM(COALESCE({$p}{$column}, ''))) > 0";
        $content = static fn (string $suffix): string => '(' . $filled('content' . $suffix) . ' OR ' . $filled('title' . $suffix) . ')';

        if ($locale === '' || $locale === 'de') {
            return $content('');
        }

        if ($locale === 'en') {
            return '(' . $content('_en') . ' OR ' . $filled('slug_en') . ')';
        }

        return $content('_' . $locale);
    }

    /** SQL-Bedingung „Seite ist in dieser Sprache verfügbar“ (wie buildPostAvailabilitySql() für Beiträge). */
    public function buildPageAvailabilitySql(string $alias, string $locale): string
    {
        $locale = $this->normalizeLocale($locale);

        return LocaleRegistry::isTableLocale($locale)
            ? TranslationRepository::availabilitySql('page', $alias, $locale)
            : LocaleColumnWatch::mark(self::pageLocaleAvailabilityExpression($locale, $alias));
    }

    /**
     * Sprachfassungen einer Liste in einer Abfrage laden, bevor localizePost()/localizePage() je Zeile läuft.
     *
     * @param array<mixed> $ids
     */
    public function primeTranslations(string $type, array $ids, string $locale): void
    {
        if (LocaleRegistry::isTableLocale($locale)) {
            try {
                TranslationRepository::getInstance()->prime($type, $ids, $locale);
            } catch (\Throwable) {
                // Ohne Tabelle (Update läuft noch) gilt die deutsche Fassung.
            }
        }
    }

    private function hasPostLocaleColumns(): bool
    {
        try {
            return OptionStore::getInstance()->get(self::POST_LOCALE_COLUMNS_OPTION) === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    private static function columnPrefix(string $alias): string
    {
        $alias = trim($alias);

        return $alias !== '' ? rtrim($alias, '.') . '.' : '';
    }

    public function getAlternateLocale(string $currentLocale): string
    {
        $currentLocale = $this->normalizeLocale($currentLocale);

        if ($currentLocale !== '' && $currentLocale !== 'de') {
            return 'de';
        }

        $locales = $this->getContentLocales();
        return $locales[0] ?? 'en';
    }

    public function buildLocalizedPath(string $path, string $locale = 'de'): string
    {
        $locale = $this->normalizeLocale($locale);
        $normalizedPath = $this->normalizePath($path);
        $basePath = $this->resolveRequestContext($normalizedPath)['base_uri'] ?? $normalizedPath;
        $basePath = $this->normalizePath((string) $basePath);

        if ($locale === '' || $locale === 'de') {
            return $basePath;
        }

        if ($basePath === '/') {
            return '/' . $locale;
        }

        return '/' . $locale . $basePath;
    }

    /**
     * @return array{uri:string,base_uri:string,locale:string,is_localized:bool}
     */
    public function resolveRequestContext(string $uri): array
    {
        $uri = $this->normalizePath($uri);

        $context = [
            'uri' => $uri,
            'base_uri' => $uri,
            'locale' => 'de',
            'is_localized' => false,
        ];

        foreach ($this->getContentLocales() as $locale) {
            $prefix = '/' . $locale;
            if ($uri === $prefix || str_starts_with($uri, $prefix . '/')) {
                $baseUri = substr($uri, strlen($prefix));
                if ($baseUri === false || $baseUri === '' || $baseUri === '/') {
                    $baseUri = '/';
                }

                $context['base_uri'] = $this->normalizePath($baseUri);
                $context['locale'] = $locale;
                $context['is_localized'] = true;
                break;
            }
        }

        $filtered = Hooks::applyFilters('cms_content_request_context', $context, $uri);
        return is_array($filtered) ? array_merge($context, $filtered) : $context;
    }

    public function localizePage(array $page, string $locale): array
    {
        return $this->localizePageRow(TranslationRepository::getInstance()->hydrate('page', $page, $locale), $locale);
    }

    /** Eintrag eines eigenen Inhaltstyps; Felder und Filter wie bei Seiten, die Sprachfassung gehört zum Eintrag. */
    public function localizeEntry(array $entry, string $locale): array
    {
        return $this->localizePageRow(TranslationRepository::getInstance()->hydrate('content_entry', $entry, $locale), $locale);
    }

    private function localizePageRow(array $page, string $locale): array
    {
        $page = $this->localizeArrayPayload($page, ['title', 'content', 'excerpt', 'meta_title', 'meta_description'], $locale, 'page');
        // Basis-Slug (DE) bleibt für hreflang/Canonical erhalten, auch wenn `slug` lokalisiert wird.
        $page['slug_base'] = (string) ($page['slug_base'] ?? $page['slug'] ?? '');
        $page['slug'] = $this->resolveLocalizedSlug($page, $locale);

        return $page;
    }

    public function localizePost(array $post, string $locale): array
    {
        $post = TranslationRepository::getInstance()->hydrate('post', $post, $locale);
        $post = $this->localizeArrayPayload($post, ['title', 'content', 'excerpt', 'meta_title', 'meta_description'], $locale, 'post');
        // Basis-Slug (DE) bleibt für hreflang/Canonical erhalten, auch wenn `slug` lokalisiert wird.
        $post['slug_base'] = (string) ($post['slug_base'] ?? $post['slug'] ?? '');
        $post['slug'] = $this->resolveLocalizedSlug($post, $locale);

        return TermTranslationService::getInstance()->localizePostCategory($post, $locale);
    }

    public function resolveLocalizedSlug(array $payload, string $locale): string
    {
        $locale = $this->normalizeLocale($locale);
        if ($locale !== '' && $locale !== 'de') {
            $localizedKey = 'slug_' . $locale;
            $localizedSlug = trim((string) ($payload[$localizedKey] ?? ''));
            if ($localizedSlug !== '') {
                return $localizedSlug;
            }
        }

        return trim((string) ($payload['slug'] ?? ''));
    }

    /** Übersetzbare Einstellungen einer Hub-Site. */
    private const HUB_FIELDS = ['hub_badge', 'hub_description', 'hub_hero_title', 'hub_hero_text', 'hub_cta_label', 
        'hub_meta_audience', 'hub_meta_owner', 'hub_meta_update_cycle', 'hub_meta_focus', 'hub_meta_kpi'];

    public function localizeHubSettings(array $settings, string $locale, array $context = []): array
    {
        if ($locale !== 'de') {
            foreach (self::HUB_FIELDS as $key) {
                $localizedKey = $key . '_' . $locale;
                if (array_key_exists($localizedKey, $settings) && trim((string)($settings[$localizedKey] ?? '')) !== '') {
                    $settings[$key] = (string)$settings[$localizedKey];
                }
            }
        }

        $settings = HubTranslationService::getInstance()->localize($settings, self::HUB_FIELDS, (int) ($context['table']['id'] ?? 0), $locale);
        $settings['content_locale'] = $locale;
        $settings['content_base_locale'] = 'de';

        $settings = Hooks::applyFilters('cms_localized_hub_settings', $settings, $locale, $context);
        $settings = Hooks::applyFilters('cms_localized_content_payload', $settings, 'hub_settings', $locale, $context);

        return is_array($settings) ? $settings : [];
    }

    public function localizeHubCards(array $cards, string $locale, array $context = []): array
    {
        if ($locale !== 'de') {
            foreach ($cards as $index => $card) {
                if (!is_array($card)) {
                    continue;
                }

                foreach (['title', 'summary', 'badge', 'meta', 'meta_left', 'meta_right', 'image_alt', 'button_text'] as $key) {
                    $localizedKey = $key . '_' . $locale;
                    if (array_key_exists($localizedKey, $card) && trim((string)($card[$localizedKey] ?? '')) !== '') {
                        $card[$key] = (string)$card[$localizedKey];
                    }
                }

                $cards[$index] = $card;
            }
        }

        if (LocaleRegistry::isTableLocale($locale)) {
            $translations = HubTranslationService::getInstance();
            $hubId = (int) ($context['table']['id'] ?? 0);
            foreach ($cards as $index => $card) {
                $cards[$index] = is_array($card) ? $translations->localize($card, ['title', 'summary', 'badge', 'meta', 'meta_left', 'meta_right', 'image_alt', 'button_text'], $hubId, $locale) : $card;
            }
        }

        $cards = Hooks::applyFilters('cms_localized_hub_cards', $cards, $locale, $context);
        $cards = Hooks::applyFilters('cms_localized_content_payload', $cards, 'hub_cards', $locale, $context);

        return is_array($cards) ? $cards : [];
    }

    private function localizeArrayPayload(array $payload, array $fields, string $locale, string $type): array
    {
        // Vor dem Überblenden merken, ob es eine deutsche Fassung gibt (hreflang, 4.4.0); Listen ohne Inhalt lassen es offen.
        if (!isset($payload['content_has_base']) && array_key_exists('title', $payload) && array_key_exists('content', $payload)) {
            $payload['content_has_base'] = trim((string) $payload['title']) !== '' || trim((string) $payload['content']) !== '';
        }
        if ($locale !== 'de') {
            foreach ($fields as $field) {
                $localizedKey = $field . '_' . $locale;
                if (array_key_exists($localizedKey, $payload) && trim((string)($payload[$localizedKey] ?? '')) !== '') {
                    $payload[$field] = (string)$payload[$localizedKey];
                }
            }
        }

        $payload['content_locale'] = $locale;
        $payload['content_base_locale'] = 'de';

        $payload = Hooks::applyFilters('cms_localized_' . $type . '_payload', $payload, $locale);
        $payload = Hooks::applyFilters('cms_localized_content_payload', $payload, $type, $locale);

        return is_array($payload) ? $payload : [];
    }

    private function normalizePath(string $path): string
    {
        $normalized = '/' . trim($path, '/');
        $normalized = preg_replace('#/+#', '/', $normalized) ?? $normalized;

        return $normalized === '/.' ? '/' : ($normalized !== '/' ? rtrim($normalized, '/') : '/');
    }
}
