<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\Services\Security\EmergencyAccessService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `plugin:emergency-link` (4.4.3, V50-56): Einmal-Link in den abgesicherten Modus, falls keine Mail ankommt. Der Link steht nur
 * in der Ausgabe, nicht im Audit. Er meldet niemanden an.
 */
final class PluginEmergencyLinkCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Einmal-Link in den abgesicherten Modus (ohne Plugins) erzeugen';
    }

    public function writes(): bool
    {
        return true;
    }

    public function auditCategory(): string
    {
        return 'security';
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $link = EmergencyAccessService::getInstance()->createLink('cli');
        // Die Ergebniszeile läuft durch den Redactor und verlöre das Token; deshalb hier direkt.
        if ($output->isJson()) {
            $output->notice($link);
        } else {
            $output->line($link);
        }

        return RunResult::ok('Der Link gilt ' . (int) (EmergencyAccessService::TOKEN_TTL / 3600) . ' Stunden und nur einmal.', ['valid_seconds' => EmergencyAccessService::TOKEN_TTL]);
    }
}
