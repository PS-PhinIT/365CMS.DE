<?php
/**
 * Offsite-Backups (4.1.0, Bereich 4a): SigV4 gegen die AWS-Testvektoren und das S3-Beispiel „GET Object“,
 * kanonische URI/Query, Path-Style vs. Virtual-Host, Präfix-Prüfung, S3-Client mit Fake-Speicher (PUT, Multipart mit
 * Teilgrößen, ETags, Abschluss-XML und Abbruch, HEAD, ListObjectsV2 mit Seiten, DELETE, XML ohne DOCTYPE),
 * Offsite-Dienst (nur verschlüsselte Backups, Reihenfolge, Status, Nachholen, Aufbewahrung behält das neueste
 * erfolgreiche Backup) und Quelltext-Prüfungen der Einbindung.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/s3-backup/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';

use CMS\Database;
use CMS\Services\Backup\OffsiteBackupService as O;
use CMS\Services\Backup\S3Client;
use CMS\Services\Backup\S3Config;
use CMS\Services\Backup\SigV4Signer as Sig;

T::$verbose = in_array('-v', $argv ?? [], true);

function s3Source(string $relative): string
{
    return (string) file_get_contents(ABSPATH . $relative);
}

/** Fake-S3 im Speicher; zeichnet alle Anfragen auf. */
final class FakeS3
{
    /** @var array<string, string> Pfad → Inhalt */
    public array $objects = [];
    /** @var list<array{method: string, url: string, headers: array<string, string>, size: int}> */
    public array $requests = [];
    /** @var array<string, array<int, string>> */
    public array $uploads = [];
    public int $failPart = 0;
    public int $pageSize = 1000;
    public bool $failDelete = false;

    public function transport(): \Closure
    {
        return function (string $method, string $url, array $headers, ?string $body): array {
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'size' => strlen((string) $body)];
            $parts = parse_url($url);
            $path = rawurldecode((string) ($parts['path'] ?? '/'));
            parse_str((string) ($parts['query'] ?? ''), $query);
            $ok = static fn (string $body = '', array $h = []): array => ['success' => true, 'status' => 200, 'headers' => $h, 'body' => $body];
            $missing = ['success' => false, 'status' => 404, 'headers' => [], 'body' => '<Error><Code>NoSuchKey</Code></Error>'];

            if ($method === 'POST' && array_key_exists('uploads', $query)) {
                $id = 'up' . count($this->uploads);
                $this->uploads[$id] = [];

                return $ok('<InitiateMultipartUploadResult><UploadId>' . $id . '</UploadId></InitiateMultipartUploadResult>');
            }
            if ($method === 'PUT' && isset($query['partNumber'])) {
                if ((int) $query['partNumber'] === $this->failPart) {
                    return ['success' => false, 'status' => 500, 'headers' => [], 'body' => '<Error><Code>InternalError</Code></Error>'];
                }
                $this->uploads[$query['uploadId']][(int) $query['partNumber']] = (string) $body;

                return $ok('', ['etag' => '"etag-' . $query['partNumber'] . '"']);
            }
            if ($method === 'POST' && isset($query['uploadId'])) {
                ksort($this->uploads[$query['uploadId']]);
                $this->objects[$path] = implode('', $this->uploads[$query['uploadId']]);

                return $ok('<CompleteMultipartUploadResult><ETag>"final"</ETag></CompleteMultipartUploadResult>');
            }
            if ($method === 'DELETE' && isset($query['uploadId'])) {
                unset($this->uploads[$query['uploadId']]);

                return $ok();
            }
            if ($method === 'PUT') {
                $this->objects[$path] = (string) $body;

                return $ok('', ['etag' => '"' . md5((string) $body) . '"']);
            }
            if ($method === 'HEAD') {
                return isset($this->objects[$path]) ? $ok('', ['content-length' => (string) strlen($this->objects[$path]), 'etag' => '"x"']) : $missing;
            }
            if ($method === 'DELETE') {
                if ($this->failDelete) {
                    return ['success' => false, 'status' => 403, 'headers' => [], 'body' => ''];
                }
                unset($this->objects[$path]);

                return $ok();
            }
            if ($method === 'GET' && ($query['list-type'] ?? '') === '2') {
                $bucketPath = rtrim($path, '/') . '/';
                $keys = [];
                foreach ($this->objects as $objectPath => $content) {
                    $key = substr($objectPath, strlen($bucketPath));
                    if (str_starts_with($objectPath, $bucketPath) && str_starts_with($key, (string) ($query['prefix'] ?? ''))) {
                        $keys[] = $key;
                    }
                }
                sort($keys);
                $offset = (int) ($query['continuation-token'] ?? 0);
                $page = array_slice($keys, $offset, $this->pageSize);
                $xml = '<ListBucketResult>';
                foreach ($page as $key) {
                    $xml .= '<Contents><Key>' . htmlspecialchars($key, ENT_XML1) . '</Key><Size>' . strlen($this->objects[$bucketPath . $key]) . '</Size><LastModified>' . ($this->modified[$key] ?? '2026-11-15T10:00:00.000Z') . '</LastModified></Contents>';
                }
                $more = $offset + $this->pageSize < count($keys);
                $xml .= '<IsTruncated>' . ($more ? 'true' : 'false') . '</IsTruncated>' . ($more ? '<NextContinuationToken>' . ($offset + $this->pageSize) . '</NextContinuationToken>' : '') . '</ListBucketResult>';

                return $ok($xml);
            }

            return $missing;
        };
    }

    /** @var array<string, string> Schlüssel → LastModified */
    public array $modified = [];
}

function s3Config(array $overrides = []): S3Config
{
    return S3Config::fromArray($overrides + [
        'endpoint' => 's3.example.test', 'region' => 'eu-central-1', 'bucket' => 'backups', 'prefix' => 'site-a',
        'access_key' => 'AKIDEXAMPLE', 'secret_key' => 'secret', 'path_style' => '1', 'part_size_mb' => 5,
    ]);
}

function s3Database(): Database
{
    return new class () extends Database {
        public PDO $sqlite;

        public function __construct()
        {
            $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->sqlite->exec('CREATE TABLE cms_backup_offsite_uploads (id INTEGER PRIMARY KEY AUTOINCREMENT, backup_name TEXT, target TEXT, object_prefix TEXT,
                status TEXT, bytes INTEGER, files INTEGER, attempts INTEGER, last_error TEXT, uploaded_at TEXT, created_at TEXT, updated_at TEXT, UNIQUE (backup_name, target))');
        }

        public function execute(string $sql, array $params = []): \PDOStatement
        {
            $stmt = $this->sqlite->prepare($sql);
            $stmt->execute(array_values($params));

            return $stmt;
        }

        public function get_var(string $query, array $params = []): mixed
        {
            $value = $this->execute($query, $params)->fetchColumn();

            return $value === false ? null : $value;
        }

        public function get_results(string $query, array $params = []): array
        {
            return $this->execute($query, $params)->fetchAll(PDO::FETCH_OBJ);
        }

        public function getPrefix(): string
        {
            return 'cms_';
        }
    };
}

