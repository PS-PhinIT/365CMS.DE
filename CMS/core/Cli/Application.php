<?php
declare(strict_types=1);

namespace CMS\Cli;

use CMS\AuditLogger;
use CMS\Logger;
use CMS\Ops\OpsContext;
use CMS\Ops\Preflight;
use CMS\Ops\Redactor;
use CMS\Ops\RunResult;
use CMS\SchemaManager;
use CMS\Version;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Rahmen der Konsole `cli.php` (4.3, W2.0).
 *
 * Ablauf je Aufruf: Kommandozeile zerlegen ({@see Input}), `--version` und Hilfe ohne Laden des CMS beantworten, Lauf als
 * root oder ohne erkennbare Benutzerkennung ohne `--allow-root` verweigern (Exit 4), Argumente prüfen, zerstörende Befehle bestätigen lassen, das CMS laden,
 * mit {@see OpsContext} `cli` die Vorprüfung und den Befehl ausführen, bei schreibenden Befehlen genau einen Audit-Eintrag
 * schreiben und das Ergebnis über {@see Output} ausgeben. Rückgabe ist der Exitcode aus {@see RunResult}.
 *
 * Die Abhängigkeiten nach außen (Laden des CMS, Audit, root-Erkennung, Rückfrage, Vorprüfung) sind Closures, damit der
 * Ablauf ohne Datenbank prüfbar ist; {@see create()} verdrahtet die echten.
 */
final class Application
{
    public const HELP = 'help';
    /** `help plugins`: Befehle aus Plugins (lädt das CMS). */
    public const PLUGINS_TOPIC = 'plugins';

    /**
     * Audit 4.3 F7-3: Wert der Konstante `CMS_CLI_STRAY_OUTPUT`, mit dem Ausgaben neben {@see Output} im Text- und
     * Quiet-Modus wie bis 4.3.2 auf STDOUT gehen; jeder andere Wert (Standard `capture`) fängt sie ab. `--json` fängt immer ab.
     */
    public const STRAY_OUTPUT_PASSTHROUGH = 'passthrough';

    /** Befehlsnamen: `bereich:aktion` oder ein einzelnes Wort (`status`, `check`). */
    public const NAME_PATTERN = '/^[a-z][a-z0-9-]*(?::[a-z][a-z0-9-]*)?\z/';

    /** @var array<string, Command> */
    private array $commands = [];

    private \Closure $audit;
    private \Closure $isRoot;
    private \Closure $confirm;
    private \Closure $preflight;
    /** CMS in diesem Lauf geladen (früh für Plugin-Befehle oder vor dem Ausführen). */
    private bool $booted = false;
    private bool $pluginsLoaded = false;
    /** @var list<string> Hinweise zu verworfenen Plugin-Befehlen */
    private array $pluginNotices = [];
    /** @var list<string> Namen der angenommenen Plugin-Befehle */
    private array $pluginNames = [];
    /** Audit 4.3 F7-3: Puffer für Ausgaben neben Output während eines Laufs. */
    private ?OutputCapture $capture = null;

    /**
     * @param array<string, Command> $commands
     * @param ?\Closure(Input): void $boot lädt das CMS, nur vor dem Ausführen eines Befehls
     * @param ?\Closure(string, string, string, array<string, mixed>, string): void $audit Kategorie, Aktion, Text, Metadaten, Schweregrad
     * @param ?\Closure(): ?bool $isRoot null = nicht ermittelbar (ohne PHP-Erweiterung posix)
     * @param ?\Closure(string): ?bool $confirm Rückfrage; null = kein Terminal
     * @param ?\Closure(string): RunResult $preflight Vorprüfung je Profil
     * @param ?\Closure(array<string, Command>): mixed $plugins nach dem Laden des CMS: Rückgabe des Filters
     *        `cms_cli_commands` (4.3.0, W2.5); null = keine Plugin-Befehle
     * @param bool $passthroughOutput Audit 4.3 F7-3: Ausgaben neben Output im Text- und Quiet-Modus nicht abfangen
     */
    public function __construct(
        array $commands,
        private readonly ?\Closure $boot = null,
        ?\Closure $audit = null,
        ?\Closure $isRoot = null,
        ?\Closure $confirm = null,
        ?\Closure $preflight = null,
        private readonly ?\Closure $plugins = null,
        private readonly bool $passthroughOutput = false
    ) {
        foreach ($commands as $name => $command) {
            $name = (string) $name;
            if (preg_match(self::NAME_PATTERN, $name) !== 1 || $name === self::HELP || !$command instanceof Command) {
                throw new \InvalidArgumentException('Ungültiger Konsolenbefehl: ' . $name);
            }
            $this->commands[$name] = $command;
        }
        ksort($this->commands);

        $this->audit = $audit ?? static function (string $category, string $action, string $message, array $metadata, string $severity): void {
            AuditLogger::instance()->log($category, $action, $message, 'cli', null, $metadata, $severity);
        };
        $this->isRoot = $isRoot ?? self::processIsRoot(...);
        $this->confirm = $confirm ?? self::terminalConfirm(...);
        $this->preflight = $preflight ?? static fn (string $profile): RunResult => RunResult::fromPreflight(Preflight::run($profile));
    }

