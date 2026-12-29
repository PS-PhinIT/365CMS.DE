<?php
/**
 * WebP-Massenkonvertierung unter Performance → Medien-Optimierung (4.3.7).
 *
 * Teil 1 ohne Datenbank: Umstellen von Verweisen (`MediaReferenceRewriter::rewriteValue`) und Einbindung im Quelltext.
 * Teil 2 per HTTP an einer Wegwerf-Installation (`TESTS/lib/LiveSite.php`, `CMS_TEST_DB_*`): Bestand, Aufteilung in
 * Batches, Merkliste, Ersetzen mit Verweisen, Zurückrollen (auch Manifeste bis 4.3.6), Abbruch, Absturzmarke, Cron.
 *
 * Aufruf: php TESTS/webp-conversion/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
T::$verbose = in_array('-v', $argv ?? [], true);

$root = dirname(__DIR__, 2) . '/CMS/';
if (!defined('ABSPATH')) {
    define('ABSPATH', $root);
}
require_once $root . 'core/Services/Media/MediaReferenceRewriter.php';

T::run('Verweise umstellen', static function (): void {
    $class = new ReflectionClass(CMS\Services\Media\MediaReferenceRewriter::class);
    $rewriter = $class->newInstanceWithoutConstructor();
    $class->getProperty('hosts')->setValue($rewriter, ['cms.test']);
    $class->getProperty('sitePath')->setValue($rewriter, '');
    $try = static fn (string $value): array => array_values($rewriter->rewriteValue($value, '2026/a.jpg', '2026/a.webp'));

    T::same(['/uploads/2026/a.webp', 1, false], $try('/uploads/2026/a.jpg'), 'Pfad');
    T::same(['uploads/2026/a.webp', 1, false], $try('uploads/2026/a.jpg'), 'Pfad ohne führenden Schrägstrich');
    T::same(['<img src="https://cms.test/uploads/2026/a.webp?v=1">', 1, false], $try('<img src="https://cms.test/uploads/2026/a.jpg?v=1">'), 'eigene Adresse mit Abfrage');
    T::same(['{"u":"\/uploads\/2026\/a.webp"}', 1, false], $try('{"u":"\/uploads\/2026\/a.jpg"}'), 'JSON mit maskierten Schrägstrichen');
    T::same(['{"t":"x\n/uploads/2026/a.webp"}', 1, false], $try('{"t":"x\n/uploads/2026/a.jpg"}'), 'JSON-Zeilenumbruch vor dem Pfad');
    T::same(['/media-file?path=2026%2Fa.webp', 1, false], $try('/media-file?path=2026%2Fa.jpg'), 'Auslieferung über /media-file');
    T::same(['a /uploads/2026/a.webp, b /uploads/2026/a.webp', 2, false], $try('a /uploads/2026/a.jpg, b /uploads/2026/a.jpg'), 'mehrere Treffer');
    $size = static fn (string $value): array => array_values($rewriter->rewriteValue($value, '2026/a-10x10.jpg', '2026/a.webp'));
    T::same(['/media-file?path=2026%2Fa.webp&x=1', 1, false], $size('/media-file?path=2026%2Fa-10x10.jpg&x=1'), 'anderer Dateiname im selben Ordner');
    T::same(['/uploads/2026/a.jpg', 0, false], array_values($rewriter->rewriteValue('/uploads/2026/a.jpg', '2026/a.jpg', '2025/a.jpg')), 'nie in einen anderen Ordner');
    foreach ([
        'https://fremd.test/uploads/2026/a.jpg' => 'fremde Website',
        '/uploads/2025/2026/a.jpg' => 'gleicher Pfad in einem anderen Ordner',
        '/uploads/2026/ba.jpg' => 'anderer Name mit gleichem Ende',
        '/uploads/2026/a.jpg.bak' => 'andere Endung dahinter',
        '/uploads/2025/a.jpg' => 'gleichnamiges Bild in einem anderen Ordner',
    ] as $value => $label) {
        T::same([$value, 0, false], $try($value), $label . ' bleibt');
    }
    T::same(true, $try('a:1:{s:1:"i";s:19:"/uploads/2026/a.jpg";}')[2], 'serialisierter Wert schützt das Original');
    T::same(true, $try('2026/a.jpg')[2], 'bloßer Pfad schützt das Original');
});

T::run('Einbindung', static function () use ($root): void {
    $api = (string) file_get_contents($root . 'admin/media-tools-api.php');
    T::check(str_contains($api, "WebpConversionService::JOB_TYPE => 'webp'"), 'API kennt den Auftrag');
    T::check(str_contains($api, "\$kind === 'webp' && !Auth::instance()->hasCapability('manage_settings')"), 'API verlangt manage_settings');
    T::check(str_contains((string) file_get_contents($root . 'core/Services/FeatureHooks/MediaFeatureHooks.php'), 'WebpConversionService'), 'Cron setzt den Auftrag fort');
    $page = (string) file_get_contents($root . 'admin/performance-page.php');
    T::check(str_contains($page, 'js/admin-batch-runner.js') && str_contains($page, 'js/admin-media-tools.js'), 'Seite lädt die Fortschrittsskripte');
});

if (!LiveSite::configured() || !function_exists('imagewebp')) {
    echo '  ' . LiveSite::skipNotice() . PHP_EOL;
    T::info(LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('webp');
$uploads = $site->dir . '/uploads/';
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
const WC_PAGE = '/admin/performance-media';

/** Foto-ähnliches Bild (WebP deutlich kleiner). */
$photo = static function (string $relative, int $width = 400, int $height = 240) use ($uploads): string {
    $path = $uploads . $relative;
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }
    $image = imagecreatetruecolor($width, $height);
    for ($i = 0; $i < 40; $i++) {
        imagefilledellipse($image, mt_rand(0, $width), mt_rand(0, $height), 90, 90, (int) imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
    }
    match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
        'png' => imagepng($image, $path, 0),
        'gif' => imagegif($image, $path),
        default => imagejpeg($image, $path, 98),
    };
    touch($path, time() - 3600);

    return $path;
};
$page = static fn (): string => $site->request(WC_PAGE, $jar)['body'];
$stat = static fn (string $html, string $label): int => preg_match('#>' . preg_quote($label, '#') . '</div><div class="h2 mb-0">(\d+)#', $html, $m) === 1 ? (int) $m[1] : -1;
$post = static function (array $fields) use ($site, $jar, $page): array {
    $token = LiveSite::csrfToken($page(), 'WebP-Massenkonvertierung');

    return $site->request(WC_PAGE, $jar, ['csrf_token' => $token] + $fields);
};
$convert = static fn (array $fields = []): array => $post(['action' => 'convert_media_to_webp', 'webp_mode' => 'convert'] + $fields);
$config = static function (string $html): array {
    return preg_match('/data-media-tools="([^"]+)"/', $html, $m) === 1 ? (array) json_decode(html_entity_decode($m[1], ENT_QUOTES), true) : [];
};
$api = static function (string $action, string $token, int $jobId = 0) use ($site, $jar): array {
    $answer = $site->request('/admin/media-tools-api', $jar, ['action' => $action, 'job' => 'webp', 'csrf_token' => $token] + ($jobId > 0 ? ['job_id' => (string) $jobId] : []));

    return ['http' => $answer['status']] + (array) json_decode($answer['body'], true);
};
/** Laufenden Auftrag wie der Browser zu Ende führen. @return array{0: array<string, mixed>, 1: list<string>} */
$finish = static function () use ($page, $config, $api): array {
    $setup = $config($page());
    $job = (array) ($setup['activeJob'] ?? []);
    $messages = [];
    for ($i = 0; $i < 200 && in_array($job['status'] ?? '', ['pending', 'running'], true); $i++) {
        $job = (array) ($api('step', (string) $setup['token'], (int) $job['id'])['job'] ?? []);
        $messages[] = (string) ($job['message'] ?? '');
    }

    return [$job, $messages];
};
$value = static function (string $sql) use ($site): string {
    return (string) $site->pdo()->query($sql)->fetchColumn();
};

