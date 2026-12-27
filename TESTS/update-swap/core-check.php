<?php
/**
 * Audit 4.3.6 UPD-07: Die Core-Update-Prüfung (UpdateService::checkCoreUpdates, Weg der Admin-Seite) übernimmt nur
 * Versionsnummern im Format x.y.z aus dem Marktplatz-Feed bzw. GitHub-Tag. Abweichende Angaben gelten als „kein Update“,
 * werden protokolliert und von `update:check` als `update_version_invalid` gemeldet.
 *
 * Ersetzt sind nur der Transport (CMS\Http\Client liefert das Feed aus dem Test) und die Datenbank (kein Cache).
 *
 *   php TESTS/update-swap/core-check.php [-v]   (läuft auch als Teil von TESTS/update-swap/run.php)
 */

declare(strict_types=1);

eval(<<<'PHP'
    namespace CMS\Http;
    final class Client
    {
        /** @var array<string, string> Teil der URL => Antwort */
        public static array $bodies = [];
        public static array $requests = [];
        private static ?self $instance = null;
        public static function getInstance(): self { return self::$instance ??= new self(); }
        public function get(string $url, array $options = []): array
        {
            self::$requests[] = $url;
            foreach (self::$bodies as $needle => $body) {
                if (str_contains($url, $needle)) {
                    return ['success' => true, 'status' => 200, 'body' => $body, 'headers' => [], 'contentType' => 'application/json'];
                }
            }

            return ['success' => false, 'status' => 404, 'body' => '', 'headers' => [], 'error' => 'nicht gefunden'];
        }
        public static function resolveHostAddresses(string $host): array { return ['93.184.216.34']; }
        public static function isNonPublicIp(string $ip): bool { return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false; }
        public static function clearResolvedHostCache(): void {}
    }
    PHP);

$logs = sys_get_temp_dir() . '/cms-core-check-' . bin2hex(random_bytes(4));
mkdir($logs, 0700, true);
define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'debug');
define('LOG_PATH', $logs . '/');
define('CMS_VERSION', '4.3.5');
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'CMS\\')) {
        $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';

T::$verbose = in_array('-v', $argv ?? [], true);

/** @return array<string, mixed> */
function coreCheckRun(?string $feed, ?string $github = null): array
{
    \CMS\Http\Client::$bodies = array_filter([
        '/marketplace/core/365cms/update.json' => $feed,
        '/releases/latest' => $github,
    ], static fn (?string $body): bool => $body !== null);
    \CMS\Http\Client::$requests = [];
    $db = new class extends \CMS\Database {
        public function __construct()
        {
        }

        public function prepare(string $sql): \PDOStatement|false
        {
            return false;
        }

        public function insert(string $table, array $data): int|bool
        {
            return 1;
        }

        public function getPrefix(): string
        {
            return 'cms_';
        }
    };
    $service = (new ReflectionClass(\CMS\Services\UpdateService::class))->newInstanceWithoutConstructor();
    \Closure::bind(function () use ($db): void {
        $this->db = $db;
        $this->httpClient = \CMS\Http\Client::getInstance();
        $this->coreUpdateUrl = 'https://365cms.de/marketplace/core/365cms/update.json';
        $this->githubApi = 'https://api.github.com';
        $this->githubRepo = 'PS-PhinIT/365CMS.DE';
    }, $service, \CMS\Services\UpdateService::class)();

    return $service->checkCoreUpdates(true);
}

$sha = str_repeat('a', 64);
$feed = static fn (string $version): string => (string) json_encode([
    'version' => $version,
    'released' => '2026-12-28',
    'download_url' => 'https://365cms.de/marketplace/core/365cms/365CMS-4.3.6-update.zip',
    'checksum_sha256' => $sha,
    'changelog' => ['Test'],
]);

T::run('UPD-07: gültige Version aus dem Marktplatz-Feed meldet ein Update', static function () use ($feed): void {
    $result = coreCheckRun($feed('4.3.6'));
    T::same('4.3.6', $result['latest_version'] ?? null, 'latest_version übernommen');
    T::check(!empty($result['update_available']), 'Update verfügbar');
    T::check(empty($result['version_invalid']), 'kein Formatfehler');
    T::same(CMS\Ops\RunResult::OK, CMS\Cli\Commands\UpdateCheckCommand::evaluate($result)->status, 'update:check: ok');
});

T::run('UPD-07: ungültige Versionen aus dem Marktplatz-Feed gelten als „kein Update“ und werden protokolliert', static function () use ($feed, $logs): void {
    foreach (['4.3.6-evil', '9.9.9 ', "4.3.6\n", "4.3.6\nGEFAELSCHTE ZEILE", '4.3', 'v4.3.6', '4.3.6<script>', '99999.0.0'] as $bad) {
        $result = coreCheckRun($feed($bad));
        T::check(empty($result['update_available']), 'kein Update bei ' . T::export($bad));
        T::same('4.3.5', $result['latest_version'] ?? null, 'latest_version bleibt die installierte Version bei ' . T::export($bad));
        T::check(!empty($result['version_invalid']) && str_contains((string) ($result['error'] ?? ''), 'x.y.z'), 'Fehlertext für die Admin-Seite bei ' . T::export($bad));
        T::check(empty($result['install_supported']) && ($result['download_url'] ?? '') === '', 'keine Installation angeboten bei ' . T::export($bad));
        $cli = CMS\Cli\Commands\UpdateCheckCommand::evaluate($result);
        T::same('update_version_invalid', $cli->code, 'update:check meldet update_version_invalid bei ' . T::export($bad));
    }
    $log = implode("\n", array_map(static fn (string $file): string => (string) file_get_contents($file), glob($logs . '/*.log') ?: []));
    T::check(str_contains($log, 'ungültige Versionsnummer') && str_contains($log, '4.3.6-evil'), 'Fehler im Log (Kanal updates.service)', substr($log, 0, 300));
    T::check(preg_match('/^GEFAELSCHTE/m', $log) !== 1, 'Zeilenumbruch im gemeldeten Wert erzeugt keine eigene Logzeile');
});

T::run('UPD-07: GitHub-Tag ohne gültige Version meldet kein Update', static function (): void {
    $result = coreCheckRun(null, (string) json_encode(['tag_name' => 'V4.3.6-rc1', 'body' => '', 'zipball_url' => 'https://api.github.com/repos/x/y/zipball/V4.3.6-rc1']));
    T::check(empty($result['update_available']) && !empty($result['version_invalid']), 'Tag V4.3.6-rc1: kein Update, Formatfehler');
    $result = coreCheckRun(null, (string) json_encode(['tag_name' => 'V4.3.6', 'body' => '', 'zipball_url' => 'https://api.github.com/repos/x/y/zipball/V4.3.6']));
    T::same(['4.3.6', true], [$result['latest_version'] ?? null, !empty($result['update_available'])], 'Tag V4.3.6: Update 4.3.6');
});

T::finish();
