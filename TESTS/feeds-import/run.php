<?php
/**
 * Feed-Importe (Audit 4.2, AP-20.3, 4.3.4): RSS 1.0 (RDF), tolerierte Abweichungen realer Feeds (Leerraum vor `<?xml`,
 * benannte HTML-Entitäten, relative Links mit xml:base, Titel vom Typ html), internationale Adressen (Umlaute, IDN)
 * samt SSRF-Prüfung, stabile Schlüssel für Einträge ohne guid/Link, OPML mit klein geschriebenen Attributen und
 * kodierte Bild-URLs in der Bild-Sitemap.
 *
 * Ohne Datenbank bis auf den Abschnitt „wiederholter Abruf“ (MariaDB/MySQL über `CMS_TEST_DB_HOST`, `CMS_TEST_DB_USER`,
 * `CMS_TEST_DB_PASS`; ohne diese Variablen übersprungen). Kein Netzwerkzugriff.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/feeds-import/run.php [-v]
 */

declare(strict_types=1);

$siteDir = sys_get_temp_dir() . '/cms-feeds-import-' . getmypid();
@mkdir($siteDir . '/logs', 0775, true);
@mkdir($siteDir . '/uploads', 0775, true);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', $siteDir . '/logs/');
define('SITE_URL', 'https://cms.example.test');
define('UPLOAD_PATH', $siteDir . '/uploads/');
define('UPLOAD_URL', '/uploads');
ini_set('error_log', $siteDir . '/logs/php.log');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
require_once ABSPATH . 'includes/functions/translation.php';
require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/MariaDbTestDatabase.php';

