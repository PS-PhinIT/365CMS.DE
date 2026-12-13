<?php
/**
 * Translation Service
 *
 * Internationalisierung über Symfony Translation (wenn verfügbar)
 * mit robustem Fallback für Shared-Hosting-Umgebungen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

final class TranslationService
{
    private static ?self $instance = null;

    /** Audit 4.2.0 (AP-12.3): Schlüsselpräfix der Sprachkataloge im CacheManager, Formatstand und Gültigkeit in Sekunden. */
    public const CATALOG_CACHE_PREFIX = 'lang_catalog_';
    private const CATALOG_CACHE_FORMAT = '1';
    private const CATALOG_CACHE_TTL = 86400;

    private readonly Database $db;
    private readonly string $prefix;
    private readonly string $langPath;

    private string $locale = 'de';

    /** @var array<string, array<string, array<string, string>>> */
    private array $fallbackCatalog = [];

    /** @var object|null */
    private ?object $translator = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->langPath = ABSPATH . 'lang/';

        $this->locale = $this->resolveLocale();
        $this->initTranslator();
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    /**
     * @return string[]
     */
    public function getAvailableLocales(): array
    {
        if (!is_dir($this->langPath)) {
            return ['de', 'en'];
        }

        $files = glob($this->langPath . '*.yaml') ?: [];
        $locales = [];

        foreach ($files as $file) {
            $locale = pathinfo($file, PATHINFO_FILENAME);
            if (preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/', $locale) === 1) {
                $locales[] = $locale;
            }
        }

        $locales = array_values(array_unique($locales));
        sort($locales);

        return $locales !== [] ? $locales : ['de', 'en'];
    }

    /**
     * @param string|null $locale Abweichende Sprache (z. B. Request-Sprache im Theme); null = Systemsprache
     */
    public function translate(string $message, string $domain = 'default', array $parameters = [], ?string $locale = null): string
    {
        $locale = ($locale !== null && isset($this->fallbackCatalog[$locale])) ? $locale : $this->locale;

        if ($this->translatorHas($message, $domain, $locale)) {
            try {
                /** @var string $result */
                $result = $this->translator->trans($message, $parameters, $domain, $locale);
                return $result;
            } catch (\Throwable) {
                $this->translator = null;
            }
        }

        $translated = $this->fallbackCatalog[$locale][$domain][$message]
            ?? $this->fallbackCatalog[$locale]['default'][$message]
            ?? $message;

        if ($parameters !== []) {
            $translated = strtr($translated, $parameters);
        }

        return $translated;
    }

    public function translatePlural(string $single, string $plural, int $number, string $domain = 'default'): string
    {
        $key = $single . '|' . $plural;
        if ($this->translatorHas($key, $domain)) {
            try {
                /** @var string $result */
                $result = $this->translator->trans($key, ['%count%' => $number], $domain, $this->locale);
                return $result;
            } catch (\Throwable) {
                $this->translator = null;
            }
        }

        $selected = ($number === 1) ? $single : $plural;
        return $this->translate($selected, $domain, ['%count%' => (string)$number]);
    }

    private function resolveLocale(): string
    {
        $available = $this->getAvailableLocales();

        try {
            // `language` schreibt Einstellungen → Allgemein; `setting_language` ist ein Altschlüssel.
            $options = OptionStore::getInstance();
            foreach (['language', 'setting_language'] as $optionName) {
                $value = (string) ($options->get($optionName) ?? '');
                if ($value !== '' && in_array($value, $available, true)) {
                    return $value;
                }
            }
        } catch (\Throwable) {
            // Fallback zu Default
        }

        return in_array('de', $available, true) ? 'de' : ($available[0] ?? 'de');
    }

    /**
     * Prüft, ob der Symfony-Translator den Key im aktuellen Locale kennt.
     * Unbekannte Keys laufen bewusst über den Fallback-Katalog, damit
     * Plural-Keys nicht als unübersetzter Original-Text zurückkommen.
     */
    private function translatorHas(string $key, string $domain, ?string $locale = null): bool
    {
        if ($this->translator === null) {
            return false;
        }

        try {
            return $this->translator->getCatalogue($locale ?? $this->locale)->has($key, $domain);
        } catch (\Throwable) {
            $this->translator = null;
            return false;
        }
    }

    private function initTranslator(): void
    {
        foreach ($this->getAvailableLocales() as $locale) {
            $file = $this->langPath . $locale . '.yaml';
            if (!is_file($file)) {
                continue;
            }
            $this->fallbackCatalog[$locale] = $this->loadCatalogFile($file);
        }

        $translatorClass = '\\Symfony\\Component\\Translation\\Translator';
        $arrayLoaderClass = '\\Symfony\\Component\\Translation\\Loader\\ArrayLoader';

        if (!class_exists($translatorClass) || !class_exists($arrayLoaderClass)) {
            return;
        }

        try {
            /** @var object $translator */
            $translator = new $translatorClass($this->locale);
            $translator->addLoader('array', new $arrayLoaderClass());

            // Die Sprachdateien gruppieren Keys unter Domain-Schlüsseln (`default:`).
            // Der YamlFileLoader würde daraus `default.Key` flach klopfen, deshalb
            // wird der bereits geparste Katalog je Domain direkt übergeben.
            foreach ($this->fallbackCatalog as $locale => $domains) {
                foreach ($domains as $domain => $messages) {
                    if ($messages !== []) {
                        $translator->addResource('array', $messages, $locale, $domain);
                    }
                }
            }

            $this->translator = $translator;
        } catch (\Throwable) {
            $this->translator = null;
        }
    }

    /**
     * Audit 4.2.0 (AP-12.3): Sprachkatalog aus dem CacheManager statt bei jeder Anfrage aus YAML. Das Parsen von `de.yaml` und
     * `en.yaml` (zusammen rund 500 KB) kostete je Anfrage rund 50 ms; der zwischengespeicherte Katalog lädt in etwa 2 ms (mit
     * APCu weniger). Der CacheManager prüft jeden Eintrag per HMAC, ein unter `cache/` abgelegter fremder Katalog wird verworfen.
     * Der Schlüssel enthält Pfad, Änderungszeit und Größe der Quelle: Ein Update der Sprachdatei erzeugt einen neuen Eintrag, der
     * vorige Eintrag derselben Datei wird dabei gelöscht. Ohne nutzbaren Cache wird wie bisher geparst.
     *
     * @return array<string, array<string, string>>
     */
    private function loadCatalogFile(string $file): array
    {
        $key = $this->catalogCacheKey($file);
        $cache = null;
        if ($key !== null) {
            try {
                $cache = \CMS\CacheManager::instance();
                $cached = $cache->get($key);
                if (is_array($cached) && isset($cached['default']) && is_array($cached['default'])) {
                    return $cached;
                }
            } catch (\Throwable) {
                $cache = null;
            }
        }

        $catalog = $this->parseCatalogFile($file);
        if ($cache !== null && $key !== null && $catalog['default'] !== []) {
            try {
                $index = self::CATALOG_CACHE_PREFIX . 'keys';
                $keys = $cache->get($index, []);
                $keys = is_array($keys) ? $keys : [];
                $previous = $keys[$file] ?? null;
                if (is_string($previous) && $previous !== $key) {
                    $cache->delete($previous);
                }
                $cache->set($key, $catalog, self::CATALOG_CACHE_TTL);
                $keys[$file] = $key;
                $cache->set($index, $keys, self::CATALOG_CACHE_TTL);
            } catch (\Throwable) {
            }
        }

        return $catalog;
    }

    /** Cache-Schlüssel des Katalogs oder null (Quelle nicht lesbar, kein ABSPATH). */
    private function catalogCacheKey(string $file): ?string
    {
        if (!defined('ABSPATH')) {
            return null;
        }

        $mtime = @filemtime($file);
        $size = @filesize($file);
        if ($mtime === false || $size === false) {
            return null;
        }

        $locale = preg_replace('/[^a-zA-Z0-9_]/', '', pathinfo($file, PATHINFO_FILENAME)) ?? '';

        return self::CATALOG_CACHE_PREFIX . $locale . '_'
            . hash('crc32b', self::CATALOG_CACHE_FORMAT . '|' . $file . '|' . $mtime . '|' . $size);
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function parseCatalogFile(string $file): array
    {
        $yamlClass = '\\Symfony\\Component\\Yaml\\Yaml';
        if (class_exists($yamlClass)) {
            try {
                $parsed = $yamlClass::parseFile($file);
                if (is_array($parsed)) {
                    return $this->normalizeCatalog($parsed);
                }
            } catch (\Throwable) {
                // Fallback auf den minimalen Parser
            }
        }

        return $this->parseSimpleYamlCatalog($file);
    }

    /**
     * @param array<mixed> $parsed
     * @return array<string, array<string, string>>
     */
    private function normalizeCatalog(array $parsed): array
    {
        $catalog = ['default' => []];

        foreach ($parsed as $domainOrKey => $value) {
            if (is_array($value)) {
                foreach ($value as $key => $message) {
                    if (is_scalar($message)) {
                        $catalog[(string) $domainOrKey][(string) $key] = (string) $message;
                    }
                }
                continue;
            }

            if (is_scalar($value)) {
                $catalog['default'][(string) $domainOrKey] = (string) $value;
            }
        }

        return $catalog;
    }

    /**
     * Minimaler YAML-Parser für flache Domain-Kataloge.
     * Unterstützt das Format:
     *
     * default:
     *   "Key": "Value"
     */
    private function parseSimpleYamlCatalog(string $file): array
    {
        $catalog = ['default' => []];
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        $currentDomain = 'default';

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            if (preg_match('/^([a-zA-Z0-9_\-]+):\s*$/', $trimmed, $m) === 1) {
                $currentDomain = $m[1];
                if (!isset($catalog[$currentDomain])) {
                    $catalog[$currentDomain] = [];
                }
                continue;
            }

            if (preg_match('/^\s*["\'](.+?)["\']\s*:\s*["\'](.*)["\']\s*$/', $line, $m) === 1) {
                $catalog[$currentDomain][$m[1]] = stripcslashes($m[2]);
                continue;
            }

            if (preg_match('/^\s*([^:\"\']+)\s*:\s*(.+)\s*$/', $line, $m) === 1) {
                $key = trim($m[1]);
                $value = trim($m[2], " \t\"'");
                $catalog[$currentDomain][$key] = stripcslashes($value);
            }
        }

        return $catalog;
    }
}