/** Legt ein Backup-Verzeichnis an; $encrypted = Dateien mit CMSENC2-Kopf und Manifest mit encryption. */
function s3MakeBackup(string $root, string $name, bool $encrypted = true, int $bigBytes = 0): void
{
    @mkdir($root . $name, 0700, true);
    $magic = $encrypted ? "CMSENC2\0" : '';
    file_put_contents($root . $name . '/database.sql.gz.enc', $magic . 'db-daten');
    file_put_contents($root . $name . '/files.zip.enc', $magic . ($bigBytes > 0 ? str_repeat('x', $bigBytes) : 'zip-daten'));
    file_put_contents($root . $name . '/manifest.json', json_encode(['type' => 'full'] + ($encrypted ? ['encryption' => ['key_id' => 'k1']] : [])));
}

/**
 * @return array{service: O, fake: FakeS3, db: Database, root: string, settings: \ArrayObject, hooks: \ArrayObject}
 */
function s3Fixture(): array
{
    $root = sys_get_temp_dir() . '/cms-s3-test-' . bin2hex(random_bytes(4)) . '/';
    mkdir($root, 0700, true);
    $fake = new FakeS3();
    $db = s3Database();
    $settings = new \ArrayObject([
        'enabled' => '1', 'endpoint' => 's3.example.test', 'region' => 'eu-central-1', 'bucket' => 'backups', 'prefix' => 'site-a',
        'access_key' => 'AKID', 'secret_key' => 'secret', 'path_style' => '1', 'part_size_mb' => '5', 'keep_last' => '2', 'keep_days' => '0',
    ]);
    $service = new O(
        $db,
        $root,
        static fn (): array => $settings->getArrayCopy(),
        static fn (S3Config $config): S3Client => new S3Client($config, $fake->transport(), static fn (): int => strtotime('2026-11-15 10:00:00')),
        static fn (): int => strtotime('2026-11-15 10:00:00')
    );

    return ['service' => $service, 'fake' => $fake, 'db' => $db, 'root' => $root, 'settings' => $settings];
}

T::run('SigV4: AWS-Testvektoren', static function (): void {
    $ak = 'AKIDEXAMPLE';
    $sk = 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY';
    $sig = static fn (array $headers): string => (string) preg_replace('/.*Signature=/', '', $headers['authorization']);
    $vector = static fn (string $method, string $url, array $headers = [], string $body = ''): string => $sig(
        Sig::sign($method, $url, $headers, hash('sha256', $body), '20150830T123600Z', 'us-east-1', 'service', $ak, $sk, false)
    );
    T::same('5fa00fa31553b73ebf1942676e86291e8372ff2a2260956d9b8aae1d763fbf31', $vector('GET', 'https://example.amazonaws.com/'), 'get-vanilla');
    T::same('b97d918cfa904a5beff61c982a1b6f458b799221646efd99d3219ec94cdf2500', $vector('GET', 'https://example.amazonaws.com/?Param2=value2&Param1=value1'), 'get-vanilla-query-order-key-case');
    T::same('ff11897932ad3f4e8b18135d722051e5ac45fc38421b1da7b9d196a0fe09473a', $vector('POST', 'https://example.amazonaws.com/', ['Content-Type' => 'application/x-www-form-urlencoded'], 'Param1=value1'), 'post-x-www-form-urlencoded');
    T::same('8318018e0b0f223aa2bbf98705b62bb787dc9c0e678f255a891fd03141be5d85', $vector('GET', 'https://example.amazonaws.com/' . rawurlencode('ሴ')), 'get-utf8');
    T::same('652487583200325589f1fba4c7e578f72c47cb61beeca81406b39ddec1366741', $vector('GET', 'https://example.amazonaws.com/example%20space/'), 'get-space');
    $s3 = Sig::sign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', ['Range' => 'bytes=0-9'], Sig::EMPTY_PAYLOAD_HASH, '20130524T000000Z', 'us-east-1', 's3', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY');
    T::same('AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, SignedHeaders=host;range;x-amz-content-sha256;x-amz-date, Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $s3['authorization'], 'S3-Beispiel „GET Object“ aus der AWS-Doku');
    T::same('/backups/site-a/full%20backup/%C3%A4%2B%26.enc', Sig::canonicalUri('/backups/site-a/full backup/ä+&.enc'), 'kanonische URI kodiert je Segment');
    T::same('/a%20b/c', Sig::canonicalUri('/a%20b/c'), 'bereits kodierte Segmente werden nicht doppelt kodiert');
    T::same('a=1&b=&prefix=x%2Fy', Sig::canonicalQuery('prefix=x/y&b&a=1'), 'Query sortiert, leere Werte, „/“ kodiert');
});

T::run('S3Config: Adressen und Prüfung', static function (): void {
    $path = s3Config();
    T::same('https://s3.example.test/backups/site-a/full_backup_x/manifest.json', $path->objectUrl('site-a/full_backup_x/manifest.json'), 'Path-Style');
    $virtual = s3Config(['path_style' => '0']);
    T::same('https://backups.s3.example.test/site-a/a%20b.enc', $virtual->objectUrl('site-a/a b.enc'), 'Virtual-Host mit kodiertem Schlüssel');
    T::same('site-a/', $path->prefix, 'Präfix bekommt abschließenden Schrägstrich');
    T::same('', S3Config::normalizePrefix('../etc'), 'Präfix mit „..“ abgelehnt');
    T::same('', S3Config::normalizePrefix('a b'), 'Präfix mit Leerzeichen abgelehnt');
    T::same('', S3Config::normalizePrefix('a//b'), 'Präfix mit doppeltem Schrägstrich abgelehnt');
    T::same('s3.example.test', S3Config::fromArray(['endpoint' => 'https://S3.Example.test/'])->endpoint, 'Schema und Schrägstrich werden entfernt');
    T::same([], $path->validate(), 'gültige Konfiguration');
    T::check(count(s3Config(['bucket' => 'X_y', 'secret_key' => ''])->validate()) === 2, 'ungültiger Bucket und fehlender Schlüssel');
    T::check(s3Config(['insecure_http' => '1'])->validate() !== [], 'HTTP ohne freigegebenen privaten Host abgelehnt');
    T::same([], s3Config(['insecure_http' => '1', 'allow_private_host' => '1'])->validate(), 'HTTP für freigegebenen privaten Host erlaubt');
    T::same(64, s3Config(['part_size_mb' => 500])->partSizeMb, 'Teilgröße höchstens 64 MB');
});

