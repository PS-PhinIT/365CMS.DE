<?php
/**
 * Signierte Core-Update-Pakete (42X-06, Version 4.2.9): kanonische Nachricht, Vertrauensanker (Code + config/app.php),
 * Ed25519-Prüfung mit allen Fehlerfällen, Modi enforce/warn/off/unconfigured, die Prüfung im Updater vor dem Entpacken
 * (UpdateService::verifyPackageBeforeExtraction(), je Szenario ein Unterprozess, weil die Konstanten aus config/app.php
 * nur einmal je Prozess definiert werden können), die Zeilen der Update-Vorabprüfung und das Werkzeug
 * RELEASE/tools/sign-update.php. DB-frei, ohne Netzwerk; alle Schlüssel entstehen zur Laufzeit.
 *
 * Das Werkzeug liegt seit 4.3.4 nicht mehr im Repository, nur in der Git-Historie. Abschnitt 6 läuft, sobald es für einen
 * Release-Schnitt zurückgeholt ist (mkdir -p RELEASE/tools && git show 47c15ed05^:RELEASE/tools/sign-update.php >
 * RELEASE/tools/sign-update.php); mit CMS_TEST_REQUIRE_RELEASE_TOOLS=1 ist ein fehlendes Werkzeug ein Fehler.
 *
 *   php TESTS/update-swap/signature.php [-v]   (läuft auch als Teil von TESTS/update-swap/run.php)
 */

declare(strict_types=1);

use CMS\AuditLogger;
use CMS\Ops\Preflight;
use CMS\Services\Security\UpdateSignatureVerifier as V;
use CMS\Services\Security\UpdateTrustAnchors;
use CMS\Services\UpdateService;

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'warning');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs-update-signature-' . getmypid() . '/');
date_default_timezone_set('Europe/Berlin');
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

// Gegenprobe-Haken (TESTS/lib/Mutant.php): mit CMS_TEST_MUTANT=<name> lädt der Autoloader eine Mutante statt des Originals.
require_once dirname(__DIR__) . '/lib/Mutant.php';

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        Mutant::load($file);
    }
});

const US_ROOT = __DIR__ . '/../..';
const US_TOOL = US_ROOT . '/RELEASE/tools/sign-update.php';

/* ------------------------------------------------------------------ Unterprozess: Prüfung im Updater */

if (($argv[1] ?? '') === '--worker') {
    // Worker laden nur einen Teil der Dateien; die Mutante prüft der Hauptprozess (TESTS/lib/Mutant.php).
    Mutant::$requireApplied = false;
    $job = json_decode((string) base64_decode((string) ($argv[2] ?? ''), true), true);
    if (!is_array($job)) {
        fwrite(STDERR, 'Ungültiger Auftrag.' . PHP_EOL);
        exit(2);
    }
    define('CMS_VERSION', (string) $job['installed']);
    if (array_key_exists('anchors', $job)) {
        define('CMS_UPDATE_TRUST_ANCHORS', $job['anchors']);
    }
    if (array_key_exists('mode', $job)) {
        define('CMS_UPDATE_SIGNATURE_MODE', $job['mode']);
    }

    // Audit-Einträge mitschreiben statt in die (nicht vorhandene) Datenbank.
    $recorder = new class extends AuditLogger {
        /** @var list<array{action: string, severity: string, description: string, metadata: array<string, mixed>}> */
        public static array $entries = [];

        public function __construct()
        {
        }

        public function log(string $category, string $action, string $description, string $entityType = '', ?int $entityId = null, array $metadata = [], string $severity = 'info'): void
        {
            self::$entries[] = ['action' => $action, 'severity' => $severity, 'description' => $description, 'metadata' => $metadata];
        }
    };
    (new ReflectionProperty(AuditLogger::class, 'instance'))->setValue(null, $recorder);

    $service = (new ReflectionClass(UpdateService::class))->newInstanceWithoutConstructor();
    $result = (new ReflectionMethod($service, 'verifyPackageBeforeExtraction'))->invoke(
        $service,
        (string) $job['file'],
        (string) $job['sha256'],
        (string) $job['type'],
        '365CMS',
        (string) $job['version'],
        (array) $job['signatures']
    );
    echo json_encode(['result' => $result, 'audit' => $recorder::$entries], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit(0);
}

require_once dirname(__DIR__) . '/lib/TestRunner.php';

T::$verbose = in_array('-v', $argv ?? [], true);

/* ------------------------------------------------------------------ Hilfen */

/** @return array{key_id: string, public: string, secret: string} */
function usKey(string $keyId): array
{
    $pair = sodium_crypto_sign_keypair();

    return ['key_id' => $keyId, 'public' => base64_encode(sodium_crypto_sign_publickey($pair)), 'secret' => sodium_crypto_sign_secretkey($pair)];
}

/** @param array{key_id: string, secret: string} $key */
function usSign(array $key, string $version, string $sha256, string $type = V::TYPE_UPDATE, string $package = V::CORE_PACKAGE): array
{
    return [
        'scheme' => V::SCHEME,
        'key_id' => $key['key_id'],
        'signature' => base64_encode(sodium_crypto_sign_detached(V::canonicalMessage($package, $type, $version, $sha256), $key['secret'])),
    ];
}

/** @param array{key_id: string, public: string} $key */
function usAnchor(array $key, array $extra = []): array
{
    return ['key_id' => $key['key_id'], 'public_key' => $key['public']] + $extra;
}

/** @return array{result: array{rejected: ?array, signature_verified: bool}, audit: list<array{action: string, severity: string, description: string, metadata: array}>} */
function usWorker(array $job): array
{
    $job += ['installed' => '4.2.8', 'type' => 'core', 'signatures' => []];
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --worker ' . escapeshellarg(base64_encode((string) json_encode($job)));
    $output = (string) shell_exec($command . ' 2>&1');
    $data = json_decode($output, true);
    if (!is_array($data)) {
        throw new RuntimeException('Worker lieferte kein JSON: ' . substr($output, 0, 500));
    }

    return $data;
}

/** @return array{0: int, 1: string} Exit-Code und Ausgabe */
function usTool(array $arguments, ?string $stdin = null): array
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(US_TOOL);
    foreach ($arguments as $argument) {
        $command .= ' ' . escapeshellarg($argument);
    }
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Werkzeug nicht startbar.');
    }
    fwrite($pipes[0], (string) $stdin);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

