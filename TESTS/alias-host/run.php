<?php
/**
 * 4.5.1: Aufruf der Website über eine andere Domain (Hub-Domain, MultiSites, Alias). Dateien und Formulare laden von der
 * aufgerufenen Domain, Suchmaschinenangaben und Links bleiben auf der Hauptdomain. Ohne Datenbank.
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
define('ABSPATH', $root . 'CMS' . DIRECTORY_SEPARATOR);
require ABSPATH . 'core/Http/AliasHostRewriter.php';

use CMS\Http\AliasHostRewriter as Alias;

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    if (!$ok) {
        echo '  - ' . $label . ($detail !== '' ? ' | ' . $detail : '') . PHP_EOL;
    }
};
$site = 'https://haupt.de';
$same = static function (string $in, string $out, string $label, string $url = 'https://haupt.de') use ($check): void {
    $got = Alias::rewrite($in, $url);
    $check($got === $out, $label, 'ist ' . $got);
};

// Wann gilt ein Aufruf als fremde Domain?
foreach ([['haupt.de', false], ['HAUPT.de', false], ['haupt.de:443', false], ['haupt.de.', false], ['', false],
    ['www.haupt.de', true], ['psscripts.de', true], ['haupt.de:8443', true], ['haupt.de.fremd.de', true]] as [$host, $expected]) {
    $check(Alias::isAlias($host, $site) === $expected, 'isAlias ' . $host);
}
$check(!Alias::isAlias('127.0.0.1:8080', 'http://127.0.0.1:8080') && Alias::isAlias('127.0.0.1:8081', 'http://127.0.0.1:8080'), 'Port gehört zur Herkunft');
$check(!Alias::isAlias('fremd.de', '') , 'ohne SITE_URL keine Umschreibung');

// Umgeschrieben wird, was der Browser lädt oder abschickt.
$same('<link rel="stylesheet" href="https://haupt.de/cache/optimized-assets/a.min.css?v=1">', '<link rel="stylesheet" href="/cache/optimized-assets/a.min.css?v=1">', 'verkleinertes Stylesheet');
$same('<link href="https://haupt.de/a.woff2" rel="preload" as="font" crossorigin>', '<link href="/a.woff2" rel="preload" as="font" crossorigin>', 'preload');
$same('<link rel="shortcut icon" href="//haupt.de/favicon.ico">', '<link rel="shortcut icon" href="/favicon.ico">', 'Favicon ohne Protokoll');
$same('<script defer src="http://haupt.de/a.js"></script>', '<script defer src="/a.js"></script>', 'Skript, altes http');
$same("<img src='https://haupt.de/u/a.png' alt='https://haupt.de/u/a.png'>", "<img src='/u/a.png' alt='https://haupt.de/u/a.png'>", 'Bild; Text im alt bleibt');
$same('<source srcset="https://haupt.de/a.webp 1x, https://haupt.de/b.webp 2x, https://cdn.de/c.webp 3x">', '<source srcset="/a.webp 1x, /b.webp 2x, https://cdn.de/c.webp 3x">', 'srcset');
$same('<video poster="https://haupt.de/p.jpg" src="https://haupt.de/v.mp4"></video>', '<video poster="/p.jpg" src="/v.mp4"></video>', 'Video');
$same('<form action="https://haupt.de/search" method="get">', '<form action="/search" method="get">', 'Formular');
$same('<form action="https://haupt.de">', '<form action="/">', 'Formular auf die Startseite');
$same('<svg><use xlink:href="https://haupt.de/i.svg#x"/></svg>', '<svg><use xlink:href="/i.svg#x"/></svg>', 'SVG-Symbol');
$same('<div data-vote-endpoint="https://haupt.de/api/v">', '<div data-vote-endpoint="/api/v">', 'Endpunkt für Skripte');
$same('<style nonce="n">@import "https://haupt.de/a.css";.a{background:url(https://haupt.de/b.png)}.b{src:url("https://haupt.de/c.woff2")}</style>', '<style nonce="n">@import "/a.css";.a{background:url(/b.png)}.b{src:url("/c.woff2")}</style>', 'style-Block');
$same('<p style="background:url(&quot;https://haupt.de/b.png&quot;)">', '<p style="background:url(&quot;/b.png&quot;)">', 'style-Attribut');
$same('<img src="https://haupt.de/cms/u/a.png">', '<img src="/cms/u/a.png">', 'Unterordner bleibt im Pfad', 'https://haupt.de/cms');
$same('<img src="http://haupt.de:8080/a.png"><img src="http://haupt.de/a.png">', '<img src="/a.png"><img src="http://haupt.de/a.png">', 'nur der Port aus SITE_URL', 'http://haupt.de:8080');

$same('<script type="importmap" nonce="n">{"imports":{"cms-admin/api.js":"https://haupt.de/a.js?v=1","x":"https://haupt.de//fremd.de/b.js","y":"https://fremd.de/c.js"}}</script>',
    '<script type="importmap" nonce="n">{"imports":{"cms-admin/api.js":"/a.js?v=1","x":"https://haupt.de//fremd.de/b.js","y":"https://fremd.de/c.js"}}</script>', 'Importmap der Administration');
$same('<link rel="stylesheet" href="https://haupt.de/a.css" data-cms-icons-full="https://haupt.de/b.css">', '<link rel="stylesheet" href="/a.css" data-cms-icons-full="/b.css">', 'vollständige Symboldatei');

$same('<a href="https://haupt.de/admin"><a class="x" href="https://haupt.de/admin/posts?a=1#b"><a href="https://haupt.de/member/profile"><a href="https://haupt.de/logout?csrf_token=1">',
    '<a href="/admin"><a class="x" href="/admin/posts?a=1#b"><a href="/member/profile"><a href="/logout?csrf_token=1">', 'Links, die an der Anmeldung hängen');
$same('<a href="https://haupt.de/cms/admin/posts"><a href="https://haupt.de/admin/x">', '<a href="/cms/admin/posts"><a href="https://haupt.de/admin/x">', 'dieselben Links im Unterordner', 'https://haupt.de/cms');
$same('<a href="https://haupt.de/cookies"><a href="https://haupt.de/en/cookies?a=1"><a href="https://haupt.de/cookie-einstellungen"><a href="https://haupt.de/cookies-rezept"><a href="https://haupt.de/blog/cookies">',
    '<a href="/cookies"><a href="/en/cookies?a=1"><a href="/cookie-einstellungen"><a href="https://haupt.de/cookies-rezept"><a href="https://haupt.de/blog/cookies">', 'Cookie-Seite: Die Auswahl gilt nur auf der aufgerufenen Domain');

// Alles andere bleibt Byte für Byte.
foreach ([
    'canonical' => '<link rel="canonical" href="https://haupt.de/a">',
    'hreflang' => '<link rel="alternate" hreflang="en" href="https://haupt.de/en/a">',
    'Open Graph' => '<meta property="og:image" content="https://haupt.de/a.png">',
    'Link' => '<a href="https://haupt.de/a">https://haupt.de/a</a>',
    'Link mit ähnlichem Pfad' => '<a href="https://haupt.de/administration"><a href="https://haupt.de/blog/admin"><a href="https://haupt.de//admin"><a href="https://haupt.de/members">',
    'strukturierte Daten' => '<script type="application/ld+json">{"@id":"https://haupt.de/","x":"<img src=\"https://haupt.de/a.png\">"}</script>',
    'Skriptinhalt' => '<script>var a=\'<img src="https://haupt.de/a.png">\';</script>',
    'Kommentar' => '<!-- <img src="https://haupt.de/a.png"> -->',
    'Textfeld' => '<textarea><img src="https://haupt.de/a.png"></textarea>',
    'Code als Text' => '<code>&lt;img src="https://haupt.de/a.png"&gt;</code>',
    'Teilen-Adresse' => '<button data-url="https://haupt.de/a" data-share-url="https://haupt.de/a">',
    'fremde Domain mit gleichem Anfang' => '<img src="https://haupt.de.fremd.de/a.png"><img src="https://haupt.detail.de/a.png"><img src="https://x.haupt.de/a.png">',
    'fremder Port' => '<img src="https://haupt.de:8443/a.png">',
    'Hauptdomain als Benutzername' => '<img src="https://haupt.de@fremd.de/a.png">',
    'Hauptdomain in der Abfrage' => '<img src="https://fremd.de/?u=https://haupt.de/a.png">',
    'kein Sprung auf fremde Domain' => '<script src="https://haupt.de//fremd.de/a.js"></script><form action="https://haupt.de/\\fremd.de">',
    'srcset mit doppeltem Schrägstrich' => '<img srcset="https://haupt.de//fremd.de/a.png 1x">',
    'Attribut im Attribut' => '<span title=\'<img src="https://haupt.de/a.png">\'>',
] as $label => $html) {
    $same($html, $html, $label . ' bleibt');
}

// Was der Browser als zweiten Schrägstrich oder als Teil des Hostnamens liest, darf nie zu einer fremden Domain führen (Gegenprobe im
// Browser: umgeschriebene und ursprüngliche Adresse haben immer denselben Pfad).
foreach (["\\fremd.de", "\\/fremd.de", "/\t/fremd.de", "/\n/fremd.de", "\t/fremd.de", '&#47;fremd.de', '&sol;fremd.de', '/&#47;fremd.de', '/&sol;fremd.de', '/&#x2F;fremd.de', '/&#92;fremd.de',
    '/&bsol;fremd.de', '/&#9;/fremd.de', '/&Tab;/fremd.de', '/&NewLine;/fremd.de', '&#46;fremd.de', '%2efremd.de', '%40fremd.de', '&#x3a;8443'] as $rest) {
    foreach (['<img src="%s">', '<script src="%s"></script>', '<form action="%s">', '<link rel="stylesheet" href="%s">', '<img srcset="%s 1x">', '<i style="background:url(%s)">', '<style>@import "%s";</style>'] as $tag) {
        $html = str_replace('%s', 'https://haupt.de' . $rest, $tag);
        $same($html, $html, 'kein Sprung auf fremde Domain: ' . json_encode($rest) . ' in ' . $tag);
    }
}
$same('<form action="https://haupt.de/"><form action="https://haupt.de?a=1"><img src="https://haupt.de/%C3%BC.png"><img src="https://haupt.de/ü.png">', '<form action="/"><form action="/?a=1"><img src="/%C3%BC.png"><img src="/ü.png">', 'Startseite, Abfrage und Umlaute');
$same('<img srcset="https://cdn.de/w_100,https://haupt.de/a.png 1x,https://haupt.de/b.png 2x">', '<img srcset="https://cdn.de/w_100,https://haupt.de/a.png 1x,/b.png 2x">', 'Adresse in der Adresse eines Bilddienstes bleibt');

// Ungewöhnliches HTML.
$same('<!--><img src="https://haupt.de/a.png">--><!--[if !IE]><!--><img src="https://haupt.de/b.png"><!--<![endif]-->', '<!--><img src="/a.png">--><!--[if !IE]><!--><img src="/b.png"><!--<![endif]-->', 'leerer und bedingter Kommentar');
$same('<IMG SRC="https://haupt.de/a.png"><script src="https://haupt.de/a.js">"<img src=\'https://haupt.de/x\'>"</SCRIPT ><img src="https://haupt.de/b.png">', '<IMG SRC="/a.png"><script src="/a.js">"<img src=\'https://haupt.de/x\'>"</SCRIPT ><img src="/b.png">', 'Großschreibung, Leerzeichen im Endtag');
$same('<script>"</scripted>"; \'<img src="https://haupt.de/a.png">\'</script>', '<script>"</scripted>"; \'<img src="https://haupt.de/a.png">\'</script>', 'ähnlicher Name beendet das Skript nicht');
$same('<iframe src="https://haupt.de/e"><img src="https://haupt.de/a.png"></iframe>', '<iframe src="/e"><img src="https://haupt.de/a.png"></iframe>', 'iframe');
$same('<img src="https://haupt.de/a.png"><!-- offen <img src="https://haupt.de/b.png">', '<img src="/a.png"><!-- offen <img src="https://haupt.de/b.png">', 'offener Kommentar');
$same('<img src=https://haupt.de/a.png><a href="https://haupt.de/x', '<img src=https://haupt.de/a.png><a href="https://haupt.de/x', 'ohne Anführungszeichen, abgeschnittenes Tag');
if (function_exists('idn_to_ascii')) {
    $check(!Alias::isAlias('xn--mller-kva.de', 'https://müller.de') && Alias::isAlias('www.xn--mller-kva.de', 'https://müller.de'), 'Umlautdomain in SITE_URL');
} else {
    $check(!Alias::isAlias('xn--mller-kva.de', 'https://müller.de'), 'Umlautdomain in SITE_URL');
}

// Große Seite: lineare Laufzeit, kein Abbruch durch das Limit von PCRE.
$big = '<html><head></head><body>' . str_repeat('<p class="a">Text < Zeichen "offen <b>x</b> <img src="https://haupt.de/a.png"></p>' . "\n", 20000) . '<script>' . str_repeat('a<b;', 200000) . '</script></body></html>';
$start = hrtime(true);
$out = Alias::rewrite($big, $site);
$ms = (hrtime(true) - $start) / 1e6;
$check(substr_count($out, '<img src="/a.png">') === 20000, 'große Seite vollständig umgeschrieben');
$check($ms < 2000, 'große Seite schnell genug', round($ms) . ' ms');

// Ein Skript über 1 MB (Limit von PCRE) und viele nicht geschlossene Blöcke.
$big = '<img src="https://haupt.de/a.png"><script>' . str_repeat('a<b;', 600000) . '</script><style>' . str_repeat('.a{color:red}', 100000) . '</style><img src="https://haupt.de/a.png">';
$check(substr_count(Alias::rewrite($big, $site), '<img src="/a.png">') === 2, 'großes Skript: Seite trotzdem umgeschrieben');
$big = '<img src="data:image/png;base64,' . str_repeat('QUJD', 600000) . '" data-src="https://haupt.de/a.png">';
$same($big, str_replace('https://haupt.de', '', $big), 'Bild mit großer data-Adresse');
$start = hrtime(true);
foreach (['<!-- x ', '<script> ', '<style> ', '<title> ', '<a "b <a \'c '] as $open) {
    $check(str_starts_with(Alias::rewrite('<img src="https://haupt.de/a.png">' . str_repeat($open, 40000), $site), '<img src="/a.png">'), 'nicht geschlossen: ' . $open);
}
$ms = (hrtime(true) - $start) / 1e6;
$check($ms < 2000, 'nicht geschlossene Blöcke schnell genug', round($ms) . ' ms');

// Einbau: letzter Schritt des Ausgabepuffers, Formularziel nach Weiterleitung auf die Hauptdomain erlaubt, www-Variante der Hub-Domain.
$check(str_contains((string) file_get_contents(ABSPATH . 'core/Http/InlineStyleRewriter.php'), 'return AliasHostRewriter::process($this->rewrite('), 'Ausgabepuffer ruft die Umschreibung zuletzt auf');
$check(str_contains((string) file_get_contents(ABSPATH . 'core/Security.php'), '"form-action \'self\'" . $this->getSiteOriginCspSource()'), 'form-action nennt die Hauptdomain');

// Betriebsart: Website und Administration werden umgeschrieben, die API nicht; Textfelder und JSON bleiben in beiden gleich.
$code = 'define("ABSPATH", $argv[1]); define("CMS_MODE", $argv[2]); define("SITE_URL", "https://haupt.de"); $_SERVER["HTTP_HOST"] = "alias.de"; require ABSPATH . "core/Http/AliasHostRewriter.php"; echo CMS\Http\AliasHostRewriter::process(base64_decode($argv[3]));';
$text = '<textarea><img src="https://haupt.de/b.png"></textarea><script type="application/json">{"u":"https://haupt.de/e"}</script>';
foreach (['web' => '/a.css', 'admin' => '/a.css', 'api' => 'https://haupt.de/a.css'] as $mode => $url) {
    $out = shell_exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-r', $code, '--', ABSPATH, $mode, base64_encode('<link rel="stylesheet" href="https://haupt.de/a.css">' . $text)])));
    $check($out === '<link rel="stylesheet" href="' . $url . '">' . $text, 'Betriebsart ' . $mode, (string) $out);
}

echo 'Bestanden: ' . $passed . ' | Fehlgeschlagen: ' . $failed . PHP_EOL;
exit($failed === 0 ? 0 : 1);
