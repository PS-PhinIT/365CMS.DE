<?php
/**
 * Link-Beziehungen und Linkregel für gekennzeichnete Beiträge (4.3.5, L-01/L-02/L-07/S-01/S-05/S-06; Plan DOC_PLAN/v4.3.5).
 *
 * - Eine `rel`-Allowlist (`LinkRelPolicy::ALLOWED_REL`) für Server-Sanitizer, Purifier und Client-Sanitizer
 *   (`editor-init.js`); `sponsored` und `ugc` überstehen Speichern und Rendern, Altinhalte rendern byte-gleich.
 * - `LinkRelPolicy::isExternal()` stimmt mit `PurifierService::isForeignUrl()` überein (nur SITE_URL konfiguriert).
 * - `SponsoredContentService` (Speicherung in `_cms.sponsored`), Speicherfilter mit DB-Rückfall, Kernhelfer.
 * - `SponsoredLinkPolicy` nach `content_render` im Router und im Feed: externe Links gekennzeichneter Beiträge
 *   bekommen `sponsored` (+ `nofollow` nach Einstellung), idempotent, ohne Kennzeichnung byte-gleich.
 *
 * Datenbank: SQLite im Speicher (nur `posts`). Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/link-rel/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('SITE_URL', 'https://example.test');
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
require_once ABSPATH . 'assets/htmlpurifier/HTMLPurifier.auto.php';
require_once ABSPATH . 'includes/functions/sponsored-content.php';

use CMS\Hooks;
use CMS\Services\Content\LinkContext;
use CMS\Services\Content\LinkRelPolicy;
use CMS\Services\Content\SponsoredContentService;
use CMS\Services\Content\SponsoredLinkPolicy;
use CMS\Services\EditorJs\EditorJsHtmlSanitizer;
use CMS\Services\FeatureHooks\SponsoredContentHooks;
use CMS\Services\PurifierService;

T::$verbose = in_array('-v', $argv ?? [], true);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    T::info('pdo_sqlite fehlt: Suite übersprungen');
    T::finish();
}

final class LinkRelTestDatabase extends \CMS\Database
{
    public PDO $sqlite;
    public int $queries = 0;

    public function __construct()
    {
        $this->prefix = 'cms_';
        $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
        $this->sqlite->exec('CREATE TABLE cms_posts (id INTEGER PRIMARY KEY, title TEXT, status TEXT DEFAULT \'draft\', author_id INTEGER DEFAULT 1, post_meta_json TEXT)');
        $this->sqlite->exec('CREATE TABLE cms_settings (option_name TEXT, option_value TEXT, autoload INTEGER)');
    }

    public function prepare(string $sql): \PDOStatement|false
    {
        return $this->sqlite->prepare($sql);
    }

    public function execute(string $sql, array $params = []): \PDOStatement
    {
        $this->queries++;
        $stmt = $this->prepare($sql);
        $stmt->execute(array_values($params));

        return $stmt;
    }
}

$db = new LinkRelTestDatabase();
(new ReflectionProperty(\CMS\Database::class, 'instance'))->setValue(null, $db);

/** Einstellung im Options-Cache setzen (ohne Datenbank). */
function linkRelSetOption(string $name, ?string $value): void
{
    $store = \CMS\Services\OptionStore::getInstance();
    $reflection = new ReflectionObject($store);
    $values = $reflection->getProperty('values');
    $current = $values->getValue($store);
    $current[$name] = $value;
    $values->setValue($store, $current);
    $reflection->getProperty('autoloaded')->setValue($store, true);
    $reflection->getProperty('complete')->setValue($store, true);
}