    /** Konsole mit den Core-Befehlen und echter Anbindung (Laden des CMS, Audit, Vorprüfung). */
    public static function create(): self
    {
        return new self(self::coreCommands(), static function (Input $input): void {
            if ($input->global('no-plugins') && !defined('CMS_CLI_NO_PLUGINS')) {
                define('CMS_CLI_NO_PLUGINS', true);
            }
            \CMS\Bootstrap::instance();
        }, plugins: static fn (array $core): mixed => \CMS\Hooks::applyFilters(PluginCommands::FILTER, [], $core), passthroughOutput: self::strayOutputPassthrough());
    }

    /** Audit 4.3 F7-3: `define('CMS_CLI_STRAY_OUTPUT', 'passthrough');` in config/app.php stellt das Verhalten bis 4.3.2 her. */
    public static function strayOutputPassthrough(): bool
    {
        return defined('CMS_CLI_STRAY_OUTPUT') && constant('CMS_CLI_STRAY_OUTPUT') === self::STRAY_OUTPUT_PASSTHROUGH;
    }

    /**
     * Core-Befehle; sie kommen mit W2.1 bis W2.4 hinzu.
     *
     * @return array<string, Command>
     */
    public static function coreCommands(): array
    {
        return [
            'status' => new Commands\StatusCommand(),
            'check' => new Commands\CheckCommand(),
            'diagnose' => new Commands\DiagnoseCommand(),
            'maintenance:on' => new Commands\MaintenanceCommand(true),
            'maintenance:off' => new Commands\MaintenanceCommand(false),
            'cache:clear' => new Commands\CacheClearCommand(),
            'cache:opcache-reset' => new Commands\OpcacheResetCommand(),
            'cron:run' => new Commands\CronRunCommand(),
            'cron:status' => new Commands\CronStatusCommand(),
            'queue:status' => new Commands\QueueStatusCommand(),
            'queue:run' => new Commands\QueueRunCommand(),
            'queue:release-stale' => new Commands\QueueReleaseStaleCommand(),
            'schema:status' => new Commands\SchemaStatusCommand(),
            'schema:update' => new Commands\SchemaUpdateCommand(),
            'update:check' => new Commands\UpdateCheckCommand(),
            'update:preflight' => new Commands\UpdatePreflightCommand(),
            'backup:create' => new Commands\BackupCreateCommand(),
            'backup:list' => new Commands\BackupListCommand(),
            'backup:verify' => new Commands\BackupVerifyCommand(),
            'backup:offsite-retry' => new Commands\BackupOffsiteRetryCommand(),
            'backup:restore' => new Commands\BackupRestoreCommand(),
            'search:reindex' => new Commands\SearchReindexCommand(),
            'sitemap:regenerate' => new Commands\SitemapRegenerateCommand(),
            'webhooks:deliver' => new Commands\WebhooksDeliverCommand(),
            'retention:run' => new Commands\RetentionRunCommand(),
            'user:create' => new Commands\UserCreateCommand(),
            'user:reset-password' => new Commands\UserResetPasswordCommand(),
            'user:unlock' => new Commands\UserUnlockCommand(),
            'user:mfa-reset' => new Commands\UserMfaResetCommand(),
            'alerts:list' => new Commands\AlertsListCommand(),
            'alerts:test' => new Commands\AlertsTestCommand(),
            'alerts:ack' => new Commands\AlertsAckCommand(),
            'alerts:resolve' => new Commands\AlertsResolveCommand(), // Audit 4.3 ALERT-05
            'alerts:check' => new Commands\AlertsCheckCommand(),
            'community:recount' => new Commands\CommunityRecountCommand(),
            'media:repair-paths' => new Commands\MediaRepairPathsCommand(), // Audit 4.3.6 FILES-01
            'media:repair-references' => new Commands\MediaRepairReferencesCommand(), // 4.3.11
            'backup:run-due' => new Commands\BackupRunDueCommand(), // 4.4.0 V44-07
            'files:verify' => new Commands\FilesVerifyCommand(), // 4.4.3 V50-54
            'sbom:export' => new Commands\SbomExportCommand(), // 4.4.3 V50-61
            'plugin:list' => new Commands\PluginListCommand(), // 4.4.3 V50-56
            'plugin:pause' => new Commands\PluginPauseCommand(true),
            'plugin:resume' => new Commands\PluginPauseCommand(false),
            'plugin:emergency-link' => new Commands\PluginEmergencyLinkCommand(),
        ];
    }