function usTempDir(): string
{
    $dir = sys_get_temp_dir() . '/cms-update-signature-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    register_shutdown_function(static function () use ($dir): void {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($dir);
    });

    return $dir;
}

if (!function_exists('sodium_crypto_sign_detached')) {
    T::run('Voraussetzung', static function (): void {
        T::check(false, 'Die PHP-Erweiterung sodium fehlt; die Suite braucht sie für Testschlüssel.');
    });
    T::finish();
}

$work = usTempDir();
$keyA = usKey('test-a');
$keyB = usKey('test-b');
$package = $work . '/365CMS-4.2.9-update.zip';
file_put_contents($package, random_bytes(2048)); // bewusst kein ZIP: die Prüfung darf das Archiv nicht öffnen
$sha = (string) hash_file('sha256', $package);
$other = $work . '/365CMS-4.2.9-other.zip';
file_put_contents($other, random_bytes(2048));
$otherSha = (string) hash_file('sha256', $other);
$now = time();

/* ------------------------------------------------------------------ 1. Nachricht und Modus */

T::run('Kanonische Nachricht', static function (): void {
    $hash = str_repeat('ab', 32);
    T::same(
        "365cms-update-signature-v1\npackage:365cms-core\ntype:update\nversion:4.2.9\nsha256:" . $hash . "\n",
        V::canonicalMessage('365cms-core', 'update', '4.2.9', $hash),
        'Schema, Paket, Typ, Version und SHA-256 je eine Zeile, LF auch am Ende'
    );
    foreach ([
        ['365cms-core', 'core', '4.2.9', $hash, 'Typ außer update/full'],
        ['365cms-core', 'update', "4.2.9\nsha256:" . $hash, $hash, 'Zeilenumbruch in der Version (Feld-Einschleusung)'],
        ['365cms-core', 'update', '4.2', $hash, 'unvollständige Version'],
        ['365cms-core', 'update', '4.2.9', strtoupper($hash), 'SHA-256 nicht in Kleinbuchstaben'],
        ['365cms-core', 'update', '4.2.9', substr($hash, 1), 'SHA-256 zu kurz'],
        ["365cms-core\ntype:full", 'update', '4.2.9', $hash, 'Zeilenumbruch im Paketnamen'],
    ] as [$name, $type, $version, $sha256, $label]) {
        $thrown = false;
        try {
            V::canonicalMessage($name, $type, $version, $sha256);
        } catch (InvalidArgumentException) {
            $thrown = true;
        }
        T::check($thrown, 'abgelehnt: ' . $label);
    }
    T::same(V::canonicalMessage('365cms-core', 'update', '4.3.0-rc.1', $hash) !== '', true, 'Vorabversion (4.3.0-rc.1) ist zulässig');
});

T::run('Modus', static function (): void {
    T::same(V::MODE_UNCONFIGURED, V::resolveMode(null, false), 'ohne Anker und ohne Angabe: unconfigured (Verhalten wie 4.2.0)');
    T::same(V::MODE_ENFORCE, V::resolveMode(null, true), 'sobald ein Anker eingetragen ist: enforce');
    T::same(V::MODE_ENFORCE, V::resolveMode('enfroce', true), 'unbekannter Wert mit Anker: enforce');
    T::same(V::MODE_UNCONFIGURED, V::resolveMode('enfroce', false), 'unbekannter Wert ohne Anker: unconfigured');
    T::same(V::MODE_ENFORCE, V::resolveMode(' Enforce ', false), 'ausdrücklich enforce gilt auch ohne Anker (fail-closed)');
    T::same(V::MODE_WARN, V::resolveMode('warn', true), 'warn');
    T::same(V::MODE_OFF, V::resolveMode('off', true), 'off');
    T::same(V::MODE_ENFORCE, V::resolveMode(false, true), 'kein String (z. B. false) mit Anker: enforce');
});

/* ------------------------------------------------------------------ 2. Vertrauensanker */