T::run('S3-Client: PUT, Multipart, Abbruch, HEAD, List, DELETE', static function (): void {
    $fake = new FakeS3();
    $client = new S3Client(s3Config(), $fake->transport(), static fn (): int => strtotime('2026-11-15 10:00:00'));
    $file = tempnam(sys_get_temp_dir(), 's3t');
    file_put_contents($file, 'hallo');
    T::check($client->putObject('site-a/x.txt', $file, 'text/plain')['success'], 'PUT');
    $put = $fake->requests[0];
    T::same(hash('sha256', 'hallo'), $put['headers']['x-amz-content-sha256'], 'PUT signiert die SHA-256 des Inhalts');
    T::check(str_starts_with($put['headers']['authorization'], 'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20261115/eu-central-1/s3/aws4_request'), 'Authorization mit Scope');
    T::same('20261115T100000Z', $put['headers']['x-amz-date'], 'x-amz-date aus der Uhr (UTC)');
    T::check($client->headObject('site-a/x.txt')['exists'] && !$client->headObject('site-a/fehlt')['exists'], 'HEAD');

    $big = tempnam(sys_get_temp_dir(), 's3t');
    file_put_contents($big, str_repeat('a', 5 * 1024 * 1024) . str_repeat('b', 5 * 1024 * 1024) . 'cc');
    $fake->requests = [];
    $multi = $client->uploadFile('site-a/big.enc', $big);
    T::check($multi['success'] && $multi['parts'] === 3, 'über der Teilgröße: Multipart in 3 Teilen');
    $partSizes = array_values(array_map(static fn (array $r): int => $r['size'], array_filter($fake->requests, static fn (array $r): bool => str_contains($r['url'], 'partNumber='))));
    T::same([5242880, 5242880, 2], $partSizes, 'Teile zu 5 MB, Rest im letzten Teil');
    T::same(filesize($big), strlen($fake->objects['/backups/site-a/big.enc']), 'zusammengesetzt wie das Original');
    $complete = array_values(array_filter($fake->requests, static fn (array $r): bool => $r['method'] === 'POST' && str_contains($r['url'], 'uploadId=')));
    T::same(1, count($complete), 'ein Abschluss-Aufruf');

    $fake->failPart = 2;
    $fake->requests = [];
    $failed = $client->uploadFile('site-a/big2.enc', $big);
    T::check(!$failed['success'] && str_contains((string) $failed['error'], 'Teil 2'), 'Fehler in Teil 2 meldet den Teil');
    T::check((bool) array_filter($fake->requests, static fn (array $r): bool => $r['method'] === 'DELETE' && str_contains($r['url'], 'uploadId=')), 'fehlgeschlagener Multipart-Upload wird abgebrochen (abort)');
    T::check(!isset($fake->objects['/backups/site-a/big2.enc']), 'kein halbes Objekt im Speicher');
    $fake->failPart = 0;

    $fake->pageSize = 2;
    $all = $client->listAll('site-a/');
    T::same(['site-a/big.enc', 'site-a/x.txt'], array_column($all['keys'], 'key'), 'ListObjectsV2 über mehrere Seiten');
    T::check($client->deleteObject('site-a/x.txt') && !isset($fake->objects['/backups/site-a/x.txt']), 'DELETE');
    T::same(null, S3Client::parseXml('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><a>&e;</a>'), 'XML mit DOCTYPE/Entitäten wird abgelehnt');
    @unlink($file);
    @unlink($big);
});

T::run('Offsite-Dienst: nur verschlüsselte Backups', static function (): void {
    $f = s3Fixture();
    s3MakeBackup($f['root'], 'full_backup_2026-11-15_10-00-00');
    // Dateiname, der alphabetisch nach manifest.json kommt: Reihenfolge darf nicht vom Sortieren abhängen.
    file_put_contents($f['root'] . 'full_backup_2026-11-15_10-00-00/uploads.zip.enc', "CMSENC2\0uploads");
    $result = $f['service']->uploadBackup('full_backup_2026-11-15_10-00-00');
    T::check(!empty($result['success']) && $result['files'] === 4, 'verschlüsseltes Backup hochgeladen');
    $puts = array_values(array_map(static fn (array $r): string => basename(parse_url($r['url'], PHP_URL_PATH)), array_filter($f['fake']->requests, static fn (array $r): bool => $r['method'] === 'PUT')));
    T::same('manifest.json', end($puts), 'manifest.json zuletzt');
    T::check(isset($f['fake']->objects['/backups/site-a/full_backup_2026-11-15_10-00-00/database.sql.gz.enc']), 'Schlüssel {prefix}{backup}/{datei}');
    T::same('uploaded', (string) $f['db']->get_var('SELECT status FROM cms_backup_offsite_uploads'), 'Status uploaded');

    s3MakeBackup($f['root'], 'full_backup_klartext', false);
    $plain = $f['service']->uploadBackup('full_backup_klartext');
    T::check(empty($plain['success']) && str_contains((string) $plain['error'], 'Verschlüsselung'), 'Klartext-Backup abgelehnt: „Verschlüsselung aktivieren“');
    T::same(O::MAX_ATTEMPTS, (int) $f['db']->get_var("SELECT attempts FROM cms_backup_offsite_uploads WHERE backup_name = 'full_backup_klartext'"), 'Klartext-Backup wird nicht wiederholt');
    T::check(!isset($f['fake']->objects['/backups/site-a/full_backup_klartext/manifest.json']), 'nichts vom Klartext-Backup hochgeladen');

    @mkdir($f['root'] . 'full_backup_halb', 0700);
    file_put_contents($f['root'] . 'full_backup_halb/manifest.json', json_encode(['encryption' => ['key_id' => 'k']]));
    file_put_contents($f['root'] . 'full_backup_halb/files.zip', 'PK-klartext');
    T::check(empty($f['service']->uploadBackup('full_backup_halb')['success']), 'Manifest „verschlüsselt“, Datei aber ohne CMSENC2-Kopf: abgelehnt');
    T::check(empty($f['service']->uploadBackup('../../etc')['success']), 'Pfad-Traversal im Namen abgelehnt');
    T::check(empty($f['service']->uploadBackup('gibt_es_nicht')['success']), 'unbekanntes Backup abgelehnt');
    $f['settings']['secret_key'] = '';
    T::check(str_contains((string) ($f['service']->uploadBackup('full_backup_2026-11-15_10-00-00')['error'] ?? ''), 'unvollständig'), 'unvollständiges Ziel');
});