    /** @return array<string, Command> */
    public function commands(): array
    {
        return $this->commands;
    }

    /**
     * @param list<string> $argv vollständige Kommandozeile (`$argv[0]` = Skript)
     * @param resource|null $stdout
     * @param resource|null $stderr
     */
    public function run(array $argv, $stdout = null, $stderr = null): int
    {
        $started = hrtime(true);
        $this->booted = false;
        $args = array_values(array_map('strval', array_slice($argv, 1)));
        $script = 'php ' . (string) ($argv[0] ?? 'cli.php');
        $out = new Output(Output::modeFromArguments($args), $stdout ?? STDOUT, $stderr ?? STDERR);

        // Audit 4.3 F7-3: Ausgaben neben Output (echo, angezeigte PHP-Warnungen aus Plugins) abfangen, damit STDOUT nur
        // das Ergebnis trägt (mit --json genau ein Objekt). finish() hängt den Auszug an das Ergebnis; Wege ohne finish()
        // (Hilfe und --version als Text) melden ihn hier als Hinweis auf STDERR.
        $word = self::firstWord($args);
        $this->capture = $this->passthroughOutput && !$out->isJson()
            ? null
            : new OutputCapture(fn (array $report) => $this->reportCaptured($out, $word, $report));
        $this->capture?->start();
        try {
            return $this->dispatch($args, $script, $out, $started);
        } finally {
            $report = $this->capture?->stop();
            $this->capture = null;
            if ($report !== null) {
                $this->reportCaptured($out, $word, $report);
            }
        }
    }

    /** @param list<string> $args */
    private function dispatch(array $args, string $script, Output $out, int $started): int
    {
        // Plugin-Befehle kennt die Konsole erst nach dem Laden des CMS (Plugins melden sie über cms_cli_commands an).
        // Geladen wird nur, wenn ein unbekannter Befehl oder `help plugins` es verlangt; Core-Befehle zerlegt und
        // prüft die Konsole weiter ohne CMS.
        if ($this->wantsPlugins($args)) {
            if (($failed = $this->rootGuard(self::rawGlobal($args, 'allow-root'), $script)) !== null) {
                return $this->finish($out, self::firstWord($args), $failed, $started);
            }
            $failed = $this->boot(Input::parse([], static fn (): ?array => null));
            if ($failed !== null) {
                return $this->finish($out, self::firstWord($args), $failed, $started);
            }
            $this->loadPlugins($out);
        }

        try {
            $input = Input::parse($args, fn (string $name): ?array => match (true) {
                $name === self::HELP => [],
                isset($this->commands[$name]) => $this->commands[$name]->options(),
                default => null,
            });
        } catch (UsageException $e) {
            $word = self::firstWord($args);
            // Mit --no-plugins ist ein Plugin-Befehl nicht unbekannt, sondern abgeschaltet (Exit 4 statt 2).
            if ($e->errorCode === 'unknown_command' && $this->plugins !== null && self::rawGlobal($args, 'no-plugins')
                && PluginCommands::couldBePlugin($word)) {
                return $this->finish($out, $word, RunResult::failure(
                    RunResult::DENIED,
                    'plugins_disabled',
                    '„' . $word . '“ ist kein Core-Befehl; Befehle aus Plugins gibt es nur ohne --no-plugins.'
                ), $started);
            }

            return $this->finish($out, $word, self::usage($e), $started);
        }

        if ($input->global('version')) {
            $text = '365CMS ' . self::cmsVersion() . ' (Schema ' . self::schemaVersion() . ')';
            if ($out->isJson()) {
                return $this->finish($out, 'version', RunResult::ok($text, ['version' => self::cmsVersion(), 'schema' => self::schemaVersion()]), $started);
            }
            $out->line($text);

            return 0;
        }

        if ($input->command === '' || $input->command === self::HELP || $input->global('help')) {
            $topic = $input->command === self::HELP ? (string) $input->argument(0, '') : $input->command;

            return $topic === self::PLUGINS_TOPIC ? $this->pluginHelp($out, $script, $started) : $this->help($out, $topic, $script, $started);
        }

        $name = $input->command;
        $command = $this->commands[$name];

        if (($failed = $this->rootGuard($input->global('allow-root'), $script)) !== null) {
            return $this->finish($out, $name, $failed, $started);
        }

        try {
            $this->checkArguments($name, $command, $input);
            if ($command->destructive() && !$input->global('yes')) {
                $answer = ($this->confirm)('„' . $name . '“ lässt sich nicht rückgängig machen. Fortfahren? [ja/NEIN] ');
                if ($answer === null) {
                    throw new UsageException('confirmation_required', '„' . $name . '“ ist zerstörend und braucht --yes, wenn keine Rückfrage im Terminal möglich ist.');
                }
                if ($answer === false) {
                    throw new UsageException('confirmation_declined', 'Abgebrochen, nichts geändert.');
                }
            }
        } catch (UsageException $e) {
            return $this->finish($out, $name, self::usage($e), $started);
        }

        $failed = $this->boot($input);
        if ($failed !== null) {
            return $this->finish($out, $name, $failed, $started);
        }

        $previous = OpsContext::activate(OpsContext::forProcess('cli', $name));
        try {
            $result = $this->execute($name, $command, $input, $out);
            $result = $result->withDuration(self::elapsedMs($started));
            $this->capture?->ensure();
            if ($command->writes() || $command->destructive()) {
                $this->writeAudit($name, $command, $input, $result);
            }
        } finally {
            OpsContext::restore($previous);
        }

        return $this->finish($out, $name, $result, $started);
    }

