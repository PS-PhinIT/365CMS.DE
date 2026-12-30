<?php
declare(strict_types=1);

namespace CMS\Cli;

use CMS\Ops\Preflight;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Befehle aus Plugins über den Filter `cms_cli_commands` (4.3.0, W2.5).
 *
 * Ein Plugin gibt das Array mit seinen Befehlen ergänzt zurück. Angenommen wird nur, was einen eigenen Namensraum
 * hat (`<namensraum>:<aktion>`, Kleinbuchstaben, Ziffern, Bindestrich), keinen Namensraum des Core belegt,
 * `Command` implementiert und ein bekanntes Vorprüfungsprofil ({@see Preflight::PROFILES}) oder keines hat. Alles andere wird verworfen und als Hinweis gemeldet; ein Plugin kann so weder einen
 * Core-Befehl ersetzen noch die Konsole am Start hindern.
 */
final class PluginCommands
{
    public const FILTER = 'cms_cli_commands';

    public const NAME_PATTERN = '/^[a-z][a-z0-9-]*:[a-z][a-z0-9-]*\z/';

    /** Namensräume des Core, auch solche, die erst später Befehle bekommen. */
    public const RESERVED_NAMESPACES = [
        'alerts', 'backup', 'cache', 'check', 'cli', 'community', 'core', 'cron', 'diagnose', 'help', 'files', 'maintenance', 'media',
        'plugin', 'queue', 'retention', 'sbom', 'schema', 'search', 'sitemap', 'status', 'system', 'update', 'user', 'webhooks',
    ];

    /** Name, den ein Plugin anmelden dürfte (Muster, kein Core-Namensraum). */
    public static function couldBePlugin(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1 && strlen($name) <= 64
            && !in_array(strstr($name, ':', true), self::RESERVED_NAMESPACES, true);
    }

    /**
     * Prüft die Rückgabe des Filters.
     *
     * @param mixed $returned Rückgabe von `applyFilters()`; erwartet wird ein Array Name → Command
     * @param array<string, Command> $core vorhandene Befehle (Kollisionen werden verworfen)
     * @return array{commands: array<string, Command>, rejected: list<string>} `rejected`: Hinweise, warum verworfen
     */
    public static function validate(mixed $returned, array $core): array
    {
        if (!is_array($returned)) {
            return ['commands' => [], 'rejected' => ['Der Filter ' . self::FILTER . ' lieferte kein Array (' . get_debug_type($returned) . '); keine Plugin-Befehle geladen.']];
        }

        $commands = [];
        $rejected = [];
        foreach ($returned as $name => $command) {
            $label = is_string($name) ? mb_substr($name, 0, 60) : '#' . (string) $name;
            if (!is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1 || strlen($name) > 64) {
                $rejected[] = 'Plugin-Befehl „' . $label . '“ verworfen: Name muss <namensraum>:<aktion> sein (Kleinbuchstaben, Ziffern, Bindestrich).';
                continue;
            }
            $namespace = strstr($name, ':', true);
            if (in_array($namespace, self::RESERVED_NAMESPACES, true) || isset($core[$name])) {
                $rejected[] = 'Plugin-Befehl „' . $name . '“ verworfen: der Namensraum „' . $namespace . '“ gehört dem Core.';
                continue;
            }
            if (!$command instanceof Command) {
                $rejected[] = 'Plugin-Befehl „' . $name . '“ verworfen: ' . get_debug_type($command) . ' implementiert nicht CMS\\Cli\\Command.';
                continue;
            }
            // Audit 4.3 OPS-04: Ein unbekanntes Profil ließ Preflight::run() werfen (Fatal, Exit 255, kein JSON). Das
            // catch je Befehl verhindert, dass loadPlugins() wegen eines Befehls alle Plugin-Befehle verwirft.
            try {
                $profile = $command->preflightProfile();
            } catch (\Throwable $e) {
                $rejected[] = 'Plugin-Befehl „' . $name . '“ verworfen: preflightProfile() ist abgebrochen (' . $e::class . ').';
                continue;
            }
            if ($profile !== null && !in_array($profile, Preflight::PROFILES, true)) {
                $rejected[] = 'Plugin-Befehl „' . $name . '“ verworfen: unbekanntes Vorprüfungsprofil „' . mb_substr($profile, 0, 40)
                    . '“ (erlaubt: ' . implode(', ', Preflight::PROFILES) . ').';
                continue;
            }
            $commands[$name] = $command;
        }
        ksort($commands);

        return ['commands' => $commands, 'rejected' => $rejected];
    }
}
