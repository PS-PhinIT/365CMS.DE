<?php
/**
 * Audit 4.2.0 (AP-16, Punkt 16.4; AP-20, Punkt 20.2): Die XML-Leser für fremde Dateien (Feeds, OPML, WordPress-Import)
 * lösen keine externen Entitäten auf (XXE) und brechen bei Entity-Vervielfachung ab („Billion Laughs“).
 * Schutz gegen ein späteres LIBXML_NOENT oder LIBXML_DTDLOAD. Ohne Datenbank.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

$cmsXmlSecret = 'XXE-GEHEIM-' . bin2hex(random_bytes(4));
$cmsXmlSecretFile = sys_get_temp_dir() . '/cms-xxe-' . bin2hex(random_bytes(4)) . '.txt';

/** Feed mit externer Entität in Titel und Eintrag */
$cmsXmlXxe = static fn (string $file): string => '<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY x SYSTEM "file://' . $file . '">]>'
    . '<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/">'
    . '<channel><title>Feed &x;</title><link>https://example.test/</link><description>&x;</description>'
    . '<item><title>Eintrag &x;</title><link>https://example.test/a</link><description>&x;</description><guid>a</guid>'
    . '<content:encoded>&x;</content:encoded><wp:post_type>post</wp:post_type><wp:status>publish</wp:status><wp:post_id>1</wp:post_id></item>'
    . '</channel></rss>';

/** Entity-Vervielfachung: 100 Zeichen × 10^7 */
$cmsXmlLaughs = static function (): string {
    $dtd = '<!ENTITY a "' . str_repeat('A', 100) . '">';
    $prev = 'a';
    foreach (['b', 'c', 'd', 'e', 'f', 'g', 'h'] as $name) {
        $dtd .= '<!ENTITY ' . $name . ' "' . str_repeat('&' . $prev . ';', 10) . '">';
        $prev = $name;
    }

    return '<?xml version="1.0"?><!DOCTYPE rss [' . $dtd . ']><rss version="2.0"><channel><title>&h;</title>'
        . '<item><title>&h;</title><guid>x</guid></item></channel></rss>';
};

T::run('AP-16 / 16.4: Feed-Leser löst keine externen Entitäten auf und bricht bei Entity-Vervielfachung ab', static function () use ($cmsXmlSecret, $cmsXmlSecretFile, $cmsXmlXxe, $cmsXmlLaughs): void {
    file_put_contents($cmsXmlSecretFile, $cmsXmlSecret);
    $service = (new ReflectionClass(\CMS\Services\FeedService::class))->newInstanceWithoutConstructor();
    $logger = new ReflectionProperty(\CMS\Services\FeedService::class, 'logger');
    $logger->setValue($service, \CMS\Logger::instance()->withChannel('feeds'));
    $parse = new ReflectionMethod(\CMS\Services\FeedService::class, 'parseFeedXml');

    $result = $parse->invoke($service, $cmsXmlXxe($cmsXmlSecretFile), 'https://example.test/feed');
    T::check(is_array($result), 'Feed mit DOCTYPE wird weiter gelesen');
    T::check(!str_contains((string) json_encode($result), $cmsXmlSecret), 'Inhalt der lokalen Datei erscheint nicht im Ergebnis');

    $start = microtime(true);
    $memory = memory_get_usage();
    $result = $parse->invoke($service, $cmsXmlLaughs(), 'https://example.test/feed');
    T::check(strlen((string) json_encode($result)) < 100_000, 'Entitäten werden nicht vervielfacht', (string) strlen((string) json_encode($result)));
    T::check(microtime(true) - $start < 2.0 && memory_get_usage() - $memory < 16 * 1048576, 'kein großer Zeit- oder Speicheraufwand');
    @unlink($cmsXmlSecretFile);
});

