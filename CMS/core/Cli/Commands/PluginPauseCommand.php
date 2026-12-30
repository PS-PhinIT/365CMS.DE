<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\UsageException;
use CMS\Ops\RunResult;
use CMS\PluginGuard;
use CMS\PluginManager;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `plugin:pause` und `plugin:resume` (4.4.3, V50-56): wie *Pausieren* und *Fortsetzen* unter Plugins. Mit `--no-plugins`
 * auch dann, wenn ein Plugin die Konsole am Start hindert.
 */
final class PluginPauseCommand extends AbstractCommand
{
    public function __construct(private readonly bool $pause)
    {
    }

    public function description(): string
    {
        return $this->pause ? 'Plugin pausieren (bleibt eingeschaltet, wird nicht geladen)' : 'Pause eines Plugins aufheben';
    }

    public function arguments(): array
    {
        return ['plugin' => ['required' => true, 'description' => 'Kurzname des Plugins (plugin:list)']];
    }

    public function writes(): bool
    {
        return true;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $slug = strtolower(trim((string) $input->argument(0, '')));
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,99}\z/', $slug) !== 1) {
            throw new UsageException('invalid_value', 'Ungültiger Kurzname. Plugins zeigt plugin:list.');
        }
        // Die gespeicherte Liste, nicht die geladene: Mit --no-plugins ist keines geladen.
        if (!in_array($slug, PluginManager::instance()->getActivePlugins(), true)) {
            return RunResult::failure(RunResult::ERROR, 'not_found', 'Plugin ' . $slug . ' ist nicht eingeschaltet.', ['plugin' => $slug]);
        }
        $isPaused = isset(PluginGuard::paused()[$slug]);
        if ($isPaused === $this->pause) {
            return RunResult::ok('Plugin ' . $slug . ($isPaused ? ' ist schon pausiert.' : ' ist nicht pausiert.'), ['plugin' => $slug, 'changed' => false]);
        }
        $done = $this->pause ? PluginGuard::pause($slug) : PluginGuard::resume($slug, 'cli');

        return $done
            ? RunResult::ok($this->pause ? 'Plugin ' . $slug . ' pausiert.' : 'Pause von ' . $slug . ' aufgehoben.', ['plugin' => $slug, 'changed' => true])
            : RunResult::failure(RunResult::ERROR, 'write_failed', 'Die Änderung konnte nicht gespeichert werden.', ['plugin' => $slug]);
    }
}