T::run('Vertrauensanker aus Code und config/app.php', static function () use ($keyA, $keyB): void {
    // Der Herausgeber trägt den ersten Release-Schlüssel selbst ein; bis dahin ist die Liste leer (Stand 4.2.9).
    $shipped = UpdateTrustAnchors::merge(UpdateTrustAnchors::ANCHORS, []);
    T::same([], array_values(array_filter(array_column($shipped, 'problem'))), 'ausgelieferte Code-Anker sind gültig formatiert und eindeutig');
    T::info(count($shipped) . ' Code-Anker ausgeliefert.');

    $merged = UpdateTrustAnchors::merge([usAnchor($keyA, ['valid_from' => '2026-01-01', 'valid_until' => '2027-12-31'])], [usAnchor($keyB)]);
    T::same(['test-a', 'test-b'], array_column($merged, 'key_id'), 'Konfiguration ergänzt Anker');
    T::same('code', $merged[0]['source'], 'Quelle Code');
    T::same('config', $merged[1]['source'], 'Quelle Konfiguration');
    T::same(gmmktime(0, 0, 0, 1, 1, 2026), $merged[0]['valid_from'], 'valid_from = Tagesbeginn UTC');
    T::same(gmmktime(23, 59, 59, 12, 31, 2027), $merged[0]['valid_until'], 'valid_until = Tagesende UTC (einschließlich)');

    $replaced = UpdateTrustAnchors::merge([usAnchor($keyA)], [['key_id' => 'test-a', 'public_key' => $keyB['public']]]);
    T::same($keyA['public'], $replaced[0]['public_key'], 'Konfiguration ersetzt den Schlüssel eines Code-Ankers nicht');
    T::check(str_contains((string) ($replaced[1]['problem'] ?? ''), 'weicht'), 'abweichender Schlüssel gleicher Kennung wird gemeldet', T::export($replaced));

    $extended = UpdateTrustAnchors::merge([usAnchor($keyA, ['valid_until' => '2026-01-31'])], [usAnchor($keyA, ['valid_until' => '2099-12-31'])]);
    T::same(gmmktime(23, 59, 59, 1, 31, 2026), $extended[0]['valid_until'], 'Konfiguration verlängert einen Code-Anker nicht');

    $revoked = UpdateTrustAnchors::merge([usAnchor($keyA)], [['key_id' => 'TEST-A', 'revoked' => true]]);
    T::same(true, $revoked[0]['revoked'], 'Konfiguration kann einen Code-Anker widerrufen (Kennung ohne Groß-/Kleinschreibung)');

    $broken = UpdateTrustAnchors::merge([
        ['key_id' => 'x', 'public_key' => $keyA['public']],
        ['key_id' => 'kurz-1', 'public_key' => base64_encode('zu kurz')],
        usAnchor($keyA, ['valid_until' => '2026-02-30']),
        usAnchor($keyA, ['valid_from' => '2027-01-01', 'valid_until' => '2026-01-01']),
        'kein Array',
    ], []);
    T::same(5, count($broken), 'fehlerhafte Einträge bleiben sichtbar (zählen als konfiguriert)');
    T::same(5, count(array_filter($broken, static fn (array $a): bool => $a['problem'] !== '')), 'jeder fehlerhafte Eintrag trägt einen Grund');

    $duplicate = UpdateTrustAnchors::merge([usAnchor($keyA), usAnchor($keyA)], []);
    T::same('', $duplicate[0]['problem'], 'erster Eintrag einer Kennung gilt');
    T::check($duplicate[1]['problem'] !== '', 'doppelte Kennung wird gemeldet');
});

/* ------------------------------------------------------------------ 3. Prüfung */

