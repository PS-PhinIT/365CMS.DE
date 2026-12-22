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
 * `diagnose` (4.3.0): redigierter Diagnosebericht wie *Systeminfo → Diagnosebericht exportieren*, als JSON. `--output`
 * schreibt seit 4.3.2 nur in eine neue Datei außerhalb des CMS-Verzeichnisses (`output_in_webroot`), mit 0600 ab dem Anlegen.
 */
final class DiagnoseCommand extends AbstractCommand
{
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
        // Audit 4.3 CLI-10: 0600 ab dem Anlegen (umask nur um das fopen); chmod sofort danach, falls eine Default-ACL greift.
        $previousUmask = umask(0077);
        try {
            $handle = @fopen($file, 'x');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            return self::unwritable();
        }
        @chmod($file, 0600);
        // Nachprüfung gegen einen Symlink, der zwischen Prüfung und fopen entstand: die eben angelegte Datei wieder löschen.
        $real = realpath($file);
        if (is_link($file) || $real === false || self::isInsideWebroot($real)) {
            fclose($handle);
            if ($real !== false) {
                @unlink($real);
            }

            return self::unwritable();
        }
        $written = fwrite($handle, $json . PHP_EOL);
        fclose($handle);
        if ($written !== strlen($json) + 1) {
            @unlink($file);

            return self::unwritable();
        }

        return RunResult::ok('Diagnosebericht geschrieben.', ['file' => basename($file), 'bytes' => strlen($json) + 1]);
    }

    private static function unwritable(): RunResult
    {
        return RunResult::failure(RunResult::ERROR, 'output_unwritable', 'Der Bericht ließ sich nicht schreiben.');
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
