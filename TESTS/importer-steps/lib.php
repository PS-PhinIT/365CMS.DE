<?php
/**
 * Gemeinsame Umgebung der Suite `importer-steps` (4.3.0, W4.1): Konstanten, Autoloader, Importer-Klassen, WXR-Erzeuger und
 * Test-Datenbank mit vollständigem Schema. Genutzt von `run.php` und vom HTTP-Frontend `front.php` (Abnahme `http.php`).
 * `CMS_IMPORT_SITE_DIR` setzt das Arbeitsverzeichnis (Kindprozesse teilen es mit dem Elternprozess, der es aufräumt).
 */

declare(strict_types=1);

$siteDir = (string) (getenv('CMS_IMPORT_SITE_DIR') ?: sys_get_temp_dir() . '/cms-importer-steps-' . getmypid());
$ownsSiteDir = getenv('CMS_IMPORT_SITE_DIR') === false;
@mkdir($siteDir . '/plugin/reports', 0775, true);
@mkdir($siteDir . '/uploads/import', 0775, true);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', $siteDir . '/logs/');
define('SITE_URL', 'https://cms.example.test');
define('UPLOAD_PATH', $siteDir . '/uploads/');
define('UPLOAD_URL', '/uploads');
define('CMS_IMPORTER_PLUGIN_DIR', $siteDir . '/plugin/');
define('CMS_IMPORTER_VERSION', 'test');
@mkdir($siteDir . '/logs', 0775, true);
ini_set('error_log', $siteDir . '/logs/php.log'); // erwartete Fehlerprotokolle (Abbruchtests) nicht in die Ausgabe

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
require_once dirname(__DIR__) . '/lib/MariaDbTestDatabase.php';

$pluginDir = ABSPATH . 'plugins/cms-importer/';
require_once $pluginDir . 'includes/class-xml-parser.php';
Mutant::load($pluginDir . 'includes/class-importer.php');

