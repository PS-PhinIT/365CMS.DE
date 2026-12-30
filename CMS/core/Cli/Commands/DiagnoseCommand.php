<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\UsageException;
use CMS\Ops\RunResult;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `diagnose` (4.3.0): redigierter Diagnosebericht wie *Website-Zustand → Systeminfo → Diagnosebericht exportieren*, als JSON. `--output`
 * schreibt seit 4.3.2 nur in eine neue Datei außerhalb des CMS-Verzeichnisses (`output_in_webroot`), mit 0600 ab dem Anlegen.
 */
final class DiagnoseCommand extends AbstractCommand
{
    /** Nur für Tests: läuft zwischen fopen und der Nachprüfung (Tausch des Pfads nachstellen). */
    private static ?\Closure $afterOpen = null;

    /**
     * Nur für Tests: Rückruf zwischen fopen und Nachprüfung setzen (null = keiner).
     *
     * @internal
     */
    public static function useAfterOpenHook(?\Closure $hook): void
    {
        self::$afterOpen = $hook;
    }

    public function description(): string
    {
        return 'Redigierter Diagnosebericht (JSON)';
    }

    public function options(): array
    {
        return ['output' => ['value' => true, 'description' => 'in diese neue Datei außerhalb des CMS-Verzeichnisses schreiben (Rechte 0600); sonst auf STDOUT']];
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $file = $input->option('output');
        if ($file !== null) {
            // Audit 4.3 CLI-10: Ziel vor dem Bericht prüfen. Ein hängender Symlink zählt als vorhanden (fopen 'x' legte sonst
            // sein Ziel an), ein Ziel im CMS-Verzeichnis (auch relativ, über `..` oder Symlinks) wäre per Webserver abrufbar.
            if ($file === '' || file_exists($file) || is_link($file)) {
                throw new UsageException('invalid_value', '--output: Die Datei existiert bereits oder der Name fehlt.');
            }
            $directory = realpath(dirname($file));
            if ($directory === false || !is_dir($directory)) {
                return self::unwritable();
            }
            if (self::isInsideWebroot($directory)) {
                throw new UsageException('output_in_webroot', '--output: Der Bericht darf nicht im CMS-Verzeichnis liegen, sonst ist er womöglich über den Webserver abrufbar. Ein Ziel außerhalb wählen, z. B. im Home-Verzeichnis.');
            }
        }

        require_once ABSPATH . 'admin/modules/system/SystemInfoModule.php';
        $report = (new \SystemInfoModule())->buildDiagnosticReportPayload();
        if ($file === null) {
            return RunResult::ok('', $report);
        }
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) {
            return self::unwritable();
        }
        // Audit 4.3 CLI-10: 0600 ab dem Anlegen (umask nur um das fopen). fopen 'x' (O_CREAT|O_EXCL) folgt keinem Symlink.
        $previousUmask = umask(0077);
        try {
            $handle = @fopen($file, 'x');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            return self::unwritable();
        }
        if (self::$afterOpen !== null) {
            (self::$afterOpen)($file);
        }
        // Audit 4.3 CLI-10 (Nachprüfung): Der Pfad muss noch unsere eben angelegte Datei (dev/ino des Handles) benennen, aufgelöst
        // außerhalb des CMS-Verzeichnisses liegen und darf keine weiteren Rechte als 0600 tragen (z. B. per Default-ACL). Kein
        // chmod über den Pfad: Wurde er zwischen fopen und hier gegen einen Symlink oder eine fremde Datei getauscht, träfe es
        // das fremde Ziel. Gelöscht wird nur unser eigener Inode, ein untergeschobener Link oder eine fremde Datei bleibt.
        $real = realpath($file);
        $stat = fstat($handle);
        $mode = is_array($stat) ? (int) $stat['mode'] : 0777;
        if (!self::pathIsHandle($handle, $file, false) || $real === false || !self::pathIsHandle($handle, $real, true)
            || self::isInsideWebroot($real) || ($mode & 0077) !== 0) {
            self::unlinkIfOwn($handle, $file);
            fclose($handle);

            return self::unwritable();
        }
        $written = fwrite($handle, $json . PHP_EOL);
        if ($written !== strlen($json) + 1) {
            self::unlinkIfOwn($handle, $file);
            fclose($handle);

            return self::unwritable();
        }
        fclose($handle);

        return RunResult::ok('Diagnosebericht geschrieben.', ['file' => basename($file), 'bytes' => strlen($json) + 1]);
    }

    private static function unwritable(): RunResult
    {
        return RunResult::failure(RunResult::ERROR, 'output_unwritable', 'Der Bericht ließ sich nicht schreiben.');
    }

    /**
     * Audit 4.3 CLI-10: Benennt der Pfad denselben Inode wie das offene Handle? `$follow = false` prüft den Pfad selbst
     * (lstat, ein Symlink hat einen eigenen Inode und passt nie), `true` das aufgelöste Ziel (stat).
     *
     * @param resource $handle
     */
    private static function pathIsHandle($handle, string $path, bool $follow): bool
    {
        clearstatcache(true, $path);
        $own = fstat($handle);
        $named = $follow ? @stat($path) : @lstat($path);
        if (!is_array($own) || !is_array($named) || ($own['mode'] & 0170000) !== 0100000) {
            return false;
        }

        return $own['dev'] === $named['dev'] && $own['ino'] === $named['ino'];
    }

    /**
     * Audit 4.3 CLI-10: Den Pfad nur löschen, wenn er unmittelbar davor noch unsere Datei benennt; unlink folgt keinem Symlink.
     *
     * @param resource $handle
     */
    private static function unlinkIfOwn($handle, string $file): void
    {
        if (self::pathIsHandle($handle, $file, false)) {
            @unlink($file);
        }
    }

    /** Liegt der aufgelöste Pfad im CMS-Verzeichnis (ABSPATH, aufgelöst) oder ist er es selbst? */
    private static function isInsideWebroot(string $path): bool
    {
        $comparable = static function (string $value): string {
            $value = rtrim(str_replace('\\', '/', $value), '/') . '/';

            return DIRECTORY_SEPARATOR === '\\' ? strtolower($value) : $value;
        };
        $webroot = realpath((string) ABSPATH) ?: (string) ABSPATH;

        return str_starts_with($comparable($path), $comparable($webroot));
    }
}