    /** Lädt das CMS höchstens einmal; null = geladen (oder kein Laden vorgesehen), sonst das Fehlerergebnis. */
    private function boot(Input $input): ?RunResult
    {
        if ($this->boot === null || $this->booted) {
            return null;
        }
        try {
            ($this->boot)($input);
        } catch (\Throwable $e) {
            error_log('365CMS cli: ' . $e::class . ': ' . $e->getMessage());

            return RunResult::failure(RunResult::ERROR, 'bootstrap_failed', 'Das CMS konnte nicht geladen werden (' . $e::class . '): ' . $e->getMessage());
        }
        $this->booted = true;
        $this->capture?->ensure();

        return null;
    }

    /**
     * Plugin-Befehle nur, wenn eine Quelle da ist, `--no-plugins` fehlt und das erste Wort ein möglicher
     * Plugin-Befehl ist, also kein Core-Befehl und kein Core-Namensraum (oder `help plugins` bzw. `help <plugin-befehl>`).
     * Die Filter werden je Objekt nur einmal abgefragt.
     *
     * @param list<string> $args
     */
    private function wantsPlugins(array $args): bool
    {
        if ($this->plugins === null || $this->pluginsLoaded || self::rawGlobal($args, 'no-plugins') || self::rawGlobal($args, 'version')) {
            return false;
        }
        $words = self::words($args);
        $first = $words[0] ?? '';
        if ($first === self::HELP) {
            $topic = $words[1] ?? '';

            return $topic === self::PLUGINS_TOPIC || (!isset($this->commands[$topic]) && PluginCommands::couldBePlugin($topic));
        }

        return !isset($this->commands[$first]) && PluginCommands::couldBePlugin($first);
    }

    private function loadPlugins(Output $out): void
    {
        $this->pluginsLoaded = true;
        try {
            $checked = PluginCommands::validate(($this->plugins)($this->commands), $this->commands);
        } catch (\Throwable $e) {
            $checked = ['commands' => [], 'rejected' => ['Der Filter ' . PluginCommands::FILTER . ' ist abgebrochen (' . $e::class . '); keine Plugin-Befehle geladen.']];
        }
        array_push($this->pluginNotices, ...$checked['rejected']);
        foreach ($checked['commands'] as $name => $command) {
            $this->commands[$name] = $command;
            $this->pluginNames[] = $name;
        }
        ksort($this->commands);
        foreach ($this->pluginNotices as $notice) {
            $out->notice($notice);
        }
        if ($this->pluginNotices !== []) {
            try {
                Logger::instance()->withChannel('cli')->warning('Plugin-Befehle verworfen.', ['notices' => $this->pluginNotices]);
            } catch (\Throwable) {
            }
        }
        $this->capture?->ensure();
    }

    /** Liste der Plugin-Befehle (`help plugins`). */
    private function pluginHelp(Output $out, string $script, int $started): int
    {
        $commands = [];
        foreach ($this->pluginNames as $name) {
            $commands[$name] = $this->commands[$name]->description();
        }
        if ($out->isJson()) {
            return $this->finish($out, self::HELP, RunResult::ok('', ['plugin_commands' => $commands, 'rejected' => $this->pluginNotices]), $started);
        }
        if ($this->plugins === null) {
            $out->line('Befehle aus Plugins: (nicht verfügbar)');

            return 0;
        }
        $out->line('Befehle aus Plugins:');
        if ($commands === []) {
            $out->line('  (keine)');
        }
        $width = $commands === [] ? 0 : max(array_map('strlen', array_keys($commands)));
        foreach ($commands as $name => $description) {
            $out->line('  ' . str_pad($name, $width) . '  ' . $description);
        }
        $out->line();
        $out->line('Hilfe zu einem Befehl: ' . $script . ' help <befehl>');

        return 0;
    }