T::run('Bestand und Aufteilung in Batches', static function () use ($photo, $page, $stat, $convert, $finish, $config, $uploads, $site): void {
    for ($i = 1; $i <= 12; $i++) {
        $photo("2026/bild$i.jpg");
    }
    $photo('2025/bild1.jpg');
    $photo('2026/paar.jpg');
    $photo('2026/paar.png');
    // Winziges GIF: WebP wird nicht kleiner.
    $tiny = imagecreate(1, 1);
    imagecolorallocate($tiny, 0, 0, 0);
    imagegif($tiny, $uploads . '2026/punkt.gif');
    // Zwei Bildbeschreibungen = Animation.
    $photo('2026/film.gif', 60, 40);
    $gif = (string) file_get_contents($uploads . '2026/film.gif');
    $start = 13 + (ord($gif[10]) & 0x80 ? 3 * (2 << (ord($gif[10]) & 7)) : 0);
    $frame = "\x21\xF9\x04\x00\x0A\x00\x00\x00" . substr($gif, $start, -1);
    file_put_contents($uploads . '2026/film.gif', substr($gif, 0, $start) . $frame . $frame . ';');
    file_put_contents($uploads . '2026/defekt.jpg', str_repeat('kein bild ', 50));

    T::same(16, $stat($page(), 'Konvertierbare Bilder'), 'offen vor dem Lauf (Paar mit gleichem Namen zählt nicht)');
    $answer = $convert(['webp_batch_limit' => '5']);
    T::same(WC_PAGE . '?webp_job=run', parse_url($answer['location'], PHP_URL_PATH) . '?' . parse_url($answer['location'], PHP_URL_QUERY), 'Weiterleitung startet die Verarbeitung');
    $body = $site->request(WC_PAGE . '?webp_job=run', $GLOBALS['jar'])['body'];
    T::same(true, $config($body)['autoStart'] ?? null, 'Auftrag läuft auf der Seite sofort weiter');
    T::same(false, $config($page())['autoStart'] ?? null, 'ohne Parameter wartet er auf „Jetzt fortsetzen“');
    [$job, $messages] = $finish();
    T::same('done', $job['status'] ?? '', 'ein Klick verarbeitet alle Bilder', json_encode($job));
    T::same(16, (int) ($job['processed'] ?? 0), 'alle offenen Bilder verarbeitet');
    T::check(in_array('Batch 2 von 4', $messages, true) && in_array('Batch 4 von 4', $messages, true), 'in Batches aufgeteilt', implode(' | ', $messages));
    $html = $page();
    T::same(0, $stat($html, 'Konvertierbare Bilder'), 'danach nichts mehr offen');
    T::same(13, $stat($html, 'Mit WebP-Fassung'), 'Bilder mit WebP-Fassung');
    T::check(str_contains($html, '>WebP-Dateien</div><div class="h1 mb-0">13<'), 'Zahl der WebP-Dateien folgt dem Dateibestand');
    T::check(str_contains($html, '>Fehlende Alt-Texte</div><div class="h1 mb-0 text-warning">18<'), 'fehlende Alt-Texte: ohne WebP-Fassungen');
    T::same(5, $stat($html, 'Übersprungen'), 'Übersprungene mit Grund');
    foreach (['WebP wäre nicht kleiner', 'animiertes GIF', 'gleichnamiges Bild', 'nicht lesbar'] as $reason) {
        T::check(str_contains($html, $reason), 'Grund: ' . $reason);
    }
    T::check(!is_file($uploads . '2026/punkt.webp') && !is_file($uploads . '2026/film.webp') && !is_file($uploads . '2026/paar.webp'), 'keine WebP-Datei bei Übersprungenen');
    T::check(is_file($uploads . '2026/bild1.jpg') && is_file($uploads . '2025/bild1.webp'), 'Originale bleiben neben der WebP-Fassung');

    $photo('2026/neu.jpg');
    touch($uploads . '2026/bild2.jpg', time() + 5);
    T::same(2, $stat($page(), 'Konvertierbare Bilder'), 'neue und geänderte Bilder zählen wieder');
    $answer = $convert();
    [$job] = $finish();
    T::same(2, (int) ($job['processed'] ?? 0), 'zweiter Lauf nimmt nur offene Bilder');
    touch($uploads . '2026/bild2.jpg', time() - 3600);
    $convert(['webp_retry_skipped' => '1']);
    [$job] = $finish();
    T::same(3, (int) ($job['processed'] ?? 0), '„erneut versuchen“ nimmt die gemerkten Bilder wieder auf');
});