register_shutdown_function(static function () use ($siteDir): void {
    if (!is_dir($siteDir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($siteDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($siteDir);
});

use CMS\Database;
use CMS\Http\Client as HttpClient;
use CMS\SchemaManager;
use CMS\Services\Feed\AggregatorRepository;
use CMS\Services\Feed\OpmlService;
use CMS\Services\Feed\SourceFetcher;
use CMS\Services\FeedService;
use CMS\Services\SEO\SeoSitemapService;

T::$verbose = in_array('-v', $argv ?? [], true);
T::installErrorGuard();

/** @return array<string, mixed>|null */
function feedParse(string $xml, string $url = 'https://example.org/feed/rss.xml'): ?array
{
    return FeedService::getInstance()->parseFeedString($xml, $url);
}

/** @return list<string> */
function feedItemValues(?array $feed, string $field): array
{
    return array_map(static fn (array $item): mixed => $item[$field] ?? null, is_array($feed['items'] ?? null) ? $feed['items'] : []);
}

T::run('RSS 1.0 (RDF): Einträge neben <channel> werden gelesen (AP-20.3-b)', static function (): void {
    $rdf = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns="http://purl.org/rss/1.0/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
        . '<channel rdf:about="https://example.org/"><title>RDF Kanal</title><link>https://example.org/</link><description>d</description>'
        . '<items><rdf:Seq><rdf:li rdf:resource="https://example.org/a"/><rdf:li rdf:resource="https://example.org/b"/></rdf:Seq></items></channel>'
        . '<item rdf:about="https://example.org/a"><title>Erster Artikel</title><link>https://example.org/a</link><description>Text A</description><dc:date>2026-12-01T10:00:00Z</dc:date></item>'
        . '<item rdf:about="https://example.org/b"><title>Zweiter</title><link>https://example.org/b</link><description>Text B</description><dc:date>2026-12-02T10:00:00Z</dc:date></item>'
        . '</rdf:RDF>';
    $feed = feedParse($rdf);
    T::same('RDF Kanal', $feed['title'] ?? null, 'Kanaltitel');
    T::same(['Erster Artikel', 'Zweiter'], feedItemValues($feed, 'title'), '2 Einträge mit Titel');
    T::same(['https://example.org/a', 'https://example.org/b'], feedItemValues($feed, 'link'), 'Links');
    T::same([strtotime('2026-12-01T10:00:00Z'), strtotime('2026-12-02T10:00:00Z')], feedItemValues($feed, 'date_timestamp'), 'Datum aus dc:date');

    $rss2 = '<?xml version="1.0"?><rss version="2.0"><channel><title>R</title><item><title>Eins</title><link>https://example.org/1</link></item></channel></rss>';
    T::same(['Eins'], feedItemValues(feedParse($rss2), 'title'), 'Gegenprobe RSS 2.0');
    $atom = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><title>A</title><entry><title>Atom 1</title><link href="https://example.org/x"/><id>x</id></entry></feed>';
    T::same(['Atom 1'], feedItemValues(feedParse($atom), 'title'), 'Gegenprobe Atom');
});

T::run('Feed-Parser: leicht fehlerhafte reale Feeds (AP-20.3-d)', static function (): void {
    $leading = "\n  <?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss version=\"2.0\"><channel><title>WS</title><item><title>Item</title><link>https://example.org/ws</link></item></channel></rss>";
    T::same(['Item'], feedItemValues(feedParse($leading), 'title'), 'Leerraum vor <?xml: 1 Eintrag');
    T::same(['Item'], feedItemValues(feedParse("\xEF\xBB\xBF\r\n" . ltrim($leading)), 'title'), 'BOM und Leerraum vor <?xml: 1 Eintrag');

    $entities = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Ent</title>'
        . '<item><title>A&nbsp;B &ndash; C &amp; D</title><link>https://example.org/ent</link><description>&lt;p&gt;x&hellip;&lt;/p&gt;</description></item></channel></rss>';
    $feed = feedParse($entities);
    T::same(['A B – C & D'], feedItemValues($feed, 'title'), '&nbsp; und &ndash;: Eintrag gelesen, Titel als Klartext');
    T::check(str_contains((string) ($feed['items'][0]['description'] ?? ''), 'x…'), '&hellip; in der Beschreibung', (string) ($feed['items'][0]['description'] ?? ''));
    T::same(null, feedParse('<?xml version="1.0"?><rss version="2.0"><channel><title>&gibtsnicht;</title></channel></rss>'), 'unbekannte Entität: weiter ungültig');
    T::same('invalid_xml', FeedService::getInstance()->getLastError()['code'], 'unbekannte Entität: Fehlercode invalid_xml');
    T::same(null, feedParse('<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY y "z">]><rss version="2.0"><channel><title>&nbsp;</title></channel></rss>'), 'mit DTD kein zweiter Versuch');

    $atom = '<?xml version="1.0" encoding="utf-8"?><feed xmlns="http://www.w3.org/2005/Atom" xml:base="https://example.org/blog/">'
        . '<title>Atom rel</title><link href="/"/>'
        . '<entry><title type="html">Tom &amp;amp; Jerry</title><link href="posts/1"/><id>tag:example.org,2026:1</id><updated>2026-12-01T10:00:00Z</updated></entry>'
        . '<entry xml:base="archiv/"><title type="html">&lt;b&gt;Fett&lt;/b&gt;</title><link href="../2025/x?y=1#frag"/><id>2</id></entry>'
        . '<entry><title>Ordner</title><link href="kategorie/"/><id>3</id></entry>'
        . '</feed>';
    $feed = feedParse($atom, 'https://feeds.example.net/atom.xml');
    T::same('https://example.org/', $feed['link'] ?? null, 'Kanal-Link „/“ gegen xml:base');
    T::same(['https://example.org/blog/posts/1', 'https://example.org/blog/2025/x?y=1', 'https://example.org/blog/kategorie/'], feedItemValues($feed, 'link'), 'relative Atom-Links gegen xml:base');
    T::same(['Tom & Jerry', 'Fett', 'Ordner'], feedItemValues($feed, 'title'), 'Titel type=html: Entitäten dekodiert, Markup entfernt');

    $rss = '<?xml version="1.0"?><rss version="2.0"><channel><title>R</title><link>/</link>'
        . '<item><title>Rel</title><link>artikel/1</link></item><item><title>Abs</title><link>/wurzel</link></item>'
        . '<item><title>Proto</title><link>//cdn.example.org/a</link></item><item><title>Böse</title><link>javascript:alert(1)</link></item></channel></rss>';
    T::same(['https://example.org/feed/artikel/1', 'https://example.org/wurzel', 'https://cdn.example.org/a', ''], feedItemValues(feedParse($rss), 'link'), 'relative RSS-Links gegen die Feed-URL; javascript: bleibt verworfen');
    T::same(['', ''], feedItemValues(feedParse('<?xml version="1.0"?><rss version="2.0"><channel><title>R</title><item><title>A</title><link>a/1</link></item><item><title>B</title><link>/b</link></item></channel></rss>', ''), 'link'), 'ohne Feed-URL: relative Links bleiben leer');
});

T::run('Internationale Adressen: Umlaute und IDN-Hosts (AP-20.3-c)', static function (): void {
    $cases = [
        'https://example.org/größe' => 'https://example.org/gr%C3%B6%C3%9Fe',
        'https://bücher.example/x' => 'https://xn--bcher-kva.example/x',
        'https://BÜCHER.example/über?q=ä#ö' => 'https://xn--bcher-kva.example/%C3%BCber?q=%C3%A4#%C3%B6',
        'https://example.org/a b' => 'https://example.org/a%20b',
        'https://example.org/schon%20kodiert' => 'https://example.org/schon%20kodiert',
    ];
    foreach ($cases as $input => $expected) {
        T::same($expected, HttpClient::asciiUrl($input), 'asciiUrl(' . $input . ')');
    }

    $feed = feedParse('<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>T</title>'
        . '<item><title>Umlaut</title><link>https://example.org/größe</link></item>'
        . '<item><title>IDN</title><link>https://bücher.example/x</link></item>'
        . '<item><title>Zugang</title><link>https://user:pw@example.org/ä</link></item>'
        . '<item><title>JS</title><link>javascript:alert("ä")</link></item></channel></rss>');
    T::same(['https://example.org/gr%C3%B6%C3%9Fe', 'https://xn--bcher-kva.example/x', '', ''], feedItemValues($feed, 'link'), 'Item-Links: kodiert; Zugangsdaten und javascript: verworfen');
    T::same(['https://example.org/gr%C3%B6%C3%9Fe', 'https://xn--bcher-kva.example/x', '', ''], array_map(static fn (string $link, array $item): string => (string) $item['guid'], feedItemValues($feed, 'link'), $feed['items'] ?? []), 'guid folgt dem Link');

    $service = FeedService::getInstance();
    // IP-Literale: ohne DNS prüfbar. Öffentliche Ziele werden mit kodiertem Pfad angenommen, private weiter abgewiesen.
    T::same('http://93.184.215.14/gr%C3%B6%C3%9Fe', $service->normalizeRemoteUrl('http://93.184.215.14/größe'), 'Quellen-URL mit Umlaut im Pfad angenommen');
    T::same('', $service->normalizeRemoteUrl('http://127.0.0.1/größe'), 'SSRF: Loopback mit Umlaut-Pfad abgewiesen');
    T::same('', $service->normalizeRemoteUrl('http://10.0.0.1/ü'), 'SSRF: privates Netz mit Umlaut-Pfad abgewiesen');
    T::same('', $service->normalizeRemoteUrl('http://[::1]/ä'), 'SSRF: IPv6-Loopback abgewiesen');
    T::same('', $service->normalizeRemoteUrl('https://user:pä@93.184.215.14/'), 'Zugangsdaten abgewiesen');
    T::same('', $service->normalizeRemoteUrl('ftp://93.184.215.14/ä'), 'anderes Schema abgewiesen');
    T::same('', $service->normalizeRemoteUrl('https://localhöst/'), 'nicht auflösbarer IDN-Host abgewiesen');
});

T::run('Einträge ohne guid und Link: Schlüssel hängt nicht vom Abrufzeitpunkt ab (AP-20.3-c)', static function (): void {
    $item = ['title' => 'Ohne Link', 'description' => 'Text', 'link' => '', 'guid' => ''];
    T::same(SourceFetcher::normalizeItem($item, 1_700_000_000)['guid'], SourceFetcher::normalizeItem($item, 1_700_003_600)['guid'], 'ohne Datum: gleicher Schlüssel bei zwei Abrufen');
    T::check(SourceFetcher::normalizeItem($item)['guid'] !== SourceFetcher::normalizeItem(['description' => 'Anderer Text'] + $item)['guid'], 'ohne Datum: anderer Text, anderer Schlüssel');
    $dated = ['date_timestamp' => 1_690_000_000] + $item;
    T::same(SourceFetcher::normalizeItem($dated, 1_700_000_000)['guid'], SourceFetcher::normalizeItem($dated, 1_700_003_600)['guid'], 'mit Datum: gleicher Schlüssel');
    T::same(hash('sha256', 'Ohne Link|1690000000'), SourceFetcher::normalizeItem($dated, 1_700_000_000)['guid'], 'mit Datum: Schlüssel wie bisher (keine neuen Dubletten nach dem Update)');
    $future = ['date_timestamp' => 1_800_000_000] + $item;
    T::same(SourceFetcher::normalizeItem($future, 1_700_000_000)['guid'], SourceFetcher::normalizeItem($future, 1_700_003_600)['guid'], 'Datum in der Zukunft: gleicher Schlüssel');
    T::same('https://example.org/x', SourceFetcher::normalizeItem(['link' => 'https://example.org/x'] + $item)['guid'], 'mit Link: Link als Schlüssel');
});

T::run('OPML: klein geschriebene Attribute xmlurl/htmlurl (AP-20.3-e)', static function (): void {
    $entries = OpmlService::parse('<?xml version="1.0"?><opml version="2.0"><body><outline text="Gruppe">'
        . '<outline type="rss" text="Klein" xmlurl="https://example.net/feed" htmlurl="https://example.net/"/>'
        . '<outline type="rss" text="Normal" xmlUrl="https://example.com/feed" htmlUrl="https://example.com/"/>'
        . '</outline></body></opml>');
    T::same([
        ['name' => 'Klein', 'feed_url' => 'https://example.net/feed', 'site_url' => 'https://example.net/', 'description' => '', 'group' => 'Gruppe'],
        ['name' => 'Normal', 'feed_url' => 'https://example.com/feed', 'site_url' => 'https://example.com/', 'description' => '', 'group' => 'Gruppe'],
    ], $entries, 'beide Schreibweisen werden übernommen');
});

T::run('Bild-Sitemap: Bild-URLs mit Leerzeichen und Umlauten kodiert (AP-20.3-a, Nebenbefund)', static function (): void {
    $sitemap = (new ReflectionClass(SeoSitemapService::class))->newInstanceWithoutConstructor();
    $absolutize = new ReflectionMethod(SeoSitemapService::class, 'absolutizeImageUrl');
    T::same('https://cms.example.test/uploads/bild%20%C3%A4%20&%20b.jpg', $absolutize->invoke($sitemap, '/uploads/bild ä & b.jpg'), 'relativer Pfad');
    T::same('https://xn--bcher-kva.example/b%C3%BCcher.png', $absolutize->invoke($sitemap, 'https://bücher.example/bücher.png'), 'absolute URL mit IDN-Host');
    T::same('https://cms.example.test/uploads/a%20b.jpg', $absolutize->invoke($sitemap, '/uploads/a%20b.jpg'), 'bereits kodiert: unverändert');
});

T::run('Wiederholter Abruf legt keine Dubletten an (AP-20.3-c, Datenbank)', static function (): void {
    if (!MariaDbTestDatabase::configured()) {
        T::info('Datenbank-Abschnitt ' . MariaDbTestDatabase::skipNotice());

        return;
    }
    $db = MariaDbTestDatabase::create();
    $pdo = $db->getPdo();
    foreach (SchemaManager::getSchemaQueries('cms_', 'utf8mb4') as $sql) {
        $pdo->exec($sql);
    }
    (new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db);
    (new ReflectionProperty(AggregatorRepository::class, 'instance'))->setValue(null, null);

    $repo = AggregatorRepository::getInstance();
    $category = $repo->saveCategory(['name' => 'Test', 'slug' => 'test', 'is_public' => true]);
    $sourceId = $repo->saveSource(['category_id' => $category, 'name' => 'Q', 'feed_url' => 'https://example.org/feed', 'site_url' => '', 'description' => '', 'is_active' => true]);
    $source = $repo->source($sourceId);
    $xml = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>T</title>'
        . '<item><title>Mit Umlaut-Link ohne Datum</title><link>https://example.org/größe</link><description>x</description></item>'
        . '<item><title>Normal ohne Datum</title><link>https://example.org/normal</link></item>'
        . '<item><title>Ohne Link und Datum</title><description>Nur Text</description></item>'
        . '</channel></rss>';
    $fetcher = new SourceFetcher($repo);

    $runs = [];
    for ($i = 1; $i <= 2; $i++) {
        $runs[] = $fetcher->import($source, feedParse($xml, 'https://example.org/feed') ?? [])['new_items'];
        if ($i === 1) {
            sleep(1); // anderer Abrufzeitpunkt (bisher Teil des Schlüssels)
        }
    }
    T::same([3, 0], $runs, 'neue Einträge je Abruf: 3, dann 0');
    T::same(3, (int) $pdo->query('SELECT COUNT(*) FROM cms_feeds_items')->fetchColumn(), 'genau 3 Zeilen in feeds_items');
    T::same('https://example.org/gr%C3%B6%C3%9Fe', $pdo->query("SELECT link FROM cms_feeds_items WHERE title LIKE 'Mit Umlaut%'")->fetchColumn(), 'Umlaut-Link gespeichert');
});

T::finish();