register_shutdown_function(static function () use ($siteDir, $ownsSiteDir): void {
    if ($ownsSiteDir && is_dir($siteDir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($siteDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($siteDir);
    }
});

use CMS\Database;
use CMS\SchemaManager;
use CMS\Services\SEO\SeoMetaRepository;

/**
 * WXR mit `$posts` Beiträgen, `$pages` Seiten und `$others` Einträgen eines eigenen Typs; jeder dritte Beitrag hat einen
 * Kommentar, jeder fünfte ein unbekanntes Meta-Feld (Bericht), jeder siebte ist ein Entwurf.
 */
function importerWxr(int $posts, int $pages = 0, int $others = 0, string $titlePrefix = 'Beitrag'): string
{
    $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/"'
        . ' xmlns:wfw="http://wellformedweb.org/CommentAPI/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/">'
        . "<channel><title>Testseite</title><link>https://wp.example.test</link><language>de-DE</language>"
        . '<wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>https://wp.example.test</wp:base_site_url><wp:base_blog_url>https://wp.example.test</wp:base_blog_url>'
        . "<wp:author><wp:author_id>1</wp:author_id><wp:author_login><![CDATA[redaktion]]></wp:author_login><wp:author_display_name><![CDATA[Redaktion]]></wp:author_display_name></wp:author>\n";
    $id = 100;
    $item = static function (string $type, int $n, string $title) use (&$id): string {
        $id++;
        $day = sprintf('2025-%02d-%02d 10:%02d:00', 1 + $n % 12, 1 + $n % 28, $n % 60);
        $status = $type === 'post' && $n % 7 === 0 ? 'draft' : 'publish';
        $xml = '<item><title><![CDATA[' . $title . ']]></title><link>https://wp.example.test/?p=' . $id . '</link>'
            . '<pubDate>Mon, 06 Jan 2025 10:00:00 +0000</pubDate><dc:creator><![CDATA[redaktion]]></dc:creator>'
            . '<guid isPermaLink="false">https://wp.example.test/?p=' . $id . '</guid><description></description>'
            . '<content:encoded><![CDATA[<h2>Abschnitt ' . $n . '</h2><p>Text von ' . htmlspecialchars($title) . ' mit <strong>Auszeichnung</strong>.</p><p>Zweiter Absatz.</p>]]></content:encoded>'
            . '<excerpt:encoded><![CDATA[Kurztext ' . $n . ']]></excerpt:encoded>'
            . '<wp:post_id>' . $id . '</wp:post_id><wp:post_date><![CDATA[' . $day . ']]></wp:post_date><wp:post_date_gmt><![CDATA[' . $day . ']]></wp:post_date_gmt>'
            . '<wp:post_modified><![CDATA[' . $day . ']]></wp:post_modified><wp:post_modified_gmt><![CDATA[' . $day . ']]></wp:post_modified_gmt>'
            . '<wp:comment_status><![CDATA[open]]></wp:comment_status><wp:ping_status><![CDATA[closed]]></wp:ping_status>'
            . '<wp:post_name><![CDATA[' . strtolower($type) . '-' . $n . ']]></wp:post_name><wp:status><![CDATA[' . $status . ']]></wp:status>'
            . '<wp:post_parent>0</wp:post_parent><wp:menu_order>0</wp:menu_order><wp:post_type><![CDATA[' . $type . ']]></wp:post_type>'
            . '<wp:post_password><![CDATA[]]></wp:post_password><wp:is_sticky>0</wp:is_sticky>';
        if ($type === 'post') {
            $xml .= '<category domain="category" nicename="kategorie-' . ($n % 4) . '"><![CDATA[Kategorie ' . ($n % 4) . ']]></category>'
                . '<category domain="post_tag" nicename="tag-' . ($n % 9) . '"><![CDATA[Tag ' . ($n % 9) . ']]></category>';
        }
        if ($n % 5 === 0) {
            $xml .= '<wp:postmeta><wp:meta_key><![CDATA[legacy_field_' . ($n % 3) . ']]></wp:meta_key><wp:meta_value><![CDATA[Wert ' . $n . ']]></wp:meta_value></wp:postmeta>';
        }
        if ($type === 'post' && $n % 3 === 0) {
            $xml .= '<wp:comment><wp:comment_id>' . (10000 + $id) . '</wp:comment_id><wp:comment_author><![CDATA[Leser ' . $n . ']]></wp:comment_author>'
                . '<wp:comment_author_email><![CDATA[leser' . $n . '@example.test]]></wp:comment_author_email><wp:comment_author_url></wp:comment_author_url>'
                . '<wp:comment_author_IP><![CDATA[192.0.2.1]]></wp:comment_author_IP><wp:comment_date><![CDATA[' . $day . ']]></wp:comment_date>'
                . '<wp:comment_date_gmt><![CDATA[' . $day . ']]></wp:comment_date_gmt><wp:comment_content><![CDATA[Kommentar zu ' . $n . ']]></wp:comment_content>'
                . '<wp:comment_approved><![CDATA[1]]></wp:comment_approved><wp:comment_type><![CDATA[comment]]></wp:comment_type>'
                . '<wp:comment_parent>0</wp:comment_parent><wp:comment_user_id>0</wp:comment_user_id></wp:comment>';
        }

        return $xml . "</item>\n";
    };
    for ($n = 1; $n <= $posts; $n++) {
        $out .= $item('post', $n, $titlePrefix . ' ' . $n);
    }
    for ($n = 1; $n <= $pages; $n++) {
        $out .= $item('page', $n, 'Seite ' . $n);
    }
    for ($n = 1; $n <= $others; $n++) {
        $out .= $item('event', $n, 'Termin ' . $n);
    }

    return $out . "</channel></rss>\n";
}

/** Frische Datenbank mit vollständigem Schema und Importer-Tabellen, als Singleton `CMS\Database`. */
function importerDb(): MariaDbTestDatabase
{
    $db = MariaDbTestDatabase::create();
    $pdo = $db->getPdo();
    foreach (SchemaManager::getSchemaQueries('cms_', 'utf8mb4') as $sql) {
        $pdo->exec($sql);
    }
    // seo_meta legt SeoMetaRepository einmal je Prozess an (Database::runSchemaOnce(), Merker in CMS/cache); für jede frische
    // Test-Datenbank daher direkt.
    $seo = (new ReflectionClass(SeoMetaRepository::class))->newInstanceWithoutConstructor();
    (function () use ($db): void {
        $this->db = $db;
        $this->prefix = 'cms_';
        $this->ensureSeoMetaTable();
    })->call($seo);
    (new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db);
    CMS_Importer_DB::create_tables();

    return $db;
}

/** Datei im Import-Ordner, geparst. @return array{0: string, 1: array} */
function importerFile(string $name, string $xml): array
{
    $path = UPLOAD_PATH . 'import/' . $name;
    file_put_contents($path, $xml);
    $parsed = (new CMS_Importer_XML_Parser())->parse($path);
    if (!empty($parsed['errors'])) {
        throw new RuntimeException('WXR ungültig: ' . implode('; ', $parsed['errors']));
    }

    return [$path, $parsed];
}
