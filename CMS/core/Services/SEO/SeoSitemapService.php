<?php
declare(strict_types=1);

namespace CMS\Services\SEO;

use CMS\Contracts\DatabaseInterface;
use CMS\Contracts\LoggerInterface;
use CMS\Hooks;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Http\Client as HttpClient;
use CMS\Services\PermalinkService;
use CMS\Services\SitemapService;

if (!defined('ABSPATH')) {
    exit;
}

final class SeoSitemapService
{
    /** Obergrenze für Plugin-Einträge (eine Sitemap-Datei darf max. 50.000 URLs enthalten). */
    private const MAX_PLUGIN_ENTRIES = 10000;

    private const DEFAULT_SITEMAP_META = [
        'robots_index' => true,
        'canonical_url' => '',
        'sitemap_priority' => '',
        'sitemap_changefreq' => '',
    ];

    private ?string $lastSitemapError = null;

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly LoggerInterface $logger,
        private readonly HttpClient $httpClient,
        private readonly string $prefix,
        private readonly SeoMetaService $metaService
    ) {
    }

    public function generateSitemap(): string
    {
        return $this->renderSitemapFile('sitemap.xml') ?? $this->fallbackSitemapContent('sitemap.xml');
    }

    /**
     * Basisnamen der Dateien des Sitemap-Bundles (Index + Teil-Sitemaps). Ab 25.000 URLs je Abschnitt kommen nummerierte
     * Teile hinzu (`posts-1.xml`, `posts-2.xml` …, Audit 4.3.6 PERF-01): vollständige Liste über bundleFiles().
     */
    public const SITEMAP_FILES = ['sitemap.xml', 'pages.xml', 'posts.xml', 'en-pages.xml', 'en-posts.xml', 'plugins.xml', 'images.xml', 'news.xml'];

    /**
     * Basisnamen einschließlich der eingeschalteten weiteren Sprachen (`fr-pages.xml`, `fr-posts.xml` …, 4.4.0).
     *
     * @return list<string>
     */
    public static function sitemapFiles(): array
    {
        return ['sitemap.xml', ...array_map(static fn (string $section): string => $section . '.xml', SitemapService::sections()), 'news.xml'];
    }

    /** Audit 4.3.6 PERF-12: Cache-Dauer der Sitemap-Antworten (Sekunden), für Cache-Control, Expires und Surrogate-Control. */
    public const SITEMAP_TTL = 3600;

    /**
     * Audit 4.3.6 PERF-01: Nach einem gescheiterten Aufbau versuchen Frontend-Anfragen es erst nach dieser Sperrzeit wieder
     * (Sekunden); bis dahin liefern sie die letzte gültige Fassung oder 503 mit Retry-After. Cron, Konsole und Admin bauen
     * immer neu.
     */
    public const SITEMAP_FAILURE_BACKOFF = 900;

    /** Ein Aufbau, dessen Marker „running“ älter ist, gilt als abgebrochen (Speicher- oder Zeitlimit, Prozess beendet). */
    private const SITEMAP_BUILD_STALE_AFTER = 300;

    /** Fehlversuch-Marker unter cache/ (JSON: state running|failed, at, error). */
    private const SITEMAP_FAILURE_MARKER = 'sitemap-failed.json';

    /** Letzte gültige Fassung unter cache/, solange nach einer Inhaltsänderung kein neues Bundle vorliegt. */
    private const SITEMAP_LAST_VALID_DIR = 'sitemap-last';

    /**
     * Audit 4.3.6 PERF-01: Gespeichertes Bundle unter cache/, wenn PHP den Web-Root nicht beschreiben darf. Bis dahin wurde
     * die Sitemap in diesem Fall bei jedem Abruf neu erzeugt (auch für jede Teil-Sitemap das ganze Bundle).
     */
    private const SITEMAP_CACHE_BUNDLE_DIR = 'sitemap-bundle';

    /** Gehört $fileName zum Sitemap-Bundle (auch nummerierte Teile wie `posts-2.xml`)? */
    public static function isSitemapFile(string $fileName): bool
    {
        return SitemapService::isBundleFileName($fileName);
    }

    /**
     * Gespeicherte Dateien des Sitemap-Bundles in $dir (ohne Pfad, Index zuerst).
     *
     * @return list<string>
     */
    public static function bundleFiles(string $dir): array
    {
        return SitemapService::listBundleFiles($dir);
    }

    /**
     * Liefert eine Datei des Sitemap-Bundles (nur den Inhalt; Status und Header: getSitemapResponse()).
     */
    public function getSitemapFile(string $fileName): string
    {
        return $this->getSitemapResponse($fileName)['body'];
    }

    /**
     * Antwort für eine Datei des Sitemap-Bundles.
     *
     * Gespeicherte Dateien im Web-Root (bzw. unter cache/sitemap-bundle, siehe savedBundleDirectory()) werden direkt gelesen;
     * fehlen sie (frische Installation, Cron nicht eingerichtet, nach Inhaltsänderung verworfen), erzeugt eine Anfrage das
     * Bundle einmal und speichert es. Audit 4.3.6 PERF-01: Scheitert das, gibt es nie einen leeren Index mit 200, sondern die
     * letzte gültige Fassung oder 503 mit Retry-After; ein Fehlversuch sperrt weitere Versuche aus dem Frontend für
     * SITEMAP_FAILURE_BACKOFF Sekunden.
     *
     * @return array{status: int, body: string, path: ?string, retry_after: int}
     */
    public function getSitemapResponse(string $fileName): array
    {
        if (!self::isSitemapFile($fileName)) {
            return ['status' => 404, 'body' => '', 'path' => null, 'retry_after' => 0];
        }

        $bundleDir = self::savedBundleDirectory();
        if ($bundleDir === null && $this->bundleTargetDirectory() !== null && $this->getSitemapFailureBackoff() === 0) {
            // Release-Prüfung 4.1.0 (PERF, cache:5): nur ein Request erzeugt das Bundle, parallele Anfragen warten
            // kurz auf dessen Ergebnis.
            $this->saveSitemapBundleOnce();
            $bundleDir = self::savedBundleDirectory();
        }

        if ($bundleDir !== null) {
            return $this->respondFromDirectory($bundleDir, $fileName);
        }

        // Kein aktuelles Bundle: letzte gültige Fassung (nach einer Inhaltsänderung nach cache/sitemap-last verschoben).
        $lastDir = $this->lastValidDirectory();
        if (is_file($lastDir . DIRECTORY_SEPARATOR . 'sitemap.xml')) {
            return $this->respondFromDirectory($lastDir, $fileName);
        }

        $retryAfter = $this->getSitemapFailureBackoff();
        if ($retryAfter === 0 && $this->bundleTargetDirectory() === null) {
            // Notbetrieb: weder Web-Root noch cache/ beschreibbar, kein Speicherort für das Bundle. Wie bisher dynamisch
            // rendern (jeder Abruf baut neu auf); cache/ muss für den Regelbetrieb beschreibbar sein.
            $content = $this->renderSitemapFile($fileName);
            if ($content !== null) {
                return ['status' => 200, 'body' => $content, 'path' => null, 'retry_after' => 0];
            }
            $retryAfter = $this->getSitemapFailureBackoff();
        }

        return [
            'status' => 503,
            'body' => '',
            'path' => null,
            // Ohne Marker (z. B. paralleler Aufbau dauert länger als die Wartezeit) kurz später erneut.
            'retry_after' => $retryAfter > 0 ? $retryAfter : 60,
        ];
    }

    /**
     * @return array{status: int, body: string, path: ?string, retry_after: int}
     */
    private function respondFromDirectory(string $dir, string $fileName): array
    {
        $path = $dir . DIRECTORY_SEPARATOR . $fileName;
        if (is_file($path) && is_readable($path)) {
            $content = file_get_contents($path);
            if (is_string($content) && $content !== '') {
                return ['status' => 200, 'body' => $content, 'path' => $path, 'retry_after' => 0];
            }
        }

        if (in_array($fileName, self::sitemapFiles(), true)) {
            // Audit 4.3.6 PERF-01: Abschnitt geteilt (posts-1.xml, posts-2.xml …): Unter dem alten Namen steht ein Index der
            // Teile, keine leere Liste. Wer posts.xml direkt in der Search Console eingereicht hat, sieht so weiter alle URLs.
            $parts = self::numberedParts($dir, $fileName);
            if ($parts !== []) {
                return ['status' => 200, 'body' => $this->buildPartIndex($dir, $parts), 'path' => null, 'retry_after' => 0];
            }

            // Bundle vorhanden, Teil-Sitemap ohne Einträge (z. B. keine Bilder/News): gültige leere Liste.
            return ['status' => 200, 'body' => $this->fallbackSitemapContent($fileName), 'path' => null, 'retry_after' => 0];
        }

        // Nummerierter Teil, den das aktuelle Bundle nicht (mehr) hat.
        return ['status' => 404, 'body' => '', 'path' => null, 'retry_after' => 0];
    }

    /**
     * Nummerierte Teile zum Basisnamen $fileName in $dir (`posts.xml` → `posts-1.xml`, `posts-2.xml` …, nicht `en-posts-1.xml`).
     *
     * @return list<string>
     */
    private static function numberedParts(string $dir, string $fileName): array
    {
        $stem = preg_quote(substr($fileName, 0, -4), '/');

        return array_values(array_filter(
            self::bundleFiles($dir),
            static fn(string $file): bool => preg_match('/^' . $stem . '-[0-9]+\.xml$/', $file) === 1
        ));
    }

    /**
     * Sitemap-Index der Teile eines geteilten Abschnitts.
     *
     * @param list<string> $parts
     */
    private function buildPartIndex(string $dir, array $parts): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($parts as $part) {
            $mtime = (int) @filemtime($dir . DIRECTORY_SEPARATOR . $part);
            $xml .= ' <sitemap>' . "\n"
                . '  <loc>' . htmlspecialchars(rtrim((string) SITE_URL, '/') . '/' . $part, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>' . "\n"
                . ($mtime > 0 ? '  <lastmod>' . date(DATE_W3C, $mtime) . '</lastmod>' . "\n" : '')
                . ' </sitemap>' . "\n";
        }

        return $xml . '</sitemapindex>' . "\n";
    }

    /**
     * Verzeichnis des gespeicherten Bundles (mit `sitemap.xml`): der Web-Root oder, wenn PHP ihn nicht beschreiben darf,
     * cache/sitemap-bundle (Audit 4.3.6 PERF-01); null = kein gespeichertes Bundle.
     */
    public static function savedBundleDirectory(): ?string
    {
        foreach ([rtrim(ABSPATH, '/\\'), self::cacheBundleDirectory()] as $dir) {
            clearstatcache(true, $dir . DIRECTORY_SEPARATOR . 'sitemap.xml');
            if (is_file($dir . DIRECTORY_SEPARATOR . 'sitemap.xml')) {
                return $dir;
            }
        }

        return null;
    }

    private static function cacheBundleDirectory(): string
    {
        return ABSPATH . 'cache' . DIRECTORY_SEPARATOR . self::SITEMAP_CACHE_BUNDLE_DIR;
    }

    /**
     * Wohin ein neuer Aufbau das Bundle speichert: Web-Root, sonst cache/sitemap-bundle; null = beides nicht beschreibbar.
     */
    private function bundleTargetDirectory(): ?string
    {
        if (is_writable(ABSPATH)) {
            return rtrim(ABSPATH, '/\\');
        }

        $cacheDir = ABSPATH . 'cache';

        return is_dir($cacheDir) && is_writable($cacheDir) ? self::cacheBundleDirectory() : null;
    }

    /**
     * Verwirft gespeicherte Sitemap-Dateien nach Inhaltsänderungen; die nächste Anfrage erzeugt sie neu.
     *
     * Audit 4.3.6 PERF-01: Das bisherige Bundle wird nach cache/sitemap-last verschoben statt gelöscht. Scheitert der
     * Neuaufbau, liefert getSitemapResponse() diese letzte gültige Fassung weiter.
     */
    public function invalidateSavedSitemaps(): void
    {
        $files = self::bundleFiles(ABSPATH);
        if ($files === []) {
            // Audit 4.3.6 PERF-01: Bundle unter cache/sitemap-bundle (Web-Root nicht beschreibbar) wird zur letzten gültigen
            // Fassung.
            $this->invalidateCacheBundle();

            return;
        }

        $lastDir = in_array('sitemap.xml', $files, true) ? $this->prepareLastValidDirectory() : null;
        foreach ($files as $file) {
            $path = ABSPATH . $file;
            if (!is_file($path) || !is_writable($path)) {
                continue;
            }
            if ($lastDir !== null && @rename($path, $lastDir . DIRECTORY_SEPARATOR . $file)) {
                continue;
            }
            @unlink($path);
        }
        // Ein älteres Bundle unter cache/ ist ebenfalls überholt.
        $this->deleteDirectory(self::cacheBundleDirectory());
    }

    private function invalidateCacheBundle(): void
    {
        $bundleDir = self::cacheBundleDirectory();
        if (!is_dir($bundleDir)) {
            return;
        }

        if (is_file($bundleDir . DIRECTORY_SEPARATOR . 'sitemap.xml')) {
            $lastDir = $this->lastValidDirectory();
            $this->deleteDirectory($lastDir);
            if (@rename($bundleDir, $lastDir)) {
                return;
            }
        }
        $this->deleteDirectory($bundleDir);
    }

    /**
     * Restliche Sperrzeit nach einem gescheiterten oder abgebrochenen Aufbau (Sekunden, 0 = keine Sperre).
     */
    public function getSitemapFailureBackoff(): int
    {
        $backoff = 0;
        foreach ($this->failureMarkerPaths() as $path) {
            $raw = @file_get_contents($path);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($data)) {
                continue;
            }

            $at = min(time(), (int) ($data['at'] ?? 0));
            if (($data['state'] ?? '') === 'running') {
                if (time() - $at < self::SITEMAP_BUILD_STALE_AFTER) {
                    // Aufbau läuft noch: die Sperrdatei regelt das Warten.
                    continue;
                }
                $at += self::SITEMAP_BUILD_STALE_AFTER;
            }

            $backoff = max($backoff, $at + self::SITEMAP_FAILURE_BACKOFF - time());
        }

        return $backoff;
    }

    /**
     * Audit 4.3.6 PERF-01: Fehlversuch-Marker unter cache/, ist cache/ nicht beschreibbar, im Web-Root (`.sitemap-failed.json`,
     * ohne Fehlertext). Ohne Marker versuchte bei dauerhaft scheiterndem Aufbau jede Anfrage den ganzen Aufbau erneut.
     *
     * @return list<string>
     */
    private function failureMarkerPaths(): array
    {
        return [
            ABSPATH . 'cache' . DIRECTORY_SEPARATOR . self::SITEMAP_FAILURE_MARKER,
            ABSPATH . '.' . self::SITEMAP_FAILURE_MARKER,
        ];
    }

    private function writeFailureMarker(string $state, string $error = ''): void
    {
        [$cachePath, $webRootPath] = $this->failureMarkerPaths();
        $cacheDir = ABSPATH . 'cache';
        if (is_dir($cacheDir) && is_writable($cacheDir)) {
            $path = $cachePath;
            $data = ['state' => $state, 'at' => time(), 'error' => mb_substr($error, 0, 500)];
        } elseif (is_writable(ABSPATH)) {
            // Der Web-Root ist öffentlich abrufbar: nur Zustand und Zeitpunkt, keine Fehlermeldung (Pfade).
            $path = $webRootPath;
            $data = ['state' => $state, 'at' => time()];
        } else {
            return;
        }

        @file_put_contents($path, (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    private function clearFailureMarker(): void
    {
        foreach ($this->failureMarkerPaths() as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function lastValidDirectory(): string
    {
        return ABSPATH . 'cache' . DIRECTORY_SEPARATOR . self::SITEMAP_LAST_VALID_DIR;
    }

    /** Leeres cache/sitemap-last für das gerade verworfene Bundle; null = nicht möglich (dann wird gelöscht). */
    private function prepareLastValidDirectory(): ?string
    {
        $cacheDir = ABSPATH . 'cache';
        if ((!is_dir($cacheDir) && !@mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) || !is_writable($cacheDir)) {
            return null;
        }

        $dir = $this->lastValidDirectory();
        $this->deleteDirectory($dir);

        return @mkdir($dir, 0755) || is_dir($dir) ? $dir : null;
    }

    /**
     * @param string|null $siteUrl Basis-URL für die Sitemap-Zeile (Standard: SITE_URL); beim Domainwechsel die neue URL.
     */
    public function generateRobotsTxt(?string $siteUrl = null): string
    {
        $sitemapLine = 'Sitemap: ' . rtrim($siteUrl ?? SITE_URL, '/') . '/sitemap.xml';
        $customContent = trim($this->metaService->getSetting('robots_txt_content'));
        if ($customContent === '') {
            // Feld „robots.txt“ unter Einstellungen → Allgemein (bisher gespeichert, aber nie ausgewertet).
            $customContent = trim((string) (\CMS\Services\OptionStore::getInstance()->get('robots_txt') ?? ''));
        }
        if ($customContent !== '') {
            $customContent = trim(AiCrawlerService::appendRules($customContent));
            // Eigene Regeln ohne Sitemap-Zeile machen das Sitemap-Bundle für Crawler unauffindbar.
            if (preg_match('/^\s*sitemap\s*:/im', $customContent) !== 1) {
                $customContent .= "\n\n" . $sitemapLine;
            }

            return $customContent . "\n";
        }

        $txt = "# robots.txt for " . SITE_NAME . "\n";
        $txt .= "# Generated: " . date('Y-m-d H:i:s') . "\n\n";
        $txt .= "User-agent: *\n";
        $txt .= "Allow: /\n";
        $txt .= "Disallow: /admin/\n";
        $txt .= "Disallow: /core/\n";
        $txt .= "Disallow: /cache/\n";
        $txt .= "Disallow: /logs/\n";
        $txt .= "Disallow: /backups/\n";
        $txt .= "Disallow: /member/\n";
        $txt = AiCrawlerService::appendRules($txt) . "\n";
        $txt .= $sitemapLine . "\n";

        return $txt;
    }

    public function saveSitemap(): bool
    {
        return $this->saveSitemapBundle();
    }

    public function generateImageSitemap(): string
    {
        return $this->renderSitemapFile('images.xml') ?? $this->fallbackSitemapContent('images.xml');
    }

    public function generateNewsSitemap(): string
    {
        return $this->renderSitemapFile('news.xml') ?? $this->fallbackSitemapContent('news.xml');
    }

    public function saveImageSitemap(): bool
    {
        return $this->saveSitemapBundle();
    }

    public function saveNewsSitemap(): bool
    {
        return $this->saveSitemapBundle();
    }

    public function saveSitemapBundle(): bool
    {
        $this->lastSitemapError = null;

        // Release-Prüfung 4.1.0 (PERF, cache:5): Cron und Admin warten auf einen laufenden Neuaufbau, statt parallel
        // dieselben Dateien zu schreiben.
        $lock = $this->openSitemapLock();
        if ($lock !== null) {
            flock($lock, LOCK_EX);
        }

        try {
            return $this->writeSitemapBundle($lock !== null);
        } finally {
            $this->releaseSitemapLock($lock);
        }
    }

    /** Release-Prüfung 4.1.0 (PERF, cache:5): Höchstwartezeit auf einen parallelen Neuaufbau (Mikrosekunden). */
    private const SITEMAP_LOCK_WAIT_US = 10_000_000;

    /**
     * Release-Prüfung 4.1.0 (PERF, cache:5): Erzeugt das Bundle für Frontend-Anfragen höchstens einmal gleichzeitig.
     * Wer die Sperre nicht bekommt, wartet (begrenzt) auf den Neuaufbau des anderen Requests.
     *
     * @return bool true = sitemap.xml liegt jetzt vor
     */
    private function saveSitemapBundleOnce(): bool
    {
        $lock = $this->openSitemapLock();
        if ($lock === null) {
            // Ohne Sperrdatei (weder cache/ noch Web-Root beschreibbar) direkt erzeugen.
            return $this->saveSitemapBundle() && self::savedBundleDirectory() !== null;
        }

        try {
            if (flock($lock, LOCK_EX | LOCK_NB)) {
                if (self::savedBundleDirectory() === null) {
                    $this->lastSitemapError = null;
                    $this->writeSitemapBundle(true);
                }

                return self::savedBundleDirectory() !== null;
            }

            $waited = 0;
            while ($waited < self::SITEMAP_LOCK_WAIT_US) {
                usleep(100_000);
                $waited += 100_000;
                if (flock($lock, LOCK_SH | LOCK_NB)) {
                    break;
                }
            }

            return self::savedBundleDirectory() !== null;
        } finally {
            $this->releaseSitemapLock($lock);
        }
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, cache:5): Schreibt das Bundle zuerst in ein Arbeitsverzeichnis unter cache/ und
     * benennt die Dateien dann einzeln um (sitemap.xml zuletzt). Crawler sehen so nie halb geschriebene oder
     * vorab gelöschte Teil-Sitemaps; Teile, die das neue Bundle nicht mehr enthält, werden danach entfernt.
     *
     * Audit 4.3.6 PERF-01: Vor dem Aufbau steht der Marker „running“ unter cache/ (bricht der Prozess ab, gilt das nach
     * SITEMAP_BUILD_STALE_AFTER als Fehlversuch), bei einem Fehler „failed“. Verwaiste Arbeitsverzeichnisse abgebrochener
     * Läufe werden entfernt.
     *
     * @param bool $locked true = Aufrufer hält die exklusive Sperre (dann sind alle vorhandenen Arbeitsverzeichnisse verwaist)
     */
    private function writeSitemapBundle(bool $locked = false): bool
    {
        $buildDir = null;
        $this->removeStaleBuildDirectories($locked);
        $this->writeFailureMarker('running');

        try {
            // Audit 4.3.6 PERF-01: Ist der Web-Root nicht beschreibbar, landet das Bundle unter cache/sitemap-bundle.
            $target = $this->bundleTargetDirectory();
            if ($target === null) {
                throw new \RuntimeException('Weder der Web-Root noch cache/ ist beschreibbar.');
            }
            $toCache = $target === self::cacheBundleDirectory();
            $buildDir = $this->createSitemapBuildDirectory();
            $service = $this->buildSitemapService($buildDir ?? ($toCache ? $target : ABSPATH));
            $this->registerSitemapContent($service);
            $service->generate();
            if ($buildDir !== null && $toCache) {
                $this->publishSitemapBuildToCache($buildDir);
            } elseif ($buildDir !== null) {
                $this->publishSitemapBuild($buildDir);
            }
            if (!$toCache) {
                // Ein älteres Bundle unter cache/ (Web-Root war nicht beschreibbar) ist überholt.
                $this->deleteDirectory(self::cacheBundleDirectory());
            }
            $this->clearFailureMarker();
            $this->deleteDirectory($this->lastValidDirectory());
            $this->pingSearchEngines();

            return true;
        } catch (\Throwable $e) {
            $this->lastSitemapError = $e->getMessage();
            $this->writeFailureMarker('failed', $e->getMessage());
            $this->logger->error('SEOService::saveSitemapBundle() fehlgeschlagen.', [
                'exception' => $e,
            ]);
            return false;
        } finally {
            if ($buildDir !== null) {
                $this->deleteDirectory($buildDir);
            }
        }
    }

    /**
     * Audit 4.3.6 PERF-01: Arbeitsverzeichnisse `cache/sitemap-build-*` abgebrochener Läufe entfernen. Mit Sperre sind alle
     * verwaist, ohne Sperre nur die älteren als SITEMAP_BUILD_STALE_AFTER.
     */
    private function removeStaleBuildDirectories(bool $locked): void
    {
        $cacheDir = ABSPATH . 'cache' . DIRECTORY_SEPARATOR;
        foreach (array_merge(glob($cacheDir . 'sitemap-build-*', GLOB_ONLYDIR) ?: [], glob($cacheDir . self::SITEMAP_CACHE_BUNDLE_DIR . '-old-*', GLOB_ONLYDIR) ?: []) as $dir) {
            $mtime = (int) @filemtime($dir);
            if ($locked || ($mtime > 0 && time() - $mtime > self::SITEMAP_BUILD_STALE_AFTER)) {
                $this->deleteDirectory($dir);
            }
        }
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, cache:5): Arbeitsverzeichnis auf demselben Dateisystem wie der Web-Root,
     * damit rename() atomar ersetzt. null = nicht möglich, dann wird wie bisher direkt in ABSPATH geschrieben.
     */
    private function createSitemapBuildDirectory(): ?string
    {
        $cacheDir = ABSPATH . 'cache';
        if ((!is_dir($cacheDir) && !@mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) || !is_writable($cacheDir)) {
            return null;
        }

        try {
            $suffix = bin2hex(random_bytes(6));
        } catch (\Throwable) {
            $suffix = uniqid('', false);
        }

        $dir = $cacheDir . DIRECTORY_SEPARATOR . 'sitemap-build-' . $suffix;

        return @mkdir($dir, 0755) || is_dir($dir) ? $dir : null;
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, cache:5): Teil-Sitemaps zuerst, Index zuletzt, danach veraltete Teile entfernen.
     * Audit 4.3.6 PERF-01: Die Dateiliste kommt aus dem Arbeitsverzeichnis (nummerierte Teile wie `posts-2.xml`).
     */
    private function publishSitemapBuild(string $buildDir): void
    {
        $built = [];
        foreach (self::bundleFiles($buildDir) as $file) {
            if ($file !== 'sitemap.xml') {
                $built[] = $file;
            }
        }
        if (!is_file($buildDir . DIRECTORY_SEPARATOR . 'sitemap.xml')) {
            throw new \RuntimeException('Sitemap-Index fehlt im Arbeitsverzeichnis.');
        }
        $built[] = 'sitemap.xml';

        foreach ($built as $file) {
            if (!@rename($buildDir . DIRECTORY_SEPARATOR . $file, ABSPATH . $file)) {
                throw new \RuntimeException('Sitemap-Datei konnte nicht ersetzt werden: ' . $file);
            }
        }

        foreach (self::bundleFiles(ABSPATH) as $file) {
            $path = ABSPATH . $file;
            if (!in_array($file, $built, true) && is_file($path) && is_writable($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * Audit 4.3.6 PERF-01: Bundle unter cache/ (Web-Root nicht beschreibbar). Das Arbeitsverzeichnis liegt im selben
     * Verzeichnis und ersetzt das bisherige Bundle als Ganzes; das alte wird erst danach gelöscht.
     */
    private function publishSitemapBuildToCache(string $buildDir): void
    {
        if (!is_file($buildDir . DIRECTORY_SEPARATOR . 'sitemap.xml')) {
            throw new \RuntimeException('Sitemap-Index fehlt im Arbeitsverzeichnis.');
        }

        $bundleDir = self::cacheBundleDirectory();
        $oldDir = null;
        if (is_dir($bundleDir)) {
            $oldDir = $bundleDir . '-old-' . bin2hex(random_bytes(4));
            if (!@rename($bundleDir, $oldDir)) {
                throw new \RuntimeException('Bisheriges Sitemap-Bundle unter cache/ konnte nicht ersetzt werden.');
            }
        }
        if (!@rename($buildDir, $bundleDir)) {
            if ($oldDir !== null) {
                @rename($oldDir, $bundleDir);
            }
            throw new \RuntimeException('Sitemap-Bundle konnte nicht unter cache/ gespeichert werden.');
        }
        if ($oldDir !== null) {
            $this->deleteDirectory($oldDir);
        }
    }

    /**
     * @return resource|null
     */
    private function openSitemapLock()
    {
        $cacheDir = ABSPATH . 'cache';
        if (is_dir($cacheDir) || @mkdir($cacheDir, 0755, true) || is_dir($cacheDir)) {
            $handle = @fopen($cacheDir . DIRECTORY_SEPARATOR . 'sitemap.lock', 'c');
            if (is_resource($handle)) {
                return $handle;
            }
        }

        // Audit 4.3.6 PERF-01: cache/ nicht beschreibbar – Sperrdatei im Web-Root, damit parallele Anfragen nicht alle bauen.
        $handle = is_writable(ABSPATH) ? @fopen(ABSPATH . '.sitemap.lock', 'c') : false;

        return is_resource($handle) ? $handle : null;
    }

    /**
     * @param resource|null $lock
     */
    private function releaseSitemapLock($lock): void
    {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function saveRobotsTxt(?string $siteUrl = null): bool
    {
        try {
            return file_put_contents(ABSPATH . 'robots.txt', $this->generateRobotsTxt($siteUrl), LOCK_EX) !== false;
        } catch (\Throwable $e) {
            $this->logger->error('SEOService::saveRobotsTxt() fehlgeschlagen.', [
                'exception' => $e,
            ]);
            return false;
        }
    }

    public function getLastSitemapError(): ?string
    {
        return $this->lastSitemapError;
    }

    /**
     * Google (seit 2023) und Bing (seit 2022) haben den anonymen Sitemap-Ping abgeschaltet; die
     * Endpunkte liefern 404/410 und kosteten bei jedem Speichern bis zu 2×5 s. Suchmaschinen finden
     * die Sitemap über robots.txt bzw. Search Console; für sofortige Benachrichtigung dient IndexNow.
     */
    private function pingSearchEngines(): void
    {
        $settings = $this->metaService->getSitemapSettings();
        if (!empty($settings['ping_google']) || !empty($settings['ping_bing'])) {
            $this->logger->info('Sitemap-Ping übersprungen: Google und Bing unterstützen den Ping-Endpunkt nicht mehr.');
        }
    }

    /**
     * @return array<int, array{robots_index: bool, canonical_url: string, sitemap_priority: string, sitemap_changefreq: string}>
     */
    private function loadSitemapSeoMeta(string $contentType): array
    {
        $rows = $this->db->get_results(
            "SELECT content_id, robots_index, canonical_url, sitemap_priority, sitemap_changefreq
             FROM {$this->prefix}seo_meta
             WHERE content_type = ?",
            [$contentType]
        ) ?: [];

        $map = [];
        foreach ($rows as $row) {
            $map[(int) ($row->content_id ?? 0)] = [
                'robots_index' => (int) ($row->robots_index ?? 1) === 1,
                'canonical_url' => trim((string) ($row->canonical_url ?? '')),
                'sitemap_priority' => ($row->sitemap_priority ?? null) !== null ? (string) $row->sitemap_priority : '',
                'sitemap_changefreq' => (string) ($row->sitemap_changefreq ?? ''),
            ];
        }

        return $map;
    }

    /**
     * Nur indexierbare, selbstkanonische URLs gehören in die Sitemap.
     *
     * @param array{robots_index: bool, canonical_url: string} $seoMeta
     */
    private function isIndexableSitemapEntry(array $seoMeta, string $url): bool
    {
        if (!$seoMeta['robots_index']) {
            return false;
        }

        $canonical = $seoMeta['canonical_url'];
        if ($canonical === '') {
            return true;
        }

        $normalize = static fn(string $value): string => rtrim(strtolower((string) preg_replace('#^https?://#i', '', $value)), '/');

        return $normalize($canonical) === $normalize($url)
            || $normalize(SITE_URL . '/' . ltrim($canonical, '/')) === $normalize($url);
    }

    private function resolveHomepageLastmod(): string
    {
        try {
            $latest = $this->db->get_var(
                "SELECT MAX(updated_at) FROM {$this->prefix}posts WHERE " . \cms_post_publication_where()
            );
            if (is_string($latest) && $latest !== '' && strtotime($latest) !== false) {
                return date(DATE_W3C, (int) strtotime($latest));
            }
        } catch (\Throwable) {
        }

        return date(DATE_W3C);
    }

    private function absolutizeImageUrl(string $image): string
    {
        // Audit 4.2 AP-20.3-a (4.3.4, Nebenbefund): <image:loc> muss eine gültige URL sein; Leerzeichen und Umlaute in
        // manuell eingetragenen Bildpfaden („/uploads/bild ä.jpg“) werden prozentkodiert, IDN-Hosts in Punycode.
        if (preg_match('#^https?://#i', $image) === 1) {
            return HttpClient::asciiUrl($image);
        }

        return HttpClient::asciiUrl($this->buildPathUrl($image));
    }

    /**
     * Rendert das Bundle in ein temporäres Verzeichnis und liefert eine Datei daraus; null = Fehler (Audit 4.3.6 PERF-01:
     * kein leerer Index, der Fehlversuch sperrt weitere Versuche).
     */
    private function renderSitemapFile(string $fileName): ?string
    {
        $tmpDir = null;

        try {
            $tmpDir = $this->createTemporaryDirectory();
            $service = $this->buildSitemapService($tmpDir);
            $this->registerSitemapContent($service);
            $service->generate();

            $path = $tmpDir . DIRECTORY_SEPARATOR . $fileName;
            if (!is_file($path)) {
                return in_array($fileName, self::sitemapFiles(), true) ? $this->fallbackSitemapContent($fileName) : null;
            }

            $content = file_get_contents($path);
            if ($content === false) {
                throw new \RuntimeException('Sitemap-Datei konnte nicht gelesen werden: ' . $path);
            }

            return $content;
        } catch (\Throwable $e) {
            $this->writeFailureMarker('failed', $e->getMessage());
            $this->logger->error('SEOService::renderSitemapFile() fehlgeschlagen.', [
                'file' => $fileName,
                'exception' => $e,
            ]);
            return null;
        } finally {
            if ($tmpDir !== null) {
                $this->deleteDirectory($tmpDir);
            }
        }
    }

    private function buildSitemapService(string $saveDir): SitemapService
    {
        return new SitemapService(SITE_URL, $saveDir);
    }

    private function registerSitemapContent(SitemapService $service): void
    {
        $service->generatePages($this->getPageSitemapEntries());
        $service->generatePosts($this->getPostSitemapEntries());
        $service->generateEnglishPages($this->getEnglishPageSitemapEntries());
        $service->generateEnglishPosts($this->getEnglishPostSitemapEntries());
        foreach (LocaleRegistry::additional() as $locale) {
            $service->generateLocalized($locale, $this->getTranslatedSitemapEntries('page', $locale), $this->getTranslatedSitemapEntries('post', $locale));
        }
        $service->generatePlugins($this->getPluginSitemapEntries());

        if ($this->metaService->getSetting('sitemap_image_enabled', '1') === '1') {
            $service->generateImages($this->getImageSitemapEntries());
        }

        if ($this->metaService->getSetting('sitemap_news_enabled', '0') === '1') {
            $settings = $this->metaService->getSitemapSettings();
            $service->generateNews(
                $this->getNewsSitemapEntries(),
                (string) ($settings['news_publication_name'] ?? SITE_NAME),
                (string) ($settings['news_language'] ?? 'de')
            );
        }
    }

    /**
     * Audit 4.3.6 PERF-01: Zeilen blockweise per Keyset (absteigende ID) statt aller Zeilen in einem Array.
     *
     * @param string $sql SELECT … WHERE … ohne ORDER BY/LIMIT; die ID-Bedingung wird angehängt
     * @param list<mixed> $params
     * @return \Generator<int, list<object>>
     */
    private function iterateRowsByIdDesc(string $sql, string $idColumn, array $params = []): \Generator
    {
        $lastId = null;
        while (true) {
            $rows = $this->db->get_results(
                $sql . ($lastId !== null ? " AND {$idColumn} < ?" : '') . " ORDER BY {$idColumn} DESC LIMIT " . self::SITEMAP_QUERY_BATCH,
                $lastId !== null ? array_merge($params, [$lastId]) : $params
            ) ?: [];
            if ($rows === []) {
                return;
            }

            yield $rows;

            if (count($rows) < self::SITEMAP_QUERY_BATCH) {
                return;
            }
            $lastId = (int) (end($rows)->id ?? 0);
        }
    }

    /** Zeilen je Block beim Aufbau der Sitemap (Audit 4.3.6 PERF-01). */
    private const SITEMAP_QUERY_BATCH = 2000;

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    private function getPageSitemapEntries(): \Generator
    {
        $settings = $this->metaService->getSitemapSettings();
        yield [
            'url' => SITE_URL . '/',
            'lastmod' => $this->resolveHomepageLastmod(),
            'priority' => $settings['pages_priority'],
            'changefreq' => $settings['pages_changefreq'],
        ];

        $seoMetaMap = null;
        foreach ($this->iterateRowsByIdDesc(
            "SELECT id, slug, title, updated_at
             FROM {$this->prefix}pages
             WHERE status = 'published'
               AND (CHAR_LENGTH(TRIM(COALESCE(title, ''))) > 0
                    OR CHAR_LENGTH(TRIM(COALESCE(content, ''))) > 0)",
            'id'
        ) as $rows) {
            $seoMetaMap ??= $this->loadSitemapSeoMeta('page');
            foreach ($rows as $row) {
                $slug = trim((string) ($row->slug ?? ''));
                if ($slug === '') {
                    continue;
                }

                $url = $this->buildPathUrl($slug);
                $seoMeta = $seoMetaMap[(int) ($row->id ?? 0)] ?? self::DEFAULT_SITEMAP_META;
                if (!$this->isIndexableSitemapEntry($seoMeta, $url)) {
                    continue;
                }
                yield [
                    'url' => $url,
                    'lastmod' => (string) ($row->updated_at ?? date(DATE_W3C)),
                    'priority' => $seoMeta['sitemap_priority'] !== '' ? $seoMeta['sitemap_priority'] : $settings['pages_priority'],
                    'changefreq' => $seoMeta['sitemap_changefreq'] !== '' ? $seoMeta['sitemap_changefreq'] : $settings['pages_changefreq'],
                ];
            }
        }
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    private function getPostSitemapEntries(): \Generator
    {
        $settings = $this->metaService->getSitemapSettings();
        $seoMetaMap = null;
        foreach ($this->iterateRowsByIdDesc(
            "SELECT id, slug, updated_at, published_at, created_at
             FROM {$this->prefix}posts
               WHERE " . \cms_post_publication_where() . "
                 AND (CHAR_LENGTH(TRIM(COALESCE(title, ''))) > 0
                      OR CHAR_LENGTH(TRIM(COALESCE(content, ''))) > 0
                      OR CHAR_LENGTH(TRIM(COALESCE(excerpt, ''))) > 0)",
            'id'
        ) as $rows) {
            $seoMetaMap ??= $this->loadSitemapSeoMeta('post');
            foreach ($rows as $row) {
                $slug = trim((string) ($row->slug ?? ''));
                if ($slug === '') {
                    continue;
                }

                $url = PermalinkService::getInstance()->buildPostUrlFromValues(
                    $slug,
                    (string) ($row->published_at ?? ''),
                    (string) ($row->created_at ?? '')
                );
                $seoMeta = $seoMetaMap[(int) ($row->id ?? 0)] ?? self::DEFAULT_SITEMAP_META;
                if (!$this->isIndexableSitemapEntry($seoMeta, $url)) {
                    continue;
                }
                yield [
                    'url' => $url,
                    'lastmod' => (string) ($row->updated_at ?? date(DATE_W3C)),
                    'priority' => $seoMeta['sitemap_priority'] !== '' ? $seoMeta['sitemap_priority'] : $settings['posts_priority'],
                    'changefreq' => $seoMeta['sitemap_changefreq'] !== '' ? $seoMeta['sitemap_changefreq'] : $settings['posts_changefreq'],
                ];
            }
        }
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    private function getEnglishPageSitemapEntries(): \Generator
    {
        $localization = \CMS\Services\ContentLocalizationService::getInstance();
        $settings = $this->metaService->getSitemapSettings();
        yield [
            // Audit 4.3.6 CORE-12: wie der Canonical der englischen Startseite (ohne abschließenden Schrägstrich).
            'url' => rtrim((string) SITE_URL, '/') . '/en',
            'lastmod' => date(DATE_W3C),
            'priority' => $settings['pages_priority'],
            'changefreq' => $settings['pages_changefreq'],
        ];

        $seoMetaMap = null;
        $canonicals = null;
        foreach ($this->iterateRowsByIdDesc(
            // Release-Prüfung 4.1.0 (PERF, batch:6): ohne content_en, die Bedingung im WHERE genügt (gleiche Zeilen,
            // aber keine EN-Seiteninhalte mehr im Speicher). 4.4.0: dieselbe Bedingung wie Auslieferung und hreflang.
            "SELECT id, slug, slug_en, title_en, updated_at
             FROM {$this->prefix}pages
             WHERE status = 'published'
               AND (CHAR_LENGTH(TRIM(COALESCE(title_en, ''))) > 0
                    OR CHAR_LENGTH(TRIM(COALESCE(content_en, ''))) > 0)",
            'id'
        ) as $rows) {
            // Release-Prüfung 4.1.0 (PERF, batch:6): SEO-Metadaten in einer Abfrage wie bei den deutschen Sitemaps,
            // statt einer seo_meta-Abfrage je Eintrag.
            $seoMetaMap ??= $rows !== [] ? $this->loadSitemapSeoMeta('page') : [];
            $canonicals ??= $this->loadTranslationCanonicals('page', 'en');
            foreach ($rows as $row) {
                $page = (array) $row;
                $slug = $localization->resolveLocalizedSlug($page, 'en');
                if ($slug === '') {
                    continue;
                }

                $seoMeta = $seoMetaMap[(int) ($row->id ?? 0)] ?? self::DEFAULT_SITEMAP_META;
                // Der Canonical ist je Sprache gepflegt (4.4.0); der deutsche gilt nur für die deutsche Adresse.
                $seoMeta['canonical_url'] = $canonicals[(int) $row->id] ?? '';
                $path = $localization->buildLocalizedPath('/' . ltrim($slug, '/'), 'en');
                // FUN-410-49: noindex und Canonical gelten wie in den deutschen Sitemaps (Vergleich mit absoluter URL).
                if (!$this->isIndexableSitemapEntry(['robots_index' => (bool) ($seoMeta['robots_index'] ?? true), 'canonical_url' => (string) ($seoMeta['canonical_url'] ?? '')], rtrim((string) SITE_URL, '/') . '/' . ltrim($path, '/'))) {
                    continue;
                }
                yield [
                    'url' => $path,
                    'lastmod' => (string) ($row->updated_at ?? date(DATE_W3C)),
                    'priority' => $seoMeta['sitemap_priority'] !== '' ? $seoMeta['sitemap_priority'] : $settings['pages_priority'],
                    'changefreq' => $seoMeta['sitemap_changefreq'] !== '' ? $seoMeta['sitemap_changefreq'] : $settings['pages_changefreq'],
                ];
            }
        }
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    private function getEnglishPostSitemapEntries(): \Generator
    {
        $settings = $this->metaService->getSitemapSettings();
        $seoMetaMap = null;
        $canonicals = null;
        foreach ($this->iterateRowsByIdDesc(
            // Release-Prüfung 4.1.0 (PERF, batch:6): ohne content_en/excerpt_en, für Slug und Pfad genügen Titel, Slugs und Datum.
            "SELECT id, slug, slug_en, title_en, updated_at, published_at, created_at
             FROM {$this->prefix}posts
             WHERE " . \cms_post_publication_where() . "
               AND (CHAR_LENGTH(TRIM(COALESCE(title_en, ''))) > 0
                    OR CHAR_LENGTH(TRIM(COALESCE(content_en, ''))) > 0)",
            'id'
        ) as $rows) {
            // Release-Prüfung 4.1.0 (PERF, batch:6): eine seo_meta-Abfrage für alle Beiträge statt einer je Eintrag.
            $seoMetaMap ??= $rows !== [] ? $this->loadSitemapSeoMeta('post') : [];
            $canonicals ??= $this->loadTranslationCanonicals('post', 'en');
            foreach ($rows as $row) {
                $postData = \CMS\Services\ContentLocalizationService::getInstance()->localizePost((array) $row, 'en');
                if (trim((string) ($postData['slug'] ?? '')) === '') {
                    continue;
                }

                $seoMeta = $seoMetaMap[(int) ($row->id ?? 0)] ?? self::DEFAULT_SITEMAP_META;
                // Der Canonical ist je Sprache gepflegt (4.4.0); der deutsche gilt nur für die deutsche Adresse.
                $seoMeta['canonical_url'] = $canonicals[(int) $row->id] ?? '';
                $path = PermalinkService::getInstance()->buildPostPath($postData, 'en');
                // FUN-410-49: wie oben.
                if (!$this->isIndexableSitemapEntry(['robots_index' => (bool) ($seoMeta['robots_index'] ?? true), 'canonical_url' => (string) ($seoMeta['canonical_url'] ?? '')], rtrim((string) SITE_URL, '/') . '/' . ltrim($path, '/'))) {
                    continue;
                }
                yield [
                    'url' => $path,
                    'lastmod' => (string) ($row->updated_at ?? date(DATE_W3C)),
                    'priority' => $seoMeta['sitemap_priority'] !== '' ? $seoMeta['sitemap_priority'] : $settings['posts_priority'],
                    'changefreq' => $seoMeta['sitemap_changefreq'] !== '' ? $seoMeta['sitemap_changefreq'] : $settings['posts_changefreq'],
                ];
            }
        }
    }

    /**
     * Seiten oder Beiträge einer weiteren Sprache (4.4.0, V44-02): öffentlicher Inhalt mit veröffentlichter Sprachfassung,
     * dieselbe Bedingung wie Auslieferung und hreflang.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function getTranslatedSitemapEntries(string $type, string $locale): \Generator
    {
        $localization = \CMS\Services\ContentLocalizationService::getInstance();
        $settings = $this->metaService->getSitemapSettings();
        $group = $type === 'post' ? 'posts' : 'pages';
        if ($type === 'page') {
            yield [
                'url' => rtrim((string) SITE_URL, '/') . '/' . $locale,
                'lastmod' => date(DATE_W3C),
                'priority' => $settings['pages_priority'],
                'changefreq' => $settings['pages_changefreq'],
            ];
        }
        $seoMetaMap = null;
        $canonicals = null;
        foreach ($this->iterateRowsByIdDesc(
            "SELECT e.id, e.slug, tr.slug AS localized_slug, GREATEST(e.updated_at, tr.updated_at) AS updated_at, e.published_at, e.created_at
             FROM {$this->prefix}{$group} e
             INNER JOIN {$this->prefix}" . TranslationRepository::TABLE . " tr ON tr.site_id = ? AND tr.entity_type = ? AND tr.entity_id = e.id AND tr.locale = ? AND tr.status = ?
             WHERE " . ($type === 'post' ? \cms_post_publication_where('e') : "e.status = 'published'"),
            'e.id',
            [TranslationRepository::SITE_ID, $type, $locale, TranslationRepository::PUBLISHED]
        ) as $rows) {
            $seoMetaMap ??= $this->loadSitemapSeoMeta($type);
            $canonicals ??= $this->loadTranslationCanonicals($type, $locale);
            foreach ($rows as $row) {
                $slug = trim((string) ($row->localized_slug ?? '')) !== '' ? (string) $row->localized_slug : (string) $row->slug;
                if ($slug === '') {
                    continue;
                }
                $seoMeta = $seoMetaMap[(int) $row->id] ?? self::DEFAULT_SITEMAP_META;
                $seoMeta['canonical_url'] = $canonicals[(int) $row->id] ?? '';
                $path = $type === 'post'
                    ? PermalinkService::getInstance()->buildPostPathFromValues($slug, (string) $row->published_at, (string) $row->created_at, $locale)
                    : $localization->buildLocalizedPath('/' . ltrim($slug, '/'), $locale);
                if (!$this->isIndexableSitemapEntry($seoMeta, rtrim((string) SITE_URL, '/') . $path)) {
                    continue;
                }
                yield [
                    'url' => $path,
                    'lastmod' => (string) $row->updated_at,
                    'priority' => $seoMeta['sitemap_priority'] !== '' ? $seoMeta['sitemap_priority'] : $settings[$group . '_priority'],
                    'changefreq' => $seoMeta['sitemap_changefreq'] !== '' ? $seoMeta['sitemap_changefreq'] : $settings[$group . '_changefreq'],
                ];
            }
        }
    }

    /** @return array<int, string> Inhalts-ID => gepflegter Canonical der Sprachfassung */
    private function loadTranslationCanonicals(string $type, string $locale): array
    {
        $canonicals = [];
        try {
            foreach ($this->db->get_results(
                "SELECT entity_id, meta_json FROM {$this->prefix}" . TranslationRepository::TABLE . "
                 WHERE site_id = ? AND entity_type = ? AND locale = ? AND meta_json LIKE '%canonical_url%'",
                [TranslationRepository::SITE_ID, $type, $locale]
            ) ?: [] as $row) {
                $meta = json_decode((string) $row->meta_json, true);
                $canonicals[(int) $row->entity_id] = trim((string) ($meta['canonical_url'] ?? ''));
            }
        } catch (\Throwable) {
            return [];
        }

        return $canonicals;
    }

    /**
     * Öffentliche Plugin-Seiten (z. B. Message Center, Tools, Matrizen) für `plugins.xml`.
     *
     * Plugins liefern über den Filter `cms_sitemap_entries` Einträge der Form
     * `['url' => 'pfad/relativ/zu/SITE_URL', 'lastmod' => '2026-09-29 12:00:00', 'changefreq' => 'daily', 'priority' => 0.6]`
     * oder absolute URLs der eigenen Domain. Fremde Hosts, Duplikate und ungültige Einträge werden verworfen.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getPluginSitemapEntries(): array
    {
        try {
            $entries = Hooks::applyFilters('cms_sitemap_entries', []);
        } catch (\Throwable $e) {
            $this->logger->warning('Plugin-Einträge für die Sitemap konnten nicht ermittelt werden.', [
                'exception' => $e,
            ]);
            $entries = [];
        }

        $result = $this->collectForeignEntries(is_array($entries) ? $entries : [], [], self::MAX_PLUGIN_ENTRIES);

        // 4.4.0 (V44-01): Inhaltstypen mit eigener Sitemap-Fähigkeit, nach derselben Prüfung, ohne die Obergrenze für Plugins.
        foreach (\CMS\Services\ContentTypes\ContentTypeRegistry::getInstance()->sitemapProviders() as $type => $provider) {
            try {
                $result = $this->collectForeignEntries($provider->sitemapEntries(), $result, PHP_INT_MAX);
            } catch (\Throwable $e) {
                $this->logger->warning('Einträge eines Inhaltstyps für die Sitemap konnten nicht ermittelt werden.', [
                    'type' => $type,
                    'exception' => $e,
                ]);
            }
        }

        return array_values($result);
    }

    /**
     * Prüft fremde Sitemap-Einträge: nur Adressen dieser Website, jede einmal.
     *
     * @param iterable<mixed> $entries
     * @param array<string, array<string, mixed>> $result bereits übernommene Einträge nach Adresse
     * @return array<string, array<string, mixed>>
     */
    private function collectForeignEntries(iterable $entries, array $result, int $max): array
    {
        $siteHost = strtolower((string) parse_url((string) SITE_URL, PHP_URL_HOST));
        foreach ($entries as $entry) {
            if (is_string($entry)) {
                $entry = ['url' => $entry];
            }
            if (!is_array($entry) || count($result) >= $max) {
                continue;
            }

            $url = trim((string) ($entry['url'] ?? ''));
            if ($url === '' || preg_match('/[\s<>"]/', $url) === 1) {
                continue;
            }

            if (preg_match('#^https?://#i', $url) === 1) {
                if (strtolower((string) parse_url($url, PHP_URL_HOST)) !== $siteHost) {
                    continue;
                }
            } elseif (str_starts_with($url, '//') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1) {
                continue;
            } else {
                $url = $this->buildPathUrl($url);
            }

            if (isset($result[$url])) {
                continue;
            }

            $result[$url] = [
                'url' => $url,
                'lastmod' => $entry['lastmod'] ?? date(DATE_W3C),
                'priority' => $entry['priority'] ?? 0.6,
                'changefreq' => (string) ($entry['changefreq'] ?? 'weekly'),
            ];
        }

        return $result;
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    private function getImageSitemapEntries(): \Generator
    {
        foreach ($this->iterateRowsByIdDesc(
            "SELECT p.id, p.slug, p.updated_at, p.title, p.featured_image, sm.og_image
             FROM {$this->prefix}pages p
             LEFT JOIN {$this->prefix}seo_meta sm ON sm.content_type = 'page' AND sm.content_id = p.id
             WHERE p.status = 'published' AND COALESCE(sm.robots_index, 1) = 1",
            'p.id'
        ) as $pages) {
            foreach ($pages as $page) {
                // FUN-410-51: og_image ist nach dem Speichern im Editor '' (nicht NULL) – dann das Beitragsbild.
                $image = trim((string) ($page->og_image ?? ''));
                if ($image === '') {
                    $image = trim((string) ($page->featured_image ?? ''));
                }
                if ($image === '') {
                    continue;
                }

                yield [
                    'url' => $this->buildPathUrl((string) ($page->slug ?? '')),
                    'image' => $this->absolutizeImageUrl($image),
                    'title' => (string) ($page->title ?? ''),
                    'lastmod' => (string) ($page->updated_at ?? date(DATE_W3C)),
                    'priority' => 0.7,
                    'changefreq' => 'monthly',
                ];
            }
        }

        foreach ($this->iterateRowsByIdDesc(
            "SELECT p.id, p.slug, p.updated_at, p.published_at, p.created_at, p.title, p.featured_image, sm.og_image
             FROM {$this->prefix}posts p
             LEFT JOIN {$this->prefix}seo_meta sm ON sm.content_type = 'post' AND sm.content_id = p.id
               WHERE " . \cms_post_publication_where('p') . " AND COALESCE(sm.robots_index, 1) = 1",
            'p.id'
        ) as $posts) {
            foreach ($posts as $post) {
                // FUN-410-51: og_image ist nach dem Speichern im Editor '' (nicht NULL) – dann das Beitragsbild.
                $image = trim((string) ($post->og_image ?? ''));
                if ($image === '') {
                    $image = trim((string) ($post->featured_image ?? ''));
                }
                if ($image === '') {
                    continue;
                }

                yield [
                    'url' => PermalinkService::getInstance()->buildPostUrlFromValues(
                        (string) ($post->slug ?? ''),
                        (string) ($post->published_at ?? ''),
                        (string) ($post->created_at ?? '')
                    ),
                    'image' => $this->absolutizeImageUrl($image),
                    'title' => (string) ($post->title ?? ''),
                    'lastmod' => (string) ($post->updated_at ?? date(DATE_W3C)),
                    'priority' => 0.7,
                    'changefreq' => 'monthly',
                ];
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getNewsSitemapEntries(): array
    {
        $rows = $this->db->get_results(
            "SELECT p.slug, p.title, p.updated_at, p.published_at, p.created_at, p.post_meta_json
             FROM {$this->prefix}posts p
             LEFT JOIN {$this->prefix}seo_meta sm ON sm.content_type = 'post' AND sm.content_id = p.id
               WHERE " . \cms_post_publication_where('p') . " AND COALESCE(sm.robots_index, 1) = 1
                 AND COALESCE(p.published_at, p.created_at) >= ?
             ORDER BY COALESCE(p.published_at, p.created_at) DESC
             LIMIT 1000",
            // Google News berücksichtigt nur Artikel der letzten zwei Tage (max. 1.000 URLs).
            [date('Y-m-d H:i:s', time() - 2 * 86400)]
        ) ?: [];

        // Als Anzeige gekennzeichnete Beiträge sind keine Nachrichten (4.3.5, S-09, D435-17): Standard ausschließen.
        // Gefiltert wird in PHP (kein JSON-SQL); die Hauptsitemap bleibt unverändert.
        $excludeSponsored = $this->metaService->getSetting('sitemap_news_exclude_sponsored', '1') !== '0';
        $sponsoredService = \CMS\Services\Content\SponsoredContentService::getInstance();

        $entries = [];
        foreach ($rows as $row) {
            $slug = trim((string) ($row->slug ?? ''));
            $title = trim((string) ($row->title ?? ''));
            if ($slug === '' || $title === '') {
                continue;
            }
            if ($excludeSponsored && $sponsoredService->fromRow($row, 'post') !== null) {
                continue;
            }

            $entries[] = [
                'url' => PermalinkService::getInstance()->buildPostUrlFromValues(
                    $slug,
                    (string) ($row->published_at ?? ''),
                    (string) ($row->created_at ?? '')
                ),
                'title' => $title,
                'publication_date' => (string) ($row->published_at ?? $row->created_at ?? date(DATE_W3C)),
                'lastmod' => (string) ($row->updated_at ?? date(DATE_W3C)),
                'priority' => 0.9,
                'changefreq' => 'daily',
            ];
        }

        return $entries;
    }

    private function buildPathUrl(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path === '/') {
            return SITE_URL . '/';
        }

        return SITE_URL . '/' . ltrim($path, '/');
    }

    private function createTemporaryDirectory(): string
    {
        try {
            $suffix = bin2hex(random_bytes(8));
        } catch (\Throwable) {
            $suffix = uniqid('seo', true);
        }

        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . '365cms-seo-' . $suffix;
        if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Temporäres Sitemap-Verzeichnis konnte nicht erstellt werden.');
        }

        return $dir;
    }

    private function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->deleteDirectory($path);
                continue;
            }

            if (!$this->deleteFile($path)) {
                return;
            }
        }

        $this->removeDirectory($dir);
    }

    private function fallbackSitemapContent(string $fileName): string
    {
        return match ($fileName) {
            'sitemap.xml' => '<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></sitemapindex>',
            'en-pages.xml', 'en-posts.xml' => '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></urlset>',
            'images.xml' => '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"></urlset>',
            'news.xml' => '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:news="http://www.google.com/schemas/sitemap-news/0.9"></urlset>',
            default => '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></urlset>',
        };
    }

    private function deleteFile(string $path): bool
    {
        if (!is_file($path)) {
            return true;
        }

        if (!unlink($path)) {
            $this->logger->warning('SeoSitemapService: Temporäre Datei konnte nicht gelöscht werden.', [
                'path' => $path,
            ]);
            return false;
        }

        return true;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        if (!rmdir($path)) {
            $this->logger->warning('SeoSitemapService: Temporäres Verzeichnis konnte nicht gelöscht werden.', [
                'path' => $path,
            ]);
        }
    }
}