T::run('Offsite-Dienst: Hook, Nachholen, Fehler', static function (): void {
    $f = s3Fixture();
    s3MakeBackup($f['root'], 'full_backup_a');
    $f['settings']['enabled'] = '0';
    T::check(!empty($f['service']->handleBackupCreated('full_backup_a')['skipped']), 'abgeschaltet: nichts passiert');
    $f['settings']['enabled'] = '1';
    $f['fake']->failPart = 0;
    $broken = new O($f['db'], $f['root'], static fn (): array => $f['settings']->getArrayCopy(),
        static fn (S3Config $config): S3Client => new S3Client($config, static fn (): array => ['success' => false, 'status' => 503, 'headers' => [], 'body' => '']),
        static fn (): int => strtotime('2026-11-15 10:00:00'));
    T::check(empty($broken->handleBackupCreated('full_backup_a')['success']), 'Speicher nicht erreichbar: fehlgeschlagen');
    T::same('failed', (string) $f['db']->get_var('SELECT status FROM cms_backup_offsite_uploads'), 'Status failed');
    T::check(str_contains((string) $f['db']->get_var('SELECT last_error FROM cms_backup_offsite_uploads'), 'HTTP 503'), 'Fehlergrund ohne Zugangsdaten gespeichert');
    T::check(!str_contains((string) $f['db']->get_var('SELECT last_error FROM cms_backup_offsite_uploads'), 'secret'), 'geheimer Schlüssel nicht im Fehler');
    T::same(['retried' => 1, 'uploaded' => 1], $f['service']->retryPending(), 'Cron holt den Upload nach');
    T::same('uploaded', (string) $f['db']->get_var('SELECT status FROM cms_backup_offsite_uploads'), 'danach uploaded');
    $f['db']->execute("UPDATE cms_backup_offsite_uploads SET status = 'failed', attempts = 3");
    T::same(['retried' => 0, 'uploaded' => 0], $f['service']->retryPending(), 'nach 3 Versuchen kein weiterer Versuch');
    // FUN-410-26: Backup ohne Statuszeile (entstanden, als das Ziel unvollständig konfiguriert war) wird nachgeholt.
    s3MakeBackup($f['root'], 'full_backup_b');
    T::same(['retried' => 1, 'uploaded' => 1], $f['service']->retryPending(), 'Backup ohne Statuszeile wird nachgeholt');
    T::same('uploaded', (string) $f['db']->get_var("SELECT status FROM cms_backup_offsite_uploads WHERE backup_name = 'full_backup_b'"), 'und als uploaded geführt');
    // Audit 4.3 CLI-09: Der Rollback-Snapshot einer Wiederherstellung (Manifest-Feld rollback_for) wird nicht nachgeholt.
    s3MakeBackup($f['root'], 'full_backup_c');
    file_put_contents($f['root'] . 'full_backup_c/manifest.json', json_encode(['type' => 'full', 'encryption' => ['key_id' => 'k1'], 'rollback_for' => 'full_backup_a']));
    $retry = $f['service']->retryPending();
    T::same(0, (int) $f['db']->get_var("SELECT COUNT(*) FROM cms_backup_offsite_uploads WHERE backup_name = 'full_backup_c'"), 'Rollback-Snapshot einer Wiederherstellung wird nicht nachgeholt (keine Statuszeile)');
    T::same(['retried' => 0, 'uploaded' => 0], $retry, 'Rollback-Snapshot: kein Upload beim Nachholen');
});

T::run('Aufbewahrung', static function (): void {
    $now = strtotime('2026-11-15 10:00:00');
    $backups = ['b1' => $now - 5 * 86400, 'b2' => $now - 3 * 86400, 'b3' => $now - 86400, 'b4' => $now];
    T::same(['b2', 'b1'], O::retentionVictims($backups, 2, 0, $now, ''), 'letzte 2 behalten');
    T::same(['b1'], O::retentionVictims($backups, 0, 4, $now, ''), 'älter als 4 Tage löschen');
    T::same(['b1'], O::retentionVictims($backups, 3, 4, $now, ''), 'beide Grenzen: b1 ist zu alt und zu viel');
    T::same(['b3', 'b2', 'b1'], O::retentionVictims($backups, 1, 0, $now, 'b4'), 'neuestes bleibt');
    T::same(['b2', 'b1'], O::retentionVictims($backups, 1, 0, $now, 'b3'), 'geschütztes (zuletzt erfolgreich hochgeladenes) Backup wird nie gelöscht');
    T::same([], O::retentionVictims($backups, 0, 0, $now, ''), 'ohne Grenzen nichts');

    $f = s3Fixture();
    foreach (['full_backup_1', 'full_backup_2', 'full_backup_3'] as $index => $name) {
        s3MakeBackup($f['root'], $name);
        $f['service']->uploadBackup($name);
        foreach (['database.sql.gz.enc', 'files.zip.enc', 'manifest.json'] as $file) {
            $f['fake']->modified['site-a/' . $name . '/' . $file] = '2026-11-1' . ($index + 1) . 'T10:00:00.000Z';
        }
    }
    foreach ([1, 2, 3] as $index) {
        $f['db']->execute('UPDATE cms_backup_offsite_uploads SET uploaded_at = ? WHERE backup_name = ?', ['2026-11-1' . $index . ' 10:00:00', 'full_backup_' . $index]);
    }
    // SEC-410-07: fremde Objekte unter demselben Präfix (sehen aus wie ein Backup-Name) bleiben unangetastet.
    $f['fake']->objects['/backups/site-a/fremde-daten/report.pdf'] = 'x';
    $f['fake']->modified['site-a/fremde-daten/report.pdf'] = '2020-01-01T00:00:00.000Z';
    $retention = $f['service']->applyRetention();
    T::same(['full_backup_1'], $retention['deleted'], 'letzte 2 Backups bleiben offsite');
    T::check(isset($f['fake']->objects['/backups/site-a/fremde-daten/report.pdf']), 'SEC-410-07: nur selbst hochgeladene Backups werden gelöscht, fremde Objekte bleiben');
    T::check(!isset($f['fake']->objects['/backups/site-a/full_backup_1/manifest.json']) && isset($f['fake']->objects['/backups/site-a/full_backup_3/manifest.json']), 'alle Objekte des ältesten Backups gelöscht');
    T::same('deleted', (string) $f['db']->get_var("SELECT status FROM cms_backup_offsite_uploads WHERE backup_name = 'full_backup_1'"), 'Status deleted');
    // Backup 2 ist das zuletzt erfolgreich hochgeladene; beide verbliebenen sind älter als 1 Tag.
    $f['settings']['keep_last'] = '1';
    $f['settings']['keep_days'] = '1';
    $f['db']->execute("UPDATE cms_backup_offsite_uploads SET uploaded_at = '2026-11-20 00:00:00' WHERE backup_name = 'full_backup_2'");
    $second = $f['service']->applyRetention();
    T::same(['full_backup_3'], $second['deleted'], 'zuletzt erfolgreich hochgeladenes Backup bleibt, obwohl es zu alt ist');
    T::check(isset($f['fake']->objects['/backups/site-a/full_backup_2/manifest.json']), 'Objekte des geschützten Backups vorhanden');

    // TMP-AP06-3: Ein älteres Backup, das der Cron nach dem neuesten nachholt, hat die jüngste Änderungszeit beim Ziel.
    T::same(mktime(2, 0, 0, 12, 15, 2026), O::nameTimestamp('full_backup_2026-12-15_02-00-00'), 'Zeit aus dem Backup-Namen (Ortszeit)');
    T::same(null, O::nameTimestamp('full_backup_2026-13-15_02-00-00'), 'ungültiges Datum im Namen: keine Zeit');
    T::same(null, O::nameTimestamp('full_backup_x'), 'Name ohne Zeit: keine Zeit');
    $g = s3Fixture();
    $g['settings']['keep_last'] = '1';
    foreach (['full_backup_2026-12-15_02-00-00' => '2026-12-15T01:00:01.000Z', 'full_backup_2026-12-11_02-00-00' => '2026-12-15T01:05:00.000Z'] as $name => $modified) {
        s3MakeBackup($g['root'], $name);
        $g['service']->uploadBackup($name);
        foreach (['database.sql.gz.enc', 'files.zip.enc', 'manifest.json'] as $file) {
            $g['fake']->modified['site-a/' . $name . '/' . $file] = $modified;
        }
    }
    $g['db']->execute("UPDATE cms_backup_offsite_uploads SET uploaded_at = '2026-12-15 02:05:00' WHERE backup_name = 'full_backup_2026-12-11_02-00-00'");
    $late = $g['service']->applyRetention();
    T::same([], $late['deleted'], 'neuestes Backup bleibt, obwohl ein älteres später hochgeladen wurde (das nachgeholte ist geschützt)');
    T::check(isset($g['fake']->objects['/backups/site-a/full_backup_2026-12-15_02-00-00/manifest.json']), 'Objekte des neuesten Backups vorhanden');
});

