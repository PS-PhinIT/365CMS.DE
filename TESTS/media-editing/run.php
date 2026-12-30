<?php
/**
 * Mediathek 4.4.1: Fokuspunkt, Zuschnitt, Upload in Teilstücken, Datei ersetzen, Alternativtext-Vorschläge.
 *
 * Ohne Datenbank: `MediaPresentation`, `MediaOutputRewriter`, `ChunkedUploadService` (eigener Temp-Ordner), `ImageProcessor::crop()`,
 * Nachrichtenformate der KI-Anbieter und die Bereinigung ihrer Antworten.
 * Mit Datenbank (`TESTS/lib/LiveSite.php`): alle Abläufe über HTTP einschließlich Rechten, Ausgabe auf der Website und Aufräumen.
 *
 * Aufruf: php TESTS/media-editing/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
T::$verbose = in_array('-v', $argv ?? [], true);

$tmp = sys_get_temp_dir() . '/cms-media-editing-' . bin2hex(random_bytes(4));
mkdir($tmp . '/private', 0777, true);
$root = dirname(__DIR__, 2) . '/CMS/';
define('ABSPATH', $root);
define('CMS_PRIVATE_PATH', $tmp . '/private');
define('SITE_URL', 'https://cms.example.test');
define('UPLOAD_URL', 'https://cms.example.test/uploads');
if (!class_exists('CMS\\Hooks')) {
    eval('namespace CMS; final class Hooks {
        public static function applyFilters(string $tag, $value, ...$args): mixed { return $value; }
        public static function doAction(string $tag, ...$args): void {}
    }');
}
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'CMS\\')) {
        $file = $root . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
register_shutdown_function(static function () use ($tmp): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($tmp);
});

use CMS\Http\MediaOutputRewriter;
use CMS\Services\AI\AiService;
use CMS\Services\EditorJsRenderer;
use CMS\Services\Media\ChunkedUploadService;
use CMS\Services\Media\ImageProcessor;
use CMS\Services\Media\LocalUploadSource;
use CMS\Services\Media\MediaPresentation;
use CMS\WP_Error;

/** Zweifarbiges Bild: links `$left`, rechts `$right`. */
$picture = static function (int $width, int $height, array $left, array $right, string $format = 'jpeg'): string {
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, ...$left));
    imagefilledrectangle($image, intdiv($width, 2), 0, $width - 1, $height - 1, imagecolorallocate($image, ...$right));
    ob_start();
    $format === 'png' ? imagepng($image) : imagejpeg($image, null, 92);

    return (string) ob_get_clean();
};
/** Grobe Farbe eines Bildpunkts: „r“, „g“ oder „b“. */
$colour = static function (string $file, float $x, float $y): string {
    $image = imagecreatefromstring((string) file_get_contents($file));
    $rgb = imagecolorsforindex($image, imagecolorat($image, (int) (imagesx($image) * $x), (int) (imagesy($image) * $y)));
    $channels = ['r' => $rgb['red'], 'g' => $rgb['green'], 'b' => $rgb['blue']];
    arsort($channels);

    return (string) array_key_first($channels);
};

T::run('Fokuspunkt: Prüfung und Auszug aus den Dateiangaben', static function (): void {
    T::same(['x' => 30, 'y' => 100], MediaPresentation::normalizeFocus(['x' => '30.4', 'y' => 400]), 'gerundet und begrenzt');
    T::same([], MediaPresentation::normalizeFocus(['x' => 50, 'y' => 50]), 'Mitte wird nicht gespeichert');
    foreach ([null, 'x', [], ['x' => 1], ['x' => [], 'y' => 2], ['x' => '1;color:red', 'y' => 2]] as $bad) {
        T::same([], MediaPresentation::normalizeFocus($bad), 'verworfen: ' . json_encode($bad));
    }
    $now = 1_800_000_000;
    $json = json_encode(['files' => [
        'a.jpg' => ['focus' => ['x' => 10, 'y' => 20]],
        'b.jpg' => ['replaced_at' => $now - 86400],
        'alt.jpg' => ['replaced_at' => $now - 61 * 86400],
        'c.jpg' => ['category' => 'x'],
    ]]);
    T::same(['a.jpg' => ['f' => '10% 20%'], 'b.jpg' => ['v' => $now - 86400]], MediaPresentation::extract((string) $json, $now), 'nur Dateien mit Angaben, alte Ersetzungen entfallen');
    T::same(['x' => 0, 'y' => 60], MediaPresentation::focusAfterCrop(['x' => 50, 'y' => 50], ['x' => 50.0, 'y' => 20.0, 'w' => 50.0, 'h' => 50.0]), 'Zuschnitt: dieselbe Bildstelle');
});

