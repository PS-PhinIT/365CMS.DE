<?php
/**
 * Tests für den Rahmen der Konsole `CMS/cli.php` (4.3, W2.0) ohne Datenbank.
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
    $commands = Application::coreCommands();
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