T::run('Verbindungstest', static function (): void {
    $f = s3Fixture();
    T::check(!empty($f['service']->testConnection()['success']), 'schreibt, liest und löscht ein Testobjekt');
    T::same([], array_keys($f['fake']->objects), 'Testobjekt ist wieder weg');
    $f['fake']->failDelete = true;
    $result = $f['service']->testConnection();
    T::check(empty($result['success']) && str_contains((string) $result['error'], 'Löschrecht'), 'fehlendes Löschrecht wird gemeldet');
});

T::run('AP-20 / 20.5: Zeitlimit des Standard-Transports richtet sich nach der Nutzlast', static function (): void {
    // Kindprozess mit aufzeichnendem CMS\Http\Client: so läuft der echte Standard-Transport des S3Client, ohne Netz.
    $abspath = var_export(ABSPATH, true);
    $script = <<<PHP
        <?php
        declare(strict_types=1);
        namespace CMS\Http {
            final class Client
            {
                public static array \$timeouts = [];
                private static ?self \$instance = null;
                public static function getInstance(): self { return self::\$instance ??= new self(); }
                private function record(string \$method, array \$options): array
                {
                    self::\$timeouts[] = \$method . ':' . (int) (\$options['timeout'] ?? 0);
                    return ['success' => false, 'status' => 0, 'headers' => [], 'body' => '', 'error' => 'Labor: keine Verbindung'];
                }
                public function get(string \$url, array \$options = []): array { return \$this->record('GET', \$options); }
                public function head(string \$url, array \$options = []): array { return \$this->record('HEAD', \$options); }
                public function delete(string \$url, array \$options = []): array { return \$this->record('DELETE', \$options); }
                public function put(string \$url, string \$body, array \$options = []): array { return \$this->record('PUT', \$options); }
                public function post(string \$url, string \$body, array \$options = []): array { return \$this->record('POST', \$options); }
            }
        }
        namespace {
            define('ABSPATH', {$abspath});
            spl_autoload_register(static function (string \$class): void {
                \$file = ABSPATH . 'core/' . str_replace('\\\\', '/', substr(\$class, 4)) . '.php';
                if (str_starts_with(\$class, 'CMS\\\\') && is_file(\$file)) { require \$file; }
            });
            \$config = CMS\Services\Backup\S3Config::fromArray(['endpoint' => 's3.example.com', 'bucket' => 'b', 'access_key' => 'AK', 'secret_key' => 'SK', 'path_style' => '1']);
            \$client = new CMS\Services\Backup\S3Client(\$config);
            \$file = tempnam(sys_get_temp_dir(), 'cms-s3t-');
            file_put_contents(\$file, 'Verbindungstest');
            \$client->putObject('a.txt', \$file, 'text/plain');
            \$client->headObject('a.txt');
            \$client->deleteObject('a.txt');
            \$client->createMultipartUpload('b.bin', 'application/octet-stream');
            \$client->uploadPart('b.bin', 'u1', 1, str_repeat('x', 1024 * 1024));
            \$client->uploadPart('b.bin', 'u1', 2, str_repeat('x', 32 * 1024 * 1024));
            @unlink(\$file);
            echo json_encode(CMS\Http\Client::\$timeouts);
        }
        PHP;
    $file = tempnam(sys_get_temp_dir(), 'cms-s3-timeout-');
    if ($file === false || !function_exists('proc_open')) {
        T::info('Kein Kindprozess möglich: Prüfung übersprungen');

        return;
    }
    file_put_contents($file, $script);
    $process = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    @unlink($file);
    $seen = json_decode($output, true);
    T::check(is_array($seen), 'Kindprozess lieferte die Zeitlimits', mb_substr($output . $errors, 0, 300));
    $seen = is_array($seen) ? $seen : [];
    $limit = static function (string $method) use ($seen): array {
        return array_values(array_map(static fn (string $entry): int => (int) explode(':', $entry)[1], array_filter($seen, static fn (string $entry): bool => str_starts_with($entry, $method . ':'))));
    };
    $put = $limit('PUT');
    T::same(30, $put[0] ?? null, 'kleiner PUT (Verbindungstest): 30 s statt 300 s');
    T::same([30], array_values(array_unique($limit('HEAD'))), 'HEAD: 30 s');
    T::same([30], array_values(array_unique($limit('DELETE'))), 'DELETE: 30 s');
    T::same([30], array_values(array_unique($limit('POST'))), 'Multipart-Beginn (POST ohne Nutzlast): 30 s');
    T::check(in_array(46, $put, true), 'Teil mit 1 MB: 46 s (30 s plus 1 s je 64 KB)', implode(', ', $put));
    T::check(in_array(S3Client::TIMEOUT_MAX, $put, true) && max($put ?: [0]) === 300, 'Teil mit 32 MB: weiterhin 300 s', implode(', ', $put));
});

/**
 * Echtes S3-kompatibles Ziel (Audit 4.2.0, AP-06.7 und AP-18.4): läuft nur, wenn CMS_TEST_S3_ENDPOINT, CMS_TEST_S3_BUCKET,
 * CMS_TEST_S3_ACCESS_KEY und CMS_TEST_S3_SECRET_KEY gesetzt sind (z. B. MinIO). Optional: CMS_TEST_S3_REGION,
 * CMS_TEST_S3_PRIVATE=1 (Host im eigenen Netz freigeben), CMS_TEST_S3_HTTP=1 (ohne TLS), CMS_TEST_S3_VIRTUAL_HOST=1
 * (Virtual-Host-Adressierung zusätzlich prüfen), CMS_TEST_S3_NODELETE_ACCESS_KEY/_SECRET_KEY (Konto ohne Löschrecht).
 * Für ein Ziel mit eigener CA: php -d curl.cainfo=<ca.crt>. Alle Objekte liegen unter einem eigenen Präfix und werden
 * am Ende gelöscht. Es laufen der echte Standard-Transport (CMS\Http\Client) und die echte SigV4-Signatur.
 *
 * @return array<string, string>|null
 */
