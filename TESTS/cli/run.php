<?php
/**
 * Tests für die Konsole `CMS/cli.php` (4.3, W2.0 bis W2.2); Befehle mit `CMS_TEST_DB_*` auch gegen MariaDB.
 *
 * Geprüft wird `CMS\Cli\Application` mit Testbefehlen in diesem Prozess (Zerlegung der Kommandozeile, Hilfe, Exitcodes,
 * JSON-Rahmen, `--quiet`, root-Sperre, Bestätigung, Laden des CMS, Vorprüfung, Audit, Fehlerprotokoll) und `cli.php` als
 * echter Prozess (Version, Hilfe, Benutzungsfehler, Update-Sperre, fehlende Konfiguration, 404 im Web-Server von PHP).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/cli/run.php [-v]
 */

declare(strict_types=1);

use CMS\Cli\AbstractCommand;
use CMS\Cli\Application;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\OutputCapture;
use CMS\Cli\PluginCommands;
use CMS\Cli\UsageException;
use CMS\Ops\OpsContext;
use CMS\Ops\RunResult;

$cliRoot = sys_get_temp_dir() . '/cms-cli-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($cliRoot . '/cache', 0775, true);
mkdir($cliRoot . '/logs', 0775, true);

define('ABSPATH', $cliRoot . '/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'debug');
define('LOG_PATH', $cliRoot . '/logs/');
ini_set('error_log', $cliRoot . '/logs/php-error.log');

require_once dirname(__DIR__) . '/lib/Mutant.php';
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = dirname(__DIR__, 2) . '/CMS/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        Mutant::load($file);
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';

T::$verbose = in_array('-v', $argv ?? [], true);

register_shutdown_function(static function () use ($cliRoot): void {
    if (!is_dir($cliRoot)) {
        return;
    }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cliRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($cliRoot);
});

/** Testbefehl: Verhalten über Closure und Eigenschaften. */
final class CliTestCommand extends AbstractCommand
{
    public int $calls = 0;
    public ?Input $lastInput = null;
    public ?OpsContext $context = null;

    /**
     * @param array<string, array<string, mixed>> $options
     * @param array<string, array<string, mixed>> $arguments
     */
    public function __construct(
        private readonly ?\Closure $run = null,
        private readonly array $options = [],
        private readonly array $arguments = [],
        private readonly bool $writes = false,
        private readonly bool $destructive = false,
        private readonly ?string $profile = null,
        private readonly string $category = 'system'
    ) {
    }

    public function description(): string
    {
        return 'Testbefehl';
    }

    public function options(): array
    {
        return $this->options;
    }

    public function arguments(): array
    {
        return $this->arguments;
    }

    public function writes(): bool
    {
        return $this->writes;
    }

    public function destructive(): bool
    {
        return $this->destructive;
    }

    public function auditCategory(): string
    {
        return $this->category;
    }

    public function preflightProfile(): ?string
    {
        return $this->profile;
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $this->calls++;
        $this->lastInput = $input;
        $this->context = OpsContext::active();

        return $this->run !== null ? ($this->run)($input, $output) : RunResult::ok('Erledigt.');
    }
}

/**
 * Führt die Konsole in diesem Prozess aus. `leak`: was am Ausgaberahmen vorbei auf STDOUT gelangt wäre (Audit 4.3 F7-3).
 *
 * @param list<string> $args
 * @return array{code: int, out: string, err: string, json: ?array<string, mixed>, leak: string}
 */
function cliRun(Application $app, array $args): array
{
    $stdout = fopen('php://memory', 'w+');
    $stderr = fopen('php://memory', 'w+');
    ob_start();
    try {
        $code = $app->run(array_merge(['cli.php'], $args), $stdout, $stderr);
    } finally {
        $leak = (string) ob_get_clean();
    }
    rewind($stdout);
    rewind($stderr);
    $out = (string) stream_get_contents($stdout);
    $err = (string) stream_get_contents($stderr);
    $json = json_decode($out, true);

    return ['code' => $code, 'out' => $out, 'err' => $err, 'json' => is_array($json) ? $json : null, 'leak' => $leak];
}

/**
 * Standard-Anwendung für die Tests: nie root, keine Rückfrage, Vorprüfung ohne Befund.
 *
 * @param array<string, CliTestCommand> $commands
 * @param array<string, mixed> $with
 */
function cliApp(array $commands, array $with = []): Application
{
    return new Application(
        $commands,
        $with['boot'] ?? null,
        $with['audit'] ?? static function (): void {
        },
        $with['isRoot'] ?? static fn (): bool => false,
        $with['confirm'] ?? static fn (string $question): ?bool => null,
        $with['preflight'] ?? static fn (string $profile): RunResult => RunResult::ok('Vorprüfung ohne Befund.'),
        $with['plugins'] ?? null
    );
}

T::run('Version und Hilfe ohne Laden des CMS', static function (): void {
    $boots = 0;
    $app = cliApp(['demo:read' => new CliTestCommand(null, ['format' => ['value' => true, 'choices' => ['a', 'b'], 'description' => 'Format']], ['name' => ['required' => true, 'description' => 'Name']])], [
        'boot' => static function () use (&$boots): void {
            $boots++;
        },
    ]);

    $version = cliRun($app, ['--version']);
    T::same(0, $version['code'], '--version endet mit 0');
    T::same('365CMS ' . CMS\Version::CURRENT . ' (Schema ' . CMS\SchemaManager::SCHEMA_VERSION . ")\n", $version['out'], '--version nennt Version und Schema');
    $versionJson = cliRun($app, ['--version', '--json']);
    T::same(['version' => CMS\Version::CURRENT, 'schema' => CMS\SchemaManager::SCHEMA_VERSION], $versionJson['json']['data'] ?? null, '--version --json liefert Version und Schema als Daten');

    foreach ([[], ['help'], ['--help'], ['-h']] as $args) {
        $help = cliRun($app, $args);
        T::same(0, $help['code'], 'Übersicht mit ' . (implode(' ', $args) ?: '(nichts)') . ' endet mit 0');
        T::check(str_contains($help['out'], 'demo:read') && str_contains($help['out'], 'Testbefehl') && str_contains($help['out'], '--no-plugins'), 'Übersicht nennt Befehle und globale Optionen');
    }
    foreach ([['help', 'demo:read'], ['demo:read', '--help'], ['demo:read', '-h'], ['--help', 'demo:read']] as $args) {
        $help = cliRun($app, $args);
        T::same(0, $help['code'], 'Befehlshilfe mit ' . implode(' ', $args) . ' endet mit 0');
        T::check(str_contains($help['out'], 'demo:read <name> [--format=<a|b>]') && str_contains($help['out'], 'Art: lesend'), 'Befehlshilfe zeigt Aufruf und Art', $help['out']);
    }
    $helpJson = cliRun($app, ['help', 'demo:read', '--json']);
    T::same('lesend', $helpJson['json']['data']['kind'] ?? null, 'Befehlshilfe als JSON nennt die Art');
    $unknownHelp = cliRun($app, ['help', 'gibt:esnicht']);
    T::same(2, $unknownHelp['code'], 'Hilfe zu einem unbekannten Befehl endet mit 2');
    T::same(0, $boots, 'Version und Hilfe laden das CMS nicht');

    $empty = cliRun(cliApp([]), []);
    T::check(str_contains($empty['out'], '(keine)'), 'ohne Befehle zeigt die Übersicht „(keine)“');
});

T::run('Benutzungsfehler ergeben Exit 2 mit stabilem Code', static function (): void {
    $command = new CliTestCommand(null, [
        'format' => ['value' => true, 'choices' => ['a', 'b']],
        'name' => ['value' => true],
        'force' => [],
    ], ['ziel' => ['required' => true]]);
    $app = cliApp(['demo:read' => $command]);

    $cases = [
        'unknown_command' => ['gibt:esnicht'],
        'invalid_option' => ['demo:read', 'x', '--gibtsnicht'],
        'invalid_option ' => ['--name=x', 'demo:read', 'x'],
        'invalid_option  ' => ['demo:read', 'x', '-f'],
        'invalid_option   ' => ['demo:read', 'x', '--Name=x'],
        'invalid_value' => ['demo:read', 'x', '--format=c'],
        'invalid_value ' => ['demo:read', 'x', '--force=1'],
        'invalid_value  ' => ['demo:read', 'x', '--json=1'],
        'missing_value' => ['demo:read', 'x', '--name'],
        'missing_value ' => ['demo:read', 'x', '--name', '--force'],
        'missing_value  ' => ['demo:read', 'x', '--name='],
        'missing_argument' => ['demo:read'],
        'unexpected_argument' => ['demo:read', 'x', 'y'],
    ];
    foreach ($cases as $code => $args) {
        $result = cliRun($app, array_merge($args, ['--json']));
        T::same(2, $result['code'], 'Exit 2 für ' . implode(' ', $args));
        T::same('usage', $result['json']['status'] ?? null, 'Status usage für ' . implode(' ', $args));
        T::same(trim($code), $result['json']['errors'][0]['code'] ?? null, 'Code ' . trim($code) . ' für ' . implode(' ', $args));
    }
    T::same(0, $command->calls, 'bei Benutzungsfehlern läuft der Befehl nicht');

    $text = cliRun($app, ['gibt:esnicht']);
    T::same('', $text['out'], 'Benutzungsfehler im Textmodus: nichts auf STDOUT');
    T::check(str_starts_with($text['err'], 'Fehler (unknown_command): Unbekannter Befehl'), 'Benutzungsfehler im Textmodus auf STDERR', $text['err']);
    $before = cliRun($app, ['--name=x', 'demo:read', 'x']);
    T::check(str_contains($before['err'], 'Optionen eines Befehls stehen nach dem Befehl'), 'Option vor dem Befehl: Meldung erklärt die Reihenfolge', $before['err']);
    $json = cliRun($app, ['gibt:esnicht', '--json']);
    T::same('gibt:esnicht', $json['json']['command'] ?? null, 'JSON nennt den unbekannten Befehl');
});

T::run('Optionen und Argumente werden zerlegt', static function (): void {
    $command = new CliTestCommand(null, [
        'name' => ['value' => true],
        'format' => ['value' => true, 'choices' => ['a', 'b']],
        'force' => [],
        'limit' => ['value' => true],
    ], ['ziel' => ['required' => true], 'zweit' => []]);
    $app = cliApp(['demo:read' => $command]);

    T::same(0, cliRun($app, ['demo:read', 'x', '--name=wert', '--format', 'b', '--force', '--limit', '-5'])['code'], 'gültiger Aufruf endet mit 0');
    $input = $command->lastInput;
    T::same('wert', $input?->option('name'), '--name=wert');
    T::same('b', $input?->option('format'), '--format b (Wert im nächsten Wort)');
    T::same('-5', $input?->option('limit'), 'Wert darf mit einem Bindestrich beginnen');
    T::check($input?->flag('force') === true && $input->has('force'), '--force ist ein Schalter');
    T::same(['x'], $input?->arguments(), 'Positionsargument');
    T::same(['name' => 'wert', 'format' => 'b', 'force' => true, 'limit' => '-5'], $input?->options(), 'Optionen ohne globale Schalter');
    T::same(null, $input?->option('fehlt'), 'nicht angegebene Option ist null');

    T::same(0, cliRun($app, ['--quiet', 'demo:read', '--', '--name=wert', '-h'])['code'], 'Aufruf mit -- endet mit 0');
    T::same(['--name=wert', '-h'], $command->lastInput?->arguments(), 'nach -- ist alles Argument, auch -h');
    T::check($command->lastInput?->global('quiet') === true, 'globaler Schalter vor dem Befehl');
    T::same(null, $command->lastInput?->option('name'), 'nach -- keine Option');
    T::check($command->lastInput?->global('help') === false, 'nach -- keine Hilfe');

    cliRun($app, ['demo:read', 'x', 'y', '--name=a=b']);
    T::same('a=b', $command->lastInput?->option('name'), 'Wert darf ein Gleichheitszeichen enthalten');
    T::same(['x', 'y'], $command->lastInput?->arguments(), 'optionales zweites Argument');
});

T::run('root-Sperre (Exit 4) und --allow-root', static function (): void {
    $command = new CliTestCommand();
    $app = cliApp(['demo:read' => $command], ['isRoot' => static fn (): bool => true]);
    $denied = cliRun($app, ['demo:read', '--json']);
    T::same(4, $denied['code'], 'als root ohne --allow-root: Exit 4');
    T::same(['denied', 'root_denied'], [$denied['json']['status'] ?? null, $denied['json']['errors'][0]['code'] ?? null], 'Status denied, Code root_denied');
    T::same(0, $command->calls, 'der Befehl läuft nicht');
    T::same(0, cliRun($app, ['demo:read', '--allow-root'])['code'], 'mit --allow-root: Exit 0');
    T::same(1, $command->calls, 'mit --allow-root läuft der Befehl');
    T::same(0, cliRun($app, ['help'])['code'], 'Hilfe als root bleibt erlaubt');
    T::same(Application::processIsRoot(), function_exists('posix_geteuid') && posix_geteuid() === 0, 'processIsRoot() folgt der effektiven Benutzerkennung');
});

T::run('Audit 4.3 OPS-10: Application::rootCheck() für update.php', static function (): void {
    T::same(null, Application::rootCheck(false, 'php update.php', static fn (): ?bool => false), 'kein root: erlaubt');
    $denied = Application::rootCheck(false, 'php update.php', static fn (): ?bool => true);
    T::same(['denied', 'root_denied', 4], [$denied?->status, $denied?->code, $denied?->exitCode()], 'root: root_denied, Exit 4');
    T::check(str_contains((string) $denied?->message, 'sudo -u www-data php update.php'), 'Meldung nennt den Aufruf als Webserver-Benutzer', (string) $denied?->message);
    $unknown = Application::rootCheck(false, 'php update.php', static fn (): ?bool => null);
    T::same(['denied', 'root_unknown', 4], [$unknown?->status, $unknown?->code, $unknown?->exitCode()], 'nicht erkennbar: root_unknown, Exit 4');
    $calls = 0;
    T::same([null, 0], [Application::rootCheck(true, 'php update.php', static function () use (&$calls): ?bool {
        $calls++;

        return true;
    }), $calls], '--allow-root: erlaubt ohne Erkennung');
});

T::run('Audit 4.3 CLI-08: root-Sperre bei unbekannter Benutzerkennung', static function (): void {
    $command = new CliTestCommand();
    $app = cliApp(['demo:read' => $command], ['isRoot' => static fn (): ?bool => null]);
    $r = cliRun($app, ['demo:read', '--json']);
    T::same([4, 'denied', 'root_unknown'], [$r['code'], $r['json']['status'] ?? null, $r['json']['errors'][0]['code'] ?? null], 'unbekannte Benutzerkennung ohne --allow-root: Exit 4, root_unknown');
    T::same(0, $command->calls, 'der Befehl läuft nicht');
    T::same(0, cliRun($app, ['demo:read', '--allow-root'])['code'], 'mit --allow-root läuft er');
    T::same(0, cliRun($app, ['help'])['code'], 'Hilfe bleibt erlaubt');

    $boots = 0;
    $filterCalls = 0;
    $plugins = cliApp(['status' => new CliTestCommand()], [
        'isRoot' => static fn (): ?bool => null,
        'boot' => static function () use (&$boots): void {
            $boots++;
        },
        'plugins' => static function () use (&$filterCalls): array {
            $filterCalls++;

            return ['shop:sync' => new CliTestCommand()];
        },
    ]);
    $p = cliRun($plugins, ['shop:sync', '--json']);
    T::same([4, 'root_unknown'], [$p['code'], $p['json']['errors'][0]['code'] ?? null], 'Plugin-Weg: ebenfalls Exit 4');
    T::same([0, 0], [$boots, $filterCalls], 'Sperre vor dem Laden der Plugins');

    T::same(OpsContext::UNKNOWN_USER, 'unknown', 'OS-Benutzer ohne posix: unknown');
    if (function_exists('posix_geteuid')) {
        T::same([posix_geteuid() === 0, posix_geteuid()], [Application::processIsRoot(), OpsContext::effectiveUid()], 'mit posix: root-Erkennung über die effektive Benutzerkennung');
    }
});

T::run('Zerstörende Befehle brauchen eine Bestätigung', static function (): void {
    $command = new CliTestCommand(null, [], [], false, true);
    $questions = [];
    $answer = null;
    $app = cliApp(['demo:destroy' => $command], [
        'confirm' => static function (string $question) use (&$questions, &$answer): ?bool {
            $questions[] = $question;

            return $answer;
        },
    ]);

    $noTerminal = cliRun($app, ['demo:destroy', '--json']);
    T::same([2, 'confirmation_required'], [$noTerminal['code'], $noTerminal['json']['errors'][0]['code'] ?? null], 'ohne Terminal und ohne --yes: Exit 2, confirmation_required');
    $answer = false;
    $declined = cliRun($app, ['demo:destroy', '--json']);
    T::same([2, 'confirmation_declined'], [$declined['code'], $declined['json']['errors'][0]['code'] ?? null], 'abgelehnt: Exit 2, confirmation_declined');
    T::same(0, $command->calls, 'ohne Bestätigung läuft nichts');
    $answer = true;
    T::same(0, cliRun($app, ['demo:destroy'])['code'], 'bestätigt: Exit 0');
    T::same(1, $command->calls, 'bestätigt: der Befehl läuft');
    T::same(3, count($questions), 'je Lauf genau eine Rückfrage');
    T::check(str_contains($questions[0], 'demo:destroy'), 'die Rückfrage nennt den Befehl');

    $questions = [];
    $answer = false;
    T::same(0, cliRun($app, ['demo:destroy', '--yes'])['code'], '--yes bestätigt ohne Rückfrage');
    T::same([], $questions, 'mit --yes keine Rückfrage');
    T::same(Application::terminalConfirm('?'), null, 'ohne Terminal liefert terminalConfirm() null');
});

T::run('JSON-Rahmen: genau ein Objekt auf STDOUT, redigiert', static function (): void {
    $app = cliApp(['demo:read' => new CliTestCommand(static function (Input $input, Output $output): RunResult {
        $output->line('nur im Textmodus');
        $output->progress('Fortschritt 50 %');

        return RunResult::ok('Fertig für admin@example.org', [
            'count' => 3,
            'contact_email' => 'admin@example.org',
            'nested' => ['token' => 'geheim', 'host' => 'db.local'],
            'items' => [],
        ], ['Hinweis mit Bearer abcdefghijklmnopqrstuvwxyz']);
    })]);

    $result = cliRun($app, ['demo:read', '--json']);
    T::same(0, $result['code'], 'Exit 0');
    T::same(['command', 'status', 'exit_code', 'message', 'data', 'warnings', 'errors', 'duration_ms', 'cms_version', 'schema_version'], array_keys($result['json'] ?? []), 'Felder des Rahmens in fester Reihenfolge');
    T::check($result['json'] !== null && str_starts_with($result['out'], '{') && str_ends_with($result['out'], "}\n"), 'STDOUT ist genau ein JSON-Objekt');
    T::check(!str_contains($result['out'], 'nur im Textmodus'), 'line() schreibt im JSON-Modus nichts');
    T::check(str_contains($result['err'], 'Fortschritt 50 %'), 'Fortschritt auf STDERR');
    T::same([['ok', 0, []]], [[$result['json']['status'], $result['json']['exit_code'], $result['json']['errors']]], 'Status ok, Exit 0, keine Fehler');
    T::check(!str_contains($result['out'], 'admin@example.org'), 'E-Mail-Adresse redigiert');
    T::check(!str_contains($result['out'], 'geheim'), 'Geheimnis redigiert');
    T::check(!str_contains($result['out'], 'abcdefghijklmnopqrstuvwxyz'), 'Token in Hinweisen redigiert');
    T::same('db.local', $result['json']['data']['nested']['host'] ?? null, 'unkritische Werte bleiben');
    T::same(CMS\SchemaManager::SCHEMA_VERSION, $result['json']['schema_version'] ?? null, 'Schema-Version im Rahmen');
    T::check(is_int($result['json']['duration_ms'] ?? null), 'duration_ms als Zahl');

    $emptyData = cliRun(cliApp(['demo:read' => new CliTestCommand()]), ['demo:read', '--json']);
    T::check(str_contains($emptyData['out'], '"data": {}'), 'leere Daten als Objekt {}');

    $text = cliRun($app, ['demo:read']);
    T::check(str_contains($text['out'], "nur im Textmodus\nFertig für [entfernt]\ncount: 3\ncontact_email: [entfernt]\nnested: token=[entfernt], host=db.local\nitems: –\n"), 'Textmodus: Zeile, Meldung und Daten', $text['out']);
    T::check(str_contains($text['err'], 'Warnung: Hinweis mit'), 'Textmodus: Hinweis auf STDERR');
});

T::run('--quiet und Exitcodes von Fehlern', static function (): void {
    $app = cliApp([
        'demo:ok' => new CliTestCommand(static fn (): RunResult => RunResult::ok('Erledigt.', ['a' => 1], ['Hinweis'])),
        'demo:busy' => new CliTestCommand(static fn (): RunResult => RunResult::fromLegacy(['success' => false, 'error_code' => 'lock_active', 'error' => 'Läuft schon.'])),
        'demo:fail' => new CliTestCommand(static fn (): RunResult => RunResult::failure(RunResult::ERROR, 'broken', 'Kaputt.')),
        'demo:usage' => new CliTestCommand(static fn (): RunResult => throw new UsageException('invalid_value', '--limit zu groß.')),
    ]);

    $quiet = cliRun($app, ['demo:ok', '--quiet']);
    T::same([0, '', ''], [$quiet['code'], $quiet['out'], $quiet['err']], '--quiet: bei Erfolg keine Ausgabe, auch keine Hinweise');
    foreach ([['demo:ok', '--quiet', '--json'], ['demo:ok', '--json', '--quiet']] as $args) {
        T::same('ok', cliRun($app, $args)['json']['status'] ?? null, '--json geht vor --quiet: ' . implode(' ', $args));
    }

    $busy = cliRun($app, ['demo:busy', '--quiet']);
    T::same(75, $busy['code'], 'belegte Sperre: Exit 75');
    T::same(['', "Fehler (lock_active): Läuft schon.\n"], [$busy['out'], $busy['err']], '--quiet: Fehler weiter auf STDERR');
    T::same(1, cliRun($app, ['demo:fail'])['code'], 'Fehler: Exit 1');
    $usage = cliRun($app, ['demo:usage', '--json']);
    T::same([2, 'invalid_value'], [$usage['code'], $usage['json']['errors'][0]['code'] ?? null], 'UsageException im Befehl: Exit 2');
});

T::run('Ausnahmen im Befehl: Exit 1, Kanal cli im Log', static function () use ($cliRoot): void {
    $app = cliApp(['demo:throw' => new CliTestCommand(static fn (): RunResult => throw new RuntimeException('Datei /srv/geheim/pfad fehlt, password=abc123'))]);
    $result = cliRun($app, ['demo:throw', '--json']);
    T::same([1, 'error', 'exception'], [$result['code'], $result['json']['status'] ?? null, $result['json']['errors'][0]['code'] ?? null], 'Exit 1, Status error, Code exception');
    T::check(!str_contains($result['out'], 'abc123') && !str_contains($result['out'], '/srv/geheim'), 'die Ausgabe nennt die Meldung der Ausnahme nicht');
    T::check(str_contains($result['out'], 'RuntimeException') && str_contains($result['out'], 'logs/cli-' . date('Y-m-d') . '.log'), 'die Ausgabe nennt Klasse und Protokolldatei');
    $log = (string) @file_get_contents($cliRoot . '/logs/cli-' . date('Y-m-d') . '.log');
    T::check(str_contains($log, 'demo:throw') && str_contains($log, 'RuntimeException'), 'Eintrag im Kanal cli', $log);
    T::check(!str_contains($log, 'abc123'), 'das Protokoll redigiert Geheimnisse aus der Meldung');
});

T::run('Audit 4.3 F7-3: Ausgaben neben Output (echo aus Plugins) gelangen nicht auf STDOUT', static function () use ($cliRoot): void {
    // Keine T::-Aufrufe in den Closures: mit -v landeten deren Zeilen in der abgefangenen Ausgabe.
    $echo = new CliTestCommand(static function (Input $input, Output $output): RunResult {
        echo "Befehl: \x1b[31mrot\x1b[0m password=abc123\n";
        print "Warning: simuliert\n";
        $output->line('line-text');
        $output->progress('fortschritt');

        return RunResult::ok('Fertig.', ['a' => 1], ['eigene Warnung']);
    });
    $boot = static function (): void {
        echo "Laden: Plugin sagt hallo\n";
    };
    $app = static fn (): Application => cliApp(['demo:echo' => $echo], ['boot' => $boot]);
    $level = ob_get_level();

    $json = cliRun($app(), ['demo:echo', '--json']);
    $captured = (string) ($json['json']['data']['captured_output'] ?? '');
    T::same(['', 0, true, 1], [$json['leak'], $json['code'], str_starts_with($json['out'], '{'), $json['json']['data']['a'] ?? null], '--json: nichts am Rahmen vorbei, STDOUT ist ein Objekt', $json['leak'] . $json['out']);
    T::check(str_contains($captured, 'Laden: Plugin sagt hallo') && str_contains($captured, 'Befehl:') && str_contains($captured, 'Warning: simuliert'), '--json: Auszug in data.captured_output (Laden und Befehl)', $captured);
    T::check(!str_contains($json['out'], 'abc123') && !str_contains($json['out'], "\x1b") && !str_contains($json['out'], '\u001b'), '--json: Auszug redigiert, ohne Steuerzeichen', $captured);
    $warnings = $json['json']['warnings'] ?? [];
    T::check(($warnings[0] ?? '') === 'eigene Warnung' && str_contains($warnings[1] ?? '', 'Unerwartete Ausgabe abgefangen') && str_contains($warnings[1] ?? '', 'data.captured_output'), '--json: eigene Warnung bleibt, Hinweis auf die abgefangene Ausgabe folgt', T::export($warnings));
    T::same($level, ob_get_level(), 'Pufferebene danach wie vorher');

    $text = cliRun($app(), ['demo:echo']);
    T::same('', $text['leak'], 'Text: nichts am Rahmen vorbei');
    T::check(str_starts_with($text['out'], "line-text\nFertig.\na: 1\n") && !str_contains($text['out'], 'Plugin sagt hallo'), 'Text: STDOUT trägt nur die Ausgabe über Output', $text['out']);
    T::check(str_contains($text['err'], 'Warnung: Unerwartete Ausgabe abgefangen') && str_contains($text['err'], 'Laden: Plugin sagt hallo') && !str_contains($text['err'], 'abc123'), 'Text: Warnung mit Auszug auf STDERR', $text['err']);
    $log = (string) @file_get_contents($cliRoot . '/logs/cli-' . date('Y-m-d') . '.log');
    T::check(str_contains($log, 'Unerwartete Ausgabe abgefangen.') && str_contains($log, 'demo:echo'), 'Eintrag im Kanal cli');

    $quiet = cliRun($app(), ['demo:echo', '--quiet']);
    T::same(['', '', ''], [$quiet['leak'], $quiet['out'], $quiet['err']], '--quiet: nichts auf STDOUT und STDERR');

    $throw = cliRun(cliApp(['demo:boom' => new CliTestCommand(static function (): RunResult {
        echo 'vor der Ausnahme';
        throw new RuntimeException('kaputt');
    })]), ['demo:boom', '--json']);
    T::same(['', 1, 'vor der Ausnahme'], [$throw['leak'], $throw['code'], $throw['json']['data']['captured_output'] ?? null], 'Ausnahme nach echo: Exit 1, Ausgabe abgefangen');

    $big = cliRun(cliApp(['demo:big' => new CliTestCommand(static function (): RunResult {
        echo str_repeat('ä', 100000);

        return RunResult::ok('Fertig.');
    })]), ['demo:big', '--json']);
    $bigCaptured = (string) ($big['json']['data']['captured_output'] ?? '');
    T::check($big['leak'] === '' && strlen($bigCaptured) <= OutputCapture::MAX_BYTES + 10 && str_ends_with($bigCaptured, ' …') && mb_check_encoding($bigCaptured, 'UTF-8'), 'große Ausgabe: Auszug gekürzt, gültiges UTF-8', (string) strlen($bigCaptured));
    T::check(str_contains(implode(' ', $big['json']['warnings'] ?? []), '200000 Bytes'), 'große Ausgabe: Warnung nennt die Größe');

    // Ein Plugin schließt den Puffer: bis zur nächsten Prüfstelle kann Ausgabe durchkommen (dokumentierte Grenze).
    $closer = cliRun(cliApp(['demo:close' => new CliTestCommand(static function (): RunResult {
        echo 'davor';
        ob_end_clean();
        echo "danach\n";

        return RunResult::ok('Fertig.');
    })], ['boot' => $boot]), ['demo:close', '--json']);
    T::same(["danach\n", true], [$closer['leak'], is_array($closer['json'])], 'Puffer vom Plugin geschlossen: Ausgabe danach kommt durch, das Ergebnis bleibt ein Objekt', $closer['out']);
    T::check(str_contains(implode(' ', $closer['json']['warnings'] ?? []), 'Ausgabepuffer geschlossen') && str_contains((string) ($closer['json']['data']['captured_output'] ?? ''), 'davor'), 'Puffer geschlossen: Warnung nennt es, Auszug enthält die Ausgabe davor', T::export($closer['json']['warnings'] ?? []));
    T::same($level, ob_get_level(), 'Pufferebene danach wie vorher (Puffer geschlossen)');

    // Prüfstelle nach dem Laden: Schließt ein Plugin beim Laden den Puffer, fängt die Konsole danach wieder ab.
    $reopen = cliRun(cliApp(['demo:echo' => $echo], ['boot' => static function (): void {
        echo 'beim Laden';
        ob_end_clean();
    }]), ['demo:echo', '--json']);
    T::check($reopen['leak'] === '' && str_contains((string) ($reopen['json']['data']['captured_output'] ?? ''), 'Befehl:'), 'nach dem Laden wieder abgefangen (Prüfstelle)', $reopen['leak']);

    // Ausweg CMS_CLI_STRAY_OUTPUT = passthrough: Text wie bis 4.3.2, --json bleibt geschützt.
    $raw = static fn (): Application => new Application(['demo:raw' => new CliTestCommand(static function (): RunResult {
        echo "roh\n";

        return RunResult::ok('Fertig.');
    })], null, static function (): void {
    }, static fn (): bool => false, null, null, null, true);
    $passText = cliRun($raw(), ['demo:raw']);
    $passJson = cliRun($raw(), ['demo:raw', '--json']);
    T::same(["roh\n", '', 'roh'], [$passText['leak'], $passJson['leak'], $passJson['json']['data']['captured_output'] ?? null], 'passthrough: Text unverändert, --json abgefangen');

    // Hilfe als Text (ohne finish()): Hinweis auf STDERR.
    $help = cliRun(cliApp(['demo:echo' => $echo], ['plugins' => static function (): array {
        echo 'Filter sagt hallo';

        return [];
    }]), ['help', 'plugins']);
    T::check($help['leak'] === '' && !str_contains($help['out'], 'Filter sagt hallo') && str_contains($help['err'], 'Hinweis: Unerwartete Ausgabe abgefangen'), 'help plugins als Text: Hinweis auf STDERR', $help['err']);

    // exit im Plugin beim Laden (eigener Prozess): STDOUT bleibt leer, der Hinweis steht auf STDERR.
    $script = $cliRoot . '/f73-exit.php';
    file_put_contents($script, '<?php
declare(strict_types=1);
define(\'ABSPATH\', __DIR__ . \'/\');
define(\'LOG_PATH\', __DIR__ . \'/logs/\');
spl_autoload_register(static function (string $class): void {
    $file = ' . var_export(dirname(__DIR__, 2) . '/CMS/core/', true) . ' . str_replace(\'\\\\\', \'/\', substr($class, 4)) . \'.php\';
    if (str_starts_with($class, \'CMS\\\\\') && is_file($file)) {
        require $file;
    }
});
$command = new class extends CMS\Cli\AbstractCommand {
    public function description(): string { return \'Test\'; }
    public function execute(CMS\Cli\Input $input, CMS\Cli\Output $output): CMS\Ops\RunResult { return CMS\Ops\RunResult::ok(\'Fertig.\'); }
};
$app = new CMS\Cli\Application([\'demo:exit\' => $command], static function (): void {
    echo \'Plugin vor exit\';
    exit(1);
}, static function (): void {
}, static fn (): bool => false);
exit($app->run($argv));
');
    $exit = cliProcess($script, ['demo:exit', '--json']);
    T::same([1, ''], [$exit['code'], $exit['out']], 'exit beim Laden: Exit 1, nichts auf STDOUT', $exit['out'] . $exit['err']);
    T::check(str_contains($exit['err'], 'Hinweis: Unerwartete Ausgabe abgefangen') && str_contains($exit['err'], 'Plugin vor exit'), 'exit beim Laden: Hinweis mit Auszug auf STDERR', $exit['err']);
    T::same(false, Application::strayOutputPassthrough(), 'ohne Konstante: abfangen');
});

T::run('Laden des CMS, --no-plugins, Vorprüfung', static function (): void {
    $booted = [];
    $command = new CliTestCommand(null, [], [], false, false, 'backup');
    $preflightResult = RunResult::failure(RunResult::BLOCKED, 'disk_low', 'Freier Speicher: zu wenig.');
    $profiles = [];
    $app = cliApp(['demo:read' => $command], [
        'boot' => static function (Input $input) use (&$booted): void {
            $booted[] = $input->global('no-plugins');
        },
        'preflight' => static function (string $profile) use (&$profiles, &$preflightResult): RunResult {
            $profiles[] = $profile;

            return $preflightResult;
        },
    ]);

    $blocked = cliRun($app, ['demo:read', '--no-plugins', '--json']);
    T::same([3, 'blocked', 'disk_low'], [$blocked['code'], $blocked['json']['status'] ?? null, $blocked['json']['errors'][0]['code'] ?? null], 'sperrende Vorprüfung: Exit 3');
    T::same(0, $command->calls, 'bei sperrender Vorprüfung läuft der Befehl nicht');
    T::same([true], $booted, 'das CMS wird vor der Vorprüfung geladen, --no-plugins kommt an');
    T::same(['backup'], $profiles, 'Profil des Befehls');

    $preflightResult = new RunResult(RunResult::OK, '', '', [], ['Sicherung: älter als 24 Stunden']);
    $ok = cliRun($app, ['demo:read', '--json']);
    T::same(0, $ok['code'], 'Vorprüfung mit Hinweis: Exit 0');
    T::same(['Sicherung: älter als 24 Stunden'], $ok['json']['warnings'] ?? null, 'Hinweise der Vorprüfung erscheinen im Ergebnis');
    T::same([true, false], $booted, 'ohne --no-plugins: false');
    T::same(['cli', 'demo:read'], [$command->context?->source, $command->context?->command], 'während des Befehls ist der Kontext cli aktiv');
    T::same(null, OpsContext::active(), 'danach ist kein Kontext mehr aktiv');

    $failing = cliApp(['demo:read' => new CliTestCommand()], ['boot' => static fn () => throw new RuntimeException('Database connection failed.')]);
    $boot = cliRun($failing, ['demo:read', '--json']);
    T::same([1, 'bootstrap_failed'], [$boot['code'], $boot['json']['errors'][0]['code'] ?? null], 'Laden scheitert: Exit 1, bootstrap_failed');
    T::check(str_contains((string) ($boot['json']['message'] ?? ''), 'Database connection failed.'), 'die Meldung nennt den Grund');

    $leaking = cliApp(['demo:read' => new CliTestCommand()], ['boot' => static fn () => throw new RuntimeException('Verbindung zu mysql://cms:geheim123@db.local scheitert, password=abc123')]);
    $leak = cliRun($leaking, ['demo:read', '--json']);
    $message = (string) ($leak['json']['message'] ?? '');
    T::check(!str_contains($message, 'geheim123') && !str_contains($message, 'abc123') && str_contains($message, '[entfernt]'), 'die Meldung beim Laden ist redigiert', $message);
});

T::run('Audit: genau ein Eintrag je schreibendem Befehl', static function (): void {
    $entries = [];
    $audit = static function (string $category, string $action, string $message, array $metadata, string $severity) use (&$entries): void {
        $entries[] = compact('category', 'action', 'message', 'severity') + ['metadata' => OpsContext::mergeAuditMetadata($metadata)];
    };
    $app = cliApp([
        'demo:read' => new CliTestCommand(),
        'demo:write' => new CliTestCommand(null, ['password' => ['value' => true, 'sensitive' => true], 'note' => ['value' => true, 'sensitive' => true], 'email' => ['value' => true], 'mode' => ['value' => true], 'force' => []], ['name' => []], true, false, null, 'user'),
        'demo:destroy' => new CliTestCommand(null, [], [], false, true),
        'demo:fail' => new CliTestCommand(static fn (): RunResult => RunResult::failure(RunResult::ERROR, 'broken', 'Kaputt.'), [], [], true),
    ], ['audit' => $audit]);

    cliRun($app, ['demo:read']);
    T::same([], $entries, 'lesender Befehl: kein Audit');

    cliRun($app, ['demo:write', 'backup_1', '--password=Sehr-Geheim-1', '--note=Geheimnotiz', '--email=a@example.org', '--mode=fast', '--force']);
    T::same(1, count($entries), 'schreibender Befehl: genau ein Eintrag');
    $entry = $entries[0] ?? [];
    T::same(['user', 'cli.demo:write', 'info'], [$entry['category'] ?? null, $entry['action'] ?? null, $entry['severity'] ?? null], 'Kategorie, Aktion cli.<befehl>, Schweregrad info');
    $meta = $entry['metadata'] ?? [];
    T::same(['password' => '[entfernt]', 'note' => '[entfernt]', 'email' => '[entfernt]', 'mode' => 'fast', 'force' => true], $meta['options'] ?? null, 'Optionen: sensible und personenbezogene Werte entfernt');
    T::same(['backup_1'], $meta['arguments'] ?? null, 'Argumente');
    T::same([0, 'ok', 'demo:write', 'cli'], [$meta['exit_code'] ?? null, $meta['status'] ?? null, $meta['command'] ?? null, $meta['source'] ?? null], 'Exitcode, Status, Befehl, Quelle cli');
    T::check(is_int($meta['duration_ms'] ?? null) && array_key_exists('os_user', $meta), 'Dauer und OS-Benutzer');
    T::check(!str_contains(json_encode($entries) ?: '', 'Sehr-Geheim-1') && !str_contains(json_encode($entries) ?: '', 'Geheimnotiz'), 'sensible Werte stehen nirgends im Audit');

    cliRun($app, ['demo:destroy', '--yes']);
    T::same(['cli.demo:destroy', 'warning'], [$entries[1]['action'] ?? null, $entries[1]['severity'] ?? null], 'zerstörender Befehl: Audit mit warning');
    cliRun($app, ['demo:fail']);
    T::same(['warning', 1, 'broken'], [$entries[2]['severity'] ?? null, $entries[2]['metadata']['exit_code'] ?? null, $entries[2]['metadata']['code'] ?? null], 'Fehlschlag: Audit mit warning, Exitcode und Code');

    cliRun($app, ['demo:write', '--gibtsnicht']);
    T::same(3, count($entries), 'Benutzungsfehler: kein Audit');

    $throwing = cliApp(['demo:write' => new CliTestCommand(null, [], [], true)], ['audit' => static fn () => throw new RuntimeException('Datenbank weg')]);
    T::same(0, cliRun($throwing, ['demo:write'])['code'], 'ein scheiterndes Audit ändert das Ergebnis nicht');
});

T::run('Registrierung prüft Befehlsnamen', static function (): void {
    foreach (['help', 'Demo:read', 'demo:', 'demo:read:x', '1demo', 'demo read'] as $name) {
        $rejected = false;
        try {
            new Application([$name => new CliTestCommand()]);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        T::check($rejected, 'abgelehnt: ' . $name);
    }
    $app = new Application(['status' => new CliTestCommand(), 'backup:create' => new CliTestCommand(), 'a-b:c-d' => new CliTestCommand()]);
    T::same(['a-b:c-d', 'backup:create', 'status'], array_keys($app->commands()), 'gültige Namen, sortiert');
});

T::run('W2.1: Core-Befehle, Art und Ampel', static function (): void {
    $commands = array_slice(Application::coreCommands(), 0, 12, true);
    T::same(
        ['status', 'check', 'diagnose', 'maintenance:on', 'maintenance:off', 'cache:clear', 'cache:opcache-reset', 'cron:run', 'cron:status', 'queue:status', 'queue:run', 'queue:release-stale'],
        array_keys($commands),
        'die zwölf Befehle aus W2.1'
    );
    $reading = ['status', 'check', 'diagnose', 'cron:status', 'queue:status'];
    foreach ($commands as $name => $command) {
        T::same(!in_array($name, $reading, true), $command->writes(), $name . ': ' . (in_array($name, $reading, true) ? 'lesend' : 'schreibend'));
        T::check(!$command->destructive() && $command->description() !== '' && $command->preflightProfile() === null, $name . ': nicht zerstörend, mit Beschreibung, ohne Rahmen-Vorprüfung');
    }
    T::same('setting', $commands['maintenance:on']->auditCategory(), 'Wartungsmodus wird als Einstellung protokolliert');
    T::same(['all', 'pages', 'assets'], $commands['cache:clear']->options()['scope']['choices'], 'cache:clear kennt keinen Bereich opcache');

    $help = cliRun(new Application($commands, null, null, static fn (): bool => false), ['help']);
    foreach (array_keys($commands) as $name) {
        T::check(str_contains($help['out'], '  ' . $name . ' '), 'help listet ' . $name);
    }

    foreach (['0', '101', 'abc', '5x', '-1'] as $bad) {
        $code = '';
        try {
            CMS\Cli\Commands\CronRunCommand::limit(Input::parse(['cron:run', '--limit=' . $bad], static fn (): array => ['limit' => ['value' => true]]));
        } catch (UsageException $e) {
            $code = $e->errorCode;
        }
        T::same('invalid_value', $code, '--limit=' . $bad . ' ist ein Benutzungsfehler');
    }
    T::same(100, CMS\Cli\Commands\CronRunCommand::limit(Input::parse(['cron:run', '--limit=100'], static fn (): array => ['limit' => ['value' => true]])), '--limit=100 erlaubt');
    $queue = cliRun(new Application(['queue:run' => $commands['queue:run']], null, static function (): void {
    }, static fn (): bool => false), ['queue:run', '--limit=0', '--json']);
    T::same([2, 'invalid_value'], [$queue['code'], $queue['json']['errors'][0]['code'] ?? null], 'queue:run prüft --limit vor der Sperre');

    $light = new class () extends AbstractCommand {
        public int $warnings = 0;
        public int $errors = 0;

        public function description(): string
        {
            return 'Ampel';
        }

        public function options(): array
        {
            return self::EXIT_ON;
        }

        public function execute(Input $input, Output $output): RunResult
        {
            return self::trafficLight(RunResult::ok('x'), $input, $this->warnings, $this->errors);
        }
    };
    $app = new Application(['demo:light' => $light], null, null, static fn (): bool => false);
    foreach ([[0, 0, null, 0], [1, 0, null, 0], [1, 0, 'warning', 1], [1, 0, 'error', 0], [0, 1, 'error', 2], [3, 1, 'warning', 2], [0, 0, 'warning', 0]] as [$w, $e, $on, $exit]) {
        $light->warnings = $w;
        $light->errors = $e;
        $run = cliRun($app, array_merge(['demo:light', '--json'], $on !== null ? ['--exit-on=' . $on] : []));
        T::same([$exit, $exit, 'ok'], [$run['code'], $run['json']['exit_code'] ?? null, $run['json']['status'] ?? null], "Ampel {$w} Warnungen, {$e} Fehler, --exit-on=" . ($on ?? '–') . " → {$exit}, Status bleibt ok");
    }
    T::same('invalid_value', cliRun($app, ['demo:light', '--exit-on=info', '--json'])['json']['errors'][0]['code'] ?? null, '--exit-on nur warning oder error');
    $threw = false;
    try {
        RunResult::ok()->withExitCode(3);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    T::check($threw, 'withExitCode erlaubt nur 0, 1, 2');
    T::same(2, RunResult::ok()->withExitCode(2)->withDuration(5)->exitCode(), 'withDuration behält die Ampel');
});

T::run('Audit 4.3 OPS-06: OPcache-Marke wertet opcache_reset() aus und hält das Ergebnis fest', static function (): void {
    $r = CMS\Ops\OpcacheResetRequest::class;
    @mkdir(CMS\Ops\JobLock::directory(), 0775, true);
    @unlink($r::markerPath());
    @unlink($r::resultPath());
    T::same(null, $r::consume(static fn (): string => 'reset'), 'ohne Marke: nichts');

    T::check($r::request() && $r::pending(), 'request() legt die Marke an');
    $refused = $r::consume(static fn (): string => 'refused');
    T::same([false, 'refused', PHP_SAPI], [$refused['ok'] ?? null, $refused['reason'] ?? null, $refused['sapi'] ?? null], 'abgelehnt: ok false');
    T::same(false, $r::pending(), 'Marke eingelöst, auch bei Fehlschlag');
    T::same(['refused', false], [$r::lastResult()['reason'] ?? null, $r::lastResult()['ok'] ?? null], 'Ergebnis festgehalten');
    T::same('0664', sprintf('%04o', fileperms($r::resultPath()) & 0777), 'Ergebnisdatei 0664 (Gruppe darf löschen)');
    T::same(null, $r::consume(static fn (): string => 'reset'), 'zweiter Request: nichts (genau einer leert)');

    foreach (['not_loaded', 'disabled', 'reset'] as $reason) {
        $r::request();
        T::same(false, is_file($r::resultPath()), 'request() löscht das alte Ergebnis (' . $reason . ')');
        $result = $r::consume(static fn (): string => $reason);
        T::same([true, $reason], [$result['ok'] ?? null, $result['reason'] ?? null], $reason . ': ok true (nichts veraltet bzw. geleert)');
    }
    $r::request();
    T::same('refused', $r::consume(static fn (): string => 'unbekannt')['reason'] ?? null, 'unbekannter Grund gilt als abgelehnt');
    $r::request();
    T::same('refused', $r::consume(static function (): string {
        throw new RuntimeException('x');
    })['reason'] ?? null, 'Ausnahme gilt als abgelehnt');

    file_put_contents($r::resultPath(), '{kaputt');
    T::same(null, $r::lastResult(), 'kaputte Ergebnisdatei: kein Ergebnis');
    file_put_contents($r::resultPath(), '{"at":1,"ok":true,"reason":"irgendwas"}');
    T::same(null, $r::lastResult(), 'unbekannter Grund in der Datei: kein Ergebnis');

    // Symlinks an der Stelle von Marke und Ergebnis (OPS-01-Regel): das Ziel bleibt unverändert.
    $victim = rtrim(ABSPATH, '/') . '/ops06-victim.txt';
    file_put_contents($victim, 'GEHEIM');
    @unlink($r::resultPath());
    @unlink($r::markerPath());
    symlink($victim, $r::markerPath());
    T::same(false, $r::request(), 'Symlink statt Marke: request() lehnt ab');
    T::same(false, $r::pending(), 'Symlink zählt nicht als offene Marke');
    T::same(null, $r::consume(static fn (): string => 'reset'), 'Symlink als Marke: kein Reset');
    T::check(!is_link($r::markerPath()), 'Symlink als Marke wird entfernt');
    T::same('GEHEIM', file_get_contents($victim), 'Ziel der Marke unverändert');
    file_put_contents($r::markerPath(), '1');
    symlink($victim, $r::resultPath());
    $r::consume(static fn (): string => 'refused');
    T::same('GEHEIM', file_get_contents($victim), 'Symlink statt Ergebnisdatei: Ziel unverändert');
    T::same(null, $r::lastResult(), 'Ergebnis über Symlink wird nicht gelesen');
    unlink($r::resultPath());
    unlink($victim);
    T::check(str_contains($r::reasonText('refused'), 'opcache.restrict_api'), 'Text bei Ablehnung nennt opcache.restrict_api');
});

T::run('W2.1: Quelltext (OPcache-Marke, Toolbar, Diagnosebericht)', static function (): void {
    $core = dirname(__DIR__, 2) . '/CMS/';
    $bootstrap = (string) file_get_contents($core . 'core/Bootstrap.php');
    T::check(preg_match('/private function consumeOpcacheResetRequest\(\): void\s*\{\s*if \(\$this->mode === \'cli\'\) \{\s*return;/', $bootstrap) === 1, 'Bootstrap löst die Marke nur außerhalb der Konsole ein');
    // Audit 4.3 OPS-06: Bootstrap löst die Marke über OpcacheResetRequest ein (löschen, dann leeren, Ergebnis festhalten).
    T::check(str_contains($bootstrap, '\CMS\Ops\OpcacheResetRequest::consume();'), 'Bootstrap löst die Marke über OpcacheResetRequest ein');
    $request = (string) file_get_contents($core . 'core/Ops/OpcacheResetRequest.php');
    T::check(str_contains($request, 'if (!is_file($marker) || !@unlink($marker)) {' . "\n            return null;\n        }"), 'erst löschen, dann leeren: genau ein Request leert den OPcache');
    T::check(str_contains($bootstrap, "\$this->validateBundledPhpPlatform();\n        Debug::checkpoint('bootstrap.platform_validated', ['mode' => \$this->mode]);\n        \$this->consumeOpcacheResetRequest();"), 'Bootstrap ruft die Prüfung beim Start auf');
    T::same([CMS\Ops\OpcacheResetRequest::MARKER, 'opcache-reset.request'], [CMS\Cli\Commands\OpcacheResetCommand::MARKER, CMS\Ops\OpcacheResetRequest::MARKER], 'Befehl und Bootstrap nutzen dieselbe Marke');
    $toolbar = (string) file_get_contents($core . 'core/Services/AdminToolbarService.php');
    T::check(str_contains($toolbar, "if ((\$scope === 'all' && PHP_SAPI !== 'cli') || \$scope === 'opcache') {"), 'Toolbar-Bereich all leert auf der Konsole keinen OPcache');
    T::check(str_contains($toolbar, "'über die Konsole' : 'über die Admin-Toolbar'"), 'Audit-Text nennt die Konsole');
    T::check(str_contains((string) file_get_contents($core . 'admin/modules/system/SystemInfoModule.php'), 'public function buildDiagnosticReportPayload(): array'), 'Diagnosebericht ist für die Konsole erreichbar');
});

T::run('Audit 4.3 CLI-10: diagnose --output nur außerhalb des CMS-Verzeichnisses, 0600 ab dem Anlegen', static function () use ($cliRoot): void {
    // Stub nur für diesen Block: Im Hauptprozess lädt sonst niemand die echte Klasse (W2.1 liest nur ihren Quelltext).
    @mkdir($cliRoot . '/admin/modules/system', 0775, true);
    file_put_contents($cliRoot . '/admin/modules/system/SystemInfoModule.php', "<?php\nfinal class SystemInfoModule { public function buildDiagnosticReportPayload(): array { return ['manifest' => ['report_type' => 'cli-test']]; } }\n");
    $outside = sys_get_temp_dir() . '/cms-cli-diag-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($outside, 0700);
    symlink($cliRoot . '/cache', $outside . '/into-webroot');
    symlink($cliRoot . '/cache/leak.json', $outside . '/dangling.json');
    register_shutdown_function(static function () use ($outside): void {
        foreach (glob($outside . '/*') ?: [] as $entry) {
            @unlink($entry);
        }
        @rmdir($outside);
    });
    $command = new CMS\Cli\Commands\DiagnoseCommand();
    $run = static function (string $target) use ($command): array {
        try {
            $result = $command->execute(
                Input::parse(['diagnose', '--output=' . $target], static fn (string $name): ?array => $name === 'diagnose' ? $command->options() : null),
                new Output(Output::QUIET, fopen('php://memory', 'w'), fopen('php://memory', 'w'))
            );

            return [$result->status, $result->code];
        } catch (UsageException $e) {
            return ['usage', $e->errorCode];
        }
    };
    $previousUmask = umask(022);
    $cwd = (string) getcwd();
    try {
        T::same(['usage', 'output_in_webroot'], $run($cliRoot . '/diag.json'), 'Ziel direkt im CMS-Verzeichnis: Exit 2 output_in_webroot');
        T::check(!file_exists($cliRoot . '/diag.json'), 'keine Datei im CMS-Verzeichnis angelegt');
        chdir($cliRoot);
        T::same(['usage', 'output_in_webroot'], $run('rel.json'), 'relativer Pfad aus dem CMS-Verzeichnis: abgelehnt');
        chdir($cwd);
        T::check(!file_exists($cliRoot . '/rel.json'), 'relativ: keine Datei angelegt');
        T::same(['usage', 'output_in_webroot'], $run($cliRoot . '/cache/../logs/x.json'), 'Pfad mit „..“ ins CMS-Verzeichnis: abgelehnt');
        T::same(['usage', 'output_in_webroot'], $run($outside . '/into-webroot/s.json'), 'Verzeichnis-Symlink von außen ins CMS-Verzeichnis: abgelehnt');
        T::check(!file_exists($cliRoot . '/cache/s.json'), 'über den Verzeichnis-Symlink nichts geschrieben');
        T::same(['usage', 'invalid_value'], $run($outside . '/dangling.json'), 'hängender Symlink als Ziel: invalid_value');
        T::check(!file_exists($cliRoot . '/cache/leak.json'), 'hängender Symlink: sein Ziel im CMS-Verzeichnis wird nicht angelegt');
        T::same(['ok', ''], $run($outside . '/d.json'), 'Ziel außerhalb: geschrieben');
        clearstatcache();
        T::same(0600, fileperms($outside . '/d.json') & 0777, 'Bericht mit Rechten 0600');
        T::same('cli-test', json_decode((string) file_get_contents($outside . '/d.json'), true)['manifest']['report_type'] ?? null, 'Bericht enthält das JSON');
        T::same(022, umask(), 'umask danach wie vorher');
        T::same(['usage', 'invalid_value'], $run($outside . '/d.json'), 'vorhandene Datei wird nicht überschrieben');
        T::same(['error', 'output_unwritable'], $run($outside . '/fehlt/x.json'), 'fehlendes Zielverzeichnis: output_unwritable (Exit 1)');

        // Audit 4.3 CLI-10 (Nacharbeit): Pfad zwischen fopen und Nachprüfung tauschen (Prüfstelle des Befehls). Weder unlink noch
        // chmod dürfen ein fremdes Ziel treffen; gelöscht wird nur der eigene Inode.
        $victims = ['im CMS-Verzeichnis' => $cliRoot . '/cache/victim.json', 'außerhalb' => $outside . '/victim.json'];
        foreach ($victims as $where => $victim) {
            file_put_contents($victim, 'fremd');
            chmod($victim, 0644);
            $target = $outside . '/swap-' . md5($where) . '.json';
            CMS\Cli\Commands\DiagnoseCommand::useAfterOpenHook(static function (string $file) use ($victim): void {
                rename($file, $file . '.ours');
                symlink($victim, $file);
            });
            T::same(['error', 'output_unwritable'], $run($target), 'Pfad nach fopen gegen Symlink (Ziel ' . $where . ') getauscht: output_unwritable');
            clearstatcache();
            T::check(is_file($victim) && (string) file_get_contents($victim) === 'fremd', 'Symlink-Tausch (' . $where . '): fremde Datei nicht gelöscht, Inhalt unverändert');
            T::same(0644, fileperms($victim) & 0777, 'Symlink-Tausch (' . $where . '): Rechte der fremden Datei unverändert');
            T::check(is_link($target) && readlink($target) === $victim, 'Symlink-Tausch (' . $where . '): untergeschobener Link bleibt, sein Ziel wird nicht angefasst');
            @unlink($target);
            @unlink($target . '.ours');
            @unlink($victim);
        }
        $target = $outside . '/swap-file.json';
        CMS\Cli\Commands\DiagnoseCommand::useAfterOpenHook(static function (string $file): void {
            rename($file, $file . '.ours');
            file_put_contents($file, 'fremd');
            chmod($file, 0644);
        });
        T::same(['error', 'output_unwritable'], $run($target), 'Pfad nach fopen gegen fremde Datei getauscht: output_unwritable');
        clearstatcache();
        T::check((string) file_get_contents($target) === 'fremd' && (fileperms($target) & 0777) === 0644, 'fremde Datei am Pfad bleibt mit Inhalt und Rechten');
        @unlink($target);
        @unlink($target . '.ours');
        $target = $outside . '/widened.json';
        CMS\Cli\Commands\DiagnoseCommand::useAfterOpenHook(static function (string $file): void {
            chmod($file, 0640);
        });
        T::same(['error', 'output_unwritable'], $run($target), 'eigene Datei mit weiteren Rechten als 0600 (z. B. Default-ACL): output_unwritable');
        clearstatcache();
        T::check(!file_exists($target), 'eigene Datei mit weiteren Rechten wird gelöscht');
        CMS\Cli\Commands\DiagnoseCommand::useAfterOpenHook(null);
        T::same(['ok', ''], $run($outside . '/after-hook.json'), 'ohne Prüfstelle wieder geschrieben');
    } finally {
        CMS\Cli\Commands\DiagnoseCommand::useAfterOpenHook(null);
        chdir($cwd);
        umask($previousUmask);
    }
    // Die umask um das fopen lässt sich im Prozess nur am Ergebnis (0600) beobachten: Reihenfolge im Quelltext.
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Cli/Commands/DiagnoseCommand.php');
    $fopen = (int) strpos($source, "@fopen(\$file, 'x')");
    T::check($fopen > 0 && (int) strpos($source, 'umask(0077)') < $fopen, 'umask(0077) vor fopen');
    T::check(preg_match('/\bchmod\s*\(/', $source) === 0, 'Audit 4.3 CLI-10: kein chmod über den Pfad');
    T::check((int) strpos($source, '$real = realpath($file);') > $fopen && (int) strpos($source, '$real = realpath($file);') < (int) strpos($source, 'fwrite('), 'Nachprüfung (realpath, Symlink) nach fopen, vor dem Schreiben');
});

T::run('W2.1: Befehle gegen MariaDB (Testinstallation, eigener Prozess je Aufruf)', static function (): void {
    $host = (string) getenv('CMS_TEST_DB_HOST');
    if ($host === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql')) {
        T::info('übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt');

        return;
    }
    $admin = new PDO('mysql:host=' . $host . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $dbName = TestDatabasePrefix::resolve('cmscli') . getmypid();
    $root = sys_get_temp_dir() . '/cms-cli-db-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '/';
    foreach (['cache', 'logs', 'backups'] as $dir) {
        mkdir($root . $dir, 0775, true);
    }
    foreach (['core', 'admin', 'includes'] as $link) {
        symlink(dirname(__DIR__, 2) . '/CMS/' . $link, $root . $link);
    }
    $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    $admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    register_shutdown_function(static function () use ($admin, $dbName, $root): void {
        $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        shell_exec('rm -rf ' . escapeshellarg($root));
    });
    $cli = static function (string ...$args) use ($root, $dbName): array {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/harness.php') . ' ' . implode(' ', array_map('escapeshellarg', array_merge([$root, $dbName], $args)));
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr, 'json' => json_decode($stdout, true)];
    };
    $pdo = new PDO('mysql:host=' . $host . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    T::same(0, $cli('install')['code'], 'Testinstallation angelegt');

    $status = $cli('status', '--json');
    T::same([0, 'ok', 'warning', false], [$status['code'], $status['json']['status'] ?? null, $status['json']['data']['level'] ?? null, $status['json']['data']['schema']['update_required'] ?? null], 'status: Exit 0, Stufe warning, Schema aktuell', $status['stdout'] . $status['stderr']);
    T::check(in_array('Es gibt keine vollständige Sicherung.', $status['json']['warnings'] ?? [], true) && in_array('Der stündliche Cron-Lauf ist seit über zwei Stunden nicht gelaufen.', $status['json']['warnings'] ?? [], true), 'status meldet fehlende Sicherung und fehlenden Cron-Lauf');
    T::same([1, 0], [$cli('status', '--json', '--exit-on=warning')['code'], $cli('status', '--quiet', '--exit-on=error')['code']], 'status --exit-on: Warnungen ergeben 1 nur mit warning');

    // Audit 4.3 CLI-06: offener Versionsstand und Core-Downgrade bei gleichem Schema sind bei `status` Fehler der Ampel.
    $setVersion = static fn (string $v): bool => $pdo->prepare("UPDATE cms_settings SET option_value = ? WHERE option_name = 'installed_cms_version'")->execute([$v]);
    $setVersion('4.0.0');
    $pending = $cli('status', '--json', '--exit-on=error');
    T::same([2, 'error', true, false], [$pending['code'], $pending['json']['data']['level'] ?? null, $pending['json']['data']['schema']['update_required'] ?? null, $pending['json']['data']['schema']['downgrade'] ?? null], 'status: nur Versionsstand offen ist ein Fehler (CLI-06)', $pending['stdout'] . $pending['stderr']);
    T::check(in_array('Fehler: Datenbank-Update ausstehend (Version 4.0.0 → ' . CMS\Version::CURRENT . ', Schema ' . CMS\SchemaManager::SCHEMA_VERSION . ').', $pending['json']['warnings'] ?? [], true), 'status nennt den offenen Versionsstand', T::export($pending['json']['warnings'] ?? []));
    $setVersion('99.0.0');
    $down = $cli('status', '--json', '--exit-on=error');
    T::same([2, 'error', false, true], [$down['code'], $down['json']['data']['level'] ?? null, $down['json']['data']['schema']['update_required'] ?? null, $down['json']['data']['schema']['downgrade'] ?? null], 'status: Core-Downgrade bei gleichem Schema ist ein Fehler (CLI-06)', $down['stdout']);
    T::check(in_array('Fehler: Die Datenbank ist neuer als dieser Core (Version 99.0.0 > ' . CMS\Version::CURRENT . ', Schema ' . CMS\SchemaManager::SCHEMA_VERSION . ').', $down['json']['warnings'] ?? [], true), 'status nennt den Core-Downgrade', T::export($down['json']['warnings'] ?? []));
    $setVersion(CMS\Version::CURRENT);
    T::same(0, $cli('status', '--quiet', '--exit-on=error')['code'], 'status nach Zurücksetzen der Version wieder ohne Fehler');

    $pdo->exec("INSERT INTO cms_mail_queue (recipient, subject, body, status, created_at) VALUES ('a@example.test', 'S', 'B', 'pending', '2026-01-01 10:00:00')");
    $pdo->exec("INSERT INTO cms_mail_queue (recipient, subject, body, status, error_category, created_at) VALUES ('b@example.test', 'S', 'B', 'failed', 'stale_lock', NOW())");
    $queue = $cli('queue:status', '--json');
    T::same([1, 1, '2026-01-01', 1], [$queue['json']['data']['pending'] ?? null, $queue['json']['data']['failed'] ?? null, substr((string) ($queue['json']['data']['oldest_pending_at'] ?? ''), 0, 10), $queue['json']['data']['poisoned'] ?? null], 'queue:status: Zählung, ältester offener Eintrag (Zeitzone der Sitzung), abgebrochene Einträge', $queue['stdout']);
    $status = $cli('status', '--json');
    T::check(count(array_filter($status['json']['warnings'] ?? [], static fn (string $w): bool => str_contains($w, 'Mail-Warteschlange') || str_contains($w, 'endgültig fehlgeschlagen'))) === 2, 'status meldet die alte Mail und die abgebrochene');
    $pdo->exec("INSERT INTO cms_mail_queue (recipient, subject, body, status, attempts, max_attempts, locked_at, created_at) VALUES ('c@example.test', 'S', 'B', 'processing', 1, 3, DATE_SUB(NOW(), INTERVAL 2 HOUR), NOW())");
    T::same(1, $cli('queue:release-stale', '--json')['json']['data']['released'] ?? null, 'queue:release-stale gibt den hängenden Eintrag frei');

    $on = $cli('maintenance:on', '--message=<b>x</b><p>Wartung</p>', '--json');
    T::same([0, '1', 'x<p>Wartung</p>'], [
        $on['code'],
        $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'maintenance_mode'")->fetchColumn(),
        $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'maintenance_message'")->fetchColumn(),
    ], 'maintenance:on setzt Modus und bereinigte Nachricht');
    T::same(true, $cli('status', '--json')['json']['data']['maintenance'] ?? null, 'status zeigt den Wartungsmodus');
    T::same(0, $cli('maintenance:off', '--quiet')['code'], 'maintenance:off');
    $audit = $pdo->query("SELECT action, severity, description, metadata FROM cms_audit_log WHERE action LIKE '%maintenance%' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    T::same(['system.maintenance.enabled', 'cli.maintenance:on', 'system.maintenance.disabled', 'cli.maintenance:off'], array_column($audit, 'action'), 'Audit: Fachereignis und Konsolenlauf je Befehl');
    T::same('Wartungsmodus über die Konsole eingeschaltet.', $audit[0]['description'] ?? null, 'Fachereignis nennt die Konsole');
    T::same('cli', json_decode((string) ($audit[0]['metadata'] ?? ''), true)['source'] ?? null, 'Fachereignis trägt die Quelle cli');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action IN ('cli.status', 'cli.queue:status', 'cli.check')")->fetchColumn(), 'lesende Befehle schreiben kein Audit');

    $marker = $cli('cache:opcache-reset', '--json');
    T::check($marker['code'] === 0 && is_file($root . 'cache/locks/opcache-reset.request'), 'cache:opcache-reset legt die Marke im Sperrverzeichnis an');
    T::same(true, $cli('status', '--json')['json']['data']['opcache_reset_pending'] ?? null, 'status zeigt die offene Marke');
    // Audit 4.3 OPS-06: Ein Web-Request hat die Marke eingelöst, der Reset wurde abgelehnt.
    unlink($root . 'cache/locks/' . CMS\Ops\OpcacheResetRequest::MARKER);
    $resultFile = $root . 'cache/locks/' . CMS\Ops\OpcacheResetRequest::RESULT;
    file_put_contents($resultFile, (string) json_encode(['at' => time(), 'ok' => false, 'reason' => 'refused', 'sapi' => 'fpm-fcgi']));
    $refusedStatus = $cli('status', '--json');
    $opcacheWarnings = static fn (array $run): array => array_values(array_filter((array) ($run['json']['warnings'] ?? []), static fn ($w): bool => str_contains((string) $w, 'OPcache-Reset')));
    T::same([false, false, 'refused', 'fpm-fcgi'], [$refusedStatus['json']['data']['opcache_reset_pending'] ?? null, $refusedStatus['json']['data']['opcache_reset_last']['ok'] ?? null, $refusedStatus['json']['data']['opcache_reset_last']['reason'] ?? null, $refusedStatus['json']['data']['opcache_reset_last']['sapi'] ?? null], 'status: letzter Reset abgelehnt', $refusedStatus['stdout']);
    T::same(['Der letzte OPcache-Reset im Webserver ist fehlgeschlagen: opcache_reset() wurde abgelehnt, etwa durch opcache.restrict_api.'], $opcacheWarnings($refusedStatus), 'status warnt nach abgelehntem Reset');
    T::same(1, $cli('status', '--json', '--exit-on=warning')['code'], 'status --exit-on=warning: 1 nach abgelehntem Reset');
    file_put_contents($resultFile, (string) json_encode(['at' => time(), 'ok' => true, 'reason' => 'not_loaded', 'sapi' => 'fpm-fcgi']));
    $notLoaded = $cli('status', '--json');
    T::same(['not_loaded', []], [$notLoaded['json']['data']['opcache_reset_last']['reason'] ?? null, $opcacheWarnings($notLoaded)], 'OPcache im Webserver nicht geladen: Ergebnis ohne Warnung');
    file_put_contents($resultFile, (string) json_encode(['at' => time(), 'ok' => false, 'reason' => 'refused', 'sapi' => 'fpm-fcgi']));
    T::same(0, $cli('cache:opcache-reset', '--quiet')['code'], 'cache:opcache-reset erneut');
    $again = $cli('status', '--json');
    T::same([false, true, null, []], [is_file($resultFile), $again['json']['data']['opcache_reset_pending'] ?? null, array_key_exists('opcache_reset_last', (array) ($again['json']['data'] ?? [])) ? $again['json']['data']['opcache_reset_last'] : 'fehlt', $opcacheWarnings($again)], 'neue Marke: altes Ergebnis gelöscht, keine Warnung', $again['stdout']);
    T::same(0, $cli('cache:clear', '--scope=pages', '--quiet')['code'], 'cache:clear --scope=pages');
    $cron = $cli('cron:run', '--task=nope', '--json');
    T::same([2, 'invalid_value'], [$cron['code'], $cron['json']['errors'][0]['code'] ?? null], 'cron:run mit unbekannter Aufgabe: Benutzungsfehler');
    T::same([0, '0 * * * *'], [$cli('cron:status', '--json')['code'], $cli('cron:status', '--json')['json']['data']['hourly_expression'] ?? null], 'cron:status');
    $check = $cli('check', '--json');
    T::check(in_array($check['code'], [0, 3], true) && isset($check['json']['data']['checks']['database'], $check['json']['data']['checks']['schema']), 'check: Ergebnis der Vorprüfung mit Datenbank und Schema', $check['stdout']);
    T::same('ok (' . CMS\SchemaManager::SCHEMA_VERSION . ')', $check['json']['data']['checks']['schema'] ?? null, 'check: Schema aktuell ok');

    // Audit 4.3 CLI-10: Ziel außerhalb des CMS-Verzeichnisses (ABSPATH des Harness ist $root).
    $reportDir = rtrim($root, '/') . '-out';
    @mkdir($reportDir, 0700);
    register_shutdown_function(static function () use ($reportDir): void {
        @unlink($reportDir . '/diagnose.json');
        @rmdir($reportDir);
    });
    T::same([2, 'output_in_webroot'], [($r = $cli('diagnose', '--output=' . $root . 'x.json', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'diagnose --output im CMS-Verzeichnis: Exit 2 output_in_webroot');
    T::check(!file_exists($root . 'x.json'), 'kein Bericht im CMS-Verzeichnis');
    $report = $reportDir . '/diagnose.json';
    $diagnose = $cli('diagnose', '--output=' . $report, '--json');
    $decoded = json_decode((string) @file_get_contents($report), true);
    T::check($diagnose['code'] === 0 && isset($decoded['manifest']['report_type']) && (fileperms($report) & 0777) === 0600, 'diagnose --output schreibt den Bericht mit 0600', $diagnose['stdout']);
    T::same([2, 'invalid_value'], [$cli('diagnose', '--output=' . $report, '--json')['code'], 'invalid_value'], 'diagnose überschreibt keine vorhandene Datei');
});

T::run('W2.2: Befehle für Schema, Update und Sicherung (Art, Vorprüfung, Übersetzung der Ergebnisse)', static function (): void {
    $all = Application::coreCommands();
    $w22 = array_slice($all, 12, 8, true);
    T::same(['schema:status', 'schema:update', 'update:check', 'update:preflight', 'backup:create', 'backup:list', 'backup:verify', 'backup:offsite-retry'], array_keys($w22), 'die acht Befehle aus W2.2');
    $writing = ['schema:update', 'backup:create', 'backup:offsite-retry'];
    $profiles = ['schema:update' => 'schema', 'backup:create' => 'backup'];
    foreach ($w22 as $name => $command) {
        T::same(in_array($name, $writing, true), $command->writes(), $name . ': ' . (in_array($name, $writing, true) ? 'schreibend' : 'lesend'));
        T::same($profiles[$name] ?? null, $command->preflightProfile(), $name . ': Vorprüfung ' . ($profiles[$name] ?? 'keine'));
        T::check(!$command->destructive() && $command->description() !== '', $name . ': nicht zerstörend, mit Beschreibung');
    }
    T::same(['full', 'database'], $w22['backup:create']->options()['type']['choices'], 'backup:create --type=full|database');
    T::same(['name' => true], array_map(static fn (array $a): bool => !empty($a['required']), $w22['backup:verify']->arguments()), 'backup:verify verlangt <name>');

    // Ergebnis von DatabaseUpdateRunner::run()
    $before = ['downgrade_detected' => false];
    $map = static fn (array $legacy): array => [($r = CMS\Cli\Commands\SchemaUpdateCommand::toRunResult($legacy))->status, $r->code, $r->exitCode()];
    T::same(['ok', '', 0], $map(['success' => true, 'message' => 'ok', 'before' => $before, 'after' => $before]), 'Update gelungen: Exit 0');
    T::same(['busy', 'lock_active', 75], $map(['success' => false, 'error_code' => 'lock_active', 'message' => 'läuft', 'before' => $before, 'after' => $before]), 'Sperre belegt: Exit 75');
    T::same(['error', 'lock_unavailable', 1], $map(['success' => false, 'error_code' => 'lock_unavailable', 'message' => 'x', 'before' => $before, 'after' => $before]), 'Sperrdatei nicht anlegbar: Exit 1');
    T::same(['blocked', 'schema_downgrade', 3], $map(['success' => false, 'message' => 'Downgrade', 'before' => ['downgrade_detected' => true], 'after' => []]), 'Downgrade: Exit 3');
    T::same(['error', 'schema_update_failed', 1], $map(['success' => false, 'message' => 'Migration', 'before' => $before, 'after' => $before]), 'Migration gescheitert: Exit 1');
    T::same(['before', 'after'], array_keys(CMS\Cli\Commands\SchemaUpdateCommand::toRunResult(['success' => true, 'before' => [], 'after' => [], 'message' => 'x'])->data), 'data enthält Stand vorher und nachher');

    // schema:status
    [$message, $warnings, $errors] = CMS\Cli\Commands\SchemaStatusCommand::describe(['installed_schema_version' => 'v27', 'target_schema_version' => 'v27']);
    T::same(['Schema v27 ist aktuell.', [], 0], [$message, $warnings, $errors], 'aktuelles Schema ohne Befund');
    [$message, $warnings, $errors] = CMS\Cli\Commands\SchemaStatusCommand::describe(['installed_schema_version' => 'v26', 'target_schema_version' => 'v27', 'schema_update_required' => true, 'schema_missing' => ['table:a', 'column:b.c']]);
    T::check(str_contains($message, 'v26 → v27') && count($warnings) === 2 && str_contains($warnings[1], 'table:a, column:b.c') && $errors === 0, 'ausstehendes Update: Warnung mit fehlenden Elementen', T::export($warnings));
    [, , $errors] = CMS\Cli\Commands\SchemaStatusCommand::describe(['installed_schema_version' => 'v29', 'target_schema_version' => 'v27', 'downgrade_detected' => true]);
    T::same(1, $errors, 'Downgrade zählt als Fehler (Ampel rot)');
    // W5.2: Nach dem Dateitausch hebt der erste Prozess das Schema an; offen ist dann nur der Versionsstand (vorher „v28 → v28“).
    [$message, $warnings] = CMS\Cli\Commands\SchemaStatusCommand::describe(['installed_version' => '4.2.0', 'target_version' => '4.3.0', 'installed_schema_version' => 'v28', 'target_schema_version' => 'v28', 'version_update_required' => true]);
    T::same(['Datenbank-Update ausstehend (Version 4.2.0 → 4.3.0, Schema v28).', 1], [$message, count($warnings)], 'nur Versionsstand offen: Meldung nennt die Version');
    [$message, $warnings] = CMS\Cli\Commands\SchemaStatusCommand::describe(['installed_schema_version' => 'v28', 'target_schema_version' => 'v28', 'schema_update_required' => true, 'schema_missing' => ['index:alert_state.idx_open']]);
    T::same(['Datenbank-Update ausstehend (Schema v28 unvollständig).', 2], [$message, count($warnings)], 'Schema gleich, aber Lücken: „unvollständig“ mit den fehlenden Elementen');
    // Audit 4.3 CLI-06: Core-Downgrade bei gleichem Schema nennt die Version (vorher „v28 > v28“).
    [$message, , $errors] = CMS\Cli\Commands\SchemaStatusCommand::describe(['installed_version' => '4.3.2', 'target_version' => '4.3.1', 'installed_schema_version' => 'v28', 'target_schema_version' => 'v28', 'downgrade_detected' => true]);
    T::same(['Die Datenbank ist neuer als dieser Core (Version 4.3.2 > 4.3.1, Schema v28).', 1], [$message, $errors], 'Core-Downgrade bei gleichem Schema: Meldung nennt die Version (CLI-06)');
    [$message] = CMS\Cli\Commands\SchemaStatusCommand::describe(['installed_schema_version' => 'v29', 'target_schema_version' => 'v27', 'downgrade_detected' => true]);
    T::same('Die Datenbank ist neuer als dieser Core (v29 > v27).', $message, 'Schema-Downgrade: Meldung wie bisher');

    // update:preflight
    $row = static fn (string $key, string $status, string $code = ''): array => ['key' => $key, 'label' => strtoupper($key), 'current' => 'c', 'required' => 'r', 'status' => $status, 'instruction' => 'tun', 'code' => $code, 'path' => '/geheim/pfad'];
    $input = Input::parse(['update:preflight'], static fn (): array => ['exit-on' => ['value' => true, 'choices' => ['warning', 'error']]]);
    $ok = CMS\Cli\Commands\UpdatePreflightCommand::evaluate(
        ['checks' => [$row('php', 'ok'), $row('signature', 'info'), $row('path:cache', 'ok'), $row('disk', 'warning', 'disk_low')]],
        ['ready' => true, 'checks' => [$row('path:cache', 'blocked', 'path_not_writable')], 'blocking_messages' => []],
        ['update_available' => true, 'current_version' => '4.3.0', 'latest_version' => '4.3.1'],
        $input
    );
    T::same(['ok', 0, true], [$ok->status, $ok->exitCode(), $ok->data['ready']], 'ohne Sperre: Exit 0');
    T::same(['php', 'signing', 'path:cache', 'disk', 'core.path:cache'], array_keys($ok->data['checks']), 'Paketzeilen mit Präfix core., Signaturzeile als signing (sonst redigiert)');
    T::same('info (c)', $ok->toArray()['data']['checks']['signing'] ?? null, 'Signaturzeile bleibt nach der Redaktion lesbar');
    T::same(['DISK: tun'], $ok->warnings, 'Warnungen der Vorprüfung');
    T::check(!str_contains((string) json_encode($ok->toArray()), '/geheim/pfad'), 'keine Pfade in der Ausgabe');
    $blocked = CMS\Cli\Commands\UpdatePreflightCommand::evaluate(
        ['checks' => [$row('php', 'ok'), $row('update_lock', 'blocked', 'update_in_progress')]],
        ['ready' => false, 'checks' => [], 'blocking_messages' => ['UPDATE_LOCK: tun']],
        [],
        $input
    );
    T::same(['blocked', 'update_in_progress', 3, 'UPDATE_LOCK: tun'], [$blocked->status, $blocked->code, $blocked->exitCode(), $blocked->message], 'Sperre: Exit 3 mit dem Code der ersten sperrenden Zeile');

    // backup:verify
    $report = static fn (array $checks, array $dry = [], string $summary = 'ok'): array => [
        'backup' => ['name' => 'full_backup_x'], 'summary' => ['status' => $summary], 'checks' => $checks, 'table_probes' => [['table' => 'cms_users', 'status' => 'ok']], 'restore_dry_run' => $dry,
    ];
    $verified = CMS\Cli\Commands\BackupVerifyCommand::evaluate($report([['label' => 'Manifest', 'status' => 'ok', 'current' => 'da']], ['requested' => true, 'performed' => true, 'status' => 'ok', 'tables' => [['table' => 'cms_users', 'status' => 'ok', 'live_rows' => 2, 'restored_rows' => 2]]]));
    T::same(['ok', 0, [], ['cms_users' => 'ok'], true], [$verified->status, $verified->exitCode(), $verified->warnings, $verified->data['tables'], $verified->data['restore_test']['performed']], 'einwandfreie Sicherung: Exit 0');
    $deviation = CMS\Cli\Commands\BackupVerifyCommand::evaluate($report([], ['requested' => true, 'performed' => true, 'status' => 'warning', 'message' => 'x', 'tables' => [['table' => 'cms_settings', 'status' => 'warning', 'live_rows' => 10, 'restored_rows' => 5]]], 'warning'));
    T::check($deviation->exitCode() === 0 && str_contains($deviation->warnings[0] ?? '', 'cms_settings (aktuell 10, Sicherung 5)'), 'abweichende Zeilenzahlen: Hinweis mit Tabelle und Zahlen, Exit 0', T::export($deviation->warnings));
    $invalid = CMS\Cli\Commands\BackupVerifyCommand::evaluate($report([['label' => 'Datenbank-Dump SHA-256', 'status' => 'blocked', 'detail' => 'Prüfsumme weicht ab']], [], 'blocked'));
    T::same(['error', 'backup_invalid', 1], [$invalid->status, $invalid->code, $invalid->exitCode()], 'sperrende Prüfung: Exit 1, backup_invalid');
    T::check(str_contains($invalid->message, 'Datenbank-Dump SHA-256: Prüfsumme weicht ab'), 'Meldung nennt die sperrende Prüfung');
    $broken = CMS\Cli\Commands\BackupVerifyCommand::evaluate($report([], ['requested' => true, 'performed' => false, 'status' => 'blocked', 'message' => 'Import gescheitert', 'tables' => []], 'blocked'));
    T::check($broken->code === 'backup_invalid' && str_contains($broken->message, 'Probe-Wiederherstellung: Import gescheitert'), 'gescheiterte Probe-Wiederherstellung sperrt');

    $definitions = static fn (string $name): ?array => isset($all[$name]) ? $all[$name]->options() : null;
    foreach (['../etc', 'ab', 'a b', '.hidden', str_repeat('a', 122)] as $bad) {
        $code = '';
        try {
            CMS\Cli\Commands\BackupVerifyCommand::backupName(Input::parse(['backup:verify', $bad], $definitions));
        } catch (UsageException $e) {
            $code = $e->errorCode;
        }
        T::same('invalid_value', $code, 'Name „' . substr($bad, 0, 12) . '“ ist ein Benutzungsfehler');
    }
    T::same('full_backup_2026-12-14_08-00-00', CMS\Cli\Commands\BackupVerifyCommand::backupName(Input::parse(['backup:verify', 'full_backup_2026-12-14_08-00-00'], $definitions)), 'gültiger Name');
    $app = new Application(['backup:verify' => $all['backup:verify'], 'backup:list' => $all['backup:list']], static function (): void {
    }, static function (): void {
    }, static fn (): bool => false);
    T::same([2, 'missing_argument'], [($r = cliRun($app, ['backup:verify', '--json']))['code'], $r['json']['errors'][0]['code'] ?? null], 'backup:verify ohne Namen: Exit 2');
    T::same([2, 'invalid_value'], [($r = cliRun($app, ['backup:list', '--limit=101', '--json']))['code'], $r['json']['errors'][0]['code'] ?? null], 'backup:list --limit=101: Exit 2');

    // Audit für Einstiege außerhalb der Konsole (update.php)
    $entries = [];
    Application::recordAudit('schema:update', $all['schema:update'], Input::parse(['schema:update'], static fn (): array => []), RunResult::ok('x')->withDuration(7), static function (string $category, string $action, string $message, array $metadata, string $severity) use (&$entries): void {
        $entries[] = [$category, $action, $severity, $metadata['entry'] ?? null, $metadata['exit_code'], $metadata['duration_ms']];
    }, ['entry' => 'update.php']);
    T::same([['system', 'cli.schema:update', 'info', 'update.php', 0, 7]], $entries, 'recordAudit: ein Eintrag cli.schema:update mit entry=update.php');
    $update = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/update.php');
    T::check(str_contains($update, "OpsContext::forProcess('cli', \$statusOnly ? 'schema:status' : 'schema:update')") && str_contains($update, "['entry' => 'update.php']"), 'update.php setzt den Kontext cli und schreibt beim Lauf das Audit');
    T::check(str_contains($update, "(\$result['error_code'] ?? '') === 'lock_active' ? 75 : 1"), 'update.php: Exitcodes wie bisher');
    // Audit 4.3 OPS-10 (4.3.3): root-Sperre vor dem Öffnen der Datenbank, Vorprüfung schema beim Lauf.
    $rootAt = strpos($update, 'Application::rootCheck(');
    T::check($rootAt !== false && $rootAt < (int) strpos($update, 'new DatabaseUpdateRunner('), 'update.php: root-Sperre vor dem Öffnen der Datenbank');
    T::check(str_contains($update, "Preflight::run('schema')"), 'update.php: Vorprüfung schema');
});

T::run('Audit 4.3 OPS-03: Steuerzeichen in der Textausgabe, Version aus der Update-Quelle', static function (): void {
    $capture = static function (string $mode, \Closure $fn): array {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $fn(new Output($mode, $out, $err));
        rewind($out);
        rewind($err);

        return [(string) stream_get_contents($out), (string) stream_get_contents($err)];
    };
    $message = "Meldung ü → \e]0;titel\x07\e[2J";
    $okResult = RunResult::ok($message, ["sch\e[31mlüssel" => 'x', 'c1' => "a\u{009B}31mb", 'nl' => "4.4.0\nupdate_available: nein", 'liste' => ["k\e[1m" => "v\e[1m"]], ["Warn\e[5mung"]);
    $failed = RunResult::failure(RunResult::ERROR, 'failed', "Fehl\e]8;;http://x\e\\er");
    [$stdout, $stderr] = $capture(Output::TEXT, static function (Output $o) use ($okResult, $failed): void {
        $o->result('demo:x', $okResult, '4.3.1', 'v28');
        $o->result('demo:x', $failed, '4.3.1', 'v28');
        $o->notice("No\e[2Jtiz");
        $o->progress("Fort\rschritt");
        $o->line("Zei\x1bLe");
    });
    $withoutLineEnds = str_replace("\n", '', $stdout . $stderr);
    T::check(preg_match('/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/', $withoutLineEnds) === 0, 'keine Steuerzeichen außer dem Zeilenende auf STDOUT und STDERR', T::export($stdout . $stderr));
    T::check(preg_match('/^update_available: nein$/m', $stdout) === 0, 'Zeilenumbruch im Wert erzeugt keine eigene Zeile');
    T::check(str_contains($stdout, 'Meldung ü → ') && str_contains($stdout, 'nl: 4.4.0 update_available: nein'), 'Umlaute und Pfeil bleiben, LF wird Leerzeichen', $stdout);
    T::check(str_contains($stderr, 'Hinweis: No [2Jtiz') && str_contains($stderr, 'Fehler (failed): Fehl') && str_contains($stderr, 'Fort schritt'), 'Hinweis, Fehler und Fortschritt bereinigt', $stderr);
    T::same("a\tb", Output::clean("a\tb"), 'Tab bleibt');
    T::same('x y', Output::clean("x\xC2\x9By"), 'C1 als UTF-8 wird ersetzt');
    T::same("ü → – „x“ \u{00A0}", Output::clean("ü → – „x“ \u{00A0}"), 'Umlaut, Pfeil, Gedankenstrich, Anführungszeichen und NBSP bleiben');
    [$json] = $capture(Output::JSON, static function (Output $o) use ($okResult): void {
        $o->result('demo:x', $okResult, '4.3.1', 'v28');
    });
    T::same($message, json_decode($json, true)['message'] ?? null, 'JSON bleibt exakt, auch mit ESC');

    $pick = static fn (RunResult $r): array => [$r->status, $r->code, $r->exitCode(), $r->data['latest_version'] ?? null, $r->data['update_available'] ?? null];
    $check = static fn (string|int|null $latest, bool $available = true, bool $critical = false): RunResult => CMS\Cli\Commands\UpdateCheckCommand::evaluate(['current_version' => '4.3.1', 'latest_version' => $latest, 'update_available' => $available, 'critical' => $critical]);
    $valid = $check('4.4.0');
    T::same(['ok', '', 0, '4.4.0', true], $pick($valid), 'gültige Version: ok');
    T::same('Core-Update verfügbar: 4.3.1 → 4.4.0.', $valid->message, 'Meldung nennt die Version');
    T::same(['ok', '', 0, '4.4.0-rc.1', true], $pick($check('4.4.0-rc.1')), 'Vorabversion bleibt gültig');
    foreach (['V4.4.0', 'v4.4.0'] as $tag) {
        T::same('Core-Update verfügbar: 4.3.1 → 4.4.0.', $check($tag)->message, $tag . ' (GitHub-Tag) wird ohne Präfix gemeldet');
    }
    $evil = $check("4.4.0\e]0;x\x07");
    T::same(['error', 'update_version_invalid', 1, null, false], $pick($evil), 'Escape in der Version: update_version_invalid, Exit 1');
    T::check(!str_contains($evil->message, "\e"), 'Meldung ohne Escape');
    T::same('4.4.0', $check(" 4.4.0\n")->data['latest_version'] ?? null, 'Leerraum am Rand wird entfernt');
    foreach (['4.4', "4.4.0\nupdate_available: nein", '4.4.0.1'] as $bad) {
        T::same('update_version_invalid', $check($bad)->code, 'ungültige Version ' . T::export($bad) . ' mit Update: Fehler');
    }
    $noUpdate = $check('4.4', false);
    T::same(['ok', '', 0, null, false], $pick($noUpdate), 'ungültige Version ohne Update: ok, Version leer');
    T::same(['Die Update-Quelle meldet keine gültige Versionsnummer (x.y.z).'], $noUpdate->warnings, 'ungültige Version ohne Update: Hinweis');
    T::same('Kein Core-Update verfügbar (installiert 4.3.1).', $check('4.3.1', false)->message, 'gleiche Version: kein Update');
    T::same(['Kritisches Update: zeitnah installieren (Updates).'], $check('4.4.0', true, true)->warnings, 'kritisches Update weiter mit Hinweis');
    $updateService = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/UpdateService.php');
    T::check(str_contains($updateService, "ltrim(\$release['tag_name'] ?? \$currentVersion, 'vV')"), 'GitHub-Weg: Tags mit großem V (V4.2.0) werden wie v behandelt');
});

T::run('4.4.0 V44-07: backup:run-due (schreibend, Ergebnis in Exitcodes übersetzt)', static function (): void {
    $command = Application::coreCommands()['backup:run-due'];
    T::same([true, false, null], [$command->writes(), $command->destructive(), $command->preflightProfile()], 'schreibend, nicht zerstörend, keine Vorprüfung ohne fälligen Termin');
    $instance = new ReflectionProperty(CMS\Services\Backup\BackupScheduleService::class, 'instance');
    $plan = ['frequency' => 'daily', 'time' => '00:00', 'since' => 1];
    $next = [];
    $backups = new class ($next) {
        public function __construct(public array $next)
        {
        }

        public function createBackupWithOrigin(string $type, string $origin): array
        {
            return $this->next;
        }
    };
    $run = static function (array $plans) use ($command, $instance, $backups): RunResult {
        $store = ['plans' => $plans + ['verify_weekly' => false]];
        $instance->setValue(null, new CMS\Services\Backup\BackupScheduleService($backups, static function (string $key) use (&$store): mixed {
            return $store[$key] ?? null;
        }, static function (string $key, mixed $value) use (&$store): bool {
            $store[$key] = $value;

            return true;
        }, null, static fn (): bool => true));
        try {
            return $command->execute(Input::parse(['backup:run-due'], static fn (string $name): ?array => $command->options()), new Output(Output::QUIET, fopen('php://memory', 'w'), fopen('php://memory', 'w')));
        } finally {
            $instance->setValue(null, null);
        }
    };
    $none = $run([]);
    T::same([0, 'Keine Sicherung fällig.'], [$none->exitCode(), $none->message], 'ohne Plan: Exit 0');
    $backups->next = ['success' => false, 'error' => 'belegt', 'error_code' => 'lock_active'];
    T::same([75, 'lock_active'], [$run(['database' => $plan])->exitCode(), $run(['database' => $plan])->code], 'andere Sicherung läuft: Exit 75');
    $backups->next = ['success' => false, 'error' => 'kaputt'];
    T::same([1, 'backup_failed'], [$run(['database' => $plan])->exitCode(), $run(['database' => $plan])->code], 'gescheitert: Exit 1');
});

T::run('Audit 4.3 CLI-12: backup:create --offsite bei belegter Sperre backup (Exit 75 statt 1)', static function (): void {
    // Sicherung gelingt (Unterklasse ohne Datenbank), Offsite-Ziel vollständig, automatisches Kopieren aus.
    $fake = new class () extends CMS\Services\BackupService {
        public function __construct()
        {
        }

        public function createStandaloneDatabaseBackup(): array
        {
            return ['success' => true, 'name' => 'database_backup_2026-01-01_00-00-00', 'manifest' => ['size' => 1234]];
        }
    };
    $backupInstance = new ReflectionProperty(CMS\Services\BackupService::class, 'instance');
    $offsiteInstance = new ReflectionProperty(CMS\Services\Backup\OffsiteBackupService::class, 'instance');
    $loader = new ReflectionProperty(CMS\Services\Backup\OffsiteBackupService::class, 'settingsLoader');
    $target = ['enabled' => false, 'endpoint' => 's3.example.test', 'region' => 'eu-central-1', 'bucket' => 'sicherung', 'access_key' => 'AK', 'secret_key' => 'SK'];
    $offsite = (new ReflectionClass(CMS\Services\Backup\OffsiteBackupService::class))->newInstanceWithoutConstructor();
    $loader->setValue($offsite, static fn (): array => $target);
    $backupInstance->setValue(null, $fake);
    $offsiteInstance->setValue(null, $offsite);
    $command = new CMS\Cli\Commands\BackupCreateCommand();
    $run = static fn (): RunResult => $command->execute(
        Input::parse(['backup:create', '--type=database', '--offsite'], static fn (string $name): ?array => $name === 'backup:create' ? $command->options() : null),
        new Output(Output::QUIET, fopen('php://memory', 'w'), fopen('php://memory', 'w'))
    );
    $hold = CMS\Ops\JobLock::acquire('backup', 60, 'test:cli12');
    try {
        T::check($hold !== null, 'Sperre backup im Test gehalten');
        $busy = $run();
        T::same(['busy', 'lock_active', 75], [$busy->status, $busy->code, $busy->exitCode()], 'backup:create --offsite bei belegter Sperre: Exit 75, lock_active', $busy->message);
        T::same('database_backup_2026-01-01_00-00-00', $busy->data['name'] ?? null, 'Name der lokalen Sicherung bleibt in data');
        T::check(str_contains($busy->message, 'backup:offsite-retry'), 'Meldung nennt das Nachholen', $busy->message);
        $hold?->release();
        $hold = null;
        // Gegenprobe: unvollständiges Ziel bleibt ein Fehler (Exit 1).
        $loader->setValue($offsite, static fn (): array => ['secret_key' => ''] + $target);
        $failed = $run();
        T::same(['error', 'offsite_not_configured', 1], [$failed->status, $failed->code, $failed->exitCode()], 'Gegenprobe: Ziel unvollständig bleibt Exit 1');
    } finally {
        $hold?->release();
        $backupInstance->setValue(null, null);
        $offsiteInstance->setValue(null, null);
    }
});

T::run('W2.3: Befehle für Suche, Sitemap, Webhooks, Aufbewahrung und Konten (Art, Budget, Passwort-Eingabe)', static function (): void {
    require_once dirname(__DIR__, 2) . '/CMS/core/WP_Error.php';
    $all = Application::coreCommands();
    $w23 = array_slice($all, 21, 8, true);
    T::same(['search:reindex', 'sitemap:regenerate', 'webhooks:deliver', 'retention:run', 'user:create', 'user:reset-password', 'user:unlock', 'user:mfa-reset'], array_keys($w23), 'die acht Befehle aus W2.3');
    $categories = ['sitemap:regenerate' => 'setting', 'user:create' => 'user', 'user:reset-password' => 'user', 'user:unlock' => 'security', 'user:mfa-reset' => 'security'];
    foreach ($w23 as $name => $command) {
        T::check(($command->writes() || $command->destructive()) && $command->preflightProfile() === null && $command->description() !== '', $name . ': schreibend, ohne Vorprüfung, mit Beschreibung');
        T::same($name === 'user:mfa-reset', $command->destructive(), $name . ': ' . ($name === 'user:mfa-reset' ? 'zerstörend' : 'nicht zerstörend'));
        T::same($categories[$name] ?? 'system', $command->auditCategory(), $name . ': Audit-Kategorie ' . ($categories[$name] ?? 'system'));
    }
    foreach (['search:reindex', 'webhooks:deliver'] as $name) {
        T::check(isset($w23[$name]->options()['max-seconds']), $name . ' hat --max-seconds');
    }
    foreach (['user:create', 'user:reset-password'] as $name) {
        T::check(isset($w23[$name]->options()['password-stdin']) && !isset($w23[$name]->options()['password']), $name . ': nur --password-stdin, keine Option --password');
    }
    // Audit 4.3 CLI-04/CLI-05: --ip nimmt einen Wert (kein reiner Schalter), die Schalter von user:mfa-reset nehmen keinen.
    // Audit 4.3 REST-05 (4.3.3): --ldap für Verzeichniskonten ohne lokales Konto; --user ist dafür nicht mehr Pflicht.
    T::same(['user', 'ldap', 'ip'], array_keys($w23['user:unlock']->options()), 'user:unlock: Optionen --user, --ldap und --ip');
    T::check(!empty($w23['user:unlock']->options()['ip']['value']) && !empty($w23['user:unlock']->options()['ldap']['value']), 'user:unlock: --ip verlangt eine Adresse, --ldap einen Namen oder DN');
    T::check(empty($w23['user:unlock']->options()['user']['required']), 'user:unlock: --user ist keine Pflichtoption (Prüfung in execute())');
    $mfaOptions = $w23['user:mfa-reset']->options();
    T::check(isset($mfaOptions['keep-passkeys'], $mfaOptions['revoke-passkeys'], $mfaOptions['end-sessions']) && empty($mfaOptions['keep-passkeys']['value']) && empty($mfaOptions['revoke-passkeys']['value']) && empty($mfaOptions['end-sessions']['value']), 'user:mfa-reset: Schalter --keep-passkeys, --revoke-passkeys (Kompatibilität) und --end-sessions');
    T::check(str_contains((string) ($mfaOptions['revoke-passkeys']['description'] ?? ''), 'veraltet'), 'user:mfa-reset: --revoke-passkeys als veraltet beschrieben (seit 4.3.3 Standard)');

    // --max-seconds
    $definitions = static fn (string $name): ?array => isset($all[$name]) ? $all[$name]->options() : null;
    T::same([null, 1, 86400], [
        AbstractCommand::maxSeconds(Input::parse(['search:reindex'], $definitions)),
        AbstractCommand::maxSeconds(Input::parse(['search:reindex', '--max-seconds=1'], $definitions)),
        AbstractCommand::maxSeconds(Input::parse(['search:reindex', '--max-seconds=86400'], $definitions)),
    ], '--max-seconds: ohne Angabe kein Budget, 1 bis 86400');
    foreach (['0', '86401', '-5', '1.5', 'abc'] as $bad) {
        $code = '';
        try {
            AbstractCommand::maxSeconds(Input::parse(['search:reindex', '--max-seconds=' . $bad], $definitions));
        } catch (UsageException $e) {
            $code = $e->errorCode;
        }
        T::same('invalid_value', $code, '--max-seconds=' . $bad . ' ist ein Benutzungsfehler');
    }

    // search:reindex: Schleife über Schritte des Auftrags
    $output = new Output('json', fopen('php://memory', 'w+'), fopen('php://memory', 'w+'));
    $time = 0.0;
    $clock = static function () use (&$time): float {
        return $time;
    };
    $steps = static function (array $jobs) use (&$time): \Closure {
        return static function (int $id) use (&$jobs, &$time): array {
            $time += 1.0;

            return array_shift($jobs) ?? ['id' => $id, 'status' => 'failed', 'message' => 'leer'];
        };
    };
    $sleep = static function (int $microseconds) use (&$time): void {
        $time += $microseconds / 1_000_000;
    };
    $job = static fn (string $status, int $processed = 0, array $more = []): array => $more + ['id' => 7, 'status' => $status, 'processed' => $processed, 'total' => 3, 'failed' => 0];
    $done = CMS\Cli\Commands\SearchReindexCommand::loop($job('running'), $steps([$job('running', 1), $job('running', 2), $job('done', 3)]), null, $output, $sleep, [], $clock);
    T::same(['ok', 0, 'done', 3, []], [$done->status, $done->exitCode(), $done->data['status'], $done->data['processed'], $done->warnings], 'search:reindex: Schritte bis done, Exit 0');
    $time = 0.0;
    $budget = CMS\Cli\Commands\SearchReindexCommand::loop($job('running'), $steps([$job('running', 1), $job('running', 2), $job('running', 3), $job('done', 3)]), 2, $output, $sleep, [], $clock);
    T::same(['ok', 0, [AbstractCommand::BUDGET_EXHAUSTED], true, 2], [$budget->status, $budget->exitCode(), $budget->warnings, $budget->data['budget_exhausted'] ?? null, $budget->data['processed']], 'search:reindex --max-seconds: sauber beendet mit Warnung budget_exhausted, Exit 0');
    $time = 0.0;
    $busy = CMS\Cli\Commands\SearchReindexCommand::loop($job('running'), static fn (int $id): array => $job('running', 1, ['busy' => true]), null, $output, $sleep, [], $clock);
    T::same(['busy', 'job_busy', 75], [$busy->status, $busy->code, $busy->exitCode()], 'search:reindex: dauerhaft von anderem Vorgang belegt, Exit 75');
    T::check($time >= 150.0 && $time < 152.0, 'search:reindex wartet auf den belegten Auftrag höchstens rund 150 s', (string) $time);
    $time = 0.0;
    $freed = CMS\Cli\Commands\SearchReindexCommand::loop($job('running'), $steps([$job('running', 1, ['busy' => true]), $job('done', 3)]), null, $output, $sleep, [], $clock);
    T::same('ok', $freed->status, 'search:reindex: kurz belegt, danach fertig');
    $time = 0.0;
    T::same(['error', 'job_cancelled'], [($r = CMS\Cli\Commands\SearchReindexCommand::loop($job('running'), $steps([$job('cancelled', 1)]), null, $output, $sleep, [], $clock))->status, $r->code], 'search:reindex: abgebrochen, Exit 1');
    $time = 0.0;
    $failed = CMS\Cli\Commands\SearchReindexCommand::loop($job('running'), $steps([$job('failed', 1, ['message' => 'Index defekt'])]), null, $output, $sleep, [], $clock);
    T::check($failed->code === 'job_failed' && str_contains($failed->message, 'Index defekt'), 'search:reindex: gescheitert mit Meldung des Auftrags');
    $partly = CMS\Cli\Commands\SearchReindexCommand::loop($job('done', 3, ['failed' => 2]), $steps([]), null, $output, $sleep, [], $clock);
    T::check($partly->status === 'ok' && str_contains($partly->warnings[0] ?? '', '2 Einträge'), 'search:reindex: fertig mit Fehlern je Eintrag als Warnung');

    // webhooks:deliver: Durchgänge bis nichts mehr fällig ist
    $time = 0.0;
    $calls = [];
    $results = [['delivered' => 3, 'failed' => 1, 'dead' => 0], ['delivered' => 2, 'failed' => 0, 'dead' => 1], ['delivered' => 0, 'failed' => 0, 'dead' => 0]];
    $deliver = static function (float $seconds) use (&$results, &$calls, &$time): array {
        $calls[] = $seconds;
        $time += 5.0;

        return array_shift($results) ?? ['delivered' => 0, 'failed' => 0, 'dead' => 0];
    };
    $sent = CMS\Cli\Commands\WebhooksDeliverCommand::passes($deliver, null, $output, $clock);
    T::same([['delivered' => 5, 'failed' => 1, 'dead' => 1, 'budget_exhausted' => false], 3, 2], [$sent->data, count($calls), count($sent->warnings)], 'webhooks:deliver: Summen über alle Durchgänge, Warnungen für fehlgeschlagen und aufgegeben');
    T::same(0, $sent->exitCode(), 'webhooks:deliver: fehlgeschlagene Zustellungen sind kein Fehler des Laufs');
    $time = 0.0;
    $calls = [];
    $results = array_fill(0, 10, ['delivered' => 1, 'failed' => 0, 'dead' => 0]);
    $limited = CMS\Cli\Commands\WebhooksDeliverCommand::passes($deliver, 12, $output, $clock);
    T::same([3, [AbstractCommand::BUDGET_EXHAUSTED], true], [count($calls), $limited->warnings, $limited->data['budget_exhausted']], 'webhooks:deliver --max-seconds=12: drei Durchgänge, dann budget_exhausted');
    T::check(abs(($calls[2] ?? 0) - 2.0) < 0.001, 'webhooks:deliver: letzter Durchgang nur mit der Restzeit', T::export($calls));

    // user:create: Fehler von UserService
    T::same(['error', 'password_policy', 1], [($r = CMS\Cli\Commands\UserCreateCommand::failure(new CMS\WP_Error('weak_password', 'zu kurz')))->status, $r->code, $r->exitCode()], 'schwaches Passwort: password_policy, Exit 1');
    T::same('email_exists', CMS\Cli\Commands\UserCreateCommand::failure(new CMS\WP_Error('email_exists', 'vergeben'))->code, 'andere Fehler behalten ihren Code');
    $app = new Application(['user:create' => $all['user:create'], 'user:reset-password' => $all['user:reset-password'], 'user:mfa-reset' => $all['user:mfa-reset']], static function (): void {
        throw new RuntimeException('darf nicht booten');
    }, static function (): void {
    }, static fn (): bool => false);
    T::same([2, 'missing_value'], [($r = cliRun($app, ['user:create', '--username=a', '--email=a@example.test', '--role=member', '--json']))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:create ohne --password-stdin: Exit 2 vor dem Laden des CMS');
    T::same([2, 'invalid_option'], [($r = cliRun($app, ['user:create', '--password=geheim', '--json']))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:create --password=…: unbekannte Option, Exit 2');
    T::same([2, 'confirmation_required'], [($r = cliRun($app, ['user:mfa-reset', '--user=1', '--json']))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:mfa-reset ohne --yes: Exit 2');

    // Passwort von STDIN
    $stream = static function (string $content) {
        $handle = fopen('php://memory', 'w+');
        fwrite($handle, $content);
        rewind($handle);

        return $handle;
    };
    T::same(' mit Leerzeichen  ', CMS\Cli\SecretInput::read(false, $stream(" mit Leerzeichen  \r\nzweite Zeile\n")), 'STDIN: genau die erste Zeile, nur der Zeilenumbruch fällt weg');
    T::same('ohne-umbruch', CMS\Cli\SecretInput::read(false, $stream('ohne-umbruch')), 'STDIN: letzte Zeile ohne Umbruch');
    foreach (['leer' => '', 'nur Umbruch' => "\n"] as $label => $content) {
        $code = '';
        try {
            CMS\Cli\SecretInput::read(false, $stream($content));
        } catch (UsageException $e) {
            $code = $e->errorCode;
        }
        T::same('missing_value', $code, 'STDIN ' . $label . ': Benutzungsfehler missing_value');
    }
    $code = '';
    try {
        CMS\Cli\SecretInput::read(false, $stream(str_repeat('x', 5000)));
    } catch (UsageException $e) {
        $code = $e->errorCode;
    }
    T::same('invalid_value', $code, 'STDIN: mehr als 4096 Bytes werden abgewiesen');

    // Audit: betroffenes Konto als ID
    $entries = [];
    $collect = static function (string $category, string $action, string $message, array $metadata, string $severity) use (&$entries): void {
        $entries[] = [$category, $action, $severity, $metadata['target_user_id'] ?? null, $metadata['options']['user'] ?? null];
    };
    $input = Input::parse(['user:mfa-reset', '--user=alice@example.test', '--yes'], $definitions);
    Application::recordAudit('user:mfa-reset', $all['user:mfa-reset'], $input, RunResult::ok('x', ['id' => 42, 'username' => 'alice']), $collect);
    Application::recordAudit('user:unlock', $all['user:unlock'], Input::parse(['user:unlock', '--user=alice'], $definitions), RunResult::failure(RunResult::ERROR, 'user_not_found', 'x'), $collect);
    T::same([['security', 'cli.user:mfa-reset', 'warning', 42, '[entfernt]'], ['security', 'cli.user:unlock', 'warning', null, 'alice']], $entries, 'Audit: target_user_id aus dem Ergebnis, E-Mail-Adresse in --user redigiert, MFA-Rücksetzung als warning');

    // Quelltext
    $auth = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/CmsAuthPageService.php');
    T::check(str_contains($auth, 'public function sendPasswordResetLink(') && str_contains($auth, '$this->sendPasswordResetLink($email, $locale);'), 'öffentliches Formular und Konsole senden den Link über dieselbe Methode');
    T::check(!str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Auth.php'), "'mfa_verify'"), 'Auth.php setzt den MFA-Zähler weiter nicht zurück (LoginLockoutService getrennt)');
});

T::run('Audit 4.3 CLI-11: Passworteingabe im Terminal (Echo, Strg+C, Zustand des Terminals)', static function () use ($cliRoot): void {
    // Terminal angenommen, aber auf dem Stream lässt sich kein Echo abschalten: nichts lesen.
    $memory = fopen('php://memory', 'w+');
    fwrite($memory, "geheim\ngeheim\n");
    rewind($memory);
    $file = tmpfile();
    fwrite($file, "geheim\ngeheim\n");
    rewind($file);
    foreach (['php://memory' => $memory, 'tmpfile' => $file] as $label => $handle) {
        $code = '';
        try {
            CMS\Cli\SecretInput::read(true, $handle);
        } catch (UsageException $e) {
            $code = $e->errorCode;
        }
        T::same(['echo_unavailable', 0], [$code, ftell($handle)], 'Terminal ohne abschaltbares Echo (' . $label . '): echo_unavailable, nichts gelesen');
    }

    // Echter Terminalpfad über ein pty.
    $probe = @proc_open([PHP_BINARY, '-r', 'exit(0);'], [0 => ['pty'], 1 => ['pty'], 2 => ['pty']], $probePipes);
    if (PHP_OS_FAMILY === 'Windows' || !is_resource($probe) || trim((string) shell_exec('command -v stty 2>/dev/null')) === '') {
        T::info('übersprungen: kein pty für proc_open oder kein stty');

        return;
    }
    foreach ($probePipes as $pipe) {
        @fclose($pipe);
    }
    proc_close($probe);
    $repo = dirname(__DIR__, 2);
    $child = $cliRoot . '/secret-child.php';
    file_put_contents($child, "<?php\ndefine('ABSPATH', __DIR__ . '/');\nrequire " . var_export($repo . '/CMS/core/Cli/UsageException.php', true) . ";\nrequire " . var_export($repo . '/CMS/core/Cli/SecretInput.php', true) . ";\n"
        . "shell_exec('stty echo');\n\$before = trim((string) shell_exec('stty -g'));\n"
        . "try {\n    \$result = ['ok' => CMS\\Cli\\SecretInput::read()];\n} catch (CMS\\Cli\\UsageException \$e) {\n    \$result = ['code' => \$e->errorCode];\n}\n"
        . "\$result['restored'] = trim((string) shell_exec('stty -g')) === \$before;\necho 'RESULT=' . json_encode(\$result) . \"\\n\";\n");
    $drive = static function (array $inputs) use ($child): array {
        $process = proc_open([PHP_BINARY, $child], [0 => ['pty'], 1 => ['pty'], 2 => ['pty']], $pipes);
        stream_set_blocking($pipes[1], false);
        $buffer = '';
        $sent = 0;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $chunk = @fread($pipes[1], 8192);
            if (is_string($chunk) && $chunk !== '') {
                $buffer .= $chunk;
            }
            if ($sent < count($inputs) && substr_count($buffer, 'Passwort') > $sent) {
                fwrite($pipes[0], $inputs[$sent++]);
            }
            if (preg_match('/RESULT=\{.*\}\r?\n/', $buffer) === 1 || (!proc_get_status($process)['running'] && ($chunk === false || $chunk === ''))) {
                break;
            }
            usleep(20000);
        }
        $running = proc_get_status($process)['running'];
        if ($running) {
            proc_terminate($process, 9);
        }
        foreach ($pipes as $pipe) {
            @fclose($pipe);
        }
        proc_close($process);
        $json = preg_match('/RESULT=(\{.*\})/', $buffer, $m) === 1 ? json_decode($m[1], true) : null;

        return ['running' => $running, 'json' => $json, 'before' => explode('RESULT=', $buffer)[0]];
    };
    $aborted = $drive(["geh\x03"]);
    T::same([false, 'input_aborted', true], [$aborted['running'], $aborted['json']['code'] ?? null, $aborted['json']['restored'] ?? null], 'Strg+C im ersten Prompt: input_aborted, Terminal wiederhergestellt');
    $typed = $drive(["geheim-pty\n", "geheim-pty\n"]);
    T::same(['geheim-pty', true], [$typed['json']['ok'] ?? null, $typed['json']['restored'] ?? null], 'zwei gleiche Eingaben: Passwort, Terminal wiederhergestellt');
    T::check(!str_contains($typed['before'], 'geheim-pty'), 'kein Echo der Eingabe', $typed['before']);
    $second = $drive(["eins\n", "zw\x03"]);
    T::same(['input_aborted', true], [$second['json']['code'] ?? null, $second['json']['restored'] ?? null], 'Strg+C im zweiten Prompt: input_aborted, Terminal wiederhergestellt');
});

T::run('W2.4: backup:restore (Art, Zuordnung der Ausnahmen, Wartungsmodus)', static function (): void {
    $all = Application::coreCommands();
    $restore = $all['backup:restore'] ?? null;
    T::check($restore instanceof CMS\Cli\Commands\BackupRestoreCommand, 'backup:restore ist registriert');
    T::check($restore->destructive() && $restore->preflightProfile() === 'backup' && $restore->auditCategory() === 'system', 'zerstörend, Vorprüfung backup, Kategorie system');
    T::same(['name' => true], array_map(static fn (array $a): bool => !empty($a['required']), $restore->arguments()), 'backup:restore verlangt <name>');
    T::same(['keep-maintenance', 'allow-newer'], array_keys($restore->options()), 'Optionen --keep-maintenance und --allow-newer');

    $service = CMS\Services\BackupService::class;
    $cases = [
        [$service::RESTORE_LOCK_ACTIVE, ['busy', 'lock_active', true], 75],
        [$service::RESTORE_LOCK_UNAVAILABLE, ['error', 'lock_unavailable', true], 1],
        [$service::RESTORE_ROLLED_BACK, ['error', 'restore_rolled_back', true], 1],
        [$service::RESTORE_ROLLBACK_FAILED, ['error', 'rollback_failed', false], 1],
        [$service::RESTORE_FILES_FAILED, ['error', 'files_restore_failed', false], 1],
        [0, ['error', 'restore_rejected', true], 1],
    ];
    foreach ($cases as [$code, $expected, $exit]) {
        $actual = CMS\Cli\Commands\BackupRestoreCommand::classify($code);
        T::same([$expected, $exit], [$actual, RunResult::failure($actual[0], $actual[1], 'x')->exitCode()], 'Code ' . $code . ': ' . $expected[1] . ', Exit ' . $exit . ($expected[2] ? ', Bestand unverändert' : ', Wartung bleibt an'));
    }
    T::same(5, count(array_unique([$service::RESTORE_LOCK_ACTIVE, $service::RESTORE_LOCK_UNAVAILABLE, $service::RESTORE_ROLLED_BACK, $service::RESTORE_ROLLBACK_FAILED, $service::RESTORE_FILES_FAILED, 0])) - 1, 'Codes eindeutig und ungleich 0');

    $meta = $restore->auditMetadata(RunResult::ok('x', ['name' => 'database_backup_x', 'rollback_backup' => 'full_backup_y', 'restored_database' => true, 'restored_files' => false, 'maintenance' => false, 'nested' => ['a']]));
    T::same(['name' => 'database_backup_x', 'rollback_backup' => 'full_backup_y', 'restored_database' => true, 'restored_files' => false, 'maintenance' => false], $meta, 'Audit: Name, Rollback-Snapshot, Bestandteile, Wartung');

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/BackupService.php');
    T::check(str_contains($source, 'self::RESTORE_ROLLED_BACK, $cause') && str_contains($source, 'self::RESTORE_ROLLBACK_FAILED, $cause') && str_contains($source, 'self::RESTORE_FILES_FAILED, $e'), 'BackupService setzt die Codes für Rückfall, gescheiterten Rückfall und halbe Wiederherstellung');
    $app = new Application(['backup:restore' => $restore], static function (): void {
        throw new RuntimeException('darf nicht booten');
    }, static function (): void {
    }, static fn (): bool => false);
    T::same([2, 'confirmation_required'], [($r = cliRun($app, ['backup:restore', 'database_backup_x', '--json']))['code'], $r['json']['errors'][0]['code'] ?? null], 'ohne --yes: Exit 2 vor dem Laden des CMS');
    T::same([2, 'missing_argument'], [($r = cliRun($app, ['backup:restore', '--yes', '--json']))['code'], $r['json']['errors'][0]['code'] ?? null], 'ohne Namen: Exit 2');
});

T::run('W2.5: Plugin-Befehle über cms_cli_commands (Namen, Kollisionen, --no-plugins, root, Audit)', static function (): void {
    $core = ['status' => new CliTestCommand(), 'cache:clear' => new CliTestCommand(null, [], [], true)];
    $checked = PluginCommands::validate([
        'cache:clear' => new CliTestCommand(),
        'Shop:Sync' => new CliTestCommand(),
        'shop' => new CliTestCommand(),
        'shop:sync:all' => new CliTestCommand(),
        'user:import' => new CliTestCommand(),
        'help:me' => new CliTestCommand(),
        0 => new CliTestCommand(),
        'shop:' . str_repeat('x', 60) => new CliTestCommand(),
        'shop:broken' => new stdClass(),
        'shop:sync' => new CliTestCommand(),
        'a-b:c-1' => new CliTestCommand(),
    ], $core);
    T::same(['a-b:c-1', 'shop:sync'], array_keys($checked['commands']), 'angenommen: eigener Namensraum, Command, sortiert');
    T::same(9, count($checked['rejected']), 'verworfen: Core-Name, Großbuchstaben, ohne/zwei Doppelpunkte, Core-Namensraum, help, Zahl, zu lang, kein Command');
    T::check(str_contains(implode("\n", $checked['rejected']), '„cache:clear“ verworfen: der Namensraum „cache“ gehört dem Core.'), 'Meldung nennt den Core-Namensraum');
    T::check(str_contains(implode("\n", $checked['rejected']), 'stdClass implementiert nicht CMS\\Cli\\Command'), 'Meldung nennt den falschen Typ');
    T::same(['commands' => [], 'rejected' => ['Der Filter cms_cli_commands lieferte kein Array (string); keine Plugin-Befehle geladen.']], PluginCommands::validate('x', $core), 'kein Array: nichts angenommen');
    T::check(PluginCommands::validate(['vendor:own' => new CliTestCommand()], ['vendor:own' => new CliTestCommand()])['commands'] === [], 'Kollision mit einem schon registrierten Namen wird verworfen');
    T::check(PluginCommands::couldBePlugin('shop:sync') && !PluginCommands::couldBePlugin('cache:x') && !PluginCommands::couldBePlugin('shop') && !PluginCommands::couldBePlugin('Shop:x'), 'couldBePlugin: Muster und reservierte Namensräume');
    foreach (['alerts', 'backup', 'cache', 'cron', 'queue', 'retention', 'schema', 'search', 'sitemap', 'update', 'user', 'webhooks', 'maintenance', 'help', 'status', 'check', 'diagnose'] as $namespace) {
        T::check(in_array($namespace, PluginCommands::RESERVED_NAMESPACES, true), 'reserviert: ' . $namespace);
    }
    foreach (array_keys(Application::coreCommands()) as $name) {
        T::check(!PluginCommands::couldBePlugin($name), 'Core-Befehl liegt in einem reservierten Namensraum: ' . $name);
    }

    // Ende zu Ende: Testplan W2.5 – Core-Name, ungültiger Name, gültiger Name.
    $boots = 0;
    $filterCalls = 0;
    $filterSawCore = null;
    $entries = [];
    $plugin = new CliTestCommand(static fn (Input $input): RunResult => RunResult::ok('Synchronisiert: ' . $input->argument(0, '-'), ['items' => 3]), ['dry-run' => ['description' => 'nur zählen']], ['shop' => ['required' => true, 'description' => 'Shop']], true, false, null, 'plugin');
    $hijack = new CliTestCommand(static fn (): RunResult => RunResult::ok('übernommen'));
    $coreCache = new CliTestCommand(static fn (): RunResult => RunResult::ok('Core-Cache geleert'), [], [], true);
    $with = [
        'boot' => static function () use (&$boots): void {
            $boots++;
        },
        'audit' => static function (string $category, string $action, string $message, array $metadata, string $severity) use (&$entries): void {
            $entries[] = [$category, $action, $metadata['exit_code'] ?? null];
        },
        // Audit 4.3 F7-3: Keine T::-Aufrufe in Closures der Konsole (mit -v landete deren Zeile in der abgefangenen Ausgabe).
        'plugins' => static function (array $core) use (&$filterCalls, &$filterSawCore, $plugin, $hijack): array {
            $filterCalls++;
            $filterSawCore = isset($core['status']);
            $commands = [];
            $commands['cache:clear'] = $hijack;
            $commands['Shop Sync'] = new CliTestCommand();
            $commands['shop:sync'] = $plugin;

            return $commands;
        },
    ];
    $app = cliApp(['status' => new CliTestCommand(), 'cache:clear' => $coreCache], $with);

    $run = cliRun($app, ['shop:sync', 'berlin', '--dry-run', '--json']);
    T::same([0, 'Synchronisiert: berlin', ['items' => 3]], [$run['code'], $run['json']['message'] ?? null, $run['json']['data'] ?? null], 'gültiger Plugin-Befehl läuft (Argument, Option, Daten)');
    T::same([1, 1], [$boots, $filterCalls], 'CMS und Filter je genau einmal');
    T::same(true, $filterSawCore, 'der Filter bekommt die vorhandenen Befehle');
    T::check(str_contains($run['err'], 'Hinweis: Plugin-Befehl „cache:clear“ verworfen') && str_contains($run['err'], 'Hinweis: Plugin-Befehl „Shop Sync“ verworfen'), 'Core-Name und ungültiger Name: Hinweis auf STDERR', $run['err']);
    T::same(['plugin', 'cli.shop:sync', 0], $entries[0] ?? null, 'Plugin-Befehl mit writes(): Audit cli.<befehl> mit seiner Kategorie');
    T::same(1, count($entries), 'genau ein Audit-Eintrag');
    T::same(1, $plugin->calls, 'Plugin-Befehl einmal ausgeführt');
    T::same('Core-Cache geleert', cliRun($app, ['cache:clear', '--json'])['json']['message'] ?? null, 'der Core-Befehl bleibt (das Plugin ersetzt ihn nicht)');
    T::same(0, $hijack->calls, 'der verworfene Ersatz läuft nie');

    $usage = cliRun($app, ['shop:sync', '--json']);
    T::same([2, 'missing_argument'], [$usage['code'], $usage['json']['errors'][0]['code'] ?? null], 'Plugin-Befehle durchlaufen dieselbe Prüfung (Pflichtargument)');

    $fresh = cliApp(['status' => new CliTestCommand(), 'cache:clear' => new CliTestCommand(null, [], [], true)], $with);
    $boots = $filterCalls = 0;
    T::same(0, cliRun($fresh, ['status'])['code'], 'Core-Befehl: Exit 0');
    T::same([1, 0], [$boots, $filterCalls], 'Core-Befehle fragen den Filter nicht ab');
    $boots = $filterCalls = 0;
    T::same(0, cliRun(cliApp(['demo:read' => new CliTestCommand()], $with), ['demo:read'])['code'], 'registrierter Befehl außerhalb der Core-Namensräume: Exit 0');
    T::same([1, 0], [$boots, $filterCalls], 'ein schon registrierter Name lädt keine Plugins');

    $boots = $filterCalls = 0;
    $help = cliRun(cliApp(['status' => new CliTestCommand()], $with), ['help', 'plugins']);
    T::same(0, $help['code'], 'help plugins: Exit 0');
    T::check(str_contains($help['out'], 'Befehle aus Plugins:') && str_contains($help['out'], 'shop:sync') && !str_contains($help['out'], 'cache:clear'), 'help plugins listet nur angenommene Plugin-Befehle', $help['out']);
    T::same([1, 1], [$boots, $filterCalls], 'help plugins lädt das CMS');
    $helpJson = cliRun(cliApp(['status' => new CliTestCommand()], $with), ['help', 'plugins', '--json']);
    T::same(['shop:sync' => 'Testbefehl'], $helpJson['json']['data']['plugin_commands'] ?? null, 'help plugins --json: Name und Beschreibung');
    T::same(2, count($helpJson['json']['data']['rejected'] ?? []), 'help plugins --json: verworfene Anmeldungen');
    $commandHelp = cliRun(cliApp(['status' => new CliTestCommand()], $with), ['help', 'shop:sync']);
    T::check($commandHelp['code'] === 0 && str_contains($commandHelp['out'], 'shop:sync <shop> [--dry-run]'), 'help <plugin-befehl> zeigt die Befehlshilfe', $commandHelp['out']);
    $overview = cliRun(cliApp(['status' => new CliTestCommand()], $with), ['help']);
    T::check(str_contains($overview['out'], 'help plugins') && !str_contains($overview['out'], 'shop:sync'), 'Übersicht verweist auf help plugins, ohne das CMS zu laden', $overview['out']);
    T::check(!str_contains(cliRun(cliApp(['status' => new CliTestCommand()]), ['help'])['out'], 'help plugins'), 'ohne Plugin-Quelle kein Verweis');

    $throwing = $with;
    $throwing['plugins'] = static fn (): array => throw new RuntimeException('Plugin kaputt');
    $boots = 0;
    $status = cliRun(cliApp(['status' => new CliTestCommand()], $throwing), ['status', '--no-plugins', '--json']);
    T::same([0, 'ok'], [$status['code'], $status['json']['status'] ?? null], 'Testplan: --no-plugins mit abbrechendem Plugin, status endet mit 0');
    $broken = cliRun(cliApp(['status' => new CliTestCommand()], $throwing), ['shop:sync', '--json']);
    T::same([2, 'unknown_command'], [$broken['code'], $broken['json']['errors'][0]['code'] ?? null], 'abbrechender Filter: Plugin-Befehl unbekannt, Exit 2');
    T::check(str_contains($broken['err'], 'Der Filter cms_cli_commands ist abgebrochen (RuntimeException)') && !str_contains($broken['err'], 'Plugin kaputt'), 'Hinweis nennt die Ausnahme, nicht ihren Text');
    T::check($broken['json'] !== null && !str_contains($broken['out'], 'Hinweis:'), 'STDOUT bleibt ein JSON-Objekt, Hinweise nur auf STDERR');
    $nonArray = $with;
    $nonArray['plugins'] = static fn (): string => 'kaputt';
    T::check(str_contains(cliRun(cliApp(['status' => new CliTestCommand()], $nonArray), ['shop:sync'])['err'], 'lieferte kein Array (string)'), 'Filter ohne Array: Hinweis');

    $boots = $filterCalls = 0;
    $disabled = cliRun(cliApp(['status' => new CliTestCommand()], $with), ['shop:sync', 'x', '--no-plugins', '--json']);
    T::same([4, 'denied', 'plugins_disabled'], [$disabled['code'], $disabled['json']['status'] ?? null, $disabled['json']['errors'][0]['code'] ?? null], 'Plugin-Befehl mit --no-plugins: Exit 4');
    T::same([0, 0], [$boots, $filterCalls], 'mit --no-plugins weder CMS noch Filter');
    $typo = cliRun(cliApp(['status' => new CliTestCommand()], $with), ['cache:clearr', '--no-plugins', '--json']);
    T::same([2, 'unknown_command'], [$typo['code'], $typo['json']['errors'][0]['code'] ?? null], 'Tippfehler in einem Core-Namensraum bleibt Exit 2');
    T::same(2, cliRun(cliApp(['status' => new CliTestCommand()]), ['shop:sync', '--no-plugins'])['code'], 'ohne Plugin-Quelle: Exit 2');
    $afterDash = cliRun(cliApp(['status' => new CliTestCommand()], $with), ['shop:sync', '--json', '--', '--no-plugins']);
    T::same([0, 'Synchronisiert: --no-plugins'], [$afterDash['code'], $afterDash['json']['message'] ?? null], 'nach -- ist --no-plugins ein Argument, kein Schalter');

    $boots = $filterCalls = 0;
    $root = $with;
    $root['isRoot'] = static fn (): bool => true;
    $denied = cliRun(cliApp(['status' => new CliTestCommand()], $root), ['shop:sync', 'x', '--json']);
    T::same([4, 'root_denied'], [$denied['code'], $denied['json']['errors'][0]['code'] ?? null], 'root ohne --allow-root: Exit 4');
    T::same([0, 0], [$boots, $filterCalls], 'die root-Sperre greift vor dem Laden der Plugins');
    T::same(0, cliRun(cliApp(['status' => new CliTestCommand()], $root), ['shop:sync', 'x', '--allow-root'])['code'], 'mit --allow-root läuft der Plugin-Befehl');

    $failing = $with;
    $failing['boot'] = static fn () => throw new RuntimeException('DB weg');
    $boot = cliRun(cliApp(['status' => new CliTestCommand()], $failing), ['shop:sync', 'x', '--json']);
    T::same([1, 'bootstrap_failed', 'shop:sync'], [$boot['code'], $boot['json']['errors'][0]['code'] ?? null, $boot['json']['command'] ?? null], 'Laden scheitert vor den Plugins: Exit 1, bootstrap_failed');

    $destroy = $with;
    $destroy['plugins'] = static fn (array $commands): array => ['shop:purge' => new CliTestCommand(null, [], [], false, true)];
    $purge = cliRun(cliApp(['status' => new CliTestCommand()], $destroy), ['shop:purge', '--json']);
    T::same([2, 'confirmation_required'], [$purge['code'], $purge['json']['errors'][0]['code'] ?? null], 'zerstörender Plugin-Befehl braucht --yes');

    $quiet = cliRun(cliApp(['status' => new CliTestCommand()], $with), ['shop:sync', 'x', '--quiet']);
    T::same([0, '', ''], [$quiet['code'], $quiet['out'], $quiet['err']], '--quiet unterdrückt auch die Hinweise');

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Cli/Application.php');
    T::check(str_contains($source, "plugins: static fn (array \$core): mixed => \\CMS\\Hooks::applyFilters(PluginCommands::FILTER, [], \$core)"), 'Application::create() fragt den Filter cms_cli_commands ab');
});

T::run('Audit 4.3 OPS-04: unbekanntes Vorprüfungsprofil und werfende Plugin-Angaben', static function (): void {
    $boom = new class extends AbstractCommand {
        public function description(): string
        {
            return 'x';
        }

        public function preflightProfile(): ?string
        {
            throw new RuntimeException('geheim');
        }

        public function execute(Input $input, Output $output): RunResult
        {
            return RunResult::ok('');
        }
    };
    $checked = PluginCommands::validate([
        'shop:bad' => new CliTestCommand(null, [], [], false, false, 'gibtsnicht'),
        'shop:ok' => new CliTestCommand(null, [], [], false, false, 'backup'),
        'shop:boom' => $boom,
    ], []);
    T::same(['shop:ok'], array_keys($checked['commands']), 'nur der Befehl mit bekanntem Profil wird angenommen');
    $rejected = implode("\n", $checked['rejected']);
    T::check(str_contains($rejected, '„shop:bad“ verworfen: unbekanntes Vorprüfungsprofil „gibtsnicht“ (erlaubt: status, general, update, schema, backup).'), 'Hinweis nennt das unbekannte Profil', $rejected);
    T::check(str_contains($rejected, '„shop:boom“ verworfen: preflightProfile() ist abgebrochen (RuntimeException).') && !str_contains($rejected, 'geheim'), 'Hinweis nennt die Ausnahme, nicht ihren Text', $rejected);

    $strict = static fn (string $profile): RunResult => in_array($profile, CMS\Ops\Preflight::PROFILES, true)
        ? RunResult::ok('Vorprüfung ohne Befund.')
        : throw new InvalidArgumentException('Unbekanntes Preflight-Profil: ' . $profile);
    $bad = new CliTestCommand(null, [], [], false, false, 'gibtsnicht');
    $plugins = static fn (): array => ['shop:bad' => $bad, 'shop:ok' => new CliTestCommand(null, [], [], false, false, 'backup')];
    $run = cliRun(cliApp(['status' => new CliTestCommand()], ['plugins' => $plugins, 'preflight' => $strict, 'boot' => static function (): void {
    }]), ['shop:bad', '--json']);
    T::same([2, 'unknown_command'], [$run['code'], $run['json']['errors'][0]['code'] ?? null], 'Plugin mit unbekanntem Profil: verworfen, Exit 2');
    T::check(str_contains($run['err'], 'unbekanntes Vorprüfungsprofil'), 'Hinweis auf STDERR', $run['err']);
    T::same(0, $bad->calls, 'der verworfene Befehl läuft nicht');
    T::same(0, cliRun(cliApp(['status' => new CliTestCommand()], ['plugins' => $plugins, 'preflight' => $strict, 'boot' => static function (): void {
    }]), ['shop:ok', '--json'])['code'], 'die übrigen Plugin-Befehle bleiben');

    // Schutzschicht in execute(): ein registrierter Befehl, an validate() vorbei.
    $entries = [];
    $audit = static function (string $category, string $action, string $message, array $metadata, string $severity) use (&$entries): void {
        $entries[] = [$action, $metadata['exit_code'] ?? null, $metadata['code'] ?? null, $metadata['audit_metadata_failed'] ?? null];
    };
    $write = new CliTestCommand(null, [], [], true, false, 'gibtsnicht');
    $guarded = cliRun(cliApp(['demo:write' => $write], ['preflight' => $strict, 'audit' => $audit]), ['demo:write', '--json']);
    T::same([1, 'error', 'exception'], [$guarded['code'], $guarded['json']['status'] ?? null, $guarded['json']['errors'][0]['code'] ?? null], 'werfende Vorprüfung: Exit 1, Code exception, JSON-Rahmen');
    T::same(0, $write->calls, 'der Befehl läuft nicht');
    T::same([['cli.demo:write', 1, 'exception', null]], $entries, 'Audit-Eintrag trotz Ausnahme in der Vorprüfung');

    $entries = [];
    $metaFails = new class extends AbstractCommand {
        public function description(): string
        {
            return 'x';
        }

        public function writes(): bool
        {
            return true;
        }

        public function auditMetadata(RunResult $result): array
        {
            throw new RuntimeException('kaputt');
        }

        public function execute(Input $input, Output $output): RunResult
        {
            return RunResult::ok('Erledigt.');
        }
    };
    $meta = cliRun(cliApp(['demo:meta' => $metaFails], ['audit' => $audit]), ['demo:meta', '--json']);
    T::same([0, 'ok'], [$meta['code'], $meta['json']['status'] ?? null], 'werfende Audit-Metadaten: Ergebnis bleibt, Exit 0');
    T::same([['cli.demo:meta', 0, '', 'RuntimeException']], $entries, 'Audit-Eintrag mit audit_metadata_failed');
});

/**
 * Testinstallation gegen MariaDB für die Ende-zu-Ende-Abschnitte (W2.2, W2.3): eigene Datenbank, eigener Root mit
 * Verweisen auf core/admin/includes, Schema angelegt. null = übersprungen (kein `CMS_TEST_DB_*` oder PHP zu alt).
 *
 * @return ?array{root: string, db: string, pdo: PDO, cli: \Closure, stdin: \Closure, process: \Closure, hold: \Closure, updatePhp: \Closure, updatePhpRaw: \Closure}
 */
function cliSite(string $tag): ?array
{
    $host = (string) getenv('CMS_TEST_DB_HOST');
    if ($host === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql')) {
        T::info('übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt');

        return null;
    }
    if (version_compare(PHP_VERSION, CMS\Version::minimumPhp(), '<')) {
        T::info('übersprungen: PHP ' . PHP_VERSION . ' liegt unter dem Minimum ' . CMS\Version::minimumPhp() . ' (Vorprüfung und config.php sperren)');

        return null;
    }
    $admin = new PDO('mysql:host=' . $host . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $dbName = TestDatabasePrefix::resolve('cmscli') . getmypid() . '_' . $tag;
    $root = sys_get_temp_dir() . '/cms-cli-' . $tag . '-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '/';
    foreach (['cache', 'logs', 'backups', 'assets', 'uploads'] as $dir) {
        mkdir($root . $dir, 0775, true);
    }
    foreach (['core', 'admin', 'includes'] as $link) {
        symlink(dirname(__DIR__, 2) . '/CMS/' . $link, $root . $link);
    }
    // Kopien statt Verweise: __DIR__ zeigt sonst auf das Repository.
    copy(dirname(__DIR__, 2) . '/CMS/config.php', $root . 'config.php');
    copy(dirname(__DIR__, 2) . '/CMS/update.php', $root . 'update.php');
    copy(dirname(__DIR__, 2) . '/CMS/cron.php', $root . 'cron.php');
    $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    $admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    register_shutdown_function(static function () use ($admin, $dbName, $root): void {
        $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        shell_exec('rm -rf ' . escapeshellarg($root));
    });
    // STDIN: null = geschlossen (wie `</dev/null`), sonst der Inhalt.
    $process = static function (string $command, ?string $stdin = null): array {
        $handle = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($handle);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr, 'json' => json_decode($stdout, true)];
    };
    $command = static fn (array $args): string => escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/harness.php') . ' ' . implode(' ', array_map('escapeshellarg', array_merge([$root, $dbName], $args)));
    $cli = static fn (string ...$args): array => $process($command($args));
    $site = [
        'root' => $root,
        'db' => $dbName,
        'pdo' => new PDO('mysql:host=' . $host . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]),
        'cli' => $cli,
        'stdin' => static fn (?string $stdin, string ...$args): array => $process($command($args), $stdin),
        'process' => $process,
        'hold' => static function (string $name) use ($root) {
            @mkdir($root . 'cache/locks', 0775, true);
            $handle = fopen($root . 'cache/locks/' . $name . '.lock', 'c+');
            flock($handle, LOCK_EX);

            return $handle;
        },
        // Audit 4.3 OPS-10: update.php prüft seit 4.3.3 root; der Testcontainer läuft als root, daher --allow-root.
        'updatePhp' => static fn (string ...$args): array => $process(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . 'update.php') . ' ' . implode(' ', array_map('escapeshellarg', [...$args, '--allow-root']))),
        'updatePhpRaw' => static fn (string ...$args): array => $process(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . 'update.php') . ' ' . implode(' ', array_map('escapeshellarg', $args))),
        // Befehlszeile für einen Lauf im Hintergrund (proc_open durch den Test)
        'command' => $command,
    ];
    T::same(0, $cli('install')['code'], 'Testinstallation angelegt');

    return $site;
}

T::run('W2.2: Befehle gegen MariaDB (Schema, Update, Sicherung, update.php)', static function (): void {
    $site = cliSite('w22');
    if ($site === null) {
        return;
    }
    ['root' => $root, 'pdo' => $pdo, 'cli' => $cli, 'hold' => $hold, 'updatePhp' => $updatePhp] = $site;
    $setting = static fn (string $name): string|false => $pdo->query('SELECT option_value FROM cms_settings WHERE option_name = ' . $pdo->quote($name))->fetchColumn();

    // schema:status / schema:update
    $status = $cli('schema:status', '--json');
    T::same([0, false, CMS\SchemaManager::SCHEMA_VERSION], [$status['code'], $status['json']['data']['schema']['schema_update_required'] ?? null, $status['json']['data']['schema']['installed_schema_version'] ?? null], 'schema:status: aktuell', $status['stdout'] . $status['stderr']);
    $pdo->exec("UPDATE cms_settings SET option_value = 'v26' WHERE option_name = 'db_schema_version'");
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'installed_cms_schema_version'");
    $pending = $cli('schema:status', '--json', '--exit-on=warning');
    T::same([1, true], [$pending['code'], $pending['json']['data']['schema']['schema_update_required'] ?? null], 'schema:status: ausstehend, --exit-on=warning ergibt 1', $pending['stdout']);
    T::check(str_contains((string) ($pending['json']['message'] ?? ''), 'v26 → ' . CMS\SchemaManager::SCHEMA_VERSION), 'schema:status nennt den Sprung');

    $lock = $hold('schema');
    $busy = $cli('schema:update', '--json');
    T::same([75, 'busy', 'lock_active', 'v26'], [$busy['code'], $busy['json']['status'] ?? null, $busy['json']['errors'][0]['code'] ?? null, $setting('db_schema_version')], 'schema:update bei belegter Sperre: Exit 75, nichts geändert', $busy['stdout'] . $busy['stderr']);
    T::same(75, $updatePhp()['code'], 'update.php bei belegter Sperre: Exit 75');
    flock($lock, LOCK_UN);
    fclose($lock);

    $lock = $hold('backup');
    $noBackup = $cli('schema:update', '--backup', '--json');
    T::same([75, 'lock_active', 'v26'], [$noBackup['code'], $noBackup['json']['errors'][0]['code'] ?? null, $setting('db_schema_version')], 'schema:update --backup bei belegter Sicherungssperre: Exit 75, Schema unverändert', $noBackup['stdout']);
    flock($lock, LOCK_UN);
    fclose($lock);

    $updated = $cli('schema:update', '--backup', '--json');
    $backupName = (string) ($updated['json']['data']['backup'] ?? '');
    T::same([0, 'ok', CMS\SchemaManager::SCHEMA_VERSION], [$updated['code'], $updated['json']['status'] ?? null, $setting('db_schema_version')], 'schema:update --backup: Exit 0, Schema aktuell', $updated['stdout'] . $updated['stderr']);
    T::check(preg_match('/^database_backup_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}(?:-\d+)?$/', $backupName) === 1 && is_file($root . 'backups/' . $backupName . '/manifest.json'), 'die Sicherung vor dem Update liegt vor', $backupName);
    T::same(['v26', CMS\SchemaManager::SCHEMA_VERSION], [$updated['json']['data']['before']['installed_schema_version'] ?? null, $updated['json']['data']['after']['installed_schema_version'] ?? null], 'data: Stand vorher und nachher');
    $audit = $pdo->query("SELECT action, severity, metadata FROM cms_audit_log WHERE action IN ('system.schema.updated', 'cli.schema:update', 'cli.backup:create') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    T::same(['cli.schema:update', 'cli.schema:update', 'cli.schema:update', 'system.schema.updated', 'cli.schema:update'], array_column($audit, 'action'), 'Audit: je Lauf ein Eintrag cli.schema:update, das Fachereignis nur beim gelungenen Update', T::export(array_column($audit, 'action')));
    $last = json_decode((string) ($audit[4]['metadata'] ?? ''), true);
    T::same(['cli', 'schema:update', 0, true], [$last['source'] ?? null, $last['command'] ?? null, $last['exit_code'] ?? null, $last['options']['backup'] ?? null], 'Audit: Quelle cli, Befehl, Exitcode, Option --backup');
    T::same(['warning', 'warning'], [$audit[0]['severity'] ?? null, $audit[2]['severity'] ?? null], 'Audit: abgewiesene Läufe als warning');

    // update.php als Alias
    $legacy = $updatePhp('--status');
    T::same([0, ['success', 'message', 'before', 'after']], [$legacy['code'], array_keys((array) $legacy['json'])], 'update.php --status: Exit 0, JSON wie 4.2', $legacy['stdout'] . $legacy['stderr']);
    $count = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'cli.schema:update'")->fetchColumn();
    T::same(4, $count(), 'update.php --status schreibt kein Audit');
    $run = $updatePhp();
    T::same([0, true, ['success', 'message', 'before', 'after']], [$run['code'], $run['json']['success'] ?? null, array_keys((array) $run['json'])], 'update.php: Lauf mit Exit 0, JSON wie 4.2', $run['stdout'] . $run['stderr']);
    $alias = json_decode((string) $pdo->query("SELECT metadata FROM cms_audit_log WHERE action = 'cli.schema:update' ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
    T::same([5, 'update.php', 'cli', 'schema:update'], [$count(), $alias['entry'] ?? null, $alias['source'] ?? null, $alias['command'] ?? null], 'update.php: Audit cli.schema:update mit entry=update.php und Quelle cli', T::export($alias));
    $fachlich = json_decode((string) $pdo->query("SELECT metadata FROM cms_audit_log WHERE action = 'system.schema.updated' ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
    T::same('cli', $fachlich['source'] ?? null, 'update.php: auch das Fachereignis trägt die Quelle cli');

    // backup:create / backup:list / backup:verify / backup:offsite-retry
    $lock = $hold('backup');
    $busy = $cli('backup:create', '--type=database', '--json');
    T::same([75, 'lock_active'], [$busy['code'], $busy['json']['errors'][0]['code'] ?? null], 'backup:create bei belegter Sperre: Exit 75');
    flock($lock, LOCK_UN);
    fclose($lock);
    $created = $cli('backup:create', '--type=database', '--json');
    $name = (string) ($created['json']['data']['name'] ?? '');
    T::same([0, 'database', 'disabled', false], [$created['code'], $created['json']['data']['type'] ?? null, $created['json']['data']['offsite'] ?? null, $created['json']['data']['encrypted'] ?? null], 'backup:create --type=database: Exit 0, Offsite nicht eingerichtet', $created['stdout'] . $created['stderr']);
    T::check(($created['json']['data']['size_bytes'] ?? 0) > 1000 && is_file($root . 'backups/' . $name . '/manifest.json'), 'Sicherung mit Manifest und Größe');
    $offsite = $cli('backup:create', '--type=database', '--offsite', '--json');
    T::same([1, 'offsite_not_configured'], [$offsite['code'], $offsite['json']['errors'][0]['code'] ?? null], 'backup:create --offsite ohne Offsite-Ziel: Exit 1, die Sicherung bleibt', $offsite['stdout']);
    T::check(is_file($root . 'backups/' . (string) ($offsite['json']['data']['name'] ?? '-') . '/manifest.json'), 'lokale Sicherung trotz fehlgeschlagener Offsite-Kopie vorhanden');
    T::same(3, (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'cli.backup:create'")->fetchColumn(), 'Audit: je backup:create ein Eintrag');

    $list = $cli('backup:list', '--json');
    T::same([0, 3], [$list['code'], $list['json']['data']['count'] ?? null], 'backup:list: drei Sicherungen (vor dem Update, Datenbank, mit --offsite)', $list['stdout']);
    $first = $list['json']['data']['backups'][0] ?? [];
    T::same(['name', 'type', 'status', 'created_at', 'age_hours', 'size_bytes', 'encrypted', 'cms_version', 'offsite'], array_keys($first), 'backup:list: feste Felder, kein Pfad');
    T::check(!str_contains($list['stdout'], $root), 'backup:list nennt keine Pfade');
    T::same(1, $cli('backup:list', '--limit=1', '--json')['json']['data']['count'] ?? null, 'backup:list --limit=1');

    $verify = $cli('backup:verify', $name, '--json');
    T::same([0, true], [$verify['code'], $verify['json']['data']['restore_test']['performed'] ?? null], 'backup:verify: Exit 0 mit Probe-Wiederherstellung', $verify['stdout'] . $verify['stderr']);
    T::same('ok', $verify['json']['data']['tables']['cms_users'] ?? null, 'backup:verify: Tabelle cms_users im Dump');
    $quick = $cli('backup:verify', $name, '--no-restore-test', '--json');
    T::same([0, false, 'skipped'], [$quick['code'], $quick['json']['data']['restore_test']['performed'] ?? null, $quick['json']['data']['restore_test']['status'] ?? null], 'backup:verify --no-restore-test');
    $manifest = json_decode((string) file_get_contents($root . 'backups/' . $name . '/manifest.json'), true);
    file_put_contents($root . 'backups/' . $name . '/' . $manifest['database'], 'kaputt', FILE_APPEND);
    $broken = $cli('backup:verify', $name, '--no-restore-test', '--json');
    T::same([1, 'backup_invalid'], [$broken['code'], $broken['json']['errors'][0]['code'] ?? null], 'backup:verify mit veränderter Datei: Exit 1, backup_invalid', $broken['stdout']);
    T::same([1, 'backup_not_found'], [($r = $cli('backup:verify', 'full_backup_1999-01-01_00-00-00', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'backup:verify unbekannte Sicherung: Exit 1');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action IN ('cli.backup:verify', 'cli.backup:list', 'cli.schema:status', 'cli.update:check', 'cli.update:preflight')")->fetchColumn(), 'lesende Befehle schreiben kein Audit');

    $retry = $cli('backup:offsite-retry', '--json');
    T::same([0, false], [$retry['code'], $retry['json']['data']['enabled'] ?? null], 'backup:offsite-retry ohne Offsite: Exit 0, nichts zu tun');

    // update:preflight wie die Admin-Seite, update:check
    $preflight = $cli('update:preflight', '--json');
    $adminPreflight = $cli('admin-preflight')['json'];
    $expected = [];
    foreach ((array) ($adminPreflight['global']['checks'] ?? []) as $row) {
        $expected[str_replace('signature', 'signing', (string) $row['key'])] = (string) $row['status'];
    }
    foreach ((array) ($adminPreflight['core']['checks'] ?? []) as $row) {
        $expected['core.' . (string) $row['key']] = (string) $row['status'];
    }
    $actual = array_map(static fn (string $value): string => explode(' ', $value, 2)[0], (array) ($preflight['json']['data']['checks'] ?? []));
    T::check($expected !== [] && $expected === $actual, 'update:preflight zeigt dieselben Zeilen und Stufen wie die Admin-Seite', T::export([$expected, $actual]));
    T::same([(bool) ($adminPreflight['core']['ready'] ?? false), ($adminPreflight['core']['ready'] ?? false) ? 0 : 3], [$preflight['json']['data']['ready'] ?? null, $preflight['code']], 'update:preflight: bereit wie die Admin-Seite, sonst Exit 3');
    $check = $cli('update:check', '--json');
    // 4.4.4: Ohne erreichbare Update-Quelle Exit 1 mit eigenem Code statt „kein Update“.
    $unreachable = ($check['json']['errors'][0]['code'] ?? '') === 'update_source_unreachable';
    T::check($check['code'] === ($unreachable ? 1 : 0) && is_bool($check['json']['data']['update_available'] ?? null) && ($check['json']['data']['current_version'] ?? '') === CMS\Version::CURRENT, 'update:check: installierte Version und Ergebnis, Exit 0 oder 1 (Quelle nicht erreichbar)', $check['stdout'] . $check['stderr']);
    T::check(!isset($check['json']['data']['download_url']) && !isset($check['json']['data']['changelog']), 'update:check zeigt keine Download-Adresse und keinen Changelog-Text');
});

T::run('Audit 4.3 OPS-10: update.php bei Update-Sperre gegen MariaDB (Schema bleibt, kein Audit)', static function (): void {
    $site = cliSite('o10');
    if ($site === null) {
        return;
    }
    ['root' => $root, 'pdo' => $pdo, 'updatePhp' => $updatePhp] = $site;
    $setting = static fn (string $name): string|false => $pdo->query('SELECT option_value FROM cms_settings WHERE option_name = ' . $pdo->quote($name))->fetchColumn();
    $count = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'cli.schema:update'")->fetchColumn();
    $pdo->exec("UPDATE cms_settings SET option_value = 'v26' WHERE option_name = 'db_schema_version'");
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'installed_cms_schema_version'");
    file_put_contents($root . 'cache/.update.lock', (string) (time() + 600));
    try {
        foreach ([['--status'], []] as $args) {
            $run = $updatePhp(...$args);
            T::same([75, 'update_in_progress'], [$run['code'], $run['json']['error_code'] ?? null], 'update.php ' . (implode(' ', $args) ?: '(Lauf)') . ' bei Update-Sperre: Exit 75', $run['stdout'] . $run['stderr']);
        }
        T::same(['v26', 0], [$setting('db_schema_version'), $count()], 'Schema unverändert (auch --status hebt es nicht an), kein Audit');
    } finally {
        @unlink($root . 'cache/.update.lock');
    }
    $run = $updatePhp();
    T::same([0, true, CMS\SchemaManager::SCHEMA_VERSION], [$run['code'], $run['json']['success'] ?? null, $setting('db_schema_version')], 'ohne Sperre: Lauf wie bisher', $run['stdout'] . $run['stderr']);
});

T::run('Audit 4.3 OPS-10: update.php mit root-Sperre und Vorprüfung schema gegen MariaDB', static function (): void {
    $site = cliSite('o10r');
    if ($site === null) {
        return;
    }
    ['root' => $root, 'pdo' => $pdo, 'updatePhp' => $updatePhp, 'updatePhpRaw' => $updatePhpRaw] = $site;
    $setting = static fn (string $name): string|false => $pdo->query('SELECT option_value FROM cms_settings WHERE option_name = ' . $pdo->quote($name))->fetchColumn();
    $count = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'cli.schema:update'")->fetchColumn();
    $keys = ['success', 'error_code', 'message', 'before', 'after'];
    $pdo->exec("UPDATE cms_settings SET option_value = 'v26' WHERE option_name = 'db_schema_version'");
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'installed_cms_schema_version'");

    // (1) root ohne --allow-root: Die Datenbank wird nicht geöffnet. Ohne Flag-Dateien würde das Öffnen createTables()
    // samt Migration ausführen (Flag-Datei, Marke v28).
    if (CMS\Cli\Application::processIsRoot() === true) {
        $flag = $root . 'cache/db_schema_' . CMS\SchemaManager::SCHEMA_VERSION . '.flag';
        foreach ([$flag, ...(glob($root . 'cache/db_runtime_schema_*.flag') ?: [])] as $file) {
            @unlink($file);
        }
        foreach ([[], ['--status']] as $args) {
            $run = $updatePhpRaw(...$args);
            T::same([4, 'root_denied', $keys], [$run['code'], $run['json']['error_code'] ?? null, array_keys((array) $run['json'])], 'update.php ' . (implode(' ', $args) ?: '(Lauf)') . ' als root: Exit 4, root_denied', $run['stdout'] . $run['stderr']);
        }
        T::same([false, 'v26', 0], [is_file($flag), $setting('db_schema_version'), $count()], 'als root: Datenbank nicht geöffnet (keine Flag-Datei, Marke v26, kein Audit)');
    } else {
        T::info('root-Teil übersprungen: Test läuft nicht als root');
    }

    // (2) Vorprüfung schema blockiert (logs/ fehlt): Exit 3, kein Update, Audit warning.
    shell_exec('rm -rf ' . escapeshellarg($root . 'logs'));
    $run = $updatePhp();
    T::same([3, 'path_not_writable', $keys], [$run['code'], $run['json']['error_code'] ?? null, array_keys((array) $run['json'])], 'Vorprüfung blockiert: Exit 3, path_not_writable', $run['stdout'] . $run['stderr']);
    T::same([false, 0], [$setting('installed_cms_schema_version'), (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action LIKE 'system.schema.%'")->fetchColumn()], 'kein Datenbank-Update gelaufen');
    $audit = $pdo->query("SELECT severity, metadata FROM cms_audit_log WHERE action = 'cli.schema:update' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $meta = json_decode((string) ($audit[0]['metadata'] ?? ''), true);
    T::same([1, 'warning', 'blocked', 'path_not_writable', 3, 'update.php'], [count($audit), $audit[0]['severity'] ?? null, $meta['status'] ?? null, $meta['code'] ?? null, $meta['exit_code'] ?? null, $meta['entry'] ?? null], 'ein Audit cli.schema:update (warning, blocked, Exit 3, entry update.php)', T::export($meta));

    // (3) Vorprüfung frei: Lauf wie in 4.2, Hinweise auf STDERR.
    mkdir($root . 'logs', 0775);
    $ok = $updatePhp();
    T::same([0, true, ['success', 'message', 'before', 'after']], [$ok['code'], $ok['json']['success'] ?? null, array_keys((array) $ok['json'])], 'Vorprüfung frei: Exit 0, JSON wie 4.2', $ok['stdout'] . $ok['stderr']);
    T::check(str_contains($ok['stderr'], '365CMS: Hinweis: Letzte Sicherung'), 'Hinweis der Vorprüfung auf STDERR', $ok['stderr']);
});

T::run('W2.3: Befehle gegen MariaDB (Suche, Sitemap, Webhooks, Aufbewahrung, Konten mit STDIN)', static function (): void {
    $site = cliSite('w23');
    if ($site === null) {
        return;
    }
    ['root' => $root, 'pdo' => $pdo, 'cli' => $cli, 'stdin' => $stdin, 'hold' => $hold] = $site;
    $audits = static fn (string $command): array => $pdo->query('SELECT severity, metadata FROM cms_audit_log WHERE action = ' . $pdo->quote('cli.' . $command) . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $user = static fn (string $name): array|false => $pdo->query('SELECT id, username, email, role, status, password FROM cms_users WHERE username = ' . $pdo->quote($name))->fetch(PDO::FETCH_ASSOC);
    $secret = 'Konsole-Passwort-2026!x';

    // search:reindex, sitemap:regenerate, webhooks:deliver
    $pdo->exec("INSERT INTO cms_posts (title, slug, content, status, author_id, created_at, updated_at, published_at) VALUES ('Konsolentest', 'konsolentest', '<p>Suchbarer Inhalt</p>', 'published', 1, NOW(), NOW(), NOW())");
    $reindex = $cli('search:reindex', '--max-seconds=60', '--json');
    T::same([0, 'done'], [$reindex['code'], $reindex['json']['data']['status'] ?? null], 'search:reindex: Exit 0, Auftrag fertig', $reindex['stdout'] . $reindex['stderr']);
    T::check(($reindex['json']['data']['total'] ?? 0) >= 1 && ($reindex['json']['data']['processed'] ?? -1) === ($reindex['json']['data']['total'] ?? -2), 'search:reindex: alle Einträge verarbeitet', $reindex['stdout']);
    T::same(1, count($audits('search:reindex')), 'search:reindex: ein Audit-Eintrag');

    $sitemap = $cli('sitemap:regenerate', '--json');
    $files = array_column((array) ($sitemap['json']['data']['files'] ?? []), 'file');
    T::check($sitemap['code'] === 0 && in_array('sitemap.xml', $files, true) && is_file($root . 'sitemap.xml'), 'sitemap:regenerate: Exit 0, sitemap.xml geschrieben', $sitemap['stdout'] . $sitemap['stderr']);
    T::check(str_contains((string) file_get_contents($root . 'sitemap.xml'), '<sitemapindex') && !str_contains($sitemap['stdout'], $root), 'sitemap:regenerate: Sitemap-Index, keine Pfade in der Ausgabe');
    T::same(['setting'], $pdo->query("SELECT category FROM cms_audit_log WHERE action = 'cli.sitemap:regenerate'")->fetchAll(PDO::FETCH_COLUMN), 'sitemap:regenerate: Audit in der Kategorie setting');

    $webhooks = $cli('webhooks:deliver', '--max-seconds=10', '--json');
    T::same([0, 0, false], [$webhooks['code'], $webhooks['json']['data']['delivered'] ?? null, $webhooks['json']['data']['budget_exhausted'] ?? null], 'webhooks:deliver ohne fällige Zustellungen: Exit 0', $webhooks['stdout'] . $webhooks['stderr']);

    // retention:run
    $pdo->exec("INSERT INTO cms_security_log (action, ip_address, created_at) VALUES ('blocked', '192.0.2.9', NOW() - INTERVAL 30 DAY), ('blocked', '192.0.2.9', NOW())");
    $dry = $cli('retention:run', '--dry-run', '--rule=security_log', '--json');
    T::same([0, true, ['security_log' => 1]], [$dry['code'], $dry['json']['data']['dry_run'] ?? null, $dry['json']['data']['due'] ?? null], 'retention:run --dry-run --rule: zählt nur, Exit 0', $dry['stdout'] . $dry['stderr']);
    $countLog = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM cms_security_log')->fetchColumn();
    T::same(2, $countLog(), 'Trockenlauf löscht nichts');
    T::same([2, 'invalid_value'], [($r = $cli('retention:run', '--rule=gibtsnicht', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'retention:run --rule=unbekannt: Exit 2');
    $lock = $hold('retention');
    T::same([75, 'lock_active', 2], [($r = $cli('retention:run', '--rule=security_log', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null, $countLog()], 'retention:run bei belegter Sperre: Exit 75, nichts gelöscht');
    flock($lock, LOCK_UN);
    fclose($lock);
    // Audit 4.3 CLI-07: Sperrdatei nicht anlegbar (Verzeichnis an ihrer Stelle) ist Exit 1 lock_unavailable, nicht 75.
    $lockFile = $root . 'cache/locks/retention.lock';
    @unlink($lockFile);
    mkdir($lockFile);
    T::same([1, 'lock_unavailable', 2], [($r = $cli('retention:run', '--rule=security_log', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null, $countLog()], 'retention:run --rule bei nicht anlegbarer Sperrdatei: Exit 1 lock_unavailable, nichts gelöscht', $r['stdout'] . $r['stderr']);
    T::check(!str_contains($r['stdout'] . $r['stderr'], rtrim($root, '/')), 'lock_unavailable: kein Pfad in der Ausgabe');
    T::same([1, 'lock_unavailable', 2], [($r = $cli('retention:run', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null, $countLog()], 'retention:run (alle Regeln) bei nicht anlegbarer Sperrdatei: Exit 1, nichts gelöscht', $r['stdout'] . $r['stderr']);
    rmdir($lockFile);
    $rule = $cli('retention:run', '--rule=security_log', '--json');
    T::same([0, ['security_log' => 1], 1], [$rule['code'], $rule['json']['data']['deleted'] ?? null, $countLog()], 'retention:run --rule: den alten Eintrag entfernt', $rule['stdout'] . $rule['stderr']);
    $full = $cli('retention:run', '--json');
    T::check($full['code'] === 0 && is_int($full['json']['data']['total'] ?? null) && isset($full['json']['data']['deleted']['audit_log']), 'retention:run: alle Regeln, Exit 0', $full['stdout'] . $full['stderr']);
    T::same(7, count($audits('retention:run')), 'retention:run: je Lauf nach dem Laden ein Audit-Eintrag (auch Trockenlauf, unbekannte Regel, belegte und nicht anlegbare Sperre)');
    // NEW-BC-01 (4.3.4): die Konsole kennt alle Regeln der Seite Löschfristen, auch die erst spät angemeldeten
    // (Community, Kommentar-IPs, Mail-Warteschlange, Feature-Telemetrie); vorher nur cms_init_admin/cms_cron_daily.
    $allDry = $cli('retention:run', '--dry-run', '--json');
    $dueKeys = array_keys((array) ($allDry['json']['data']['due'] ?? []));
    T::same(
        [0, []],
        [$allDry['code'], array_values(array_diff(['community.orphan_uploads', 'community.ip_hash', 'comment_ips', 'feature_usage', 'mail_queue', 'security_log'], $dueKeys))],
        'retention:run --dry-run: kennt auch Community-, Kommentar-IP-, Mail- und Telemetrie-Regeln',
        $allDry['stdout'] . $allDry['stderr']
    );
    $community = $cli('retention:run', '--rule=community.orphan_uploads', '--json');
    T::same([0, true], [$community['code'], array_key_exists('community.orphan_uploads', (array) ($community['json']['data']['deleted'] ?? []))], 'retention:run --rule=community.orphan_uploads: Exit 0 statt „Unbekannte Regel“', $community['stdout'] . $community['stderr']);
    $fullKeys = array_keys((array) ($full['json']['data']['deleted'] ?? []));
    T::same([], array_values(array_diff(['community.orphan_uploads', 'comment_ips', 'mail_queue', 'feature_usage'], $fullKeys)), 'retention:run ohne --rule: wendet auch diese Regeln an (wie der Tageslauf)');

    // user:create
    $weak = $stdin("kurz\n", 'user:create', '--username=konsole', '--email=konsole@example.test', '--role=editor', '--password-stdin', '--json');
    T::same([1, 'password_policy', false], [$weak['code'], $weak['json']['errors'][0]['code'] ?? null, $user('konsole')], 'user:create mit schwachem Passwort: Exit 1, kein Konto', $weak['stdout'] . $weak['stderr']);
    $empty = $stdin(null, 'user:create', '--username=konsole', '--email=konsole@example.test', '--role=editor', '--password-stdin', '--json');
    T::same([2, 'missing_value', false], [$empty['code'], $empty['json']['errors'][0]['code'] ?? null, $user('konsole')], 'user:create ohne STDIN: Exit 2, kein Konto', $empty['stdout']);
    T::same([2, 'invalid_value'], [($r = $stdin($secret . "\n", 'user:create', '--username=konsole', '--email=konsole@example.test', '--role=gott', '--password-stdin', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:create mit unbekannter Rolle: Exit 2');
    $created = $stdin($secret . "\n", 'user:create', '--username=konsole', '--email=konsole@example.test', '--role=editor', '--password-stdin', '--json');
    $row = $user('konsole');
    T::same([0, 'editor', 'active'], [$created['code'], $row['role'] ?? null, $row['status'] ?? null], 'user:create: Exit 0, Konto aktiv mit Rolle', $created['stdout'] . $created['stderr']);
    T::check(is_array($row) && password_verify($secret, (string) $row['password']) && ($created['json']['data']['id'] ?? 0) === (int) $row['id'], 'user:create: Passwort gesetzt, ID in der Ausgabe');
    T::same([1, 'username_exists'], [($r = $stdin($secret . "\n", 'user:create', '--username=konsole', '--email=andere@example.test', '--password-stdin', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:create mit vergebenem Namen: Exit 1');
    $id = (int) ($row['id'] ?? 0);

    // user:reset-password
    $newSecret = 'Zweites-Konsolen-Passwort-2027?';
    $reset = $stdin($newSecret . "\n", 'user:reset-password', '--user=konsole', '--password-stdin', '--json');
    T::check($reset['code'] === 0 && password_verify($newSecret, (string) ($user('konsole')['password'] ?? '')), 'user:reset-password --password-stdin: neues Passwort gilt', $reset['stdout'] . $reset['stderr']);
    T::same([1, 'password_policy'], [($r = $stdin("kurz\n", 'user:reset-password', '--user=' . $id, '--password-stdin', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:reset-password mit schwachem Passwort: Exit 1');
    T::check(password_verify($newSecret, (string) ($user('konsole')['password'] ?? '')), 'abgewiesenes Passwort ändert nichts');
    T::same([2, 'invalid_option'], [($r = $cli('user:reset-password', '--user=konsole', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:reset-password ohne Verfahren: Exit 2');
    T::same([1, 'user_not_found'], [($r = $cli('user:reset-password', '--user=niemand', '--send-link', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:reset-password für unbekanntes Konto: Exit 1');
    $link = $cli('user:reset-password', '--user=konsole@example.test', '--send-link', '--json');
    T::check(in_array([$link['code'], $link['json']['errors'][0]['code'] ?? ''], [[0, ''], [1, 'reset_link_failed']], true), 'user:reset-password --send-link: gesendet oder ehrlich gescheitert', $link['stdout'] . $link['stderr']);
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_password_resets WHERE email = 'konsole@example.test'")->fetchColumn(), 'user:reset-password --send-link legt einen Reset-Token an');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action LIKE 'forgot_password%'")->fetchColumn(), 'user:reset-password --send-link zählt nicht in die Drosselung des öffentlichen Formulars');
    $pdo->exec("UPDATE cms_users SET status = 'banned' WHERE id = " . $id);
    T::same([1, 'user_inactive'], [($r = $cli('user:reset-password', '--user=' . $id, '--send-link', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:reset-password --send-link für gesperrtes Konto: Exit 1');
    $pdo->exec("UPDATE cms_users SET status = 'active' WHERE id = " . $id);

    // user:unlock
    $pdo->exec("INSERT INTO cms_login_attempts (username, ip_address, action, attempted_at) VALUES
        ('uid:{$id}', '192.0.2.1', 'login_account', NOW()), ('login:konsole', '192.0.2.1', 'login_account', NOW()), ('KONSOLE', '192.0.2.1', 'login', NOW()),
        ('konsole@example.test', '192.0.2.1', 'login', NOW()), ('user:{$id}', '192.0.2.1', 'mfa_verify', NOW()),
        ('uid:1', '192.0.2.1', 'login_account', NOW()), ('admin', '192.0.2.1', 'login', NOW()), ('user:1', '192.0.2.1', 'mfa_verify', NOW()),
        ('konsole', '203.0.113.66', 'login', NOW())");
    // Audit 4.3 REST-05: Sperre je Verzeichniskonto (Schlüssel wie Auth::ldapLockKey(): DN aus user_meta ldap_dn, eingegebener Name).
    $ldapKey = static fn (string $kind, string $value): string => 'ldap:' . $kind . ':' . substr(hash('sha256', mb_strtolower(trim($value), 'UTF-8')), 0, 40);
    $pdo->exec("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES ({$id}, 'ldap_dn', 'uid=konsole,ou=people,dc=example,dc=test')");
    $ldapRow = $pdo->prepare("INSERT INTO cms_login_attempts (username, ip_address, action, attempted_at) VALUES (?, '192.0.2.1', 'ldap_account', NOW())");
    $ldapRow->execute([$ldapKey('dn', 'UID=Konsole,ou=people,dc=example,dc=test')]);
    $ldapRow->execute([$ldapKey('name', 'konsole')]);
    $ldapRow->execute([$ldapKey('dn', 'uid=fremd,ou=people,dc=example,dc=test')]);
    $fremd = 'ldap_account:' . $ldapKey('dn', 'uid=fremd,ou=people,dc=example,dc=test');
    // Audit 4.3 CLI-04: Ohne --ip bleiben die Anmeldeversuche, die in die Sperre je IP zählen (auch die des Angreifers).
    $unlock = $cli('user:unlock', '--user=konsole', '--json');
    $left = static fn (): array => $pdo->query("SELECT CONCAT(action, ':', username) FROM cms_login_attempts WHERE ip_address = '192.0.2.1' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    T::same([0, 5, 3], [$unlock['code'], $unlock['json']['data']['removed_attempts'] ?? null, $unlock['json']['data']['per_address_attempts_kept'] ?? null], 'user:unlock: Exit 0, fünf Einträge des Kontos entfernt (auch die Sperre je Verzeichniskonto), drei IP-Zeilen bleiben', $unlock['stdout'] . $unlock['stderr']);
    T::check(str_contains(implode(' ', $unlock['json']['warnings'] ?? []), '--ip=<adresse>'), 'user:unlock: Warnung nennt die verbleibenden IP-Zeilen und --ip', T::export($unlock['json']['warnings'] ?? []));
    T::same(['login:KONSOLE', 'login:konsole@example.test', 'login_account:uid:1', 'login:admin', 'mfa_verify:user:1', $fremd], $left(), 'user:unlock ohne --ip: Sperre je IP bleibt (auch die eines Angreifers)', T::export($left()));
    T::same([2, 'invalid_value'], [($r = $cli('user:unlock', '--user=konsole', '--ip=kein-ip', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:unlock --ip ohne gültige Adresse: Exit 2');
    $unlockIp = $cli('user:unlock', '--user=konsole', '--ip=192.0.2.1', '--json');
    T::same([0, 2, 1], [$unlockIp['code'], $unlockIp['json']['data']['removed_attempts'] ?? null, $unlockIp['json']['data']['per_address_attempts_kept'] ?? null], 'user:unlock --ip: nur die Zeilen dieser Adresse entfernt', $unlockIp['stdout'] . $unlockIp['stderr']);
    T::same(['login_account:uid:1', 'login:admin', 'mfa_verify:user:1', $fremd], $left(), 'user:unlock: Einträge anderer Konten bleiben (auch deren Sperre je Verzeichniskonto)', T::export($left()));
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE ip_address = '203.0.113.66' AND action = 'login'")->fetchColumn(), 'user:unlock --ip: Zähler der fremden IP bleibt');
    T::check(!str_contains($unlockIp['stdout'], '192.0.2.1'), 'user:unlock: die IP-Adresse erscheint nicht in der Ausgabe');
    $pdo->exec("DELETE FROM cms_user_meta WHERE user_id = {$id} AND meta_key = 'ldap_dn'");
    T::same([2, 'missing_value'], [($r = $cli('user:unlock', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:unlock ohne --user: Exit 2');

    // user:mfa-reset
    $pdo->exec("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES ({$id}, 'mfa_enabled', '1'), ({$id}, 'mfa_secret', 'verschluesselt')");
    $pdo->exec("INSERT INTO cms_login_attempts (username, ip_address, action, attempted_at) VALUES ('user:{$id}', '192.0.2.2', 'mfa_verify', NOW()), ('uid:{$id}', '192.0.2.2', 'login_account', NOW())");
    $denied = $cli('user:mfa-reset', '--user=konsole', '--json');
    T::same([2, 'confirmation_required', 2], [$denied['code'], $denied['json']['errors'][0]['code'] ?? null, (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE user_id = {$id} AND meta_key LIKE 'mfa_%'")->fetchColumn()], 'user:mfa-reset ohne --yes: Exit 2, MFA bleibt');
    $mfa = $cli('user:mfa-reset', '--user=konsole', '--yes', '--json');
    T::same([0, true], [$mfa['code'], $mfa['json']['data']['two_factor_reset'] ?? null], 'user:mfa-reset --yes: Exit 0', $mfa['stdout'] . $mfa['stderr']);
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE user_id = {$id} AND meta_key LIKE 'mfa_%'")->fetchColumn(), 'user:mfa-reset: Secret und Status entfernt');
    T::same(['login_account:uid:' . $id], $pdo->query("SELECT CONCAT(action, ':', username) FROM cms_login_attempts WHERE ip_address = '192.0.2.2'")->fetchAll(PDO::FETCH_COLUMN), 'user:mfa-reset: nur der MFA-Zähler zurückgesetzt, nicht die Passwortsperre');
    T::check(is_bool($mfa['json']['data']['notified'] ?? null) && (($mfa['json']['data']['notified'] ?? false) || ($mfa['json']['warnings'] ?? []) !== []), 'user:mfa-reset: Benachrichtigung gesendet oder Warnung');
    T::same([0, false], [($r = $cli('user:mfa-reset', '--user=' . $id, '--yes', '--json'))['code'], $r['json']['data']['two_factor_reset'] ?? null], 'user:mfa-reset ohne eingerichtetes MFA: Exit 0, nichts geändert');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'mfa_disabled'")->fetchColumn(), 'Fachereignis mfa_disabled einmal');

    // Audit der Kontobefehle
    $mfaAudit = $audits('user:mfa-reset');
    $meta = json_decode((string) ($mfaAudit[0]['metadata'] ?? ''), true);
    T::same([2, 'warning', $id, 'cli'], [count($mfaAudit), $mfaAudit[0]['severity'] ?? null, $meta['target_user_id'] ?? null, $meta['source'] ?? null], 'Audit user:mfa-reset: warning mit target_user_id und Quelle cli; ohne --yes kein Eintrag (vor dem Laden abgewiesen)');
    // Audit 4.3 REST-05 (4.3.3): user:unlock ohne --user und --ldap scheitert erst in execute() und steht damit im Audit.
    T::same([5, 6, 4], [count($audits('user:create')), count($audits('user:reset-password')), count($audits('user:unlock'))], 'Audit: je Lauf eines Kontobefehls nach dem Laden ein Eintrag (auch user:unlock ohne --user/--ldap), Benutzungsfehler vor dem Laden ohne');
    T::check(!str_contains((string) json_encode($audits('user:unlock')), '192.0.2.1'), 'Audit user:unlock: --ip redigiert');

    // Audit 4.3 REST-05 (4.3.3): user:unlock --ldap hebt die Sperre je Verzeichniskonto auch ohne lokales Konto auf. LDAP ist hier
    // nicht eingerichtet (Verzeichnissuche: not_configured); die Suche über das Verzeichnis prüft TESTS/ldap-login mit OpenLDAP.
    $pdo->exec('DELETE FROM cms_login_attempts');
    $neuDn = 'uid=neu.person,ou=people,dc=example,dc=test';
    $fremdDn = 'uid=fremd,ou=people,dc=example,dc=test';
    foreach ([$ldapKey('name', 'neu.person'), $ldapKey('dn', $neuDn), $ldapKey('dn', $fremdDn)] as $key) {
        $ldapRow->execute([$key]);
    }
    $pdo->exec("INSERT INTO cms_login_attempts (username, ip_address, action, attempted_at) VALUES
        ('login:neu.person', '192.0.2.1', 'login_account', NOW()), ('neu.person', '192.0.2.1', 'login', NOW()), ('neu.person', '203.0.113.66', 'login', NOW())");
    $fields = static fn (array $r): array => [$r['code'], $r['json']['data']['removed_attempts'] ?? null, $r['json']['data']['ldap_directory'] ?? null, $r['json']['data']['per_address_attempts_kept'] ?? null];
    $byName = $cli('user:unlock', '--ldap=Neu.Person', '--json');
    T::same([0, 2, 'not_configured', 2], $fields($byName), 'user:unlock --ldap=<name> ohne lokales Konto: Sperre unter dem Namen und Kontoverzögerung entfernt', $byName['stdout'] . $byName['stderr']);
    $warnings = implode(' ', $byName['json']['warnings'] ?? []);
    T::check(str_contains($warnings, '--ldap=<DN>') && str_contains($warnings, '--ip=<adresse>'), 'user:unlock --ldap: Warnungen nennen --ldap=<DN> und --ip=<adresse>', $warnings);
    T::same(['ldap_account:' . $ldapKey('dn', $neuDn), 'ldap_account:' . $ldapKey('dn', $fremdDn), 'login:neu.person'], $left(), 'user:unlock --ldap=<name>: DN-Sperre, fremde Sperre und IP-Zeile bleiben', T::export($left()));
    $byNameIp = $cli('user:unlock', '--ldap=Neu.Person', '--ip=192.0.2.1', '--json');
    T::same([0, 1, 'not_configured', 1], $fields($byNameIp), 'user:unlock --ldap --ip: nur die IP-Zeile dieser Adresse entfernt', $byNameIp['stdout'] . $byNameIp['stderr']);
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE ip_address = '203.0.113.66' AND action = 'login'")->fetchColumn(), 'user:unlock --ldap --ip: Zähler der fremden IP bleibt');
    T::check(!str_contains($byNameIp['stdout'], '192.0.2.1'), 'user:unlock --ldap: die IP-Adresse erscheint nicht in der Ausgabe');
    $byDn = $cli('user:unlock', '--ldap=UID=Neu.Person, ou=people, dc=example, dc=test', '--json');
    T::same([0, 1, 'skipped'], array_slice($fields($byDn), 0, 3), 'user:unlock --ldap=<DN> (andere Schreibweise, Leerzeichen): Sperre des DN entfernt, keine Suche', $byDn['stdout'] . $byDn['stderr']);
    T::same(['ldap_account:' . $ldapKey('dn', $fremdDn)], $left(), 'user:unlock --ldap=<DN>: nur die fremde Sperre bleibt', T::export($left()));
    // Maskiertes Komma im Wert (AD: „CN=Muster\, Lena“): Das Leerzeichen danach gehört zum Wert und bleibt; die Leerzeichen
    // um trennende Kommas zählen weiter nicht.
    $maskDn = 'cn=muster\\, lena,ou=people,dc=example,dc=test';
    $ldapRow->execute([$ldapKey('dn', $maskDn)]);
    $byMaskDn = $cli('user:unlock', '--ldap=CN=Muster\\, Lena, OU=people, DC=example, DC=test', '--json');
    T::same([0, 1, 'skipped'], array_slice($fields($byMaskDn), 0, 3), 'user:unlock --ldap=<DN> mit maskiertem Komma und Leerzeichen: Sperre entfernt', $byMaskDn['stdout'] . $byMaskDn['stderr']);
    T::same(['ldap_account:' . $ldapKey('dn', $fremdDn)], $left(), 'user:unlock --ldap=<DN> mit maskiertem Komma: nur die fremde Sperre bleibt', T::export($left()));
    // Lokales Konto mit DN: dessen DN-Sperre wird mit aufgehoben, die Ausgabe verweist auf --user.
    $pdo->exec("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES ({$id}, 'ldap_dn', 'uid=konsole,ou=people,dc=example,dc=test')");
    $ldapRow->execute([$ldapKey('dn', 'uid=konsole,ou=people,dc=example,dc=test')]);
    $linked = $cli('user:unlock', '--ldap=konsole', '--json');
    T::same([0, 1, $id], [$linked['code'], $linked['json']['data']['removed_attempts'] ?? null, $linked['json']['data']['local_user_id'] ?? null], 'user:unlock --ldap=<name> mit lokalem Konto: dessen DN-Sperre entfernt, Konto-ID in der Ausgabe', $linked['stdout'] . $linked['stderr']);
    T::check(str_contains(implode(' ', $linked['json']['warnings'] ?? []), 'user:unlock --user=' . $id), 'user:unlock --ldap mit lokalem Konto: Warnung verweist auf --user', T::export($linked['json']['warnings'] ?? []));
    $pdo->exec("DELETE FROM cms_user_meta WHERE user_id = {$id} AND meta_key = 'ldap_dn'");
    T::same([2, 'invalid_option'], [($r = $cli('user:unlock', '--user=konsole', '--ldap=x', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:unlock mit --user und --ldap: Exit 2');
    T::same([2, 'missing_value'], [($r = $cli('user:unlock', '--ldap=', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:unlock mit leerem --ldap: Exit 2');
    $cli('user:unlock', '--ldap=neu.person@example.test', '--json');
    $ldapAudits = array_map(static fn (array $row): array => (array) json_decode((string) $row['metadata'], true), $audits('user:unlock'));
    $lastAudit = end($ldapAudits);
    T::same(['[entfernt]', 'not_configured'], [$lastAudit['options']['ldap'] ?? null, $lastAudit['ldap_directory'] ?? null], 'Audit user:unlock --ldap: E-Mail-Adresse redigiert, Ergebnis der Verzeichnissuche');
    $linkedAudit = array_values(array_filter($ldapAudits, static fn (array $m): bool => ($m['options']['ldap'] ?? '') === 'konsole'));
    T::same($id, $linkedAudit[0]['target_user_id'] ?? null, 'Audit user:unlock --ldap mit lokalem Konto: target_user_id');
    $pdo->exec('DELETE FROM cms_login_attempts');

    // Audit 4.3 CLI-05: user:mfa-reset entfernt seit 4.3.3 standardmäßig alle Passkeys, --keep-passkeys behält sie;
    // --revoke-passkeys bleibt als wirkungsloser Kompatibilitätsschalter; Sitzungen auf Wunsch beenden.
    $pdo->exec("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES ({$id}, 'mfa_enabled', '1'), ({$id}, 'mfa_secret', 'verschluesselt')");
    $pdo->exec("INSERT INTO cms_passkey_credentials (user_id, credential_id, public_key, name, user_verified) VALUES ({$id}, 'cli05-a', 'pk', 'A', NULL), ({$id}, 'cli05-b', 'pk', 'B', 1), (1, 'cli05-admin', 'pk', 'Admin', 1)");
    $pk = static fn (int $u): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_passkey_credentials WHERE user_id = {$u}")->fetchColumn();
    $mfaRows = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE user_id = {$id} AND meta_key LIKE 'mfa_%'")->fetchColumn();
    $conflict = $cli('user:mfa-reset', '--user=konsole', '--yes', '--keep-passkeys', '--revoke-passkeys', '--json');
    T::same([2, 'invalid_option', 2, 2], [$conflict['code'], $conflict['json']['errors'][0]['code'] ?? null, $pk($id), $mfaRows()], 'user:mfa-reset --keep-passkeys --revoke-passkeys: Exit 2, nichts geändert', $conflict['stdout'] . $conflict['stderr']);
    T::check(str_contains((string) ($conflict['json']['errors'][0]['message'] ?? ''), 'Die Optionen --keep-passkeys und --revoke-passkeys schließen sich aus.'), 'user:mfa-reset: Meldung nennt den Widerspruch der Schalter', (string) ($conflict['json']['errors'][0]['message'] ?? ''));
    $conflictAudit = $audits('user:mfa-reset');
    $conflictMeta = json_decode((string) (end($conflictAudit)['metadata'] ?? ''), true) ?: [];
    T::same(['invalid_option', 2], [$conflictMeta['code'] ?? null, $conflictMeta['exit_code'] ?? null], 'Audit user:mfa-reset bei widersprüchlichen Schaltern: nach dem Laden abgewiesen, Code invalid_option');
    $kept = $cli('user:mfa-reset', '--user=konsole', '--yes', '--keep-passkeys', '--json');
    T::same([0, true, 2, 0, 2], [$kept['code'], $kept['json']['data']['two_factor_reset'] ?? null, $kept['json']['data']['passkeys'] ?? null, $kept['json']['data']['passkeys_revoked'] ?? null, $pk($id)], 'user:mfa-reset --keep-passkeys: TOTP zurückgesetzt, Passkeys gemeldet und behalten', $kept['stdout'] . $kept['stderr']);
    $keptWarnings = implode(' ', $kept['json']['warnings'] ?? []);
    T::check(str_contains($keptWarnings, '--keep-passkeys') && !str_contains($keptWarnings, '--revoke-passkeys'), 'user:mfa-reset --keep-passkeys: Warnung bei verbleibenden Passkeys', $keptWarnings);
    $pdo->exec("INSERT INTO cms_sessions (id, user_id, ip_address, user_agent, expires_at) VALUES ('cli05-s1', {$id}, '192.0.2.5', 'x', NOW() + INTERVAL 1 HOUR), ('cli05-s2', 1, '192.0.2.5', 'x', NOW() + INTERVAL 1 HOUR)");
    $revoke = $cli('user:mfa-reset', '--user=konsole', '--yes', '--end-sessions', '--json');
    T::same([0, false, 2, 0, true, false], [$revoke['code'], $revoke['json']['data']['two_factor_reset'] ?? null, $revoke['json']['data']['passkeys_revoked'] ?? null, $revoke['json']['data']['passkeys'] ?? null, $revoke['json']['data']['sessions_ended'] ?? null, str_contains(implode(' ', $revoke['json']['warnings'] ?? []), 'Passkey')], 'user:mfa-reset --end-sessions ohne TOTP: Passkeys standardmäßig entfernt, Sitzungen beendet', $revoke['stdout'] . $revoke['stderr']);
    T::same([0, 1], [$pk($id), $pk(1)], 'Passkey des anderen Kontos bleibt');
    $sessions = static fn (int $u): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_sessions WHERE user_id = {$u}")->fetchColumn();
    T::same([0, 1, '1'], [$sessions($id), $sessions(1), $pdo->query("SELECT meta_value FROM cms_user_meta WHERE user_id = {$id} AND meta_key = 'auth_token_version'")->fetchColumn()], 'Sitzungen des Kontos beendet, Token-Version erhöht, anderes Konto unberührt');
    T::same([1, 1], [
        (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'passkeys_revoked' AND entity_id = {$id}")->fetchColumn(),
        (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'sessions_revoked' AND metadata LIKE '%\"initiator\":\"cli\"%'")->fetchColumn(),
    ], 'Audit passkeys_revoked und sessions_revoked (Initiator cli)');
    $again = $cli('user:mfa-reset', '--user=konsole', '--yes', '--revoke-passkeys', '--json');
    T::same([0, false, 0, 0, []], [$again['code'], $again['json']['data']['two_factor_reset'] ?? null, $again['json']['data']['passkeys_revoked'] ?? null, $again['json']['data']['passkeys'] ?? null, $again['json']['warnings'] ?? []], 'user:mfa-reset --revoke-passkeys (Kompatibilität) wiederholt: nichts mehr zu tun, keine Warnung', $again['stdout']);
    $pdo->exec("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES ({$id}, 'mfa_enabled', '1'), ({$id}, 'mfa_secret', 'verschluesselt')");
    $pdo->exec("INSERT INTO cms_passkey_credentials (user_id, credential_id, public_key, name, user_verified) VALUES ({$id}, 'cli05-c', 'pk', 'C', 1)");
    $both = $cli('user:mfa-reset', '--user=konsole', '--yes', '--json');
    T::same([0, true, 1, 0, 0, 0], [$both['code'], $both['json']['data']['two_factor_reset'] ?? null, $both['json']['data']['passkeys_revoked'] ?? null, $both['json']['data']['passkeys'] ?? null, $pk($id), $mfaRows()], 'user:mfa-reset ohne Schalter: TOTP und Passkeys entfernt (Standard seit 4.3.3)', $both['stdout'] . $both['stderr']);
    T::check(is_bool($both['json']['data']['notified'] ?? null) && str_contains((string) ($both['json']['message'] ?? ''), 'Passkey(s) entfernt'), 'user:mfa-reset ohne Schalter: Meldung nennt entfernte Passkeys', (string) ($both['json']['message'] ?? ''));

    // Audit 4.3 CLI-03: Eine reine Zahl sucht ID und Benutzernamen; zwei Treffer sind ein Benutzungsfehler.
    $pdo->exec("INSERT INTO cms_users (id, username, email, password, display_name, role, status, created_at) VALUES
        (1001, 'ziel', 'ziel@example.test', 'x', 'Ziel', 'admin', 'active', NOW()),
        (1002, '4711', 'zahl@example.test', 'x', 'Zahl', 'member', 'active', NOW()),
        (1003, '1001', 'kollision@example.test', 'x', 'Kollision', 'member', 'active', NOW()),
        (1004, '1004', 'selbst@example.test', 'x', 'Selbst', 'member', 'active', NOW())");
    $pdo->exec("INSERT INTO cms_user_meta (user_id, meta_key, meta_value) VALUES (1001, 'mfa_enabled', '1'), (1001, 'mfa_secret', 'v'), (1003, 'mfa_enabled', '1'), (1003, 'mfa_secret', 'v')");
    T::same([0, 1002], [($r = $cli('user:unlock', '--user=4711', '--json'))['code'], $r['json']['data']['id'] ?? null], '--user=4711: numerischer Benutzername ohne gleiche ID wird gefunden', $r['stdout'] . $r['stderr']);
    $ambiguous = $cli('user:unlock', '--user=1001', '--json');
    $ambiguousMessage = (string) ($ambiguous['json']['errors'][0]['message'] ?? '');
    T::same([2, 'ambiguous_user'], [$ambiguous['code'], $ambiguous['json']['errors'][0]['code'] ?? null], '--user=1001 passt auf ID 1001 und Benutzername 1001: Exit 2', $ambiguous['stdout'] . $ambiguous['stderr']);
    T::check(str_contains($ambiguousMessage, 'ID 1003') && !str_contains($ambiguousMessage, 'ziel') && !str_contains($ambiguousMessage, '@'), 'ambiguous_user: Meldung nennt nur IDs, keine Namen oder Adressen', $ambiguousMessage);
    T::same([2, 'ambiguous_user'], [($r = $cli('user:mfa-reset', '--user=1001', '--yes', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'user:mfa-reset --user=1001: Exit 2, nichts geändert');
    T::same(4, (int) $pdo->query("SELECT COUNT(*) FROM cms_user_meta WHERE user_id IN (1001, 1003) AND meta_key LIKE 'mfa_%'")->fetchColumn(), 'ambiguous_user: MFA beider Konten bleibt');
    T::same([0, 1004], [($r = $cli('user:unlock', '--user=1004', '--json'))['code'], $r['json']['data']['id'] ?? null], '--user=1004: ID und Name desselben Kontos sind eindeutig');
    T::same([0, 1003], [($r = $cli('user:unlock', '--user=kollision@example.test', '--json'))['code'], $r['json']['data']['id'] ?? null], 'Ausweg über die E-Mail-Adresse');
    $lastMfa = $audits('user:mfa-reset');
    $lastMeta = json_decode((string) (end($lastMfa)['metadata'] ?? ''), true) ?: [];
    T::same(['ambiguous_user', 2, false], [$lastMeta['code'] ?? null, $lastMeta['exit_code'] ?? null, isset($lastMeta['target_user_id'])], 'Audit user:mfa-reset bei ambiguous_user: Code und Exit 2, kein Zielkonto');
    $allAudit = (string) json_encode($pdo->query('SELECT description, metadata FROM cms_audit_log')->fetchAll(PDO::FETCH_ASSOC));
    $logs = '';
    foreach (glob($root . 'logs/*') ?: [] as $file) {
        $logs .= (string) file_get_contents($file);
    }
    foreach ([$secret, $newSecret] as $value) {
        T::check(!str_contains($allAudit, $value) && !str_contains($logs, $value), 'Passwort steht weder im Audit noch in einem Log');
    }
    T::check(!str_contains($created['stdout'] . $reset['stdout'], $secret) && !str_contains($reset['stdout'], $newSecret), 'Passwort erscheint nicht in der Ausgabe');
});

T::run('Audit 4.3 TEST-reindex-resume: search:reindex mit --max-seconds abbrechen und fortsetzen gegen MariaDB', static function (): void {
    $site = cliSite('rx');
    if ($site === null) {
        return;
    }
    ['root' => $root, 'pdo' => $pdo, 'cli' => $cli] = $site;
    @mkdir($root . 'plugins', 0775, true);
    // 175 Beiträge = vier Stapel zu je 50 (50, 50, 50, 25).
    $insert = $pdo->prepare("INSERT INTO cms_posts (title, slug, content, status, author_id, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', 1, NOW(), NOW(), NOW())");
    for ($i = 1; $i <= 175; $i++) {
        $insert->execute(['Wiederaufnahme ' . $i, 'wiederaufnahme-' . $i, '<p>Suchbarer Inhalt ' . $i . '</p>']);
    }
    T::same(0, (int) $pdo->query('SELECT COUNT(*) FROM cms_pages')->fetchColumn(), 'Vorbedingung: keine Seiten');
    // Dokumente einer Index-Datei: Zeilen, verschiedene IDs, info.total_documents, verschiedene doc_id in doclist.
    $docs = static function (string $file): array {
        $index = new PDO('sqlite:' . $file);

        return [
            (int) $index->query('SELECT COUNT(*) FROM cms_documents')->fetchColumn(),
            (int) $index->query('SELECT COUNT(DISTINCT id) FROM cms_documents')->fetchColumn(),
            // Seit 4.6.1 zwei Felder je Dokument: freie Angaben unter der Nummer, der Text unter der negativen.
            (int) $index->query("SELECT value FROM info WHERE key = 'total_documents'")->fetchColumn() / 2,
            (int) $index->query('SELECT COUNT(DISTINCT doc_id) FROM doclist')->fetchColumn() / 2,
        ];
    };
    $files = static fn (): array => array_map('basename', glob($root . 'cache/search/doc-*.index') ?: []);

    // Lauf 1: Testuhr mit 1 s je Abfrage; bei --max-seconds=5 laufen genau vier Schritte
    // (page/de leer, page/en leer, post/de Stapel 1 und 2).
    file_put_contents($root . 'plugins/cli-clock.json', '{"tick": 1}');
    $first = $cli('search:reindex', '--max-seconds=5', '--json');
    $data = (array) ($first['json']['data'] ?? []);
    T::same(
        [0, ['budget_exhausted'], true, false, 'running', 100, 175],
        [$first['code'], $first['json']['warnings'] ?? null, $data['budget_exhausted'] ?? null, $data['resumed'] ?? null, $data['status'] ?? null, $data['processed'] ?? null, $data['total'] ?? null],
        'Lauf 1: Budget erschöpft nach vier Schritten, Exit 0',
        $first['stdout'] . $first['stderr']
    );
    $job = $pdo->query('SELECT COUNT(*) AS n, MAX(status) AS status, MAX(lock_token) AS lock_token, MAX(locked_until) AS locked_until, MAX(state_json) AS state_json FROM cms_batch_jobs')->fetch(PDO::FETCH_ASSOC);
    T::same([1, 'running', null, null], [(int) $job['n'], $job['status'], $job['lock_token'], $job['locked_until']], 'Auftrag läuft weiter, Sperre freigegeben');
    $state = json_decode((string) $job['state_json'], true) ?: [];
    $queue = array_slice((array) ($state['queue'] ?? []), 0, 3);
    T::same([[['page', 'de'], ['page', 'en'], ['post', 'de']], 2, 100], [$queue, $state['pos'] ?? null, $state['cursor'] ?? null], 'Vorbedingung: Reihenfolge der Warteschlange, Stand post/de nach 100', (string) $job['state_json']);
    T::check(in_array('doc-post-de.building.index', $files(), true) && !in_array('doc-post-de.index', $files(), true), 'Aufbau-Datei mit Zwischenstand, noch kein aktiver Index', implode(', ', $files()));
    T::same([100, 100, 100, 100], $docs($root . 'cache/search/doc-post-de.building.index'), 'Aufbau-Datei: 100 Dokumente');

    // Lauf 2: echte Uhr; derselbe Auftrag wird fortgesetzt, die Aufbau-Datei bleibt erhalten.
    unlink($root . 'plugins/cli-clock.json');
    $second = $cli('search:reindex', '--max-seconds=60', '--json');
    $data = (array) ($second['json']['data'] ?? []);
    T::same(
        [0, [], true, 'done', $first['json']['data']['job_id'] ?? -1, 175, 175],
        [$second['code'], $second['json']['warnings'] ?? null, $data['resumed'] ?? null, $data['status'] ?? null, $data['job_id'] ?? null, $data['processed'] ?? null, $data['total'] ?? null],
        'Lauf 2: setzt denselben Auftrag fort und beendet ihn (175, nicht 275)',
        $second['stdout'] . $second['stderr']
    );
    T::same(1, (int) $pdo->query('SELECT COUNT(*) FROM cms_batch_jobs')->fetchColumn(), 'kein zweiter Auftrag');
    T::same([], array_values(array_filter($files(), static fn (string $file): bool => str_contains($file, '.building.'))), 'keine Aufbau-Dateien übrig');
    T::same([175, 175, 175, 175], $docs($root . 'cache/search/doc-post-de.index'), 'aktiver Index ohne Doppel');
    $ids = (new PDO('sqlite:' . $root . 'cache/search/doc-post-de.index'))->query('SELECT id FROM cms_documents ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    T::same(array_map('intval', $pdo->query('SELECT id FROM cms_posts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)), array_map('intval', $ids), 'Index enthält genau die Beiträge');
    T::same(2, (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action = 'cli.search:reindex'")->fetchColumn(), 'je Lauf ein Audit-Eintrag');
});

T::run('W2.4: backup:restore gegen MariaDB (Sperre, Wartungsmodus, Rückfall, Audit)', static function (): void {
    $site = cliSite('w24');
    if ($site === null) {
        return;
    }
    ['root' => $root, 'pdo' => $pdo, 'cli' => $cli, 'hold' => $hold] = $site;
    $set = static function (string $name, string $value) use ($pdo): void {
        $pdo->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)')->execute([$name, $value]);
    };
    $get = static fn (string $name): string|false => $pdo->query('SELECT option_value FROM cms_settings WHERE option_name = ' . $pdo->quote($name))->fetchColumn();
    $set('w24_marker', 'vorher');
    $set('maintenance_mode', '0');
    $created = $cli('backup:create', '--type=database', '--json');
    $name = (string) ($created['json']['data']['name'] ?? '');
    T::check($created['code'] === 0 && $name !== '', 'Sicherung angelegt', $created['stdout'] . $created['stderr']);
    $set('w24_marker', 'nachher');
    $code = static fn (array $r): array => [$r['code'], $r['json']['errors'][0]['code'] ?? ''];

    T::same([2, 'confirmation_required', 'nachher'], [...$code($cli('backup:restore', $name, '--json')), $get('w24_marker')], 'ohne --yes: Exit 2, nichts geändert');
    T::same([1, 'backup_not_found'], $code($cli('backup:restore', 'database_backup_1999-01-01_00-00-00', '--yes', '--json')), 'unbekannte Sicherung: Exit 1');
    T::same([2, 'invalid_value'], $code($cli('backup:restore', '../config', '--yes', '--json')), 'Pfad als Name: Exit 2');

    // Audit 4.3 CLI-09: Die belegte Sperre wird vor dem Wartungsmodus erkannt (kein Ein/Aus, kein Audit system.maintenance.*).
    $toggles = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_log WHERE action LIKE 'system.maintenance.%'")->fetchColumn();
    $togglesBefore = $toggles();
    $lock = $hold('backup');
    T::same([75, 'lock_active', 'nachher', '0'], [...$code($cli('backup:restore', $name, '--yes', '--json')), $get('w24_marker'), $get('maintenance_mode')], 'belegte Sperre: Exit 75, nichts geändert, Wartung wieder aus');
    T::same([75, 'lock_active', '0'], [...$code($cli('backup:restore', $name, '--yes', '--keep-maintenance', '--json')), $get('maintenance_mode')], 'belegte Sperre mit --keep-maintenance: Wartung bleibt aus');
    T::same(0, $toggles() - $togglesBefore, 'belegte Sperre: Wartungsmodus nicht angefasst (kein Audit system.maintenance.*)');
    flock($lock, LOCK_UN);
    fclose($lock);
    // Audit 4.3 F7-1 (4.3.3): Ein laufendes Datenbank-Update (Sperre schema) hält die Wiederherstellung ebenso ab.
    $lock = $hold('schema');
    $r = $cli('backup:restore', $name, '--yes', '--json');
    T::same([75, 'lock_active', 'nachher', '0'], [...$code($r), $get('w24_marker'), $get('maintenance_mode')], 'Sperre schema belegt (Datenbank-Update läuft): Exit 75, nichts geändert, Wartung unberührt', $r['stdout'] . $r['stderr']);
    T::check(str_contains((string) ($r['json']['errors'][0]['message'] ?? ''), 'Datenbank-Update läuft bereits'), 'Meldung nennt das Datenbank-Update', (string) ($r['json']['errors'][0]['message'] ?? ''));
    T::same(0, $toggles() - $togglesBefore, 'Sperre schema: Wartungsmodus nicht angefasst');
    flock($lock, LOCK_UN);
    fclose($lock);

    // Sicherung einer neueren Core-Version
    $copy = static function (string $from, string $to) use ($root): string {
        $dir = $root . 'backups/' . $to . '/';
        mkdir($dir, 0775);
        foreach (glob($root . 'backups/' . $from . '/*') ?: [] as $file) {
            copy($file, $dir . basename($file));
        }

        return $dir;
    };
    $manifest = static fn (string $dir): array => json_decode((string) file_get_contents($dir . 'manifest.json'), true);
    $dir = $copy($name, 'database_backup_2099-01-01_00-00-01');
    $data = $manifest($dir);
    $data['cms_version'] = '99.0.0';
    file_put_contents($dir . 'manifest.json', json_encode($data));
    T::same([3, 'backup_newer', 'nachher'], [...$code($cli('backup:restore', 'database_backup_2099-01-01_00-00-01', '--yes', '--json')), $get('w24_marker')], 'Sicherung einer neueren Version: Exit 3 ohne --allow-newer');

    // Prüfsumme stimmt nicht: abgewiesen vor jeder Änderung
    $dir = $copy($name, 'database_backup_2099-01-01_00-00-02');
    $dump = (string) $manifest($dir)['database'];
    file_put_contents($dir . $dump, 'kaputt', FILE_APPEND);
    T::same([1, 'restore_rejected', 'nachher', '0'], [...$code($cli('backup:restore', 'database_backup_2099-01-01_00-00-02', '--yes', '--json')), $get('w24_marker'), $get('maintenance_mode')], 'veränderte Sicherung: Exit 1, nichts geändert, Wartung wieder aus');

    // Import scheitert mittendrin (Prüfsumme nachgerechnet): Rückfall auf den Stand davor
    $dir = $copy($name, 'database_backup_2099-01-01_00-00-03');
    $sql = (string) gzdecode((string) file_get_contents($dir . $dump));
    $at = (int) strpos($sql, 'INSERT INTO `cms_settings`');
    $sql = substr($sql, 0, $at) . "INSERT INTO `cms_gibt_es_nicht` VALUES (1);\n" . substr($sql, $at);
    file_put_contents($dir . $dump, gzencode($sql));
    $data = $manifest($dir);
    $data['checksums']['database']['value'] = hash_file('sha256', $dir . $dump);
    file_put_contents($dir . 'manifest.json', json_encode($data));
    $rolled = $cli('backup:restore', 'database_backup_2099-01-01_00-00-03', '--yes', '--json');
    T::same([1, 'restore_rolled_back', 'nachher', '0'], [...$code($rolled), $get('w24_marker'), $get('maintenance_mode')], 'gescheiterter Import: Exit 1, Stand wie vorher, Wartung wieder aus', $rolled['stdout'] . $rolled['stderr']);
    T::check(str_contains((string) ($rolled['json']['errors'][0]['message'] ?? ''), 'zurückgespielt'), 'Meldung nennt den Rückfall');

    // Audit 4.3 CLI-09: Der Rollback-Snapshot löst cms_backup_created nicht aus (Positivkontrolle über backup:create).
    @mkdir($root . 'plugins', 0775, true);
    file_put_contents($root . 'plugins/cli-hooks.php', <<<'PHP'
<?php
declare(strict_types=1);

\CMS\Hooks::addAction('cms_backup_created', static function (string $name, string $type): void {
    file_put_contents(ABSPATH . 'cache/w24-created.log', $name . ' ' . $type . "\n", FILE_APPEND);
});
PHP);
    $control = $cli('backup:create', '--type=database', '--json');
    T::check($control['code'] === 0 && str_ends_with(trim((string) @file_get_contents($root . 'cache/w24-created.log')), ' database'), 'Positivkontrolle: backup:create löst cms_backup_created aus', $control['stdout'] . $control['stderr']);
    @unlink($root . 'cache/w24-created.log');

    // Erfolg
    $restored = $cli('backup:restore', $name, '--yes', '--json');
    $rollback = (string) ($restored['json']['data']['rollback_backup'] ?? '');
    T::same('', (string) @file_get_contents($root . 'cache/w24-created.log'), 'Rollback-Snapshot löst cms_backup_created nicht aus (keine Offsite-Kopie, keine Aufbewahrung)');
    T::same($name, $manifest($root . 'backups/' . $rollback . '/')['rollback_for'] ?? null, 'Manifest des Snapshots nennt die eingespielte Sicherung (rollback_for)');
    @unlink($root . 'plugins/cli-hooks.php');
    T::same([0, 'vorher', '0', true, false, false], [$restored['code'], $get('w24_marker'), $get('maintenance_mode'), $restored['json']['data']['restored_database'] ?? null, $restored['json']['data']['restored_files'] ?? null, $restored['json']['data']['maintenance'] ?? null], 'Wiederherstellung: Exit 0, alter Stand, Wartung aus', $restored['stdout'] . $restored['stderr']);
    T::check($rollback !== '' && is_file($root . 'backups/' . $rollback . '/manifest.json'), 'Rollback-Snapshot liegt vor', $rollback);
    $snapshot = $root . 'backups/' . $rollback . '/' . (string) ($manifest($root . 'backups/' . $rollback . '/')['database'] ?? '-');
    $snapshotSql = is_file($snapshot) ? (string) gzdecode((string) file_get_contents($snapshot)) : '';
    T::check(preg_match("/'maintenance_mode',\\s*'1'/", $snapshotSql) === 1 && str_contains($snapshotSql, "'nachher'"), 'Rollback-Snapshot entstand mit eingeschalteter Wartung und dem Stand vor dem Import');
    $audit = $pdo->query("SELECT severity, metadata FROM cms_audit_log WHERE action = 'cli.backup:restore' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $meta = json_decode((string) ($audit['metadata'] ?? ''), true);
    T::same(['warning', $name, $rollback, true, 'cli'], [$audit['severity'] ?? null, $meta['name'] ?? null, $meta['rollback_backup'] ?? null, $meta['restored_database'] ?? null, $meta['source'] ?? null], 'Audit nach dem Import: warning mit Sicherung, Rollback-Snapshot und Quelle cli');

    // Wartungsmodus war vorher an bzw. --keep-maintenance: bleibt an, obwohl die Sicherung ihn aus hatte
    $set('maintenance_mode', '1');
    T::same([0, '1', true], [($r = $cli('backup:restore', $name, '--yes', '--json'))['code'], $get('maintenance_mode'), $r['json']['data']['maintenance'] ?? null], 'Wartung war an: bleibt nach dem Import an');
    $set('maintenance_mode', '0');
    T::same([0, '1'], [$cli('backup:restore', $name, '--yes', '--keep-maintenance', '--json')['code'], $get('maintenance_mode')], '--keep-maintenance: Wartung bleibt an');

    // Audit 4.3 CLI-01: Vollsicherung (Dump + Datei-Archiv) mit Wartung aus. Der Dump legt settings mit maintenance_mode = 0
    // neu an; bis zum Ende der Dateiwiederherstellung muss die Wartung trotzdem gelten, während des Imports die Update-Sperre.
    $set('maintenance_mode', '0');
    file_put_contents($root . 'uploads/w24-datei.txt', 'aus der Sicherung');
    $full = $cli('backup:create', '--type=full', '--json');
    $fullName = (string) ($full['json']['data']['name'] ?? '');
    T::check($full['code'] === 0 && $fullName !== '', 'Vollsicherung angelegt', $full['stdout'] . $full['stderr']);
    @mkdir($root . 'plugins', 0775, true);
    file_put_contents($root . 'plugins/cli-hooks.php', <<<'PHP'
<?php
declare(strict_types=1);

\CMS\Hooks::addAction('cms_backup_database_restored', static function (string $name, bool $withFiles): void {
    $db = \CMS\Database::instance();
    file_put_contents(ABSPATH . 'cache/w24-hook.json', json_encode([
        'name' => $name,
        'with_files' => $withFiles,
        'maintenance_mode' => (string) $db->get_var('SELECT option_value FROM ' . $db->getPrefix() . "settings WHERE option_name = 'maintenance_mode'"),
        'maintenance_active' => \CMS\Services\AdminToolbarService::maintenanceActive(),
        'update_lock' => is_file(ABSPATH . 'cache/.update.lock'),
    ]));
    // Audit 4.3 F7-1 (4.3.3): Ein Datenbank-Update während der Wiederherstellung wird abgelehnt.
    $run = (new \CMS\DatabaseUpdateRunner($db))->run();
    $hook = json_decode((string) file_get_contents(ABSPATH . 'cache/w24-hook.json'), true);
    $hook['schema_run'] = $run['error_code'] ?? (!empty($run['success']) ? 'ok' : 'failed');
    $hook['schema_message'] = (string) ($run['message'] ?? '');
    file_put_contents(ABSPATH . 'cache/w24-hook.json', json_encode($hook));
});
PHP);
    $restoredFull = $cli('backup:restore', $fullName, '--yes', '--json');
    $hook = json_decode((string) @file_get_contents($root . 'cache/w24-hook.json'), true) ?: [];
    T::same([0, true, true], [$restoredFull['code'], $restoredFull['json']['data']['restored_database'] ?? null, $restoredFull['json']['data']['restored_files'] ?? null], 'Vollsicherung eingespielt: Datenbank und Dateien', $restoredFull['stdout'] . $restoredFull['stderr']);
    $schemaRun = [$hook['schema_run'] ?? null, (string) ($hook['schema_message'] ?? '')];
    unset($hook['schema_run'], $hook['schema_message']);
    T::same(['name' => $fullName, 'with_files' => true, 'maintenance_mode' => '1', 'maintenance_active' => true, 'update_lock' => false], $hook, 'nach dem Import, vor den Dateien: Wartung wieder an (Sicherung hatte sie aus), Update-Sperre schon frei');
    T::same('lock_active', $schemaRun[0], 'Audit 4.3 F7-1: Datenbank-Update während der Wiederherstellung: lock_active');
    T::check(str_contains($schemaRun[1], 'Eine Wiederherstellung läuft bereits'), 'Meldung nennt die Wiederherstellung', $schemaRun[1]);
    $after = $cli('schema:update', '--json');
    T::same(0, $after['code'], 'nach der Wiederherstellung: schema:update läuft (Sperre frei)', $after['stdout'] . $after['stderr']);
    T::same(['0', false], [$get('maintenance_mode'), is_file($root . 'cache/.update.lock')], 'danach: Wartung wie vorher aus, keine Update-Sperre');

    // Während des Imports: Update-Sperre (Dump mit eingeschobener Pause, Prüfsumme nachgerechnet; Lauf im Hintergrund)
    @unlink($root . 'cache/w24-hook.json');
    $dir = $copy($fullName, 'full_backup_2099-01-01_00-00-04');
    $data = $manifest($dir);
    $fullDump = (string) $data['database'];
    $sql = (string) gzdecode((string) file_get_contents($dir . $fullDump));
    $at = (int) strpos($sql, 'INSERT INTO `cms_settings`');
    file_put_contents($dir . $fullDump, gzencode(substr($sql, 0, $at) . "DO SLEEP(3);\n" . substr($sql, $at)));
    $data['checksums']['database']['value'] = hash_file('sha256', $dir . $fullDump);
    file_put_contents($dir . 'manifest.json', json_encode($data));
    $handle = proc_open($site['command'](['backup:restore', 'full_backup_2099-01-01_00-00-04', '--yes', '--json']), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $seen = '';
    for ($i = 0; $i < 300 && $seen === ''; $i++) {
        $seen = is_file($root . 'cache/.update.lock') ? trim((string) @file_get_contents($root . 'cache/.update.lock')) : '';
        usleep(50000);
    }
    // Der echte Einstieg cli.php prüft die Update-Sperre vor der Konfiguration (die Testinstallation nutzt sonst harness.php).
    copy(dirname(__DIR__, 2) . '/CMS/cli.php', $root . 'cli.php');
    $busy = $site['process'](escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . 'cli.php') . ' status --json');
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($handle);
    T::check(ctype_digit($seen) && (int) $seen > time() && (int) $seen <= time() + 3600, 'während des Imports: cache/.update.lock mit Ablaufzeit (höchstens 60 Minuten)', $seen);
    T::same(75, $busy['code'], 'währenddessen: weiterer Konsolenaufruf (cli.php) endet mit Exit 75 (Update-Sperre)', $busy['stdout'] . $busy['stderr']);
    T::same([0, false, '0'], [$exit, is_file($root . 'cache/.update.lock'), $get('maintenance_mode')], 'danach: Exit 0, Sperre entfernt, Wartung wie vorher', $out);
    @unlink($root . 'plugins/cli-hooks.php');
});

T::run('W2.5: Plugin-Befehl gegen MariaDB (Filter cms_cli_commands, Audit, --no-plugins)', static function (): void {
    $site = cliSite('w25');
    if ($site === null) {
        return;
    }
    ['root' => $root, 'pdo' => $pdo, 'cli' => $cli] = $site;
    @mkdir($root . 'plugins', 0775, true);
    file_put_contents($root . 'plugins/cli-test.php', <<<'PHP'
<?php
declare(strict_types=1);

// Audit 4.3 F7-3: Ausgabe am Ausgaberahmen vorbei, beim Laden und im Befehl.
echo "Plugin geladen\n";

final class CliTestPluginPing extends \CMS\Cli\AbstractCommand
{
    public function description(): string
    {
        return 'Testplugin: schreibt einen Zeitstempel';
    }

    public function options(): array
    {
        return ['note' => ['value' => true, 'description' => 'Notiz']];
    }

    public function writes(): bool
    {
        return true;
    }

    public function auditCategory(): string
    {
        return 'plugin';
    }

    public function execute(\CMS\Cli\Input $input, \CMS\Cli\Output $output): \CMS\Ops\RunResult
    {
        echo "im Befehl\n";
        $db = \CMS\Database::instance();
        $db->execute('INSERT INTO ' . $db->getPrefix() . 'settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)', ['cli_plugin_ping', (string) $input->option('note', 'leer')]);

        return \CMS\Ops\RunResult::ok('Ping gespeichert.', ['note' => (string) $input->option('note', 'leer')]);
    }
}

\CMS\Hooks::addFilter('cms_cli_commands', static function (array $commands): array {
    $commands['demo:ping'] = new CliTestPluginPing();
    $commands['cache:clear'] = new CliTestPluginPing();
    $commands['Demo Ping'] = new CliTestPluginPing();

    return $commands;
});
PHP);
    $setting = static fn (): string|false => $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'cli_plugin_ping'")->fetchColumn();
    $audits = static fn (string $action): int => (int) $pdo->query('SELECT COUNT(*) FROM cms_audit_log WHERE action = ' . $pdo->quote($action))->fetchColumn();

    $ping = $cli('demo:ping', '--note=hallo', '--json');
    T::same([0, 'ok', 'demo:ping', 'Ping gespeichert.'], [$ping['code'], $ping['json']['status'] ?? null, $ping['json']['command'] ?? null, $ping['json']['message'] ?? null], 'Plugin-Befehl über den echten Filter: Exit 0', $ping['stderr']);
    T::same('hallo', $setting(), 'der Plugin-Befehl schreibt in die Datenbank');
    $captured = (string) ($ping['json']['data']['captured_output'] ?? '');
    T::check(str_contains($captured, 'Plugin geladen') && str_contains($captured, 'im Befehl') && str_starts_with($ping['stdout'], '{'), 'Audit 4.3 F7-3: echo des Plugins abgefangen, STDOUT bleibt ein JSON-Objekt', $ping['stdout']);
    T::same(1, $audits('cli.demo:ping'), 'genau ein Audit-Eintrag cli.demo:ping');
    $row = $pdo->query("SELECT category, metadata FROM cms_audit_log WHERE action = 'cli.demo:ping'")->fetch(PDO::FETCH_ASSOC) ?: [];
    $meta = json_decode((string) ($row['metadata'] ?? ''), true) ?: [];
    T::same(['plugin', 'cli', 0, ['note' => 'hallo']], [$row['category'] ?? null, $meta['source'] ?? null, $meta['exit_code'] ?? null, $meta['options'] ?? null], 'Audit: Kategorie des Plugins, Quelle cli, Exitcode, Optionen');
    T::check(str_contains($ping['stderr'], 'Hinweis: Plugin-Befehl „cache:clear“ verworfen: der Namensraum „cache“ gehört dem Core.') && str_contains($ping['stderr'], 'Hinweis: Plugin-Befehl „Demo Ping“ verworfen'), 'Core-Name und ungültiger Name: Hinweise auf STDERR', $ping['stderr']);
    $logs = implode('', array_map('file_get_contents', glob($root . 'logs/cli-*.log') ?: []));
    T::check(str_contains($logs, 'Plugin-Befehle verworfen.'), 'verworfene Anmeldungen stehen im Kanal cli');

    $cache = $cli('cache:clear', '--json');
    T::same([0, 'cache:clear'], [$cache['code'], $cache['json']['command'] ?? null], 'cache:clear bleibt der Core-Befehl');
    T::check(!str_contains($cache['stderr'], 'Hinweis:') && !str_contains((string) ($cache['json']['message'] ?? ''), 'Ping'), 'Core-Befehle laden die Plugin-Befehle nicht', $cache['stderr']);

    $help = $cli('help', 'plugins', '--json');
    T::same(['demo:ping' => 'Testplugin: schreibt einen Zeitstempel'], $help['json']['data']['plugin_commands'] ?? null, 'help plugins --json listet den Plugin-Befehl');
    $commandHelp = $cli('help', 'demo:ping');
    T::check($commandHelp['code'] === 0 && str_contains($commandHelp['stdout'], 'demo:ping [--note=<wert>]') && str_contains($commandHelp['stdout'], 'schreibend'), 'help demo:ping', $commandHelp['stdout']);

    $off = $cli('demo:ping', '--no-plugins', '--json');
    T::same([4, 'plugins_disabled'], [$off['code'], $off['json']['errors'][0]['code'] ?? null], 'mit --no-plugins: Exit 4, plugins_disabled');
    T::same(1, $audits('cli.demo:ping'), 'abgeschalteter Plugin-Befehl schreibt kein Audit');

    file_put_contents($root . 'plugins/cli-test.php', "<?php\n\\CMS\\Hooks::addFilter('cms_cli_commands', static function (): array {\n    throw new RuntimeException('Plugin kaputt');\n});\n");
    $status = $cli('status', '--no-plugins', '--json');
    T::same([0, 'status'], [$status['code'], $status['json']['command'] ?? null], 'Testplan: --no-plugins mit kaputtem Plugin, status läuft', $status['stdout'] . $status['stderr']);
    $broken = $cli('demo:ping', '--json');
    T::same([2, 'unknown_command'], [$broken['code'], $broken['json']['errors'][0]['code'] ?? null], 'abbrechender Filter: Plugin-Befehl unbekannt, die Konsole läuft weiter');
    T::check(str_contains($broken['stderr'], 'Hinweis: Der Filter cms_cli_commands ist abgebrochen (RuntimeException)'), 'Hinweis auf den abgebrochenen Filter', $broken['stderr']);
});

T::run('W3.6: alerts:* gegen MariaDB (eigener Prozess je Aufruf, Audit)', static function (): void {
    $site = cliSite('w36');
    if ($site === null) {
        return;
    }
    ['pdo' => $pdo, 'cli' => $cli] = $site;
    $audits = static fn (string $action): int => (int) $pdo->query('SELECT COUNT(*) FROM cms_audit_log WHERE action = ' . $pdo->quote($action))->fetchColumn();

    $test = $cli('alerts:test', '--severity=error', '--channel=admin', '--json');
    T::same([0, ['admin_notice'], 'error'], [$test['code'], $test['json']['data']['channels'] ?? null, $test['json']['data']['severity'] ?? null], 'alerts:test --channel=admin: nur der Admin-Hinweis', $test['stdout'] . $test['stderr']);
    $row = $pdo->query("SELECT severity, last_channels, resolved_at IS NOT NULL AS resolved FROM cms_alert_state WHERE alert_key = 'system.test'")->fetch(PDO::FETCH_ASSOC) ?: [];
    T::same(['error', 'admin_notice', 1], [$row['severity'] ?? null, $row['last_channels'] ?? null, (int) ($row['resolved'] ?? 0)], 'system.test in alert_state, sofort entwarnt');
    T::same(1, $audits('cli.alerts:test'), 'Audit cli.alerts:test');

    $list = $cli('alerts:list', '--json');
    T::same([0, ['system.test']], [$list['code'], array_column($list['json']['data']['alerts'] ?? [], 'alert')], 'alerts:list: entwarnter Fehler wartet auf Bestätigung', $list['stdout'] . $list['stderr']);
    T::same(0, $cli('alerts:list', '--open', '--json')['json']['data']['count'] ?? null, 'alerts:list --open: keiner offen');
    T::same(0, $audits('cli.alerts:list'), 'alerts:list liest nur (kein Audit)');
    $text = $cli('alerts:list');
    T::check($text['code'] === 0 && str_contains($text['stdout'], '1 Alarm(e), zuerst: system.test (error).'), 'Textausgabe', $text['stdout']);

    $ack = $cli('alerts:ack', 'system.test', '--json');
    T::same([0, 'Alarm bestätigt: system.test.'], [$ack['code'], $ack['json']['message'] ?? null], 'alerts:ack', $ack['stdout'] . $ack['stderr']);
    T::same(null, $pdo->query("SELECT acknowledged_by FROM cms_alert_state WHERE alert_key = 'system.test'")->fetchColumn(), 'ohne Konto bestätigt');
    T::same(1, $audits('cli.alerts:ack'), 'Audit cli.alerts:ack');
    T::same(0, $cli('alerts:list', '--json')['json']['data']['count'] ?? null, 'danach leer');
    $again = $cli('alerts:ack', 'system.test', '--json');
    T::same([1, 'not_found'], [$again['code'], $again['json']['errors'][0]['code'] ?? null], 'zweites Mal: Exit 1, not_found');
    $bad = $cli('alerts:ack', 'Kaputt!', '--json');
    T::same(2, $bad['code'], 'ungültiger Schlüssel: Exit 2');

    // Audit 4.3 ALERT-05: verwaister Plugin-Alarm (offen, schon bestätigt) von Hand entwarnen.
    $pdo->exec("INSERT INTO cms_alert_state (alert_key, source, severity, title, message, context_json, first_raised_at, last_raised_at, occurrences, acknowledged_at) VALUES ('plugin:weg:sync', 'plugin:weg', 'warning', 'Abgleich', '', '{}', UTC_TIMESTAMP(), UTC_TIMESTAMP(), 1, UTC_TIMESTAMP())");
    $resolve = $cli('alerts:resolve', '--source=plugin:weg', '--json');
    T::same([0, 1, ['plugin:weg:sync']], [$resolve['code'], $resolve['json']['data']['count'] ?? null, $resolve['json']['data']['alerts'] ?? null], 'alerts:resolve --source: verwaister Plugin-Alarm entwarnt', $resolve['stdout'] . $resolve['stderr']);
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_alert_state WHERE alert_key = 'plugin:weg:sync' AND resolved_at IS NOT NULL")->fetchColumn(), 'alerts:resolve: Zeile entwarnt');
    T::same([1, 1], [$audits('cli.alerts:resolve'), $audits('alerts.resolved_manually')], 'Audit cli.alerts:resolve und alerts.resolved_manually');
    T::same([1, 'not_found'], [($r = $cli('alerts:resolve', 'plugin:weg:sync', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], 'alerts:resolve zweites Mal: Exit 1, not_found');

    $check = $cli('alerts:check', '--json');
    // Audit 4.3 OPS-07 (4.3.3): siebter Prüfer ops.lock_overdue (keine Sperre gehalten: entwarnt); seit 4.6.1 neunter content.rule_flags.
    T::same(['cron.stale', 'backup.stale', 'mail.queue_stale', 'mail.queue_poisoned', 'disk.low', 'schema.pending', 'ops.lock_overdue', 'content.approval_overdue', 'content.rule_flags'], array_keys($check['json']['data']['checks'] ?? []), 'alerts:check: alle neun Prüfer', $check['stdout'] . $check['stderr']);
    T::same('resolved', $check['json']['data']['checks']['ops.lock_overdue'] ?? null, 'alerts:check: keine überfällige Sperre');
});

T::run('W4.6: community:recount gegen MariaDB (Trockenlauf, --forum, Sperre, Audit)', static function (): void {
    $site = cliSite('w46');
    if ($site === null) {
        return;
    }
    ['pdo' => $pdo, 'cli' => $cli, 'hold' => $hold] = $site;
    $now = gmdate('Y-m-d H:i:s');
    $pdo->exec("INSERT INTO cms_community_forums (title, slug, created_at, updated_at) VALUES ('Konsole', 'konsole', '{$now}', '{$now}')");
    $forum = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO cms_community_topics (forum_id, user_id, title, slug, status, last_post_at, created_at, updated_at) VALUES ({$forum}, 1, 'Zähler', 'zaehler', 'published', '{$now}', '{$now}', '{$now}')");
    $topic = (int) $pdo->lastInsertId();
    $post = static function (int $first) use ($pdo, $topic, $forum, $now): int {
        $pdo->exec("INSERT INTO cms_community_posts (topic_id, forum_id, user_id, is_first_post, status, body, created_at, updated_at) VALUES ({$topic}, {$forum}, 1, {$first}, 'published', 'Text', '{$now}', '{$now}')");

        return (int) $pdo->lastInsertId();
    };
    $first = $post(1);
    $reply = $post(0);
    $pdo->exec("INSERT INTO cms_community_reactions (post_id, user_id, reaction, created_at) VALUES ({$reply}, 1, 'like', '{$now}')");
    $counters = static fn (): array => array_map('intval', array_values((array) $pdo->query("SELECT t.reply_count, t.reaction_count, f.topic_count, f.post_count FROM cms_community_topics t JOIN cms_community_forums f ON f.id = t.forum_id WHERE t.id = {$topic}")->fetch(PDO::FETCH_ASSOC)));
    T::same([0, 0, 0, 0], $counters(), 'Voraussetzung: Zähler stehen auf 0 (Inhalte direkt eingefügt)');

    // Audit 4.3 F7-8: Hinweis „Community-Zähler neu berechnen“ in status. Modul an; der erste Start schreibt den Marker
    // capabilities_v28 (install legt nur die Tabellen an), danach liegt er hinter den Beiträgen wie nach einem Update von 4.2.
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('core_modules.community', '1', 0) ON DUPLICATE KEY UPDATE option_value = '1'");
    $hint = static function () use ($cli): array {
        $status = $cli('status', '--json');

        return [$status['json']['data']['community_recount']['hint'] ?? null, in_array(\CMS\Services\Community\Support\RecountHint::TEXT, (array) ($status['json']['warnings'] ?? []), true), (string) ($status['json']['data']['community_recount']['last_run'] ?? '-')];
    };
    $cli('status', '--json');
    T::same(1, $pdo->exec("UPDATE cms_settings SET option_value = '2000-01-01 00:00:00' WHERE option_name = 'capabilities_v28'"), 'Marker beim ersten Start geschrieben');
    T::same([false, false, ''], $hint(), 'status: kein Hinweis, wenn alle Beiträge jünger als der Marker sind (frische 4.3-Installation)');
    $pdo->exec("UPDATE cms_settings SET option_value = '2099-01-01 00:00:00' WHERE option_name = 'capabilities_v28'");
    T::same([true, true, ''], $hint(), 'status: Hinweis in data.community_recount und als Warnung');
    $pdo->exec("UPDATE cms_settings SET option_value = '0' WHERE option_name = 'core_modules.community'");
    T::same([false, false, ''], $hint(), 'status: Modul aus, kein Hinweis');
    $pdo->exec("UPDATE cms_settings SET option_value = '1' WHERE option_name = 'core_modules.community'");

    $dry = $cli('community:recount', '--dry-run', '--json');
    T::same([0, true, ['topics' => 1, 'posts' => 1, 'forums' => 1, 'members' => 1]], [$dry['code'], $dry['json']['data']['dry_run'] ?? null, $dry['json']['data']['changed'] ?? null], '--dry-run: Exit 0, meldet Thema, Beitrag, Forum und Mitglied', $dry['stdout'] . $dry['stderr']);
    T::check(in_array('Thema ' . $topic . ': reply_count 0 → 1, reaction_count 0 → 1, last_post_id NULL → ' . $reply . ', last_poster_id NULL → 1', $dry['json']['data']['examples'] ?? [], true), '--dry-run: Beispiel mit altem und neuem Wert', $dry['stdout']);
    T::same([0, 0, 0, 0], $counters(), '--dry-run ändert nichts');
    $text = $cli('community:recount', '--dry-run');
    T::check($text['code'] === 0 && str_contains($text['stdout'], 'Trockenlauf: Abweichungen bei 1 Themen, 1 Beiträge, 1 Foren und 1 Mitglieder; nichts geändert.'), 'Textausgabe des Trockenlaufs', $text['stdout']);

    T::same([2, 'invalid_value'], [($r = $cli('community:recount', '--forum=abc', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], '--forum=abc: Exit 2');
    T::same([2, 'invalid_value'], [($r = $cli('community:recount', '--forum=999999', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null], '--forum unbekannt: Exit 2');
    // Auch mit der ID eines vorhandenen Forums davor oder dahinter: kein Lauf, sondern Exit 2 mit dem Hinweis auf das Format.
    foreach (['0', $forum . 'x', '-' . $forum, '0' . $forum, $forum . ' '] as $bad) {
        $r = $cli('community:recount', '--dry-run', '--forum=' . $bad, '--json');
        T::same([2, 'invalid_value', true], [$r['code'], $r['json']['errors'][0]['code'] ?? null, str_contains((string) ($r['json']['errors'][0]['message'] ?? ''), 'positive Zahl')], '--forum=' . json_encode($bad) . ': Exit 2 (nur positive Zahl ohne führende Null)', $r['stdout']);
    }
    $lock = $hold('community-recount');
    T::same([75, 'lock_active', [0, 0, 0, 0]], [($r = $cli('community:recount', '--json'))['code'], $r['json']['errors'][0]['code'] ?? null, $counters()], 'belegte Sperre: Exit 75, nichts geändert');
    T::same(0, $cli('community:recount', '--dry-run', '--json')['code'], 'Trockenlauf trotz belegter Sperre');
    flock($lock, LOCK_UN);
    fclose($lock);

    T::same([true, true, ''], $hint(), 'status: Hinweis bleibt nach Trockenlauf und belegter Sperre');

    $run = $cli('community:recount', '--forum=' . $forum, '--json');
    T::same([0, ['topics' => 1, 'posts' => 1, 'forums' => 1, 'members' => 1], [1, 1, 1, 2]], [$run['code'], $run['json']['data']['changed'] ?? null, $counters()], '--forum: Exit 0, Zähler korrigiert', $run['stdout'] . $run['stderr']);
    T::same([true, true, ''], $hint(), 'status: Hinweis bleibt nach --forum');
    $again = $cli('community:recount');
    T::check($again['code'] === 0 && str_contains($again['stdout'], '1 Themen, 1 Foren und 1 Mitglieder geprüft, alle Zähler stimmten.'), 'zweiter Lauf: nichts zu tun', $again['stdout']);
    [$hintAfter, $warningAfter, $lastRun] = $hint();
    T::same([false, false, 1], [$hintAfter, $warningAfter, preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $lastRun)], 'status: vollständiger Lauf beendet den Hinweis, last_run gesetzt', $lastRun);
    T::same($lastRun, (string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'community_recount.last_run'")->fetchColumn(), 'Zeitpunkt in settings (community_recount.last_run)');
    $audit = $pdo->query("SELECT metadata FROM cms_audit_log WHERE action = 'cli.community:recount' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    T::same(13, count($audit), 'je Lauf ein Audit-Eintrag (auch Trockenlauf, Benutzungsfehler und belegte Sperre)');
    $forumRun = (string) ($audit[count($audit) - 2] ?? ''); // vorletzter Eintrag: der Lauf mit --forum
    $meta = json_decode($forumRun, true);
    T::same([1, 1, $forum], [$meta['changed_topics'] ?? null, $meta['changed_members'] ?? null, $meta['forum'] ?? null], 'Audit nennt Forum und Zahl der Korrekturen', $forumRun);
});

T::run('Audit 4.3 (AP-433-04): webhooks:deliver parallel zu cron:run gegen MariaDB (zwei Prozesse, jede Zustellung genau einmal)', static function (): void {
    if (!function_exists('proc_open')) {
        T::info('übersprungen: proc_open fehlt');

        return;
    }
    $site = cliSite('wpar');
    if ($site === null) {
        return;
    }
    ['root' => $root, 'pdo' => $pdo, 'cli' => $cli, 'command' => $command] = $site;

    // Erster Start allein: Schema-Prüfungen und Standard-Admin einmal anlegen, damit die beiden parallelen Prozesse nur
    // um die Zustellungen konkurrieren.
    $warm = $cli('webhooks:deliver', '--json');
    T::same([0, 0], [$warm['code'], $warm['json']['data']['delivered'] ?? null], 'Vorlauf: nichts fällig, Exit 0', $warm['stdout'] . $warm['stderr']);

    // Empfänger: protokolliert Zustell-ID und Prozess, antwortet nach 100 ms mit 204.
    file_put_contents($root . 'receiver.php', <<<'PHP'
<?php
file_put_contents((string) getenv('WH_LOG'), json_encode(['id' => $_SERVER['HTTP_X_365CMS_DELIVERY'] ?? '', 'pid' => $_SERVER['HTTP_X_TEST_PID'] ?? '']) . "\n", FILE_APPEND | LOCK_EX);
usleep(100000);
http_response_code(204);
PHP);
    require_once __DIR__ . '/../lib/TestPort.php';
    $address = '127.0.0.1:' . \TestPort::take();
    $server = proc_open([PHP_BINARY, '-S', $address, $root . 'receiver.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $serverPipes, $root,
        array_merge(getenv(), ['WH_LOG' => $root . 'received.log', 'PHP_CLI_SERVER_WORKERS' => '4']));
    for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', (int) substr($address, strrpos($address, ':') + 1)) === false; $i++) {
        usleep(50000);
    }

    // Hooks der Testinstallation: WebhookService mit Transport zum lokalen Empfänger (die URL-Prüfung im Dienst bleibt aktiv,
    // umgelenkt wird erst im Transport) und eine Startschranke, damit beide Prozesse gleichzeitig loslegen.
    @mkdir($root . 'plugins', 0775, true);
    file_put_contents($root . 'plugins/cli-hooks.php', <<<'PHP'
<?php
$address = getenv('WH_RECEIVER');
if ($address !== false && $address !== '') {
    $service = new \CMS\Services\Webhooks\WebhookService(
        null,
        static fn (string $plain, int $id): string => $plain,
        static fn (string $value, int $id): string => $value,
        static function (string $url, array $headers, string $body) use ($address): array {
            $headers['X-Test-Pid'] = (string) getmypid();
            $lines = '';
            foreach ($headers as $name => $value) {
                $lines .= $name . ': ' . $value . "\r\n";
            }
            $context = stream_context_create(['http' => ['method' => 'POST', 'header' => $lines, 'content' => $body, 'timeout' => 10, 'ignore_errors' => true]]);
            @file_get_contents(str_replace('https://hooks.example.com', 'http://' . $address, $url), false, $context);
            $status = preg_match('#^HTTP/\S+ (\d{3})#', (string) ($http_response_header[0] ?? ''), $match) === 1 ? (int) $match[1] : 0;

            return ['success' => $status >= 200 && $status < 300, 'status' => $status, 'error' => $status === 0 ? 'keine Antwort' : ''];
        }
    );
    \Closure::bind(static function () use ($service): void {
        self::$instance = $service;
    }, null, \CMS\Services\Webhooks\WebhookService::class)();
    $gate = (string) getenv('WH_GATE');
    touch($gate . '.' . getmypid());
    for ($i = 0; $i < 1000 && !is_file($gate); $i++) {
        usleep(10000);
    }
}
PHP);

    try {
        $pdo->exec("INSERT INTO cms_webhook_endpoints (name, url, events_json, secret_encrypted, is_active, created_by, created_at, updated_at) VALUES ('Parallel', 'https://hooks.example.com/365cms', '[\"content.published\"]', 'geheim', 1, 1, NOW(), NOW())");
        $endpoint = (int) $pdo->lastInsertId();
        $insert = $pdo->prepare("INSERT INTO cms_webhook_deliveries (endpoint_id, delivery_uuid, event, payload_json, status, attempts, next_attempt_at, created_at) VALUES (?, ?, 'content.published', ?, 'pending', 0, '2000-01-01 00:00:00', NOW())");
        for ($i = 1; $i <= 30; $i++) {
            $insert->execute([$endpoint, sprintf('00000000-0000-4000-8000-%012d', $i), json_encode(['i' => $i])]);
        }

        $gate = $root . 'cache/go';
        $env = array_merge(getenv(), ['WH_RECEIVER' => $address, 'WH_GATE' => $gate]);
        $children = [];
        foreach (['deliver' => ['webhooks:deliver', '--max-seconds=60', '--json'], 'cron' => ['cron:run', '--task=mail-queue', '--json']] as $name => $args) {
            $handle = proc_open($command($args), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            $children[$name] = [$handle, $pipes];
        }
        for ($i = 0; $i < 1000 && count(glob($gate . '.*') ?: []) < 2; $i++) {
            usleep(10000);
        }
        T::same(2, count(glob($gate . '.*') ?: []), 'beide Prozesse warten an der Startschranke');
        touch($gate);
        $results = [];
        foreach ($children as $name => [$handle, $pipes]) {
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $results[$name] = ['code' => proc_close($handle), 'stdout' => $stdout, 'stderr' => $stderr, 'json' => json_decode($stdout, true)];
        }
        T::same([0, 0], [$results['deliver']['code'], $results['cron']['code']], 'webhooks:deliver und cron:run: Exit 0', $results['deliver']['stdout'] . $results['deliver']['stderr'] . $results['cron']['stdout'] . $results['cron']['stderr']);

        $received = array_map(static fn (string $line): array => (array) json_decode($line, true), file($root . 'received.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
        $ids = array_count_values(array_map('strval', array_column($received, 'id')));
        $expected = [];
        for ($i = 1; $i <= 30; $i++) {
            $expected[sprintf('00000000-0000-4000-8000-%012d', $i)] = 1;
        }
        ksort($ids);
        T::same([30, $expected], [count($received), $ids], 'jede Zustellung genau einmal beim Empfänger (ohne Übernahme vor dem Senden: 59 Anfragen, 29 doppelt)');
        $perProcess = array_count_values(array_map('strval', array_column($received, 'pid')));
        T::same(2, count($perProcess), 'beide Prozesse haben zugestellt (Wettlauf tatsächlich geprüft)', T::export($perProcess));
        $delivered = (int) ($results['deliver']['json']['data']['delivered'] ?? -1);
        T::check($delivered > 0 && $delivered < 30 && in_array($delivered, array_values($perProcess), true), 'webhooks:deliver meldet seinen Anteil', $delivered . ' / ' . T::export($perProcess));
        $rows = $pdo->query("SELECT COUNT(*) AS n, SUM(attempts) AS attempts FROM cms_webhook_deliveries WHERE status = 'delivered'")->fetch(PDO::FETCH_ASSOC);
        T::same([30, 30], [(int) $rows['n'], (int) $rows['attempts']], 'Datenbank: 30 zugestellt, je ein Versuch');
        $again = $cli('webhooks:deliver', '--json');
        T::same([0, 0], [$again['code'], $again['json']['data']['delivered'] ?? null], 'danach nichts mehr fällig', $again['stdout'] . $again['stderr']);
    } finally {
        proc_terminate($server);
        proc_close($server);
        @unlink($root . 'plugins/cli-hooks.php');
    }
});

T::run('Quelltext: SAPI-Sperre, Webserver-Regeln, Plugins, Konfiguration', static function (): void {
    $repo = dirname(__DIR__, 2);
    $cli = (string) file_get_contents($repo . '/CMS/cli.php');
    // Audit 4.3 OPS-05: Der SAPI-Block meldet ein anderes PHP-Binary auf der Kommandozeile (ohne REQUEST_METHOD).
    $sapi = strpos($cli, "if (PHP_SAPI !== 'cli') {\n    http_response_code(404);\n");
    $sapiBlock = $sapi === false ? '' : substr($cli, $sapi, (int) strpos($cli, "\n}\n", $sapi) - $sapi);
    T::check($sapi !== false && $sapi < (int) strpos($cli, "require_once __DIR__ . '/config.php';"), 'cli.php: 404 im Web vor dem Laden der Konfiguration');
    T::check(str_contains($sapiBlock, "if (!isset(\$_SERVER['REQUEST_METHOD'])) {") && str_contains($sapiBlock, "'php://stderr'") && str_contains($sapiBlock, 'exit(1);') && !str_contains($sapiBlock, 'STDERR,'), 'cli.php: ohne REQUEST_METHOD Zeile auf php://stderr und Exit 1', $sapiBlock);
    T::check(str_contains((string) file_get_contents($repo . '/CMS/.htaccess'), 'RewriteRule ^(?:config\.php|cli\.php|'), '.htaccess sperrt cli.php');
    T::same(2, substr_count((string) file_get_contents($repo . '/DOC/INSTALLATION.md'), 'location ~* ^/(?:config\.php|cli\.php|'), 'nginx-Beispiel (DE und EN) sperrt cli.php');
    $plugins = (string) file_get_contents($repo . '/CMS/core/PluginManager.php');
    T::check(str_contains($plugins, "if (PHP_SAPI === 'cli' && defined('CMS_CLI_NO_PLUGINS') && CMS_CLI_NO_PLUGINS) {"), 'PluginManager beachtet --no-plugins');
    foreach (['CMS/config.php', 'CMS/install/InstallerService.php'] as $file) {
        T::same(2, substr_count((string) file_get_contents($repo . '/' . $file), "if (defined('CMS_CRON_RUNNING') || defined('CMS_CLI_RUNNING')) {"), $file . ': Konsole endet ohne Konfiguration mit einer Zeile auf STDERR');
    }
});

/**
 * Startet `cli.php` als eigenen Prozess.
 *
 * @param list<string> $args
 * @param list<string> $phpArgs Optionen für PHP vor dem Skript (z. B. `-d disable_functions=…`)
 * @return array{code: int, out: string, err: string}
 */
function cliProcess(string $script, array $args, array $phpArgs = []): array
{
    $process = proc_open(array_merge([PHP_BINARY], $phpArgs, [$script], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return ['code' => -1, 'out' => '', 'err' => 'nicht startbar'];
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['code' => proc_close($process), 'out' => $out, 'err' => $err];
}

T::run('cli.php als Prozess', static function () use ($cliRoot): void {
    $repo = dirname(__DIR__, 2);
    $site = $cliRoot . '/site';
    mkdir($site . '/cache', 0775, true);
    mkdir($site . '/logs', 0775, true);
    copy($repo . '/CMS/cli.php', $site . '/cli.php');
    symlink($repo . '/CMS/core', $site . '/core');
    file_put_contents($site . '/config.php', "<?php\ndefine('ABSPATH', __DIR__ . '/');\ndefine('CMS_DEBUG', false);\ndefine('LOG_PATH', __DIR__ . '/logs/');\n");

    $version = cliProcess($site . '/cli.php', ['--version']);
    T::same([0, '365CMS ' . CMS\Version::CURRENT . ' (Schema ' . CMS\SchemaManager::SCHEMA_VERSION . ")\n"], [$version['code'], $version['out']], 'php cli.php --version');
    $help = cliProcess($site . '/cli.php', ['help']);
    T::check($help['code'] === 0 && str_contains($help['out'], 'Aufruf: php ' . $site . '/cli.php <befehl>'), 'php cli.php help', $help['out'] . $help['err']);
    $unknown = cliProcess($site . '/cli.php', ['cache:gibtsnicht', '--json']);
    $json = json_decode($unknown['out'], true);
    T::same([2, 'unknown_command'], [$unknown['code'], $json['errors'][0]['code'] ?? null], 'unbekannter Befehl: Exit 2 als JSON');
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $plugin = cliProcess($site . '/cli.php', ['gibt:esnicht', '--json']);
        T::same([4, 'root_denied'], [$plugin['code'], json_decode($plugin['out'], true)['errors'][0]['code'] ?? null], 'möglicher Plugin-Befehl als root: Exit 4, bevor das CMS lädt');
    }

    file_put_contents($site . '/cache/.update.lock', (string) (time() + 600));
    $busy = cliProcess($site . '/cli.php', ['--version', '--json']);
    $busyJson = json_decode($busy['out'], true);
    T::same([75, 'busy', 'update_in_progress'], [$busy['code'], $busyJson['status'] ?? null, $busyJson['errors'][0]['code'] ?? null], 'Core-Update läuft: Exit 75 als JSON');
    $busyText = cliProcess($site . '/cli.php', ['help']);
    T::same([75, ''], [$busyText['code'], $busyText['out']], 'Core-Update läuft: Exit 75, nichts auf STDOUT');
    touch($site . '/cache/.update.lock', time() - 7200);
    file_put_contents($site . '/cache/.update.lock', '');
    touch($site . '/cache/.update.lock', time() - 7200);
    T::same(0, cliProcess($site . '/cli.php', ['--version'])['code'], 'abgelaufene Update-Sperre wird ignoriert');

    $bare = $cliRoot . '/bare';
    mkdir($bare, 0775, true);
    copy($repo . '/CMS/cli.php', $bare . '/cli.php');
    copy($repo . '/CMS/config.php', $bare . '/config.php');
    $missing = cliProcess($bare . '/cli.php', ['--version']);
    $expected = version_compare(PHP_VERSION, '8.4.1', '<') ? 'benötigt mindestens PHP' : '365CMS-Konsole kann nicht starten: config/app.php fehlt.';
    T::check($missing['code'] === 1 && $missing['out'] === '' && str_contains($missing['err'], $expected), 'ohne config/app.php: Exit 1, eine Zeile auf STDERR', $missing['code'] . ' ' . $missing['out'] . $missing['err']);
});

T::run('Audit 4.3 OPS-10: update.php als Prozess mit Update-Sperre', static function () use ($cliRoot): void {
    $dir = $cliRoot . '/legacy';
    mkdir($dir . '/cache', 0775, true);
    copy(dirname(__DIR__, 2) . '/CMS/update.php', $dir . '/update.php');
    file_put_contents($dir . '/config.php', "<?php\necho 'KONFIGURATION GELADEN';\nexit(0);\n");
    $lock = $dir . '/cache/.update.lock';
    file_put_contents($lock, (string) (time() + 600));
    foreach ([[], ['--status'], ['--dry-run']] as $args) {
        $run = cliProcess($dir . '/update.php', $args);
        $json = json_decode($run['out'], true);
        $label = 'update.php ' . (implode(' ', $args) ?: '(Lauf)');
        T::same([75, false, 'update_in_progress', ['success', 'error_code', 'message', 'before', 'after']], [$run['code'], $json['success'] ?? null, $json['error_code'] ?? null, is_array($json) ? array_keys($json) : null], $label . ' bei Update-Sperre: Exit 75, JSON wie bei belegter Sperre', $run['out'] . $run['err']);
        T::check(!str_contains($run['out'], 'KONFIGURATION GELADEN'), $label . ': Konfiguration nicht geladen');
    }
    touch($lock, time() - 7200);
    $expired = cliProcess($dir . '/update.php', ['--status']);
    T::check(str_contains($expired['out'], 'KONFIGURATION GELADEN'), 'abgelaufene Sperre: Konfiguration wird geladen', $expired['out']);
});

T::run('Audit 4.2 AP-09.3 INFO-4: Einstiegsdateien bei liegendem Tauschjournal (Sperre ohne Ablauf)', static function () use ($cliRoot): void {
    $repo = dirname(__DIR__, 2);
    $dir = $cliRoot . '/swap-journal';
    mkdir($dir . '/cache', 0775, true);
    foreach (['index.php', 'cron.php', 'orders.php', 'cli.php', 'update.php', 'update-recover.php'] as $file) {
        copy($repo . '/CMS/' . $file, $dir . '/' . $file);
    }
    file_put_contents($dir . '/config.php', "<?php\necho 'KONFIGURATION GELADEN';\nexit(0);\n");
    // Journal liegt, die Wartungssperre ist abgelaufen (wie 5 Minuten nach einem abgebrochenen Tausch) bzw. fehlt.
    file_put_contents($dir . '/cache/.update-swap.json', '{"format":1}');
    file_put_contents($dir . '/cache/.update.lock', (string) (time() - 60));
    touch($dir . '/cache/.update.lock', time() - 400);
    foreach (['mit abgelaufener .update.lock', 'ohne .update.lock'] as $round => $label) {
        if ($round === 1) {
            unlink($dir . '/cache/.update.lock');
        }
        foreach (['index.php', 'cron.php', 'orders.php'] as $file) {
            $run = cliProcess($dir . '/' . $file, []);
            T::check($run['code'] === 75 && str_contains($run['err'], 'update-recover.php') && !str_contains($run['out'], 'KONFIGURATION GELADEN'), $file . ' ' . $label . ': Exit 75, Hinweis auf update-recover.php, Konfiguration nicht geladen', $run['code'] . ' ' . $run['out'] . $run['err']);
        }
        $cli = cliProcess($dir . '/cli.php', ['--version', '--json']);
        $json = json_decode($cli['out'], true);
        T::same([75, 'busy', 'update_interrupted'], [$cli['code'], $json['status'] ?? null, $json['errors'][0]['code'] ?? null], 'cli.php --json ' . $label . ': Exit 75, update_interrupted', $cli['out'] . $cli['err']);
        T::check(str_contains((string) ($json['message'] ?? ''), 'update-recover.php'), 'cli.php --json ' . $label . ': Meldung nennt update-recover.php');
        $cliText = cliProcess($dir . '/cli.php', ['help']);
        T::check($cliText['code'] === 75 && $cliText['out'] === '' && str_contains($cliText['err'], 'update-recover.php'), 'cli.php ' . $label . ': Exit 75, Hinweis auf STDERR', $cliText['code'] . ' ' . $cliText['out'] . $cliText['err']);
        $update = cliProcess($dir . '/update.php', ['--status']);
        $json = json_decode($update['out'], true);
        T::same([75, false, 'update_interrupted'], [$update['code'], $json['success'] ?? null, $json['error_code'] ?? null], 'update.php --status ' . $label . ': Exit 75, update_interrupted', $update['out'] . $update['err']);
        T::check(!str_contains($update['out'], 'KONFIGURATION GELADEN'), 'update.php ' . $label . ': Konfiguration nicht geladen');
    }
    unlink($dir . '/cache/.update-swap.json');
    $free = cliProcess($dir . '/update.php', ['--status']);
    T::check(str_contains($free['out'], 'KONFIGURATION GELADEN'), 'ohne Journal und Sperre: update.php lädt die Konfiguration wie bisher', $free['out']);
    $recover = cliProcess($dir . '/update-recover.php', ['--allow-root']);
    T::check($recover['code'] === 0 && str_contains($recover['out'], 'Nichts zu tun'), 'update-recover.php ohne Journal: Exit 0, nichts zu tun', $recover['out'] . $recover['err']);
    $unknown = cliProcess($dir . '/update-recover.php', ['--gibtsnicht']);
    T::same(64, $unknown['code'], 'update-recover.php mit unbekannter Option: Exit 64');
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $root = cliProcess($dir . '/update-recover.php', []);
        T::same(4, $root['code'], 'update-recover.php als root ohne --allow-root: Exit 4', $root['out']);
    }

    // Web: index.php 503 mit Retry-After, API als JSON; update-recover.php 404 ohne Inhalt.
    file_put_contents($dir . '/cache/.update-swap.json', '{"format":1}');
    $port = 0;
    $server = null;
    for ($try = 0; $try < 5 && $server === null; $try++) {
        $port = random_int(20000, 45000);
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $dir], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $deadline = microtime(true) + 5.0;
        while (is_resource($process) && microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($socket)) {
                fclose($socket);
                $server = $process;
                break;
            }
            usleep(50000);
        }
        if ($server === null && is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    if ($server === null) {
        T::check(false, 'Web-Server von PHP startet');

        return;
    }
    try {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5, 'proxy' => '']]);
        $get = static function (string $path) use ($port, $context): array {
            $body = (string) @file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);

            return ['status' => (string) ($http_response_header[0] ?? ''), 'headers' => implode("\n", $http_response_header ?? []), 'body' => $body];
        };
        $page = $get('/index.php');
        T::check(str_contains($page['status'], ' 503') && str_contains($page['headers'], 'Retry-After: 120') && str_contains($page['body'], 'Update unterbrochen') && !str_contains($page['body'], 'KONFIGURATION'), 'index.php im Web: 503, Retry-After 120, „Update unterbrochen“', $page['status'] . ' ' . $page['body']);
        $cron = $get('/cron.php');
        T::check(str_contains($cron['status'], ' 503') && str_contains($cron['body'], '"update_interrupted"'), 'cron.php im Web: 503 als JSON', $cron['status'] . ' ' . $cron['body']);
        $recoverWeb = $get('/update-recover.php?--rollback');
        T::check(str_contains($recoverWeb['status'], ' 404') && $recoverWeb['body'] === '', 'update-recover.php im Web: 404 ohne Inhalt', $recoverWeb['status'] . ' ' . $recoverWeb['body']);
        T::check(is_file($dir . '/cache/.update-swap.json'), 'Webaufruf ändert nichts (Journal bleibt)');
        $updateWeb = $get('/update.php');
        T::check(str_contains($updateWeb['status'], ' 503') && !str_contains($updateWeb['body'], 'KONFIGURATION'), 'update.php im Web: 503', $updateWeb['status'] . ' ' . $updateWeb['body']);
    } finally {
        proc_terminate($server);
        proc_close($server);
    }

    T::check(str_contains((string) file_get_contents($repo . '/CMS/.htaccess'), 'RewriteRule ^(?:config\.php|cli\.php|update-recover\.php|'), '.htaccess sperrt update-recover.php');
    T::same(2, substr_count((string) file_get_contents($repo . '/DOC/INSTALLATION.md'), 'location ~* ^/(?:config\.php|cli\.php|update-recover\.php|'), 'nginx-Beispiel (DE und EN) sperrt update-recover.php');
});

T::run('Audit 4.3 CLI-08: ohne PHP-Erweiterung posix (Prozess mit disable_functions)', static function () use ($cliRoot): void {
    $probe = $cliRoot . '/uid-probe.php';
    file_put_contents($probe, "<?php\ndefine('ABSPATH', __DIR__ . '/');\nspl_autoload_register(static function (string \$c): void {\n    \$f = " . var_export(dirname(__DIR__, 2) . '/CMS/core/', true) . " . str_replace('\\\\', '/', substr(\$c, 4)) . '.php';\n    if (str_starts_with(\$c, 'CMS\\\\') && is_file(\$f)) { require \$f; }\n});\necho json_encode([function_exists('posix_geteuid'), CMS\\Cli\\Application::processIsRoot(), CMS\\Ops\\OpsContext::effectiveUid(), CMS\\Ops\\OpsContext::detectOsUser()]);\n");
    $run = cliProcess($probe, [], ['-d', 'disable_functions=posix_geteuid,posix_getpwuid,posix_getuid']);
    $json = json_decode($run['out'], true);
    T::same(0, $run['code'], 'Kindprozess läuft', $run['out'] . $run['err']);
    if (PHP_OS_FAMILY === 'Linux') {
        // Unter Linux kommt die Benutzerkennung ohne posix aus /proc/self/status; sie gleicht der des Testprozesses.
        $uid = posix_geteuid();
        T::same([false, $uid === 0, $uid], is_array($json) ? array_slice($json, 0, 3) : $json, 'ohne posix unter Linux: Benutzerkennung aus /proc/self/status, root-Erkennung wirkt');
    } else {
        T::same([false, PHP_OS_FAMILY === 'Windows' ? false : null, null], is_array($json) ? array_slice($json, 0, 3) : $json, 'ohne posix: posix_geteuid fehlt, root-Erkennung und Benutzerkennung unbekannt (null)');
    }
    T::same('unknown', is_array($json) ? ($json[3] ?? null) : null, 'ohne posix: os_user unknown statt Dateibesitzer');

    // Ohne lesbares /proc bleibt die Benutzerkennung unbekannt (Kindprozess mit anderem Pfad für den Status).
    $probeNoProc = $cliRoot . '/uid-probe-noproc.php';
    file_put_contents($probeNoProc, str_replace('CMS\\Ops\\OpsContext::effectiveUid()', 'CMS\\Ops\\OpsContext::effectiveUid(' . var_export($cliRoot . '/kein-proc-status', true) . ')', (string) file_get_contents($probe)));
    $noProc = json_decode(cliProcess($probeNoProc, [], ['-d', 'disable_functions=posix_geteuid,posix_getpwuid,posix_getuid'])['out'], true);
    T::same(null, is_array($noProc) && array_key_exists(2, $noProc) ? $noProc[2] : 'fehlt', 'ohne posix und ohne /proc: Benutzerkennung unbekannt (null)');
    $statusFile = $cliRoot . '/proc-status-probe';
    file_put_contents($statusFile, "Name:\tphp\nUid:\t1000\t33\t33\t33\nGid:\t33\t33\t33\t33\n");
    $probeFile = $cliRoot . '/uid-probe-file.php';
    file_put_contents($probeFile, str_replace('CMS\\Ops\\OpsContext::effectiveUid()', 'CMS\\Ops\\OpsContext::effectiveUid(' . var_export($statusFile, true) . ')', (string) file_get_contents($probe)));
    $fromFile = json_decode(cliProcess($probeFile, [], ['-d', 'disable_functions=posix_geteuid,posix_getpwuid,posix_getuid'])['out'], true);
    T::same(PHP_OS_FAMILY === 'Linux' ? 33 : null, is_array($fromFile) && array_key_exists(2, $fromFile) ? $fromFile[2] : 'fehlt', 'Uid-Zeile: effektive Kennung (zweites Feld) statt der realen');
});

T::run('cli.php im Web: 404 ohne Inhalt', static function () use ($cliRoot): void {
    $repo = dirname(__DIR__, 2);
    $web = $cliRoot . '/web';
    mkdir($web, 0775, true);
    copy($repo . '/CMS/cli.php', $web . '/cli.php');
    file_put_contents($web . '/config.php', "<?php\necho 'KONFIGURATION GELADEN';\n");
    // Audit 4.3 OPS-10: update.php im Web während der Update-Sperre.
    copy($repo . '/CMS/update.php', $web . '/update.php');
    mkdir($web . '/cache', 0775, true);
    file_put_contents($web . '/cache/.update.lock', (string) (time() + 600));
    // Audit 4.3 OPS-05: Nicht-CLI-SAPI ohne REQUEST_METHOD (wie php-cgi auf der Kommandozeile) über einen Router.
    file_put_contents($web . '/router.php', "<?php\nif ((\$_SERVER['REQUEST_URI'] ?? '') === '/ohne-methode') {\n    unset(\$_SERVER['REQUEST_METHOD']);\n    require __DIR__ . '/cli.php';\n}\n\nreturn false;\n");
    $serverErr = $cliRoot . '/web-server.err';

    $port = 0;
    $server = null;
    for ($try = 0; $try < 5 && $server === null; $try++) {
        $port = random_int(20000, 45000);
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $web, $web . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $serverErr, 'w']], $pipes);
        if (!is_resource($process)) {
            continue;
        }
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($socket)) {
                fclose($socket);
                $server = $process;
                break;
            }
            usleep(50000);
        }
        if ($server === null) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    if ($server === null) {
        T::check(false, 'Web-Server von PHP startet');

        return;
    }

    try {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5, 'proxy' => '']]);
        $body = @file_get_contents('http://127.0.0.1:' . $port . '/cli.php?x=--version', false, $context);
        $status = (string) ($http_response_header[0] ?? '');
        T::check(str_contains($status, ' 404'), 'Antwort 404', $status);
        T::same('', (string) $body, 'kein Inhalt, die Konfiguration wird nicht geladen');
        $body = @file_get_contents('http://127.0.0.1:' . $port . '/ohne-methode', false, $context);
        $status = (string) ($http_response_header[0] ?? '');
        T::check(str_contains($status, ' 404') && (string) $body === '', 'ohne REQUEST_METHOD: weiter 404 ohne Inhalt', $status . ' ' . $body);
        $body = @file_get_contents('http://127.0.0.1:' . $port . '/update.php', false, $context);
        $headers = implode("\n", $http_response_header ?? []);
        T::check(str_contains($headers, ' 503') && str_contains($headers, 'Retry-After: '), 'update.php bei Update-Sperre: 503 mit Retry-After', $headers);
        T::same('Ein Core-Update läuft, bitte später erneut versuchen.', (string) $body, 'update.php: Hinweis statt Konfiguration');
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
    $log = (string) @file_get_contents($serverErr);
    T::check(str_contains($log, '365CMS-Konsole kann nicht starten: cli.php läuft nur mit dem CLI-Binary von PHP (aktiv: cli-server)'), 'ohne REQUEST_METHOD: Zeile auf STDERR', $log);
    T::check(!str_contains($log, 'KONFIGURATION GELADEN'), 'ohne REQUEST_METHOD: Konfiguration nicht geladen');
});

T::run('Audit 4.3.6 UPD-04: Cron als root warnt (Log, status, check, Alarm) und zeigt den Befehl für den Webserver-Benutzer', static function (): void {
    T::same('sudo -u www-data php /srv/cron.php --quiet', CMS\Services\MailQueueService::cronCommandForWebserverUser('php /srv/cron.php --quiet', 'www-data'), 'Befehl mit sudo -u <Webserver-Benutzer>');
    T::same('php /srv/cron.php --quiet', CMS\Services\MailQueueService::cronCommandForWebserverUser('php /srv/cron.php --quiet', 'root'), 'als root ermittelt: kein Vorschlag „sudo -u root“');
    T::same('php /srv/cron.php --quiet', CMS\Services\MailQueueService::cronCommandForWebserverUser('php /srv/cron.php --quiet', 'unknown'), 'unbekannter Benutzer: Befehl unverändert');
    T::same('', CMS\Services\MailQueueService::webserverUser('evil; rm -rf /'), 'ungültiger Benutzername wird nicht angezeigt');
    T::same(['ok', ''], [CMS\Ops\Preflight::cronUserRow(0)['status'], CMS\Ops\Preflight::cronUserRow(0)['code']], 'Vorprüfung: kein Lauf als root = ok');
    T::same(['warning', 'cron_as_root'], [CMS\Ops\Preflight::cronUserRow(time())['status'], CMS\Ops\Preflight::cronUserRow(time())['code']], 'Vorprüfung: Lauf als root = Hinweis cron_as_root');

    $site = cliSite('upd04');
    if ($site === null) {
        return;
    }
    ['root' => $root, 'cli' => $cli] = $site;
    // Simulierter Lauf als root bzw. www-data über die Hook-Datei des Testplugins (der Container läuft ohnehin als root).
    $as = static function (?int $uid) use ($root): void {
        @mkdir($root . 'plugins', 0775, true);
        if ($uid === null) {
            @unlink($root . 'plugins/cli-hooks.php');

            return;
        }
        file_put_contents($root . 'plugins/cli-hooks.php', "<?php\n\\CMS\\Services\\CronRunnerService::recordRunUser(" . $uid . ", " . var_export($uid === 0 ? 'root' : 'www-data', true) . ", 'all', 'cron.php');\n");
    };
    $status = $cli('status', '--json');
    T::same('', $status['json']['data']['cron']['last_root_run_at'] ?? null, 'status vorher: kein Lauf als root', $status['stdout'] . $status['stderr']);

    $as(0);
    $status = $cli('status', '--json');
    $as(null);
    T::check(($status['json']['data']['cron']['last_root_run_at'] ?? '') !== '', 'status: last_root_run_at gesetzt', $status['stdout'] . $status['stderr']);
    T::check((bool) array_filter($status['json']['warnings'] ?? [], static fn (string $w): bool => str_contains($w, 'Der Cron wurde als root gestartet') && str_contains($w, 'CMS_CRON_ALLOW_ROOT')), 'status: Warnung mit Ankündigung der Sperre', T::export($status['json']['warnings'] ?? null));
    $check = $cli('check', '--json');
    T::check(str_starts_with((string) ($check['json']['data']['checks']['cron_user'] ?? ''), 'warning'), 'check: cron_user warning', $check['stdout'] . $check['stderr']);
    $alert = $site['pdo']->query("SELECT severity, resolved_at IS NULL AS open FROM cms_alert_state WHERE alert_key = 'cron.as_root'")->fetch(PDO::FETCH_ASSOC) ?: [];
    T::same(['warning', 1], [$alert['severity'] ?? null, (int) ($alert['open'] ?? 0)], 'Alarm cron.as_root offen');
    T::check(str_contains((string) @file_get_contents($root . 'logs/cron.log') . implode('', array_map('file_get_contents', glob($root . 'logs/*.log') ?: [])), 'Cron läuft als root'), 'Log-Kanal cron: Warnung');

    $as(33);
    $status = $cli('status', '--json');
    $as(null);
    T::same('', $status['json']['data']['cron']['last_root_run_at'] ?? null, 'Lauf als www-data setzt die Warnung zurück');
    T::check(str_starts_with((string) ($cli('check', '--json')['json']['data']['checks']['cron_user'] ?? ''), 'ok'), 'check: cron_user wieder ok');
    T::same(0, (int) $site['pdo']->query("SELECT COUNT(*) FROM cms_alert_state WHERE alert_key = 'cron.as_root' AND resolved_at IS NULL")->fetchColumn(), 'Alarm entwarnt');

    // `cron.php` auf der Konsole: als root abgewiesen, ohne eine Datei anzulegen.
    T::same([true, false, false, false], [CMS\Services\CronRunnerService::refusesRoot(0, 'cli'), CMS\Services\CronRunnerService::refusesRoot(0, 'fpm-fcgi'), CMS\Services\CronRunnerService::refusesRoot(33, 'cli'), CMS\Services\CronRunnerService::refusesRoot(null, 'cli')], 'abgewiesen wird nur root auf der Konsole');
    if (posix_geteuid() === 0 && is_file($root . 'cron.php')) {
        $files = static fn (): array => array_map(static fn (string $f): string => $f . filemtime($f), glob($root . '{logs,cache}/{*,.[!.]*}', GLOB_BRACE) ?: []);
        $before = $files();
        $run = cliProcess($root . 'cron.php', ['--task=mail-queue', '--json']);
        T::same(['root_refused', 1], [json_decode($run['out'], true)['error_code'] ?? null, $run['code'] ?? $run['exit'] ?? null], 'Aufruf als root abgewiesen', T::export($run));
        T::same($before, $files(), 'keine Datei angelegt oder geändert');
        T::check(($cli('status', '--json')['json']['data']['cron']['last_root_run_at'] ?? '') !== '', 'status nennt den abgewiesenen Lauf');
    }

    // Echter Lauf (cron:run) prüft die Kennung selbst.
    $runner = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/CronRunnerService.php');
    T::check(str_contains($runner, 'self::recordRunUser(OpsContext::effectiveUid(), OpsContext::detectOsUser(), $task, $source);'), 'CronRunnerService::run() meldet die effektive Kennung');
    // Verifier 4.3.6 (07.8): Bei belegter Lauf-Sperre verarbeitet ein Mail-Queue-Lauf die Queue trotzdem (runMailQueueOnly()).
    // Auch dieser Lauf legt Dateien an und muss als root festgehalten werden; bis zur Nachprüfung kehrte er vor recordRunUser() zurück.
    if (CMS\Ops\OpsContext::effectiveUid() === 0) {
        $lock = $site['hold']('cron');
        try {
            $mailOnly = $cli('cron:run', '--task=mail-queue', '--json');
        } finally {
            fclose($lock);
        }
        T::check(str_contains($mailOnly['stdout'] . $mailOnly['stderr'], 'nur die Mail-Queue'), 'belegte Lauf-Sperre: cron:run --task=mail-queue verarbeitet nur die Mail-Queue', $mailOnly['stdout'] . $mailOnly['stderr']);
        T::check(($cli('status', '--json')['json']['data']['cron']['last_root_run_at'] ?? '') !== '', 'Mail-Queue-Lauf bei belegter Sperre als root setzt last_root_run_at');
        $as(33);
        $cli('status', '--json');
        $as(null);
        T::same('', $cli('status', '--json')['json']['data']['cron']['last_root_run_at'] ?? null, 'danach als www-data zurückgesetzt (für den folgenden Lauf)');
    } else {
        T::info('Prozess läuft nicht als root: Mail-Queue-Lauf bei belegter Sperre als root übersprungen');
    }
    if (CMS\Ops\OpsContext::effectiveUid() === 0) {
        $run = $cli('cron:run', '--task=feeds', '--json');
        T::check(($cli('status', '--json')['json']['data']['cron']['last_root_run_at'] ?? '') !== '', 'cron:run als root setzt last_root_run_at', $run['stdout'] . $run['stderr']);
    } else {
        T::info('Prozess läuft nicht als root: echter Lauf als root übersprungen');
    }
});

T::run('Audit 4.3.6 FILES-01: media:repair-paths (Art, Trockenlauf, Meldung)', static function (): void {
    $command = Application::coreCommands()['media:repair-paths'] ?? null;
    T::check($command instanceof CMS\Cli\Commands\MediaRepairPathsCommand, 'media:repair-paths ist ein Core-Befehl');
    T::check($command->writes() && !$command->destructive() && $command->preflightProfile() === null && $command->description() !== '', 'schreibend, nicht zerstörend, ohne Vorprüfung, mit Beschreibung');
    T::same(['dry-run'], array_keys($command->options()), 'Option --dry-run');
    T::check(!CMS\Cli\PluginCommands::couldBePlugin('media:sync'), 'Namensraum media ist reserviert');

    $dir = sys_get_temp_dir() . '/cms-436-repair-cli-' . bin2hex(random_bytes(4));
    mkdir($dir . '/editorjs/user-5/2026/03/04', 0775, true);
    file_put_contents($dir . '/editorjs/user-5/2026/03/04/bild.jpg', 'x');
    file_put_contents($dir . '/editorjs/user-5/2026/03/04/genutzt.jpg', 'y');
    $logger = new class implements CMS\Contracts\LoggerInterface {
        public function emergency(string $message, array $context = []): void {}
        public function alert(string $message, array $context = []): void {}
        public function critical(string $message, array $context = []): void {}
        public function error(string $message, array $context = []): void {}
        public function warning(string $message, array $context = []): void {}
        public function notice(string $message, array $context = []): void {}
        public function info(string $message, array $context = []): void {}
        public function debug(string $message, array $context = []): void {}
        public function log(string $level, string $message, array $context = []): void {}
    };
    $media = (new ReflectionClass(CMS\Services\MediaService::class))->newInstanceWithoutConstructor();
    \Closure::bind(function () use ($dir, $logger): void {
        $this->uploadPath = $dir;
        $this->repository = new CMS\Services\Media\MediaRepository($dir, 'https://example.test/uploads', $dir . '/meta.json', [], $logger);
    }, $media, CMS\Services\MediaService::class)();
    $paths = ['editorjs/user-5/bild.jpg', 'editorjs/user-5/fehlt.jpg', 'editorjs/user-5/genutzt.jpg', 'editorjs/user-5/2026/03/04/genutzt.jpg'];
    $run = static function (array $args, array $paths) use ($media): RunResult {
        $command = new CMS\Cli\Commands\MediaRepairPathsCommand(static fn (): CMS\Services\Media\UploadPathRepairService => new CMS\Services\Media\UploadPathRepairService($media, static fn (): array => $paths));

        return $command->execute(
            Input::parse(array_merge(['media:repair-paths'], $args), static fn (string $name): ?array => $name === 'media:repair-paths' ? $command->options() : null),
            new Output(Output::QUIET, fopen('php://memory', 'w'), fopen('php://memory', 'w'))
        );
    };
    try {
        $dry = $run(['--dry-run'], $paths);
        T::same(['ok', 0], [$dry->status, $dry->exitCode()], 'Trockenlauf: Exit 0');
        T::same('Trockenlauf: 1 Datei(en) würden verschoben, 0 mehrdeutig, 1 im Datumsordner selbst verwendet, 1 ohne Datei; nichts geändert.', $dry->message, 'Meldung des Trockenlaufs');
        T::same([['path' => 'editorjs/user-5/genutzt.jpg', 'from' => 'editorjs/user-5/2026/03/04/genutzt.jpg', 'referenced' => ['editorjs/user-5/2026/03/04/genutzt.jpg']]], $dry->data['referenced'], 'selbst verwendete Datei im Datumsordner gemeldet');
        T::same([['path' => 'editorjs/user-5/bild.jpg', 'from' => 'editorjs/user-5/2026/03/04/bild.jpg']], $dry->data['repaired'], 'Treffer mit Herkunft');
        T::check(is_file($dir . '/editorjs/user-5/2026/03/04/bild.jpg') && !is_file($dir . '/editorjs/user-5/bild.jpg'), 'Trockenlauf ändert nichts');
        T::same(['repaired' => 1, 'ambiguous' => 0, 'referenced' => 1, 'dry_run' => true], $command->auditMetadata($dry), 'Audit-Metadaten');
        T::same('Keine fehlenden Editor.js-Pfade im Verwendungsindex.', $run([], [])->message, 'nichts zu tun');
    } finally {
        foreach (['/editorjs/user-5/2026/03/04/bild.jpg', '/editorjs/user-5/2026/03/04/genutzt.jpg', '/meta.json', '/meta.json.lock'] as $file) {
            @unlink($dir . $file);
        }
        foreach (['/editorjs/user-5/2026/03/04', '/editorjs/user-5/2026/03', '/editorjs/user-5/2026', '/editorjs/user-5', '/editorjs', ''] as $sub) {
            @rmdir($dir . $sub);
        }
    }
});

T::finish();