$rows = [];
T::run('Originale ersetzen', static function () use ($site, $photo, $page, $convert, $finish, $uploads, $value, &$rows): void {
    $pdo = $site->pdo();
    $photo('2026/logo.jpg');
    $old = '/uploads/2026/bild1.jpg';
    $content = json_encode(['blocks' => [['type' => 'image', 'data' => ['file' => ['url' => $old]]]]]);
    $pdo->prepare('INSERT INTO cms_posts (title, slug, author_id, content, content_en, excerpt, featured_image, status, updated_at) VALUES (?,?,1,?,?,?,?,?,?)')
        ->execute(['A', 'webp-a', $content, '<img src="' . $site->base . $old . '">', 'https://fremd.test' . $old, '/uploads/2025/bild1.jpg', 'published', '2020-01-02 03:04:05']);
    $pdo->prepare('INSERT INTO cms_site_tables (table_name, rows_json) VALUES (?, ?)')->execute(['Hub', $content]);
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?)')->execute(['webp_test_logo', '/uploads/2026/logo.jpg']);
    foreach (['2026/bild1.jpg', '2025/bild1.jpg'] as $file) {
        $pdo->prepare("INSERT INTO cms_media (filename, filepath, filetype, filesize, alt_text) VALUES ('bild1.jpg', ?, 'image/jpeg', 1, ?)")->execute([$file, 'Alt ' . $file]);
    }
    $rows = $pdo->query('SELECT content, content_en, excerpt, featured_image, updated_at FROM cms_posts WHERE slug = \'webp-a\'')->fetch();

    $convert(['webp_replace_originals' => '1', 'webp_batch_limit' => '4']);
    [$job] = $finish();
    T::same('done', $job['status'] ?? '', 'Lauf abgeschlossen', json_encode($job));
    $after = $pdo->query('SELECT content, content_en, excerpt, featured_image, updated_at FROM cms_posts WHERE slug = \'webp-a\'')->fetch();
    T::same(str_replace('bild1.jpg', 'bild1.webp', $rows['content']), $after['content'], 'Inhalt umgestellt');
    T::same('<img src="' . $site->base . '/uploads/2026/bild1.webp">', $after['content_en'], 'englischer Inhalt umgestellt');
    T::same($rows['excerpt'], $after['excerpt'], 'fremde Website unverändert');
    T::same('/uploads/2025/bild1.webp', $after['featured_image'], 'Beitragsbild im anderen Ordner umgestellt');
    T::same($rows['updated_at'], $after['updated_at'], 'Änderungsdatum bleibt');
    T::check(!str_contains($value("SELECT rows_json FROM cms_site_tables WHERE table_name = 'Hub'"), 'bild1.jpg'), 'Hub-Site umgestellt');
    T::same('Alt 2026/bild1.jpg', $value("SELECT alt_text FROM cms_media WHERE filepath = '2026/bild1.webp'"), 'Alt-Text zieht mit');
    T::same('Alt 2025/bild1.jpg', $value("SELECT alt_text FROM cms_media WHERE filepath = '2025/bild1.webp'"), 'Alt-Text des gleichnamigen Bildes bleibt getrennt');
    T::check(!is_file($uploads . '2026/bild1.jpg') && is_file($uploads . '2026/bild1.webp'), 'Original entfernt');
    T::check(is_file($uploads . '2026/logo.jpg'), 'Original aus den Einstellungen bleibt');
    T::check(str_contains(json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'settings'), 'Meldung nennt die Einstellungen');
    T::check(count(glob($site->dir . '/cache/performance-webp-backups/*/uploads/2026/*.jpg') ?: []) >= 12, 'Originale gesichert');
    T::check(!str_contains($page(), 'Konvertierbare Bilder</div><div class="h2 mb-0">1<'), 'nichts mehr offen');
});

