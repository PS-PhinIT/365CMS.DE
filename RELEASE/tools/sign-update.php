<?php
/**
 * Signiert und prüft 365CMS-Release-Pakete (42X-06, Version 4.2.9): Ed25519 über libsodium.
 *
 *   php RELEASE/tools/sign-update.php keygen --key-id=<id> --out-dir=<verzeichnis außerhalb des Repositorys>
 *            [--valid-from=JJJJ-MM-TT] [--valid-until=JJJJ-MM-TT]
 *   php RELEASE/tools/sign-update.php sign --key-id=<id> --secret-key-file=<datei|-> --package=<zip> --version=<x.y.z>
 *            --type=update|full [--package-name=365cms-core] [--manifest=<update.json>]
 *   php RELEASE/tools/sign-update.php verify --package=<zip> [--sig=<zip.sig> | --manifest=<update.json>]
 *            [--public-key=<Base64> | --public-key-file=<datei.pub>] [--version=<x.y.z>] [--type=update|full]
 *
 * Der private Schlüssel wird nur aus einer Datei oder von STDIN (`--secret-key-file=-`) gelesen, nie aus einem
 * Argument (Argumente stehen in Prozesslisten und in der Shell-Historie). `keygen` schreibt nicht in das Repository.
 * Die signierte Nachricht baut `CMS\Services\Security\UpdateSignatureVerifier::canonicalMessage()` – dieselbe Funktion,
 * mit der der Updater prüft. Ohne `--public-key*` prüft `verify` gegen die im Code ausgelieferten Anker.
 *
 * Exit-Codes: 0 in Ordnung, 1 Prüfung fehlgeschlagen, 2 Aufruf- oder Dateifehler.
 * Ablauf (Schlüsselerzeugung, Ablage, Rotation, Widerruf): DOC/core/SECURITY.md §8a.
 */

declare(strict_types=1);

use CMS\Services\Security\UpdateSignatureVerifier;
use CMS\Services\Security\UpdateTrustAnchors;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const SIGN_SECRET_SCHEME = '365cms-update-secret-key-v1';
const SIGN_PUBLIC_SCHEME = '365cms-update-public-key-v1';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
require_once ABSPATH . 'core/Services/Security/UpdateTrustAnchors.php';
require_once ABSPATH . 'core/Services/Security/UpdateSignatureVerifier.php';

/** Abbruch mit Meldung auf STDERR. */
function signFail(string $message, int $code = 2): never
{
    fwrite(STDERR, 'Fehler: ' . $message . PHP_EOL);
    exit($code);
}

/** @return array<string, string> */
function signOptions(array $argv): array
{
    $options = [];
    foreach (array_slice($argv, 2) as $argument) {
        if (preg_match('/^--([a-z-]+)=(.*)$/s', (string) $argument, $match) !== 1) {
            signFail('Unbekanntes Argument: ' . $argument . ' (erwartet --name=wert).');
        }
        // Ein privater Schlüssel gehört nie in die Kommandozeile.
        if (in_array($match[1], ['secret-key', 'private-key', 'secret', 'key'], true)) {
            signFail('Den privaten Schlüssel nie als Argument übergeben. --secret-key-file=<datei> oder --secret-key-file=- (STDIN) verwenden.');
        }
        $options[$match[1]] = $match[2];
    }

    return $options;
}

/** @param array<string, string> $options */
function signRequire(array $options, string $name): string
{
    $value = trim($options[$name] ?? '');
    if ($value === '') {
        signFail('--' . $name . ' fehlt.');
    }

    return $value;
}

/** @return array<string, mixed> */
function signReadJson(string $file, string $label): array
{
    $content = $file === '-' ? stream_get_contents(STDIN) : (is_file($file) ? file_get_contents($file) : false);
    if (!is_string($content) || trim($content) === '') {
        signFail($label . ' ist nicht lesbar: ' . $file);
    }
    $data = json_decode($content, true);
    if (!is_array($data)) {
        signFail($label . ' ist kein gültiges JSON: ' . $file);
    }

    return $data;
}

