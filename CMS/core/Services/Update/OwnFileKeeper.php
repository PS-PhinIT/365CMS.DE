<?php
/**
 * Eigene Dateien bei Updates bewahren (4.5.1).
 *
 * Ein Core-Update ersetzt ganze Ordner (admin/, assets/, mitgelieferte Plugins und Themes …). Der alte Stand liegt danach im
 * Rollback-Container und wird gelöscht. Vorher sucht diese Klasse darin alles, was nicht unverändert aus dem Paket der
 * installierten Version stammt, und verschiebt es nach {@see DIRECTORY}. Maßstab ist die Prüfsummenliste der alten Version
 * (`core/checksums.sha256`, ab 4.4.3). Fehlt sie, gilt jede Datei als möglicherweise eigen, die nicht gleich im neuen Stand liegt.
 *
 * Nichts davon kommt zurück in den Core-Ordner: Dort kann auch eingeschleuster Code gelegen haben. Der Ordner ist gesperrt, hat
 * einen nicht erratbaren Namen, und Skripte sowie `.htaccess` und `.user.ini` tragen die Endung {@see LOCKED_SUFFIX}.
 * Aufbewahrung: unbegrenzt. Das CMS löscht hier nichts; die Update-Seite zeigt die Ordner und rät ab {@see REVIEW_DAYS} Tagen
 * zum Aufräumen.
 *
 * Bewusst ohne andere Klassen des Cores: `update-recover.php` lädt diese Datei einzeln, ohne Autoloader und Datenbank.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Update;

if (!defined('ABSPATH')) {
    exit;
}

final class OwnFileKeeper
{
    /** Ablage relativ zum CMS-Verzeichnis; `backups/` tauscht kein Update aus. */
    public const DIRECTORY = 'backups/update-dateien';
    public const MANIFEST = 'inhalt.json';
    public const LOCKED_SUFFIX = '.gesichert';
    public const REVIEW_DAYS = 90;
    /** Früher ausgelieferte Einträge im CMS-Verzeichnis. Ein Update entfernt sie nur mit Beleg, siehe {@see isLegacyEntry()}. */
    public const LEGACY_ENTRIES = ['update.json', 'vendor'];
    /** `vendor/` war in allen Paketen von 4.2.0 bis 4.3.3 gleich: 326 Dateien, SHA-256 über die nach Pfad sortierte Liste `<sha256>  <pfad>`. */
    private const LEGACY_VENDOR_FILES = 326;
    private const LEGACY_VENDOR_SHA256 = 'f5ae63a6b39fd6cdd20078b47db1b081a03c643319623046cdae4b30290ce9c9';
    private const CHECKSUMS = 'core/checksums.sha256';
    private const FOLDER_PATTERN = '/^\d{4}-\d{2}-\d{2}_\d{6}_[A-Za-z0-9._-]{1,80}_[0-9a-f]{16}\z/';
    private const EXECUTABLE = '/(?:^\.(?:htaccess|user\.ini)|\.(?:php\d?|phtml|pht|phar|phps|inc|cgi|pl|py|rb|sh|asp|aspx|jsp|so))$/i';
    private const GUARD = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Order Deny,Allow\n    Deny from all\n</IfModule>\n";

    private function __construct()
    {
    }

    /**
     * Prüfsummen der ausgelieferten Dateien unter `$root`; leer, wenn die Liste fehlt oder ungültig ist.
     *
     * @return array<string, string> Pfad ab CMS-Verzeichnis => SHA-256
     */
    public static function readList(string $root): array
    {
        $file = rtrim($root, '/\\') . '/' . self::CHECKSUMS;
        $content = is_file($file) && !is_link($file) ? (string) @file_get_contents($file) : '';
        if (preg_match('/^# 365CMS \d+\.\d+\.\d+$/m', $content) !== 1) {
            return [];
        }
        preg_match_all('/^([a-f0-9]{64})  (.+)$/m', $content, $rows);

        return array_combine($rows[2], $rows[1]);
    }

    /** Stammt ein früher ausgelieferter Eintrag nachweislich vom Core? Ohne Beleg: nein. */
    public static function isLegacyEntry(string $path): bool
    {
        if (is_link($path)) {
            return false;
        }
        if (basename($path) === 'update.json' && is_file($path)) {
            $manifest = json_decode((string) @file_get_contents($path, false, null, 0, 262144), true);

            return is_array($manifest) && ($manifest['slug'] ?? '') === '365cms-core' && ($manifest['type'] ?? '') === 'core';
        }
        if (basename($path) !== 'vendor' || !is_dir($path)) {
            return false;
        }
        $files = [];
        try {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $item) {
                if ($item->isLink() || count($files) >= self::LEGACY_VENDOR_FILES) {
                    return false;
                }
                $files[] = str_replace('\\', '/', substr($item->getPathname(), strlen($path) + 1));
            }
        } catch (\UnexpectedValueException) {
            return false;
        }
        if (count($files) !== self::LEGACY_VENDOR_FILES) {
            return false;
        }
        sort($files, SORT_STRING);
        $list = '';
        foreach ($files as $file) {
            $list .= hash_file('sha256', $path . '/' . $file) . '  ' . $file . "\n";
        }

        return hash('sha256', $list) === self::LEGACY_VENDOR_SHA256;
    }

    /**
     * Sucht im alten Stand alles, was nicht unverändert ausgeliefert wurde. Was gleich im neuen Stand liegt, geht nicht verloren
     * und zählt nicht mit. Verknüpfungen werden nicht verfolgt, sondern selbst gemeldet.
     *
     * @param array<string, string> $list Ergebnis von {@see readList()}
     * @param string $prefix Lage von `$oldRoot` im CMS-Verzeichnis, z. B. `plugins/beispiel/`
     * @return array{own: list<string>, changed: list<string>} Pfade relativ zu `$oldRoot`; changed = ausgeliefert, aber geändert
     *         (ohne Liste: im neuen Stand mit anderem Inhalt vorhanden)
     */
    public static function collect(string $oldRoot, string $newRoot, array $list, string $prefix = ''): array
    {
        $oldRoot = rtrim($oldRoot, '/\\');
        $newRoot = rtrim($newRoot, '/\\');
        $found = ['own' => [], 'changed' => []];
        if (!is_dir($oldRoot)) {
            return $found;
        }
        $legacy = array_filter($prefix === '' ? self::LEGACY_ENTRIES : [], static fn (string $entry): bool => self::isLegacyEntry($oldRoot . '/' . $entry));
        // Ohne CATCH_GET_CHILD: Ein nicht lesbarer Ordner bricht ab, und der Aufrufer behält den ganzen alten Stand.
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($oldRoot, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            $file = $item->getPathname();
            $path = str_replace('\\', '/', substr($file, strlen($oldRoot) + 1));
            // Die Liste selbst steht nicht in der Liste; eine angepasste .htaccess im CMS-Root sichert der Updater meist als .htaccess.bak-*.
            if ($prefix === '' && ($path === self::CHECKSUMS || ($path === '.htaccess' && self::hasHtaccessBackup($file, $newRoot)) || in_array(explode('/', $path, 2)[0], $legacy, true))) {
                continue;
            }
            $shipped = $list[$prefix . $path] ?? null;
            $new = $newRoot . '/' . $path;
            // Nur echte Dateien lesen: Eine Pipe hielte das Update an.
            if (!is_link($file) && is_file($file)) {
                if ($shipped !== null && hash_equals($shipped, (string) hash_file('sha256', $file))) {
                    continue;
                }
                if (is_file($new) && !is_link($new) && filesize($new) === filesize($file) && hash_file('sha256', $new) === hash_file('sha256', $file)) {
                    continue;
                }
            }
            $found[$shipped !== null || ($list === [] && is_file($new)) ? 'changed' : 'own'][] = $path;
        }
        sort($found['own'], SORT_STRING);
        sort($found['changed'], SORT_STRING);

        return $found;
    }

    /**
     * Verschiebt die gefundenen Dateien in einen neuen Ordner unter {@see DIRECTORY}. Scheitert eine Datei, folgt eine Ausnahme;
     * schon verschobene liegen dann im neuen Ordner, der Rest unverändert an seinem Platz.
     *
     * @param array{own: list<string>, changed: list<string>} $found Ergebnis von {@see collect()}
     * @param array<string, scalar> $meta Angaben für das Verzeichnis (`label`, `from_version`, `to_version`, `list`)
     * @return array<string, mixed>|null Eintrag wie in {@see folders()}; null, wenn nichts zu sichern war
     */
    public static function store(string $cmsRoot, string $sourceRoot, array $found, string $prefix = '', array $meta = []): ?array
    {
        if ($found['own'] === [] && $found['changed'] === []) {
            return null;
        }
        $label = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($meta['label'] ?? 'update')), '-.');
        $name = date('Y-m-d_His') . '_' . substr($label !== '' ? $label : 'update', 0, 80) . '_' . bin2hex(random_bytes(8));
        $folder = self::prepareDirectory($cmsRoot) . '/' . $name;
        if (!mkdir($folder, 0750)) {
            throw new \RuntimeException('Ordner für eigene Dateien konnte nicht angelegt werden: ' . self::DIRECTORY . '/' . $name);
        }

        $bytes = 0;
        foreach (array_merge($found['own'], $found['changed']) as $path) {
            $source = rtrim($sourceRoot, '/\\') . '/' . $path;
            $bytes += is_link($source) ? 0 : (int) @filesize($source);
        }
        $entry = [
            'format' => 1,
            'created_at' => time(),
            'bytes' => $bytes,
            'own' => array_map(static fn (string $path): string => $prefix . $path, $found['own']),
            'changed' => array_map(static fn (string $path): string => $prefix . $path, $found['changed']),
        ] + $meta;
        // Zuerst das Verzeichnis: Bricht der Lauf beim Verschieben ab, ist der Ordner trotzdem erklärt.
        @file_put_contents($folder . '/' . self::MANIFEST, (string) json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        @file_put_contents($folder . '/LIESMICH.txt', "Dateien, die nicht zum Paket von 365CMS gehören oder geändert waren. Ein Update hat ihre Ordner ersetzt.\n\n"
            . "eigene/     lagen zusätzlich in den ersetzten Ordnern\n"
            . "geaendert/  stammen vom CMS, hatten aber einen anderen Inhalt\n\n"
            . 'Skripte, .htaccess und .user.ini haben die Endung ' . self::LOCKED_SUFFIX . ", damit sie hier niemand aufrufen kann.\n"
            . "Prüfe sie, bevor Du sie zurückkopierst: Auch eingeschleuster Code landet hier.\n"
            . "Eigene Dateien gehören nach uploads/ oder in einen eigenen Ordner im CMS-Verzeichnis; dort bleiben sie bei Updates stehen.\n"
            . "Das CMS löscht diesen Ordner nicht. Brauchst Du ihn nicht mehr, lösche ihn per FTP.\n");

        foreach (['own' => 'eigene', 'changed' => 'geaendert'] as $kind => $directory) {
            foreach ($found[$kind] as $path) {
                $source = rtrim($sourceRoot, '/\\') . '/' . $path;
                $base = $folder . '/' . $directory . '/' . $prefix . $path . (preg_match(self::EXECUTABLE, basename($path)) === 1 ? self::LOCKED_SUFFIX : '');
                $target = $base;
                for ($i = 2; file_exists($target) || is_link($target); $i++) {
                    $target = $base . '-' . $i;
                }
                if ((!is_dir(dirname($target)) && !mkdir(dirname($target), 0750, true)) || !self::move($source, $target)) {
                    throw new \RuntimeException('Eigene Datei konnte nicht gesichert werden: ' . $prefix . $path);
                }
            }
        }

        return self::describeFolder($name, $entry);
    }

    /**
     * Vorhandene Sicherungen, neueste zuerst.
     *
     * @return list<array{name: string, path: string, created_at: int, label: string, from_version: string, to_version: string, own: list<string>, changed: list<string>, bytes: int, list: bool, review: bool}>
     */
    public static function folders(string $cmsRoot): array
    {
        $root = rtrim($cmsRoot, '/\\') . '/' . self::DIRECTORY;
        $folders = [];
        foreach (is_dir($root) ? (scandir($root, SCANDIR_SORT_DESCENDING) ?: []) : [] as $name) {
            if (preg_match(self::FOLDER_PATTERN, $name) !== 1 || !is_dir($root . '/' . $name)) {
                continue;
            }
            $entry = json_decode((string) @file_get_contents($root . '/' . $name . '/' . self::MANIFEST), true);
            $folders[] = self::describeFolder($name, is_array($entry) ? $entry : ['created_at' => (int) @filemtime($root . '/' . $name)]);
        }

        return $folders;
    }

    /** Satz für Meldung und Protokoll, z. B. „3 eigene und 1 geänderte Datei aus ersetzten Ordnern liegen jetzt in backups/…“. */
    public static function describe(array $folder): string
    {
        $own = count($folder['own']);
        $changed = count($folder['changed']);
        $total = $own + $changed;
        $files = $total === 1 ? 'Datei' : 'Dateien';
        $verb = $total === 1 ? 'liegt' : 'liegen';
        if (!$folder['list']) {
            return 'Für den alten Stand gab es keine Dateiliste. Zur Sicherheit ' . $verb . ' ' . $total . ' ' . $files . ' daraus in ' . $folder['path'] . '.';
        }
        $parts = array_filter([$own > 0 ? $own . ' eigene' : '', $changed > 0 ? $changed . ' geänderte' : '']);

        return implode(' und ', $parts) . ' ' . $files . ' aus ersetzten Ordnern ' . $verb . ' jetzt in ' . $folder['path'] . '.';
    }

    private static function hasHtaccessBackup(string $file, string $cmsRoot): bool
    {
        foreach (is_link($file) ? [] : (glob($cmsRoot . '/.htaccess.bak-*') ?: []) as $backup) {
            if (@file_get_contents($backup) === @file_get_contents($file)) {
                return true;
            }
        }

        return false;
    }

    /** Wie rename(). Liegt die Ablage in einem anderen Dateisystem, kopierte rename() statt einer Verknüpfung deren Ziel. */
    private static function move(string $source, string $target): bool
    {
        if (is_link($source) && (lstat($source)['dev'] ?? null) !== (stat(dirname($target))['dev'] ?? null)) {
            return symlink((string) readlink($source), $target) && unlink($source);
        }

        return rename($source, $target);
    }

    /** Legt die gesperrte Ablage an und liefert ihren Pfad. */
    private static function prepareDirectory(string $cmsRoot): string
    {
        $directory = rtrim($cmsRoot, '/\\') . '/' . self::DIRECTORY;
        if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory))) {
            throw new \RuntimeException('Ablage für eigene Dateien konnte nicht angelegt werden: ' . self::DIRECTORY);
        }
        // Jedes Mal prüfen: Ohne die Sperre wären die Dateien auf Apache abrufbar. Eine gültige nicht neu schreiben, das leerte sie auf
        // einem vollen Datenträger.
        $guard = $directory . '/.htaccess';
        if (@file_get_contents($guard) !== self::GUARD && @file_put_contents($guard, self::GUARD) !== strlen(self::GUARD)) {
            throw new \RuntimeException('Sperrdatei konnte nicht geschrieben werden: ' . self::DIRECTORY . '/.htaccess');
        }
        @file_put_contents($directory . '/index.html', '');

        return $directory;
    }

    /** @param array<string, mixed> $entry */
    private static function describeFolder(string $name, array $entry): array
    {
        $paths = static fn (mixed $list): array => array_values(array_filter(is_array($list) ? $list : [], is_string(...)));
        $createdAt = (int) ($entry['created_at'] ?? 0);

        return [
            'name' => $name,
            'path' => self::DIRECTORY . '/' . $name,
            'created_at' => $createdAt,
            'label' => (string) ($entry['label'] ?? ''),
            'from_version' => (string) ($entry['from_version'] ?? ''),
            'to_version' => (string) ($entry['to_version'] ?? ''),
            'own' => $paths($entry['own'] ?? null),
            'changed' => $paths($entry['changed'] ?? null),
            'bytes' => (int) ($entry['bytes'] ?? 0),
            'list' => (bool) ($entry['list'] ?? true),
            'review' => $createdAt > 0 && $createdAt < time() - self::REVIEW_DAYS * 86400,
        ];
    }
}