function s3RealTarget(): ?array
{
    $env = static fn (string $name): string => trim((string) getenv($name));
    if ($env('CMS_TEST_S3_ENDPOINT') === '' || $env('CMS_TEST_S3_BUCKET') === '' || $env('CMS_TEST_S3_ACCESS_KEY') === '' || $env('CMS_TEST_S3_SECRET_KEY') === '') {
        return null;
    }

    return [
        'enabled' => '1', 'endpoint' => $env('CMS_TEST_S3_ENDPOINT'), 'region' => $env('CMS_TEST_S3_REGION') ?: 'us-east-1',
        'bucket' => $env('CMS_TEST_S3_BUCKET'), 'access_key' => $env('CMS_TEST_S3_ACCESS_KEY'), 'secret_key' => $env('CMS_TEST_S3_SECRET_KEY'),
        'path_style' => '1', 'part_size_mb' => '5', 'allow_private_host' => $env('CMS_TEST_S3_PRIVATE') === '1' ? '1' : '0',
        'insecure_http' => $env('CMS_TEST_S3_HTTP') === '1' ? '1' : '0', 'keep_last' => '0', 'keep_days' => '0',
        'prefix' => 'cms-test-' . getmypid() . '-' . bin2hex(random_bytes(3)),
    ];
}

/**
 * Signierte Anfrage an das echte Ziel für Prüfungen, die der Client nicht anbietet (GET eines Objekts, offene Multipart-Uploads).
 *
 * @return array{success: bool, status: int, body: string}
 */
function s3RealRequest(S3Config $config, string $method, string $url): array
{
    $signed = Sig::sign($method, $url, [], Sig::EMPTY_PAYLOAD_HASH, gmdate('Ymd\THis\Z'), $config->region, 's3', $config->accessKey, $config->secretKey);
    $headers = [];
    foreach ($signed as $name => $value) {
        if ($name !== 'host') {
            $headers[] = $name . ': ' . $value;
        }
    }
    $options = ['headers' => $headers, 'timeout' => 60, 'maxBytes' => 64 * 1024 * 1024];
    if ($config->allowPrivateHost) {
        $options['allowedPrivateHosts'] = [$config->hostname()];
    }
    $result = $method === 'DELETE' ? \CMS\Http\Client::getInstance()->delete($url, $options) : \CMS\Http\Client::getInstance()->get($url, $options);

    return ['success' => !empty($result['success']), 'status' => (int) ($result['status'] ?? 0), 'body' => (string) ($result['body'] ?? '')];
}