function linkRelSponsoredJson(array $extra = [], array $template = []): string
{
    return (string) json_encode($template + ['_cms' => ['sponsored' => ['enabled' => true] + $extra]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

linkRelSetOption(SponsoredLinkPolicy::SETTING_ADD_NOFOLLOW, null);

// ───────────────────────────── L-01: eine Allowlist ─────────────────────────────

T::run('L-01: eine rel-Allowlist für PHP, Purifier und JavaScript', static function (): void {
    T::same(
        ['nofollow', 'sponsored', 'ugc', 'noopener', 'noreferrer', 'external', 'author', 'bookmark', 'license', 'tag'],
        LinkRelPolicy::ALLOWED_REL,
        'ALLOWED_REL entspricht D435-03'
    );
    T::check(!in_array('follow', LinkRelPolicy::ALLOWED_REL, true) && !in_array('dofollow', LinkRelPolicy::ALLOWED_REL, true), 'follow/dofollow sind keine Tokens');

    $js = (string) file_get_contents(ABSPATH . 'assets/js/editor-init.js');
    T::check(preg_match('/var CMS_ALLOWED_REL = \[([^\]]*)\];/', $js, $match) === 1, 'editor-init.js definiert CMS_ALLOWED_REL');
    preg_match_all("/'([a-z]+)'/", $match[1] ?? '', $tokens);
    T::same(LinkRelPolicy::ALLOWED_REL, $tokens[1] ?? [], 'JS-Liste gleich PHP-Liste (Reihenfolge eingeschlossen)');
    T::check(str_contains($js, 'CMS_ALLOWED_REL.indexOf(token) !== -1'), 'Client-Sanitizer nutzt CMS_ALLOWED_REL');
    T::check(preg_match("/\['noopener', 'noreferrer', 'nofollow', 'external'/", $js) !== 1, 'keine zweite, abweichende rel-Liste im Client');
    T::check(str_contains($js, 'window.CmsEditorLinkRel = Object.freeze('), 'Liste für das Link-Panel bereitgestellt');

    $purifierSource = (string) file_get_contents(ABSPATH . 'core/Services/PurifierService.php');
    T::check(str_contains($purifierSource, "'Attr.AllowedRel', Content\\LinkRelPolicy::ALLOWED_REL"), 'Purifier nutzt dieselbe Quelle');
    $sanitizerSource = (string) file_get_contents(ABSPATH . 'core/Services/EditorJs/EditorJsHtmlSanitizer.php');
    T::check(str_contains($sanitizerSource, 'LinkRelPolicy::normalizeRel(') && !str_contains($sanitizerSource, "'bookmark'"), 'Server-Sanitizer nutzt dieselbe Quelle');
});

T::run('L-01: sanitizeInline (Speichern und Rendern) – sponsored/ugc bleiben, Altinhalte byte-gleich', static function (): void {
    $cases = [
        '<a href="https://ext.example/x" rel="sponsored nofollow">x</a>' => '<a href="https://ext.example/x" target="_blank" rel="sponsored nofollow noopener noreferrer">x</a>',
        '<a href="https://ext.example/x" rel="ugc">x</a>' => '<a href="https://ext.example/x" target="_blank" rel="ugc noopener noreferrer">x</a>',
        '<a href="https://example.test/intern">x</a>' => '<a href="https://example.test/intern" target="_blank" rel="noopener noreferrer">x</a>',
        '<a href="/intern" target="_self" rel="nofollow">x</a>' => '<a href="/intern" target="_self" rel="nofollow">x</a>',
        '<a href="https://ext.example/x" target="_blank" rel="noopener noreferrer nofollow">x</a>' => '<a href="https://ext.example/x" target="_blank" rel="noopener noreferrer nofollow">x</a>',
        '<a href="https://ext.example/x" data-x="1" class="c" rel="external nofollow">x</a>' => '<a href="https://ext.example/x" target="_blank" rel="external nofollow noopener noreferrer">x</a>',
        '<a href="//ext.example/x">x</a>' => '<a href="//ext.example/x">x</a>',
        '<a href="https://ext.example/x" rel="follow foo">x</a>' => '<a href="https://ext.example/x" target="_blank" rel="noopener noreferrer">x</a>',
        '<a href="/intern" rel="follow dofollow">x</a>' => '<a href="/intern">x</a>',
        '<a href="https://ext.example/x" rel="SPONSORED  Sponsored ugc">x</a>' => '<a href="https://ext.example/x" target="_blank" rel="sponsored ugc noopener noreferrer">x</a>',
        '<a href="javascript:alert(1)" rel="sponsored">x</a>' => 'x',
        '<a href="java&#x09;script:alert(1)">x</a>' => 'x',
        '<a href="https://ext.example/x" onmouseover="alert(1)" style="color:red" rel="sponsored">x</a>' => '<a href="https://ext.example/x" target="_blank" rel="sponsored noopener noreferrer">x</a>',
    ];
    foreach ($cases as $input => $expected) {
        $once = EditorJsHtmlSanitizer::sanitizeInline($input);
        T::same($expected, $once, 'sanitizeInline: ' . $input);
        T::same($once, EditorJsHtmlSanitizer::sanitizeInline($once), 'idempotent: ' . $input);
    }
});

T::run('Q-01: Link-title ist auch serverseitig reiner Text mit höchstens 160 Zeichen', static function (): void {
    $long = str_repeat('ä', 100) . str_repeat('b', 100000);
    $out = EditorJsHtmlSanitizer::sanitizeInline('<a href="https://ext.example/x" title="' . $long . '">x</a>');
    T::check(preg_match('/title="([^"]*)"/u', $out, $m) === 1, 'title bleibt erhalten', $out);
    T::same(160, mb_strlen(html_entity_decode($m[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'title auf 160 Zeichen gekürzt (Multibyte-sicher)');
    T::same(str_repeat('ä', 100) . str_repeat('b', 60), html_entity_decode($m[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'Kürzung schneidet keine Zeichen an');
    T::same($out, EditorJsHtmlSanitizer::sanitizeInline($out), 'idempotent nach Kürzung');

    $html = EditorJsHtmlSanitizer::sanitizeInline('<a href="https://ext.example/x" title="&lt;b&gt;Fett&lt;/b&gt; Hinweis">x</a>');
    T::check(str_contains($html, 'title="Fett Hinweis"'), 'HTML im title wird zu reinem Text', $html);

    $short = '<a href="https://ext.example/x" title="Genau so" target="_blank" rel="noopener noreferrer">x</a>';
    T::same($short, EditorJsHtmlSanitizer::sanitizeInline($short), 'kurzer title bleibt byte-gleich');

    $blank = EditorJsHtmlSanitizer::sanitizeInline('<a href="https://ext.example/x" title="' . str_repeat(' ', 200) . '">x</a>');
    T::check(!str_contains($blank, 'title='), 'leerer title entfällt', $blank);
});

T::run('L-01: Speichern (EditorJsSanitizer), Rendern (EditorJsRenderer) und WXR-Normalisierung behalten sponsored', static function (): void {
    $json = (string) json_encode(['blocks' => [
        ['type' => 'paragraph', 'data' => ['text' => 'A <a href="https://ext.example/x" rel="sponsored">x</a> und <a href="https://ext.example/y" rel="ugc nofollow">y</a>']],
    ]]);
    $saved = (new \CMS\Services\EditorJs\EditorJsSanitizer())->sanitize($json);
    T::check(str_contains($saved, 'rel=\"sponsored noopener noreferrer\"') || str_contains($saved, 'rel=\\"sponsored noopener noreferrer\\"'), 'gespeichertes JSON enthält sponsored', $saved);
    $html = \CMS\Services\EditorJsRenderer::getInstance()->render($saved);
    T::check(str_contains($html, '<a href="https://ext.example/x" target="_blank" rel="sponsored noopener noreferrer">x</a>'), 'Rendern behält sponsored', $html);
    T::check(str_contains($html, 'rel="ugc nofollow noopener noreferrer"'), 'Rendern behält ugc', $html);

    $legacy = (string) json_encode(['blocks' => [
        ['type' => 'paragraph', 'data' => ['text' => 'Alt <a href="https://ext.example/x" target="_blank" rel="noopener noreferrer nofollow">x</a> <a href="/i">i</a>']],
    ]]);
    $legacyHtml = \CMS\Services\EditorJsRenderer::getInstance()->render($legacy);
    T::check(str_contains($legacyHtml, '<a href="https://ext.example/x" target="_blank" rel="noopener noreferrer nofollow">x</a> <a href="/i">i</a>'), 'Altinhalt rendert byte-gleich (Reihenfolge bleibt)', $legacyHtml);

    $normalized = \CMS\Services\EditorJs\EditorJsContentNormalizer::normalize('<p>Import <a href="https://partner.example/" rel="sponsored">Partner</a></p>');
    $text = (string) ($normalized['blocks'][0]['data']['text'] ?? '');
    T::check(str_contains($text, 'rel="sponsored'), 'WXR-/HTML-Import behält rel="sponsored"', $text);
});

T::run('L-01: Purifier-Profile unverändert (UGC-Profile ergänzen nofollow ugc, default behält sponsored)', static function (): void {
    $purifier = PurifierService::getInstance();
    $default = $purifier->purify('<p><a href="https://ext.example/x" rel="sponsored">x</a></p>', 'default');
    T::check(str_contains($default, 'rel="sponsored noreferrer noopener"') || str_contains($default, 'rel="sponsored noopener noreferrer"'), 'default: sponsored bleibt, _blank-Schutz ergänzt', $default);
    $ugc = $purifier->purify('<p><a href="https://ext.example/x">x</a></p>', 'strict');
    T::check(str_contains($ugc, 'nofollow') && str_contains($ugc, 'ugc'), 'strict (UGC): nofollow ugc an fremden Links', $ugc);
    $own = $purifier->purify('<p><a href="https://example.test/x">x</a></p>', 'strict');
    T::check(!str_contains($own, 'nofollow'), 'strict (UGC): eigene Domain ohne nofollow', $own);
});

// ───────────────────────────── L-02: LinkRelPolicy ─────────────────────────────

T::run('L-02: normalizeRel und ensureTokens', static function (): void {
    T::same('', LinkRelPolicy::normalizeRel(''), 'leer bleibt leer');
    T::same('noopener noreferrer', LinkRelPolicy::normalizeRel('', true), '_blank ergänzt noopener noreferrer');
    T::same('ugc sponsored nofollow', LinkRelPolicy::normalizeRel('UGC foo sponsored  nofollow ugc'), 'klein, ohne Dubletten, Reihenfolge der Eingabe');
    T::same('noopener noreferrer nofollow', LinkRelPolicy::normalizeRel('noopener noreferrer nofollow', true), 'keine Sortierung');

    T::same('noopener noreferrer sponsored nofollow', LinkRelPolicy::ensureTokens('noopener noreferrer', ['sponsored', 'nofollow']), 'fehlende Tokens hinten, Reihenfolge sponsored, nofollow');
    T::same('ugc noopener noreferrer sponsored nofollow', LinkRelPolicy::ensureTokens('ugc noopener noreferrer', ['sponsored', 'nofollow']), 'Vorrangtabelle: ugc bleibt vorn');
    T::same('nofollow Sponsored', LinkRelPolicy::ensureTokens('nofollow Sponsored', ['sponsored', 'nofollow']), 'nichts fehlt → Eingabe unverändert (auch Schreibweise)');
    T::same('sponsored', LinkRelPolicy::ensureTokens('', ['sponsored', 'follow', 'javascript:']), 'nur erlaubte Tokens werden ergänzt');
    $twice = LinkRelPolicy::ensureTokens(LinkRelPolicy::ensureTokens('x-plugin', ['sponsored', 'nofollow']), ['sponsored', 'nofollow']);
    T::same('x-plugin sponsored nofollow', $twice, 'idempotent; fremde Tokens werden nicht entfernt');
});

T::run('L-02: isExternal – Fälle aus Q-01, gleich wie PurifierService::isForeignUrl', static function (): void {
    LinkRelPolicy::resetSiteHosts();
    T::same(['example.test'], LinkRelPolicy::siteHosts(), 'ohne Laufzeit-Host gilt nur SITE_URL');

    $cases = [
        'https://ext.example/x' => true,
        'http://ext.example' => true,
        'HTTPS://EXT.EXAMPLE/X' => true,
        '//ext.example/x' => true,
        'https://example.test/intern' => false,
        'HTTPS://Example.Test/intern' => false,
        'https://example.test:8443/x' => false,
        'https://www.example.test/' => true,
        'https://example.test.evil.example/' => true,
        'https://example.test@evil.example/' => true,
        'https://evil.example#@example.test' => true,
        'https://&#101;xt.example/' => true,
        'https://&#101;xample.test/' => false,
        'mailto:info@ext.example' => false,
        'tel:+491234' => false,
        '#anker' => false,
        '/intern' => false,
        './relativ' => false,
        '../relativ' => false,
        'relativ/pfad' => false,
        'javascript:alert(1)' => false,
        '' => false,
    ];
    $purifier = PurifierService::getInstance();
    $foreign = new ReflectionMethod($purifier, 'isForeignUrl');
    foreach ($cases as $href => $expected) {
        T::same($expected, LinkRelPolicy::isExternal($href), 'isExternal(' . $href . ')');
        T::same($foreign->invoke($purifier, $href), LinkRelPolicy::isExternal($href), 'wie isForeignUrl: ' . $href);
    }

    T::check(LinkRelPolicy::isExternal('\\\\evil.example/x'), 'Backslashes wie Browser: \\\\host ist protokollrelativ');
    T::check(LinkRelPolicy::isExternal("ht\ttps://evil.example/"), 'Tab im Schema wird wie im Browser entfernt');
    T::check(LinkRelPolicy::isExternal('https:///'), 'http(s) ohne Host gilt vorsichtshalber als extern');
});

T::run('L-02: isExternal kennt den Host der Laufzeit-Basis-URL', static function (): void {
    if (!function_exists('cms_runtime_base_url')) {
        eval('function cms_runtime_base_url(string $path = ""): string { return "https://hub.example.test/"; }');
    }
    LinkRelPolicy::resetSiteHosts();
    T::same(['example.test', 'hub.example.test'], LinkRelPolicy::siteHosts(), 'SITE_URL und Laufzeit-Host');
    T::check(!LinkRelPolicy::isExternal('https://hub.example.test/x'), 'Laufzeit-Host ist intern');
    LinkRelPolicy::resetSiteHosts();
});

T::run('L-02: transformAnchors – nur rel an HTML-<a href>, sonst byte-gleich', static function (): void {
    $html = '<p>Hi&nbsp;<a href="https://ext.example/x?a=1&amp;b=2" target="_blank" rel="noopener noreferrer">x</a></p><svg viewBox="0 0 10 10"><a href="https://svg.example/"><rect/></a></svg><details open><summary>s</summary></details>';
    $calls = [];
    $unchanged = LinkRelPolicy::transformAnchors($html, static function (string $href, string $rel, string $target) use (&$calls): ?string {
        $calls[] = [$href, $rel, $target];

        return null;
    });
    T::same($html, $unchanged, 'kein geänderter Link → Eingabe byte-gleich');
    T::same([['https://ext.example/x?a=1&b=2', 'noopener noreferrer', '_blank']], $calls, 'nur HTML-Links, href mit aufgelösten Entities, SVG-<a> ausgenommen');

    $changed = LinkRelPolicy::transformAnchors($html, static fn (string $href, string $rel): string => LinkRelPolicy::ensureTokens($rel, ['sponsored']));
    T::check(str_contains($changed, 'href="https://ext.example/x?a=1&amp;b=2" target="_blank" rel="noopener noreferrer sponsored"'), 'rel ergänzt, href unverändert escaped', $changed);
    T::check(str_contains($changed, 'Hi&nbsp;') && str_contains($changed, 'viewBox="0 0 10 10"'), '&nbsp; und viewBox bleiben', $changed);
    T::check(str_contains($changed, '<a href="https://svg.example/"><rect></rect></a>'), 'SVG-Link ohne rel', $changed);

    $stray = LinkRelPolicy::transformAnchors('<p>a</p></div></body><p><a href="https://ext.example/">b</a></p><script>var s="</a>";</script>', static fn (string $href, string $rel): string => 'sponsored');
    T::same('<p>a</p><p><a href="https://ext.example/" rel="sponsored">b</a></p><script>var s="</a>";</script>', $stray, 'verirrte End-Tags verlassen den Container nicht, Skripttext bleibt');
    T::same('kein Link', LinkRelPolicy::transformAnchors('kein Link', static fn (): string => 'x'), 'ohne <a schneller Ausstieg');
});

T::run('L-02: transformAnchors/insertAfterAnchors – tief verschachteltes HTML kostet keine Sekunden (Audit 4.3.6 XSS-01)', static function (): void {
    $deep = '<p><a href="https://ext.example/a">a</a></p>' . str_repeat('<div>', 50000) . '<a href="https://ext.example/b">b</a>' . str_repeat('</div>', 50000);
    $start = hrtime(true);
    $changed = LinkRelPolicy::transformAnchors($deep, static fn (string $href, string $rel): string => LinkRelPolicy::ensureTokens($rel, ['sponsored']));
    $seconds = (hrtime(true) - $start) / 1e9;
    T::check($seconds < 1.0, 'transformAnchors mit 50 000 verschachtelten <div>: unter 1 s', sprintf('%.2f s', $seconds));
    T::check(str_contains($changed, '<a href="https://ext.example/a" rel="sponsored">a</a>'), 'Link oberhalb der Grenze bekommt rel', substr($changed, 0, 200));
    T::check(substr_count($changed, '<a ') === substr_count($changed, 'rel="sponsored"') && str_contains($changed, 'b'), 'kein Link ohne rel: der Link unterhalb der Grenze bleibt nur als Text');
    $onlyDeep = str_repeat('<div>', 50000) . '<a href="https://ext.example/b">b</a>';
    $changedDeep = LinkRelPolicy::transformAnchors($onlyDeep, static fn (string $href, string $rel): string => LinkRelPolicy::ensureTokens($rel, ['sponsored']));
    T::check(!str_contains($changedDeep, '<a href="https://ext.example/b">'), 'auch wenn sich kein Link ändert, kommt kein tiefer Link ohne rel zurück');
    T::check(!\CMS\Services\Content\HtmlNestingGuard::exceeds($changed), 'Ausgabe ist höchstens 512 Ebenen tief');

    $start = hrtime(true);
    $sponsored = str_replace('">', '" rel="sponsored">', $deep);
    $marked = LinkRelPolicy::insertAfterAnchors($sponsored, 'cms-ad-marker', static fn (string $href, string $rel): ?string => str_contains($rel, 'sponsored') ? '(Werbung)' : null);
    $seconds = (hrtime(true) - $start) / 1e9;
    T::check($seconds < 1.0, 'insertAfterAnchors mit 50 000 verschachtelten <div>: unter 1 s', sprintf('%.2f s', $seconds));
    T::check(substr_count($marked, '<span class="cms-ad-marker">(Werbung)</span>') === substr_count($marked, 'rel="sponsored"') && str_contains($marked, '(Werbung)'), 'jeder verbliebene Werbelink bekommt den Hinweis');

    $moderate = str_repeat('<div>', 300) . '<a href="https://ext.example/">x</a>' . str_repeat('</div>', 300);
    T::same(str_replace('">x</a>', '" rel="sponsored">x</a>', $moderate), LinkRelPolicy::transformAnchors($moderate, static fn (): string => 'sponsored'), '300 Ebenen: unverändert bis auf rel');
});

// ───────────────────────────── S-01: Dienst und Speicherung ─────────────────────────────

T::run('S-01: normalizeStored übernimmt nur bekannte Schlüssel mit Typprüfung', static function (): void {
    $service = SponsoredContentService::getInstance();
    T::same(null, $service->normalizeStored(null), 'null → nicht gekennzeichnet');
    T::same(null, $service->normalizeStored(['enabled' => false, 'label' => 'werbung']), 'enabled=false → nicht gekennzeichnet');
    T::same(null, $service->normalizeStored(['enabled' => '1']), 'enabled muss bool true sein');

    $value = $service->normalizeStored([
        'enabled' => true,
        'label' => 'WERBUNG',
        'sponsor_name' => '<b>Beispiel</b> GmbH' . "\x07",
        'sponsor_url' => 'javascript:alert(1)',
        'disclosure' => str_repeat('x', 400),
        'set_by' => '12',
        'set_at' => '2026-12-27T10:15:00+01:00',
        'evil' => '<script>',
        'v' => 99,
    ]);
    T::same(['v', 'enabled', 'label', 'sponsor_name', 'sponsor_url', 'disclosure', 'set_by', 'set_at'], array_keys((array) $value), 'nur bekannte Schlüssel');
    T::same('werbung', $value['label'] ?? null, 'Label klein geschrieben aus der Liste');
    T::same('Beispiel GmbH', $value['sponsor_name'] ?? null, 'Sponsorname reiner Text');
    T::same('', $value['sponsor_url'] ?? null, 'javascript:-URL verworfen');
    T::same(300, mb_strlen((string) ($value['disclosure'] ?? '')), 'Hinweistext höchstens 300 Zeichen');
    T::same(0, $value['set_by'] ?? null, 'set_by nur als Ganzzahl');
    T::same(1, $value['v'] ?? null, 'Version 1');
    T::same('anzeige', $service->normalizeStored(['enabled' => true, 'label' => 'sponsored'])['label'] ?? null, 'unbekanntes Label → anzeige');

    foreach (['https://beispiel.example/', 'http://beispiel.example/a?b=1'] as $url) {
        T::same($url, $service->normalizeSponsorUrl($url), 'gültige Sponsor-URL: ' . $url);
    }
    foreach (['//beispiel.example/', 'ftp://beispiel.example/', 'https://user@beispiel.example/', 'https://beispiel.example/"onclick', 'https://' . str_repeat('a', 500) . '.example/'] as $url) {
        T::same('', $service->normalizeSponsorUrl($url), 'ungültige Sponsor-URL: ' . substr($url, 0, 40));
    }
});

T::run('S-01: mergeIntoMetaJson und Formularfelder', static function (): void {
    $service = SponsoredContentService::getInstance();
    $template = '{"subtitle":"Unterzeile","facts":["a","b"]}';
    $merged = (string) $service->mergeIntoMetaJson($template, ['enabled' => true, 'label' => 'werbung']);
    $decoded = json_decode($merged, true);
    T::same('Unterzeile', $decoded['subtitle'] ?? null, 'Vorlagenfelder bleiben');
    T::same('werbung', $decoded['_cms']['sponsored']['label'] ?? null, '_cms.sponsored geschrieben');
    T::same(null, $service->mergeIntoMetaJson('{"_cms":{"sponsored":{"enabled":true}}}', null), 'Entfernen ohne weitere Daten → null');
    T::same('{"_cms":{"future":1}}', $service->mergeIntoMetaJson('{"_cms":{"sponsored":{"enabled":true},"future":1}}', null), 'andere _cms-Schlüssel bleiben');
    T::same($template, $service->mergeIntoMetaJson($template, null), 'ohne Kennzeichnung bleibt die Vorlage gleich');
    T::same(null, $service->mergeIntoMetaJson('kaputt', null), 'ungültiges JSON wie leer');

    T::same(['present' => false, 'value' => null, 'error' => null], $service->normalizeInput(['sponsored_enabled' => '1']), 'ohne sponsored_present: nicht mitgeschickt');
    T::same(['present' => true, 'value' => null, 'error' => null], $service->normalizeInput(['sponsored_present' => '1']), 'Kästchen abgewählt → aus');
    $input = $service->normalizeInput(['sponsored_present' => '1', 'sponsored_enabled' => '1', 'sponsored_label' => 'gesponsert', 'sponsor_name' => 'Firma', 'sponsor_url' => 'javascript:x', 'set_by' => '7']);
    T::same('gesponsert', $input['value']['label'] ?? null, 'Label aus dem Formular');
    T::same('', $input['value']['sponsor_url'] ?? null, 'ungültige URL verworfen');
    T::check(is_string($input['error']) && $input['error'] !== '', 'Fehlermeldung für ungültige URL');
    T::same(0, $input['value']['set_by'] ?? null, 'set_by nie aus dem Formular');
});

T::run('S-01: Speicherfilter führt _cms nach der Vorlage zusammen, Rückfall aus der Datenbank', static function () use ($db): void {
    $db->sqlite->exec('DELETE FROM cms_posts');
    $stored = linkRelSponsoredJson(['label' => 'werbung', 'sponsor_name' => 'Alt GmbH', 'set_by' => 3, 'set_at' => '2026-01-01T00:00:00+00:00'], ['subtitle' => 'alt']);
    $stmt = $db->sqlite->prepare('INSERT INTO cms_posts (id, title, post_meta_json) VALUES (?, ?, ?)');
    $stmt->execute([10, 'Gesponsert', $stored]);
    $stmt->execute([11, 'Normal', '{"subtitle":"x"}']);

    $payload = ['post_meta_json' => '{"subtitle":"neu"}'];

    // Ohne Formulargruppe (Mitglieder-Entwurf, Plugin): _cms bleibt erhalten, Vorlage gewinnt.
    $kept = SponsoredContentHooks::filterSavePayload($payload, ['title' => 'x'], 10, 5);
    $decoded = json_decode((string) $kept['post_meta_json'], true);
    T::same('neu', $decoded['subtitle'] ?? null, 'Vorlagenfeld aus dem Formular');
    T::same('werbung', $decoded['_cms']['sponsored']['label'] ?? null, 'Kennzeichnung bleibt ohne sponsored_present');
    T::same(3, $decoded['_cms']['sponsored']['set_by'] ?? null, 'set_by unverändert');

    // Vorlage ohne Felder (null): _cms bleibt trotzdem.
    $nullTemplate = SponsoredContentHooks::filterSavePayload(['post_meta_json' => null], [], 10, 5);
    T::same('werbung', json_decode((string) $nullTemplate['post_meta_json'], true)['_cms']['sponsored']['label'] ?? null, 'ohne Vorlagenfelder bleibt _cms erhalten');

    // Formular: unveränderte Angaben behalten set_by/set_at.
    $same = SponsoredContentHooks::filterSavePayload($payload, ['sponsored_present' => '1', 'sponsored_enabled' => '1', 'sponsored_label' => 'werbung', 'sponsor_name' => 'Alt GmbH'], 10, 5);
    T::same(3, json_decode((string) $same['post_meta_json'], true)['_cms']['sponsored']['set_by'] ?? null, 'gleiche Angaben → set_by bleibt');

    // Formular: geänderte Angaben stempeln neu.
    $changed = SponsoredContentHooks::filterSavePayload($payload, ['sponsored_present' => '1', 'sponsored_enabled' => '1', 'sponsored_label' => 'anzeige', 'sponsor_name' => 'Neu AG', 'set_by' => 99], 10, 5);
    $changedValue = json_decode((string) $changed['post_meta_json'], true)['_cms']['sponsored'] ?? [];
    T::same(['anzeige', 'Neu AG', 5], [$changedValue['label'] ?? null, $changedValue['sponsor_name'] ?? null, $changedValue['set_by'] ?? null], 'neue Angaben, set_by vom Server');
    T::check(strtotime((string) ($changedValue['set_at'] ?? '')) !== false, 'set_at gesetzt');
    T::same(['id' => 10, 'present' => true], array_intersect_key((array) SponsoredContentHooks::lastDecision(), ['id' => 1, 'present' => 1]), 'Entscheidung für Folgeschritte abrufbar');

    // Formular: abgewählt → entfernt, Vorlage bleibt.
    $off = SponsoredContentHooks::filterSavePayload($payload, ['sponsored_present' => '1'], 10, 5);
    T::same('{"subtitle":"neu"}', $off['post_meta_json'], 'abgewählt → _cms.sponsored entfernt');

    // Nicht gekennzeichneter Beitrag ohne Formulargruppe: Payload unangetastet.
    T::same($payload, SponsoredContentHooks::filterSavePayload($payload, [], 11, 5), 'ohne Kennzeichnung bleibt post_meta_json byte-gleich');
    T::same(['post_meta_json' => null], SponsoredContentHooks::filterSavePayload(['post_meta_json' => null], [], 0, 5), 'neuer Beitrag ohne Kennzeichnung: null bleibt');

    // Neuer Beitrag mit Kennzeichnung.
    $new = SponsoredContentHooks::filterSavePayload(['post_meta_json' => null], ['sponsored_present' => '1', 'sponsored_enabled' => '1'], 0, 8);
    T::same('anzeige', json_decode((string) $new['post_meta_json'], true)['_cms']['sponsored']['label'] ?? null, 'neuer Beitrag: Standard-Label anzeige');

    $source = (string) file_get_contents(ABSPATH . 'core/Services/FeatureHooks/Registry.php');
    T::check(str_contains($source, 'SponsoredContentHooks::class'), 'Hooks im Registry eingetragen');
});

T::run('S-01/S-05: Lesen per Zeile, per ID (Cache) und Filter cms_post_sponsorship', static function () use ($db): void {
    $service = SponsoredContentService::getInstance();
    $service->forgetCache();
    T::same('werbung', $service->fromRow(['id' => 10, 'post_meta_json' => linkRelSponsoredJson(['label' => 'werbung'])])['label'] ?? null, 'fromRow liest _cms.sponsored');
    T::same(null, $service->fromRow((object) ['id' => 10]), 'Zeile ohne Spalte → nicht gekennzeichnet (keine Abfrage)');
    T::same(null, $service->fromRow(['post_meta_json' => '{"_cms":"kaputt"}']), 'kaputter Block → nicht gekennzeichnet');

    $before = $db->queries;
    T::check($service->forContent('post', 10) !== null, 'forContent lädt per ID');
    $service->forContent('post', 10);
    T::same(1, $db->queries - $before, 'Cache pro Anfrage: eine Abfrage');
    T::same(null, $service->forContent('page', 10), 'Seiten in 4.3.5 nicht unterstützt (typoffen vorbereitet)');
    T::same(1, $db->queries - $before, 'unbekannter Typ ohne Abfrage');

    $filter = static fn (mixed $value): mixed => $value === null ? ['enabled' => true, 'label' => 'gesponsert', 'evil' => 1] : null;
    Hooks::addFilter('cms_post_sponsorship', $filter);
    T::same('gesponsert', cms_post_sponsorship(['post_meta_json' => null])['label'] ?? null, 'Filter kann kennzeichnen (Ergebnis normalisiert)');
    T::check(!isset(cms_post_sponsorship(['post_meta_json' => null])['evil']), 'Filter-Rückgabe ohne fremde Schlüssel');
    T::same(null, cms_post_sponsorship(['post_meta_json' => linkRelSponsoredJson()]), 'Filter kann Kennzeichnung entfernen');
    Hooks::removeFilter('cms_post_sponsorship', $filter);
});

T::run('S-05: cms_post_sponsored_badge – escaped, DE/EN, Hinweiskasten', static function (): void {
    T::same('', cms_post_sponsored_badge(['post_meta_json' => null]), 'ohne Kennzeichnung leer');
    $row = ['post_meta_json' => linkRelSponsoredJson(['label' => 'werbung', 'sponsor_name' => 'A&B "GmbH"', 'sponsor_url' => 'https://ab.example/?x=1&y=2'])];
    T::same('<span class="cms-sponsored-badge cms-sponsored-badge--list">Werbung</span>', cms_post_sponsored_badge($row, 'list', 'de'), 'Badge DE');
    T::same('<span class="cms-sponsored-badge cms-sponsored-badge--card">Advertising</span>', cms_post_sponsored_badge($row, 'card', 'en'), 'Badge EN');
    T::same('<span class="cms-sponsored-badge cms-sponsored-badge--x">Anzeige</span>', cms_post_sponsored_badge(['post_meta_json' => linkRelSponsoredJson()], '"><x', 'de'), 'Kontext bereinigt, Standard-Label');

    $notice = cms_post_sponsored_badge($row, 'notice', 'de');
    T::check(str_contains($notice, '<strong class="cms-sponsored-notice__label">Werbung</strong>'), 'Hinweiskasten mit Label', $notice);
    T::check(str_contains($notice, 'Zusammenarbeit mit <a href="https://ab.example/?x=1&amp;y=2" rel="sponsored noopener nofollow">A&amp;B &quot;GmbH&quot;</a>.'), 'Sponsor escaped und verlinkt (sponsored noopener nofollow)', $notice);
    T::check(str_contains(cms_post_sponsored_badge(['post_meta_json' => linkRelSponsoredJson()], 'notice', 'en'), 'This post is a paid partnership.'), 'allgemeiner Hinweis EN');
    T::check(str_contains(cms_post_sponsored_badge(['post_meta_json' => linkRelSponsoredJson(['disclosure' => 'Eigener "Text" & mehr'])], 'notice', 'de'), 'Eigener &quot;Text&quot; &amp; mehr'), 'eigener Hinweistext escaped');

    $filter = static fn (string $html, array $sponsorship, mixed $post, string $context): string => $context === 'list' ? '<em>x</em>' : $html;
    Hooks::addFilter('cms_sponsored_badge_html', $filter);
    T::same('<em>x</em>', cms_post_sponsored_badge($row, 'list', 'de'), 'Filter cms_sponsored_badge_html');
    Hooks::removeFilter('cms_sponsored_badge_html', $filter);

    foreach (['de', 'en'] as $locale) {
        $yaml = (string) file_get_contents(ABSPATH . 'lang/' . $locale . '.yaml');
        foreach (['theme.post.sponsored.anzeige', 'theme.post.sponsored.werbung', 'theme.post.sponsored.gesponsert', 'theme.post.sponsored.disclosure', 'theme.post.sponsored.disclosure_generic', 'theme.post.update_badge', 'posts.sponsored.error_url'] as $key) {
            T::check(str_contains($yaml, '  "' . $key . '": '), $locale . '.yaml: ' . $key);
        }
    }
    T::check(str_contains((string) file_get_contents(ABSPATH . 'includes/functions.php'), "'/functions/sponsored-content.php'"), 'Helfer werden geladen');
});

// ───────────────────────────── S-06: Linkregel ─────────────────────────────

/** Gerenderter Beitrag mit Inline-Links und Block-URLs. */
function linkRelRenderedPost(): string
{
    return \CMS\Services\EditorJsRenderer::getInstance()->render((string) json_encode(['blocks' => [
        ['type' => 'paragraph', 'data' => ['text' => 'A <a href="https://ext.example/x">x</a> <a href="https://ext.example/u" rel="ugc">u</a> <a href="/intern">i</a> <a href="https://example.test/eigen">e</a> <a href="#anker">#</a> <a href="mailto:a@ext.example">m</a> <a href="//proto.example/">p</a>']],
        ['type' => 'button', 'data' => ['text' => 'Kaufen', 'url' => 'https://shop.example/p', 'style' => 'primary']],
        ['type' => 'linkTool', 'data' => ['link' => 'https://card.example/', 'meta' => ['title' => 'Karte']]],
        ['type' => 'attaches', 'data' => ['file' => ['url' => 'https://files.example/a.pdf', 'name' => 'a.pdf', 'size' => 10], 'title' => 'A']],
        ['type' => 'embed', 'data' => ['service' => 'youtube', 'source' => 'https://www.youtube.com/watch?v=abc', 'embed' => 'https://www.youtube.com/embed/abc', 'caption' => '']],
        ['type' => 'list', 'data' => ['style' => 'unordered', 'items' => ['<a href="https://list.example/">L</a>']]],
        ['type' => 'code', 'data' => ['code' => '<a href="https://code.example/">nicht anfassen</a>']],
    ]]));
}

/** @return array<string,string> href → rel */
function linkRelMap(string $html): array
{
    $map = [];
    $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, LIBXML_NOERROR);
    foreach ($doc->getElementsByTagName('a') as $a) {
        $map[(string) $a->getAttribute('href')] = (string) $a->getAttribute('rel');
    }

    return $map;
}

T::run('S-06: Linkregel – externe Links und Block-URLs gekennzeichneter Beiträge', static function (): void {
    linkRelSetOption(SponsoredLinkPolicy::SETTING_ADD_NOFOLLOW, null);
    $html = linkRelRenderedPost();
    $sponsored = new LinkContext('post', 10, SponsoredContentService::getInstance()->normalizeStored(['enabled' => true]));
    $plain = new LinkContext('post', 11, null);

    T::same($html, SponsoredLinkPolicy::apply($html, $plain), 'Flag aus: Ausgabe byte-gleich');
    $out = SponsoredLinkPolicy::apply($html, $sponsored);
    $rels = linkRelMap($out);
    $expected = [
        'https://ext.example/x' => 'noopener noreferrer sponsored nofollow',
        'https://ext.example/u' => 'ugc noopener noreferrer sponsored nofollow',
        '/intern' => '',
        'https://example.test/eigen' => 'noopener noreferrer',
        '#anker' => '',
        'mailto:a@ext.example' => '',
        '//proto.example/' => 'sponsored nofollow',
        'https://shop.example/p' => 'noopener noreferrer sponsored nofollow',
        'https://card.example/' => 'noopener noreferrer sponsored nofollow',
        'https://files.example/a.pdf' => 'noopener noreferrer sponsored nofollow',
        'https://www.youtube.com/watch?v=abc' => 'noopener noreferrer sponsored nofollow',
        'https://list.example/' => 'noopener noreferrer sponsored nofollow',
    ];
    foreach ($expected as $href => $rel) {
        T::same($rel, $rels[$href] ?? '(fehlt)', 'rel an ' . $href);
    }
    T::check(str_contains($out, '&lt;a href="https://code.example/"&gt;nicht anfassen&lt;/a&gt;'), 'Code-Block bleibt Text', $out);
    T::same($out, SponsoredLinkPolicy::apply($out, $sponsored), 'idempotent');

    linkRelSetOption(SponsoredLinkPolicy::SETTING_ADD_NOFOLLOW, '0');
    T::same('noopener noreferrer sponsored', linkRelMap(SponsoredLinkPolicy::apply($html, $sponsored))['https://ext.example/x'] ?? '', 'Einstellung aus: nur sponsored');
    linkRelSetOption(SponsoredLinkPolicy::SETTING_ADD_NOFOLLOW, '1');
    T::same(['sponsored', 'nofollow'], SponsoredLinkPolicy::tokensFor($sponsored), 'Einstellung an: sponsored, nofollow');
    linkRelSetOption(SponsoredLinkPolicy::SETTING_ADD_NOFOLLOW, null);
    T::check(SponsoredLinkPolicy::addNofollow(), 'Standard der Einstellung: an');
});

T::run('S-06: Filter cms_link_rel_policy ergänzt nur, entfernt nie', static function (): void {
    $html = '<p><a href="https://ext.example/" target="_blank" rel="noopener noreferrer">x</a> <a href="/i">i</a></p>';
    $plain = new LinkContext('page', 3, null);
    $filter = static function (array $add, string $href, string $rel, LinkContext $context, bool $external): array {
        return $external ? array_merge($add, ['external', 'evil token', 'follow']) : $add;
    };
    Hooks::addFilter('cms_link_rel_policy', $filter);
    $out = SponsoredLinkPolicy::apply($html, $plain);
    Hooks::removeFilter('cms_link_rel_policy', $filter);
    T::same('<p><a href="https://ext.example/" target="_blank" rel="noopener noreferrer external">x</a> <a href="/i">i</a></p>', $out, 'Plugin-Regel ergänzt erlaubte Tokens');

    $strip = static fn (): array => [];
    Hooks::addFilter('cms_link_rel_policy', $strip);
    $sponsored = new LinkContext('post', 10, SponsoredContentService::getInstance()->normalizeStored(['enabled' => true]));
    T::same($html, SponsoredLinkPolicy::apply($html, $sponsored), 'Filter kann die Ergänzung abwählen, vorhandene Tokens bleiben');
    Hooks::removeFilter('cms_link_rel_policy', $strip);
});

T::run('S-06: Router nach content_render (auch Plugin-Links), Kontext per Zeile oder per ID', static function () use ($db): void {
    linkRelSetOption(SponsoredLinkPolicy::SETTING_ADD_NOFOLLOW, null);
    $router = (new ReflectionClass(\CMS\Router::class))->newInstanceWithoutConstructor();
    $content = (string) json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'A <a href="https://ext.example/x">x</a>']]]]);
    $plugin = static fn (string $html): string => $html . '<p><a href="https://plugin.example/">p</a></p>';
    Hooks::addFilter('content_render', $plugin, 999);

    $row = ['id' => 10, 'post_meta_json' => linkRelSponsoredJson()];
    $out = $router->prepareRenderableContent($content, 'post', 10, ['skip_toc' => true, 'link_context' => $row]);
    $rels = linkRelMap($out);
    T::same('noopener noreferrer sponsored nofollow', $rels['https://ext.example/x'] ?? '', 'Inline-Link gekennzeichnet');
    T::same('sponsored nofollow', $rels['https://plugin.example/'] ?? '', 'Link aus content_render (Plugin) gekennzeichnet');

    $plain = $router->prepareRenderableContent($content, 'post', 11, ['skip_toc' => true, 'link_context' => ['id' => 11, 'post_meta_json' => null]]);
    T::same('noopener noreferrer', linkRelMap($plain)['https://ext.example/x'] ?? '', 'nicht gekennzeichnet: unverändert');

    SponsoredContentService::getInstance()->forgetCache();
    $byId = $router->prepareRenderableContent($content, 'post', 10, ['skip_toc' => true]);
    T::same('noopener noreferrer sponsored nofollow', linkRelMap($byId)['https://ext.example/x'] ?? '', 'ohne link_context: Kennzeichnung per ID geladen');

    $before = $db->queries;
    $router->prepareRenderableContent($content, 'page', 10, ['skip_toc' => true]);
    T::same(0, $db->queries - $before, 'Seiten: keine Abfrage der Kennzeichnung');
    Hooks::removeFilter('content_render', $plugin, 999);

    $routerSource = (string) file_get_contents(ABSPATH . 'core/Router.php');
    $renderPos = strpos($routerSource, "Hooks::applyFilters('content_render', \$prepared, \$type, \$id)");
    $policyPos = strpos($routerSource, 'Services\\Content\\SponsoredLinkPolicy::apply($prepared');
    T::check($renderPos !== false && $policyPos !== false && $policyPos > $renderPos, 'Router: Linkregel nach content_render');
    $themeRouter = (string) file_get_contents(ABSPATH . 'core/Routing/ThemeRouter.php');
    T::same(2, substr_count($themeRouter, "'link_context' => Services\\Content\\LinkContext::fromRow('post', \$postRow)"), 'ThemeRouter: Einzelansicht und Vorschau-Link übergeben die Zeile');
});

T::run('S-06: RSS-Volltext – Linkregel direkt nach purify()', static function (): void {
    linkRelSetOption(SponsoredLinkPolicy::SETTING_ADD_NOFOLLOW, null);
    $source = (string) file_get_contents(ABSPATH . 'core/Services/FeedService.php');
    $purifyPos = strpos($source, "\$html = PurifierService::getInstance()->purify(\$html, 'default');");
    $policyPos = strpos($source, "\$html = SponsoredLinkPolicy::apply(\$html, LinkContext::fromRow('post', \$postData));");
    T::check($purifyPos !== false && $policyPos !== false && $policyPos > $purifyPos && $policyPos - $purifyPos < 300, 'FeedService ruft die Linkregel direkt nach purify() auf');

    $html = \CMS\Services\EditorJsRenderer::getInstance()->render((string) json_encode(['blocks' => [
        ['type' => 'paragraph', 'data' => ['text' => 'A <a href="https://ext.example/x">x</a> <a href="/i">i</a>']],
    ]]));
    $purified = PurifierService::getInstance()->purify($html, 'default');
    $out = SponsoredLinkPolicy::apply($purified, LinkContext::fromRow('post', ['id' => 10, 'post_meta_json' => linkRelSponsoredJson()]));
    $rels = linkRelMap($out);
    T::check(str_contains($rels['https://ext.example/x'] ?? '', 'sponsored') && str_contains($rels['https://ext.example/x'] ?? '', 'nofollow'), 'Feed-HTML: externer Link mit sponsored nofollow', $out);
    T::same('', $rels['/i'] ?? '(fehlt)', 'Feed-HTML: interner Link unverändert');
    T::same($purified, SponsoredLinkPolicy::apply($purified, LinkContext::fromRow('post', ['id' => 11, 'post_meta_json' => null])), 'Feed-HTML ohne Kennzeichnung byte-gleich');
});

T::run('S-06: Einstellung seo_sponsored_add_nofollow im SEO-Modul (Standard an)', static function (): void {
    $module = (string) file_get_contents(ABSPATH . 'admin/modules/seo/SeoSuiteModule.php');
    T::check(str_contains($module, "'seo_sponsored_add_nofollow' => '1',"), 'Standardwert 1');
    T::check(str_contains($module, "'seo_sponsored_add_nofollow' => !empty(\$post['sponsored_add_nofollow']) ? '1' : '0',"), 'wird gespeichert');
    $view = (string) file_get_contents(ABSPATH . 'admin/views/seo/technical.php');
    T::check(str_contains($view, 'name="sponsored_add_nofollow"'), 'Kontrollkästchen in SEO → Technisch');
});

T::run('L-07: Linkbeziehung für Button und Link-Karte (data.rel) – Speichern, Rendern, Altinhalte byte-gleich', static function (): void {
    T::same('sponsored nofollow', LinkRelPolicy::blockRel('Sponsored evil nofollow sponsored noopener'), 'blockRel: nur nofollow/sponsored/ugc, klein, ohne Doppelte, Reihenfolge bleibt');
    T::same('ugc', LinkRelPolicy::blockRel(['ugc', 'x', 7]), 'blockRel: Liste von Tokens');
    T::same('', LinkRelPolicy::blockRel(null), 'blockRel: kein Wert');
    T::same('', LinkRelPolicy::blockRel('external author'), 'blockRel: Tokens außerhalb der SEO-Werte fallen weg');

    $legacyJson = (string) json_encode(['blocks' => [
        ['type' => 'button', 'data' => ['text' => 'Kaufen', 'url' => 'https://shop.example/p']],
        ['type' => 'button', 'data' => ['text' => 'Eigen', 'url' => 'https://example.test/x']],
        ['type' => 'linkTool', 'data' => ['link' => 'https://card.example/', 'meta' => ['title' => 'Karte']]],
    ]]);
    $legacySaved = (new \CMS\Services\EditorJs\EditorJsSanitizer())->sanitize($legacyJson);
    T::check(!str_contains($legacySaved, '"rel"'), 'Blöcke ohne Linkbeziehung bekommen beim Speichern kein rel-Feld', $legacySaved);
    $legacyHtml = \CMS\Services\EditorJsRenderer::getInstance()->render($legacySaved);
    T::check(str_contains($legacyHtml, 'href="https://shop.example/p" target="_blank" rel="noopener noreferrer">Kaufen</a>'), 'Altinhalt: externer Button wie bisher', $legacyHtml);
    T::check(str_contains($legacyHtml, 'href="https://example.test/x" target="_blank" rel="noopener noreferrer">Eigen</a>'), 'Altinhalt: Button mit absoluter eigener Adresse wie bisher', $legacyHtml);
    T::check(str_contains($legacyHtml, '<a href="https://card.example/" target="_blank" rel="noopener noreferrer">'), 'Altinhalt: Link-Karte wie bisher', $legacyHtml);

    $json = (string) json_encode(['blocks' => [
        ['type' => 'button', 'data' => ['text' => 'Kaufen', 'url' => 'https://shop.example/p', 'rel' => 'Sponsored evil" onclick nofollow sponsored']],
        ['type' => 'button', 'data' => ['text' => 'Eigen', 'url' => 'https://example.test/x', 'rel' => 'nofollow']],
        ['type' => 'linkTool', 'data' => ['link' => 'https://card.example/', 'meta' => ['title' => 'Karte'], 'rel' => ['ugc', 'x']]],
        ['type' => 'linkTool', 'data' => ['link' => 'https://card.example/2', 'meta' => ['title' => 'Karte 2'], 'rel' => 'bogus']],
    ]]);
    $saved = (new \CMS\Services\EditorJs\EditorJsSanitizer())->sanitize($json);
    $blocks = json_decode($saved, true)['blocks'] ?? [];
    T::same('sponsored nofollow', $blocks[0]['data']['rel'] ?? null, 'Button: rel beim Speichern auf die Allowlist reduziert');
    T::same('nofollow', $blocks[1]['data']['rel'] ?? null, 'interner Button: rel gespeichert');
    T::same('ugc', $blocks[2]['data']['rel'] ?? null, 'Link-Karte: rel gespeichert');
    T::check(!array_key_exists('rel', $blocks[3]['data'] ?? []), 'Link-Karte: unbekanntes rel fällt samt Feld weg');

    $html = \CMS\Services\EditorJsRenderer::getInstance()->render($saved);
    T::check(str_contains($html, 'href="https://shop.example/p" target="_blank" rel="sponsored nofollow noopener noreferrer">Kaufen</a>'), 'Button extern: sponsored nofollow + noopener noreferrer', $html);
    T::check(str_contains($html, 'href="https://example.test/x" target="_blank" rel="nofollow noopener noreferrer">Eigen</a>'), 'Button mit eigener Adresse: gewähltes rel vor noopener noreferrer', $html);
    T::check(str_contains($html, '<a href="https://card.example/" target="_blank" rel="ugc noopener noreferrer">'), 'Link-Karte: ugc + noopener noreferrer', $html);
    T::check(str_contains($html, '<a href="https://card.example/2" target="_blank" rel="noopener noreferrer">'), 'Link-Karte ohne gültiges rel wie bisher', $html);
    T::check(!str_contains($html, 'onclick') && !str_contains($html, 'evil'), 'keine fremden Werte in der Ausgabe', $html);

    $sponsored = new LinkContext('post', 10, SponsoredContentService::getInstance()->normalizeStored(['enabled' => true]));
    linkRelSetOption(SponsoredLinkPolicy::SETTING_ADD_NOFOLLOW, null);
    $out = SponsoredLinkPolicy::apply($html, $sponsored);
    T::same('sponsored nofollow noopener noreferrer', linkRelMap($out)['https://shop.example/p'] ?? '', 'Linkregel gekennzeichneter Beiträge doppelt keine Tokens');
});

T::finish();