T::run('Ausgabe: Fokuspunkt und Fassungsnummer', static function (): void {
    $data = ['bild.jpg' => ['f' => '30% 20%', 'v' => 17], 'ü b.png' => ['f' => '1% 2%'], 'doc.pdf' => ['v' => 5]];
    $lookup = static function (string $path) use ($data): array {
        $path = (string) preg_replace('/-(?:small|large)(?=\.)/', '', $path);

        return $data[$path] ?? $data[(string) preg_replace('/\.webp$/', '.jpg', $path)] ?? [];
    };
    $run = static fn (string $html): string => MediaOutputRewriter::rewrite($html, UPLOAD_URL, SITE_URL, $lookup);
    T::same('<img style="--cms-focus:30% 20%" src="/uploads/bild.jpg?v=17" alt="a > b">', $run('<img src="/uploads/bild.jpg" alt="a > b">'), 'img');
    T::same('<source srcset="/uploads/bild-small.webp?v=17 300w, https://cms.example.test/uploads/bild.webp?v=17 900w">', $run('<source srcset="/uploads/bild-small.webp 300w, https://cms.example.test/uploads/bild.webp 900w">'), 'srcset mit erzeugten Fassungen');
    T::same('<img src=\'/uploads/%C3%BC%20b.png\' class="x" style="--cms-focus:1% 2%;color:red">', $run('<img src=\'/uploads/%C3%BC%20b.png\' class="x" style="color:red">'), 'vorhandenes style ergänzt, kodierter Name');
    T::same('<a href="//cms.example.test/uploads/doc.pdf?v=5">x</a>', $run('<a href="//cms.example.test/uploads/doc.pdf">x</a>'), 'Links auf Dateien');
    T::same('<img style="--cms-focus:30% 20%" src="https://cms.example.test/media-file?path=bild.jpg&amp;disposition=inline&amp;v=17">', $run('<img src="https://cms.example.test/media-file?path=bild.jpg&amp;disposition=inline">'), 'geschützte Auslieferung');
    T::same('<img alt="a style=\'b" src="/uploads/bild.jpg?v=17" title="c\'d">', str_replace(' style="--cms-focus:30% 20%"', '', $run('<img alt="a style=\'b" src="/uploads/bild.jpg" title="c\'d">')), 'Text in anderen Attributen bleibt');
    T::same('<img style="--cms-focus:30% 20%" alt="x src=\'/uploads/bild.jpg\'"src="/uploads/bild.jpg?v=17">', $run('<img alt="x src=\'/uploads/bild.jpg\'"src="/uploads/bild.jpg">'), 'Adresse im Alternativtext bleibt');
    foreach ([
        '<img src="https://fremd.example/uploads/bild.jpg">',
        '<img src="/uploads/bild.jpg?w=3">',
        '<img src="/uploads/andere.jpg">',
        '<p title="/uploads/bild.jpg">/uploads/bild.jpg</p>',
        '<script>var a = \'<img src="/uploads/bild.jpg">\';</script>',
        '<textarea><img src="/uploads/bild.jpg"></textarea>',
        '<template><img src="/uploads/bild.jpg"></template>',
    ] as $unchanged) {
        if (str_contains($unchanged, '?w=3')) {
            T::check(!str_contains($run($unchanged), 'v=17'), 'eigene Abfrage bleibt: ' . $run($unchanged));
            continue;
        }
        T::same($unchanged, $run($unchanged), 'unverändert');
    }
    $evil = MediaOutputRewriter::rewrite('<img src="/uploads/bild.jpg">', UPLOAD_URL, SITE_URL, static fn (): array => ['f' => '1%;} body{x']);
    T::same('<img src="/uploads/bild.jpg">', $evil, 'ungültiger Fokuswert landet nie in der Seite');
    $long = str_repeat('<p>text <img src="/uploads/bild.jpg" alt="x"></p>', 4000);
    $start = microtime(true);
    T::same(4000, substr_count($run($long), '?v=17'), '4000 Bilder');
    T::check(microtime(true) - $start < 1.5, 'zügig (' . round((microtime(true) - $start) * 1000) . ' ms)');
});

