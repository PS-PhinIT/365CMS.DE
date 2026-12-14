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

/** `diagnose` (4.3.0): redigierter Diagnosebericht wie *Systeminfo → Diagnosebericht exportieren*, als JSON. */
final class DiagnoseCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Redigierter Diagnosebericht (JSON)';
    }

    public function options(): array
    {
        return ['output' => ['value' => true, 'description' => 'in diese Datei schreiben (darf noch nicht existieren); sonst auf STDOUT']];
    }

    public function execute(Input $input, Output $output): RunResult
    {
        require_once ABSPATH . 'admin/modules/system/SystemInfoModule.php';
        $report = (new \SystemInfoModule())->buildDiagnosticReportPayload();
        $file = $input->option('output');
        if ($file === null) {
            return RunResult::ok('', $report);
        }
        if ($file === '' || file_exists($file)) {
            throw new UsageException('invalid_value', '--output: Die Datei existiert bereits oder der Name fehlt.');
        }
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $handle = @fopen($file, 'x');
        if ($handle === false || !is_string($json) || fwrite($handle, $json . PHP_EOL) === false) {
            return RunResult::failure(RunResult::ERROR, 'output_unwritable', 'Der Bericht ließ sich nicht schreiben.');
        }
        fclose($handle);
        @chmod($file, 0600);

        return RunResult::ok('Diagnosebericht geschrieben.', ['file' => basename($file), 'bytes' => strlen($json) + 1]);
    }
}