T::run('Signaturprüfung', static function () use ($keyA, $keyB, $sha, $otherSha, $now): void {
    $anchors = UpdateTrustAnchors::merge([usAnchor($keyA)], []);
    $verifier = new V($anchors);
    $valid = usSign($keyA, '4.2.9', $sha);

    $result = $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [$valid], $now);
    T::same(V::STATUS_VALID, $result['status'], 'gültige Signatur');
    T::same('test-a', $result['key_id'], 'Schlüsselkennung im Ergebnis');
    T::same(V::STATUS_VALID, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', strtoupper($sha), [$valid], $now)['status'], 'Prüfsumme in Großbuchstaben wird normalisiert');

    $flipped = $valid;
    $raw = (string) base64_decode($valid['signature'], true);
    $raw[10] = chr(ord($raw[10]) ^ 1);
    $flipped['signature'] = base64_encode($raw);
    T::same(V::STATUS_BAD_SIGNATURE, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [$flipped], $now)['status'], 'falsche Signatur (ein Bit verändert)');

    $foreign = usSign(['key_id' => 'test-a', 'secret' => $keyB['secret']], '4.2.9', $sha);
    T::same(V::STATUS_BAD_SIGNATURE, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [$foreign], $now)['status'], 'falscher Schlüssel unter der Kennung eines Ankers');
    T::same(V::STATUS_UNKNOWN_KEY, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [usSign($keyB, '4.2.9', $sha)], $now)['status'], 'Schlüssel ohne Anker');

    T::same(V::STATUS_BAD_SIGNATURE, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.10', $sha, [$valid], $now)['status'], 'Vertauschung: Signatur von 4.2.9 für 4.2.10');
    T::same(V::STATUS_BAD_SIGNATURE, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $otherSha, [$valid], $now)['status'], 'Vertauschung: Signatur eines anderen Pakets');
    T::same(V::STATUS_BAD_SIGNATURE, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [usSign($keyA, '4.2.9', $sha, V::TYPE_FULL)], $now)['status'], 'Vertauschung: Signatur des Vollpakets für das Update-Paket');
    T::same(V::STATUS_BAD_SIGNATURE, $verifier->verify('365cms-other', V::TYPE_UPDATE, '4.2.9', $sha, [$valid], $now)['status'], 'Vertauschung: anderer Paketname');

    T::same(V::STATUS_MISSING, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [], $now)['status'], 'fehlende Signatur');
    T::same(V::STATUS_MALFORMED, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [['key_id' => 'test-a', 'signature' => 'kein base64!']], $now)['status'], 'Signatur kein Base64');
    T::same(V::STATUS_MALFORMED, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [['scheme' => 'other-v9'] + $valid], $now)['status'], 'fremde Schema-Kennung');
    T::same(V::STATUS_INVALID_INPUT, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, 'v4.2.9', $sha, [$valid], $now)['status'], 'ungültige Version');

    T::same(V::STATUS_VALID, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [usSign($keyB, '4.2.9', $sha), $valid], $now)['status'], 'Rotation: eine von zwei Signaturen gültig genügt');
    T::same(V::STATUS_BAD_SIGNATURE, $verifier->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [usSign($keyB, '4.2.9', $sha), $flipped], $now)['status'], 'mehrere Fehler: der aussagekräftigste Grund wird gemeldet');

    $revoked = new V(UpdateTrustAnchors::merge([usAnchor($keyA, ['revoked' => true])], []));
    T::same(V::STATUS_REVOKED, $revoked->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [$valid], $now)['status'], 'widerrufener Schlüssel');
    $revokedByConfig = new V(UpdateTrustAnchors::merge([usAnchor($keyA)], [['key_id' => 'test-a', 'revoked' => true]]));
    T::same(V::STATUS_REVOKED, $revokedByConfig->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [$valid], $now)['status'], 'per config/app.php widerrufener Code-Anker');
    $expired = new V(UpdateTrustAnchors::merge([usAnchor($keyA, ['valid_until' => gmdate('Y-m-d', $now - 2 * 86400)])], []));
    T::same(V::STATUS_EXPIRED, $expired->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [$valid], $now)['status'], 'abgelaufener Schlüssel');
    $future = new V(UpdateTrustAnchors::merge([usAnchor($keyA, ['valid_from' => gmdate('Y-m-d', $now + 2 * 86400)])], []));
    T::same(V::STATUS_NOT_YET_VALID, $future->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [$valid], $now)['status'], 'noch nicht gültiger Schlüssel');
    $today = new V(UpdateTrustAnchors::merge([usAnchor($keyA, ['valid_until' => gmdate('Y-m-d', $now)])], []));
    T::same(V::STATUS_VALID, $today->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [$valid], $now)['status'], 'am letzten Gültigkeitstag noch gültig');

    T::same(V::STATUS_NO_ANCHOR, (new V([]))->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [$valid], $now)['status'], 'Anker leer');
    T::same(V::STATUS_NO_ANCHOR, (new V(UpdateTrustAnchors::merge([['key_id' => 'test-a', 'public_key' => 'kaputt']], [])))->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [$valid], $now)['status'], 'nur fehlerhafte Anker = kein Anker');
    T::same(V::STATUS_UNAVAILABLE, (new V($anchors, null, false))->verify(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, [$valid], $now)['status'], 'ohne sodium: nicht prüfbar');
});

T::run('Entscheidung je Modus', static function () use ($keyA, $sha, $now): void {
    $anchors = UpdateTrustAnchors::merge([usAnchor($keyA)], []);
    $valid = [usSign($keyA, '4.2.9', $sha)];
    $evaluate = static fn (V $v, array $signatures): array => $v->evaluate(V::CORE_PACKAGE, V::TYPE_UPDATE, '4.2.9', $sha, $signatures, $now);

    $enforce = new V($anchors);
    T::same(V::MODE_ENFORCE, $enforce->mode(), 'Anker vorhanden: Standard enforce');
    T::same([true, true], [$evaluate($enforce, $valid)['accepted'], $evaluate($enforce, $valid)['verified']], 'enforce + gültig: angenommen, geprüft');
    T::same(false, $evaluate($enforce, [])['accepted'], 'enforce + fehlende Signatur: abgelehnt');

    $warn = new V($anchors, 'warn');
    T::same([true, false, V::STATUS_MISSING], [$evaluate($warn, [])['accepted'], $evaluate($warn, [])['verified'], $evaluate($warn, [])['status']], 'warn + fehlende Signatur: angenommen, nicht geprüft');

    $off = new V($anchors, 'off');
    T::same([true, false, V::STATUS_SKIPPED], [$evaluate($off, [])['accepted'], $evaluate($off, [])['verified'], $evaluate($off, [])['status']], 'off: keine Prüfung');

    $unconfigured = new V([]);
    T::same(V::MODE_UNCONFIGURED, $unconfigured->mode(), 'ohne Anker: unconfigured');
    T::same([true, V::STATUS_NO_ANCHOR], [$evaluate($unconfigured, [])['accepted'], $evaluate($unconfigured, [])['status']], 'unconfigured + fehlende Signatur: angenommen (Verhalten 4.2.0)');

    $enforceWithoutAnchor = new V([], 'enforce');
    T::same(false, $evaluate($enforceWithoutAnchor, $valid)['accepted'], 'enforce ausdrücklich, aber kein Anker: abgelehnt');

    $expiredOnly = new V(UpdateTrustAnchors::merge([usAnchor($keyA, ['valid_until' => gmdate('Y-m-d', $now - 2 * 86400)])], []));
    T::same([V::MODE_ENFORCE, false], [$expiredOnly->mode(), $evaluate($expiredOnly, $valid)['accepted']], 'nur abgelaufene Anker: Prüfung bleibt erzwungen (kein stilles Abschalten)');

    $state = $enforce->describe($now);
    T::same([1, 1, true], [$state['anchors_total'], $state['anchors_usable'], $state['sodium']], 'describe(): Zählung');
    T::check(!str_contains(json_encode($state) ?: '', $keyA['public']), 'describe() gibt kein Schlüsselmaterial aus');
    T::same(false, (new V($anchors, 'enfroce'))->describe($now)['configured_mode_valid'], 'describe(): unbekannter Modus wird erkannt');
});