T::run('Teilstücke: Ablauf, Fortsetzen und Grenzen', static function () use ($tmp): void {
    $service = new ChunkedUploadService();
    $data = random_bytes(200_000);
    $chunk = static function (string $bytes) use ($tmp): string {
        file_put_contents($tmp . '/chunk', $bytes);
        clearstatcache();

        return $tmp . '/chunk';
    };
    $code = static fn (mixed $result): string => $result instanceof WP_Error ? $result->get_error_code() : 'ok';
    $file = ['name' => 'film.mp4', 'size' => 200_000, 'target' => 'video', 'fingerprint' => 'abc'];
    $upload = $service->start(1, $file);
    T::check(is_array($upload) && $upload['offset'] === 0 && preg_match('/^[a-f0-9]{32}$/', $upload['id']) === 1, 'Start');
    $id = $upload['id'];
    T::same(80_000, $service->append(1, $id, 0, $chunk(substr($data, 0, 80_000)), hash('sha256', substr($data, 0, 80_000)))['offset'], 'erstes Teilstück');
    $again = $service->append(1, $id, 0, $chunk(substr($data, 0, 80_000)));
    T::same(['chunk_offset', 80_000], [$code($again), $again->get_error_data()['offset']], 'doppelt gesendet: Server nennt seinen Stand');
    T::same('chunk_hash', $code($service->append(1, $id, 80_000, $chunk('kaputt'), hash('sha256', 'heil'))), 'beschädigtes Teilstück abgelehnt');
    T::same('chunk_unknown', $code($service->append(2, $id, 80_000, $chunk('x'))), 'fremdes Konto');
    T::same('chunk_unknown', $code($service->append(1, '../../' . $id, 80_000, $chunk('x'))), 'Pfad statt Kennung');
    T::same('chunk_incomplete', $code($service->finish(1, $id)), 'Abschluss vor dem Ende');
    T::same([$id, 80_000], array_values(array_slice((array) $service->start(1, $file), 0, 2)), 'dieselbe Datei setzt fort');
    T::check(((array) $service->start(1, ['target' => 'anders'] + $file))['id'] !== $id, 'anderes Ziel: neuer Upload');
    T::same('chunk_overflow', $code($service->append(1, $id, 80_000, $chunk(str_repeat('x', 120_001)))), 'mehr Daten als angekündigt');
    T::same(true, $service->append(1, $id, 80_000, $chunk(substr($data, 80_000)))['complete'], 'letztes Teilstück');
    T::same('chunk_unknown', $code($service->finish(1, $id, 'replace')), 'anderer Zweck');
    $finished = $service->finish(1, $id);
    T::same([hash('sha256', $data), 'video', 'film.mp4'], [hash_file('sha256', $finished['file']['tmp_name']), $finished['target'], $finished['file']['name']], 'Datei vollständig und unverändert');
    T::same('chunk_unknown', $code($service->finish(1, $id)), 'zweiter Abschluss findet nichts');
    T::check(LocalUploadSource::isTrusted($finished['file']['tmp_name']), 'als Quelle angemeldet');
    T::check(LocalUploadSource::move($finished['file']['tmp_name'], $tmp . '/ziel') && !is_file($finished['file']['tmp_name']), 'verschoben');
    T::check(!LocalUploadSource::isTrusted($tmp . '/ziel') && !LocalUploadSource::trust($tmp . '/ziel'), 'Dateien außerhalb des privaten Speichers werden nie angemeldet');
    symlink('/etc/passwd', $service->directory() . 'link.tmp');
    T::check(!LocalUploadSource::trust($service->directory() . 'link.tmp'), 'Verknüpfungen nicht');
    unlink($service->directory() . 'link.tmp');

    T::same('chunk_quota', $code($service->start(3, ['size' => 1000, 'name' => 'a.jpg', 'target' => ''], 5, 999)), 'Kontingent');
    $service->start(3, ['size' => 600, 'name' => 'a.jpg', 'target' => ''], 5, 1000);
    T::same('chunk_quota', $code($service->start(3, ['size' => 600, 'name' => 'b.jpg', 'target' => ''], 5, 1000)), 'offene Uploads zählen zum Kontingent');
    $service->start(3, ['size' => 1, 'name' => 'c.jpg', 'target' => ''], 2);
    T::same('chunk_too_many', $code($service->start(3, ['size' => 1, 'name' => 'd.jpg', 'target' => ''], 2)), 'Grenze offener Uploads');
    foreach (glob($service->directory() . '*.part') as $part) {
        touch($part, time() - 1000);
    }
    $service->start(3, ['size' => 2, 'name' => 'e.jpg', 'target' => ''], 2);
    T::same('ok', $code($service->start(3, ['size' => 1, 'name' => 'd.jpg', 'target' => ''], 2)), 'unterbrochene Uploads weichen neuen');
    T::same('chunk_too_many', $code($service->start(3, ['size' => 1, 'name' => 'f.jpg', 'target' => ''], 2)), 'laufende bleiben');
    $gone = $service->start(5, ['size' => 9, 'name' => 'g.jpg', 'target' => '']);
    $service->abort(5, $gone['id']);
    T::check($code($service->append(5, $gone['id'], 0, $chunk('x'))) === 'chunk_unknown' && !is_file($service->directory() . $gone['id'] . '.part'), 'Teilstück nach Abbruch legt nichts an');
    foreach ([['size' => 0], ['size' => -5], ['name' => ''], ['name' => str_repeat('x', 300)]] as $bad) {
        T::same('chunk_invalid', $code($service->start(4, $bad + ['size' => 5, 'name' => 'x.jpg', 'target' => ''])), 'ungültige Angaben ' . json_encode(array_keys($bad)));
    }
    T::same(0, $service->cleanupExpired(), 'frische Uploads bleiben');
    T::check($service->cleanupExpired(time() + 86500) >= 6 && glob($service->directory() . '*.{part,json,tmp}', GLOB_BRACE) === [], 'nach 24 Stunden aufgeräumt');
    T::same([2 * 1048576, 8 * 1048576, 1048576 - 65536, 8 * 1048576], [
        ChunkedUploadService::chunkSize('2M', '8M'), ChunkedUploadService::chunkSize('1G', '1G'),
        ChunkedUploadService::chunkSize('64M', '1M'), ChunkedUploadService::chunkSize('0', '0'),
    ], 'Teilstückgröße nach den PHP-Grenzen');
});

