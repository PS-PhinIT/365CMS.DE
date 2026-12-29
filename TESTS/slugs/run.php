<?php
/**
 * Slug-Erzeugung (CMS\Slug): Umlaut-Umschrift, Akzente, reine ASCII-Titel, Kürzung und Einbindung in PostsModule
 * (Beiträge, Kategorien, Tags), PageManager und PagesModule. Ohne Datenbank.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/slugs/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
T::$verbose = in_array('-v', $argv ?? [], true);
T::installErrorGuard();

$root = dirname(__DIR__, 2) . '/CMS/';
if (!defined('ABSPATH')) {
    define('ABSPATH', $root);
}
require_once $root . 'core/Slug.php';
require_once $root . 'core/PlainText.php';

use CMS\PlainText;
use CMS\Slug;

T::run('Klartextfelder: Text mit „<“ bleibt, Tags verschwinden (CMS\\PlainText)', static function (): void {
    foreach ([
        'TLS <1.2 deaktivieren' => 'TLS <1.2 deaktivieren', 'Danke <3 toller Beitrag' => 'Danke <3 toller Beitrag', 'x <= y => z' => 'x <= y => z',
        'a <b ohne Ende' => 'a < b ohne Ende', 'Ende <' => 'Ende <', '<b>fett</b> und <a href="/x" title="a>b">Link</a>' => 'fett und Link', 'a<!-- c -->b' => 'ab',
        '<script>x</script>y' => 'xy', '<<b>script>x' => 'script>x', '<img src=x onerror=alert(1)' => '< img src=x onerror=alert(1)',
    ] as $input => $expected) {
        T::same($expected, PlainText::stripTags((string) $input), (string) $input);
    }
    $alphabet = ['<', '<', '>', 'a', '/', '!', '?', '"', "'", ' ', '3', "\x02", '-'];
    mt_srand(4310);
    $unsafe = [];
    for ($i = 0; $i < 60000; $i++) {
        $text = '';
        for ($length = mt_rand(2, 12); $length > 0; $length--) {
            $text .= $alphabet[array_rand($alphabet)];
        }
        if (preg_match('#<[a-zA-Z/!?]#', PlainText::stripTags($text)) === 1) {
            $unsafe[] = $text;
        }
    }
    T::same([], $unsafe, '60000 zufällige Zeichenfolgen: nie bleibt der Anfang eines Tags stehen');
});

T::run('Umlaute und Akzente', static function (): void {
    T::same('uebersicht-groesse-der-postfaecher-pruefen', Slug::fromText('Übersicht: Größe der Postfächer prüfen'), 'Übersicht: Größe der Postfächer prüfen');
    T::same('cafe-creme', Slug::fromText('Café & Crème'), 'Café & Crème');
    T::same('groessenaenderung-fuer-exchange-postfaecher', Slug::fromText('Größenänderung für Exchange Postfächer'), 'Titel aus der Fehlermeldung');
    T::same('aerger-oel-ueber-strasse', Slug::fromText('ÄRGER ÖL ÜBER STRASSE'), 'Großbuchstaben-Umlaute');
    T::same('strasse', Slug::fromText('STRAẞE'), 'großes ẞ');
    T::same('groesse', Slug::fromText("Gro\u{0308}\u{00DF}e"), 'zerlegter Umlaut (o + U+0308)');
    T::same('senor-francois-zuerich-dvorak', Slug::fromText('Señor François Zürich Dvořák'), 'weitere Akzente');
    T::same('', Slug::fromText('日本語'), 'Schrift ohne Umschrift ergibt leeren Slug');
});

T::run('Buchstaben ohne Zerlegung (B10): ł ø æ œ þ đ ð ı bleiben lesbar statt zu „-“ zu werden', static function (): void {
    // Diese Buchstaben haben in Unicode keine Zerlegung in Grundbuchstabe und Akzent: ohne eigene Umschrift gingen sie verloren.
    T::same('lodz-nandu', Slug::fromText('Łódź Ñandú'), 'Łódź Ñandú');
    T::same('soren-orsted', Slug::fromText('Søren Ørsted'), 'Søren Ørsted');
    T::same('aeble-oeuvre', Slug::fromText('Æble & Œuvre'), 'Æble & Œuvre');
    T::same('zazolc-gesla-jazn', Slug::fromText('Zażółć gęślą jaźń'), 'Zażółć gęślą jaźń');
    T::same('dorde', Slug::fromText('Đorđe'), 'Đorđe (đ und Đ)');
    T::same('thorr-odinn', Slug::fromText('Þórr Óðinn'), 'Þórr Óðinn (þ → th, ð → d)');
    T::same('istanbul-diyarbakir', Slug::fromText('İstanbul Diyarbakır'), 'türkisches ı und İ (İ zerlegt sich in i und Punkt)');
    foreach (['ł' => 'l', 'ø' => 'o', 'æ' => 'ae', 'œ' => 'oe', 'þ' => 'th', 'đ' => 'd', 'ð' => 'd', 'ı' => 'i'] as $letter => $ascii) {
        T::same('x' . $ascii . 'y', Slug::fromText('x' . $letter . 'y'), 'Umschrift ' . $letter . ' → ' . $ascii);
    }
    T::same('groesse-lodz', Slug::fromText('Größe Łódź'), 'ältere Umschrift (ä ö ü ß) bleibt neben der neuen');
});

T::run('Reine ASCII-Titel unverändert', static function (): void {
    // Erwartung = frühere Logik: Kleinschreibung, alles außerhalb [a-z0-9-] → „-“, Bindestriche zusammenfassen.
    $legacy = static function (string $text): string {
        $slug = strtolower(trim($text));
        $slug = preg_replace('/[^a-z0-9\-]/', '-', $slug) ?? $slug;
        $slug = preg_replace('/-+/', '-', $slug) ?? $slug;

        return trim($slug, '-');
    };
    $cases = [
        'Exchange Online PowerShell v3',
        'Hello World',
        '  --Mehrfach   Leerzeichen--  ',
        'C# & .NET 9: Was ist neu?',
        'already-a-slug-2026',
        'Release_4.1.9 (Patch)',
    ];
    foreach ($cases as $case) {
        T::same($legacy($case), Slug::fromText($case), 'ASCII: ' . $case);
    }
    T::same('exchange-online-powershell-v3', Slug::fromText('Exchange Online PowerShell v3'), 'Beispiel explizit');
    foreach (['uebersicht-groesse-der-postfaecher-pruefen', 'cafe-creme', 'gr-en-nderung-f-r-exchange-postf-cher'] as $stored) {
        T::same($stored, Slug::fromText($stored), 'gespeicherter Slug bleibt: ' . $stored);
    }
});

T::run('Kürzung', static function (): void {
    $long = Slug::fromText(str_repeat('Größe ', 40), 100);
    T::check(strlen($long) <= 100, 'auf 100 Zeichen gekürzt (' . strlen($long) . ')');
    T::check(!str_ends_with($long, '-') && !str_starts_with($long, '-'), 'kein Bindestrich am Rand nach dem Kürzen');
    T::same('abc', Slug::fromText('abc-def', 4), 'Bindestrich am Schnitt entfernt');
    T::same('abc-def', Slug::fromText('abc-def', 0), '0 = ungekürzt');
});

T::run('Ohne intl und mbstring (php -n)', static function () use ($root): void {
    $probe = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg('echo class_exists("Normalizer") ? "1" : "0";')));
    if ($probe !== '0') {
        T::info('php -n lädt intl weiterhin, Rückfallpfad nicht prüfbar');

        return;
    }
    $code = 'define("ABSPATH", ' . var_export($root, true) . '); require ABSPATH . "core/Slug.php";'
        . ' echo json_encode([CMS\\Slug::fromText($argv[1]), CMS\\Slug::fromText($argv[2]), CMS\\Slug::fromText($argv[3]), CMS\\Slug::fromText($argv[4])]);';
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' -- '
        . escapeshellarg('Übersicht: Größe der Postfächer prüfen') . ' ' . escapeshellarg('Café & Crème') . ' '
        . escapeshellarg('Exchange Online PowerShell v3') . ' ' . escapeshellarg('Łódź Søren Æble'));
    T::same(['uebersicht-groesse-der-postfaecher-pruefen', 'cafe-creme', 'exchange-online-powershell-v3', 'lodz-soren-aeble'], json_decode($out, true), 'Rückfall ohne Normalizer (auch ł ø æ, Großbuchstaben ohne mbstring)');
});

T::run('Einbindung', static function () use ($root): void {
    $posts = (string) file_get_contents($root . 'admin/modules/posts/PostsModule.php');
    T::check(str_contains($posts, 'use CMS\\Slug;'), 'PostsModule importiert CMS\\Slug');
    T::check(preg_match('/function generateSlug\(string \$text\): string\s*\{\s*return Slug::fromText\(\$text\);/', $posts) === 1, 'PostsModule::generateSlug nutzt Slug::fromText');
    T::check(preg_match('/function normalizeSlug\(string \$slug, int \$maxLength = 0\): string\s*\{\s*return Slug::fromText\(\$slug, \$maxLength\);/', $posts) === 1, 'PostsModule::normalizeSlug nutzt Slug::fromText');
    T::check(substr_count($posts, '$this->normalizeSlug($this->generateSlug($name), 100)') >= 2, 'Kategorien und Tags erzeugen den Slug über den Helfer');

    $pageManager = (string) file_get_contents($root . 'core/PageManager.php');
    T::check(preg_match('/function generateSlug\(string \$title\): string\s*\{\s*\$slug = Slug::fromText\(\$title\);/', $pageManager) === 1, 'PageManager::generateSlug nutzt Slug::fromText');

    $pages = (string) file_get_contents($root . 'admin/modules/pages/PagesModule.php');
    T::check(preg_match('/function normalizeSlug\(string \$slug\): string\s*\{[^}]*return Slug::fromText\(\$slug, 200\);/', $pages) === 1, 'PagesModule::normalizeSlug nutzt Slug::fromText');

    // 4.3.6 (REFS-12): Die Sprachkopie DE→EN läuft nur über die Module; der nie genutzte ContentLanguageCopyService ist entfernt.
    T::check(!is_file($root . 'core/Services/ContentLanguageCopyService.php'), 'ContentLanguageCopyService ist entfernt (eine Implementierung der Sprachkopie)');
    foreach (['PostsModule' => $posts, 'PagesModule' => $pages] as $module => $source) {
        T::check(str_contains($source, 'public function copyGermanToEnglish(') && str_contains($source, "'content_en' => \$this->prepareEditorContentForLanguageCopy("),
            $module . ' kopiert DE→EN über die eigene Kopierroutine');
    }

    T::check(!str_contains($posts . $pageManager . $pages, "preg_replace('/[^a-z0-9\\-]/', '-'"), 'keine eigene Ersetzung ohne Umschrift mehr');
});

T::finish();