/** Schreibt eine JSON-Datei mit zwei Leerzeichen Einrückung (Format der Manifeste). */
function signWriteJson(string $file, array $data, int $mode = 0644): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) {
        signFail('JSON konnte nicht erzeugt werden.');
    }
    $json = (string) preg_replace_callback('/^( +)/m', static fn (array $m): string => str_repeat(' ', intdiv(strlen($m[1]), 2)), $json);
    $temporary = $file . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($temporary, $json . "\n", LOCK_EX) === false || !chmod($temporary, $mode) || !rename($temporary, $file)) {
        @unlink($temporary);
        signFail('Datei konnte nicht geschrieben werden: ' . $file);
    }
}

function signPathInsideRepository(string $directory): bool
{
    $repository = realpath(dirname(__DIR__, 2));
    $target = realpath($directory);

    return $repository !== false && $target !== false
        && ($target === $repository || str_starts_with($target . DIRECTORY_SEPARATOR, $repository . DIRECTORY_SEPARATOR));
}

/** @param array<string, string> $options */
function signKeygen(array $options): int
{
    $keyId = strtolower(signRequire($options, 'key-id'));
    $outDir = signRequire($options, 'out-dir');
    if (!is_dir($outDir)) {
        signFail('--out-dir existiert nicht: ' . $outDir);
    }
    if (signPathInsideRepository($outDir)) {
        signFail('--out-dir liegt im Repository. Private Schlüssel nie im Repository erzeugen (Gefahr eines Commits).');
    }

    $keyPair = sodium_crypto_sign_keypair();
    $publicKey = base64_encode(sodium_crypto_sign_publickey($keyPair));
    $anchor = ['key_id' => $keyId, 'public_key' => $publicKey];
    foreach (['valid-from' => 'valid_from', 'valid-until' => 'valid_until'] as $option => $field) {
        if (trim($options[$option] ?? '') !== '') {
            $anchor[$field] = trim($options[$option]);
        }
    }
    $normalized = UpdateTrustAnchors::normalize($anchor, 'code');
    if ($normalized['problem'] !== '') {
        sodium_memzero($keyPair);
        signFail($normalized['problem']);
    }

    $base = rtrim($outDir, '/\\') . DIRECTORY_SEPARATOR . $keyId;
    if (file_exists($base . '.secret.json') || file_exists($base . '.pub.json')) {
        sodium_memzero($keyPair);
        signFail('Schlüsseldateien existieren bereits: ' . $base . '.*.json');
    }

    $previousUmask = umask(0077);
    $secretKey = base64_encode(sodium_crypto_sign_secretkey($keyPair));
    sodium_memzero($keyPair);
    signWriteJson($base . '.secret.json', ['scheme' => SIGN_SECRET_SCHEME, 'key_id' => $keyId, 'secret_key' => $secretKey], 0600);
    sodium_memzero($secretKey);
    umask($previousUmask);
    signWriteJson($base . '.pub.json', ['scheme' => SIGN_PUBLIC_SCHEME] + $anchor);

    $snippet = "[\n";
    foreach ($anchor + ['revoked' => false] as $field => $value) {
        $snippet .= '    ' . var_export($field, true) . ' => ' . var_export($value, true) . ",\n";
    }
    $snippet .= ']';
    fwrite(STDOUT, 'Privater Schlüssel: ' . $base . '.secret.json (offline aufbewahren, nie ins Repository)' . PHP_EOL);
    fwrite(STDOUT, 'Öffentlicher Schlüssel: ' . $base . '.pub.json' . PHP_EOL);
    fwrite(STDOUT, 'Eintrag für CMS/core/Services/Security/UpdateTrustAnchors::ANCHORS:' . PHP_EOL . $snippet . ',' . PHP_EOL);

    return 0;
}

/**
 * Prüft Paketname, Typ und Version und liefert die Nachricht.
 *
 * @param array<string, string> $options
 * @return array{package: string, type: string, version: string, sha256: string, message: string}
 */
function signPackageMessage(string $packageFile, string $packageName, string $type, string $version): array
{
    if (!is_file($packageFile)) {
        signFail('Paket fehlt: ' . $packageFile);
    }
    $sha256 = (string) hash_file('sha256', $packageFile);
    try {
        $message = UpdateSignatureVerifier::canonicalMessage($packageName, $type, $version, $sha256);
    } catch (\InvalidArgumentException $e) {
        signFail($e->getMessage());
    }

    return ['package' => $packageName, 'type' => $type, 'version' => $version, 'sha256' => $sha256, 'message' => $message];
}

