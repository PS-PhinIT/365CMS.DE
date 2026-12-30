<?php
/**
 * Dateiprüfung gegen die Prüfsummen des Release (4.4.3, V50-54).
 *
 * Jedes Paket enthält ab 4.4.3 die Liste {@see LIST_FILE} (Format von `sha256sum`, letzte Zeile `# 365CMS <version>`), erzeugt
 * von `RELEASE/tools/build-release.php`. Geprüft wird:
 *
 * - geänderte und fehlende Dateien des Pakets,
 * - ausführbare Dateien, die nicht zum Paket gehören, in den Ordnern und auf der obersten Ebene des Cores,
 * - ausführbare Dateien im Upload-Ordner, dazu `.user.ini` und eine `.htaccess`, die Dateien ausführbar macht.
 *
 * Verknüpfungen auf Ordner folgt die Prüfung nicht, sie meldet sie.
 *
 * Mitgelieferte Plugins und Themes, die in einer anderen Fassung installiert oder gelöscht sind, zählen nicht als geändert.
 * Bewusste Änderungen lassen sich übernehmen; sie gelten, bis sich die Datei erneut ändert.
 *
 * Wer Dateien des Cores ändern kann, kann auch die Liste ändern. {@see verifyList()} vergleicht sie deshalb mit dem Wert, den
 * 365cms.de zu dieser Version veröffentlicht. Ein Angreifer mit Schreibrechten kann auch diese Klasse ersetzen; verlässlich ist
 * nur eine Prüfung von außen (`sha256sum -c`), siehe Dokumentation.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Security;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Http\Client;
use CMS\Json;
use CMS\Logger;
use CMS\Services\Alerts\Alert;
use CMS\Services\Alerts\AlertService;
use CMS\Services\MarketplaceEndpoints;
use CMS\Version;

if (!defined('ABSPATH')) {
    exit;
}

final class FileIntegrityService
{
    public const LIST_FILE = 'core/checksums.sha256';
    public const OPTION_RESULT = 'file_integrity_result';
    public const OPTION_ACCEPTED = 'file_integrity_accepted';
    public const ALERT_KEY = 'security.files_changed';

    public const STATE_OK = 'ok';
    public const STATE_CHANGED = 'changed';
    /** Installation aus dem Git oder vor 4.4.3 */
    public const STATE_NO_LIST = 'no_list';
    /** Liste gehört zu einer anderen Version als der Code */
    public const STATE_VERSION = 'version';
    /** Die Liste selbst weicht vom veröffentlichten Wert ab */
    public const STATE_LIST = 'list_mismatch';

    public const KINDS = ['changed', 'missing', 'unexpected', 'uploads'];
    public const MAX_ITEMS = 200;

    /** Löscht der Installer selbst oder entfernen Betreiber bewusst */
    private const OPTIONAL = ['install.php', 'LICENSE', 'THIRD-PARTY-NOTICES.md'];
    private const EXECUTABLE = '/\.(?:php\d?|phtml|pht|phar|phps|inc|cgi|pl|py|rb|sh|asp|aspx|jsp|so)$/i';
    private const CORE_DIRS = ['admin', 'assets', 'core', 'includes', 'install', 'lang', 'licenses', 'member', 'views'];
    /** Anweisungen, mit denen eine `.htaccess` im Upload-Ordner Dateien ausführbar macht */
    private const HTACCESS_EXECUTES = '/^\s*(?:(?:Add|Set)Handler\s+(?!none\b|default-handler\b)|(?:AddType|ForceType)\s+\S*(?:php|cgi|server-parsed)|php_(?:value|admin)|php_flag\s+(?!engine\s+(?:off|0)\b)|Action\s|Options\b.*(?:ExecCGI|(?<!-)Includes))/mi';

    private static ?self $instance = null;
    private readonly string $root;
    private readonly string $uploads;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(?string $root = null, ?string $uploads = null, private readonly ?string $version = null)
    {
        $this->root = rtrim($root ?? (string) ABSPATH, '/\\') . '/';
        $this->uploads = rtrim($uploads ?? (defined('UPLOAD_PATH') ? (string) constant('UPLOAD_PATH') : $this->root . 'uploads'), '/\\') . '/';
    }

    /**
     * Prüft, ohne etwas zu speichern.
     *
     * @param array<string, string> $accepted übernommene Änderungen: Pfad => Prüfsumme (`-` für gelöscht)
     * @return array{state: string, version: string, files: int, counts: array<string, int>, items: array<string, list<string>>, separate: list<string>, truncated: bool}
     */
    public function scan(array $accepted = []): array
    {
        $result = ['state' => self::STATE_OK, 'version' => '', 'files' => 0, 'counts' => array_fill_keys(self::KINDS, 0), 'items' => array_fill_keys(self::KINDS, []), 'separate' => [], 'truncated' => false];
        $list = $this->readList();
        if ($list === null) {
            return ['state' => self::STATE_NO_LIST] + $result;
        }
        $result['version'] = $list['version'];
        if ($list['version'] !== ($this->version ?? Version::CURRENT)) {
            return ['state' => self::STATE_VERSION] + $result;
        }
        $files = $list['files'];
        $separate = $this->separateExtensions($files, $list['extensions']);
        $result['separate'] = array_keys($separate);
        $add = static function (string $kind, string $path) use (&$result): void {
            $result['counts'][$kind]++;
            if (count($result['items'][$kind]) < self::MAX_ITEMS) {
                $result['items'][$kind][] = $path;
            } else {
                $result['truncated'] = true;
            }
        };

        foreach ($files as $path => $expected) {
            if (isset($separate[self::extensionOf($path)])) {
                continue;
            }
            $result['files']++;
            $hash = is_file($this->root . $path) ? (string) @hash_file('sha256', $this->root . $path) : null;
            if ($hash === $expected || ($hash === null && (in_array($path, self::OPTIONAL, true) || str_starts_with($path, 'install/')))) {
                continue;
            }
            if (($accepted[$path] ?? null) === ($hash ?? '-')) {
                continue;
            }
            $add($hash === null ? 'missing' : 'changed', $path);
        }
        foreach ($this->foreignExecutables($files) as $path) {
            if (($accepted[$path] ?? null) !== self::fingerprint($this->root . $path)) {
                $add('unexpected', $path);
            }
        }
        foreach ($this->uploadedExecutables() as $path) {
            if (($accepted['uploads/' . $path] ?? null) !== self::fingerprint($this->uploads . $path)) {
                $add('uploads', 'uploads/' . $path);
            }
        }
        if (array_sum($result['counts']) > 0) {
            $result['state'] = self::STATE_CHANGED;
        }

        return $result;
    }

    /**
     * Prüft, speichert das Ergebnis und meldet Abweichungen als Alarm. Mit `$online` auch die Liste selbst; eine als gefälscht
     * erkannte Liste gilt so lange, bis sie sich ändert, auch bei den täglichen Läufen ohne Netz.
     *
     * @param (\Closure(string): array{success: bool, status: int, body: string})|null $fetch
     * @return array<string, mixed> Ergebnis von {@see scan()} mit `checked_at` und bei `$online` `list` von {@see verifyList()}
     */
    public function run(bool $online = false, ?\Closure $fetch = null): array
    {
        $result = $this->scan($this->accepted()) + ['checked_at' => time()];
        $listHash = (string) @hash_file('sha256', $this->root . self::LIST_FILE);
        if (in_array($result['state'], [self::STATE_OK, self::STATE_CHANGED], true)) {
            $list = $online ? $this->verifyList($fetch) : 'unavailable';
            if ($list === 'mismatch' || ($list === 'unavailable' && ($this->lastResult()['bad_list'] ?? '') === $listHash)) {
                $list = 'mismatch';
                $result['state'] = self::STATE_LIST;
                $result['bad_list'] = $listHash;
            }
            if ($online) {
                $result['list'] = $list;
            }
        }
        $this->store(self::OPTION_RESULT, $result);
        try {
            $alerts = AlertService::instance();
            if ($alerts->available()) {
                if ($result['state'] === self::STATE_LIST) {
                    $alerts->raise(new Alert(self::ALERT_KEY, 'security', 'critical', 'Prüfsummenliste des CMS verändert', 'Die Liste, gegen die das CMS seine Dateien prüft, weicht vom veröffentlichten Release ab. Bitte die Dateien von außen prüfen.', $result['counts']));
                } elseif ($result['state'] === self::STATE_CHANGED) {
                    $count = $result['counts'];
                    $alerts->raise(new Alert(self::ALERT_KEY, 'security', $count['unexpected'] + $count['uploads'] > 0 ? 'critical' : 'error', 'Dateien des CMS weichen vom Release ab',
                        sprintf('Geändert: %d, fehlend: %d, fremde ausführbare Dateien im Code: %d, im Upload-Ordner: %d. Details im Sicherheits-Audit.', $count['changed'], $count['missing'], $count['unexpected'], $count['uploads']),
                        $count));
                } elseif ($result['state'] === self::STATE_OK) {
                    $alerts->resolve(self::ALERT_KEY, 'Alle Dateien entsprechen dem Release oder einer übernommenen Änderung.');
                }
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('security')->warning('File integrity alert failed.', ['exception' => $e::class]);
        }

        return $result;
    }

    /** @return array<string, mixed>|null letztes gespeichertes Ergebnis */
    public function lastResult(): ?array
    {
        $result = $this->load(self::OPTION_RESULT);

        return isset($result['state'], $result['counts'], $result['items'], $result['checked_at']) ? $result : null;
    }

    /**
     * Übernimmt gemeldete Abweichungen als gewollt. Nur Pfade aus dem letzten Ergebnis, mit ihrem jetzigen Inhalt.
     *
     * @param list<string> $paths
     * @return int übernommene Dateien
     */
    public function accept(array $paths): int
    {
        $reported = array_merge(...array_values(array_map('array_values', (array) ($this->lastResult()['items'] ?? [])) ?: [[]]));
        $accepted = $this->accepted();
        $done = [];
        foreach (array_intersect(array_unique($paths), $reported) as $path) {
            $file = str_starts_with($path, 'uploads/') ? $this->uploads . substr($path, 8) : $this->root . $path;
            $accepted[$path] = self::fingerprint($file);
            $done[] = $path;
        }
        if ($done === []) {
            return 0;
        }
        $this->store(self::OPTION_ACCEPTED, $accepted);
        AuditLogger::instance()->log(AuditLogger::CAT_SECURITY, 'file_integrity_accepted', 'Dateiprüfung: Abweichungen übernommen', 'system', null, ['count' => count($done), 'files' => array_slice($done, 0, 50)], 'warning');
        $this->run();

        return count($done);
    }

    public function resetAccepted(): void
    {
        $this->store(self::OPTION_ACCEPTED, []);
        AuditLogger::instance()->log(AuditLogger::CAT_SECURITY, 'file_integrity_reset', 'Dateiprüfung: übernommene Abweichungen zurückgesetzt', 'system', null, [], 'warning');
        $this->run();
    }

    /** @return array<string, string> */
    public function accepted(): array
    {
        return array_filter($this->load(self::OPTION_ACCEPTED), static fn (mixed $hash, int|string $path): bool => is_string($hash) && is_string($path), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Vergleicht die Liste selbst mit dem veröffentlichten Wert dieser Version.
     *
     * @param (\Closure(string): array{success: bool, status: int, body: string})|null $fetch
     * @return 'match'|'mismatch'|'unavailable'|'no_list'
     */
    public function verifyList(?\Closure $fetch = null): string
    {
        $file = $this->root . self::LIST_FILE;
        $list = $this->readList();
        if ($list === null) {
            return 'no_list';
        }
        $url = preg_replace('#/[^/]*$#', '', MarketplaceEndpoints::coreUpdateUrl()) . '/checksums/' . $list['version'] . '.txt';
        $fetch ??= static fn (string $url): array => Client::getInstance()->get($url, ['timeout' => 8, 'connectTimeout' => 4, 'maxBytes' => 512, 'userAgent' => '365CMS']);
        $response = $fetch($url);
        $published = strtolower(trim((string) ($response['body'] ?? '')));
        if (empty($response['success']) || (int) $response['status'] !== 200 || preg_match('/^[a-f0-9]{64}\z/', $published) !== 1) {
            return 'unavailable';
        }

        return hash_equals($published, (string) hash_file('sha256', $file)) ? 'match' : 'mismatch';
    }

    /** Prüfsumme einer Datei, Ziel einer Verknüpfung auf einen Ordner oder `-`, wenn nichts da ist */
    private static function fingerprint(string $file): string
    {
        return match (true) {
            is_link($file) && !is_file($file) => 'link:' . (string) @readlink($file),
            is_file($file) => (string) @hash_file('sha256', $file),
            default => '-',
        };
    }

    /** @return array{version: string, files: array<string, string>, extensions: array<string, string>}|null */
    private function readList(): ?array
    {
        $file = $this->root . self::LIST_FILE;
        $content = is_file($file) ? (string) @file_get_contents($file) : '';
        if (preg_match('/^# 365CMS (\d+\.\d+\.\d+)$/m', $content, $m) !== 1) {
            return null;
        }
        $files = [];
        $extensions = [];
        foreach (explode("\n", $content) as $line) {
            if (preg_match('#^\# ((?:plugins|themes)/[a-z0-9_-]+) (\S+)$#', $line, $row) === 1) {
                $extensions[$row[1]] = $row[2];
            }
            if (preg_match('/^([a-f0-9]{64})  (.+)$/', $line, $row) === 1 && !str_contains($row[2], '..') && $row[2][0] !== '/') {
                $files[$row[2]] = $row[1];
            }
        }

        return $files !== [] ? ['version' => $m[1], 'files' => $files, 'extensions' => $extensions] : null;
    }

    /** `plugins/<slug>` oder `themes/<slug>`, sonst leer. */
    private static function extensionOf(string $path): string
    {
        $parts = explode('/', $path, 3);

        return count($parts) === 3 && in_array($parts[0], ['plugins', 'themes'], true) ? $parts[0] . '/' . $parts[1] : '';
    }

    /**
     * Mitgelieferte Plugins und Themes, die gelöscht oder in anderer Fassung installiert sind: Ihre Versionsangabe
     * (`update.json`) nennt eine andere Version als die Liste. Sonst bleibt eine geänderte `update.json` eine Abweichung.
     *
     * @param array<string, string> $files
     * @param array<string, string> $versions
     * @return array<string, true>
     */
    private function separateExtensions(array $files, array $versions): array
    {
        $separate = [];
        foreach (array_keys($files) as $path) {
            $extension = self::extensionOf($path);
            if ($extension === '' || $path !== $extension . '/update.json') {
                continue;
            }
            if (!is_dir($this->root . $extension)) {
                $separate[$extension] = true;
                continue;
            }
            $installed = Json::decodeArray((string) @file_get_contents($this->root . $path), [])['version'] ?? null;
            if (isset($versions[$extension]) && is_string($installed) && preg_match('/^\d+(?:\.\d+)+/', $installed) === 1 && $installed !== $versions[$extension]) {
                $separate[$extension] = true;
            }
        }

        return $separate;
    }

    /**
     * @param array<string, string> $files
     * @return list<string>
     */
    private function foreignExecutables(array $files): array
    {
        $found = [];
        foreach (scandir($this->root) ?: [] as $entry) {
            if (is_file($this->root . $entry) && !isset($files[$entry]) && $entry !== 'config.php' && ($entry === '.user.ini' || preg_match(self::EXECUTABLE, $entry) === 1)) {
                $found[] = $entry;
            }
        }
        foreach (self::CORE_DIRS as $dir) {
            foreach (self::walk($this->root . $dir) as $file) {
                $path = $dir . '/' . $file;
                if (!isset($files[$path]) && (preg_match(self::EXECUTABLE, $path) === 1 || in_array(basename($path), ['.htaccess', '.user.ini'], true) || is_link($this->root . $path))) {
                    $found[] = $path;
                }
            }
        }
        sort($found, SORT_STRING);

        return $found;
    }

    /** @return list<string> */
    private function uploadedExecutables(): array
    {
        $found = [];
        foreach (self::walk($this->uploads) as $path) {
            $name = basename($path);
            if (preg_match(self::EXECUTABLE, $path) === 1 || $name === '.user.ini' || (is_link($this->uploads . $path) && !is_file($this->uploads . $path))
                || ($name === '.htaccess' && preg_match(self::HTACCESS_EXECUTES, (string) @file_get_contents($this->uploads . $path)) === 1)) {
                $found[] = $path;
            }
        }
        sort($found, SORT_STRING);

        return $found;
    }

    /** @return \Generator<string> Dateien und Verknüpfungen auf Ordner relativ zum Ordner; Verknüpfungen folgt der Durchlauf nicht */
    private static function walk(string $dir): \Generator
    {
        $dir = rtrim($dir, '/\\');
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($iterator as $file) {
            if ($file->isFile() || $file->isLink()) {
                yield str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            }
        }
    }

    /** @return array<string, mixed> */
    private function load(string $option): array
    {
        try {
            $db = Database::instance();
            $value = $db->get_var("SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = ? LIMIT 1", [$option]);
        } catch (\Throwable) {
            return [];
        }

        return is_string($value) && $value !== '' ? Json::decodeArray($value, []) : [];
    }

    /** @param array<string, mixed> $value */
    private function store(string $option, array $value): void
    {
        $db = Database::instance();
        $db->execute(
            "INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            [$option, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]
        );
    }
}