T::run('AP-20 / 20.2: WordPress-Import (WXR) löst keine externen Entitäten auf und bricht bei Entity-Vervielfachung ab', static function () use ($cmsXmlSecret, $cmsXmlSecretFile, $cmsXmlXxe, $cmsXmlLaughs): void {
    require_once ABSPATH . 'plugins/cms-importer/includes/class-xml-parser.php';
    file_put_contents($cmsXmlSecretFile, $cmsXmlSecret);
    $wxr = tempnam(sys_get_temp_dir(), 'cms-wxr-');
    $parser = new CMS_Importer_XML_Parser();

    file_put_contents($wxr, $cmsXmlXxe($cmsXmlSecretFile));
    $result = $parser->parse($wxr);
    T::check(($result['site']['link'] ?? '') === 'https://example.test/', 'Datei mit DOCTYPE wird weiter gelesen');
    T::check(!str_contains((string) json_encode($result), $cmsXmlSecret), 'Inhalt der lokalen Datei erscheint nicht im Ergebnis');

    file_put_contents($wxr, $cmsXmlLaughs());
    $start = microtime(true);
    $result = $parser->parse($wxr);
    T::check(($result['errors'] ?? []) !== [], 'Datei wird mit Fehler abgelehnt');
    T::check(strlen((string) json_encode($result)) < 100_000 && microtime(true) - $start < 2.0, 'Entitäten werden nicht vervielfacht');
    @unlink($wxr);
    @unlink($cmsXmlSecretFile);
});

T::run('AP-16 / 16.4: OPML-Import lehnt DOCTYPE und Entitäten ab', static function () use ($cmsXmlSecretFile, $cmsXmlLaughs): void {
    T::check(\CMS\Services\Feed\OpmlService::parse('<?xml version="1.0"?><!DOCTYPE opml [<!ENTITY x SYSTEM "file://' . $cmsXmlSecretFile . '">]><opml version="2.0"><body><outline text="&x;" xmlUrl="https://example.test/feed"/></body></opml>') === null, 'externe Entität: abgelehnt');
    T::check(\CMS\Services\Feed\OpmlService::parse(str_replace(['<rss version="2.0"><channel>', '</channel></rss>'], ['<opml version="2.0"><body>', '</body></opml>'], $cmsXmlLaughs())) === null, 'Entity-Vervielfachung: abgelehnt');
    T::check(is_array(\CMS\Services\Feed\OpmlService::parse('<?xml version="1.0"?><opml version="2.0"><body><outline text="A" xmlUrl="https://example.test/feed"/></body></opml>')), 'gültige OPML-Datei wird gelesen');
});

T::run('Audit 4.3 REST-09: Importer sperrt DOCTYPE strukturell, auch hinter langem Prolog; „<!DOCTYPE“ im Inhalt bleibt erlaubt', static function (): void {
    require_once ABSPATH . 'plugins/cms-importer/includes/class-admin.php';
    $admin = CMS_Importer_Admin::instance();
    $check = new ReflectionMethod($admin, 'validate_import_payload_file');
    $validate = static function (string $content) use ($admin, $check): ?string {
        $file = tempnam(sys_get_temp_dir(), 'cms-wxr-doctype-');
        file_put_contents($file, $content);
        try {
            return $check->invoke($admin, $file, 'xml');
        } finally {
            @unlink($file);
        }
    };
    $block = 'Import-Datei wurde blockiert: XML-DOCTYPE ist aus Sicherheitsgründen nicht erlaubt.';
    $channel = '<channel><title>T</title><link>https://example.test/</link><wp:wxr_version>1.2</wp:wxr_version>%s</channel>';
    $body = '<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/">' . sprintf($channel, '') . '</rss>';

    T::same($block, $validate('<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY x "I">]>' . $body), 'kurze DOCTYPE wird gesperrt');
    T::same($block, $validate('<?xml version="1.0"?><!--' . str_repeat('A', 300000) . '--><!DOCTYPE rss [<!ENTITY x "I">]>' . $body), 'DOCTYPE hinter 300 KB Kommentar wird gesperrt');
    T::same($block, $validate('<?xml version="1.0"?>' . str_repeat(' ', 300000) . '<!DOCTYPE rss SYSTEM "x.dtd">' . $body), 'DOCTYPE hinter 300 KB Leerraum wird gesperrt');
    $cdata = '<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/">'
        . sprintf($channel, '<item><title>Code</title><description><![CDATA[Beispiel: <!DOCTYPE html><html></html>]]></description></item>') . '</rss>';
    T::same(null, $validate('<?xml version="1.0"?>' . $cdata), '„<!DOCTYPE“ als Text in CDATA ist keine DOCTYPE');
    T::same(null, $validate('<?xml version="1.0"?>' . $body), 'gültige WXR ohne DOCTYPE geht durch');
    T::same(null, $validate('{"redirections":[]}'), 'JSON-Inhalt in .xml bleibt erlaubt (Rückfall auf Textsuche)');
    T::same($block, $validate('xx <!DOCTYPE rss><rss/>'), 'nicht lesbarer Prolog mit DOCTYPE: Rückfall auf Textsuche sperrt wie bisher');
});
