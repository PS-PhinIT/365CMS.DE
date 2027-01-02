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
use CMS\Services\Content\Translation\LocaleRegistry;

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

    /**
     * Audit 4.3.6 (PERF-24): Formatstand der Katalogdateien unter `cache/lang/` (PHP-Array, von OPcache gehalten).
     */
    private const PHP_CATALOG_FORMAT = '1';

    /** @var array<string, array<string, array<string, string>>> geladene Kataloge je Sprache (erst bei Bedarf) */
    private array $fallbackCatalog = [];

    /** @var list<string>|null */
    private ?array $availableLocales = null;

    /** @var object|null */
    private ?object $translator = null;

    /** Symfony-Translator noch nicht versucht (wird mit dem ersten Katalog angelegt). */
    private bool $translatorPending = true;

    /** Verzeichnis der PHP-Katalogdateien; null = `ABSPATH/cache/lang/`, '' = keine PHP-Katalogdateien (nur CacheManager). */
    private ?string $phpCatalogDir = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * Audit 4.3.6 (PERF-24): Der Konstruktor lädt keinen Katalog mehr. Bis 4.3.5 baute schon der erste `__()`-Aufruf (in
     * `cms_init`, auch für Feed und API) den Translator mit den Katalogen aller Sprachen auf (de und en, je rund 1,2 ms).
     * Jetzt lädt `ensureLocale()` eine Sprache beim ersten Text in dieser Sprache, die zweite nur, wenn sie gebraucht wird
     * (z. B. Theme-Texte unter `/en`).
     */
    private function __construct()
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->langPath = ABSPATH . 'lang/';

        $this->locale = $this->resolveLocale();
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
        if ($this->availableLocales !== null) {
            return $this->availableLocales;
        }

        return $this->availableLocales = $this->scanAvailableLocales();
    }

    /**
     * Sprachen, deren Katalog in dieser Anfrage schon geladen ist (Diagnose, Tests).
     *
     * @return list<string>
     */
    public function getLoadedLocales(): array
    {
        return array_keys($this->fallbackCatalog);
    }

    /**
     * @return string[]
     */
    private function scanAvailableLocales(): array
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
        // Weitere Inhaltssprachen (4.4.0) haben keine eigene Sprachdatei: Texte der Oberfläche erscheinen dort auf Englisch.
        if ($locale !== null && !in_array($locale, $this->getAvailableLocales(), true) && LocaleRegistry::isTableLocale($locale)) {
            $locale = 'en';
        }
        $locale = ($locale !== null && $locale !== $this->locale && $this->ensureLocale($locale)) ? $locale : $this->locale;
        $this->ensureLocale($locale);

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

    /**
     * Text in der Sprache der Anfrage (4.4.4): unter `/en/…` Englisch, ohne Sprachpräfix die Sprache der Website wie `__()`.
     */
    public static function forRequest(string $key): string
    {
        $locale = null;
        try {
            if (class_exists(\CMS\Router::class, false) && defined('DB_NAME')) {
                $context = \CMS\Router::instance()->getRequestContext();
                $locale = !empty($context['is_localized']) ? (string) $context['locale'] : null;
            }
        } catch (\Throwable) {
        }

        return $locale !== null ? self::getInstance()->translate($key, 'default', [], $locale) : (string) __($key);
    }

    public function translatePlural(string $single, string $plural, int $number, string $domain = 'default'): string
    {
        $key = $single . '|' . $plural;
        $this->ensureLocale($this->locale);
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

    /**
     * Lädt den Katalog einer verfügbaren Sprache einmal je Anfrage (Audit 4.3.6 PERF-24) und übergibt ihn dem Translator.
     *
     * @return bool false = keine verfügbare Sprache bzw. keine Sprachdatei
     */
    private function ensureLocale(string $locale): bool
    {
        if (isset($this->fallbackCatalog[$locale])) {
            return true;
        }
        if (!in_array($locale, $this->getAvailableLocales(), true)) {
            return false;
        }

        $file = $this->langPath . $locale . '.yaml';
        if (!is_file($file)) {
            return false;
        }

        $this->fallbackCatalog[$locale] = $this->loadCatalogFile($file);
        if (class_exists(\CMS\Debug::class, false)) {
            \CMS\Debug::checkpoint('translation.load', ['locale' => $locale]);
        }

        $translator = $this->translator();
        if ($translator !== null) {
            try {
                // Die Sprachdateien gruppieren Keys unter Domain-Schlüsseln (`default:`).
                // Der YamlFileLoader würde daraus `default.Key` flach klopfen, deshalb
                // wird der bereits geparste Katalog je Domain direkt übergeben.
                foreach ($this->fallbackCatalog[$locale] as $domain => $messages) {
                    if ($messages !== []) {
                        $translator->addResource('array', $messages, $locale, $domain);
                    }
                }
            } catch (\Throwable) {
                $this->translator = null;
            }
        }

        return true;
    }

    /** Symfony-Translator (einmal angelegt, ohne Kataloge) oder null ohne Bibliothek. */
    private function translator(): ?object
    {
        if (!$this->translatorPending) {
            return $this->translator;
        }
        $this->translatorPending = false;

        $translatorClass = '\\Symfony\\Component\\Translation\\Translator';
        $arrayLoaderClass = '\\Symfony\\Component\\Translation\\Loader\\ArrayLoader';

        if (!class_exists($translatorClass) || !class_exists($arrayLoaderClass)) {
            return null;
        }

        try {
            /** @var object $translator */
            $translator = new $translatorClass($this->locale);
            $translator->addLoader('array', new $arrayLoaderClass());
            $this->translator = $translator;
        } catch (\Throwable) {
            $this->translator = null;
        }

        return $this->translator;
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
        // Audit 4.3.6 (PERF-24): zuerst die PHP-Katalogdatei unter cache/lang/ (OPcache hält das Array im Speicher, keine
        // HMAC-Prüfung und kein JSON-Decode über 330 KB je Anfrage). Fehlt sie, wie bisher CacheManager bzw. YAML.
        $phpFile = $this->phpCatalogFile($file);
        if ($phpFile !== null) {
            $catalog = $this->readPhpCatalog($phpFile, $file);
            if ($catalog !== null) {
                return $catalog;
            }
        }

        $catalog = $this->loadCatalogFromCacheManager($file);
        if ($phpFile !== null && $catalog['default'] !== []) {
            $this->writePhpCatalog($phpFile, $file, $catalog);
        }

        return $catalog;
    }

    /**
     * Pfad der PHP-Katalogdatei zur Sprachdatei oder null (kein ABSPATH, Quelle nicht lesbar).
     *
     * Der Name enthält Sprache, Formatstand, Pfad, Änderungszeit und Größe der Quelle (ein Update der Sprachdatei ergibt eine
     * neue Datei, OPcache braucht keine Zeitstempelprüfung) und einen Anteil aus dem Geheimschlüssel der Installation: Eine
     * unter cache/ abgelegte fremde Datei trifft den Namen nicht und wird nie eingebunden.
     */
    private function phpCatalogFile(string $file): ?string
    {
        if (!defined('ABSPATH') || $this->phpCatalogDir === '') {
            return null;
        }

        $mtime = @filemtime($file);
        $size = @filesize($file);
        if ($mtime === false || $size === false) {
            return null;
        }

        $locale = preg_replace('/[^a-zA-Z0-9_]/', '', pathinfo($file, PATHINFO_FILENAME)) ?? '';
        $dir = $this->phpCatalogDir ?? rtrim((string) ABSPATH, '/\\') . '/cache/lang/';

        return rtrim($dir, '/\\') . '/' . $locale . '-' . substr(hash_hmac('sha256', self::PHP_CATALOG_FORMAT . '|' . $file . '|' . $mtime . '|' . $size, self::catalogSecret()), 0, 32) . '.php';
    }

    /** Geheimnis der Installation für Katalognamen (wie CacheManager: erste gesetzte Schlüsselkonstante). */
    private static function catalogSecret(): string
    {
        foreach (['NONCE_KEY', 'SECURE_AUTH_KEY', 'AUTH_KEY', 'JWT_SECRET'] as $constant) {
            if (defined($constant) && is_string(constant($constant)) && constant($constant) !== '') {
                return (string) constant($constant);
            }
        }

        return hash('sha256', (defined('ABSPATH') ? (string) ABSPATH : '') . '|' . __FILE__);
    }

    /**
     * @return array<string, array<string, string>>|null null = fehlt oder unbrauchbar
     */
    private function readPhpCatalog(string $phpFile, string $source): ?array
    {
        // Nicht lesbar (z. B. von Cron oder Konsole unter einem anderen Benutzer angelegt): ohne Warnung auf den bisherigen Weg.
        if (!is_file($phpFile) || !is_readable($phpFile)) {
            return null;
        }

        try {
            $data = (static fn (string $path): mixed => include $path)($phpFile);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($data) || ($data['source'] ?? null) !== $source || ($data['format'] ?? null) !== self::PHP_CATALOG_FORMAT
            || !is_array($data['catalog'] ?? null) || !is_array($data['catalog']['default'] ?? null)) {
            return null;
        }

        return $data['catalog'];
    }

    /**
     * Schreibt die PHP-Katalogdatei atomar (temporäre Datei, dann rename()) und entfernt ältere Fassungen derselben Sprache.
     *
     * @param array<string, array<string, string>> $catalog
     */
    private function writePhpCatalog(string $phpFile, string $source, array $catalog): void
    {
        if (\CMS\Http\ReadOnlyMode::active()) {
            return;
        }
        $dir = dirname($phpFile);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }

        $code = "<?php\n// 365CMS Sprachkatalog (automatisch erzeugt aus " . basename($source) . ", nicht bearbeiten)\nreturn "
            . var_export(['format' => self::PHP_CATALOG_FORMAT, 'source' => $source, 'catalog' => $catalog], true) . ";\n";
        $temporary = $phpFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporary, $code, LOCK_EX) === false) {
            @unlink($temporary);
            return;
        }
        // Lesbar für alle wie die Dateien des CacheManagers: Konsole, Cron und Webserver laufen oft unter verschiedenen
        // Benutzern. Geheim ist der Katalog nicht; untergeschobene Dateien verhindert der Name mit Prüfsumme.
        @chmod($temporary, 0644);
        if (!@rename($temporary, $phpFile)) {
            @unlink($temporary);
            return;
        }

        $prefix = substr(basename($phpFile), 0, (int) strrpos(basename($phpFile), '-') + 1);
        foreach (glob($dir . '/' . $prefix . '*.php') ?: [] as $previous) {
            if ($previous !== $phpFile && preg_match('/^[a-zA-Z0-9_]+-[0-9a-f]{32}\.php$/', basename($previous)) === 1) {
                @unlink($previous);
            }
        }
    }

    /**
     * Bisheriger Weg (Audit 4.2.0 AP-12.3): CacheManager, sonst YAML parsen und dort ablegen.
     *
     * @return array<string, array<string, string>>
     */
    private function loadCatalogFromCacheManager(string $file): array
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