/**
 * Ergänzt oder ersetzt die Signatur eines Schlüssels in einer Liste.
 *
 * @param mixed $existing
 * @return list<array{scheme: string, key_id: string, signature: string}>
 */
function signMergeSignatures(mixed $existing, string $keyId, string $signature): array
{
    $list = [];
    foreach (is_array($existing) ? $existing : [] as $entry) {
        if (is_array($entry) && (string) ($entry['key_id'] ?? '') !== $keyId) {
            $list[] = $entry;
        }
    }
    $list[] = ['scheme' => UpdateSignatureVerifier::SCHEME, 'key_id' => $keyId, 'signature' => $signature];

    return array_slice($list, -UpdateSignatureVerifier::MAX_SIGNATURES);
}

/** @param array<string, string> $options */
function signSign(array $options): int
{
    $keyId = strtolower(signRequire($options, 'key-id'));
    $secret = signReadJson(signRequire($options, 'secret-key-file'), 'Datei mit privatem Schlüssel');
    if (($secret['scheme'] ?? '') !== SIGN_SECRET_SCHEME || strtolower((string) ($secret['key_id'] ?? '')) !== $keyId) {
        signFail('Die Schlüsseldatei gehört nicht zu --key-id=' . $keyId . '.');
    }
    $secretKey = base64_decode((string) ($secret['secret_key'] ?? ''), true);
    unset($secret);
    if (!is_string($secretKey) || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        signFail('Privater Schlüssel hat ein ungültiges Format.');
    }

    $packageFile = signRequire($options, 'package');
    $data = signPackageMessage(
        $packageFile,
        trim($options['package-name'] ?? UpdateSignatureVerifier::CORE_PACKAGE),
        signRequire($options, 'type'),
        signRequire($options, 'version')
    );

    $signature = base64_encode(sodium_crypto_sign_detached($data['message'], $secretKey));
    $publicKey = sodium_crypto_sign_publickey_from_secretkey($secretKey);
    sodium_memzero($secretKey);
    // Gegenprobe mit dem öffentlichen Teil: nur eine prüfbare Signatur verlässt das Werkzeug.
    if (!sodium_crypto_sign_verify_detached((string) base64_decode($signature, true), $data['message'], $publicKey)) {
        signFail('Gegenprobe der Signatur fehlgeschlagen.', 1);
    }

    $sigFile = $packageFile . '.sig';
    $sigData = is_file($sigFile) ? signReadJson($sigFile, 'Signaturdatei') : [];
    $sameSubject = ($sigData['package'] ?? null) === $data['package'] && ($sigData['type'] ?? null) === $data['type']
        && ($sigData['version'] ?? null) === $data['version'] && ($sigData['sha256'] ?? null) === $data['sha256'];
    signWriteJson($sigFile, [
        'scheme' => UpdateSignatureVerifier::SCHEME,
        'package' => $data['package'],
        'type' => $data['type'],
        'version' => $data['version'],
        'sha256' => $data['sha256'],
        'signatures' => signMergeSignatures($sameSubject ? ($sigData['signatures'] ?? []) : [], $keyId, $signature),
    ]);
    fwrite(STDOUT, 'Signaturdatei: ' . $sigFile . PHP_EOL);

    $manifestFile = trim($options['manifest'] ?? '');
    if ($manifestFile !== '') {
        if ($data['type'] !== UpdateSignatureVerifier::TYPE_UPDATE) {
            signFail('--manifest gilt nur für das Update-Paket (--type=update).');
        }
        $manifest = signReadJson($manifestFile, 'Manifest');
        $manifestHash = strtolower((string) ($manifest['checksum_sha256'] ?? $manifest['sha256'] ?? ''));
        if ((string) ($manifest['version'] ?? '') !== $data['version'] || $manifestHash !== $data['sha256']) {
            signFail('Manifest passt nicht zum Paket (version bzw. checksum_sha256 abweichend).');
        }
        $manifest['signatures'] = signMergeSignatures($manifest['signatures'] ?? [], $keyId, $signature);
        signWriteJson($manifestFile, $manifest);
        fwrite(STDOUT, 'Manifest ergänzt: ' . $manifestFile . PHP_EOL);
    }

    fwrite(STDOUT, json_encode(['scheme' => UpdateSignatureVerifier::SCHEME, 'key_id' => $keyId, 'signature' => $signature], JSON_UNESCAPED_SLASHES) . PHP_EOL);

    return 0;
}

