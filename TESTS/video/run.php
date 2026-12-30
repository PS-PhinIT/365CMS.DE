<?php
/**
 * Videos im Block Editor (4.4.0, V44-14): Anbieterkatalog, Block „Video“, Verweise und Einstellungen.
 *
 * Teil 1 ohne Datenbank: Erkennung der Adressen, Startzeit, eigene Hosts, Ausgabe des Blocks.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation; Beitrag mit Videos, `frame-src`, eigene Server,
 * „nur Link“, Untertitel hochladen, Mediathek, Vorschau im Editor.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/video/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/ThrowawaySite.php';

$options = [];
define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('SITE_URL', 'https://www.example.test');
define('SITE_URL_PATH', '/');
define('UPLOAD_PATH', sys_get_temp_dir() . '/');
define('LOG_PATH', sys_get_temp_dir() . '/');
define('LOG_LEVEL', 'emergency');
define('CMS_DEBUG', false);
T::$verbose = in_array('-v', $argv ?? [], true);

function get_option(string $name, mixed $default = ''): mixed
{
    return $GLOBALS['options'][$name] ?? $default;
}

function cms_plugin_public_language(): string
{
    return $GLOBALS['options']['lang'] ?? 'de';
}

spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\EditorJs\EmbedProviders;
use CMS\Services\Video\VideoBlock;

const YT = 'https://www.youtube-nocookie.com/embed/';
const TWITCH = '&autoplay=false&parent=www.example.test&parent=example.test';

T::run('Anbieter: Adressen aus Browser und Teilen-Dialog', static function (): void {
    foreach ([
        'https://www.youtube.com/watch?v=aqz-KE-bpKQ&t=1m30s' => YT . 'aqz-KE-bpKQ?start=90',
        'https://youtu.be/aqz-KE-bpKQ?si=x&t=90' => YT . 'aqz-KE-bpKQ?start=90',
        'https://m.youtube.com/shorts/aqz-KE-bpKQ' => YT . 'aqz-KE-bpKQ',
        'https://www.youtube.com/live/aqz-KE-bpKQ?feature=share' => YT . 'aqz-KE-bpKQ',
        'https://www.youtube.com/playlist?list=PLabcdefghijk' => YT . 'videoseries?list=PLabcdefghijk',
        'https://www.youtube.com/watch?v=aqz-KE-bpKQ&list=PLabcdefghijk' => YT . 'aqz-KE-bpKQ?list=PLabcdefghijk',
        'https://www.youtube.com/watch?v=aqz-KE-bpKQ&list=RDaqz-KE-bpKQ' => YT . 'aqz-KE-bpKQ',
        'https://vimeo.com/76979871/abc123#t=1m2s' => 'https://player.vimeo.com/video/76979871?h=abc123&dnt=1#t=62s',
        'https://vimeo.com/channels/staffpicks/76979871' => 'https://player.vimeo.com/video/76979871?dnt=1',
        'https://www.dailymotion.com/video/x8abcde?start=12' => 'https://geo.dailymotion.com/player.html?video=x8abcde&startTime=12',
        'https://dai.ly/x8abcde' => 'https://geo.dailymotion.com/player.html?video=x8abcde',
        'https://www.twitch.tv/videos/123456789?t=1h2m3s' => 'https://player.twitch.tv/?video=123456789&time=1h2m3s' . TWITCH,
        'https://www.twitch.tv/MonsterCat' => 'https://player.twitch.tv/?channel=monstercat' . TWITCH,
        'https://www.twitch.tv/monstercat/clip/Abc-DEF_1' => 'https://clips.twitch.tv/embed?clip=Abc-DEF_1' . TWITCH,
        'https://acme.wistia.com/medias/26sk4lmiix' => 'https://fast.wistia.net/embed/iframe/26sk4lmiix?doNotTrack=true',
        'https://www.loom.com/share/0123456789abcdef0123456789abcdef?t=5' => 'https://www.loom.com/embed/0123456789abcdef0123456789abcdef?t=5',
        'https://www.tiktok.com/@a.b/video/7123456789012345678?lang=de' => 'https://www.tiktok.com/player/v1/7123456789012345678',
        'https://www.facebook.com/seite/videos/titel/1234567890/' => 'https://www.facebook.com/plugins/video.php?href=https%3A%2F%2Fwww.facebook.com%2Fseite%2Fvideos%2F1234567890%2F&show_text=false',
        'https://www.facebook.com/watch/?v=1234567890' => 'https://www.facebook.com/plugins/video.php?href=https%3A%2F%2Fwww.facebook.com%2Fwatch%2F%3Fv%3D1234567890&show_text=false',
    ] as $url => $src) {
        $resolved = EmbedProviders::resolve($url, true);
        T::same($src, $resolved['src'] ?? null, $url);
        // Jede erzeugte Adresse besteht die Prüfung, die der Browser vor dem Laden macht, und ist selbst wieder lesbar.
        $parts = (array) parse_url($src);
        $passes = array_filter(EmbedProviders::allowedFrames(), static fn (array $f): bool => $f[0] === 'https://' . $parts['host'] && preg_match('#' . $f[1] . '#', $parts['path']) === 1);
        T::same(1, count($passes), 'genau ein Eintrag der Freigabeliste passt: ' . $src);
        T::same($resolved['provider'] ?? '', EmbedProviders::resolve($src)['provider'] ?? null, 'Einbettungsadresse wird erkannt: ' . $src);
    }
    foreach ([
        'https://www.youtube.com/@kanal', 'https://www.youtube.com/watch?v[]=1', 'https://www.youtube.com/playlist?list=WL', 'https://www.twitch.tv/directory',
        'https://vm.tiktok.com/ZM123/', 'https://fb.watch/abc/', 'https://www.facebook.com/gruppe/posts/1234567890', 'https://evilwistia.com/medias/26sk4lmiix',
        'https://video.example.org/w/abcdefgh123', 'https://firma.sharepoint.com/_layouts/15/embed.aspx?UniqueId=9c9de5e8-0a1e-484a-b099-e80766180a6d',
        'https://www.facebook.com/plugins/video.php?href=https%3A%2F%2Fevil.example%2Fx%2Fvideos%2F1234567890%2F', 'javascript:alert(1)', 'https://user@youtu.be/aqz-KE-bpKQ',
    ] as $url) {
        T::same(null, EmbedProviders::resolve($url, true), 'nicht eingebettet: ' . $url);
    }
    T::same(YT . 'aqz-KE-bpKQ?start=77', EmbedProviders::resolve('https://youtu.be/aqz-KE-bpKQ?t=5', true, 77)['src'] ?? '', 'eigene Startzeit geht vor');
    foreach (['90' => 90, '90s' => 90, '1m30s' => 90, '1h2m3s' => 3723, '1:30' => 90, '1:02:03' => 3723, '' => 0, 'x' => 0, '1:99' => 0, '-5' => 0] as $text => $seconds) {
        T::same($seconds, EmbedProviders::seconds((string) $text), 'Startzeit „' . $text . '“');
    }
});

T::run('Eigene Videoserver nur nach Eintrag', static function (): void {
    T::same(['hosts' => ['tube.example.org'], 'invalid' => ['127.0.0.1', 'localhost', 'b.de:80', 'http://c.de']], EmbedProviders::parseHosts('peertube', "https://Tube.example.org/w/x\n127.0.0.1\nlocalhost\nb.de:80 http://c.de"), 'Server lesen');
    T::same(['example.org'], EmbedProviders::parseHosts('sharepoint', "firma.sharepoint.com\nexample.org")['invalid'], 'SharePoint nur unter sharepoint.com');
    $GLOBALS['options'] = ['embed_peertube_hosts' => 'tube.example.org', 'embed_sharepoint_hosts' => 'firma.sharepoint.com'];
    T::same('https://tube.example.org/videos/embed/9c9de5e8-0a1e-484a-b099-e80766180a6d?start=60s&p2p=0', EmbedProviders::resolve('https://tube.example.org/videos/watch/9c9de5e8-0a1e-484a-b099-e80766180a6d?start=1m', true)['src'] ?? null, 'PeerTube ohne P2P');
    T::same('https://tube.example.org/video-playlists/embed/abcdefgh123?p2p=0', EmbedProviders::resolve('https://tube.example.org/w/p/abcdefgh123', true)['src'] ?? null, 'PeerTube-Playlist');
    T::same('https://firma.sharepoint.com/sites/x/_layouts/15/embed.aspx?UniqueId=9c9de5e8-0a1e-484a-b099-e80766180a6d', EmbedProviders::resolve('https://firma.sharepoint.com/sites/x/_layouts/15/embed.aspx?UniqueId=%7B9C9DE5E8-0a1e-484a-b099-e80766180a6d%7D&embed=%7B%7D', true)['src'] ?? null, 'Microsoft Stream');
    T::same(null, EmbedProviders::resolve('https://firma.sharepoint.com/sites/x/_layouts/15/download.aspx?UniqueId=9c9de5e8-0a1e-484a-b099-e80766180a6d', true), 'andere SharePoint-Seiten nicht');
    T::same(['https://tube.example.org', 'https://firma.sharepoint.com'], EmbedProviders::ownFrameSources(), 'Ziele für frame-src');
    $GLOBALS['options'] = [];
});

T::run('Block „Video“: Ausgabe', static function (): void {
    $tall = VideoBlock::render(['url' => 'https://www.youtube.com/shorts/aqz-KE-bpKQ', 'start' => '1:30', 'title' => 'Kurz <b>"x"</b>', 'poster' => '/uploads/bild.jpg', 'caption' => 'Text <a href="/x">Link</a><script>1</script>']);
    T::check(!str_contains($tall, '<iframe') && !str_contains($tall, '<script') && !preg_match('/\sstyle=/', $tall), 'Platzhalter ohne iframe, Skript und style');
    T::check(str_contains($tall, 'editorjs-video--tall') && str_contains($tall, 'width="360" height="640"'), 'Shorts automatisch im Hochformat');
    T::check(str_contains($tall, 'embed-src="' . YT . 'aqz-KE-bpKQ?start=90"') && str_contains($tall, 'embed-title="Kurz &quot;x&quot;"'), 'Startzeit und Titel');
    T::check(str_contains($tall, '<img class="editorjs-embed__poster" src="/uploads/bild.jpg" alt=""'), 'eigenes Vorschaubild');
    T::check(str_contains($tall, '<figcaption>Text <a href="/x"'), 'Bildunterschrift');
    T::check(str_contains(VideoBlock::render(['url' => 'https://youtu.be/aqz-KE-bpKQ', 'ratio' => '1:1']), 'editorjs-video--square'), 'gewähltes Format');
    T::check(!str_contains(VideoBlock::render(['url' => 'https://youtu.be/aqz-KE-bpKQ', 'poster' => 'https://i.ytimg.com/vi/x/hq.jpg']), 'ytimg'), 'fremdes Vorschaubild fällt weg, es würde vor dem Klick laden');
    T::same('https://www.youtube.com/embed/aqz-KE-bpKQ?a=1&b=2', VideoBlock::sanitize(['url' => '<iframe width="1" src="https://www.youtube.com/embed/aqz-KE-bpKQ?a=1&amp;b=2" title="x"></iframe>'])['url'], 'Einbettungscode: nur die Adresse');
    T::check(str_contains(VideoBlock::render(['url' => 'https://example.org/film', 'title' => 'Film']), 'editorjs-embed--link-only"><a href="https://example.org/film"'), 'unbekannter Anbieter wird ein Link');
    T::same('', VideoBlock::render(['url' => 'javascript:alert(1)']), 'unzulässige Adresse: keine Ausgabe');
    T::same('', VideoBlock::render([]), 'leer: keine Ausgabe auf der Website');
    T::check(str_contains(VideoBlock::render([], [], ['mode' => 'preview']), 'Noch kein Video'), 'leer: Hinweis im Editor');

    $file = VideoBlock::render(['source' => 'file', 'file' => 'https://example.test/uploads/Mein Film ä.mp4', 'start' => 5, 'title' => 'Film', 'poster' => '/uploads/p.webp', 'tracks' => [
        ['url' => '/uploads/de.vtt', 'lang' => 'de'], ['url' => '/uploads/en.vtt', 'lang' => 'en', 'label' => 'English "SDH"'], ['url' => 'https://evil.example/x.vtt', 'lang' => 'fr'], ['url' => '/uploads/x.html', 'lang' => 'fr'],
    ]]);
    T::check(str_contains($file, 'src="/uploads/Mein%20Film%20%C3%A4.mp4#t=5"') && str_contains($file, 'poster="/uploads/p.webp"') && str_contains($file, 'preload="none"') && str_contains($file, 'aria-label="Film"'), 'eigene Datei mit Startzeit und Vorschaubild', $file);
    T::check(str_contains($file, '<track kind="captions" src="/uploads/de.vtt" srclang="de" label="Deutsch" default>') && str_contains($file, 'srclang="en" label="English &quot;SDH&quot;">') && substr_count($file, '<track') === 2, 'Untertitel nur aus eigenen .vtt-Dateien', $file);
    foreach (['https://evil.example/a.mp4', '/uploads/../config.mp4', '/uploads/%2e%2e/a.mp4', '/uploads/a.php', '/media-file?path=a.pdf', '//evil.example/uploads/a.mp4', "/uploads/a\"onx.mp4"] as $bad) {
        T::same('', VideoBlock::render(['source' => 'file', 'file' => $bad]), 'abgelehnt: ' . $bad);
    }
    T::check(str_contains(VideoBlock::render(['source' => 'file', 'file' => '/media-file?path=film%2Fa.mp4&disposition=inline']), 'src="/media-file?path=film%2Fa.mp4&amp;disposition=inline"'), 'geschützte Datei über die Medienauslieferung');

    $data = VideoBlock::sanitize(['source' => 'file', 'file' => '/uploads/a.mp4', 'start' => '1m', 'ratio' => '9:16', 'tracks' => [['url' => '/uploads/a.vtt', 'lang' => 'de-CH', 'label' => 'x']]]);
    T::same($data, VideoBlock::sanitize($data), 'erneutes Speichern ändert nichts');

    $GLOBALS['options'] = ['lang' => 'en'];
    $english = VideoBlock::render(['url' => 'https://vimeo.com/76979871']);
    T::check(str_contains($english, 'Load video') && str_contains($english, 'Open video on Vimeo') && !str_contains($english, 'Ihrem'), 'Platzhalter auf Englisch');
    $GLOBALS['options'] = ['perf_embeds_mode' => 'link'];
    T::check(str_contains(VideoBlock::render(['url' => 'https://vimeo.com/76979871']), 'link-only') && str_contains(VideoBlock::render(['source' => 'file', 'file' => '/uploads/a.mp4']), '<video'), '„nur Link“ gilt für fremde, nicht für eigene Videos');
    $GLOBALS['options'] = [];
});

T::run('Editor-Werkzeug: eingefügte Adressen', static function (): void {
    $js = (string) file_get_contents(ABSPATH . 'assets/js/editor-blocks/video-block.js');
    T::check(str_contains($js, "name: 'video'") && str_contains($js, 'media: true, normalize: normalize'), 'Anmeldung mit Upload und Normalisierung');
    $node = trim((string) shell_exec('command -v node 2>/dev/null'));
    if ($node === '') {
        T::info('Node fehlt, Muster nicht geprüft.');
        return;
    }
    $yes = ['https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'https://youtu.be/aqz-KE-bpKQ?t=5', 'https://www.youtube.com/shorts/aqz-KE-bpKQ', 'https://vimeo.com/76979871', 'https://vimeo.com/channels/x/76979871', 'https://www.twitch.tv/videos/123456789', 'https://www.loom.com/share/0123456789abcdef0123456789abcdef', 'https://www.tiktok.com/@a.b/video/7123456789012345678', 'https://www.facebook.com/reel/1234567890'];
    $no = ['https://www.youtube.com/@kanal', 'https://vimeo.com/features', 'https://www.twitch.tv/monstercat', 'https://www.facebook.com/seite', 'https://example.org/watch?v=1', 'Text https://youtu.be/aqz-KE-bpKQ'];
    $script = 'const window=globalThis;' . $js . ';const c=window.CMS_EDITORJS_BLOCKS[0].toolClass;console.log(JSON.stringify(' . json_encode([...$yes, ...$no], JSON_UNESCAPED_SLASHES) . '.map((u)=>c.isVideoUrl(u))));';
    $result = json_decode((string) shell_exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script)), true);
    T::same([...array_fill(0, count($yes), true), ...array_fill(0, count($no), false)], $result, 'nur Videoadressen werden ein Video-Block');
    foreach ($yes as $url) {
        T::check(EmbedProviders::resolve($url, true) !== null, 'der Server bettet sie ein: ' . $url);
    }
});

if (!ThrowawaySite::available()) {
    T::info('Teil 2 ' . ThrowawaySite::skipNotice());
    T::finish('video');
}

$site = ThrowawaySite::create('video', 'Admin-Passwort-123!');
$admin = (string) $site->login('admin', 'Admin-Passwort-123!');
$csp = static fn (array $response): string => preg_match('/frame-src ([^;]*)/', $response['headers'], $m) === 1 ? $m[1] : '';
$loading = static function (array $values) use ($site, $admin): string {
    $page = $site->request('/admin/performance-settings', $admin)['body'];
    preg_match('/id="ladeverhalten".*?name="csrf_token" value="([^"]+)"/s', $page, $m);
    $site->request('/admin/performance-settings', $admin, $values + ['csrf_token' => $m[1] ?? '', 'action' => 'save_loading_settings', 'perf_delay_js_timeout' => '5', 'perf_embeds_mode' => 'click']);

    return $site->request('/admin/performance-settings', $admin)['body'];
};

T::run('Installation: Beitrag mit Videos und eigene Server', static function () use ($site, $csp, $loading): void {
    $content = json_encode(['blocks' => [
        ['type' => 'video', 'data' => ['source' => 'url', 'url' => 'https://tube.example.org/w/abcdefgh123', 'title' => 'PeerTube']],
        ['type' => 'video', 'data' => ['source' => 'url', 'url' => 'https://www.twitch.tv/videos/123456789']],
        ['type' => 'video', 'data' => ['source' => 'file', 'file' => '/uploads/film.mp4', 'title' => 'Eigener Film']],
    ]]);
    $site->pdo->prepare("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at) VALUES ('Videos', 'videos', ?, 'published', 1, NOW() - INTERVAL 1 DAY)")->execute([$content]);
    $before = $site->request('/blog/videos');
    T::check(!str_contains($before['body'], 'PeerTube (') && str_contains($before['body'], 'href="https://tube.example.org/w/abcdefgh123"'), 'nicht eingetragener Server: Link');
    T::check(!str_contains($csp($before), 'tube.example.org'), 'nicht in frame-src');
    T::check(str_contains($before['body'], 'https://player.twitch.tv/?video=123456789') && str_contains($before['body'], '<video class="editorjs-video__player"') && !str_contains($before['body'], '<iframe'), 'Platzhalter und eigenes Video');

    T::check(str_contains($loading(['embed_peertube_hosts' => '127.0.0.1']), '„127.0.0.1“ ist kein gültiger Server'), 'ungültiger Server abgelehnt');
    T::check(str_contains($loading(['embed_peertube_hosts' => "https://tube.example.org/\r\nzwei.example.org"]), "tube.example.org\nzwei.example.org</textarea>"), 'Server gespeichert');
    $after = $site->request('/blog/videos');
    T::check(str_contains($after['body'], 'data-cms-embed-src="https://tube.example.org/videos/embed/abcdefgh123?p2p=0"'), 'eingetragener Server: Platzhalter');
    T::check(str_contains($csp($after), ' https://tube.example.org') && str_contains($csp($after), 'https://player.twitch.tv'), 'in frame-src', $csp($after));
    preg_match('/data-cms-embed-allowed="([^"]*)"/', $after['body'], $m);
    T::check(in_array('https://tube.example.org', array_column((array) json_decode(html_entity_decode($m[1] ?? ''), true), 0), true), 'Freigabeliste für das Skript');

    $loading(['perf_embeds_mode' => 'link', 'embed_peertube_hosts' => 'tube.example.org']);
    $links = $site->request('/blog/videos')['body'];
    T::check(!str_contains($links, 'data-cms-embed-src') && str_contains($links, 'Video auf Twitch öffnen') && str_contains($links, '<video class="editorjs-video__player"'), '„nur Link“ lässt eigene Videos stehen');
});

T::run('Installation: Untertitel, Mediathek und Vorschau', static function () use ($site, $admin): void {
    $html = $site->request('/admin/posts?action=edit', $admin)['body'];
    preg_match('/id="contentEditorEditorJsConfig" value="([^"]*)"/', $html, $m);
    $config = (array) json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true);
    T::check(str_contains($html, 'editor-blocks/video-block'), 'Editor lädt das Werkzeug');
    $file = tempnam(sys_get_temp_dir(), 'vtt');
    file_put_contents($file, "WEBVTT\n\n00:00.000 --> 00:02.000\nHallo\n");
    $upload = $site->request('/api/media?action=upload_file', $admin, ['csrf_token' => (string) ($config['csrfToken'] ?? ''), 'file' => new CURLFile($file, 'text/vtt', 'untertitel.vtt')], ['X-CSRF-Token: ' . ($config['csrfToken'] ?? '')]);
    $url = (string) (json_decode($upload['body'], true)['file']['url'] ?? '');
    T::check(str_ends_with((string) parse_url($url, PHP_URL_PATH), '.vtt') || str_contains($url, '.vtt'), 'WebVTT-Datei hochgeladen', $upload['body']);
    unlink($file);
    $list = (array) (json_decode($site->request('/api/media?action=list_files&type=captions', $admin, [], ['X-CSRF-Token: ' . ($config['csrfToken'] ?? '')])['body'], true)['items'] ?? []);
    T::check(count($list) === 1 && str_ends_with((string) ($list[0]['name'] ?? ''), '.vtt'), 'Mediathek zeigt nur Untertitel', json_encode($list));
    T::check(str_contains(VideoBlock::render(['source' => 'file', 'file' => '/uploads/a.mp4', 'tracks' => [['url' => (string) ($list[0]['url'] ?? ''), 'lang' => 'de']]]), '<track'), 'Adresse aus der Mediathek passt zum Block');

    $token = (string) (json_decode($site->request('/admin/post-editor-api?action=token', $admin)['body'], true)['token'] ?? '');
    $preview = json_decode($site->request('/admin/post-editor-api', $admin, ['action' => 'block_preview', 'csrf_token' => $token, 'type' => 'video', 'data' => json_encode(['url' => 'https://youtu.be/aqz-KE-bpKQ']), 'tunes' => '{}'])['body'], true);
    T::check(($preview['success'] ?? false) === true && !str_contains((string) $preview['html'], '<iframe'), 'Vorschau ohne iframe');
});

T::finish('video');
