<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Ops\RunResult;
use CMS\PluginGuard;
use CMS\PluginManager;

if (!defined('ABSPATH')) {
    exit;
}

/** `plugin:list` (4.4.3, V50-56): eingeschaltete Plugins mit Pause und letztem Absturz. Zeiten in UTC. */
final class PluginListCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Eingeschaltete Plugins mit Pause und letztem Absturz auflisten';
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $paused = PluginGuard::paused();
        $list = [];
        foreach (PluginManager::instance()->getActivePlugins() as $slug) {
            $incident = PluginGuard::incidents($slug)[0] ?? null;
            $list[] = [
                'plugin' => $slug,
                'paused' => isset($paused[$slug]),
                'paused_since' => isset($paused[$slug]) ? gmdate('Y-m-d H:i:s', (int) ($paused[$slug]['since'] ?? 0)) : null,
                'reason' => $paused[$slug]['scope'] ?? null,
                'last_crash' => $incident !== null ? gmdate('Y-m-d H:i:s', (int) ($incident['time'] ?? 0)) : null,
                'last_error' => $incident !== null ? (string) ($incident['message'] ?? '') : null,
            ];
            $output->line($slug . (isset($paused[$slug]) ? '  pausiert (' . (string) ($paused[$slug]['scope'] ?? '') . ')' : '  aktiv')
                . ($incident !== null ? '  letzter Absturz: ' . (string) ($incident['message'] ?? '') : ''));
        }
        $count = count(array_filter($list, static fn (array $row): bool => $row['paused']));

        return RunResult::ok(count($list) . ' Plugin(s) eingeschaltet, ' . $count . ' pausiert.', ['count' => count($list), 'paused' => $count, 'plugins' => $list]);
    }
}