T::run('Signaturen aus dem Manifest', static function () use ($keyA, $sha): void {
    $one = usSign($keyA, '4.2.9', $sha);
    T::same([$one], V::extractSignatures(['signatures' => [$one]]), 'Liste signatures');
    T::same([$one], V::extractSignatures(['signature' => $one]), 'einzelnes Objekt signature');
    T::same([$one], V::extractSignatures(['signatures' => $one]), 'signatures als einzelnes Objekt');
    T::same([], V::extractSignatures(['checksum_sha256' => $sha]), 'ohne Signatur: leer (Manifest 4.1/4.2)');
    T::same(V::MAX_SIGNATURES, count(V::extractSignatures(['signatures' => array_fill(0, 9, $one)])), 'höchstens ' . V::MAX_SIGNATURES . ' Signaturen');
    T::same([['scheme' => '', 'key_id' => '', 'signature' => '']], V::extractSignatures(['signatures' => ['kaputt']]), 'unbrauchbarer Eintrag bleibt als fehlerhaft erkennbar');
    T::same('test-a', V::extractSignatures(['signatures' => [['key_id' => ' TEST-A ', 'signature' => 'x']]])[0]['key_id'], 'Kennung normalisiert');
    T::check(json_encode(V::extractSignatures(['signatures' => [$one]])) !== false, 'Ergebnis ist JSON-tauglich (Cache der Update-Prüfung)');
});

/* ------------------------------------------------------------------ 4. Updater: Prüfung vor dem Entpacken */

T::run('Updater prüft vor dem Entpacken', static function () use ($keyA, $keyB, $package, $sha, $otherSha): void {
    $anchors = [usAnchor($keyA)];
    $base = ['file' => $package, 'sha256' => $sha, 'version' => '4.2.9', 'anchors' => $anchors];
    $valid = [usSign($keyA, '4.2.9', $sha)];

    $ok = usWorker($base + ['signatures' => $valid]);
    T::same([null, true], [$ok['result']['rejected'], $ok['result']['signature_verified']], 'gültig signiertes Paket: freigegeben (Anker aus config/app.php)');
    T::same(['updates.install.signature_verified', 'info'], [$ok['audit'][0]['action'] ?? '', $ok['audit'][0]['severity'] ?? ''], 'Audit-Eintrag mit Schlüssel');
    T::same('test-a', $ok['audit'][0]['metadata']['key_id'] ?? '', 'Audit nennt die Schlüsselkennung');

    $cases = [
        'falsche Signatur' => [[usSign(['key_id' => 'test-a', 'secret' => $keyB['secret']], '4.2.9', $sha)], 'passt nicht'],
        'unbekannter Schlüssel' => [[usSign($keyB, '4.2.9', $sha)], 'unbekannten Schlüssel'],
        'fehlende Signatur' => [[], 'keine Paketsignatur'],
        'Signatur eines anderen Pakets' => [[usSign($keyA, '4.2.9', $otherSha)], 'passt nicht'],
        'Signatur des Vollpakets' => [[usSign($keyA, '4.2.9', $sha, V::TYPE_FULL)], 'passt nicht'],
    ];
    foreach ($cases as $label => [$signatures, $needle]) {
        $run = usWorker(['signatures' => $signatures] + $base);
        $rejected = $run['result']['rejected'];
        T::check(is_array($rejected) && $rejected['success'] === false && str_contains((string) $rejected['message'], $needle), 'abgelehnt: ' . $label, T::export($rejected));
        T::same(['updates.install.signature_rejected', 'error'], [$run['audit'][0]['action'] ?? '', $run['audit'][0]['severity'] ?? ''], 'Audit-Eintrag (Fehler): ' . $label);
    }

    $swap = usWorker(['version' => '4.2.10'] + $base + ['signatures' => $valid]);
    T::check(is_array($swap['result']['rejected']) && str_contains((string) $swap['result']['rejected']['message'], 'passt nicht'), 'Vertauschung: Signatur von 4.2.9 als 4.2.10 angeboten', T::export($swap['result']));

    $replay = usWorker(['installed' => '4.2.9'] + $base + ['signatures' => $valid]);
    T::check(is_array($replay['result']['rejected']) && str_contains((string) $replay['result']['rejected']['message'], 'nicht neuer'), 'echt signiertes, aber nicht neueres Paket (Wiedereinspielen/Downgrade) wird abgelehnt', T::export($replay['result']));
    T::same('updates.install.core_not_newer', $replay['audit'][0]['action'] ?? '', 'Audit-Eintrag Downgrade');

    $revoked = usWorker(['anchors' => [usAnchor($keyA, ['revoked' => true])]] + $base + ['signatures' => $valid]);
    T::check(is_array($revoked['result']['rejected']) && str_contains((string) $revoked['result']['rejected']['message'], 'widerrufen'), 'widerrufener Schlüssel', T::export($revoked['result']));
    $expired = usWorker(['anchors' => [usAnchor($keyA, ['valid_until' => '2020-01-31'])]] + $base + ['signatures' => $valid]);
    T::check(is_array($expired['result']['rejected']) && str_contains((string) $expired['result']['rejected']['message'], 'abgelaufen'), 'abgelaufener Schlüssel', T::export($expired['result']));

    $warn = usWorker(['mode' => 'warn', 'signatures' => []] + $base);
    T::same([null, false], [$warn['result']['rejected'], $warn['result']['signature_verified']], 'warn + fehlende Signatur: installiert');
    T::same(['updates.install.signature_unverified', 'warning'], [$warn['audit'][0]['action'] ?? '', $warn['audit'][0]['severity'] ?? ''], 'warn: Audit-Warnung');
    $off = usWorker(['mode' => 'off', 'signatures' => []] + $base);
    T::same([null, 'skipped'], [$off['result']['rejected'], $off['audit'][0]['metadata']['signature_status'] ?? ''], 'off: installiert, Audit vermerkt „skipped“');

    if (UpdateTrustAnchors::ANCHORS === []) {
        $unconfigured = usWorker(['file' => $package, 'sha256' => $sha, 'version' => '4.2.9']);
        T::same([null, false], [$unconfigured['result']['rejected'], $unconfigured['result']['signature_verified']], 'Anker leer (Auslieferungszustand): unsigniertes Paket wird wie in 4.2.0 installiert');
        T::same(['unconfigured', 'no_anchor'], [$unconfigured['audit'][0]['metadata']['signature_mode'] ?? '', $unconfigured['audit'][0]['metadata']['signature_status'] ?? ''], 'Anker leer: Audit-Warnung mit Modus');
        $enforceEmpty = usWorker(['file' => $package, 'sha256' => $sha, 'version' => '4.2.9', 'mode' => 'enforce', 'signatures' => $valid]);
        T::check(is_array($enforceEmpty['result']['rejected']), 'enforce ausdrücklich ohne Anker: abgelehnt');
    } else {
        // Ab dem ersten ausgelieferten Anker ist der Zustand „ohne Anker“ im Updater nicht mehr herstellbar; die Logik prüft „Entscheidung je Modus“.
        $unsigned = usWorker(['file' => $package, 'sha256' => $sha, 'version' => '4.2.9']);
        T::check(is_array($unsigned['result']['rejected']), 'Code-Anker ausgeliefert: unsigniertes Paket wird abgelehnt (Standard enforce)');
    }

    $plugin = usWorker(['type' => 'plugin', 'signatures' => []] + $base);
    T::same([null, []], [$plugin['result']['rejected'], $plugin['audit']], 'Plugins/Themes: keine Signaturpflicht (nicht im Umfang 42X-06)');

    $badHash = usWorker(['sha256' => $otherSha] + $base + ['signatures' => [usSign($keyA, '4.2.9', $otherSha)]]);
    T::check(is_array($badHash['result']['rejected']) && str_contains((string) $badHash['result']['rejected']['message'], 'SHA-256'), 'Signatur über die Manifest-Prüfsumme hilft nicht, wenn die Datei abweicht (SHA-256 zuerst)', T::export($badHash['result']));

    T::same(false, (new ZipArchive())->open($package) === true, 'Prüfling ist kein ZIP: die Prüfung kam ohne Öffnen des Archivs aus');
});