T::run('Zurückrollen', static function () use ($site, $post, $finish, $uploads, $value, &$rows): void {
    $answer = $post(['action' => 'rollback_webp_conversion']);
    T::check(str_contains($answer['location'], 'webp_job=run'), 'Zurückrollen läuft als Auftrag', $answer['location']);
    [$job] = $finish();
    T::same('done', $job['status'] ?? '', 'abgeschlossen', json_encode($job));
    T::same(0, (int) ($job['failed'] ?? -1), 'ohne Fehler');
    $after = $site->pdo()->query('SELECT content, content_en, excerpt, featured_image, updated_at FROM cms_posts WHERE slug = \'webp-a\'')->fetch();
    T::same($rows, $after, 'Beitrag wie vorher');
    T::same('Alt 2025/bild1.jpg', $value("SELECT alt_text FROM cms_media WHERE filepath = '2025/bild1.jpg'"), 'Mediathek wie vorher');
    T::check(is_file($uploads . '2026/bild1.jpg') && is_file($uploads . '2025/bild1.jpg'), 'Originale zurück');

    // Manifest bis 4.3.6: Einträge im Kopf, Verweise auch ohne Ersetzen umgestellt, media.filepath mit uploads/.
    $source = $uploads . '2026/bild3.jpg';
    $webp = $uploads . '2026/bild3.webp';
    file_put_contents($site->dir . '/cache/performance-webp-manifests/29991231_235959_abcd1234.json', json_encode([
        'run_id' => 'alt', 'delete_originals' => false,
        'entries' => [['source_path' => $source, 'webp_path' => $webp, 'backup_path' => null, 'webp_size' => filesize($webp), 'had_existing_webp' => false, 'updated_references' => 1]],
    ]));
    $site->pdo()->exec("UPDATE cms_posts SET featured_image = '/uploads/2026/bild3.webp' WHERE slug = 'webp-a'");
    $site->pdo()->exec("INSERT INTO cms_media (filename, filepath, filetype, filesize, alt_text) VALUES ('bild3.webp', 'uploads/2026/bild3.webp', 'image/webp', 1, 'Drei')");
    $post(['action' => 'rollback_webp_conversion']);
    [$job] = $finish();
    T::same('done', $job['status'] ?? '', 'Manifest bis 4.3.6 zurückgerollt', json_encode($job));
    T::same('/uploads/2026/bild3.jpg', $value("SELECT featured_image FROM cms_posts WHERE slug = 'webp-a'"), 'Verweis zurückgesetzt');
    T::same('Drei', $value("SELECT alt_text FROM cms_media WHERE filepath = '2026/bild3.jpg'"), 'Datensatz mit richtigem Pfad');
    clearstatcache(); // filesize($webp) oben liegt im Cache dieses Prozesses, gelöscht hat der Server
    T::check(!is_file($webp) && is_file($source), 'WebP-Datei entfernt, Original bleibt');
});

