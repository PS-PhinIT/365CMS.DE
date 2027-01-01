<?php
/**
 * content-reviews: Seite „Freigaben und Aufgaben“ (4.5.1; T451-43, S451-03, S451-18, S451-19, S451-20) in einer frischen Installation.
 *
 * `dienst.php` prüft im Prozess Adressen, Rechte, Zähler und Abfragen, `seite.php` bedient Listen, Ansicht, Entscheidungen und Notizen mit
 * Konten ohne Adminrolle und ohne JavaScript, `browser.cjs` mit Playwright Breite, Vorschau und Bedienung bei 390 und 1280 Pixeln.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-drafts/teile.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Texte in beiden Sprachen', static function (): void {
    $wurzel = dirname(__DIR__, 2) . '/CMS';
    $namen = [];
    foreach (['de', 'en'] as $sprache) {
        preg_match_all('/^  "content_reviews\.([a-z_]+)": "(.+)"$/m', (string) file_get_contents("{$wurzel}/lang/{$sprache}.yaml"), $treffer);
        $namen[$sprache] = array_combine($treffer[1], array_map(static fn (string $text): array => preg_match_all('/%[sd]/', $text, $platz) ? $platz[0] : [], $treffer[2]));
    }
    T::same($namen['de'], $namen['en'], 'gleiche Namen und Platzhalter');
    $benutzt = [];
    foreach (['core/Services/Content/Approval/ContentReviews', 'admin/content-reviews', 'admin/modules/content/ContentReviewsModule', 'admin/views/content/reviews', 'admin/views/content/review'] as $datei) {
        preg_match_all('/(?:self::text|ContentReviews::text|crT)\((?:[^\'()]*(?:\[[^\]]*\])*[^\'()]*\? )?\'([a-z_]+)\'(?: : \'([a-z_]+)\')?/', (string) file_get_contents("{$wurzel}/{$datei}.php"), $treffer);
        array_push($benutzt, ...$treffer[1], ...array_filter($treffer[2]));
    }
    T::check(count($benutzt) > 35, 'Suche findet die Aufrufe', (string) count($benutzt));
    T::same([], array_values(array_diff(array_unique($benutzt), array_keys($namen['de']), ['tab_', 'hint_', 'empty_', 'state_'])), 'jeder benutzte Text ist da');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('arbeitsseite');
$pdo = $site->pdo();
$pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute(['content_additional_locales', '["fr"]']);
/** Kennwort der Konten; `chef` und `chefzwei` geben frei, `blogger` nur Beiträge, `autor` reicht ein, `fremd` hat das Recht nicht. */
const KENNWORT = 'Pruef-Kennwort-9!';
foreach (['autor' => 'editor', 'chef' => 'freigabe', 'chefzwei' => 'freigabe', 'blogger' => 'blogpruefung', 'bernd' => 'admin', 'fremd' => 'author'] as $name => $rolle) {
    $site->createUser($name, KENNWORT, $rolle);
}
$rechte = ['content.review' => true, 'edit_all_posts' => true, 'manage_pages' => true, 'manage_translations' => true, 'edit_content_notiz' => true];
foreach ([
    'editor' => $rechte + ['manage_content_notiz' => false, 'posts.publish' => false, 'pages.publish' => false],
    'freigabe' => $rechte + ['manage_content_notiz' => true, 'posts.publish' => true, 'pages.publish' => true],
    'blogpruefung' => ['content.review' => true, 'edit_all_posts' => true, 'posts.publish' => true, 'manage_pages' => false, 'pages.publish' => false],
    'author' => ['edit_own_posts' => true, 'content.review' => false],
] as $rolle => $liste) {
    foreach ($liste as $recht => $erteilt) {
        $site->grant($rolle, $recht, $erteilt);
    }
}
$jar = static function (string $konto) use ($site): string {
    static $jars = [];

    return $jars[$konto] ??= $site->login($konto, $konto === LiveSite::ADMIN_USER ? LiveSite::ADMIN_PASSWORD : KENNWORT) ?? throw new RuntimeException("Anmeldung {$konto}");
};
/** PHP im Prozess der Installation; Ergebnis als Daten. */
$php = static function (string $code) use ($site): mixed {
    static $lauf = 0;
    // Jeder Prozess nummeriert seine Inhalte selbst; ein eigener Bereich hält die Adressen auseinander.
    $start = 1000 * ++$lauf;
    $ausgabe = $site->runPhp('require ' . var_export(dirname(__DIR__) . '/approval-stages/helfer.php', true) . ";\n(new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, {$start});\n\$antwort = (static function (): mixed {\n{$code}\n})();\necho '@@' . json_encode(\$antwort, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '@@';");
    [$davor, $json] = explode('@@', $ausgabe) + ['', ''];
    if (trim($davor) !== '' || $json === '') {
        throw new RuntimeException(mb_substr($ausgabe, 0, 2000));
    }

    return json_decode($json, true);
};

Teile::dienst($site, __DIR__ . '/dienst.php');
require __DIR__ . '/seite.php';
require __DIR__ . '/browser.php';

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE|\[ERROR\]).*$/mi', $site->logs(), $zeilen);
T::same([], $zeilen[0], 'keine Fehler im Protokoll');
$site->stop();
T::finish('content-reviews');