T::run('Reihenfolge im Updater (Quelltext)', static function (): void {
    // Quelltext der geladenen Klasse (bei einer Gegenprobe die Mutante).
    $method = new ReflectionMethod(UpdateService::class, 'downloadAndInstallUpdate');
    $lines = file((string) $method->getFileName()) ?: [];
    $body = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

    $gate = strpos($body, '$packageCheck = $this->verifyPackageBeforeExtraction($tmpFile, $sha256, $type, $name, $version, $signatures);');
    $reject = strpos($body, "if (\$packageCheck['rejected'] !== null) {\n                if (file_exists(\$tmpFile)) { unlink(\$tmpFile); }\n                return \$packageCheck['rejected'];");
    $open = strpos($body, '$zip->open($tmpFile)');
    $extract = strpos($body, '->extractTo(');
    T::check($gate !== false && $reject !== false, 'downloadAndInstallUpdate() ruft die Prüfung auf und bricht bei Ablehnung ab');
    T::check($gate !== false && $open !== false && $extract !== false && $gate < $open && $open < $extract, 'Prüfung vor dem Öffnen und Entpacken des Archivs');
    T::same(1, substr_count($body, '->extractTo('), 'genau ein Entpackvorgang');

    $gateMethod = new ReflectionMethod(UpdateService::class, 'verifyPackageBeforeExtraction');
    $gateBody = implode('', array_slice($lines, $gateMethod->getStartLine() - 1, $gateMethod->getEndLine() - $gateMethod->getStartLine() + 1));
    T::check(!str_contains($gateBody, 'ZipArchive'), 'die Prüfung selbst öffnet kein Archiv');

    $source = implode('', $lines);
    T::check(str_contains($source, "'signatures' => UpdateSignatureVerifier::extractSignatures(\$marketplaceRelease),"), 'Core-Prüfung übernimmt die Signaturen aus dem Manifest');
    $module = (string) file_get_contents(ABSPATH . 'admin/modules/system/UpdatesModule.php');
    T::check(str_contains($module, "array_values(array_filter((array) (\$check['signatures'] ?? []), 'is_array'))\n            );"), 'Admin-Installation reicht die Signaturen an den Updater weiter');
});

/* ------------------------------------------------------------------ 5. Vorabprüfung */