T::run('AP-06.7 / AP-18.4: echtes S3-kompatibles Ziel (Standard-Transport, SigV4, Multipart, Liste, Aufbewahrung, Fehler)', static function (): void {
    $target = s3RealTarget();
    if ($target === null) {
        T::info('übersprungen: CMS_TEST_S3_ENDPOINT/_BUCKET/_ACCESS_KEY/_SECRET_KEY nicht gesetzt');

        return;
    }
    $config = S3Config::fromArray($target);
    T::same([], $config->validate(), 'Konfiguration des echten Ziels gültig');
    $client = new S3Client($config);
    $prefix = $config->prefix;
    $root = sys_get_temp_dir() . '/cms-s3-real-' . bin2hex(random_bytes(4)) . '/';
    mkdir($root, 0700, true);
    $db = s3Database();
    $settings = new \ArrayObject($target);
    $service = static fn (?S3Config $override = null): O => new O(
        $db,
        $root,
        static fn (): array => $settings->getArrayCopy(),
        static fn (S3Config $c): S3Client => new S3Client($override ?? $c)
    );
    $cleanup = static function () use ($client, $prefix): void {
        $listing = $client->listAll($prefix, 20);
        foreach ($listing['keys'] as $object) {
            $client->deleteObject($object['key']);
        }
    };

    try {
        // Verbindungstest: schreiben, lesen, löschen; danach liegt nichts mehr unter dem Präfix.
        $test = $service()->testConnection();
        T::check(!empty($test['success']), 'Verbindungstest gegen das echte Ziel', (string) json_encode($test, JSON_UNESCAPED_UNICODE));
        T::same([], $client->listAll($prefix)['keys'], 'Testobjekt des Verbindungstests wieder entfernt');

        // Signatur: falscher geheimer Schlüssel, unbekannter Zugangsschlüssel, Uhr außerhalb des Fensters, unbekannter Bucket.
        $file = tempnam(sys_get_temp_dir(), 's3r');
        file_put_contents($file, 'signiert');
        $wrongSecret = (new S3Client(S3Config::fromArray(['secret_key' => 'falsch-' . $target['secret_key']] + $target)))->putObject($prefix . 'x.txt', $file);
        T::check(empty($wrongSecret['success']) && str_contains((string) $wrongSecret['error'], 'SignatureDoesNotMatch'), 'falscher geheimer Schlüssel: SignatureDoesNotMatch', (string) ($wrongSecret['error'] ?? ''));
        T::check(!str_contains((string) $wrongSecret['error'], $target['secret_key']), 'Fehlertext ohne geheimen Schlüssel');
        $wrongKey = (new S3Client(S3Config::fromArray(['access_key' => 'UNBEKANNT' . bin2hex(random_bytes(4))] + $target)))->putObject($prefix . 'x.txt', $file);
        T::check(empty($wrongKey['success']) && str_contains((string) $wrongKey['error'], 'InvalidAccessKeyId'), 'unbekannter Zugangsschlüssel: InvalidAccessKeyId', (string) ($wrongKey['error'] ?? ''));
        $skewed = (new S3Client($config, null, static fn (): int => time() - 3600))->putObject($prefix . 'x.txt', $file);
        T::check(empty($skewed['success']) && str_contains((string) $skewed['error'], 'RequestTimeTooSkewed'), 'Uhr eine Stunde zurück: RequestTimeTooSkewed', (string) ($skewed['error'] ?? ''));
        $noBucket = (new S3Client(S3Config::fromArray(['bucket' => 'cms-fehlt-' . bin2hex(random_bytes(3))] + $target)))->putObject($prefix . 'x.txt', $file);
        T::check(empty($noBucket['success']) && preg_match('/NoSuchBucket|AccessDenied/', (string) $noBucket['error']) === 1, 'unbekannter Bucket: NoSuchBucket bzw. AccessDenied (Konto nur für den eigenen Bucket)', (string) ($noBucket['error'] ?? ''));
        T::same([], $client->listAll($prefix)['keys'], 'keine Anfrage mit falscher Signatur hat ein Objekt angelegt');
        $refused = (new S3Client(S3Config::fromArray(['endpoint' => '127.0.0.1:1', 'allow_private_host' => '1'] + $target)))->putObject($prefix . 'x.txt', $file);
        T::same('Speicher nicht erreichbar.', $refused['error'] ?? null, 'Verbindung verweigert: allgemeine Meldung');
        @unlink($file);

        // Upload über den Offsite-Dienst: kleines Objekt per PUT, 12 MB als Multipart (Teilgröße 5 MB), Manifest zuletzt.
        s3MakeBackup($root, 'full_backup_2026-12-12_02-00-00', true, 12 * 1024 * 1024);
        $upload = $service()->uploadBackup('full_backup_2026-12-12_02-00-00');
        T::check(!empty($upload['success']) && $upload['files'] === 3, 'verschlüsseltes Backup mit Multipart-Datei hochgeladen', (string) json_encode($upload, JSON_UNESCAPED_UNICODE));
        $listing = $client->listAll($prefix . 'full_backup_2026-12-12_02-00-00/');
        $sizes = array_column($listing['keys'], 'size', 'key');
        T::same(filesize($root . 'full_backup_2026-12-12_02-00-00/files.zip.enc'), $sizes[$prefix . 'full_backup_2026-12-12_02-00-00/files.zip.enc'] ?? null, 'Multipart-Objekt hat die Größe der lokalen Datei');
        foreach (['database.sql.gz.enc', 'files.zip.enc', 'manifest.json'] as $name) {
            $get = s3RealRequest($config, 'GET', $config->objectUrl($prefix . 'full_backup_2026-12-12_02-00-00/' . $name));
            T::check($get['success'] && hash('sha256', $get['body']) === hash_file('sha256', $root . 'full_backup_2026-12-12_02-00-00/' . $name), $name . ': vom Ziel geladen byte-gleich');
        }
        T::same('uploaded', (string) $db->get_var("SELECT status FROM cms_backup_offsite_uploads WHERE backup_name = 'full_backup_2026-12-12_02-00-00'"), 'Status uploaded');
        s3MakeBackup($root, 'full_backup_klartext', false);
        T::check(empty($service()->uploadBackup('full_backup_klartext')['success']) && $client->listAll($prefix . 'full_backup_klartext/')['keys'] === [], 'Klartext-Backup: nichts beim Ziel');

        // Abgebrochener Multipart-Upload: Teil 2 wird nach dem Signieren verändert, der Speicher lehnt ihn ab (Prüfsumme);
        // nach drei Versuchen bricht der Client ab, beim Ziel bleibt kein offener Upload und kein Objekt.
        $default = (new \ReflectionProperty(S3Client::class, 'transport'))->getValue($client);
        $tampering = new S3Client($config, static function (string $method, string $url, array $headers, ?string $body) use ($default): array {
            if (str_contains($url, 'partNumber=2&') && $body !== null) {
                $body[0] = $body[0] === 'x' ? 'y' : 'x';
            }

            return $default($method, $url, $headers, $body);
        });
        $big = tempnam(sys_get_temp_dir(), 's3r');
        file_put_contents($big, str_repeat('a', 5 * 1024 * 1024) . str_repeat('b', 5 * 1024 * 1024) . 'cc');
        $failed = $tampering->multipartUpload($prefix . 'abgebrochen.bin', $big, 'application/octet-stream', 5 * 1024 * 1024);
        T::check(empty($failed['success']) && str_contains((string) $failed['error'], 'Teil 2'), 'veränderter Teil 2 wird vom Ziel abgelehnt');
        $open = s3RealRequest($config, 'GET', $config->objectUrl('', 'uploads=&prefix=' . rawurlencode($prefix)));
        T::check($open['success'] && !str_contains($open['body'], '<UploadId>'), 'kein offener Multipart-Upload beim Ziel (abort)', mb_substr($open['body'], 0, 300));
        T::same(false, $client->headObject($prefix . 'abgebrochen.bin')['exists'], 'kein halbes Objekt');
        @unlink($big);

        // Auflisten über mehrere Seiten (ListObjectsV2 liefert höchstens 1000 Schlüssel je Seite).
        $one = tempnam(sys_get_temp_dir(), 's3r');
        file_put_contents($one, '1');
        $put = 0;
        for ($i = 0; $i < 1003; $i++) {
            $put += !empty($client->putObject($prefix . 'seiten/' . sprintf('%04d', $i) . '.txt', $one, 'text/plain')['success']) ? 1 : 0;
        }
        @unlink($one);
        $pages = $client->listAll($prefix . 'seiten/');
        T::check($put === 1003 && $pages['success'] && count($pages['keys']) === 1003, 'ListObjectsV2 über zwei Seiten: 1003 Schlüssel', $put . ' / ' . count($pages['keys']));
        T::same(1003, count(array_unique(array_column($pages['keys'], 'key'))), 'keine Doppelten zwischen den Seiten');
        foreach ($pages['keys'] as $object) {
            $client->deleteObject($object['key']);
        }

        // Aufbewahrung gegen das echte Ziel: letzte 2, fremdes Objekt unter dem Präfix bleibt, Status deleted.
        foreach (['full_backup_2026-12-13_02-00-00', 'full_backup_2026-12-14_02-00-00'] as $name) {
            sleep(1);
            s3MakeBackup($root, $name);
            T::check(!empty($service()->uploadBackup($name)['success']), $name . ' hochgeladen');
        }
        $foreign = tempnam(sys_get_temp_dir(), 's3r');
        file_put_contents($foreign, 'fremd');
        $client->putObject($prefix . 'fremde-daten/report.pdf', $foreign);
        @unlink($foreign);
        $settings['keep_last'] = '2';

        // Konto ohne Löschrecht: Verbindungstest meldet es, Aufbewahrung löscht nichts und markiert nichts als gelöscht.
        $noDeleteKey = trim((string) getenv('CMS_TEST_S3_NODELETE_ACCESS_KEY'));
        $noDeleteSecret = trim((string) getenv('CMS_TEST_S3_NODELETE_SECRET_KEY'));
        if ($noDeleteKey !== '' && $noDeleteSecret !== '') {
            $limited = S3Config::fromArray(['access_key' => $noDeleteKey, 'secret_key' => $noDeleteSecret] + $settings->getArrayCopy());
            $check = $service($limited)->testConnection();
            T::check(empty($check['success']) && str_contains((string) ($check['error'] ?? ''), 'Löschrecht'), 'Konto ohne Löschrecht: Verbindungstest meldet fehlendes Löschrecht', (string) json_encode($check, JSON_UNESCAPED_UNICODE));
            $before = array_column($client->listAll($prefix)['keys'], 'key');
            $limitedRetention = $service($limited)->applyRetention();
            T::same([], $limitedRetention['deleted'] ?? null, 'ohne Löschrecht: nichts als gelöscht gemeldet');
            T::same($before, array_column($client->listAll($prefix)['keys'], 'key'), 'ohne Löschrecht: Objekte beim Ziel unverändert');
            T::same('uploaded', (string) $db->get_var("SELECT status FROM cms_backup_offsite_uploads WHERE backup_name = 'full_backup_2026-12-12_02-00-00'"), 'ohne Löschrecht: Status bleibt uploaded');
        } else {
            T::info('Konto ohne Löschrecht nicht angegeben (CMS_TEST_S3_NODELETE_ACCESS_KEY/_SECRET_KEY)');
        }

        $retention = $service()->applyRetention();
        T::same(['full_backup_2026-12-12_02-00-00'], $retention['deleted'] ?? null, 'letzte 2 bleiben, das älteste wird beim Ziel gelöscht');
        T::same([], $client->listAll($prefix . 'full_backup_2026-12-12_02-00-00/')['keys'], 'alle Objekte des ältesten Backups entfernt (auch das Multipart-Objekt)');
        T::check($client->headObject($prefix . 'fremde-daten/report.pdf')['exists'], 'fremdes Objekt unter dem Präfix bleibt');
        T::same('deleted', (string) $db->get_var("SELECT status FROM cms_backup_offsite_uploads WHERE backup_name = 'full_backup_2026-12-12_02-00-00'"), 'Status deleted');

        // Nachgeholter Upload eines älteren Backups (täglicher Cron nach dem neuen Backup): Maßgeblich ist die Zeit im
        // Backup-Namen, nicht der Zeitpunkt des Hochladens. Das neueste Backup darf nicht gelöscht werden.
        foreach (['full_backup_2026-12-15_02-00-00', 'full_backup_2026-12-11_02-00-00'] as $name) {
            sleep(1);
            s3MakeBackup($root, $name);
            T::check(!empty($service()->uploadBackup($name)['success']), $name . ' hochgeladen (in dieser Reihenfolge)');
        }
        $settings['keep_last'] = '1';
        $late = $service()->applyRetention();
        T::check($client->headObject($prefix . 'full_backup_2026-12-15_02-00-00/manifest.json')['exists'], 'neuestes Backup bleibt offsite, obwohl ein älteres später hochgeladen wurde', (string) json_encode($late));
        T::same(['full_backup_2026-12-14_02-00-00', 'full_backup_2026-12-13_02-00-00'], $late['deleted'] ?? null, 'Aufbewahrung ordnet nach der Zeit im Backup-Namen; das zuletzt hochgeladene bleibt geschützt');

        // Virtual-Host-Adressierung (bucket.endpoint) mit demselben Ziel; braucht einen Hostnamen als Endpunkt,
        // weil „bucket.127.0.0.1“ kein gültiger Name ist (lokal z. B. localhost mit MINIO_DOMAIN=localhost).
        $vhEndpointHost = (string) parse_url('https://' . $target['endpoint'], PHP_URL_HOST);
        if (trim((string) getenv('CMS_TEST_S3_VIRTUAL_HOST')) === '1' && filter_var($vhEndpointHost, FILTER_VALIDATE_IP) !== false) {
            T::info('Virtual-Host-Adressierung übersprungen: Endpunkt ist eine IP-Adresse');
        } elseif (trim((string) getenv('CMS_TEST_S3_VIRTUAL_HOST')) === '1') {
            $virtual = S3Config::fromArray(['path_style' => '0'] + $target);
            $vfile = tempnam(sys_get_temp_dir(), 's3r');
            file_put_contents($vfile, 'virtual-host');
            $vclient = new S3Client($virtual);
            T::check(!empty($vclient->putObject($prefix . 'virtual.txt', $vfile, 'text/plain')['success']) && $vclient->headObject($prefix . 'virtual.txt')['exists'], 'Virtual-Host-Adressierung: PUT und HEAD', $virtual->objectUrl($prefix . 'virtual.txt'));
            T::check(in_array($prefix . 'virtual.txt', array_column($vclient->listAll($prefix)['keys'], 'key'), true) && $vclient->deleteObject($prefix . 'virtual.txt'), 'Virtual-Host-Adressierung: Liste und DELETE');
            @unlink($vfile);
        }
    } finally {
        $cleanup();
        T::same([], $client->listAll($prefix)['keys'], 'Präfix des Testlaufs beim Ziel leer');
    }
});