/** @param array<string, string> $options */
function signVerify(array $options): int
{
    $packageFile = signRequire($options, 'package');
    $manifestFile = trim($options['manifest'] ?? '');
    $source = $manifestFile !== ''
        ? signReadJson($manifestFile, 'Manifest')
        : signReadJson(trim($options['sig'] ?? '') !== '' ? trim($options['sig']) : $packageFile . '.sig', 'Signaturdatei');

    $version = trim($options['version'] ?? (string) ($source['version'] ?? ''));
    $type = trim($options['type'] ?? (string) ($source['type'] ?? ($manifestFile !== '' ? UpdateSignatureVerifier::TYPE_UPDATE : '')));
    if ($manifestFile !== '' && $type === 'core') {
        $type = UpdateSignatureVerifier::TYPE_UPDATE; // Feld `type` des Core-Manifests bezeichnet die Komponente
    }
    $packageName = trim($options['package-name'] ?? (string) ($source['package'] ?? ($source['slug'] ?? UpdateSignatureVerifier::CORE_PACKAGE)));
    $data = signPackageMessage($packageFile, $packageName, $type, $version);

    $declared = strtolower((string) ($source['sha256'] ?? $source['checksum_sha256'] ?? ''));
    if ($declared !== '' && !hash_equals($declared, $data['sha256'])) {
        fwrite(STDOUT, 'UNGÜLTIG: Die Prüfsumme des Pakets weicht von der Angabe in der Signatur- bzw. Manifestdatei ab.' . PHP_EOL);

        return 1;
    }

    if (trim($options['public-key-file'] ?? '') !== '') {
        $anchors = UpdateTrustAnchors::merge([signReadJson(trim($options['public-key-file']), 'Datei mit öffentlichem Schlüssel')], []);
    } elseif (trim($options['public-key'] ?? '') !== '') {
        $keyId = strtolower(trim($options['key-id'] ?? ''));
        if ($keyId === '') {
            $first = UpdateSignatureVerifier::extractSignatures($source)[0] ?? [];
            $keyId = (string) ($first['key_id'] ?? '');
        }
        $anchors = UpdateTrustAnchors::merge([['key_id' => $keyId, 'public_key' => trim($options['public-key'])]], []);
    } else {
        $anchors = UpdateTrustAnchors::load();
    }

    $result = (new UpdateSignatureVerifier($anchors, UpdateSignatureVerifier::MODE_ENFORCE))
        ->verify($data['package'], $data['type'], $data['version'], $data['sha256'], UpdateSignatureVerifier::extractSignatures($source));

    $subject = $data['package'] . ' ' . $data['type'] . ' ' . $data['version'] . ' (SHA-256 ' . $data['sha256'] . ')';
    if ($result['status'] === UpdateSignatureVerifier::STATUS_VALID) {
        fwrite(STDOUT, 'GÜLTIG: ' . $subject . ', Schlüssel ' . $result['key_id'] . PHP_EOL);

        return 0;
    }

    fwrite(STDOUT, 'UNGÜLTIG: ' . $subject . ': ' . $result['message'] . ($result['key_id'] !== '' ? ' (' . $result['key_id'] . ')' : '') . PHP_EOL);

    return 1;
}

if (!function_exists('sodium_crypto_sign_detached')) {
    signFail('Die PHP-Erweiterung sodium fehlt.');
}

$command = (string) ($argv[1] ?? 'help');
$options = signOptions($argv);

exit(match ($command) {
    'keygen' => signKeygen($options),
    'sign' => signSign($options),
    'verify' => signVerify($options),
    default => (static function (): int {
        $lines = array_slice(file(__FILE__) ?: [], 2, 16);
        fwrite(STDOUT, implode('', array_map(static fn (string $line): string => preg_replace('/^ \* ?/', '', $line) ?? $line, $lines)));

        return $GLOBALS['command'] === 'help' ? 0 : 2;
    })(),
});