T::run('Update-Vorabprüfung', static function () use ($keyA, $sha, $now): void {
    // Seit 4.3.0 (W1.3) liegen die Prüfungen in CMS\Ops\Preflight; ohne Zielpfade und mit frischer Sicherung geprüft.
    $state = static fn (V $verifier): array => Preflight::signatureRow($verifier);
    $component = static fn (array $payload, V $verifier): array => Preflight::component('core', $payload, [], $verifier, [], time());
    $anchors = UpdateTrustAnchors::merge([usAnchor($keyA)], []);
    $payload = ['update_available' => true, 'latest_version' => '4.2.9', 'sha256' => $sha, 'signatures' => []];

    T::same('info', $state(new V([]))['status'], 'ohne Anker: Hinweis „info“ (sichtbar, sperrt nichts)');
    T::same('ok', $state(new V($anchors))['status'], 'Anker + enforce: ok');
    T::same('warning', $state(new V($anchors, 'warn'))['status'], 'warn: Warnung');
    T::same('warning', $state(new V($anchors, 'off'))['status'], 'off: Warnung');
    T::same('warning', $state(new V(UpdateTrustAnchors::merge([usAnchor($keyA, ['revoked' => true])], [])))['status'], 'nur widerrufene Anker: Warnung');
    T::check(str_contains($state(new V($anchors, 'enfroce'))['instruction'], 'Unbekannter Wert'), 'unbekannter Modus wird angezeigt');

    $unconfigured = $component($payload, new V([]));
    T::same(true, $unconfigured['ready'], 'ohne Anker: Core-Update bleibt freigegeben');
    $missing = $component($payload, new V($anchors));
    T::check($missing['ready'] === false && str_contains(implode(' ', $missing['blocking_messages']), 'Paketsignatur'), 'enforce + Manifest ohne Signatur: Installation gesperrt, Grund genannt', T::export($missing));
    $signed = $component(['signatures' => [usSign($keyA, '4.2.9', $sha)]] + $payload, new V($anchors));
    T::same([true, 'ok'], [$signed['ready'], $signed['checks'][0]['status'] ?? ''], 'enforce + gültig signiertes Manifest: freigegeben');
    $noUpdate = $component(['update_available' => false] + $payload, new V($anchors));
    T::same([true, []], [$noUpdate['ready'], $noUpdate['checks']], 'ohne verfügbares Update keine Signaturzeile');

    $systemInfo = (string) file_get_contents(ABSPATH . 'admin/modules/system/SystemInfoModule.php');
    T::check(str_contains($systemInfo, "in_array(\$check['status'] ?? 'ok', ['ok', 'info'], true)"), 'Warnzentrale übergeht „info“ (kein Dauer-Alarm vor dem ersten Release-Schlüssel)');
});

/* ------------------------------------------------------------------ 6. Werkzeug */