T::run('Einbindung (Quelltext)', static function (): void {
    $backup = s3Source('core/Services/BackupService.php');
    T::same(1, substr_count($backup, "\$this->notifyBackupCreated(\$backupName, 'full');"), 'cms_backup_created nach vollem Backup (mit Typ, 4.3.0)');
    T::same(1, substr_count($backup, "\$this->notifyBackupCreated(\$backupName, 'database');"), 'cms_backup_created nach Datenbank-Backup (mit Typ, 4.3.0)');
    T::check(str_contains(s3Source('core/Services/FeatureHooks/Registry.php'), 'BackupOffsiteHooks::class'), 'Hooks registriert');
    $hooks = s3Source('core/Services/FeatureHooks/BackupOffsiteHooks.php');
    T::check(str_contains($hooks, "'cms_backup_created'") && str_contains($hooks, "'cms_cron_daily'"), 'nach Backup und täglich');
    T::check(str_contains(s3Source('core/Services/Backup/OffsiteBackupService.php'), "->set(self::SETTINGS_GROUP, 'secret_key', \$secret, true)"), 'geheimer Schlüssel verschlüsselt gespeichert');
    $client = s3Source('core/Services/Backup/S3Client.php');
    T::check(str_contains($client, '\\CMS\\Http\\Client::getInstance()') && str_contains($client, "'allowedPrivateHosts'"), 'Anfragen über Http\\Client, privater Host nur gezielt freigegeben');
    $http = s3Source('core/Http/Client.php');
    T::check(str_contains($http, 'public function head(') && str_contains($http, 'public function delete(') && str_contains($http, 'CURLOPT_NOBODY'), 'Http\\Client: head() und delete()');
    T::check(str_contains(s3Source('admin/modules/users/RolesModule.php'), "'backups.offsite'"), 'Recht backups.offsite');
    $page = s3Source('admin/backup-settings.php');
    T::check(str_contains($page, "hasCapability('backups.offsite')"), 'Offsite-Aktionen verlangen backups.offsite');
    $view = s3Source('admin/views/system/backup-settings.php');
    T::same(substr_count($view, '<form method="post"'), substr_count($view, 'name="csrf_token"'), 'jedes POST-Formular trägt ein CSRF-Token');
    T::check(!preg_match('/<script|\son[a-z]+=/i', $view), 'keine Inline-Skripte (CSP)');
    T::check(preg_match('/name="secret_key"[^>]*value=/', $view) !== 1, 'geheimer Schlüssel wird nie ins Formular geschrieben');
    T::check(str_contains(s3Source('core/Services/AdminMenu/CoreCatalog.php'), "'route' => '/admin/backup-settings'"), 'Menüpunkt Backup-Einstellungen');
});

T::finish();
