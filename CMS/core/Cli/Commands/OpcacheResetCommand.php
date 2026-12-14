<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\JobLock;
use CMS\Ops\RunResult;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `cache:opcache-reset` (4.3.0): Die Konsole hat einen eigenen OPcache; `opcache_reset()` hier leerte nicht den von
 * PHP-FPM oder mod_php. Der Befehl hinterlegt deshalb eine Marke, die der nächste Web-Request einlöst (`Bootstrap`).
 */
final class OpcacheResetCommand extends AbstractCommand
{
    public const MARKER = 'opcache-reset.request';

    public function description(): string
    {
        return 'OPcache des Webservers beim nächsten Web-Aufruf leeren';
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $directory = JobLock::directory();
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $marker = $directory . DIRECTORY_SEPARATOR . self::MARKER;
        if (@file_put_contents($marker, (string) time()) === false) {
            return RunResult::failure(RunResult::ERROR, 'marker_unwritable', 'Die Marke ließ sich im Sperrverzeichnis nicht anlegen.');
        }
        @chmod($marker, 0664);

        return RunResult::ok('Der nächste Web-Aufruf leert den OPcache.', ['pending' => true]);
    }
}