    /**
     * root-Sperre für beide Wege (Core- und Plugin-Befehle). Audit 4.3 CLI-08: Ist ohne PHP-Erweiterung posix auch
     * über `/proc` nicht erkennbar, ob der Lauf als root erfolgt; dann gilt die Sperre ebenfalls (Code `root_unknown`), statt still zu
     * entfallen.
     */
    private function rootGuard(bool $allowRoot, string $script): ?RunResult
    {
        return self::rootCheck($allowRoot, $script, $this->isRoot);
    }

    /**
     * root-Sperre (Audit 4.3 CLI-08) auch für Einstiege außerhalb der Konsole (Audit 4.3 OPS-10, seit 4.3.3:
     * `php update.php`). null = erlaubt. `$isRoot` = null nutzt {@see processIsRoot()}; mit `$allowRoot` entfällt die
     * Erkennung.
     *
     * @param ?\Closure(): ?bool $isRoot
     */
    public static function rootCheck(bool $allowRoot, string $script, ?\Closure $isRoot = null): ?RunResult
    {
        if ($allowRoot) {
            return null;
        }
        $root = ($isRoot ?? self::processIsRoot(...))();
        if ($root === false) {
            return null;
        }

        return $root === null ? self::rootUnknown() : self::rootDenied($script);
    }

    private static function rootUnknown(): RunResult
    {
        return RunResult::failure(
            RunResult::DENIED,
            'root_unknown',
            'Die Konsole kann nicht prüfen, ob sie als root läuft (PHP-Erweiterung posix fehlt, /proc nicht lesbar). Die Erweiterung posix '
            . 'aktivieren oder, wenn der Aufruf sicher nicht als root läuft, bewusst --allow-root setzen.'
        );
    }

    private static function rootDenied(string $script): RunResult
    {
        return RunResult::failure(
            RunResult::DENIED,
            'root_denied',
            'Die Konsole läuft nicht als root: Dateien gehörten danach root und wären für PHP nicht mehr schreibbar. '
            . 'Als Benutzer des Webservers starten (z. B. sudo -u www-data ' . $script . ' …) oder bewusst --allow-root setzen.'
        );
    }

    /**
     * Globale Option in der rohen Kommandozeile (vor `--`), bevor sie zerlegt ist.
     *
     * @param list<string> $args
     */
    private static function rawGlobal(array $args, string $flag): bool
    {
        foreach ($args as $arg) {
            if ($arg === '--') {
                return false;
            }
            if ($arg === '--' . $flag) {
                return true;
            }
        }

        return false;
    }

    /**
     * Wörter ohne Optionen (vor `--`), z. B. `['help', 'plugins']`.
     *
     * @param list<string> $args
     * @return list<string>
     */
    private static function words(array $args): array
    {
        $words = [];
        foreach ($args as $arg) {
            if ($arg === '--') {
                break;
            }
            if (!str_starts_with($arg, '-')) {
                $words[] = $arg;
            }
        }

        return $words;
    }

    private function execute(string $name, Command $command, Input $input, Output $out): RunResult
    {
        $warnings = [];
        try {
            // Audit 4.3 OPS-04: Die Vorprüfung steht im try, damit ein unbekanntes Profil oder eine werfende Vorprüfung
            // wie eine Ausnahme im Befehl endet (Exit 1, JSON, Audit) statt mit einem Fatal (Exit 255).
            $profile = $command->preflightProfile();
            if ($profile !== null) {
                $check = ($this->preflight)($profile);
                if (!$check->succeeded()) {
                    $this->logFailure($name, $check, null);

                    return $check;
                }
                $warnings = $check->warnings;
            }

            $result = $command->execute($input, $out);
            $this->capture?->ensure();
        } catch (UsageException $e) {
            $this->capture?->ensure();

            return self::usage($e);
        } catch (\Throwable $e) {
            $this->capture?->ensure();
            $result = RunResult::failure(
                RunResult::ERROR,
                'exception',
                'Der Befehl ist mit einem Fehler abgebrochen (' . $e::class . '). Details stehen in logs/cli-' . date('Y-m-d') . '.log.'
            );
            $this->logFailure($name, $result, $e);

            return $result;
        }

        if (!$result->succeeded()) {
            $this->logFailure($name, $result, null);
        }
        if ($warnings === []) {
            return $result;
        }

        return new RunResult($result->status, $result->code, $result->message, $result->data, array_merge($warnings, $result->warnings), $result->durationMs);
    }

