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
 * Führt die Konsole in diesem Prozess aus.
 *
 * @param list<string> $args
 * @return array{code: int, out: string, err: string, json: ?array<string, mixed>}
 */
function cliRun(Application $app, array $args): array
{
    $stdout = fopen('php://memory', 'w+');
    $stderr = fopen('php://memory', 'w+');
    $code = $app->run(array_merge(['cli.php'], $args), $stdout, $stderr);
    rewind($stdout);
    rewind($stderr);
    $out = (string) stream_get_contents($stdout);
    $err = (string) stream_get_contents($stderr);
    $json = json_decode($out, true);

    return ['code' => $code, 'out' => $out, 'err' => $err, 'json' => is_array($json) ? $json : null];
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
        $with['preflight'] ?? static fn (string $profile): RunResult => RunResult::ok('Vorprüfung ohne Befund.')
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

T::run('W2.1: Quelltext (OPcache-Marke, Toolbar, Diagnosebericht)', static function (): void {
    $core = dirname(__DIR__, 2) . '/CMS/';
    $bootstrap = (string) file_get_contents($core . 'core/Bootstrap.php');
    T::check(preg_match('/private function consumeOpcacheResetRequest\(\): void\s*\{\s*if \(\$this->mode === \'cli\'\) \{\s*return;/', $bootstrap) === 1, 'Bootstrap löst die Marke nur außerhalb der Konsole ein');
    T::check(str_contains($bootstrap, "'opcache-reset.request'") && str_contains($bootstrap, 'is_file($marker) && @unlink($marker) && function_exists(\'opcache_reset\')'), 'erst löschen, dann leeren: genau ein Request leert den OPcache');
    T::check(str_contains($bootstrap, "\$this->validateBundledPhpPlatform();\n        Debug::checkpoint('bootstrap.platform_validated', ['mode' => \$this->mode]);\n        \$this->consumeOpcacheResetRequest();"), 'Bootstrap ruft die Prüfung beim Start auf');
    T::same(CMS\Cli\Commands\OpcacheResetCommand::MARKER, 'opcache-reset.request', 'Befehl und Bootstrap nutzen dieselbe Marke');
    $toolbar = (string) file_get_contents($core . 'core/Services/AdminToolbarService.php');
    T::check(str_contains($toolbar, "if ((\$scope === 'all' && PHP_SAPI !== 'cli') || \$scope === 'opcache') {"), 'Toolbar-Bereich all leert auf der Konsole keinen OPcache');
    T::check(str_contains($toolbar, "'über die Konsole' : 'über die Admin-Toolbar'"), 'Audit-Text nennt die Konsole');
    T::check(str_contains((string) file_get_contents($core . 'admin/modules/system/SystemInfoModule.php'), 'public function buildDiagnosticReportPayload(): array'), 'Diagnosebericht ist für die Konsole erreichbar');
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
    T::same(0, $cli('cache:clear', '--scope=pages', '--quiet')['code'], 'cache:clear --scope=pages');
    $cron = $cli('cron:run', '--task=nope', '--json');
    T::same([2, 'invalid_value'], [$cron['code'], $cron['json']['errors'][0]['code'] ?? null], 'cron:run mit unbekannter Aufgabe: Benutzungsfehler');
    T::same([0, '0 * * * *'], [$cli('cron:status', '--json')['code'], $cli('cron:status', '--json')['json']['data']['hourly_expression'] ?? null], 'cron:status');
    $check = $cli('check', '--json');
    T::check(in_array($check['code'], [0, 3], true) && isset($check['json']['data']['checks']['database'], $check['json']['data']['checks']['schema']), 'check: Ergebnis der Vorprüfung mit Datenbank und Schema', $check['stdout']);
    T::same('ok (v27)', $check['json']['data']['checks']['schema'] ?? null, 'check: Schema v27 ok');

    $report = $root . 'diagnose.json';
    $diagnose = $cli('diagnose', '--output=' . $report, '--json');
    $decoded = json_decode((string) @file_get_contents($report), true);
    T::check($diagnose['code'] === 0 && isset($decoded['manifest']['report_type']) && (fileperms($report) & 0777) === 0600, 'diagnose --output schreibt den Bericht mit 0600', $diagnose['stdout']);
    T::same([2, 'invalid_value'], [$cli('diagnose', '--output=' . $report, '--json')['code'], 'invalid_value'], 'diagnose überschreibt keine vorhandene Datei');
});

T::run('W2.2: Befehle für Schema, Update und Sicherung (Art, Vorprüfung, Übersetzung der Ergebnisse)', static function (): void {
    $all = Application::coreCommands();
    $w22 = array_slice($all, 12, null, true);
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
});

T::run('W2.2: Befehle gegen MariaDB (Schema, Update, Sicherung, update.php)', static function (): void {
    $host = (string) getenv('CMS_TEST_DB_HOST');
    if ($host === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql')) {
        T::info('übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt');

        return;
    }
    if (version_compare(PHP_VERSION, CMS\Version::minimumPhp(), '<')) {
        T::info('übersprungen: PHP ' . PHP_VERSION . ' liegt unter dem Minimum ' . CMS\Version::minimumPhp() . ' (Vorprüfung und config.php sperren)');

        return;
    }
    $admin = new PDO('mysql:host=' . $host . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $dbName = TestDatabasePrefix::resolve('cmscli2') . getmypid();
    $root = sys_get_temp_dir() . '/cms-cli-w22-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '/';
    foreach (['cache', 'logs', 'backups', 'assets', 'uploads'] as $dir) {
        mkdir($root . $dir, 0775, true);
    }
    foreach (['core', 'admin', 'includes'] as $link) {
        symlink(dirname(__DIR__, 2) . '/CMS/' . $link, $root . $link);
    }
    // Kopien statt Verweise: __DIR__ zeigt sonst auf das Repository.
    copy(dirname(__DIR__, 2) . '/CMS/config.php', $root . 'config.php');
    copy(dirname(__DIR__, 2) . '/CMS/update.php', $root . 'update.php');
    $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    $admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    register_shutdown_function(static function () use ($admin, $dbName, $root): void {
        $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        shell_exec('rm -rf ' . escapeshellarg($root));
    });
    $process = static function (string $command): array {
        $handle = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($handle);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr, 'json' => json_decode($stdout, true)];
    };
    $cli = static fn (string ...$args): array => $process(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/harness.php') . ' ' . implode(' ', array_map('escapeshellarg', array_merge([$root, $dbName], $args))));
    $updatePhp = static fn (string ...$args): array => $process(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . 'update.php') . ' ' . implode(' ', array_map('escapeshellarg', $args)));
    $pdo = new PDO('mysql:host=' . $host . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    T::same(0, $cli('install')['code'], 'Testinstallation angelegt');
    $hold = static function (string $name) use ($root) {
        @mkdir($root . 'cache/locks', 0775, true);
        $handle = fopen($root . 'cache/locks/' . $name . '.lock', 'c+');
        flock($handle, LOCK_EX);

        return $handle;
    };
    $setting = static fn (string $name): string|false => $pdo->query('SELECT option_value FROM cms_settings WHERE option_name = ' . $pdo->quote($name))->fetchColumn();

    // schema:status / schema:update
    $status = $cli('schema:status', '--json');
    T::same([0, false, 'v27'], [$status['code'], $status['json']['data']['schema']['schema_update_required'] ?? null, $status['json']['data']['schema']['installed_schema_version'] ?? null], 'schema:status: aktuell', $status['stdout'] . $status['stderr']);
    $pdo->exec("UPDATE cms_settings SET option_value = 'v26' WHERE option_name = 'db_schema_version'");
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'installed_cms_schema_version'");
    $pending = $cli('schema:status', '--json', '--exit-on=warning');
    T::same([1, true], [$pending['code'], $pending['json']['data']['schema']['schema_update_required'] ?? null], 'schema:status: ausstehend, --exit-on=warning ergibt 1', $pending['stdout']);
    T::check(str_contains((string) ($pending['json']['message'] ?? ''), 'v26 → v27'), 'schema:status nennt den Sprung');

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
    T::same([0, 'ok', 'v27'], [$updated['code'], $updated['json']['status'] ?? null, $setting('db_schema_version')], 'schema:update --backup: Exit 0, Schema v27', $updated['stdout'] . $updated['stderr']);
    T::check(preg_match('/^database_backup_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}(?:-\d+)?$/', $backupName) === 1 && is_file($root . 'backups/' . $backupName . '/manifest.json'), 'die Sicherung vor dem Update liegt vor', $backupName);
    T::same(['v26', 'v27'], [$updated['json']['data']['before']['installed_schema_version'] ?? null, $updated['json']['data']['after']['installed_schema_version'] ?? null], 'data: Stand vorher und nachher');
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
    T::check($check['code'] === 0 && is_bool($check['json']['data']['update_available'] ?? null) && ($check['json']['data']['current_version'] ?? '') === CMS\Version::CURRENT, 'update:check: Exit 0, installierte Version und Ergebnis', $check['stdout'] . $check['stderr']);
    T::check(!isset($check['json']['data']['download_url']) && !isset($check['json']['data']['changelog']), 'update:check zeigt keine Download-Adresse und keinen Changelog-Text');
});

T::run('Quelltext: SAPI-Sperre, Webserver-Regeln, Plugins, Konfiguration', static function (): void {
    $repo = dirname(__DIR__, 2);
    $cli = (string) file_get_contents($repo . '/CMS/cli.php');
    $sapi = strpos($cli, "if (PHP_SAPI !== 'cli') {\n    http_response_code(404);\n    exit;\n}");
    T::check($sapi !== false && $sapi < (int) strpos($cli, "require_once __DIR__ . '/config.php';"), 'cli.php: 404 im Web vor dem Laden der Konfiguration');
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
 * @return array{code: int, out: string, err: string}
 */
function cliProcess(string $script, array $args): array
{
    $process = proc_open(array_merge([PHP_BINARY, $script], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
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
    $unknown = cliProcess($site . '/cli.php', ['gibt:esnicht', '--json']);
    $json = json_decode($unknown['out'], true);
    T::same([2, 'unknown_command'], [$unknown['code'], $json['errors'][0]['code'] ?? null], 'unbekannter Befehl: Exit 2 als JSON');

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

T::run('cli.php im Web: 404 ohne Inhalt', static function () use ($cliRoot): void {
    $repo = dirname(__DIR__, 2);
    $web = $cliRoot . '/web';
    mkdir($web, 0775, true);
    copy($repo . '/CMS/cli.php', $web . '/cli.php');
    file_put_contents($web . '/config.php', "<?php\necho 'KONFIGURATION GELADEN';\n");

    $port = 0;
    $server = null;
    for ($try = 0; $try < 5 && $server === null; $try++) {
        $port = random_int(20000, 45000);
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $web], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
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
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
});

T::finish();