T::run('Abbruch, Absturz, Rechte, Cron', static function () use ($site, $photo, $page, $stat, $convert, $config, $finish, $api): void {
    for ($i = 1; $i <= 6; $i++) {
        $photo("2024/neu$i.jpg");
    }
    $open = $stat($page(), 'Konvertierbare Bilder');
    T::check($open >= 7, 'zurückgerollte und neue Bilder sind offen', (string) $open);
    $convert(['webp_batch_limit' => '2']);
    $setup = $config($page());
    $id = (int) $setup['activeJob']['id'];
    T::same(403, $api('step', 'falsch', $id)['http'], 'ohne Token kein Schritt');
    T::same(2, (int) $api('step', $setup['token'], $id)['job']['processed'], 'ein Schritt = höchstens ein Batch');
    T::check(!str_contains($page(), 'value="convert"'), 'kein zweiter Start bei offenem Auftrag');
    T::same('cancelled', $api('cancel', $setup['token'], $id)['job']['status'] ?? '', 'abgebrochen');
    T::same($open - 2, $stat($page(), 'Konvertierbare Bilder'), 'Rest bleibt offen');
    T::same(404, $api('start', $setup['token'])['http'], 'API startet keinen eigenen Auftrag');

    $convert(['webp_batch_limit' => '1']);
    $id = (int) $config($page())['activeJob']['id'];
    file_put_contents($site->dir . '/cache/webp-conversion.current', $id . ':0');
    [$job] = $finish();
    T::same(['done', 1], [$job['status'] ?? '', (int) ($job['failed'] ?? 0)], 'Bild mit Abbruch wird übersprungen, der Lauf geht weiter');
    T::same(0, $stat($page(), 'Konvertierbare Bilder'), 'danach nichts offen');

    $photo('2024/cron.jpg');
    $convert();
    $code = 'require ' . var_export($site->dir . '/config.php', true) . '; require_once ABSPATH . "core/autoload.php"; echo CMS\Services\Media\WebpConversionService::getInstance()->continueInCron();';
    exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg($code) . ' 2>&1', $output);
    T::same('1', trim(implode("\n", $output)), 'Cron führt den Auftrag zu Ende');
    T::same([], $config($page()), 'kein offener Auftrag');
    T::check(preg_match('/PHP (?:Warning|Fatal|Deprecated|Notice)/', $site->logs(), $m) !== 1, 'keine PHP-Meldungen', substr((string) strstr($site->logs(), 'PHP '), 0, 400));
});