    /** @throws UsageException */
    private function checkArguments(string $name, Command $command, Input $input): void
    {
        $definitions = $command->arguments();
        $names = array_keys($definitions);
        $given = $input->arguments();
        if (count($given) > count($names)) {
            throw new UsageException('unexpected_argument', 'Zu viele Argumente für „' . $name . '“ (erwartet: ' . (count($names) === 0 ? 'keine' : implode(', ', array_map(static fn (string $n): string => '<' . $n . '>', $names))) . ').');
        }
        foreach ($names as $index => $argument) {
            if (!empty($definitions[$argument]['required']) && !isset($given[$index])) {
                throw new UsageException('missing_argument', 'Für „' . $name . '“ fehlt das Argument <' . $argument . '>.');
            }
        }
        $options = $input->options();
        foreach ($command->options() as $option => $definition) {
            $value = $options[$option] ?? null;
            if (!empty($definition['required']) && $value !== true && trim((string) $value) === '') {
                throw new UsageException('missing_value', 'Für „' . $name . '“ fehlt die Option --' . $option
                    . (isset($definition['description']) ? ' (' . $definition['description'] . ')' : '') . '.');
            }
        }
    }

    private function writeAudit(string $name, Command $command, Input $input, RunResult $result): void
    {
        self::recordAudit($name, $command, $input, $result, $this->audit);
    }

    /**
     * Genau ein Audit-Eintrag `cli.<befehl>` für einen Lauf; auch für Einstiege außerhalb der Konsole, die ein Alias
     * eines Befehls sind (`update.php` → `schema:update`). `$extra` ergänzt die Metadaten (z. B. `entry`).
     *
     * @param ?\Closure(string, string, string, array<string, mixed>, string): void $audit null = `AuditLogger`
     * @param array<string, scalar> $extra
     */
    public static function recordAudit(string $name, Command $command, Input $input, RunResult $result, ?\Closure $audit = null, array $extra = []): void
    {
        $audit ??= static function (string $category, string $action, string $message, array $metadata, string $severity): void {
            AuditLogger::instance()->log($category, $action, $message, 'cli', null, $metadata, $severity);
        };
        $sensitive = [];
        foreach ($command->options() as $option => $definition) {
            if (!empty($definition['sensitive'])) {
                $sensitive[$option] = true;
            }
        }
        $options = [];
        foreach ($input->options() as $option => $value) {
            $options[$option] = isset($sensitive[$option]) ? Redactor::REMOVED : Redactor::redact($value, $option);
        }

        $metadata = [
            'command' => $name,
            'options' => $options,
            'arguments' => array_map(Redactor::redactText(...), $input->arguments()),
            'status' => $result->status,
            'code' => $result->code,
            'exit_code' => $result->exitCode(),
            'duration_ms' => $result->durationMs,
        ] + $extra + self::commandAuditMetadata($name, $command, $result);
        $severity = $command->destructive() || !$result->succeeded() ? 'warning' : 'info';
        $message = 'Konsole: ' . $name . ($result->succeeded() ? ' ausgeführt.' : ' fehlgeschlagen (' . $result->code . ').');

        try {
            $audit($command->auditCategory(), 'cli.' . $name, $message, $metadata, $severity);
        } catch (\Throwable $e) {
            // Ein fehlendes Audit ändert das Ergebnis nicht, wird aber protokolliert.
            error_log('365CMS cli: Audit für ' . $name . ' fehlgeschlagen: ' . $e::class);
        }
    }

    /**
     * Zusätzliche Audit-Metadaten des Befehls. Audit 4.3 OPS-04: Wirft `auditMetadata()`, ist der Befehl schon gelaufen;
     * der Eintrag entsteht trotzdem und nennt die Klasse der Ausnahme (`audit_metadata_failed`).
     *
     * @return array<string, scalar>
     */
    private static function commandAuditMetadata(string $name, Command $command, RunResult $result): array
    {
        if (!$command instanceof AbstractCommand) {
            return [];
        }
        try {
            return $command->auditMetadata($result);
        } catch (\Throwable $e) {
            error_log('365CMS cli: Audit-Metadaten für ' . $name . ' fehlgeschlagen: ' . $e::class);

            return ['audit_metadata_failed' => $e::class];
        }
    }

    private function logFailure(string $name, RunResult $result, ?\Throwable $e): void
    {
        $context = ['command' => $name, 'status' => $result->status, 'code' => $result->code, 'exit_code' => $result->exitCode()];
        if ($e !== null) {
            $context['exception_class'] = $e::class;
            $context['detail'] = Redactor::redactText(substr($e->getMessage(), 0, 500));
            $context['file'] = basename($e->getFile()) . ':' . $e->getLine();
        }
        try {
            Logger::instance()->withChannel('cli')->error('Konsolenbefehl fehlgeschlagen.', $context);
        } catch (\Throwable) {
            error_log('365CMS cli: ' . $name . ' fehlgeschlagen (' . $result->code . ').');
        }
    }