T::run('Zuschnitt und verkleinerte Fassung', static function () use ($tmp, $picture, $colour): void {
    file_put_contents($tmp . '/a.jpg', $picture(400, 200, [220, 0, 0], [0, 0, 220]));
    $processor = new ImageProcessor();
    T::same([200, 100], $processor->crop($tmp . '/a.jpg', $tmp . '/b.jpg', ['x' => 50.0, 'y' => 25.0, 'w' => 50.0, 'h' => 50.0]), 'Maße');
    T::same([200, 100, 'b', 'b'], [...array_slice((array) getimagesize($tmp . '/b.jpg'), 0, 2), $colour($tmp . '/b.jpg', 0.05, 0.5), $colour($tmp . '/b.jpg', 0.95, 0.5)], 'rechte Hälfte');
    foreach (['crop_full' => [0, 0, 100, 100], 'crop_too_small' => [0, 0, 1, 1], 'invalid_crop' => [NAN, 0, 10, 10]] as $code => $area) {
        $result = $processor->crop($tmp . '/a.jpg', $tmp . '/c.jpg', array_combine(['x', 'y', 'w', 'h'], array_map(floatval(...), $area)));
        T::same([$code, false], [$result instanceof WP_Error ? $result->get_error_code() : 'ok', is_file($tmp . '/c.jpg')], $code);
    }
    $image = imagecreatetruecolor(60, 60);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    imagepng($image, $tmp . '/t.png');
    $processor->crop($tmp . '/t.png', $tmp . '/t2.png', ['x' => 0.0, 'y' => 0.0, 'w' => 50.0, 'h' => 50.0]);
    T::same(127, imagecolorat(imagecreatefrompng($tmp . '/t2.png'), 5, 5) >> 24, 'Transparenz bleibt');
    file_put_contents($tmp . '/gross.jpg', $picture(3000, 1500, [220, 0, 0], [0, 0, 220]));
    T::same([1024, 512], array_slice((array) getimagesizefromstring((string) $processor->jpegPreview($tmp . '/gross.jpg')), 0, 2), 'verkleinert auf 1024 Pixel');
});

T::run('Alternativtext: Antworten und Nachrichtenformate', static function (): void {
    foreach ([
        ['„Ein roter Bus.“', 'Ein roter Bus.'],
        ["Alt-Text: \"Ein   Bus\nim Regen\"", 'Ein Bus im Regen'],
        ['<think>hm</think> Ein <script>alert(1)</script>Bus', 'Ein alert(1)Bus'],
        ['<think>nie fertig', ''],
    ] as [$answer, $expected]) {
        T::same($expected, AiService::cleanAltText($answer), json_encode($answer) ?: '');
    }
    T::check(mb_strlen(AiService::cleanAltText(str_repeat('Wort ', 100))) <= 250, 'gekürzt');
    $messages = [['role' => 'system', 'content' => 'S'], ['role' => 'user', 'content' => 'U', 'images' => [['mime' => 'image/jpeg', 'data' => 'QUJD']]]];
    $converted = \Closure::bind(static fn (): array => self::openAiMessages($messages), null, \CMS\Services\AI\Providers\AbstractPromptingAiProvider::class)();
    T::same([$messages[0], ['role' => 'user', 'content' => [
        ['type' => 'text', 'text' => 'U'],
        ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,QUJD']],
    ]]], $converted, 'OpenAI-Format, Textnachrichten unverändert');
});

