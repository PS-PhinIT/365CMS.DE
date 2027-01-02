<?php
/**
 * Arbeit je Anfrage ohne Datenbankserver (Audit 4.2.0, AP-12.1 und 12.3): Sprachkatalog-Cache, Rechte je Rolle,
 * Verschiebe-Ziele der Mediathek, Beitragszahlen der Kategorie-Leiste.
 *
 * Eingebunden von TESTS/core-performance/run.php vor dem Teil mit Datenbank; läuft daher auch in `run-all.php` ohne
 * CMS_TEST_DB_*. ABSPATH zeigt auf ein temporäres Verzeichnis (cache/ des CacheManagers), Klassen und
 * Funktionsdateien kommen aus CMS/.
 */

declare(strict_types=1);

use CMS\Database;

$cmsRoot = dirname(__DIR__, 2) . '/CMS/';
// Audit 4.2 NEW-03: PID und Zufall (im Container hat jeder Lauf PID 1; parallele Läufe teilten sich sonst Cache und Sperren).
$contractRoot = sys_get_temp_dir() . '/cms-core-performance-contracts-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '/';
@mkdir($contractRoot . 'cache', 0775, true);
define('ABSPATH', $contractRoot);
register_shutdown_function(static function () use ($contractRoot): void {
    removeTree(rtrim($contractRoot, '/'));
});
if (!class_exists('CMS\\Hooks')) {
    eval('namespace CMS; final class Hooks {
        public static function applyFilters(string $tag, $value, ...$args): mixed { return $value; }
        public static function doAction(string $tag, ...$args): void {}
    }');
}
spl_autoload_register(static function (string $class) use ($cmsRoot): void {
    if (str_starts_with($class, 'CMS\\')) {
        $file = $cmsRoot . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
// Symfony Yaml wie im CMS (VendorRegistry: assets/yaml), damit der Zeitvergleich den Parser der Produktion misst.
spl_autoload_register(static function (string $class) use ($cmsRoot): void {
    if (str_starts_with($class, 'Symfony\\Component\\Yaml\\')) {
        $file = $cmsRoot . 'assets/yaml/' . str_replace('\\', '/', substr($class, 23)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
require_once $cmsRoot . 'includes/functions/roles.php';
require_once $cmsRoot . 'includes/functions/options-runtime.php';

/** PDO für SQLite, das DDL-Aufrufe mitschreibt (MySQL-DDL der Rollentabelle wird in SQLite-Syntax angelegt). */
final class ContractSqlitePdo extends PDO
{
    /** @var list<string> */
    public array $ddl = [];

    public function exec(string $statement): int|false
    {
        if (preg_match('/^\s*(CREATE|ALTER)\b/i', $statement) === 1) {
            $this->ddl[] = trim(substr(preg_replace('/\s+/', ' ', $statement) ?? '', 0, 60));
            if (str_contains($statement, 'role_permissions')) {
                return parent::exec('CREATE TABLE IF NOT EXISTS cms_role_permissions (id INTEGER PRIMARY KEY AUTOINCREMENT, role TEXT NOT NULL,
                    capability TEXT NOT NULL, granted INTEGER NOT NULL DEFAULT 0, UNIQUE (role, capability))');
            }
        }

        return parent::exec($statement);
    }
}

/** Database-Attrappe auf SQLite: zählt SELECTs, schreibt über execute() wie das Original (noteWrite()). */
final class ContractSqliteDatabase extends Database
{
    public ContractSqlitePdo $sqlite;
    /** @var list<string> */
    public array $selects = [];

    public function __construct()
    {
        $this->sqlite = new ContractSqlitePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    public function getPdo(): PDO
    {
        return $this->sqlite;
    }

    public function execute(string $sql, array $params = []): \PDOStatement
    {
        if (preg_match('/^\s*SELECT\b/i', $sql) === 1) {
            $this->selects[] = $sql;
        }
        $stmt = $this->sqlite->prepare($sql);
        $stmt->execute(array_values($params));
        (new \ReflectionMethod(Database::class, 'noteWrite'))->invoke($this, $sql);

        return $stmt;
    }

    public function get_results(string $query, array $params = []): array
    {
        return $this->execute($query, $params)->fetchAll(PDO::FETCH_OBJ);
    }
}

$withDatabase = static function (Database $db, \Closure $body): void {
    $instance = new \ReflectionProperty(Database::class, 'instance');
    $previous = $instance->getValue();
    $instance->setValue(null, $db);
    try {
        $body();
    } finally {
        $instance->setValue(null, $previous);
    }
};

T::run('Sprachkatalog aus dem CacheManager statt YAML je Anfrage (AP-12.3)', static function () use ($cmsRoot, $contractRoot): void {
    $service = (new \ReflectionClass(\CMS\Services\TranslationService::class))->newInstanceWithoutConstructor();
    // Seit 4.3.6 (PERF-24) liegt davor die PHP-Katalogdatei (eigener Test unten); hier der Weg ohne sie (cache/lang nicht nutzbar).
    (new \ReflectionProperty($service, 'phpCatalogDir'))->setValue($service, '');
    $load = new \ReflectionMethod($service, 'loadCatalogFile');
    $parse = new \ReflectionMethod($service, 'parseCatalogFile');
    $key = new \ReflectionMethod($service, 'catalogCacheKey');
    $cache = \CMS\CacheManager::instance();

    foreach (['de', 'en'] as $locale) {
        $file = $cmsRoot . 'lang/' . $locale . '.yaml';
        $started = microtime(true);
        $parsed = $parse->invoke($service, $file);
        $parseMs = (microtime(true) - $started) * 1000;
        T::same($parsed, $load->invoke($service, $file), "{$locale}: erster Aufruf liefert den geparsten Katalog");
        T::same($parsed, $cache->get((string) $key->invoke($service, $file)), "{$locale}: Katalog im CacheManager abgelegt");
        $started = microtime(true);
        T::same($parsed, $load->invoke($service, $file), "{$locale}: zweiter Aufruf liefert denselben Katalog aus dem Cache");
        T::info(sprintf('%s.yaml: Parsen %.1f ms, aus dem Cache %.1f ms', $locale, $parseMs, (microtime(true) - $started) * 1000));
    }

    $lang = $contractRoot . 'lang/';
    @mkdir($lang, 0775, true);
    $file = $lang . 'de.yaml';
    file_put_contents($file, "\"gruss\": \"Hallo\"\n");
    touch($file, time() - 60);
    clearstatcache();
    T::same('Hallo', $load->invoke($service, $file)['default']['gruss'] ?? null, 'eigene Sprachdatei geladen');
    $first = (string) $key->invoke($service, $file);
    $cache->set($first, ['default' => ['gruss' => 'aus dem Cache']]);
    T::same('aus dem Cache', $load->invoke($service, $file)['default']['gruss'] ?? null, 'zweiter Aufruf liest den Cache, nicht die YAML-Datei');

    file_put_contents($file, "\"gruss\": \"Hallo Welt\"\n");
    clearstatcache();
    T::same('Hallo Welt', $load->invoke($service, $file)['default']['gruss'] ?? null, 'geänderte Sprachdatei (Update) wird neu gelesen');
    T::same(null, $cache->get($first), 'Eintrag der vorigen Fassung entfernt');

    // Fremder Eintrag unter cache/ (ohne gültige HMAC): verworfen, die Sprachdatei gilt.
    foreach (glob($contractRoot . 'cache/*.cache') ?: [] as $entry) {
        $raw = (string) file_get_contents($entry);
        if (str_contains((string) base64_decode(substr($raw, (int) strpos($raw, ':') + 1)), 'Hallo Welt')) {
            $payload = (string) json_encode(['v' => ['default' => ['gruss' => '<script>x</script>']], 'e' => time() + 600]);
            file_put_contents($entry, str_repeat('0', 64) . ':' . base64_encode($payload));
        }
    }
    $errorLog = ini_set('error_log', $contractRoot . 'error.log');
    T::same('Hallo Welt', $load->invoke($service, $file)['default']['gruss'] ?? null, 'manipulierter Eintrag ohne gültige HMAC wird verworfen');
    ini_set('error_log', (string) $errorLog);
    T::check(str_contains((string) @file_get_contents($contractRoot . 'error.log'), 'HMAC-Fehlschlag'), 'CacheManager meldet die Manipulation im Fehlerlog');

    $source = (string) file_get_contents($cmsRoot . 'core/Services/TranslationService.php');
    T::check(str_contains($source, '$this->fallbackCatalog[$locale] = $this->loadCatalogFile($file);'), 'ensureLocale() lädt über den Cache');
});

T::run('Sprachkatalog als PHP-Datei, nur die benutzte Sprache (PERF-24)', static function () use ($cmsRoot, $contractRoot): void {
    $class = new \ReflectionClass(\CMS\Services\TranslationService::class);
    T::check($class->hasMethod('getLoadedLocales') && $class->hasProperty('phpCatalogDir'), 'TranslationService lädt Kataloge je Sprache und kennt PHP-Katalogdateien');
    if (!$class->hasProperty('phpCatalogDir')) {
        return;
    }

    $service = $class->newInstanceWithoutConstructor();
    $load = new \ReflectionMethod($service, 'loadCatalogFile');
    $phpFile = new \ReflectionMethod($service, 'phpCatalogFile');
    $parse = new \ReflectionMethod($service, 'parseCatalogFile');
    $catalogDir = $contractRoot . 'cache/lang/';

    $source = $cmsRoot . 'lang/de.yaml';
    $target = (string) $phpFile->invoke($service, $source);
    T::check(str_starts_with($target, $catalogDir) && preg_match('/\/de-[0-9a-f]{32}\.php$/', $target) === 1, 'Ziel cache/lang/de-<Schlüssel>.php');
    $parsed = $parse->invoke($service, $source);
    T::same($parsed, $load->invoke($service, $source), 'de: Katalog unverändert');
    T::check(is_file($target), 'de: PHP-Katalogdatei geschrieben');
    $data = (static fn (string $path): mixed => include $path)($target);
    T::same($parsed, $data['catalog'] ?? null, 'de: PHP-Datei enthält den geparsten Katalog');
    $started = microtime(true);
    T::same($parsed, $load->invoke($service, $source), 'de: zweiter Aufruf aus der PHP-Datei');
    T::info(sprintf('de: aus der PHP-Datei %.2f ms', (microtime(true) - $started) * 1000));

    // Eigene Sprachdatei: PHP-Datei wird gelesen, Update der YAML erzeugt eine neue Datei und entfernt die alte.
    $lang = $contractRoot . 'lang-php/';
    @mkdir($lang, 0775, true);
    $file = $lang . 'xy.yaml';
    file_put_contents($file, "\"gruss\": \"Hallo\"\n");
    touch($file, time() - 60);
    clearstatcache();
    T::same('Hallo', $load->invoke($service, $file)['default']['gruss'] ?? null, 'eigene Sprachdatei geladen');
    $first = (string) $phpFile->invoke($service, $file);
    T::check(is_file($first), 'PHP-Katalogdatei angelegt');
    file_put_contents($first, "<?php\nreturn " . var_export(['format' => '1', 'source' => $file, 'catalog' => ['default' => ['gruss' => 'aus der PHP-Datei']]], true) . ";\n");
    clearstatcache();
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($first, true);
    }
    T::same('aus der PHP-Datei', $load->invoke($service, $file)['default']['gruss'] ?? null, 'zweiter Aufruf liest die PHP-Datei, nicht YAML oder CacheManager');

    file_put_contents($file, "\"gruss\": \"Hallo Welt\"\n");
    clearstatcache();
    T::same('Hallo Welt', $load->invoke($service, $file)['default']['gruss'] ?? null, 'geänderte Sprachdatei (Update) wird neu gelesen');
    $second = (string) $phpFile->invoke($service, $file);
    T::check($second !== $first && is_file($second) && !is_file($first), 'neue PHP-Datei, vorige Fassung entfernt');

    // Fremde Dateien unter cache/lang werden nie eingebunden: Der Name hängt vom Geheimschlüssel der Installation ab.
    $GLOBALS['cms_contract_foreign_catalog_included'] = false;
    $foreign = $catalogDir . 'xy-' . str_repeat('a', 32) . '.php';
    file_put_contents($foreign, "<?php\n\$GLOBALS['cms_contract_foreign_catalog_included'] = true;\nreturn ['format' => '1', 'source' => " . var_export($file, true) . ", 'catalog' => ['default' => ['gruss' => '<script>x</script>']]];\n");
    T::same('Hallo Welt', $load->invoke($service, $file)['default']['gruss'] ?? null, 'fremde Datei mit erratenem Namen bleibt unbeachtet');
    T::same(false, $GLOBALS['cms_contract_foreign_catalog_included'], 'fremde Datei nicht eingebunden');
    // Inhalt für eine andere Quelle oder in anderem Format: verworfen, neu aus YAML.
    file_put_contents($second, "<?php\nreturn ['format' => '1', 'source' => '/anders.yaml', 'catalog' => ['default' => ['gruss' => 'falsch']]];\n");
    clearstatcache();
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($second, true);
    }
    T::same('Hallo Welt', $load->invoke($service, $file)['default']['gruss'] ?? null, 'PHP-Datei einer anderen Quelle wird verworfen');

    $translation = (string) file_get_contents($cmsRoot . 'core/Services/TranslationService.php');
    $constructor = substr($translation, (int) strpos($translation, 'private function __construct()'), 600);
    T::check(!str_contains($constructor, 'initTranslator') && !str_contains($constructor, 'loadCatalogFile'), 'Konstruktor lädt keinen Katalog');
    T::check(str_contains($translation, 'private function ensureLocale(string $locale): bool'), 'Kataloge werden je Sprache bei Bedarf geladen');
});

// Audit 4.3.6 (PERF-24, Nachprüfung): Katalogdatei für alle lesbar (vorher 0640). Legt sie ein anderer Benutzer an (Cron, Konsole)
// und kann der Webserver sie nicht lesen, lädt der Katalog ohne Warnung auf dem bisherigen Weg (vorher E_WARNING je Anfrage).
T::run('Sprachkatalog als PHP-Datei: lesbar für andere Benutzer, unlesbare Datei ohne Warnung (PERF-24)', static function () use ($contractRoot): void {
    $class = new \ReflectionClass(\CMS\Services\TranslationService::class);
    $service = $class->newInstanceWithoutConstructor();
    $load = new \ReflectionMethod($service, 'loadCatalogFile');
    $phpFile = new \ReflectionMethod($service, 'phpCatalogFile');
    $dir = $contractRoot . 'lang-mode/';
    @mkdir($dir, 0777, true);
    chmod($dir, 0777);
    $file = $dir . 'xz.yaml';
    file_put_contents($file, "\"gruss\": \"Servus\"\n");
    chmod($file, 0644);
    touch($file, time() - 60);
    clearstatcache();
    T::same('Servus', $load->invoke($service, $file)['default']['gruss'] ?? null, 'Katalog geladen');
    $target = (string) $phpFile->invoke($service, $file);
    clearstatcache();
    T::same('0644', is_file($target) ? sprintf('%04o', fileperms($target) & 0777) : '-', 'PHP-Katalogdatei mit Modus 0644 (lesbar für Webserver, Cron und Konsole)');

    // Unlesbare Datei: als anderer Benutzer prüfen (root liest alles). Ohne pcntl/posix nur als Nicht-root mit chmod 000.
    chmod($target, 0600);
    $probe = static function () use ($load, $service, $file): array {
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            // Mit @ unterdrückte Meldungen (z. B. beim Schreibversuch) zählen nicht: Sie erscheinen nirgends.
            if ((error_reporting() & $severity) !== 0) {
                $warnings[] = $message;
            }

            return true;
        });
        try {
            $catalog = $load->invoke($service, $file);
        } finally {
            restore_error_handler();
        }

        return ['gruss' => $catalog['default']['gruss'] ?? null, 'warnings' => $warnings];
    };
    $result = null;
    if (function_exists('posix_geteuid') && posix_geteuid() === 0 && function_exists('pcntl_fork')) {
        [$parentEnd, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        if ($pid === 0) {
            fclose($parentEnd);
            posix_setgid(65534);
            posix_setuid(65534);
            fwrite($childEnd, (string) json_encode($probe()));
            fclose($childEnd);
            // Ohne Shutdown-Funktionen des Elternprozesses (Aufräumen) beenden.
            posix_kill(posix_getpid(), SIGKILL);
        }
        fclose($childEnd);
        $result = json_decode((string) stream_get_contents($parentEnd), true);
        fclose($parentEnd);
        pcntl_waitpid($pid, $status);
    } elseif (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
        chmod($target, 0000);
        $result = $probe();
    }
    if (!is_array($result)) {
        T::info('unlesbare Katalogdatei nicht prüfbar (root ohne pcntl/posix)');

        return;
    }
    T::same('Servus', $result['gruss'] ?? null, 'unlesbare PHP-Katalogdatei: Katalog trotzdem geladen (Rückfall)');
    T::same([], $result['warnings'] ?? null, 'unlesbare PHP-Katalogdatei: keine Warnung');
    @chmod($target, 0644);
});

// Audit 4.3.6 (PERF-22, CORE-11, Nachprüfung): Die Vorauswahl aus dem Suchindex muss alles enthalten, was der Textabgleich findet.
// Vorher fehlten Treffer mit Akzenten („cafe“ ↔ „Café“, „senor“ ↔ „Señor“), „Müller“ fand „Mueller“ nicht, und Wörter hinten in
// einem langen eigenen Auszug fehlten im Index (nur 300 Zeichen).
T::run('Suchindex: Vorauswahl findet Akzente, Umschreibungen und den ganzen Auszug (PERF-22, CORE-11)', static function () use ($cmsRoot, $contractRoot): void {
    spl_autoload_register(static function (string $class) use ($cmsRoot): void {
        if (str_starts_with($class, 'TeamTNT\\TNTSearch\\')) {
            $file = $cmsRoot . 'assets/tntsearchsrc/' . str_replace('\\', '/', substr($class, 18)) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });
    if (!extension_loaded('pdo_sqlite') || !class_exists(\TeamTNT\TNTSearch\TNTSearch::class)) {
        T::info('übersprungen: pdo_sqlite oder TNTSearch fehlt');

        return;
    }
    $storage = $contractRoot . 'cache/search/';
    @mkdir($storage, 0775, true);
    $search = (new \ReflectionClass(\CMS\Services\SearchService::class))->newInstanceWithoutConstructor();
    \Closure::bind(function () use ($storage): void {
        $this->storagePath = $storage;
        $this->logger = \CMS\Logger::instance()->withChannel('search');
        $this->available = true;
    }, $search, \CMS\Services\SearchService::class)();

    $texts = [
        1 => ['Besuch im Café am Markt', ''],
        2 => ['Die Cafe-Bar', ''],
        3 => ['Die Façade wurde renoviert', ''],
        4 => ['Crème brûlée als Nachtisch', ''],
        5 => ['Señor Núñez', ''],
        6 => ['Frau Müller', ''],
        7 => ['Herr Mueller', ''],
        8 => ['Langer Auszug', str_repeat('Füllwort ', 60) . 'Zitronenfalter am Ende'],
        9 => ['Planung im Straßenbau', ''],
    ];
    T::check($search->createDocumentIndex('post', 'de'), 'Aufbau-Datei angelegt');
    $documents = [];
    foreach ($texts as $id => [$title, $excerpt]) {
        $short = mb_strlen($excerpt) > 300 ? rtrim(mb_substr($excerpt, 0, 299)) . '…' : $excerpt;
        $documents[] = new \CMS\Services\ContentTypes\SearchDocument('post', $id, 'de', $title, 'Inhalt ' . $id, '/blog/x-' . $id, $short, '', $short !== $excerpt ? $excerpt : '');
    }
    T::same(count($texts), $search->writeDocuments('post', 'de', $documents, true), 'Dokumente geschrieben');
    T::check($search->activateDocumentIndex('post', 'de'), 'Index aktiviert');

    $expect = [
        'cafe' => [1, 2], 'café' => [1, 2], 'facade' => [3], 'façade' => [3], 'creme' => [4], 'brulee' => [4], 'senor' => [5], 'nunez' => [5],
        'mueller' => [6, 7], 'müller' => [6, 7], 'muller' => [6], 'zitronenfalter' => [8], 'strassenbau' => [9], 'straßenbau' => [9],
    ];
    foreach ($expect as $query => $ids) {
        $parsed = \CMS\Services\SiteSearchService::parseQuery($query);
        $words = array_map(static fn (string $w): string => str_replace('ß', 'ss', $w), $parsed['words']);
        $candidates = $search->documentCandidateIds('post', 'de', $words);
        $missing = array_values(array_diff($ids, $candidates ?? []));
        T::check($candidates !== null && $missing === [], 'Vorauswahl „' . $query . '“ enthält ' . implode(', ', $ids), 'fehlt: ' . implode(', ', $missing) . ' | Kandidaten: ' . implode(', ', $candidates ?? ['null']));
    }

    // Textabgleich in beide Richtungen: „Müller“ findet „Mueller“ (vorher nur umgekehrt).
    $matching = new \ReflectionMethod(\CMS\Services\SiteSearchService::class, 'matchingVariants');
    $parsed = \CMS\Services\SiteSearchService::parseQuery('Müller');
    T::check($matching->invoke(null, \CMS\Services\SiteSearchService::fold('Herr Mueller'), $parsed['terms'], $parsed['variants'] ?? []) !== null, 'Textabgleich: „Müller“ findet „Mueller“');
    T::check(in_array('mueller', \CMS\Services\SiteSearchService::likeVariants('müller'), true), 'LIKE-Vorauswahl: „müller“ auch als „mueller“');
    $parsed = \CMS\Services\SiteSearchService::parseQuery('Mueller');
    T::check($matching->invoke(null, \CMS\Services\SiteSearchService::fold('Frau Müller'), $parsed['terms'], $parsed['variants'] ?? []) !== null, 'Textabgleich: „Mueller“ findet „Müller“');

    // Seit 4.6.1 stehen Titel und Text getrennt im Index. Ein Wort in beiden zählt als ein Dokument, und ein einzelnes zu häufiges Wort
    // liest nicht alle Nummern: Sonst kostete jede Suche danach doppelt so viel wie in 4.6.0 (20.000 Beiträge: 15 ms mehr).
    $many = [];
    for ($id = 100; $id < 6100; $id++) {
        $many[] = new \CMS\Services\ContentTypes\SearchDocument('post', $id, 'de', 'Standard ' . $id, 'Standard' . ($id % 1000 === 0 ? ' Ausnahme' : ''), '/blog/x-' . $id, '', '', '', '');
    }
    T::same(6000, $search->writeDocuments('post', 'de', $many), 'weitere Dokumente geschrieben');
    T::same([6000, null], [count($search->documentCandidateIds('post', 'de', ['standard'], 6000) ?? []), $search->documentCandidateIds('post', 'de', ['standard'], 5999)], 'Wort in Titel und Text zählt je Dokument einmal');
    T::same([1000, 2000, 3000, 4000, 5000, 6000], $search->documentCandidateIds('post', 'de', ['standard', 'ausnahme'], 10), 'zwei Wörter: Das seltene schränkt das häufige ein');
    $memory = static function (int $limit) use ($search): int {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $search->documentCandidateIds('post', 'de', ['standard'], $limit);

        return memory_get_peak_usage() - $before;
    };
    $memory(10);
    [$all, $stopped] = [$memory(10000), $memory(10)];
    T::check($stopped * 2 < $all, 'zu häufiges Wort: Abbruch an der Grenze, nicht erst nach allen Nummern', $stopped . ' gegen ' . $all . ' Byte');

    // Index älteren Aufbaus (vor 4.3.6, gekürzter Auszug): keine Vorauswahl, die Suche liest wie ohne Index (LIKE).
    $pdo = new \PDO('sqlite:' . $storage . \CMS\Services\SearchService::documentIndexFile('post', 'de'));
    $pdo->exec("DELETE FROM info WHERE key = 'cms_format'");
    $pdo = null;
    T::same(null, $search->documentCandidateIds('post', 'de', ['cafe']), 'Index ohne cms_format: keine Vorauswahl (LIKE-Rückfall)');
    T::same(true, $search->documentIndexStats('post', 'de')['outdated'] ?? null, 'Verwaltung meldet „Neuaufbau nötig“');
});

T::run('Rechte je Rolle: einmal je Anfrage gelesen, ohne DDL (AP-12.1/12.3)', static function () use ($withDatabase): void {
    $db = new ContractSqliteDatabase();
    $db->sqlite->exec('CREATE TABLE cms_role_permissions (id INTEGER PRIMARY KEY AUTOINCREMENT, role TEXT NOT NULL, capability TEXT NOT NULL,
        granted INTEGER NOT NULL DEFAULT 0, UNIQUE (role, capability))');
    $db->sqlite->exec("INSERT INTO cms_role_permissions (role, capability, granted) VALUES ('editor', 'posts.publish', 0), ('member', 'forum.post', 1)");
    $db->sqlite->ddl = [];

    $withDatabase($db, static function () use ($db): void {
        cms_flush_role_capability_cache();
        $editor = cms_load_role_capabilities('editor');
        T::check(array_key_exists('posts.publish', $editor) && $editor['posts.publish'] === false, 'Rechte aus der Tabelle überschreiben die Standards');
        for ($i = 0; $i < 25; $i++) {
            cms_load_role_capabilities('editor');
            cms_load_role_capabilities('member');
        }
        T::same(2, count($db->selects), '50 Rechteprüfungen für zwei Rollen: zwei SELECTs (vorher je Prüfung eines, Benutzerliste je Zeile)');
        T::same([], $db->sqlite->ddl, 'kein CREATE TABLE bei vorhandener Tabelle (vorher je Prüfung)');

        $db->execute("UPDATE cms_role_permissions SET granted = 1 WHERE role = 'editor' AND capability = 'posts.publish'");
        T::check(cms_load_role_capabilities('editor')['posts.publish'] === true, 'Änderung über Database (Rollenverwaltung) verwirft den Zwischenspeicher');
        T::same(3, count($db->selects), 'nach der Änderung einmal neu gelesen');

        $db->sqlite->beginTransaction();
        cms_load_role_capabilities('member');
        cms_load_role_capabilities('member');
        T::same(5, count($db->selects), 'in einer Transaktion wird jedes Mal frisch gelesen (Community: Prüfung nach der Forumsperre)');
        $db->sqlite->rollBack();

        $db->sqlite->exec('DROP TABLE cms_role_permissions');
        cms_flush_role_capability_cache();
        T::same(cms_get_default_role_definitions()['editor']['capabilities'], cms_load_role_capabilities('editor'), 'fehlende Tabelle: Standards der Rolle');
        T::same(1, count($db->sqlite->ddl), 'fehlende Tabelle wird wie bisher angelegt (nur wenn das Lesen scheitert)');
        cms_flush_role_capability_cache();
    });
});

T::run('Verschiebe-Ziele der Mediathek lesen nur Ordner (AP-12.3)', static function () use ($contractRoot): void {
    $uploads = $contractRoot . 'uploads';
    foreach (['2025/01', '2025/02', '2026/01', 'docs', '.versteckt/innen'] as $dir) {
        @mkdir($uploads . '/' . $dir, 0775, true);
    }
    // Dateien nur in Unterordnern: getItems() baut für Dateien URLs über MediaDeliveryService (braucht das ganze CMS).
    foreach (['2025/01/a.jpg', '2025/01/b.jpg', 'docs/handbuch.pdf', '.versteckt/innen/x.txt'] as $file) {
        file_put_contents($uploads . '/' . $file, 'x');
    }
    $repository = new \CMS\Services\Media\MediaRepository($uploads, '/uploads', $contractRoot . 'media-meta.json', []);
    $items = $repository->getItems('');
    $folders = $repository->getFolders('');
    $names = static fn (array $list): array => array_map(static fn (array $folder): array => [$folder['name'], $folder['path']], $list);
    T::same($names($items['folders']), $names($folders), 'getFolders() liefert dieselben Ordner wie getItems() (ohne versteckte, ohne Dateien)');
    T::same([['01', '2025/01'], ['02', '2025/02']], $names($repository->getFolders('2025')), 'Unterordner mit Pfad');
    T::check($repository->getFolders('../etc') instanceof \CMS\WP_Error, 'Pfad außerhalb von uploads/ abgelehnt');

    $service = new class ($repository) extends \CMS\Services\MediaService {
        public int $itemCalls = 0;

        public function __construct(private \CMS\Services\Media\MediaRepository $repo)
        {
        }

        public function getItems(string $path = ''): array|\CMS\WP_Error
        {
            $this->itemCalls++;
            $folders = $this->repo->getFolders($path);

            return $folders instanceof \CMS\WP_Error ? $folders : ['folders' => $folders, 'files' => []];
        }

        public function getFolders(string $path = ''): array|\CMS\WP_Error
        {
            return $this->repo->getFolders($path);
        }
    };
    $moduleFile = dirname(__DIR__, 2) . '/CMS/admin/modules/media/MediaModule.php';
    require_once $moduleFile;
    $module = (new \ReflectionClass(\MediaModule::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(\MediaModule::class, 'service'))->setValue($module, $service);
    $options = (new \ReflectionMethod(\MediaModule::class, 'buildMoveTargetOptions'))->invoke($module);
    T::same(['', '2025', '2025/01', '2025/02', '2026', '2026/01', 'docs'], array_column($options, 'path'), 'Baum der Verschiebe-Ziele vollständig und sortiert');
    T::same(0, $service->itemCalls, 'kein getItems() für den Baum (vorher je Ordner, mit MIME-Prüfung jeder Datei)');
});

T::run('Kategorie-Leiste: Beitragszahlen aus dem Übersichts-Cache (AP-12.1)', static function () use ($withDatabase, $cmsRoot): void {
    $db = new ContractSqliteDatabase();
    $db->sqlite->exec('CREATE TABLE cms_posts (id INTEGER PRIMARY KEY, status TEXT, published_at TEXT, category_id INTEGER, views INTEGER NOT NULL DEFAULT 0)');
    $db->sqlite->exec('CREATE TABLE cms_post_category_rel (post_id INTEGER, category_id INTEGER)');
    $future = date('Y-m-d H:i:s', time() + 86400);
    $db->sqlite->exec("INSERT INTO cms_posts (id, status, published_at, category_id) VALUES
        (1, 'published', '2026-01-01 10:00:00', 1), (2, 'published', NULL, 1), (3, 'published', '2026-01-02 10:00:00', 2),
        (4, 'draft', NULL, 2), (5, 'published', '{$future}', 3), (6, 'trash', NULL, 1), (7, 'published', '2026-01-03 10:00:00', NULL)");
    $db->sqlite->exec('INSERT INTO cms_post_category_rel (post_id, category_id) VALUES (1, 1), (1, 2), (2, 3), (4, 3), (5, 3), (7, 3), (7, 4), (6, 4)');

    $withDatabase($db, static function () use ($db): void {
        \CMS\Routing\ThemeArchiveRepository::invalidateOverviewCache();
        $repository = new \CMS\Routing\ThemeArchiveRepository();
        $counts = $repository->getPublishedCategoryPostCounts('de', '1=1');
        ksort($counts);
        T::same([1 => 2, 2 => 2, 3 => 2, 4 => 1], $counts, 'je Kategorie jeder veröffentlichte Beitrag einmal (Haupt- und Zusatzkategorie), ohne Entwurf, Papierkorb und geplante');
        $before = count($db->selects);
        $repository->getPublishedCategoryPostCounts('de', '1=1');
        T::same($before, count($db->selects), 'zweiter Aufruf ohne Abfrage der Beiträge (Cache)');
        $db->execute("UPDATE cms_posts SET status = 'draft' WHERE id = 3");
        T::same(1, $repository->getPublishedCategoryPostCounts('de', '1=1')[2] ?? null, 'Änderung an Beiträgen verwirft den Cache');
        $before = count($db->selects);
        $db->execute('UPDATE cms_posts SET views = views + 1 WHERE id = 1');
        $repository->getPublishedCategoryPostCounts('de', '1=1');
        T::same($before, count($db->selects), 'Aufrufzähler eines Beitrags verwirft den Cache nicht');
        \CMS\Routing\ThemeArchiveRepository::invalidateOverviewCache();
    });

    $theme = (string) file_get_contents($cmsRoot . 'themes/cms-default/functions.php');
    $body = substr($theme, (int) strpos($theme, 'function meridian_load_categories('), 4000);
    $body = substr($body, 0, (int) strpos($body, "\n}\n"));
    T::check(str_contains($body, '->getPublishedCategoryPostCounts('), 'Standard-Theme nutzt die gecachten Zahlen');
    T::check(!str_contains($body, 'post_category_rel'), 'Standard-Theme liest nicht mehr alle Zuordnungen je Seitenaufruf');
});

T::run('Datei-Cache unter parallelen Anfragen: Leser sehen nie halbe Einträge (AP-12.4)', static function () use ($cmsRoot, $contractRoot): void {
    if (!function_exists('popen')) {
        T::info('popen fehlt, übersprungen');

        return;
    }
    // Gleiches ABSPATH wie dieser Prozess (gleicher HMAC-Schlüssel); der Eintrag liegt vor dem Start gültig vor.
    $root = $contractRoot;
    \CMS\CacheManager::instance()->set('race_key', ['default' => array_fill(0, 6000, str_repeat('x', 40))], 600);
    $worker = static fn (string $role): string => escapeshellarg(PHP_BINARY) . ' -d apc.enable_cli=0 ' . escapeshellarg(__DIR__ . '/cache-race-worker.php')
        . ' ' . escapeshellarg(rtrim($cmsRoot, '/')) . ' ' . escapeshellarg($root) . ' ' . $role;
    // Ein Prozess schreibt den Eintrag eine Sekunde lang ständig neu, drei lesen ihn gleichzeitig.
    $writer = popen($worker('writer'), 'r');
    $readers = [];
    foreach ([1, 2, 3] as $_) {
        $readers[] = popen($worker('reader'), 'r');
    }
    $hits = $misses = $alarms = 0;
    foreach ($readers as $reader) {
        [$h, $m, $a] = array_map('intval', explode(' ', trim((string) stream_get_contents($reader))) + [0, 0, 0]);
        pclose($reader);
        $hits += $h;
        $misses += $m;
        $alarms += $a;
    }
    pclose($writer);
    T::info(sprintf('drei Leser neben einem Schreiber: %d Treffer, %d Fehlversuche, %d HMAC-Alarme', $hits, $misses, $alarms));
    T::check($hits > 0, 'Leser finden den Eintrag');
    T::same(0, $alarms, 'kein HMAC-Alarm durch halb geschriebene Dateien (vorher: Leser sahen gekürzte Dateien und löschten sie)');
    T::check($misses <= max(5, intdiv($hits, 100)), 'praktisch keine Fehlversuche neben dem Schreiber (' . $misses . ' bei ' . $hits . ' Treffern)');
    T::same([], glob($root . 'cache/*.tmp') ?: [], 'keine temporären Dateien zurückgelassen');
});

T::run('Öffentliche PDF-Ansicht: höchstens zwei Erzeugungen gleichzeitig (AP-12.6)', static function () use ($cmsRoot): void {
    $pdf = (new \ReflectionClass(\CMS\Services\PdfService::class))->newInstanceWithoutConstructor();
    T::same(2, \CMS\Services\PdfService::RENDER_SLOTS, 'zwei Plätze je Installation');
    $first = $pdf->acquireRenderSlot();
    $second = $pdf->acquireRenderSlot();
    T::check(is_resource($first) && is_resource($second), 'zwei Erzeugungen erhalten je einen Platz (Dateisperre unter cache/)');
    T::same(null, $pdf->acquireRenderSlot(), 'dritte gleichzeitige Erzeugung erhält keinen Platz');
    $pdf->releaseRenderSlot($first);
    $third = $pdf->acquireRenderSlot();
    T::check(is_resource($third), 'nach dem Ende einer Erzeugung ist der Platz wieder frei');
    $pdf->releaseRenderSlot($second);
    $pdf->releaseRenderSlot($third);

    $router = (string) file_get_contents($cmsRoot . 'core/Router.php');
    $method = substr($router, (int) strpos($router, 'public function streamContentAsPdf('), 4000);
    $acquire = strpos($method, '$slot = $pdf->acquireRenderSlot();');
    T::check($acquire !== false && $acquire < (int) strpos($method, '$pdf->generateFromHtml('), 'Router holt den Platz vor Dompdf');
    T::check(str_contains($method, 'http_response_code(503);') && str_contains($method, "header('Retry-After: 10');"), 'ohne Platz: 503 mit Retry-After');
    T::check(preg_match('/finally \{\s*\$pdf->releaseRenderSlot\(\$slot\);/', $method) === 1, 'Platz wird auch bei einem Fehler freigegeben');
});

T::run('Öffentliche PDF-Ansicht: Längengrenze und Zwischenspeicher für erzeugte PDFs (AP-12, TMP-AP12-14)', static function () use ($cmsRoot, $contractRoot): void {
    // Dompdf wie im CMS (assets/dompdf unter ABSPATH); ohne Dompdf nur Hinweis.
    if (!is_dir($contractRoot . 'assets')) {
        @symlink(rtrim($cmsRoot, '/') . '/assets', $contractRoot . 'assets');
    }
    $pdf = \CMS\Services\PdfService::getInstance();
    if (!$pdf->isAvailable()) {
        T::info('übersprungen: Dompdf nicht gefunden (CMS/assets/dompdf)');

        return;
    }
    $router = (new \ReflectionClass(\CMS\Router::class))->newInstanceWithoutConstructor();
    $call = static function (string $content) use ($router): array {
        // Kopfzeilen und Status gehen in der CLI nach der Ausgabe des Testlaufs nicht mehr; geprüft wird der Inhalt.
        set_error_handler(static fn (int $no, string $message): bool => str_contains($message, 'headers already sent'), E_WARNING);
        ob_start();
        $started = microtime(true);
        try {
            $router->streamContentAsPdf('Langer Beitrag', $content, null);
        } finally {
            $out = (string) ob_get_clean();
            restore_error_handler();
        }

        return [$out, microtime(true) - $started];
    };
    $cacheDir = $contractRoot . 'cache/pdf/';
    $body = '<h2>Abschnitt</h2><p>' . str_repeat('Lorem ipsum dolor sit amet, consetetur sadipscing elitr. ', 20) . '</p>';

    // 1. Über der Grenze: kein Dompdf-Lauf (vorher: rund 30 s und 280 MB für 1,2 MB HTML), Hinweis statt PDF.
    [$out, $seconds] = $call(str_repeat($body, intdiv(\CMS\Services\PdfService::MAX_PUBLIC_HTML_BYTES, strlen($body)) + 2));
    T::check(str_contains($out, 'zu lang') && !str_starts_with($out, '%PDF-') && $seconds < 1.0, sprintf('Inhalt über %d KB: Hinweis statt PDF, ohne Dompdf (%.2f s)', intdiv(\CMS\Services\PdfService::MAX_PUBLIC_HTML_BYTES, 1024), $seconds));
    T::same([], glob($cacheDir . '*.pdf') ?: [], 'über der Grenze: nichts abgelegt');

    // 2. Erster Aufruf erzeugt und legt ab; der zweite kommt aus cache/pdf, auch wenn beide Plätze belegt sind (ohne Dompdf).
    [$first] = $call(str_repeat($body, 5));
    T::check(str_starts_with($first, '%PDF-'), 'erster Aufruf: PDF erzeugt');
    T::same(1, count(glob($cacheDir . '*.pdf') ?: []), 'erster Aufruf: ein PDF unter cache/pdf abgelegt');
    $a = $pdf->acquireRenderSlot();
    $b = $pdf->acquireRenderSlot();
    try {
        [$second] = $call(str_repeat($body, 5));
        [$changed] = $call(str_repeat($body, 6));
    } finally {
        $pdf->releaseRenderSlot($a);
        $pdf->releaseRenderSlot($b);
    }
    T::same($first, $second, 'zweiter Aufruf bei belegten Plätzen: dasselbe PDF aus dem Zwischenspeicher (vorher: 503 „ausgelastet“)');
    T::check(str_contains($changed, 'ausgelastet'), 'geänderter Inhalt: neuer Schlüssel, braucht wieder einen Platz (hier 503)');

    // 3. Abgelaufene Einträge zählen nicht und werden beim nächsten Ablegen entfernt.
    $key = $pdf->publicCacheKey('Langer Beitrag', str_repeat($body, 5));
    touch($cacheDir . $key . '.pdf', time() - \CMS\Services\PdfService::CACHE_TTL - 10);
    T::same(null, $pdf->cachedPublicPdf($key), 'älter als CACHE_TTL: nicht mehr verwendet');
    $pdf->storePublicPdf(str_repeat('a', 64), '%PDF-1.4 test');
    T::check(!is_file($cacheDir . $key . '.pdf'), 'abgelaufener Eintrag beim nächsten Ablegen gelöscht');
    T::same(null, $pdf->cachedPublicPdf('../' . str_repeat('a', 61)), 'Schlüssel nur aus 64 Hex-Zeichen (kein Pfad)');
});

T::run('Audit 4.3.6 CORE-15: CacheManager liefert auf APCu-Ebene und Datei-Ebene dieselben Werte', static function () use ($contractRoot): void {
    // APCu-Attrappe im globalen Namensraum (im Container fehlt die Erweiterung; der Singleton nutzt APCu im CLI ohnehin nicht).
    if (!function_exists('apcu_store')) {
        eval('function apcu_store($key, $value = null, $ttl = 0) { $GLOBALS["cmsTestApcu"][$key] = [$value, $ttl > 0 ? time() + $ttl : 0]; return true; }
              function apcu_fetch($key, &$success = null) { $e = $GLOBALS["cmsTestApcu"][$key] ?? null; $success = $e !== null && ($e[1] === 0 || $e[1] >= time()); return $success ? $e[0] : false; }
              function apcu_delete($key) { unset($GLOBALS["cmsTestApcu"][$key]); return true; }');
    }
    $GLOBALS['cmsTestApcu'] = [];
    $dir = $contractRoot . 'cache-core15/';
    @mkdir($dir, 0775, true);
    $make = static function (bool $apcu) use ($dir): \CMS\CacheManager {
        $cache = (new \ReflectionClass(\CMS\CacheManager::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(\CMS\CacheManager::class, 'cacheDir'))->setValue($cache, $dir);
        (new \ReflectionProperty(\CMS\CacheManager::class, 'useApcu'))->setValue($cache, $apcu);

        return $cache;
    };
    $withApcu = $make(true);
    $fileOnly = $make(false);

    $values = [
        'Objekt' => (object) ['a' => 1, 'b' => ['c' => 'd']],
        'Kommazahl 1.0' => 1.0,
        'verschachtelte Kommazahl' => ['preis' => 2.0, 'menge' => 3],
        'Text' => 'abc',
    ];
    foreach ($values as $label => $value) {
        T::check($withApcu->set('core15_' . md5($label), $value, 600), $label . ': gespeichert');
        $l1 = $withApcu->get('core15_' . md5($label));
        $l2 = $fileOnly->get('core15_' . md5($label));
        T::check($l1 === $l2, $label . ': APCu und Datei liefern denselben Wert und Typ', T::export($l1) . ' / ' . T::export($l2));
    }
    T::same(['a' => 1, 'b' => ['c' => 'd']], $withApcu->get('core15_' . md5('Objekt')), 'Objekt kommt auf beiden Ebenen als Array zurück');
    T::check(is_float($fileOnly->get('core15_' . md5('Kommazahl 1.0'))), '1.0 bleibt in der Datei eine Kommazahl');

    $withApcu->set('core15_ttl', 'alt', 600);
    T::check($withApcu->set('core15_ttl', 'neu', 0), 'TTL 0: set() meldet Erfolg');
    T::same(null, $withApcu->get('core15_ttl'), 'TTL 0 löscht den Eintrag (APCu), statt ihn unbegrenzt zu halten');
    T::same(null, $fileOnly->get('core15_ttl'), 'TTL 0 löscht den Eintrag (Datei)');

    $withApcu->set('core15_json', 'alt', 600);
    T::check(!$withApcu->set('core15_json', NAN, 600), 'nicht als JSON darstellbar: set() meldet Fehler');
    T::same(null, $withApcu->get('core15_json'), 'nach dem Fehler: weder neuer noch alter Wert in APCu');
    T::same(null, $fileOnly->get('core15_json'), 'nach dem Fehler: kein veralteter Wert in der Datei');
    unset($GLOBALS['cmsTestApcu']);
});