    private function help(Output $out, string $topic, string $script, int $started): int
    {
        if ($topic !== '' && $topic !== self::HELP) {
            $command = $this->commands[$topic] ?? null;
            if ($command === null) {
                return $this->finish($out, self::HELP, RunResult::failure(RunResult::USAGE, 'unknown_command', 'Unbekannter Befehl „' . $topic . '“.'), $started);
            }

            return $this->commandHelp($out, $topic, $command, $script, $started);
        }

        $commands = [];
        foreach ($this->commands as $name => $command) {
            $commands[$name] = $command->description();
        }
        if ($out->isJson()) {
            return $this->finish($out, self::HELP, RunResult::ok('', ['commands' => $commands, 'global_options' => Input::GLOBAL_FLAGS]), $started);
        }

        $out->line('365CMS ' . self::cmsVersion() . ' – Konsole');
        $out->line();
        $out->line('Aufruf: ' . $script . ' <befehl> [argumente] [optionen]');
        $out->line();
        $out->line('Befehle:');
        if ($commands === []) {
            $out->line('  (keine)');
        }
        $width = $commands === [] ? 0 : max(array_map('strlen', array_keys($commands)));
        foreach ($commands as $name => $description) {
            $out->line('  ' . str_pad($name, $width) . '  ' . $description);
        }
        $out->line();
        $out->line('Globale Optionen:');
        foreach (Input::GLOBAL_FLAGS as $flag => $description) {
            $out->line('  ' . str_pad('--' . $flag, 14) . '  ' . $description);
        }
        $out->line();
        $out->line('Hilfe zu einem Befehl: ' . $script . ' help <befehl>');
        if ($this->plugins !== null) {
            $out->line('Befehle aus Plugins: ' . $script . ' help ' . self::PLUGINS_TOPIC . ' (lädt das CMS)');
        }

        return 0;
    }

    private function commandHelp(Output $out, string $name, Command $command, string $script, int $started): int
    {
        $kind = $command->destructive() ? 'zerstörend' : ($command->writes() ? 'schreibend' : 'lesend');
        $usage = $name;
        foreach ($command->arguments() as $argument => $definition) {
            $usage .= !empty($definition['required']) ? ' <' . $argument . '>' : ' [<' . $argument . '>]';
        }
        foreach ($command->options() as $option => $definition) {
            $usage .= ' ' . (!empty($definition['required']) ? '' : '[') . '--' . $option . (!empty($definition['value']) ? '=<' . (isset($definition['choices']) ? implode('|', $definition['choices']) : 'wert') . '>' : '') . (!empty($definition['required']) ? '' : ']');
        }

        if ($out->isJson()) {
            return $this->finish($out, self::HELP, RunResult::ok('', [
                'command' => $name,
                'description' => $command->description(),
                'kind' => $kind,
                'usage' => $usage,
                'arguments' => $command->arguments(),
                'options' => $command->options(),
            ]), $started);
        }

        $out->line($name . ' – ' . $command->description());
        $out->line();
        $out->line('Aufruf: ' . $script . ' ' . $usage);
        $out->line('Art: ' . $kind . ($command->destructive() ? ' (Bestätigung im Terminal oder mit --yes)' : ''));
        if ($command->arguments() !== []) {
            $out->line();
            $out->line('Argumente:');
            foreach ($command->arguments() as $argument => $definition) {
                $out->line('  <' . $argument . '>  ' . ($definition['description'] ?? '') . (!empty($definition['required']) ? ' (Pflicht)' : ''));
            }
        }
        if ($command->options() !== []) {
            $out->line();
            $out->line('Optionen:');
            foreach ($command->options() as $option => $definition) {
                $out->line('  --' . $option . (!empty($definition['value']) ? '=<wert>' : '') . '  ' . ($definition['description'] ?? '')
                    . (isset($definition['choices']) ? ' (' . implode(', ', $definition['choices']) . ')' : '') . (!empty($definition['required']) ? ' (Pflicht)' : ''));
            }
        }
        $out->line();
        $out->line('Globale Optionen: --' . implode(', --', array_keys(Input::GLOBAL_FLAGS)));

        return 0;
    }