if (!LiveSite::configured()) {
    T::info('HTTP-Teil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('mediaedit');
$uploads = $site->dir . '/uploads/';
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$page = $site->request('/admin/media', $jar);
preg_match('~id="mediaEditConfig">(.*?)</script>~s', $page['body'], $m);
$config = json_decode($m[1] ?? '', true) ?: [];
$token = (string) ($config['uploadToken'] ?? '');
/** Anfrage an `/api/upload` mit fortlaufendem Token. */
$api = static function (array $post, ?string $session = null) use ($site, $jar, &$token): array {
    $response = $site->request('/api/upload', $session ?? $jar, $post + ['csrf_token' => $token]);
    $data = json_decode($response['body'], true) ?: ['roh' => substr($response['body'], 0, 300)];
    $token = (string) ($data['new_token'] ?? $token);

    return ['status' => $response['status']] + $data;
};
$edit = static function (array $post, ?string $session = null) use ($site, $jar, $config): array {
    $response = $site->request('/admin/media-edit-api', $session ?? $jar, $post + ['csrf_token' => (string) ($config['token'] ?? '')]);

    return ['status' => $response['status']] + (json_decode($response['body'], true) ?: ['roh' => substr($response['body'], 0, 300)]);
};
$temp = static function (string $bytes, string $name = 'chunk') use ($tmp): \CURLFile {
    $file = $tmp . '/' . bin2hex(random_bytes(4));
    file_put_contents($file, $bytes);

    return new \CURLFile($file, '', $name);
};
/** Datei in Teilstücken bis vor den Abschluss übertragen; Kennung. */
$transfer = static function (string $bytes, string $name, string $path, array $extra = []) use ($api, $temp): string {
    $started = $api(['chunk_action' => 'start', 'name' => $name, 'size' => (string) strlen($bytes), 'path' => $path] + $extra);
    for ($offset = 0; $offset < strlen($bytes); $offset += 700_000) {
        $part = substr($bytes, $offset, 700_000);
        $api(['chunk_action' => 'append', 'upload_id' => (string) ($started['id'] ?? ''), 'offset' => (string) $offset, 'sha256' => hash('sha256', $part), 'chunk' => $temp($part)]);
    }

    return (string) ($started['id'] ?? '');
};
$red = $picture(1600, 900, [220, 0, 0], [0, 200, 0]);
$blue = $picture(1600, 900, [0, 0, 220], [0, 200, 0]);

T::run('HTTP: Upload in Teilstücken', static function () use ($page, $config, $api, $transfer, $uploads, $site, $temp): void {
    T::check($page['status'] === 200 && ($config['chunkSize'] ?? 0) > 0, 'Mediathek liefert die Einstellungen', substr($page['body'], 0, 300));
    $pdf = "%PDF-1.4\n" . random_bytes(1_500_000) . "\n%%EOF";
    $id = $transfer($pdf, 'Handbuch.pdf', 'docs');
    T::check($id !== '' && !is_dir($uploads . 'docs'), 'vor dem Abschluss liegt nichts unter uploads/');
    $done = $api(['chunk_action' => 'finish', 'upload_id' => $id]);
    T::same([200, 'docs/'], [$done['status'], substr((string) ($done['path'] ?? ''), 0, 5)], 'Abschluss: ' . json_encode($done));
    T::same(hash('sha256', $pdf), hash_file('sha256', $uploads . ($done['path'] ?? '')), 'Inhalt unverändert');

    T::same(422, $api(['chunk_action' => 'start', 'name' => 'shell.php', 'size' => '5', 'path' => ''])['status'], 'PHP schon beim Start abgelehnt');
    T::same(422, $api(['chunk_action' => 'start', 'name' => 'a.php.jpg', 'size' => '5', 'path' => ''])['status'], 'Doppelendung');
    T::same(422, $api(['chunk_action' => 'start', 'name' => 'a.jpg', 'size' => (string) (5 * 1024 ** 3), 'path' => ''])['status'], 'größer als erlaubt');
    T::same(400, $api(['chunk_action' => 'start', 'name' => 'a.jpg', 'size' => '5', 'path' => '../config'])['status'], 'Ausbruch aus uploads/');
    $fake = $transfer('<?php echo 1;' . str_repeat(' ', 100), 'bild.jpg', '');
    $refused = $api(['chunk_action' => 'finish', 'upload_id' => $fake]);
    T::same([422, []], [$refused['status'], glob($uploads . '*.jpg')], 'falscher Inhalt beim Abschluss abgelehnt');
    T::same(404, $api(['chunk_action' => 'finish', 'upload_id' => $fake])['status'], 'abgelehnter Upload ist weg');
    T::same(404, $api(['chunk_action' => 'append', 'upload_id' => str_repeat('a', 32), 'offset' => '0', 'chunk' => $temp('x')])['status'], 'unbekannte Kennung');
    $response = $site->request('/api/upload', null, ['chunk_action' => 'start', 'name' => 'a.jpg', 'size' => '5']);
    T::same(403, $response['status'], 'ohne Anmeldung');
});

T::run('HTTP: Mitglieder nur im eigenen Ordner', static function () use ($site, $temp): void {
    $id = $site->createUser('mia', 'Mitglied-2026!x');
    file_put_contents($site->dir . '/config/media-settings.json', json_encode(['member_uploads_enabled' => true, 'member_max_upload_size' => '1M', 'member_allowed_types' => ['jpg', 'pdf']]));
    $jar = (string) $site->login('mia', 'Mitglied-2026!x');
    $page = $site->request('/member/media', $jar);
    preg_match('/data-upload-token="([^"]+)"/', $page['body'], $m);
    T::check(preg_match('/data-chunk-size="\d+"/', $page['body']) === 1, 'Formular kennt die Teilstückgröße');
    $token = $m[1] ?? '';
    $api = static function (array $post) use ($site, $jar, &$token): array {
        $response = $site->request('/api/upload', $jar, $post + ['csrf_token' => $token]);
        $data = json_decode($response['body'], true) ?: [];
        $token = (string) ($data['new_token'] ?? $token);

        return ['status' => $response['status']] + $data;
    };
    T::same(403, $api(['chunk_action' => 'start', 'name' => 'a.pdf', 'size' => '20', 'path' => 'docs'])['status'], 'fremder Ordner');
    T::same(403, $api(['chunk_action' => 'start', 'name' => 'a.pdf', 'size' => '20', 'path' => '', 'purpose' => 'replace'])['status'], 'kein Ersetzen');
    T::same(422, $api(['chunk_action' => 'start', 'name' => 'a.pdf', 'size' => '2000000', 'path' => ''])['status'], 'eigene Größengrenze');
    $started = $api(['chunk_action' => 'start', 'name' => 'a.pdf', 'size' => '14', 'path' => '']);
    $api(['chunk_action' => 'append', 'upload_id' => (string) ($started['id'] ?? ''), 'offset' => '0', 'chunk' => $temp("%PDF-1.4\n%%EOF")]);
    $done = $api(['chunk_action' => 'finish', 'upload_id' => (string) ($started['id'] ?? '')]);
    T::check($done['status'] === 200 && str_starts_with((string) ($done['path'] ?? ''), 'member/user-' . $id . '/'), 'Ablage im eigenen Ordner', json_encode($done) ?: '');
    T::same(403, $site->request('/admin/media-edit-api', $jar, ['action' => 'save'])['status'] === 200 ? 200 : 403, 'Bearbeiten nur für Admins');
    unlink($site->dir . '/config/media-settings.json');
});

$image = (string) ($api(['file' => $temp($red, 'motiv.jpg'), 'path' => 'bilder'])['path'] ?? '');
$absolute = $uploads . $image;
$stem = substr($absolute, 0, -4);
$meta = static fn (string $path): array => json_decode((string) file_get_contents($site->dir . '/config/media-meta.json'), true)['files'][$path] ?? [];

T::run('HTTP: Alternativtext und Fokuspunkt', static function () use ($edit, $image, $meta, $site): void {
    $saved = $edit(['action' => 'save', 'path' => $image, 'alt_text' => 'Ein rotes Motiv', 'focus_x' => '20', 'focus_y' => '80']);
    T::same([200, ['x' => 20, 'y' => 80]], [$saved['status'], $meta($image)['focus'] ?? null], json_encode($saved) ?: '');
    $row = $site->pdo()->prepare('SELECT alt_text FROM cms_media WHERE filepath = ?');
    $row->execute([$image]);
    T::same('Ein rotes Motiv', $row->fetchColumn(), 'Alternativtext gespeichert');
    T::same(422, $edit(['action' => 'save', 'path' => '../config/app.php', 'alt_text' => 'x', 'focus_x' => '1', 'focus_y' => '1'])['status'], 'fremder Pfad');
    T::same(403, $edit(['action' => 'save', 'path' => $image, 'csrf_token' => 'falsch'])['status'], 'ohne Token');
    T::same(400, $edit(['action' => 'weg', 'path' => $image])['status'], 'unbekannte Aktion');
});

$slug = 'fokus-probe';
$site->pdo()->prepare("INSERT INTO cms_pages (title, slug, content, status, author_id, created_at, updated_at, published_at) VALUES ('Fokus', ?, ?, 'published', 1, NOW(), NOW(), NOW())")
    ->execute([$slug, json_encode(['blocks' => [['type' => 'image', 'data' => ['file' => ['url' => '/uploads/' . $image, 'width' => 1600, 'height' => 900], 'caption' => '']]]])]);

T::run('HTTP: Datei ersetzen – Verweise und Bildgrößen stimmen', static function () use ($edit, $image, $absolute, $stem, $blue, $red, $picture, $colour, $temp, $transfer, $meta, $site, $slug): void {
    $before = $site->request('/' . $slug);
    T::check($before['status'] === 200 && preg_match('/--cms-focus:\s?20% 80%/', $before['body']) === 1 && !str_contains($before['body'], basename($image) . '?v='), 'Fokuspunkt auf der Website, noch keine Fassungsnummer', substr($before['body'], 0, 200));

    // Fassungen, wie sie Werkzeuge oder frühere Einstellungen hinterlassen haben.
    $code = 'require_once ABSPATH . "admin/modules/media/MediaModule.php"; CMS\Services\MediaService::getInstance()->processImageDerivativeJobItem(' . var_export($image, true) . ', true, true); echo "ok";';
    T::check(str_contains($site->runPhp($code), 'ok'), 'Größen und WebP erzeugt');
    $variants = array_values(array_filter(glob($stem . '*') ?: [], static fn (string $file): bool => $file !== $absolute));
    T::check(count($variants) >= 4, 'Ausgang: ' . implode(', ', array_map('basename', $variants)));
    T::same(['r'], array_values(array_unique(array_map(static fn (string $file): string => $colour($file, 0.1, 0.5), $variants))), 'alte Fassungen rot');

    $done = $edit(['action' => 'replace', 'path' => $image, 'file' => $temp($blue, 'neu.jpg')]);
    T::same(200, $done['status'], json_encode($done) ?: '');
    clearstatcache();
    T::same('b', $colour($absolute, 0.1, 0.5), 'Original ersetzt');
    $after = array_values(array_filter(glob($stem . '*') ?: [], static fn (string $file): bool => $file !== $absolute));
    T::same([], array_diff($variants, $after), 'alle Fassungen wieder da');
    T::same(['b'], array_values(array_unique(array_map(static fn (string $file): string => $colour($file, 0.1, 0.5), $after))), 'alle Fassungen zeigen das neue Bild');
    T::same([['x' => 20, 'y' => 80], true], [$meta($image)['focus'] ?? null, ($meta($image)['replaced_at'] ?? 0) > time() - 60], 'gleiches Seitenverhältnis: Fokuspunkt bleibt');
    $row = $site->pdo()->prepare('SELECT filesize FROM cms_media WHERE filepath = ?');
    $row->execute([$image]);
    T::same(filesize($absolute), (int) $row->fetchColumn(), 'Größe in der Tabelle');
    $html = $site->request('/' . $slug)['body'];
    T::check(str_contains($html, basename($image) . '?v=' . $meta($image)['replaced_at']), 'Website umgeht den Browser-Cache');
    T::same([], glob(dirname($absolute) . '/{,.}*{replace,crop,tmp}*', GLOB_BRACE), 'keine Reste');

    $portrait = $picture(600, 900, [220, 0, 0], [0, 200, 0], 'png');
    $id = $transfer($portrait, 'hoch.png', 'bilder', ['purpose' => 'replace']);
    $done = $edit(['action' => 'replace', 'path' => $image, 'upload_id' => $id]);
    clearstatcache();
    T::same([200, 'image/jpeg', 600, false], [$done['status'], getimagesize($absolute)['mime'], getimagesize($absolute)[0], isset($meta($image)['focus'])], 'Teilstücke, PNG auf JPG, anderes Verhältnis: Fokuspunkt entfällt ' . json_encode($done));
    T::check(preg_match('/width="600" height="900"/', $site->request('/' . $slug)['body']) === 1, 'Seite nennt die neuen Maße statt der im Block gespeicherten');

    $hash = hash_file('sha256', $absolute);
    T::same(422, $edit(['action' => 'replace', 'path' => $image, 'file' => $temp('<?php', 'x.jpg')])['status'], 'kein Bild');
    T::same(422, $edit(['action' => 'replace', 'path' => $image])['status'], 'ohne Datei');
    T::same($hash, hash_file('sha256', $absolute), 'nach Fehlern unverändert');
    $pdf = (string) (glob(dirname($absolute, 2) . '/docs/*.pdf')[0] ?? '');
    $path = 'docs/' . basename($pdf);
    T::same(422, $edit(['action' => 'replace', 'path' => $path, 'file' => $temp($red, 'x.jpg')])['status'], 'andere Endung bei Dokumenten');
    $new = "%PDF-1.4\nneu\n%%EOF";
    T::same([200, $new], [$edit(['action' => 'replace', 'path' => $path, 'file' => $temp($new, 'neu.pdf')])['status'], file_get_contents($pdf)], 'Dokument ersetzt');
});

T::run('HTTP: Zuschnitt', static function () use ($edit, $image, $absolute, $red, $colour, $temp, $meta, $uploads): void {
    $edit(['action' => 'replace', 'path' => $image, 'file' => $temp($red, 'neu.jpg')]);
    $edit(['action' => 'save', 'path' => $image, 'alt_text' => 'Motiv', 'focus_x' => '75', 'focus_y' => '50']);
    $hash = hash_file('sha256', $absolute);
    $copy = $edit(['action' => 'crop', 'path' => $image, 'x' => '50', 'y' => '0', 'w' => '50', 'h' => '100', 'target' => 'copy']);
    T::same([200, 800, 900, $hash], [$copy['status'], $copy['width'] ?? 0, $copy['height'] ?? 0, hash_file('sha256', $absolute)], 'Kopie, Original unverändert ' . json_encode($copy));
    T::check(str_starts_with((string) $copy['path'], 'bilder/') && $copy['path'] !== $image && $colour($uploads . $copy['path'], 0.1, 0.5) === 'g', 'neben dem Original, rechte Hälfte: ' . $copy['path']);
    $second = $edit(['action' => 'crop', 'path' => $image, 'x' => '50', 'y' => '0', 'w' => '50', 'h' => '100', 'target' => 'copy']);
    T::check($second['status'] === 200 && $second['path'] !== $copy['path'], 'zweiter Zuschnitt überschreibt den ersten nicht');
    $done = $edit(['action' => 'crop', 'path' => $image, 'x' => '0', 'y' => '0', 'w' => '80', 'h' => '100', 'target' => 'replace']);
    clearstatcache();
    T::same([200, $image, 1280, ['x' => 94, 'y' => 50]], [$done['status'], $done['path'] ?? '', getimagesize($absolute)[0], $meta($image)['focus'] ?? null], 'ersetzt, Fokuspunkt umgerechnet ' . json_encode($done));
    foreach ([['w' => 'abc'], ['x' => '-5'], ['w' => '0']] as $bad) {
        T::same(422, $edit($bad + ['action' => 'crop', 'path' => $image, 'x' => '0', 'y' => '0', 'w' => '50', 'h' => '50'])['status'], 'abgelehnt ' . json_encode($bad));
    }
});

T::run('HTTP: Alternativtext-Vorschlag', static function () use ($edit, $image, $site, $jar): void {
    T::check(!str_contains($site->request('/admin/media', $jar)['body'], 'data-edit-suggest'), 'ab Werk aus: keine Schaltfläche');
    T::same(422, $edit(['action' => 'suggest_alt', 'path' => $image])['status'], 'ab Werk aus: Endpunkt lehnt ab');
    $out = $site->runPhp('$s = CMS\Services\AI\AiSettingsService::getInstance(); $c = $s->getConfiguration(); echo $s->saveFeatures(["ai_alt_text_enabled" => true] + $c["features"]) ? "ok" : "nein";');
    T::check(str_contains($out, 'ok'), 'eingeschaltet', $out);
    $result = $edit(['action' => 'suggest_alt', 'path' => $image]);
    T::same([200, '[MOCK AI] Beispieltext für dieses Bild'], [$result['status'], $result['text'] ?? ''], json_encode($result) ?: '');
    $private = (string) (glob($site->dir . '/uploads/member/user-*/*')[0] ?? '');
    T::same(422, $edit(['action' => 'suggest_alt', 'path' => substr($private, strlen($site->dir . '/uploads/'))])['status'], 'Dateien von Mitgliedern nie');
    @mkdir($site->dir . '/uploads/editorjs/user-5', 0755, true);
    copy($private, $site->dir . '/uploads/editorjs/user-5/bild.jpg');
    foreach (['./' . substr($private, strlen($site->dir . '/uploads/')), 'editorjs/user-5/bild.jpg'] as $path) {
        T::same(422, $edit(['action' => 'suggest_alt', 'path' => $path])['status'], 'auch nicht über ' . $path);
    }
    $row = $site->pdo()->prepare('SELECT alt_text FROM cms_media WHERE filepath = ?');
    $row->execute([$image]);
    T::same('Motiv', $row->fetchColumn(), 'nichts gespeichert');
});

T::run('Protokolle und Aufräumen', static function () use ($site): void {
    $actions = $site->pdo()->query("SELECT DISTINCT action FROM cms_audit_log WHERE action LIKE 'media.%' OR action LIKE 'ai.media%'")->fetchAll(\PDO::FETCH_COLUMN);
    T::same([], array_diff(['media.presentation_updated', 'media.replaced', 'media.cropped', 'ai.media.alt_text.processed'], $actions), 'Audit-Log');
    $rest = array_filter(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site->dir . '/private', FilesystemIterator::SKIP_DOTS)), false), static fn (SplFileInfo $file): bool => str_ends_with($file->getFilename(), '.tmp'));
    T::same([], array_map(strval(...), $rest), 'keine zusammengesetzten Dateien übrig');
    $logs = $site->logs();
    T::check(preg_match('/PHP (?:Warning|Fatal|Deprecated|Notice)/', $logs) !== 1, 'keine PHP-Meldungen', substr((string) preg_replace('/^(?!.*PHP ).*\n/m', '', $logs), 0, 800));
});

T::finish();