T::run('4.3.11: Verweise auf fehlende Bilder', static function () use ($site, $photo, $post, $page, $uploads, $config, $api): void {
    $pdo = $site->pdo();
    $setup = $config($page());
    if (isset($setup['activeJob']['id'])) {
        $api('cancel', (string) $setup['token'], (int) $setup['activeJob']['id']);
    }
    $dir = 'images/importer/post/alt/';
    foreach (['grafik-1', 'grafik-2', 'grafik-4', 'doppelt'] as $name) {
        $photo($dir . $name . '.jpg');
        copy($uploads . '2025/bild1.jpg', $uploads . $dir . $name . '.jpg');
    }
    rename($uploads . $dir . 'grafik-1.jpg', $uploads . $dir . 'grafik-1.webp');
    rename($uploads . $dir . 'grafik-2.jpg', $uploads . $dir . 'grafik-2.webp');
    copy($uploads . $dir . 'doppelt.jpg', $uploads . $dir . 'doppelt.png');
    $backup = $site->dir . '/cache/performance-webp-backups/20260101_000000_ab/uploads/' . $dir;
    mkdir($backup, 0775, true);
    copy($uploads . '2025/bild1.jpg', $backup . 'gesichert.jpg');

    $url = static fn (string $name): string => $site->base . '/uploads/' . $dir . $name;
    $file = static fn (string $name): string => $site->base . '/media-file?path=' . rawurlencode($dir . $name) . '&disposition=inline';
    $english = json_encode(['blocks' => [
        ['type' => 'image', 'data' => ['file' => ['url' => $url('grafik-1.png')]]],
        ['type' => 'image', 'data' => ['file' => ['url' => $file('grafik-2-1024x145.png')]]],
        ['type' => 'image', 'data' => ['file' => ['url' => $url('gesichert.webp')]]],
        ['type' => 'image', 'data' => ['file' => ['url' => $url('weg-1024x467.webp')]]],
        ['type' => 'image', 'data' => ['file' => ['url' => $url('grafik-4.jpg')]]],
        ['type' => 'image', 'data' => ['file' => ['url' => $url('doppelt.webp')]]],
        ['type' => 'image', 'data' => ['file' => ['url' => 'https://fremd.test/uploads/' . $dir . 'grafik-1.png']]],
    ]]);
    $pdo->prepare('INSERT INTO cms_posts (title, slug, author_id, content, content_en, status, updated_at) VALUES (?,?,1,?,?,?,?)')
        ->execute(['Alter Beitrag', 'ref-alt', '<p>ohne Bild</p>', $english, 'published', '2020-01-02 03:04:05']);
    $row = static fn (): array => $pdo->query("SELECT content, content_en, updated_at FROM cms_posts WHERE slug = 'ref-alt'")->fetch(PDO::FETCH_ASSOC);
    $before = $row();

    $status = static function (string $address): array {
        $body = @file_get_contents($address, false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0]]));
        preg_match('~ (\d{3})~', (string) ($http_response_header[0] ?? ''), $m);

        return [(int) ($m[1] ?? 0), preg_match('~^Content-Type: (\S+)~mi', implode("\n", $http_response_header ?? []), $t) === 1 ? $t[1] : ''];
    };
    T::same(200, $status($file('grafik-1.png'))[0], 'Auslieferung: PNG fehlt, WebP wird geliefert');
    T::same(200, $status($file('grafik-1-1024x145.png'))[0], 'Auslieferung: auch mit Größenangabe');
    T::same(404, $status($file('doppelt.webp'))[0], 'Auslieferung: bei zwei Originalen keine Auswahl');
    T::same(404, $status($file('weg.png'))[0], 'Auslieferung: ohne Fassung weiter 404');

    $post(['action' => 'repair_media_references', 'repair_mode' => 'check']);
    $html = $page();
    T::same($before, $row(), 'Prüfen ändert nichts');
    T::check(!is_file($uploads . $dir . 'gesichert.jpg'), 'Prüfen kopiert nichts');
    T::check(str_contains($html, '; nichts geändert.') && str_contains($html, 'weg-1024x467.webp (posts #') && str_contains($html, 'Alter Beitrag'), 'Meldung nennt Bild und Fundstelle');

    $post(['action' => 'repair_media_references', 'repair_mode' => 'apply']);
    $after = $row();
    T::same(strtr($before['content_en'], [
        str_replace('/', '\\/', $url('grafik-1.png')) => str_replace('/', '\\/', $url('grafik-1.webp')),
        str_replace('/', '\\/', $file('grafik-2-1024x145.png')) => str_replace('/', '\\/', $file('grafik-2.webp')),
        str_replace('/', '\\/', $url('gesichert.webp')) => str_replace('/', '\\/', $url('gesichert.jpg')),
    ]), $after['content_en'], 'englischer Inhalt umgestellt, Vorhandenes, Mehrdeutiges und Fremdes bleibt');
    T::same($before['updated_at'], $after['updated_at'], 'Änderungsdatum bleibt');
    T::check(is_file($uploads . $dir . 'gesichert.jpg'), 'Original aus der Sicherung zurückgeholt');

    $report = $site->runPhp('$command = new CMS\Cli\Commands\MediaRepairReferencesCommand();'
        . 'echo json_encode((new CMS\Services\Media\MediaReferenceRepairService(CMS\Database::instance()))->run(true));');
    $data = ['data' => json_decode($report, true)];
    $paths = array_column($data['data']['missing'] ?? [], 'path');
    T::check(in_array($dir . 'weg-1024x467.webp', $paths, true) && in_array($dir . 'doppelt.webp', $paths, true), 'zweiter Lauf meldet die fehlenden Bilder', substr($report, 0, 600));
    T::same([], $data['data']['rewritten'] ?? null, 'zweiter Lauf hat nichts mehr umzustellen');
});

T::finish();