    private function finish(Output $out, string $command, RunResult $result, int $started): int
    {
        if ($result->durationMs === 0) {
            $result = $result->withDuration(self::elapsedMs($started));
        }
        // Audit 4.3 F7-3: Abgefangenes als Warnung (JSON: dazu data.captured_output), nie zurück auf STDOUT.
        $report = $this->capture?->stop();
        if ($report !== null) {
            $result = $out->isJson()
                ? $result->withExtra(['captured_output' => self::capturedExcerpt($report, OutputCapture::MAX_BYTES)], [self::capturedWarning($report) . ' Auszug in data.captured_output.'])
                : $result->withExtra([], [self::capturedWarning($report) . ' Auszug: ' . self::capturedExcerpt($report, 500)]);
            $this->logCaptured($command, $report);
        }
        $out->result($command, $result, self::cmsVersion(), self::schemaVersion());

        return $result->exitCode();
    }

    /**
     * Audit 4.3 F7-3: Bericht ohne Ergebnis (Hilfe, --version als Text, exit im abgefangenen Abschnitt) als Hinweis.
     *
     * @param array{bytes: int, excerpt: string, truncated: bool, closed: int} $report
     */
    private function reportCaptured(Output $out, string $command, array $report): void
    {
        $out->notice(Redactor::redactText(self::capturedWarning($report) . ' Auszug: ' . self::capturedExcerpt($report, 500)));
        $this->logCaptured($command, $report);
    }

    /** @param array{bytes: int, excerpt: string, truncated: bool, closed: int} $report */
    private function logCaptured(string $command, array $report): void
    {
        try {
            Logger::instance()->withChannel('cli')->warning('Unerwartete Ausgabe abgefangen.', [
                'command' => $command,
                'bytes' => $report['bytes'],
                'buffer_closed' => $report['closed'],
                'excerpt' => self::capturedExcerpt($report, 500),
            ]);
        } catch (\Throwable) {
            error_log('365CMS cli: unerwartete Ausgabe abgefangen (' . $report['bytes'] . ' Bytes).');
        }
    }

    /**
     * Auszug: höchstens $max Bytes (ohne zerschnittene UTF-8-Zeichen), Steuerzeichen ersetzt, redigiert.
     *
     * @param array{bytes: int, excerpt: string, truncated: bool, closed: int} $report
     */
    private static function capturedExcerpt(array $report, int $max): string
    {
        $text = $report['excerpt'];
        $cut = strlen($text) > $max;
        if ($cut) {
            $text = function_exists('mb_strcut') ? mb_strcut($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
        }
        $text = trim(Redactor::redactText(Output::clean($text)));

        return $text . ($cut || $report['bytes'] > $max ? ' …' : '');
    }

    /** @param array{bytes: int, excerpt: string, truncated: bool, closed: int} $report */
    private static function capturedWarning(array $report): string
    {
        return 'Unerwartete Ausgabe abgefangen (' . $report['bytes'] . ' Bytes, z. B. echo oder PHP-Warnung aus einem Plugin); '
            . ($report['closed'] > 0
                ? 'ein Plugin hat dabei den Ausgabepuffer geschlossen, Ausgaben bis zur nächsten Prüfstelle können auf STDOUT stehen.'
                : 'sie steht nicht auf STDOUT.');
    }

    private static function usage(UsageException $e): RunResult
    {
        return RunResult::failure(RunResult::USAGE, $e->errorCode, $e->getMessage());
    }

    /** @param list<string> $args */
    private static function firstWord(array $args): string
    {
        foreach ($args as $arg) {
            if ($arg === '--') {
                break;
            }
            if (!str_starts_with($arg, '-') && preg_match(self::NAME_PATTERN, $arg) === 1) {
                return $arg;
            }
        }

        return '';
    }

    private static function elapsedMs(int $started): int
    {
        return max(0, (int) round((hrtime(true) - $started) / 1_000_000));
    }

    public static function cmsVersion(): string
    {
        return defined('CMS_VERSION') ? (string) CMS_VERSION : Version::CURRENT;
    }

    public static function schemaVersion(): string
    {
        return SchemaManager::SCHEMA_VERSION;
    }

    /**
     * Läuft der Prozess als root (effektive Benutzerkennung 0)? Unter Windows (kein root) nein; null, wenn die
     * Benutzerkennung weder über posix noch unter Linux über `/proc/self/status` ermittelbar ist (Audit 4.3 CLI-08).
     */
    public static function processIsRoot(): ?bool
    {
        $uid = OpsContext::effectiveUid();
        if ($uid !== null) {
            return $uid === 0;
        }

        return PHP_OS_FAMILY === 'Windows' ? false : null;
    }

    /** Rückfrage im Terminal; null, wenn STDIN kein Terminal ist. */
    public static function terminalConfirm(string $question): ?bool
    {
        if (!defined('STDIN') || !function_exists('stream_isatty') || !@stream_isatty(STDIN)) {
            return null;
        }
        fwrite(STDERR, Output::clean($question));
        $line = fgets(STDIN);

        return $line !== false && in_array(strtolower(trim($line)), ['j', 'ja', 'y', 'yes'], true);
    }
}
