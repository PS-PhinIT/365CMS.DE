<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\OpcacheResetRequest;
use CMS\Ops\RunResult;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `cache:opcache-reset` (4.3.0): Die Konsole hat einen eigenen OPcache; `opcache_reset()` hier leerte nicht den von
 * PHP-FPM oder mod_php. Der Befehl hinterlegt deshalb eine Marke, die der nächste Web-Request einlöst (`Bootstrap`).
 * Audit 4.3 OPS-06 (4.3.2): Der Web-Request hält das Ergebnis fest (`status`: `opcache_reset_last`); der Befehl löscht
 * vorher ein altes Ergebnis. Ein symbolischer Link an der Stelle der Marke wird nicht beschrieben (`marker_unwritable`).
 */
final class OpcacheResetCommand extends AbstractCommand
{
    public const MARKER = OpcacheResetRequest::MARKER;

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
        if (!OpcacheResetRequest::request()) {
            return RunResult::failure(RunResult::ERROR, 'marker_unwritable', 'Die Marke ließ sich im Sperrverzeichnis nicht anlegen.');
        }

        return RunResult::ok('Der nächste Web-Aufruf leert den OPcache.', ['pending' => true]);
    }
}