T::run('Werkzeug RELEASE/tools/sign-update.php', static function () use ($work, $package, $sha): void {
    if (!is_file(US_TOOL)) {
        if (getenv('CMS_TEST_REQUIRE_RELEASE_TOOLS') === '1') {
            T::check(false, 'Werkzeug RELEASE/tools/sign-update.php vorhanden (CMS_TEST_REQUIRE_RELEASE_TOOLS=1)');
        } else {
            T::info('übersprungen: RELEASE/tools/sign-update.php liegt seit 4.3.4 nur in der Git-Historie (git show 47c15ed05^:RELEASE/tools/sign-update.php)');
        }

        return;
    }
    $keys = $work . '/keys';
    mkdir($keys, 0700);

    [$exit, $out] = usTool(['keygen', '--key-id=tool-test', '--out-dir=' . $keys, '--valid-from=2026-01-01']);
    T::check($exit === 0, 'keygen', $out);
    T::check(is_file($keys . '/tool-test.secret.json') && is_file($keys . '/tool-test.pub.json'), 'privater und öffentlicher Schlüssel geschrieben');
    T::same('0600', substr(sprintf('%o', fileperms($keys . '/tool-test.secret.json')), -4), 'privater Schlüssel nur für den Eigentümer lesbar');
    T::check(str_contains($out, "'key_id' => 'tool-test'") && str_contains($out, "'revoked' => false"), 'Anker-Eintrag für UpdateTrustAnchors wird ausgegeben');
    $secret = (string) file_get_contents($keys . '/tool-test.secret.json');
    $secretValue = (string) (json_decode($secret, true)['secret_key'] ?? '');
    T::check($secretValue !== '' && !str_contains($out, $secretValue), 'privater Schlüssel erscheint nicht in der Ausgabe');

    [$exit] = usTool(['keygen', '--key-id=tool-test', '--out-dir=' . $keys]);
    T::same(2, $exit, 'vorhandene Schlüsseldateien werden nicht überschrieben');
    [$exit, $out] = usTool(['keygen', '--key-id=repo-test', '--out-dir=' . US_ROOT . '/TESTS']);
    T::check($exit === 2 && !is_file(US_ROOT . '/TESTS/repo-test.secret.json'), 'keygen verweigert Ziele im Repository', $out);
    [$exit, $out] = usTool(['sign', '--secret-key=' . $secretValue]);
    T::check($exit === 2 && str_contains($out, 'nie als Argument'), 'privater Schlüssel als Argument wird abgelehnt', $out);

    $manifest = $work . '/update.json';
    file_put_contents($manifest, json_encode(['slug' => '365cms-core', 'type' => 'core', 'version' => '4.2.9', 'checksum_sha256' => $sha], JSON_PRETTY_PRINT));
    [$exit, $out] = usTool(['sign', '--key-id=tool-test', '--secret-key-file=-', '--package=' . $package, '--version=4.2.9', '--type=update', '--manifest=' . $manifest], $secret);
    T::check($exit === 0, 'sign mit Schlüssel von STDIN, Manifest ergänzt', $out);
    $sig = json_decode((string) file_get_contents($package . '.sig'), true);
    T::same(['365cms-core', 'update', '4.2.9', $sha], [$sig['package'] ?? '', $sig['type'] ?? '', $sig['version'] ?? '', $sig['sha256'] ?? ''], '.sig nennt Paket, Typ, Version und Prüfsumme');
    $manifestData = json_decode((string) file_get_contents($manifest), true);
    T::same('tool-test', $manifestData['signatures'][0]['key_id'] ?? '', 'Manifest enthält die Signatur');

    $pub = json_decode((string) file_get_contents($keys . '/tool-test.pub.json'), true);
    $run = usWorker(['file' => $package, 'sha256' => $sha, 'version' => '4.2.9', 'anchors' => [$pub], 'signatures' => V::extractSignatures($manifestData)]);
    T::same([null, true], [$run['result']['rejected'], $run['result']['signature_verified']], 'vom Werkzeug signiertes Paket besteht die Prüfung des Updaters');

    [$exit, $out] = usTool(['verify', '--package=' . $package, '--public-key-file=' . $keys . '/tool-test.pub.json']);
    T::check($exit === 0 && str_contains($out, 'GÜLTIG'), 'verify (.sig) gültig', $out);
    [$exit, $out] = usTool(['verify', '--package=' . $package, '--manifest=' . $manifest, '--public-key-file=' . $keys . '/tool-test.pub.json']);
    T::check($exit === 0 && str_contains($out, 'GÜLTIG'), 'verify (Manifest) gültig', $out);
    [$exit, $out] = usTool(['verify', '--package=' . $package, '--version=4.2.10', '--public-key-file=' . $keys . '/tool-test.pub.json']);
    T::same(1, $exit, 'verify: andere Version ungültig');
    [$exit, $out] = usTool(['verify', '--package=' . $package]);
    T::check($exit === 1 && (UpdateTrustAnchors::ANCHORS !== [] || str_contains($out, 'Vertrauensanker')), 'verify ohne Schlüssel prüft gegen die ausgelieferten Anker (Testschlüssel ist keiner davon)', $out);

    $mismatch = $work . '/mismatch.json';
    file_put_contents($mismatch, json_encode(['version' => '4.2.8', 'checksum_sha256' => $sha]));
    [$exit, $out] = usTool(['sign', '--key-id=tool-test', '--secret-key-file=' . $keys . '/tool-test.secret.json', '--package=' . $package, '--version=4.2.9', '--type=update', '--manifest=' . $mismatch]);
    T::check($exit === 2 && str_contains($out, 'passt nicht'), 'Manifest mit anderer Version wird nicht signiert', $out);
    [$exit, $out] = usTool(['sign', '--key-id=anderer', '--secret-key-file=' . $keys . '/tool-test.secret.json', '--package=' . $package, '--version=4.2.9', '--type=update']);
    T::same(2, $exit, 'Schlüsseldatei einer anderen Kennung wird abgelehnt');
});


/* ------------------------------------------------------------------ 7. Gegenprobe */

T::run('Gegenprobe: jede Mutante lässt die Suite scheitern', static function (): void {
    if (Mutant::active() !== '' || getenv('CMS_TEST_UPDATE_SIGNATURE_MUTANTS') === '0') {
        T::info('Gegenprobe übersprungen (läuft selbst als Mutante oder CMS_TEST_UPDATE_SIGNATURE_MUTANTS=0).');

        return;
    }
    $catalogFile = __DIR__ . '/signature-mutants.php';
    /** @var array<string, list<mixed>> $catalog */
    $catalog = require $catalogFile;
    T::check(count($catalog) >= 10, 'mindestens zehn Mutanten', (string) count($catalog));
    foreach ($catalog as $name => $row) {
        $source = (string) file_get_contents(ABSPATH . $row[0]);
        T::same(1, Mutant::occurrences($source, (string) $row[1]), $name . ': Suchtext genau einmal in ' . $row[0]);
    }

    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $environment = (array) getenv();
    $pending = array_keys($catalog);
    $running = [];
    $verdicts = [];
    while ($pending !== [] || $running !== []) {
        while ($pending !== [] && count($running) < 4) {
            $name = array_shift($pending);
            $process = proc_open(
                [PHP_BINARY, __FILE__],
                [0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
                $pipes,
                null,
                [Mutant::ENV => $name, 'CMS_TEST_MUTANT_CATALOG' => $catalogFile, 'CMS_TEST_UPDATE_SIGNATURE_MUTANTS' => '0'] + $environment
            );
            if (!is_resource($process)) {
                $verdicts[$name] = -1;
                continue;
            }
            fclose($pipes[0]);
            $running[$name] = $process;
        }
        foreach ($running as $name => $process) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                $verdicts[$name] = $status['exitcode'];
                proc_close($process);
                unset($running[$name]);
            }
        }
        usleep(20000);
    }

    foreach ($catalog as $name => $row) {
        T::same(1, $verdicts[$name] ?? null, 'erkannt: ' . $name . ' (' . $row[5] . ')');
    }
});

T::finish();
